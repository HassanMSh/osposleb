<?php

namespace App\Models\Reports;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * Provides the paged Detailed Sales report and its legacy callable model methods.
 */
class Detailed_sales extends Paged_sales_report
{
    /**
     * Returns the summary and expandable line labels used by Detailed Sales.
     */
    public function getDataColumns(): array
    {
        return [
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
     * Returns the Detailed Sales summary fields after its shared type and date fields.
     */
    protected function summarySelectFields(): string
    {
        return 'MAX(employee_name) AS employee_name,
            MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal,
            SUM(tax) AS tax,
            SUM(total) AS total,
            MAX(lbp_total) AS lbp_total,
            SUM(cost) AS cost,
            SUM(profit) AS profit,
            MAX(payment_type) AS payment_type,
            MAX(comment) AS comment';
    }

    /**
     * Applies the location and sale-type filters shared by Detailed Sales rows and totals.
     */
    protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void
    {
        $this->apply_filters($inputs, $builder);
    }

    /**
     * Applies Detailed Sales' location and sale-type conditions to a working-table query.
     */
    public function apply_filters(array $inputs, BaseBuilder $builder): void
    {
        if (($inputs['location_id'] ?? 'all') != 'all') {
            $builder->where('item_location', $inputs['location_id']);
        }
        $this->applyTypeFilter($inputs, $builder);
    }

    /**
     * Returns the location condition on a sale line, or an empty text for all locations.
     */
    protected function lineCondition(array $inputs): string
    {
        return ($inputs['location_id'] ?? 'all') != 'all'
            ? 'report_lines.item_location = ' . $this->db->escape($inputs['location_id'])
            : '';
    }

    /**
     * Returns one sale row with saved pound total and localized payment type.
     */
    public function getDataBySaleId(int $sale_id): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id, MAX(sale_time) AS sale_time, SUM(quantity_purchased) AS items_purchased,
            MAX(employee_name) AS employee_name, MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total, MAX(lbp_total) AS lbp_total,
            SUM(cost) AS cost, SUM(profit) AS profit, MAX(payment_type) AS payment_type,
            MAX(sale_status) AS sale_status, comment');
        $builder->where('sale_id', $sale_id);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale row could not be read.');
        }
        $row = $query->getRowArray();
        if ($row !== null && isset($row['payment_type'])) {
            $row['payment_type'] = localize_payment_type_summary((string) $row['payment_type']);
        }

        return $row;
    }

    /**
     * Returns one sale's grouped item lines with requested attribute values and display quantities.
     *
     * @param list<int> $definition_ids Attribute definitions shown in the report.
     *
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
     * Returns totals and the saved Lebanese pound total for matching sales.
     *
     * `lbp_total` is 0 when no sale matches, and null when any matching sale has no saved pound total.
     */
    public function getSummaryData(array $inputs): array
    {
        $summary              = parent::getSummaryData($inputs);
        $summary['lbp_total'] = complete_lbp_total($this->get_lbp_total_row($inputs));

        return $summary;
    }

    /**
     * Sums saved pound totals once per sale after the Detailed Sales filters are applied.
     *
     * @return array<string, int|string|null>|null
     */
    public function get_lbp_total_row(array $inputs): ?array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id, MAX(lbp_total) AS lbp_total');
        $this->apply_filters($inputs, $builder);
        $builder->groupBy('sale_id');
        $query = $this->db->query('SELECT SUM(matching_sales.lbp_total) AS lbp_total, COUNT(*) AS sale_count, SUM(matching_sales.lbp_total IS NULL) AS missing_count FROM (' . $builder->getCompiledSelect() . ') AS matching_sales');
        if (! $query) {
            throw new DatabaseException('Detailed sales pound totals could not be read.');
        }

        return $query->getRowArray();
    }
}
