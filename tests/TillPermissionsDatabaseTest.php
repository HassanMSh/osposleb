<?php

namespace Tests;

use App\Database\Migrations\Migration_till_permissions;
use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212020000_till_permissions.php';

/**
 * Covers till permission migration, defaults, and module access in the test database.
 *
 * @internal
 */
final class TillPermissionsDatabaseTest extends CIUnitTestCase
{
    private $database;
    private ?Migration_till_permissions $migration = null;
    private array $original_permissions            = [];
    private array $original_grants                 = [];
    private array $fixture_person_ids              = [];

    /**
     * Connects to the test database and saves any existing till permission rows.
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

        $permission_ids             = ['sales_return_items', 'sales_give_discount'];
        $this->migration            = new Migration_till_permissions(Database::forge('tests'));
        $this->original_permissions = $this->database->table('permissions')
            ->whereIn('permission_id', $permission_ids)
            ->get()
            ->getResultArray();
        $this->original_grants = $this->database->table('grants')
            ->whereIn('permission_id', $permission_ids)
            ->get()
            ->getResultArray();
        $this->migration->down();
    }

    /**
     * Removes test staff and restores any till permission rows that existed before the test.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null && $this->migration !== null) {
            $this->migration->down();

            foreach ($this->fixture_person_ids as $person_id) {
                $this->deleteEmployee($person_id);
            }

            if ($this->original_permissions !== []) {
                $this->database->table('permissions')->insertBatch($this->original_permissions);
            }
            if ($this->original_grants !== []) {
                $this->database->table('grants')->insertBatch($this->original_grants);
            }
        }

        $this->database           = null;
        $this->migration          = null;
        $this->fixture_person_ids = [];
        parent::tearDown();
    }

    /**
     * Adds only the two grants for every Sales employee, tolerates replay, and rolls back exactly.
     */
    public function testMigrationAddsOnlyMissingSalesGrantsAndRollsBackExactly(): void
    {
        $admin_id        = $this->createEmployee('admin', false, ['sales', 'config']);
        $cashier_id      = $this->createEmployee('cashier', false, ['sales']);
        $deleted_id      = $this->createEmployee('deleted-cashier', true, ['sales']);
        $no_sales_id     = $this->createEmployee('without-sales', false, ['items']);
        $baseline_grants = $this->allGrants();

        $this->migration->up();

        foreach (['sales_return_items', 'sales_give_discount'] as $permission_id) {
            $permission = $this->database->table('permissions')
                ->where('permission_id', $permission_id)
                ->get()
                ->getRowArray();
            $this->assertSame('sales', $permission['module_id']);
            $this->assertNull($permission['location_id']);
        }

        $sales_person_ids = array_values(array_unique(array_merge(
            array_map('intval', array_column(array_filter($baseline_grants, static fn (array $grant): bool => $grant['permission_id'] === 'sales'), 'person_id')),
            [$admin_id, $cashier_id, $deleted_id],
        )));
        $added_grants = [];

        foreach ($sales_person_ids as $person_id) {
            foreach (['sales_return_items', 'sales_give_discount'] as $permission_id) {
                $added_grants[] = ['permission_id' => $permission_id, 'person_id' => $person_id, 'menu_group' => '--'];
            }
        }
        $expected_grants = array_merge($baseline_grants, $added_grants);
        $this->assertSame($this->normalizeGrants($expected_grants), $this->allGrants());

        $this->migration->up();
        $this->assertSame($this->normalizeGrants($expected_grants), $this->allGrants());

        $standard_cashier_data      = $this->saveStandardCashier();
        $standard_cashier_id        = (int) $standard_cashier_data['person_id'];
        $this->fixture_person_ids[] = $standard_cashier_id;
        $this->assertSame(0, $this->database->table('grants')
            ->where('person_id', $standard_cashier_id)
            ->whereIn('permission_id', ['sales_return_items', 'sales_give_discount'])
            ->countAllResults());

        $one_permission_id   = $this->createEmployee('only-one-till-permission', false, ['sales_return_items']);
        $both_permissions_id = $this->createEmployee('only-till-permissions', false, ['sales_return_items', 'sales_give_discount']);
        $employee            = new Employee();
        $this->assertFalse($employee->has_module_grant('sales', $one_permission_id));
        $this->assertFalse($employee->has_module_grant('sales', $both_permissions_id));

        $this->deleteEmployee($standard_cashier_id);
        $this->deleteEmployee($one_permission_id);
        $this->deleteEmployee($both_permissions_id);
        $this->fixture_person_ids = array_values(array_diff($this->fixture_person_ids, [$standard_cashier_id, $one_permission_id, $both_permissions_id]));

        $this->migration->down();
        $this->assertSame($this->normalizeGrants($baseline_grants), $this->allGrants());
        $this->assertSame(0, $this->database->table('permissions')
            ->whereIn('permission_id', ['sales_return_items', 'sales_give_discount'])
            ->countAllResults());

        $this->migration->down();
        $this->assertSame($this->normalizeGrants($baseline_grants), $this->allGrants());
    }

