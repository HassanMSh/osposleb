<?php

namespace App\Models;

use App\Libraries\Receiving_lib;
use App\Libraries\Till_layout;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use ReflectionException;
use Throwable;

/**
 * Receiving class
 */
class Receiving extends Model
{
    protected $table            = 'receivings';
    protected $primaryKey       = 'receiving_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'receiving_time',
        'supplier_id',
        'employee_id',
        'comment',
        'receiving_id',
        'payment_type',
        'reference',
        'lbp_total',
        'lbp_exchange_rate',
        'currency',
    ];

    /**
     * Returns merchant IDs ordered by their latest receiving time.
     * Deleted merchants are omitted so the register can use the list for quick choices.
     *
     * @return list<int>
     */
    public function get_recent_supplier_ids(int $limit = 5): array
    {
        if ($limit < 1) {
            return [];
        }

        $rows = $this->db->table('receivings')
            ->select('receivings.supplier_id')
            ->selectMax('receivings.receiving_time', 'latest_receiving_time')
            ->selectMax('receivings.receiving_id', 'latest_receiving_id')
            ->join('suppliers', 'suppliers.person_id = receivings.supplier_id')
            ->where('suppliers.deleted', 0)
            ->groupBy('receivings.supplier_id')
            ->orderBy('latest_receiving_time', 'DESC')
            ->orderBy('latest_receiving_id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_values(array_map(static fn (array $row): int => (int) $row['supplier_id'], $rows));
    }

    /**
     * Returns a receiving row, including its saved pound total and exchange rate.
     */
    public function get_info(int $receiving_id): ResultInterface
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receiving_id);

        return $builder->get();
    }

    public function get_receiving_by_reference(string $reference): ResultInterface
    {
        $builder = $this->db->table('receivings');
        $builder->where('reference', $reference);

        return $builder->get();
    }

    /**
     * Returns the ID of the receiving that a typed number names: "RECV 12" by its ID, and any other text by its exact reference.
     * "KIT 12" is an item kit, never a receiving.
     */
    public function get_id_by_number(string $number): ?int
    {
        if ($number === '') {
            return null;
        }

        if (preg_match('/^RECV ([0-9]+)$/D', $number, $matches) === 1) {
            $receiving_id = (int) $matches[1];

            return $this->exists($receiving_id) ? $receiving_id : null;
        }

        if (preg_match('/^KIT [0-9]+$/D', $number) === 1) {
            return null;
        }

        $receiving = $this->get_receiving_by_reference($number)->getRowArray();

        return $receiving === null ? null : (int) $receiving['receiving_id'];
    }

    public function exists(int $receiving_id): bool
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receiving_id);

        return $builder->get()->getNumRows() == 1;
    }

    public function update($receiving_id = null, $receiving_data = null): bool
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receiving_id);

        return $builder->update($receiving_data);
    }

    /**
     * Saves receiving lines, the VAT-price rule, shop box costs, free units, VAT, currency, stock changes, and the paid unit cost.
     * The pound total and exchange rate are stored as shown when the receiving was entered.
     *
     * @throws ReflectionException
     */
    public function save_value(array $items, ?int $supplier_id, int $employee_id, string $comment, string $reference, ?string $payment_type, int $receiving_id = NEW_ENTRY, ?int $lbp_total = null, ?float $lbp_exchange_rate = null, ?string $currency = null, bool $is_requisition = false, bool $is_return = false): int    // TODO: $receiving_id gets overwritten before it's evaluated. It doesn't make sense to pass this here.
    {
        $attribute     = model(Attribute::class);
        $inventory     = model('Inventory');
        $item          = model(Item::class);
        $item_quantity = model(Item_quantity::class);
        $receiving_lib = new Receiving_lib();
        $shop_layout   = Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';

        if (count($items) == 0) {
            return -1;    // TODO: Replace -1 with a constant
        }

        $receivings_data = [
            'receiving_time'    => date('Y-m-d H:i:s'),
            'supplier_id'       => $supplier_id,
            'employee_id'       => $employee_id,
            'payment_type'      => $payment_type === null ? null : stored_payment_type($payment_type),
            'comment'           => $comment,
            'reference'         => $reference,
            'lbp_total'         => $lbp_total,
            'lbp_exchange_rate' => $lbp_exchange_rate,
            'currency'          => $currency,
        ];

        try {
            // Run these queries as a transaction, we want to make sure we do all or nothing
            $item_quantity->begin_stock_transaction();

            // Lock all items before inserting receiving lines so FK locks cannot deadlock with sales.
            $locked_items = $item->lock_items(array_column($items, 'item_id'));
            if ($locked_items === false || count($locked_items) !== count(array_unique(array_column($items, 'item_id')))) {
                $this->db->transRollback();

                return -1;
            }

            $builder = $this->db->table('receivings');
            $builder->insert($receivings_data);
            $receiving_id = $this->db->insertID();

            $builder = $this->db->table('receivings_items');

            foreach ($items as $line => $item_data) {
                $current_item = $item->lock_items([(int) $item_data['item_id']]);
                if ($current_item === false || ! isset($current_item[(int) $item_data['item_id']])) {
                    $this->db->transRollback();

                    return -1;
                }

                $config        = config(OSPOS::class)->settings;
                $cur_item_info = $current_item[(int) $item_data['item_id']];
                if ($supplier_id !== null && ! $is_requisition && ! $is_return
                    && (int) ($cur_item_info->supplier_id ?? 0) !== $supplier_id
                    && ! $item->set_supplier_for_receiving((int) $item_data['item_id'], $supplier_id, $employee_id)
                ) {
                    $this->db->transRollback();

                    return -1;
                }
                $amounts = $receiving_lib->get_item_amounts(
                    (float) $item_data['quantity'],
                    (float) $item_data['price'],
                    (float) $item_data['discount'],
                    $item_data['discount_type'],
                    (float) $item_data['receiving_quantity'],
                    (float) ($item_data['free_quantity'] ?? 0),
                    (float) ($item_data['vat_rate'] ?? 0),
                    isset($item_data['pack_price']) ? (float) $item_data['pack_price'] : null,
                    ! $is_requisition && ! empty($item_data['price_includes_vat'] ?? false),
                );
                $net_amount = $amounts['net'];
                $vat_amount = $amounts['vat'];

                $receivings_items_data = [
                    'receiving_id'       => $receiving_id,
                    'item_id'            => $item_data['item_id'],
                    'line'               => $item_data['line'],
                    'description'        => $item_data['description'],
                    'serialnumber'       => $item_data['serialnumber'],
                    'quantity_purchased' => $item_data['quantity'],
                    'receiving_quantity' => $item_data['receiving_quantity'],
                    'pack_price'         => $item_data['pack_price'] ?? null,
                    'pack_unit'          => $item_data['pack_unit'] ?? null,
                    'discount'           => $item_data['discount'],
                    'discount_type'      => $item_data['discount_type'],
                    'item_cost_price'    => $cur_item_info->cost_price,
                    'item_unit_price'    => $item_data['price'],
                    'item_location'      => $item_data['item_location'],
                    'free_quantity'      => $is_requisition ? 0 : ($item_data['free_quantity'] ?? 0),
                    'vat_rate'           => $is_requisition ? 0 : ($item_data['vat_rate'] ?? 0),
                    'vat_amount'         => $is_requisition ? 0 : $vat_amount,
                    'price_includes_vat' => $is_requisition ? 0 : (int) ! empty($item_data['price_includes_vat'] ?? false),
                ];

                $builder->insert($receivings_items_data);

                if ($shop_layout && ! $is_requisition && ! $is_return && in_array(($item_data['pack_unit'] ?? null), ['olba', 'box'], true)
                    && (float) ($item_data['receiving_quantity'] ?? 0) > 1
                ) {
                    $pack_cost = array_key_exists('pack_price', $item_data) && $item_data['pack_price'] !== null
                        ? (float) $item_data['pack_price']
                        : round((float) $item_data['price'] * (float) $item_data['receiving_quantity'], 2, PHP_ROUND_HALF_UP);
                    $old_box_values = $item->get_item_audit_snapshot((int) $item_data['item_id']);
                    $box_cost_saved = model(Item_box::class)->save_received_cost((int) $item_data['item_id'], (string) $item_data['pack_unit'], (float) $item_data['receiving_quantity'], $pack_cost, ! empty($item_data['box_cost_typed']));
                    if ($old_box_values === null || ! $box_cost_saved
                                                 || ! $item->audit_item_change($old_box_values, (int) $item_data['item_id'], 'edit', $employee_id)
                    ) {
                        $this->db->transRollback();

                        return -1;
                    }
                }

                $items_received = $item_data['receiving_quantity'] != 0 ? $item_data['quantity'] * $item_data['receiving_quantity'] : $item_data['quantity'];

                // Update cost price from the amount actually paid, spread over all received units.
                $cost_amount = $net_amount;
                if (! empty($config['receiving_cost_includes_vat'] ?? false)) {
                    $cost_amount = bcadd($cost_amount, $vat_amount, 8);
                }
                $all_units = (float) $item_data['quantity'] * (float) $item_data['receiving_quantity'];
                if ((float) $item_data['receiving_quantity'] == 0) {
                    $all_units = (float) $item_data['quantity'];
                }
                $paid_unit_cost = $all_units == 0 ? 0 : (float) $cost_amount / $all_units;
                // Costs below a hundredth of a cent would be written as 1.0E-5, which BCMath refuses.
                $paid_unit_cost         = abs($paid_unit_cost) < 0.0001 ? 0.0 : round($paid_unit_cost, 8);
                $rounded_paid_unit_cost = round($paid_unit_cost, 2, PHP_ROUND_HALF_UP);
                $old_cost               = round((float) $cur_item_info->cost_price, 2, PHP_ROUND_HALF_UP);
                // A discount larger than the line must not save a negative wholesale price.
                if (! $is_requisition && $paid_unit_cost >= 0 && $old_cost != $rounded_paid_unit_cost && ! empty($config['receiving_calculate_average_price'] ?? false)) {
                    if (! $item->change_cost_price($item_data['item_id'], $items_received, $paid_unit_cost)) {
                        $this->db->transRollback();

                        return -1;
                    }
                }

                // Update stock quantity
                if (! $item_quantity->change_quantity($item_data['item_id'], $item_data['item_location'], $items_received)) {
                    $this->db->transRollback();

                    return -1;
                }

                $recv_remarks = 'RECV ' . $receiving_id;
                $inv_data     = [
                    'trans_date'      => date('Y-m-d H:i:s'),
                    'trans_items'     => $item_data['item_id'],
                    'trans_user'      => $employee_id,
                    'trans_location'  => $item_data['item_location'],
                    'trans_comment'   => $recv_remarks,
                    'trans_inventory' => $items_received,
                ];

                $inventory->insert($inv_data, false);
                $attribute->copy_attribute_links($item_data['item_id'], 'receiving_id', $receiving_id);
            }

            $audited = $this->db->transStatus() && $this->write_audit('finish', $receiving_id, $employee_id, null, $this->snapshot($receiving_id));

            return $this->end_transaction($audited) ? $receiving_id : -1;
        } catch (Throwable $exception) {
            log_message('error', 'Receiving save failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return -1;
        }
    }

    /**
     * @throws ReflectionException
     */
    public function delete_list(array $receiving_ids, int $employee_id, bool $update_inventory = true): bool
    {
        try {
            $success = true;

            sort($receiving_ids, SORT_NUMERIC);

            // Start a transaction to assure data integrity
            model(Item_quantity::class)->begin_stock_transaction();

            // One transaction deletes the whole list, so take all of its locks up front: receivings first, then items.
            if ($receiving_ids !== []) {
                $this->db->query('SELECT `receiving_id` FROM `' . $this->db->prefixTable('receivings') . '` WHERE `receiving_id` IN ? ORDER BY `receiving_id` ASC FOR UPDATE', [array_map('intval', $receiving_ids)]);
                $lines = $this->db->table('receivings_items')->select('item_id')->whereIn('receiving_id', $receiving_ids)->get()->getResultArray();
                if (model(Item::class)->lock_items(array_column($lines, 'item_id')) === false) {
                    return $this->end_transaction(false);
                }
            }

            foreach ($receiving_ids as $receiving_id) {
                $success &= $this->delete_value($receiving_id, $employee_id, $update_inventory);
            }

            // Execute transaction
            return $this->end_transaction((bool) $success);
        } catch (Throwable $exception) {
            log_message('error', 'Receiving list delete failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return false;
        }
    }

    /**
     * @throws ReflectionException
     */
    public function delete_value(int $receiving_id, int $employee_id, bool $update_inventory = true): bool
    {
        try {
            // Start a transaction to assure data integrity
            model(Item_quantity::class)->begin_stock_transaction();

            // Lock the receiving before any item rows, so two PCs cannot both take its stock back.
            $receivings_table = $this->db->prefixTable('receivings');
            $receiving        = $this->db->query('SELECT `receiving_id` FROM `' . $receivings_table . '` WHERE `receiving_id` = ? FOR UPDATE', [$receiving_id]);

            if ($receiving === false) {
                return $this->end_transaction(false);
            }

            if ($receiving->getNumRows() === 0) {
                return $this->end_transaction(true);
            }

            $lines_table = $this->db->prefixTable('receivings_items');
            $lines_query = $this->db->query('SELECT * FROM `' . $lines_table . '` WHERE `receiving_id` = ? ORDER BY `item_id` ASC, `item_location` ASC, `line` ASC', [$receiving_id]);

            if ($lines_query === false) {
                return $this->end_transaction(false);
            }

            $items = $lines_query->getResultArray();

            if ($update_inventory) {
                $item         = model(Item::class);
                $locked_items = $item->lock_items(array_column($items, 'item_id'));

                if ($locked_items === false || count($locked_items) !== count(array_unique(array_column($items, 'item_id')))) {
                    return $this->end_transaction(false);
                }
            }

            // Read everything the audit line keeps before the rows are gone; the locking reads above protect it.
            $snapshot = $this->snapshot($receiving_id);

            if ($update_inventory) {
                // TODO: defect, not all item deletions will be undone? get array with all the items involved in the sale to update the inventory tracking
                $inventory     = model('Inventory');
                $item_quantity = model(Item_quantity::class);

                foreach ($items as $item) {
                    if (! isset($locked_items[(int) $item['item_id']])) {
                        continue;
                    }

                    // Create query to update inventory tracking
                    $inv_data = [
                        'trans_date'      => date('Y-m-d H:i:s'),
                        'trans_items'     => $item['item_id'],
                        'trans_user'      => $employee_id,
                        'trans_comment'   => 'Deleting receiving ' . $receiving_id,
                        'trans_location'  => $item['item_location'],
                        'trans_inventory' => $item['quantity_purchased'] * (-$item['receiving_quantity']),
                    ];
                    // Update inventory
                    if ($inventory->insert($inv_data, false) === false) {
                        return $this->end_transaction(false);
                    }

                    // Update quantities
                    if (! $item_quantity->change_quantity($item['item_id'], $item['item_location'], $item['quantity_purchased'] * (-$item['receiving_quantity']))) {
                        return $this->end_transaction(false);
                    }
                }
            }

            // Delete all items
            $builder = $this->db->table('receivings_items');
            $builder->delete(['receiving_id' => $receiving_id]);

            // Delete sale itself
            $builder = $this->db->table('receivings');
            $builder->delete(['receiving_id' => $receiving_id]);

            $audited = $snapshot === null || $this->write_audit('delete', $receiving_id, $employee_id, $snapshot, null);

            // Execute transaction
            return $this->end_transaction($audited);
        } catch (Throwable $exception) {
            log_message('error', 'Receiving delete failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return false;
        }
    }

    /**
     * Updates the fields of the edit window and writes the audit line in the same transaction.
     * Writes no audit line when nothing changed.
     */
    public function update_with_audit(int $receiving_id, array $receiving_data, int $logged_in_employee_id): bool
    {
        $this->db->transStart();

        $old_snapshot = $this->snapshot($receiving_id, true);
        if ($old_snapshot === null) {
            return $this->end_transaction(false);
        }

        model('Inventory')->update('RECV ' . $receiving_id, ['trans_date' => $receiving_data['receiving_time']]);
        $this->update($receiving_id, $receiving_data);
        if (! $this->db->transStatus()) {
            return $this->end_transaction(false);
        }

        $old_values = $this->receiving_edit_values($old_snapshot);
        $new_values = $this->receiving_edit_values($this->snapshot($receiving_id));

        return $this->end_transaction(
            $old_values === $new_values || $this->write_audit('edit', $receiving_id, $logged_in_employee_id, $old_values, $new_values),
        );
    }

    /**
     * Writes one receiving audit line inside the open transaction.
     */
    private function write_audit(string $action, int $receiving_id, int $employee_id, ?array $old_values, ?array $new_values): bool
    {
        return (new Audit_log($this->db))->insert([
            'employee_id' => $employee_id,
            'action'      => $action,
            'record_type' => 'receiving',
            'record_id'   => $receiving_id,
            'old_values'  => $old_values,
            'new_values'  => $new_values,
        ]);
    }

    /**
     * Commits the open transaction, or rolls it back when a step or a query failed.
     */
    private function end_transaction(bool $success): bool
    {
        if (! $success) {
            $this->db->transRollback();

            return false;
        }

        return $this->db->transComplete() && $this->db->transStatus();
    }

    /**
     * Reads a receiving and its saved lines into an audit snapshot.
     */
    private function snapshot(int $receiving_id, bool $lock = false): ?array
    {
        if ($lock) {
            $receivings_table = $this->db->prefixTable('receivings');
            $locked_row       = $this->db->query('SELECT `receiving_id` FROM `' . $receivings_table . '` WHERE `receiving_id` = ? FOR UPDATE', [$receiving_id]);
            if ($locked_row === false || $locked_row->getNumRows() === 0) {
                return null;
            }
        }

        $receiving = $this->db->table('receivings')
            ->select('receivings.receiving_time, receivings.employee_id, CONCAT(employee.first_name, " ", employee.last_name) AS employee_name, receivings.supplier_id, merchant.company_name AS merchant_name, receivings.payment_type, receivings.comment, receivings.reference, receivings.currency, receivings.lbp_total, receivings.lbp_exchange_rate')
            ->join('people AS employee', 'employee.person_id = receivings.employee_id', 'left')
            ->join('suppliers AS merchant', 'merchant.person_id = receivings.supplier_id', 'left')
            ->where('receivings.receiving_id', $receiving_id)
            ->get()
            ->getRowArray();

        if ($receiving === null) {
            return null;
        }

        $lines = $this->db->table('receivings_items')
            ->select('receivings_items.item_id, items.name AS item_name, items.item_number, receivings_items.item_location AS location_id, stock_locations.location_name, receivings_items.quantity_purchased, receivings_items.receiving_quantity, receivings_items.pack_price, receivings_items.pack_unit, receivings_items.free_quantity, receivings_items.item_unit_price, receivings_items.item_cost_price, receivings_items.discount, receivings_items.discount_type, receivings_items.vat_rate, receivings_items.vat_amount, receivings_items.price_includes_vat, receivings_items.description, receivings_items.serialnumber')
            ->join('items', 'items.item_id = receivings_items.item_id', 'left')
            ->join('stock_locations', 'stock_locations.location_id = receivings_items.item_location', 'left')
            ->where('receivings_items.receiving_id', $receiving_id)
            ->orderBy('receivings_items.line', 'asc')
            ->get()
            ->getResultArray();
        $receiving_lib  = new Receiving_lib();
        $subtotal       = '0';
        $vat            = '0';
        $total          = '0';
        $snapshot_lines = [];

        foreach ($lines as $line) {
            $amounts = $receiving_lib->get_item_amounts(
                (float) $line['quantity_purchased'],
                (float) $line['item_unit_price'],
                (float) $line['discount'],
                $line['discount_type'] === null ? null : (int) $line['discount_type'],
                (float) $line['receiving_quantity'],
                (float) ($line['free_quantity'] ?? 0),
                (float) ($line['vat_rate'] ?? 0),
                isset($line['pack_price']) ? (float) $line['pack_price'] : null,
                ! empty($line['price_includes_vat']),
            );
            $line_vat         = (string) ($line['vat_amount'] ?? '0');
            $line_total       = ! empty($line['price_includes_vat']) ? $amounts['total'] : bcadd($amounts['net'], $line_vat, 8);
            $line_subtotal    = bcsub($line_total, $line_vat, 8);
            $subtotal         = bcadd($subtotal, $line_subtotal, 8);
            $vat              = bcadd($vat, $line_vat, 8);
            $total            = bcadd($total, $line_total, 8);
            $snapshot_lines[] = [
                'item_id'            => (int) $line['item_id'],
                'item_name'          => html_entity_decode((string) ($line['item_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'item_number'        => $line['item_number'],
                'location_id'        => (int) $line['location_id'],
                'location_name'      => $line['location_name'],
                'quantity'           => $line['quantity_purchased'],
                'pack_size'          => $line['receiving_quantity'],
                'pack_price'         => $line['pack_price'],
                'pack_unit'          => $line['pack_unit'],
                'free_quantity'      => $line['free_quantity'] ?? 0,
                'price'              => $line['item_unit_price'],
                'cost'               => $line['item_cost_price'],
                'discount'           => $line['discount'],
                'discount_type'      => $line['discount_type'],
                'vat_rate'           => $line['vat_rate'] ?? 0,
                'vat_amount'         => $line_vat,
                'price_includes_vat' => (int) ! empty($line['price_includes_vat']),
                'line_total'         => $line_total,
                'description'        => $line['description'],
                'serial_number'      => $line['serialnumber'],
            ];
        }

        return [
            'receiving' => [
                'receiving_time' => $receiving['receiving_time'],
                'employee'       => [
                    'id'   => (int) $receiving['employee_id'],
                    'name' => html_entity_decode((string) ($receiving['employee_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                ],
                'merchant' => [
                    'id'   => $receiving['supplier_id'] === null ? null : (int) $receiving['supplier_id'],
                    'name' => $receiving['merchant_name'] === null ? null : html_entity_decode((string) $receiving['merchant_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                ],
                'payment_type'      => $receiving['payment_type'] === null ? null : stored_payment_type((string) $receiving['payment_type']),
                'comment'           => $receiving['comment'],
                'reference'         => $receiving['reference'] === '' ? null : $receiving['reference'],
                'currency'          => $receiving['currency'],
                'lbp_total'         => $receiving['lbp_total'],
                'lbp_exchange_rate' => $receiving['lbp_exchange_rate'],
            ],
            'subtotal' => $subtotal,
            'vat'      => $vat,
            'total'    => $total,
            'lines'    => $snapshot_lines,
        ];
    }

    /**
     * Reads a receiving audit snapshot for the hand-run VAT correction.
     */
    public function snapshot_for_vat_correction(int $receiving_id): ?array
    {
        return $this->snapshot($receiving_id);
    }

    /**
     * Writes the VAT correction as a receiving edit with its changed line and total values.
     */
    public function write_vat_correction_audit(int $receiving_id, int $employee_id, array $old_snapshot): bool
    {
        $new_snapshot = $this->snapshot($receiving_id);
        if ($new_snapshot === null) {
            return false;
        }
        $line_query = $this->db->table('receivings_items')
            ->select('line')
            ->where('receiving_id', $receiving_id)
            ->orderBy('line', 'asc')
            ->get();
        if ($line_query === false) {
            return false;
        }
        $line_numbers = array_map(static fn (array $line): int => (int) $line['line'], $line_query->getResultArray());
        if (count($line_numbers) !== count($new_snapshot['lines'])) {
            return false;
        }

        $old_values                     = $this->receiving_edit_values($old_snapshot);
        $new_values                     = $this->receiving_edit_values($new_snapshot);
        $old_values['total']            = $old_snapshot['total'];
        $new_values['total']            = $new_snapshot['total'];
        $old_values['lbp_total']        = $old_snapshot['receiving']['lbp_total'];
        $new_values['lbp_total']        = $new_snapshot['receiving']['lbp_total'];
        $old_values['lines']            = $this->vat_correction_audit_lines($old_snapshot, $new_snapshot, $line_numbers, false);
        $new_values['lines']            = $this->vat_correction_audit_lines($old_snapshot, $new_snapshot, $line_numbers, true);
        $new_values['vat_recalculated'] = true;

        return $this->write_audit('edit', $receiving_id, $employee_id, $old_values, $new_values);
    }

    /**
     * Returns only the receiving lines changed by the VAT correction for the audit entry.
     */
    private function vat_correction_audit_lines(array $old_snapshot, array $new_snapshot, array $line_numbers, bool $new_values): array
    {
        $lines = [];

        foreach ($new_snapshot['lines'] as $index => $new_line) {
            $old_line = $old_snapshot['lines'][$index] ?? null;
            if ($old_line === null || (int) $old_line['price_includes_vat'] === (int) $new_line['price_includes_vat']) {
                continue;
            }
            $line    = $new_values ? $new_line : $old_line;
            $lines[] = [
                'line'               => $line_numbers[$index],
                'quantity'           => $line['quantity'],
                'name'               => $line['item_name'] === '' ? 'Item ' . $line['item_id'] : $line['item_name'],
                'price'              => $line['pack_price'] ?? $line['price'],
                'pack_unit'          => $line['pack_unit'],
                'free_quantity'      => $line['free_quantity'],
                'discount'           => $line['discount'],
                'discount_type'      => $line['discount_type'],
                'total'              => $line['line_total'],
                'vat_amount'         => $line['vat_amount'],
                'price_includes_vat' => (int) $line['price_includes_vat'] === 1,
            ];
        }

        return $lines;
    }

    /**
     * Selects every editable field for a receiving edit audit line.
     */
    private function receiving_edit_values(array $snapshot): array
    {
        $receiving = $snapshot['receiving'];

        return [
            'receiving_time' => $receiving['receiving_time'],
            'employee'       => $receiving['employee'],
            'merchant'       => $receiving['merchant'],
            'comment'        => $receiving['comment'],
            'reference'      => $receiving['reference'],
        ];
    }

    public function get_receiving_items(int $receiving_id): ResultInterface
    {
        $builder = $this->db->table('receivings_items');
        $builder->where('receiving_id', $receiving_id);

        return $builder->get();
    }

    /**
     * Tells whether the signed-in employee can open a saved delivery with the same location rule as the Return scan.
     * Every line at an existing stock location needs access to that location. A line at a deleted location does not block.
     */
    public function can_open_saved(int $receiving_id): bool
    {
        $stock_location = model(Stock_location::class);
        $existing       = array_map('intval', array_column($stock_location->get_all()->getResultArray(), 'location_id'));
        $used           = array_map('intval', array_column($this->get_receiving_items($receiving_id)->getResultArray(), 'item_location'));

        foreach (array_intersect($existing, $used) as $location_id) {
            if (! $stock_location->is_allowed_location($location_id, 'receivings')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gets receiving form options with Cash first as the default and External last.
     */
    public function get_payment_options(): array
    {
        return get_fixed_payment_options([
            'Sales.cash'     => FIXED_SALE_PAYMENT_TYPES['Sales.cash'],
            'Sales.check'    => FIXED_SALE_PAYMENT_TYPES['Sales.check'],
            'Sales.debit'    => FIXED_SALE_PAYMENT_TYPES['Sales.debit'],
            'Sales.credit'   => FIXED_SALE_PAYMENT_TYPES['Sales.credit'],
            'Sales.due'      => FIXED_SALE_PAYMENT_TYPES['Sales.due'],
            'Sales.external' => FIXED_SALE_PAYMENT_TYPES['Sales.external'],
        ]);
    }

    /**
     * Creates the report table with each line's saved VAT basis, total, cost, and receiving currency.
     * Each receiving's saved pound total is kept for the footer.
     */
    public function create_temp_table(array $inputs): void
    {
        $config    = config(OSPOS::class)->settings;
        $db_prefix = $this->db->getPrefix();

        if (array_key_exists('receiving_ids', $inputs)) {
            $receiving_ids = array_values(array_unique(array_map('intval', $inputs['receiving_ids'])));
            $where         = $receiving_ids === []
                ? '1 = 0'
                : 'receivings_items.receiving_id IN (' . implode(',', $receiving_ids) . ')';
            if (isset($inputs['last_receiving_id'])) {
                $where .= ' AND receivings_items.receiving_id <= ' . (int) $inputs['last_receiving_id'];
            }
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable('receivings_items_temp'));
        } elseif (empty($inputs['receiving_id'])) {
            $where = empty($config['date_or_time_format'])
                ? 'DATE(`receiving_time`) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date'])
                : 'receiving_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
            if (isset($inputs['last_receiving_id'])) {
                $where .= ' AND receivings_items.receiving_id <= ' . (int) $inputs['last_receiving_id'];
            }
        } else {
            $where = 'receivings_items.receiving_id = ' . $this->db->escape($inputs['receiving_id']);
        }

        $supplier_id       = null;
        $supplier_id_input = $inputs['supplier_id'] ?? 'all';
        if ((is_string($supplier_id_input) || is_int($supplier_id_input))
            && preg_match('/^[0-9]+$/D', (string) $supplier_id_input)
        ) {
            $parsed_supplier_id = filter_var(ltrim((string) $supplier_id_input, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $supplier_id        = $parsed_supplier_id === false ? null : (int) $parsed_supplier_id;
        }

        $builder      = $this->db->table('receivings_items');
        $gross_amount = 'COALESCE(`pack_price`, `item_unit_price` * `' . $db_prefix . 'receivings_items`.`receiving_quantity`) * (`quantity_purchased` - `free_quantity`)';
        $net_amount   = 'CASE WHEN `' . $db_prefix . 'receivings_items`.`discount_type` = ' . PERCENT
            . ' THEN ' . $gross_amount . ' - (' . $gross_amount . ') * `discount` / 100'
            . ' ELSE ' . $gross_amount . ' - `discount` END';
        $subtotal_amount = 'CASE WHEN `' . $db_prefix . 'receivings_items`.`price_includes_vat` = 1'
            . ' THEN (' . $net_amount . ') - `vat_amount` ELSE ' . $net_amount . ' END';
        $total_amount = 'CASE WHEN `' . $db_prefix . 'receivings_items`.`price_includes_vat` = 1'
            . ' THEN ' . $net_amount . ' ELSE (' . $net_amount . ') + `vat_amount` END';
        $cost_vat_divisor = '(CASE WHEN `' . $db_prefix . 'receivings_items`.`price_includes_vat` = 1 THEN 1 + `vat_rate` / 100 ELSE 1 END)';
        $builder->select([
            'MAX(DATE(`receiving_time`)) AS receiving_date',
            'MAX(`receiving_time`) AS receiving_time',
            'receivings_items.receiving_id AS receiving_id',
            'MAX(`comment`) AS comment',
            'MAX(`item_location`) AS item_location',
            'MAX(`reference`) AS reference',
            'MAX(`payment_type`) AS payment_type',
            'MAX(`employee_id`) AS employee_id',
            'items.item_id AS item_id',
            'MAX(`' . $db_prefix . 'receivings`.`supplier_id`) AS supplier_id',
            'MAX(`' . $db_prefix . 'receivings`.`lbp_total`) AS lbp_total',
            'MAX(`' . $db_prefix . 'receivings`.`currency`) AS currency',
            'MAX(`quantity_purchased`) AS quantity_purchased',
            'MAX(`' . $db_prefix . 'receivings_items`.`receiving_quantity`) AS item_receiving_quantity',
            'MAX(`' . $db_prefix . 'receivings_items`.`pack_price`) AS pack_price',
            'MAX(`' . $db_prefix . 'receivings_items`.`pack_unit`) AS pack_unit',
            'MAX(`item_cost_price`) AS item_cost_price',
            'MAX(`item_unit_price`) AS item_unit_price',
            'MAX(`discount`) AS discount',
            'MAX(`discount_type`) AS discount_type',
            'MAX(`free_quantity`) AS free_quantity',
            'MAX(`vat_rate`) AS vat_rate',
            'MAX(`' . $db_prefix . 'receivings_items`.`price_includes_vat`) AS price_includes_vat',
            'receivings_items.line AS line',
            'MAX(`serialnumber`) AS serialnumber',
            'MAX(`' . $db_prefix . 'receivings_items`.`description`) AS description',
            'MAX(' . $subtotal_amount . ') AS subtotal',
            'MAX(' . $total_amount . ') AS total',
            'MAX(`vat_amount`) AS vat_amount',
            'MAX((' . $subtotal_amount . ') - (CASE WHEN `pack_unit` IS NOT NULL THEN `item_cost_price` * `quantity_purchased` * `' . $db_prefix . 'receivings_items`.`receiving_quantity` ELSE `item_cost_price` * `quantity_purchased` END) / ' . $cost_vat_divisor . ') AS profit',
            'MAX(`item_cost_price` * `quantity_purchased` * `' . $db_prefix . 'receivings_items`.`receiving_quantity` / ' . $cost_vat_divisor . ') AS cost',
        ]);
        $builder->join('receivings', 'receivings_items.receiving_id = receivings.receiving_id', 'inner');
        $builder->join('items', 'receivings_items.item_id = items.item_id', 'inner');
        $builder->where($where);
        if ($supplier_id !== null) {
            $builder->where('receivings.supplier_id', $supplier_id);
        }
        $builder->groupBy(['receivings_items.receiving_id', 'items.item_id', 'receivings_items.line']);
        $selectQuery = $builder->getCompiledSelect();

        // QueryBuilder does not support creating temporary tables.
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('receivings_items_temp') .
            ' (INDEX(receiving_date), INDEX(receiving_time), INDEX(receiving_id)) AS (' . $selectQuery . ')';

        $this->db->query($sql);
    }
}
