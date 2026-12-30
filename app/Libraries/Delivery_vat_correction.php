<?php

namespace App\Libraries;

use App\Models\Receiving;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Checks and corrects saved receiving lines whose typed cost already included VAT.
 */
class Delivery_vat_correction
{
    /**
     * @var list<string>
     */
    private const PROTECTED_TABLES = [
        'items',
        'item_quantities',
        'inventory',
        'item_offers',
        'sales',
        'sales_items',
        'sales_items_taxes',
        'sales_payments',
    ];

    private const STOP_TEXT = ' No delivery was changed. Stop here and send this message to support.';

    private BaseConnection $db;
    private Receiving $receiving;
    private Receiving_lib $receiving_lib;

    /**
     * Connects the correction to the app database and the shared receiving calculator.
     */
    public function __construct(?BaseConnection $database = null, ?Receiving $receiving = null, ?Receiving_lib $receiving_lib = null)
    {
        $this->db            = $database ?? Database::connect();
        $this->receiving     = $receiving ?? new Receiving($this->db);
        $this->receiving_lib = $receiving_lib ?? new Receiving_lib();
    }

    /**
     * Checks the saved data and optionally applies the correction in one transaction.
     * An apply always refuses while a return of a saved delivery is open; a check does so only when asked.
     *
     * @return array{exit_code: int, lines: list<string>}
     */
    public function run(bool $apply = false, bool $check_open_returns = false): array
    {
        $transaction_started   = false;
        $commit_started        = false;
        $transaction_committed = false;

        try {
            if (! $this->db->transBegin()) {
                throw new RuntimeException('Could not start the correction transaction.');
            }
            $transaction_started = true;

            $this->require_enabled_setting($apply);
            if (! $this->db->fieldExists('price_includes_vat', 'receivings_items')) {
                throw new DomainException('This shop version is too old. No delivery was changed. Run ./shop update first.');
            }
            if ($apply || $check_open_returns) {
                $this->require_no_open_delivery_return();
            }

            $receiving_ids = $this->candidate_receiving_ids($apply);
            if ($receiving_ids === []) {
                $this->db->transRollback();
                $transaction_started = false;

                return [
                    'exit_code' => 0,
                    'lines'     => $apply
                        ? ['No deliveries need correction.', $this->totals_text([]), 'Corrected 0 deliveries. Read back: all match.']
                        : ['No deliveries need correction.', $this->totals_text([]), 'Nothing was changed.'],
                ];
            }

            $rows         = $this->receiving_lines($receiving_ids, $apply);
            $deliveries   = $this->prepare_deliveries($rows, $apply);
            $correctable  = array_filter($deliveries, static fn (array $delivery): bool => $delivery['correction_lines'] !== []);
            $exempt_lines = array_values(array_filter(
                array_merge(...array_map(static fn (array $delivery): array => $delivery['exempt_lines'], $deliveries)),
            ));

            if ($correctable === []) {
                $lines = ['No deliveries need correction.'];

                foreach ($exempt_lines as $line) {
                    $lines[] = $this->exempt_line_text($line);
                }
                if (! $apply) {
                    $lines[] = $this->totals_text([]);
                    $lines[] = 'Nothing was changed.';
                } else {
                    $lines[] = $this->totals_text([]);
                    $lines[] = 'Corrected 0 deliveries. Read back: all match.';
                }
                $this->db->transRollback();
                $transaction_started = false;

                return ['exit_code' => 0, 'lines' => $lines];
            }

            $plans = [];

            foreach ($correctable as $delivery_id => $delivery) {
                $plans[$delivery_id] = $this->calculate_delivery((int) $delivery_id, $delivery);
            }

            if (! $apply) {
                $lines = $this->show_lines($plans, $exempt_lines);
                $this->db->transRollback();
                $transaction_started = false;

                return ['exit_code' => 0, 'lines' => $lines];
            }

            $employee_id   = $this->correction_employee_id();
            $touched_ids   = array_map('intval', array_keys($plans));
            $before        = $this->fingerprints($touched_ids, $plans);
            $old_snapshots = [];

            foreach ($plans as $receiving_id => $plan) {
                $snapshot = $this->receiving->snapshot_for_vat_correction((int) $receiving_id);
                if ($snapshot === null) {
                    throw new RuntimeException('Could not read a delivery audit snapshot.');
                }
                $old_snapshots[$receiving_id] = $snapshot;

                foreach ($plan['correction_lines'] as $line) {
                    $updated = $this->db->table('receivings_items')
                        ->where('receiving_id', (int) $receiving_id)
                        ->where('line', (int) $line['line'])
                        ->update([
                            'vat_amount'         => $line['new_vat_amount'],
                            'price_includes_vat' => 1,
                        ]);
                    if ($updated === false) {
                        throw new RuntimeException('Could not update a delivery line.');
                    }
                }

                if ($plan['new_lbp_total'] !== null) {
                    $updated = $this->db->table('receivings')
                        ->where('receiving_id', (int) $receiving_id)
                        ->update(['lbp_total' => $plan['new_lbp_total']]);
                    if ($updated === false) {
                        throw new RuntimeException('Could not update a delivery total.');
                    }
                }
            }

            foreach ($plans as $receiving_id => $plan) {
                if (! $this->receiving->write_vat_correction_audit(
                    (int) $receiving_id,
                    $employee_id,
                    $old_snapshots[$receiving_id],
                )) {
                    throw new RuntimeException('Could not write a delivery audit entry.');
                }
            }

            $this->verify_corrected_deliveries($plans);
            $after = $this->fingerprints($touched_ids, $plans);
            if ($before !== $after) {
                throw new RuntimeException('A protected or untouched database row changed during correction.');
            }
            if (! $this->db->transStatus()) {
                throw new RuntimeException('A database query failed during correction.');
            }
            $commit_started = true;
            if (! $this->db->transCommit()) {
                throw new RuntimeException('Could not commit the correction transaction.');
            }
            $transaction_started   = false;
            $transaction_committed = true;

            $this->verify_after_commit($plans);

            return ['exit_code' => 0, 'lines' => $this->apply_lines($plans, $exempt_lines)];
        } catch (DomainException $exception) {
            if ($transaction_started) {
                $this->db->transRollback();
            }

            return ['exit_code' => 1, 'lines' => [$this->one_line($exception->getMessage())]];
        } catch (Throwable $exception) {
            if ($transaction_started) {
                $this->db->transRollback();
            }
            if ($transaction_committed) {
                return ['exit_code' => 1, 'lines' => ['The correction was saved, but the last check could not run. Run the command again without --apply; it must list no deliveries.']];
            }
            log_message('error', 'Delivery VAT correction failed: ' . $exception->getMessage());
            if ($commit_started) {
                return ['exit_code' => 1, 'lines' => ['The database did not confirm that the correction was saved. Run the command again without --apply: it lists the deliveries that are not corrected.']];
            }

            return ['exit_code' => 1, 'lines' => ['The correction failed.' . self::STOP_TEXT]];
        }
    }

