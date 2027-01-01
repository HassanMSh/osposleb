<?php

namespace App\Models;

use App\Libraries\Till_layout;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use stdClass;
use Throwable;

/**
 * Item class
 *
 * @property inventory inventory
 * @property item_quantity item_quantity
 */
class Item extends Model
{
    protected $table            = 'items';
    protected $primaryKey       = 'item_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'name',
        'category',
        'supplier_id',
        'item_number',
        'description',
        'cost_price',
        'unit_price',
        'reorder_level',
        'allow_alt_description',
        'is_serialized',
        'deleted',
        'stock_type',
        'item_type',
        'tax_category_id',
        'taxable',
        'tax_exemption_reason',
        'receiving_quantity',
        'pic_filename',
        'qty_per_pack',
        'pack_name',
        'low_sell_item_id',
        'hsn_code',
        'creation_date',
        'expiry_date',
        'reminder_date',
        'show_in_quick_categories',
    ];

    /**
     * Determines if a given item_id is an item
     */
    public function exists(string $item_id, bool $ignore_deleted = false, bool $deleted = false): bool
    {
        $builder = $this->db->table('items');
        $builder->where('item_id', $item_id);
        $builder->orWhere('item_number', $item_id);

        if (! $ignore_deleted) {
            $builder->where('deleted', $deleted);
        }

        return $builder->get()->getNumRows() === 1;
    }

    /**
     * Checks whether exactly one item has the given primary item ID.
     */
    public function exists_by_item_id(int $item_id): bool
    {
        return $this->db->table('items')->where('item_id', $item_id)->countAllResults() === 1;
    }

    /**
     * Determines if a given item_number exists on another item.
     */
    public function item_number_exists(string $item_number, string $item_id = ''): bool
    {
        return $this->get_item_number_owner($item_number, $item_id) !== null;
    }

    /**
     * Returns the item that already owns a barcode, excluding an optional item ID.
     */
    public function get_item_number_owner(string $item_number, string $item_id = ''): ?object
    {
        $builder = $this->db->table('items');
        $builder->select('item_id, name, deleted');
        $builder->where('item_number', $item_number);

        if ($item_id !== '') {
            $builder->where('item_id !=', (int) $item_id);
        }

        return $builder->get()->getRow();
    }

    /**
     * Builds the shop-internal EAN-13 barcode for a permanent item ID.
     */
    public function generate_item_number(int $item_id): string
    {
        $item_number = '20' . str_pad((string) $item_id, 10, '0', STR_PAD_LEFT);
        $sum         = 0;

        for ($position = 0; $position < 12; $position++) {
            $weight = $position % 2 === 0 ? 1 : 3;
            $sum += (int) $item_number[$position] * $weight;
        }

        $check_digit = (10 - ($sum % 10)) % 10;

        return $item_number . $check_digit;
    }

    /**
     * Generates a random, free EAN-13 barcode for an item.
     */
    public function generate_free_item_number(): ?string
    {
        return model(Item_offer::class)->generate_free_barcode('20');
    }

    /**
     * Gets total of rows
     */
    public function get_total_rows(): int
    {
        $builder = $this->db->table('items');
        $builder->where('deleted', 0);

        return $builder->countAllResults();
    }

    public function get_tax_category_usage(int $tax_category_id): int    // TODO: This function is never called in the code.
    {
        $builder = $this->db->table('items');
        $builder->where('tax_category_id', $tax_category_id);

        return $builder->countAllResults();
    }

    /**
     * Get number of rows
     */
    public function get_found_rows(string $search, array $filters): int
    {
        return $this->search($search, $filters, 0, 0, 'items.name', 'asc', true);
    }

    /**
     * Returns a date sent by the Items page with only the characters of a date, and without its time when the shop filters by whole days.
     */
    private function clean_filter_date(string $date, array $config): string
    {
        $date = preg_replace('/[^0-9 :-]/', '', rawurldecode($date));

        // A page opened before the time setting was turned off still sends a time.
        return empty($config['date_or_time_format']) ? substr($date, 0, 10) : $date;
    }

    /**
     * Searches items that have a stock movement in the selected date range, by their standard fields or by the shown attributes.
     * The low stock filter lists tracked items at or below their reorder level.
     * Item ID is the fixed tie-break order. Returns the number of matching items when only the count is asked for.
     */
    public function search(string $search, array $filters, ?int $rows = 0, ?int $limit_from = 0, ?string $sort = 'items.name', ?string $order = 'asc', ?bool $count_only = false)
    {
        // Set default values
        if ($rows === null) {
            $rows = 0;
        }
        if ($limit_from === null) {
            $limit_from = 0;
        }
        if ($sort === null) {
            $sort = 'items.name';
        }
        if ($order === null) {
            $order = 'asc';
        }
        if ($count_only === null) {
            $count_only = false;
        }

        $config     = config(OSPOS::class)->settings;
        $start_date = $this->clean_filter_date($filters['start_date'] ?? '', $config);
        $end_date   = $this->clean_filter_date($filters['end_date'] ?? '', $config);
        // The date filter lists items whose newest movement up to the end date is not before the start date. MariaDB turns EXISTS into a read of all movements; this looks up one per item.
        // Built before the main query, because each new builder clears the table names the previous one knows.
        $movements = $this->db->table('inventory AS movements')
            ->select('movements.trans_date')
            ->where('movements.trans_items = items.item_id', null, false);
        if (empty($config['date_or_time_format'])) {
            $movements->where('movements.trans_date < ' . $this->db->escape($end_date) . ' + INTERVAL 1 DAY', null, false);
        } else {
            $movements->where('movements.trans_date <= ' . $this->db->escape($end_date), null, false);
        }
        $newest_movement = $movements->orderBy('movements.trans_date', 'desc')->limit(1)->getCompiledSelect();

        $builder = $this->db->table('items AS items');    // TODO: I'm not sure if it's needed to write items AS items... I think you can just get away with items

        $attributes_enabled = count($filters['definition_ids']) > 0;
        $search_attributes  = ! empty($search) && $attributes_enabled && $filters['search_custom'];

        // get_found_rows case
        if ($count_only) {
            if ($search_attributes) {
                $builder->select('items.item_id');
            } else {
                $builder->select('COUNT(DISTINCT items.item_id) AS count');
            }
        } else {
            $builder->select('MAX(items.item_id) AS item_id');
            $builder->select('MAX(items.name) AS name');
            $builder->select('MAX(items.category) AS category');
            $builder->select('MAX(items.supplier_id) AS supplier_id');
            $builder->select('MAX(items.item_number) AS item_number');
            $builder->select('MAX(items.description) AS description');
            $builder->select('MAX(items.cost_price) AS cost_price');
            $builder->select('MAX(items.unit_price) AS unit_price');
            $builder->select('MAX(items.reorder_level) AS reorder_level');
            $builder->select('MAX(items.receiving_quantity) AS receiving_quantity');
            $builder->select('MAX(items.pic_filename) AS pic_filename');
            $builder->select('MAX(items.allow_alt_description) AS allow_alt_description');
            $builder->select('MAX(items.is_serialized) AS is_serialized');
            $builder->select('MAX(items.pack_name) AS pack_name');
            $builder->select('MAX(items.tax_category_id) AS tax_category_id');
            $builder->select('MAX(items.taxable) AS taxable');
            $builder->select('MAX(items.tax_exemption_reason) AS tax_exemption_reason');
            $builder->select('MAX(items.deleted) AS deleted');

            $builder->select('MAX(suppliers.person_id) AS person_id');
            $builder->select('MAX(suppliers.company_name) AS company_name');
            $builder->select('MAX(suppliers.agency_name) AS agency_name');
            $builder->select('MAX(suppliers.account_number) AS account_number');
            $builder->select('MAX(suppliers.deleted) AS deleted');

            if ($filters['stock_location_id'] > -1) {
                $builder->select('MAX(item_quantities.item_id) AS qty_item_id');
                $builder->select('MAX(item_quantities.location_id) AS location_id');
                $builder->select('MAX(item_quantities.quantity) AS quantity');
            }
        }

        $builder->join('suppliers AS suppliers', 'suppliers.person_id = items.supplier_id', 'left');

        if ($filters['stock_location_id'] > -1) {
            $builder->join('item_quantities AS item_quantities', 'item_quantities.item_id = items.item_id');
            $builder->where('location_id', $filters['stock_location_id']);
        }
        $builder->where('(' . $newest_movement . ') >= ' . $this->db->escape($start_date), null, false);

        if ($search_attributes) {
            // The query builder leaves these three characters with a special meaning: here they are found as typed.
            $typed_word = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $builder->havingLike('attribute_values', $typed_word);
            $builder->orHavingLike('attribute_dtvalues', $typed_word);
            $builder->orHavingLike('attribute_dvalues', $typed_word);
        } elseif (! empty($search)) {
            $builder->groupStart();
            $builder->like('name', $search);
            $builder->orLike('item_number', $search);
            $builder->orLike('items.item_id', $search);
            if (Till_layout::get_layout($config) !== 'restaurant') {
                // :name: is the search word that like('name') above gave to this query.
                $builder->orWhere('items.item_id IN (SELECT item_id FROM ' . $this->db->prefixTable('item_barcodes') . " WHERE barcode LIKE :name: ESCAPE '!')", null, false);
            }
            $builder->orLike('company_name', $search);
            $builder->orLike('items.category', $search);
            $builder->groupEnd();
        }

        if ($attributes_enabled) {
            $format = $this->db->escape(dateformat_mysql());
            $this->db->simpleQuery('SET SESSION group_concat_max_len=49152');
            $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_value) ORDER BY definition_id SEPARATOR \'|\') AS attribute_values');
            $builder->select("GROUP_CONCAT(DISTINCT CONCAT_WS('_', definition_id, DATE_FORMAT(attribute_date, {$format})) SEPARATOR '|') AS attribute_dtvalues");
            $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_decimal) SEPARATOR \'|\') AS attribute_dvalues');
            $builder->join('attribute_links', 'attribute_links.item_id = items.item_id AND attribute_links.receiving_id IS NULL AND attribute_links.sale_id IS NULL AND definition_id IN (' . implode(',', $filters['definition_ids']) . ')', 'left');
            $builder->join('attribute_values', 'attribute_values.attribute_id = attribute_links.attribute_id', 'left');
        }

        $builder->where('items.deleted', $filters['is_deleted']);

        if ($filters['empty_upc']) {
            $builder->where('item_number', null);
        }
        if ($filters['low_inventory']) {
            $builder->where('items.stock_type', HAS_STOCK);
            $builder->where('item_quantities.quantity <= items.reorder_level', null, false);
        }
        if ($filters['is_serialized']) {
            $builder->where('is_serialized', 1);
        }
        if ($filters['no_description']) {
            $builder->where('items.description', '');
        }
        if ($filters['temporary']) {
            $builder->where('items.item_type', ITEM_TEMP);
        } else {
            $non_temp = [ITEM, ITEM_KIT, ITEM_AMOUNT_ENTRY];
            $builder->whereIn('items.item_type', $non_temp);
        }

        // get_found_rows case
        if ($count_only) {
            if ($search_attributes) {
                $builder->groupBy('items.item_id');
                $sql = $builder->getCompiledSelect();

                return $this->db->query('SELECT COUNT(*) AS count FROM (' . $sql . ') AS found_items')->getRow()->count;
            }

            return $builder->get()->getRow()->count;
        }

        // Avoid duplicated entries with same name because of inventory reporting multiple changes on the same item in the same date range
        $builder->groupBy('items.item_id');

        // Order by name of item by default
        $builder->orderBy($sort, $order);
        if ($sort !== 'items.item_id') {
            $builder->orderBy('items.item_id', 'asc');
        }

        if ($rows > 0) {
            $builder->limit($rows, $limit_from);
        }

        return $builder->get();
    }

    /**
     * Returns all the items
     */
    public function get_all(int $stock_location_id = NEW_ENTRY, int $rows = 0, int $limit_from = 0): ResultInterface
    {
        $builder = $this->db->table('items');

        if ($stock_location_id > -1) {
            $builder->join('item_quantities', 'item_quantities.item_id = items.item_id');
            $builder->where('location_id', $stock_location_id);
        }

        $builder->where('items.deleted', 0);

        // Order by name of item
        $builder->orderBy('items.name', 'asc');

        if ($rows > 0) {
            $builder->limit($rows, $limit_from);
        }

        return $builder->get();
    }

    /**
     * Returns active restaurant menu items, excluding kits, temporary items, and the configured kitchen stock category.
     */
    public function get_restaurant_menu_items(bool $quick_only = false): array
    {
        $builder = $this->db->table('items');
        $builder->select('item_id, name, category, unit_price');
        $builder->where('deleted', 0);
        $builder->whereNotIn('item_type', [ITEM_KIT, ITEM_TEMP]);

        if ($quick_only) {
            $builder->where('show_in_quick_categories', 1);
        }

        $builder->orderBy('category', 'ASC');
        $builder->orderBy('name', 'ASC');

        $config = config(OSPOS::class)->settings;

        return array_values(array_filter(
            $builder->get()->getResultArray(),
            static fn (array $item): bool => ! Till_layout::is_kitchen_stock_category($item['category'] ?? null, $config),
        ));
    }

    /**
     * Gets information about a particular item
     */
    public function get_info(int $item_id): object
    {
        $builder = $this->db->table('items');
        $builder->select('items.*');
        $builder->select('GROUP_CONCAT(attribute_value SEPARATOR \'|\') AS attribute_values');
        $builder->select('GROUP_CONCAT(attribute_decimal SEPARATOR \'|\') AS attribute_dvalues');
        $builder->select('GROUP_CONCAT(attribute_date SEPARATOR \'|\') AS attribute_dtvalues');
        $builder->join('attribute_links', 'attribute_links.item_id = items.item_id', 'left');
        $builder->join('attribute_values', 'attribute_links.attribute_id = attribute_values.attribute_id', 'left');
        $builder->where('items.item_id', $item_id);
        $builder->groupBy('items.item_id');

        $query = $builder->get();

        if ($query->getNumRows() === 1) {
            return $query->getRow();
        }

        return $this->getEmptyObject('items');
    }

    /**
     * Locks the item rows involved in a stock or cost change in primary-key order.
     * Every change to an existing item takes this lock first. It locks the row itself before any index entry,
     * so two tills with the same items wait for each other and never block each other.
     *
     * @param array<int, int|string> $item_ids
     *
     * @return array<int, object>|false Rows keyed by item ID, or false when the locking read fails.
     */
    public function lock_items(array $item_ids): array|false
    {
        $item_ids = array_values(array_unique(array_map('intval', $item_ids)));
        sort($item_ids, SORT_NUMERIC);

        if ($item_ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($item_ids), '?'));
        $items_table  = $this->db->prefixTable('items');

        try {
            $query = $this->db->query(
                'SELECT * FROM `' . $items_table . '` FORCE INDEX (PRIMARY) '
                    . 'WHERE `item_id` IN (' . $placeholders . ') ORDER BY `item_id` ASC FOR UPDATE',
                $item_ids,
            );

            if ($query === false) {
                return false;
            }

            $items = [];

            foreach ($query->getResult() as $item) {
                $items[(int) $item->item_id] = $item;
            }

            return $items;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Initializes an empty object based on database definitions
     */
    private function getEmptyObject(string $table_name): object
    {
        // Return an empty base parent object, as $item_id is NOT an item
        $empty_obj = new stdClass();

        // Iterate through field definitions to determine how the fields should be initialized
        foreach ($this->db->getFieldData($table_name) as $field) {
            $field_name = $field->name;

            if (in_array($field->type, ['int', 'tinyint', 'decimal'], true)) {
                $empty_obj->{$field_name} = ($field->primary_key === 1) ? NEW_ENTRY : 0;
            } else {
                $empty_obj->{$field_name} = null;
            }
        }

        return $empty_obj;
    }

    /**
     * Returns the existing item ID or main-barcode match, then a shop extra-barcode match when neither exists.
     */
    public function get_info_by_id_or_number(string $item_id, bool $include_deleted = true)
    {
        $builder = $this->db->table('items');
        $builder->groupStart();
        $builder->where('items.item_number', $item_id);

        // Check if $item_id is a number and not a string starting with 0
        // because cases like 00012345 will be seen as a number where it is a barcode
        if (ctype_digit((string) $item_id) && ! str_starts_with($item_id, '0')) {
            $builder->orWhere('items.item_id', $item_id);
        }

        $builder->groupEnd();

        if (! $include_deleted) {
            $builder->where('items.deleted', 0);
        }

        // Limit to only 1 so there is a result in case two are returned
        // due to barcode and item_id clash
        $builder->limit(1);

        $query = $builder->get();

        if ($query->getNumRows() === 1) {
            return $query->getRow();
        }

        if (Till_layout::get_layout(config(OSPOS::class)->settings) !== 'restaurant') {
            $builder = $this->db->table('items');
            $builder->join('item_barcodes', 'item_barcodes.item_id = items.item_id', 'inner');
            $builder->where('item_barcodes.barcode', $item_id);
            if (! $include_deleted) {
                $builder->where('items.deleted', 0);
            }
            $builder->limit(1);
            $extra_query = $builder->get();
            if ($extra_query->getNumRows() === 1) {
                return $extra_query->getRow();
            }
        }

        return '';
    }

    /**
     * Get an item id given an item number
     */
    public function get_item_id(string $item_number, bool $ignore_deleted = false, bool $deleted = false): bool|int
    {
        $builder = $this->db->table('items');
        $builder->join('suppliers', 'suppliers.person_id = items.supplier_id', 'left');
        $builder->where('item_number', $item_number);
        $builder->orWhere('item_id', $item_number);

        if (! $ignore_deleted) {
            $builder->where('items.deleted', $deleted);
        }

        $query = $builder->get();

        if ($query->getNumRows() === 1) {    // TODO: ===
            return $query->getRow()->item_id;
        }

        return false;
    }

    /**
     * Gets information about multiple items
     */
    public function get_multiple_info(array $item_ids, int $location_id): ResultInterface
    {
        $format = $this->db->escape(dateformat_mysql());

        $builder = $this->db->table('items');
        $builder->select('items.*');
        $builder->select('MAX(company_name) AS company_name');
        $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_value) ORDER BY definition_id SEPARATOR \'|\') AS attribute_values');
        $builder->select("GROUP_CONCAT(DISTINCT CONCAT_WS('_', definition_id, DATE_FORMAT(attribute_date, {$format})) ORDER BY definition_id SEPARATOR '|') AS attribute_dtvalues");
        $builder->select('GROUP_CONCAT(DISTINCT CONCAT_WS(\'_\', definition_id, attribute_decimal) ORDER BY definition_id SEPARATOR \'|\') AS attribute_dvalues');
        $builder->select('MAX(quantity) as quantity');

        $builder->join('suppliers', 'suppliers.person_id = items.supplier_id', 'left');
        $builder->join('item_quantities', 'item_quantities.item_id = items.item_id', 'left');
        $builder->join('attribute_links', 'attribute_links.item_id = items.item_id AND sale_id IS NULL AND receiving_id IS NULL', 'left');
        $builder->join('attribute_values', 'attribute_links.attribute_id = attribute_values.attribute_id', 'left');

        $builder->where('location_id', $location_id);
        $builder->whereIn('items.item_id', $item_ids);

        $builder->groupBy('items.item_id');

        return $builder->get();
    }

    /**
     * Saves item fields with shared item, offer, box, and extra-barcode checks and atomic empty-barcode generation.
     *
     * @param array<string, mixed> $item_data
     *
     * A partial save cannot insert a new row without a non-empty name.
     */
    public function save_value(array &$item_data, int $item_id = NEW_ENTRY, bool $defer_audit = false): bool    // TODO: need to bring this in line with parent or change the name
    {
        $config            = config(OSPOS::class)->settings;
        $generate_if_empty = ($config['barcode_generate_if_empty'] ?? '0') == '1';
        $create_item       = $item_id < 1 || ! $this->exists_by_item_id($item_id);

        if ($create_item && (! isset($item_data['name']) || ! is_string($item_data['name']) || trim($item_data['name']) === '')) {
            return false;
        }

        $item_type_change = array_key_exists('item_type', $item_data) && (int) $item_data['item_type'] !== ITEM;
        $serialized_item  = array_key_exists('is_serialized', $item_data) && (bool) $item_data['is_serialized'];
        if (! $create_item && ($item_type_change || $serialized_item)
            && $this->db->table('item_offers')->where('item_id', $item_id)->where('deleted', 0)->countAllResults() > 0) {
            return false;
        }

        $has_barcode = array_key_exists('item_number', $item_data)
            && $item_data['item_number'] !== null
            && $item_data['item_number'] !== '';
        $will_generate = $generate_if_empty
            && array_key_exists('item_number', $item_data)
            && ($item_data['item_number'] === null || $item_data['item_number'] === '');
        $will_generate = $will_generate || ($generate_if_empty && $create_item && ! array_key_exists('item_number', $item_data));

        $transaction_depth = $this->beginItemSaveTransaction(true);
        if ($transaction_depth === false) {
            return false;
        }

        try {
            if (($has_barcode || $will_generate) && ! model(Item_barcode::class)->lock_barcode_ownership()) {
                $this->rollbackItemSaveTransaction($transaction_depth);

                return false;
            }

            if ($has_barcode && ! $this->is_item_barcode_available((string) $item_data['item_number'], $create_item ? null : $item_id)) {
                $this->rollbackItemSaveTransaction($transaction_depth);

                return false;
            }

            if ($create_item) {
                $builder = $this->db->table('items');
                if (! $builder->insert($item_data)) {
                    $this->rollbackItemSaveTransaction($transaction_depth);

                    return false;
                }
                $item_data['item_id'] = (int) $this->db->insertID();

                if ($item_id < 1 && ! $this->db->table('items')->where('item_id', $item_data['item_id'])->update(['low_sell_item_id' => $item_data['item_id']])) {
                    $this->rollbackItemSaveTransaction($transaction_depth);

                    return false;
                }

                if ($will_generate) {
                    $item_number = $this->generate_free_item_number();
                    if ($item_number === null || ! $this->is_item_barcode_available($item_number, (int) $item_data['item_id'])) {
                        $this->rollbackItemSaveTransaction($transaction_depth);

                        return false;
                    }
                    if (! $this->db->table('items')->where('item_id', $item_data['item_id'])->update(['item_number' => $item_number])) {
                        $this->rollbackItemSaveTransaction($transaction_depth);

                        return false;
                    }
                    $item_data['item_number'] = $item_number;
                }

                if (! $defer_audit && ! $this->write_item_audit(null, $this->get_item_audit_snapshot((int) $item_data['item_id']), 'create')) {
                    $this->rollbackItemSaveTransaction($transaction_depth);

                    return false;
                }
            } else {
                $item_data['item_id'] = $item_id;
                if ($this->lock_items([$item_id]) === false) {
                    $this->rollbackItemSaveTransaction($transaction_depth);

                    return false;
                }

                if ($will_generate) {
                    $item_number = $this->generate_free_item_number();
                    if ($item_number === null || ! $this->is_item_barcode_available($item_number, $item_id)) {
                        $this->rollbackItemSaveTransaction($transaction_depth);

                        return false;
                    }
                    $item_data['item_number'] = $item_number;
                }

                $old_values = $defer_audit ? null : $this->get_item_audit_snapshot($item_id);
                $success    = $this->db->table('items')->where('item_id', $item_id)->update($item_data);
                if (! $success || (! $defer_audit && ! $this->write_item_audit($old_values, $this->get_item_audit_snapshot($item_id), 'edit'))) {
                    $this->rollbackItemSaveTransaction($transaction_depth);

                    return false;
                }
            }

            if (! $this->finishItemSaveTransaction($transaction_depth)) {
                $this->rollbackItemSaveTransaction($transaction_depth);

                return false;
            }

            return true;
        } catch (Throwable) {
            $this->rollbackItemSaveTransaction($transaction_depth);

            return false;
        }
    }

    /**
     * Confirms that a primary item barcode has no owner outside this item's main barcode.
     */
    private function is_item_barcode_available(string $barcode, ?int $item_id): bool
    {
        if ($this->item_number_exists($barcode, $item_id === null ? '' : (string) $item_id)) {
            return false;
        }

        $offer_model = model(Item_offer::class);

        return $offer_model->get_live_extra_barcode($barcode) === null;
    }

    /**
     * Returns stable item audit fields with extra item, offer, and box barcodes, quantities, and prices.
     *
     * @return array<string, mixed>|null
     */
    public function get_item_audit_snapshot(int $item_id): ?array
    {
        $item = $this->db->table('items')
            ->select('items.name, items.item_number, items.cost_price, items.unit_price, items.supplier_id, items.deleted, suppliers.company_name AS supplier_name')
            ->join('suppliers', 'suppliers.person_id = items.supplier_id', 'left')
            ->where('item_id', $item_id)
            ->get()
            ->getRowArray();
        if ($item === null) {
            return null;
        }

        $offers = $this->db->table('item_offers')
            ->select('offer_number, quantity, price')
            ->where('item_id', $item_id)
            ->where('box_kind', null)
            ->where('deleted', 0)
            ->orderBy('offer_number', 'asc')
            ->get()
            ->getResultArray();

        $boxes = $this->db->table('item_offers')
            ->select('box_kind, offer_number, quantity, box_cost, price')
            ->where('item_id', $item_id)
            ->where('box_kind IS NOT NULL', null, false)
            ->where('deleted', 0)
            ->orderBy('box_kind', 'asc')
            ->get()
            ->getResultArray();
        $extra_barcodes = model(Item_barcode::class)->get_for_item($item_id);
        sort($extra_barcodes, SORT_STRING);

        return [
            'item_id'     => $item_id,
            'name'        => html_entity_decode((string) $item['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'item_number' => $item['item_number'],
            'cost_price'  => (string) $item['cost_price'],
            'unit_price'  => (string) $item['unit_price'],
            'supplier'    => $item['supplier_id'] === null ? null : [
                'id'   => (int) $item['supplier_id'],
                'name' => html_entity_decode((string) ($item['supplier_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ],
            'extra_barcodes' => array_values(array_merge($extra_barcodes, array_column($offers, 'offer_number'), array_column($boxes, 'offer_number'))),
            'offers'         => array_map(static fn (array $offer): array => [
                'offer_number' => (string) $offer['offer_number'],
                'quantity'     => (string) $offer['quantity'],
                'price'        => (string) $offer['price'],
            ], $offers),
            'boxes' => array_map(static fn (array $box): array => [
                'box_kind'     => (string) $box['box_kind'],
                'offer_number' => (string) $box['offer_number'],
                'quantity'     => (string) $box['quantity'],
                'box_cost'     => $box['box_cost'] === null ? null : (string) $box['box_cost'],
                'price'        => $box['price'] === null ? null : (string) $box['price'],
            ], $boxes),
            '_deleted' => (int) $item['deleted'],
        ];
    }

    /**
     * Writes a single item audit line after all item, offer, and box changes have been applied.
     */
    public function audit_item_change(?array $old_values, int $item_id, string $action = 'edit', ?int $employee_id = null): bool
    {
        return $this->write_item_audit($old_values, $this->get_item_audit_snapshot($item_id), $action, $employee_id);
    }

    /**
     * Changes an item's merchant and records the change with the employee finishing the receiving.
     * The caller owns the surrounding receiving transaction.
     */
    public function set_supplier_for_receiving(int $item_id, int $supplier_id, int $employee_id): bool
    {
        $old_values = $this->get_item_audit_snapshot($item_id);
        if ($old_values === null) {
            return false;
        }
        if ((int) ($old_values['supplier']['id'] ?? 0) === $supplier_id) {
            return true;
        }

        if (! $this->db->table('items')->where('item_id', $item_id)->update(['supplier_id' => $supplier_id])) {
            return false;
        }

        return $this->audit_item_change($old_values, $item_id, 'edit', $employee_id);
    }

    /**
     * Writes an item create/edit/delete line containing only the tracked fields that changed.
     */
    private function write_item_audit(?array $old_values, ?array $new_values, string $action, ?int $employee_id = null): bool
    {
        $employee_id ??= session()->get('person_id');
        if (! is_numeric($employee_id) || (int) $employee_id < 1) {
            return true;
        }

        $fields = ['name', 'item_number', 'cost_price', 'unit_price', 'supplier', 'extra_barcodes', 'offers', 'boxes'];
        $old    = [];
        $new    = [];

        foreach ($fields as $field) {
            if ($old_values === null) {
                if ($new_values !== null) {
                    $new[$field] = $new_values[$field];
                }
            } elseif ($new_values === null) {
                if (($old_values['_deleted'] ?? 0) === 0) {
                    $old[$field] = $old_values[$field];
                }
            } elseif (($old_values[$field] ?? null) !== ($new_values[$field] ?? null)) {
                $old[$field] = $old_values[$field] ?? null;
                $new[$field] = $new_values[$field] ?? null;
            }
        }

        if ($old === [] && $new === []) {
            return true;
        }

        return (new Audit_log($this->db))->insert([
            'employee_id' => (int) $employee_id,
            'action'      => $action,
            'record_type' => 'item',
            'record_id'   => (int) ($new_values['item_id'] ?? $old_values['item_id'] ?? 0),
            'old_values'  => $old === [] ? null : $old,
            'new_values'  => $new === [] ? null : $new,
        ]);
    }

    /**
     * Starts an item save transaction or savepoint and optionally uses READ COMMITTED for barcode ownership reads.
     */
    private function beginItemSaveTransaction(bool $read_committed = false): false|int
    {
        $transaction_depth = $this->db->transDepth;

        if ($transaction_depth === 0) {
            if ($read_committed && ! $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')) {
                return false;
            }

            return $this->db->transBegin() ? 0 : false;
        }

        return $this->db->query('SAVEPOINT item_save_value') ? $transaction_depth : false;
    }

    /**
     * Commits an item save transaction or releases its savepoint.
     */
    private function finishItemSaveTransaction(int $transaction_depth): bool
    {
        if ($transaction_depth === 0) {
            return $this->db->transCommit();
        }

        return (bool) $this->db->query('RELEASE SAVEPOINT item_save_value');
    }

    /**
     * Rolls back an item save transaction or its savepoint after any failed write.
     */
    private function rollbackItemSaveTransaction(int $transaction_depth): void
    {
        if ($transaction_depth === 0) {
            $this->db->transRollback();

            return;
        }

        $this->db->query('ROLLBACK TO SAVEPOINT item_save_value');
        $this->db->query('RELEASE SAVEPOINT item_save_value');
    }

    /**
     * Updates multiple items at once
     */
    public function update_multiple(array $item_data, string $item_ids): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(':', $item_ids)))));
        if ($ids === []) {
            return false;
        }

        $transaction_depth = $this->beginItemSaveTransaction();
        if ($transaction_depth === false) {
            return false;
        }

        if ($this->lock_items($ids) === false) {
            $this->rollbackItemSaveTransaction($transaction_depth);

            return false;
        }

        $old_values = [];

        foreach ($ids as $id) {
            $old_values[$id] = $this->get_item_audit_snapshot($id);
        }

        $success = $this->db->table('items')->whereIn('item_id', $ids)->update($item_data);

        foreach ($ids as $id) {
            if ($success && ! $this->write_item_audit($old_values[$id], $this->get_item_audit_snapshot($id), 'edit')) {
                $success = false;
                break;
            }
        }

        if (! $success || ! $this->finishItemSaveTransaction($transaction_depth)) {
            $this->rollbackItemSaveTransaction($transaction_depth);

            return false;
        }

        return true;
    }

    /**
     * Deletes one item
     *
     * @param mixed|null $item_id
     */
    public function delete($item_id = null, bool $purge = false): bool|int|string
    {
        try {
            model(Item_quantity::class)->begin_stock_transaction();

            $locked_items = $this->lock_items([(int) $item_id]);
            if ($locked_items === false || ! isset($locked_items[(int) $item_id])) {
                $this->db->transRollback();

                return false;
            }

            $audit_snapshot = $this->get_item_audit_snapshot((int) $item_id);

            // Set to 0 quantities
            $item_quantity = model(Item_quantity::class);
            $success       = $item_quantity->reset_quantity($item_id);

            $builder = $this->db->table('items');
            $builder->where('item_id', $item_id);
            $success &= $builder->update(['deleted' => 1]);

            $inventory       = model(Inventory::class);
            $inventory_reset = $inventory->reset_quantity($item_id);
            $success         = $success && $inventory_reset !== false;

            if ($success && ! $this->write_item_audit($audit_snapshot, null, 'delete')) {
                $success = false;
            }

            $this->db->transComplete();

            return (bool) $success && $this->db->transStatus();
        } catch (Throwable $exception) {
            log_message('error', 'Item delete failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return false;
        }
    }

    /**
     * Undeletes one item
     */
    public function undelete(int $item_id): bool
    {
        $builder = $this->db->table('items');
        $builder->where('item_id', $item_id);

        return $builder->update(['deleted' => 0]);
    }

    /**
     * Deletes a list of items
     */
    public function delete_list(array $item_ids): bool
    {
        try {
            // Run these queries as a transaction, we want to make sure we do all or nothing
            model(Item_quantity::class)->begin_stock_transaction();

            $locked_items = $this->lock_items($item_ids);
            if ($locked_items === false || count($locked_items) !== count(array_unique(array_map('intval', $item_ids)))) {
                $this->db->transRollback();

                return false;
            }

            $audit_snapshots = [];

            foreach ($item_ids as $item_id) {
                $audit_snapshots[(int) $item_id] = $this->get_item_audit_snapshot((int) $item_id);
            }

            // Set to 0 quantities
            $item_quantity = model(Item_quantity::class);
            $success       = $item_quantity->reset_quantity_list($item_ids);

            $builder = $this->db->table('items');
            $builder->whereIn('item_id', $item_ids);
            $success &= $builder->update(['deleted' => 1]);

            $inventory = model(Inventory::class);

            foreach ($item_ids as $item_id) {
                $inventory_reset = $inventory->reset_quantity($item_id);
                $success         = $success && $inventory_reset !== false;
            }

            foreach ($audit_snapshots as $audit_snapshot) {
                if ($success && ! $this->write_item_audit($audit_snapshot, null, 'delete')) {
                    $success = false;
                    break;
                }
            }

            $this->db->transComplete();

            return (bool) $success && $this->db->transStatus();
        } catch (Throwable $exception) {
            log_message('error', 'Item delete failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return false;
        }
    }

    public function get_search_suggestion_format(?string $seed = null): string
    {
        $config = config(OSPOS::class)->settings;
        $seed .= ',' . $config['suggestions_first_column'];

        if ($config['suggestions_second_column'] !== '') {
            $seed .= ',' . $config['suggestions_second_column'];
        }

        if ($config['suggestions_third_column'] !== '') {
            $seed .= ',' . $config['suggestions_third_column'];
        }

        return $seed;
    }

    public function get_search_suggestion_label(object $result_row): string
    {
        $config = config(OSPOS::class)->settings;

        $label  = '';
        $label1 = $config['suggestions_first_column'];
        $label2 = $config['suggestions_second_column'];
        $label3 = $config['suggestions_third_column'];

        $this->format_result_numbers($result_row);

        // If multi_pack enabled then if "name" is part of the search suggestions then append pack
        if ($config['multi_pack_enabled']) {
            $this->append_label($label, $label1, $result_row);
            $this->append_label($label, $label2, $result_row);
            $this->append_label($label, $label3, $result_row);
        } else {
            $label = $result_row->{$label1};

            if ($label2 !== '') {
                $label .= NAME_SEPARATOR . $result_row->{$label2};
            }

            if ($label3 !== '') {
                $label .= NAME_SEPARATOR . $result_row->{$label3};
            }
        }

        return $label;
    }

    /**
     * Converts decimal money values to their correct locale format.
     */
    private function format_result_numbers(object &$result_row): void
    {
        if (isset($result_row->cost_price)) {
            $result_row->cost_price = to_currency_no_money($result_row->cost_price);
        }
        if (isset($result_row->unit_price)) {
            $result_row->unit_price = to_currency_no_money($result_row->unit_price);
        }
    }

    private function append_label(string &$label, string $item_field_name, object $item_info): void
    {
        if ($item_field_name !== '') {
            if ($label === '') {
                if ($item_field_name === 'name') {    // TODO: This needs to be replaced with Ternary notation if possible
                    $label .= implode(NAME_SEPARATOR, [$item_info->name, $item_info->pack_name]);    // TODO: no need for .= operator.  If it gets here then that means label is an empty string.
                } else {
                    $label .= $item_info->{$item_field_name};
                }
            } else {
                if ($item_field_name === 'name') {
                    $label .= implode(NAME_SEPARATOR, ['', $item_info->name, $item_info->pack_name]);
                } else {
                    $label .= NAME_SEPARATOR . $item_info->{$item_field_name};
                }
            }
        }
    }

    /**
     * Returns filtered item suggestions and matches shop extra barcodes once per item.
     */
    public function get_search_suggestions(string $search, array $filters = ['is_deleted' => false, 'search_custom' => false], bool $unique = false, int $limit = 25, ?string $excluded_category = null): array
    {
        $suggestions = [];
        $non_kit     = [ITEM, ITEM_AMOUNT_ENTRY];

        $builder = $this->db->table('items');
        $builder->select($this->get_search_suggestion_format('item_id, name, pack_name'));
        $builder->where('deleted', $filters['is_deleted']);
        $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later
        if ($excluded_category !== null && trim($excluded_category) !== '') {
            $builder->where('LOWER(TRIM(category)) <> ' . $this->db->escape(mb_strtolower(trim($excluded_category))), null, false);
        }
        $builder->like('name', $search);    // TODO: this and the next 11 lines are duplicated directly below.  We should extract a method here.
        $builder->orderBy('name', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
        }

        $builder = $this->db->table('items');
        $builder->select($this->get_search_suggestion_format('item_id, item_number, pack_name'));
        $builder->where('deleted', $filters['is_deleted']);
        $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later
        if ($excluded_category !== null && trim($excluded_category) !== '') {
            $builder->where('LOWER(TRIM(category)) <> ' . $this->db->escape(mb_strtolower(trim($excluded_category))), null, false);
        }
        $builder->like('item_number', $search);
        $builder->orderBy('item_number', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
        }

        if (! $unique) {
            // Search by category
            $builder = $this->db->table('items');
            $builder->select('category');
            $builder->where('deleted', $filters['is_deleted']);
            $builder->distinct();    // TODO: duplicate code.  Refactor method.
            $builder->like('category', $search);
            $builder->orderBy('category', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $suggestions[] = ['label' => $row->category];
            }

            $builder = $this->db->table('suppliers');

            // Search by supplier
            $builder->select('company_name');
            $builder->like('company_name', $search);

            // Restrict to non deleted companies only if is_deleted is false
            $builder->where('deleted', $filters['is_deleted']);
            $builder->distinct();
            $builder->orderBy('company_name', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $suggestions[] = ['label' => $row->company_name];
            }

            // Search by description
            $builder = $this->db->table('items');
            $builder->select($this->get_search_suggestion_format('item_id, name, pack_name, description'));
            $builder->where('deleted', $filters['is_deleted']);
            $builder->like('description', $search);    // TODO: duplicate code, refactor method.
            $builder->orderBy('description', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $entry = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];

                if (! array_walk($suggestions, static fn ($value, $label) => $entry['label'] !== $label)) {
                    $suggestions[] = $entry;
                }
            }

            // Search in attributes
            if ($filters['search_custom'] !== false) {
                $builder = $this->db->table('attribute_links');
                $builder->join('attribute_values', 'attribute_links.attribute_id = attribute_values.attribute_id');
                $builder->join('attribute_definitions', 'attribute_definitions.definition_id = attribute_links.definition_id');
                $builder->like('attribute_value', $search);
                $builder->where('definition_type', TEXT);
                $builder->where('deleted', $filters['is_deleted']);
                $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later

                foreach ($builder->get()->getResult() as $row) {
                    $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
                }
            }
        }

        if (Till_layout::get_layout(config(OSPOS::class)->settings) !== 'restaurant') {
            $this->prepend_extra_barcode_suggestions($suggestions, $search, $filters['is_deleted'], $non_kit, $excluded_category, false);
        }

        // Only return $limit suggestions
        if (count($suggestions) > $limit) {
            $suggestions = array_slice($suggestions, 0, $limit);
        }

        return array_unique($suggestions, SORT_REGULAR);
    }

    /**
     * Returns active standard items that can receive saved box barcodes, including matching extra piece barcodes.
     *
     * @return list<array{value: int, label: string, kind: string}>
     */
    public function get_receiving_box_item_suggestions(string $search): array
    {
        $rows = $this->db->table('items')
            ->select($this->get_search_suggestion_format('item_id, name, pack_name'))
            ->where('deleted', 0)
            ->where('item_type', ITEM)
            ->where('is_serialized', 0)
            ->groupStart()
            ->like('name', $search)
            ->orLike('item_number', $search)
            ->groupEnd()
            ->orderBy('name', 'ASC')
            ->limit(25)
            ->get()->getResult();

        $suggestions = array_map(fn (object $row): array => [
            'value' => (int) $row->item_id,
            'label' => $this->get_search_suggestion_label($row),
            'kind'  => 'item',
        ], $rows);

        if (Till_layout::get_layout(config(OSPOS::class)->settings) !== 'restaurant') {
            $this->prepend_extra_barcode_suggestions($suggestions, $search, 0, [ITEM], null, false, true, true);
            $suggestions = array_slice($suggestions, 0, 25);
        }

        return $suggestions;
    }

    /**
     * Returns one active standard item when its name exactly matches receiving input.
     */
    public function get_receiving_box_item_by_name(string $name): ?object
    {
        $rows = $this->db->table('items')
            ->select('item_id')
            ->where('name', $name)
            ->where('deleted', 0)
            ->where('item_type', ITEM)
            ->where('is_serialized', 0)
            ->get()->getResult();

        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Confirms that an item can receive saved box barcodes.
     */
    public function is_receiving_box_item(int $item_id): bool
    {
        return $this->db->table('items')
            ->where('item_id', $item_id)
            ->where('deleted', 0)
            ->where('item_type', ITEM)
            ->where('is_serialized', 0)
            ->countAllResults() === 1;
    }

    /**
     * Returns filtered stocked-item suggestions and matches shop extra barcodes once per item.
     */
    public function get_stock_search_suggestions(string $search, array $filters = ['is_deleted' => false, 'search_custom' => false], bool $unique = false, int $limit = 25): array
    {
        $suggestions = [];
        $non_kit     = [ITEM, ITEM_AMOUNT_ENTRY];

        $builder = $this->db->table('items');
        $builder->select($this->get_search_suggestion_format('item_id, name, pack_name'));
        $builder->where('deleted', $filters['is_deleted']);
        $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later
        $builder->where('stock_type', '0'); // Stocked items only
        $builder->like('name', $search);
        $builder->orderBy('name', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
        }

        $builder = $this->db->table('items');
        $builder->select($this->get_search_suggestion_format('item_id, item_number, pack_name'));
        $builder->where('deleted', $filters['is_deleted']);
        $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later
        $builder->where('stock_type', '0'); // Stocked items only
        $builder->like('item_number', $search);
        $builder->orderBy('item_number', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
        }

        if (! $unique) {
            // Search by category
            $builder = $this->db->table('items');
            $builder->select('category');
            $builder->where('deleted', $filters['is_deleted']);
            $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later
            $builder->where('stock_type', '0'); // Stocked items only
            $builder->distinct();
            $builder->like('category', $search);
            $builder->orderBy('category', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $suggestions[] = ['label' => $row->category];
            }

            // Search by supplier
            $builder = $this->db->table('suppliers');
            $builder->select('company_name');
            $builder->like('company_name', $search);

            // Restrict to non deleted companies only if is_deleted is false
            $builder->where('deleted', $filters['is_deleted']);
            $builder->distinct();
            $builder->orderBy('company_name', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $suggestions[] = ['label' => $row->company_name];
            }

            // Search by description
            $builder = $this->db->table('items');
            $builder->select($this->get_search_suggestion_format('item_id, name, pack_name, description'));
            $builder->where('deleted', $filters['is_deleted']);
            $builder->whereIn('item_type', $non_kit); // Standard, exclude kit items since kits will be picked up later
            $builder->where('stock_type', '0'); // Stocked items only
            $builder->like('description', $search);    // TODO: duplicated code, refactor method.
            $builder->orderBy('description', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $entry = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
                if (! array_walk($suggestions, static fn ($value, $label) => $entry['label'] !== $label)) {
                    $suggestions[] = $entry;
                }
            }

            // Search by custom fields
            if ($filters['search_custom'] !== false) {    // TODO: duplicated code.  We should refactor out a method... this can be replaced with `if ($filters['search_custom']`... no need for the double negative
                $builder = $this->db->table('attribute_links');
                $builder->join('attribute_values', 'attribute_links.attribute_id = attribute_values.attribute_id');
                $builder->join('attribute_definitions', 'attribute_definitions.definition_id = attribute_links.definition_id');
                $builder->like('attribute_value', $search);
                $builder->where('definition_type', TEXT);
                $builder->where('stock_type', '0'); // Stocked items only
                $builder->where('deleted', $filters['is_deleted']);

                foreach ($builder->get()->getResult() as $row) {
                    $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
                }
            }
        }

        if (Till_layout::get_layout(config(OSPOS::class)->settings) !== 'restaurant') {
            $this->prepend_extra_barcode_suggestions($suggestions, $search, $filters['is_deleted'], $non_kit, null, true);
        }

        // Only return $limit suggestions
        if (count($suggestions) > $limit) {
            $suggestions = array_slice($suggestions, 0, $limit);
        }

        return array_unique($suggestions, SORT_REGULAR);
    }

    /**
     * Puts matching extra-barcode suggestions first while preserving filters and returning each item only once.
     *
     * @param list<array<string, mixed>> $suggestions
     * @param list<int>                  $item_types
     * @param bool                       $non_serialized Require an un-serialized item.
     * @param bool                       $include_kind   Include the item kind for receiving pickers.
     */
    private function prepend_extra_barcode_suggestions(array &$suggestions, string $search, mixed $is_deleted, array $item_types, ?string $excluded_category, bool $stock_only, bool $non_serialized = false, bool $include_kind = false): void
    {
        $seen    = [];
        $builder = $this->db->table('item_barcodes AS extra')
            ->select('items.item_id, items.name, extra.barcode')
            ->join('items', 'items.item_id = extra.item_id', 'inner')
            ->where('items.deleted', $is_deleted)
            ->whereIn('items.item_type', $item_types)
            ->like('extra.barcode', $search)
            ->orderBy('extra.barcode_id', 'DESC');
        if ($stock_only) {
            $builder->where('items.stock_type', HAS_STOCK);
        }
        if ($non_serialized) {
            $builder->where('items.is_serialized', 0);
        }
        if ($excluded_category !== null && trim($excluded_category) !== '') {
            $builder->where('LOWER(TRIM(' . $this->db->prefixTable('items') . '.category)) <> ' . $this->db->escape(mb_strtolower(trim($excluded_category))), null, false);
        }

        $extra_suggestions = [];

        foreach ($builder->get()->getResult() as $row) {
            $item_id = (int) $row->item_id;
            if (isset($seen[$item_id])) {
                continue;
            }
            $suggestion = [
                'value' => $item_id,
                'label' => (string) $row->name . NAME_SEPARATOR . (string) $row->barcode,
            ];
            if ($include_kind) {
                $suggestion['kind'] = 'item';
            }
            $extra_suggestions[] = $suggestion;
            $seen[$item_id]      = true;
        }

        if ($extra_suggestions !== []) {
            $extra_item_ids = array_fill_keys(array_keys($seen), true);
            $suggestions    = array_merge(
                $extra_suggestions,
                array_values(array_filter($suggestions, static fn (array $suggestion): bool => ! isset($suggestion['value']) || ! is_numeric($suggestion['value']) || ! isset($extra_item_ids[(int) $suggestion['value']]))),
            );
        }
    }

    public function get_kit_search_suggestions(string $search, array $filters = ['is_deleted' => false, 'search_custom' => false], bool $unique = false, int $limit = 25): array
    {
        $suggestions = [];
        $non_kit     = [ITEM, ITEM_AMOUNT_ENTRY];    // TODO: This variable is never used.

        $builder = $this->db->table('items');
        $builder->select('item_id, name');
        $builder->where('deleted', $filters['is_deleted']);
        $builder->where('item_type', ITEM_KIT);
        $builder->like('name', $search);
        $builder->orderBy('name', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $row->name];
        }

        $builder = $this->db->table('items');
        $builder->select('item_id, item_number');
        $builder->where('deleted', $filters['is_deleted']);
        $builder->like('item_number', $search);
        $builder->where('item_type', ITEM_KIT);
        $builder->orderBy('item_number', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $row->item_number];
        }

        if (! $unique) {
            // Search by category
            $builder = $this->db->table('items');
            $builder->select('category');
            $builder->where('deleted', $filters['is_deleted']);
            $builder->where('item_type', ITEM_KIT);
            $builder->distinct();    // TODO: duplicated code, refactor method.
            $builder->like('category', $search);
            $builder->orderBy('category', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $suggestions[] = ['label' => $row->category];
            }

            // Search by supplier
            $builder = $this->db->table('suppliers');
            $builder->select('company_name');
            $builder->like('company_name', $search);

            // Restrict to non deleted companies only if is_deleted is false
            $builder->where('deleted', $filters['is_deleted']);
            $builder->distinct();
            $builder->orderBy('company_name', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $suggestions[] = ['label' => $row->company_name];
            }

            // Search by description
            $builder = $this->db->table('items');
            $builder->select('item_id, name, description');
            $builder->where('deleted', $filters['is_deleted']);
            $builder->where('item_type', ITEM_KIT);
            $builder->like('description', $search);
            $builder->orderBy('description', 'asc');

            foreach ($builder->get()->getResult() as $row) {
                $entry = ['value' => $row->item_id, 'label' => $row->name];
                if (! array_walk($suggestions, static fn ($value, $label) => $entry['label'] !== $label)) {
                    $suggestions[] = $entry;
                }
            }

            // Search in attributes
            if ($filters['search_custom'] !== false) {    // TODO: Duplicate code... same as above... no double negatives
                $builder = $this->db->table('attribute_links');
                $builder->join('attribute_values', 'attribute_links.attribute_id = attribute_values.attribute_id');
                $builder->join('attribute_definitions', 'attribute_definitions.definition_id = attribute_links.definition_id');
                $builder->like('attribute_value', $search);
                $builder->where('definition_type', TEXT);
                $builder->where('stock_type', '0'); // Stocked items only
                $builder->where('deleted', $filters['is_deleted']);

                foreach ($builder->get()->getResult() as $row) {
                    $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
                }
            }
        }

        // Only return $limit suggestions
        if (count($suggestions) > $limit) {
            $suggestions = array_slice($suggestions, 0, $limit);
        }

        return array_unique($suggestions, SORT_REGULAR);
    }

    public function get_low_sell_suggestions(string $search): array
    {
        $suggestions = [];

        $builder = $this->db->table('items');
        $builder->select($this->get_search_suggestion_format('item_id, pack_name'));
        $builder->where('deleted', '0');
        $builder->where('stock_type', '0'); // Stocked items only    // TODO: '0' should be replaced with a constant.
        $builder->like('name', $search);
        $builder->orderBy('name', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->item_id, 'label' => $this->get_search_suggestion_label($row)];
        }

        return $suggestions;
    }

    public function get_category_suggestions(string $search): array
    {
        $suggestions = [];

        $builder = $this->db->table('items');
        $builder->distinct();
        $builder->select('category');
        $builder->like('category', $search);
        $builder->where('deleted', 0);
        $builder->orderBy('category', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['label' => $row->category];
        }

        return $suggestions;
    }

    public function get_location_suggestions(string $search): array
    {
        $suggestions = [];

        $builder = $this->db->table('items');
        $builder->distinct();
        $builder->select('location');
        $builder->like('location', $search);
        $builder->where('deleted', 0);
        $builder->orderBy('location', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['label' => $row->location];
        }

        return $suggestions;
    }

    /**
     * @return false|ResultInterface|string
     */
    public function get_categories(): bool|ResultInterface    // TODO: This function is never called in the code.
    {
        $builder = $this->db->table('items');
        $builder->select('category');
        $builder->where('deleted', 0);
        $builder->distinct();
        $builder->orderBy('category', 'asc');

        return $builder->get();
    }

    /**
     * Returns the distinct, non-empty categories used by non-deleted items in alphabetical order.
     */
    public function get_category_names(): array
    {
        $builder = $this->db->table('items');
        $builder->distinct();
        $builder->select('category');
        $builder->where('deleted', 0);
        $builder->where('category !=', '');
        $builder->orderBy('category', 'asc');

        $categories = array_column($builder->get()->getResultArray(), 'category');

        return array_values(array_filter($categories, static fn (string $category): bool => trim($category) !== ''));
    }

    /**
     * Updates an item's receiving cost, keeping the cost when stock ends at zero or below,
     * using the paid price when starting stock is zero or below, and rounding other averages
     * to the nearest 1,000 LL (halves up, at least 1,000 LL when not zero) when a valid exchange rate is set.
     * If the rate is missing or not positive, it saves the dollar average without LL rounding.
     *
     * This must run before item_quantities is updated so the old stock total is used.
     */
    public function change_cost_price(int $item_id, float $items_received, float $new_price): bool
    {
        $locked_items = $this->lock_items([$item_id]);

        if ($locked_items === false || ! isset($locked_items[$item_id])) {
            return false;
        }

        $old_price = (float) $locked_items[$item_id]->cost_price;
        $table     = $this->db->prefixTable('item_quantities');
        $locations = $this->db->prefixTable('stock_locations');

        try {
            $quantities = $this->db->query(
                'SELECT `quantity` FROM `' . $table . '` WHERE `item_id` = ? AND `location_id` IN (SELECT `location_id` FROM `' . $locations . '` WHERE `deleted` = 0) ORDER BY `location_id` ASC FOR UPDATE',
                [$item_id],
            );

            if ($quantities === false) {
                return false;
            }

            $quantity_total = '0';

            foreach ($quantities->getResult() as $row) {
                $quantity_total = bcadd($quantity_total, (string) $row->quantity, 8);
            }

            $old_total_quantity = (float) $quantity_total;
        } catch (Throwable) {
            return false;
        }

        $total_quantity = $old_total_quantity + $items_received;
        if ($total_quantity <= 0) {
            return true;
        }

        if ($old_total_quantity <= 0) {
            $data = ['cost_price' => $new_price];

            return $this->save_value($data, $item_id);
        }

        $calculation_precision = 8;
        $average_price_scale   = 4;
        $average_total         = bcadd(
            bcmul((string) $items_received, (string) $new_price, $calculation_precision),
            bcmul((string) $old_total_quantity, (string) $old_price, $calculation_precision),
            $calculation_precision,
        );
        $average_price = bcdiv($average_total, (string) $total_quantity, $average_price_scale);
        $rate          = config(OSPOS::class)->settings['lbp_exchange_rate'] ?? null;

        if (! is_numeric($rate) || (float) $rate <= 0) {
            $data = ['cost_price' => $average_price];

            return $this->save_value($data, $item_id);
        }

        // Convert the unrounded total, not $average_price, so a 500 LL boundary is not cut off.
        $average_lbp = bcdiv(bcmul($average_total, (string) (float) $rate, $calculation_precision), (string) $total_quantity, $calculation_precision);
        // Round straight to the nearest 1,000 LL, halves up. Rounding to a whole pound first would turn 91,499.5 into 92,000.
        $rounded_lbp = bccomp($average_lbp, '0', $calculation_precision) > 0
            ? (int) bcmul(bcdiv(bcadd($average_lbp, '500', $calculation_precision), '1000', 0), '1000', 0)
            : 0;
        if (bccomp($average_lbp, '0', $calculation_precision) !== 0 && $rounded_lbp < 1000) {
            $rounded_lbp = 1000;
        }

        $data = ['cost_price' => lbp_to_dollar_string($rounded_lbp, $rate)];

        return $this->save_value($data, $item_id);
    }

    public function update_item_number(int $item_id, string $item_number): bool
    {
        $item_data = ['item_number' => $item_number];

        return $this->save_value($item_data, $item_id);
    }

    public function update_item_name(int $item_id, string $item_name): bool
    {
        $item_data = ['name' => $item_name];

        return $this->save_value($item_data, $item_id);
    }

    public function update_item_description(int $item_id, string $item_description): void    // TODO: this function should probably return the result of update() and add ": bool" to the function signature
    {
        $item_data = ['description' => $item_description];

        $this->save_value($item_data, $item_id);
    }

    /**
     * Determine the item name to use taking into consideration that
     * for a multipack environment then the item name should have the
     * pack appended to it
     */
    public function get_item_name(?string $as_name = null): string
    {
        $config = config(OSPOS::class)->settings;

        if ($as_name === null) {    // TODO: Replace with ternary notation
            $as_name = '';
        } else {
            $as_name = ' AS ' . $as_name;
        }

        if ($config['multi_pack_enabled']) {    // TODO: Replace with ternary notation
            $item_name = "concat(items.name,'" . NAME_SEPARATOR . '\', items.pack_name)' . $as_name;
        } else {
            $item_name = 'items.name' . $as_name;
        }

        return $item_name;
    }
}
