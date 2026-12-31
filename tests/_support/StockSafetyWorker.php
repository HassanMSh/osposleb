<?php

use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\Sale;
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

config(OSPOS::class)->settings['receiving_calculate_average_price'] = true;
config(OSPOS::class)->settings['receiving_cost_includes_vat']       = false;
config(OSPOS::class)->settings['lbp_exchange_rate']                 = (string) ($task['lbp_exchange_rate'] ?? '0');
config(OSPOS::class)->settings['quantity_decimals']                 = (int) ($task['quantity_decimals'] ?? 3);
config(OSPOS::class)->settings['till_layout']                       = (string) ($task['till_layout'] ?? 'shop');
config(OSPOS::class)->settings['customer_reward_enable']            = (bool) ($task['customer_reward_enable'] ?? false);

$db = Database::connect('tests');
$db->initialize();
if (isset($task['lock_wait_seconds'])) {
    $db->query('SET SESSION innodb_lock_wait_timeout = ' . (int) $task['lock_wait_seconds']);
}
session();

try {
    $ready_lock  = (string) ($task['ready_lock'] ?? '');
    $launch_lock = (string) ($task['launch_lock'] ?? '');

    if ($ready_lock !== '' && (int) $db->query('SELECT GET_LOCK(?, 0) AS acquired', [$ready_lock])->getRow()->acquired !== 1) {
        throw new RuntimeException('Unable to acquire the ready lock.');
    }

    echo "READY\n";
    flush();

    if ($launch_lock !== '') {
        if ((int) $db->query('SELECT GET_LOCK(?, 30) AS acquired', [$launch_lock])->getRow()->acquired !== 1) {
            throw new RuntimeException('Timed out waiting at the launch barrier.');
        }

        $db->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);
    }

    if (($task['operation'] ?? '') === 'locked_read') {
        $db->transBegin();
        $item = new Item();
        $rows = $item->lock_items([(int) $task['item_id']]);
        if ($rows === false || ! isset($rows[(int) $task['item_id']])) {
            throw new RuntimeException('The item row could not be locked.');
        }

        $quantity = (new Item_quantity())->get_item_quantity_for_update((int) $task['item_id'], (int) $task['location_id']);
        if ($quantity === false) {
            throw new RuntimeException('The quantity row could not be read.');
        }

        $db->transCommit();
        echo 'RESULT:' . json_encode(['quantity' => (string) $quantity->quantity]) . "\n";
        flush();

        exit(0);
    }

    if (($task['operation'] ?? '') === 'update_multiple') {
        $item   = new Item();
        $result = $item->update_multiple($task['item_data'], implode(':', array_map('intval', $task['item_ids'])));
        echo 'RESULT:' . json_encode(['success' => (bool) $result]) . "\n";
        flush();

        exit($result ? 0 : 1);
    }

    if (($task['operation'] ?? '') === 'update_description') {
        (new Item())->update_item_description((int) $task['item_id'], (string) $task['description']);
        echo 'RESULT:' . json_encode(['success' => $db->transStatus()]) . "\n";
        flush();

        exit(0);
    }

    if (($task['operation'] ?? '') === 'delete_sale_list') {
        $result = (new Sale())->delete_list($task['sale_ids'], (int) $task['employee_id']);
        echo 'RESULT:' . json_encode(['success' => (bool) $result]) . "\n";
        flush();

        exit($result ? 0 : 1);
    }

    if (($task['operation'] ?? '') === 'delete_sale') {
        $result = (new Sale())->delete((int) $task['sale_id'], false, true, (int) $task['employee_id']);
        echo 'RESULT:' . json_encode(['success' => (bool) $result]) . "\n";
        flush();

        exit($result ? 0 : 1);
    }

    if (($task['operation'] ?? '') === 'cancel_held') {
        $result = (new Sale())->delete_suspended_sale(
            (int) $task['sale_id'],
            array_key_exists('held_version', $task) ? $task['held_version'] : null,
            isset($task['dinner_table_id']) ? (int) $task['dinner_table_id'] : null,
        );
        echo 'RESULT:' . json_encode(['result' => $result]) . "\n";
        flush();

        exit($result == -1 ? 1 : 0);
    }

    if (($task['operation'] ?? '') === 'delete_receiving_list') {
        $result = (new Receiving())->delete_list(array_map('intval', $task['receiving_ids']), (int) $task['employee_id'], true);
        echo 'RESULT:' . json_encode(['success' => (bool) $result]) . "\n";
        flush();

        exit($result ? 0 : 1);
    }

    if (($task['operation'] ?? '') === 'delete_receiving') {
        $result = (new Receiving())->delete_value((int) $task['receiving_id'], (int) $task['employee_id'], true);
        echo 'RESULT:' . json_encode(['success' => (bool) $result]) . "\n";
        flush();

        exit($result ? 0 : 1);
    }

    $lines = [];

    foreach ($task['lines'] as $line_number => $line) {
        $lines[] = [
            'item_id'            => (int) $line['item_id'],
            'line'               => (int) ($line['line'] ?? $line_number + 1),
            'description'        => (string) ($line['description'] ?? ''),
            'serialnumber'       => (string) ($line['serialnumber'] ?? ''),
            'quantity'           => (float) $line['quantity'],
            'receiving_quantity' => 1,
            'discount'           => (string) ($line['discount'] ?? '0.00'),
            'discount_type'      => (int) ($line['discount_type'] ?? PERCENT),
            'price'              => (string) ($line['price'] ?? '1.00'),
            'cost_price'         => (string) ($line['cost_price'] ?? '1.00'),
            'item_location'      => (int) $line['location_id'],
            'print_option'       => 0,
            'return_sale_id'     => isset($line['return_sale_id']) ? (int) $line['return_sale_id'] : null,
            'return_line'        => isset($line['return_line']) ? (int) $line['return_line'] : null,
            'offer_id'           => isset($line['offer_id']) ? (int) $line['offer_id'] : null,
            'offer_quantity'     => $line['offer_quantity'] ?? null,
            'offer_discount'     => (string) ($line['offer_discount'] ?? '0.00'),
            'box_kind'           => $line['box_kind'] ?? null,
        ];
    }

    if (($task['operation'] ?? '') === 'receiving') {
        foreach ($lines as &$line) {
            $net                   = number_format((float) $line['quantity'] * (float) $line['price'], 2, '.', '');
            $line['net']           = $net;
            $line['vat']           = '0.00';
            $line['total']         = $net;
            $line['free_quantity'] = 0;
            $line['vat_rate']      = 0;
        }
        unset($line);

        $receiving_id = (new Receiving())->save_value(
            $lines,
            null,
            (int) $task['employee_id'],
            'Concurrent stock test',
            'concurrent-stock-test-' . bin2hex(random_bytes(4)),
            'Cash',
            NEW_ENTRY,
            null,
            (float) ($task['lbp_exchange_rate'] ?? 0),
            null,
        );
        echo 'RESULT:' . json_encode(['receiving_id' => $receiving_id]) . "\n";
        flush();

        exit($receiving_id > 0 ? 0 : 1);
    }

    if (($task['operation'] ?? '') === 'sale') {
        $sale_status = (string) ($task['sale_status'] ?? COMPLETED);
        $taxes       = [[], []];
        $payments    = [];

        foreach ($task['payments'] ?? [] as $payment) {
            $payments[] = [
                'payment_type'    => $payment['payment_type'],
                'payment_amount'  => $payment['payment_amount'],
                'cash_refund'     => $payment['cash_refund'] ?? 0,
                'cash_adjustment' => $payment['cash_adjustment'] ?? CASH_ADJUSTMENT_FALSE,
            ];
        }
        $sale_id = (new Sale())->save_value(
            (int) ($task['sale_id'] ?? NEW_ENTRY),
            $sale_status,
            $lines,
            (int) ($task['customer_id'] ?? NEW_ENTRY),
            (int) $task['employee_id'],
            (string) ($task['comment'] ?? 'Concurrent stock test'),
            null,
            null,
            null,
            (int) ($task['sale_type'] ?? SALE_TYPE_POS),
            $payments,
            isset($task['dinner_table_id']) ? (int) $task['dinner_table_id'] : null,
            $taxes,
            null,
            null,
            isset($task['sale_discount']) ? (string) $task['sale_discount'] : null,
            isset($task['sale_discount_type']) ? (int) $task['sale_discount_type'] : null,
            array_key_exists('held_version', $task) ? $task['held_version'] : null,
        );
        echo 'RESULT:' . json_encode(['sale_id' => $sale_id, 'result' => $sale_id]) . "\n";
        flush();

        exit($sale_id == -1 ? 1 : 0);
    }

    throw new RuntimeException('Worker operation is unsupported.');
} catch (Throwable $exception) {
    echo 'RESULT:' . json_encode(['error' => $exception->getMessage()]) . "\n";
    flush();
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(1);
}
