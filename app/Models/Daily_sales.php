<?php

namespace App\Models;

use App\Models\Reports\Sales_snapshot;
use CodeIgniter\Model;
use Config\OSPOS;
use DateTimeImmutable;

/**
 * Reads the signed-in employee's completed sales for one day.
 */
class Daily_sales extends Model
{
    /**
     * Returns one page of an employee's completed sales, with search applied across the whole period.
     *
     * @return array{total: int, page: int, pages: int, sales: list<array{sale_id: int, sale_time: string, total: float, lbp_total: int|null, payment_type: string, return_of: list<int>}>}
     */
    public function getPage(DateTimeImmutable $start, DateTimeImmutable $end, int $employee_id, string $search, int $page, int $per_page): array
    {
        $per_page  = max(1, $per_page);
        $search    = trim($search);
        $settings  = config(OSPOS::class)->settings;
        $hadMode   = array_key_exists('date_or_time_format', $settings);
        $savedMode = $settings['date_or_time_format'] ?? null;

        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot                                             = model(Sales_snapshot::class);

        try {
            // An earlier report on this connection can leave these tables behind with another employee's sales.
            $this->dropSearchTables();
            $snapshot->take($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $employee_id);
            $filters = [
                'sale_type'         => 'all',
                'location_id'       => 'all',
                'start_date'        => $start->format('Y-m-d H:i:s'),
                'end_date'          => $end->format('Y-m-d H:i:s'),
                'only_cash'         => false,
                'only_due'          => false,
                'only_check'        => false,
                'selected_customer' => false,
                'only_creditcard'   => false,
                'only_invoices'     => false,
                'is_valid_receipt'  => false,
            ];

            $saleModel   = model(Sale::class);
            $itemIds     = $this->getItemMatches($search);
            $receiptId   = $this->getReceiptSearchId($search);
            $amount      = $this->getAmountSearchPrefix($search);
            $matchingIds = null;
            if ($amount !== null) {
                $allRows = $saleModel->search('', $filters, 0, 0, 'sales.sale_time', 'desc')->getResultArray();
                $allIds  = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['sale_id'], $allRows)));
                $pounds  = [];
                if ($allIds !== []) {
                    foreach ($this->db->table('sales')->select('sale_id, lbp_total')->whereIn('sale_id', $allIds)->get()->getResultArray() as $poundRow) {
                        $pounds[(int) $poundRow['sale_id']] = $poundRow['lbp_total'] === null ? null : (int) $poundRow['lbp_total'];
                    }
                }

                $matchingIds = [];

