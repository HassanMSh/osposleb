<?php

namespace App\Models\Reports;

use App\Models\Sale;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Generator;

/**
 * Shares sales snapshots, summary streaming, and light key queries across detailed sales reports.
 */
abstract class Paged_sales_report extends Paged_report
{
    /**
     * Returns the sale id used as the row key by standard sale reports.
     */
    public function rowKey(array $row): int|string
    {
        return (int) $row['sale_id'];
    }

    /**
     * Builds this report's connection-local sales working tables.
     */
    public function create(array $inputs): void
    {
        model(Sale::class)->create_temp_table($inputs);
    }

    /**
     * Streams this report's grouped sale rows in stable time and id order.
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
            MAX(sale_status) AS sale_status,
            MAX(sale_time) AS sale_time,
            SUM(quantity_purchased) AS items_purchased,
            ' . $this->summarySelectFields());
        $this->applyWorkingFilters($inputs, $builder);
        $builder->groupBy($this->summaryGroupBy());
        $builder->orderBy('MAX(sale_time)', 'ASC', false);
        $builder->orderBy('sale_id', 'ASC');
        if ($this->usesCompositeKeys()) {
            $builder->orderBy('item_id', 'ASC');
        }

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

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            if (isset($row['payment_type'])) {
                $row['payment_type'] = localize_payment_type_summary((string) $row['payment_type']);
            }
            yield $row;
        }
    }

    /**
     * Returns the fields specific to this report's summary query.
     */
    abstract protected function summarySelectFields(): string;

    /**
     * Returns the grouping columns used for one report row.
     *
     * @return string|list<string>
     */
    protected function summaryGroupBy(): string|array
    {
        return 'sale_id';
    }

    /**
     * Applies this report's sale and line filters to its working table.
     */
    abstract protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void;

    /**
     * Applies the shared sale status and type selection to a query builder.
     */
    public function applyTypeFilter(array $inputs, BaseBuilder $builder): void
    {
        switch ($inputs['sale_type'] ?? 'all') {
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
     * Returns the light line predicate used by the id query and the narrowed sales snapshot.
     */
    protected function lightLineCondition(array $inputs, string $lineAlias, string $itemAlias): string
    {
        return '';
    }

    /**
     * Applies sale-level filters to the light list query.
     */
    protected function applyLightSaleFilters(array $inputs, BaseBuilder $builder): void
    {
    }

    /**
     * Returns any additional condition used to narrow the sales snapshot before report work begins.
     */
    public function getSnapshotCondition(array $inputs): ?string
    {
        return null;
    }

    /**
     * Selects all matching sale or sale-item keys without creating the heavy report tables.
     *
     * @return list<int|string>
     */
    public function getKeys(array $inputs): array
    {
        $salesItems = $this->db->prefixTable('sales_items');
        $items      = $this->db->prefixTable('items');
        $lineAlias  = 'report_items';
        $itemAlias  = 'report_catalog_items';
        $lineSql    = 'SELECT 1 FROM ' . $salesItems . ' AS ' . $lineAlias
            . ' INNER JOIN ' . $items . ' AS ' . $itemAlias . ' ON ' . $itemAlias . '.item_id = ' . $lineAlias . '.item_id'
            . ' WHERE ' . $lineAlias . '.sale_id = sales.sale_id'
            . $this->lightLineCondition($inputs, $lineAlias, $itemAlias);

        $builder = $this->db->table('sales AS sales');
        $builder->select($this->usesCompositeKeys() ? 'sales.sale_id, report_items.item_id' : 'sales.sale_id');
        $builder->where(model(Sale::class)->getSalesPeriodCondition($inputs), null, false);
        $builder->where('EXISTS (' . $lineSql . ')', null, false);
        $this->applyTypeFilter($inputs, $builder);
        $this->applyLightSaleFilters($inputs, $builder);

        if ($this->usesCompositeKeys()) {
            $builder->join('sales_items AS report_items', 'report_items.sale_id = sales.sale_id', 'inner');
            $builder->join('items AS report_catalog_items', 'report_catalog_items.item_id = report_items.item_id', 'inner');
            $merchantCondition = (string) preg_replace('/^\s*AND\s+/i', '', $this->merchantLightLineCondition($inputs));
            if ($merchantCondition !== '1 = 1') {
                $builder->where($merchantCondition, null, false);
            }
            $builder->groupBy(['sales.sale_id', 'report_items.item_id']);
        }

        $builder->orderBy('sales.sale_time', 'ASC');
        $builder->orderBy('sales.sale_id', 'ASC');
        if ($this->usesCompositeKeys()) {
            $builder->orderBy('report_items.item_id', 'ASC');
        }
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sales ids could not be read.');
        }

        $keys = [];
        while (($row = $query->getUnbufferedRow('array')) !== null) {
            $keys[] = $this->usesCompositeKeys()
                ? (int) $row['sale_id'] . '_' . (int) $row['item_id']
                : (int) $row['sale_id'];
        }

        return $keys;
    }

    /**
     * Returns the supplier condition used by the merchant pair query.
     */
    protected function merchantLightLineCondition(array $inputs): string
    {
        return '1 = 1';
    }

    /**
     * Returns how many sale or sale-item rows the totals cover and the sum of their leading sale ids.
     *
     * @return array{count: int, id_sum: int}
     */
    public function getRowCheck(array $inputs): array
    {
        $keys = $this->getKeys($inputs);
        $sum  = 0;
        foreach ($keys as $key) {
            $sum += (int) explode('_', (string) $key, 2)[0];
        }

        return ['count' => count($keys), 'id_sum' => $sum];
    }

    /**
     * Returns summary totals for the filtered working-table rows.
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total, SUM(cost) AS cost, SUM(profit) AS profit');
        $this->applyWorkingFilters($inputs, $builder);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sales totals could not be read.');
        }

        return $query->getRowArray();
    }

    /**
     * Returns the legacy getData summary/details/rewards structure for a report with opened sale lines.
     */
    public function getData(array $inputs): array
    {
        $data            = ['summary' => $this->getSummaryRows($inputs), 'details' => [], 'rewards' => []];
        foreach ($data['summary'] as $key => $row) {
            $data['details'][$key] = $this->getDataLines((int) $row['sale_id'], $inputs);
            $data['rewards'][$key] = $this->getSaleRewards((int) $row['sale_id']);
        }

        return $data;
    }

    /**
     * Returns the legacy detail rows included in getData for one sale.
     *
     * @return list<array<string, mixed>>
     */
    protected function getDataLines(int $sale_id, array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('name, category, item_number, description, quantity_purchased, offer_id, offer_quantity, box_kind, subtotal, tax, total, cost, profit, discount, discount_type');
        $builder->where('sale_id', $sale_id);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale lines could not be read.');
        }
        helper('sale');

        return add_report_display_quantities($query->getResultArray());
    }

