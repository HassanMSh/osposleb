<?php

namespace App\Controllers;

use App\Models\Audit_log_search;
use App\Models\Item;
use DateTimeImmutable;

/**
 * Shows the audit log to the administrator, read only (#389).
 * Opening it needs the Settings grant (`config`), the administrator capability of the shop.
 * There is no way to change or remove an audit line here or anywhere else in the app.
 */
class Audit_logs extends Secure_Controller
{
    public const PAGE_SIZE = 50;

    /**
     * The kinds of record a filter can choose. Only types that the app writes are listed.
     */
    public const RECORD_TYPES = ['sale', 'cart', 'receiving', 'item', 'stock', 'employee', 'settings'];

    public function __construct()
    {
        parent::__construct('config');
    }

    /**
     * Lists audit lines, newest first, for a date range, an employee and a kind of record.
     */
    public function getIndex(): void
    {
        helper('locale');
        $filters     = $this->filters();
        $page        = max(1, (int) $this->request->getGet('page'));
        $search      = $this->search();
        $raw_item_id = $this->request->getGet('item_id');
        $item_id     = is_scalar($raw_item_id) && preg_match('/^\d+$/D', (string) $raw_item_id) === 1 && (int) $raw_item_id > 0
            ? (int) $raw_item_id
            : null;
        $search_filters    = $item_id === null ? $filters : ['item_id' => $item_id];
        $total             = $search->count($search_filters);
        $names             = $search->employees();
        $item_history_name = null;
        if ($item_id !== null) {
            $item_name         = (string) model(Item::class)->get_info($item_id)->name;
            $item_history_name = $item_name !== '' ? $item_name : (string) $item_id;
        }

        echo view('audit_logs/manage', [
            'filters'           => $filters,
            'rows'              => $search->search($search_filters, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE),
            'total'             => $total,
            'page'              => $page,
            'pages'             => max(1, (int) ceil($total / self::PAGE_SIZE)),
            'employees'         => $names,
            'names'             => $names,
            'record_types'      => self::RECORD_TYPES,
            'item_id'           => $item_id,
            'item_history_name' => $item_history_name,
            // The change arrow points from old to new, which reads the other way in Arabic.
            'right_to_left' => is_right_to_left(),
        ]);
    }

    /**
     * Reads the filters from the address. A missing or wrong date falls back to the last seven days.
     *
     * @return array{start:string, end:string, employee_id:int|null, record_type:string|null}
     */
    protected function filters(): array
    {
        $end   = $this->date((string) $this->request->getGet('end_date')) ?? date('Y-m-d');
        $start = $this->date((string) $this->request->getGet('start_date')) ?? date('Y-m-d', strtotime($end . ' -6 days'));
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        $employee_id = (int) $this->request->getGet('employee_id');
        $record_type = (string) $this->request->getGet('record_type');

        return [
            'start'       => $start,
            'end'         => $end,
            'employee_id' => $employee_id > 0 ? $employee_id : null,
            'record_type' => in_array($record_type, self::RECORD_TYPES, true) ? $record_type : null,
        ];
    }

    /**
     * Returns the reader of the audit log. Tests replace it.
     */
    protected function search(): Audit_log_search
    {
        return new Audit_log_search();
    }

    /**
     * Returns a Y-m-d date, or null when the text is not one.
     */
    private function date(string $text): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text ? $text : null;
    }
}
