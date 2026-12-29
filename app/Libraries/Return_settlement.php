<?php

namespace App\Libraries;

/**
 * Settles linked return cart lines against the saved amounts still available on their receipt lines.
 */
class Return_settlement
{
    /**
     * Sets the whole-sale share of linked return lines so they refund no more dollars than their receipt lines still hold.
     *
     * A part that finishes a line refunds exactly what is left of it. No part refunds more than the whole receipt still
     * holds, and the return that empties the receipt ends its rounded dollar total exactly. The ordinary share is kept aside, so repeating this gives the same result.
     */
    public static function applyToCart(array $cart): array
    {
        $groups = [];

        foreach ($cart as $key => $item) {
            if (is_array($item['return_settlement'] ?? null)) {
                $groups[$item['return_sale_id'] . ':' . $item['return_line']][] = $key;
            }
        }

        foreach ($groups as $keys) {
            $state    = $cart[$keys[0]]['return_settlement'];
            $left     = (string) $state['remaining_net'];
            $quantity = '0';

            foreach ($keys as $key) {
                $quantity = bcadd($quantity, self::absolute((string) $cart[$key]['quantity'], 8), 8);
            }
            $finishes_line = bccomp($quantity, (string) $state['remaining_quantity'], 8) === 0;
            $last_key      = $keys[count($keys) - 1];

            foreach ($keys as $key) {
                $item   = $cart[$key];
                $normal = (string) $item['sale_discount_share'];
                if (isset($item['return_settlement_applied_quantity']) && bccomp((string) $item['return_settlement_applied_quantity'], (string) $item['quantity'], 8) === 0) {
                    $normal = (string) $item['return_settlement_normal_share'];
                }

                $total    = (string) $item['discounted_total'];
                $excess   = self::centsAbove(bcsub($normal, $total, 8), $left);
                $finishes = $finishes_line && $key === $last_key;
                $share    = $normal;
                if ($finishes || bccomp($excess, '0', 2) > 0) {
                    $share = bcsub($normal, $excess, 2);
                }
                $left = bcsub($left, self::round(bcsub($share, $total, 8), 2), 2);

                $cart[$key]['sale_discount_share']                = $share;
                $cart[$key]['return_settlement_normal_share']     = $normal;
                $cart[$key]['return_settlement_applied_quantity'] = (string) $item['quantity'];
                $cart[$key]['return_settlement_finishes_line']    = $finishes;
            }
        }

        foreach (self::receiptGroups($cart) as $keys) {
            $current = '0';
            $largest = $keys[0];

            foreach ($keys as $key) {
                $current = bcadd($current, bcsub((string) $cart[$key]['sale_discount_share'], (string) $cart[$key]['discounted_total'], 8), 8);
                if (bccomp((string) $cart[$key]['discounted_total'], (string) $cart[$largest]['discounted_total'], 8) < 0) {
                    $largest = $key;
                }
            }

            $difference = self::centsAbove($current, (string) $cart[$keys[0]]['return_settlement']['receipt_remaining_net']);
            if (bccomp($difference, '0', 2) > 0 || (bccomp($difference, '0', 2) < 0 && self::finishesReceipt($cart, $keys))) {
                $cart[$largest]['sale_discount_share'] = bcsub((string) $cart[$largest]['sale_discount_share'], $difference, 2);
            }
        }

        return $cart;
    }

    /**
     * Applies the pounds still available on each receipt line to the linked lines, the total, and the discount reduction.
     *
     * With a whole-sale discount the lines keep their amount before it and the reduction takes the difference.
     * Without one the lines themselves show the settled amount, so lines minus reduction always equals the total.
     *
     * @param array            $totals     Result of get_lbp_cart_totals() before settlement.
     * @param array            $item_taxes Per-line tax rows of the cart.
     * @param float|int|string $rate       Lebanese pounds per dollar for lines without a receipt rate.
     */
    public static function applyLbpTotals(array $cart, array $totals, array $item_taxes, float|int|string $rate): array
    {
        $settled = array_filter($cart, static fn (array $item): bool => isset($item['return_settlement']['remaining_lbp']));
        if ($settled === []) {
            return $totals;
        }

        $has_discount = array_filter($cart, static fn (array $item): bool => isset($item['sale_discount_return_value'])) !== [];
        $left         = [];
        $refunds      = [];

        foreach ($settled as $key => $item) {
            $group = $item['return_sale_id'] . ':' . $item['return_line'];
            $left[$group] ??= (int) $item['return_settlement']['remaining_lbp'];
            $line_total = (int) $totals['lines'][$key]['line_total_lbp'];
            $reduction  = get_sale_discount_lbp_reduction([$key => $item], $item_taxes, $rate, [$key => $totals['lines'][$key]], $line_total)['reduction'];
            $refund     = max(0, $reduction - $line_total);
            if (! empty($item['return_settlement_finishes_line']) || $refund > $left[$group]) {
                $refund = $left[$group];
            }
            $left[$group] -= $refund;
            $refunds[$key] = $refund;
        }

        foreach (self::receiptGroups($settled) as $keys) {
            $receipt_left = (int) $settled[$keys[0]]['return_settlement']['receipt_remaining_lbp'];
            $current      = 0;

            foreach ($keys as $key) {
                $current += $refunds[$key];
            }
            $excess = $current - (self::finishesReceipt($settled, $keys) ? $receipt_left : min($current, $receipt_left));

            // Saved totals of older returns can differ from the line amounts, so the largest lines take the difference.
            usort($keys, static fn ($first, $second): int => $refunds[$second] <=> $refunds[$first]);

            foreach ($keys as $key) {
                $change = min($excess, $refunds[$key]);
                $refunds[$key] -= $change;
                $excess -= $change;
            }
        }

        $total = 0;

        foreach ($totals['lines'] as $key => $line) {
            $total += isset($refunds[$key]) ? -$refunds[$key] : (int) $line['line_total_lbp'];
            if (isset($refunds[$key]) && ! $has_discount) {
                $totals['lines'][$key]['line_total_lbp'] = -$refunds[$key];
            }
        }

        $totals['total']                       = $total;
        $totals['sale_discount_reduction_lbp'] = array_sum(array_column($totals['lines'], 'line_total_lbp')) - $total;

        return $totals;
    }

