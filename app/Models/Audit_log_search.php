<?php

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Reads the audit log for the Audit Log screen and the voids summary (#389, #391).
 * It only reads: the audit log has no way to change or remove a line from the app.
 */
class Audit_log_search
{
    /**
     * Actions that took lines off the till before the sale was saved (#391).
     */
    public const VOID_ACTIONS = ['void', 'void_line', 'void_qty'];

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Returns one page of audit lines, newest first.
     *
     * @param array{start?:string, end?:string, employee_id?:int|null, record_type?:string|null, action?:string|null, item_id?:int|null} $filters Dates as Y-m-d, both days included.
     *
     * @return list<array<string, mixed>> Lines with old_values and new_values decoded.
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $rows = $this->filtered($filters)
            ->orderBy('audit_id', 'desc')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        foreach ($rows as &$row) {
            $row['old_values'] = $row['old_values'] === null ? null : json_decode((string) $row['old_values'], true);
            $row['new_values'] = $row['new_values'] === null ? null : json_decode((string) $row['new_values'], true);
        }
        unset($row);

        return $rows;
    }

    /**
     * Counts the audit lines that match the filters.
     *
     * @param array{start?:string, end?:string, employee_id?:int|null, record_type?:string|null, action?:string|null, item_id?:int|null} $filters
     */
    public function count(array $filters): int
    {
        return $this->filtered($filters)->countAllResults();
    }

    /**
     * Lists every employee who has an audit line, by the name saved on the line, for the employee filter.
     *
     * @return array<int, string> Names by employee id.
     */
    public function employees(): array
    {
        $names = [];

        foreach ($this->db->table('audit_log')->select('employee_id, MAX(employee_name) AS employee_name')->groupBy('employee_id')->orderBy('employee_name', 'asc')->get()->getResultArray() as $row) {
            $names[(int) $row['employee_id']] = (string) $row['employee_name'];
        }

        return $names;
    }

    /**
     * Counts each employee's voids in a time range and adds up the removed amounts (before VAT).
     *
     * @return list<array{employee_id:int, name:string, count:int, amount:string}> Sorted by name.
     */
    public function void_summary(string $start, string $end): array
    {
        $rows = $this->db->table('audit_log')
            ->select('employee_id, employee_name, old_values')
            ->where('record_type', 'cart')
            ->whereIn('action', self::VOID_ACTIONS)
            ->where('created_at >=', $start)
            ->where('created_at <', $end)
            ->get()
            ->getResultArray();

        $summary = [];

        foreach ($rows as $row) {
            $employee_id = (int) $row['employee_id'];
            $values      = json_decode((string) $row['old_values'], true);
            $amount      = is_array($values) && is_numeric($values['amount'] ?? null) ? (string) $values['amount'] : '0';

            $summary[$employee_id] ??= ['employee_id' => $employee_id, 'name' => (string) $row['employee_name'], 'count' => 0, 'amount' => '0'];
            $summary[$employee_id]['count']++;
            $summary[$employee_id]['amount'] = bcadd($summary[$employee_id]['amount'], $amount, 8);
        }

        usort($summary, static fn (array $left, array $right): int => strnatcasecmp($left['name'], $right['name']));

        return array_values($summary);
    }

    /**
     * Builds the query for the filters.
     */
    private function filtered(array $filters): BaseBuilder
    {
        $builder = $this->db->table('audit_log');

        if (! empty($filters['item_id'])) {
            return $builder
                ->where('record_id', (int) $filters['item_id'])
                ->whereIn('record_type', ['item', 'stock']);
        }

        $builder->where('created_at >=', $filters['start'] . ' 00:00:00')
            ->where('created_at <=', $filters['end'] . ' 23:59:59');

        if (! empty($filters['employee_id'])) {
            $builder->where('employee_id', (int) $filters['employee_id']);
        }
        if (! empty($filters['record_type'])) {
            $builder->where('record_type', $filters['record_type']);
        }
        if (! empty($filters['action'])) {
            $builder->where('action', $filters['action']);
        }

        return $builder;
    }
}
