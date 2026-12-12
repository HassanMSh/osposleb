<?php

use App\Libraries\Tax_lib;
use Config\OSPOS;

/**
 * Converts a dollar amount to Lebanese pounds, rounded to a whole pound.
 *
 * The returned amount is for display only. It must not be stored as a sale,
 * payment, report, or cash-drawer value.
 *
 * @param float|int|string|null $dollar_amount Dollar amount to convert.
 *
 * @return int Lebanese pound amount.
 */
function to_lbp(float|int|string|null $dollar_amount): int
{
    if ($dollar_amount === null || ! is_numeric($dollar_amount)) {
        return 0;
    }

    $config = config(OSPOS::class)->settings;
    $rate   = (float) ($config['lbp_exchange_rate'] ?? 0);

    return (int) round((float) $dollar_amount * $rate, 0, PHP_ROUND_HALF_UP);
}

/**
 * Rounds a pound amount to the nearest 1,000 LL, with 500 LL going away from zero.
 *
 * The amount is first rounded to a whole pound, then integer division applies
 * the thousands rule so floating point noise cannot change a 500 LL boundary.
 *
 * @param float|int|string|null $pound_amount Amount in Lebanese pounds.
 *
 * @return int Amount rounded to thousands.
 */
function round_lbp_to_thousand(float|int|string|null $pound_amount): int
{
    if ($pound_amount === null || ! is_numeric($pound_amount)) {
        return 0;
    }

    $whole_pounds = (int) round((float) $pound_amount, 0, PHP_ROUND_HALF_UP);
    $magnitude    = abs($whole_pounds);
    $rounded      = intdiv($magnitude + 500, 1000) * 1000;

    return $whole_pounds < 0 ? -$rounded : $rounded;
}

/**
 * Rounds a pound amount to a whole pound, with half-pound values away from zero.
 *
 * @param float|int|string|null $pound_amount Amount in Lebanese pounds.
 *
 * @return int Amount rounded to whole pounds.
 */
function round_lbp_to_whole_pound(float|int|string|null $pound_amount): int
{
    if ($pound_amount === null || ! is_numeric($pound_amount)) {
        return 0;
    }

    return (int) round((float) $pound_amount, 0, PHP_ROUND_HALF_UP);
}

/**
 * Returns the exchange rate to save with a completed sale, or null when no usable rate is set.
 *
 * A sale saved with a null rate also saves a null pound total, so reports show it as unknown.
 *
 * @param float|int|string|null $rate Lebanese pounds per dollar.
 *
 * @return float|null Rate above zero, or null.
 */
function lbp_rate_to_save(float|int|string|null $rate): ?float
{
    if ($rate === null || ! is_numeric($rate) || (float) $rate <= 0) {
        return null;
    }

    return (float) $rate;
}

/**
 * Builds display prices for cart lines and the sum of their rounded pound totals.
 *
 * The customer unit includes the discounted line amount and only excluded tax.
 * The separate price unit is the line's editable base price. Zero-quantity lines
 * keep that base price for display and have a zero line total.
 *
 * @param array            $cart       Cart lines keyed by line id.
 * @param array            $item_taxes Per-line tax rows returned by Tax_lib::get_taxes().
 * @param float|int|string $rate       Lebanese pounds per dollar.
 *
 * @return array{lines: array, total: int, sale_discount_reduction_lbp: int} Rounded line values and sale total.
 */
