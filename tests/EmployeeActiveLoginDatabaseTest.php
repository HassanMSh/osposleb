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
    private ?BaseConnection $database     = null;
    private ?Employee $employee           = null;
    private int $person_id                = 0;
    private array $original_employee      = [];
    private array $original_session       = [];
    private ?string $original_remote_addr = null;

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
        $this->original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->employee             = new Employee();
        $this->database->table('employees')->where('person_id', $this->person_id)->update([
            'username'     => 'login-lock-' . bin2hex(random_bytes(4)),
            'password'     => password_hash('login-lock-password', PASSWORD_DEFAULT),
            'hash_version' => 2,
            'deleted'      => 0,
            'active_login' => null,
        ]);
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

        $this->clearSession();
        if ($this->original_session !== []) {
            session()->set($this->original_session);
        }
        if ($this->original_remote_addr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->original_remote_addr;
        }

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
        session()->set(['sales_cart' => ['old' => true], 'pending_login' => ['person_id' => $this->person_id]]);
        session()->setFlashdata('old_flash', 'old user data');
        session()->setTempdata('old_temp', 'old user data');
        $this->assertSame('opened', $this->employee->open_login($this->person_id));
        $opened = $this->activeLogin();
        $this->assertSame($this->person_id, session()->get('person_id'));
        $this->assertNull(session()->get('sales_cart'));
        $this->assertNull(session()->get('pending_login'));
        $this->assertNull(session()->getFlashdata('old_flash'));
        $this->assertNull(session()->getTempdata('old_temp'));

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

    private function request(string $path, bool $ajax = false): IncomingRequest
    {
        $request = new IncomingRequest(new App(), new URI($path), null, new UserAgent());
        if ($ajax) {
            $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        }

        return $request;
    }
}
