<?php

namespace Tests;

use App\Database\Migrations\Migration_item_barcodes;
use App\Models\Item;
use App\Models\Item_taxes;
use App\Models\Receiving;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261229000000_item_barcodes.php';

/**
 * Runs the handover reset SQL on a seeded database, checks what is removed and kept, and puts the database back.
 *
 * @internal
 */
final class HandoverResetDatabaseTest extends CIUnitTestCase
{
    private const COUNTER_KEYS = [
        'last_used_invoice_number',
        'last_used_quote_number',
        'last_used_work_order_number',
        'return_link_sale_id_at_update',
        'return_link_sale_time_at_update',
    ];
    private const EMPTIED_TABLES = [
        'sales', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_taxes', 'sales_reward_points',
        'receivings', 'receivings_items', 'item_barcodes', 'items', 'items_taxes', 'item_quantities', 'item_kits', 'item_kit_items',
        'item_offers', 'inventory', 'expenses', 'customers', 'customers_points', 'suppliers', 'giftcards', 'cash_up',
        'audit_log', 'sessions',
    ];
    private const KEPT_TABLES = [
        'stock_locations', 'permissions', 'modules', 'tax_categories', 'tax_codes', 'tax_jurisdictions', 'tax_rates',
        'customers_packages', 'attribute_definitions', 'expense_categories', 'migrations',
        'shop_lockdown_grants', 'shop_lockdown_modules', 'shop_lockdown_permissions', 'barcode_generation_state',
    ];

    private ?BaseConnection $database = null;
    private ?array $original          = null;
    private array $saved_settings     = [];
    private mixed $saved_person_id    = null;
    private int $admin_id             = 0;
    private int $location_id          = 0;

    /**
     * Connects to the seeded database and ensures the extra barcode table exists before snapshots.
     */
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

        (new Migration_item_barcodes(Database::forge('tests')))->up();

        $admin    = $this->database->table('employees')->where('username', 'admin')->where('deleted', 0)->get()->getRow();
        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRow();
        if ($admin === null || $location === null) {
            throw new RuntimeException('The handover reset tests need the admin employee and an active stock location.');
        }

