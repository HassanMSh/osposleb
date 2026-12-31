<?php

use App\Libraries\Return_settlement;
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
 * Returns the rate shown for a cart whose linked lines all carry the same saved exchange rate.
 * Loose lines, different source rates, or a receipt without a saved rate make the caller use the supplied rate.
 *
 * @param array                 $cart          Cart lines keyed by line id.
 * @param float|int|string|null $fallback_rate Lebanese pounds per dollar to use when the cart has no single saved receipt rate.
 *
 * @return float|int|string|null The shared receipt rate, or the supplied fallback rate.
 */
function get_lbp_cart_rate(array $cart, float|int|string|null $fallback_rate): float|int|string|null
{
    if ($cart === []) {
        return $fallback_rate;
    }

    $receipt_rate = null;

    foreach ($cart as $item) {
        if (! isset($item['return_sale_id'], $item['return_line'])) {
            return $fallback_rate;
        }

        $line_rate = lbp_rate_to_save($item['return_lbp_rate'] ?? null);
        if ($line_rate === null) {
            return $fallback_rate;
        }
        if ($receipt_rate !== null && bccomp((string) $receipt_rate, (string) $line_rate, 8) !== 0) {
            return $fallback_rate;
        }

        $receipt_rate = $line_rate;
    }

    return $receipt_rate ?? $fallback_rate;
}

/**
 * Returns the exchange rate saved with the receipt that the cart's linked return lines came from.
 * A cart without such a line, or a receipt without a saved rate, gives the supplied rate.
 *
 * @param array                 $cart          Cart lines keyed by line id.
 * @param float|int|string|null $fallback_rate Lebanese pounds per dollar to use without a saved receipt rate.
 *
 * @return float|int|string|null The receipt's rate, or the supplied rate.
 */
function get_receipt_lbp_rate(array $cart, float|int|string|null $fallback_rate): float|int|string|null
{
    foreach ($cart as $item) {
        $receipt_rate = lbp_rate_to_save($item['return_lbp_rate'] ?? null);
        if ($receipt_rate !== null) {
            return $receipt_rate;
        }
    }

    return $fallback_rate;
}

/**
 * Builds display prices for cart lines and sums their pound totals, rounding fractional-quantity lines to 1,000 LL by default.
 * Linked return lines refund no more pounds than their receipt still holds, and the last part refunds exactly what is left.
 *
 * The customer unit includes the discounted line amount and only excluded tax.
 * The separate price unit is the line's editable base price. Zero-quantity lines
 * keep that base price for display and have a zero line total.
 *
 * @param array            $cart          Cart lines keyed by line id.
 * @param array            $item_taxes    Per-line tax rows returned by Tax_lib::get_taxes().
 * @param float|int|string $rate          Lebanese pounds per dollar.
 * @param bool             $round_weighed Whether to round fractional-quantity lines to 1,000 LL and use their exact dollar totals.
 *
 * @return array{lines: array, total: int, sale_discount_reduction_lbp: int} Rounded line values and sale total.
 */
