<?php

namespace App\Models\Reports;

use Config\OSPOS;

class Summary_taxes extends Summary_report
{
    private array $config;

    public function __construct()
    {
        parent::__construct();
        $this->config = config(OSPOS::class)->settings;
    }

    /**
     * @return list<array>
     */
    protected function _get_data_columns(): array    // TODO: hungarian notation
    {
        return [
            ['tax_name' => lang('Reports.tax_name'), 'sortable' => false],
            ['tax_percent'  => lang('Reports.tax_percent'), 'sorter' => 'number_sorter'],
            ['report_count' => lang('Reports.sales'), 'sorter' => 'number_sorter'],
            ['subtotal'     => lang('Reports.subtotal'), 'sorter' => 'number_sorter'],
            ['tax'          => lang('Reports.tax'), 'sorter' => 'number_sorter'],
            ['total'        => lang('Reports.total'), 'sorter' => 'number_sorter'],
        ];
    }

    /**
     * Adds up unrounded line amounts per tax and rounds once at the end.
     *
     * Returns are shown as the combined figure minus sales, so that sales and returns always add up to the
     * combined figure to the cent. Decided by the owner on 2026-12-13.
     */
    public function getData(array $inputs): array
    {
        $decimals     = totals_decimals();
        $returns_only = $inputs['sale_type'] === 'returns';

        $sale_base = '((CASE WHEN sales_items.discount_type = ' . PERCENT
            . " THEN sales_items.quantity_purchased * sales_items.item_unit_price - ROUND(sales_items.quantity_purchased * sales_items.item_unit_price * sales_items.discount / 100, {$decimals})"
            . ' ELSE sales_items.quantity_purchased * (sales_items.item_unit_price - sales_items.discount) END) - sales_items.sale_discount_share)';

        if ($this->config['tax_included']) {
            $sale_total    = $sale_base;
            $sale_subtotal = '(' . $sale_base . ' * (100 / (100 + sales_items_taxes.percent)))';
        } else {
            $sale_total    = '(' . $sale_base . ' * (1 + (sales_items_taxes.percent / 100)))';
            $sale_subtotal = $sale_base;
        }

        $subquery_builder = $this->db->table('sales_items AS sales_items');
        $subquery_builder->select("name AS name, CONCAT(IFNULL(ROUND(percent, {$decimals}), 0), '%') AS percent, sales.sale_id AS sale_id, sales.sale_type AS sale_type, {$sale_subtotal} AS subtotal, IFNULL(sales_items_taxes.item_tax_amount, 0) AS tax, IFNULL({$sale_total}, {$sale_subtotal}) AS total", false);

        $subquery_builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
        $subquery_builder->join('sales_items_taxes AS sales_items_taxes', 'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line', 'left outer');

        if ($returns_only) {
            // Sales are needed as well, because returns are the combined figure minus sales.
            $inputs['sale_type'] = 'complete';
        }

        $this->_where($inputs, $subquery_builder);

        $columns = ['name', 'percent'];

        if ($returns_only) {
            $columns[] = 'COUNT(DISTINCT CASE WHEN sale_type = ' . SALE_TYPE_RETURN . ' THEN sale_id END) AS count';
        } else {
            $columns[] = 'COUNT(DISTINCT sale_id) AS count';
        }

        foreach (['subtotal', 'tax', 'total'] as $column) {
            $amount = "ROUND(SUM({$column}), {$decimals})";

            if ($returns_only) {
                $amount .= ' - ROUND(SUM(CASE WHEN sale_type = ' . SALE_TYPE_RETURN . " THEN 0 ELSE {$column} END), {$decimals})";
            }

            $columns[] = "{$amount} AS {$column}";
        }

        $builder = $this->db->newQuery()->fromSubquery($subquery_builder, 'temp_taxes');
        $builder->select(implode(', ', $columns), false);
        $builder->groupBy('percent, name');

        if ($returns_only) {
            $builder->having('count >', 0);
        }

        return $builder->get()->getResultArray();
    }
}
