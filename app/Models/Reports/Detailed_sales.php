<?php

namespace App\Models\Reports;

use App\Models\Sale;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Generator;

/**
 * @property Sale sale
 */
class Detailed_sales extends Report
{
    public function create(array $inputs): void
    {
        // Create our temp tables to work with the data in our report
        $sale = model(Sale::class);
        $sale->create_temp_table($inputs);
    }

    public function getDataColumns(): array
    {
        return [    // TODO: Duplicated code
            'summary' => [
                ['id' => lang('Reports.sale_id')],
                ['type_code'     => lang('Reports.code_type')],
                ['sale_time'     => lang('Reports.date'), 'sortable' => false],
                ['quantity'      => lang('Reports.quantity')],
                ['employee_name' => lang('Reports.sold_by')],
                ['customer_name' => lang('Reports.sold_to')],
                ['subtotal'      => lang('Reports.subtotal'), 'sorter' => 'number_sorter'],
                ['tax'           => lang('Reports.tax'), 'sorter' => 'number_sorter'],
                ['total'         => lang('Reports.total'), 'sorter' => 'number_sorter'],
                ['lbp_total'     => lang('Reports.lbp_total'), 'sorter' => 'number_sorter'],
                ['cost'          => lang('Reports.cost'), 'sorter' => 'number_sorter'],
                ['profit'        => lang('Reports.profit'), 'sorter' => 'number_sorter'],
                ['payment_type'  => lang('Reports.payment_type'), 'sortable' => false],
                ['comment'       => lang('Reports.comments')],
            ],
            'details' => [
                lang('Reports.name'),
                lang('Reports.category'),
                lang('Reports.item_number'),
                lang('Reports.description'),
                lang('Reports.quantity'),
                lang('Reports.subtotal'),
                lang('Reports.tax'),
                lang('Reports.total'),
                lang('Reports.cost'),
                lang('Reports.profit'),
                lang('Reports.discount'),
            ],
            'details_rewards' => [
                lang('Reports.used'),
                lang('Reports.earned'),
            ],
        ];
    }

    /**
     * Returns one sale's report row, including its saved Lebanese pound total as `lbp_total` (null for older sales).
     */
    public function getDataBySaleId(int $sale_id): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id,
            MAX(sale_time) as sale_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(employee_name) AS employee_name,
            MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal,
            SUM(tax) AS tax,
            SUM(total) AS total,
            MAX(lbp_total) AS lbp_total,
            SUM(cost) AS cost,
            SUM(profit) AS profit,
            MAX(payment_type) AS payment_type,
            MAX(sale_status) AS sale_status,
            comment');
        $builder->where('sale_id', $sale_id);

        $row = $builder->get()->getRowArray();
        if ($row !== null && isset($row['payment_type'])) {
            $row['payment_type'] = localize_payment_type_summary((string) $row['payment_type']);
        }

