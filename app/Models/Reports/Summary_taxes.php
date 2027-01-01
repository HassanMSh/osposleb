<?php

namespace App\Models\Reports;

use App\Libraries\Sale_line;
use App\Libraries\Tax_lib;
use Config\OSPOS;

class Summary_taxes extends Summary_report
{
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
     * Reports TVA allocated from each receipt's saved sale-level tax amount and its cent allocated line base.
     *
     * Returns are shown as the combined figure minus sales, so that sales and returns always add up to the
     * combined figure to the cent. Decided by the owner on 2026-12-13.
     */
    public function getData(array $inputs): array
    {
        $decimals            = totals_decimals();
        $returns_only        = $inputs['sale_type'] === 'returns';
        $requested_sale_type = $inputs['sale_type'];
        $config              = config(OSPOS::class)->settings;
        $where               = empty($config['date_or_time_format'])
            ? 'DATE(sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date'])
            : 'sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
        $batches = model(Sale_batches::class);
        $this->resetReportTables();
        $batches->fillPaidLines($where, $decimals);

        try {
            $batches->fill(
                'sales_tax_allocation_temp',
                'INDEX(sale_id, item_id, line)',
                $where,
                fn (string $batchWhere): string => Sale_line::sql_saved_tax_allocation(
                    $this->db->prefixTable('sales'),
                    $this->db->prefixTable('sales_items'),
                    $this->db->prefixTable('sales_items_taxes'),
                    $this->db->prefixTable('sales_taxes'),
                    $batchWhere,
                    $decimals,
                ),
            );

            $taxRows = Sale_batches::sqlSavedTaxRows(
                'SELECT allocated.* FROM ' . $this->db->prefixTable('sales_tax_allocation_temp') . ' AS allocated',
            );
            $this->db->query(
                'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_items_taxes_temp') .
                    ' (PRIMARY KEY(sale_id, item_id, line)) ENGINE=Aria TRANSACTIONAL=0 (' . $taxRows . ')',
            );

            $sale_base     = 'paid_lines.paid';
            $tax_amount    = 'IFNULL(allocated.tax_amount, 0)';
            $sale_subtotal = '(CASE WHEN allocated.tax_type = ' . Tax_lib::TAX_TYPE_INCLUDED . " THEN {$sale_base} - {$tax_amount} ELSE {$sale_base} END)";
            $sale_total    = '(CASE WHEN allocated.tax_type = ' . Tax_lib::TAX_TYPE_INCLUDED . " THEN {$sale_base} ELSE {$sale_base} + {$tax_amount} END)";

            $subquery_builder = $this->db->table('sales_items AS sales_items');
            $subquery_builder->select("allocated.name AS name, CONCAT(IFNULL(ROUND(allocated.percent, {$decimals}), 0), '%') AS percent, sales.sale_id AS sale_id, sales.sale_type AS sale_type, {$sale_subtotal} AS subtotal, {$tax_amount} AS tax, {$sale_total} AS total", false);
            $subquery_builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
            $subquery_builder->join(
                'sales_paid_lines_temp AS paid_lines',
                'sales_items.sale_id = paid_lines.sale_id AND sales_items.item_id = paid_lines.item_id AND sales_items.line = paid_lines.line',
                'inner',
            );
            $subquery_builder->join(
                'sales_tax_allocation_temp AS allocated',
                'sales_items.sale_id = allocated.sale_id AND sales_items.item_id = allocated.item_id AND sales_items.line = allocated.line',
                'left outer',
            );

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

            $rows = $builder->get()->getResultArray();
        } finally {
            $batches->drop('sales_tax_allocation_temp');
        }

        $adjustment_line = 'COALESCE(payments.sale_cash_adjustment, 0) <> 0 AND sales_items.line = (SELECT MIN(adjustment_line.line) FROM ' . $this->db->prefixTable('sales_items') . ' AS adjustment_line WHERE adjustment_line.sale_id = sales.sale_id)';
        $payments        = '(SELECT sale_id, SUM(CASE WHEN cash_adjustment = 1 THEN payment_amount ELSE 0 END) AS sale_cash_adjustment FROM ' . $this->db->prefixTable('sales_payments') . ' GROUP BY sale_id) AS payments';
        $adjustments     = $this->db->table('sales_items AS sales_items');
        $adjustments->select("ROUND(SUM(CASE WHEN {$adjustment_line} THEN payments.sale_cash_adjustment ELSE 0 END), {$decimals}) AS amount", false);
        $adjustments->select("COUNT(DISTINCT CASE WHEN {$adjustment_line} THEN sales.sale_id END) AS count", false);
        $adjustments->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
        $adjustments->join($payments, 'sales.sale_id = payments.sale_id', 'left outer', false);
        $adjustment_inputs              = $inputs;
        $adjustment_inputs['sale_type'] = $requested_sale_type;
        $this->_where($adjustment_inputs, $adjustments);
        $cash_adjustment = $adjustments->get()->getRowArray();

        if ((int) $cash_adjustment['count'] > 0) {
            $rows[] = [
                'name'     => lang('Reports.cash_rounding'),
                'percent'  => '',
                'count'    => (int) $cash_adjustment['count'],
                'subtotal' => (float) $cash_adjustment['amount'],
                'tax'      => 0.0,
                'total'    => (float) $cash_adjustment['amount'],
            ];
        }

        $this->preparedWhere = $where;

        return $rows;
    }
}
