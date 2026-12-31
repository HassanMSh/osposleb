<?php

namespace Tests;

use App\Controllers\Reports_overview;
use App\Controllers\Secure_Controller;
use App\Models\Employee;
use App\Models\ReportsOverview;
use CodeIgniter\Config\Factories;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use DateTimeImmutable;
use ReflectionClass;

/**
 * Checks that the overview endpoints enforce report permissions.
 *
 * @internal
 */
final class ReportsOverviewPermissionTest extends CIUnitTestCase
{
    /**
     * Loads currency settings in memory so permission checks work without a database.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper('currency');
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'address'                    => 'Test address',
            'company'                    => 'Test shop',
            'currency_decimals'          => 2,
            'currency_symbol'            => '$',
            'dateformat'                 => 'Y-m-d',
            'lbp_exchange_rate'          => '90000',
            'language_code'              => 'en',
            'number_locale'              => 'en_US',
            'notify_horizontal_position' => 'right',
            'notify_vertical_position'   => 'top',
            'print_bottom_margin'        => '0',
            'print_footer'               => false,
            'print_header'               => false,
            'print_left_margin'          => '0',
            'print_right_margin'         => '0',
            'print_silently'             => false,
            'print_top_margin'           => '0',
            'receipt_font_size'          => 12,
            'receipt_show_company_name'  => true,
            'thousands_separator'        => '1',
            'theme'                      => 'flatly',
            'timeformat'                 => 'H:i:s',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    /**
     * Refuses the graph and totals endpoints without Sales Reports access.
     */
    public function testSalesReportPermissionIsRequiredForNewEndpoints(): void
    {
        $controller = $this->makeController(['reports_sales' => false]);

        $graphResponse = $controller->getGraph();
        $this->assertDeniedWithoutData($graphResponse);

        $totalsResponse = $controller->getTotals();
        $this->assertDeniedWithoutData($totalsResponse);
    }

    /**
     * Formats each comparison as one money line and omits drawer totals without Receiving Reports access.
     */
    public function testTotalsOmitDrawerWhenReceivingReportPermissionIsMissing(): void
    {
        $overview = $this->createMock(ReportsOverview::class);
        $overview->expects($this->once())
            ->method('getOverview')
            ->with($this->isInstanceOf(DateTimeImmutable::class), false)
            ->willReturn([
                'sales_today' => ['total' => 2.0, 'lbp_total' => 180000],
                'sales_week'  => ['total' => 2.0, 'lbp_total' => 180000],
                'sales_month' => ['total' => 2.0, 'lbp_total' => 180000],
                'comparisons' => [
                    'today' => ['status' => 'better', 'difference' => 12.0],
                    'week'  => ['status' => 'worse', 'difference' => 9.0],
                    'month' => ['status' => 'same', 'difference' => 0.0],
                ],
                'best_sales' => ['day' => null, 'week' => null, 'month' => null],
            ]);
        $controller = $this->makeController(['reports_sales' => true, 'reports_receivings' => false], $overview);

        $response = $controller->getTotals();
        $data     = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('drawer_cash', $data);
        $this->assertArrayHasKey('sales_today', $data);
        $this->assertArrayHasKey('comparisons', $data);
        $this->assertArrayHasKey('best_sales', $data);

        $todayComparison = $data['comparisons']['today'];
        $weekComparison  = $data['comparisons']['week'];
        $monthComparison = $data['comparisons']['month'];

        $this->assertSame(str_replace('{0}', '$12.00', lang('Reports.overview_compare_better_today')), $todayComparison['before'] . $todayComparison['value'] . $todayComparison['after']);
        $this->assertSame(str_replace('{0}', '$9.00', lang('Reports.overview_compare_worse_week')), $weekComparison['before'] . $weekComparison['value'] . $weekComparison['after']);
        $this->assertSame(lang('Reports.overview_compare_same_month'), $monthComparison['message']);
        $this->assertSame('up', $todayComparison['icon']);
        $this->assertSame('down', $weekComparison['icon']);
        $this->assertSame('', $monthComparison['icon']);
        $this->assertSame(['status', 'message', 'before', 'value', 'after', 'icon'], array_keys($todayComparison));
        $this->assertStringNotContainsString('%', $response->getBody());
    }

