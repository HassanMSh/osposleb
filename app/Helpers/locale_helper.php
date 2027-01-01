<?php

use App\Models\Employee;
use Config\App;
use Config\OSPOS;

const FIXED_SALE_PAYMENT_TYPES = [
    'Sales.cash'            => 'Cash',
    'Sales.cash_adjustment' => 'Cash Adjustment',
    'Sales.cash_deposit'    => 'Cash Deposit',
    'Sales.credit_deposit'  => 'Credit Deposit',
    'Sales.due'             => 'Due',
    'Sales.debit'           => 'Debit Card',
    'Sales.credit'          => 'Credit Card',
    'Sales.check'           => 'Check',
    'Sales.rewards'         => 'Reward Points',
    'Sales.external'        => 'External',
];

const FIXED_EXPENSE_PAYMENT_TYPES = [
    'Expenses.cash'     => 'Cash',
    'Expenses.due'      => 'Due',
    'Expenses.check'    => 'Check',
    'Expenses.credit'   => 'Credit Card',
    'Expenses.debit'    => 'Debit Card',
    'Expenses.external' => 'External',
];

/**
 * Returns the currently configured language code.
 *
 * @param bool $load_system_language When true, the system language is returned.
 *
 * @return string Returns the default language code if a language code is not configured.
 */
function current_language_code(bool $load_system_language = false): string
{
    $employee = model(Employee::class);
    $config   = config(OSPOS::class)->settings;

    if ($employee->is_logged_in() && ! $load_system_language) {
        $employee_info = $employee->get_logged_in_employee_info();

        if (property_exists($employee_info, 'language_code') && ! empty($employee_info->language_code)) {
            return $employee_info->language_code;
        }
    }

    $language_code = $config['language_code'];

    return empty($language_code) ? DEFAULT_LANGUAGE_CODE : $language_code;
}

/**
 * Returns the writing direction for a language code.
 *
 * Used for the `dir` attribute on the page and for direction-aware styling.
 * Any locale whose base language is written right to left returns `rtl`.
 *
 * @param string|null $language_code Language code to inspect. Defaults to the current language.
 *
 * @return string Either `rtl` or `ltr`.
 */
function text_direction(?string $language_code = null): string
{
    $language_code ??= current_language_code();
    $base_language = strtolower(explode('-', str_replace('_', '-', $language_code))[0]);

    return in_array($base_language, RIGHT_TO_LEFT_LANGUAGES, true) ? 'rtl' : 'ltr';
}

/**
 * Returns true when the given language code is written right to left.
 *
 * @param string|null $language_code Language code to inspect. Defaults to the current language.
 */
function is_right_to_left(?string $language_code = null): bool
{
    return text_direction($language_code) === 'rtl';
}

/**
 * Isolates a value, such as an item name, from the direction of the sentence around it.
 *
 * Wraps it in the Unicode first-strong isolate marks (U+2068 ... U+2069), the plain-text
 * form of <bdi>, so a name that mixes Arabic and Latin keeps its order inside an English
 * or Arabic notice. The marks are invisible and survive esc().
 */
function isolate_direction(string $text): string
{
    return $text === '' ? '' : "\u{2068}{$text}\u{2069}";
}

function current_language(bool $load_system_language = false): string
{
    $employee = model(Employee::class);
    $config   = config(OSPOS::class)->settings;

    // Returns the language of the employee if set or system language if not
    if ($employee->is_logged_in() && ! $load_system_language) {
        $employee_info = $employee->get_logged_in_employee_info();

        if (property_exists($employee_info, 'language') && ! empty($employee_info->language)) {
            return $employee_info->language;
        }
    }

    $language = $config['language'];

    return empty($language) ? DEFAULT_LANGUAGE : $language;
}

/**
 * @return list<string>
 */
