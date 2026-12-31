<?php

namespace Tests;

use App\Database\Migrations\Migration_restore_suppliers;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212030000_restore_suppliers.php';

/**
 * Covers the Merchant restoration migration and its narrow rollback.
 *
 * @internal
 */
final class RestoreSuppliersDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database               = null;
    private ?Migration_restore_suppliers $migration = null;
    private array $original_module                  = [];
    private array $original_permission              = [];
    private array $original_grants                  = [];
    private array $report_grants                    = [];
    private ?int $created_staff_id                  = null;

    /**
     * Connects to the test database and snapshots the Merchant access rows.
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

        $this->migration           = new Migration_restore_suppliers(Database::forge('tests'));
        $this->original_module     = $this->database->table('modules')->where('module_id', 'suppliers')->get()->getRowArray() ?? [];
        $this->original_permission = $this->database->table('permissions')->where('permission_id', 'suppliers')->get()->getRowArray() ?? [];
        $this->original_grants     = $this->database->table('grants')->where('permission_id', 'suppliers')->get()->getResultArray();
        $this->report_grants       = $this->database->table('grants')->where('permission_id', 'reports_suppliers')->get()->getResultArray();

        $this->migration->down();
    }

    /**
     * Restores the original Merchant rows after the migration checks.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null && $this->migration !== null) {
            $this->migration->down();
            $this->database->table('grants')->where('permission_id', 'suppliers')->delete();
            $this->database->table('permissions')->where('permission_id', 'suppliers')->delete();
            $this->database->table('modules')->where('module_id', 'suppliers')->delete();

            if ($this->original_module !== []) {
                $this->database->table('modules')->insert($this->original_module);
            }
            if ($this->original_permission !== []) {
                $this->database->table('permissions')->insert($this->original_permission);
            }
            if ($this->original_grants !== []) {
                $this->database->table('grants')->insertBatch($this->original_grants);
            }

            if ($this->created_staff_id !== null) {
                $this->database->table('grants')->where('person_id', $this->created_staff_id)->delete();
                $this->database->table('employees')->where('person_id', $this->created_staff_id)->delete();
                $this->database->table('people')->where('person_id', $this->created_staff_id)->delete();
            }
        }

        $this->database         = null;
        $this->migration        = null;
        $this->created_staff_id = null;
        parent::tearDown();
    }

    /**
     * Restores Merchant access repeatedly, grants active administrators, and keeps report data on rollback.
     */
    public function testMigrationRunsUpDownAndUpAgain(): void
    {
        $supplier_count    = $this->database->table('suppliers')->countAllResults();
        $receiving_count   = $this->database->table('receivings')->where('supplier_id IS NOT NULL')->countAllResults();
        $report_permission = $this->database->table('permissions')->where('permission_id', 'reports_suppliers')->get()->getRowArray() ?? [];
        $report_grants     = $this->database->table('grants')->where('permission_id', 'reports_suppliers')->get()->getResultArray();
        $admin_ids         = array_map('intval', array_column(
            $this->database->table('grants')
                ->select('grants.person_id')
                ->join('employees', 'employees.person_id = grants.person_id')
                ->where('grants.permission_id', 'config')
                ->where('employees.deleted', 0)
                ->get()
                ->getResultArray(),
            'person_id',
        ));
        $this->assertNotSame([], $admin_ids);

        $this->migration->up();
        $module = $this->database->table('modules')->where('module_id', 'suppliers')->get()->getRowArray();
        $this->assertSame('module_suppliers', $module['name_lang_key']);
        $this->assertSame('module_suppliers_desc', $module['desc_lang_key']);
        $this->assertSame(40, (int) $module['sort']);
        $this->assertSame('suppliers', $this->database->table('permissions')->where('permission_id', 'suppliers')->get()->getRow('module_id'));

        foreach ($admin_ids as $admin_id) {
            $this->assertSame(1, $this->database->table('grants')->where(['person_id' => $admin_id, 'permission_id' => 'suppliers', 'menu_group' => 'home'])->countAllResults());
        }

        $staff_id = $this->createStaff();
        $this->database->table('grants')->insert([
            'permission_id' => 'suppliers',
            'person_id'     => $staff_id,
            'menu_group'    => 'office',
        ]);
        $this->migration->up();
        $this->assertSame('office', $this->database->table('grants')->where(['person_id' => $staff_id, 'permission_id' => 'suppliers'])->get()->getRow('menu_group'));
        $this->assertSame(1, $this->database->table('modules')->where('module_id', 'suppliers')->countAllResults());
        $this->assertSame(1, $this->database->table('permissions')->where('permission_id', 'suppliers')->countAllResults());

        $this->migration->down();
        $this->assertSame(0, $this->database->table('modules')->where('module_id', 'suppliers')->countAllResults());
        $this->assertSame(0, $this->database->table('permissions')->where('permission_id', 'suppliers')->countAllResults());
        $this->assertSame(0, $this->database->table('grants')->where('permission_id', 'suppliers')->countAllResults());
        $this->assertSame($supplier_count, $this->database->table('suppliers')->countAllResults());
        $this->assertSame($receiving_count, $this->database->table('receivings')->where('supplier_id IS NOT NULL')->countAllResults());
        $this->assertSame($report_permission, $this->database->table('permissions')->where('permission_id', 'reports_suppliers')->get()->getRowArray() ?? []);
        $this->assertSame($report_grants, $this->database->table('grants')->where('permission_id', 'reports_suppliers')->get()->getResultArray());
        $this->assertTrue($this->database->fieldExists('supplier_id', 'receivings'));

        $this->migration->up();
        $this->migration->up();
        $this->assertSame(1, $this->database->table('modules')->where('module_id', 'suppliers')->countAllResults());
        $this->assertSame(1, $this->database->table('permissions')->where('permission_id', 'suppliers')->countAllResults());
        $this->assertSame(count($admin_ids), $this->database->table('grants')->where('permission_id', 'suppliers')->countAllResults());
    }

    /**
     * Creates a temporary active employee without configuration access.
     */
    private function createStaff(): int
    {
        $this->database->table('people')->insert([
            'first_name'   => 'Merchant test',
            'last_name'    => 'Staff',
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
            'username'  => 'merchant-test-' . bin2hex(random_bytes(4)),
            'password'  => password_hash('merchant-test-password', PASSWORD_DEFAULT),
            'person_id' => $person_id,
            'deleted'   => 0,
        ]);
        $this->created_staff_id = $person_id;

        return $person_id;
    }
}
