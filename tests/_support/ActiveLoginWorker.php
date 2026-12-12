<?php

use App\Models\Employee;
use Config\Database;

$_SERVER['CI_ENVIRONMENT'] = 'testing';
$_ENV['CI_ENVIRONMENT']    = 'testing';
putenv('CI_ENVIRONMENT=testing');
chdir(dirname(__DIR__, 2));
require dirname(__DIR__, 2) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';

$task = json_decode(base64_decode($argv[1] ?? '', true) ?: '', true);
if (! is_array($task)) {
    fwrite(STDERR, "Worker task is invalid.\n");

    exit(2);
}

$database = Database::connect('tests');
$database->initialize();
ob_start();
$session = session();
$session->start();
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

try {
    $ready_lock  = (string) ($task['ready_lock'] ?? '');
    $launch_lock = (string) ($task['launch_lock'] ?? '');

    if ($ready_lock !== '' && (int) $database->query('SELECT GET_LOCK(?, 0) AS acquired', [$ready_lock])->getRow()->acquired !== 1) {
        throw new RuntimeException('Unable to acquire the ready lock.');
    }

    echo "READY\n";
    flush();

    if ($launch_lock !== '') {
        if ((int) $database->query('SELECT GET_LOCK(?, 30) AS acquired', [$launch_lock])->getRow()->acquired !== 1) {
            throw new RuntimeException('Timed out waiting at the launch barrier.');
        }

        $database->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);
    }

    $employee = new Employee();
    $result   = $employee->open_login((int) $task['person_id']);
    echo 'RESULT:' . json_encode([
        'result' => $result,
        'token'  => session()->get(Employee::SESSION_TOKEN_KEY),
    ]) . "\n";
    flush();

    exit(0);
} catch (Throwable $exception) {
    echo 'RESULT:' . json_encode(['error' => $exception->getMessage()]) . "\n";
    flush();
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(1);
}
