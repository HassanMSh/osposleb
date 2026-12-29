<?php

namespace Tests;

use App\Controllers\Items;
use App\Database\Migrations\Migration_item_dates;
use App\Database\Migrations\Migration_item_quick_categories;
use App\Libraries\Sale_lib;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212010000_item_dates.php';
require_once APPPATH . 'Database/Migrations/20261212010001_item_quick_categories.php';

/**
 * Covers item dates and quick categories through saves, imports, queries, and the till view.
 *
 * @internal
 */
final class ItemDatesQuickCategoriesDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $fixture_item_ids   = [];
    private array $saved_settings     = [];

    /**
     * Connects to the test database, applies both migrations, and sets the shop date format.
     */
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->migrationDates()->up();
        $this->migrationQuickCategories()->up();
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_merge($this->saved_settings, [
            'dateformat'  => 'd/m/Y',
            'till_layout' => 'shop',
        ]);
    }

    /**
     * Removes fixture rows and restores the app settings after each database test.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->migrationDates()->up();
            $this->migrationQuickCategories()->up();
            $this->removeFixtures();
        }

        if ($this->saved_settings !== []) {
            config(OSPOS::class)->settings = $this->saved_settings;
        }

        $_POST  = [];
        $_FILES = [];
        session()->remove(['person_id', 'sales_cart']);
        $this->database         = null;
        $this->fixture_item_ids = [];
        parent::tearDown();
    }

    /**
     * Adds each column once, rolls them back, and can apply both migrations again.
     */
    public function testMigrationsCanRollBackAndRunAgain(): void
    {
        $has_item_data = $this->database->table('items')
            ->groupStart()
            ->where('creation_date IS NOT NULL')
            ->orWhere('expiry_date IS NOT NULL')
            ->orWhere('reminder_date IS NOT NULL')
            ->orWhere('show_in_quick_categories', 1)
            ->groupEnd()
            ->countAllResults();

        if ($has_item_data > 0) {
            $this->markTestSkipped('Rolling back would remove existing item dates or quick-category choices.');
        }

        $this->migrationQuickCategories()->down();
        $this->migrationDates()->down();
        $this->database->resetDataCache();

        foreach (['creation_date', 'expiry_date', 'reminder_date', 'show_in_quick_categories'] as $column) {
            $this->assertFalse($this->database->fieldExists($column, 'items'));
        }

        $this->migrationDates()->up();
        $this->migrationQuickCategories()->up();
        $this->database->resetDataCache();

        foreach (['creation_date', 'expiry_date', 'reminder_date', 'show_in_quick_categories'] as $column) {
            $this->assertTrue($this->database->fieldExists($column, 'items'));
        }
    }

    /**
     * Saves configured-format dates, clears them, and rejects a rolled-over calendar date before changing the item.
     */
    public function testPostSaveWritesClearsAndRejectsInvalidDates(): void
    {
        $item_id = $this->createItem('Date save fixture', 'Test', [
            'creation_date'            => null,
            'expiry_date'              => null,
            'reminder_date'            => null,
            'show_in_quick_categories' => 0,
        ]);

        $saved = $this->saveItem($item_id, [
            'name'                     => 'Saved date fixture',
            'creation_date'            => '09/12/2026',
            'expiry_date'              => '31/12/2026',
            'reminder_date'            => '20/12/2026',
            'show_in_quick_categories' => '1',
        ]);

        $this->assertTrue($saved['success']);
        $row = $this->itemRow($item_id);
        $this->assertSame('2026-12-09', $row['creation_date']);
        $this->assertSame('2026-12-31', $row['expiry_date']);
        $this->assertSame('2026-12-20', $row['reminder_date']);
        $this->assertSame('1', (string) $row['show_in_quick_categories']);
        $form_html = view('items/shop_fields', [
            'item_info' => (object) $row,
            'config'    => config(OSPOS::class)->settings,
        ]);
        $this->assertMatchesRegularExpression('/value="09\/12\/2026"[^>]*id="creation_date"/', $form_html);
        $this->assertMatchesRegularExpression('/value="31\/12\/2026"[^>]*id="expiry_date"/', $form_html);
        $this->assertMatchesRegularExpression('/<label(?=[^>]*for="show_in_quick_categories")(?=[^>]*class="control-label col-xs-3")[^>]*>/', $form_html);
        $this->assertStringContainsString('<div class="col-xs-1">', $form_html);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="show_in_quick_categories")(?=[^>]*id="show_in_quick_categories")(?=[^>]*value="1")(?=[^>]*checked="checked")[^>]*>/', $form_html);

        $cleared = $this->saveItem($item_id, [
            'name'          => 'Saved date fixture',
            'creation_date' => '',
            'expiry_date'   => '',
            'reminder_date' => '',
        ]);
        $this->assertTrue($cleared['success']);
        $row = $this->itemRow($item_id);
        $this->assertNull($row['creation_date']);
        $this->assertNull($row['expiry_date']);
        $this->assertNull($row['reminder_date']);
        $this->assertSame('0', (string) $row['show_in_quick_categories']);

        $invalid = $this->saveItem($item_id, [
            'name'        => 'Must stay unchanged',
            'expiry_date' => '31/02/2026',
        ]);
        $this->assertFalse($invalid['success']);
        $this->assertStringContainsString(lang('Items.expiry_date'), $invalid['message']);
        $this->assertSame('Saved date fixture', $this->itemRow($item_id)['name']);
    }

    /**
     * Rejects non-string dates and leaves shop fields untouched when a restaurant item form is saved.
     */
    public function testPostSaveRejectsNonStringDatesAndPreservesRestaurantValues(): void
    {
        $item_id = $this->createItem('Restaurant fixture', 'Test', [
            'creation_date'            => '2026-11-01',
            'expiry_date'              => '2026-12-01',
            'reminder_date'            => '2026-11-20',
            'show_in_quick_categories' => 1,
        ]);

        $invalid = $this->saveItem($item_id, ['creation_date' => ['09/12/2026']]);
        $this->assertFalse($invalid['success']);
        $this->assertStringContainsString(lang('Items.creation_date'), $invalid['message']);
        $this->assertSame('2026-11-01', $this->itemRow($item_id)['creation_date']);

        $saved = $this->saveItem($item_id, ['name' => 'Restaurant updated'], 'restaurant');
        $this->assertTrue($saved['success']);
        $row = $this->itemRow($item_id);
        $this->assertSame('2026-11-01', $row['creation_date']);
        $this->assertSame('2026-12-01', $row['expiry_date']);
        $this->assertSame('2026-11-20', $row['reminder_date']);
        $this->assertSame('1', (string) $row['show_in_quick_categories']);
    }

    /**
     * Leaves all optional date boxes empty for a new item until the operator chooses a date.
     */
    public function testNewItemDateFieldsStartBlank(): void
    {
        $html = view('items/shop_fields', [
            'item_info' => (object) [
                'creation_date'            => null,
                'expiry_date'              => null,
                'reminder_date'            => null,
                'show_in_quick_categories' => 0,
            ],
            'config' => config(OSPOS::class)->settings,
        ]);

        foreach (['creation_date', 'expiry_date', 'reminder_date'] as $field) {
            $this->assertMatchesRegularExpression('/<input(?=[^>]*id="' . $field . '")(?=[^>]*value="")/s', $html);
        }
    }

    /**
     * Returns only selected active standard items and adds one more cart unit on the second tap.
     */
    public function testQuickCategoriesShowSelectedItemsAndRepeatedTapAddsAnother(): void
    {
        $selected_id   = $this->createItem('Quick Soda', 'Drinks', ['show_in_quick_categories' => 1]);
        $uncategorized = $this->createItem('Quick Bread', '', ['show_in_quick_categories' => 1]);
        $unticked_id   = $this->createItem('Hidden Tea', 'Drinks');
        $deleted_id    = $this->createItem('Deleted Snack', 'Snacks', ['show_in_quick_categories' => 1, 'deleted' => 1]);
        $kit_id        = $this->createItem('Quick Kit', 'Snacks', ['show_in_quick_categories' => 1, 'item_type' => ITEM_KIT]);
        $temporary_id  = $this->createItem('Temporary Quick', 'Snacks', ['show_in_quick_categories' => 1, 'item_type' => ITEM_TEMP]);

        $items = model(Item::class)->get_restaurant_menu_items(true);
        $ids   = array_map('intval', array_column($items, 'item_id'));
        $this->assertContains($selected_id, $ids);
        $this->assertContains($uncategorized, $ids);
        $this->assertNotContains($unticked_id, $ids);
        $this->assertNotContains($deleted_id, $ids);
        $this->assertNotContains($kit_id, $ids);
        $this->assertNotContains($temporary_id, $ids);

        $fixture_items = array_values(array_filter($items, static fn (array $item): bool => in_array((int) $item['item_id'], [$selected_id, $uncategorized], true)));
        $html          = view('sales/quick_categories', ['quick_category_items' => $fixture_items, 'config' => config(OSPOS::class)->settings]);
        $this->assertStringContainsString(lang('Sales.uncategorized'), $html);
        $this->assertStringContainsString('class="btn btn-default quick-category-item"', $html);
        $this->assertStringContainsString('Quick Soda', $html);

        $location_id = (int) $this->database->table('stock_locations')->select('location_id')->get()->getRow('location_id');
        $sale_lib    = new Sale_lib();
        $sale_lib->set_cart([]);
        $item_id  = (string) $selected_id;
        $discount = '0';
        $this->assertTrue($sale_lib->add_item($item_id, $location_id, '1', $discount));
        $this->assertTrue($sale_lib->add_item($item_id, $location_id, '1', $discount));
        $this->assertCount(1, $sale_lib->get_cart());
        $this->assertSame(2.0, (float) array_values($sale_lib->get_cart())[0]['quantity']);
    }

    /**
     * Keeps dates and quick-category choices through bulk edits and CSV updates.
     */
    public function testBulkEditAndCsvImportKeepShopOnlyValues(): void
    {
        $item_id = $this->createItem('Partial update fixture', 'Before', [
            'creation_date'            => '2026-10-01',
            'expiry_date'              => '2026-12-01',
            'reminder_date'            => '2026-11-01',
            'show_in_quick_categories' => 1,
        ]);

        $post       = ['item_ids' => (string) $item_id, 'category' => 'Bulk updated', 'tax_names' => [], 'tax_percents' => []];
        $_POST      = $post;
        $controller = $this->makeItemsController($post);
        ob_start();
        $controller->postBulkUpdate();
        $bulk_response = json_decode((string) ob_get_clean(), true);
        $this->assertTrue($bulk_response['success']);
        $this->assertSame('2026-10-01', $this->itemRow($item_id)['creation_date']);
        $this->assertSame('1', (string) $this->itemRow($item_id)['show_in_quick_categories']);

        $allowed_locations = (new Stock_location())->get_allowed_locations();
        $header            = ['Id', 'Barcode', 'Item Name', 'Category', 'Supplier ID', 'Cost Price', 'Unit Price', 'Tax 1 Name', 'Tax 1 Percent', 'Tax 2 Name', 'Tax 2 Percent', 'Reorder Level', 'Description', 'Allow Alt Description', 'Item has Serial Number', 'Image', 'HSN'];
        $row               = [$item_id, '', 'CSV updated item', 'CSV updated', '', '0', '2', '', '', '', '', '0', 'Updated from CSV', '0', '0', '', ''];

        foreach ($allowed_locations as $location_name) {
            $header[] = 'location_' . $location_name;
            $row[]    = '0';
        }

        $csv_stream = fopen('php://temp', 'r+b');
        fputcsv($csv_stream, $header);
        fputcsv($csv_stream, $row);
        rewind($csv_stream);
        $csv_content = stream_get_contents($csv_stream);
        fclose($csv_stream);
        $csv_path = tempnam(sys_get_temp_dir(), 'ospos-item-dates-');
        file_put_contents($csv_path, $csv_content);
        $old_files           = $_FILES;
        $_FILES['file_path'] = [
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'items.csv',
            'tmp_name' => $csv_path,
            'type'     => 'text/csv',
            'size'     => filesize($csv_path),
        ];

        try {
            $csv_controller = $this->makeItemsController([]);
            ob_start();
            $csv_controller->postImportCsvFile();
            $csv_response = json_decode((string) ob_get_clean(), true);
        } finally {
            $_FILES = $old_files;
            unlink($csv_path);
        }

        $this->assertTrue($csv_response['success']);
        $row = $this->itemRow($item_id);
        $this->assertSame('CSV updated', $row['category']);
        $this->assertSame('2026-10-01', $row['creation_date']);
        $this->assertSame('2026-12-01', $row['expiry_date']);
        $this->assertSame('2026-11-01', $row['reminder_date']);
        $this->assertSame('1', (string) $row['show_in_quick_categories']);
    }

    /**
     * Shows that the restaurant register output has none of the new shop controls or notices.
     */
    public function testRestaurantRegisterHasNoShopCategoryWindowOrExpiryNotice(): void
    {
        $data = [
            'user_info'                      => (object) ['person_id' => 1, 'first_name' => 'Test', 'last_name' => 'User'],
            'allowed_modules'                => [],
            'controller_name'                => 'sales',
            'modes'                          => ['sale' => 'Sale'],
            'mode'                           => 'sale',
            'empty_tables'                   => [],
            'selected_table'                 => '',
            'stock_locations'                => [],
            'stock_location'                 => '',
            'cart'                           => [],
            'items_module_allowed'           => false,
            'change_price'                   => false,
            'item_count'                     => 0,
            'total_units'                    => 0,
            'subtotal'                       => 0,
            'taxes'                          => [],
            'lbp_totals'                     => ['lines' => []],
            'lbp_rate'                       => (string) (config(OSPOS::class)->settings['lbp_exchange_rate'] ?? '0'),
            'lbp_total'                      => 0,
            'lbp_amount_due'                 => 0,
            'total'                          => 0,
            'payments_total'                 => 0,
            'amount_due'                     => 0,
            'payments_cover_total'           => false,
            'pos_mode'                       => true,
            'payments'                       => [],
            'mode_label'                     => 'Sale',
            'comment'                        => '',
            'print_after_sale'               => false,
            'invoice_number'                 => '',
            'cash_mode'                      => 0,
            'non_cash_total'                 => 0,
            'cash_amount_due'                => 0,
            'restaurant_menu_items'          => [],
            'quick_category_items'           => [],
            'sale_discount_share_total'      => '0.00',
            'sale_discount_dollar_total'     => '0.00',
            'sale_discount_lbp_reduction'    => 0,
            'sale_discount_before_total'     => '0.00',
            'sale_discount_before_lbp_total' => 0,
            'give_discount'                  => false,
            'payment_options'                => [],
            'selected_payment_type'          => '',
            'sale_discount_value'            => null,
            'sale_discount_type'             => null,
            'quick_boxes'                    => [['offer_id' => 14, 'offer_number' => 'REGISTER-BOX', 'box_kind' => 'olba', 'quantity' => '6', 'name' => 'Register box', 'till_price' => ['price' => '1.00', 'price_lbp' => 90000]]],
            'warning'                        => 'Existing restaurant warning',
            'restaurant_target_line'         => null,
            'config'                         => array_merge(config(OSPOS::class)->settings, ['till_layout' => 'restaurant']),
        ];

        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);
        $html = view('sales/register', $data);

        $this->assertStringNotContainsString('quick_categories_button', $html);
        $this->assertStringNotContainsString('quick_categories_modal', $html);
        $this->assertStringNotContainsString('item_expired', $html);
        $this->assertStringContainsString('class="alert alert-dismissible alert-warning"', $html);
        $this->assertStringNotContainsString('shop-register-warning', $html);
        $this->assertStringNotContainsString('REGISTER-BOX', $html);

        $data['config']['till_layout'] = 'shop';
        $this->assertStringContainsString('value="REGISTER-BOX"', view('sales/register', $data));
        service('renderer')->resetData();
    }

    private function saveItem(int $item_id, array $overrides, string $layout = 'shop'): array
    {
        $post       = array_merge($this->itemSavePost(), $overrides);
        $controller = $this->makeItemsController($post, $layout);

        ob_start();
        $controller->postSave($item_id);

        return json_decode((string) ob_get_clean(), true);
    }

    private function makeItemsController(array $post, string $layout = 'shop'): Items
    {
        $request = new IncomingRequest(new App(), new URI('/items/save'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 1]);
        $controller = (new ReflectionClass(Items::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'attribute', new Attribute());
        $this->setProperty($controller, 'inventory', new Inventory());
        $this->setProperty($controller, 'item', new Item());
        $this->setProperty($controller, 'item_quantity', new Item_quantity());
        $this->setProperty($controller, 'item_taxes', new Item_taxes());
        $this->setProperty($controller, 'stock_location', new Stock_location());
        $this->setProperty($controller, 'supplier', new Supplier());
        $this->setProperty($controller, 'config', array_merge(config(OSPOS::class)->settings, [
            'barcode_generate_if_empty' => '0',
            'currency_decimals'         => '2',
            'lbp_exchange_rate'         => '90000',
            'till_layout'               => $layout,
            'use_destination_based_tax' => false,
        ]));

        return $controller;
    }

    private function itemSavePost(): array
    {
        $post = [
            'name'                 => 'Item save fixture',
            'description'          => '',
            'category'             => 'Test',
            'item_type'            => (string) ITEM,
            'stock_type'           => (string) HAS_NO_STOCK,
            'supplier_id'          => '',
            'item_number'          => '',
            'cost_price'           => '1000',
            'unit_price'           => '2000',
            'reorder_level'        => '0',
            'receiving_quantity'   => '1',
            'qty_per_pack'         => '1',
            'pack_name'            => 'Each',
            'low_sell_item_id'     => (string) NEW_ENTRY,
            'hsn_code'             => '',
            'tax_mode'             => 'inherit',
            'tax_exemption_reason' => 'exempt',
            'tax_category_id'      => '',
            'tax_names'            => [],
            'tax_percents'         => [],
            'creation_date'        => '',
            'expiry_date'          => '',
            'reminder_date'        => '',
        ];

        foreach ((new Stock_location())->get_undeleted_all()->getResultArray() as $location) {
            $post['quantity_' . $location['location_id']] = '0';
        }

        return $post;
    }

    private function createItem(string $name, string $category, array $overrides = []): int
    {
        $item = array_merge([
            'name'                     => $name,
            'category'                 => $category,
            'supplier_id'              => null,
            'item_number'              => 'ID' . bin2hex(random_bytes(5)),
            'description'              => '',
            'cost_price'               => '1.00',
            'unit_price'               => '2.00',
            'reorder_level'            => 0,
            'receiving_quantity'       => 1,
            'allow_alt_description'    => 0,
            'is_serialized'            => 0,
            'deleted'                  => 0,
            'stock_type'               => HAS_NO_STOCK,
            'item_type'                => ITEM,
            'tax_category_id'          => null,
            'taxable'                  => 0,
            'tax_exemption_reason'     => 'exempt',
            'pic_filename'             => '',
            'qty_per_pack'             => 1,
            'pack_name'                => 'Each',
            'low_sell_item_id'         => 0,
            'hsn_code'                 => '',
            'creation_date'            => null,
            'expiry_date'              => null,
            'reminder_date'            => null,
            'show_in_quick_categories' => 0,
        ], $overrides);
        $this->database->table('items')->insert($item);
        $item_id                  = (int) $this->database->insertID();
        $this->fixture_item_ids[] = $item_id;

        return $item_id;
    }

    private function itemRow(int $item_id): array
    {
        return $this->database->table('items')->where('item_id', $item_id)->get()->getRowArray();
    }

    private function removeFixtures(): void
    {
        if ($this->fixture_item_ids === []) {
            return;
        }

        foreach (['attribute_links', 'items_taxes', 'item_quantities', 'inventory'] as $table) {
            $column = $table === 'inventory' ? 'trans_items' : 'item_id';
            $this->database->table($table)->whereIn($column, $this->fixture_item_ids)->delete();
        }
        $this->database->table('items')->whereIn('item_id', $this->fixture_item_ids)->delete();
    }

    private function migrationDates(): Migration_item_dates
    {
        return new Migration_item_dates(Database::forge('tests'));
    }

    private function migrationQuickCategories(): Migration_item_quick_categories
    {
        return new Migration_item_quick_categories(Database::forge('tests'));
    }

    private function setProperty(object $target, string $name, mixed $value): void
    {
        $property = (new ReflectionClass($target))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($target, $value);
    }
}
