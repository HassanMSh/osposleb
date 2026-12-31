<?php

namespace App\Models\Reports;

use App\Libraries\Sale_line;
use CodeIgniter\Database\BaseBuilder;
use Config\OSPOS;

abstract class Summary_report extends Report
{
    /**
     * Adds sale-cent allocated amounts, saved taxes, and costs to the report query.
     *
     * @param mixed $builder
     */
    private function __common_select(array $inputs, &$builder): void    // TODO: Hungarian notation
    {
        $config = config(OSPOS::class)->settings;
        // TODO: convert to using QueryBuilder. Use App/Models/Reports/Summary_taxes.php getData() as a reference template
        $where = '';    // TODO: Duplicated code

        if (empty($config['date_or_time_format'])) {
            $where .= 'DATE(sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']);
        } else {
            $where .= 'sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
        }

        $decimals = totals_decimals();

        $paid_lines = Sale_line::sql_paid_lines(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $where,
            $decimals,
        );
        $builder->join('(' . $paid_lines . ') AS paid_lines', 'sales_items.sale_id = paid_lines.sale_id AND sales_items.item_id = paid_lines.item_id AND sales_items.line = paid_lines.line', 'inner', false);

        $sale_price = 'paid_lines.paid';

        $sale_cost    = Sale_line::sql_cost_expression(! empty($config['receiving_cost_includes_vat'] ?? false));
        $tax          = 'IFNULL(SUM(sales_items_taxes.tax), 0)';
        $sales_tax    = 'IFNULL(SUM(sales_items_taxes.sales_tax), 0)';
        $internal_tax = 'IFNULL(SUM(sales_items_taxes.internal_tax), 0)';

        $adjustment_line = 'COALESCE(payments.sale_cash_adjustment, 0) <> 0 AND sales_items.line = (SELECT MIN(adjustment_line.line) FROM ' . $this->db->prefixTable('sales_items') . ' AS adjustment_line WHERE adjustment_line.sale_id = sales.sale_id)';
        $cash_adjustment = 'IFNULL(SUM(CASE WHEN ' . $adjustment_line . ' THEN payments.sale_cash_adjustment ELSE 0 END), 0)';

        $sale_subtotal = "ROUND(SUM({$sale_price}), {$decimals}) - {$internal_tax} + {$cash_adjustment}";
        $sale_total    = "ROUND(SUM({$sale_price}), {$decimals}) + {$sales_tax} + {$cash_adjustment}";

        $tax_allocation = Sale_line::sql_saved_tax_allocation(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $this->db->prefixTable('sales_items_taxes'),
            $this->db->prefixTable('sales_taxes'),
            $where,
            $decimals,
        );

        // Create a temporary table to contain the receipt-rounded tax allocated to each sale item.
        $this->db->query(
            'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_items_taxes_temp') .
                ' (INDEX(sale_id), INDEX(item_id)) ENGINE=MEMORY
            (
                SELECT allocated.sale_id AS sale_id,
                    allocated.item_id AS item_id,
                    allocated.line AS line,
                    SUM(allocated.tax_amount) AS tax,
                    SUM(allocated.percent) AS percent,
                    SUM(CASE WHEN allocated.tax_type = 0 THEN allocated.tax_amount ELSE 0 END) AS internal_tax,
                    SUM(CASE WHEN allocated.tax_type = 1 THEN allocated.tax_amount ELSE 0 END) AS sales_tax
                FROM (' . $tax_allocation . ') AS allocated
                GROUP BY allocated.sale_id, allocated.item_id, allocated.line
            )',
        );

        $this->db->query(
            'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_payments_temp') .
                ' (PRIMARY KEY(sale_id), INDEX(sale_id))
            (
                SELECT payments.sale_id AS sale_id,
                    SUM(CASE WHEN payments.cash_adjustment = 0 THEN payments.payment_amount ELSE 0 END) AS sale_payment_amount,
                    SUM(CASE WHEN payments.cash_adjustment = 1 THEN payments.payment_amount ELSE 0 END) AS sale_cash_adjustment,
                    SUM(payments.cash_refund) AS sale_cash_refund,
                    GROUP_CONCAT(CONCAT(payments.payment_type, " ", (payments.payment_amount - payments.cash_refund)) SEPARATOR ", ") AS payment_type
                FROM ' . $this->db->prefixTable('sales_payments') . ' AS payments
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales
                    ON sales.sale_id = payments.sale_id
                WHERE ' . $where . '
                GROUP BY sale_id
            )',
        );

        $builder->select("
                IFNULL({$sale_subtotal}, {$sale_total}) AS subtotal,
                {$tax} AS tax,
                IFNULL({$sale_total}, {$sale_subtotal}) AS total,
                {$sale_cost} AS cost,
                (IFNULL({$sale_subtotal}, {$sale_total}) - {$sale_cost}) AS profit
        ", false);

        // Report pages print every returned total, so the cost with VAT is added only for a caller that asks for it.
        if (! empty($inputs['include_cost_with_vat'])) {
            $builder->select(Sale_line::sql_cost_expression(false) . ' AS cost_with_vat');
        }
    }

    private function __common_from(BaseBuilder &$builder): void    // TODO: hungarian notation
    {
        $builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
        $builder->join(
            'sales_items_taxes_temp AS sales_items_taxes',
            'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line',
            'left outer',
        );
        $builder->join('sales_payments_temp AS payments', 'sales.sale_id = payments.sale_id', 'LEFT OUTER');
    }

    private function __common_where(array $inputs, &$builder): void
    {
        $config = config(OSPOS::class)->settings;

        // TODO: Probably going to need to rework these since you can't reference $builder without it's instantiation.
        if (empty($config['date_or_time_format'])) {    // TODO: Duplicated code
            $builder->where('DATE(sales.sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']));
        } else {
            $builder->where('sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date'])));
        }

        if ($inputs['location_id'] != 'all') {
            $builder->where('sales_items.item_location', $inputs['location_id']);
        }

        if ($inputs['sale_type'] == 'complete') {
            $builder->where('sales.sale_status', COMPLETED);
            $builder->groupStart();
            $builder->where('sales.sale_type', SALE_TYPE_POS);
            $builder->orWhere('sales.sale_type', SALE_TYPE_INVOICE);
            $builder->orWhere('sales.sale_type', SALE_TYPE_RETURN);
            $builder->groupEnd();
        } elseif ($inputs['sale_type'] == 'sales') {
            $builder->where('sales.sale_status', COMPLETED);
            $builder->groupStart();
            $builder->where('sales.sale_type', SALE_TYPE_POS);
            $builder->orWhere('sales.sale_type', SALE_TYPE_INVOICE);
            $builder->groupEnd();
        } elseif ($inputs['sale_type'] == 'quotes') {
            $builder->where('sales.sale_status', SUSPENDED);
            $builder->where('sales.sale_type', SALE_TYPE_QUOTE);
        } elseif ($inputs['sale_type'] == 'work_orders') {
            $builder->where('sales.sale_status', SUSPENDED);
            $builder->where('sales.sale_type', SALE_TYPE_WORK_ORDER);
        } elseif ($inputs['sale_type'] == 'canceled') {
            $builder->where('sales.sale_status', CANCELED);
        } elseif ($inputs['sale_type'] == 'returns') {
            $builder->where('sales.sale_status', COMPLETED);
            $builder->where('sales.sale_type', SALE_TYPE_RETURN);
        }
    }

    /**
     * Protected class interface implemented by derived classes where required
     */
    abstract protected function _get_data_columns(): array;    // TODO: hungarian notation

    protected function _select(array $inputs, BaseBuilder &$builder): void
    {
        $this->__common_select($inputs, $builder);
    }    // TODO: hungarian notation

    protected function _from(BaseBuilder &$builder): void
    {
        $this->__common_from($builder);
    }    // TODO: hungarian notation TODO: Do we need to pass &$builder to the __common_from()?

    protected function _where(array $inputs, BaseBuilder &$builder): void
    {
        $this->__common_where($inputs, $builder);
    }    // TODO: hungarian notation

    protected function _group_order(BaseBuilder &$builder): void
    {
    }    // TODO: hungarian notation

    /**
     * Public interface implementing the base abstract class,
     * in general it should not be extended unless there is a valid reason
     * like a non sale report (e.g. expenses)
     */
    public function getDataColumns(): array
    {
        return $this->_get_data_columns();
    }

    public function getData(array $inputs): array
    {
        $builder = $this->db->table('sales_items AS sales_items');

        $this->_select($inputs, $builder);
        $this->_from($builder);
        $this->_where($inputs, $builder);
        $this->_group_order($builder);

        $rows = $builder->get()->getResultArray();

        foreach ($rows as &$row) {
            if (isset($row['payment_type'])) {
                $row['payment_type'] = localize_payment_type_summary((string) $row['payment_type']);
            }
        }
        unset($row);

        return $rows;
    }

    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('sales_items AS sales_items');

        $this->__common_select($inputs, $builder);
        $this->__common_from($builder);
        $this->_where($inputs, $builder);

        return $builder->get()->getRowArray();
    }
}
