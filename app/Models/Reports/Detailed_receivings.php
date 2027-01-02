<?php

namespace App\Models\Reports;

use App\Models\Receiving;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\OSPOS;
use Generator;

/**
 * Provides paged receiving summaries, filtered totals, and expandable item lines.
 */
class Detailed_receivings extends Paged_report
{
    /**
     * Builds report receiving rows, optionally limited to requested receiving ids.
     */
    public function create(array $inputs): void
    {
        model(Receiving::class)->create_temp_table($inputs);
    }

    /**
     * Returns the receiving report summary and item labels.
     */
    public function getDataColumns(): array
    {
        return [
            'summary' => [
                ['id' => lang('Reports.receiving_id')],
                ['receiving_time' => lang('Reports.date'), 'sortable' => false],
                ['quantity'       => lang('Reports.quantity')],
                ['employee_name'  => lang('Reports.received_by')],
                ['supplier_name'  => lang('Reports.supplied_by')],
                ['currency'       => lang('Reports.currency')],
                ['total'          => lang('Reports.total'), 'sorter' => 'number_sorter'],
                ['vat'            => lang('Reports.vat'), 'sorter' => 'number_sorter'],
                ['lbp_total'      => lang('Reports.lbp_total'), 'sorter' => 'number_sorter'],
                ['payment_type'   => lang('Reports.payment_type')],
                ['comment'        => lang('Reports.comments')],
                ['reference'      => lang('Receivings.reference')],
            ],
            'details' => [
                lang('Reports.item_number'),
                lang('Reports.name'),
                lang('Reports.category'),
                lang('Reports.quantity'),
                lang('Reports.free'),
                lang('Reports.total'),
                lang('Reports.vat'),
                lang('Reports.discount'),
            ],
        ];
    }

    /**
     * Returns one receiving's full summary and its localized payment type.
     */
    public function getDataByReceivingId(string $receiving_id): array
    {
        $builder = $this->db->table('receivings_items_temp');
        $builder->select('receiving_id, MAX(receiving_time) AS receiving_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(CONCAT(employee.first_name, " ", employee.last_name)) AS employee_name,
            MAX(supplier.company_name) AS supplier_name, SUM(subtotal) AS subtotal, SUM(total) AS total,
            SUM(vat_amount) AS vat, SUM(profit) AS profit, MAX(currency) AS currency,
            MAX(lbp_total) AS lbp_total, MAX(payment_type) AS payment_type, MAX(comment) AS comment, MAX(reference) AS reference');
        $builder->join('people AS employee', 'receivings_items_temp.employee_id = employee.person_id');
        $builder->join('suppliers AS supplier', 'receivings_items_temp.supplier_id = supplier.person_id', 'left');
        $builder->where('receiving_id', $receiving_id);
        $builder->groupBy('receiving_id');
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed receiving row could not be read.');
        }
        $row = $query->getRowArray();
        if ($row !== null && isset($row['payment_type'])) {
            $row['payment_type'] = localize_payment_type((string) $row['payment_type']);
        }

        return $row;
    }

    /**
     * Returns matching receiving ids in normal or newest-first order without making the working table.
     *
     * @return list<int>
     */
    public function getKeys(array $inputs): array
    {
        $builder = $this->db->table('receivings AS receivings');
        $builder->select('receivings.receiving_id');
        $builder->join('receivings_items AS report_lines', 'report_lines.receiving_id = receivings.receiving_id', 'inner');
        $builder->join('items AS report_items', 'report_items.item_id = report_lines.item_id', 'inner');
        $builder->join('people AS report_employee', 'report_employee.person_id = receivings.employee_id', 'inner');
        $builder->where($this->periodCondition($inputs), null, false);
        if (($inputs['supplier_id'] ?? 'all') !== 'all') {
            $builder->where('receivings.supplier_id', $inputs['supplier_id']);
        }
        $this->applyLineFilters($inputs, $builder);
        $builder->groupBy('receivings.receiving_id');
        if (($inputs['receiving_type'] ?? 'all') === 'requisitions') {
            $builder->having('SUM(report_lines.quantity_purchased) = 0', null, false);
        }
        $order = ($inputs['order'] ?? '') === 'newest' ? 'DESC' : 'ASC';
        if ($order === 'DESC') {
            $builder->orderBy('receivings.receiving_time', 'DESC');
        }
        $builder->orderBy('receivings.receiving_id', $order);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed receiving ids could not be read.');
        }

