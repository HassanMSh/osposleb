<?php

namespace Tests;

use App\Controllers\Reports as ReportsController;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Reports\Detailed_receivings;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use Config\Services;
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

        $html = $this->captureOutput(static function () use ($controller): void {
            $controller->detailed_receivings('2026-01-01', '2026-12-31', 'all');
        });

        foreach ([101, 102] as $index => $receiving_id) {
            $row = $this->reportRows($html)[$index];
            $this->assertSame((string) $receiving_id, $row['id']);
            $this->assertStringContainsString("/receivings/receipt/{$receiving_id}\"", $row['receipt']);
            $this->assertStringContainsString(esc(lang('Sales.show_receipt')), $row['receipt']);
        }

        $headers              = $this->reportHeaders($html);
        $fields               = array_column($headers, 'field');
        $receipt_header_index = array_search('receipt', $fields, true);
        $this->assertNotFalse($receipt_header_index);
        $this->assertSame('edit', $fields[$receipt_header_index + 1]);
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

        $html = $this->captureOutput(static function () use ($controller): void {
            $controller->detailed_receivings('2026-01-01', '2026-12-31', 'all');
        });

        $this->assertNotContains('receipt', array_column($this->reportHeaders($html), 'field'));
        $this->assertArrayNotHasKey('receipt', $this->reportRows($html)[0]);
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

        $row = json_decode($this->captureOutput(static function () use ($controller): void {
            $controller->getGet_detailed_receivings_row('103');
        }), true, flags: JSON_THROW_ON_ERROR)['103'];

        $this->assertStringContainsString('/receivings/receipt/103', str_replace('\\/', '/', $row['receipt']));
        $this->assertStringContainsString('btn btn-default btn-xs print_hide', $row['receipt']);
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

        $report = $this->createMock(Detailed_receivings::class);
        $report->method('getDataColumns')->willReturn([
            'summary' => [
                ['id' => lang('Reports.receiving_id')],
                ['receiving_time' => lang('Reports.date')],
            ],
            'details' => [],
        ]);
        $report->method('getData')->willReturn([
            'summary' => $receivings,
            'details' => array_fill_keys(array_keys($receivings), []),
        ]);
        $report->method('getSummaryData')->willReturn(['total' => '0', 'vat' => '0']);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'attribute', $attribute);
        $this->setControllerProperty($controller, 'stock_location', $stock_location);
        $this->setControllerProperty($controller, 'supplier', $this->createMock(Supplier::class));
        $this->setControllerProperty($controller, 'detailed_receivings', $report);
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
        $this->assertSame(1, preg_match('/columns:\s*(\[.*?\]),\s*stickyHeader:/s', $html, $matches));

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Extracts the report rows from the rendered tabular report.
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