        $this->admin_id        = (int) $admin->person_id;
        $this->location_id     = (int) $location->location_id;
        $this->original        = $this->snapshot();
        $this->saved_settings  = config(OSPOS::class)->settings;
        $this->saved_person_id = session()->get('person_id');
        session()->set('person_id', $this->admin_id);
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->original !== null) {
            $this->restore($this->original);
        }

        config(OSPOS::class)->settings = $this->saved_settings;
        if ($this->saved_person_id === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->saved_person_id);
        }

        $this->database = null;
        $this->original = null;
        parent::tearDown();
    }

    public function testResetRemovesTestDataKeepsSettingsRestartsNumbersAndTheSnapshotComesBack(): void
    {
        $this->seedShop();
        $before = $this->snapshot();
        $this->assertGreaterThan(0, count($before[$this->table('sales')]['rows']));

        $this->runResetSql();
        $after = $this->snapshot();

        foreach (self::EMPTIED_TABLES as $name) {
            $this->assertSame([], $after[$this->table($name)]['rows'], $name . ' must be empty after the reset.');
        }

        foreach (self::KEPT_TABLES as $name) {
            // The migration rollback tables exist only while a migration may still need them.
            if (! isset($before[$this->table($name)])) {
                continue;
            }
            $this->assertSame($before[$this->table($name)]['rows'], $after[$this->table($name)]['rows'], $name . ' must be kept.');
        }

        $tables_before = array_map(static fn (array $row): array => array_replace($row, ['status' => '0']), $before[$this->table('dinner_tables')]['rows']);
        $this->assertSame($tables_before, $after[$this->table('dinner_tables')]['rows'], 'Dinner tables are kept and none stays taken.');
        $this->assertSame($this->settingsWithoutCounters($before), $this->settingsWithoutCounters($after), 'Every setting must be kept.');
        $counters = $this->counters();
        $this->assertSame('0', $counters['last_used_invoice_number']);
        $this->assertSame('0', $counters['last_used_quote_number']);
        $this->assertSame('0', $counters['last_used_work_order_number']);
        $this->assertSame('0', $counters['return_link_sale_id_at_update']);
        $this->assertSame('', $counters['return_link_sale_time_at_update']);
        $this->assertSame('1', (string) $after[$this->table('item_barcodes')]['auto_increment']);

        $this->assertSame([$this->admin_id], array_map('intval', array_column($after[$this->table('people')]['rows'], 'person_id')));
        $admin_before = $this->rowsFor($before, 'employees', 'person_id', $this->admin_id);
        $admin_after  = $this->rowsFor($after, 'employees', 'person_id', $this->admin_id);
        $this->assertCount(1, $after[$this->table('employees')]['rows']);
        $this->assertNotNull($admin_before[0]['active_login']);
        $this->assertNull($admin_after[0]['active_login']);
        unset($admin_before[0]['active_login'], $admin_after[0]['active_login']);
        $this->assertSame($admin_before, $admin_after, 'Admin keeps its password, language, and name.');
        $this->assertSame($this->rowsFor($before, 'people', 'person_id', $this->admin_id), $after[$this->table('people')]['rows']);
        $this->assertSame($this->rowsFor($before, 'grants', 'person_id', $this->admin_id), $after[$this->table('grants')]['rows']);

        $dropdown_links = array_values(array_filter(
            $before[$this->table('attribute_links')]['rows'],
            static fn (array $row): bool => $row['item_id'] === null && $row['sale_id'] === null && $row['receiving_id'] === null,
        ));
        $this->assertNotSame([], $dropdown_links);
        $this->assertSame($dropdown_links, $after[$this->table('attribute_links')]['rows'], 'Dropdown lists are kept.');
        $kept_values = array_map('strval', array_column($dropdown_links, 'attribute_id'));
        $this->assertSame($kept_values, array_map('strval', array_column($after[$this->table('attribute_values')]['rows'], 'attribute_id')));

        // Running it again finishes an interrupted counter reset and changes nothing else.
        $this->runResetSql();
        $this->assertSame($after, $this->snapshot());

        // The next item, sale, and receiving all get number 1.
        $item_id = $this->createItem('Handover new item', '10.000');
        $this->assertSame(1, $item_id);
        $this->assertSame(1, $this->createSale($item_id, COMPLETED, SALE_TYPE_POS));
        $this->assertSame(1, $this->createReceiving($item_id, null));

        $this->restore($this->original);
        $this->assertSame($this->original, $this->snapshot(), 'Restoring the backup brings every row and counter back.');
    }

    public function testResetWithoutAnActiveAdminStopsAndChangesNothing(): void
    {
        $this->seedShop();
        $this->database->table('employees')->where('person_id', $this->admin_id)->update(['username' => 'admin-renamed']);
        $before = $this->snapshot();

        try {
            $this->runResetSql();
            $this->fail('The reset must stop when there is no active admin.');
        } catch (Throwable $exception) {
            // The mariadb client ends the session on the error, which rolls the open transaction back.
            $this->database->query('ROLLBACK');
            $this->assertStringContainsString('more than 1 row', $exception->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
    }

    /**
     * Creates the kinds of test data a shop collects: items, offers, kits, sales, a return, a held sale,
     * a receiving, staff, customers, suppliers, and the other records the reset removes.
     */
    private function seedShop(): void
    {
        $db     = $this->database;
        $suffix = bin2hex(random_bytes(4));
        $db->table('employees')->where('person_id', $this->admin_id)->update(['active_login' => str_repeat('a', 64) . '|' . time()]);

        foreach (['last_used_invoice_number' => '7', 'last_used_quote_number' => '3', 'last_used_work_order_number' => '2', 'return_link_sale_id_at_update' => '5', 'return_link_sale_time_at_update' => '2026-12-01 10:00:00'] as $key => $value) {
            $db->table('app_config')->replace(['key' => $key, 'value' => $value]);
        }

        $db->table('dinner_tables')->insert(['name' => 'Handover table ' . $suffix, 'status' => 1, 'deleted' => 0]);
        $db->table('expense_categories')->insert(['category_name' => 'Handover rent ' . $suffix, 'category_description' => 'Kept category', 'deleted' => 0]);
        $category_id = (int) $db->insertID();

        $db->table('attribute_definitions')->insert(['definition_name' => 'Handover colour ' . $suffix, 'definition_type' => DROPDOWN, 'definition_flags' => 0]);
        $dropdown_id = (int) $db->insertID();
        $db->table('attribute_definitions')->insert(['definition_name' => 'Handover note ' . $suffix, 'definition_type' => TEXT, 'definition_flags' => 0]);
        $text_id = (int) $db->insertID();
        $db->table('attribute_values')->insert(['attribute_value' => 'Red ' . $suffix]);
        $red_id = (int) $db->insertID();
        $db->table('attribute_links')->insert(['attribute_id' => $red_id, 'definition_id' => $dropdown_id]);

        $cashier_id  = $this->createEmployee('handover-cashier-' . $suffix);
        $manager_id  = $this->createEmployee('handover-manager-' . $suffix);
        $customer_id = $this->createPerson('Customer');
        $db->table('customers')->insert(['person_id' => $customer_id, 'employee_id' => $this->admin_id, 'taxable' => 1, 'deleted' => 0]);
        $supplier_id = $this->createPerson('Supplier');
        $db->table('suppliers')->insert(['person_id' => $supplier_id, 'company_name' => 'Handover supplier', 'agency_name' => '', 'category' => 0, 'deleted' => 0]);

        $item_id  = $this->createItem('Handover item one', '20.000');
        $other_id = $this->createItem('Handover item two', '20.000');
        $taxes    = [['name' => 'TVA', 'percent' => '11']];
        $this->assertTrue((new Item_taxes())->save_value($taxes, $item_id));
        $db->table('item_offers')->insert(['item_id' => $item_id, 'quantity' => '3.000', 'price' => '12.00', 'offer_number' => 'OFFER-' . $suffix, 'deleted' => 0]);
        $db->table('item_barcodes')->insert(['item_id' => $item_id, 'barcode' => 'BARCODE-' . $suffix]);
        $db->table('item_kits')->insert(['name' => 'Handover kit', 'description' => 'Kit']);
        $kit_id = (int) $db->insertID();
        $db->table('item_kit_items')->insert(['item_kit_id' => $kit_id, 'item_id' => $other_id, 'quantity' => '1.000']);
        $db->table('attribute_values')->insert(['attribute_value' => 'Fragile ' . $suffix]);
        $db->table('attribute_links')->insert(['attribute_id' => (int) $db->insertID(), 'definition_id' => $text_id, 'item_id' => $item_id]);

        $sale_id = $this->createSale($item_id, COMPLETED, SALE_TYPE_POS, $cashier_id, $customer_id);
        $this->createSale($other_id, SUSPENDED, SALE_TYPE_POS, $manager_id);
        $status = (string) COMPLETED;
        $lines  = [$this->saleLine($item_id, 1, '-1.000') + ['return_sale_id' => $sale_id, 'return_line' => 1]];
        $taxes  = [[], []];
        $this->assertGreaterThan(0, (new Sale())->save_value(NEW_ENTRY, $status, $lines, NEW_ENTRY, $cashier_id, 'Handover return', null, null, null, SALE_TYPE_RETURN, [], null, $taxes));
        $db->table('sales_reward_points')->insert(['sale_id' => $sale_id, 'earned' => 1, 'used' => 0]);
        $db->table('customers_points')->insert(['person_id' => $customer_id, 'package_id' => 1, 'sale_id' => $sale_id, 'points_earned' => 1]);
        $this->createReceiving($other_id, $supplier_id);

        $db->table('expenses')->insert(['date' => date('Y-m-d H:i:s'), 'amount' => '5.00', 'payment_type' => 'Cash', 'expense_category_id' => $category_id, 'description' => 'Test', 'employee_id' => $manager_id, 'supplier_id' => $supplier_id, 'deleted' => 0]);
        $db->table('giftcards')->insert(['record_time' => date('Y-m-d H:i:s'), 'giftcard_number' => 'GC-' . $suffix, 'value' => '10.00', 'deleted' => 0, 'person_id' => $customer_id]);
        $db->table('cash_up')->insert(['open_date' => date('Y-m-d H:i:s'), 'close_date' => date('Y-m-d H:i:s'), 'open_amount_cash' => 0, 'transfer_amount_cash' => 0, 'note' => 0, 'closed_amount_cash' => 0, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => 0, 'description' => 'Test', 'open_employee_id' => $cashier_id, 'close_employee_id' => $cashier_id, 'closed_amount_due' => 0, 'deleted' => 0]);
        $db->table('audit_log')->insert(['created_at' => date('Y-m-d H:i:s'), 'employee_id' => $manager_id, 'employee_name' => 'Manager', 'action' => 'update', 'record_type' => 'receiving', 'record_id' => 1]);
        $db->table('sessions')->insert(['id' => 'handover-' . $suffix, 'ip_address' => '127.0.0.1', 'data' => 'sales_cart|a:1:{i:1;a:0:{}}']);
        $db->table('grants')->insert(['permission_id' => 'sales', 'person_id' => $cashier_id, 'menu_group' => 'home']);
    }

    private function createPerson(string $first_name): int
    {
        $this->database->table('people')->insert([
            'first_name'   => $first_name,
            'last_name'    => 'Handover',
            'phone_number' => '',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);

        return (int) $this->database->insertID();
    }

    private function createEmployee(string $username): int
    {
        $person_id = $this->createPerson($username);
        $this->database->table('employees')->insert([
            'username'     => $username,
            'password'     => password_hash('handover', PASSWORD_DEFAULT),
            'person_id'    => $person_id,
            'deleted'      => 0,
            'hash_version' => 2,
        ]);

        return $person_id;
    }

    private function createItem(string $name, string $quantity): int
    {
        $item_data = [
            'name'                  => $name,
            'category'              => 'Handover category',
            'supplier_id'           => null,
            'item_number'           => 'handover-' . bin2hex(random_bytes(5)),
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => '5.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create a handover test item.');
        }
        $item_id = (int) $item_data['item_id'];
        $this->database->table('item_quantities')->insert(['item_id' => $item_id, 'location_id' => $this->location_id, 'quantity' => $quantity]);

        return $item_id;
    }

    private function createSale(int $item_id, int $status, int $sale_type, ?int $employee_id = null, ?int $customer_id = null): int
    {
        $payments = $status === COMPLETED ? [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '5.00',
            'cash_refund'     => '0.00',
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]] : [];
        $sale_status = (string) $status;
        $lines       = [$this->saleLine($item_id, 1, '1.000')];
        $taxes       = [[], []];
        $sale_id     = (new Sale())->save_value(NEW_ENTRY, $sale_status, $lines, $customer_id ?? NEW_ENTRY, $employee_id ?? $this->admin_id, 'Handover sale', null, null, null, $sale_type, $payments, null, $taxes);
        $this->assertGreaterThan(0, $sale_id);

        return $sale_id;
    }

    private function saleLine(int $item_id, int $line, string $quantity): array
    {
        return [
            'item_id'             => $item_id,
            'line'                => $line,
            'description'         => '',
            'serialnumber'        => '',
            'quantity'            => $quantity,
            'discount'            => '0.00',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '0.00',
            'cost_price'          => '1.00',
            'price'               => '5.00',
            'item_location'       => $this->location_id,
            'print_option'        => PRINT_YES,
        ];
    }

    private function createReceiving(int $item_id, ?int $supplier_id): int
    {
        $line = [
            'item_id'            => $item_id,
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => '2',
            'receiving_quantity' => '1',
            'discount'           => '0',
            'discount_type'      => PERCENT,
            'price'              => '1.00',
            'item_location'      => $this->location_id,
        ];
        $receiving_id = (new Receiving())->save_value([1 => $line], $supplier_id, $this->admin_id, 'Handover receiving', '', 'Cash');
        $this->assertGreaterThan(0, $receiving_id);

        return $receiving_id;
    }

    /**
     * Runs scripts/handover-reset.sql one statement at a time, as the mariadb client does.
     */
    private function runResetSql(): void
    {
        $sql = file_get_contents(ROOTPATH . 'scripts/handover-reset.sql');
        $sql = preg_replace('/^--.*$/m', '', $sql);
        $sql = str_replace('`ospos_', '`' . $this->database->getPrefix(), $sql);

        foreach (preg_split('/;\s*$/m', $sql) as $statement) {
            if (trim($statement) !== '') {
                $this->database->query($statement);
            }
        }
    }

    private function table(string $name): string
    {
        return $this->database->prefixTable($name);
    }

    /**
     * Returns every table's rows, sorted, and its next automatic number.
     *
     * @return array<string, array{rows: list<array<string, mixed>>, auto_increment: mixed}>
     */
    private function snapshot(): array
    {
        $snapshot = [];

        foreach ($this->tableNames() as $table) {
            $columns = $this->storedColumns($table);
            $rows    = $this->database->query('SELECT `' . implode('`, `', $columns) . '` FROM `' . $table . '`')->getResultArray();
            usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a), json_encode($b)));
            $status           = $this->database->query('SHOW TABLE STATUS WHERE `Name` = ?', [$table])->getRowArray();
            $snapshot[$table] = ['rows' => $rows, 'auto_increment' => $status['Auto_increment'] ?? null];
        }

        return $snapshot;
    }

    /**
     * Puts every table back to a snapshot, including its next automatic number.
     */
    private function restore(array $snapshot): void
    {
        $this->database->query('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($snapshot as $table => $data) {
                $this->database->query('DELETE FROM `' . $table . '`');

                foreach (array_chunk($data['rows'], 200) as $rows) {
                    $this->database->table(substr($table, strlen($this->database->getPrefix())))->insertBatch($rows);
                }
                if ($data['auto_increment'] !== null) {
                    $this->database->query('ALTER TABLE `' . $table . '` AUTO_INCREMENT = ' . (int) $data['auto_increment']);
                }
            }
        } finally {
            $this->database->query('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        $rows = $this->database->query(
            "SELECT `TABLE_NAME` FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE' AND `TABLE_NAME` LIKE ? ORDER BY `TABLE_NAME`",
            [str_replace('_', '\_', $this->database->getPrefix()) . '%'],
        )->getResultArray();

        return array_column($rows, 'TABLE_NAME');
    }

    /**
     * @return list<string>
     */
    private function storedColumns(string $table): array
    {
        $rows = $this->database->query(
            "SELECT `COLUMN_NAME` FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `EXTRA` NOT LIKE '%GENERATED%' ORDER BY `ORDINAL_POSITION`",
            [$table],
        )->getResultArray();

        return array_column($rows, 'COLUMN_NAME');
    }

    private function settingsWithoutCounters(array $snapshot): array
    {
        return array_values(array_filter(
            $snapshot[$this->table('app_config')]['rows'],
            static fn (array $row): bool => ! in_array($row['key'], self::COUNTER_KEYS, true),
        ));
    }

    /**
     * @return array<string, string>
     */
    private function counters(): array
    {
        $rows = $this->database->table('app_config')->whereIn('key', self::COUNTER_KEYS)->get()->getResultArray();

        return array_column($rows, 'value', 'key');
    }

    private function rowsFor(array $snapshot, string $name, string $column, int $value): array
    {
        return array_values(array_filter(
            $snapshot[$this->table($name)]['rows'],
            static fn (array $row): bool => (int) $row[$column] === $value,
        ));
    }
}
