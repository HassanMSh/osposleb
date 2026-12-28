<?php

namespace App\Models\Reports;

use App\Models\Sale;
use CodeIgniter\Database\BaseBuilder;

/**
 * @property Sale sale
 */
class Detailed_sales extends Report
{
    public function create(array $inputs): void
    {
        // Create our temp tables to work with the data in our report
        $sale = model(Sale::class);
        $sale->create_temp_table($inputs);
    }

    public function getDataColumns(): array
    {
        return [    // TODO: Duplicated code
            'summary' => [
                ['id' => lang('Reports.sale_id')],
                ['type_code'     => lang('Reports.code_type')],
                ['sale_time'     => lang('Reports.date'), 'sortable' => false],
                ['quantity'      => lang('Reports.quantity')],
                ['employee_name' => lang('Reports.sold_by')],
                ['customer_name' => lang('Reports.sold_to')],
                ['subtotal'      => lang('Reports.subtotal'), 'sorter' => 'number_sorter'],
                ['tax'           => lang('Reports.tax'), 'sorter' => 'number_sorter'],
                ['total'         => lang('Reports.total'), 'sorter' => 'number_sorter'],
                ['lbp_total'     => lang('Reports.lbp_total'), 'sorter' => 'number_sorter'],
                ['cost'          => lang('Reports.cost'), 'sorter' => 'number_sorter'],
                ['profit'        => lang('Reports.profit'), 'sorter' => 'number_sorter'],
                ['payment_type'  => lang('Reports.payment_type'), 'sortable' => false],
                ['comment'       => lang('Reports.comments')],
            ],
            'details' => [
                lang('Reports.name'),
                lang('Reports.category'),
                lang('Reports.item_number'),
                lang('Reports.description'),
                lang('Reports.quantity'),
                lang('Reports.subtotal'),
                lang('Reports.tax'),
                lang('Reports.total'),
                lang('Reports.cost'),
                lang('Reports.profit'),
                lang('Reports.discount'),
            ],
            'details_rewards' => [
                lang('Reports.used'),
                lang('Reports.earned'),
            ],
        ];
    }

    /**
     * Returns one sale's report row, including its saved Lebanese pound total as `lbp_total` (null for older sales).
     */
    public function getDataBySaleId(int $sale_id): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id,
            MAX(sale_time) as sale_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(employee_name) AS employee_name,
            MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal,
            SUM(tax) AS tax,
            SUM(total) AS total,
            MAX(lbp_total) AS lbp_total,
            SUM(cost) AS cost,
            SUM(profit) AS profit,
            MAX(payment_type) AS payment_type,
            MAX(sale_status) AS sale_status,
            comment');
        $builder->where('sale_id', $sale_id);

        $row = $builder->get()->getRowArray();
        if ($row !== null && isset($row['payment_type'])) {
            $row['payment_type'] = localize_payment_type_summary((string) $row['payment_type']);
        }