                foreach ($allRows as $row) {
                    $saleId = (int) $row['sale_id'];
                    if (($receiptId !== null && $saleId === $receiptId)
                        || isset($itemIds[$saleId])
                        || $this->saleMatchesAmount($row, $pounds[$saleId] ?? null, $amount)) {
                        $matchingIds[] = $saleId;
                    }
                }
            } elseif ($search !== '') {
                $matchingIds = array_values(array_unique(array_merge(
                    array_keys($itemIds),
                    $receiptId === null ? [] : [$receiptId],
                )));
            }

            $countQuery = $this->db->table('sales')->where('sale_status', COMPLETED);
            if ($matchingIds !== null) {
                if ($matchingIds === []) {
                    $countQuery->where('sale_id', 0);
                } else {
                    $countQuery->whereIn('sale_id', $matchingIds);
                }
            }
            $total = $countQuery->countAllResults();
            $pages = max(1, (int) ceil($total / $per_page));
            $page  = min(max(1, $page), $pages);

            $pageQuery = $this->db->table('sales')->select('sale_id')->where('sale_status', COMPLETED);
            if ($matchingIds !== null) {
                if ($matchingIds === []) {
                    $pageQuery->where('sale_id', 0);
                } else {
                    $pageQuery->whereIn('sale_id', $matchingIds);
                }
            }
            $pageIds = array_map(
                static fn (array $row): int => (int) $row['sale_id'],
                $pageQuery->orderBy('sale_time', 'desc')->orderBy('sale_id', 'desc')->limit($per_page, ($page - 1) * $per_page)->get()->getResultArray(),
            );

            $snapshot->takeSales($pageIds);
            $salePage = $saleModel->search('', $filters, 0, 0, 'sales.sale_time', 'desc')->getResultArray();
            usort($salePage, static fn (array $left, array $right): int => strcmp((string) $right['sale_time'], (string) $left['sale_time'])
                ?: ((int) $right['sale_id'] <=> (int) $left['sale_id']));

            return [
                'total' => $total,
                'page'  => $page,
                'pages' => $pages,
                'sales' => $this->formatPageRows($salePage),
            ];
        } finally {
            $this->dropSearchTables();
            $snapshot->drop();

            if ($hadMode) {
                config(OSPOS::class)->settings['date_or_time_format'] = $savedMode;
            } else {
                unset(config(OSPOS::class)->settings['date_or_time_format']);
            }
        }
    }

    /**
     * Removes the tax and payment tables that Sale::search() fills, so the next search reads the current sales.
     */
    private function dropSearchTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp'] as $table) {
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable($table));
        }
    }

    /**
     * Finds snapshot sale ids with an item name containing the literal search text.
     *
     * @return array<int, true> Matching sale ids.
     */
    private function getItemMatches(string $search): array
    {
        if ($search === '') {
            return [];
        }

        $rows = $this->db->table('sales_items AS sales_items')
            ->select('sales_items.sale_id')
            ->join('items AS items', 'items.item_id = sales_items.item_id')
            ->join('sales AS daily_sales', 'daily_sales.sale_id = sales_items.sale_id')
            ->where('daily_sales.sale_status', COMPLETED)
            ->like('items.name', $search, 'both')
            ->groupBy('sales_items.sale_id')
            ->get()
            ->getResultArray();
        $matches = [];

        foreach ($rows as $row) {
            $matches[(int) $row['sale_id']] = true;
        }

        return $matches;
    }

    /**
     * Reads the receipt id represented by a digits-only or POS-number search.
     */
    private function getReceiptSearchId(string $search): ?int
    {
        $digits = $this->toLatinDigits($search);
        if (preg_match('/\A(?:POS\s+)?([0-9]+)\z/i', $digits, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Normalizes a dollar or pound amount prefix from English or Arabic digits.
     */
    private function getAmountSearchPrefix(string $search): ?string
    {
        $search = str_replace(['٫', '٬', '$', ',', 'ل.ل'], ['.', '', '', '', ''], $this->toLatinDigits($search));
        $search = str_ireplace('LL', '', $search);
        $search = preg_replace('/\s+/u', '', $search) ?? '';
        $search = preg_replace('/\A[+\-−]/u', '', $search) ?? '';

        return preg_match('/\A(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $search) === 1 ? $search : null;
    }

    /**
     * Checks a sale's established dollar total or saved pound total against an amount prefix.
     *
     * @param array<string, mixed> $row Sale result produced by Sale::search().
     */
    private function saleMatchesAmount(array $row, ?int $lbpTotal, string $prefix): bool
    {
        $dollarTotal = number_format(abs((float) ($row['total'] ?? 0)), 2, '.', '');
        if (str_starts_with($dollarTotal, $prefix)) {
            return true;
        }

        return $lbpTotal !== null && str_starts_with((string) abs((int) $lbpTotal), $prefix);
    }

    /**
     * Converts both Arabic digit sets to Western digits and leaves out invisible text direction marks.
     */
    private function toLatinDigits(string $value): string
    {
        $value = preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? '';

        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    /**
     * Adds saved pound totals, payment labels, and original receipt numbers to the page's sales.
     *
     * @param list<array<string, mixed>> $sales Sale rows produced by Sale::search().
     *
     * @return list<array{sale_id: int, sale_time: string, total: float, lbp_total: int|null, payment_type: string, return_of: list<int>}>
     */
    private function formatPageRows(array $sales): array
    {
        if ($sales === []) {
            return [];
        }

        $saleIds = array_map(static fn (array $sale): int => (int) $sale['sale_id'], $sales);
        $pounds  = [];

        foreach ($this->db->table('sales')->select('sale_id, lbp_total')->whereIn('sale_id', $saleIds)->get()->getResultArray() as $row) {
            $pounds[(int) $row['sale_id']] = $row['lbp_total'] === null ? null : (int) $row['lbp_total'];
        }

        $paymentTypes = [];

        foreach ($this->db->table('sales_payments')->select('sale_id, payment_type, SUM(payment_amount - cash_refund) AS paid', false)->whereIn('sale_id', $saleIds)->where('cash_adjustment', 0)->groupBy(['sale_id', 'payment_type'])->get()->getResultArray() as $row) {
            $paymentTypes[(int) $row['sale_id']][(string) $row['payment_type']] = (string) $row['paid'];
        }

        $returnLinks = [];

        foreach ($this->db->table('sales_items')->select('sale_id, return_sale_id')->whereIn('sale_id', $saleIds)->where('return_sale_id IS NOT NULL', null, false)->groupBy(['sale_id', 'return_sale_id'])->get()->getResultArray() as $row) {
            $returnLinks[(int) $row['sale_id']][] = (int) $row['return_sale_id'];
        }

        $formatted = [];

        foreach ($sales as $sale) {
            $saleId  = (int) $sale['sale_id'];
            $types   = $paymentTypes[$saleId] ?? [];
            $payment = [];

            foreach ($types as $type => $paid) {
                $payment[] = localize_payment_type((string) $type) . (count($types) > 1 ? ' ' . $paid : '');
            }
            $formatted[] = [
                'sale_id'      => $saleId,
                'sale_time'    => (string) $sale['sale_time'],
                'total'        => (float) ($sale['total'] ?? 0),
                'lbp_total'    => $pounds[$saleId] ?? null,
                'payment_type' => implode(', ', $payment),
                'return_of'    => $returnLinks[$saleId] ?? [],
            ];
        }

        return $formatted;
    }
}
