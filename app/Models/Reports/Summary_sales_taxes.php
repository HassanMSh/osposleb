<?php

namespace App\Models\Reports;

class Summary_sales_taxes extends Summary_report
{
    /**
     * @return list<array>
     */
    protected function _get_data_columns(): array    // TODO: hungarian notation
    {
        return [
            ['reporting_authority' => lang('Reports.authority')],
            ['jurisdiction_name' => lang('Reports.jurisdiction')],
            ['tax_category'      => lang('Reports.tax_category')],
            ['tax_rate'          => lang('Reports.tax_rate'), 'sorter' => 'number_sorter'],
            ['tax'               => lang('Reports.tax'), 'sorter' => 'number_sorter'],
        ];
    }

    /**
     * Adds up the TVA saved on each receipt.
     */
    public function getData(array $inputs): array
    {
        // The saved TVA belongs to the whole receipt, so the location is applied through the receipt's lines.
        $receipt_inputs = ['location_id' => 'all'] + $inputs;

        // Built first, because starting another query makes the database class forget this query's table aliases.
        $location_query = $inputs['location_id'] === 'all' ? null : $this->getLocationTaxQuery($receipt_inputs, (int) $inputs['location_id']);

        $builder      = $this->db->table('sales_taxes AS sales_taxes');
        $tax_category = 'COALESCE(tax_categories.tax_category, sales_taxes.name)';
        $tax          = 'sales_taxes.sale_tax_amount';

        if ($location_query !== null) {
            $builder->join('(' . $location_query . ') AS location_taxes', 'sales_taxes.sale_id = location_taxes.sale_id AND sales_taxes.name = location_taxes.name AND sales_taxes.tax_rate = location_taxes.percent', 'inner');
            $tax = 'COALESCE(location_taxes.tax_up_to_location, sales_taxes.sale_tax_amount) - location_taxes.tax_before_location';
        }

        $builder->select('reporting_authority, jurisdiction_name, ' . $tax_category . ' AS tax_category, tax_rate, SUM(' . $tax . ') AS tax');
        $builder->join('sales AS sales', 'sales_taxes.sale_id = sales.sale_id', 'inner');
        $builder->join('tax_categories AS tax_categories', 'sales_taxes.tax_category_id = tax_categories.tax_category_id', 'left');
        $builder->join('tax_jurisdictions AS tax_jurisdictions', 'sales_taxes.jurisdiction_id = tax_jurisdictions.jurisdiction_id', 'left');
        $builder->groupBy('reporting_authority, jurisdiction_name, ' . $tax_category . ', tax_rate');
        $this->_where($receipt_inputs, $builder);

        $query = $builder->get();

        return $query->getResultArray();
    }

    /**
     * Builds the query that gives one stock location its part of each receipt's saved TVA.
     *
     * Locations are taken in order of their ID. A location's part is the rounded TVA up to and including it,
     * minus the rounded TVA before it. The last location on the receipt has no "up to" amount (null), so it runs
     * up to the saved TVA. The parts therefore always add up to the saved TVA. Decided by the owner on 2026-12-13.
     */
    private function getLocationTaxQuery(array $receipt_inputs, int $location_id): string
    {
        $decimals = totals_decimals();
        $builder  = $this->db->table('sales_items_taxes AS sales_items_taxes');

        $builder->select('sales_items_taxes.sale_id, sales_items_taxes.name, sales_items_taxes.percent');
        $builder->select("ROUND(SUM(CASE WHEN sales_items.item_location < {$location_id} THEN sales_items_taxes.item_tax_amount ELSE 0 END), {$decimals}) AS tax_before_location", false);
        $builder->select("CASE WHEN MAX(sales_items.item_location) > {$location_id} THEN ROUND(SUM(CASE WHEN sales_items.item_location <= {$location_id} THEN sales_items_taxes.item_tax_amount ELSE 0 END), {$decimals}) END AS tax_up_to_location", false);
        $builder->join('sales AS sales', 'sales_items_taxes.sale_id = sales.sale_id', 'inner');
        $builder->join('sales_items AS sales_items', 'sales_items_taxes.sale_id = sales_items.sale_id AND sales_items_taxes.item_id = sales_items.item_id AND sales_items_taxes.line = sales_items.line', 'inner');
        $this->_where($receipt_inputs, $builder);
        $builder->groupBy('sales_items_taxes.sale_id, sales_items_taxes.name, sales_items_taxes.percent');
        $builder->having("SUM(CASE WHEN sales_items.item_location = {$location_id} THEN 1 ELSE 0 END) > 0", null, false);

        return $builder->getCompiledSelect();
    }
}