        return $row;
    }

    /**
     * Returns one report row per sale, with item details, box names in pack quantities, and reward points.
     * Each sale row includes its saved Lebanese pound total as `lbp_total`, which is null for older sales.
     */
    public function getData(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id,
            MAX(CASE
            WHEN sale_type = ' . SALE_TYPE_POS . ' && sale_status = ' . COMPLETED . ' THEN \'' . lang('Reports.code_pos') . '\'
            WHEN sale_type = ' . SALE_TYPE_INVOICE . ' && sale_status = ' . COMPLETED . ' THEN \'' . lang('Reports.code_invoice') . '\'
            WHEN sale_type = ' . SALE_TYPE_WORK_ORDER . ' && sale_status = ' . SUSPENDED . ' THEN \'' . lang('Reports.code_work_order') . '\'
            WHEN sale_type = ' . SALE_TYPE_QUOTE . ' && sale_status = ' . SUSPENDED . ' THEN \'' . lang('Reports.code_quote') . '\'
            WHEN sale_type = ' . SALE_TYPE_RETURN . ' && sale_status = ' . COMPLETED . ' THEN \'' . lang('Reports.code_return') . '\'
            WHEN sale_status = ' . CANCELED . ' THEN \'' . lang('Reports.code_canceled') . '\'
            ELSE \'\'
            END) AS type_code,
            MAX(sale_status) as sale_status,
            MAX(sale_time) AS sale_time,
            SUM(quantity_purchased) AS items_purchased,
            MAX(employee_name) AS employee_name,
            MAX(customer_name) AS customer_name,
            SUM(subtotal) AS subtotal,
            SUM(tax) AS tax,
            SUM(total) AS total,
            MAX(lbp_total) AS lbp_total,
            SUM(cost) AS cost,
            SUM(profit) AS profit,
            MAX(payment_type) AS payment_type,
            MAX(comment) AS comment');

        $this->apply_filters($inputs, $builder);

        $builder->groupBy('sale_id');
        $builder->orderBy('MAX(sale_time)');

        $data            = [];
        $data['summary'] = $builder->get()->getResultArray();

        foreach ($data['summary'] as &$summary_row) {
            if (isset($summary_row['payment_type'])) {
                $summary_row['payment_type'] = localize_payment_type_summary((string) $summary_row['payment_type']);
            }
        }
        unset($summary_row);
        $data['details'] = [];
        $data['rewards'] = [];

        foreach ($data['summary'] as $key => $value) {
            $builder = $this->db->table('sales_items_temp');
            $builder->select('
                MAX(name) AS name,
                MAX(category) AS category,
                MAX(quantity_purchased) AS quantity_purchased,
                MAX(offer_id) AS offer_id,
                MAX(offer_quantity) AS offer_quantity,
                MAX(box_kind) AS box_kind,
                MAX(item_location) AS item_location,
                MAX(item_number) AS item_number,
                MAX(description) AS description,
                MAX(subtotal) AS subtotal,
                MAX(tax) AS tax,
                MAX(total) AS total,
                MAX(cost) AS cost,
                MAX(profit) AS profit,
                MAX(discount) AS discount,
                MAX(discount_type) AS discount_type,
                MAX(sale_status) AS sale_status');

            if (count($inputs['definition_ids']) > 0) {
                $format = $this->db->escape(dateformat_mysql());
                $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_value) ORDER BY definition_id SEPARATOR \'|\') AS attribute_values');
                $builder->select("GROUP_CONCAT(DISTINCT CONCAT_WS('_', definition_id, DATE_FORMAT(attribute_date, {$format})) SEPARATOR '|') AS attribute_dtvalues");
                $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_decimal) SEPARATOR \'|\') AS attribute_dvalues');
                $builder->join('attribute_links', 'attribute_links.item_id = sales_items_temp.item_id AND attribute_links.sale_id = sales_items_temp.sale_id AND definition_id IN (' . implode(',', $inputs['definition_ids']) . ')', 'left');
                $builder->join('attribute_values', 'attribute_values.attribute_id = attribute_links.attribute_id', 'left');
            }

            // A box line stays apart from the piece lines of the same item.
            $builder->groupBy('sales_items_temp.sale_id, sales_items_temp.item_id, sales_items_temp.sale_id');
            $builder->groupBy('CASE WHEN box_kind IS NULL THEN 0 ELSE line END', false);
            $builder->where('sales_items_temp.sale_id', $value['sale_id']);
            $data['details'][$key] = $builder->get()->getResultArray();
            helper('sale');

            foreach ($data['details'][$key] as &$detail) {
                $detail['display_quantity'] = to_quantity_decimals($detail['quantity_purchased']);
                if (in_array($detail['box_kind'], ['olba', 'box'], true) && (float) $detail['offer_quantity'] > 0) {
                    $detail['display_quantity'] = sale_line_display_quantity([
                        'offer_id'       => $detail['offer_id'],
                        'offer_quantity' => $detail['offer_quantity'],
                        'box_kind'       => $detail['box_kind'],
                        'quantity'       => $detail['quantity_purchased'],
                    ]);
                }
            }
            unset($detail);

            $builder->select('used, earned');
            $builder = $this->db->table('sales_reward_points');
            $builder->where('sale_id', $value['sale_id']);
            $data['rewards'][$key] = $builder->get()->getResultArray();
        }

        return $data;
    }

    /**
     * Returns the report totals, with the saved Lebanese pound total of all matching sales as `lbp_total`.
     *
     * `lbp_total` is 0 when no sale matches, and null when any matching sale has no saved pound total.
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total, SUM(cost) AS cost, SUM(profit) AS profit');
        $this->apply_filters($inputs, $builder);

        $summary              = $builder->get()->getRowArray();
        $summary['lbp_total'] = complete_lbp_total($this->get_lbp_total_row($inputs));

        return $summary;
    }

    /**
     * Sums the saved pound totals of the sales matching the report filters, counting each sale once.
     *
     * The working table holds one row per sale item, so the pound total is taken once per sale before summing.
     *
     * @param array $inputs Report filters: sale_type and location_id.
     *
     * @return array<string, int|string|null>|null Row with lbp_total, sale_count and missing_count.
     */
    public function get_lbp_total_row(array $inputs): ?array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('sale_id, MAX(lbp_total) AS lbp_total');
        $this->apply_filters($inputs, $builder);
        $builder->groupBy('sale_id');

        $matching_sales = $builder->getCompiledSelect();

        return $this->db->query(
            'SELECT SUM(matching_sales.lbp_total) AS lbp_total, COUNT(*) AS sale_count, SUM(matching_sales.lbp_total IS NULL) AS missing_count'
            . ' FROM (' . $matching_sales . ') AS matching_sales',
        )->getRowArray();
    }

    /**
     * Applies the location and sale type filters shared by the report rows and totals.
     *
     * @param array       $inputs  Report filters: sale_type and location_id.
     * @param BaseBuilder $builder Query on the sales_items_temp working table.
     */
    public function apply_filters(array $inputs, BaseBuilder $builder): void
    {
        if ($inputs['location_id'] != 'all') {
            $builder->where('item_location', $inputs['location_id']);
        }

        switch ($inputs['sale_type']) {
            case 'complete':
                $builder->where('sale_status', COMPLETED);
                $builder->groupStart();
                $builder->where('sale_type', SALE_TYPE_POS);
                $builder->orWhere('sale_type', SALE_TYPE_INVOICE);
                $builder->orWhere('sale_type', SALE_TYPE_RETURN);
                $builder->groupEnd();
                break;

            case 'sales':
                $builder->where('sale_status', COMPLETED);
                $builder->groupStart();
                $builder->where('sale_type', SALE_TYPE_POS);
                $builder->orWhere('sale_type', SALE_TYPE_INVOICE);
                $builder->groupEnd();
                break;

            case 'quotes':
                $builder->where('sale_status', SUSPENDED);
                $builder->where('sale_type', SALE_TYPE_QUOTE);
                break;

            case 'work_orders':
                $builder->where('sale_status', SUSPENDED);
                $builder->where('sale_type', SALE_TYPE_WORK_ORDER);
                break;

            case 'canceled':
                $builder->where('sale_status', CANCELED);
                break;

            case 'returns':
                $builder->where('sale_status', COMPLETED);
                $builder->where('sale_type', SALE_TYPE_RETURN);
                break;
        }
    }
}
