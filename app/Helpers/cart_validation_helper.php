<?php

/**
 * Returns true when a quantity would be stored as zero in a three-decimal column.
 *
 * Values smaller than half of 0.001 round to zero when they are saved.
 */
function is_quantity_zero(mixed $quantity): bool
{
    return abs((float) $quantity) < 0.0005;
}

/**
 * Rounds a sale value to the decimal places kept by its database column.
 */
function round_to_saved_decimals(float|int|string $value, int $decimals): string
{
    $amount = (string) $value;
    if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)[eE][+-]?\d+$/', $amount) === 1) {
        $amount = sprintf('%.10F', (float) $value);
    }

    $rounded = App\Libraries\Return_settlement::round($amount, $decimals);
    $zero    = $decimals === 0 ? '0' : '0.' . str_repeat('0', $decimals);

    if (bccomp($rounded, '0', $decimals) === 0 && (str_starts_with($amount, '-') || bccomp($amount, '0', 20) !== 0)) {
        return $zero;
    }

    return bccomp($amount, $rounded, 20) === 0 ? $amount : $rounded;
}
