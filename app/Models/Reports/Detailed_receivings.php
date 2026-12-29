<?php

namespace App\Models\Reports;

use App\Models\Receiving;

/**
 * @property Receiving receiving
 */
class Detailed_receivings extends Report
{
    /**
     * Builds the report rows, including each receiving's saved pound total.
     */
    public function create(array $inputs): void
    {
        // Create our temp tables to work with the data in our report
        $receiving = model(Receiving::class);
        $receiving->create_temp_table($inputs);
    }

    /**
     * Returns the report labels for dollar and pound totals.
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
     * Returns one receiving summary with its saved pound total.
     */
    public function getDataByReceivingId(string $receiving_id): array
    {
        $builder = $this->db->table('receivings_items_temp');
        $builder->select('receiving_id,
            MAX(receiving_time) as receiving_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(CONCAT(employee.first_name, " ", employee.last_name)) AS employee_name,
            MAX(supplier.company_name) AS supplier_name,
            SUM(subtotal) AS subtotal,
            SUM(total) AS total,
            SUM(vat_amount) AS vat,
            SUM(profit) AS profit,
            MAX(currency) AS currency,
            MAX(lbp_total) AS lbp_total,
            MAX(payment_type) as payment_type,
            MAX(comment) as comment,
            MAX(reference) as reference');
        $builder->join('people AS employee', 'receivings_items_temp.employee_id = employee.person_id');
        $builder->join('suppliers AS supplier', 'receivings_items_temp.supplier_id = supplier.person_id', 'left');
        $builder->where('receiving_id', $receiving_id);
        $builder->groupBy('receiving_id');

        $row = $builder->get()->getRowArray();

        if ($row !== null && isset($row['payment_type'])) {
            $row['payment_type'] = localize_payment_type((string) $row['payment_type']);
        }

        return $row;
    }

    /**
     * Returns filtered receiving summaries and their item details.
     * A saved pound total is shown only when every line in that receiving is included in the report.
     */
    public function getData(array $inputs): array
    {
        $builder = $this->db->table('receivings_items_temp AS receivings_items_temp');
        $builder->select('receiving_id,
            MAX(receiving_time) as receiving_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(CONCAT(employee.first_name," ",employee.last_name)) AS employee_name,
            MAX(supplier.company_name) AS supplier_name,
            SUM(total) AS total,
            SUM(vat_amount) AS vat,
            SUM(profit) AS profit,
            MAX(currency) AS currency,
            MAX(lbp_total) AS lbp_total,
            COUNT(*) AS report_line_count,
            MAX(payment_type) AS payment_type,
            MAX(comment) AS comment,
            MAX(reference) AS reference');
        $builder->join('people AS employee', 'receivings_items_temp.employee_id = employee.person_id');
        $builder->join('suppliers AS supplier', 'receivings_items_temp.supplier_id = supplier.person_id', 'left');

        if ($inputs['location_id'] != 'all') {
            $builder->where('item_location', $inputs['location_id']);
        }

        if ($inputs['receiving_type'] == 'receiving') {    // TODO: These if statements should be replaced with a switch statement
            $builder->where('quantity_purchased >', 0);
        } elseif ($inputs['receiving_type'] == 'returns') {
            $builder->where('quantity_purchased <', 0);
        } elseif ($inputs['receiving_type'] == 'requisitions') {
            $builder->having('items_purchased = 0');
        }

        $builder->groupBy('receiving_id', 'receiving_time');
        $builder->orderBy('MAX(receiving_id)');

        $data            = [];
        $data['summary'] = $this->clearIncompleteLbpTotals($builder->get()->getResultArray());

        foreach ($data['summary'] as &$summary_row) {
            if (isset($summary_row['payment_type'])) {
                $summary_row['payment_type'] = localize_payment_type((string) $summary_row['payment_type']);
            }
        }
        unset($summary_row);

        $data['details'] = [];

        $builder = $this->db->table('receivings_items_temp');

        foreach ($data['summary'] as $key => $value) {
            $builder->select('
                MAX(name) AS name,
                MAX(item_number) AS item_number,
                MAX(category) AS category,
                MAX(quantity_purchased) AS quantity_purchased,
                MAX(serialnumber) AS serialnumber,
                MAX(total) AS total,
                MAX(vat_amount) AS vat_amount,
                MAX(free_quantity) AS free_quantity,
                MAX(discount) AS discount,
                MAX(discount_type) AS discount_type,
                MAX(item_location) AS item_location,
                MAX(item_receiving_quantity) AS receiving_quantity,
                MAX(pack_unit) AS pack_unit');
            $builder->join('items', 'receivings_items_temp.item_id = items.item_id');

            if (count($inputs['definition_ids']) > 0) {
                $format = $this->db->escape(dateformat_mysql());
                $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_value) ORDER BY definition_id SEPARATOR \'|\') AS attribute_values');
                $builder->select("GROUP_CONCAT(DISTINCT CONCAT_WS('_', definition_id, DATE_FORMAT(attribute_date, {$format})) SEPARATOR '|') AS attribute_dtvalues");
                $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_decimal) SEPARATOR \'|\') AS attribute_dvalues');
                $builder->join('attribute_links', 'attribute_links.item_id = items.item_id AND attribute_links.receiving_id = receivings_items_temp.receiving_id AND definition_id IN (' . implode(',', $inputs['definition_ids']) . ')', 'left');
                $builder->join('attribute_values', 'attribute_values.attribute_id = attribute_links.attribute_id', 'left');
            }

            $builder->where('receivings_items_temp.receiving_id', $value['receiving_id']);
            // Keep the old per-item rollup for legacy and piece lines, but retain every saved pack line and every line priced with VAT.
            $builder->groupBy(['receivings_items_temp.receiving_id', 'receivings_items_temp.item_id']);
            $builder->groupBy('CASE WHEN pack_unit IS NOT NULL OR price_includes_vat = 1 THEN line ELSE 0 END', false);
            $details = $builder->get()->getResultArray();

            foreach ($details as &$detail) {
                if (! empty($detail['pack_unit'])) {
                    $detail['name'] .= ' (' . lang('Receivings.unit_' . $detail['pack_unit']) . ')';
                }
            }
            unset($detail);
            $data['details'][$key] = $details;
        }

