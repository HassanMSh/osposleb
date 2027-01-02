<?php

namespace App\Models\Reports;

use CodeIgniter\Database\BaseBuilder;

/**
 * Provides the paged report for one employee.
 */
class Specific_employee extends Paged_sales_report
{
    /**
     * Returns the employee report summary and expandable line labels.
     */
    public function getDataColumns(): array
    {
        return [
            'summary' => [
                ['id' => lang('Reports.sale_id')],
                ['type_code'     => lang('Reports.code_type')],
                ['sale_time'     => lang('Reports.date'), 'sortable' => false],
                ['quantity'      => lang('Reports.quantity')],
                ['customer_name' => lang('Reports.sold_to')],
                ['subtotal'      => lang('Reports.subtotal'), 'sorter' => 'number_sorter'],
                ['tax'           => lang('Reports.tax'), 'sorter' => 'number_sorter'],
                ['total'         => lang('Reports.total'), 'sorter' => 'number_sorter'],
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
     * Returns summary fields used by the employee report.
     */
    protected function summarySelectFields(): string
    {
        return 'MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total,
            SUM(cost) AS cost, SUM(profit) AS profit,
            MAX(payment_type) AS payment_type, MAX(comment) AS comment';
    }

    /**
     * Applies employee and sale-type conditions to rows and totals.
     */
    protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void
    {
        if (($inputs['include_sale_filters'] ?? true) && isset($inputs['employee_id'])) {
            $builder->where('employee_id', $inputs['employee_id']);
        }
        $this->applyTypeFilter($inputs, $builder);
    }

    /**
     * Applies the employee filter to the light sale-key query.
     */
    protected function applyLightSaleFilters(array $inputs, BaseBuilder $builder): void
    {
        if (($inputs['include_sale_filters'] ?? true) && isset($inputs['employee_id'])) {
            $builder->where('sales.employee_id', $inputs['employee_id']);
        }
    }

    /**
     * Narrows the sales snapshot to this employee while retaining all selected sale lines.
     */
    public function getSnapshotCondition(array $inputs): ?string
    {
        $salesTable = $this->db->prefixTable('sales');

        return $salesTable . '.employee_id = ' . $this->db->escape($inputs['employee_id']);
    }
}