function get_languages(): array
{
    $languages = [
        'ar-EG:arabic'                => 'Arabic (Egypt)',
        'ar-LB:arabic'                => 'Arabic (Lebanon)',
        'az:azerbaijani'              => 'Azerbaijani',
        'bg:bulgarian'                => 'Bulgarian',
        'bs:bosnian'                  => 'Bosnian',
        'ckb:centralkurdish'          => 'Kurdish (Central)',
        'cs:czech'                    => 'Czech',
        'da:danish'                   => 'Danish',
        'de-CH:german'                => 'German (Switzerland)',
        'de-DE:german'                => 'German (Germany)',
        'el:greek'                    => 'Greek',
        'en:english'                  => 'English (United States)',
        'en-GB:english'               => 'English (United Kingdom)',
        'es-ES:spanish'               => 'Spanish (Spain)',
        'es-MX:spanish'               => 'Spanish (Mexico)',
        'fa:persian'                  => 'Persian',
        'fr:french'                   => 'French',
        'he:hebrew'                   => 'Hebrew',
        'hr-HR:croatian'              => 'Croatian (Croatia)',
        'hu:hungarian'                => 'Hungarian',
        'hy:armenian'                 => 'Armenian',
        'id:indonesian'               => 'Indonesian',
        'it:italian'                  => 'Italian',
        'km:centralkhmer'             => 'Khmer (Central)',
        'lo:lao'                      => 'Lao',
        'ml:malayalam'                => 'Malayalam',
        'nb:norwegian'                => 'Norwegian Bokmål',
        'nl-BE:dutch'                 => 'Dutch (Belgium)',
        'nl-NL:dutch'                 => 'Dutch (Netherlands)',
        'pl:polish'                   => 'Polish',
        'pt-BR:portuguese'            => 'Portuguese (Brazil)',
        'ro:romanian'                 => 'Romanian',
        'ru:russian'                  => 'Russian',
        'sv:swedish'                  => 'Swedish',
        'ta:tamil'                    => 'Tamil',
        'th:thai'                     => 'Thai',
        'tl:tagalog'                  => 'Tagalog',
        'tr:turkish'                  => 'Turkish',
        'uk:ukrainian'                => 'Ukrainian',
        'ur:urdu'                     => 'Urdu',
        'vi:vietnamese'               => 'Vietnamese',
        'zh-Hans:simplified-chinese'  => 'Chinese (Simplified)',
        'zh-Hant:traditional-chinese' => 'Chinese (Traditional)',
    ];
    asort($languages);

    return $languages;
}

/**
 * @return list<string>
 */
