<?php

namespace App\Models;

use App\Libraries\Sale_line;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Sales_totals;
use CodeIgniter\Model;
use Config\OSPOS;
use DateTimeImmutable;

/**
 * Reads the paged, employee-scoped sales shown by the Show sales report.
 */
class Show_sales extends Model
{
    /**
     * Returns the latest saved sale edit or deletion audit id used to invalidate cached totals.
     */
    public function getLastSaleChange(): int
    {
        $row = $this->db->table('audit_log')
            ->selectMax('audit_id')
            ->where('record_type', 'sale')
            ->whereIn('action', ['edit', 'delete'])
            ->get()
            ->getRowArray();

        return (int) ($row['audit_id'] ?? 0);
    }

    /**
     * Holds a timestamp-bounded sales snapshot for the period read that follows.
     */
    public function holdSnapshot(DateTimeImmutable $start, DateTimeImmutable $end, ?int $employeeId = null): void
    {
        $settings                                             = config(OSPOS::class)->settings;
        $hadMode                                              = array_key_exists('date_or_time_format', $settings);
        $savedMode                                            = $settings['date_or_time_format'] ?? null;
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';

        try {
            model(Sales_snapshot::class)->hold($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $employeeId);
        } finally {
            if ($hadMode) {
                config(OSPOS::class)->settings['date_or_time_format'] = $savedMode;
            } else {
                unset(config(OSPOS::class)->settings['date_or_time_format']);
            }
        }
    }