function get_lbp_cart_totals(array $cart, array $item_taxes, float|int|string $rate): array
{
    $exchange_rate          = is_numeric($rate) ? (float) $rate : 0.0;
    $excluded_taxes_by_line = [];
    $excluded_rates_by_line = [];
    $excluded_rate_by_line  = [];

    foreach ($item_taxes as $tax) {
        if (($tax['tax_type'] ?? null) !== Tax_lib::TAX_TYPE_EXCLUDED) {
            continue;
        }

        $line                          = (string) ($tax['line'] ?? '');
        $excluded_taxes_by_line[$line] = ($excluded_taxes_by_line[$line] ?? 0.0) + (float) ($tax['item_tax_amount'] ?? 0);
    }

    foreach ($item_taxes as $tax) {
        if (($tax['tax_type'] ?? null) !== Tax_lib::TAX_TYPE_EXCLUDED) {
            continue;
        }
        $line = (string) ($tax['line'] ?? '');
        $key  = $line . ':' . (string) ($tax['name'] ?? '') . ':' . (string) ($tax['percent'] ?? '0') . ':' . (string) ($tax['cascade_sequence'] ?? '0') . ':' . (string) ($tax['jurisdiction_id'] ?? '') . ':' . (string) ($tax['tax_category_id'] ?? '');
        if (isset($excluded_rates_by_line[$line][$key])) {
            continue;
        }
        $excluded_rates_by_line[$line][$key] = true;
        $excluded_rate_by_line[$line]        = ($excluded_rate_by_line[$line] ?? 0.0) + (float) ($tax['percent'] ?? 0);
    }

    $lines                      = [];
    $total                      = 0;
    $all_lines_fully_discounted = $cart !== [];

    foreach ($cart as $line_key => $item) {
        $quantity               = (float) ($item['quantity'] ?? 0);
        $price                  = (float) ($item['price'] ?? 0);
        $discounted_total       = (float) ($item['discounted_total'] ?? 0);
        $sale_discount_share    = (float) ($item['sale_discount_share'] ?? 0);
        $excluded_tax_total     = $excluded_taxes_by_line[(string) ($item['line'] ?? $line_key)] ?? 0.0;
        $excluded_tax_rate      = $excluded_rate_by_line[(string) ($item['line'] ?? $line_key)] ?? 0.0;
        $baseline_total_usd     = $discounted_total + $excluded_tax_total + ($sale_discount_share * $excluded_tax_rate / 100);
        $customer_paid_unit_usd = $quantity == 0.0
            ? $price
            : $baseline_total_usd / $quantity;
        $customer_paid_total_usd = $quantity == 0.0 ? 0.0 : $baseline_total_usd;
        $price_unit_lbp          = round_lbp_to_thousand($price * $exchange_rate);
        $customer_unit_lbp       = round_lbp_to_thousand($customer_paid_unit_usd * $exchange_rate);
        $line_total_lbp          = $quantity == 0.0
            ? 0
            : (int) round($customer_unit_lbp * $quantity, 0, PHP_ROUND_HALF_UP);

        $lines[$line_key] = [
            'price_unit_lbp'         => $price_unit_lbp,
            'price_unit_usd'         => $price,
            'customer_unit_lbp'      => $customer_unit_lbp,
            'customer_unit_usd'      => $customer_paid_unit_usd,
            'line_total_lbp'         => $line_total_lbp,
            'line_total_usd'         => $customer_paid_total_usd,
            'discounted_total_usd'   => $discounted_total,
            'excluded_tax_total_usd' => $excluded_tax_total,
        ];
        $total += $line_total_lbp;

        if ($quantity != 0.0 && abs($sale_discount_share - $discounted_total) > 0.00000001) {
            $all_lines_fully_discounted = false;
        }
    }

    $discount_data = get_sale_discount_lbp_reduction($cart, $item_taxes, $rate);
    $reduction     = $discount_data['reduction'];
    if ($all_lines_fully_discounted && $cart !== []) {
        $reduction = $total;
    }

    return [
        'lines'                       => $lines,
        'total'                       => $total - $reduction,
        'sale_discount_reduction_lbp' => $reduction,
    ];
}

/**
 * Calculates the LL value removed by the whole-sale discount. A fixed LL amount is
 * allocated by the saved dollar shares before excluded TVA; percent discounts apply
 * to each line's discounted base and excluded TVA. The final reduction rounds to 1,000 LL.
 * Return carts use their saved source discount and keep the sign of each return quantity.
 *
 * @return array{reduction: int, dollars: float} LL reduction and the saved dollar shares.
 */