function get_timezones(): array
{
    return [
        'Pacific/Midway'                 => '(GMT-11:00) Midway Island, Samoa',
        'America/Adak'                   => '(GMT-10:00) Hawaii-Aleutian',
        'Etc/GMT+10'                     => '(GMT-10:00) Hawaii',
        'Pacific/Marquesas'              => '(GMT-09:30) Marquesas Islands',
        'Pacific/Gambier'                => '(GMT-09:00) Gambier Islands',
        'America/Anchorage'              => '(GMT-09:00) Alaska',
        'America/Ensenada'               => '(GMT-08:00) Tijuana, Baja California',
        'Etc/GMT+8'                      => '(GMT-08:00) Pitcairn Islands',
        'America/Los_Angeles'            => '(GMT-08:00) Pacific Time (US & Canada)',
        'America/Denver'                 => '(GMT-07:00) Mountain Time (US & Canada)',
        'America/Chihuahua'              => '(GMT-07:00) Chihuahua, La Paz, Mazatlan',
        'America/Dawson_Creek'           => '(GMT-07:00) Arizona',
        'America/Belize'                 => '(GMT-06:00) Saskatchewan, Central America',
        'America/Mexico_City'            => '(GMT-06:00) Guadalajara, Mexico City, Monterrey',
        'Chile/EasterIsland'             => '(GMT-06:00) Easter Island',
        'America/Chicago'                => '(GMT-06:00) Central Time (US & Canada)',
        'America/New_York'               => '(GMT-05:00) Eastern Time (US & Canada)',
        'America/Cancun'                 => '(GMT-05:00) Cancun',
        'America/Havana'                 => '(GMT-05:00) Cuba',
        'America/Bogota'                 => '(GMT-05:00) Bogota, Lima, Quito, Rio Branco',
        'America/Caracas'                => '(GMT-04:30) Caracas',
        'America/Santiago'               => '(GMT-04:00) Santiago',
        'America/La_Paz'                 => '(GMT-04:00) La Paz',
        'Atlantic/Stanley'               => '(GMT-04:00) Falkland Islands',
        'America/Campo_Grande'           => '(GMT-04:00) Brazil',
        'America/Goose_Bay'              => '(GMT-04:00) Atlantic Time (Goose Bay)',
        'America/Glace_Bay'              => '(GMT-04:00) Atlantic Time (Canada)',
        'America/St_Johns'               => '(GMT-03:30) Newfoundland',
        'America/Araguaina'              => '(GMT-03:00) UTC-3',
        'America/Montevideo'             => '(GMT-03:00) Montevideo',
        'America/Miquelon'               => '(GMT-03:00) Miquelon, St. Pierre',
        'America/Godthab'                => '(GMT-03:00) Greenland',
        'America/Argentina/Buenos_Aires' => '(GMT-03:00) Buenos Aires',
        'America/Sao_Paulo'              => '(GMT-03:00) Brasilia',
        'America/Noronha'                => '(GMT-02:00) Mid-Atlantic',
        'Atlantic/Cape_Verde'            => '(GMT-01:00) Cape Verde Is.',
        'Atlantic/Azores'                => '(GMT-01:00) Azores',
        'Europe/Belfast'                 => '(GMT) Greenwich Mean Time : Belfast',
        'Europe/Dublin'                  => '(GMT) Greenwich Mean Time : Dublin',
        'Europe/Lisbon'                  => '(GMT) Greenwich Mean Time : Lisbon',
        'Europe/London'                  => '(GMT) Greenwich Mean Time : London',
        'Africa/Abidjan'                 => '(GMT) Monrovia, Reykjavik',
        'Europe/Amsterdam'               => '(GMT+01:00) Amsterdam, Berlin, Bern, Rome, Stockholm, Vienna',
        'Europe/Belgrade'                => '(GMT+01:00) Belgrade, Bratislava, Budapest, Ljubljana, Prague',
        'Europe/Brussels'                => '(GMT+01:00) Brussels, Copenhagen, Madrid, Paris',
        'Africa/Algiers'                 => '(GMT+01:00) West Central Africa',
        'Africa/Windhoek'                => '(GMT+01:00) Windhoek',
        'Asia/Beirut'                    => '(GMT+02:00) Beirut',
        'Africa/Cairo'                   => '(GMT+02:00) Cairo',
        'Asia/Gaza'                      => '(GMT+02:00) Gaza',
        'Africa/Blantyre'                => '(GMT+02:00) Harare, Pretoria',
        'Asia/Jerusalem'                 => '(GMT+02:00) Jerusalem',
        'Europe/Minsk'                   => '(GMT+02:00) Minsk',
        'Asia/Damascus'                  => '(GMT+02:00) Syria',
        'Europe/Moscow'                  => '(GMT+03:00) Moscow, St. Petersburg, Volgograd',
        'Africa/Addis_Ababa'             => '(GMT+03:00) Nairobi',
        'Asia/Tehran'                    => '(GMT+03:30) Tehran',
        'Asia/Dubai'                     => '(GMT+04:00) Abu Dhabi, Muscat',
        'Asia/Yerevan'                   => '(GMT+04:00) Yerevan',
        'Asia/Kabul'                     => '(GMT+04:30) Kabul',
        'Asia/Baku'                      => '(GMT+04:00) Baku',
        'Asia/Yekaterinburg'             => '(GMT+05:00) Ekaterinburg',
        'Asia/Karachi'                   => '(GMT+05:00) Karachi, Islamabad',
        'Asia/Tashkent'                  => '(GMT+05:00) Tashkent',
        'Asia/Kolkata'                   => '(GMT+05:30) Chennai, Kolkata, Mumbai, New Delhi',
        'Asia/Katmandu'                  => '(GMT+05:45) Kathmandu',
        'Asia/Dhaka'                     => '(GMT+06:00) Astana, Dhaka',
        'Asia/Novosibirsk'               => '(GMT+06:00) Novosibirsk',
        'Asia/Rangoon'                   => '(GMT+06:30) Yangon (Rangoon)',
        'Asia/Bangkok'                   => '(GMT+07:00) Bangkok, Hanoi, Jakarta',
        'Asia/Krasnoyarsk'               => '(GMT+07:00) Krasnoyarsk',
        'Asia/Hong_Kong'                 => '(GMT+08:00) Beijing, Chongqing, Hong Kong, Urumqi',
        'Asia/Irkutsk'                   => '(GMT+08:00) Irkutsk, Ulaan Bataar',
        'Australia/Perth'                => '(GMT+08:00) Perth',
        'Australia/Eucla'                => '(GMT+08:45) Eucla',
        'Asia/Tokyo'                     => '(GMT+09:00) Osaka, Sapporo, Tokyo',
        'Asia/Seoul'                     => '(GMT+09:00) Seoul',
        'Asia/Yakutsk'                   => '(GMT+09:00) Yakutsk',
        'Australia/Adelaide'             => '(GMT+09:30) Adelaide',
        'Australia/Darwin'               => '(GMT+09:30) Darwin',
        'Australia/Brisbane'             => '(GMT+10:00) Brisbane',
        'Australia/Hobart'               => '(GMT+10:00) Hobart',
        'Asia/Vladivostok'               => '(GMT+10:00) Vladivostok',
        'Australia/Lord_Howe'            => '(GMT+10:30) Lord Howe Island',
        'Etc/GMT-11'                     => '(GMT+11:00) Solomon Is., New Caledonia',
        'Asia/Magadan'                   => '(GMT+11:00) Magadan',
        'Pacific/Norfolk'                => '(GMT+11:30) Norfolk Island',
        'Asia/Anadyr'                    => '(GMT+12:00) Anadyr, Kamchatka',
        'Pacific/Auckland'               => '(GMT+12:00) Auckland, Wellington',
        'Etc/GMT-12'                     => '(GMT+12:00) Fiji, Kamchatka, Marshall Is.',
        'Pacific/Chatham'                => '(GMT+12:45) Chatham Islands',
        'Pacific/Tongatapu'              => '(GMT+13:00) Nuku\'alofa',
        'Pacific/Kiritimati'             => '(GMT+14:00) Kiritimati',
    ];
}

