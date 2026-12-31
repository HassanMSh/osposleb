<?php

namespace App\Models;

use CodeIgniter\Model;
use stdClass;
use Throwable;

/**
 * Item_quantity class
 */
class Item_quantity extends Model
{
    protected $table            = 'item_quantities';
    protected $primaryKey       = 'item_id';
    protected $useAutoIncrement = false;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'quantity',
    ];
    protected $item_id;
    protected $location_id;
    protected $quantity;

    public function exists(int $item_id, int $location_id): bool
    {
        $builder = $this->db->table('item_quantities');
        $builder->where('item_id', $item_id);
        $builder->where('location_id', $location_id);

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    public function save_value(array $location_detail, int $item_id, int $location_id): bool
    {
        if (! $this->exists($item_id, $location_id)) {
            $builder = $this->db->table('item_quantities');

            return $builder->insert($location_detail);
        }

        $builder = $this->db->table('item_quantities');
        $builder->where('item_id', $item_id);
        $builder->where('location_id', $location_id);

        return $builder->update($location_detail);
    }

    public function get_item_quantity(int $item_id, int $location_id): array|Item_quantity|stdClass|null
    {
        $builder = $this->db->table('item_quantities');
        $builder->where('item_id', $item_id);
        $builder->where('location_id', $location_id);
        $result = $builder->get()->getRow();

        if (empty($result)) {
            // Get empty base parent object, as $item_id is NOT an item
            $result = model(Item_quantity::class);

            // Get all the fields from items table (TODO: to be reviewed)
            foreach ($this->db->getFieldNames('item_quantities') as $field) {
                $result->{$field} = '';
            }

            $result->quantity = 0;
        }

        return $result;
    }

    /**
     * Opens a transaction for a stock or average cost change.
     *
     * READ COMMITTED applies to this one transaction. Every read sees what other PCs have saved by then,
     * and reading or clearing the lines of one sale does not block new sales, which could end in a deadlock.
     * Callers must then lock the sale or receiving row first, if there is one, and all items after it.
     */
    public function begin_stock_transaction(): bool
    {
        if ($this->db->transDepth === 0) {
            $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return $this->db->transBegin();
    }

    /**
     * Reads a quantity with a locking read for use after its item row has been locked.
     */
    public function get_item_quantity_for_update(int $item_id, int $location_id): false|object
    {
        $table = $this->db->prefixTable('item_quantities');

        try {
            $query = $this->db->query(
                'SELECT `quantity` FROM `' . $table . '` WHERE `item_id` = ? AND `location_id` = ? FOR UPDATE',
                [$item_id, $location_id],
            );

            if ($query === false) {
                return false;
            }

            $quantity = $query->getRow();

            return $quantity ?? (object) ['quantity' => 0];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * changes to quantity of an item according to the given amount.
     * if $quantity_change is negative, it will be subtracted,
     * if it is positive, it will be added to the current quantity
     */
    public function change_quantity(int $item_id, int $location_id, float|int|string $quantity_change): bool
    {
        $table = $this->db->prefixTable('item_quantities');

        try {
            return $this->db->query(
                'INSERT INTO `' . $table . '` (`item_id`, `location_id`, `quantity`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `quantity` = `quantity` + ?',
                [$item_id, $location_id, $quantity_change, $quantity_change],
            ) !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Set to 0 all quantity in the given item
     */
    public function reset_quantity(int $item_id): bool
    {
        $builder = $this->db->table('item_quantities');
        $builder->where('item_id', $item_id);

        return $builder->update(['quantity' => 0]);
    }

    /**
     * Set to 0 all quantity in the given list of items
     */
    public function reset_quantity_list(array $item_ids): bool
    {
        $builder = $this->db->table('item_quantities');
        $builder->whereIn('item_id', $item_ids);

        return $builder->update(['quantity' => 0]);
    }
}