    /**
     * Returns one sale's grouped item lines with requested attribute values and display quantities.
     *
     * @param list<int> $definition_ids Attribute definitions shown in the report.
     * @return list<array<string, mixed>>
     */
    public function getSaleLines(int $sale_id, array $definition_ids): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('MAX(name) AS name,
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
     * Returns every saved item line separately for customer, employee, and discount report details.
     *
     * @return list<array<string, mixed>>
     */
    public function getUngroupedSaleLines(int $sale_id): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('name, category, item_number, description, quantity_purchased, offer_id, offer_quantity, box_kind, subtotal, tax, total, cost, profit, discount, discount_type');
        $builder->where('sale_id', $sale_id);
        $builder->orderBy('line', 'ASC');
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale lines could not be read.');
        }
        helper('sale');

        return add_report_display_quantities($query->getResultArray());
    }

    /**
     * Returns reward point rows attached to one sale.
     *
     * @return list<array{used: int|string, earned: int|string}>
     */
    public function getSaleRewards(int $sale_id): array
    {
        $query = $this->db->table('sales_reward_points')->select('used, earned')->where('sale_id', $sale_id)->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale rewards could not be read.');
        }

        return $query->getResultArray();
    }

    /**
     * Adds a payment filter matching the current, legacy, and fixed English payment labels.
     */
    protected function wherePaymentType(BaseBuilder $builder, string $line): void
    {
        if (! in_array($line, get_payment_type_lines(), true)) {
            return;
        }
        $builder->groupStart();
        foreach (get_translated_payment_labels($line) as $label) {
            $builder->orLike('payment_type', $label);
        }
        $builder->groupEnd();
    }

    /**
     * Returns a correlated translated-label payment condition for a light sale id query.
     */
    protected function paymentExistsCondition(string $line): string
    {
        if (! in_array($line, get_payment_type_lines(), true)) {
            return '';
        }
        $matches = [];
        foreach (get_translated_payment_labels($line) as $label) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $label);
            $matches[] = 'report_payment.payment_type LIKE ' . $this->db->escape('%' . $escaped . '%') . " ESCAPE '!'";
        }

        return 'EXISTS (SELECT 1 FROM ' . $this->db->prefixTable('sales_payments') . ' AS report_payment'
            . ' WHERE report_payment.sale_id = sales.sale_id AND (' . implode(' OR ', $matches) . '))';
    }
}