/**
 * @return list<string>
 */
function get_dateformats(): array
{
    return [
        'd/m/Y' => 'dd/mm/yyyy',
        'd.m.Y' => 'dd.mm.yyyy',
        'm/d/Y' => 'mm/dd/yyyy',
        'Y/m/d' => 'yyyy/mm/dd',
        'd/m/y' => 'dd/mm/yy',
        'm/d/y' => 'mm/dd/yy',
        'y/m/d' => 'yy/mm/dd',
    ];
}

/**
 * @return list<string>
 */
function get_timeformats(): array
{
    return [
        'H:i:s'   => 'hh:mm:ss (24h)',
        'h:i:s a' => 'hh:mm:ss am/pm',
        'h:i:s A' => 'hh:mm:ss AM/PM',
    ];
}

/**
 * Returns the only payment option supported by the shop till.
 */
function get_payment_options(): array
{
    return [lang('Sales.cash') => lang('Sales.cash')];
}

/**
 * Builds payment options whose submitted value is fixed while the displayed label follows the current language.
 *
 * @param array<string, string> $line_to_value Language line to fixed English value.
 *
 * @return array<string, string> Fixed values to translated labels.
 */
function get_fixed_payment_options(array $line_to_value): array
{
    $options = [];

    foreach ($line_to_value as $line => $value) {
        $options[$value] = lang($line);
    }

    return $options;
}

/**
 * Returns every stored label that means cash, in all installed languages.
 *
 * Legacy payment types were stored as translated labels, so an Arabic sale may
 * still contain its Arabic word. New rows use the fixed English value, and all
 * those values are also included in the cross-language label list.
 *
 * @param string $line Language line to resolve, 'Sales.cash' or 'Sales.cash_adjustment'.
 *
 * @return list<string> The distinct labels for that line across installed languages.
 */
function get_translated_payment_labels(string $line, array $additional_lines = []): array
{
    static $cache = [];

    $lines = array_values(array_unique(array_merge([$line], $additional_lines)));
    $key   = implode('|', $lines);

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $labels = [];

    foreach ($lines as $payment_line) {
        $labels[] = lang($payment_line);

        foreach (config(App::class)->supportedLocales as $locale) {
            $translated = lang($payment_line, [], $locale);

            if (is_string($translated) && $translated !== '' && $translated !== $payment_line) {
                $labels[] = $translated;
            }
        }
    }

    $cache[$key] = array_values(array_unique(array_filter($labels, static fn (string $label): bool => $label !== '')));

    return $cache[$key];
}

/**
 * Returns language lines used to localize fixed payment types saved by sales, receivings, and expenses.
 *
 * External is saved by receivings and expenses only. Gift card payments are not listed because they are saved with
 * the card number after the label.
 *
 * @return list<string>
 */
