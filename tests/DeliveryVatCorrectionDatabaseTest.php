<?php

namespace Tests;

use App\Libraries\Delivery_vat_correction;
use App\Libraries\Receiving_lib;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Receiving;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';

/**
 * Checks the one-time delivery VAT correction against saved rows and rollback conditions.
 *
 * @internal
 */
final class DeliveryVatCorrectionDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database     = null;
    private array $receiving_ids          = [];
    private array $item_ids               = [];
    private array $trigger_names          = [];
    private array $saved_settings         = [];
    private array $saved_session          = [];
    private array $setting_row            = [];
    private bool $created_audit_table     = false;
    private bool $created_audit_ip_column = false;
    private int $employee_id              = 0;
    private int $location_id              = 0;
    private int $merchant_id              = 0;
    private string $reference_prefix      = '';
    private string $trigger_prefix        = '';

    /**
     * Connects to the test database and prepares isolated receiving fixtures.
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

        if (! $this->database->fieldExists('price_includes_vat', 'receivings_items')) {
            $this->markTestSkipped('The test database does not have the delivery VAT-price column.');
        }
        $this->created_audit_table     = ! $this->database->tableExists('audit_log');
        $this->created_audit_ip_column = ! $this->created_audit_table && ! $this->database->fieldExists('ip_address', 'audit_log');
        (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
        helper(['currency', 'locale']);

        $this->saved_settings                                               = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['receiving_cost_includes_vat']       = true;
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        config(OSPOS::class)->settings['lbp_exchange_rate']                 = '90000';
        $this->saved_session                                                = $_SESSION ?? [];

        $setting           = $this->database->table('app_config')->where('key', 'receiving_cost_includes_vat')->get()->getRowArray();
        $this->setting_row = $setting === null ? ['present' => false] : ['present' => true, 'value' => $setting['value']];
        if ($setting === null) {
            $this->database->table('app_config')->insert(['key' => 'receiving_cost_includes_vat', 'value' => '1']);
        } else {
            $this->database->table('app_config')->where('key', 'receiving_cost_includes_vat')->update(['value' => '1']);
        }

        $administrator = $this->database->table('employees')->where(['username' => 'admin', 'deleted' => 0])->get()->getRowArray();
        if ($administrator === null) {
            throw new RuntimeException('The test database has no active admin employee.');
        }
        $this->employee_id = (int) $administrator['person_id'];
        $location          = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRowArray();
        if ($location === null) {
            throw new RuntimeException('The test database has no active stock location.');
        }
        $this->location_id = (int) $location['location_id'];

        $this->reference_prefix = 'vat-correction-' . bin2hex(random_bytes(5)) . '-';
        $this->trigger_prefix   = 'vat_correct_' . bin2hex(random_bytes(4));
        $this->merchant_id      = $this->create_merchant();
    }

    /**
     * Removes test rows and triggers, then restores the saved setting and register session.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            foreach ($this->trigger_names as $trigger_name) {
                $this->database->query('DROP TRIGGER IF EXISTS `' . $trigger_name . '`');
            }
            $this->database->transRollback();
            $this->database->resetTransStatus();
            $this->remove_test_receivings();

            if ($this->database->tableExists('audit_log') && $this->item_ids !== []) {
                $this->database->table('audit_log')->where('record_type', 'item')->whereIn('record_id', $this->item_ids)->delete();
            }

            foreach ($this->item_ids as $item_id) {
                foreach (['item_barcodes', 'item_boxes', 'item_offers', 'item_quantities', 'items_taxes'] as $table) {
                    if ($this->database->tableExists($table)) {
                        $this->database->table($table)->where('item_id', $item_id)->delete();
                    }
                }
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }
            if ($this->merchant_id > 0) {
                $this->database->table('suppliers')->where('person_id', $this->merchant_id)->delete();
                $this->database->table('people')->where('person_id', $this->merchant_id)->delete();
            }

            if ($this->setting_row['present'] ?? false) {
                $this->database->table('app_config')->where('key', 'receiving_cost_includes_vat')->update(['value' => $this->setting_row['value']]);
            } else {
                $this->database->table('app_config')->where('key', 'receiving_cost_includes_vat')->delete();
            }
            if ($this->created_audit_table) {
                (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->down();
            } elseif ($this->created_audit_ip_column) {
                (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->down();
            }
        }

        $_SESSION = $this->saved_session;
        if ($this->saved_settings !== []) {
            config(OSPOS::class)->settings = $this->saved_settings;
        }
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Corrects piece, box, big-box, discount, return, exempt, deleted, and changed-tax deliveries.
     */
    public function testShowApplyAndSecondRunPreserveOtherData(): void
    {
        $piece_item        = $this->create_item('Piece');
        $box_item          = $this->create_item('Box');
        $olba_item         = $this->create_item('Olba');
        $mix_item          = $this->create_item('Mixed taxed');
        $exempt_item       = $this->create_item('Mixed exempt', 0);
        $deleted_item      = $this->create_item('Deleted');
        $changed_item      = $this->create_item('Saved VAT rate');
        $exempt_later_item = $this->create_item('Exempt later');
        $zero_item         = $this->create_item('Zero price');
        $null_lbp_item     = $this->create_item('Missing LL total');
        $new_rule_item     = $this->create_item('Already inclusive');

        $piece_id = $this->create_delivery([[
            'item_id' => $piece_item, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22',
        ]], 'USD', 1109000, 'Cash');
        $box_id = $this->create_delivery([[
            'item_id'       => $box_item, 'quantity' => '2.000', 'free' => '1.000', 'receiving_quantity' => '1.000',
            'pack_unit'     => 'box', 'pack_price' => '12.00', 'price' => '2.00', 'discount' => '10.00',
            'discount_type' => PERCENT, 'vat_rate' => '11.000', 'vat_amount' => '1.19',
        ]], 'LBP', 1078920, 'External');
        $olba_id = $this->create_delivery([[
            'item_id'  => $olba_item, 'quantity' => '1.000', 'pack_unit' => 'olba', 'pack_price' => '55.00',
            'price'    => '10.00', 'discount' => '5.00', 'discount_type' => FIXED,
            'vat_rate' => '11.000', 'vat_amount' => '5.50',
        ]], 'USD', 4995000, 'Cash');
        $lbp_piece_id = $this->create_delivery([[
            'item_id' => $piece_item, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22',
        ]], 'LBP', 1108890, 'External');
        $mixed_id = $this->create_delivery([
            ['item_id' => $mix_item, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22'],
            ['item_id' => $exempt_item, 'line' => 2, 'price' => '5.00', 'vat_rate' => '11.000', 'vat_amount' => '0.55'],
        ], 'USD', 1609000, 'Cash');
        $return_id = $this->create_delivery([[
            'item_id' => $piece_item, 'quantity' => '-1.000', 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '-1.22',
        ]], 'USD', -1109000, 'Cash');
        $deleted_id = $this->create_delivery([[
            'item_id' => $deleted_item, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22',
        ]], 'USD', 1109000, 'External');
        $changed_id = $this->create_delivery([[
            'item_id' => $changed_item, 'price' => '10.00', 'vat_rate' => '11.000', 'vat_amount' => '1.10',
        ]], 'USD', 999000, 'Cash');
        $exempt_later_id = $this->create_delivery([[
            'item_id' => $exempt_later_item, 'price' => '10.00', 'vat_rate' => '11.000', 'vat_amount' => '1.10',
        ]], 'USD', 999000, 'Cash');
        $zero_id = $this->create_delivery([[
            'item_id' => $zero_item, 'price' => '0.00', 'vat_rate' => '11.000', 'vat_amount' => '0.00',
        ]], 'USD', 0, 'Cash');
        $null_lbp_id = $this->create_delivery([[
            'item_id' => $null_lbp_item, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22',
        ]], 'USD', null, 'Cash');
        $new_rule_id = $this->create_delivery([[
            'item_id' => $new_rule_item, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.10', 'includes_vat' => 1,
        ]], 'USD', 999000, 'Cash');
        $requisition_id = $this->create_delivery([[
            'item_id' => $piece_item, 'price' => '10.00', 'vat_rate' => '0.000', 'vat_amount' => '0.00',
        ]], null, null, null);

        $this->database->table('items')->where('item_id', $deleted_item)->update(['deleted' => 1]);
        $this->database->table('items_taxes')->insert(['item_id' => $changed_item, 'name' => 'Changed current rate', 'percent' => '5.000']);
        $this->database->table('items')->where('item_id', $exempt_later_item)->update(['taxable' => 0]);
        $receiving_times = [];

        foreach ([$piece_id, $box_id, $olba_id, $lbp_piece_id, $mixed_id, $return_id, $deleted_id, $changed_id, $exempt_later_id, $zero_id, $null_lbp_id] as $receiving_id) {
            $receiving_times[$receiving_id] = $this->delivery($receiving_id)['receiving_time'];
        }

        $protected_before = $this->protected_state();
        $all_ids          = [$piece_id, $box_id, $olba_id, $lbp_piece_id, $mixed_id, $return_id, $deleted_id, $changed_id, $exempt_later_id, $zero_id, $null_lbp_id, $new_rule_id, $requisition_id];
        $receiving_before = $this->saved_receiving_state($all_ids);
        $show_before      = $this->complete_state();
        $audit_before     = $this->receiving_audit_count();
        $show             = $this->correction()->run();

        $this->assertSame(0, $show['exit_code']);
        $this->assertStringContainsString('Delivery ' . $piece_id . ' |', implode("\n", $show['lines']));
        $this->assertContains('Delivery ' . $mixed_id . ', line 2 (Mixed exempt): the item is exempt from VAT now, so this line stays as it was saved, with the VAT added. Compare it with the invoice.', $show['lines']);
        $this->assertStringContainsString('saved $12.32 / LL 1,109,000 | correct $11.10 / LL 999,000', implode("\n", $show['lines']));
        $this->assertStringContainsString('saved $11.99 / LL 1,078,920 | correct $10.80 / LL 972,000', implode("\n", $show['lines']));
        $this->assertStringContainsString('saved $55.50 / LL 4,995,000 | correct $50.00 / LL 4,500,000', implode("\n", $show['lines']));
        $this->assertStringContainsString('saved $17.87 / LL 1,609,000 | correct $16.65 / LL 1,499,000', implode("\n", $show['lines']));
        $this->assertStringContainsString('saved $12.32 / LL 1,108,890 | correct $11.10 / LL 999,000', implode("\n", $show['lines']));
        $this->assertStringContainsString('saved -$12.32 / LL -1,109,000 | correct -$11.10 / LL -999,000', implode("\n", $show['lines']));
        $this->assertStringContainsString('Totals: deliveries 10', implode("\n", $show['lines']));
        $this->assertSame($protected_before, $this->protected_state());
        $this->assertSame($receiving_before, $this->saved_receiving_state($all_ids));
        $this->assertSame($show_before, $this->complete_state());
        $this->assertSame($audit_before, $this->receiving_audit_count());

        $apply = $this->correction()->run(true);
        $this->assertSame(0, $apply['exit_code']);
        $this->assertStringContainsString('Corrected 10 deliveries. Read back: all match.', implode("\n", $apply['lines']));
        $this->assertSame($protected_before, $this->protected_state());

        foreach ([
            $piece_id     => ['1.10', 999000],
            $box_id       => ['1.07', 972000],
            $olba_id      => ['4.95', 4500000],
            $lbp_piece_id => ['1.10', 999000],
            $mixed_id     => ['1.10', 1499000],
            $return_id    => ['-1.10', -999000],
            $deleted_id   => ['1.10', 999000],
            $changed_id   => ['0.99', 900000],
            $zero_id      => ['0.00', 0],
            $null_lbp_id  => ['1.10', null],
        ] as $receiving_id => [$vat_amount, $lbp_total]) {
            $line = $this->line($receiving_id, 1);
            $this->assertSame($vat_amount, $line['vat_amount'], 'Correct VAT on delivery ' . $receiving_id);
            $this->assertSame('1', $line['price_includes_vat'], 'Correct VAT-price flag on delivery ' . $receiving_id);
            $saved_total = $this->delivery($receiving_id)['lbp_total'];
            $this->assertSame($lbp_total === null ? null : (string) $lbp_total, $saved_total, 'Correct LL total on delivery ' . $receiving_id);
            $this->assertSame($receiving_times[$receiving_id], $this->delivery($receiving_id)['receiving_time']);
        }
        $this->assertSame('0', $this->line($exempt_later_id, 1)['price_includes_vat']);
        $this->assertSame('1.10', $this->line($exempt_later_id, 1)['vat_amount']);
        $this->assertSame('0', $this->line($mixed_id, 2)['price_includes_vat']);
        $this->assertSame('0.55', $this->line($mixed_id, 2)['vat_amount']);
        $this->assertSame('1', $this->line($new_rule_id, 1)['price_includes_vat']);
        $this->assertSame('0.00', $this->line($requisition_id, 1)['vat_amount']);
        $this->assertSame('0', $this->line($requisition_id, 1)['price_includes_vat']);
        $this->assertSame('Cash', $this->delivery($piece_id)['payment_type']);
        $this->assertSame('External', $this->delivery($box_id)['payment_type']);

        $audit = $this->database->table('audit_log')->where(['record_type' => 'receiving', 'record_id' => $piece_id, 'action' => 'edit'])->get()->getRowArray();
        $this->assertNotNull($audit);
        $this->assertSame('edit', $audit['action']);
        $this->assertSame('receiving', $audit['record_type']);
        $this->assertSame((string) $piece_id, (string) $audit['record_id']);
        $this->assertSame($this->employee_id, (int) $audit['employee_id']);
        $old_values = json_decode($audit['old_values'], true, 512, JSON_THROW_ON_ERROR);
        $new_values = json_decode($audit['new_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('12.32000000', $old_values['total']);
        $this->assertSame('11.10000000', $new_values['total']);
        $this->assertArrayHasKey('lbp_total', $old_values);
        $this->assertArrayHasKey('lbp_total', $new_values);
        $this->assertCount(1, $old_values['lines']);
        $this->assertCount(1, $new_values['lines']);
        $this->assertSame('1.22', $old_values['lines'][0]['vat_amount']);
        $this->assertSame('1.10', $new_values['lines'][0]['vat_amount']);
        $this->assertTrue($new_values['vat_recalculated']);
        $this->assertSame($this->employee_id, $old_values['employee']['id']);
        $this->assertSame(10, $this->receiving_audit_count() - $audit_before);

        $formatted = \App\Libraries\Audit_log_format::describe($old_values, $new_values);
        $this->assertContains(lang('Audit_logs.field_vat_recalculated'), $formatted);
        $this->assertStringContainsString(lang('Audit_logs.field_vat_amount'), implode("\n", $formatted));
        $this->assertSame('VAT recalculated: price includes VAT', lang('Audit_logs.field_vat_recalculated', [], 'en'));
        $this->assertSame('أُعيد احتساب الضريبة لأن السعر يشمل ضريبة القيمة المضافة', lang('Audit_logs.field_vat_recalculated', [], 'ar-LB'));
        $this->assertSame('أُعيد احتساب الضريبة لأن السعر يشمل ضريبة القيمة المضافة', lang('Audit_logs.field_vat_recalculated', [], 'ar-EG'));

        $return_lib = new Receiving_lib();
        $return_lib->clear_all();
        $this->assertTrue($return_lib->return_entire_receiving('RECV ' . $piece_id));
        $returned_line = array_values($return_lib->get_cart())[0];
        $this->assertTrue($returned_line['price_includes_vat']);
        $this->assertSame('-1.10', $returned_line['vat']);
        $this->assertSame('-11.1000000000000000', $returned_line['total']);
        $return_lib->clear_all();

        $second_run_before = $this->complete_state();
        $second_run        = $this->correction()->run(true);
        $this->assertSame(0, $second_run['exit_code']);
        $this->assertContains('No deliveries need correction.', $second_run['lines']);
        $this->assertSame(10, $this->receiving_audit_count() - $audit_before);
        $this->assertSame($second_run_before, $this->complete_state());
    }

    /**
     * Refuses disabled settings, open receiving carts, and saved VAT that does not match the old rule.
     */
    public function testRefusalsLeaveAllSavedRowsUntouched(): void
    {
        $item_id      = $this->create_item('Refusal');
        $receiving_id = $this->create_delivery([[
            'item_id' => $item_id, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22',
        ]], 'USD', 1109000, 'Cash');
        $before = $this->complete_state();

        $this->database->table('app_config')->where('key', 'receiving_cost_includes_vat')->update(['value' => '0']);
        $setting_off = $this->correction()->run(true);
        $this->assertSame(1, $setting_off['exit_code']);
        $this->assertStringContainsString('"Wholesale prices include VAT (items and deliveries)" is off. No delivery was changed.', $setting_off['lines'][0]);
        $this->assertSame($before, $this->complete_state());
        $this->database->table('app_config')->where('key', 'receiving_cost_includes_vat')->update(['value' => '1']);

        $session_id = bin2hex(random_bytes(20));
        $this->database->table('sessions')->insert([
            'id'         => $session_id,
            'ip_address' => '127.0.0.1',
            'timestamp'  => new RawSql('NOW()'),
            'data'       => 'recv_cart|a:1:{i:1;a:2:{s:4:"line";i:1;s:15:"saved_receiving";b:1;}}',
        ]);
        $open_check = $this->correction()->run(false, true);
        $this->assertSame(1, $open_check['exit_code'], 'The check before the backup refuses too.');
        $this->assertStringContainsString('wait 2 hours', $open_check['lines'][0]);
        $open_cart = $this->correction()->run(true);
        $this->database->table('sessions')->where('id', $session_id)->delete();
        $this->assertSame(1, $open_cart['exit_code']);
        $this->assertStringContainsString('return of a saved delivery is open', $open_cart['lines'][0]);
        $this->assertSame($before, $this->complete_state());

        $this->database->table('sessions')->insert([
            'id'         => $session_id,
            'ip_address' => '127.0.0.1',
            'timestamp'  => new RawSql('NOW()'),
            'data'       => 'recv_cart|a:1:{i:1;a:2:{s:4:"line";i:1;s:15:"saved_receiving";b:0;}}',
        ]);
        $ordinary_cart = $this->correction()->run(true);
        $this->database->table('sessions')->where('id', $session_id)->delete();
        $this->assertSame(0, $ordinary_cart['exit_code'], 'An ordinary open delivery does not stop the correction.');
        $this->database->table('receivings_items')->where(['receiving_id' => $receiving_id, 'line' => 1])->update(['vat_amount' => '1.22', 'price_includes_vat' => 0]);
        $this->database->table('receivings')->where('receiving_id', $receiving_id)->update(['lbp_total' => 1109000]);

        $this->database->table('receivings_items')->where(['receiving_id' => $receiving_id, 'line' => 1])->update(['vat_amount' => '9.99']);
        $wrong_before = $this->complete_state();
        $wrong        = $this->correction()->run(true);
        $this->assertSame(1, $wrong['exit_code']);
        $this->assertStringContainsString('Delivery ' . $receiving_id . ': line 1 saved VAT is 9.99; expected 1.22. No delivery was changed.', $wrong['lines'][0]);
        $this->assertSame($wrong_before, $this->complete_state());
    }

    /**
     * Rolls back an earlier line update and its audit entry when a later line update fails.
     */
    public function testFailureAfterFirstWriteRollsBackEveryDelivery(): void
    {
        $item_id  = $this->create_item('Rollback');
        $first_id = $this->create_delivery([[
            'item_id' => $item_id, 'price' => '11.10', 'vat_rate' => '11.000', 'vat_amount' => '1.22',
        ]], 'USD', 1109000, 'Cash');
        $second_id = $this->create_delivery([[
            'item_id' => $item_id, 'price' => '10.00', 'vat_rate' => '11.000', 'vat_amount' => '1.10',
        ]], 'USD', 999000, 'External');
        $trigger_name = $this->trigger_prefix . '_fail';
        $this->database->query(
            'CREATE TRIGGER `' . $trigger_name . '` BEFORE UPDATE ON `' . $this->database->prefixTable('receivings_items') . '` FOR EACH ROW '
            . 'BEGIN IF NEW.`receiving_id` = ' . $second_id . ' THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'planned correction test failure\'; END IF; END',
        );
        $this->trigger_names[] = $trigger_name;
        $before                = $this->complete_state();

        $result = $this->correction()->run(true);

        $this->assertSame(1, $result['exit_code']);
        $this->assertStringContainsString('The correction failed. No delivery was changed.', $result['lines'][0]);
        $this->assertSame($before, $this->complete_state());
        $this->assertSame('0', $this->line($first_id, 1)['price_includes_vat']);
        $this->assertSame('0', $this->line($second_id, 1)['price_includes_vat']);
    }

    /**
     * Creates a delivery fixture with saved lines but no inventory or stock mutations.
     *
     * @param list<array<string, mixed>> $lines
     */
    private function create_delivery(array $lines, ?string $currency, ?int $lbp_total, ?string $payment_type, ?float $rate = 90000): int
    {
        $this->database->table('receivings')->insert([
            'receiving_time'    => '2026-12-01 10:30:00',
            'supplier_id'       => $this->merchant_id,
            'employee_id'       => $this->employee_id,
            'comment'           => 'VAT correction test',
            'payment_type'      => $payment_type,
            'reference'         => $this->reference_prefix . count($this->receiving_ids),
            'lbp_total'         => $lbp_total,
            'lbp_exchange_rate' => $rate,
            'currency'          => $currency,
        ]);
        $receiving_id          = (int) $this->database->insertID();
        $this->receiving_ids[] = $receiving_id;

        foreach ($lines as $index => $line) {
            $this->database->table('receivings_items')->insert([
                'receiving_id'       => $receiving_id,
                'item_id'            => (int) $line['item_id'],
                'line'               => (int) ($line['line'] ?? ($index + 1)),
                'description'        => '',
                'serialnumber'       => '',
                'quantity_purchased' => $line['quantity'] ?? '1.000',
                'receiving_quantity' => $line['receiving_quantity'] ?? '1.000',
                'pack_price'         => $line['pack_price'] ?? null,
                'pack_unit'          => $line['pack_unit'] ?? null,
                'discount'           => $line['discount'] ?? '0.00',
                'discount_type'      => $line['discount_type'] ?? FIXED,
                'item_cost_price'    => '3.00',
                'item_unit_price'    => $line['price'],
                'item_location'      => $this->location_id,
                'free_quantity'      => $line['free'] ?? '0.000',
                'vat_rate'           => $line['vat_rate'],
                'vat_amount'         => $line['vat_amount'],
                'price_includes_vat' => $line['includes_vat'] ?? 0,
            ]);
        }

        return $receiving_id;
    }

    /**
     * Creates one current item and stock row for a receiving fixture.
     */
    private function create_item(string $name, int $taxable = 1): int
    {
        $data = [
            'name'                  => $name,
            'category'              => 'VAT correction test',
            'supplier_id'           => null,
            'item_number'           => 'vat-correction-' . bin2hex(random_bytes(4)),
            'description'           => 'VAT correction test item',
            'cost_price'            => '3.00',
            'unit_price'            => '12.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => $taxable,
            'tax_exemption_reason'  => $taxable === 0 ? 'Test exemption' : '',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item($this->database))->save_value($data)) {
            throw new RuntimeException('Could not create a VAT correction test item.');
        }
        $item_id          = (int) $data['item_id'];
        $this->item_ids[] = $item_id;
        (new Item_quantity($this->database))->save_value(
            ['quantity' => '0.000', 'item_id' => $item_id, 'location_id' => $this->location_id],
            $item_id,
            $this->location_id,
        );

        return $item_id;
    }

    /**
     * Creates the merchant attached to correction test deliveries.
     */
    private function create_merchant(): int
    {
        $this->database->table('people')->insert([
            'first_name' => 'VAT correction', 'last_name' => 'Merchant', 'phone_number' => '', 'email' => '',
            'address_1'  => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $person_id = (int) $this->database->insertID();
        $this->database->table('suppliers')->insert([
            'person_id'      => $person_id, 'company_name' => 'VAT correction merchant', 'agency_name' => '',
            'account_number' => null, 'deleted' => 0, 'category' => GOODS_SUPPLIER, 'tax_id' => '',
        ]);

        return $person_id;
    }

    /**
     * Creates the correction class with the test database connection.
     */
    private function correction(): Delivery_vat_correction
    {
        return new Delivery_vat_correction($this->database, new Receiving($this->database));
    }

    /**
     * Reads one test delivery header.
     */
    private function delivery(int $receiving_id): array
    {
        return $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray();
    }

    /**
     * Reads one test delivery line.
     */
    private function line(int $receiving_id, int $line): array
    {
        return $this->database->table('receivings_items')->where(['receiving_id' => $receiving_id, 'line' => $line])->get()->getRowArray();
    }

    /**
     * Reads protected tables to prove the correction leaves them unchanged.
     */
    private function protected_state(): array
    {
        $state = [];

        foreach (['items', 'item_quantities', 'inventory', 'item_offers', 'sales', 'sales_items', 'sales_items_taxes', 'sales_payments'] as $table) {
            $state[$table] = $this->database->table($table)->orderBy($this->database->getFieldNames($table)[0], 'asc')->get()->getResultArray();
        }
        if ($this->database->tableExists('item_boxes')) {
            $state['item_boxes'] = $this->database->table('item_boxes')->orderBy($this->database->getFieldNames('item_boxes')[0], 'asc')->get()->getResultArray();
        }

        return $state;
    }

    /**
     * Reads receiving headers and lines for selected delivery IDs without audit rows.
     *
     * @param list<int> $receiving_ids
     */
    private function saved_receiving_state(array $receiving_ids): array
    {
        $receiving_ids = array_map('intval', $receiving_ids);

        return [
            'receivings' => $this->database->table('receivings')->whereIn('receiving_id', $receiving_ids)->orderBy('receiving_id', 'asc')->get()->getResultArray(),
            'lines'      => $this->database->table('receivings_items')->whereIn('receiving_id', $receiving_ids)->orderBy('receiving_id', 'asc')->orderBy('line', 'asc')->get()->getResultArray(),
        ];
    }

    /**
     * Reads every saved table involved in correction or its audit to prove refused runs did not write.
     */
    private function complete_state(): array
    {
        return [
            'protected'  => $this->protected_state(),
            'receivings' => $this->database->table('receivings')->orderBy('receiving_id', 'asc')->get()->getResultArray(),
            'lines'      => $this->database->table('receivings_items')->orderBy('receiving_id', 'asc')->orderBy('line', 'asc')->get()->getResultArray(),
            'audit'      => $this->database->table('audit_log')->orderBy('audit_id', 'asc')->get()->getResultArray(),
        ];
    }

    /**
     * Counts receiving audit entries without counting item fixture audit rows.
     */
    private function receiving_audit_count(): int
    {
        return $this->database->table('audit_log')->where('record_type', 'receiving')->countAllResults();
    }

    /**
     * Removes the receiving and audit rows created by this test.
     */
    private function remove_test_receivings(): void
    {
        $rows = $this->database->table('receivings')->select('receiving_id')->like('reference', $this->reference_prefix, 'after')->get()->getResultArray();
        $ids  = array_values(array_unique(array_merge($this->receiving_ids, array_map('intval', array_column($rows, 'receiving_id')))));
        if ($ids === []) {
            return;
        }
        $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $ids)->delete();
        $this->database->table('receivings_items')->whereIn('receiving_id', $ids)->delete();
        $this->database->table('receivings')->whereIn('receiving_id', $ids)->delete();
    }
}