function get_lbp_cart_totals(array $cart, array $item_taxes, float|int|string $rate, bool $round_weighed = true): array
{
    $exchange_rate = is_numeric($rate) ? (float) $rate : 0.0;
    $tax_data      = Tax_lib::get_excluded_tax_data_by_line($item_taxes);

    $lines = [];
    $total = 0;

    foreach ($cart as $line_key => $item) {
        $line_rate           = lbp_rate_to_save($item['return_lbp_rate'] ?? null) ?? $exchange_rate;
        $quantity            = (float) ($item['quantity'] ?? 0);
        $price               = (float) ($item['price'] ?? 0);
        $offer_line          = ($item['offer_id'] ?? null) !== null && (float) ($item['offer_quantity'] ?? 0) > 0;
        $line_units          = $offer_line ? $quantity / (float) $item['offer_quantity'] : $quantity;
        $display_price       = $offer_line ? (float) ($item['offer_price'] ?? 0) : $price;
        $discounted_total    = (float) ($item['discounted_total'] ?? 0);
        $exact_total         = $round_weighed ? (float) ($item['exact_total'] ?? $discounted_total) : $discounted_total;
        $sale_discount_share = (float) ($item['sale_discount_share'] ?? 0);
        $excluded_tax_total  = (float) ($tax_data['amounts'][(string) ($item['line'] ?? $line_key)] ?? 0);
        $excluded_tax_rate   = (float) ($tax_data['rates'][(string) ($item['line'] ?? $line_key)] ?? 0);
        $fractional_quantity = abs($quantity - round($quantity)) > 0.000000001;
        if ($round_weighed && $fractional_quantity && $excluded_tax_rate != 0.0) {
            $exact_tax_total = ($exact_total - $sale_discount_share) * $excluded_tax_rate / 100;
            if (abs($exact_tax_total - $excluded_tax_total) <= 0.0002) {
                $excluded_tax_total = $exact_tax_total;
            }
        }
        $baseline_total_usd     = $exact_total + $excluded_tax_total + ($sale_discount_share * $excluded_tax_rate / 100);
        $customer_paid_unit_usd = $line_units == 0.0
            ? $display_price
            : $baseline_total_usd / $line_units;
        $customer_paid_total_usd = $quantity == 0.0 ? 0.0 : $baseline_total_usd;
        $price_unit_lbp          = round_lbp_to_thousand($display_price * $line_rate);
        $customer_unit_lbp       = round_lbp_to_thousand($customer_paid_unit_usd * $line_rate);
        $line_total_lbp          = $line_units == 0.0
            ? 0
            : ($round_weighed
                ? round_lbp_to_thousand($customer_unit_lbp * $line_units)
                : (int) round($customer_unit_lbp * $line_units, 0, PHP_ROUND_HALF_UP));

        $lines[$line_key] = [
            'price_unit_lbp'         => $price_unit_lbp,
            'price_unit_usd'         => $display_price,
            'customer_unit_lbp'      => $customer_unit_lbp,
            'customer_unit_usd'      => $customer_paid_unit_usd,
            'line_total_lbp'         => $line_total_lbp,
            'line_total_usd'         => $customer_paid_total_usd,
            'discounted_total_usd'   => $discounted_total,
            'excluded_tax_total_usd' => $excluded_tax_total,
        ];
        $total += $line_total_lbp;
    }

    $discount_data = get_sale_discount_lbp_reduction($cart, $item_taxes, $rate, $lines, $total);
    $reduction     = $discount_data['reduction'];

    return Return_settlement::applyLbpTotals($cart, [
        'lines'                       => $lines,
        'total'                       => $total - $reduction,
        'sale_discount_reduction_lbp' => $reduction,
    ], $item_taxes, $rate);
}

/**
 * Rebuilds the pounds of a saved sale with the rule it was saved with, so a reprint shows the same line amounts.
 *
 * Pounds saved before weighed lines were rounded can end between two thousands; later ones cannot.
 *
 * @param array                 $cart        Cart lines rebuilt from the stored sale.
 * @param array                 $item_taxes  Per-line tax rows returned by Tax_lib::get_taxes().
 * @param float|int|string      $rate        Lebanese pounds per dollar saved with the receipt.
 * @param float|int|string|null $saved_total Saved pound total, or null for a sale without one.
 *
 * @return array Totals with rounded weighed lines, or with unrounded ones for a sale saved that way.
 */
function get_saved_sale_lbp_totals(array $cart, array $item_taxes, float|int|string $rate, float|int|string|null $saved_total): array
{
    $current_totals = get_lbp_cart_totals($cart, $item_taxes, $rate);
    if (! is_numeric($saved_total) || (int) $saved_total === $current_totals['total']) {
        return $current_totals;
    }

    $unrounded_totals = get_lbp_cart_totals($cart, $item_taxes, $rate, false);
    // The last part of a return holds what was left on its receipt, so its total can match neither.
    $rounded = (int) $saved_total !== $unrounded_totals['total'] && (int) $saved_total % 1000 === 0;

    return $rounded ? $current_totals : $unrounded_totals;
}

/**
 * Calculates the LL value removed by the whole-sale discount. A typed LL amount is
 * deducted from the final amount, after TVA. Percent discounts use the line totals as
 * displayed before the whole-sale discount, then round the reduction to 1,000 LL.
 * Return carts prorate their saved LL amount at the rate of the receipt they came from.
 *
 * @param array<int|string, array<string, float|int|string>> $baseline_lines Rounded line totals before the whole-sale discount.
 *
 * @return array{reduction: int, dollars: float} Signed LL reduction and dollar equivalent.
 */
