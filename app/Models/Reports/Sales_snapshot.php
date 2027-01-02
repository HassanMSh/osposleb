<?php

namespace App\Models\Reports;

use CodeIgniter\Model;
use Config\OSPOS;

/**
 * Creates a request-local sales snapshot for requests that only show figures and save nothing in `sales`.
 * A write to the shadowed table would target the temporary copy and would be lost when the request ends.
 */
class Sales_snapshot extends Model
{
    /**
     * Copies sales matching the date, optional employee, and optional report condition into the connection-local shadow table.
     */
    public function take(string $start_date, string $end_date, ?int $employee_id = null, ?string $extra_condition = null): void
    {
        $config = config(OSPOS::class)->settings;
        $where  = empty($config['date_or_time_format'])
            ? 'DATE(sale_time) BETWEEN ' . $this->db->escape($start_date) . ' AND ' . $this->db->escape($end_date)
            : 'sale_time BETWEEN ' . $this->db->escape(rawurldecode($start_date)) . ' AND ' . $this->db->escape(rawurldecode($end_date));

        if ($employee_id !== null) {
            $where .= ' AND employee_id = ' . (int) $employee_id;
        }

        if ($extra_condition !== null && $extra_condition !== '') {
            $where .= ' AND (' . $extra_condition . ')';
        }

        $this->create($where);
    }

    /**
     * Copies only the requested sale ids into the connection-local sales shadow table.
     *
     * @param array<int, int|string> $sale_ids Sale ids to copy.
     */
    public function takeSales(array $sale_ids): void
    {
        $sale_ids      = array_values(array_unique(array_map('intval', $sale_ids)));
        $where         = $sale_ids === [] ? '1 = 0' : 'sale_id IN (' . implode(',', $sale_ids) . ')';
        $sales_table   = $this->db->prefixTable('sales');
        $working_table = $this->db->prefixTable('sales_daily_snapshot');
        $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $working_table);
        $this->db->query('CREATE TEMPORARY TABLE ' . $working_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $sales_table . ' WHERE ' . $where);
        $this->drop();
        $this->db->query('CREATE TEMPORARY TABLE ' . $sales_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $working_table);
        $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $working_table);
    }

    /**
     * Replaces the sales shadow table with rows selected by the caller's safe SQL condition.
     */
    private function create(string $where): void
    {
        $this->drop();
        $sales_table = $this->db->prefixTable('sales');
        $this->db->query('CREATE TEMPORARY TABLE ' . $sales_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $sales_table . ' WHERE ' . $where);
    }

    /**
     * Drops only this connection's temporary sales table.
     */
    public function drop(): void
    {
        $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable('sales'));
    }
}
