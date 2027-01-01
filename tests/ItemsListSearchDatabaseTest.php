<?php

namespace Tests;

use App\Models\Item;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use Throwable;

/**
 * Covers Items list date filtering, stable paging, filters, and query shape.
 *
 * @internal
 */
final class ItemsListSearchDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saved_settings     = [];
    private string $prefix            = '';
    private int $location_id          = -1;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->assertTrue($this->database->transBegin());
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'date_or_time_format' => '',
            'till_layout'         => 'shop',
        ]);
        $this->prefix = 'Items list ' . bin2hex(random_bytes(5));
        $location     = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($location !== null) {
            $this->location_id = (int) $location->location_id;
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->database !== null) {
                $this->database->transRollback();
            }
        } finally {
            if ($this->saved_settings !== []) {
                config(OSPOS::class)->settings = $this->saved_settings;
            }
            $this->database = null;
            parent::tearDown();
        }
    }

    public function testDateFilterIncludesRangeBoundariesAndListsItemsOnceForBothDateFormats(): void
    {
        $ids = [
            'start'     => $this->createItem(' Start'),
            'end'       => $this->createItem(' End'),
            'before'    => $this->createItem(' Before'),
            'after'     => $this->createItem(' After'),
            'outside'   => $this->createItem(' Outside both'),
            'multiple'  => $this->createItem(' Several inside'),
            'none'      => $this->createItem(' No movement'),
            'newer'     => $this->createItem(' Inside and newer'),
            'noon'      => $this->createItem(' Noon'),
            'past_noon' => $this->createItem(' Just past noon'),
        ];
        $this->addMovement($ids['start'], '2026-05-10 00:00:00');
        $this->addMovement($ids['end'], '2026-05-12 23:59:59');
        $this->addMovement($ids['before'], '2026-05-09 23:59:59');
        $this->addMovement($ids['after'], '2026-05-13 00:00:00');
        $this->addMovement($ids['outside'], '2026-05-09 22:00:00');
        $this->addMovement($ids['outside'], '2026-05-13 02:00:00');
        $this->addMovement($ids['multiple'], '2026-05-10 10:00:00');
        $this->addMovement($ids['multiple'], '2026-05-11 10:00:00');
        $this->addMovement($ids['multiple'], '2026-05-12 20:00:00');
        $this->addMovement($ids['newer'], '2026-05-11 12:00:00');
        $this->addMovement($ids['newer'], '2026-05-20 12:00:00');
        $this->addMovement($ids['noon'], '2026-05-12 12:00:00');
        $this->addMovement($ids['past_noon'], '2026-05-12 12:00:01');

        $expected                                             = [$ids['start'], $ids['end'], $ids['multiple'], $ids['newer'], $ids['noon'], $ids['past_noon']];
        config(OSPOS::class)->settings['date_or_time_format'] = '';
        $filters                                              = $this->filters('2026-05-10', '2026-05-12');
        $this->assertSame($expected, $this->resultIds($filters));
        $this->assertSame(count($expected), (int) $this->items()->get_found_rows($this->prefix, $filters));

        // A page opened before the time setting was turned off still sends times: whole days count.
        $filters = $this->filters('2026-05-10 12:00:00', '2026-05-12 12:00:00');
        $this->assertSame($expected, $this->resultIds($filters));
        $this->assertSame(count($expected), (int) $this->items()->get_found_rows($this->prefix, $filters));

        config(OSPOS::class)->settings['date_or_time_format'] = 'Y-m-d H:i:s';
        $filters                                              = $this->filters(rawurlencode('2026-05-10 00:00:00'), rawurlencode('2026-05-12 23:59:59'));
        $this->assertSame($expected, $this->resultIds($filters));
        $this->assertSame(count($expected), (int) $this->items()->get_found_rows($this->prefix, $filters));

        // The hours count: 10 May 10:00 to 12 May 12:00, both included.
        $expected = [$ids['multiple'], $ids['newer'], $ids['noon']];
        $filters  = $this->filters(rawurlencode('2026-05-10 10:00:00'), rawurlencode('2026-05-12 12:00:00'));
        $this->assertSame($expected, $this->resultIds($filters));
        $this->assertSame(count($expected), (int) $this->items()->get_found_rows($this->prefix, $filters));
    }

    public function testEqualSortValuesKeepItemIdOrderAcrossPagesAndDirections(): void
    {
        $ids = [];

        for ($index = 0; $index < 60; $index++) {
            $item_id = $this->createItem(' Equal', ['category' => $this->prefix . ' Category']);
            $this->addMovement($item_id, '2026-05-11 12:00:00');
            $ids[] = $item_id;
        }

        foreach (['items.name', 'items.category'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $actual = [];

                foreach ([0, 25, 50] as $offset) {
                    $actual = array_merge($actual, $this->resultIds($this->filters('2026-05-11', '2026-05-11'), 25, $offset, $sort, $direction));
                }
                $this->assertSame($ids, $actual, $sort . ' ' . $direction);
                $this->assertSame(60, (int) $this->items()->get_found_rows($this->prefix, $this->filters('2026-05-11', '2026-05-11')));
            }
        }
    }

    public function testExistingFiltersAndStockLocationStillSelectOnlyTheirItem(): void
    {
        $filter_items = [
            'empty_upc'      => $this->createItem(' Empty UPC', ['item_number' => null]),
            'is_deleted'     => $this->createItem(' Deleted', ['deleted' => 1]),
            'temporary'      => $this->createItem(' Temporary', ['item_type' => ITEM_TEMP]),
            'is_serialized'  => $this->createItem(' Serialized', ['is_serialized' => 1]),
            'no_description' => $this->createItem(' No description', ['description' => '']),
            'stock'          => $this->createItem(' Second location'),
        ];

        foreach ($filter_items as $item_id) {
            $this->addMovement($item_id, '2026-05-11 12:00:00');
        }

        $this->database->table('stock_locations')->insert(['location_name' => $this->prefix, 'deleted' => 0]);
        $second_location = (int) $this->database->insertID();
        $this->database->table('item_quantities')->insert(['item_id' => $filter_items['stock'], 'location_id' => $second_location, 'quantity' => 3]);

        foreach (['empty_upc', 'is_deleted', 'temporary', 'is_serialized', 'no_description'] as $filter) {
            $filters          = $this->filters('2026-05-11', '2026-05-11');
            $filters[$filter] = true;
            $this->assertSame([$filter_items[$filter]], $this->resultIds($filters), $filter);
        }
        $filters                      = $this->filters('2026-05-11', '2026-05-11');
        $filters['stock_location_id'] = $second_location;
        $this->assertSame([$filter_items['stock']], $this->resultIds($filters), 'stock_location_id');
    }

    /**
     * Compares stock with reorder levels and checks paging in both till layouts.
     */
    public function testLowInventoryUsesLocationQuantityAndReorderLevelInBothTillLayouts(): void
    {
        if ($this->location_id < 0) {
            $this->database->table('stock_locations')->insert(['location_name' => $this->prefix, 'deleted' => 0]);
            $this->location_id = (int) $this->database->insertID();
        }

        $ids = [
            'below'             => $this->createItem(' Below', ['stock_type' => HAS_STOCK, 'reorder_level' => 5]),
            'equal'             => $this->createItem(' Equal', ['stock_type' => HAS_STOCK, 'reorder_level' => 5]),
            'above'             => $this->createItem(' Above', ['stock_type' => HAS_STOCK, 'reorder_level' => 5]),
            'zero_equal'        => $this->createItem(' Zero equal', ['stock_type' => HAS_STOCK, 'reorder_level' => 0]),
            'zero_above'        => $this->createItem(' Zero above', ['stock_type' => HAS_STOCK, 'reorder_level' => 0]),
            'deleted_below'     => $this->createItem(' Deleted below', ['stock_type' => HAS_STOCK, 'reorder_level' => 5, 'deleted' => 1]),
            'untracked_zero'    => $this->createItem(' Untracked zero', ['stock_type' => HAS_NO_STOCK, 'reorder_level' => 0]),
            'untracked_below'   => $this->createItem(' Untracked below', ['stock_type' => HAS_NO_STOCK, 'reorder_level' => 5]),
            'deleted_untracked' => $this->createItem(' Deleted untracked', ['stock_type' => HAS_NO_STOCK, 'reorder_level' => 5, 'deleted' => 1]),
        ];
        $quantities = [
            'below'             => 2,
            'equal'             => 5,
            'above'             => 6,
            'zero_equal'        => 0,
            'zero_above'        => 1,
            'deleted_below'     => 2,
            'untracked_zero'    => 0,
            'untracked_below'   => 2,
            'deleted_untracked' => 2,
        ];

        foreach ($ids as $key => $item_id) {
            $this->database->table('item_quantities')->insert([
                'item_id'     => $item_id,
                'location_id' => $this->location_id,
                'quantity'    => $quantities[$key],
            ]);
            $this->addMovement($item_id, '2026-05-11 12:00:00');
        }

        $expected = [$ids['below'], $ids['equal'], $ids['zero_equal']];

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $filters                                      = $this->filters('2026-05-11', '2026-05-11');
            $filters['stock_location_id']                 = $this->location_id;
            $filters['low_inventory']                     = true;

            $this->assertSame($expected, $this->resultIds($filters), $layout . ' low inventory list');
            $this->assertSame(count($expected), (int) $this->items()->get_found_rows($this->prefix, $filters), $layout . ' low inventory count');
            $this->assertSame([$ids['below'], $ids['equal']], $this->resultIds($filters, 2, 0), $layout . ' first page');
            $this->assertSame([$ids['zero_equal']], $this->resultIds($filters, 2, 2), $layout . ' second page');

            $deleted_filters               = $filters;
            $deleted_filters['is_deleted'] = true;
            $this->assertSame([$ids['deleted_below']], $this->resultIds($deleted_filters), $layout . ' deleted low inventory');
            $this->assertSame(1, (int) $this->items()->get_found_rows($this->prefix, $deleted_filters), $layout . ' deleted count');

            $all_filters                      = $this->filters('2026-05-11', '2026-05-11');
            $all_filters['stock_location_id'] = $this->location_id;
            $expected_all                     = array_values(array_diff($ids, [$ids['deleted_below'], $ids['deleted_untracked']]));
            $this->assertSame($expected_all, $this->resultIds($all_filters), $layout . ' all non-deleted items');
        }
    }

    public function testListAndCountQueriesDoNotJoinInventoryAndItemIdCanSortDescending(): void
    {
        $first = $this->createItem(' Query A');
        $last  = $this->createItem(' Query B');
        $this->addMovement($first, '2026-05-11 12:00:00');
        $this->addMovement($last, '2026-05-11 12:00:00');
        $filters = $this->filters('2026-05-11', '2026-05-11');

        $this->items()->search($this->prefix, $filters)->getResult();
        $this->assertDoesNotMatchRegularExpression('/\bJOIN\s+`?\w*inventory\b/i', (string) $this->database->getLastQuery());
        $this->items()->get_found_rows($this->prefix, $filters);
        $this->assertDoesNotMatchRegularExpression('/\bJOIN\s+`?\w*inventory\b/i', (string) $this->database->getLastQuery());
        $this->assertSame([$last, $first], $this->resultIds($filters, 0, 0, 'items.item_id', 'desc'));
    }

    private function createItem(string $suffix, array $overrides = []): int
    {
        $this->database->table('items')->insert(array_merge([
            'name'                  => $this->prefix . $suffix,
            'category'              => $this->prefix . ' Category',
            'supplier_id'           => null,
            'item_number'           => 'IL' . bin2hex(random_bytes(5)),
            'description'           => $this->prefix . ' description',
            'cost_price'            => '1.00',
            'unit_price'            => '2.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_NO_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'Each',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ], $overrides));

        return (int) $this->database->insertID();
    }

    private function addMovement(int $item_id, string $date): void
    {
        $this->database->table('inventory')->insert([
            'trans_date'      => $date,
            'trans_items'     => $item_id,
            'trans_user'      => $this->database->table('employees')->select('person_id')->orderBy('person_id')->get()->getRow('person_id'),
            'trans_location'  => max(0, $this->location_id),
            'trans_comment'   => $this->prefix,
            'trans_inventory' => 1,
        ]);
    }

    private function filters(string $start, string $end): array
    {
        return [
            'stock_location_id' => NEW_ENTRY,
            'start_date'        => $start,
            'end_date'          => $end,
            'definition_ids'    => [],
            'search_custom'     => false,
            'is_deleted'        => false,
            'empty_upc'         => false,
            'low_inventory'     => false,
            'is_serialized'     => false,
            'no_description'    => false,
            'temporary'         => false,
        ];
    }

    private function resultIds(array $filters, int $rows = 0, int $offset = 0, string $sort = 'items.item_id', string $order = 'asc'): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['item_id'],
            $this->items()->search($this->prefix, $filters, $rows, $offset, $sort, $order)->getResultArray(),
        );
    }

    private function items(): Item
    {
        return new Item();
    }
}
