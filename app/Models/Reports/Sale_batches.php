<?php

namespace App\Models\Reports;

use App\Libraries\Sale_line;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Model;

/**
 * Creates report working tables in bounded groups of matching sales.
 */
class Sale_batches extends Model
{
    private const SALES_PER_BATCH = 250;

    /**
     * Fills a connection-local working table from sales selected by the same WHERE clause.
     *
     * The first SELECT defines the table columns even when the date range has no sales. Existing non-empty
     * tables are left alone so a report's detail and total queries share the same rows.
     * A group that cannot be saved stops the report, so it never shows a total with sales missing.
     *
     * @param string   $tableName Logical temporary table name without the database prefix.
     * @param string   $keys      Table key definitions, such as PRIMARY KEY(sale_id, item_id, line).
     * @param string   $where     Predicate whose sales alias is `sales`.
     * @param callable $select    Builds a SELECT for the supplied predicate.
     */
    public function fill(string $tableName, string $keys, string $where, callable $select): void
    {
        $table = $this->db->prefixTable($tableName);

        $emptyWhere = '(' . $where . ') AND sales.sale_id BETWEEN 0 AND 0';
        if (! $this->db->query(
            'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $table . ' (' . $keys . ') ENGINE=Aria TRANSACTIONAL=0 AS (' . $select($emptyWhere) . ')',
        )) {
            throw new DatabaseException('A report table could not be created: ' . $tableName);
        }

        $existing = $this->db->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
        if (! $existing) {
            throw new DatabaseException('A report table could not be checked: ' . $tableName);
        }
        if ($existing->getRowArray() !== null) {
            return;
        }

        $salesTable = $this->db->prefixTable('sales');
        $boundsQuery = $this->db->query(
            'SELECT MIN(batch_rows.sale_id) AS first_sale_id, MAX(batch_rows.sale_id) AS last_sale_id
            FROM (
                SELECT sales.sale_id,
                    FLOOR((ROW_NUMBER() OVER (ORDER BY sales.sale_id) - 1) / ' . self::SALES_PER_BATCH . ') AS batch_number
                FROM ' . $salesTable . ' AS sales
                WHERE (' . $where . ')
            ) AS batch_rows
            GROUP BY batch_rows.batch_number
            ORDER BY batch_rows.batch_number',
        );
        if (! $boundsQuery) {
            throw new DatabaseException('Sales report batches could not be listed.');
        }
        $bounds      = $boundsQuery->getResultArray();

        foreach ($bounds as $batch) {
            $batchWhere = '(' . $where . ') AND sales.sale_id BETWEEN ' . (int) $batch['first_sale_id'] . ' AND ' . (int) $batch['last_sale_id'];

            if (! $this->db->query('INSERT INTO ' . $table . ' ' . $select($batchWhere))) {
                throw new DatabaseException('A report table could not be filled: ' . $tableName);
            }
        }
    }

    /**
     * Creates the cent-allocated saved tax totals used by the standard sale reports.
     */
    public function fillSavedTaxes(string $where, int $decimals): void
    {
        $this->fill(
            'sales_items_taxes_temp',
            'PRIMARY KEY(sale_id, item_id, line)',
            $where,
            function (string $batchWhere) use ($decimals): string {
                $allocation = Sale_line::sql_saved_tax_allocation(
                    $this->db->prefixTable('sales'),
                    $this->db->prefixTable('sales_items'),
                    $this->db->prefixTable('sales_items_taxes'),
                    $this->db->prefixTable('sales_taxes'),
                    $batchWhere,
                    $decimals,
                );

                return self::sqlSavedTaxRows($allocation);
            },
        );
    }

    /**
     * Creates the paid-cent amount for each matching sale item line.
     */
    public function fillPaidLines(string $where, int $decimals): void
    {
        $this->fill(
            'sales_paid_lines_temp',
            'PRIMARY KEY(sale_id, item_id, line)',
            $where,
            fn (string $batchWhere): string => Sale_line::sql_paid_lines(
                $this->db->prefixTable('sales'),
                $this->db->prefixTable('sales_items'),
                $batchWhere,
                $decimals,
            ),
        );
    }

    /**
     * Drops one connection-local temporary report table when present.
     */
    public function drop(string $tableName): void
    {
        $table = $this->db->prefixTable($tableName);
        if (! $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $table)) {
            throw new DatabaseException('A report table could not be cleared: ' . $tableName);
        }
    }

    /**
     * Builds the common per-line columns for saved receipt taxes.
     */
    public static function sqlSavedTaxRows(string $allocation): string
    {
        return 'SELECT allocated.sale_id AS sale_id,
                allocated.item_id AS item_id,
                allocated.line AS line,
                SUM(allocated.tax_amount) AS tax,
                SUM(allocated.percent) AS percent,
                SUM(CASE WHEN allocated.tax_type = 0 THEN allocated.tax_amount ELSE 0 END) AS internal_tax,
                SUM(CASE WHEN allocated.tax_type = 1 THEN allocated.tax_amount ELSE 0 END) AS sales_tax
            FROM (' . $allocation . ') AS allocated
            GROUP BY allocated.sale_id, allocated.item_id, allocated.line';
    }
}
