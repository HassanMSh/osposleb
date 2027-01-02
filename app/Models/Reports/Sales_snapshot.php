<?php

namespace App\Models\Reports;

use CodeIgniter\Model;
use Config\OSPOS;
use LogicException;

/**
 * Creates a request-local sales snapshot for requests that only show figures and save nothing in `sales`.
 * A write to the shadowed table would target the temporary copy and would be lost when the request ends.
 */
class Sales_snapshot extends Model
{
    /**
     * @var array{start_date: string, end_date: string, employee_id: int|null}|null Active report snapshot hold.
     */
    private ?array $heldPeriod = null;

    /**
     * Copies sales that match the report's configured date filter into a connection-local shadow table.
     *
     * @param string|null $extra_condition SQL that leaves out more sales, with the columns of the prefixed sales table.
     */
    public function take(string $start_date, string $end_date, ?int $employee_id = null, ?string $extra_condition = null): void
    {
        if ($this->heldPeriod !== null) {
            if ($extra_condition === null && $this->heldPeriod === ['start_date' => $start_date, 'end_date' => $end_date, 'employee_id' => $employee_id]) {
                return;
            }

            throw new LogicException('A different sales snapshot is already held on this connection.');
        }

        $config = config(OSPOS::class)->settings;
        $where  = empty($config['date_or_time_format'])
            ? 'DATE(sale_time) BETWEEN ' . $this->db->escape($start_date) . ' AND ' . $this->db->escape($end_date)
            : 'sale_time BETWEEN ' . $this->db->escape(rawurldecode($start_date)) . ' AND ' . $this->db->escape(rawurldecode($end_date));

        if ($employee_id !== null) {
            $where .= ' AND employee_id = ' . (int) $employee_id;
        }

        if ($extra_condition !== null) {
            $where .= ' AND (' . $extra_condition . ')';
        }

        $this->create($where);
    }

    /**
     * Copies and holds the requested sales period until release, so later report reads reuse the same rows.
     */
    public function hold(string $start_date, string $end_date, ?int $employee_id = null): void
    {
        $period = ['start_date' => $start_date, 'end_date' => $end_date, 'employee_id' => $employee_id];

        if ($this->heldPeriod !== null) {
            if ($this->heldPeriod === $period) {
                return;
            }

            throw new LogicException('A different sales snapshot is already held on this connection.');
        }

        $this->take($start_date, $end_date, $employee_id);
        $this->heldPeriod = $period;
    }

    /**
     * Ends the active hold and removes its connection-local sales table.
     */
    public function release(): void
    {
        $this->heldPeriod = null;
        $this->dropAlways();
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

        try {
            $this->db->query('CREATE TEMPORARY TABLE ' . $working_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $sales_table . ' WHERE ' . $where);
            $this->dropAlways();
            $this->db->query('CREATE TEMPORARY TABLE ' . $sales_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $working_table);
        } finally {
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $working_table);
        }
    }

    /**
     * Replaces the sales shadow table with rows selected by the caller's safe SQL condition.
     */
    private function create(string $where): void
    {
        $this->dropAlways();
        $sales_table = $this->db->prefixTable('sales');
        $this->db->query('CREATE TEMPORARY TABLE ' . $sales_table . ' (PRIMARY KEY (sale_id), INDEX (sale_time)) SELECT * FROM ' . $sales_table . ' WHERE ' . $where);
    }

    /**
     * Drops this connection's temporary sales table unless it is held.
     */
    public function drop(): void
    {
        if ($this->heldPeriod !== null) {
            return;
        }

        $this->dropAlways();
    }

    /**
     * Drops the connection-local sales table even while a hold is active.
     */
    private function dropAlways(): void
    {
        $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable('sales'));
    }
}