        return array_map(static fn (array $row): int => (int) $row['receiving_id'], $query->getResultArray());
    }

    /**
     * Streams the receiving summary rows that match the current working-table filters.
     * A saved pound total is given only when every line of that receiving is included in the report.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function eachSummaryRow(array $inputs): Generator
    {
        $line_counts          = $this->getLineCounts();
        $builder              = $this->summaryBuilder($inputs);
        $result_mode          = $this->db->resultMode;
        $this->db->resultMode = MYSQLI_USE_RESULT;

        try {
            $query = $builder->get();
        } finally {
            $this->db->resultMode = $result_mode;
        }
        if (! $query) {
            throw new DatabaseException('Detailed receiving summaries could not be read.');
        }

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            if (isset($row['payment_type'])) {
                $row['payment_type'] = localize_payment_type((string) $row['payment_type']);
            }

            yield $this->clearIncompleteLbpTotal($row, $line_counts);
        }
    }

    /**
     * Returns the working-table receiving summary query with its line filters.
     */
    private function summaryBuilder(array $inputs): BaseBuilder
    {
        $builder = $this->db->table('receivings_items_temp AS receivings_items_temp');
        $builder->select('receiving_id, MAX(receiving_time) AS receiving_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(CONCAT(employee.first_name, " ", employee.last_name)) AS employee_name,
            MAX(supplier.company_name) AS supplier_name, SUM(total) AS total, SUM(vat_amount) AS vat,
            SUM(profit) AS profit, MAX(currency) AS currency,
            MAX(lbp_total) AS lbp_total, COUNT(*) AS report_line_count,
            MAX(payment_type) AS payment_type,
            MAX(comment) AS comment, MAX(reference) AS reference');
        $builder->join('people AS employee', 'receivings_items_temp.employee_id = employee.person_id');
        $builder->join('suppliers AS supplier', 'receivings_items_temp.supplier_id = supplier.person_id', 'left');
        $this->applyLineFilters($inputs, $builder);
        $builder->groupBy('receiving_id', 'receiving_time');
        if (($inputs['receiving_type'] ?? 'all') === 'requisitions') {
            $builder->having('items_purchased = 0');
        }
        if (($inputs['order'] ?? '') === 'newest') {
            $builder->orderBy('MAX(receiving_time)', 'DESC', false);
            $builder->orderBy('receiving_id', 'DESC');
        } else {
            $builder->orderBy('MAX(receiving_id)', 'ASC', false);
        }

        return $builder;
    }

    /**
     * Applies the selected location and receiving type conditions to line rows.
     */
    private function applyLineFilters(array $inputs, BaseBuilder $builder): void
    {
        if (($inputs['location_id'] ?? 'all') != 'all') {
            $builder->where('item_location', $inputs['location_id']);
        }

        switch ($inputs['receiving_type'] ?? 'all') {
            case 'receiving':
                $builder->where('quantity_purchased >', 0);
                break;

            case 'returns':
                $builder->where('quantity_purchased <', 0);
                break;
        }
    }

    /**
     * Returns the newest receiving id, or 0 when there is none.
     */
    public function getNewestId(): int
    {
        return (int) ($this->db->table('receivings')->selectMax('receiving_id')->get()->getRow()->receiving_id ?? 0);
    }

    /**
     * Returns an opaque receiving id for a row.
     */
    public function rowKey(array $row): int|string
    {
        return (int) $row['receiving_id'];
    }

    /**
     * Returns how many rows the list has for the receivings of the totals, and the sum of their ids.
     *
     * @return array{count: int, id_sum: int}
     */
    public function getRowCheck(array $inputs): array
    {
        $ids = [];

        foreach ($this->eachSummaryRow($inputs) as $row) {
            $ids[] = (int) $row['receiving_id'];
        }

        return ['count' => count($ids), 'id_sum' => array_sum($ids)];
    }

    /**
     * Returns receiving totals for the selected line filters and a complete saved pound total where possible.
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('receivings_items_temp');
        $builder->select('SUM(total) AS total, SUM(vat_amount) AS vat');
        $this->applyFooterLineFilters($inputs, $builder);
        $summary = $builder->get()->getRowArray();

        $lbpBuilder = $this->db->table('receivings_items_temp');
        $lbpBuilder->select('receiving_id, MAX(lbp_total) AS lbp_total, SUM(quantity_purchased) AS items_purchased, COUNT(*) AS report_line_count');
        $this->applyFooterLineFilters($inputs, $lbpBuilder);
        $receivingRows = $lbpBuilder->groupBy('receiving_id')->get()->getResultArray();
        $lineCounts    = $this->getLineCounts();
        $lbpTotal      = 0;
        $missingCount  = 0;

        foreach ($receivingRows as $row) {
            $row = $this->clearIncompleteLbpTotal($row, $lineCounts);
            if ($row['lbp_total'] === null) {
                $missingCount++;
            } else {
                $lbpTotal += (int) $row['lbp_total'];
            }
        }
        $summary['lbp_total'] = complete_lbp_total(['lbp_total' => $lbpTotal, 'missing_count' => $missingCount]);

        return $summary;
    }

    /**
     * Applies location and type filters used by the existing receiving footer, including zero quantity lines for requisitions.
     */
    private function applyFooterLineFilters(array $inputs, BaseBuilder $builder): void
    {
        $this->applyLineFilters($inputs, $builder);
        if (($inputs['receiving_type'] ?? 'all') === 'requisitions') {
            $builder->where('quantity_purchased', 0);
        }
    }

    /**
     * Returns the legacy receiving summary/details structure, preserving its line grouping and display quantities.
     */
    public function getData(array $inputs): array
    {
        $data = ['summary' => $this->getSummaryRows($inputs), 'details' => []];

        foreach ($data['summary'] as $key => $row) {
            $data['details'][$key] = $this->getReceivingLines((int) $row['receiving_id'], $inputs['definition_ids'] ?? []);
        }

        return $data;
    }

    /**
     * Returns all grouped and attribute-aware item lines for one receiving.
     *
     * @param list<int> $definition_ids Attribute definitions shown in the report.
     *
     * @return list<array<string, mixed>>
     */
    public function getReceivingLines(int $receiving_id, array $definition_ids = []): array
    {
        $builder = $this->db->table('receivings_items_temp');
        $builder->select('MAX(name) AS name, MAX(item_number) AS item_number, MAX(category) AS category,
            MAX(quantity_purchased) AS quantity_purchased, MAX(serialnumber) AS serialnumber,
            MAX(total) AS total, MAX(vat_amount) AS vat_amount, MAX(free_quantity) AS free_quantity,
            MAX(discount) AS discount, MAX(discount_type) AS discount_type, MAX(item_location) AS item_location,
            MAX(item_receiving_quantity) AS receiving_quantity, MAX(pack_unit) AS pack_unit');
        $builder->join('items', 'receivings_items_temp.item_id = items.item_id');
        if ($definition_ids !== []) {
            $format = $this->db->escape(dateformat_mysql());
            $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_value) ORDER BY definition_id SEPARATOR \'|\') AS attribute_values');
            $builder->select("GROUP_CONCAT(DISTINCT CONCAT_WS('_', definition_id, DATE_FORMAT(attribute_date, {$format})) SEPARATOR '|') AS attribute_dtvalues");
            $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_decimal) SEPARATOR \'|\') AS attribute_dvalues');
            $builder->join('attribute_links', 'attribute_links.item_id = items.item_id AND attribute_links.receiving_id = receivings_items_temp.receiving_id AND definition_id IN (' . implode(',', array_map('intval', $definition_ids)) . ')', 'left');
            $builder->join('attribute_values', 'attribute_values.attribute_id = attribute_links.attribute_id', 'left');
        }
        $builder->where('receivings_items_temp.receiving_id', $receiving_id);
        $builder->groupBy(['receivings_items_temp.receiving_id', 'receivings_items_temp.item_id']);
        $builder->groupBy('CASE WHEN pack_unit IS NOT NULL OR price_includes_vat = 1 THEN line ELSE 0 END', false);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed receiving lines could not be read.');
        }
        $details = $query->getResultArray();

        foreach ($details as &$detail) {
            if (! empty($detail['pack_unit'])) {
                $detail['name'] .= ' (' . lang('Receivings.unit_' . $detail['pack_unit']) . ')';
            }
        }
        unset($detail);

        return $details;
    }

    /**
     * Returns how many lines each receiving of the working table has, without the report's line filters.
     *
     * @return array<int, int>
     */
    private function getLineCounts(): array
    {
        $rows = $this->db->table('receivings_items_temp')->select('receiving_id, COUNT(*) AS line_count')->groupBy('receiving_id')->get()->getResultArray();

        return array_map('intval', array_column($rows, 'line_count', 'receiving_id'));
    }

    /**
     * Hides the saved pound total when report filters leave out any line of the receiving.
     *
     * @param array<int, int> $line_counts Lines of each receiving without filters.
     */
    private function clearIncompleteLbpTotal(array $row, array $line_counts): array
    {
        if ((int) $row['report_line_count'] < ($line_counts[(int) $row['receiving_id']] ?? 0)) {
            $row['lbp_total'] = null;
        }
        unset($row['report_line_count']);

        return $row;
    }

    /**
     * Builds the configured date or date-time receiving condition, including a report id ceiling.
     */
    private function periodCondition(array $inputs): string
    {
        $config = config(OSPOS::class)->settings;
        $where  = empty($config['date_or_time_format'])
            ? 'DATE(receivings.receiving_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date'])
            : 'receivings.receiving_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
        if (isset($inputs['last_receiving_id'])) {
            $where .= ' AND receivings.receiving_id <= ' . (int) $inputs['last_receiving_id'];
        }

        return $where;
    }
}