    /**
     * Lists employees with completed sales in the selected period, including deleted employees with matching sales.
     *
     * @return list<array{id: int, name: string, username: string|null, deleted: bool, label: string}> User options for the period.
     */
    public function getUsers(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $rows = $this->db->table('sales AS sales')
            ->select('sales.employee_id AS id, CONCAT_WS(" ", seller.first_name, seller.last_name) AS name, seller_account.username, MAX(COALESCE(seller_account.deleted, 0)) AS deleted')
            ->join('employees AS seller_account', 'seller_account.person_id = sales.employee_id', 'left')
            ->join('people AS seller', 'seller.person_id = sales.employee_id', 'left')
            ->where('sales.sale_status', COMPLETED)
            ->where('sales.employee_id IS NOT NULL', null, false)
            ->where($this->getDateCondition('sales.sale_time', $start, $end), null, false)
            ->groupBy(['sales.employee_id', 'seller.first_name', 'seller.last_name', 'seller_account.username'])
            ->orderBy('name', 'asc')
            ->orderBy('seller_account.username', 'asc')
            ->get()
            ->getResultArray();

        $nameCounts = [];

        foreach ($rows as $row) {
            $name             = trim(html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $key              = mb_strtolower($name);
            $nameCounts[$key] = ($nameCounts[$key] ?? 0) + 1;
        }

        $users = [];

        foreach ($rows as $row) {
            $name     = trim(html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $username = trim(html_entity_decode((string) ($row['username'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $deleted  = (bool) $row['deleted'];
            $label    = $name === '' ? (string) $row['id'] : $name;
            if (($nameCounts[mb_strtolower($name)] ?? 0) > 1 && $username !== '') {
                $label .= ' (' . $username . ')';
            }
            if ($deleted) {
                $label .= ' ' . lang('Sales.show_sales_deleted');
            }

            $users[] = [
                'id'       => (int) $row['id'],
                'name'     => $name,
                'username' => $username === '' ? null : $username,
                'deleted'  => $deleted,
                'label'    => $label,
            ];
        }

        return $users;
    }

    /**
     * Returns a saved employee name for a period where that employee has no sales.
     *
     * @return array{id: int, name: string, username: string|null, deleted: bool, label: string} Employee label and status.
     */
    public function getUser(int $employeeId): array
    {
        $row = $this->db->table('employees AS seller_account')
            ->select('seller_account.person_id AS id, CONCAT_WS(" ", seller.first_name, seller.last_name) AS name, seller_account.username, COALESCE(seller_account.deleted, 0) AS deleted')
            ->join('people AS seller', 'seller.person_id = seller_account.person_id', 'left')
            ->where('seller_account.person_id', $employeeId)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return ['id' => $employeeId, 'name' => '', 'username' => null, 'deleted' => true, 'label' => (string) $employeeId];
        }

        $name     = trim(html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $username = trim(html_entity_decode((string) ($row['username'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $label    = $name === '' ? (string) $employeeId : $name;
        if ((bool) $row['deleted']) {
            $label .= ' ' . lang('Sales.show_sales_deleted');
        }

        return [
            'id'       => $employeeId,
            'name'     => $name,
            'username' => $username === '' ? null : $username,
            'deleted'  => (bool) $row['deleted'],
            'label'    => $label,
        ];
    }

    /**
     * Returns one ordered page, a whole-period total row when requested, and the number of matching sales.
     *
     * @return array{count: int, completed_sales: int, sales: list<array<string, mixed>>, payments: array, totals: array{amount_due: string, amount_tendered: string, change_due: string}|null}
     */
    public function getPage(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?int $employeeId,
        string $search,
        bool $validReceipt,
        string $sort,
        string $order,
        int $offset,
        int $limit,
        bool $includeTotals,
    ): array {
        $settings  = config(OSPOS::class)->settings;
        $hadMode   = array_key_exists('date_or_time_format', $settings);
        $savedMode = $settings['date_or_time_format'] ?? null;
        $snapshot  = model(Sales_snapshot::class);
        $startText = $start->format('Y-m-d H:i:s');
        $endText   = $end->format('Y-m-d H:i:s');

        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';

        try {
            $this->dropSearchTables();
            $snapshot->take($startText, $endText, $employeeId);
            if ($validReceipt && preg_match('/\A\S+\s+([0-9]+)\z/', $search, $receiptMatches) === 1) {
                $search = 'POS ' . $receiptMatches[1];
            }
            $search = trim($search);
            if ($search === '0') {
                $search = '';
            }
            $completedSales = (int) $this->db->table('sales')
                ->where('sale_status', COMPLETED)
                ->whereIn('sale_type', [SALE_TYPE_POS, SALE_TYPE_INVOICE, SALE_TYPE_RETURN])
                ->countAllResults();
            $matchSql = $this->matchingSalesSql($search, $validReceipt);
            $count    = (int) $this->db->query('SELECT COUNT(*) AS sale_count FROM (' . $matchSql . ') AS matching_sales')->getRow()->sale_count;
            $sort     = in_array($sort, ['sale_id', 'sale_time', 'employee_name', 'amount_due', 'amount_tendered', 'change_due', 'payment_type', 'invoice_number'], true) ? $sort : 'sale_id';
            $order    = strtolower($order) === 'asc' ? 'ASC' : 'DESC';
            $offset   = max(0, $offset);
            $limit    = max(1, $limit);
            $saleIds  = $this->getSortedSaleIds($matchSql, $sort, $order, $offset, $limit);
            $totals   = $includeTotals ? $this->getTotals($matchSql) : null;
            $filters  = [
                'sale_type'         => 'all',
                'location_id'       => 'all',
                'start_date'        => $startText,
                'end_date'          => $endText,
                'only_cash'         => false,
                'only_due'          => false,
                'only_check'        => false,
                'selected_customer' => false,
                'only_creditcard'   => false,
                'only_invoices'     => false,
                'is_valid_receipt'  => $validReceipt,
            ];
            $payments = $includeTotals ? model(Sale::class)->get_payments_summary($search, $filters) : [];

            $snapshot->takeSales($saleIds);
            $saleRows  = model(Sale::class)->search('', $filters, 0, 0, 'sales.sale_time', 'desc')->getResultArray();
            $salesById = [];

            foreach ($saleRows as $saleRow) {
                $salesById[(int) $saleRow['sale_id']] = $saleRow;
            }
            $sales = [];

            foreach ($saleIds as $saleId) {
                if (isset($salesById[$saleId])) {
                    $sales[] = $salesById[$saleId];
                }
            }

            return ['count' => $count, 'completed_sales' => $completedSales, 'sales' => $sales, 'payments' => $payments, 'totals' => $totals];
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
     * Returns the distinct sales matched by Sale::search's customer, company, and POS receipt search rules.
     */
    private function matchingSalesSql(string $search, bool $validReceipt): string
    {
        $builder = $this->db->table('sales AS sales')
            ->select('sales.sale_id')
            ->distinct()
            ->join('sales_items AS sales_items', 'sales_items.sale_id = sales.sale_id', 'inner')
            ->where('sales.sale_status', COMPLETED);

        if ($validReceipt && preg_match('/\APOS\s+([0-9]+)\z/i', $search, $matches) === 1) {
            $builder->where('sales.sale_id', (int) $matches[1]);
        } elseif ($search !== '') {
            $builder->join('people AS customer_p', 'sales.customer_id = customer_p.person_id', 'left');
            $builder->join('customers AS customer', 'sales.customer_id = customer.person_id', 'left');
            $builder->groupStart();
            $builder->like('customer_p.last_name', $search);
            $builder->orLike('customer_p.first_name', $search);
            $builder->orLike('CONCAT(customer_p.first_name, " ", customer_p.last_name)', $search);
            $builder->orLike('customer.company_name', $search);
            $builder->groupEnd();
        }

        return $builder->getCompiledSelect();
    }

    /**
     * Returns page ids in the selected order, calculating only a payment or amount sort value when needed.
     *
     * @return list<int> Sorted page ids.
     */
    private function getSortedSaleIds(string $matchSql, string $sort, string $order, int $offset, int $limit): array
    {
        $salesTable = $this->db->prefixTable('sales');
        $limitSql   = ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        if (in_array($sort, ['amount_due', 'amount_tendered', 'change_due', 'payment_type'], true)) {
            $valuesSql = $sort === 'payment_type'
                ? $this->getPaymentTypeValuesSql($matchSql)
                : $this->getAmountSortValuesSql($matchSql, $sort);
            $rows = $this->db->query(
                'SELECT sort_values.sale_id FROM (' . $valuesSql . ') AS sort_values
                ORDER BY sort_values.sort_value ' . $order . ', sort_values.sale_id ' . $order . $limitSql,
            )->getResultArray();

            return array_map(static fn (array $row): int => (int) $row['sale_id'], $rows);
        }

        $employeeJoin = $sort === 'employee_name' ? ' LEFT JOIN ' . $this->db->prefixTable('people') . ' AS employee_p ON employee_p.person_id = sales.employee_id' : '';
        $sortColumn   = match ($sort) {
            'sale_time'      => 'sales.sale_time',
            'employee_name'  => 'CONCAT(employee_p.first_name, " ", employee_p.last_name)',
            'invoice_number' => 'sales.invoice_number',
            default          => 'sales.sale_id',
        };
        $rows = $this->db->query(
            'SELECT sales.sale_id FROM ' . $salesTable . ' AS sales' . $employeeJoin . '
            WHERE sales.sale_id IN (' . $matchSql . ')
            ORDER BY ' . $sortColumn . ' ' . $order . ', sales.sale_id ' . $order . $limitSql,
        )->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['sale_id'], $rows);
    }

    /**
     * Builds one grouped payment-type value for each matching sale.
     */
    private function getPaymentTypeValuesSql(string $matchSql): string
    {
        $paymentType = 'CASE TRIM(payments.payment_type)';

        foreach (get_payment_type_lines() as $line) {
            foreach (get_translated_payment_labels($line) as $label) {
                $paymentType .= ' WHEN ' . $this->db->escape($label) . ' THEN ' . $this->db->escape(lang($line));
            }
        }

        $paymentType .= ' ELSE payments.payment_type END';
        $paymentsSql = 'SELECT payments.sale_id,
                GROUP_CONCAT(CONCAT(' . $paymentType . ', " ", (payments.payment_amount - payments.cash_refund)) SEPARATOR ", ") AS payment_type
            FROM ' . $this->db->prefixTable('sales_payments') . ' AS payments
            INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales ON sales.sale_id = payments.sale_id
            WHERE (sales.sale_id IN (' . $matchSql . '))
            GROUP BY payments.sale_id';

        return 'SELECT sales.sale_id, payments.payment_type AS sort_value
            FROM ' . $this->db->prefixTable('sales') . ' AS sales
            LEFT JOIN (' . $paymentsSql . ') AS payments ON payments.sale_id = sales.sale_id
            WHERE sales.sale_id IN (' . $matchSql . ')';
    }

    /**
     * Builds one grouped amount value per matching sale for the requested table sort.
     */
    private function getAmountSortValuesSql(string $matchSql, string $sort): string
    {
        $salesTable = $this->db->prefixTable('sales');
        $itemsTable = $this->db->prefixTable('sales_items');
        $where      = 'sales.sale_status = ' . COMPLETED . ' AND sales.sale_id IN (' . $matchSql . ')';
        $payments   = $this->getPaymentsSql($where);
        $decimals   = totals_decimals();
        $tendered   = 'MAX(payments.sale_payment_amount)';
        $due        = $this->getSaleDueExpression($decimals);
        $value      = match ($sort) {
            'amount_tendered' => $tendered,
            'change_due'      => '(MAX(payments.sale_payment_amount) - ' . $due . ')',
            default           => $due,
        };
        $taxJoin = $sort === 'amount_tendered'
            ? ''
            : 'LEFT JOIN (' . model(Sales_totals::class)->sqlSalesTaxTotals($where, $decimals) . ') AS sales_tax ON sales_tax.sale_id = sales.sale_id';

        return 'SELECT sales.sale_id, ' . $value . ' AS sort_value
            FROM ' . $salesTable . ' AS sales
            INNER JOIN ' . $itemsTable . ' AS sales_items ON sales_items.sale_id = sales.sale_id
            LEFT JOIN (' . $payments . ') AS payments ON payments.sale_id = sales.sale_id
            ' . $taxJoin . '
            WHERE (' . $where . ')
            GROUP BY sales.sale_id';
    }

    /**
     * Returns whole-period due, tendered, and change totals for the matching sales.
     *
     * @return array{amount_due: string, amount_tendered: string, change_due: string} Full search totals in decimal form.
     */
    private function getTotals(string $matchSql): array
    {
        $where    = 'sales.sale_status = ' . COMPLETED . ' AND sales.sale_id IN (' . $matchSql . ')';
        $payments = $this->getPaymentsSql($where);
        $decimals = totals_decimals();
        $due      = $this->getSaleDueExpression($decimals);
        $amounts  = 'SELECT sales.sale_id, ' . $due . ' AS amount_due,
                COALESCE(MAX(payments.sale_payment_amount), 0) AS amount_tendered,
                MAX(payments.sale_payment_amount) - (' . $due . ') AS change_due
            FROM ' . $this->db->prefixTable('sales') . ' AS sales
            INNER JOIN ' . $this->db->prefixTable('sales_items') . ' AS sales_items ON sales_items.sale_id = sales.sale_id
            LEFT JOIN (' . $payments . ') AS payments ON payments.sale_id = sales.sale_id
            LEFT JOIN (' . model(Sales_totals::class)->sqlSalesTaxTotals($where, $decimals) . ') AS sales_tax ON sales_tax.sale_id = sales.sale_id
            WHERE (' . $where . ')
            GROUP BY sales.sale_id';
        $row = $this->db->query(
            'SELECT COALESCE(SUM(amount_due), 0) AS amount_due,
                COALESCE(SUM(amount_tendered), 0) AS amount_tendered,
                COALESCE(SUM(change_due), 0) AS change_due
            FROM (' . $amounts . ') AS sale_amounts',
        )->getRowArray();

        return [
            'amount_due'      => (string) ($row['amount_due'] ?? '0'),
            'amount_tendered' => (string) ($row['amount_tendered'] ?? '0'),
            'change_due'      => (string) ($row['change_due'] ?? '0'),
        ];
    }

    /**
     * Returns the app's saved goods, VAT-on-top, and cash-adjustment expression for a sale search.
     */
    private function getSaleDueExpression(int $decimals): string
    {
        $goods = Sale_line::sql_goods_expression('sales_items', $decimals);

        return 'ROUND(' . $goods . ', ' . $decimals . ') + COALESCE(MAX(sales_tax.sales_tax), 0) + COALESCE(MAX(payments.sale_cash_adjustment), 0)';
    }

    /**
     * Builds the payment aggregation used by Sale::search for the matching snapshot sales.
     */
    private function getPaymentsSql(string $where): string
    {
        return 'SELECT payments.sale_id,
                SUM(CASE WHEN payments.cash_adjustment = 0 THEN payments.payment_amount ELSE 0 END) AS sale_payment_amount,
                SUM(CASE WHEN payments.cash_adjustment = 1 THEN payments.payment_amount ELSE 0 END) AS sale_cash_adjustment,
                GROUP_CONCAT(CONCAT(payments.payment_type, " ", (payments.payment_amount - payments.cash_refund)) SEPARATOR ", ") AS payment_type
            FROM ' . $this->db->prefixTable('sales_payments') . ' AS payments
            INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales ON sales.sale_id = payments.sale_id
            WHERE (' . $where . ')
            GROUP BY payments.sale_id';
    }

    /**
     * Drops Sale::search working tables before they can reuse another period's values.
     */
    private function dropSearchTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp'] as $table) {
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable($table));
        }
    }

    /**
     * Builds the period condition used by the user selector query.
     */
    private function getDateCondition(string $column, DateTimeImmutable $start, DateTimeImmutable $end): string
    {
        $startDate = $this->db->escape(empty(config(OSPOS::class)->settings['date_or_time_format']) ? $start->format('Y-m-d') : $start->format('Y-m-d H:i:s'));
        $endDate   = $this->db->escape(empty(config(OSPOS::class)->settings['date_or_time_format']) ? $end->format('Y-m-d') : $end->format('Y-m-d H:i:s'));

        return empty(config(OSPOS::class)->settings['date_or_time_format'])
            ? "DATE({$column}) BETWEEN {$startDate} AND {$endDate}"
            : "{$column} BETWEEN {$startDate} AND {$endDate}";
    }
}
