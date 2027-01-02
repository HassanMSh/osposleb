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
                lang('Reports.name'), lang('Reports.category'), lang('Reports.item_number'), lang('Reports.description'),
                lang('Reports.quantity'), lang('Reports.subtotal'), lang('Reports.tax'), lang('Reports.total'),
                lang('Reports.cost'), lang('Reports.profit'), lang('Reports.discount'),
            ],
            'details_rewards' => [lang('Reports.used'), lang('Reports.earned')],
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
     * Returns Detailed Sales' optional location predicate for its light key query.
     */
    protected function lightLineCondition(array $inputs, string $lineAlias, string $itemAlias): string
    {
        return ($inputs['location_id'] ?? 'all') != 'all'
            ? ' AND ' . $lineAlias . '.item_location = ' . $this->db->escape($inputs['location_id'])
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
     * Returns grouped attribute-aware lines for the legacy getData model shape.
     */
    protected function getDataLines(int $sale_id, array $inputs): array
    {
        return $this->getSaleLines($sale_id, $inputs['definition_ids'] ?? []);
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

    /**
     * Returns Detailed Sales' light list of matching sale ids.
     *
     * @return list<int>
     */
    public function getSaleIds(array $inputs): array
    {
        return array_map('intval', $this->getKeys($inputs));
    }

    /**
     * Returns the count and id sum for matching Detailed Sales totals.
     *
     * @return array{count: int, id_sum: int}
     */
    public function getSaleCheck(array $inputs): array
    {
        return $this->getRowCheck($inputs);
    }

    /**
     * Validates the legacy hyphen-separated Detailed Sales id parameter.
     *
     * @return list<int>|null
     */
    public static function validateSaleIds(string $value): ?array
    {
        return Paged_report::validateIntegerKeys($value);
    }
}