    /**
     * Inserts a test employee and the requested permission grants.
     *
     * @param list<string> $permission_ids
     */
    private function createEmployee(string $name, bool $deleted, array $permission_ids): int
    {
        $this->database->table('people')->insert([
            'first_name'   => 'Till',
            'last_name'    => $name,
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
        $person_id = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'person_id'     => $person_id,
            'username'      => 'till-' . $name . '-' . bin2hex(random_bytes(4)),
            'password'      => password_hash('temporary-password', PASSWORD_DEFAULT),
            'hash_version'  => 2,
            'language'      => 'english',
            'language_code' => 'en',
            'deleted'       => $deleted ? 1 : 0,
        ]);
        $this->fixture_person_ids[] = $person_id;

        $grants = [];

        foreach ($permission_ids as $permission_id) {
            $grants[] = [
                'permission_id' => $permission_id,
                'person_id'     => $person_id,
                'menu_group'    => $permission_id === 'sales' || $permission_id === 'items' || $permission_id === 'config' ? 'home' : '--',
            ];
        }
        if ($grants !== []) {
            $this->database->table('grants')->insertBatch($grants);
        }

        return $person_id;
    }

    /**
     * Saves one employee with no posted grants to exercise the standard cashier defaults.
     */
    private function saveStandardCashier(): array
    {
        $person_data = [
            'first_name'   => 'New',
            'last_name'    => 'Cashier',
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
        ];
        $employee_data = [
            'username'      => 'new-till-' . bin2hex(random_bytes(4)),
            'password'      => password_hash('temporary-password', PASSWORD_DEFAULT),
            'hash_version'  => 2,
            'language'      => 'english',
            'language_code' => 'en',
        ];

        $grants_data = [];
        $this->assertTrue((new Employee())->save_employee($person_data, $employee_data, $grants_data));

        return $employee_data;
    }

    /**
     * Deletes a fixture employee and its dependent grants.
     */
    private function deleteEmployee(int $person_id): void
    {
        $this->database->table('grants')->where('person_id', $person_id)->delete();
        $this->database->table('employees')->where('person_id', $person_id)->delete();
        $this->database->table('people')->where('person_id', $person_id)->delete();
    }

    /**
     * Returns the full grants table in a stable shape for before and after comparisons.
     */
    private function allGrants(): array
    {
        return $this->normalizeGrants($this->database->table('grants')
            ->select('permission_id, person_id, menu_group')
            ->get()
            ->getResultArray());
    }

    /**
     * Sorts grants by employee and permission and normalizes driver result types.
     *
     * @param list<array<string, mixed>> $grants
     *
     * @return list<array{permission_id: string, person_id: int, menu_group: string}>
     */
    private function normalizeGrants(array $grants): array
    {
        $grants = array_map(static fn (array $grant): array => [
            'permission_id' => (string) $grant['permission_id'],
            'person_id'     => (int) $grant['person_id'],
            'menu_group'    => (string) ($grant['menu_group'] ?? ''),
        ], $grants);
        usort($grants, static fn (array $left, array $right): int => [$left['person_id'], $left['permission_id'], $left['menu_group']] <=> [$right['person_id'], $right['permission_id'], $right['menu_group']]);

        return $grants;
    }
}