function get_sale_discount_lbp_reduction(array $cart, array $item_taxes, float|int|string $rate): array
{
    $exchange_rate = is_numeric($rate) ? (float) $rate : 0.0;
    if ($exchange_rate <= 0 || $cart === []) {
        return ['reduction' => 0, 'dollars' => 0.0];
    }

    $sale_discount_value = null;
    $sale_discount_type  = null;
    $return_share_total  = null;
    $return_cart         = false;

    foreach ($cart as $item) {
        if (isset($item['sale_discount_return_value'], $item['sale_discount_return_type'])) {
            $sale_discount_value = (string) $item['sale_discount_return_value'];
            $sale_discount_type  = (int) $item['sale_discount_return_type'];
            $return_share_total  = (string) ($item['sale_discount_return_share_total'] ?? '0.00');
            $return_cart         = true;
            break;
        }
    }
    if ($sale_discount_value === null) {
        // Live discounts are supplied as lightweight cart metadata by Sale_lib::set_cart().
        foreach ($cart as $item) {
            if (isset($item['sale_discount_value'], $item['sale_discount_type'])) {
                $sale_discount_value = (string) $item['sale_discount_value'];
                $sale_discount_type  = (int) $item['sale_discount_type'];
                break;
            }
        }
    }

    $discount = is_string($sale_discount_value) && is_numeric($sale_discount_value) ? (float) $sale_discount_value : 0.0;
    if ($discount <= 0 || $sale_discount_type === null) {
        return ['reduction' => 0, 'dollars' => 0.0];
    }

    $tax_rates = [];
    $seen      = [];

    foreach ($item_taxes as $tax) {
        if (($tax['tax_type'] ?? null) !== Tax_lib::TAX_TYPE_EXCLUDED) {
            continue;
        }
        $line = (string) ($tax['line'] ?? '');
        $key  = $line . ':' . (string) ($tax['name'] ?? '') . ':' . (string) ($tax['percent'] ?? '0') . ':' . (string) ($tax['cascade_sequence'] ?? '0') . ':' . (string) ($tax['jurisdiction_id'] ?? '') . ':' . (string) ($tax['tax_category_id'] ?? '');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key]       = true;
        $tax_rates[$line] = ($tax_rates[$line] ?? 0.0) + (float) ($tax['percent'] ?? 0);
    }

    $discount_total = 0.0;
    $line_bases     = [];
    $line_shares    = [];

    foreach ($cart as $line_key => $item) {
        if ($return_cart && empty($item['sale_discount_frozen'])) {
            continue;
        }
        $line                   = (string) ($item['line'] ?? $line_key);
        $base                   = (float) ($item['discounted_total'] ?? 0);
        $share                  = (float) ($item['sale_discount_share'] ?? 0);
        $tax_factor             = 1 + (($tax_rates[$line] ?? 0.0) / 100);
        $line_bases[$line_key]  = [$base, $tax_factor];
        $line_shares[$line_key] = $share;
        $discount_total += $share;
    }

    $reduction_lbp = 0.0;
    if ($sale_discount_type === FIXED) {
        $denominator = $return_share_total !== null ? abs((float) $return_share_total) : abs($discount_total);
        if ($denominator <= 0.0) {
            return ['reduction' => 0, 'dollars' => 0.0];
        }

        $effective_discount = $discount;
        if ($return_share_total === null) {
            $effective_discount = min($discount, abs($discount_total) * $exchange_rate);
        }

        foreach ($line_bases as $key => [, $tax_factor]) {
            $share = $line_shares[$key];
            $reduction_lbp += $effective_discount * ($share / $denominator) * $tax_factor;
        }
    } else {
        foreach ($line_bases as [$base, $tax_factor]) {
            $reduction_lbp += $base * $exchange_rate * ($discount / 100) * $tax_factor;
        }
    }

    return [
        'reduction' => round_lbp_to_thousand($reduction_lbp),
        'dollars'   => $discount_total,
    ];
}

/**
 * Returns a report's pound sum only when every sale in the group has a saved pound total.
 *
 * @param array|null $lbp_row Row with lbp_total (sum) and missing_count (sales without a saved total), or null.
 *
 * @return int|null Pound total, 0 for a group without sales, or null when it is unknown.
 */
function complete_lbp_total(?array $lbp_row): ?int
{
    if ($lbp_row === null || (int) ($lbp_row['missing_count'] ?? 0) > 0) {
        return null;
    }

    return (int) ($lbp_row['lbp_total'] ?? 0);
}

/**
 * Builds rounded Lebanese pound unit prices, line totals, and a receiving total.
 *
 * @param array            $cart     Cart lines keyed by line id.
 * @param float|int|string $rate     Lebanese pounds per dollar.
 * @param string|null      $currency Selected currency; null keeps the former saved-receiving calculation.
 *
 * @return array{lines: array, subtotal: int, vat: int, total: int} Rounded pound values for the receiving.
 */
