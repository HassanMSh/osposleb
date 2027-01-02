<?php

namespace App\Models\Reports;

use Generator;

/**
 * Provides the row paging, search, sort validation, and key checks shared by detailed reports.
 */
abstract class Paged_report extends Report
{
    /**
     * Returns every matching opaque row key in report order without building the report working table.
     *
     * @return list<int|string>
     */
    abstract public function getKeys(array $inputs): array;

    /**
     * Streams report summaries in report order after the working table has been prepared.
     *
     * @return Generator<int, array<string, mixed>>
     */
    abstract public function eachSummaryRow(array $inputs): Generator;

    /**
     * Returns the opaque key for one summary row.
     */
    abstract public function rowKey(array $row): int|string;

    /**
     * Returns the row count and summed leading row ids covered by the totals.
     *
     * @return array{count: int, id_sum: int}
     */
    abstract public function getRowCheck(array $inputs): array;

    /**
     * Returns matching summary rows in report order.
     *
     * @return list<array<string, mixed>>
     */
    public function getSummaryRows(array $inputs): array
    {
        return iterator_to_array($this->eachSummaryRow($inputs), false);
    }

    /**
     * Returns the summary columns used to validate full-period sorting.
     *
     * @return list<array<string, mixed>>
     */
    protected function getSummaryColumns(): array
    {
        $columns = $this->getDataColumns();

        return $columns['summary'] ?? $columns;
    }

    /**
     * Checks one formatted summary row with bootstrap-table's text and integer comparison rules.
     * The edit link and opaque row key are omitted because neither is a visible report column.
     *
     * @param array<string, mixed> $row Formatted report row.
     */
    public function matchesSearch(array $row, string $text): bool
    {
        if ($text === '') {
            return true;
        }

        $needle = mb_strtolower($text);
        preg_match('/(?:(<=|=>|=<|>=|>|<)(?:\s+)?(-?\d+)?|(-?\d+)?(\s+)?(<=|=>|=<|>=|>|<))/u', $text, $matches);
        $operator   = ($matches[1] ?? '') !== '' ? $matches[1] : ($matches[5] ?? '') . 'l';
        $comparison = $this->parseIntegerPrefix(($matches[2] ?? '') !== '' ? $matches[2] : ($matches[3] ?? ''));
        unset($row['edit'], $row['key']);

        foreach ($row as $value) {
            if ($value === null) {
                continue;
            }

            $number = $comparison === null ? null : $this->parseIntegerPrefix((string) $value);

            if (($number !== null && $this->matchesIntegerComparison($number, $comparison, $operator)) || str_contains(mb_strtolower((string) $value), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports whether a summary field exists and is sortable in the configured table columns.
     */
    public function isSortableSummaryField(string $field): bool
    {
        foreach ($this->getSummaryColumns() as $column) {
            $name = array_key_first($column);
            if ($name === $field) {
                return isset($column['sortable']) ? $column['sortable'] !== false : $column[$name] !== '';
            }
        }

        return false;
    }

    /**
     * Validates a bounded hyphen-separated list of integer or sale-item row keys.
     *
     * @return list<int|string>|null A valid list of at most 500 keys, or null for invalid input.
     */
    public function validateKeys(string $value): ?array
    {
        $pattern = $this->usesCompositeKeys() ? '/^\d+_\d+(?:-\d+_\d+)*$/D' : '/^\d+(?:-\d+)*$/D';
        if (preg_match($pattern, $value) !== 1) {
            return null;
        }

        $parts = explode('-', $value);
        if (count($parts) > 500) {
            return null;
        }

        $keys = [];
        foreach ($parts as $part) {
            if ($this->usesCompositeKeys()) {
                [$saleId, $itemId] = explode('_', $part, 2);
                $saleId = self::checkedIntegerKey($saleId);
                $itemId = self::checkedIntegerKey($itemId);
                if ($saleId === null || $itemId === null) {
                    return null;
                }
                $keys[] = $saleId . '_' . $itemId;
                continue;
            }

            $id = self::checkedIntegerKey($part);
            if ($id === null) {
                return null;
            }
            $keys[] = $id;
        }

        return $keys;
    }

    /**
     * Validates a legacy list of at most 500 integer sale ids.
     *
     * @return list<int>|null A valid list, or null for invalid input.
     */
    public static function validateIntegerKeys(string $value): ?array
    {
        if (preg_match('/^\d+(?:-\d+)*$/D', $value) !== 1) {
            return null;
        }
        $parts = explode('-', $value);
        if (count($parts) > 500) {
            return null;
        }
        $keys = [];
        foreach ($parts as $part) {
            $id = self::checkedIntegerKey($part);
            if ($id === null) {
                return null;
            }
            $keys[] = $id;
        }

        return $keys;
    }

    /**
     * Tells key validation whether this report uses a sale id and item id pair.
     */
    protected function usesCompositeKeys(): bool
    {
        return false;
    }

    /**
     * Checks that a decimal key component fits the platform integer range.
     */
    private static function checkedIntegerKey(string $value): ?int
    {
        $trimmed = ltrim($value, '0');
        $trimmed = $trimmed === '' ? '0' : $trimmed;
        $max     = (string) PHP_INT_MAX;
        if (strlen($trimmed) > strlen($max) || (strlen($trimmed) === strlen($max) && strcmp($trimmed, $max) > 0)) {
            return null;
        }

        return (int) $trimmed;
    }

    /**
     * Parses the leading signed decimal integer the same way JavaScript parseInt(value, 10) does.
     */
    private function parseIntegerPrefix(string $value): ?float
    {
        if (preg_match('/^\s*([+-]?\d+)/u', $value, $matches) !== 1) {
            return null;
        }

        return (float) $matches[1];
    }

    /**
     * Applies bootstrap-table's less-than, greater-than, and equality comparison aliases.
     */
    private function matchesIntegerComparison(float $value, float $comparison, string $operator): bool
    {
        return match ($operator) {
            '>', '<l' => $value > $comparison,
            '<', '>l' => $value < $comparison,
            '<=', '=<', '>=l', '=>l' => $value <= $comparison,
            '>=', '=>', '<=l', '=<l' => $value >= $comparison,
            default => false,
        };
    }
}
