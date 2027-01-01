<?php

namespace App\Models\Reports;

use App\Libraries\Sale_line;
use CodeIgniter\Model;
use InvalidArgumentException;

/**
 * Returns completed sale totals without allocating each sale's value across its item lines.
 */
class Sales_totals extends Model
{
    /**
     * Returns completed sale totals for one timestamp range, grouped by day, hour, or not grouped.
     *
     * @param string $start    Inclusive sale timestamp.
     * @param string $end      Inclusive sale timestamp.
     * @param string $grouping One of `total`, `day`, or `hour`.
     *
     * @return list<array{sale_date?: string, sale_hour?: string, total: string|null}> Totals in database decimal form.
     */
    public function getTotals(string $start, string $end, string $grouping = 'total'): array
    {
        if (! in_array($grouping, ['total', 'day', 'hour'], true)) {
            throw new InvalidArgumentException('Unsupported sales total grouping: ' . $grouping);
        }

        $where = 'sales.sale_status = ' . COMPLETED
            . ' AND sales.sale_type IN (' . SALE_TYPE_POS . ', ' . SALE_TYPE_INVOICE . ', ' . SALE_TYPE_RETURN . ')'
            . ' AND sales.sale_time BETWEEN ' . $this->db->escape($start) . ' AND ' . $this->db->escape($end);
        $paidSales = Sale_line::sql_paid_sales(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $where,
            totals_decimals(),
        );
        $decimals  = totals_decimals();
        $taxTotals = $this->hasSalesTaxOnTop($where)
            ? $this->sqlSalesTaxTotals($where, $decimals)
            : null;
        $cashTotals = 'SELECT payments.sale_id, SUM(payments.payment_amount) AS cash_rounding
            FROM ' . $this->db->prefixTable('sales_payments') . ' AS payments
            INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales ON sales.sale_id = payments.sale_id
            WHERE (' . $where . ') AND payments.cash_adjustment = 1
            GROUP BY payments.sale_id';

        $groupSelect = match ($grouping) {
            'day'   => 'DATE(paid_sales.sale_time) AS sale_date, ',
            'hour'  => "DATE_FORMAT(paid_sales.sale_time, '%Y-%m-%d %H') AS sale_hour, ",
            default => '',
        };
        $salesTax        = $taxTotals === null ? '' : ' + COALESCE(SUM(sales_tax.sales_tax), 0)';
        $totalExpression = 'ROUND(COALESCE(SUM(paid_sales.paid), 0), ' . $decimals . ')' . $salesTax . ' + COALESCE(SUM(cash_totals.cash_rounding), 0) AS total';
        $query           = 'SELECT ' . $groupSelect . $totalExpression
            . ' FROM (' . $paidSales . ') AS paid_sales'
            . ($taxTotals === null ? '' : ' LEFT JOIN (' . $taxTotals . ') AS sales_tax ON paid_sales.sale_id = sales_tax.sale_id')
            . ' LEFT JOIN (' . $cashTotals . ') AS cash_totals ON paid_sales.sale_id = cash_totals.sale_id';

        if ($grouping === 'day') {
            $query .= ' GROUP BY sale_date ORDER BY sale_date';
        } elseif ($grouping === 'hour') {
            $query .= ' GROUP BY sale_hour ORDER BY sale_hour';
        }

        $rows = $this->db->query($query)->getResultArray();

        if ($grouping === 'total' && $rows === []) {
            return [['total' => '0']];
        }

        return $rows;
    }

    /**
     * Checks for a matching line whose saved tax is added on top of its line amount.
     */
    private function hasSalesTaxOnTop(string $where): bool
    {
        $result = $this->db->query(
            'SELECT EXISTS (
                SELECT 1
                FROM ' . $this->db->prefixTable('sales_items_taxes') . ' AS item_taxes
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales ON sales.sale_id = item_taxes.sale_id
                WHERE (' . $where . ') AND item_taxes.tax_type = 1
                LIMIT 1
            ) AS has_tax',
        )->getRowArray();