function get_payment_type_lines(): array
{
    return [
        'Sales.cash',
        'Sales.cash_adjustment',
        'Sales.cash_deposit',
        'Sales.credit_deposit',
        'Sales.due',
        'Sales.debit',
        'Sales.credit',
        'Sales.check',
        'Sales.rewards',
        'Sales.external',
    ];
}

/**
 * Returns a fixed English storage value for every standard payment type.
 *
 * External is saved by receivings and expenses only. Gift card payments include a card number and remain unchanged;
 * the gift card module is disabled in the shop.
 */
function stored_payment_type(string $payment_type, array $additional_payment_types = []): string
{
    $trimmed = trim($payment_type);

    foreach ($additional_payment_types as $line => $fixed_value) {
        $sale_line = array_search($fixed_value, FIXED_SALE_PAYMENT_TYPES, true);
        $lines     = $sale_line === false ? [$line] : [$line, $sale_line];

        if (in_array($trimmed, get_translated_payment_labels($line, array_slice($lines, 1)), true)) {
            return $fixed_value;
        }
    }

    foreach (FIXED_SALE_PAYMENT_TYPES as $line => $fixed_value) {
        if (in_array($trimmed, get_translated_payment_labels($line), true)) {
            return $fixed_value;
        }
    }

    return $payment_type;
}

/**
 * Returns a legacy or fixed payment type in the current language.
 *
 * Existing rows may use any installed language's label; new rows use fixed English values. Any
 * matching label becomes the current language's word, while other values such as gift cards stay as-is.
 *
 * @param string $payment_type The payment type saved with the record.
 */
function localize_payment_type(string $payment_type, array $additional_payment_types = []): string
{
    $trimmed = trim($payment_type);

    foreach ($additional_payment_types as $line => $fixed_value) {
        $sale_line = array_search($fixed_value, FIXED_SALE_PAYMENT_TYPES, true);
        $lines     = $sale_line === false ? [$line] : [$line, $sale_line];

        if (in_array($trimmed, get_translated_payment_labels($line, array_slice($lines, 1)), true)) {
            return lang($sale_line === false ? $line : $sale_line);
        }
    }

    foreach (get_payment_type_lines() as $line) {
        if (in_array($trimmed, get_translated_payment_labels($line), true)) {
            return lang($line);
        }
    }

    return $payment_type;
}

/**
 * Localizes the known payment labels inside a report string such as "Cash 10.00, Due 2.00".
 */
function localize_payment_type_summary(string $payment_summary): string
{
    $parts = explode(', ', $payment_summary);

    foreach ($parts as &$part) {
        if (preg_match('/^(.*)\s+(-?\d+(?:\.\d+)?)$/u', $part, $matches) === 1) {
            $part = localize_payment_type($matches[1]) . ' ' . $matches[2];
        } else {
            $part = localize_payment_type($part);
        }
    }
    unset($part);

    return implode(', ', $parts);
}

/**
 * Checks whether a saved payment type contains the label of a payment type in any installed language.
 *
 * This keeps the upstream "contains" match of the payment filters, which compared only the viewer's label.
 *
 * @param string $payment_type The payment type saved with the record.
 * @param string $line         Language line of the payment type, such as 'Sales.cash'.
 */
function payment_type_contains(string $payment_type, string $line): bool
{
    foreach (get_translated_payment_labels($line) as $label) {
        if ($label !== '' && mb_stripos($payment_type, $label) !== false) {
            return true;
        }
    }

    return false;
}

/**
 * Determines if the current currency symbol is on the right side of the amount
 *
 * @return bool true is returned when the symbol should be displayed to the right of the amount. False otherwise.
 */
function is_right_side_currency_symbol(): bool
{
    $config = config(OSPOS::class)->settings;
    $fmt    = new NumberFormatter($config['number_locale'], NumberFormatter::CURRENCY);
    $fmt->setSymbol(NumberFormatter::CURRENCY_SYMBOL, $config['currency_symbol']);

    return ! preg_match('/^¤/', $fmt->getPattern());
}

/**
 * Returns the number of decimals to use in Quantities.
 *
 * @return int The number of decimals to include in the quantity.
 */
function quantity_decimals(): int
{
    $config = config(OSPOS::class)->settings;

    return $config['quantity_decimals'] ?? 0;
}

