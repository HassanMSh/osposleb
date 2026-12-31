<?php

namespace App\Models;

use CodeIgniter\Model;
use Throwable;

class Item_barcode extends Model
{
    protected $table            = 'item_barcodes';
    protected $primaryKey       = 'barcode_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = ['item_id', 'barcode'];

    /**
     * Returns an item's extra barcodes with the newest first.
     *
     * @return list<string>
     */
    public function get_for_item(int $item_id): array
    {
        $builder = $this->db->table('item_barcodes')
            ->select('barcode')
            ->where('item_id', $item_id)
            ->orderBy('barcode_id', 'DESC');
        $rows = $builder->get()->getResultArray();

        return array_map(static fn (array $row): string => (string) $row['barcode'], $rows);
    }

    /**
     * Returns the item of a saved extra barcode with that barcode as its number, ready for the normal label rows.
     */
    public function get_label_info(int $barcode_id): ?array
    {
        return $this->db->table('item_barcodes AS extra')
            ->select('items.item_id, items.name, items.category, items.cost_price, items.unit_price, extra.barcode AS item_number')
            ->join('items', 'items.item_id = extra.item_id', 'inner')
            ->where('extra.barcode_id', $barcode_id)
            ->get()->getRowArray();
    }

    /**
     * Returns an item's extra barcodes by their IDs, in the same order as get_for_item().
     *
     * @return array<int, string>
     */
    public function get_with_ids_for_item(int $item_id): array
    {
        $rows = $this->db->table('item_barcodes')->select('barcode_id, barcode')->where('item_id', $item_id)->orderBy('barcode_id', 'DESC')->get()->getResultArray();

        return array_column($rows, 'barcode', 'barcode_id');
    }

    /**
     * Returns the item that owns an extra barcode, including deleted items.
     */
    public function get_owner(string $barcode): ?object
    {
        $builder = $this->db->table('item_barcodes AS extra')
            ->select('extra.item_id, extra.barcode, items.name, items.deleted AS item_deleted')
            ->join('items', 'items.item_id = extra.item_id', 'left')
            ->where('extra.barcode', $barcode);

        return $builder->get()->getRow();
    }

    /**
     * Locks the shared barcode ownership row inside the caller's transaction.
     */
    public function lock_barcode_ownership(): bool
    {
        $table = $this->db->prefixTable('app_config');

        try {
            $query = $this->db->query(
                'SELECT `value` FROM `' . $table . '` WHERE `key` = ? FOR UPDATE',
                ['barcode_generate_if_empty'],
            );

            return $query !== false && $query->getNumRows() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Applies added and removed barcode changes without replacing another editor's list.
     *
     * @param list<mixed> $added
     * @param list<mixed> $removed
     */
    public function save_changes_for_item(int $item_id, array $added, array $removed): ?string
    {
        foreach ([$added, $removed] as $barcodes) {
            foreach ($barcodes as $barcode) {
                if (! is_string($barcode)) {
                    return lang('Items.extra_barcode_error');
                }
            }
        }
        $added   = array_values(array_filter(array_map('trim', $added), static fn (string $barcode): bool => $barcode !== ''));
        $removed = array_values(array_filter(array_map('trim', $removed), static fn (string $barcode): bool => $barcode !== ''));
        if ($added === [] && $removed === []) {
            return null;
        }

        $transaction_depth = $this->db->transDepth;
        if ($transaction_depth === 0) {
            if (! $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') || ! $this->db->transBegin()) {
                return lang('Items.error_adding_updating');
            }
        } elseif (! $this->db->query('SAVEPOINT item_barcode_changes')) {
            return lang('Items.error_adding_updating');
        }

        $finish = function (bool $commit) use ($transaction_depth): bool {
            if ($transaction_depth === 0) {
                return $commit ? $this->db->transCommit() : $this->db->transRollback();
            }
            if ($commit) {
                return (bool) $this->db->query('RELEASE SAVEPOINT item_barcode_changes');
            }

            $rolled_back = $this->db->query('ROLLBACK TO SAVEPOINT item_barcode_changes');
            $released    = $this->db->query('RELEASE SAVEPOINT item_barcode_changes');

            return (bool) $rolled_back && (bool) $released;
        };

        $current_barcode = '';

        try {
            if (! $this->lock_barcode_ownership()) {
                $finish(false);

                return lang('Items.error_adding_updating');
            }

            $existing       = $this->get_for_item($item_id);
            $existing_lower = array_fill_keys(array_map('strtolower', $existing), true);

            foreach ($removed as $barcode) {
                $current_barcode = $barcode;
                if (isset($existing_lower[strtolower($barcode)])) {
                    $this->db->table('item_barcodes')->where('item_id', $item_id)->where('barcode', $barcode)->delete();
                    unset($existing_lower[strtolower($barcode)]);
                }
            }

            $seen = [];

            foreach ($added as $barcode) {
                $current_barcode = $barcode;

                $key = strtolower($barcode);
                if (isset($existing_lower[$key])) {
                    continue;
                }
                if (isset($seen[$key])) {
                    $finish(false);

                    return lang('Items.extra_barcode_duplicate', [$barcode]);
                }

                $error = model(Item_offer::class)->get_barcode_validation_error($barcode, [], false, $item_id, true);
                if ($error !== null) {
                    $finish(false);

                    return lang('Items.extra_barcode_row_error', [$barcode, $error]);
                }

                if (! $this->db->table('item_barcodes')->insert(['item_id' => $item_id, 'barcode' => $barcode])) {
                    $finish(false);

                    return lang('Items.extra_barcode_row_error', [$barcode, lang('Items.extra_barcode_duplicate', [$barcode])]);
                }
                $seen[$key] = true;
            }

            if (! $finish(true)) {
                return lang('Items.error_adding_updating');
            }

            return null;
        } catch (Throwable) {
            $finish(false);

            return $current_barcode === '' ? lang('Items.error_adding_updating') : lang('Items.extra_barcode_row_error', [$current_barcode, lang('Items.error_adding_updating')]);
        }
    }
}