        return (int) ($result['has_tax'] ?? 0) === 1;
    }

    /**
     * Builds each sale's tax-on-top amount, using saved sale tax where it exists and allocating only mixed tax groups.
     */
    private function sqlSalesTaxTotals(string $where, int $decimals): string
    {
        $salesTable      = $this->db->prefixTable('sales');
        $salesItemsTable = $this->db->prefixTable('sales_items');
        $itemTaxesTable  = $this->db->prefixTable('sales_items_taxes');
        $saleTaxesTable  = $this->db->prefixTable('sales_taxes');
        $taxGroups       = 'SELECT item_taxes.sale_id, item_taxes.name, item_taxes.percent,
                SUM(item_taxes.item_tax_amount) AS item_tax_amount,
                MIN(item_taxes.tax_type) AS min_tax_type,
                MAX(item_taxes.tax_type) AS max_tax_type
            FROM ' . $itemTaxesTable . ' AS item_taxes
            INNER JOIN ' . $salesTable . ' AS sales ON sales.sale_id = item_taxes.sale_id
            WHERE (' . $where . ')
            GROUP BY item_taxes.sale_id, item_taxes.name, item_taxes.percent';
        $savedTaxTotals = 'SELECT sale_taxes.sale_id, sale_taxes.name, sale_taxes.tax_rate AS percent,
                SUM(sale_taxes.sale_tax_amount) AS saved_amount
            FROM ' . $saleTaxesTable . ' AS sale_taxes
            INNER JOIN ' . $salesTable . ' AS sales ON sales.sale_id = sale_taxes.sale_id
            WHERE (' . $where . ')
            GROUP BY sale_taxes.sale_id, sale_taxes.name, sale_taxes.tax_rate';
        $mixedWhere = '(' . $where . ') AND sales.sale_id IN (
            SELECT mixed_groups.sale_id
            FROM (
                SELECT mixed_item_taxes.sale_id
                FROM ' . $itemTaxesTable . ' AS mixed_item_taxes
                INNER JOIN ' . $salesItemsTable . ' AS mixed_items
                    ON mixed_items.sale_id = mixed_item_taxes.sale_id
                    AND mixed_items.item_id = mixed_item_taxes.item_id
                    AND mixed_items.line = mixed_item_taxes.line
                INNER JOIN ' . $salesTable . ' AS sales ON sales.sale_id = mixed_item_taxes.sale_id
                WHERE (' . $where . ')
                GROUP BY mixed_item_taxes.sale_id, mixed_item_taxes.name, mixed_item_taxes.percent
                HAVING MIN(mixed_item_taxes.tax_type) <> MAX(mixed_item_taxes.tax_type)
            ) AS mixed_groups
        )';
        $mixedAllocation = Sale_line::sql_saved_tax_allocation(
            $salesTable,
            $salesItemsTable,
            $itemTaxesTable,
            $saleTaxesTable,
            $mixedWhere,
            $decimals,
        );
        $mixedTaxTotals = 'SELECT allocated.sale_id, allocated.name, allocated.percent,
                SUM(CASE WHEN allocated.tax_type = 1 THEN allocated.tax_amount ELSE 0 END) AS sales_tax
            FROM (' . $mixedAllocation . ') AS allocated
            GROUP BY allocated.sale_id, allocated.name, allocated.percent';

        return 'SELECT tax_groups.sale_id,
                SUM(CASE
                    WHEN tax_groups.min_tax_type = 1 AND tax_groups.max_tax_type = 1
                        THEN COALESCE(ROUND(saved_tax.saved_amount, ' . $decimals . '), ROUND(tax_groups.item_tax_amount, ' . $decimals . '))
                    WHEN tax_groups.min_tax_type <> tax_groups.max_tax_type
                        THEN COALESCE(mixed_tax.sales_tax, 0)
                    ELSE 0
                END) AS sales_tax
            FROM (' . $taxGroups . ') AS tax_groups
            LEFT JOIN (' . $savedTaxTotals . ') AS saved_tax
                ON saved_tax.sale_id = tax_groups.sale_id
                AND saved_tax.name = tax_groups.name
                AND saved_tax.percent = tax_groups.percent
            LEFT JOIN (' . $mixedTaxTotals . ') AS mixed_tax
                ON mixed_tax.sale_id = tax_groups.sale_id
                AND mixed_tax.name = tax_groups.name
                AND mixed_tax.percent = tax_groups.percent
            GROUP BY tax_groups.sale_id';
    }
}
