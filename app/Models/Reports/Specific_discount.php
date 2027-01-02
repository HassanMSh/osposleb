<?php

namespace App\Models\Reports;

use CodeIgniter\Database\BaseBuilder;

/**
 * Provides the paged report for sale lines meeting the selected discount threshold and type.
 */
class Specific_discount extends Paged_sales_report
{
    /**
     * Returns the discount report summary and expandable line labels.
     */
    public function getDataColumns(): array
    {
        return [
            'summary' => [
                ['id' => lang('Reports.sale_id')], ['type_code' => lang('Reports.code_type')],
                ['sale_time' => lang('Reports.date'), 'sortable' => false], ['quantity' => lang('Reports.quantity')],
                ['employee_name' => lang('Reports.sold_by')], ['customer_name' => lang('Reports.sold_to')],
                ['subtotal' => lang('Reports.subtotal'), 'sorter' => 'number_sorter'], ['tax' => lang('Reports.tax'), 'sorter' => 'number_sorter'],
                ['total' => lang('Reports.total'), 'sorter' => 'number_sorter'], ['cost' => lang('Reports.cost'), 'sorter' => 'number_sorter'],
                ['profit' => lang('Reports.profit'), 'sorter' => 'number_sorter'], ['payment_type' => lang('Reports.payment_type'), 'sortable' => false],
                ['comment' => lang('Reports.comments')],
            ],
            'details' => [
                lang('Reports.name'), lang('Reports.category'), lang('Reports.item_number'), lang('Reports.description'),
                lang('Reports.quantity'), lang('Reports.subtotal'), lang('Reports.tax'), lang('Reports.total'),
                lang('Reports.cost'), lang('Reports.profit'), lang('Reports.discount'),
            ],
            'details_rewards' => [lang('Reports.used'), lang('Reports.earned')],
        ];
    }

    /**
     * Returns summary fields used by the discount report.
     */
    protected function summarySelectFields(): string
    {
        return 'MAX(employee_name) AS employee_name, MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total,
            SUM(cost) AS cost, SUM(profit) AS profit,
            MAX(payment_type) AS payment_type, MAX(comment) AS comment';
    }

    /**
     * Applies the matching discount-line filter and selected sale type to report rows and totals.
     */
    protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void
    {
        $builder->where('discount >=', $inputs['discount']);
        $builder->where('discount_type', $inputs['discount_type']);
        $this->applyTypeFilter($inputs, $builder);
    }

    /**
     * Returns the matching discount-line predicate for light key and snapshot queries.
     */
    protected function lightLineCondition(array $inputs, string $lineAlias, string $itemAlias): string
    {
        return ' AND ' . $lineAlias . '.discount >= ' . $this->db->escape($inputs['discount'])
            . ' AND ' . $lineAlias . '.discount_type = ' . $this->db->escape($inputs['discount_type']);
    }

    /**
     * Narrows the sales snapshot to sales having at least one matching discount line.
     */
    public function getSnapshotCondition(array $inputs): ?string
    {
        $salesTable = $this->db->prefixTable('sales');
        $itemsTable = $this->db->prefixTable('sales_items');
        $catalog    = $this->db->prefixTable('items');

        return 'EXISTS (SELECT 1 FROM ' . $itemsTable . ' AS snapshot_items'
            . ' INNER JOIN ' . $catalog . ' AS snapshot_catalog ON snapshot_catalog.item_id = snapshot_items.item_id'
            . ' WHERE snapshot_items.sale_id = ' . $salesTable . '.sale_id'
            . ' AND snapshot_items.discount >= ' . $this->db->escape($inputs['discount'])
            . ' AND snapshot_items.discount_type = ' . $this->db->escape($inputs['discount_type']) . ')';
    }
}
