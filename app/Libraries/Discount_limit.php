<?php

namespace App\Libraries;

/**
 * Validates and compares the till's optional cashier discount limit.
 */
final class Discount_limit
{
    /**
     * Returns the active limit, with an empty value and 100 meaning no limit.
     *
     * @param array<string, mixed> $config
     */
    public static function limit(array $config): ?string
    {
        $value = $config['max_discount_percent'] ?? '';
        if (! self::is_valid_setting($value) || trim($value) === '') {
            return null;
        }

        $value = bcadd(trim($value), '0', 2);

        return bccomp($value, '100', 8) >= 0 ? null : $value;
    }

    /**
     * Accepts a blank setting or a value from zero to 100 with at most two decimals.
     */
    public static function is_valid_setting(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);
        if ($value === '') {
            return true;
        }
        if (preg_match('/^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/D', $value) !== 1) {
            return false;
        }

        return bccomp($value, '0', 8) >= 0 && bccomp($value, '100', 8) <= 0;
    }

    /**
     * Normalizes a setting after it has passed validation.
     */
    public static function normalize_setting(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : bcadd($value, '0', 2);
    }

    /**
     * Returns whether this employee may exceed the configured limit.
     */
    public static function is_exempt(?string $username, bool $has_unlimited_discount_permission): bool
    {
        return $username === 'admin' || $has_unlimited_discount_permission;
    }

    /**
     * Gets the percent represented by a cart line's cashier discount.
     *
     * Percent discounts use the typed percent. Fixed discounts use the same
     * before and after totals as the cart, including offer-line totals.
     */
    public static function line_percent(array $line, Sale_lib $sale_lib): ?string
    {
        $discount_type = (int) ($line['discount_type'] ?? PERCENT);
        if ($discount_type === PERCENT) {
            return (string) ($line['discount'] ?? '0');
        }

        $before = $sale_lib->get_cart_item_total($line);
        $amount = bcsub($before, $sale_lib->get_cart_item_total($line, true), 8);
        $base   = $before;
        if (bccomp((string) ($line['quantity'] ?? '0'), '0', 8) < 0) {
            if (bccomp($base, '0', 8) < 0) {
                $base = bcmul($base, '-1', 8);
            }
            if (bccomp($amount, '0', 8) < 0) {
                $amount = bcmul($amount, '-1', 8);
            }
        }
        if (bccomp($base, '0', 8) <= 0) {
            return null;
        }

        return bcdiv(bcmul($amount, '100', 8), $base, 8);
    }

    /**
     * Formats a limit without insignificant trailing zeroes.
     */
    public static function format(string $value): string
    {
        $formatted = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

        if ($formatted === '' || $formatted[0] === '.') {
            $formatted = '0' . $formatted;
        }

        return $formatted;
    }

    /**
     * Returns whether a calculated percent is at or below the active limit.
     */
    public static function allows(?string $limit, string $percent): bool
    {
        return $limit === null || bccomp($percent, $limit, 8) <= 0;
    }
}
