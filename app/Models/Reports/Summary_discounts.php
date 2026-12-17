<?php

namespace App\Models\Reports;

use App\Libraries\Sale_line;
use Config\OSPOS;

class Summary_discounts extends Summary_report
{
    /**
     * @return list<array>
     */
    protected function _get_data_columns(): array    // TODO: Hungarian notation
    {
        return [
            ['discount' => lang('Reports.discount'), 'sorter' => 'number_sorter'],
            ['count' => lang('Reports.count')],
            ['total' => lang('Reports.total')],
        ];
    }

    public function getData(array $inputs): array
    {
        $config          = config(OSPOS::class)->settings;
        $decimals        = totals_decimals();
        $builder         = $this->db->table('sales_items AS sales_items');
        $discount_amount = Sale_line::sql_discount_expression('sales_items', $decimals);

        if ($inputs['discount_type'] == FIXED) {
            $builder->select("SUM(ROUND({$discount_amount}, {$decimals})) AS total, " . 'MAX(CONCAT("' . $config['currency_symbol'] . '",sales_items.discount)) AS discount');
            $builder->where('discount_type', FIXED);
        } elseif ($inputs['discount_type'] == PERCENT) {    // TODO: === ?
            $builder->select("SUM(ROUND({$discount_amount}, {$decimals})) AS total, MAX(CONCAT(sales_items.discount, \"%\")) AS discount");
            $builder->where('discount_type', PERCENT);
        }

        $builder->select('SUM(CASE WHEN sales_items.quantity_purchased > 0 THEN 1 ELSE 0 END) AS count');
        $builder->where('discount >', 0);
        $builder->groupBy('sales_items.discount');
        $builder->orderBy('sales_items.discount');

        $builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');

        $this->_where($inputs, $builder);    // TODO: Hungarian notation

        return $builder->get()->getResultArray();
    }
}