function totals_decimals(): int
{
    $config = config(OSPOS::class)->settings;

    return $config['currency_decimals'] ?? 0;
}

function cash_decimals(): int
{
    $config = config(OSPOS::class)->settings;

    return $config['cash_decimals'] ?? 0;
}

function tax_decimals(): int
{
    $config = config(OSPOS::class)->settings;

    return $config['tax_decimals'] ?? 0;
}

function to_date(int $date = DEFAULT_DATE): string
{
    $config = config(OSPOS::class)->settings;

    return date($config['dateformat'], $date);
}

function to_datetime(int $datetime = DEFAULT_DATETIME): string
{
    $config = config(OSPOS::class)->settings;

    return date($config['dateformat'] . ' ' . $config['timeformat'], $datetime);
}

/**
 * Formats a timestamp for a sales receipt with a day-first date and shop time.
 *
 * @param int $datetime Unix timestamp to format.
 *
 * @return string Day-first receipt date and configured time.
 */
function to_receipt_datetime(int $datetime = DEFAULT_DATETIME): string
{
    $config = config(OSPOS::class)->settings;

    return date('d/m/Y ' . $config['timeformat'], $datetime);
}

function to_currency(?string $number): string
{
    return to_decimals($number, 'currency_decimals', NumberFormatter::CURRENCY);
}

function to_currency_no_money(?string $number): string
{
    return to_decimals($number, 'currency_decimals');
}

function to_currency_tax(?string $number): string
{
    $config = config(OSPOS::class)->settings;

    if ($config['tax_included']) {    // TODO: ternary notation
        return to_decimals($number, 'tax_decimals', NumberFormatter::CURRENCY);
    }

    return to_decimals($number, 'currency_decimals', NumberFormatter::CURRENCY);
}

function to_tax_decimals($number): string
{
    // TODO: When the tax array is empty the value passed in is an empty string,  For now I "untyped" it to get past
    // the issue because I don't understand why an empty string is being passed in when I know the array is empty.
    // It looks like it must be creating a String value on the fly because the form is referring to the index 0 when
    // there IS no index[0] row in the table

    // Taxes that are null, '' or 0 don't need to be displayed
    // NOTE: do not remove this line otherwise the items edit form will show a tax with 0, and it will save it
    if (empty($number)) {
        return $number;
    }

    return to_decimals($number, 'tax_decimals');
}

function to_quantity_decimals(?string $number): string
{
    return to_decimals($number, 'quantity_decimals');
}

/**
 * Converts a string to locale-specific number format for display.
 */
function to_decimals(?string $number, ?string $decimals = null, int $type = NumberFormatter::DECIMAL): string
{
    if (! isset($number)) {
        return '';
    }

    static $formatters = [];

    $config    = config(OSPOS::class)->settings;
    $digits    = empty($decimals) ? DEFAULT_PRECISION : $config[$decimals];
    $separator = ! empty($config['thousands_separator']);
    $key       = json_encode([$config['number_locale'], $type, $digits, $separator, $config['currency_symbol']]);

    // A report formats several amounts for each sale, and making a formatter takes far longer than using it.
    if (! isset($formatters[$key])) {
        $fmt = new NumberFormatter($config['number_locale'], $type);
        $fmt->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $digits);
        $fmt->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $digits);

        if (! $separator) {
            $fmt->setTextAttribute(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, '');
        }
        $fmt->setSymbol(NumberFormatter::CURRENCY_SYMBOL, $config['currency_symbol']);
        $formatters[$key] = $fmt;
    }

    return $formatters[$key]->format((float) $number);
}

/**
 * @return false|float|int|mixed|string
 */
function parse_quantity(string $number): mixed
{
    return parse_decimals($number, quantity_decimals());
}

/**
 * @return false|float|int|mixed|string
 */
function parse_tax(string $number): mixed
{
    return parse_decimals($number, tax_decimals());
}

/**
 * @return false|float|int|mixed|string
 */
