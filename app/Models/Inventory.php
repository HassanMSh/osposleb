<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;

/**
 * Inventory class
 *
 * @property employee employee
 */
class Inventory extends Model
{
    protected $table            = 'inventory';
    protected $primaryKey       = 'trans_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'trans_items',
        'trans_user',
        'trans_date',
        'trans_comment',
        'trans_inventory',
        'trans_location',
    ];

    public function update($comment = null, $inventory_data = null): bool
    {
        $builder = $this->db->table('inventory');
        $builder->where('trans_comment', $comment);

        return $builder->update($inventory_data);
    }

    /**
     * Retrieves inventory data given an item_id.
     */
    public function get_inventory_data_for_item(int $item_id, bool $location_id = false): ResultInterface
    {
        $builder = $this->db->table('inventory');
        $builder->where('trans_items', $item_id);

        if ($location_id) {
            $builder->where('trans_location', $location_id);
        }

        $builder->orderBy('trans_date', 'desc');

        return $builder->get();
    }

    /**
     * @param int $item_id ID number for the item to have quantity reset.
     *
     * @return bool|int|string The row id of the inventory table on insert or false on failure
     */
    public function reset_quantity(int $item_id): bool|int|string
    {
        $inventory_sums = $this->get_inventory_sum($item_id);
        if ($inventory_sums === false) {
            return false;
        }

        foreach ($inventory_sums as $inventory_sum) {
            if (bccomp((string) $inventory_sum['sum'], '0', 3) > 0) {
                $employee = model(Employee::class);

                return $this->insert([
                    'trans_inventory' => bcsub('0.000', (string) $inventory_sum['sum'], 3),
                    'trans_items'     => $item_id,
                    'trans_location'  => $inventory_sum['location_id'],
                    'trans_comment'   => lang('Items.is_deleted'),
                    'trans_user'      => $employee->get_logged_in_employee_info()->person_id,
                ]);
            }
        }

        return true;
    }

    /**
     * @return array
     */
    public function get_inventory_sum(int $item_id): array|false
    {
        $table = $this->db->prefixTable('inventory');
        $query = $this->db->query(
            'SELECT `trans_inventory`, `trans_location` FROM `' . $table . '` WHERE `trans_items` = ? ORDER BY `trans_location` ASC, `trans_id` ASC FOR UPDATE',
            [$item_id],
        );
        if ($query === false) {
            return false;
        }

        $inventory_sums = [];

        foreach ($query->getResultArray() as $row) {
            $location_id = (int) $row['trans_location'];
            if (! isset($inventory_sums[$location_id])) {
                $inventory_sums[$location_id] = ['sum' => '0.000', 'location_id' => $location_id];
            }

            $inventory_sums[$location_id]['sum'] = bcadd(
                (string) $inventory_sums[$location_id]['sum'],
                (string) $row['trans_inventory'],
                3,
            );
        }

        return array_values($inventory_sums);
    }
}
