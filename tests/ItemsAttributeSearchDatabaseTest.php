<?php

namespace Tests;

use App\Models\Attribute;
use App\Models\Item;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use Throwable;

/**
 * Covers the Items attributes filter and its count.
 *
 * @internal
 */
final class ItemsAttributeSearchDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saved_settings     = [];
    private string $prefix            = '';
    private int $location_id          = -1;

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');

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
        $this->prefix = 'Attribute filter ' . bin2hex(random_bytes(5));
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

    /**
     * Checks attribute matches and their counts with both till layouts.
     */
    public function testAttributesFilterAndCountMatchForBothTillLayouts(): void
    {
        $definition_ids = [
            'text'    => $this->createDefinition(TEXT),
            'date'    => $this->createDefinition(DATE),
            'decimal' => $this->createDefinition(DECIMAL),
        ];
        $long_value  = str_repeat('L', 200);
        $text_values = [
            'red'         => 'red',
            'dark_red'    => 'dark red',
            'oneil'       => "O'Neil",
            'quotes'      => 'say "hi"',
            'percent'     => '50% off',
            'plain_fifty' => '50 off',
            'underscore'  => 'a_b',
            'capital_x'   => 'aXb',
            'backslash'   => 'back\\slash',
            'exclamation' => 'wow!',
            'arabic'      => 'أحمر غامق',
            'long'        => $long_value,
        ];
        $item_ids = [];

        foreach ($text_values as $key => $value) {
            $item_ids[$key] = $this->createItem(' ' . $key);
            $this->addMovement($item_ids[$key]);
            $this->addAttributeValue($definition_ids['text'], $item_ids[$key], ['attribute_value' => $value]);
        }

        // A second matching value on this item still produces one list row and one count.
        $this->addAttributeValue($definition_ids['text'], $item_ids['red'], ['attribute_value' => 'bright red']);

        $item_ids['date'] = $this->createItem(' date');
        $this->addMovement($item_ids['date']);
        $this->addAttributeValue($definition_ids['date'], $item_ids['date'], ['attribute_date' => '2026-05-11']);

        $item_ids['decimal'] = $this->createItem(' decimal');
        $this->addMovement($item_ids['decimal']);
        $this->addAttributeValue($definition_ids['decimal'], $item_ids['decimal'], ['attribute_decimal' => '731.250']);

        $item_ids['fallback'] = $this->createItem(' fallback name');
        $this->addMovement($item_ids['fallback']);

        $date_search = $this->database->query(
            'SELECT DATE_FORMAT(?, ?) AS formatted_date',
            ['2026-05-11', dateformat_mysql()],
        )->getRow('formatted_date');
        $searches   = [
            'red'         => [$item_ids['red'], $item_ids['dark_red']],
            'dark red'    => [$item_ids['dark_red']],
            "O'Neil"      => [$item_ids['oneil']],
            'say "hi"'    => [$item_ids['quotes']],
            '%'           => [$item_ids['percent']],
            '50%'         => [$item_ids['percent']],
            'a_b'         => [$item_ids['underscore']],
            '\\'          => [$item_ids['backslash']],
            '!'           => [$item_ids['exclamation']],
            'أحمر'        => [$item_ids['arabic']],
            '731.25'      => [$item_ids['decimal']],
            'zzz'         => [],
            "'red'"       => [],
        ];
        $searches[$long_value]            = [$item_ids['long']];
        $searches[$long_value . 'x']      = [];
        $searches[(string) $date_search] = [$item_ids['date']];

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            foreach ($searches as $search => $expected) {
                $filters = $this->filters(array_values($definition_ids));
                $this->assertSame($expected, $this->resultIds($search, $filters), 'attributes filter ' . $search . ' in ' . $layout);
                $this->assertSame(count($expected), (int) $this->items()->get_found_rows($search, $filters), 'attributes count ' . $search . ' in ' . $layout);
            }

            $filters = $this->filters(array_values($definition_ids));
            $this->assertSame([$item_ids['red']], $this->resultIds('red', $filters, 1), 'attributes filter page in ' . $layout);
            $this->assertSame(2, (int) $this->items()->get_found_rows('red', $filters), 'attributes count page in ' . $layout);

            $all_ids = array_values($item_ids);
            $filters = $this->filters(array_values($definition_ids));
            $this->assertSame($all_ids, $this->resultIds('', $filters), 'attributes filter empty word in ' . $layout);
            $this->assertSame(count($all_ids), (int) $this->items()->get_found_rows('', $filters), 'attributes count empty word in ' . $layout);

            $filters = $this->filters([]);
            $this->assertSame([$item_ids['fallback']], $this->resultIds('fallback', $filters), 'attributes filter without definitions in ' . $layout);
            $this->assertSame(1, (int) $this->items()->get_found_rows('fallback', $filters), 'attributes count without definitions in ' . $layout);
        }
    }

    private function createDefinition(string $type): int
    {
        $this->database->table('attribute_definitions')->insert([
            'definition_name'  => $this->prefix . ' ' . $type,
            'definition_type'  => $type,
            'definition_flags' => Attribute::SHOW_IN_ITEMS,
            'deleted'          => 0,
        ]);

        return (int) $this->database->insertID();
    }

    private function addAttributeValue(int $definition_id, int $item_id, array $value): void
    {
        $this->database->table('attribute_values')->insert($value);
        $attribute_id = (int) $this->database->insertID();
        $this->database->table('attribute_links')->insert([
            'attribute_id'  => $attribute_id,
            'definition_id' => $definition_id,
            'item_id'       => $item_id,
            'sale_id'       => null,
            'receiving_id'  => null,
        ]);
    }

    private function createItem(string $suffix): int
    {
        $this->database->table('items')->insert([
            'name'                  => $this->prefix . $suffix,
            'category'              => $this->prefix . ' Category',
            'supplier_id'           => null,
            'item_number'           => 'IA' . bin2hex(random_bytes(5)),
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
        ]);

        return (int) $this->database->insertID();
    }

    private function addMovement(int $item_id): void
    {
        $employee_id = $this->database->table('employees')->select('person_id')->orderBy('person_id')->get()->getRow('person_id');
        $this->assertNotNull($employee_id);
        $this->database->table('inventory')->insert([
            'trans_date'      => '2026-05-11 12:00:00',
            'trans_items'     => $item_id,
            'trans_user'      => $employee_id,
            'trans_location'  => max(0, $this->location_id),
            'trans_comment'   => $this->prefix,
            'trans_inventory' => 1,
        ]);
    }

    private function filters(array $definition_ids): array
    {
        return [
            'stock_location_id' => NEW_ENTRY,
            'start_date'        => '2026-05-11',
            'end_date'          => '2026-05-11',
            'definition_ids'    => $definition_ids,
            'search_custom'     => true,
            'is_deleted'        => false,
            'empty_upc'         => false,
            'low_inventory'     => false,
            'is_serialized'     => false,
            'no_description'    => false,
            'temporary'         => false,
        ];
    }

    private function resultIds(string $search, array $filters, int $rows = 0): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['item_id'],
            $this->items()->search($search, $filters, $rows, 0, 'items.item_id', 'asc')->getResultArray(),
        );
    }

    private function items(): Item
    {
        return new Item();
    }
}