function parse_decimals(string $number, ?int $decimals = null): mixed
{
    if (empty($number)) {
        return $number;
    }

    $config = config(OSPOS::class)->settings;

    $fmt = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);

    if (! $decimals) {
        $decimals = (int) ($config['currency_decimals']);
        $fmt->setAttribute(NumberFormatter::FRACTION_DIGITS, $decimals);
    }

    if (empty($config['thousands_separator'])) {
        $fmt->setTextAttribute(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, '');
    }

    try {
        $locale_safe_number = $fmt->parse($number);

        if (
            $locale_safe_number === false
            || $locale_safe_number > MAX_PRECISION
            || $locale_safe_number > 1.e14
        ) {
            return false;
        }

        return (float) $locale_safe_number;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Time locale conversion utility
 */
function dateformat_momentjs(string $php_format): string
{
    $SYMBOLS_MATCHING = [
        'd' => 'DD',
        'D' => 'ddd',
        'j' => 'D',
        'l' => 'dddd',
        'N' => 'E',
        'S' => 'o',
        'w' => 'e',
        'z' => 'DDD',
        'W' => 'W',
        'F' => 'MMMM',
        'm' => 'MM',
        'M' => 'MMM',
        'n' => 'M',
        't' => '', // No equivalent
        'L' => '', // No equivalent
        'o' => 'YYYY',
        'Y' => 'YYYY',
        'y' => 'YY',
        'a' => 'a',
        'A' => 'A',
        'B' => '', // No equivalent
        'g' => 'h',
        'G' => 'H',
        'h' => 'hh',
        'H' => 'HH',
        'i' => 'mm',
        's' => 'ss',
        'u' => 'SSS',
        'e' => 'zz', // Deprecated since version $1.6.0 of moment.js
        'I' => '', // No equivalent
        'O' => '', // No equivalent
        'P' => '', // No equivalent
        'T' => '', // No equivalent
        'Z' => '', // No equivalent
        'c' => '', // No equivalent
        'r' => '', // No equivalent
        'U' => 'X',
    ];

    return strtr($php_format, $SYMBOLS_MATCHING);
}

function dateformat_mysql(): string
{
    $config     = config(OSPOS::class)->settings;
    $php_format = $config['dateformat'];

    $SYMBOLS_MATCHING = [
        // Day
        'd' => '%d',
        'D' => '%a',
        'j' => '%e',
        'l' => '%W',
        'N' => '',
        'S' => '',
        'w' => '',
        'z' => '',
        // Week
        'W' => '',
        // Month
        'F' => '',
        'm' => '%m',
        'M' => '%b',
        'n' => '%c',
        't' => '',
        // Year
        'L' => '',
        'o' => '',
        'Y' => '%Y',
        'y' => '%y',
        // Time
        'a' => '',
        'A' => '%p',
        'B' => '',
        'g' => '%l',
        'G' => '%k',
        'h' => '%H',
        'H' => '%k',
        'i' => '%i',
        's' => '%S',
        'u' => '%f',
    ];

    return strtr($php_format, $SYMBOLS_MATCHING);
}

function dateformat_bootstrap(string $php_format): string
{
    $SYMBOLS_MATCHING = [
        // Day
        'd' => 'dd',
        'D' => 'd',
        'j' => 'd',
        'l' => 'dd',
        'N' => '',
        'S' => '',
        'w' => '',
        'z' => '',
        // Week
        'W' => '',
        // Month
        'F' => 'MM',
        'm' => 'mm',
        'M' => 'M',
        'n' => 'm',
        't' => '',
        // Year
        'L' => '',
        'o' => '',
        'Y' => 'yyyy',
        'y' => 'yy',
        // Time
        'a' => 'p',
        'A' => 'P',
        'B' => '',
        'g' => 'H',
        'G' => 'h',
        'h' => 'HH',
        'H' => 'hh',
        'i' => 'ii',
        's' => 'ss',
        'u' => '',
    ];

    return strtr($php_format, $SYMBOLS_MATCHING);
}

function valid_date(string $date): bool    // TODO: need a better name for $date.  Perhaps $candidate. Also the function name would be better as is_valid_date()
{
    $config = config(OSPOS::class)->settings;

    return DateTime::createFromFormat($config['dateformat'], $date);
}

function valid_decimal(string $decimal): bool    // TODO: need a better name for $decimal.  Perhaps $candidate. Also the function name would be better as is_valid_decimal()
{
    return preg_match('/^(\d*\.)?\d+$/', $decimal) === 1;
}

function encode_array(array $data): array
{
    array_walk($data, static function (&$value, $key) {
        $value = rawurlencode($value);
    });

    return $data;
}

function decode_array(array $data): array
{
    array_walk($data, static function (&$value, $key) {
        $value = rawurldecode($value);
    });

    return $data;
}
