<?php

namespace Tests;

use App\Controllers\Cashups as CashupsController;
use App\Controllers\Reports;
use App\Controllers\Reports_overview;
use App\Controllers\Sales as SalesController;
use App\Controllers\Secure_Controller;
use App\Libraries\Barcode_lib;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Cashup;
use App\Models\Customer;
use App\Models\Customer_rewards;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\Sale;
use App\Models\Stock_location;
use Closure;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Checks that report reads use non-locking isolation while saved writes retain the session default.
 *
 * @internal
 */
final class ReportIsolationDatabaseTest extends CIUnitTestCase
{
    private const SNAPSHOT_DAY = '2037-12-30';

    private ?BaseConnection $database       = null;
    private ?BaseConnection $lock_database  = null;
    private ?BaseConnection $write_database = null;
    private array $saved_settings           = [];
    private array $saved_session            = [];
    private int $saved_lock_timeout         = 0;
    private int $employee_id                = 0;
    private int $location_id                = 0;
    private int $item_id                    = 0;
    private int $customer_id                = 0;
    private array $sale_ids                 = [];
    private array $receiving_ids            = [];

    /**
     * Connects to the test database and selects an employee with Reports access for secured constructors.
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

        $this->saved_settings          = config(OSPOS::class)->settings;
        $this->saved_session           = $_SESSION ?? [];
        $this->saved_lock_timeout      = (int) $this->database->query('SELECT @@innodb_lock_wait_timeout AS timeout')->getRow()->timeout;
        config(OSPOS::class)->settings = array_merge($this->saved_settings, [
            'barcode_generate_if_empty'         => '0',
            'date_or_time_format'               => '',
            'lbp_exchange_rate'                 => '90000',
            'receiving_calculate_average_price' => false,
            'receiving_cost_includes_vat'       => false,
            'quantity_decimals'                 => 3,
            'currency_decimals'                 => 2,
        ]);

        $report_employee = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->join('permissions', 'permissions.permission_id = grants.permission_id')
            ->where('employees.deleted', 0)
            ->groupStart()
            ->where('grants.permission_id', 'reports')
            ->orGroupStart()
            ->like('grants.permission_id', 'reports_', 'after')
            ->where('permissions.module_id', 'reports')
            ->groupEnd()
            ->groupEnd()
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($report_employee === null) {
            throw new RuntimeException('The test database has no active employee with Reports access.');
        }
        $this->employee_id = (int) $report_employee->person_id;

        $location = $this->database->table('stock_locations')
            ->where('deleted', 0)
            ->orderBy('location_id', 'asc')
            ->get()
            ->getRow();
        if ($location === null) {
            throw new RuntimeException('The test database has no active stock location.');
        }
        $this->location_id = (int) $location->location_id;
        session()->set('person_id', $this->employee_id);
        $this->set_isolation('REPEATABLE-READ');

        helper(['currency', 'sale', 'tabular']);
    }

    /**
     * Removes every fixture row, drops per-connection report tables, and restores the test session state.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            (new Sales_snapshot())->drop();
        }

        if ($this->lock_database !== null) {
            try {
                $this->lock_database->transRollback();
                $this->lock_database->close();
            } catch (Throwable) {
                // The lock connection may already have been closed after a failed lock test.
            }
            $this->lock_database = null;
        }

        if ($this->write_database !== null) {
            try {
                $this->write_database->transRollback();
                $this->write_database->close();
            } catch (Throwable) {
                // The write connection may already be closed after a failed insert.
            }
            $this->write_database = null;
        }

        if ($this->database !== null) {
            $this->database->transException(false)->resetTransStatus();
            $this->set_isolation('REPEATABLE-READ');
            $this->drop_temporary_tables();

            if ($this->sale_ids !== []) {
                if ($this->database->tableExists('audit_log')) {
                    $this->database->table('audit_log')->where('record_type', 'sale')->whereIn('record_id', $this->sale_ids)->delete();
                }

                foreach (['sales_items_taxes', 'sales_taxes', 'sales_payments', 'sales_items'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->sale_ids)->delete();
                }
                $this->database->table('sales')->whereIn('sale_id', $this->sale_ids)->delete();
            }

            if ($this->receiving_ids !== []) {
                if ($this->database->tableExists('audit_log')) {
                    $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $this->receiving_ids)->delete();
                }
                $this->database->table('receivings_items')->whereIn('receiving_id', $this->receiving_ids)->delete();
                $this->database->table('receivings')->whereIn('receiving_id', $this->receiving_ids)->delete();
            }

            if ($this->item_id > 0) {
                if ($this->database->tableExists('audit_log')) {
                    $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $this->item_id])->delete();
                }

                foreach (['item_barcodes', 'item_offers', 'item_quantities', 'inventory', 'items_taxes'] as $table) {
                    $column = $table === 'inventory' ? 'trans_items' : 'item_id';
                    $this->database->table($table)->where($column, $this->item_id)->delete();
                }
                $this->database->table('items')->where('item_id', $this->item_id)->delete();
            }

            if ($this->customer_id > 0) {
                $this->database->table('customers')->where('person_id', $this->customer_id)->delete();
                $this->database->table('people')->where('person_id', $this->customer_id)->delete();
            }

            $this->database->query('SET SESSION innodb_lock_wait_timeout = ' . max(1, $this->saved_lock_timeout));
            $this->database->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        if ($this->database !== null) {
            Services::resetSingle('request');
            config(OSPOS::class)->settings = $this->saved_settings;
            $_SESSION                      = $this->saved_session;
        }
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Verifies both real report constructors change the request connection to READ COMMITTED.
     */
    public function testReportConstructorsReadFiguresWithoutLocks(): void
    {
        $this->assertSame('REPEATABLE-READ', $this->isolation());
        $request = new IncomingRequest(new App(), new URI('http://localhost/reports/summary_sales/' . self::SNAPSHOT_DAY . '/' . self::SNAPSHOT_DAY . '/complete/all'), null, new UserAgent());
        Services::injectMock('request', $request);
        $this->ensure_base_fixtures();
        $first = $this->save_snapshot_sale($this->get_write_database(), self::SNAPSHOT_DAY . ' 12:00:00');
        $this->discard_output(static fn () => new Reports());
        $this->assertSame('READ-COMMITTED', $this->isolation());

        // A sale finished after the report was opened is not in its figures.
        $second = $this->save_snapshot_sale($this->get_write_database(), self::SNAPSHOT_DAY . ' 12:00:00');
        $this->assertSame([$first], $this->snapshot_sale_ids([$first, $second]));
        (new Sales_snapshot())->drop();
        $this->assertSame([$first, $second], $this->snapshot_sale_ids([$first, $second]));

        $this->set_isolation('REPEATABLE-READ');
        $this->discard_output(static fn () => new Reports_overview());
        $this->assertSame('READ-COMMITTED', $this->isolation());
    }

