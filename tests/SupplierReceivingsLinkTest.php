<?php

namespace Tests;

use App\Controllers\Reports as ReportsController;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Receiving;
use App\Models\Reports\Detailed_receivings;
use App\Models\Reports\Specific_supplier;
use App\Models\Reports\Summary_suppliers;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use Config\Services;
use Generator;
use ReflectionClass;

/**
 * Covers the Merchants page button that opens one merchant's receivings (#412).
 *
 * @internal
 */
final class SupplierReceivingsLinkTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['url', 'tabular']);
    }

    protected function tearDown(): void
    {
        Factories::reset('config');
        Factories::reset('models');
        parent::tearDown();
    }

    public function testLinkOpensTheReportForOneMerchantOverTheLastYearNewestFirst(): void
    {
        $this->useSettings(['date_or_time_format' => '']);

        $link  = supplier_receivings_link(103);
        $end   = date('Y-m-d');
        $start = date('Y-m-d', strtotime('-1 year'));

        $this->assertStringContainsString("reports/detailed_receivings/{$start}/{$end}/all/all/103?order=newest", $link);
        $this->assertStringContainsString('supplier-receivings-link', $link);
        $this->assertStringContainsString(lang('Suppliers.receivings'), $link);
    }

    public function testLinkCoversAllOfTodayWhenTimesAreShown(): void
    {
        $this->useSettings(['date_or_time_format' => 'date_or_time_format']);

        $link  = supplier_receivings_link(103);
        $end   = date('Y-m-d') . '%2023:59:59';
        $start = date('Y-m-d', strtotime('-1 year')) . '%2000:00:00';

        $this->assertStringContainsString("reports/detailed_receivings/{$start}/{$end}/all/all/103?order=newest", $link);
    }

    /**
     * Shows an independently targeted receipt button on every detailed receiving row.
     */
    public function testDetailedReceivingReportLinksEveryRowToItsOwnReceipt(): void
    {
        $receivings = [$this->receivingSummary(101), $this->receivingSummary(102)];
        $controller = $this->makeReportsController(true, $receivings);

        $html = (string) $controller->detailed_receivings('2026-01-01', '2026-12-31', 'all')->getBody();
        $rows = $this->receivingRowsPart($controller, [101, 102]);

        foreach ([101, 102] as $index => $receiving_id) {
            $row = $rows[$index];
            $this->assertSame((string) $receiving_id, $row['id']);
            $this->assertStringContainsString("/receivings/receipt/{$receiving_id}\"", $row['receipt']);
            $this->assertStringContainsString(esc(lang('Reports.receipt')), $row['receipt']);
        }

        $headers              = $this->reportHeaders($html);
        $fields               = array_column($headers, 'field');
        $receipt_header_index = array_search('receipt', $fields, true);
        $this->assertNotFalse($receipt_header_index);
        $this->assertSame('id', $fields[$receipt_header_index - 1]);
        $this->assertSame('', $headers[$receipt_header_index]['title']);
        $this->assertFalse($headers[$receipt_header_index]['sortable']);
        $this->assertFalse($headers[$receipt_header_index]['escape']);
        $this->assertTrue($headers[$receipt_header_index]['forceHide']);
    }

    /**
     * Omits the receipt column and its links when the employee cannot open receiving receipts.
     */
    public function testDetailedReceivingReportOmitsReceiptColumnWithoutReceivingsGrant(): void
    {
        $controller = $this->makeReportsController(false, [$this->receivingSummary(101)]);

        $html = (string) $controller->detailed_receivings('2026-01-01', '2026-12-31', 'all')->getBody();

        $this->assertNotContains('receipt', array_column($this->reportHeaders($html), 'field'));
        $this->assertArrayNotHasKey('receipt', $this->receivingRowsPart($controller, [101])[0]);
    }

    /**
     * Keeps the receipt button in the single-row response used after a receiving edit.
     */
    public function testRefreshedDetailedReceivingRowKeepsItsReceiptButton(): void
    {
        $controller = $this->makeReportsController(true, []);
        $report     = $this->createMock(Detailed_receivings::class);
        $report->expects($this->once())->method('create');
        $report->expects($this->once())
            ->method('getDataByReceivingId')
            ->with('103')
            ->willReturn($this->receivingSummary(103));
        $this->setControllerProperty($controller, 'detailed_receivings', $report);
        $receiving = $this->createMock(Receiving::class);
        $receiving->method('can_open_saved')->with(103)->willReturn(true);
        Factories::injectMock('models', Receiving::class, $receiving);

        $row = json_decode($this->captureOutput(static function () use ($controller): void {
            $controller->getGet_detailed_receivings_row('103');
        }), true, flags: JSON_THROW_ON_ERROR)['103'];

        $this->assertStringContainsString('/receivings/receipt/103', str_replace('\\/', '/', $row['receipt']));
        $this->assertStringContainsString('btn btn-default btn-xs print_hide', $row['receipt']);
    }

    /**
     * Shows a saved merchant name as the text that was typed in the three merchant reports, and never as HTML.
     */
    public function testMerchantReportsShowSavedNamesAsTypedText(): void
    {
        $controller = $this->makeReportsController(true, []);
        $names      = [
            'A &amp; B (Sa Li)'                       => 'A & B (Sa Li)',
            '&lt;img src=x onerror=bad()&gt; (Sa Li)' => '<img src=x onerror=bad()> (Sa Li)',
            '<img src=x onerror=bad()> (Sa Li)'       => '<img src=x onerror=bad()> (Sa Li)',
            'Text &amp;amp; Co (Sa Li)'               => 'Text &amp; Co (Sa Li)',
        ];
        $money = ['quantity_purchased' => '1', 'subtotal' => '10.00', 'tax' => '1.10', 'total' => '11.10', 'cost' => '4.00', 'profit' => '6.00'];

        $summary = $this->createMock(Summary_suppliers::class);
        $summary->method('getData')->willReturn(array_map(static fn (string $name): array => ['supplier' => $name] + $money, array_keys($names)));
        $summary->method('getSummaryData')->willReturn(['total' => '44.40']);
        $summary->method('getDataColumns')->willReturn([['supplier_name' => lang('Reports.supplier')]]);
        $this->setControllerProperty($controller, 'summary_suppliers', $summary);

        $table = $this->captureOutput(static function () use ($controller): void {
            $controller->summary_suppliers('2026-01-01', '2026-12-31', 'complete');
        });
        $this->assertSame(array_values($names), array_column($this->reportRows($table), 'supplier_name'));
        $this->assertStringContainsString('escape: true', $table);
        $this->assertStringNotContainsString('<img src=x', $table);

        $graph = $this->captureOutput(static function () use ($controller): void {
            $controller->graphical_summary_suppliers('2026-01-01', '2026-12-31', 'complete');
        });
        $this->assertSame(1, preg_match('/labels: (.+),\n/', $graph, $labels));
        $this->assertSame(array_values($names), json_decode($labels[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(1, preg_match('/series: (\[.+?\])\s+\}/', $graph, $series));
        $this->assertSame('A & B (Sa Li) 25%', json_decode($series[1], true, flags: JSON_THROW_ON_ERROR)[0]['meta']);
        $this->assertStringNotContainsString('<img src=x', $graph);

        $specific = $this->createMock(Specific_supplier::class);
        $specific->method('getData')->willReturn([]);
        $specific->method('getSummaryData')->willReturn(['total' => '0']);
        $specific->method('getDataColumns')->willReturn([]);
        Factories::injectMock('models', Specific_supplier::class, $specific);
        $supplier = $this->createMock(Supplier::class);
        $supplier->method('get_info')->willReturn((object) ['company_name' => 'A &amp; <img src=x>', 'first_name' => 'O&#039;Neil', 'last_name' => 'Li']);
        $this->setControllerProperty($controller, 'supplier', $supplier);

        $page = (string) $controller->specific_suppliers('2026-01-01', '2026-12-31', '42', 'complete')->getBody();
        $this->assertStringContainsString('<div id="page_title">A &amp; &lt;img src=x&gt; (O&#039;Neil Li) ' . lang('Reports.report') . '</div>', $page);
    }

    /**
     * Creates a report controller with in-memory report data and a controlled receiving grant.
     *
     * @param array<int, array<string, mixed>> $receivings
     */
    private function makeReportsController(bool $receivings_grant, array $receivings): ReportsController
    {
        helper(['currency', 'locale', 'report']);
        $this->useReportSettings();

        session()->set('person_id', 17);
        $controller = (new ReflectionClass(ReportsController::class))->newInstanceWithoutConstructor();
        $employee   = $this->createMock(Employee::class);
        $employee->method('has_module_grant')->willReturnCallback(static fn (string $permission_id, int $person_id): bool => $permission_id == 'receivings' && $person_id == 17 && $receivings_grant);
        // The page header reads the signed-in language through the shared model.
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 17, 'language_code' => 'en', 'language' => 'english']);
        Factories::injectMock('models', Employee::class, $employee);

        $attribute = $this->createMock(Attribute::class);
        $attribute->method('get_definitions_by_flags')->willReturn([]);

        $stock_location = $this->createMock(Stock_location::class);
        $stock_location->method('multiple_locations')->willReturn(false);

        $report = $this->getMockBuilder(Detailed_receivings::class)
            ->onlyMethods(['create', 'eachSummaryRow', 'getDataColumns'])
            ->getMock();
        $report->method('getDataColumns')->willReturn([
            'summary' => [
                ['id' => lang('Reports.receiving_id')],
                ['receiving_time' => lang('Reports.date')],
            ],
            'details' => [],
        ]);
        $report->method('eachSummaryRow')->willReturnCallback(static function () use ($receivings): Generator {
            foreach ($receivings as $row) {
                yield $row;
            }
        });
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'attribute', $attribute);
        $this->setControllerProperty($controller, 'stock_location', $stock_location);
        $this->setControllerProperty($controller, 'supplier', $this->createMock(Supplier::class));
        $this->setControllerProperty($controller, 'detailed_receivings', $report);
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/detailed_receivings/2026-01-01/2026-12-31/all'), null, new UserAgent());
        $request->setGlobal('get', []);
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'response', Services::response());
        $this->setControllerProperty($controller, 'config', config(OSPOS::class)->settings);

        view('viewData', [
            'user_info'       => (object) ['person_id' => 17, 'first_name' => 'Test', 'last_name' => 'Employee'],
            'allowed_modules' => [],
            'controller_name' => 'reports',
            'config'          => config(OSPOS::class)->settings,
        ]);

        return $controller;
    }

    /**
     * Returns the summary fields expected by the detailed receiving controller.
     *
     * @return array<string, mixed>
     */
    private function receivingSummary(int $receiving_id): array
    {
        return [
            'receiving_id'    => (string) $receiving_id,
            'receiving_time'  => '2026-12-27 10:00:00',
            'items_purchased' => '1',
            'employee_name'   => 'Test Employee',
            'supplier_name'   => 'Test Merchant',
            'currency'        => 'USD',
            'total'           => '10.00',
            'vat'             => '0.00',
            'lbp_total'       => null,
            'profit'          => '1.00',
            'payment_type'    => 'Cash',
            'reference'       => '',
            'comment'         => '',
        ];
    }

    /**
     * Extracts the report table headers from the rendered tabular report.
     *
     * @return list<array<string, mixed>>
     */
    private function reportHeaders(string $html): array
    {
        $this->assertSame(1, preg_match('/var columns = (\[.*?\]);/s', $html, $matches));

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Requests the rows of chosen receivings from the report's own address.
     *
     * @return list<array<string, mixed>>
     */
    private function receivingRowsPart(ReportsController $controller, array $receiving_ids): array
    {
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/detailed_receivings/2026-01-01/2026-12-31/all'), null, new UserAgent());
        $request->setGlobal('get', ['part' => 'rows', 'ids' => implode('-', $receiving_ids)]);
        $this->setControllerProperty($controller, 'request', $request);
        $result = $controller->detailed_receivings('2026-01-01', '2026-12-31', 'all');

        return json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR)['rows'];
    }

    /**
     * Extracts rows embedded by the non-paged tabular report view.
     *
     * @return list<array<string, mixed>>
     */
    private function reportRows(string $html): array
    {
        $this->assertSame(1, preg_match('/data:\s*(\[.*?\]),\s*iconSize:/s', $html, $matches));

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Captures output generated by a controller action.
     */
    private function captureOutput(callable $action): string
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
     * Sets an inherited or local controller property for an isolated controller test.
     */
    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $reflection = new ReflectionClass($controller);

        while (! $reflection->hasProperty($name) && $reflection->getParentClass() !== false) {
            $reflection = $reflection->getParentClass();
        }

        $reflection->getProperty($name)->setValue($controller, $value);
    }

    /**
     * Injects the OSPOS settings required to render the receiving report in this unit test.
     */
    private function useReportSettings(): void
    {
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'company'                    => 'Test Shop',
            'theme'                      => 'flatly',
            'date_or_time_format'        => '',
            'dateformat'                 => 'Y-m-d',
            'timeformat'                 => 'H:i:s',
            'notify_horizontal_position' => 'right',
            'notify_vertical_position'   => 'top',
            'lines_per_page'             => 10,
            'customer_reward_enable'     => false,
            'number_locale'              => 'en_US',
            'language_code'              => 'en',
            'language'                   => 'english',
            'currency_symbol'            => '$',
            'currency_decimals'          => 2,
            'tax_decimals'               => 2,
            'tax_included'               => false,
            'thousands_separator'        => true,
            'quantity_decimals'          => 0,
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    private function useSettings(array $settings): void
    {
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = $settings;
        Factories::injectMock('config', OSPOS::class, $ospos);
    }
}
