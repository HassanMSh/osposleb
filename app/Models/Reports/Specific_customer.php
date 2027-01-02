<?php

namespace App\Models\Reports;

use CodeIgniter\Database\BaseBuilder;

/**
 * Provides the paged report for one customer, including legacy payment-label matching.
 */
class Specific_customer extends Paged_sales_report
{
    /**
     * Returns the customer report summary and expandable line labels.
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
     * Returns summary fields used by the customer report.
     */
    protected function summarySelectFields(): string
    {
        return 'MAX(employee_name) AS employee_name,
            SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total,
            SUM(cost) AS cost, SUM(profit) AS profit,
            MAX(payment_type) AS payment_type, MAX(comment) AS comment';
    }

    /**
     * Applies customer, payment, and sale-type conditions to rows and totals.
     */
    protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void
    {
        if (($inputs['include_sale_filters'] ?? true) && isset($inputs['customer_id'])) {
            $builder->where('customer_id', $inputs['customer_id']);
            if (($inputs['payment_type'] ?? 'all') == 'invoices') {
                $builder->where('sale_type', SALE_TYPE_INVOICE);
            } elseif (($inputs['payment_type'] ?? 'all') != 'all') {
                $this->wherePaymentType($builder, 'Sales.' . $inputs['payment_type']);
            }
        }
        $this->applyTypeFilter($inputs, $builder);
    }

    /**
     * Applies the customer and payment filters to the light sale-key query.
     */
    protected function applyLightSaleFilters(array $inputs, BaseBuilder $builder): void
    {
        if (! ($inputs['include_sale_filters'] ?? true) || ! isset($inputs['customer_id'])) {
            return;
        }
        $builder->where('sales.customer_id', $inputs['customer_id']);
        if (($inputs['payment_type'] ?? 'all') == 'invoices') {
            $builder->where('sales.sale_type', SALE_TYPE_INVOICE);
        } elseif (($inputs['payment_type'] ?? 'all') != 'all') {
            $paymentCondition = $this->paymentExistsCondition('Sales.' . $inputs['payment_type']);
            if ($paymentCondition !== '') {
                $builder->where($paymentCondition, null, false);
            }
        }
    }

    /**
     * Narrows the sales snapshot to this customer while retaining all of each selected sale's lines.
     */
    public function getSnapshotCondition(array $inputs): ?string
    {
        $salesTable = $this->db->prefixTable('sales');

        return $salesTable . '.customer_id = ' . $this->db->escape($inputs['customer_id']);
    }
}
