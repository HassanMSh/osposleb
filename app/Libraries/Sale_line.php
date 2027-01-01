<?php

namespace App\Libraries;

class Sale_line
{
    /**
     * Returns a saved row's cashier discount, and with a price of zero or more never more than the line is worth; 100% takes the exact worth by default.
     * Pass false to use the earlier plain rounded discount for a saved document.
     */
    public static function sql_discount_expression(string $table, int $decimals, bool $exact_free = true): string
    {
        $quantity      = "{$table}.quantity_purchased";
        $price         = "{$table}.item_unit_price";
        $discount      = "{$table}.discount";
        $type          = "{$table}.discount_type";
        $gross         = "({$quantity} * {$price} - {$table}.offer_discount)";
        $plain_gross   = "({$quantity} * {$price})";
        $offer_percent = self::sql_percent_discount_expression($gross, $price, $discount, $decimals, $exact_free);
        $plain_percent = self::sql_percent_discount_expression($plain_gross, $price, $discount, $decimals, $exact_free);

        return '(CASE WHEN ' . $table . '.offer_id IS NOT NULL THEN CASE WHEN ' . $type . ' = ' . PERCENT
            . " THEN {$offer_percent} ELSE ({$quantity} / {$table}.offer_quantity) * LEAST({$discount}, {$gross} / ({$quantity} / {$table}.offer_quantity)) END"
            . " ELSE CASE WHEN {$type} = " . PERCENT
            . " THEN {$plain_percent} ELSE {$quantity} * {$discount} END END)";
    }

    /**
     * Returns a saved line amount after cashier and whole-sale discounts. Exact 100% discounts use the line's worth by default;
     * pass false to read the amount saved under the earlier rounded-discount rule.
     */
    public static function sql_total_expression(string $table, int $decimals, bool $exact_free = true): string
    {
        $quantity       = "{$table}.quantity_purchased";
        $price          = "{$table}.item_unit_price";
        $discount       = self::sql_discount_expression($table, $decimals, $exact_free);
        $gross          = "({$quantity} * {$price} - {$table}.offer_discount)";
        $plain_discount = self::sql_percent_discount_expression("({$quantity} * {$price})", $price, "{$table}.discount", $decimals, $exact_free);

        return '(CASE WHEN ' . $table . '.offer_id IS NOT NULL THEN ' . $gross . ' - ' . $discount
            . " ELSE CASE WHEN {$table}.discount_type = " . PERCENT
            . " THEN {$quantity} * {$price} - {$plain_discount}"
            . " ELSE {$quantity} * ({$price} - {$table}.discount) END END) - {$table}.sale_discount_share";
    }

    /**
     * Returns the exact worth of a group of sale lines, like at the till: less than one cent below zero on sold lines, or
     * above zero on returned lines, is only the rest of a rounded discount and counts as zero. Pass false to use the
     * earlier rounded-discount rule for saved documents.
     */
    public static function sql_goods_expression(string $table, int $decimals, bool $exact_free = true): string
    {
        $line_total = self::sql_total_expression($table, $decimals, $exact_free);
        $sold       = "COALESCE(SUM(CASE WHEN {$table}.quantity_purchased >= 0 THEN {$line_total} ELSE 0 END), 0)";
        $returned   = "COALESCE(SUM(CASE WHEN {$table}.quantity_purchased < 0 THEN {$line_total} ELSE 0 END), 0)";
        $cent       = bcdiv('1', (string) (10 ** $decimals), $decimals);

        return "(CASE WHEN {$sold} < 0 AND {$sold} > -{$cent} THEN 0 ELSE {$sold} END"
            . " + CASE WHEN {$returned} > 0 AND {$returned} < {$cent} THEN 0 ELSE {$returned} END)";
    }

    /**
     * Returns saved line cost on the before-VAT basis when wholesale prices include VAT.
     */
    public static function sql_cost_expression(bool $costIncludesVat): string
    {
        $cost = 'sales_items.item_cost_price * sales_items.quantity_purchased';

        return $costIncludesVat
            ? 'SUM(' . $cost . ' / (1 + IFNULL(sales_items_taxes.percent, 0) / 100))'
            : 'SUM(' . $cost . ')';
    }

