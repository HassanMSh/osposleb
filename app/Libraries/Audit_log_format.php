<?php

namespace App\Libraries;

/**
 * Turns the saved old and new values of an audit line into short lines of text for the Audit Log screen (#389).
 * Every value is returned as plain text; the view escapes it.
 */
class Audit_log_format
{
    /**
     * Fields that hold an employee id, shown with the employee's name.
     */
    private const EMPLOYEE_FIELDS = ['employee_id', 'sale_employee_id'];

    /**
     * Describes one audit line.
     *
     * @param array|null         $old_values    The values before the change, if any.
     * @param array|null         $new_values    The values after the change, if any.
     * @param array<int, string> $names         Employee names by id.
     * @param bool               $right_to_left Whether the page reads right to left, which turns the change arrow.
     *
     * @return list<string>
     */
    public static function describe(?array $old_values, ?array $new_values, array $names = [], bool $right_to_left = false): array
    {
        if ($old_values !== null && $new_values !== null) {
            $lines = [];
            // The arrow points from the old value to the new one, which reads the other way in Arabic.
            $arrow = $right_to_left ? ' ← ' : ' → ';

            // What changed: the fields saved after the change, compared with before.
            foreach (array_keys($new_values) as $key) {
                $old = $old_values[$key] ?? null;
                $new = $new_values[$key];
                if (! array_key_exists($key, $old_values)) {
                    // A detail kept only with the change (item, location, comment) has no before value to show.
                    $lines[] = $key === 'vat_recalculated' && $new === true
                        ? self::label((string) $key)
                        : self::label((string) $key) . ': ' . self::shown((string) $key, $new, $names, $right_to_left);
                } elseif ($old !== $new) {
                    $lines[] = self::label((string) $key) . ': ' . self::shown((string) $key, $old, $names, $right_to_left) . $arrow . self::shown((string) $key, $new, $names, $right_to_left);
                }
            }

            // A delete or a cancel saves only the new status, so the rest of the sale is listed as it was.
            $rest = array_diff_key($old_values, $new_values);

            return $rest === [] ? $lines : array_merge($lines, self::describe($rest, null, $names, $right_to_left));
        }

        $values = $old_values ?? $new_values ?? [];
        $lines  = [];

        foreach ($values as $key => $value) {
            if (in_array($key, ['items', 'lines'], true) && is_array($value)) {
                foreach ($value as $item) {
                    $lines[] = self::item(is_array($item) ? $item : []);
                }

                continue;
            }

            $lines[] = self::label((string) $key) . ': ' . self::shown((string) $key, $value, $names, $right_to_left);
        }

        return $lines;
    }

    /**
     * Returns a value for a detail line. On a right-to-left page each value is isolated, so Latin text with
     * hyphens or numbers (a barcode such as 1111-shop) is not reordered around the arrow.
     */
    private static function shown(string $key, mixed $value, array $names, bool $right_to_left): string
    {
        $text = self::value($key, $value, $names);

        return $right_to_left ? "\u{2068}" . $text . "\u{2069}" : $text;
    }

    /**
     * Returns a translated field name, or the field name itself when it has no translation.
     */
    public static function label(string $key): string
    {
        $line = 'Audit_logs.field_' . $key;
        $text = lang($line);

        return $text === $line ? $key : $text;
    }

    /**
     * Returns a translated action or record name, or the saved word itself.
     */
    public static function word(string $prefix, string $word): string
    {
        $line = 'Audit_logs.' . $prefix . '_' . $word;
        $text = lang($line);

        return $text === $line ? $word : $text;
    }

    /**
     * Shows one sale or cart line as "quantity × name", with its price and total when saved.
     */
    private static function item(array $item): string
    {
        $text = self::number($item['quantity'] ?? '0', false) . ' × ' . ($item['name'] ?? ('#' . ($item['item_id'] ?? '?')));

        if (isset($item['line']) && array_key_exists('vat_amount', $item)) {
            $text = '#' . self::number($item['line'], false) . ' ' . $text;
        }

        if (isset($item['price'])) {
            $text .= ' @ ' . self::number($item['price']);
        }
        if (isset($item['discount']) && (float) $item['discount'] !== 0.0) {
            $text .= ' −' . self::number($item['discount'], false) . ((int) ($item['discount_type'] ?? 0) === 0 ? '%' : '');
        }
        if (isset($item['total'])) {
            $text .= ' = ' . self::number($item['total']);
        }
        if (array_key_exists('vat_amount', $item)) {
            $text .= ' · ' . lang('Audit_logs.field_vat_amount') . ' ' . self::number($item['vat_amount']);
        }
        if (array_key_exists('price_includes_vat', $item)) {
            $text .= ' · ' . lang('Audit_logs.field_price_includes_vat') . ': ' . lang($item['price_includes_vat'] ? 'Audit_logs.yes' : 'Audit_logs.no');
        }

        return $text;
    }

    /**
     * Shows one value: employee names, payment lists and lists of lines in short form, everything else as text.
     */
    private static function value(string $key, mixed $value, array $names): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($key === 'supplier' && is_array($value)) {
            $name = trim((string) ($value['name'] ?? ''));

            return $name === '' ? '#' . (int) ($value['id'] ?? 0) : $name . ' (#' . (int) ($value['id'] ?? 0) . ')';
        }
        if (in_array($key, ['sale_status', 'sale_type'], true) && is_int($value)) {
            return self::word($key, (string) $value);
        }
        if (in_array($key, self::EMPLOYEE_FIELDS, true) && is_numeric($value)) {
            return isset($names[(int) $value]) ? $names[(int) $value] . ' (' . $value . ')' : (string) $value;
        }
        if ($key === 'payments' && is_array($value)) {
            return $value === [] ? '—' : implode(', ', array_map(
                static fn ($payment): string => is_array($payment)
                    ? localize_payment_type((string) ($payment['payment_type'] ?? '')) . ' ' . self::number($payment['payment_amount'] ?? '0')
                        . ((float) ($payment['cash_refund'] ?? 0) !== 0.0 ? ' (−' . self::number($payment['cash_refund']) . ')' : '')
                    : (string) $payment,
                $value,
            ));
        }
        if ($key === 'payment_type') {
            return localize_payment_type((string) $value);
        }
        if (in_array($key, ['items', 'lines'], true) && is_array($value)) {
            return implode('; ', array_map(static fn ($item): string => self::item(is_array($item) ? $item : []), $value));
        }
        if (is_array($value) && array_is_list($value) && array_filter($value, static fn ($entry): bool => ! is_scalar($entry)) === []) {
            // A plain list, such as grant ids, reads best as words.
            return $value === [] ? '—' : implode(', ', array_map('strval', $value));
        }
        if (is_array($value)) {
            if (isset($value['payment_type']) && is_string($value['payment_type'])) {
                $value['payment_type'] = localize_payment_type($value['payment_type']);
            }

            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_bool($value)) {
            return lang($value ? 'Audit_logs.yes' : 'Audit_logs.no');
        }

        return is_numeric($value) && ! is_int($value) ? self::number($value) : (string) $value;
    }

    /**
     * Drops trailing zeros from a saved decimal: amounts keep two decimals (5.50), quantities none (2).
     */
    private static function number(mixed $value, bool $money = true): string
    {
        $text = (string) $value;
        if (! is_numeric($text) || ! str_contains($text, '.')) {
            return $text;
        }

        [$whole, $fraction] = explode('.', $text, 2);
        $fraction           = rtrim($fraction, '0');
        if ($money) {
            $fraction = str_pad($fraction, 2, '0');
        }

        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }
}
