<?php

namespace Tests;

use App\Models\Employee;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

/**
 * Checks that the shutdown warning lists only other logins under Employee's existing idle rule.
 *
 * @internal
 */
final class ShopPowerDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private ?Employee $employee       = null;
    private int $currentId            = 0;
    private int $firstOtherId         = 0;
    private int $secondOtherId        = 0;
    private int $expiredId            = 0;
    private int $deletedId            = 0;
    private array $originalSession    = [];
    private bool $transactionStarted  = false;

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

        if (! $this->database->fieldExists('active_login', 'employees')) {
            $this->markTestSkipped('The active-login migration is not installed in the test database.');
        }

        $this->originalSession = session()->get();
        $this->database->transBegin();
        $this->transactionStarted = true;
        $this->currentId          = $this->addEmployee('Current Cashier');
        $this->firstOtherId       = $this->addEmployee('Karim Haddad');
        $this->secondOtherId      = $this->addEmployee('Maya Salem');
        $this->expiredId          = $this->addEmployee('Expired Cashier');
        $this->deletedId          = $this->addEmployee('Deleted Cashier');
        $this->employee           = new Employee();
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->transactionStarted) {
            $this->database->transRollback();
        }
        session()->remove(array_keys(session()->get()));
        session()->set($this->originalSession);
        $this->database = null;
        $this->employee = null;
        parent::tearDown();
    }

    public function testOneSeveralNoneExpiredDeletedAndCurrentEmployeesAreHandled(): void
    {
        $now = time();
        $this->setActiveLogin($this->currentId, $now - 60);
        $this->setActiveLogin($this->firstOtherId, $now);
        $this->setActiveLogin($this->secondOtherId, $now - 2 * 60);
        $this->setActiveLogin($this->expiredId, $now - Employee::idle_sign_out_minutes() * 60 - 61);
        $this->setActiveLogin($this->deletedId, $now);
        $this->database->table('employees')->where('person_id', $this->deletedId)->update(['deleted' => 1]);

        $beforeFirst   = $this->activeLogin($this->firstOtherId);
        $beforeLastUse = time() - 30;
        session()->set('last_use', $beforeLastUse);

        $several = $this->employee->get_other_active_logins($this->currentId);
        $this->assertSame([
            ['name' => 'Karim Haddad', 'minutes' => 0],
            ['name' => 'Maya Salem', 'minutes' => 2],
        ], $several);
        $this->assertSame($beforeFirst, $this->activeLogin($this->firstOtherId));
        $this->assertSame($beforeLastUse, session()->get('last_use'));

        $this->setActiveLogin($this->secondOtherId, null);
        $this->assertSame([['name' => 'Karim Haddad', 'minutes' => 0]], $this->employee->get_other_active_logins($this->currentId));

        $this->setActiveLogin($this->firstOtherId, null);
        $this->assertSame([], $this->employee->get_other_active_logins($this->currentId));

        $this->setActiveLogin($this->expiredId, $now - Employee::idle_sign_out_minutes() * 60 - 61);
        $this->assertSame([], $this->employee->get_other_active_logins($this->currentId));
    }

    private function addEmployee(string $name): int
    {
        $this->database->table('people')->insert([
            'first_name' => explode(' ', $name, 2)[0], 'last_name' => explode(' ', $name, 2)[1], 'phone_number' => '', 'email' => '',
            'address_1'  => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $personId = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'username'     => 'shop-power-' . bin2hex(random_bytes(4)), 'password' => 'unused', 'person_id' => $personId,
            'hash_version' => 2, 'deleted' => 0, 'active_login' => null,
        ]);

        return $personId;
    }

    private function setActiveLogin(int $personId, ?int $timestamp): void
    {
        $value = $timestamp === null ? null : str_repeat('a', 64) . '|' . $timestamp;
        $this->database->table('employees')->where('person_id', $personId)->update(['active_login' => $value]);
    }

    private function activeLogin(int $personId): ?string
    {
        return $this->database->table('employees')->select('active_login')->where('person_id', $personId)->get()->getRow()->active_login;
    }
}
