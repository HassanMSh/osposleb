<?php

namespace Tests;

use App\Models\Audit_log;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\ReportsOverview;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';

/**
 * Covers receiving audit snapshots and transaction rollback behavior.
 *
 * @internal
 */
final class ReceivingAuditLogDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $receiving_ids      = [];
    private array $item_ids           = [];
    private array $trigger_names      = [];
    private array $merchant_ids       = [];
    private array $saved_settings     = [];
    private int $employee_id          = 0;
    private int $other_employee_id    = 0;
    private int $location_id          = 0;
    private int $item_id              = 0;
    private int $merchant_id          = 0;
    private int $second_merchant_id   = 0;
    private string $reference_prefix  = '';
    private string $audit_table       = '';
    private string $audit_backup      = '';
    private bool $audit_table_renamed = false;

    /**
     * Connects to the test database, applies the migration, and creates receiving fixtures.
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

        (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
        $this->saved_settings                                               = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        config(OSPOS::class)->settings['receiving_cost_includes_vat']       = false;
        config(OSPOS::class)->settings['lbp_exchange_rate']                 = '90000';

        $administrator = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($administrator === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }
        $this->employee_id = (int) $administrator->person_id;

        $this->database->table('stock_locations')->insert([
            'location_name' => 'Audit location ' . bin2hex(random_bytes(3)),
            'deleted'       => 0,
        ]);
        $this->location_id = (int) $this->database->insertID();

        $this->reference_prefix   = 'audit-' . bin2hex(random_bytes(4));
        $this->audit_table        = $this->database->prefixTable('audit_log');
        $this->audit_backup       = $this->database->prefixTable('audit_log_backup_' . bin2hex(random_bytes(3)));
        $this->other_employee_id  = $this->createEmployee();
        $this->merchant_id        = $this->createMerchant('مؤسسة الاختبار الأولى');
        $this->second_merchant_id = $this->createMerchant('مؤسسة الاختبار الثانية');
        $this->item_id            = $this->createItem();
    }

    /**
     * Removes test audit lines and fixtures, restores database DDL, and resets settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            foreach ($this->trigger_names as $trigger_name) {
                $this->database->query('DROP TRIGGER IF EXISTS `' . $trigger_name . '`');
            }

            if ($this->audit_table_renamed) {
                $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
                $this->audit_table_renamed = false;
            }

            $this->database->transRollback();
            $this->removeTestReceivings();

            if ($this->database->tableExists('audit_log')) {
                $this->database->table('audit_log')
                    ->where('employee_id', $this->employee_id)
                    ->where('record_type', 'test')
                    ->where('record_id', $this->employee_id)
                    ->delete();
            }

            if ($this->item_ids !== []) {
                $this->database->table('item_quantities')->whereIn('item_id', $this->item_ids)->delete();
                $this->database->table('items_taxes')->whereIn('item_id', $this->item_ids)->delete();
                $this->database->table('items')->whereIn('item_id', $this->item_ids)->delete();
            }

            if ($this->location_id > 0) {
                $this->database->table('stock_locations')->where('location_id', $this->location_id)->delete();
            }

            foreach (array_merge($this->merchant_ids, [$this->other_employee_id]) as $person_id) {
                if ($person_id > 0) {
                    $this->database->table('suppliers')->where('person_id', $person_id)->delete();
                    $this->database->table('employees')->where('person_id', $person_id)->delete();
                    $this->database->table('people')->where('person_id', $person_id)->delete();
                }
            }

            (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
            (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
            $this->resetTransactionState();
        }

        if ($this->saved_settings !== []) {
            config(OSPOS::class)->settings = $this->saved_settings;
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Creates the table, drops it, and recreates it idempotently.
     */
    public function testMigrationRunsUpDownAndUp(): void
    {
        $migration = new \App\Database\Migrations\Migration_audit_log(Database::forge('tests'));
        $migration->up();
        $this->assertTrue($this->database->tableExists('audit_log'));
        $this->assertTrue($this->database->fieldExists('old_values', 'audit_log'));
        $this->assertTrue($this->database->fieldExists('new_values', 'audit_log'));

        $migration->down();
        $this->assertSame(0, (int) $this->database->query(
            'SELECT COUNT(*) AS table_count FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->audit_table],
        )->getRow()->table_count);
        $migration->up();
        $migration->up();
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
        $this->assertTrue($this->database->tableExists('audit_log'));
        $this->assertSame('InnoDB', $this->database->query(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->audit_table],
        )->getRow()->ENGINE);
        $index_names = array_column($this->database->query('SHOW INDEX FROM `' . $this->audit_table . '`')->getResultArray(), 'Key_name');
        $this->assertContains('audit_record_idx', $index_names);
        $this->assertContains('audit_created_at_idx', $index_names);
        $this->assertSame(0, (int) $this->database->query(
            'SELECT COUNT(*) AS foreign_key_count FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$this->audit_table],
        )->getRow()->foreign_key_count);
    }

    /**
     * Records finish snapshots for USD and LBP with merchant, free units, VAT, and item details.
     */
    public function testFinishWritesCompleteUsdAndLbpSnapshots(): void
    {
        $drawer_before = $this->drawerTotal()['receivings']['total'];

        foreach ([['USD', null], ['LBP', 7_920_000]] as [$currency, $lbp_total]) {
            $receiving_id = $this->saveReceiving($this->receivingItems(), $this->merchant_id, $currency, $lbp_total);
            $audit        = $this->auditFor($receiving_id, 'finish');
            $snapshot     = json_decode($audit['new_values'], true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame($this->employee_id, (int) $audit['employee_id']);
            $this->assertSame($this->employeeName($this->employee_id), $audit['employee_name']);
            $this->assertSame($currency, $snapshot['receiving']['currency']);
            if ($lbp_total === null) {
                $this->assertNull($snapshot['receiving']['lbp_total']);
            } else {
                $this->assertSame($lbp_total, (int) $snapshot['receiving']['lbp_total']);
            }
            $this->assertSame($this->merchant_id, $snapshot['receiving']['merchant']['id']);
            $this->assertSame('مؤسسة الاختبار الأولى', $snapshot['receiving']['merchant']['name']);
            $this->assertSame(80.0, (float) $snapshot['subtotal']);
            $this->assertSame(8.8, (float) $snapshot['vat']);
            $this->assertSame(88.8, (float) $snapshot['total']);
            $this->assertCount(1, $snapshot['lines']);
            $this->assertSame($this->item_id, $snapshot['lines'][0]['item_id']);
            $this->assertSame('AUDIT ITEM', $snapshot['lines'][0]['item_name']);
            $this->assertSame('audit-item', $snapshot['lines'][0]['item_number']);
            $this->assertSame($this->location_id, $snapshot['lines'][0]['location_id']);
            $this->assertStringStartsWith('Audit location ', $snapshot['lines'][0]['location_name']);
            $this->assertSame(5.0, (float) $snapshot['lines'][0]['quantity']);
            $this->assertSame(2.0, (float) $snapshot['lines'][0]['pack_size']);
            $this->assertSame(1.0, (float) $snapshot['lines'][0]['free_quantity']);
            $this->assertSame(10.0, (float) $snapshot['lines'][0]['price']);
            $this->assertSame(3.0, (float) $snapshot['lines'][0]['cost']);
            $this->assertSame(11.0, (float) $snapshot['lines'][0]['vat_rate']);
            $this->assertSame(8.8, (float) $snapshot['lines'][0]['vat_amount']);
            $this->assertSame(88.8, (float) $snapshot['lines'][0]['line_total']);
            $this->assertSame('Audit description', $snapshot['lines'][0]['description']);
            $this->assertSame('AUDIT-SERIAL', $snapshot['lines'][0]['serial_number']);
        }

        $quantity = $this->database->table('item_quantities')->where('item_id', $this->item_id)->where('location_id', $this->location_id)->get()->getRow('quantity');
        $cost     = $this->database->table('items')->where('item_id', $this->item_id)->get()->getRow('cost_price');
        $this->assertSame('30.000', $quantity);
        $this->assertSame('3.00', $cost);
        $this->assertEqualsWithDelta(177.6, $this->drawerTotal()['receivings']['total'] - $drawer_before, 0.001);
    }

    /**
     * Records saved VAT-inclusive receiving amounts in the row, detailed report, and audit snapshot.
     */
    public function testInclusiveReceivingUsesSavedVatForReportAndAuditTotals(): void
    {
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $drawer_before                                                = $this->drawerTotal()['receivings']['total'];
        $items                                                        = $this->receivingItems(5, 1, 11.10, 11);
        $items[1]['price_includes_vat']                               = true;
        $receiving_id                                                 = $this->saveReceiving($items, $this->merchant_id, 'USD', null);
        $line                                                         = $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $snapshot                                                     = json_decode($this->auditFor($receiving_id, 'finish')['new_values'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('1', $line['price_includes_vat']);
        $this->assertSame('8.80', $line['vat_amount']);
        $this->assertSame(1, $snapshot['lines'][0]['price_includes_vat']);
        $this->assertSame(8.8, (float) $snapshot['lines'][0]['vat_amount']);
        $this->assertSame(88.8, (float) $snapshot['lines'][0]['line_total']);
        $this->assertSame(80.0, (float) $snapshot['subtotal']);
        $this->assertSame(8.8, (float) $snapshot['vat']);
        $this->assertSame(88.8, (float) $snapshot['total']);

        $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
        $report = new \App\Models\Reports\Detailed_receivings();
        $report->create(['receiving_id' => $receiving_id]);
        $report_row = $report->getDataByReceivingId((string) $receiving_id);
        $this->assertSame(80.0, (float) $report_row['subtotal']);
        $this->assertSame(8.8, (float) $report_row['vat']);
        $this->assertSame(88.8, (float) $report_row['total']);
        $this->assertEqualsWithDelta(88.8, $this->drawerTotal()['receivings']['total'] - $drawer_before, 0.001);
    }

    /**
     * Writes finish audit lines for a return and a requisition.
     */
    public function testReturnAndRequisitionWriteAuditLines(): void
    {
        $return_items = $this->receivingItems(-1, 0, 10, 11);
        $return_id    = $this->saveReceiving($return_items, null, 'USD', null);
        $return_audit = $this->auditFor($return_id, 'finish');
        $return_data  = json_decode($return_audit['new_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-22.2, (float) $return_data['total']);
        $this->assertSame(-1.0, (float) $return_data['lines'][0]['quantity']);

        $requisition_id   = $this->saveReceiving($this->receivingItems(1, 0, 10, 11), null, 'USD', null, true);
        $requisition      = $this->auditFor($requisition_id, 'finish');
        $requisition_data = json_decode($requisition['new_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('receiving', $requisition['record_type']);
        $this->assertSame(['id' => null, 'name' => null], $requisition_data['receiving']['merchant']);
    }

    /**
     * Finishing a new receive updates each item's merchant once and records who changed it.
     */
    public function testNewReceiveSetsItemMerchantsAndReturnRequisitionAndNoMerchantDoNot(): void
    {
        $first_item_id       = $this->item_id;
        $second_item_id      = $this->createItem('-supplier');
        $items               = $this->receivingItems(1, 0, 10, 0);
        $items[1]['item_id'] = $first_item_id;
        $items[2]            = $items[1];
        $items[2]['line']    = 2;
        $items[2]['item_id'] = $second_item_id;

        $audit_counts_before = [];

        foreach ([$first_item_id, $second_item_id] as $item_id) {
            $audit_counts_before[$item_id] = $this->database->table('audit_log')
                ->where(['record_type' => 'item', 'record_id' => $item_id])
                ->countAllResults();
        }

        $receiving_id = $this->saveReceiving($items, $this->merchant_id, 'USD', null);

        foreach ([$first_item_id, $second_item_id] as $item_id) {
            $this->assertSame((string) $this->merchant_id, (string) $this->database->table('items')->where('item_id', $item_id)->get()->getRow('supplier_id'));
            $this->assertSame($audit_counts_before[$item_id] + 1, $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->countAllResults());
            $line = $this->database->table('audit_log')
                ->where(['record_type' => 'item', 'record_id' => $item_id])
                ->orderBy('audit_id', 'desc')
                ->get()
                ->getRowArray();
            $this->assertSame($this->employee_id, (int) $line['employee_id']);
            $old = json_decode($line['old_values'], true, 512, JSON_THROW_ON_ERROR);
            $new = json_decode($line['new_values'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertNull($old['supplier']);
            $this->assertSame(['id' => $this->merchant_id, 'name' => 'مؤسسة الاختبار الأولى'], $new['supplier']);
        }
        $this->assertSame(2, $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->countAllResults());

        $count_after_receive             = $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $first_item_id])->countAllResults();
        $no_merchant_items               = $this->receivingItems(1, 0, 10, 0);
        $no_merchant_items[1]['item_id'] = $first_item_id;
        $this->saveReceiving($no_merchant_items, null, 'USD', null);
        $this->assertSame((string) $this->merchant_id, (string) $this->database->table('items')->where('item_id', $first_item_id)->get()->getRow('supplier_id'));
        $this->assertSame($count_after_receive, $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $first_item_id])->countAllResults());

        $return_items               = $this->receivingItems(-1, 0, 10, 0);
        $return_items[1]['item_id'] = $first_item_id;
        $this->saveReceiving($return_items, $this->second_merchant_id, 'USD', null, false, true, true);
        $this->assertSame((string) $this->merchant_id, (string) $this->database->table('items')->where('item_id', $first_item_id)->get()->getRow('supplier_id'));

        $requisition_items               = $this->receivingItems(1, 0, 10, 0);
        $requisition_items[1]['item_id'] = $first_item_id;
        $this->saveReceiving($requisition_items, $this->second_merchant_id, 'USD', null, true);
        $this->assertSame((string) $this->merchant_id, (string) $this->database->table('items')->where('item_id', $first_item_id)->get()->getRow('supplier_id'));
    }

    /**
     * Orders distinct merchants by their latest receiving and ignores deleted merchants.
     */
    public function testRecentSupplierIdsUseLatestReceivingAndExcludeDeletedMerchants(): void
    {
        $third_merchant_id = $this->createMerchant('مؤسسة الاختبار الثالثة');
        $first_id          = $this->saveReceiving($this->receivingItems(1, 0, 10, 0), $this->merchant_id, 'USD', null);
        $deleted_id        = $this->saveReceiving($this->receivingItems(1, 0, 10, 0), $this->second_merchant_id, 'USD', null);
        $third_id          = $this->saveReceiving($this->receivingItems(1, 0, 10, 0), $third_merchant_id, 'USD', null);
        $older_id          = $this->saveReceiving($this->receivingItems(1, 0, 10, 0), $this->merchant_id, 'USD', null);

        $this->database->table('receivings')->where('receiving_id', $first_id)->update(['receiving_time' => '2034-01-01 00:00:00']);
        $this->database->table('receivings')->where('receiving_id', $deleted_id)->update(['receiving_time' => '2035-03-01 00:00:00']);
        $this->database->table('receivings')->where('receiving_id', $third_id)->update(['receiving_time' => '2035-02-01 00:00:00']);
        $this->database->table('receivings')->where('receiving_id', $older_id)->update(['receiving_time' => '2035-01-01 00:00:00']);
        $this->database->table('suppliers')->where('person_id', $this->second_merchant_id)->update(['deleted' => 1]);

        $this->assertSame([$third_merchant_id, $this->merchant_id], $this->receiving()->get_recent_supplier_ids(2));
        $this->assertSame([], $this->receiving()->get_recent_supplier_ids(0));
    }

    /**
     * Captures editable old and new values while attributing the change to the logged-in employee.
     */
    public function testEditCapturesChangedAndClearedMerchantAndNoopWritesNothing(): void
    {
        $receiving_id = $this->saveReceiving($this->receivingItems(), null, 'USD', null);
        $old_row      = $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $this->assertTrue($this->receiving()->update_with_audit($receiving_id, [
            'receiving_time' => '2031-01-02 03:04:05',
            'employee_id'    => $this->other_employee_id,
            'supplier_id'    => $this->merchant_id,
            'comment'        => 'تعليق جديد',
            'reference'      => 'reference-a',
        ], $this->employee_id));

        $edit = $this->auditFor($receiving_id, 'edit');
        $this->assertSame($this->employee_id, (int) $edit['employee_id']);
        $old_values = json_decode($edit['old_values'], true, 512, JSON_THROW_ON_ERROR);
        $new_values = json_decode($edit['new_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($old_row['receiving_time'], $old_values['receiving_time']);
        $this->assertSame($this->employee_id, $old_values['employee']['id']);
        $this->assertSame($this->other_employee_id, $new_values['employee']['id']);
        $this->assertSame($this->merchant_id, $new_values['merchant']['id']);
        $this->assertSame('مؤسسة الاختبار الأولى', $new_values['merchant']['name']);
        $this->assertSame('تعليق جديد', $new_values['comment']);
        $this->assertSame('reference-a', $new_values['reference']);

        $this->assertTrue($this->receiving()->update_with_audit($receiving_id, [
            'receiving_time' => '2031-01-02 03:04:05',
            'employee_id'    => $this->other_employee_id,
            'supplier_id'    => $this->second_merchant_id,
            'comment'        => 'تعليق جديد',
            'reference'      => 'reference-a',
        ], $this->employee_id));
        $change_merchant = $this->auditFor($receiving_id, 'edit', 1);
        $change_old      = json_decode($change_merchant['old_values'], true, 512, JSON_THROW_ON_ERROR);
        $change_new      = json_decode($change_merchant['new_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->merchant_id, $change_old['merchant']['id']);
        $this->assertSame($this->second_merchant_id, $change_new['merchant']['id']);

        $this->assertTrue($this->receiving()->update_with_audit($receiving_id, [
            'receiving_time' => '2031-01-02 03:04:05',
            'employee_id'    => $this->other_employee_id,
            'supplier_id'    => null,
            'comment'        => 'تعليق جديد',
            'reference'      => 'reference-a',
        ], $this->employee_id));
        $clear_merchant = $this->auditFor($receiving_id, 'edit', 2);
        $clear_old      = json_decode($clear_merchant['old_values'], true, 512, JSON_THROW_ON_ERROR);
        $clear_new      = json_decode($clear_merchant['new_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->second_merchant_id, $clear_old['merchant']['id']);
        $this->assertSame(['id' => null, 'name' => null], $clear_new['merchant']);

        $untouched_id = $this->saveReceiving($this->receivingItems(), null, 'USD', null);
        $untouched    = $this->database->table('receivings')->where('receiving_id', $untouched_id)->get()->getRowArray();
        $this->database->table('receivings')->where('receiving_id', $untouched_id)->update(['reference' => '']);
        $this->assertTrue($this->receiving()->update_with_audit($untouched_id, [
            'receiving_time' => $untouched['receiving_time'],
            'employee_id'    => $untouched['employee_id'],
            'supplier_id'    => null,
            'comment'        => $untouched['comment'],
            'reference'      => null,
        ], $this->employee_id));
        $this->assertSame(0, $this->auditCount($untouched_id, 'edit'), 'An empty reference saved as NULL is not a change.');

        $count_before_noop = $this->auditCount($receiving_id);
        $this->assertTrue($this->receiving()->update_with_audit($receiving_id, [
            'receiving_time' => '2031-01-02 03:04:05',
            'employee_id'    => $this->other_employee_id,
            'supplier_id'    => null,
            'comment'        => 'تعليق جديد',
            'reference'      => 'reference-a',
        ], $this->employee_id));
        $this->assertSame($count_before_noop, $this->auditCount($receiving_id));
        $this->assertFalse($this->receiving()->update_with_audit(999_999_999, [], $this->employee_id));
        $this->assertTrue($this->receiving()->delete_value(999_999_999, $this->employee_id));
    }

    /**
     * Retains full snapshots after deletion and writes one line for each batch deletion.
     */
    public function testDeleteKeepsCompleteSnapshotAndDeleteListWritesEachLine(): void
    {
        $items                = $this->receivingItems();
        $items[2]             = $items[1];
        $items[2]['line']     = 2;
        $items[2]['quantity'] = 3;
        $receiving_id         = $this->saveReceiving($items, $this->merchant_id, 'LBP', 7_920_000);
        $this->assertTrue($this->receiving()->delete_value($receiving_id, $this->employee_id));
        $this->assertSame(0, $this->database->table('receivings')->where('receiving_id', $receiving_id)->countAllResults());
        $audit    = $this->auditFor($receiving_id, 'delete');
        $snapshot = json_decode($audit['old_values'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('LBP', $snapshot['receiving']['currency']);
        $this->assertSame(7_920_000, (int) $snapshot['receiving']['lbp_total']);
        $this->assertSame($this->merchant_id, $snapshot['receiving']['merchant']['id']);
        $this->assertSame(120.0, (float) $snapshot['subtotal']);
        $this->assertSame(13.2, (float) $snapshot['vat']);
        $this->assertSame(133.2, (float) $snapshot['total']);
        $this->assertCount(2, $snapshot['lines']);
        $this->assertSame(1.0, (float) $snapshot['lines'][0]['free_quantity']);

        $first_id  = $this->saveReceiving($this->receivingItems(1), null, 'USD', null);
        $second_id = $this->saveReceiving($this->receivingItems(2), null, 'USD', null);
        $this->assertTrue($this->receiving()->delete_list([$first_id, $second_id], $this->employee_id));
        $this->assertSame(1, $this->auditCount($first_id, 'delete'));
        $this->assertSame(1, $this->auditCount($second_id, 'delete'));
    }

    /**
     * Rolls back finish, edit, and delete when the audit insert fails in the database.
     */
    public function testAuditInsertFailureRollsBackFinishEditAndDelete(): void
    {
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = true;
        $existing_id                                                        = $this->saveReceiving($this->receivingItems(1, 0, 3), null, 'USD', null);
        $batch_first                                                        = $this->saveReceiving($this->receivingItems(1), null, 'USD', null);
        $batch_second                                                       = $this->saveReceiving($this->receivingItems(2), null, 'USD', null);
        $before                                                             = $this->stockState();
        $drawer                                                             = $this->drawerTotal();
        $audit_count                                                        = $this->database->table($this->audit_table)->countAllResults();
        $this->database->query('RENAME TABLE `' . $this->audit_table . '` TO `' . $this->audit_backup . '`');
        $this->audit_table_renamed = true;

        $this->assertSame(-1, $this->saveReceiving($this->receivingItems(2, 0, 20), null, 'USD', null, false, false));
        $this->resetTransactionState();
        $this->assertFalse($this->receiving()->update_with_audit($existing_id, [
            'receiving_time' => '2032-05-06 07:08:09',
            'employee_id'    => $this->other_employee_id,
            'supplier_id'    => $this->merchant_id,
            'comment'        => 'failed edit',
            'reference'      => 'failed-edit',
        ], $this->employee_id));
        $this->resetTransactionState();
        $this->assertFalse($this->receiving()->delete_value($existing_id, $this->employee_id));
        $this->resetTransactionState();

        $this->assertSame($before, $this->stockState());
        $this->assertSame($drawer, $this->drawerTotal());
        $this->assertSame($audit_count, $this->database->table($this->audit_backup)->countAllResults());
        $this->assertSame(1, $this->database->table('receivings')->where('receiving_id', $existing_id)->countAllResults());
        $this->assertSame(1, $this->database->table('receivings_items')->where('receiving_id', $existing_id)->countAllResults());
        $this->assertSame(-1, $this->saveReceiving($this->receivingItems(1, 0, 20), $this->merchant_id, 'USD', null, false, false));
        $this->resetTransactionState();
        $this->assertNull($this->database->table('items')->where('item_id', $this->item_id)->get()->getRow('supplier_id'));
        $this->assertSame(0, $this->database->table('receivings')->where('reference', $this->reference_prefix . '-finish-failure')->countAllResults());

        $batch_before = $this->stockState();
        $this->assertFalse($this->receiving()->delete_list([$batch_first, $batch_second], $this->employee_id));
        $this->resetTransactionState();
        $this->assertSame($batch_before, $this->stockState());
        $this->assertSame($audit_count, $this->database->table($this->audit_backup)->countAllResults());
        $this->assertSame(1, $this->database->table('receivings')->where('receiving_id', $batch_first)->countAllResults());
        $this->assertSame(1, $this->database->table('receivings')->where('receiving_id', $batch_second)->countAllResults());
    }

    /**
     * Confirms database failures in each receiving write path leave no audit line or partial changes.
     */
    public function testReceivingWriteFailureDoesNotCreateAuditLines(): void
    {
        $existing_id = $this->saveReceiving($this->receivingItems(), null, 'USD', null);
        $this->assertSame(1, $this->database->table('receivings')->where('receiving_id', $existing_id)->countAllResults());
        $initial     = $this->stockState();
        $audit_count = $this->database->table('audit_log')->countAllResults();
        $drawer      = $this->drawerTotal();

        $this->createFailingTrigger('INSERT');
        $this->assertSame(-1, $this->saveReceiving($this->receivingItems(2), null, 'USD', null, false, false));
        $this->resetTransactionState();
        $this->dropFailingTrigger();
        $this->assertSame($audit_count, $this->database->table('audit_log')->countAllResults());
        $this->assertSame($initial, $this->stockState());
        $this->assertSame($drawer, $this->drawerTotal());
        $this->assertSame(1, $this->database->table('receivings')->where('receiving_id', $existing_id)->countAllResults(), 'The receiving disappeared after its failed edit.');

        $this->createFailingTrigger('UPDATE');
        $this->assertFalse($this->receiving()->update_with_audit($existing_id, [
            'receiving_time' => '2033-01-02 03:04:05',
            'employee_id'    => $this->other_employee_id,
            'supplier_id'    => $this->merchant_id,
            'comment'        => 'failed edit',
            'reference'      => 'failed-update',
        ], $this->employee_id));
        $this->resetTransactionState();
        $this->dropFailingTrigger();
        $this->assertSame($audit_count, $this->database->table('audit_log')->countAllResults());
        $this->assertSame($initial, $this->stockState());
        $this->assertSame($drawer, $this->drawerTotal());

        $this->createFailingTrigger('DELETE', 'receivings_items');
        $this->assertFalse($this->receiving()->delete_value($existing_id, $this->employee_id));
        $this->resetTransactionState();
        $this->dropFailingTrigger();
        $this->assertSame($audit_count, $this->database->table('audit_log')->countAllResults());
        $this->assertSame($initial, $this->stockState());
        $this->assertSame($drawer, $this->drawerTotal());
        $this->assertSame(1, $this->database->table('receivings')->where('receiving_id', $existing_id)->countAllResults(), json_encode($this->receivingTransactionState()));
    }

    /**
     * Substitutes malformed UTF-8 in JSON and fails for values JSON cannot encode.
     */
    public function testAuditJsonUsesUtf8SubstitutionAndReturnsFalseForEncodingErrors(): void
    {
        $audit = new Audit_log($this->database);
        $this->assertTrue($audit->insert([
            'employee_id' => $this->employee_id,
            'action'      => 'edit',
            'record_type' => 'test',
            'record_id'   => $this->employee_id,
            'new_values'  => ['text' => "bad \xFF bytes"],
        ]));
        $stored = $this->database->table('audit_log')->where('record_type', 'test')->get()->getRow('new_values');
        $this->assertStringContainsString('�', $stored);
        $this->assertFalse($audit->insert([
            'employee_id' => $this->employee_id,
            'action'      => 'edit',
            'record_type' => 'test',
            'record_id'   => $this->employee_id,
            'new_values'  => ['not_json' => INF],
        ]));
    }

    /**
     * Exposes only its constructor and insert method, with no audit edit or delete method.
     */
    public function testAuditLogHasNoPublicUpdateOrDeleteMethod(): void
    {
        $public_methods = array_values(array_filter(
            array_map(static fn ($method): string => $method->getName(), (new ReflectionClass(Audit_log::class))->getMethods()),
            static fn (string $method): bool => $method !== '__construct',
        ));
        sort($public_methods);
        $this->assertSame(['insert'], $public_methods);
    }

    /**
     * Saves one receiving with a single item and tracks its audit-related cleanup ID.
     */
    private function saveReceiving(array $items, ?int $merchant_id, string $currency, ?int $lbp_total, bool $requisition = false, bool $track = true, bool $return = false): int
    {
        $reference = $this->reference_prefix . '-' . bin2hex(random_bytes(3));
        if (! $track) {
            $reference = $this->reference_prefix . '-finish-failure';
        }

        $receiving_id = $this->receiving()->save_value(
            $items,
            $merchant_id,
            $this->employee_id,
            'Audit comment',
            $reference,
            'Cash',
            NEW_ENTRY,
            $lbp_total,
            90_000,
            $currency,
            $requisition,
            $return,
        );

        if ($receiving_id > 0 && $track) {
            $this->receiving_ids[] = $receiving_id;
        }

        return $receiving_id;
    }

    /**
     * Builds a receiving line with configurable quantity and unit price.
     */
    private function receivingItems(float $quantity = 5, float $free_quantity = 1, float $price = 10, float $vat_rate = 11): array
    {
        return [1 => [
            'item_id'            => $this->item_id,
            'line'               => 1,
            'description'        => 'Audit description',
            'serialnumber'       => 'AUDIT-SERIAL',
            'quantity'           => $quantity,
            'receiving_quantity' => 2,
            'discount'           => '0.00',
            'discount_type'      => PERCENT,
            'price'              => $price,
            'item_location'      => $this->location_id,
            'free_quantity'      => $free_quantity,
            'vat_rate'           => $vat_rate,
        ]];
    }

    /**
     * Returns one raw audit row for the given receiving and action.
     */
    private function auditFor(int $receiving_id, string $action, int $offset = 0): array
    {
        $rows = $this->database->table('audit_log')
            ->where('record_type', 'receiving')
            ->where('record_id', $receiving_id)
            ->where('action', $action)
            ->orderBy('audit_id', 'asc')
            ->get()
            ->getResultArray();

        $this->assertArrayHasKey($offset, $rows);

        return $rows[$offset];
    }

    /**
     * Counts audit rows for a receiving, optionally restricted to one action.
     */
    private function auditCount(int $receiving_id, ?string $action = null): int
    {
        $builder = $this->database->table('audit_log')->where('record_type', 'receiving')->where('record_id', $receiving_id);
        if ($action !== null) {
            $builder->where('action', $action);
        }

        return $builder->countAllResults();
    }

    /**
     * Creates a stock item with a known starting quantity and cost.
     */
    private function createItem(string $suffix = ''): int
    {
        $item_data = [
            'name'                  => 'AUDIT ITEM' . $suffix,
            'category'              => 'Audit test',
            'supplier_id'           => null,
            'item_number'           => 'audit-item' . $suffix,
            'description'           => 'Audit test item',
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
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create the audit test item: ' . json_encode([
                'database_error'     => $this->database->error(),
                'transaction_depth'  => $this->database->transDepth,
                'transaction_status' => $this->database->transStatus(),
            ]));
        }

        $this->item_id    = (int) $item_data['item_id'];
        $this->item_ids[] = $this->item_id;
        $quantity_data    = ['quantity' => 10, 'item_id' => $this->item_id, 'location_id' => $this->location_id];
        if (! (new Item_quantity())->save_value($quantity_data, $this->item_id, $this->location_id)) {
            throw new RuntimeException('Unable to create the audit test stock row.');
        }

        return $this->item_id;
    }

    /**
     * Creates a merchant with an encoded Arabic company name.
     */
    private function createMerchant(string $name): int
    {
        $this->database->table('people')->insert($this->personData($name, 'Merchant'));
        $person_id            = (int) $this->database->insertID();
        $this->merchant_ids[] = $person_id;
        $this->database->table('suppliers')->insert([
            'person_id'      => $person_id,
            'company_name'   => htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'agency_name'    => '',
            'account_number' => null,
            'deleted'        => 0,
            'category'       => GOODS_SUPPLIER,
            'tax_id'         => '',
        ]);

        return $person_id;
    }

    /**
     * Creates a second employee for the receiving editor's employee selector.
     */
    private function createEmployee(): int
    {
        $this->database->table('people')->insert($this->personData('Chosen', 'Employee'));
        $person_id = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'username'  => 'audit-test-' . bin2hex(random_bytes(4)),
            'password'  => password_hash('audit-test-password', PASSWORD_DEFAULT),
            'person_id' => $person_id,
            'deleted'   => 0,
        ]);

        return $person_id;
    }

    /**
     * Builds the required people columns used by temporary test employees and merchants.
     */
    private function personData(string $first_name, string $last_name): array
    {
        return [
            'first_name'   => $first_name,
            'last_name'    => $last_name,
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
    }

    /**
     * Returns the receiving model bound to the default test connection.
     */
    private function receiving(): Receiving
    {
        return new Receiving();
    }

    /**
     * Returns stock, cost, and inventory-history values used to check rollback.
     */
    private function stockState(): array
    {
        $quantity = $this->database->table('item_quantities')->where('item_id', $this->item_id)->where('location_id', $this->location_id)->get()->getRow('quantity');
        $cost     = $this->database->table('items')->where('item_id', $this->item_id)->get()->getRow('cost_price');
        $history  = $this->database->table('inventory')
            ->where('trans_items', $this->item_id)
            ->orderBy('trans_id', 'asc')
            ->get()
            ->getResultArray();

        return ['quantity' => $quantity, 'cost' => $cost, 'inventory_history' => $history];
    }

    /**
     * Returns today's drawer amount, including its cash receiving component.
     */
    private function drawerTotal(): array
    {
        $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable(), true);

        return $overview['drawer_cash'];
    }

    /**
     * Returns the receiving model connection's transaction depth and status.
     */
    private function receivingTransactionState(): array
    {
        $model      = $this->receiving();
        $property   = new ReflectionProperty($model, 'db');
        $connection = $property->getValue($model);

        return ['depth' => $connection->transDepth, 'status' => $connection->transStatus()];
    }

    /**
     * Rolls back any leftover test transactions and resets strict transaction status flags.
     */
    private function resetTransactionState(): void
    {
        $model      = $this->receiving();
        $property   = new ReflectionProperty($model, 'db');
        $connection = $property->getValue($model);

        while ($connection->transDepth > 0) {
            if (! $connection->transRollback()) {
                break;
            }
        }
        $connection->resetTransStatus();

        while ($this->database->transDepth > 0) {
            if (! $this->database->transRollback()) {
                break;
            }
        }
        $this->database->resetTransStatus();
    }

    /**
     * Returns the receiving model's current transaction depth and status for failure assertions.
     */
    /**
     * Reads the current saved name for the employee who acted on the receiving.
     */
    private function employeeName(int $employee_id): string
    {
        $person = $this->database->table('people')->where('person_id', $employee_id)->get()->getRowArray();

        return trim($person['first_name'] . ' ' . $person['last_name']);
    }

    /**
     * Creates a trigger that fails the next selected receiving write.
     */
    private function createFailingTrigger(string $event, string $table_name = 'receivings'): void
    {
        $trigger_name = 'audit_fail_' . strtolower($event) . '_' . bin2hex(random_bytes(3));
        $table        = $this->database->prefixTable($table_name);
        $this->database->query('CREATE TRIGGER `' . $trigger_name . '` BEFORE ' . $event . ' ON `' . $table . '` FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'audit test failure\'');
        $this->trigger_names[] = $trigger_name;
    }

    /**
     * Removes the trigger created for the current database failure check.
     */
    private function dropFailingTrigger(): void
    {
        $trigger_name = array_pop($this->trigger_names);
        if ($trigger_name !== null) {
            $this->database->query('DROP TRIGGER IF EXISTS `' . $trigger_name . '`');
        }
    }

    /**
     * Removes all test receiving rows and matching inventory history through the raw connection.
     */
    private function removeTestReceivings(): void
    {
        $rows = $this->database->table('receivings')
            ->select('receiving_id')
            ->like('reference', $this->reference_prefix, 'after')
            ->get()
            ->getResultArray();
        $ids = array_values(array_unique(array_merge($this->receiving_ids, array_map('intval', array_column($rows, 'receiving_id')))));
        if ($ids === []) {
            return;
        }

        if ($this->database->tableExists('audit_log')) {
            $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $ids)->delete();
        }
        $this->database->table('receivings_items')->whereIn('receiving_id', $ids)->delete();
        $this->database->table('receivings')->whereIn('receiving_id', $ids)->delete();
        $this->database->table('inventory')->groupStart()
            ->whereIn('trans_comment', array_merge(array_map(static fn (int $id): string => 'RECV ' . $id, $ids), array_map(static fn (int $id): string => 'Deleting receiving ' . $id, $ids)))
            ->groupEnd()
            ->delete();
    }
}