    /**
     * Refuses when the saved setting does not say delivery prices include VAT.
     */
    private function require_enabled_setting(bool $lock): void
    {
        $sql = 'SELECT `value` FROM `' . $this->db->prefixTable('app_config') . '` WHERE `key` = ? LIMIT 1';
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }
        $query = $this->db->query(
            $sql,
            ['receiving_cost_includes_vat'],
        );
        if ($query === false) {
            throw new RuntimeException('Could not read the delivery VAT setting.');
        }

        $value = strtolower(trim((string) ($query->getRowArray()['value'] ?? '0')));
        if (! in_array($value, ['1', 'yes', 'true', 'y'], true)) {
            throw new DomainException('The setting "' . lang('Config.receiving_cost_includes_vat', [], 'en') . '" is off. No delivery was changed. Turn it on in Settings > General, then run the command again.');
        }
    }

    /**
     * Refuses an apply while a register has a return loaded from a saved delivery open in the last two hours.
     * Such a return keeps the old VAT rule until it is finished; any other open cart follows the setting.
     */
    private function require_no_open_delivery_return(): void
    {
        $query = $this->db->query(
            'SELECT * FROM `' . $this->db->prefixTable('sessions') . '` WHERE `timestamp` > NOW() - INTERVAL 2 HOUR AND CAST(`data` AS CHAR) REGEXP ? LIMIT 1',
            ['(?s)recv_cart\\|a:[1-9].*"saved_receiving";b:1;'],
        );
        if ($query === false) {
            throw new RuntimeException('Could not check for open delivery returns.');
        }
        if ($query->getRowArray() !== null) {
            throw new DomainException('A return of a saved delivery is open on a register. No delivery was changed. Finish or cancel it, or wait 2 hours if you cannot find it, then run the command again.');
        }
    }

    /**
     * Finds candidate deliveries and, when applying, locks their rows in ascending order.
     *
     * @return list<int>
     */
    private function candidate_receiving_ids(bool $lock): array
    {
        $sql = 'SELECT r.`receiving_id` FROM `' . $this->db->prefixTable('receivings') . '` AS r WHERE EXISTS '
            . '(SELECT 1 FROM `' . $this->db->prefixTable('receivings_items') . '` AS ri WHERE ri.`receiving_id` = r.`receiving_id` '
            . 'AND ri.`price_includes_vat` = 0 AND ri.`vat_rate` > 0) ORDER BY r.`receiving_id` ASC';

        $query = $this->db->query($sql);
        if ($query === false) {
            throw new RuntimeException('Could not read candidate deliveries.');
        }

        $receiving_ids = array_values(array_map(static fn (array $row): int => (int) $row['receiving_id'], $query->getResultArray()));
        if ($lock && $receiving_ids !== []) {
            // Lock only these rows, so other registers can still save new deliveries.
            $locked = $this->db->query('SELECT `receiving_id` FROM `' . $this->db->prefixTable('receivings') . '` WHERE `receiving_id` IN (' . implode(',', $receiving_ids) . ') ORDER BY `receiving_id` ASC FOR UPDATE');
            if ($locked === false || $locked->getNumRows() !== count($receiving_ids)) {
                throw new RuntimeException('Could not lock the deliveries.');
            }
        }

        return $receiving_ids;
    }

    /**
     * Reads every saved line for candidate deliveries, including each item's current taxable state.
     *
     * @param list<int> $receiving_ids
     *
     * @return list<array<string, mixed>>
     */
    private function receiving_lines(array $receiving_ids, bool $lock): array
    {
        $ids = implode(',', array_map('intval', $receiving_ids));
        $sql = 'SELECT ri.*, i.`taxable` AS `current_taxable`, i.`name` AS `current_item_name` '
            . 'FROM `' . $this->db->prefixTable('receivings_items') . '` AS ri '
            . 'LEFT JOIN `' . $this->db->prefixTable('items') . '` AS i ON i.`item_id` = ri.`item_id` '
            . 'WHERE ri.`receiving_id` IN (' . $ids . ') ORDER BY ri.`receiving_id` ASC, ri.`line` ASC';
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }

        $query = $this->db->query($sql);
        if ($query === false) {
            throw new RuntimeException('Could not read delivery lines.');
        }

        return $query->getResultArray();
    }

    /**
     * Groups saved lines and identifies taxable correction lines and lines exempt now.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array{header: array<string, mixed>, lines: list<array<string, mixed>>, correction_lines: list<array<string, mixed>>, exempt_lines: list<array<string, mixed>>}>
     */
    private function prepare_deliveries(array $rows, bool $lock): array
    {
        $deliveries = [];

        foreach ($rows as $row) {
            $receiving_id = (int) $row['receiving_id'];
            if (! isset($deliveries[$receiving_id])) {
                $sql = 'SELECT * FROM `' . $this->db->prefixTable('receivings') . '` WHERE `receiving_id` = ' . $receiving_id;
                if ($lock) {
                    $sql .= ' FOR UPDATE';
                }
                $query = $this->db->query($sql);
                if ($query === false || $query->getRowArray() === null) {
                    throw new RuntimeException('Could not read a delivery header.');
                }
                $header                    = $query->getRowArray();
                $deliveries[$receiving_id] = [
                    'header'           => $header,
                    'lines'            => [],
                    'correction_lines' => [],
                    'exempt_lines'     => [],
                ];
            }
            $deliveries[$receiving_id]['lines'][] = $row;
            if ((int) ($row['price_includes_vat'] ?? 0) !== 0 || bccomp((string) ($row['vat_rate'] ?? '0'), '0', 8) <= 0) {
                continue;
            }

            if ((int) ($row['current_taxable'] ?? 1) === 0) {
                $deliveries[$receiving_id]['exempt_lines'][] = $row;
            } else {
                $deliveries[$receiving_id]['correction_lines'][] = $row;
            }
        }

        ksort($deliveries, SORT_NUMERIC);

        return $deliveries;
    }

    /**
     * Proves the saved old-rule VAT and pound total, then calculates the corrected delivery values.
     *
     * @param array{header: array<string, mixed>, lines: list<array<string, mixed>>, correction_lines: list<array<string, mixed>>, exempt_lines: list<array<string, mixed>>} $delivery
     *
     * @return array<string, mixed>
     */
    private function calculate_delivery(int $receiving_id, array $delivery): array
    {
        $lines_by_key = [];

        foreach ($delivery['lines'] as $line) {
            $lines_by_key[(int) $line['line']] = $line;
        }
        $old_cart       = [];
        $corrected_cart = [];
        $correction_map = [];

        foreach ($lines_by_key as $line_number => $line) {
            $old_amounts = $this->line_amounts($line, ! empty($line['price_includes_vat']));
            if (bccomp($old_amounts['vat'], (string) ($line['vat_amount'] ?? '0'), 2) !== 0) {
                throw new DomainException(
                    'Delivery ' . $receiving_id . ': line ' . $line_number . ' saved VAT is ' . $line['vat_amount'] . '; expected ' . $old_amounts['vat'] . '.' . self::STOP_TEXT,
                );
            }

            $old_cart[$line_number]       = $this->cart_line($line, $old_amounts);
            $corrected_cart[$line_number] = $old_cart[$line_number];
            if ((int) ($line['price_includes_vat'] ?? 0) === 0 && bccomp((string) ($line['vat_rate'] ?? '0'), '0', 8) > 0 && (int) ($line['current_taxable'] ?? 1) !== 0) {
                $new_amounts = $this->line_amounts($line, true);
                $expected    = $this->typed_line_total($line);
                if (bccomp($new_amounts['total'], $expected, 8) !== 0) {
                    throw new DomainException('Delivery ' . $receiving_id . ': corrected line ' . $line_number . ' does not equal its typed price less discount.' . self::STOP_TEXT);
                }
                $line['new_vat_amount']       = $new_amounts['vat'];
                $corrected_cart[$line_number] = $this->cart_line($line, $new_amounts, true);
                $correction_map[$line_number] = $line;
            }
        }

        $header          = $delivery['header'];
        $rate            = $header['lbp_exchange_rate'] ?? null;
        $currency        = $header['currency'] ?? null;
        $saved_lbp_total = $header['lbp_total'] ?? null;
        if ($rate === null && $saved_lbp_total !== null) {
            throw new DomainException('Delivery ' . $receiving_id . ': the saved LL total cannot be checked because its exchange rate is missing.' . self::STOP_TEXT);
        }
        if ($saved_lbp_total !== null && $rate !== null) {
            if (! is_numeric($rate) || bccomp((string) $rate, '0', 8) <= 0) {
                throw new DomainException('Delivery ' . $receiving_id . ': the saved exchange rate is not valid.' . self::STOP_TEXT);
            }
            $old_lbp = get_receiving_lbp_totals($old_cart, $rate, $currency)['total'];
            if (bccomp((string) $old_lbp, (string) $saved_lbp_total, 0) !== 0) {
                throw new DomainException('Delivery ' . $receiving_id . ': saved LL total is ' . $saved_lbp_total . '; expected ' . $old_lbp . '.' . self::STOP_TEXT);
            }
        }

        $saved_total           = '0.00000000';
        $correct_total         = '0.00000000';
        $corrected_lines_total = '0.00000000';
        $typed_total           = '0.00000000';

        foreach ($lines_by_key as $line_number => $line) {
            $old_amounts = $this->line_amounts($line, ! empty($line['price_includes_vat']));
            $saved_total = bcadd($saved_total, $old_amounts['total'], 8);
            $new_amounts = isset($correction_map[$line_number])
                ? $this->line_amounts($line, true)
                : $old_amounts;
            $correct_total = bcadd($correct_total, $new_amounts['total'], 8);
            if (isset($correction_map[$line_number])) {
                $corrected_lines_total = bcadd($corrected_lines_total, $new_amounts['total'], 8);
                $typed_total           = bcadd($typed_total, $this->typed_line_total($line), 8);
            }
        }
        if (bccomp($typed_total, $corrected_lines_total, 8) !== 0) {
            throw new DomainException('Delivery ' . $receiving_id . ': corrected line totals do not equal the typed prices less discounts.' . self::STOP_TEXT);
        }

        $new_lbp_total = null;
        if ($saved_lbp_total !== null && $rate !== null) {
            $new_lbp_total = get_receiving_lbp_totals($corrected_cart, $rate, $currency)['total'];
        }

        return [
            'header'           => $header,
            'lines'            => $lines_by_key,
            'correction_lines' => array_values($correction_map),
            'saved_total'      => $saved_total,
            'correct_total'    => $correct_total,
            'saved_lbp_total'  => $saved_lbp_total,
            'new_lbp_total'    => $new_lbp_total,
        ];
    }

    /**
     * Returns the receiving calculator amounts for one saved row.
     *
     * @return array{net: string, vat: string, total: string}
     */
    private function line_amounts(array $line, bool $price_includes_vat): array
    {
        return $this->receiving_lib->get_item_amounts(
            (float) $line['quantity_purchased'],
            (float) $line['item_unit_price'],
            (float) $line['discount'],
            $line['discount_type'] === null ? null : (int) $line['discount_type'],
            (float) $line['receiving_quantity'],
            (float) ($line['free_quantity'] ?? 0),
            (float) ($line['vat_rate'] ?? 0),
            isset($line['pack_price']) ? (float) $line['pack_price'] : null,
            $price_includes_vat,
        );
    }

    /**
     * Builds a cart line in the same shape used by Receiving_lib::get_cart() and the receiving receipt.
     */
    private function cart_line(array $line, array $amounts, bool $price_includes_vat = false): array
    {
        return [
            'quantity'           => (float) $line['quantity_purchased'],
            'price'              => (float) $line['item_unit_price'],
            'discount'           => (float) $line['discount'],
            'discount_type'      => $line['discount_type'] === null ? FIXED : (int) $line['discount_type'],
            'receiving_quantity' => (float) $line['receiving_quantity'],
            'free_quantity'      => (float) ($line['free_quantity'] ?? 0),
            'vat_rate'           => (float) ($line['vat_rate'] ?? 0),
            'pack_unit'          => $line['pack_unit'] ?? null,
            'pack_price'         => isset($line['pack_price']) ? (float) $line['pack_price'] : null,
            'price_includes_vat' => $price_includes_vat || ! empty($line['price_includes_vat']),
            'net'                => $amounts['net'],
            'vat'                => $amounts['vat'],
            'total'              => $amounts['total'],
        ];
    }

    /**
     * Calculates a line's typed amount after free units and its saved discount.
     */
    private function typed_line_total(array $line): string
    {
        $scale = 16;
        $qty   = $this->decimal($line['quantity_purchased'] ?? 0, 3);
        $free  = $this->decimal($line['free_quantity'] ?? 0, 3);
        $paid  = bcsub($qty, $free, $scale);
        $pack  = $this->decimal($line['receiving_quantity'] ?? 0, 3);
        $gross = isset($line['pack_price'])
            ? bcmul($this->decimal($line['pack_price'], 2), $paid, $scale)
            : bcmul(bcmul($this->decimal($line['item_unit_price'], 2), $paid, $scale), $pack, $scale);
        $discount = $this->decimal($line['discount'] ?? 0, 2);
        if ($line['discount_type'] !== null && (int) $line['discount_type'] === PERCENT) {
            $discount = bcdiv(bcmul($gross, $discount, $scale), '100', $scale);
        }

        return bcsub($gross, $discount, $scale);
    }

    /**
     * Selects the active admin, or the lowest-id active employee with the config grant.
     */
    private function correction_employee_id(): int
    {
        $admin = $this->db->query(
            'SELECT `person_id` FROM `' . $this->db->prefixTable('employees') . '` WHERE `username` = ? AND `deleted` = 0 ORDER BY `person_id` ASC LIMIT 1',
            ['admin'],
        );
        if ($admin === false) {
            throw new RuntimeException('Could not find an audit employee.');
        }
        $employee_id = $admin->getRowArray()['person_id'] ?? null;
        if ($employee_id !== null) {
            return (int) $employee_id;
        }

        $fallback = $this->db->query(
            'SELECT e.`person_id` FROM `' . $this->db->prefixTable('employees') . '` AS e JOIN `' . $this->db->prefixTable('grants') . '` AS g ON g.`person_id` = e.`person_id` WHERE e.`deleted` = 0 AND g.`permission_id` = ? ORDER BY e.`person_id` ASC LIMIT 1',
            ['config'],
        );
        if ($fallback === false || $fallback->getRowArray() === null) {
            throw new DomainException('No active admin or active employee with the config grant is available for the audit entry.' . self::STOP_TEXT);
        }

        return (int) $fallback->getRowArray()['person_id'];
    }

    /**
     * Verifies corrected lines and the unchanged database tables before commit.
     */
    private function verify_corrected_deliveries(array $plans): void
    {
        foreach ($plans as $receiving_id => $plan) {
            $query = $this->db->table('receivings_items')
                ->where('receiving_id', (int) $receiving_id)
                ->orderBy('line', 'asc')
                ->get();
            if ($query === false) {
                throw new RuntimeException('Could not read corrected delivery lines.');
            }
            $rows = [];

            foreach ($query->getResultArray() as $row) {
                $rows[(int) $row['line']] = $row;
            }

            $corrected_total = '0.00000000';
            $typed_total     = '0.00000000';

            foreach ($plan['correction_lines'] as $line) {
                $line_number = (int) $line['line'];
                $saved       = $rows[$line_number] ?? null;
                if ($saved === null
                    || (int) $saved['price_includes_vat'] !== 1
                    || bccomp((string) $saved['vat_amount'], $line['new_vat_amount'], 2) !== 0
                ) {
                    throw new RuntimeException('A corrected delivery line does not match its expected values.');
                }
                $amounts         = $this->line_amounts($line, true);
                $corrected_total = bcadd($corrected_total, $amounts['total'], 8);
                $typed_total     = bcadd($typed_total, $this->typed_line_total($line), 8);
            }
            if (bccomp($corrected_total, $typed_total, 8) !== 0) {
                throw new RuntimeException('Corrected delivery line totals do not match the typed prices less discounts.');
            }

            $header = $this->db->table('receivings')->where('receiving_id', (int) $receiving_id)->get();
            if ($header === false || $header->getRowArray() === null) {
                throw new RuntimeException('Could not read the corrected delivery total.');
            }
            $saved_total = $header->getRowArray()['lbp_total'] ?? null;
            if ($plan['new_lbp_total'] === null) {
                if ($saved_total !== null) {
                    throw new RuntimeException('A delivery with no saved LL total or exchange rate did not keep a NULL LL total.');
                }
            } elseif (bccomp((string) $saved_total, (string) $plan['new_lbp_total'], 0) !== 0) {
                throw new RuntimeException('A corrected delivery LL total does not match its expected value.');
            }
        }
    }

    /**
     * Reads corrected rows after commit and confirms the values shown in the report.
     */
    private function verify_after_commit(array $plans): void
    {
        foreach ($plans as $receiving_id => $plan) {
            $query = $this->db->table('receivings_items')
                ->select('line, vat_amount, price_includes_vat')
                ->where('receiving_id', (int) $receiving_id)
                ->whereIn('line', array_map(static fn (array $line): int => (int) $line['line'], $plan['correction_lines']))
                ->get();
            if ($query === false) {
                throw new RuntimeException('Could not read corrected rows after commit.');
            }
            $saved = [];

            foreach ($query->getResultArray() as $row) {
                $saved[(int) $row['line']] = $row;
            }

            foreach ($plan['correction_lines'] as $line) {
                $row = $saved[(int) $line['line']] ?? null;
                if ($row === null || (int) $row['price_includes_vat'] !== 1 || bccomp((string) $row['vat_amount'], $line['new_vat_amount'], 2) !== 0) {
                    throw new RuntimeException('Corrected rows changed after commit.');
                }
            }

            $header_query = $this->db->table('receivings')
                ->select('lbp_total')
                ->where('receiving_id', (int) $receiving_id)
                ->get();
            if ($header_query === false || $header_query->getRowArray() === null) {
                throw new RuntimeException('Could not read corrected delivery totals after commit.');
            }
            $saved_lbp_total = $header_query->getRowArray()['lbp_total'] ?? null;
            if ($plan['new_lbp_total'] === null
                ? $saved_lbp_total !== null
                : $saved_lbp_total === null || bccomp((string) $saved_lbp_total, (string) $plan['new_lbp_total'], 0) !== 0
            ) {
                throw new RuntimeException('Corrected delivery totals changed after commit.');
            }
        }
    }

    /**
     * Builds row-count and order-independent checksums for protected, untouched, and unchanged columns.
     *
     * @param list<int>                        $touched_ids
     * @param array<int, array<string, mixed>> $plans
     *
     * @return array<string, array{count: int, checksum: string}>
     */
    private function fingerprints(array $touched_ids, array $plans): array
    {
        $fingerprints = [];

        foreach (self::PROTECTED_TABLES as $table) {
            if (! $this->db->tableExists($table)) {
                throw new RuntimeException('A protected database table is missing.');
            }
            $fingerprints[$table] = $this->fingerprint_query('SELECT * FROM `' . $this->db->prefixTable($table) . '`');
        }
        $boxes_exists                      = $this->db->tableExists('item_boxes');
        $fingerprints['item_boxes_exists'] = ['count' => $boxes_exists ? 1 : 0, 'checksum' => $boxes_exists ? 'present' : 'missing'];
        if ($boxes_exists) {
            $fingerprints['item_boxes'] = $this->fingerprint_query('SELECT * FROM `' . $this->db->prefixTable('item_boxes') . '`');
        }

        $receiving_ids = array_fill_keys(array_map('intval', $touched_ids), true);
        $fingerprints += $this->receiving_fingerprints($receiving_ids);
        $fingerprints += $this->receiving_item_fingerprints($receiving_ids, $plans);

        return $fingerprints;
    }

    /**
     * Fingerprints untouched receiving rows and unchanged columns of corrected receiving rows.
     */
    private function receiving_fingerprints(array $touched_ids): array
    {
        $untouched = $this->new_fingerprint();
        $columns   = $this->new_fingerprint();
        $fields    = $this->field_names('receivings');
        $keep      = array_values(array_filter($fields, static fn (string $field): bool => $field !== 'lbp_total'));
        $query     = $this->query_result('SELECT * FROM `' . $this->db->prefixTable('receivings') . '`', 'Could not fingerprint deliveries.');

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            if (isset($touched_ids[(int) $row['receiving_id']])) {
                $this->add_fingerprint_row($columns, $this->project($row, $keep));
            } else {
                $this->add_fingerprint_row($untouched, $row);
            }
        }

        return [
            'receivings_untouched'       => $this->finish_fingerprint($untouched),
            'receivings_touched_columns' => $this->finish_fingerprint($columns),
        ];
    }

    /**
     * Fingerprints untouched receiving lines and unchanged columns of corrected lines.
     */
    private function receiving_item_fingerprints(array $touched_ids, array $plans): array
    {
        $target_lines = [];

        foreach ($plans as $receiving_id => $plan) {
            foreach ($plan['correction_lines'] as $line) {
                $target_lines[(int) $receiving_id . ':' . (int) $line['line']] = true;
            }
        }
        $untouched = $this->new_fingerprint();
        $columns   = $this->new_fingerprint();
        $fields    = $this->field_names('receivings_items');
        $keep      = array_values(array_filter($fields, static fn (string $field): bool => ! in_array($field, ['vat_amount', 'price_includes_vat'], true)));
        $query     = $this->query_result('SELECT * FROM `' . $this->db->prefixTable('receivings_items') . '`', 'Could not fingerprint delivery lines.');

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            $key = (int) $row['receiving_id'] . ':' . (int) $row['line'];
            if (isset($target_lines[$key])) {
                $this->add_fingerprint_row($columns, $this->project($row, $keep));
            } else {
                $this->add_fingerprint_row($untouched, $row);
            }
        }

        return [
            'receivings_items_untouched'       => $this->finish_fingerprint($untouched),
            'receivings_items_touched_columns' => $this->finish_fingerprint($columns),
        ];
    }

    /**
     * Reads all rows selected by a fingerprint query without depending on row order.
     *
     * @return array{count: int, checksum: string}
     */
    private function fingerprint_query(string $sql): array
    {
        $state = $this->new_fingerprint();
        $query = $this->query_result($sql, 'Could not fingerprint a protected table.');

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            $this->add_fingerprint_row($state, $row);
        }

        return $this->finish_fingerprint($state);
    }

    /**
     * Starts one count and two commutative 256-bit checksums.
     */
    private function new_fingerprint(): array
    {
        return ['count' => 0, 'xor' => str_repeat("\0", 32), 'sum' => str_repeat("\0", 32)];
    }

    /**
     * Adds one serialized row to an order-independent fingerprint.
     */
    private function add_fingerprint_row(array &$state, array $row): void
    {
        $hash = hash('sha256', serialize($row), true);
        $state['count']++;
        $state['xor'] ^= $hash;
        $state['sum'] = $this->add_binary_256($state['sum'], $hash);
    }

    /**
     * Adds two 256-bit byte strings modulo 2^256.
     */
    private function add_binary_256(string $left, string $right): string
    {
        $result = str_repeat("\0", 32);
        $carry  = 0;

        for ($index = 31; $index >= 0; $index--) {
            $sum            = ord($left[$index]) + ord($right[$index]) + $carry;
            $result[$index] = chr($sum & 255);
            $carry          = $sum >> 8;
        }

        return $result;
    }

    /**
     * Finishes a row fingerprint as a stable count and checksum pair.
     */
    private function finish_fingerprint(array $state): array
    {
        return ['count' => $state['count'], 'checksum' => bin2hex($state['xor']) . bin2hex($state['sum'])];
    }

    /**
     * Returns the selected fields from one database row in their schema order.
     */
    private function project(array $row, array $fields): array
    {
        $projection = [];

        foreach ($fields as $field) {
            $projection[$field] = $row[$field];
        }

        return $projection;
    }

    /**
     * Reads a table's column names for unchanged-column fingerprints.
     *
     * @return list<string>
     */
    private function field_names(string $table): array
    {
        $fields = $this->db->getFieldNames($table);
        if (! is_array($fields)) {
            throw new RuntimeException('Could not read table columns for verification.');
        }

        return array_values($fields);
    }

    /**
     * Runs a query and reports a safe operation message when the database returns false.
     */
    private function query_result(string $sql, string $failure): object
    {
        $query = $this->db->query($sql);
        if ($query === false) {
            throw new RuntimeException($failure);
        }

        return $query;
    }

    /**
     * Builds the read-only report with per-delivery totals and exempt lines.
     */
    private function show_lines(array $plans, array $exempt_lines): array
    {
        $lines = [];

        foreach ($plans as $receiving_id => $plan) {
            $header      = $plan['header'];
            $merchant    = $this->merchant_name($header['supplier_id'] ?? null);
            $saved_lbp   = $plan['saved_lbp_total'] === null ? 'LL —' : 'LL ' . $this->format_money((string) $plan['saved_lbp_total'], 0);
            $correct_lbp = $plan['new_lbp_total'] === null ? 'LL —' : 'LL ' . $this->format_money((string) $plan['new_lbp_total'], 0);
            $lines[]     = 'Delivery ' . $receiving_id . ' | ' . (string) $header['receiving_time'] . ' | ' . $merchant
                . ' | saved ' . $this->format_usd($plan['saved_total']) . ' / ' . $saved_lbp
                . ' | correct ' . $this->format_usd($plan['correct_total']) . ' / ' . $correct_lbp;
        }

        foreach ($exempt_lines as $line) {
            $lines[] = $this->exempt_line_text($line);
        }
        $lines[] = $this->totals_text($plans);
        $lines[] = 'Nothing was changed.';

        return $lines;
    }

    /**
     * Builds the apply report after the corrected rows have been read back.
     */
    private function apply_lines(array $plans, array $exempt_lines): array
    {
        return [...array_map(fn (array $line): string => $this->exempt_line_text($line), $exempt_lines), $this->totals_text($plans), 'Corrected ' . count($plans) . ' deliveries. Read back: all match.'];
    }

    /**
     * Builds saved, corrected, and difference sums for the report.
     */
    private function totals_text(array $plans): string
    {
        $saved_usd   = '0.00000000';
        $correct_usd = '0.00000000';
        $saved_lbp   = '0';
        $correct_lbp = '0';
        $has_all_lbp = true;

        foreach ($plans as $plan) {
            $saved_usd   = bcadd($saved_usd, $plan['saved_total'], 8);
            $correct_usd = bcadd($correct_usd, $plan['correct_total'], 8);
            if ($plan['saved_lbp_total'] === null || $plan['new_lbp_total'] === null) {
                $has_all_lbp = false;
            } else {
                $saved_lbp   = bcadd($saved_lbp, (string) $plan['saved_lbp_total'], 0);
                $correct_lbp = bcadd($correct_lbp, (string) $plan['new_lbp_total'], 0);
            }
        }
        $saved_lbp_text   = $has_all_lbp ? 'LL ' . $this->format_money($saved_lbp, 0) : 'LL —';
        $correct_lbp_text = $has_all_lbp ? 'LL ' . $this->format_money($correct_lbp, 0) : 'LL —';
        $difference_lbp   = $has_all_lbp ? bcsub($correct_lbp, $saved_lbp, 0) : null;
        $difference_usd   = bcsub($correct_usd, $saved_usd, 8);

        return 'Totals: deliveries ' . count($plans)
            . ' | saved ' . $this->format_usd($saved_usd) . ' / ' . $saved_lbp_text
            . ' | correct ' . $this->format_usd($correct_usd) . ' / ' . $correct_lbp_text
            . ' | difference ' . $this->format_usd($difference_usd) . ' / '
            . ($difference_lbp === null ? 'LL —' : 'LL ' . $this->format_money($difference_lbp, 0));
    }

    /**
     * Names the merchant saved on a delivery, or a dash when it has none.
     */
    private function merchant_name(mixed $supplier_id): string
    {
        if ($supplier_id === null) {
            return '-';
        }
        $query = $this->db->table('suppliers')
            ->select('company_name')
            ->where('person_id', (int) $supplier_id)
            ->get();
        if ($query === false) {
            throw new RuntimeException('Could not read a delivery merchant.');
        }
        $name = $query->getRowArray()['company_name'] ?? '';

        return $name === '' ? '-' : $this->one_line(html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Describes one current exempt line left with its saved values.
     */
    private function exempt_line_text(array $line): string
    {
        $name = trim(html_entity_decode((string) ($line['current_item_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($name === '') {
            $name = 'item ' . (int) $line['item_id'];
        }
        $name = $this->one_line($name);

        return 'Delivery ' . (int) $line['receiving_id'] . ', line ' . (int) $line['line'] . ' (' . $name . '): the item is exempt from VAT now, so this line stays as it was saved, with the VAT added. Compare it with the invoice.';
    }

    /**
     * Formats an exact decimal amount with thousands separators and a fixed number of places.
     */
    private function format_money(string $amount, int $places): string
    {
        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
        if ($places === 0) {
            [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
            if ($fraction !== '' && $fraction[0] >= '5') {
                $whole = bcadd($whole, '1', 0);
            }
            $fraction = '';
        } else {
            $rounding           = '0.' . str_repeat('0', $places) . '5';
            $absolute           = bcadd($absolute, $rounding, $places + 1);
            [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
        }
        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }
        $whole    = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;
        $fraction = str_pad(substr($fraction, 0, $places), $places, '0');

        return ($negative && bccomp($amount, '0', max(2, $places)) !== 0 ? '-' : '') . $whole . ($places > 0 ? '.' . $fraction : '');
    }

    /**
     * Formats dollars with the sign before the currency marker.
     */
    private function format_usd(string $amount): string
    {
        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;

        return ($negative && bccomp($amount, '0', 2) !== 0 ? '-$' : '$') . $this->format_money($absolute, 2);
    }

    /**
     * Formats one decimal without using binary floating-point arithmetic.
     */
    private function decimal(mixed $value, int $places): string
    {
        $text = is_numeric($value) ? (string) $value : '0';
        if (! str_contains($text, '.')) {
            return $text . '.' . str_repeat('0', $places);
        }
        [$whole, $fraction] = explode('.', $text, 2);

        return $whole . '.' . str_pad(substr($fraction, 0, $places), $places, '0');
    }

    /**
     * Cleans refusal text so the command always prints one plain line.
     */
    private function one_line(string $message): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $message));
    }
}