function get_receiving_lbp_totals(array $cart, float|int|string $rate, ?string $currency = null): array
{
    $exchange_rate = is_numeric($rate) ? (float) $rate : 0.0;
    $lines         = [];
    $total         = 0;
    $subtotal      = 0;
    $vat_total     = 0;

    foreach ($cart as $line => $item) {
        $price              = is_numeric($item['price'] ?? null) ? (float) $item['price'] : 0.0;
        $line_total         = is_numeric($item['total'] ?? null) ? (float) $item['total'] : 0.0;
        $receiving_quantity = is_numeric($item['receiving_quantity'] ?? null) ? (float) $item['receiving_quantity'] : 0.0;
        $quantity           = (float) ($item['quantity'] ?? 0) * ($receiving_quantity != 0 ? $receiving_quantity : 1.0);
        $customer_unit_usd  = $quantity == 0.0 ? $price : $line_total / $quantity;
        $price_lbp          = round_lbp_to_thousand($price * $exchange_rate);
        if ($currency === null) {
            $customer_unit_lbp = round_lbp_to_thousand($customer_unit_usd * $exchange_rate);
            $total_lbp         = $quantity == 0.0
                ? 0
                : (int) round($customer_unit_lbp * $quantity, 0, PHP_ROUND_HALF_UP);
            $net_lbp      = $total_lbp;
            $vat_lbp      = 0;
            $discount_lbp = round_lbp_to_thousand((float) ($item['discount'] ?? 0) * $exchange_rate);
        } elseif ($currency === 'LBP') {
            $free_units    = (float) ($item['free_quantity'] ?? 0);
            $paid_quantity = (float) ($item['quantity'] ?? 0) - $free_units;
            $paid_units    = $paid_quantity * $receiving_quantity;
            $gross_lbp     = $price_lbp * $paid_units;
            $discount_lbp  = ($item['discount_type'] ?? FIXED) == PERCENT
                ? (int) round($gross_lbp * (float) ($item['discount'] ?? 0) / 100, 0, PHP_ROUND_HALF_UP)
                : round_lbp_to_thousand((float) ($item['discount'] ?? 0) * $exchange_rate);
            $net_lbp   = (int) round($gross_lbp - $discount_lbp, 0, PHP_ROUND_HALF_UP);
            $vat_lbp   = round_lbp_to_whole_pound($net_lbp * (float) ($item['vat_rate'] ?? 0) / 100);
            $total_lbp = round_lbp_to_whole_pound($net_lbp + $vat_lbp);
        } else {
            $net_lbp      = round_lbp_to_thousand((float) ($item['net'] ?? $line_total) * $exchange_rate);
            $total_lbp    = round_lbp_to_thousand($line_total * $exchange_rate);
            $vat_lbp      = $total_lbp - $net_lbp;
            $discount_lbp = round_lbp_to_thousand((float) ($item['discount'] ?? 0) * $exchange_rate);
        }

        $lines[$line] = [
            'price_lbp'    => $price_lbp,
            'discount_lbp' => $discount_lbp,
            'subtotal_lbp' => $net_lbp,
            'vat_lbp'      => $vat_lbp,
            'total_lbp'    => $total_lbp,
        ];
        $subtotal += $net_lbp;
        $vat_total += $vat_lbp;
        $total += $total_lbp;
    }

    return ['lines' => $lines, 'subtotal' => $subtotal, 'vat' => $vat_total, 'total' => $total];
}

/**
 * Builds the pound figures for a stored sale, such as a reprinted or emailed receipt.
 *
 * A sale saved with its pound total and exchange rate shows that total, and its line figures use the saved rate.
 * A sale without them, such as one completed before they were saved, uses today's rate for everything.
 *
 * @param array                 $cart        Cart lines rebuilt from the stored sale.
 * @param array                 $item_taxes  Per-line tax rows returned by Tax_lib::get_taxes().
 * @param array|null            $sale_info   Sale row with lbp_total and lbp_exchange_rate, or null.
 * @param float|int|string|null $config_rate Current Lebanese pounds per dollar setting.
 *
 * @return array{rate: float|int|string, lbp_totals: array, total: int} Rate used, line values, and the pound total.
 */
