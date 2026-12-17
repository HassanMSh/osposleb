<?php

namespace Tests;

use App\Controllers\Employees as EmployeesController;
use App\Database\Migrations\Migration_audit_log;
use App\Database\Migrations\Migration_audit_log_ip_address;
use App\Models\Appconfig;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Item_offer;
use App\Models\Module;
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
        $this->assertSame(['extra_barcodes' => []], $line['old_values']);
        $this->assertCount(1, $line['new_values']['extra_barcodes']);
        $this->assertStringStartsWith('audit-offer-', $line['new_values']['extra_barcodes'][0]);
    }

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
        $this->assertSame($admin_before['password'], $this->database->table('employees')->where('person_id', $this->admin_id)->get()->getRow('password'));

        foreach (['employees', 'config'] as $permission_id) {
            $refused_person_data   = ['first_name' => 'Audit', 'last_name' => 'Target updated'];
            $refused_employee_data = ['username' => 'audit-target-renamed'];
            $refused_grants        = [['permission_id' => $permission_id, 'menu_group' => 'office']];
            // The shop lockdown strips the grant and saves the rest of the form.
            $this->assertTrue($employee->save_employee($refused_person_data, $refused_employee_data, $refused_grants, $target_id));
            $this->assertSame(0, $this->database->table('grants')->where(['person_id' => $target_id, 'permission_id' => $permission_id])->countAllResults());
        }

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
    }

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

        $grant_stripped = $this->postEmployeeSave($target_id, [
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
        $this->assertTrue($grant_stripped['success']);
        $this->assertSame(0, $this->database->table('grants')->where(['person_id' => $target_id, 'permission_id' => 'config'])->countAllResults());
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
        $this->database->table('item_quantities')->insert(['item_id' => $item_id, 'location_id' => 1, 'quantity' => 0]);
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
}
