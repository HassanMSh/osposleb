<?php

namespace App\Libraries;

class Sale_line
{
    /**
     * Returns the cashier discount for a saved row while keeping old-row SQL unchanged.
     */
    public static function sql_discount_expression(string $table, int $decimals): string
    {
        $quantity = "{$table}.quantity_purchased";
        $price    = "{$table}.item_unit_price";
        $discount = "{$table}.discount";
        $type     = "{$table}.discount_type";
        $gross    = "({$quantity} * {$price} - {$table}.offer_discount)";

        return '(CASE WHEN ' . $table . '.offer_id IS NOT NULL THEN CASE WHEN ' . $type . ' = ' . PERCENT
            . " THEN ROUND({$gross} * {$discount} / 100, {$decimals}) ELSE ({$quantity} / {$table}.offer_quantity) * LEAST({$discount}, {$gross} / ({$quantity} / {$table}.offer_quantity)) END"
            . " ELSE CASE WHEN {$type} = " . PERCENT
            . " THEN ROUND({$quantity} * {$price} * {$discount} / 100, {$decimals}) ELSE {$quantity} * {$discount} END END)";
    }

    /**
     * Returns the line amount after cashier and whole-sale discounts.
     */
    public static function sql_total_expression(string $table, int $decimals): string
    {
        $quantity = "{$table}.quantity_purchased";
        $price    = "{$table}.item_unit_price";
        $discount = self::sql_discount_expression($table, $decimals);
        $gross    = "({$quantity} * {$price} - {$table}.offer_discount)";

        return '(CASE WHEN ' . $table . '.offer_id IS NOT NULL THEN ' . $gross . ' - ' . $discount
            . " ELSE CASE WHEN {$table}.discount_type = " . PERCENT
            . " THEN {$quantity} * {$price} - ROUND({$quantity} * {$price} * {$table}.discount / 100, {$decimals})"
            . " ELSE {$quantity} * ({$price} - {$table}.discount) END END) - {$table}.sale_discount_share";
    }
}