    /**
     * Groups the settled lines of a cart by the receipt they came from.
     *
     * @return array<int, list<int|string>> Cart keys by receipt number.
     */
    private static function receiptGroups(array $cart): array
    {
        $groups = [];

        foreach ($cart as $key => $item) {
            if (is_array($item['return_settlement'] ?? null)) {
                $groups[(int) $item['return_sale_id']][] = $key;
            }
        }

        return $groups;
    }

    /**
     * Tells whether these cart lines take back everything that is still returnable on their receipt.
     *
     * @param list<int|string> $keys Cart keys of one receipt.
     */
    private static function finishesReceipt(array $cart, array $keys): bool
    {
        $left = $cart[$keys[0]]['return_settlement']['receipt_remaining_quantities'];

        foreach ($keys as $key) {
            $line        = (int) $cart[$key]['return_line'];
            $left[$line] = bcsub((string) ($left[$line] ?? '0'), self::absolute((string) $cart[$key]['quantity'], 8), 8);
        }

        return array_filter($left, static fn (string $quantity): bool => bccomp($quantity, '0', 8) !== 0) === [];
    }

    /**
     * Returns a stable fingerprint for completed linked return rows and their saved receipt totals.
     */
    public static function fingerprint(array $rows): string
    {
        usort($rows, static fn (array $left, array $right): int => [
            (int) ($left['sale_id'] ?? 0),
            (int) ($left['line'] ?? 0),
        ] <=> [
            (int) ($right['sale_id'] ?? 0),
            (int) ($right['line'] ?? 0),
        ]);

        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');
    }

    /**
     * Allocates integer steps by largest remainder, breaking ties by the supplied stable key.
     *
     * @param array<int|string, int|string> $weights Positive allocation weights.
     *
     * @return array<int|string, int> Allocated integer amounts whose sum equals $amount.
     */
    public static function allocateLargestRemainder(int $amount, array $weights): array
    {
        $allocations = array_fill_keys(array_keys($weights), 0);
        $weight_sum  = '0';

        foreach ($weights as $weight) {
            if (bccomp((string) $weight, '0', 8) > 0) {
                $weight_sum = bcadd($weight_sum, (string) $weight, 8);
            }
        }

        if ($amount <= 0 || bccomp($weight_sum, '0', 8) <= 0) {
            return $allocations;
        }

        $allocated  = 0;
        $remainders = [];

        foreach ($weights as $key => $weight) {
            if (bccomp((string) $weight, '0', 8) <= 0) {
                continue;
            }
            $numerator         = bcmul((string) $amount, (string) $weight, 8);
            $allocations[$key] = (int) bcdiv($numerator, $weight_sum, 0);
            $remainders[$key]  = bcsub($numerator, bcmul((string) $allocations[$key], $weight_sum, 8), 8);
            $allocated += $allocations[$key];
        }

        $keys = array_keys($remainders);
        usort($keys, static fn ($left, $right): int => bccomp($remainders[$right], $remainders[$left], 8)
            ?: ((string) $left <=> (string) $right));

        for ($index = 0; $allocated < $amount; $index++, $allocated++) {
            $allocations[$keys[$index % count($keys)]]++;
        }

        return $allocations;
    }

    /**
     * Returns by how many whole cents an amount is above what is left, negative when it is below.
     *
     * Half a cent above counts as a cent and half a cent below as nothing, so the refund never rounds up past the rest.
     */
    private static function centsAbove(string $amount, string $left): string
    {
        $difference = bcsub($amount, $left, 8);

        return bccomp($difference, '0', 8) < 0 ? bcsub($difference, '0.00499999', 2) : bcadd($difference, '0.005', 2);
    }

    /**
     * Rounds a decimal amount half away from zero.
     */
    public static function round(string $amount, int $decimals): string
    {
        $half = '0.' . str_repeat('0', $decimals) . '5';

        return bccomp($amount, '0', 8) < 0 ? bcsub($amount, $half, $decimals) : bcadd($amount, $half, $decimals);
    }

    /**
     * Returns the non-negative magnitude of a decimal amount.
     */
    private static function absolute(string $amount, int $scale): string
    {
        return bccomp($amount, '0', $scale) < 0 ? bcmul($amount, '-1', $scale) : $amount;
    }
}
