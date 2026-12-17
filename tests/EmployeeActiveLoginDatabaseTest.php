<?php

namespace Tests;

use App\Database\Migrations\Migration_employee_active_login;
use App\Filters\ActiveLoginFilter;
use App\Models\Employee;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212040000_employee_active_login.php';

/**
 * Exercises the single-session employee login token and its safe migrations.
 *
 * @internal
 */
final class EmployeeActiveLoginDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database       = null;
    private ?Employee $employee             = null;
    private int $person_id                  = 0;
    private int $created_second_person_id   = 0;
    private array $original_employee        = [];
    private array $original_second_employee = [];
    private array $original_session         = [];
    private array $original_settings        = [];
    private ?string $original_remote_addr   = null;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
            $this->migration()->up();
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $row = $this->database->table('employees')
            ->where('deleted', 0)
            ->orderBy('person_id', 'asc')
            ->get()
            ->getRowArray();
        if ($row === null) {
            throw new RuntimeException('The test database has no active employee.');
        }

        $this->person_id            = (int) $row['person_id'];
        $this->original_employee    = $row;
        $this->original_session     = session()->get();
        $this->original_settings    = config(OSPOS::class)->settings;
        $this->original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->employee             = new Employee();
        $this->database->table('employees')->where('person_id', $this->person_id)->update([
            'username'     => 'login-lock-' . bin2hex(random_bytes(4)),
            'password'     => password_hash('login-lock-password', PASSWORD_DEFAULT),
            'hash_version' => 2,
            'deleted'      => 0,
            'active_login' => null,
        ]);
        $second_employee = $this->database->table('employees')
            ->where('deleted', 0)
            ->where('person_id !=', $this->person_id)
            ->orderBy('person_id', 'asc')
            ->get()
            ->getRowArray();
        if ($second_employee !== null) {
            $this->original_second_employee = $second_employee;
        }
        $this->clearSession();
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->person_id > 0 && $this->original_employee !== []) {
            $restore = [
                'username'     => $this->original_employee['username'],
                'password'     => $this->original_employee['password'],
                'hash_version' => $this->original_employee['hash_version'],
                'deleted'      => $this->original_employee['deleted'],
                'active_login' => $this->original_employee['active_login'] ?? null,
            ];
            $this->database->table('employees')->where('person_id', $this->person_id)->update($restore);
        }
        if ($this->database !== null && $this->original_second_employee !== []) {
            $this->database->table('employees')
                ->where('person_id', $this->original_second_employee['person_id'])
                ->update(['active_login' => $this->original_second_employee['active_login'] ?? null]);
        }
        if ($this->database !== null && $this->created_second_person_id > 0) {
            $this->database->table('employees')->where('person_id', $this->created_second_person_id)->delete();
            $this->database->table('people')->where('person_id', $this->created_second_person_id)->delete();
        }

        $this->clearSession();
        if ($this->original_session !== []) {
            session()->set($this->original_session);
        }
        if ($this->original_remote_addr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->original_remote_addr;
        }
        config(OSPOS::class)->settings = $this->original_settings;

        $this->database  = null;
        $this->employee  = null;
        $this->person_id = 0;
        parent::tearDown();
    }

    public function testMigrationCanGoUpDownAndUpAgainWithoutChangingEmployeeData(): void
    {
        $username  = $this->employeeRow()['username'];
        $migration = $this->migration();

        $migration->up();

        try {
            $this->assertTrue($this->database->fieldExists('active_login', 'employees'));
            $migration->down();
            $this->database->resetDataCache();
            $this->assertFalse($this->database->fieldExists('active_login', 'employees'));
            $this->assertSame($username, $this->database->table('employees')->select('username')->where('person_id', $this->person_id)->get()->getRow()->username);
        } finally {
            $migration->up();
        }

        $migration->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('active_login', 'employees'));
        $this->assertSame($username, $this->employeeRow()['username']);
    }

    public function testFirstLoginOpensWithoutAQuestionAndASecondLoginLeavesTheRowUntouched(): void
    {
        session()->set([
            'sales_cart'      => ['old' => true],
            'pending_login'   => ['person_id' => $this->person_id],
            'signed_out_idle' => 5,
        ]);
        session()->setFlashdata('old_flash', 'old user data');
        session()->setTempdata('old_temp', 'old user data');
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $opened = $this->activeLogin();
        $this->assertSame($this->person_id, session()->get('person_id'));
        $this->assertSame(['old' => true], session()->get('sales_cart'));
        $this->assertNull(session()->get('pending_login'));
        $this->assertNull(session()->get('signed_out_idle'));
        $this->assertSame('old user data', session()->getFlashdata('old_flash'));
        $this->assertSame('old user data', session()->getTempdata('old_temp'));
        $this->assertIsString(session()->get('login_cookie'));
        $this->assertIsInt(session()->get('last_use'));

        $this->clearSession();
        $this->assertSame('takeover', $this->employee->open_login($this->person_id));
        $this->assertSame($opened, $this->activeLogin());
        $this->assertNull(session()->get('person_id'));
    }

    public function testCancelKeepsTheFirstLoginWorkingAndContinueTakesItOver(): void
    {
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $first_value = $this->activeLogin();
        $first_token = session()->get(Employee::SESSION_TOKEN_KEY);

        $this->clearSession();
        $this->assertSame('takeover', $this->employee->open_login($this->person_id));
        $this->assertSame($first_value, $this->activeLogin());
        $this->assertTrue($this->setSessionAndValidate($first_token));

        $this->clearSession();
        $this->assertTrue($this->employee->take_over_login($this->person_id));
        $this->assertNotSame($first_value, $this->activeLogin());
        $this->assertFalse($this->employee->validate_active_login($this->person_id, $first_token));
    }

    public function testExpiredLoginIsClaimedWithoutAskingAndARecentCrashCanBeTakenOver(): void
    {
        $expired = bin2hex(random_bytes(32)) . '|' . (time() - config('Session')->expiration - 61);
        $this->setActiveLogin($expired);
        $this->assertSame('opened', $this->employee->open_login($this->person_id));

        $this->clearSession();
        $crashed = bin2hex(random_bytes(32)) . '|' . time();
        $this->setActiveLogin($crashed);
        $this->assertSame('takeover', $this->employee->open_login($this->person_id));
        $this->assertTrue($this->employee->take_over_login($this->person_id));
    }

    public function testLogoutClearsTheTokenAndAllowsLoginWithoutAQuestion(): void
    {
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $this->employee->logout();
        $this->assertNull($this->activeLogin());

        $this->clearSession();
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
    }

    public function testLogoutFromSignedOutSessionDoesNotClearTheNewLogin(): void
    {
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $old_token = session()->get(Employee::SESSION_TOKEN_KEY);
        $this->clearSession();
        $this->assertTrue($this->employee->take_over_login($this->person_id));
        $new_value = $this->activeLogin();

        session()->set([
            'person_id'                 => $this->person_id,
            Employee::SESSION_TOKEN_KEY => $old_token,
        ]);
        $this->employee->logout();

        $this->assertSame($new_value, $this->activeLogin());
    }

    public function testActiveLoginSurvivesSessionIdRegeneration(): void
    {
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $value = $this->activeLogin();
        session()->regenerate(true);

        $this->assertTrue($this->employee->validate_active_login($this->person_id, session()->get(Employee::SESSION_TOKEN_KEY)));
        $this->assertSame($value, $this->activeLogin());
    }

    public function testRefreshUsesTheExactStoredValueAndCannotOverwriteANewerToken(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->setActiveLogin($token . '|' . (time() - 61));
        $this->assertTrue($this->employee->validate_active_login($this->person_id, $token));
        $refreshed = $this->activeLogin();
        $this->assertGreaterThan(time() - 10, (int) substr($refreshed, strpos($refreshed, '|') + 1));

        $new_token = bin2hex(random_bytes(32));
        $new_value = $new_token . '|' . time();
        $this->setActiveLogin($new_value);
        $this->assertFalse($this->employee->validate_active_login($this->person_id, $token));
        $this->assertSame($new_value, $this->activeLogin());
    }

    public function testSameIpDoesNotChangeTheTakeoverDecision(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $value = $this->activeLogin();

        $this->clearSession();
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $this->assertSame('takeover', $this->employee->open_login($this->person_id));
        $this->assertSame($value, $this->activeLogin());
    }

    public function testDeletedEmployeeCannotKeepAnActiveLogin(): void
    {
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $token = session()->get(Employee::SESSION_TOKEN_KEY);
        $this->database->table('employees')->where('person_id', $this->person_id)->update(['deleted' => 1]);

        $this->assertFalse($this->employee->validate_active_login($this->person_id, $token));
        $this->assertFalse($this->employee->take_over_login($this->person_id));

        // Signed out, but without the message about another PC.
        $this->assertSame(302, (new ActiveLoginFilter())->before($this->request('/sales'))->getStatusCode());
        $this->assertNull(session()->get('person_id'));
        $this->assertNull(session()->get('signed_out_elsewhere'));
    }

    public function testSessionFromBeforeTheUpdateMustLogInAgainWithoutTheOtherPcMessage(): void
    {
        session()->set('person_id', $this->person_id);

        $this->assertSame(302, (new ActiveLoginFilter())->before($this->request('/sales'))->getStatusCode());
        $this->assertNull(session()->get('person_id'));
        $this->assertNull(session()->get('signed_out_elsewhere'));
    }

    public function testLegacyHashVersionOneIsUpgradedWithoutOpeningTheSession(): void
    {
        $this->database->table('employees')->where('person_id', $this->person_id)->update([
            'password'     => md5('legacy-password'),
            'hash_version' => 1,
        ]);

        $this->assertTrue($this->employee->check_login((string) $this->employeeRow()['username'], 'legacy-password'));
        $this->assertNull($this->employee->employee_id_for_login((string) $this->employeeRow()['username'], 'wrong-password'));
        $this->assertSame($this->person_id, $this->employee->employee_id_for_login((string) $this->employeeRow()['username'], 'legacy-password'));
        $row = $this->employeeRow();
        $this->assertSame('2', (string) $row['hash_version']);
        $this->assertTrue(password_verify('legacy-password', $row['password']));
        $this->assertNull(session()->get('person_id'));
    }

    public function testFilterReturnsLoginRedirectOrJsonAndKeepsTheSignedOutMarker(): void
    {
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $this->clearSession();
        $this->assertTrue($this->employee->take_over_login($this->person_id));

        session()->set([
            'person_id'                 => $this->person_id,
            Employee::SESSION_TOKEN_KEY => 'old-token',
            'login_cookie'              => 'old-browser-cookie',
            'last_use'                  => time(),
            'sales_cart'                => ['unfinished' => true],
        ]);
        session()->setFlashdata('old_flash', 'old user data');
        session()->setTempdata('old_temp', 'old user data');
        $filter = new ActiveLoginFilter();
        $normal = $filter->before($this->request('/sales'));

        $this->assertNotNull($normal);
        $this->assertSame(302, $normal->getStatusCode());
        $this->assertStringContainsString('login', $normal->getHeaderLine('Location'));
        $this->assertNull(session()->get('person_id'));
        $this->assertNull(session()->get('sales_cart'));
        $this->assertNull(session()->getFlashdata('old_flash'));
        $this->assertNull(session()->getTempdata('old_temp'));
        $this->assertTrue(session()->get('signed_out_elsewhere'));

        foreach (['/sales/item/scan', '/sales/item/scan'] as $path) {
            $response = $filter->before($this->request($path, true));
            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('1', $response->getHeaderLine(ActiveLoginFilter::RESPONSE_HEADER));
            $this->assertSame(['message' => 'login_required'], json_decode($response->getBody(), true));
            $this->assertStringNotContainsString('<html', $response->getBody());
            $this->assertTrue(session()->get('signed_out_elsewhere'));
        }
    }

    public function testIdlePageRequestSignsOutAndKeepsWorkForTheNextLogin(): void
    {
        $this->setIdleLimit(1);
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        session()->set([
            'last_use'          => time() - 61,
            'sales_cart'        => ['unfinished' => true],
            'sales_mode'        => 'return',
            'sale_id'           => 123,
            'suspended_id'      => 456,
            'suspended_version' => 'held-version',
            'recv_cart'         => ['unfinished' => true],
            'recv_mode'         => 'receive',
            'sales_employee'    => 987,
        ]);

        $response = (new ActiveLoginFilter())->before($this->request('/sales'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull(session()->get('person_id'));
        $this->assertNull(session()->get(Employee::SESSION_TOKEN_KEY));
        $this->assertNull(session()->get('last_use'));
        $this->assertNull(session()->get('login_cookie'));
        $this->assertNull(session()->get('sales_employee'));
        $this->assertSame(1, session()->get('signed_out_idle'));
        $this->assertNull($this->activeLogin());
        $this->assertSame(['unfinished' => true], session()->get('sales_cart'));
        $this->assertSame('return', session()->get('sales_mode'));
        $this->assertSame(123, session()->get('sale_id'));
        $this->assertSame(456, session()->get('suspended_id'));
        $this->assertSame('held-version', session()->get('suspended_version'));
        $this->assertSame(['unfinished' => true], session()->get('recv_cart'));
        $this->assertSame('receive', session()->get('recv_mode'));
    }

    public function testPageAndRecentAjaxInputRefreshLastUseButMissingHeaderDoesNot(): void
    {
        $this->setIdleLimit(2);
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        session()->set('last_use', time() - 30);

        $this->assertNull((new ActiveLoginFilter())->before($this->request('/sales')));
        $this->assertGreaterThanOrEqual(time() - 1, session()->get('last_use'));

        session()->set('last_use', time() - 100);
        $this->assertNull((new ActiveLoginFilter())->before($this->request('/sales/item/scan', true, 30)));
        $updated_last_use = session()->get('last_use');
        $this->assertGreaterThanOrEqual(time() - 32, $updated_last_use);
        $this->assertLessThanOrEqual(time() - 28, $updated_last_use);

        session()->set('last_use', time() - 30);
        $last_use = session()->get('last_use');
        $this->assertNull((new ActiveLoginFilter())->before($this->request('/sales/item/scan', true)));
        $this->assertSame($last_use, session()->get('last_use'));
    }

    public function testExpiredAjaxActivityCannotReviveTheSessionAndIdleCheckCountsOnlyThroughItsHeader(): void
    {
        $this->setIdleLimit(1);
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        session()->set('last_use', time() - 61);

        $response = (new ActiveLoginFilter())->before($this->request('/sales/item/scan', true, 0));
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('1', $response->getHeaderLine(ActiveLoginFilter::RESPONSE_HEADER));
        $this->assertNull(session()->get('person_id'));
        $this->assertSame(1, session()->get('signed_out_idle'));
        $this->assertNull($this->activeLogin());

        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        session()->set('last_use', time() - 20);
        $last_use = session()->get('last_use');

        // Opened as a page, the idle check does not count as use.
        $this->assertNull((new ActiveLoginFilter())->before($this->request('/home/idleCheck', false)));
        $this->assertSame($last_use, session()->get('last_use'));

        // A check sent while nobody touched the page leaves last_use where the input was.
        $this->assertNull((new ActiveLoginFilter())->before($this->request('/home/idleCheck', true, 40)));
        $this->assertSame($last_use, session()->get('last_use'));

        // A check sent right after typing reports that input, so a long form is not refused on save.
        $this->assertNull((new ActiveLoginFilter())->before($this->request('/home/idleCheck', true, 0)));
        $this->assertGreaterThanOrEqual(time() - 1, session()->get('last_use'));
    }

    public function testMissingAndWrongBrowserCookieSignOutWithoutDroppingOpenWork(): void
    {
        foreach ([['missing', null, false], ['wrong', 'wrong-cookie', true]] as [$name, $cookie, $include_cookie]) {
            $this->assertSame('opened', $this->employee->open_login($this->person_id));
            session()->set('sales_cart', ['unfinished' => $name]);
            $request  = $this->request('/sales', false, null, $cookie, $include_cookie);
            $response = (new ActiveLoginFilter())->before($request);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertNull(session()->get('person_id'));
            $this->assertNull(session()->get('signed_out_idle'));
            $this->assertNull($this->activeLogin());
            $this->assertSame(['unfinished' => $name], session()->get('sales_cart'));
        }
    }

    public function testNewCashierKeepsOpenSaleAndReceivingStateAndClearsSalesEmployee(): void
    {
        $second_person_id = $this->original_second_employee !== []
            ? (int) $this->original_second_employee['person_id']
            : $this->createSecondEmployee();
        $this->database->table('employees')->where('person_id', $second_person_id)->update(['active_login' => null]);
        $work = [
            'sales_cart'        => ['item' => ['item_id' => 12, 'quantity' => 2]],
            'sales_mode'        => 'return',
            'sale_id'           => 123,
            'suspended_id'      => 456,
            'suspended_version' => 'held-version',
            'recv_cart'         => ['item' => ['item_id' => 34, 'quantity' => 3]],
            'recv_mode'         => 'receive',
            'sales_employee'    => 999,
        ];
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        session()->set($work);
        $this->assertSame($work['sales_cart'], session()->get('sales_cart'));

        $filter = new ActiveLoginFilter();
        session()->set('last_use', time() - 601);
        $this->assertSame(302, $filter->before($this->request('/sales'))->getStatusCode());
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $this->assertSame($this->person_id, session()->get('person_id'));
        $this->assertSame($work['sales_cart'], session()->get('sales_cart'));
        $this->assertSame($work['recv_cart'], session()->get('recv_cart'));
        $this->assertNull(session()->get('sales_employee'));

        session()->set('last_use', time() - 601);
        $this->assertSame(302, $filter->before($this->request('/sales'))->getStatusCode());
        $this->assertSame('opened', $this->employee->open_login($second_person_id));
        $this->assertSame($second_person_id, session()->get('person_id'));
        $this->assertSame($work['sales_cart'], session()->get('sales_cart'));
        $this->assertSame('return', session()->get('sales_mode'));
        $this->assertSame(123, session()->get('sale_id'));
        $this->assertSame(456, session()->get('suspended_id'));
        $this->assertSame('held-version', session()->get('suspended_version'));
        $this->assertSame($work['recv_cart'], session()->get('recv_cart'));
        $this->assertSame('receive', session()->get('recv_mode'));
        $this->assertNull(session()->get('sales_employee'));
    }

    public function testActiveLoginTakeoverWindowFollowsIdleSetting(): void
    {
        $this->setIdleLimit(1);
        $this->setActiveLogin(bin2hex(random_bytes(32)) . '|' . (time() - 122));
        $this->assertSame('opened', $this->employee->open_login($this->person_id));

        $this->clearSession();
        $this->setActiveLogin(bin2hex(random_bytes(32)) . '|' . (time() - 90));
        $this->assertSame('takeover', $this->employee->open_login($this->person_id));
    }

    public function testParallelFirstLoginsHaveOnlyOneUnaskedWinner(): void
    {
        $launch_lock = 'ospos_login_go_' . bin2hex(random_bytes(8));
        $ready_locks = [$launch_lock . '_r0', $launch_lock . '_r1'];
        $processes   = [];

        $this->assertSame(1, (int) $this->database->query('SELECT GET_LOCK(?, 0) AS acquired', [$launch_lock])->getRow()->acquired);

        foreach ($ready_locks as $index => $ready_lock) {
            $command = [PHP_BINARY, TESTPATH . '_support/ActiveLoginWorker.php', base64_encode(json_encode([
                'person_id'   => $this->person_id,
                'ready_lock'  => $ready_lock,
                'launch_lock' => $launch_lock,
            ], JSON_THROW_ON_ERROR))];
            $pipes   = [];
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOTPATH);
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start a login worker process.');
            }

            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $processes[$index] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        }

        $deadline = microtime(true) + 20;

        do {
            $ready_count = 0;

            foreach ($ready_locks as $ready_lock) {
                $owner = $this->database->query('SELECT IS_USED_LOCK(?) AS owner', [$ready_lock])->getRow()->owner;
                $ready_count += $owner === null ? 0 : 1;
            }
            if ($ready_count === count($ready_locks)) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->assertSame(count($ready_locks), $ready_count, 'Every login worker must reach the launch barrier.');
        $this->database->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);

        $deadline = microtime(true) + 30;
        $running  = array_fill_keys(array_keys($processes), true);

        while ($running !== [] && microtime(true) < $deadline) {
            foreach (array_keys($running) as $index) {
                $entry = &$processes[$index];
                $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                $status = proc_get_status($entry['process']);
                if (! $status['running']) {
                    $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                    $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                    fclose($entry['pipes'][1]);
                    fclose($entry['pipes'][2]);
                    proc_close($entry['process']);
                    unset($running[$index]);
                }
                unset($entry);
            }
            usleep(10_000);
        }

        $this->assertSame([], $running, 'Login worker processes must finish before the timeout.');
        $results = [];

        foreach ($processes as $entry) {
            preg_match('/RESULT:(\{[^\n]*\})/', $entry['stdout'], $match);
            $results[] = isset($match[1]) ? json_decode($match[1], true) : ['error' => $entry['stderr'] . $entry['stdout']];
        }

        $statuses = array_column($results, 'result');
        sort($statuses);
        $this->assertSame(['opened', 'takeover'], $statuses, json_encode($results));
        $winning_token = $this->activeLoginToken();
        $this->assertContains($winning_token, array_column($results, 'token'));
    }

    private function migration(): Migration_employee_active_login
    {
        return new Migration_employee_active_login(Database::forge('tests'));
    }

    private function employeeRow(): array
    {
        return $this->database->table('employees')->where('person_id', $this->person_id)->get()->getRowArray();
    }

    private function activeLogin(): ?string
    {
        return $this->employeeRow()['active_login'];
    }

    private function activeLoginToken(): ?string
    {
        $parts = explode('|', (string) $this->activeLogin(), 2);

        return $parts[0] ?? null;
    }

    private function setActiveLogin(?string $value): void
    {
        $this->database->table('employees')->where('person_id', $this->person_id)->update(['active_login' => $value]);
    }

    private function setSessionAndValidate(string $token): bool
    {
        session()->set([
            'person_id'                 => $this->person_id,
            Employee::SESSION_TOKEN_KEY => $token,
        ]);

        return $this->employee->validate_active_login($this->person_id, $token);
    }

    private function clearSession(): void
    {
        $keys = array_unique(array_merge(
            array_keys(session()->get()),
            array_keys(session()->getFlashdata()),
            array_keys(session()->getTempdata()),
            ['__ci_vars'],
        ));
        session()->remove($keys);
    }

    private function request(
        string $path,
        bool $ajax = false,
        ?int $idle_seconds = null,
        ?string $login_cookie = null,
        bool $include_login_cookie = true,
    ): IncomingRequest {
        $request = new IncomingRequest(new App(), new URI($path), null, new UserAgent());
        $request->setHeader('Accept', $ajax ? 'application/json' : 'text/html');
        if ($ajax) {
            $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        }
        if ($idle_seconds !== null) {
            $request->setHeader('X-OSPOS-Idle', (string) $idle_seconds);
        }
        if ($include_login_cookie) {
            $login_cookie ??= session()->get('login_cookie');
            if (is_string($login_cookie) && $login_cookie !== '') {
                $request->setGlobal('cookie', ['ospos_login' => $login_cookie]);
            }
        } else {
            $request->setGlobal('cookie', []);
        }

        return $request;
    }

    private function setIdleLimit(int $minutes): void
    {
        config(OSPOS::class)->settings['idle_sign_out_minutes'] = $minutes;
    }

    private function createSecondEmployee(): int
    {
        $this->database->table('people')->insert([
            'first_name'   => 'Idle',
            'last_name'    => 'Cashier',
            'phone_number' => '',
            'email'        => 'idle-cashier@example.test',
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
            'username'     => 'idle-cashier-' . bin2hex(random_bytes(4)),
            'password'     => password_hash('idle-cashier-password', PASSWORD_DEFAULT),
            'person_id'    => $person_id,
            'deleted'      => 0,
            'hash_version' => 2,
            'active_login' => null,
        ]);
        $this->created_second_person_id = $person_id;

        return $person_id;
    }
}