    /**
     * Formats drawer values as dollars while keeping saved pound values on the sales tiles.
     */
    public function testTotalsKeepPoundsOnlyOnSalesTiles(): void
    {
        $overview = $this->createMock(ReportsOverview::class);
        $overview->expects($this->once())
            ->method('getOverview')
            ->with($this->isInstanceOf(DateTimeImmutable::class), true)
            ->willReturn([
                'sales_today' => ['total' => 4.0, 'lbp_total' => 360000],
                'sales_week'  => ['total' => 4.0, 'lbp_total' => 360000],
                'sales_month' => ['total' => 4.0, 'lbp_total' => 360000],
                'comparisons' => [
                    'today' => ['status' => 'same', 'difference' => 0.0],
                    'week'  => ['status' => 'same', 'difference' => 0.0],
                    'month' => ['status' => 'same', 'difference' => 0.0],
                ],
                'best_sales'  => ['day' => null, 'week' => null, 'month' => null],
                'drawer_cash' => [
                    'total'      => 4.0,
                    'cash_in'    => ['total' => 6.0],
                    'receivings' => ['total' => 1.0],
                    'expenses'   => ['total' => 1.0],
                    'accounts'   => [
                        ['id' => 42, 'name' => 'Cashier One', 'username' => null, 'total' => 4.0, 'cash_in' => 6.0, 'receivings' => 1.0, 'expenses' => 1.0],
                    ],
                    'voids' => [
                        ['employee_id' => 42, 'name' => 'Cashier One', 'count' => 2, 'amount' => '55.50000000'],
                    ],
                ],
            ]);
        $overview->method('formatDrawerAccounts')->willReturn([
            ['id' => 42, 'name' => 'Cashier One', 'username' => null, 'total' => '$4.00', 'cash_in' => '$6.00', 'receivings' => '$1.00', 'expenses' => '$1.00'],
        ]);
        $controller = $this->makeController(['reports_sales' => true, 'reports_receivings' => true], $overview);

        $response = $controller->getTotals();
        $data     = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('$4.00', $data['sales_today']['store']);
        $this->assertSame(format_lbp(360000), $data['sales_today']['lbp']);
        $this->assertSame([
            'total'      => '$4.00',
            'cash_in'    => '$6.00',
            'receivings' => '$1.00',
            'expenses'   => '$1.00',
            'accounts'   => [
                ['id' => 42, 'name' => 'Cashier One', 'username' => null, 'total' => '$4.00', 'cash_in' => '$6.00', 'receivings' => '$1.00', 'expenses' => '$1.00'],
            ],
            'voids' => [
                ['name' => 'Cashier One', 'count' => 2, 'amount' => '$55.50', 'text' => lang('Audit_logs.voids_line', [2, '$55.50'])],
            ],
        ], $data['drawer_cash']);
    }

    /**
     * Reconciles account amounts to the whole drawer after display rounding, including zero currency decimals.
     */
    public function testAccountTotalsReconcileAtZeroCurrencyDecimals(): void
    {
        config(OSPOS::class)->settings['currency_decimals'] = 0;
        $overview                                           = $this->getMockBuilder(ReportsOverview::class)->disableOriginalConstructor()->onlyMethods(['getOverview'])->getMock();
        $overview->method('getOverview')->willReturn([
            'sales_today' => ['total' => 0.8, 'lbp_total' => null],
            'sales_week'  => ['total' => 0.8, 'lbp_total' => null],
            'sales_month' => ['total' => 0.8, 'lbp_total' => null],
            'comparisons' => [
                'today' => ['status' => 'same', 'difference' => 0.0],
                'week'  => ['status' => 'same', 'difference' => 0.0],
                'month' => ['status' => 'same', 'difference' => 0.0],
            ],
            'best_sales'  => ['day' => null, 'week' => null, 'month' => null],
            'drawer_cash' => [
                'total'      => 0.8,
                'cash_in'    => ['total' => 0.8],
                'receivings' => ['total' => 0.0],
                'expenses'   => ['total' => 0.0],
                'accounts'   => [
                    ['id' => 42, 'name' => 'A', 'username' => null, 'total' => 0.4, 'cash_in' => 0.4, 'receivings' => 0.0, 'expenses' => 0.0],
                    ['id' => 43, 'name' => 'B', 'username' => null, 'total' => 0.4, 'cash_in' => 0.4, 'receivings' => 0.0, 'expenses' => 0.0],
                ],
            ],
        ]);
        $controller = $this->makeController(['reports_sales' => true, 'reports_receivings' => true], $overview);
        $data       = json_decode($controller->getTotals()->getBody(), true);

        $drawerTotal = $this->formattedAmount($data['drawer_cash']['total']);
        $accountSum  = array_sum(array_map(fn (array $account): float => $this->formattedAmount($account['total']), $data['drawer_cash']['accounts']));

        $this->assertEqualsWithDelta($drawerTotal, $accountSum, 0.001);
        $this->assertSame('$1', $data['drawer_cash']['total']);
    }

