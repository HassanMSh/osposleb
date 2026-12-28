<?php

/**
 * Encodes a payment id for use in a URL path segment.
 *
 * @param string $payment_id Payment type name.
 *
 * @return string URL-safe base64 without padding.
 */
function encode_payment_id(string $payment_id): string
{
    return rtrim(strtr(base64_encode($payment_id), '+/', '-_'), '=');
}

/**
 * Decodes a URL-safe payment id from a URL path segment.
 *
 * @param string $encoded_payment_id URL-safe base64 without padding.
 *
 * @return false|string The payment type name, or false when the value is invalid.
 */
function decode_payment_id(string $encoded_payment_id): false|string
{
    if ($encoded_payment_id === '' || preg_match('/\A[a-z0-9_\-]+\z/i', $encoded_payment_id) !== 1 || strlen($encoded_payment_id) % 4 === 1) {
        return false;
    }

    $base64 = strtr($encoded_payment_id, '-_', '+/');
    $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);

    return base64_decode($base64, true);
}

/**
 * Adds the quantity text of each sale report line, with the box name and size for box lines.
 *
 * @param list<array<string, mixed>> $lines Report rows with quantity_purchased, offer_id, offer_quantity and box_kind.
 *
 * @return list<array<string, mixed>>
 */
function add_report_display_quantities(array $lines): array
{
    foreach ($lines as &$line) {
        $line['display_quantity'] = ($line['box_kind'] ?? null) === null
            ? to_quantity_decimals($line['quantity_purchased'])
            : sale_line_display_quantity(['quantity' => $line['quantity_purchased']] + $line);
    }

    return $lines;
}

/** Returns an offer or box count and pieces, with the saved box name included when applicable. */
function sale_line_display_quantity(array $item): string
{
    if (($item['offer_id'] ?? null) !== null && (float) ($item['offer_quantity'] ?? 0) > 0) {
        $offer_count = (float) $item['quantity'] / (float) $item['offer_quantity'];
        $count       = to_quantity_decimals($offer_count);
        $pieces      = to_quantity_decimals($item['offer_quantity']);
        if (in_array($item['box_kind'] ?? null, ['olba', 'box'], true)) {
            $settings  = config(Config\OSPOS::class)->settings;
            $formatter = new NumberFormatter($settings['number_locale'], NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);
            if (empty($settings['thousands_separator'])) {
                $formatter->setTextAttribute(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, '');
            }
            $count    = (string) $formatter->format((int) round($offer_count));
            $pieces   = (string) $formatter->format((int) round((float) $item['offer_quantity']));
            $box_name = lang('Receivings.unit_' . $item['box_kind']);

            return "{$count} {$box_name} × {$pieces}";
        }

        return $count . ' × ' . $pieces;
    }

    return to_quantity_decimals($item['quantity']);
}

/** Returns the unit price shown on receipts and invoices. */
function sale_line_display_price(array $item): string
{
    return to_currency(($item['offer_id'] ?? null) !== null ? $item['offer_price'] : $item['price']);
}
