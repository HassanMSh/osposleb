<?php

namespace App\Libraries;

use DateTimeImmutable;

/**
 * Builds item expiry and reminder notices for the shop till.
 */
final class Item_expiry
{
    /**
     * Returns a notice for an item using the supplied shop date.
     *
     * @param array<string, mixed>|object $item
     */
    public static function message(array|object $item, string $today, string $date_format): ?string
    {
        $values        = is_object($item) ? get_object_vars($item) : $item;
        $name          = isolate_direction((string) ($values['name'] ?? ''));
        $expiry_date   = self::valid_stored_date($values['expiry_date'] ?? null);
        $reminder_date = self::valid_stored_date($values['reminder_date'] ?? null);

        if (self::is_expired($item, $today)) {
            return lang('Sales.item_expired', [$name, self::format_date($expiry_date, $date_format)]);
        }

        if ($reminder_date !== null && $today >= $reminder_date) {
            if ($expiry_date === null) {
                return lang('Sales.item_reminder_no_expiry', [$name]);
            }

            return lang('Sales.item_expiry_reminder', [$name, self::format_date($expiry_date, $date_format)]);
        }

        return null;
    }

    /**
     * Returns whether the item's expiry date is before the supplied shop date.
     *
     * @param array<string, mixed>|object $item
     */
    public static function is_expired(array|object $item, string $today): bool
    {
        $values      = is_object($item) ? get_object_vars($item) : $item;
        $expiry_date = self::valid_stored_date($values['expiry_date'] ?? null);

        return $expiry_date !== null && $today > $expiry_date;
    }

    /**
     * Adds notices for cart lines changed by the latest add, alongside any stock warning, and marks the warning as expired when needed.
     *
     * @param array<string, mixed>                         $data
     * @param callable(int): (array<string, mixed>|object) $load_item
     */
    public static function append_cart_warning(array &$data, array $before, array $after, callable $load_item, array $config): void
    {
        if (Till_layout::get_layout($config) === 'restaurant' || isset($data['error'])) {
            return;
        }

        $before_lines = [];

        foreach ($before as $key => $item) {
            $line                = (string) ($item['line'] ?? $key);
            $before_lines[$line] = [(int) ($item['item_id'] ?? 0), (string) ($item['quantity'] ?? '')];
        }

        $changed_ids = [];

        foreach ($after as $key => $item) {
            $line     = (string) ($item['line'] ?? $key);
            $item_id  = (int) ($item['item_id'] ?? 0);
            $quantity = (string) ($item['quantity'] ?? '');

            if (! array_key_exists($line, $before_lines) || $before_lines[$line] !== [$item_id, $quantity]) {
                if ($item_id > 0) {
                    $changed_ids[$item_id] = $item_id;
                }
            }
        }

        $messages = [];
        $today    = date('Y-m-d');

        foreach ($changed_ids as $item_id) {
            $item    = $load_item($item_id);
            $message = self::message($item, $today, (string) ($config['dateformat'] ?? 'Y-m-d'));
            if ($message !== null) {
                $messages[]           = $message;
                $data['item_expired'] = ! empty($data['item_expired']) || self::is_expired($item, $today);
            }
        }

        if ($messages !== []) {
            $warning         = trim((string) ($data['warning'] ?? ''));
            $warnings        = array_filter([$warning, implode("\n", array_unique($messages))], static fn (string $value): bool => $value !== '');
            $data['warning'] = implode("\n", $warnings);
        }
    }

    private static function valid_stored_date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $date   = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $value;
    }

    private static function format_date(string $date, string $format): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed === false ? $date : $parsed->format($format);
    }
}
