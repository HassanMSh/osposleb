<?php

namespace Tests;

use App\Controllers\Employees as EmployeesController;
use App\Controllers\Items as ItemsController;
use App\Database\Migrations\Migration_audit_log;
use App\Database\Migrations\Migration_audit_log_ip_address;
use App\Database\Migrations\Migration_item_barcodes;
use App\Models\Appconfig;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_offer;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Module;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';
require_once APPPATH . 'Database/Migrations/20261229000000_item_barcodes.php';

/**
 * Covers item, employee and settings audit lines and the permission refusals (#392).
 *
 * @internal
 */
final class ItemEmployeeSettingsAuditLogDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private int $admin_id             = 0;
    private int $last_audit_id        = 0;
    private array $item_ids           = [];
    private array $employee_ids       = [];
    private array $saved_config       = [];
    private mixed $saved_person_id    = null;
    private string $audit_table       = '';
    private string $audit_backup      = '';
    private bool $audit_renamed       = false;

    /**
     * Connects to the test database and prepares audit logging and extra barcode storage.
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

        (new Migration_audit_log(Database::forge('tests')))->up();
        (new Migration_audit_log_ip_address(Database::forge('tests')))->up();
        (new Migration_item_barcodes(Database::forge('tests')))->up();

        $administrator = $this->database->table('employees AS employees')
            ->select('employees.person_id')
            ->join('grants AS grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id')
            ->get()
            ->getRow();
        if ($administrator === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }

        $this->admin_id        = (int) $administrator->person_id;
        $this->saved_person_id = session()->get('person_id');
        session()->set('person_id', $this->admin_id);
        $this->last_audit_id = (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0);
        $this->audit_table   = $this->database->prefixTable('audit_log');
        $this->audit_backup  = $this->database->prefixTable('audit_log_backup_' . bin2hex(random_bytes(3)));
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            while ($this->database->transDepth > 0 && $this->database->transRollback()) {
            }
            $this->database->resetTransStatus();

            if ($this->audit_renamed) {
                $this->database->query('DROP TABLE IF EXISTS `' . $this->audit_table . '`');
                $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
            }

            $this->database->table('audit_log')->where('audit_id >', $this->last_audit_id)->delete();

            foreach ($this->item_ids as $item_id) {
                foreach (['item_offers', 'inventory', 'item_quantities', 'items_taxes', 'items'] as $table) {
                    $this->database->table($table)->where($table === 'item_offers' ? 'item_id' : ($table === 'inventory' ? 'trans_items' : 'item_id'), $item_id)->delete();
                }
            }

            foreach ($this->employee_ids as $employee_id) {
                $this->database->table('grants')->where('person_id', $employee_id)->delete();
                $this->database->table('employees')->where('person_id', $employee_id)->delete();
                $this->database->table('people')->where('person_id', $employee_id)->delete();
            }

            foreach ($this->saved_config as $key => $row) {
                if ($row === null) {
                    $this->database->table('app_config')->where('key', $key)->delete();
                } else {
                    $this->database->table('app_config')->where('key', $key)->update(['value' => $row['value']]);
                }
            }
            config(OSPOS::class)->update_settings();
        }

        if ($this->saved_person_id === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->saved_person_id);
        }

        parent::tearDown();
    }

    public function testItemEditAndDeleteAreAuditedAndAnAuditFailureRollsBackTheEdit(): void
    {
        $item_id = $this->createItem();
        $item    = new Item();
        $data    = [
            'name'        => 'Audit item changed',
            'item_number' => 'audit-changed-' . bin2hex(random_bytes(3)),
            'cost_price'  => '32.00',
            'unit_price'  => '48.00',
        ];

        $this->assertTrue($item->save_value($data, $item_id));
        $line = $this->latestLine('item', $item_id);
        $this->assertSame('edit', $line['action']);
        $this->assertSame(['name', 'item_number', 'cost_price', 'unit_price'], array_keys($line['new_values']));
        $this->assertSame('Audit item', $line['old_values']['name']);
        $this->assertSame('Audit item changed', $line['new_values']['name']);
        $this->assertSame('audit-original', $line['old_values']['item_number']);

        $audit_count    = $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->countAllResults();
        $unchanged_data = $data;
        unset($unchanged_data['item_id']);
        $this->assertTrue($item->save_value($unchanged_data, $item_id));
        $this->assertSame($audit_count, $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->countAllResults());

        $this->database->query('RENAME TABLE `' . $this->audit_table . '` TO `' . $this->audit_backup . '`');
        $this->audit_renamed = true;
        $failed_edit         = ['name' => 'Should roll back'];
        $this->assertFalse($item->save_value($failed_edit, $item_id));
        $this->assertSame('Audit item changed', $this->database->table('items')->where('item_id', $item_id)->get()->getRow('name'));
        $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
        $this->audit_renamed = false;
        $this->database->resetTransStatus();

        $this->assertTrue($item->delete_list([$item_id]));
        $deleted = $this->latestLine('item', $item_id);
        $this->assertSame('delete', $deleted['action']);
        $this->assertSame('Audit item changed', $deleted['old_values']['name']);
        $this->assertSame($data['item_number'], $deleted['old_values']['item_number']);
        $this->assertSame('32.00', $deleted['old_values']['cost_price']);
        $this->assertSame('48.00', $deleted['old_values']['unit_price']);
    }

    public function testExtraBarcodeChangesAreIncludedInTheItemAuditLine(): void
    {
        $item_id = $this->createItem();
        $item    = new Item();
        $old     = $item->get_item_audit_snapshot($item_id);
        $this->assertNotNull($old);

        $this->database->transBegin();
        $error = (new Item_offer())->save_for_item($item_id, [[
            'quantity'     => 2,
            'price'        => '80.00',
            'offer_number' => 'audit-offer-' . bin2hex(random_bytes(3)),
        ]]);
        $this->assertNull($error);
        $this->assertTrue($item->audit_item_change($old, $item_id));
        $this->database->transComplete();

        $line = $this->latestLine('item', $item_id);
        $this->assertSame('edit', $line['action']);
        $this->assertSame(['extra_barcodes' => [], 'offers' => []], $line['old_values']);
        $this->assertCount(1, $line['new_values']['extra_barcodes']);
        $this->assertStringStartsWith('audit-offer-', $line['new_values']['extra_barcodes'][0]);
        $this->assertSame([], $line['old_values']['offers']);
        $this->assertSame([
            [
                'offer_number' => $line['new_values']['extra_barcodes'][0],
                'quantity'     => '2.000',
                'price'        => '80.00',
            ],
        ], $line['new_values']['offers']);

        $offer_id = (int) $this->database->table('item_offers')->where('item_id', $item_id)->get()->getRow('offer_id');
        $old      = $item->get_item_audit_snapshot($item_id);
        $this->database->transBegin();
        $this->assertNull((new Item_offer())->save_for_item($item_id, [[
            'offer_id'     => $offer_id,
            'quantity'     => 3,
            'price'        => '85.00',
            'offer_number' => $line['new_values']['extra_barcodes'][0],
        ]]));
        $this->assertTrue($item->audit_item_change($old, $item_id));
        $this->database->transComplete();

        $updated = $this->latestLine('item', $item_id);
        $this->assertSame($line['new_values']['offers'], $updated['old_values']['offers']);
        $this->assertSame('3.000', $updated['new_values']['offers'][0]['quantity']);
        $this->assertSame('85.00', $updated['new_values']['offers'][0]['price']);
    }

    public function testItemFormStockChangesAreAuditedAndAuditFailureRollsBack(): void
    {
        $item_id     = $this->createItem();
        $locations   = (new Stock_location())->get_undeleted_all()->getResultArray();
        $location    = $locations[0];
        $location_id = (int) $location['location_id'];
        $this->database->table('item_quantities')->where(['item_id' => $item_id, 'location_id' => $location_id])->update(['quantity' => 3]);

        $result = $this->saveItemForm($item_id, $this->itemFormPost($item_id, $location_id, 3, 5));
        $this->assertTrue($result['success']);
        $line = $this->latestLine('stock', $item_id);
        $this->assertSame('adjust', $line['action']);
        $this->assertSame(['quantity' => '3'], $line['old_values']);
        $this->assertSame('2', $line['new_values']['quantity_change']);
        $this->assertSame('5', $line['new_values']['quantity']);
        $this->assertSame((string) $location['location_name'], $line['new_values']['location']);

        $inventory_count = $this->database->table('inventory')->where('trans_items', $item_id)->countAllResults();
        $this->database->query('RENAME TABLE `' . $this->audit_table . '` TO `' . $this->audit_backup . '`');
        $this->audit_renamed = true;
        $failed_result       = $this->saveItemForm($item_id, $this->itemFormPost($item_id, $location_id, 5, 8));
        $this->assertFalse($failed_result['success']);
        $this->assertSame('5.000', (string) $this->database->table('item_quantities')->where(['item_id' => $item_id, 'location_id' => $location_id])->get()->getRow('quantity'));
        $this->assertSame($inventory_count, $this->database->table('inventory')->where('trans_items', $item_id)->countAllResults());
        $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
        $this->audit_renamed = false;
        $this->database->resetTransStatus();
    }

    /**
     * With two stock locations, the item form's stock line names the location that changed, not the last one.
     */
    public function testItemFormStockLineNamesTheChangedLocation(): void
    {
        $second_name = 'audit-second-' . bin2hex(random_bytes(3));
        $this->database->table('stock_locations')->insert(['location_name' => $second_name, 'deleted' => 0]);
        $second_id = (int) $this->database->insertID();
        // The item form lists the locations the employee may use, through a stock permission and grant.
        $this->database->table('permissions')->insert(['permission_id' => 'items_' . $second_name, 'module_id' => 'items', 'location_id' => $second_id]);
        $this->database->table('grants')->insert(['permission_id' => 'items_' . $second_name, 'person_id' => $this->admin_id, 'menu_group' => '--']);
        session()->set('person_id', $this->admin_id);

        try {
            $item_id   = $this->createItem();
            $locations = (new Stock_location())->get_undeleted_all()->getResultArray();
            usort($locations, static fn (array $left, array $right): int => (int) $left['location_id'] <=> (int) $right['location_id']);
            $first = $locations[0];
            $this->assertNotSame($second_id, (int) $first['location_id']);
            $this->assertContains($second_id, array_map('intval', array_column($locations, 'location_id')));

            $this->assertTrue($this->saveItemForm($item_id, $this->itemFormPost($item_id, (int) $first['location_id'], 0, 4))['success']);
            $line = $this->latestLine('stock', $item_id);
            $this->assertSame((string) $first['location_name'], $line['new_values']['location']);
            $this->assertSame('4', $line['new_values']['quantity']);
        } finally {
            $this->database->table('item_quantities')->where('location_id', $second_id)->delete();
            $this->database->table('inventory')->where('trans_location', $second_id)->delete();
            $this->database->table('grants')->where('permission_id', 'items_' . $second_name)->delete();
            $this->database->table('permissions')->where('permission_id', 'items_' . $second_name)->delete();
            $this->database->table('stock_locations')->where('location_id', $second_id)->delete();
        }
    }

    public function testCsvImportAuditsChangedExistingQuantityAndRollsBackOnAuditFailure(): void
    {
        $item_id   = $this->createItem();
        $locations = (new Stock_location())->get_allowed_locations();
        $this->assertNotEmpty($locations);
        $location_id   = (int) array_key_first($locations);
        $location_name = (string) $locations[$location_id];
        $this->database->table('item_quantities')->where(['item_id' => $item_id, 'location_id' => $location_id])->update(['quantity' => 4]);

        $result = $this->runCsvImport($item_id, $location_id, 7, $locations);
        $this->assertTrue($result['success']);
        $line = $this->latestLine('stock', $item_id);
        $this->assertSame('adjust', $line['action']);
        $this->assertSame(['quantity' => '4.000'], $line['old_values']);
        $this->assertSame('3', $line['new_values']['quantity_change']);
        $this->assertSame('7', $line['new_values']['quantity']);
        $this->assertSame($location_name, $line['new_values']['location']);

        $audit_count = $this->database->table('audit_log')->where(['record_type' => 'stock', 'record_id' => $item_id])->countAllResults();
        $this->assertTrue($this->runCsvImport($item_id, $location_id, 7, $locations)['success']);
        $this->assertSame($audit_count, $this->database->table('audit_log')->where(['record_type' => 'stock', 'record_id' => $item_id])->countAllResults());

        $inventory_count = $this->database->table('inventory')->where('trans_items', $item_id)->countAllResults();
        $this->database->query('RENAME TABLE `' . $this->audit_table . '` TO `' . $this->audit_backup . '`');
        $this->audit_renamed = true;
        $failed_result       = $this->runCsvImport($item_id, $location_id, 9, $locations);
        $this->assertFalse($failed_result['success']);
        $this->assertSame('7.000', (string) $this->database->table('item_quantities')->where(['item_id' => $item_id, 'location_id' => $location_id])->get()->getRow('quantity'));
        $this->assertSame($inventory_count, $this->database->table('inventory')->where('trans_items', $item_id)->countAllResults());
        $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
        $this->audit_renamed = false;
        $this->database->resetTransStatus();
    }

    /**
     * Audits manager permission and password changes and refuses administrative changes.
     */
    public function testEmployeeGrantAndPasswordChangesAndPermissionRefusals(): void
    {
        $actor_name  = 'audit-actor-' . bin2hex(random_bytes(3));
        $target_name = 'audit-target-' . bin2hex(random_bytes(3));
        $actor_id    = $this->createEmployee($actor_name, ['employees', 'items']);
        $target_id   = $this->createEmployee($target_name, ['items']);
        $employee    = new Employee();

        session()->set('person_id', $this->admin_id);
        $person_data   = ['first_name' => 'Audit', 'last_name' => 'Target updated'];
        $employee_data = [
            'username'     => 'audit-target-renamed',
            'password'     => password_hash('never-log-this', PASSWORD_DEFAULT),
            'hash_version' => 2,
        ];
        $grants_data = [['permission_id' => 'reports', 'menu_group' => 'home']];
        $this->assertTrue($employee->save_employee($person_data, $employee_data, $grants_data, $target_id));

        $line = $this->latestLine('employee', $target_id);
        $this->assertSame('edit', $line['action']);
        $this->assertSame($target_name, $line['old_values']['username']);
        $this->assertSame('audit-target-renamed', $line['new_values']['username']);
        $this->assertSame(['reports'], $line['new_values']['grants_added']);
        $this->assertSame(['items'], $line['new_values']['grants_removed']);
        $this->assertTrue($line['new_values']['password_changed']);
        $this->assertStringNotContainsString('never-log-this', json_encode($line, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($employee_data['password'], json_encode($line, JSON_THROW_ON_ERROR));

        session()->set('person_id', $actor_id);
        $admin_before         = $this->database->table('employees')->where('person_id', $this->admin_id)->get()->getRowArray();
        $refused_admin_person = ['first_name' => 'Changed'];
        $refused_admin_data   = ['username' => 'admin', 'password' => password_hash('blocked', PASSWORD_DEFAULT)];
        $admin_grants         = [['permission_id' => 'config', 'menu_group' => 'office']];
        $refused_admin_edit   = $employee->save_employee($refused_admin_person, $refused_admin_data, $admin_grants, $this->admin_id);
        $this->assertFalse($refused_admin_edit);
        $this->assertSame('cannot_edit_settings_employee', $employee->get_save_failure_reason());
        $this->assertSame($admin_before['password'], $this->database->table('employees')->where('person_id', $this->admin_id)->get()->getRow('password'));

        $this->assertFalse($employee->change_password(['username' => 'admin', 'password' => password_hash('blocked-route', PASSWORD_DEFAULT)], $this->admin_id));
        $this->assertSame('cannot_edit_settings_employee', $employee->get_save_failure_reason());
        $this->assertFalse($employee->delete_list([$this->admin_id]));
        $this->assertSame('cannot_edit_settings_employee', $employee->get_save_failure_reason());
        $this->assertSame($admin_before['password'], $this->database->table('employees')->where('person_id', $this->admin_id)->get()->getRow('password'));
        $this->assertSame(0, (int) $this->database->table('employees')->where('person_id', $this->admin_id)->get()->getRow('deleted'));

        foreach (['employees', 'config'] as $permission_id) {
            $refused_person_data   = ['first_name' => 'Audit', 'last_name' => 'Target updated'];
            $refused_employee_data = ['username' => 'audit-target-renamed'];
            $refused_grants        = [['permission_id' => $permission_id, 'menu_group' => 'office']];
            $this->assertFalse($employee->save_employee($refused_person_data, $refused_employee_data, $refused_grants, $target_id));
            $this->assertSame('cannot_give_permission', $employee->get_save_failure_reason());
            $this->assertSame(0, $this->database->table('grants')->where(['person_id' => $target_id, 'permission_id' => $permission_id])->countAllResults());
        }

        $manager_person_data   = ['first_name' => 'Audit', 'last_name' => 'Target updated'];
        $manager_employee_data = [
            'username'     => 'audit-target-renamed',
            'password'     => password_hash('manager-reset-audit-password', PASSWORD_DEFAULT),
            'hash_version' => 2,
        ];
        $manager_grants = [['permission_id' => 'items']];
        $this->assertTrue($employee->save_employee($manager_person_data, $manager_employee_data, $manager_grants, $target_id));
        $manager_line = $this->latestLine('employee', $target_id);
        $this->assertSame($actor_id, (int) $manager_line['employee_id']);
        $this->assertSame(['items'], $manager_line['new_values']['grants_added']);
        $this->assertSame(['reports'], $manager_line['new_values']['grants_removed']);
        $this->assertTrue($manager_line['new_values']['password_changed']);

        $this->assertFalse($employee->delete($this->admin_id));
        $this->assertSame('cannot_edit_settings_employee', $employee->get_save_failure_reason());
        $this->assertSame(0, (int) $this->database->table('employees')->where('person_id', $this->admin_id)->get()->getRow('deleted'));

        session()->set('person_id', $this->admin_id);
        $this->assertTrue($employee->delete($target_id));
        $this->assertSame('delete', $this->latestLine('employee', $target_id)['action']);
        $this->assertNotSame('Employees.cannot_edit_settings_employee', lang('Employees.cannot_edit_settings_employee'));
    }

    public function testSettingsAuditShowsExchangeRateAndMasksSecretValues(): void
    {
        $keys = ['lbp_exchange_rate', 'mailchimp_api_key'];

        foreach ($keys as $key) {
            $row                      = $this->database->table('app_config')->where('key', $key)->get()->getRowArray();
            $this->saved_config[$key] = $row;
        }

        $appconfig = new Appconfig();
        $old_rate  = $appconfig->get_value('lbp_exchange_rate');
        $new_rate  = $old_rate === '12345' ? '54321' : '12345';
        $this->assertTrue($appconfig->save(['lbp_exchange_rate' => $new_rate]));

        $rate_line = $this->latestLine('settings', 0);
        $this->assertSame('edit', $rate_line['action']);
        $this->assertSame(['lbp_exchange_rate' => $old_rate], $rate_line['old_values']);
        $this->assertSame(['lbp_exchange_rate' => $new_rate], $rate_line['new_values']);
        $audit_count = $this->database->table('audit_log')->where(['record_type' => 'settings', 'record_id' => 0])->countAllResults();
        $this->assertTrue($appconfig->save(['lbp_exchange_rate' => $new_rate]));
        $this->assertSame($audit_count, $this->database->table('audit_log')->where(['record_type' => 'settings', 'record_id' => 0])->countAllResults());

        $secret = 'audit-secret-' . bin2hex(random_bytes(5));
        $this->assertTrue($appconfig->batch_save(['mailchimp_api_key' => $secret]));
        $secret_line = $this->latestLine('settings', 0);
        $encoded     = json_encode($secret_line, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('mailchimp_api_key', $encoded);
        $this->assertStringNotContainsString($secret, $encoded);
        $this->assertSame([], $secret_line['old_values']['secret_changed']);
        $this->assertSame(['mailchimp_api_key'], $secret_line['new_values']['secret_changed']);
        $this->assertSame($secret, (string) config(OSPOS::class)->settings['mailchimp_api_key']);
    }

    public function testFailedSettingsBatchKeepsThePreviousSharedCacheValue(): void
    {
        $key       = 'lbp_exchange_rate';
        $appconfig = new Appconfig();
        $old_value = (string) $appconfig->get_value($key);
        config(OSPOS::class)->update_settings();
        $this->assertSame($old_value, (string) config(OSPOS::class)->settings[$key]);

        $new_value = $old_value === '24680' ? '13579' : '24680';
        $this->database->query('RENAME TABLE `' . $this->audit_table . '` TO `' . $this->audit_backup . '`');
        $this->audit_renamed = true;
        $this->assertFalse($appconfig->batch_save([$key => $new_value]));
        $this->assertSame($old_value, (string) $this->database->table('app_config')->where('key', $key)->get()->getRow('value'));
        $this->assertSame($old_value, (string) config(OSPOS::class)->settings[$key]);
        $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
        $this->audit_renamed = false;
        $this->database->resetTransStatus();
    }

    /**
     * Returns translated JSON when a manager submits an administrative grant.
     */
    public function testEmployeePermissionRefusalsKeepTheTranslatedJsonShape(): void
    {
        $actor_id  = $this->createEmployee('audit-json-actor-' . bin2hex(random_bytes(3)), ['employees']);
        $target_id = $this->createEmployee('audit-json-target-' . bin2hex(random_bytes(3)), ['items']);
        session()->set('person_id', $actor_id);

        $account_refusal = $this->postEmployeeSave($this->admin_id, [
            'first_name'   => 'Admin',
            'last_name'    => 'User',
            'gender'       => '',
            'email'        => '',
            'phone_number' => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
            'username'     => 'admin',
            'language'     => 'en:english',
        ]);
        $this->assertSame(['success' => false, 'message' => lang('Employees.cannot_edit_settings_employee'), 'id' => NEW_ENTRY], $account_refusal);

        $grant_refused = $this->postEmployeeSave($target_id, [
            'first_name'   => 'Audit',
            'last_name'    => 'Target',
            'gender'       => '',
            'email'        => '',
            'phone_number' => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
            'username'     => 'audit-json-target',
            'language'     => 'en:english',
            'grant_config' => 'config',
        ]);
        $this->assertSame([
            'success' => false,
            'message' => lang('Employees.cannot_give_permission'),
            'id'      => NEW_ENTRY,
        ], $grant_refused);
        $this->assertSame(1, $this->database->table('grants')->where(['person_id' => $target_id, 'permission_id' => 'items'])->countAllResults());
        $this->assertSame(0, $this->database->table('grants')->where(['person_id' => $target_id, 'permission_id' => 'config'])->countAllResults());
    }

    /**
     * Audits the implied Office grant when an administrator gives and removes Employees.
     */
    public function testEmployeeGrantAndRemovalAuditIncludeImpliedOffice(): void
    {
        $target_id     = $this->createEmployee('audit-employees-' . bin2hex(random_bytes(3)), ['items']);
        $employee      = new Employee();
        $person_data   = ['first_name' => 'Audit', 'last_name' => 'Employees'];
        $employee_data = ['username' => $this->database->table('employees')->where('person_id', $target_id)->get()->getRow('username')];

        session()->set('person_id', $this->admin_id);
        $grant_employees = [['permission_id' => 'items'], ['permission_id' => 'employees']];
        $this->assertTrue($employee->save_employee($person_data, $employee_data, $grant_employees, $target_id));
        $grant_line = $this->latestLine('employee', $target_id);
        $this->assertSame(['employees', 'office'], $grant_line['new_values']['grants_added']);

        $remove_employees = [['permission_id' => 'items']];
        $this->assertTrue($employee->save_employee($person_data, $employee_data, $remove_employees, $target_id));
        $remove_line = $this->latestLine('employee', $target_id);
        $this->assertSame(['employees', 'office'], $remove_line['new_values']['grants_removed']);
    }

    private function createItem(): int
    {
        $this->database->table('items')->insert([
            'name'                  => 'Audit item',
            'category'              => 'Audit',
            'item_number'           => 'audit-original',
            'description'           => '',
            'cost_price'            => '30.00',
            'unit_price'            => '50.00',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
        ]);
        $item_id = (int) $this->database->insertID();

        foreach ($this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->get()->getResultArray() as $location) {
            $this->database->table('item_quantities')->insert(['item_id' => $item_id, 'location_id' => (int) $location['location_id'], 'quantity' => 0]);
        }
        $this->item_ids[] = $item_id;

        return $item_id;
    }

    /**
     * @param list<string> $grants
     */
    private function createEmployee(string $username, array $grants): int
    {
        $suffix = bin2hex(random_bytes(3));
        $this->database->table('people')->insert([
            'first_name'   => 'Audit',
            'last_name'    => 'Staff ' . $suffix,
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
        $person_id = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'username'     => $username,
            'password'     => 'not-a-real-password',
            'person_id'    => $person_id,
            'deleted'      => 0,
            'hash_version' => 2,
        ]);

        foreach ($grants as $grant) {
            $this->database->table('grants')->insert(['permission_id' => $grant, 'person_id' => $person_id]);
        }
        $this->employee_ids[] = $person_id;

        return $person_id;
    }

    /**
     * @return array<string, mixed>
     */
    private function latestLine(string $record_type, int $record_id): array
    {
        $line = $this->database->table('audit_log')
            ->where('record_type', $record_type)
            ->where('record_id', $record_id)
            ->orderBy('audit_id', 'desc')
            ->get()
            ->getRowArray();
        $this->assertNotNull($line);
        $line['old_values'] = $line['old_values'] === null ? null : json_decode((string) $line['old_values'], true, 512, JSON_THROW_ON_ERROR);
        $line['new_values'] = $line['new_values'] === null ? null : json_decode((string) $line['new_values'], true, 512, JSON_THROW_ON_ERROR);

        return $line;
    }

    private function postEmployeeSave(int $employee_id, array $post): array
    {
        $request = new IncomingRequest(new App(), new URI('/employees/save/' . $employee_id), null, new UserAgent());
        $request->setGlobal('post', $post);
        $controller  = (new ReflectionClass(EmployeesController::class))->newInstanceWithoutConstructor();
        $reflection  = new ReflectionClass($controller);
        $request_ref = $reflection->getProperty('request');
        $request_ref->setValue($controller, $request);
        $reflection->getProperty('employee')->setValue($controller, new Employee());
        $reflection->getProperty('module')->setValue($controller, new Module());

        ob_start();

        try {
            $controller->postSave($employee_id);
            $response = json_decode((string) ob_get_clean(), true);
        } catch (Throwable $exception) {
            ob_end_clean();

            throw $exception;
        }

        return $response ?? [];
    }

    private function itemFormPost(int $item_id, int $changed_location_id, float $old_quantity, float $new_quantity): array
    {
        $post = [
            'name'                 => 'Audit item',
            'description'          => '',
            'category'             => 'Audit',
            'item_type'            => (string) ITEM,
            'stock_type'           => (string) HAS_STOCK,
            'supplier_id'          => '',
            'item_number'          => 'audit-original',
            'cost_price'           => '2700000',
            'unit_price'           => '4500000',
            'reorder_level'        => '0',
            'receiving_quantity'   => '1',
            'qty_per_pack'         => '1',
            'pack_name'            => 'Each',
            'low_sell_item_id'     => (string) $item_id,
            'hsn_code'             => '',
            'tax_mode'             => 'inherit',
            'tax_exemption_reason' => 'exempt',
            'tax_category_id'      => '',
            'tax_names'            => [],
            'tax_percents'         => [],
            'creation_date'        => '',
            'expiry_date'          => '',
            'reminder_date'        => '',
            'original_cost_price'  => '2700000',
            'offers'               => [],
        ];

        foreach ((new Stock_location())->get_undeleted_all()->getResultArray() as $location) {
            $location_id                               = (int) $location['location_id'];
            $quantity                                  = $location_id === $changed_location_id ? $new_quantity : 0;
            $original                                  = $location_id === $changed_location_id ? $old_quantity : 0;
            $post['quantity_' . $location_id]          = (string) $quantity;
            $post['original_quantity_' . $location_id] = (string) $original;
        }

        return $post;
    }

    private function saveItemForm(int $item_id, array $post): array
    {
        $request = new IncomingRequest(new App(), new URI('/items/save/' . $item_id), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $controller = $this->makeItemsController($request);

        ob_start();

        try {
            $controller->postSave($item_id);
            $response = json_decode((string) ob_get_clean(), true);
        } catch (Throwable $exception) {
            ob_end_clean();

            throw $exception;
        }

        return $response ?? [];
    }

    /**
     * @param array<int, string> $locations
     */
    private function runCsvImport(int $item_id, int $changed_location_id, int $quantity, array $locations): array
    {
        $header = ['Id', 'Barcode', 'Item Name', 'Category', 'Supplier ID', 'Cost Price', 'Unit Price', 'Tax 1 Name', 'Tax 1 Percent', 'Tax 2 Name', 'Tax 2 Percent', 'Reorder Level', 'Description', 'Allow Alt Description', 'Item has Serial Number', 'Image', 'HSN'];
        $row    = [$item_id, '', 'Audit item', 'Audit', '', '30.00', '50.00', '', '', '', '', '0', '', '0', '0', '', ''];

        foreach ($locations as $location_id => $location_name) {
            $header[] = 'location_' . $location_name;
            $row[]    = (int) $location_id === $changed_location_id ? (string) $quantity : '0';
        }

        $stream = fopen('php://temp', 'r+b');
        fputcsv($stream, $header);
        fputcsv($stream, $row);
        rewind($stream);
        $csv_path = tempnam(sys_get_temp_dir(), 'ospos-audit-import-');
        file_put_contents($csv_path, stream_get_contents($stream));
        fclose($stream);
        $old_files           = $_FILES;
        $_FILES['file_path'] = ['error' => UPLOAD_ERR_OK, 'name' => 'items.csv', 'tmp_name' => $csv_path, 'type' => 'text/csv', 'size' => filesize($csv_path)];
        session()->set('person_id', $this->admin_id);
        $controller = $this->makeItemsController(null);

        ob_start();

        try {
            $controller->postImportCsvFile();
            $response = json_decode((string) ob_get_clean(), true);
        } catch (Throwable $exception) {
            ob_end_clean();

            throw $exception;
        } finally {
            $_FILES = $old_files;
            unlink($csv_path);
        }

        return $response ?? [];
    }

    private function makeItemsController(?IncomingRequest $request): ItemsController
    {
        $request ??= new IncomingRequest(new App(), new URI('/items/importCsv'), null, new UserAgent());
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $this->admin_id]);
        $controller = (new ReflectionClass(ItemsController::class))->newInstanceWithoutConstructor();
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
            'currency_decimals'         => '2',
            'lbp_exchange_rate'         => '90000',
            'till_layout'               => 'shop',
            'use_destination_based_tax' => false,
        ]));

        return $controller;
    }

    private function setProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new ReflectionClass($object);

        do {
            if ($reflection->hasProperty($property)) {
                $reflection->getProperty($property)->setValue($object, $value);

                return;
            }
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        throw new RuntimeException('The controller property ' . $property . ' was not found.');
    }
}
