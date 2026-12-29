<?php

use App\Models\Item;
use App\Models\Item_barcode;
use App\Models\Item_kit;
use Config\Database;
use Config\OSPOS;

$_SERVER['CI_ENVIRONMENT'] = 'testing';
chdir(dirname(__DIR__, 2));
require dirname(__DIR__, 2) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';

$task = json_decode(base64_decode($argv[1] ?? '', true) ?: '', true);
if (! is_array($task)) {
    fwrite(STDERR, "Worker task is invalid.\n");

    exit(2);
}

config(OSPOS::class)->settings['barcode_generate_if_empty'] = '0';
config(OSPOS::class)->settings['till_layout']               = 'shop';
$db = Database::connect('tests');
$db->initialize();
session();

try {
    $ready_lock  = (string) ($task['ready_lock'] ?? '');
    $launch_lock = (string) ($task['launch_lock'] ?? '');
    if ($ready_lock === '' || (int) $db->query('SELECT GET_LOCK(?, 0) AS acquired', [$ready_lock])->getRow()->acquired !== 1) {
        throw new RuntimeException('Unable to acquire the barcode worker ready lock.');
    }

    echo "READY\n";
    flush();
    if ($launch_lock === '' || (int) $db->query('SELECT GET_LOCK(?, 30) AS acquired', [$launch_lock])->getRow()->acquired !== 1) {
        throw new RuntimeException('Timed out waiting at the barcode worker launch barrier.');
    }
    $db->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);

    $barcode = (string) ($task['barcode'] ?? '');
    $success = match ($task['operation'] ?? '') {
        'main' => (static function () use ($task, $barcode): bool {
            $item_data = ['item_number' => $barcode];

            return (new Item())->save_value($item_data, (int) $task['item_id'], true);
        })(),
        'extra' => (new Item_barcode())->save_changes_for_item((int) $task['item_id'], [$barcode], []) === null,
        'kit' => (static function () use ($task, $barcode): bool {
            $kit_data = ['item_kit_number' => $barcode];

            return (new Item_kit())->save_value($kit_data, (int) $task['item_kit_id']);
        })(),
        default => throw new RuntimeException('The barcode worker operation is unsupported.'),
    };

    echo 'RESULT:' . json_encode(['success' => $success]) . "\n";
    flush();

    exit(0);
} catch (Throwable $exception) {
    echo 'RESULT:' . json_encode(['success' => false, 'error' => $exception->getMessage()]) . "\n";
    flush();
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(1);
}
