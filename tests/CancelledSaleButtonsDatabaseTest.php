<?php

namespace Tests;

use App\Controllers\Reports as ReportsController;
use App\Models\Reports\Sales_snapshot;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use RuntimeException;
use Throwable;

/**
 * Checks which buttons the reports give a finished and a cancelled sale.
 *
 * @internal
 */
final class CancelledSaleButtonsDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DATE = '2035-07-18';

    private ?BaseConnection $database  = null;
    private array $saleIds             = [];
    private array $savedSession        = [];
    private array $savedSettings       = [];
    private int $employeeId            = 0;
    private int $customerId            = 0;
    private int $locationId            = 0;
    private int $itemId                = 0;
    private int $fixturePersonId       = 0;
    private string $itemQuantityBefore = '';
    private int $inventoryStartId      = 0;

    /**
     * Connects to the test database and creates isolated customer, item, and stock fixtures.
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

        $employee = $this->database->table('employees')->select('person_id')->where('deleted', 0)->orderBy('person_id')->get()->getRow();
        $location = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($employee === null || $location === null) {
            throw new RuntimeException('The test database needs an active employee and stock location.');
        }
        $this->employeeId = (int) $employee->person_id;
        $this->locationId = (int) $location->location_id;
        $this->createCustomer();
        $this->createItem();
        $this->itemQuantityBefore                             = '10.000';
        $this->inventoryStartId                               = (int) ($this->database->table('inventory')->selectMax('trans_id')->get()->getRow()->trans_id ?? 0);
        $this->savedSession                                   = $_SESSION ?? [];
        $this->savedSettings                                  = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['date_or_time_format'] = '';
        session()->set('person_id', $this->employeeId);
        helper(['currency', 'sale', 'tabular']);
    }

    /**
     * Removes test sales and restores the test session.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->dropReportTables();
            if ($this->saleIds !== []) {
                $this->database->table('audit_log')->where('record_type', 'sale')->whereIn('record_id', $this->saleIds)->delete();
                $this->database->table('inventory')->where('trans_id >', $this->inventoryStartId)->where('trans_items', $this->itemId)->where('trans_user', $this->employeeId)->delete();
                $this->database->table('item_quantities')->where('item_id', $this->itemId)->where('location_id', $this->locationId)->update(['quantity' => $this->itemQuantityBefore]);

                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
                }
            }
            if ($this->itemId > 0) {
                $this->database->table('inventory')->where('trans_items', $this->itemId)->delete();
                $this->database->table('item_quantities')->where('item_id', $this->itemId)->delete();
                $this->database->table('items_taxes')->where('item_id', $this->itemId)->delete();
                $this->database->table('items')->where('item_id', $this->itemId)->delete();
            }
            if ($this->fixturePersonId > 0) {
                $this->database->table('customers')->where('person_id', $this->fixturePersonId)->delete();
                $this->database->table('people')->where('person_id', $this->fixturePersonId)->delete();
            }
        }

        $_SESSION = $this->savedSession;
        if ($this->savedSettings !== []) {
            config(OSPOS::class)->settings = $this->savedSettings;
        }
        Services::resetSingle('request');
        $this->database?->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Shows delete only for completed sales across the five report row builders.
     */
    public function testCancelledSalesHaveNoActionAttributeInReports(): void
    {
        $completed = $this->saveSale();
        $cancelled = $this->saveSale();
        $this->database->table('sales')->where('sale_id', $completed)->update(['sale_time' => self::REPORT_DATE . ' 10:00:00']);
        $this->database->table('sales')->where('sale_id', $cancelled)->update(['sale_time' => self::REPORT_DATE . ' 11:00:00']);
        $this->assertTrue(model(Sale::class)->delete_list([$cancelled], $this->employeeId, false));

        foreach ([
            ['specific_customers', [self::REPORT_DATE, self::REPORT_DATE, (string) $this->customerId, 'all', 'all']],
            ['specific_employees', [self::REPORT_DATE, self::REPORT_DATE, (string) $this->employeeId, 'all']],
            ['specific_discounts', [self::REPORT_DATE, self::REPORT_DATE, '0', 'all', (string) PERCENT]],
        ] as [$report, $arguments]) {
            $ids = $this->pagedReportPart($report, $arguments, ['part' => 'ids'])['ids'];
            $this->assertReportRows($this->pagedReportPart($report, $arguments, ['part' => 'rows', 'ids' => implode('-', $ids)])['rows'], $cancelled, $completed);
        }
        $this->assertReportRows($this->detailedSalesPart(['part' => 'rows', 'ids' => $cancelled . '-' . $completed])['rows'], $cancelled, $completed);

        $cancelledRow = array_values(json_decode($this->openReport('get_detailed_sales_row', (string) $cancelled), true, 512, JSON_THROW_ON_ERROR))[0];
        $completedRow = array_values(json_decode($this->openReport('get_detailed_sales_row', (string) $completed), true, 512, JSON_THROW_ON_ERROR))[0];
        $this->assertStringNotContainsString('data-btn-restore', $cancelledRow['edit']);
        $this->assertStringNotContainsString('data-btn-delete', $cancelledRow['edit']);
        $this->assertStringContainsString('data-btn-submit', $cancelledRow['edit']);
        $this->assertStringContainsString('data-btn-delete', $completedRow['edit']);

        foreach ([$cancelledRow['edit'], $completedRow['edit']] as $edit) {
            $this->assertStringContainsString('glyphicon-edit', $edit);
            $this->assertStringContainsString('class="modal-dlg print_hide"', $edit);
            $this->assertStringContainsString('data-btn-submit', $edit);
            $this->assertStringContainsString('title=', $edit);
        }
    }

    /**
     * Creates one completed sale with the selected customer, employee, item, and location.
     */
    private function saveSale(): int
    {
        $status = (string) COMPLETED;
        $items  = [[
            'item_id'             => $this->itemId,
            'line'                => 1,
            'description'         => 'Report row fixture',
            'serialnumber'        => '',
            'quantity'            => '1',
            'discount'            => '0.00',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '0.00',
            'cost_price'          => '1.00',
            'price'               => '2.00',
            'item_location'       => $this->locationId,
            'print_option'        => PRINT_YES,
        ]];
        $taxes = [[], []];
        $id    = model(Sale::class)->save_value(NEW_ENTRY, $status, $items, $this->customerId, $this->employeeId, 'Report row fixture', null, null, null, SALE_TYPE_POS, [], null, $taxes);
        if ($id < 1) {
            throw new RuntimeException('Unable to create a report row fixture.');
        }

        $this->saleIds[] = $id;

        return $id;
    }

    /**
     * Creates a customer and its matching person row for this test.
     */
    private function createCustomer(): void
    {
        $this->database->table('people')->insert([
            'first_name' => 'Cancelled buttons', 'last_name' => 'Fixture', 'phone_number' => '', 'email' => '',
            'address_1'  => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $this->fixturePersonId = (int) $this->database->insertID();
        $this->database->table('customers')->insert([
            'person_id' => $this->fixturePersonId, 'employee_id' => $this->employeeId, 'taxable' => 1, 'deleted' => 0,
        ]);
        $this->customerId = $this->fixturePersonId;
    }

    /**
     * Creates a stock item and quantity row for this test.
     */
    private function createItem(): void
    {
        $this->database->table('items')->insert([
            'name'            => 'Cancelled buttons fixture', 'category' => 'Test', 'supplier_id' => null,
            'item_number'     => 'cancelled-' . bin2hex(random_bytes(5)), 'description' => '', 'cost_price' => '1.00',
            'unit_price'      => '2.00', 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0,
            'is_serialized'   => 0, 'deleted' => 0, 'stock_type' => HAS_NO_STOCK, 'item_type' => ITEM,
            'tax_category_id' => null, 'taxable' => 0, 'tax_exemption_reason' => 'exempt', 'pic_filename' => '',
            'qty_per_pack'    => 1, 'pack_name' => 'Each', 'low_sell_item_id' => 0, 'hsn_code' => '',
        ]);
        $this->itemId = (int) $this->database->insertID();
        $this->database->table('item_quantities')->insert(['item_id' => $this->itemId, 'location_id' => $this->locationId, 'quantity' => $this->itemQuantityBefore ?: '10.000']);
    }

    /**
     * Drops temporary report tables created on this test connection.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Opens a report the way its address does and returns what it prints.
     */
    private function openReport(string $report, string ...$arguments): string
    {
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . $report . '/' . implode('/', $arguments)), null, new UserAgent());
        Services::injectMock('request', $request);
        $controller = new ReportsController();
        $controller->initController($request, service('response'), service('logger'));
        $method = $report === 'get_detailed_sales_row' ? 'getGet_detailed_sales_row' : $report;
        ob_start();

        try {
            $controller->{$method}(...$arguments);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            (new Sales_snapshot())->drop();
        }
    }

    /**
     * Asks the Detailed Sales report for one part of its answer, as the page does.
     */
    private function detailedSalesPart(array $query): array
    {
        $address = ['detailed_sales', self::REPORT_DATE, self::REPORT_DATE, 'all', 'all'];
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . implode('/', $address)), null, new UserAgent());
        $request->setGlobal('get', $query);
        Services::injectMock('request', $request);
        $controller = new ReportsController();
        $controller->initController($request, service('response'), service('logger'));

        try {
            return json_decode((string) $controller->detailed_sales(...array_slice($address, 1))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            (new Sales_snapshot())->drop();
        }
    }

    /**
     * Requests one part from a paged report at its existing address.
     */
    private function pagedReportPart(string $report, array $arguments, array $query): array
    {
        $address = [$report, ...$arguments];
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . implode('/', $address)), null, new UserAgent());
        $request->setGlobal('get', $query);
        Services::injectMock('request', $request);
        $controller = new ReportsController();
        $controller->initController($request, service('response'), service('logger'));

        try {
            return json_decode((string) $controller->{$report}(...$arguments)->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            (new Sales_snapshot())->drop();
        }
    }

    /**
     * Checks the generated report table rows for each saved sale.
     */
    private function assertReportRows(array $rows, int $cancelled, int $completed): void
    {
        $byId = [];

        foreach ($rows as $row) {
            $byId[(int) ($row['id'] ?? $row['sale_id'] ?? 0)] = $row;
        }

        $this->assertArrayHasKey($cancelled, $byId);
        $this->assertArrayHasKey($completed, $byId);
        $this->assertStringNotContainsString('data-btn-restore', $byId[$cancelled]['edit']);
        $this->assertStringNotContainsString('data-btn-delete', $byId[$cancelled]['edit']);
        $this->assertStringContainsString('data-btn-submit', $byId[$cancelled]['edit']);
        $this->assertStringContainsString('data-btn-delete', $byId[$completed]['edit']);

        foreach ([$byId[$cancelled]['edit'], $byId[$completed]['edit']] as $edit) {
            $this->assertStringContainsString('glyphicon-edit', $edit);
            $this->assertStringContainsString('class="modal-dlg print_hide"', $edit);
            $this->assertStringContainsString('data-btn-submit', $edit);
            $this->assertStringContainsString('title=', $edit);
        }
    }
}