function get_stored_sale_lbp_totals(array $cart, array $item_taxes, ?array $sale_info, float|int|string|null $config_rate): array
{
    $saved_rate  = lbp_rate_to_save($sale_info['lbp_exchange_rate'] ?? null);
    $saved_total = $sale_info['lbp_total'] ?? null;
    $has_saved   = $saved_rate !== null && is_numeric($saved_total);
    $rate        = $has_saved ? $saved_rate : ($config_rate ?? 0);
    $lbp_totals  = get_lbp_cart_totals($cart, $item_taxes, $rate);

    return [
        'rate'       => $rate,
        'lbp_totals' => $lbp_totals,
        'total'      => $has_saved ? (int) $saved_total : $lbp_totals['total'],
    ];
}

/**
 * Converts a posted LBP value to a dollar string and preserves an unchanged price.
 *
 * If the posted amount matches the value shown for the stored dollar amount, the
 * stored value is returned as-is. Otherwise, the pounds are divided by the rate
 * and rounded to the configured currency decimals.
 *
 * @param float|int|string      $posted_lbp        Posted amount in pounds.
 * @param float|int|string      $rate              Lebanese pounds per dollar.
 * @param float|int|string|null $stored_dollar     Existing dollar amount, if any.
 * @param bool                  $round_to_thousand Whether the screen uses rule R instead of whole pounds.
 * @param int                   $currency_decimals Number of stored dollar decimals.
 * @param int|null              $shown_lbp         Exact LBP value displayed by a line-total field.
 *
 * @return string Dollar amount for storage.
 */
function lbp_to_dollar_string(float|int|string $posted_lbp, float|int|string $rate, float|int|string|null $stored_dollar = null, bool $round_to_thousand = true, int $currency_decimals = 2, ?int $shown_lbp = null): string
{
    $posted = is_numeric($posted_lbp) ? (float) $posted_lbp : 0.0;
    $rate   = is_numeric($rate) ? (float) $rate : 0.0;

    if ($stored_dollar !== null && is_numeric($stored_dollar) && $rate > 0) {
        $shown = $shown_lbp ?? ($round_to_thousand
            ? round_lbp_to_thousand((float) $stored_dollar * $rate)
            : round_lbp_to_whole_pound((float) $stored_dollar * $rate));

        if ($posted == (float) $shown) {
            return (string) $stored_dollar;
        }
    }

    $dollar = $rate > 0 ? $posted / $rate : 0.0;

    return number_format($dollar, $currency_decimals, '.', '');
}

/**
 * Formats a whole-pound input value without grouping separators.
 *
 * @param float|int|string|null $pound_amount Amount in Lebanese pounds.
 *
 * @return string Plain digits suitable for a numeric form field.
 */
function format_lbp_input(float|int|string|null $pound_amount): string
{
    return (string) round_lbp_to_whole_pound($pound_amount);
}

/**
 * Formats a Lebanese pound amount with grouping and the LL marker.
 *
 * @param float|int|string|null $pound_amount Lebanese pound amount to format.
 *
 * @return string Formatted Lebanese pound amount.
 */
function format_lbp(float|int|string|null $pound_amount): string
{
    return number_format((float) $pound_amount, 0, '.', ',') . ' LL';
}

/**
 * Converts the cart's existing tax marker to the receipt asterisk.
 *
 * @param string|null $taxed_flag Tax marker assigned while the cart is taxed.
 *
 * @return string Asterisk for a taxed line, or an empty string for an untaxed line.
 */
function format_receipt_tax_marker(?string $taxed_flag): string
{
    return trim((string) $taxed_flag) === '' ? '' : '*';
}

/**
 * Returns the label to display for a tax group.
 *
 * Translates the internal exemption reasons recorded on a sale and passes a
 * shop-defined tax name through unchanged.
 *
 * @param string|null $tax_group Tax group name held on the sale.
 *
 * @return string Label to display.
 */
function format_tax_group_label(?string $tax_group): string
{
    return match ($tax_group) {
        'exempt'     => lang('Items.tax_reason_exempt'),
        'zero-rated' => lang('Items.tax_reason_zero_rated'),
        default      => (string) $tax_group,
    };
}
