<?php

namespace App\Models\Reports;

use App\Models\Sale;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Generator;

/**
 * Shares sales snapshots, summary streaming, and light key queries across detailed sales reports.
 */
abstract class Paged_sales_report extends Paged_report
{
    /**
     * Returns the sale id used as the row key by standard sale reports.
     */
    public function rowKey(array $row): int|string
    {
        return (int) $row['sale_id'];
    }

    /**
     * Returns the newest sale id, or 0 when there is none.
     */
    public function getNewestId(): int
    {
        return (int) ($this->db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id ?? 0);
    }

    /**
     * Builds this report's connection-local sales working tables.
     */
    public function create(array $inputs): void
    {
        model(Sale::class)->create_temp_table($inputs);
    }

    /**
     * Streams this report's grouped sale rows in stable time and id order.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function eachSummaryRow(array $inputs): Generator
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
            MAX(sale_status) AS sale_status,
            MAX(sale_time) AS sale_time,
            SUM(quantity_purchased) AS items_purchased,
            ' . $this->summarySelectFields());
        $this->applyWorkingFilters($inputs, $builder);
        $builder->groupBy($this->summaryGroupBy());
        $builder->orderBy('MAX(sale_time)', 'ASC', false);
        $builder->orderBy('sale_id', 'ASC');
        if ($this->usesCompositeKeys()) {
            $builder->orderBy('item_id', 'ASC');
        }

        $result_mode          = $this->db->resultMode;
        $this->db->resultMode = MYSQLI_USE_RESULT;

        try {
            $query = $builder->get();
        } finally {
            $this->db->resultMode = $result_mode;
        }
        if (! $query) {
            throw new DatabaseException('Detailed sales summaries could not be read.');
        }

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            if (isset($row['payment_type'])) {
                $row['payment_type'] = localize_payment_type_summary((string) $row['payment_type']);
            }

            yield $row;
        }
    }

    /**
     * Returns the fields specific to this report's summary query.
     */
    abstract protected function summarySelectFields(): string;

    /**
     * Returns the grouping columns used for one report row.
     *
     * @return list<string>|string
     */
    protected function summaryGroupBy(): array|string
    {
        return 'sale_id';
    }

    /**
     * Applies this report's sale and line filters to its working table.
     */
    abstract protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void;

    /**
     * Applies the shared sale status and type selection to a query builder.
     */
    public function applyTypeFilter(array $inputs, BaseBuilder $builder): void
    {
        switch ($inputs['sale_type'] ?? 'all') {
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

    /**
     * Returns the SQL condition a sale line (`report_lines`) and its item (`report_items`) must meet, or an empty text.
     */
    protected function lineCondition(array $inputs): string
    {
        return '';
    }

    /**
     * Applies filters on the sale itself to the light list query.
     */
    protected function applyLightSaleFilters(array $inputs, BaseBuilder $builder): void
    {
    }

    /**
     * Returns the SQL condition of the sales this report needs, so a period copies no other sales. Null means all sales.
     * A chosen sale always keeps all of its lines, because rounding is spread over the whole sale.
     */
    public function getSnapshotCondition(array $inputs): ?string
    {
        return $this->lineCondition($inputs) === '' ? null : $this->lineExistsCondition($inputs, $this->db->prefixTable('sales'));
    }

    /**
     * Returns the SQL condition that a sale has at least one line of this report.
     */
    private function lineExistsCondition(array $inputs, string $sales): string
    {
        $condition = $this->lineCondition($inputs);

        // LIMIT makes the database look at the sales of the period one by one, instead of at every line ever sold.
        return '1 = (SELECT 1 FROM ' . $this->db->prefixTable('sales_items') . ' AS report_lines
            INNER JOIN ' . $this->db->prefixTable('items') . ' AS report_items ON report_items.item_id = report_lines.item_id
            WHERE report_lines.sale_id = ' . $sales . '.sale_id' . ($condition === '' ? '' : ' AND ' . $condition) . ' LIMIT 1)';
    }

    /**
     * Selects all matching sale or sale-item keys without creating the heavy report tables.
     *
     * @return list<int|string>
     */
    public function getKeys(array $inputs): array
    {
        $composite = $this->usesCompositeKeys();
        $builder   = $this->db->table('sales AS sales');
        $builder->where(model(Sale::class)->getSalesPeriodCondition($inputs), null, false);
        $this->applyTypeFilter($inputs, $builder);
        $this->applyLightSaleFilters($inputs, $builder);

        if ($composite) {
            $builder->select('sales.sale_id, report_lines.item_id');
            $builder->join('sales_items AS report_lines', 'report_lines.sale_id = sales.sale_id', 'inner');
            $builder->join('items AS report_items', 'report_items.item_id = report_lines.item_id', 'inner');
            $builder->where($this->lineCondition($inputs), null, false);
            $builder->groupBy(['sales.sale_id', 'report_lines.item_id']);
        } else {
            $builder->select('sales.sale_id');
            $builder->where($this->lineExistsCondition($inputs, 'sales'), null, false);
        }

        $builder->orderBy('sales.sale_time', 'ASC');
        $builder->orderBy('sales.sale_id', 'ASC');
        if ($composite) {
            $builder->orderBy('report_lines.item_id', 'ASC');
        }
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sales ids could not be read.');
        }

        $keys = [];

        while (($row = $query->getUnbufferedRow('array')) !== null) {
            $keys[] = $this->rowKey($row);
        }

        return $keys;
    }