    /**
     * Returns the percent discount rounded to cents and with a price of zero or more never more than the line is worth; 100% takes the exact worth.
     */
    private static function sql_percent_discount_expression(string $gross, string $price, string $discount, int $decimals, bool $exact_free = true): string
    {
        if (! $exact_free) {
            return "ROUND({$gross} * {$discount} / 100, {$decimals})";
        }

        $unrounded = "({$gross} * {$discount} / 100)";
        $rounded   = "ROUND({$gross} * {$discount} / 100, {$decimals})";

        return "CASE WHEN {$price} >= 0 AND (({$gross} >= 0 AND {$unrounded} >= 0) OR ({$gross} < 0 AND {$unrounded} < 0))"
            . " AND ABS({$rounded}) > ABS({$gross}) AND ABS({$unrounded}) <= ABS({$gross}) THEN {$gross} WHEN {$discount} = 100 THEN {$gross} ELSE {$rounded} END";
    }

    /**
     * Returns saved sale TVA allocated to item lines using running currency rounding.
     *
     * The allocation is calculated for every line in the matching sale before callers apply stock-location
     * filters. When a sale-level tax row exists, the last line receives its remaining saved amount so the
     * allocated lines sum to that receipt's TVA. Older sales without that row use the rounded running amount.
     */
    public static function sql_saved_tax_allocation(
        string $sales_table,
        string $sales_items_table,
        string $sales_items_taxes_table,
        string $sales_taxes_table,
        string $where,
        int $decimals,
    ): string {
        // The till saves one row per tax name and rate, even if a return mixes included and added lines.
        $partition = 'grouped.sale_id, grouped.name, grouped.percent';
        $order     = 'grouped.item_location, grouped.line, grouped.item_id';

        return 'SELECT running.sale_id, running.item_id, running.line, running.name, running.percent, running.tax_type,
                CASE
                    WHEN saved_tax.sale_id IS NULL THEN ROUND(running.running_tax, ' . $decimals . ') - ROUND(COALESCE(running.tax_before, 0), ' . $decimals . ')
                    WHEN running.group_line = running.group_line_count THEN ROUND(saved_tax.saved_amount, ' . $decimals . ') - ROUND(COALESCE(running.tax_before, 0), ' . $decimals . ')
                    ELSE ROUND(running.running_tax, ' . $decimals . ') - ROUND(COALESCE(running.tax_before, 0), ' . $decimals . ')
                END AS tax_amount
            FROM (
                SELECT grouped.*,
                    SUM(grouped.item_tax_amount) OVER (PARTITION BY ' . $partition . ' ORDER BY ' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS running_tax,
                    SUM(grouped.item_tax_amount) OVER (PARTITION BY ' . $partition . ' ORDER BY ' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS tax_before,
                    ROW_NUMBER() OVER (PARTITION BY ' . $partition . ' ORDER BY ' . $order . ') AS group_line,
                    COUNT(*) OVER (PARTITION BY ' . $partition . ') AS group_line_count
                FROM (
                    SELECT item_taxes.sale_id, item_taxes.item_id, item_taxes.line, sales_items.item_location,
                        item_taxes.name, item_taxes.percent, item_taxes.tax_type, SUM(item_taxes.item_tax_amount) AS item_tax_amount
                    FROM ' . $sales_items_taxes_table . ' AS item_taxes
                    INNER JOIN ' . $sales_items_table . ' AS sales_items
                        ON sales_items.sale_id = item_taxes.sale_id AND sales_items.item_id = item_taxes.item_id AND sales_items.line = item_taxes.line
                    INNER JOIN ' . $sales_table . ' AS sales ON sales.sale_id = item_taxes.sale_id
                    WHERE ' . $where . '
                    GROUP BY item_taxes.sale_id, item_taxes.item_id, item_taxes.line, sales_items.item_location,
                        item_taxes.name, item_taxes.percent, item_taxes.tax_type
                ) AS grouped
            ) AS running
            LEFT JOIN (
                SELECT sale_taxes.sale_id, sale_taxes.name, sale_taxes.tax_rate AS percent, SUM(sale_taxes.sale_tax_amount) AS saved_amount
                FROM ' . $sales_taxes_table . ' AS sale_taxes
                INNER JOIN ' . $sales_table . ' AS sales ON sales.sale_id = sale_taxes.sale_id
                WHERE ' . $where . '
                GROUP BY sale_taxes.sale_id, sale_taxes.name, sale_taxes.tax_rate
            ) AS saved_tax
                ON saved_tax.sale_id = running.sale_id
                AND saved_tax.name = running.name
                AND saved_tax.percent = running.percent';
    }

    /**
     * Returns a query for each line's share of the rounded receipt total, in whole cents, so the lines of a sale add to
     * what was paid. It covers every line of the sales that match $where.
     *
     * A line gets the difference between the rounded total up to it and the rounded total before it. A line that is
     * already in whole cents keeps its amount when no line of the sale is returned or below zero.
     */
    public static function sql_paid_lines(string $sales_table, string $sales_items_table, string $where, int $decimals): string
    {
        $line_total = self::sql_total_expression('sales_items', $decimals);
        $cent       = bcdiv('1', (string) (10 ** $decimals), $decimals);
        $order      = 'calculated.line, calculated.item_id';

        // Less than one cent below zero on sold lines, or above zero on returned lines, counts as zero, like at the till.
        $goods = static fn (string $part): string => "(CASE WHEN running.sold_{$part} < 0 AND running.sold_{$part} > -{$cent} THEN 0 ELSE running.sold_{$part} END"
            . " + CASE WHEN running.returned_{$part} > 0 AND running.returned_{$part} < {$cent} THEN 0 ELSE running.returned_{$part} END)";

        return 'SELECT running.sale_id, running.item_id, running.line,
                CASE
                    WHEN running.line_total = ROUND(running.line_total, ' . $decimals . ') AND running.below = 0 THEN running.line_total
                    ELSE ROUND(' . $goods('through') . ', ' . $decimals . ') - ROUND(' . $goods('before') . ', ' . $decimals . ')
                END AS paid
            FROM (
                SELECT calculated.*,
                    COALESCE(SUM(CASE WHEN calculated.quantity_purchased >= 0 THEN calculated.line_total ELSE 0 END) OVER (PARTITION BY calculated.sale_id ORDER BY ' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW), 0) AS sold_through,
                    COALESCE(SUM(CASE WHEN calculated.quantity_purchased >= 0 THEN calculated.line_total ELSE 0 END) OVER (PARTITION BY calculated.sale_id ORDER BY ' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0) AS sold_before,
                    COALESCE(SUM(CASE WHEN calculated.quantity_purchased < 0 THEN calculated.line_total ELSE 0 END) OVER (PARTITION BY calculated.sale_id ORDER BY ' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW), 0) AS returned_through,
                    COALESCE(SUM(CASE WHEN calculated.quantity_purchased < 0 THEN calculated.line_total ELSE 0 END) OVER (PARTITION BY calculated.sale_id ORDER BY ' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0) AS returned_before,
                    MAX(CASE WHEN calculated.quantity_purchased < 0 OR calculated.line_total < 0 THEN 1 ELSE 0 END) OVER (PARTITION BY calculated.sale_id) AS below
                FROM (
                    SELECT sales_items.sale_id, sales_items.item_id, sales_items.line, sales_items.quantity_purchased,
                        CAST(' . $line_total . ' AS DECIMAL(65,30)) AS line_total
                    FROM ' . $sales_table . ' AS sales
                    INNER JOIN ' . $sales_items_table . ' AS sales_items ON sales.sale_id = sales_items.sale_id
                    WHERE ' . $where . '
                ) AS calculated
            ) AS running';
    }

    /**
     * Returns each matching sale's cent-rounded goods total without a window function.
     *
     * Sold and returned lines are kept separate so the same less-than-one-cent correction used by sql_goods_expression
     * is applied before the whole sale is rounded.
     */
    public static function sql_paid_sales(string $sales_table, string $sales_items_table, string $where, int $decimals): string
    {
        $line_total = self::sql_total_expression('sales_items', $decimals);
        $cent       = bcdiv('1', (string) (10 ** $decimals), $decimals);

        return 'SELECT sale_totals.sale_id, sale_totals.sale_time,
                ROUND(
                    CASE WHEN sale_totals.sold < 0 AND sale_totals.sold > -' . $cent . ' THEN 0 ELSE sale_totals.sold END
                    + CASE WHEN sale_totals.returned > 0 AND sale_totals.returned < ' . $cent . ' THEN 0 ELSE sale_totals.returned END,
                    ' . $decimals . '
                ) AS paid
            FROM (
                SELECT sales.sale_id, sales.sale_time,
                    COALESCE(SUM(CASE WHEN sales_items.quantity_purchased >= 0 THEN ' . $line_total . ' ELSE 0 END), 0) AS sold,
                    COALESCE(SUM(CASE WHEN sales_items.quantity_purchased < 0 THEN ' . $line_total . ' ELSE 0 END), 0) AS returned
                FROM ' . $sales_table . ' AS sales
                INNER JOIN ' . $sales_items_table . ' AS sales_items ON sales.sale_id = sales_items.sale_id
                WHERE (' . $where . ')
                GROUP BY sales.sale_id, sales.sale_time
            ) AS sale_totals';
    }
}
