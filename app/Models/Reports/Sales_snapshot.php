<?php

namespace App\Models\Reports;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Model;
use Config\OSPOS;

/**
 * Creates a request-local sales snapshot for requests that only show figures and save nothing in `sales`.
 * A write to the shadowed table would target the temporary copy and would be lost when the request ends.
 */
class Sales_snapshot extends Model
{
    /**
     * Copies sales that match the report's configured date filter into a connection-local shadow table.
     */
    public function take(string $start_date, string $end_date): void
    {
        $this->drop();

        $config = config(OSPOS::class)->settings;
        $where  = empty($config['date_or_time_format'])
            ? 'DATE(sale_time) BETWEEN ' . $this->db->escape($start_date) . ' AND ' . $this->db->escape($end_date)
            : 'sale_time BETWEEN ' . $this->db->escape(rawurldecode($start_date)) . ' AND ' . $this->db->escape(rawurldecode($end_date));

        $sales_table = $this->db->prefixTable('sales');
        $this->db->query('CREATE TEMPORARY TABLE ' . $sales_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $sales_table . ' WHERE ' . $where);
    }

    /**
     * Copies only the given sales into the connection-local shadow table.
     *
     * @param non-empty-list<int> $sale_ids
     */
    public function takeSales(array $sale_ids): void
    {
        $this->drop();

        $sales_table = $this->db->prefixTable('sales');
        $this->db->query('CREATE TEMPORARY TABLE ' . $sales_table . ' (PRIMARY KEY (sale_id)) SELECT * FROM ' . $sales_table . ' WHERE sale_id IN (' . implode(',', array_map('intval', $sale_ids)) . ')');
    }

    /**
     * Drops only this connection's temporary sales table.
     */
    public function drop(): void
    {
        $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable('sales'));
    }
}