        return $data;
    }

    /**
     * Returns dollar and saved pound totals for lines included in the report.
     * The pound footer stays blank when a receiving is partial or its saved total is missing.
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('receivings_items_temp');
        $builder->select('SUM(total) AS total, SUM(vat_amount) AS vat');

        if ($inputs['location_id'] != 'all') {
            $builder->where('item_location', $inputs['location_id']);
        }

        switch ($inputs['receiving_type']) {
            case 'receiving':
                $builder->where('quantity_purchased >', 0);
                break;

            case 'returns':
                $builder->where('quantity_purchased <', 0);
                break;

            case 'requisitions':
                $builder->where('quantity_purchased', 0);
                break;
        }

        $summary = $builder->get()->getRowArray();

        $lbp_builder = $this->db->table('receivings_items_temp');
        $lbp_builder->select('receiving_id, MAX(lbp_total) AS lbp_total, SUM(quantity_purchased) AS items_purchased, COUNT(*) AS report_line_count');

        if ($inputs['location_id'] != 'all') {
            $lbp_builder->where('item_location', $inputs['location_id']);
        }

        switch ($inputs['receiving_type']) {
            case 'receiving':
                $lbp_builder->where('quantity_purchased >', 0);
                break;

            case 'returns':
                $lbp_builder->where('quantity_purchased <', 0);
                break;

            case 'requisitions':
                $lbp_builder->where('quantity_purchased', 0);
                break;
        }

        $receiving_lbp_rows = $this->clearIncompleteLbpTotals($lbp_builder->groupBy('receiving_id')->get()->getResultArray());
        $lbp_total          = 0;
        $missing_count      = 0;

        foreach ($receiving_lbp_rows as $receiving_lbp_row) {
            if ($receiving_lbp_row['lbp_total'] === null) {
                $missing_count++;
            } else {
                $lbp_total += (int) $receiving_lbp_row['lbp_total'];
            }
        }

        $summary['lbp_total'] = complete_lbp_total([
            'lbp_total'     => $lbp_total,
            'missing_count' => $missing_count,
        ]);

        return $summary;
    }

    /**
     * Hides saved pound totals when report filters leave out any receiving line.
     */
    private function clearIncompleteLbpTotals(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $receiving_ids = array_column($rows, 'receiving_id');
        $line_counts   = $this->db->table('receivings_items_temp')
            ->select('receiving_id, COUNT(*) AS total_line_count')
            ->whereIn('receiving_id', $receiving_ids)
            ->groupBy('receiving_id')
            ->get()
            ->getResultArray();
        $totals_by_receiving = [];

        foreach ($line_counts as $line_count) {
            $totals_by_receiving[$line_count['receiving_id']] = (int) $line_count['total_line_count'];
        }

        foreach ($rows as $key => $row) {
            if ((int) $row['report_line_count'] < ($totals_by_receiving[$row['receiving_id']] ?? 0)) {
                $rows[$key]['lbp_total'] = null;
            }

            unset($rows[$key]['report_line_count']);
        }

        return $rows;
    }
}
