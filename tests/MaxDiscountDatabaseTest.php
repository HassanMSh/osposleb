<?php

namespace Tests;

use App\Database\Migrations\Migration_max_discount;
use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261215100000_max_discount.php';

/**
 * Covers the maximum discount migration against the isolated test database.
 *
 * @internal
 */
final class MaxDiscountDatabaseTest extends CIUnitTestCase
{
    private $database;
    private ?Migration_max_discount $migration = null;
    private ?array $original_permission        = null;
    private ?array $original_setting           = null;
    private array $original_grants             = [];
    private ?int $fixture_person_id            = null;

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

        $this->original_permission = $this->database->table('permissions')
            ->where('permission_id', 'sales_unlimited_discount')
            ->get()
            ->getRowArray();
        $this->original_grants = $this->database->table('grants')
            ->where('permission_id', 'sales_unlimited_discount')
            ->get()
            ->getResultArray();
        $this->original_setting = $this->database->table('app_config')
            ->where('key', 'max_discount_percent')
            ->get()
            ->getRowArray();
        $this->migration = new Migration_max_discount(Database::forge('tests'));
        $this->migration->down();
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->migration !== null) {
            $this->migration->down();

            if ($this->fixture_person_id !== null) {
                $this->database->table('grants')->where('person_id', $this->fixture_person_id)->delete();
                $this->database->table('employees')->where('person_id', $this->fixture_person_id)->delete();
                $this->database->table('people')->where('person_id', $this->fixture_person_id)->delete();
            }

            if ($this->original_permission !== null) {
                $this->database->table('permissions')->insert($this->original_permission);
            }
            if ($this->original_grants !== []) {
                $this->database->table('grants')->insertBatch($this->original_grants);
            }
            if ($this->original_setting !== null) {
                $this->database->table('app_config')->insert($this->original_setting);
            }
        }

        $this->database            = null;
        $this->migration           = null;
        $this->original_permission = null;
        $this->original_setting    = null;
        $this->original_grants     = [];
        $this->fixture_person_id   = null;
        parent::tearDown();
    }

    public function testMigrationAddsNoGrantsAndReplaysAndRollsBackSafely(): void
    {
        $this->migration->up();

        $permission = $this->database->table('permissions')
            ->where('permission_id', 'sales_unlimited_discount')
            ->get()
            ->getRowArray();
        $this->assertSame('sales', $permission['module_id']);
        $this->assertNull($permission['location_id']);
        $this->assertSame(0, $this->database->table('grants')
            ->where('permission_id', 'sales_unlimited_discount')
            ->countAllResults());
        $this->assertSame('', $this->database->table('app_config')
            ->where('key', 'max_discount_percent')
            ->get()
            ->getRowArray()['value']);

        $this->migration->up();
        $this->assertSame(1, $this->database->table('permissions')
            ->where('permission_id', 'sales_unlimited_discount')
            ->countAllResults());
        $this->assertSame(1, $this->database->table('app_config')
            ->where('key', 'max_discount_percent')
            ->countAllResults());
        $this->assertSame(0, $this->database->table('grants')
            ->where('permission_id', 'sales_unlimited_discount')
            ->countAllResults());

        $this->migration->down();
        $this->assertSame(0, $this->database->table('permissions')
            ->where('permission_id', 'sales_unlimited_discount')
            ->countAllResults());
        $this->assertSame(0, $this->database->table('grants')
            ->where('permission_id', 'sales_unlimited_discount')
            ->countAllResults());
        $this->assertSame(0, $this->database->table('app_config')
            ->where('key', 'max_discount_percent')
            ->countAllResults());
        $this->migration->down();
    }

    public function testUnlimitedDiscountGrantDoesNotOpenSalesModule(): void
    {
        $this->migration->up();
        $this->database->table('people')->insert([
            'first_name'   => 'Till',
            'last_name'    => 'Limit Test',
            'gender'       => null,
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
        $this->fixture_person_id = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'person_id'     => $this->fixture_person_id,
            'username'      => 'discount-limit-' . bin2hex(random_bytes(4)),
            'password'      => password_hash('temporary-password', PASSWORD_DEFAULT),
            'hash_version'  => 2,
            'language'      => 'english',
            'language_code' => 'en',
            'deleted'       => 0,
        ]);
        $this->database->table('grants')->insert([
            'permission_id' => 'sales_unlimited_discount',
            'person_id'     => $this->fixture_person_id,
            'menu_group'    => '--',
        ]);

        $this->assertFalse((new Employee())->has_module_grant('sales', $this->fixture_person_id));
    }
}