    /**
     * Returns how many rows the totals cover and the sum of the numbers in their keys, to check that a list has the same rows.
     *
     * @return array{count: int, id_sum: int}
     */
    public function getRowCheck(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select(implode(' + ', (array) $this->summaryGroupBy()) . ' AS key_sum', false);
        $this->applyWorkingFilters($inputs, $builder);
        $builder->groupBy($this->summaryGroupBy());
        $query = $this->db->query('SELECT COUNT(*) AS row_count, SUM(key_sum) AS id_sum FROM (' . $builder->getCompiledSelect() . ') AS report_rows');
        if (! $query) {
            throw new DatabaseException('Detailed sales rows could not be counted.');
        }
        $row = $query->getRowArray();

        return ['count' => (int) $row['row_count'], 'id_sum' => (int) $row['id_sum']];
    }

    /**
     * Returns summary totals for the filtered working-table rows.
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total, SUM(cost) AS cost, SUM(profit) AS profit');
        $this->applyWorkingFilters($inputs, $builder);
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sales totals could not be read.');
        }

        return $query->getRowArray();
    }

    /**
     * Returns the rows of the whole period with the opened lines and reward points of every sale.
     */
    public function getData(array $inputs): array
    {
        $data = ['summary' => $this->getSummaryRows($inputs), 'details' => [], 'rewards' => []];

        foreach ($data['summary'] as $key => $row) {
            $data['details'][$key] = $this->getSaleLines((int) $row['sale_id'], $inputs['definition_ids'] ?? []);
            $data['rewards'][$key] = $this->getSaleRewards((int) $row['sale_id']);
        }

        return $data;
    }

    /**
     * Returns every saved line of one sale, also when two lines hold the same item.
     *
     * @param list<int> $definition_ids Attribute definitions shown in the report; only Detailed Sales shows them.
     *
     * @return list<array<string, mixed>>
     */
    public function getSaleLines(int $sale_id, array $definition_ids): array
    {
        $builder = $this->db->table('sales_items_temp');
        $builder->select('name, category, item_number, description, quantity_purchased, offer_id, offer_quantity, box_kind, subtotal, tax, total, cost, profit, discount, discount_type');
        $builder->where('sale_id', $sale_id);
        $builder->orderBy('line', 'ASC');
        $query = $builder->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale lines could not be read.');
        }
        helper('sale');

        return add_report_display_quantities($query->getResultArray());
    }

    /**
     * Returns reward point rows attached to one sale.
     *
     * @return list<array{used: int|string, earned: int|string}>
     */
    public function getSaleRewards(int $sale_id): array
    {
        $query = $this->db->table('sales_reward_points')->select('used, earned')->where('sale_id', $sale_id)->get();
        if (! $query) {
            throw new DatabaseException('Detailed sale rewards could not be read.');
        }

        return $query->getResultArray();
    }

    /**
     * Adds a payment filter matching the current, legacy, and fixed English payment labels.
     */
    protected function wherePaymentType(BaseBuilder $builder, string $line): void
    {
        if (! in_array($line, get_payment_type_lines(), true)) {
            return;
        }
        $builder->groupStart();

        foreach (get_translated_payment_labels($line) as $label) {
            $builder->orLike('payment_type', $label);
        }
        $builder->groupEnd();
    }

    /**
     * Returns a correlated translated-label payment condition for a light sale id query.
     */
    protected function paymentExistsCondition(string $line): string
    {
        if (! in_array($line, get_payment_type_lines(), true)) {
            return '';
        }
        $matches = [];

        foreach (get_translated_payment_labels($line) as $label) {
            $escaped   = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $label);
            $matches[] = 'report_payment.payment_type LIKE ' . $this->db->escape('%' . $escaped . '%') . " ESCAPE '!'";
        }

        return 'EXISTS (SELECT 1 FROM ' . $this->db->prefixTable('sales_payments') . ' AS report_payment'
            . ' WHERE report_payment.sale_id = sales.sale_id AND (' . implode(' OR ', $matches) . '))';
    }
}