    /**
     * Shows the Reports button only when the listing's Sales module grant lookup allows it.
     */
    public function testReportsButtonRequiresSalesModuleGrant(): void
    {
        helper('report');
        $shown  = $this->renderReportsListingWithSalesGrant(true);
        $hidden = $this->renderReportsListingWithSalesGrant(false);

        $this->assertStringContainsString('id="reports-overview-show-sales"', $shown);
        $this->assertStringContainsString('href="' . site_url('sales/manage') . '"', $shown);
        $this->assertStringNotContainsString('reports-overview-show-sales', $hidden);
    }

    /**
     * Renders the Reports listing with the actual Employee sales-module grant lookup.
     */
    private function renderReportsListingWithSalesGrant(bool $allowed): string
    {
        $employee = $this->createMock(Employee::class);
        $employee->expects($this->once())
            ->method('has_module_grant')
            ->with('sales', 42)
            ->willReturn($allowed);
        Factories::injectMock('models', Employee::class, $employee);

        $data = [
            'allowed_modules' => [],
            'config'          => array_replace(config(OSPOS::class)->settings, ['dateformat' => 'Y-m-d', 'timeformat' => 'H:i:s']),
            'grants'          => [],
            'permission_ids'  => ['reports_sales'],
            'person_id'       => 42,
            'user_info'       => (object) ['person_id' => 42, 'first_name' => 'Test', 'last_name' => 'Employee'],
        ];
        view('viewData', $data);

        return view('reports/listing', $data);
    }

    /**
     * Builds a controller action instance with permission and response services set for the test.
     *
     * @param array<string, bool> $grants Grants to return for the test employee.
     */
    private function makeController(array $grants, ?ReportsOverview $overview = null): Reports_overview
    {
        session()->set('person_id', 42);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $permissionId, ?int $personId): bool => $grants[$permissionId] ?? false);
        $employee->method('get_info')->willReturn((object) ['first_name' => 'Test', 'last_name' => 'Employee']);

        $reflection = new ReflectionClass(Reports_overview::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        (new ReflectionClass(Secure_Controller::class))->getProperty('employee')->setValue($controller, $employee);
        (new ReflectionClass(Controller::class))->getProperty('response')->setValue($controller, service('response'));
        $response = service('response');
        $response->setStatusCode(200)->setBody('');

        if ($overview !== null) {
            $reflection->getProperty('overview')->setValue($controller, $overview);
        }

        return $controller;
    }

    /**
     * Reads the numeric amount from a localized currency string for reconciliation assertions.
     */
    private function formattedAmount(string $formatted): float
    {
        return (float) preg_replace('/[^0-9.\-]/', '', $formatted);
    }

    /**
     * Asserts that a denied endpoint returns no report data.
     */
    private function assertDeniedWithoutData(ResponseInterface $response): void
    {
        $this->assertSame(403, $response->getStatusCode());
        $data = json_decode($response->getBody(), true);
        $this->assertArrayHasKey('error', $data);
        $this->assertArrayNotHasKey('sales_today', $data);
        $this->assertArrayNotHasKey('labels', $data);
    }
}
