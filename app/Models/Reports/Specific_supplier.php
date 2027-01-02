<?php

namespace App\Models\Reports;

use CodeIgniter\Database\BaseBuilder;

/**
 * Provides the paged merchant report with one row for each sale and item pair.
 */
class Specific_supplier extends Paged_sales_report
{
    /**
     * Returns the flat merchant report columns.
     *
     * @return list<array<string, mixed>>
     */
    public function getDataColumns(): array
    {
        return [
            ['id' => lang('Reports.sale_id')], ['type_code' => lang('Reports.code_type')],
            ['sale_time' => lang('Reports.date'), 'sortable' => false], ['name' => lang('Reports.name')],
            ['category' => lang('Reports.category')], ['item_number' => lang('Reports.item_number')],
            ['quantity' => lang('Reports.quantity')], ['subtotal' => lang('Reports.subtotal'), 'sorter' => 'number_sorter'],
            ['tax' => lang('Reports.tax'), 'sorter' => 'number_sorter'], ['total' => lang('Reports.total'), 'sorter' => 'number_sorter'],
            ['cost' => lang('Reports.cost'), 'sorter' => 'number_sorter'], ['profit' => lang('Reports.profit'), 'sorter' => 'number_sorter'],
            ['discount' => lang('Reports.discount')],
        ];
    }

    /**
     * Returns the item and discount fields used by one merchant row.
     */
    protected function summarySelectFields(): string
    {
        return 'item_id,
            MAX(name) AS name, MAX(category) AS category, MAX(item_number) AS item_number,
            SUM(subtotal) AS subtotal, SUM(tax) AS tax, SUM(total) AS total,
            SUM(cost) AS cost, SUM(profit) AS profit,
            MAX(discount_type) AS discount_type, MAX(discount) AS discount';
    }

    /**
     * Groups merchant report rows by item and sale.
     *
     * @return list<string>
     */
    protected function summaryGroupBy(): array
    {
        return ['item_id', 'sale_id'];
    }

    /**
     * Applies the supplier line filter and selected sale type to rows and totals.
     */
    protected function applyWorkingFilters(array $inputs, BaseBuilder $builder): void
    {
        $this->whereSupplierId($builder, $inputs['supplier_id']);
        $this->applyTypeFilter($inputs, $builder);
    }

    /**
     * Marks merchant rows as composite sale and item keys.
     */
    protected function usesCompositeKeys(): bool
    {
        return true;
    }

    /**
     * Returns the opaque sale and item key for a merchant row.
     */
    public function rowKey(array $row): int|string
    {
        return (int) $row['sale_id'] . '_' . (int) $row['item_id'];
    }

    /**
     * Returns supplier-filtered merchant rows as the legacy flat getData result.
     *
     * @return list<array<string, mixed>>
     */
    public function getData(array $inputs): array
    {
        $rows = $this->getSummaryRows($inputs);
        foreach ($rows as &$row) {
            unset($row['item_id']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Adds the merchant filter to the light line query, including items without a supplier.
     */
    protected function lightLineCondition(array $inputs, string $lineAlias, string $itemAlias): string
    {
        return $this->supplierCondition($inputs['supplier_id'], $itemAlias . '.supplier_id');
    }

    /**
     * Applies the merchant filter to joined sale-item rows in the key query.
     */
    protected function merchantLightLineCondition(array $inputs): string
    {
        return $this->supplierCondition($inputs['supplier_id'], 'report_catalog_items.supplier_id');
    }

    /**
     * Narrows the sales snapshot to sales having one item for this merchant.
     */
    public function getSnapshotCondition(array $inputs): ?string
    {
        $salesTable = $this->db->prefixTable('sales');
        $itemsTable = $this->db->prefixTable('sales_items');
        $catalog    = $this->db->prefixTable('items');

        return 'EXISTS (SELECT 1 FROM ' . $itemsTable . ' AS snapshot_items'
            . ' INNER JOIN ' . $catalog . ' AS snapshot_catalog ON snapshot_catalog.item_id = snapshot_items.item_id'
            . ' WHERE snapshot_items.sale_id = ' . $salesTable . '.sale_id'
            . $this->supplierCondition($inputs['supplier_id'], 'snapshot_catalog.supplier_id') . ')';
    }

    /**
     * Applies the selected merchant id, including the explicit no-merchant choice.
     */
    private function whereSupplierId(BaseBuilder $builder, int|string $supplier_id): void
    {
        if ($supplier_id === 'none') {
            $builder->where('supplier_id', null);

            return;
        }
        $builder->where('supplier_id', $supplier_id);
    }

    /**
     * Builds the supplier SQL condition for a real or missing supplier id.
     */
    private function supplierCondition(int|string $supplier_id, string $column): string
    {
        return $supplier_id === 'none'
            ? ' AND ' . $column . ' IS NULL'
            : ' AND ' . $column . ' = ' . $this->db->escape($supplier_id);
    }
}