        return $row;
    }

    /**
     * Returns one report row per sale, with item details, box names in pack quantities, and reward points.
     * Each sale row includes its saved Lebanese pound total as `lbp_total`, which is null for older sales.
     */
    public function getData(array $inputs): array
    {
        $data            = [];
        $data['summary'] = $this->getSummaryRows($inputs);
        $data['details'] = [];
        $data['rewards'] = [];

        foreach ($data['summary'] as $key => $summary_row) {
            $data['details'][$key] = $this->getSaleLines((int) $summary_row['sale_id'], $inputs['definition_ids'] ?? []);
            $data['rewards'][$key] = $this->getSaleRewards((int) $summary_row['sale_id']);
        }

        return $data;
    }

    /**
     * Returns matching sale summaries in the report's stable time and id order.
     */
    public function getSummaryRows(array $inputs): array
    {
        return iterator_to_array($this->eachSummaryRow($inputs), false);
    }

    /**
     * Hands out the matching sale summaries one by one, in the report's time and id order.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function eachSummaryRow(array $inputs): Generator
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id,
            MAX(CASE
            WHEN sale_type = ' . SALE_TYPE_POS . ' && sale_status = ' . COMPLETED . ' THEN \'' . lang('Reports.code_pos') . '\'
            WHEN sale_type = ' . SALE_TYPE_INVOICE . ' && sale_status = ' . COMPLETED . ' THEN \'' . lang('Reports.code_invoice') . '\'
            WHEN sale_type = ' . SALE_TYPE_WORK_ORDER . ' && sale_status = ' . SUSPENDED . ' THEN \'' . lang('Reports.code_work_order') . '\'
            WHEN sale_type = ' . SALE_TYPE_QUOTE . ' && sale_status = ' . SUSPENDED . ' THEN \'' . lang('Reports.code_quote') . '\'
            WHEN sale_type = ' . SALE_TYPE_RETURN . ' && sale_status = ' . COMPLETED . ' THEN \'' . lang('Reports.code_return') . '\'
            WHEN sale_status = ' . CANCELED . ' THEN \'' . lang('Reports.code_canceled') . '\'
            ELSE \'\'
            END) AS type_code,
            MAX(sale_status) as sale_status,
            MAX(sale_time) AS sale_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(employee_name) AS employee_name,
            MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal,
            SUM(tax) AS tax,
            SUM(total) AS total,
            MAX(lbp_total) AS lbp_total,
            SUM(cost) AS cost,
            SUM(profit) AS profit,
            MAX(payment_type) AS payment_type,
            MAX(comment) AS comment');

        $this->apply_filters($inputs, $builder);

        $builder->groupBy('sale_id');
        $builder->orderBy('MAX(sale_time)', 'ASC', false);
        $builder->orderBy('sale_id', 'ASC');

        // Rows stay on the database server until they are read, because a year of them does not fit in memory.
        $result_mode          = $this->db->resultMode;
        $this->db->resultMode = MYSQLI_USE_RESULT;

        try {
            $query = $builder->get();
        } finally {
            $this->db->resultMode = $result_mode;
        }

        if (! $query) {
            throw new DatabaseException('Detailed sales summaries could not be read.');
        }

        while (($summary_row = $query->getUnbufferedRow('array')) !== null) {
            if (isset($summary_row['payment_type'])) {
                $summary_row['payment_type'] = localize_payment_type_summary((string) $summary_row['payment_type']);
            }

            yield $summary_row;
        }
    }

    /**
     * Returns one sale's grouped item lines with any requested attribute values and pack quantities.
     *
     * @param list<int> $definition_ids Attribute definitions shown in the report.
     */
    public function getSaleLines(int $sale_id, array $definition_ids): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('
                MAX(name) AS name,
                MAX(category) AS category,
                MAX(quantity_purchased) AS quantity_purchased,
                MAX(offer_id) AS offer_id,
                MAX(offer_quantity) AS offer_quantity,
                MAX(box_kind) AS box_kind,
                MAX(item_location) AS item_location,
                MAX(item_number) AS item_number,
                MAX(description) AS description,
                MAX(subtotal) AS subtotal,
                MAX(tax) AS tax,
                MAX(total) AS total,
                MAX(cost) AS cost,
                MAX(profit) AS profit,
                MAX(discount) AS discount,
                MAX(discount_type) AS discount_type,
                MAX(sale_status) AS sale_status');

        if ($definition_ids !== []) {
            $format = $this->db->escape(dateformat_mysql());
            $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_value) ORDER BY definition_id SEPARATOR \'|\') AS attribute_values');
            $builder->select("GROUP_CONCAT(DISTINCT CONCAT_WS('_', definition_id, DATE_FORMAT(attribute_date, {$format})) SEPARATOR '|') AS attribute_dtvalues");
            $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_decimal) SEPARATOR \'|\') AS attribute_dvalues');
            $builder->join('attribute_links', 'attribute_links.item_id = sales_items_temp.item_id AND attribute_links.sale_id = sales_items_temp.sale_id AND definition_id IN (' . implode(',', array_map('intval', $definition_ids)) . ')', 'left');
            $builder->join('attribute_values', 'attribute_values.attribute_id = attribute_links.attribute_id', 'left');
        }

        // A box line stays apart from the piece lines of the same item.
        $builder->groupBy('sales_items_temp.sale_id, sales_items_temp.item_id, sales_items_temp.sale_id');
        $builder->groupBy('CASE WHEN box_kind IS NULL THEN 0 ELSE line END', false);
        $builder->where('sales_items_temp.sale_id', $sale_id);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale lines could not be read.');
        }

        helper('sale');

        return add_report_display_quantities($query->getResultArray());
    }

    /**
     * Returns reward point rows attached to one sale.
     */
    public function getSaleRewards(int $sale_id): array
    {
        $builder = $this->db->table('sales_reward_points');
        $builder->select('used, earned');
        $builder->where('sale_id', $sale_id);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale rewards could not be read.');
        }

        return $query->getResultArray();
    }

    /**
     * Selects sales with at least one matching item without building detailed report tables.
     *
     * @return list<int> Sale ids ordered by sale time, then id.
     */
    public function getSaleIds(array $inputs): array
    {
        $location = ($inputs['location_id'] ?? 'all') != 'all' ? ' AND sales_items.item_location = ' . $this->db->escape($inputs['location_id']) : '';
        $lines    = 'SELECT 1 FROM ' . $this->db->prefixTable('sales_items') . ' AS sales_items
            INNER JOIN ' . $this->db->prefixTable('items') . ' AS items ON items.item_id = sales_items.item_id
            WHERE sales_items.sale_id = sales.sale_id' . $location;

        $builder = $this->db->table('sales AS sales');
        $builder->select('sale_id');
        $builder->where(model(Sale::class)->getSalesPeriodCondition($inputs), null, false);
        $builder->where('EXISTS (' . $lines . ')', null, false);
        $this->applyTypeFilter($inputs, $builder);
        $builder->orderBy('sale_time', 'ASC');
        $builder->orderBy('sale_id', 'ASC');

        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sales ids could not be read.');
        }

        $sale_ids = [];

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            $sale_ids[] = (int) $row['sale_id'];
        }

        return $sale_ids;
    }

    /**
     * Checks one formatted summary row against a search text with the table's own rules: any column contains the text in
     * upper or lower case, or passes a comparison such as `>3`.
     * The edit button is left out, because its markup makes words such as "sale" match every row.
     *
     * @param array<string, mixed> $row Formatted report row.
     */
    public function matchesSearch(array $row, string $text): bool
    {
        if ($text === '') {
            return true;
        }

        $needle = mb_strtolower($text);
        preg_match('/(?:(<=|=>|=<|>=|>|<)(?:\s+)?(-?\d+)?|(-?\d+)?(\s+)?(<=|=>|=<|>=|>|<))/u', $text, $matches);
        $operator   = ($matches[1] ?? '') !== '' ? $matches[1] : ($matches[5] ?? '') . 'l';
        $comparison = $this->parseIntegerPrefix(($matches[2] ?? '') !== '' ? $matches[2] : ($matches[3] ?? ''));
        unset($row['edit']);

        foreach ($row as $value) {
            if ($value === null) {
                continue;
            }

            $number = $comparison === null ? null : $this->parseIntegerPrefix((string) $value);

            if (($number !== null && $this->matchesIntegerComparison($number, $comparison, $operator)) || str_contains(mb_strtolower((string) $value), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the report totals, with the saved Lebanese pound total of all matching sales as `lbp_total`.
     *
     * `lbp_total` is 0 when no sale matches, and null when any matching sale has no saved pound total.
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total, SUM(cost) AS cost, SUM(profit) AS profit');
        $this->apply_filters($inputs, $builder);

        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sales totals could not be read.');
        }
        $summary              = $query->getRowArray();
        $summary['lbp_total'] = complete_lbp_total($this->get_lbp_total_row($inputs));

        return $summary;
    }

    /**
     * Returns how many sales the totals cover and the sum of their ids, to check that a list has the same sales.
     *
     * @return array{count: int, id_sum: int}
     */
    public function getSaleCheck(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('COUNT(DISTINCT sale_id) AS sale_count, SUM(DISTINCT sale_id) AS id_sum');
        $this->apply_filters($inputs, $builder);
        $query = $builder->get();

        if (! $query) {
            throw new DatabaseException('Detailed sales could not be counted.');
        }

        $row = $query->getRowArray();

        return ['count' => (int) $row['sale_count'], 'id_sum' => (int) $row['id_sum']];
    }

    /**
     * Sums the saved pound totals of the sales matching the report filters, counting each sale once.
     *
     * The working table holds one row per sale item, so the pound total is taken once per sale before summing.
     *
     * @param array $inputs Report filters: sale_type and location_id.
     *
     * @return array<string, int|string|null>|null Row with lbp_total, sale_count and missing_count.
     */
    public function get_lbp_total_row(array $inputs): ?array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id, MAX(lbp_total) AS lbp_total');
        $this->apply_filters($inputs, $builder);
        $builder->groupBy('sale_id');

        $matching_sales = $builder->getCompiledSelect();

        $query = $this->db->query(
            'SELECT SUM(matching_sales.lbp_total) AS lbp_total, COUNT(*) AS sale_count, SUM(matching_sales.lbp_total IS NULL) AS missing_count'
            . ' FROM (' . $matching_sales . ') AS matching_sales',
        );
        if (! $query) {
            throw new DatabaseException('Detailed sales pound totals could not be read.');
        }

        return $query->getRowArray();
    }

    /**
     * Applies the location and sale type filters shared by the report rows and totals.
     *
     * @param array       $inputs  Report filters: sale_type and location_id.
     * @param BaseBuilder $builder Query on the sales_items_temp working table.
     */
    public function apply_filters(array $inputs, BaseBuilder $builder): void
    {
        if ($inputs['location_id'] != 'all') {
            $builder->where('item_location', $inputs['location_id']);
        }

        $this->applyTypeFilter($inputs, $builder);
    }

    /**
     * Applies the report type/status condition to either the temporary rows or the light sales query.
     */
    public function applyTypeFilter(array $inputs, BaseBuilder $builder): void
    {
        switch ($inputs['sale_type']) {
            case 'complete':
                $builder->where('sale_status', COMPLETED);
                $builder->groupStart();
                $builder->where('sale_type', SALE_TYPE_POS);
                $builder->orWhere('sale_type', SALE_TYPE_INVOICE);
                $builder->orWhere('sale_type', SALE_TYPE_RETURN);
                $builder->groupEnd();
                break;

            case 'sales':
                $builder->where('sale_status', COMPLETED);
                $builder->groupStart();
                $builder->where('sale_type', SALE_TYPE_POS);
                $builder->orWhere('sale_type', SALE_TYPE_INVOICE);
                $builder->groupEnd();
                break;

            case 'quotes':
                $builder->where('sale_status', SUSPENDED);
                $builder->where('sale_type', SALE_TYPE_QUOTE);
                break;

            case 'work_orders':
                $builder->where('sale_status', SUSPENDED);
                $builder->where('sale_type', SALE_TYPE_WORK_ORDER);
                break;

            case 'canceled':
                $builder->where('sale_status', CANCELED);
                break;

            case 'returns':
                $builder->where('sale_status', COMPLETED);
                $builder->where('sale_type', SALE_TYPE_RETURN);
                break;
        }
    }

    /**
     * Checks the request's hyphen-separated sale ids and returns their integer values when bounded and valid.
     *
     * @return list<int>|null A valid list of at most 500 ids, or null for invalid input.
     */
    public static function validateSaleIds(string $value): ?array
    {
        if (preg_match('/^\d+(?:-\d+)*$/D', $value) !== 1) {
            return null;
        }

        $parts = explode('-', $value);
        if (count($parts) > 500) {
            return null;
        }

        $ids = [];

        foreach ($parts as $part) {
            $trimmed = ltrim($part, '0');
            $trimmed = $trimmed === '' ? '0' : $trimmed;
            $max     = (string) PHP_INT_MAX;
            if (strlen($trimmed) > strlen($max) || (strlen($trimmed) === strlen($max) && strcmp($trimmed, $max) > 0)) {
                return null;
            }
            $ids[] = (int) $trimmed;
        }

        return $ids;
    }

    /**
     * Reports whether a requested summary field exists and is sortable in the table's configured columns.
     */
    public function isSortableSummaryField(string $field): bool
    {
        foreach ($this->getDataColumns()['summary'] as $column) {
            $name = array_key_first($column);
            if ($name === $field) {
                return isset($column['sortable']) ? $column['sortable'] !== false : $column[$name] !== '';
            }
        }

        return false;
    }

    /**
     * Parses the leading signed decimal integer the same way JavaScript parseInt(value, 10) does.
     */
    private function parseIntegerPrefix(string $value): ?float
    {
        if (preg_match('/^\s*([+-]?\d+)/u', $value, $matches) !== 1) {
            return null;
        }

        return (float) $matches[1];
    }

    /**
     * Applies bootstrap-table's <, >, <=, and >= comparison aliases to parsed integer values.
     */
    private function matchesIntegerComparison(float $value, float $comparison, string $operator): bool
    {
        return match ($operator) {
            '>', '<l' => $value > $comparison,
            '<', '>l' => $value < $comparison,
            '<=', '=<', '>=l', '=>l' => $value <= $comparison,
            '>=', '=>', '<=l', '=<l' => $value >= $comparison,
            default => false,
        };
    }
}