function get_sale_discount_lbp_reduction(array $cart, array $item_taxes, float|int|string $rate, array $baseline_lines = [], int $baseline_total = 0): array
{
    $rate          = get_receipt_lbp_rate($cart, $rate);
    $exchange_rate = is_numeric($rate) ? (string) $rate : '0';
    if (bccomp($exchange_rate, '0', 8) <= 0 || $cart === []) {
        return ['reduction' => 0, 'dollars' => 0.0];
    }

    $sale_discount_value = null;
    $sale_discount_type  = null;
    $return_share_total  = null;
    $return_saved_rate   = null;
    $return_cart         = false;

    foreach ($cart as $item) {
        if (isset($item['sale_discount_return_value'], $item['sale_discount_return_type'])) {
            $sale_discount_value = (string) $item['sale_discount_return_value'];
            $sale_discount_type  = (int) $item['sale_discount_return_type'];
            $return_share_total  = (string) ($item['sale_discount_return_share_total'] ?? '0.00');
            $return_saved_rate   = (string) ($item['sale_discount_return_saved_rate'] ?? '');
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

    $discount = is_string($sale_discount_value) && is_numeric($sale_discount_value) ? $sale_discount_value : '0';
    if (bccomp($discount, '0', 8) <= 0 || $sale_discount_type === null) {
        return ['reduction' => 0, 'dollars' => 0.0];
    }

    // Only the lines that carry the discount count: the receipt's own lines in a return,
    // and the lines with a positive total in a sale. A line added to a return has no discount.
    $discounted_lines_total = $baseline_lines === [] ? $baseline_total : 0;

    foreach ($baseline_lines as $line_key => $line) {
        $line_total_lbp = (int) ($line['line_total_lbp'] ?? 0);
        if ($return_cart ? ! empty($cart[$line_key]['sale_discount_frozen']) : $line_total_lbp > 0) {
            $discounted_lines_total += $line_total_lbp;
        }
    }

    $reduction_lbp = '0';
    if ($sale_discount_type === FIXED) {
        if ($return_cart) {
            $returned_share = '0.00';

            foreach ($cart as $item) {
                if (empty($item['sale_discount_frozen'])) {
                    continue;
                }
                $original_quantity = (string) ($item['sale_discount_original_quantity'] ?? '0');
                $original_share    = (string) ($item['sale_discount_original_share'] ?? '0.00');
                $quantity          = (string) ($item['quantity'] ?? '0');
                if (bccomp($original_quantity, '0', 8) > 0 && bccomp($original_share, '0', 2) > 0) {
                    $quantity = bccomp($quantity, '0', 8) < 0 ? bcmul($quantity, '-1', 8) : $quantity;
                    if (bccomp($quantity, $original_quantity, 8) > 0) {
                        $quantity = $original_quantity;
                    }
                    $line_share = bcmul($original_share, bcdiv($quantity, $original_quantity, 8), 8);
                } else {
                    $line_share = (string) ($item['sale_discount_share'] ?? '0.00');
                    $line_share = bccomp($line_share, '0', 2) < 0 ? bcmul($line_share, '-1', 2) : $line_share;
                }
                $returned_share = bcadd($returned_share, $line_share, 8);
            }

            $share_ratio = bccomp($return_share_total ?? '0', '0', 2) > 0
                ? bcdiv($returned_share, $return_share_total, 8)
                : '0';
            $rate_ratio = is_numeric($return_saved_rate) && bccomp($return_saved_rate, '0', 8) > 0
                ? bcdiv($exchange_rate, $return_saved_rate, 8)
                : '1';
            $reduction_lbp = bcmul(bcmul($discount, $rate_ratio, 8), $share_ratio, 8);
            if ($discounted_lines_total < 0) {
                $reduction_lbp = bcmul($reduction_lbp, '-1', 8);
            }
        } else {
            $reduction_lbp = $discount;
            if ($baseline_total >= 0 && bccomp($reduction_lbp, (string) $baseline_total, 8) > 0) {
                $reduction_lbp = (string) $baseline_total;
            }
        }
    } else {
        $reduction_lbp = bcdiv(bcmul((string) $discounted_lines_total, $discount, 8), '100', 8);
    }

    $reduction = round_lbp_decimal_to_thousand($reduction_lbp);
    // Rounding must not take off more than the lines are worth, and 100% must leave nothing.
    if (abs($reduction) > abs($discounted_lines_total) || ($sale_discount_type === PERCENT && bccomp($discount, '100', 8) >= 0)) {
        $reduction = $discounted_lines_total;
    }

    return [
        'reduction' => $reduction,
        'dollars'   => (float) bcdiv((string) $reduction, $exchange_rate, 8),
    ];
}

/**
 * Rounds a pound amount to the nearest 1,000 LL without converting a summed total to float.
 */
function round_lbp_decimal_to_thousand(int|string $pound_amount): int
{
    $amount = (string) $pound_amount;
    if (! is_numeric($amount)) {
        return 0;
    }

    $negative = bccomp($amount, '0', 8) < 0;
    $absolute = $negative ? bcmul($amount, '-1', 8) : $amount;
    $whole    = bcadd($absolute, '0.5', 0);
    $thousand = bcmul(bcdiv(bcadd($whole, '500', 0), '1000', 0), '1000', 0);

    return (int) ($negative ? bcmul($thousand, '-1', 0) : $thousand);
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
        $is_pack = ! empty($item['pack_unit']);
        $price   = $is_pack
            ? (is_numeric($item['pack_price'] ?? null) ? (float) $item['pack_price'] : 0.0)
            : (is_numeric($item['price'] ?? null) ? (float) $item['price'] : 0.0);
        $line_total         = is_numeric($item['total'] ?? null) ? (float) $item['total'] : 0.0;
        $receiving_quantity = is_numeric($item['receiving_quantity'] ?? null) ? (float) $item['receiving_quantity'] : 0.0;
        $quantity           = (float) ($item['quantity'] ?? 0) * ($is_pack ? 1.0 : ($receiving_quantity != 0 ? $receiving_quantity : 1.0));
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
            $free_units         = (float) ($item['free_quantity'] ?? 0);
            $paid_quantity      = (float) ($item['quantity'] ?? 0) - $free_units;
            $paid_units         = $paid_quantity * ($is_pack ? 1.0 : $receiving_quantity);
            $gross_lbp          = $price_lbp * $paid_units;
            $discount           = (float) ($item['discount'] ?? 0);
            $price_includes_vat = ! empty($item['price_includes_vat']);
            if (($price_includes_vat || $is_pack) && ($item['discount_type'] ?? FIXED) == PERCENT) {
                $discount = round($discount, 2, PHP_ROUND_HALF_UP);
            }
            $discount_lbp = ($item['discount_type'] ?? FIXED) == PERCENT
                ? (int) round($gross_lbp * $discount / 100, 0, PHP_ROUND_HALF_UP)
                : round_lbp_to_thousand((float) ($item['discount'] ?? 0) * $exchange_rate);
            if ($price_includes_vat) {
                $discounted_lbp = $gross_lbp - (($item['discount_type'] ?? FIXED) == PERCENT
                    ? $gross_lbp * $discount / 100
                    : $discount_lbp);
                $total_lbp = round_lbp_to_whole_pound($discounted_lbp);
                $vat_rate  = (float) ($item['vat_rate'] ?? 0);
                $vat_lbp   = round_lbp_to_whole_pound($total_lbp * $vat_rate / (100 + $vat_rate));
                $net_lbp   = $total_lbp - $vat_lbp;
            } else {
                $net_lbp   = (int) round($gross_lbp - $discount_lbp, 0, PHP_ROUND_HALF_UP);
                $vat_lbp   = round_lbp_to_whole_pound($net_lbp * (float) ($item['vat_rate'] ?? 0) / 100);
                $total_lbp = round_lbp_to_whole_pound($net_lbp + $vat_lbp);
            }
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
    $lbp_totals  = get_saved_sale_lbp_totals($cart, $item_taxes, $rate, $has_saved ? $saved_total : null);

    // A saved receipt return can hold a settled last part, so its discount row follows the saved total.
    if ($has_saved && array_filter(array_column($cart, 'sale_discount_return_value')) !== [] && count(array_filter(array_column($cart, 'return_sale_id'))) === count($cart)) {
        $lbp_totals['sale_discount_reduction_lbp'] = array_sum(array_column($lbp_totals['lines'], 'line_total_lbp')) - (int) $saved_total;
    }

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
 * Formats a whole-pound input value, with thousands separators only when asked for and the shop setting allows them.
 *
 * @param float|int|string|null $pound_amount Amount in Lebanese pounds.
 * @param bool                  $grouped      Whether to show thousands separators.
 *
 * @return string Digits that the form reads back as the same amount.
 */
function format_lbp_input(float|int|string|null $pound_amount, bool $grouped = false): string
{
    $config = config(OSPOS::class)->settings;
    if ($grouped && ! empty($config['thousands_separator'])) {
        $formatter = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);

        return (string) $formatter->format(round_lbp_to_whole_pound($pound_amount));
    }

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
 * Rounds a cart line amount half up to currency precision before formatting it for display.
 *
 * @param float|int|string|null $amount Cart line amount to display.
 *
 * @return string Formatted currency amount rounded half up.
 */
function to_line_currency(float|int|string|null $amount): string
{
    return to_currency((string) round((float) $amount, totals_decimals(), PHP_ROUND_HALF_UP));
}

/**
 * Formats whole-piece till lines with the existing currency rule and weighed lines half up.
 *
 * @param float|int|string $amount   Line amount to display.
 * @param float|int|string $quantity Quantity represented by the line.
 *
 * @return string Formatted till line amount.
 */
function to_till_line_currency(float|int|string $amount, float|int|string $quantity): string
{
    if (bccomp((string) $quantity, (string) (int) $quantity, quantity_decimals()) === 0) {
        return to_currency((string) $amount);
    }

    return to_line_currency($amount);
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
