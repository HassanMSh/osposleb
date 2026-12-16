<?php

namespace App\Libraries;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Builds the warning shown to admin on the home page when backups have stopped (#381).
 *
 * After each verified backup, scripts/container/backup.sh stores two UTC epochs in app_config:
 * backup_last_saved (when the archive was saved) and backup_warn_after (30 minutes after the
 * second opening hour that follows it). A shop without those keys, such as a development
 * stack or a database just restored, shows nothing.
 */
class Backup_warning
{
    /**
     * Returns the warning text, or null when there is nothing to show.
     *
     * @param array<string, mixed> $settings app_config settings
     */
    public static function message(array $settings, ?string $username, int $now): ?string
    {
        if ($username !== 'admin') {
            return null;
        }

        $last_saved = (string) ($settings['backup_last_saved'] ?? '');
        $warn_after = (string) ($settings['backup_warn_after'] ?? '');

        if (! ctype_digit($last_saved) || ! ctype_digit($warn_after) || $now < (int) $warn_after) {
            return null;
        }

        try {
            $timezone = new DateTimeZone((string) ($settings['timezone'] ?? '') ?: date_default_timezone_get());
        } catch (Exception) {
            $timezone = new DateTimeZone(date_default_timezone_get());
        }

        // The shop's own date and time formats, without seconds.
        $time_format = str_replace(':s', '', (string) ($settings['timeformat'] ?? 'H:i'));
        $format      = trim(($settings['dateformat'] ?? 'Y-m-d') . ' ' . $time_format);
        $saved       = (new DateTimeImmutable('@' . $last_saved))->setTimezone($timezone);

        return lang('Backup.not_saved_since', [$saved->format($format)]);
    }
}