    /**
     * Verifies each listed Sales and Cashups read path changes isolation after its permission check or at entry.
     */
    public function testSalesAndCashupReadRequestsUseReadCommitted(): void
    {
        $sale_id = $this->ensure_sale_fixture();
        $today   = date('Y-m-d');

        $this->set_isolation('REPEATABLE-READ');
        $this->discard_output(fn () => $this->make_sales_controller()->getRow($sale_id));
        $this->assertSame('READ-COMMITTED', $this->isolation());
        $this->drop_temporary_tables();

        $this->set_isolation('REPEATABLE-READ');
        $query  = ['start_date' => $today, 'end_date' => $today, 'totals' => '1', 'limit' => '1000'];
        $search = fn (): array => json_decode((string) $this->make_sales_controller($query)->getSearch()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $before = $search();
        $this->assertContains($sale_id, array_map('intval', array_column($before['rows'], 'sale_id')));

        // By hand: the later $12.21 sale must be absent from Sold, the page, and its footer until the next request.
        $later_sale_id = 0;
        $snapshot      = new class (function () use (&$later_sale_id, $today): void {
            $later_sale_id = $this->save_snapshot_sale($this->get_write_database(), $today . ' 12:00:00');
        }) extends Sales_snapshot {
            public function __construct(private readonly Closure $afterTake)
            {
                parent::__construct();
            }

            public function hold(string $start_date, string $end_date, ?int $employee_id = null): void
            {
                parent::hold($start_date, $end_date, $employee_id);
                ($this->afterTake)();
            }
        };
        Factories::injectMock('models', Sales_snapshot::class, $snapshot);
        $during = $search();
        Factories::injectMock('models', Sales_snapshot::class, new Sales_snapshot());
        $this->assertGreaterThan(0, $later_sale_id);
        $this->assertSame($before, $during);
        $this->assertSame($before['figures']['sold'], $during['figures']['sold']);
        $this->assertNotContains($later_sale_id, array_map('intval', array_column($during['rows'], 'sale_id')));
        $before_total_row = array_values(array_filter($before['rows'], static fn (array $row): bool => $row['sale_id'] === '-'))[0];
        $during_total_row = array_values(array_filter($during['rows'], static fn (array $row): bool => $row['sale_id'] === '-'))[0];
        $this->assertSame($before_total_row, $during_total_row);

        // The next answer includes the later sale in Sold, the rows, and the whole-period footer.
        $after = $search();
        $this->assertSame($before['total'] + 1, $after['total']);
        $this->assertContains($later_sale_id, array_map('intval', array_column($after['rows'], 'sale_id')));
        $this->assertNotSame($during['figures']['sold'], $after['figures']['sold']);
        $after_total_row = array_values(array_filter($after['rows'], static fn (array $row): bool => $row['sale_id'] === '-'))[0];
        $this->assertNotSame($during_total_row['amount_due'], $after_total_row['amount_due']);
        $this->assertSame('READ-COMMITTED', $this->isolation());
        $this->drop_temporary_tables();

        $this->set_isolation('REPEATABLE-READ');
        $editController = $this->make_sales_controller();
        $this->discard_output(static fn () => $editController->getEdit($sale_id));
        $this->assertSame('READ-COMMITTED', $this->isolation());
        $this->drop_temporary_tables();

        $this->set_isolation('REPEATABLE-READ');
        $periodController = $this->make_sales_controller();
        (new ReflectionMethod(SalesController::class, 'getPeriodReportsModel'))->invoke($periodController);
        $this->assertSame('READ-COMMITTED', $this->isolation());

        $this->drop_temporary_tables();
        $this->set_isolation('REPEATABLE-READ');
        (new ReflectionMethod(SalesController::class, 'getPeriodReportsModel'))->invoke($periodController);
        $this->assertSame('REPEATABLE-READ', $this->isolation());

        $this->drop_temporary_tables();
        $this->set_isolation('REPEATABLE-READ');
        $receiptController = $this->make_sales_controller();
        $receiptData       = (new ReflectionMethod(SalesController::class, '_load_sale_data'))->invoke($receiptController, $sale_id, true);
        $this->assertSame($sale_id, $receiptData['sale_id_num']);
        $this->assertSame('READ-COMMITTED', $this->isolation());
        $this->drop_temporary_tables();

        $this->set_isolation('REPEATABLE-READ');
        $cashupsController = $this->make_cashups_controller();
        $this->discard_output(static fn () => $cashupsController->getView());
        $this->assertSame('READ-COMMITTED', $this->isolation());
    }

    /**
     * Verifies a real sale save, delivery save, and customer stats read leave session isolation at REPEATABLE READ.
     */
    public function testWritesAndCustomerStatsKeepRepeatableReadSession(): void
    {
        $this->ensure_base_fixtures();

        $this->set_isolation('REPEATABLE-READ');
        $this->assertGreaterThan(0, $this->save_sale());
        $this->assertSame('REPEATABLE-READ', $this->isolation());

        $this->set_isolation('REPEATABLE-READ');
        $this->assertGreaterThan(0, $this->save_receiving());
        $this->assertSame('REPEATABLE-READ', $this->isolation());

        $this->set_isolation('REPEATABLE-READ');
        (new Customer())->get_stats($this->customer_id);
        $this->assertSame('REPEATABLE-READ', $this->isolation());
    }

    /**
     * Checks the hand-calculated old figures remain fixed across a second connection's complete saved sale.
     * Ten sales each have $11.10 before 10% VAT ($1.11), so the old subtotal, VAT, total, and pounds are
     * $111.00, $11.10, $122.10, and 10 * $12.21 * 90,000 = 10,989,000 LL. The eleventh adds $12.21.
     */
    public function testSalesSnapshotKeepsReportRowsFootersAndPaymentsOnOneSaleSet(): void
    {
        $this->ensure_base_fixtures();

        for ($sale = 0; $sale < 10; $sale++) {
            $this->save_snapshot_sale($this->database, self::SNAPSHOT_DAY . ' 12:00:00');
        }

        $inputs   = ['start_date' => self::SNAPSHOT_DAY, 'end_date' => self::SNAPSHOT_DAY, 'sale_type' => 'complete', 'location_id' => 'all'];
        $snapshot = new Sales_snapshot();
        $snapshot->take(self::SNAPSHOT_DAY, self::SNAPSHOT_DAY);
        $this->save_snapshot_sale($this->get_write_database(), self::SNAPSHOT_DAY . ' 12:00:00');

        $this->assert_snapshot_figures($inputs, 10, 111.00, 11.10, 122.10, 10_989_000);

        $snapshot->drop();
        $this->drop_temporary_tables();
        $this->assert_snapshot_figures($inputs, 11, 122.10, 12.21, 134.31, 12_087_900);
    }

    /**
     * Keeps the footer on the same paid sales lines as the daily rows without taking a sales snapshot.
     */
    public function testSummarySalesFooterKeepsTheSalesOfTheRowsWithoutSnapshot(): void
    {
        $this->ensure_base_fixtures();

        for ($sale = 0; $sale < 10; $sale++) {
            $this->save_snapshot_sale($this->database, self::SNAPSHOT_DAY . ' 12:00:00');
        }

        $inputs  = ['start_date' => self::SNAPSHOT_DAY, 'end_date' => self::SNAPSHOT_DAY, 'sale_type' => 'complete', 'location_id' => 'all'];
        $summary = new Summary_sales();
        $rows    = $summary->getData($inputs);
        $this->assertSame(10, (int) $rows[0]['sales']);
        $this->assertEqualsWithDelta(122.10, (float) $rows[0]['total'], 0.0001);

        $this->save_snapshot_sale($this->get_write_database(), self::SNAPSHOT_DAY . ' 12:00:00');
        $footer = $summary->getSummaryData($inputs);

        $this->assertEqualsWithDelta(10, (float) $rows[0]['sales'], 0.0001);
        $this->assertEqualsWithDelta(122.10, (float) $footer['total'], 0.0001);
        $this->assertEqualsWithDelta((float) $rows[0]['total'], (float) $footer['total'], 0.0001);
    }

    /**
     * Checks date-only and encoded timestamp snapshot filters include both inclusive day edges and exclude adjacent rows.
     */
    public function testSalesSnapshotUsesBothReportDateFilterModesAndCanBeRetaken(): void
    {
        $this->ensure_base_fixtures();
        $writer = $this->get_write_database();
        $times  = [
            '2038-01-09 23:59:59',
            '2038-01-10 00:00:00',
            '2038-01-10 23:59:59',
            '2038-01-11 00:00:00',
            '2038-01-11 23:59:59',
            '2038-01-12 00:00:00',
        ];
        $sale_ids = [];

        foreach ($times as $time) {
            $sale_ids[] = $this->save_snapshot_sale($writer, $time);
        }

        $expected = array_slice($sale_ids, 1, 4);
        $snapshot = new Sales_snapshot();
        $snapshot->take('2038-01-10', '2038-01-11');
        $date_ids = $this->snapshot_sale_ids($sale_ids);
        $snapshot->take('2038-01-10', '2038-01-11');
        $this->assertSame($expected, $this->snapshot_sale_ids($sale_ids));
        $snapshot->drop();

        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot->take('2038-01-10%2000%3A00%3A00', '2038-01-11%2023%3A59%3A59');
        $timestamp_ids = $this->snapshot_sale_ids($sale_ids);

        $date_report_ids = array_map('intval', array_column(
            $writer->table('sales')->select('sale_id')->whereIn('sale_id', $sale_ids)
                ->where('DATE(sale_time) BETWEEN ' . $writer->escape('2038-01-10') . ' AND ' . $writer->escape('2038-01-11'), null, false)
                ->orderBy('sale_id')->get()->getResultArray(),
            'sale_id',
        ));
        $timestamp_report_ids = array_map('intval', array_column(
            $writer->table('sales')->select('sale_id')->whereIn('sale_id', $sale_ids)
                ->where('sale_time BETWEEN ' . $writer->escape('2038-01-10 00:00:00') . ' AND ' . $writer->escape('2038-01-11 23:59:59'), null, false)
                ->orderBy('sale_id')->get()->getResultArray(),
            'sale_id',
        ));

        $this->assertSame($expected, $date_ids);
        $this->assertSame($expected, $timestamp_ids);
        $this->assertSame($expected, $date_report_ids);
        $this->assertSame($expected, $timestamp_report_ids);
    }

    /**
     * Confirms drop removes only the temporary shadow and keeps the source sales table intact.
     */
    public function testSalesSnapshotDropLeavesRealSalesInPlace(): void
    {
        $this->ensure_base_fixtures();
        $this->save_snapshot_sale($this->database, self::SNAPSHOT_DAY . ' 12:00:00');
        $this->save_snapshot_sale($this->database, '2038-03-01 12:00:00');
        $sales_before = $this->database->table('sales')->countAllResults();

        $snapshot = new Sales_snapshot();
        $snapshot->take(self::SNAPSHOT_DAY, self::SNAPSHOT_DAY);
        $snapshot->drop();

        $this->assertSame($sales_before, $this->database->table('sales')->countAllResults());
    }

    /**
     * Proves the report temp-table query finishes with the helper and times out under the unchanged default.
     */
    public function testSaleReportTempTableDoesNotWaitOnLockedItem(): void
    {
        $sale_id = $this->ensure_sale_fixture();
        $this->lockItemForReport($sale_id);
        $this->database->query('SET SESSION innodb_lock_wait_timeout = 1');

        $this->set_isolation('REPEATABLE-READ');
        $this->invoke_read_without_locks($this->make_sales_controller());
        $this->assertSame('READ-COMMITTED', $this->isolation());
        (new Sale())->create_temp_table(['start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d')]);

        $this->drop_temporary_tables();
        $this->set_isolation('REPEATABLE-READ');
        $this->assertLockTimeout(static fn () => (new Sale())->create_temp_table(['start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d')]));
    }

    /**
     * Proves Customer stats uses one READ COMMITTED transaction before its temporary-table read.
     */
    public function testCustomerStatsTempTableDoesNotWaitOnLockedSale(): void
    {
        $sale_id = $this->ensure_sale_fixture();
        $this->lockSaleForCustomerStats($sale_id);
        $this->database->query('SET SESSION innodb_lock_wait_timeout = 1');

        $this->set_isolation('REPEATABLE-READ');
        (new Customer())->get_stats($this->customer_id);
        $this->assertSame('REPEATABLE-READ', $this->isolation());

        $this->drop_temporary_tables();
        $this->set_isolation('REPEATABLE-READ');
        $this->assertLockTimeout(function (): void {
            $this->assertTrue($this->database->transException(true)->transBegin());

            try {
                (new Customer())->get_stats($this->customer_id);
            } finally {
                $this->database->transRollback();
            }
        });
        $this->drop_temporary_tables();
    }

    /**
     * Builds a Sales controller without its constructor and supplies real model and library dependencies.
     *
     * @param array<string, scalar|null> $get
     */
    private function make_sales_controller(array $get = []): SalesController
    {
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $employee   = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(true);
        $employee->method('get_info')->willReturn((object) ['first_name' => 'Test', 'last_name' => 'Cashier']);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $this->employee_id, 'username' => 'admin']);

        $request = new IncomingRequest(new App(), new URI('/sales/test'), null, new UserAgent());
        $request->setGlobal('get', $get);
        $request->setGlobal('request', $get);

        $this->set_controller_property($controller, 'request', $request);
        $this->set_controller_property($controller, 'response', service('response'));
        $this->set_controller_property($controller, 'session', session());
        $this->set_controller_property($controller, 'employee', $employee);
        $this->set_controller_property($controller, 'sale_lib', new Sale_lib());
        $this->set_controller_property($controller, 'tax_lib', new Tax_lib());
        $this->set_controller_property($controller, 'barcode_lib', new Barcode_lib());
        $this->set_controller_property($controller, 'customer', new Customer());
        $this->set_controller_property($controller, 'customer_rewards', new Customer_rewards());
        $this->set_controller_property($controller, 'sale', new Sale());
        $this->set_controller_property($controller, 'stock_location', new Stock_location());
        $this->set_controller_property($controller, 'config', config(OSPOS::class)->settings);
        session()->set('person_id', $this->employee_id);

        return $controller;
    }

    /**
     * Builds Cashups without its constructor, keeping the form action on its real database models.
     */
    private function make_cashups_controller(): CashupsController
    {
        $controller = (new ReflectionClass(CashupsController::class))->newInstanceWithoutConstructor();
        $this->set_controller_property($controller, 'session', session());
        $this->set_controller_property($controller, 'employee', new Employee());
        $this->set_controller_property($controller, 'cashup', new Cashup());
        $this->set_controller_property($controller, 'expense', new Expense());
        $this->set_controller_property($controller, 'summary_payments', new Summary_payments());
        $this->set_controller_property($controller, 'config', config(OSPOS::class)->settings);

        return $controller;
    }

    /**
     * Creates the item and customer shared by one test's sale and delivery fixtures.
     */
    private function ensure_base_fixtures(): void
    {
        if ($this->item_id === 0) {
            $item_data = [
                'name'                  => 'Report isolation fixture',
                'category'              => 'Report isolation',
                'supplier_id'           => null,
                'item_number'           => 'report-isolation-' . bin2hex(random_bytes(5)),
                'description'           => 'Report isolation test',
                'cost_price'            => '1.00',
                'unit_price'            => '2.00',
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
            $item_saved    = (new Item())->save_value($item_data, NEW_ENTRY, true);
            $this->item_id = (int) ($item_data['item_id'] ?? 0);
            if (! $item_saved) {
                throw new RuntimeException('Unable to create the report isolation item fixture.');
            }
            if (! (new Item_quantity())->save_value(['item_id' => $this->item_id, 'location_id' => $this->location_id, 'quantity' => 50], $this->item_id, $this->location_id)) {
                throw new RuntimeException('Unable to create the report isolation quantity fixture.');
            }
            $this->database->table('inventory')->insert([
                'trans_date'      => date('Y-m-d H:i:s'),
                'trans_items'     => $this->item_id,
                'trans_user'      => $this->employee_id,
                'trans_location'  => $this->location_id,
                'trans_comment'   => 'Report isolation starting stock',
                'trans_inventory' => 50,
            ]);
        }

        if ($this->customer_id === 0) {
            $this->database->table('people')->insert([
                'first_name'   => 'Report',
                'last_name'    => 'Isolation',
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
            $this->customer_id = (int) $this->database->insertID();
            $this->database->table('customers')->insert([
                'person_id'      => $this->customer_id,
                'company_name'   => 'Report isolation customer',
                'account_number' => 'report-isolation-' . bin2hex(random_bytes(5)),
                'taxable'        => 0,
                'tax_id'         => '',
                'deleted'        => 0,
            ]);
        }
    }

    /**
     * Creates one completed sale through the real Sale::save_value method.
     */
    private function save_sale(): int
    {
        $sale_status = (string) COMPLETED;
        $items       = [[
            'item_id'             => $this->item_id,
            'line'                => 1,
            'description'         => 'Report isolation sale',
            'serialnumber'        => '',
            'quantity'            => '1',
            'discount'            => '0.00',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '0.00',
            'cost_price'          => '1.00',
            'price'               => '2.00',
            'item_location'       => $this->location_id,
            'print_option'        => PRINT_YES,
        ]];
        $taxes   = [[], []];
        $sale_id = (new Sale())->save_value(
            NEW_ENTRY,
            $sale_status,
            $items,
            $this->customer_id,
            $this->employee_id,
            'Report isolation database test',
            null,
            null,
            null,
            SALE_TYPE_POS,
            [],
            null,
            $taxes,
        );
        if ($sale_id < 1) {
            throw new RuntimeException('Unable to save the report isolation sale fixture.');
        }
        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }

    /**
     * Creates one delivery through the real Receiving::save_value method.
     */
    private function save_receiving(): int
    {
        $line = [
            'item_id'            => $this->item_id,
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => 1,
            'receiving_quantity' => 1,
            'discount'           => '0.00',
            'discount_type'      => PERCENT,
            'price'              => '1.00',
            'total'              => '1.00',
            'net'                => '1.00',
            'vat'                => '0.00',
            'item_location'      => $this->location_id,
            'free_quantity'      => 0,
            'vat_rate'           => 0,
        ];
        $receiving_id = (new Receiving())->save_value(
            [1 => $line],
            null,
            $this->employee_id,
            'Report isolation database test',
            'report-isolation-' . bin2hex(random_bytes(5)),
            'Cash',
        );
        if ($receiving_id < 1) {
            throw new RuntimeException('Unable to save the report isolation delivery fixture.');
        }
        $this->receiving_ids[] = $receiving_id;

        return $receiving_id;
    }

    /**
     * Saves the report fixture sale once and returns its ID.
     */
    private function ensure_sale_fixture(): int
    {
        $this->ensure_base_fixtures();

        return $this->sale_ids[0] ?? $this->save_sale();
    }

    /**
     * Inserts one completed, paid $11.10 sale with $1.11 VAT in a single transaction on the provided connection.
     */
    private function save_snapshot_sale(BaseConnection $database, string $sale_time): int
    {
        if (! $database->transBegin()) {
            throw new RuntimeException('Unable to start the report snapshot sale transaction.');
        }

        try {
            $database->table('sales')->insert([
                'sale_time'         => $sale_time,
                'customer_id'       => $this->customer_id,
                'employee_id'       => $this->employee_id,
                'comment'           => 'Report snapshot isolation fixture',
                'sale_status'       => COMPLETED,
                'sale_type'         => SALE_TYPE_POS,
                'lbp_total'         => 1_098_900,
                'lbp_exchange_rate' => 90_000,
            ]);
            $sale_id = (int) $database->insertID();
            $database->table('sales_items')->insert([
                'sale_id'             => $sale_id,
                'item_id'             => $this->item_id,
                'line'                => 1,
                'description'         => 'Report snapshot fixture',
                'serialnumber'        => '',
                'quantity_purchased'  => '1.000',
                'discount'            => '0.00',
                'discount_type'       => PERCENT,
                'sale_discount_share' => '0.00',
                'item_cost_price'     => '1.00',
                'item_unit_price'     => '11.10',
                'item_location'       => $this->location_id,
                'print_option'        => PRINT_YES,
            ]);
            $database->table('sales_taxes')->insert([
                'sale_id'           => $sale_id,
                'jurisdiction_id'   => null,
                'tax_category_id'   => null,
                'tax_type'          => Tax_lib::TAX_TYPE_EXCLUDED,
                'tax_group'         => 'VAT',
                'sale_tax_basis'    => '11.1000',
                'sale_tax_amount'   => '1.1100',
                'print_sequence'    => 1,
                'name'              => 'VAT',
                'tax_rate'          => '10.0000',
                'sales_tax_code_id' => null,
                'rounding_code'     => 1,
            ]);
            $database->table('sales_items_taxes')->insert([
                'sale_id'           => $sale_id,
                'item_id'           => $this->item_id,
                'line'              => 1,
                'name'              => 'VAT',
                'percent'           => '10.0000',
                'tax_type'          => Tax_lib::TAX_TYPE_EXCLUDED,
                'rounding_code'     => 1,
                'cascade_sequence'  => 0,
                'item_tax_amount'   => '1.1100',
                'sales_tax_code_id' => null,
                'tax_category_id'   => null,
                'jurisdiction_id'   => null,
            ]);
            $database->table('sales_payments')->insert([
                'sale_id'         => $sale_id,
                'payment_type'    => 'Cash',
                'payment_amount'  => '12.21',
                'cash_refund'     => '0.00',
                'cash_adjustment' => 0,
                'employee_id'     => $this->employee_id,
            ]);

            if (! $database->transStatus() || ! $database->transCommit()) {
                throw new RuntimeException('Unable to commit the report snapshot sale transaction.');
            }
        } catch (Throwable $exception) {
            $database->transRollback();

            throw $exception;
        }

        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }

    /**
     * Asserts report and Daily Sales figures against hand-calculated expected amounts.
     *
     * @param array{start_date: string, end_date: string, sale_type: string, location_id: string} $inputs
     */
    private function assert_snapshot_figures(array $inputs, int $count, float $subtotal, float $tax, float $total, int $lbp_total): void
    {
        $sales_report = new Summary_sales();
        $rows         = $sales_report->getData($inputs);
        $footer       = $sales_report->getSummaryData($inputs);
        $this->assertCount(1, $rows);
        $this->assertSame($count, (int) $rows[0]['sales']);
        $this->assertEqualsWithDelta($subtotal, (float) $rows[0]['subtotal'], 0.0001);
        $this->assertEqualsWithDelta($tax, (float) $rows[0]['tax'], 0.0001);
        $this->assertEqualsWithDelta($total, (float) $rows[0]['total'], 0.0001);
        $this->assertEqualsWithDelta($subtotal, (float) $footer['subtotal'], 0.0001);
        $this->assertEqualsWithDelta($tax, (float) $footer['tax'], 0.0001);
        $this->assertEqualsWithDelta($total, (float) $footer['total'], 0.0001);
        $this->assertSame($lbp_total, (int) $rows[0]['lbp_total']);
        $this->assertSame($lbp_total, (int) $footer['lbp_total']);

        $tax_rows = (new Summary_taxes())->getData($inputs);
        $this->assertCount(1, $tax_rows);
        $this->assertSame($count, (int) $tax_rows[0]['count']);
        $this->assertEqualsWithDelta($subtotal, (float) $tax_rows[0]['subtotal'], 0.0001);
        $this->assertEqualsWithDelta($tax, (float) $tax_rows[0]['tax'], 0.0001);
        $this->assertEqualsWithDelta($total, (float) $tax_rows[0]['total'], 0.0001);

        $payment_rows = (new Summary_payments())->getData($inputs);
        $sales_rows   = array_values(array_filter($payment_rows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')));
        $paid_rows    = array_values(array_filter($payment_rows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_payments')));
        $this->assertCount(1, $sales_rows);
        $this->assertCount(1, $paid_rows);
        $this->assertSame($count, (int) $sales_rows[0]['trans_sales']);
        $this->assertEqualsWithDelta($total, (float) $sales_rows[0]['trans_amount'], 0.0001);
        $this->assertEqualsWithDelta($total, (float) $sales_rows[0]['trans_payments'], 0.0001);
        $this->assertEqualsWithDelta($total, (float) $paid_rows[0]['trans_amount'], 0.0001);
        $this->assertEqualsWithDelta($total, (float) $paid_rows[0]['trans_payments'], 0.0001);

        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $inputs['start_date'],
            'end_date'          => $inputs['end_date'],
            'only_invoices'     => false,
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'only_creditcard'   => false,
            'selected_customer' => false,
            'is_valid_receipt'  => false,
        ];
        $sale_model = new Sale();
        $search     = $sale_model->search('', $filters, 0, 0, 'sales.sale_time', 'asc')->getResultArray();
        $found_rows = $sale_model->get_found_rows('', $filters);
        $payments   = $sale_model->get_payments_summary('', $filters);
        $this->assertSame($count, $found_rows);
        $this->assertCount($count, $search);
        $this->assertEqualsWithDelta($total, array_sum(array_map(static fn (array $row): float => (float) $row['total'], $search)), 0.0001);
        $this->assertEqualsWithDelta($total, array_sum(array_map(static fn (array $row): float => (float) $row['payment_amount'], $payments)), 0.0001);
    }

    /**
     * Opens the separate connection used to model a till that completes a sale during the report request.
     */
    private function get_write_database(): BaseConnection
    {
        if ($this->write_database === null) {
            $this->write_database = Database::connect(config(Database::class)->tests, false);
            $this->write_database->initialize();
        }

        return $this->write_database;
    }

    /**
     * Reads only the fixture IDs through the connection-local temporary sales table.
     *
     * @param list<int> $sale_ids
     *
     * @return list<int>
     */
    private function snapshot_sale_ids(array $sale_ids): array
    {
        return array_map('intval', array_column(
            $this->database->table('sales')->select('sale_id')->whereIn('sale_id', $sale_ids)->orderBy('sale_id')->get()->getResultArray(),
            'sale_id',
        ));
    }

    /**
     * Locks the fixture item's row from a separate connection.
     */
    private function lockItemForReport(int $sale_id): void
    {
        $this->lock_database = Database::connect(config(Database::class)->tests, false);
        $this->lock_database->initialize();
        $this->assertTrue($this->lock_database->transBegin());
        $item_in_sale = $this->lock_database->table('sales_items')->where(['sale_id' => $sale_id, 'item_id' => $this->item_id])->countAllResults();
        $this->assertSame(1, $item_in_sale);
        $this->assertSame($this->item_id, (int) $this->lock_database->query('SELECT item_id FROM ' . $this->lock_database->prefixTable('items') . ' WHERE item_id = ? FOR UPDATE', [$this->item_id])->getRow()->item_id);
    }

    /**
     * Locks the fixture sale row from a separate connection.
     */
    private function lockSaleForCustomerStats(int $sale_id): void
    {
        $this->lock_database = Database::connect(config(Database::class)->tests, false);
        $this->lock_database->initialize();
        $this->assertTrue($this->lock_database->transBegin());
        $this->assertSame($sale_id, (int) $this->lock_database->query('SELECT sale_id FROM ' . $this->lock_database->prefixTable('sales') . ' WHERE customer_id = ? FOR UPDATE', [$this->customer_id])->getRow()->sale_id);
    }

    /**
     * Calls the protected helper on a controller built without its constructor.
     */
    private function invoke_read_without_locks(SalesController $controller): void
    {
        (new ReflectionMethod(Secure_Controller::class, 'readWithoutLocks'))->invoke($controller);
    }

    /**
     * Asserts an unassisted report temp-table query fails specifically because the held row timed out.
     */
    private function assertLockTimeout(callable $query): void
    {
        $exception = null;

        try {
            $query();
        } catch (Throwable $caught) {
            $exception = $caught;
        }

        $this->assertNotNull($exception, 'The report query unexpectedly finished while another connection held its row lock.');
        $this->assertStringContainsString('lock wait timeout', strtolower($exception->getMessage()));
    }

    /**
     * Reads the connection's current transaction isolation level.
     */
    private function isolation(): string
    {
        return strtoupper(str_replace('_', '-', (string) $this->database->query('SELECT @@tx_isolation AS isolation_level')->getRow()->isolation_level));
    }

    /**
     * Sets the session isolation level for the current test connection.
     */
    private function set_isolation(string $isolation): void
    {
        $this->database->query('SET SESSION TRANSACTION ISOLATION LEVEL ' . str_replace('-', ' ', $isolation));
        $this->assertSame($isolation, $this->isolation());
    }

    /**
     * Drops report temporary tables left on this test connection.
     */
    private function drop_temporary_tables(): void
    {
        if ($this->database === null) {
            return;
        }

        (new Sales_snapshot())->drop();

        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Captures output from a controller action while allowing exceptions to reach the test.
     */
    private function capture_output(callable $action): string
    {
        ob_start();

        try {
            $action();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Removes captured view or JSON output while allowing exceptions to reach the test.
     */
    private function discard_output(callable $action): void
    {
        ob_start();

        try {
            $action();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Sets a controller property, including inherited protected and private model properties.
     */
    private function set_controller_property(object $controller, string $property, mixed $value): void
    {
        $reflection = new ReflectionClass($controller);
        $reflection->getProperty($property)->setValue($controller, $value);
    }
}
