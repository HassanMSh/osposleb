<?php

namespace Tests;

use App\Controllers\Expenses as ExpensesController;
use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ReportsOverview;
use App\Models\Sale;
use App\Models\Show_sales;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionClass;
use Throwable;

/**
 * Covers period summary and selected receipt printing, plus the Expenses print flow.
 *
 * @internal
 */
final class PrintSlipsTest extends CIUnitTestCase
{
    /**
     * Loads the formatting helpers and minimal settings for the slip views.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper(['currency', 'locale']);
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'language_code'              => 'en',
            'address'                    => 'Test address',
            'company'                    => 'Test shop',
            'currency_decimals'          => 2,
            'currency_symbol'            => '$',
            'dateformat'                 => 'Y-m-d',
            'date_or_time_format'        => '',
            'invoice_enable'             => true,
            'lbp_exchange_rate'          => '90000',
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
            'theme'                      => 'flatly',
            'timeformat'                 => 'H:i:s',
            'thousands_separator'        => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
        $showSales = $this->createMock(Show_sales::class);
        $showSales->method('getUsers')->willReturn([]);
        Factories::injectMock('models', Show_sales::class, $showSales);
    }

    /**
     * Refuses the period figures and slip without the Sales Reports grant.
     */
    public function testPeriodFiguresAndSlipRequireReportsSalesGrant(): void
    {
        $overview = $this->createMock(ReportsOverview::class);
        $overview->expects($this->never())->method('getReceiptData');

        $jsonController = $this->makeSalesController(['reports_sales' => false], $this->createMock(Sale::class));
        $this->setProperty($jsonController, 'periodReports', $overview);
        $jsonResponse = $jsonController->getPeriodFigures();
        $this->assertSame(403, $jsonResponse->getStatusCode());

        $slipController = $this->makeSalesController(['reports_sales' => false], $this->createMock(Sale::class));
        $this->setProperty($slipController, 'periodReports', $overview);
        $slipResponse = $slipController->getPrintSummary();

        $this->assertSame(302, $slipResponse->getStatusCode());
        $this->assertStringContainsString('no_access/sales/reports_sales', $slipResponse->getHeaderLine('Location'));
    }

    /**
     * Requires Sales Reports for every Show sales endpoint and rejects malformed employee ids before reading sales.
     */
    public function testShowSalesEndpointsCheckAccessAndRejectBadEmployeeIds(): void
    {
        $denied = $this->makeSalesController(['reports_sales' => false], $this->createMock(Sale::class));
        $this->assertSame(403, $denied->getSearch()->getStatusCode());
        $this->assertSame(403, $denied->getPeriodFigures()->getStatusCode());
        $this->assertSame(302, $denied->getPrintSummary()->getStatusCode());
        $this->assertSame(302, $denied->getReceiptPreview(1)->getStatusCode());

        foreach ([['not-an-id'], '-1', 'abc', '1 OR 1=1'] as $employeeId) {
            $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setSalesRequestValues($controller, ['employee_id' => $employeeId]);
            $this->assertSame(400, $controller->getSearch()->getStatusCode());

            $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setSalesRequestValues($controller, ['employee_id' => $employeeId]);
            $this->assertSame(400, $controller->getPeriodFigures()->getStatusCode());

            $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setSalesRequestValues($controller, ['employee_id' => $employeeId]);
            $this->assertSame(400, $controller->getPrintSummary()->getStatusCode());
        }
    }

    /**
     * Hides protected totals without Receiving Reports and returns employee profit and drawer without period purchases or expenses.
     */
    public function testShowSalesPeriodFiguresKeepReceivingPermissionAndEmployeeScope(): void
    {
        $baseFigures = [
            'sales_total'   => ['total' => 7.0, 'lbp_total' => 630000],
            'sales_count'   => 1,
            'returns_count' => 0,
            'payments'      => ['Cash' => ['total' => 7.0]],
        ];
        $employeeFigures = $baseFigures + [
            'item_profit' => [
                'sales_before_tax'  => 6.0,
                'sales_with_tax'    => 7.0,
                'cost'              => 2.0,
                'cost_with_tax'     => 2.0,
                'profit_before_tax' => 4.0,
                'profit_with_tax'   => 5.0,
            ],
            'drawer_cash'     => ['total' => 3.0],
            'cash_in'         => ['total' => 7.0],
            'cash_receivings' => ['total' => 3.0],
            'cash_expenses'   => ['total' => 1.0],
            'cash_accounts'   => [],
        ];
        $overview = $this->createMock(ReportsOverview::class);
        $overview->method('getReceiptData')->willReturn($this->periodReceiptData());
        $overview->method('getEmployeeSalesReceiptData')->willReturn($baseFigures);
        $overview->method('getShowSalesEmployeeReceiptData')->willReturn($employeeFigures);
        $overview->method('formatDrawerAccounts')->willReturn([]);

        $showSales = $this->createMock(Show_sales::class);
        $showSales->method('getUsers')->willReturn([[
            'id'       => 13,
            'name'     => 'Test Employee',
            'username' => 'cashier13',
            'deleted'  => false,
            'label'    => 'Test Employee',
        ]]);
        $showSales->method('getUser')->willReturn([
            'id'       => 42,
            'name'     => 'Test Employee',
            'username' => 'cashier42',
            'deleted'  => false,
            'label'    => 'Test Employee',
        ]);
        Factories::injectMock('models', Show_sales::class, $showSales);

        foreach ([[], ['employee_id' => '42']] as $query) {
            $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setSalesRequestValues($controller, ['period' => 'range', 'start_date' => '2026-12-01', 'end_date' => '2026-12-13'] + $query);
            $this->setProperty($controller, 'periodReports', $overview);
            $figures = json_decode($controller->getPeriodFigures()->getBody(), true);

            foreach (['item_profit', 'drawer', 'bought', 'expenses', 'net'] as $protectedField) {
                $this->assertArrayNotHasKey($protectedField, $figures, 'No Receiving Reports: ' . $protectedField);
            }
            if (isset($query['employee_id'])) {
                $this->assertSame('Test Employee (cashier42)', $figures['user_label']);
                $this->assertSame('Test Employee (cashier13)', $figures['users'][0]['label']);
            }
        }

        $controller = $this->makeSalesController(['reports_sales' => true, 'reports_receivings' => true], $this->createMock(Sale::class));
        $this->setSalesRequestValues($controller, [
            'period'      => 'range',
            'start_date'  => '2026-12-01',
            'end_date'    => '2026-12-13',
            'employee_id' => '42',
        ]);
        $this->setProperty($controller, 'periodReports', $overview);
        $figures = json_decode($controller->getPeriodFigures()->getBody(), true);

        $this->assertArrayHasKey('item_profit', $figures);
        $this->assertArrayHasKey('drawer', $figures);

        foreach (['bought', 'expenses', 'net'] as $periodField) {
            $this->assertArrayNotHasKey($periodField, $figures);
        }
    }

    /**
     * Uses one period report for sales, item-profit figures, costs, and drawer data in JSON and on the slip.
     */
    public function testPeriodFiguresAndSlipUseTheSameReportData(): void
    {
        $receiptData = $this->periodReceiptData();
        $overview    = $this->createMock(ReportsOverview::class);
        $overview->expects($this->exactly(2))
            ->method('getReceiptData')
            ->with(
                $this->callback(static fn (DateTimeImmutable $start): bool => $start->format('Y-m-d H:i:s') === '2026-12-01 00:00:00'),
                $this->callback(static fn (DateTimeImmutable $end): bool => $end->format('Y-m-d H:i:s') === '2026-12-13 23:59:59'),
                true,
            )
            ->willReturn($receiptData);
        $overview->method('formatDrawerAccounts')->willReturn([
            ['id' => 42, 'name' => 'Test Employee', 'username' => null, 'total' => '$3.00', 'cash_in' => '$8.00', 'receivings' => '$3.00', 'expenses' => '$2.00'],
        ]);

        $controller = $this->makeSalesController(['reports_sales' => true, 'reports_receivings' => true], $this->createMock(Sale::class));
        $this->setSalesRequestValues($controller, [
            'period'     => 'range',
            'start_date' => '2026-12-01',
            'end_date'   => '2026-12-13',
        ]);
        $this->setProperty($controller, 'periodReports', $overview);

        $jsonResponse = $controller->getPeriodFigures();
        $json         = json_decode($jsonResponse->getBody(), true);
        $slipResponse = $controller->getPrintSummary();

        $this->assertSame(200, $jsonResponse->getStatusCode());
        $this->assertSame('$7.00', $json['sold']['store']);
        $this->assertSame('$9.50', $json['bought']);
        $this->assertSame('$2.50', $json['expenses']);
        $this->assertSame('-$5.00', $json['net']);
        $this->assertSame([
            'sales_before_tax'  => '$6.00',
            'sales_with_tax'    => '$7.00',
            'cost'              => '$2.00',
            'cost_with_tax'     => '$2.00',
            'profit_before_tax' => '$4.00',
            'profit_with_tax'   => '$5.00',
        ], $json['item_profit']);
        $this->assertSame(200, $slipResponse->getStatusCode());
        $this->assertStringContainsString(to_currency(7.0), $slipResponse->getBody());
        $this->assertStringContainsString(to_currency(-5.0), $slipResponse->getBody());
        $this->assertStringContainsString(esc(format_lbp(630000)), $slipResponse->getBody());
        $this->assertStringContainsString('2026-12-01', $slipResponse->getBody());
        $this->assertStringContainsString('2026-12-13', $slipResponse->getBody());
        $this->assertStringContainsString(lang('Reports.sales_period_slip_title'), $slipResponse->getBody());

        $this->assertStringContainsString(lang('Reports.item_profit'), $slipResponse->getBody());

        foreach (['sales_before_vat' => '$6.00', 'sales_with_vat' => '$7.00', 'cost_of_items_sold' => '$2.00', 'profit_before_vat' => '$4.00', 'profit_with_vat' => '$5.00'] as $label => $amount) {
            $this->assertMatchesRegularExpression('~>' . preg_quote(lang('Reports.' . $label), '~') . '</bdi></td>\s*<td class="total-value"><span dir="ltr">' . preg_quote($amount, '~') . '<~', $slipResponse->getBody());
        }
    }

    /**
     * Returns figures and rows together for a named period without date parameters, including the cache revision.
     */
    public function testShowSalesSearchReturnsFiguresAndRevisionForToday(): void
    {
        $this->requireTestDatabase();
        helper('tabular');
        $showSales = $this->createMock(Show_sales::class);
        $showSales->method('getUsers')->willReturn([]);
        $showSales->method('getPage')->willReturn([
            'count'           => 0,
            'completed_sales' => 2,
            'sales'           => [],
            'payments'        => [],
            'totals'          => null,
        ]);
        Factories::injectMock('models', Show_sales::class, $showSales);
        $overview = $this->createMock(ReportsOverview::class);
        $overview->method('getReceiptData')->willReturn($this->periodReceiptData());
        $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
        $this->setProperty($controller, 'periodReports', $overview);
        $this->setSalesRequestValues($controller, ['period' => 'today', 'totals' => '1']);

        $response = $controller->getSearch();
        $json     = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayHasKey('figures', $json);
        $this->assertNotSame('', $json['figures']['start_date']);
        $this->assertSame($json['figures']['start_date'] . ':' . $json['figures']['end_date'] . ':2:0:0', $json['revision']);
        $this->assertFalse($json['stale']);
        $this->assertArrayNotHasKey('completed_sales', $json);
        $this->assertArrayNotHasKey('completed_sales', $json['figures']);
    }

    /**
     * Gives equal sales another revision for other dates and for other cost access, and marks an answer that an edit overtook.
     */
    public function testShowSalesRevisionCoversDatesAccessAndEditsDuringTheAnswer(): void
    {
        $this->requireTestDatabase();
        helper('tabular');
        $answer = function (string $day, bool $costs, int $before, int $after): array {
            $showSales = $this->createMock(Show_sales::class);
            $showSales->method('getPage')->willReturn(['count' => 0, 'completed_sales' => 1, 'sales' => [], 'payments' => [], 'totals' => null]);
            $showSales->method('getLastSaleChange')->willReturnOnConsecutiveCalls($before, $after);
            Factories::injectMock('models', Show_sales::class, $showSales);
            $controller = $this->makeSalesController(['reports_sales' => true, 'reports_receivings' => $costs], $this->createMock(Sale::class));
            $this->setSalesRequestValues($controller, ['period' => 'range', 'start_date' => $day, 'end_date' => $day, 'totals' => '0']);

            return json_decode($controller->getSearch()->getBody(), true);
        };
        $first = $answer('2031-03-04', true, 7, 7);

        $this->assertSame('2031-03-04:2031-03-04:1:7:1', $first['revision']);
        $this->assertFalse($first['stale']);
        $this->assertSame('2031-03-05:2031-03-05:1:7:1', $answer('2031-03-05', true, 7, 7)['revision']);
        $this->assertSame('2031-03-04:2031-03-04:1:7:0', $answer('2031-03-04', false, 7, 7)['revision']);
        $this->assertTrue($answer('2031-03-04', true, 7, 8)['stale']);
    }

    /**
     * Omits figures when the table already has them and returns the cache revision on every page answer.
     */
    public function testShowSalesSearchWithoutTotalsReturnsRevision(): void
    {
        $this->requireTestDatabase();
        helper('tabular');
        $showSales = $this->createMock(Show_sales::class);
        $showSales->method('getPage')->willReturn([
            'count'           => 0,
            'completed_sales' => 4,
            'sales'           => [],
            'payments'        => [],
            'totals'          => null,
        ]);
        Factories::injectMock('models', Show_sales::class, $showSales);
        $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
        $this->setSalesRequestValues($controller, ['period' => 'today', 'totals' => '0']);

        $json = json_decode($controller->getSearch()->getBody(), true);

        $this->assertArrayNotHasKey('figures', $json);
        $this->assertStringEndsWith(':4:0:0', $json['revision']);
        $this->assertArrayNotHasKey('completed_sales', $json);
    }

    /**
     * Builds figures once even when the old separate-snapshot counts would have differed.
     */
    public function testShowSalesSearchBuildsFiguresOnceWhenSnapshotCountsDiffer(): void
    {
        $this->requireTestDatabase();
        helper('tabular');
        $showSales = $this->createMock(Show_sales::class);
        $showSales->method('getUsers')->willReturn([]);
        $showSales->method('getPage')->willReturn([
            'count'           => 0,
            'completed_sales' => 3,
            'sales'           => [],
            'payments'        => [],
            'totals'          => null,
        ]);
        Factories::injectMock('models', Show_sales::class, $showSales);
        $overview = $this->createMock(ReportsOverview::class);
        $overview->expects($this->once())
            ->method('getReceiptData')
            ->willReturn($this->periodReceiptData());
        $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
        $this->setProperty($controller, 'periodReports', $overview);
        $this->setSalesRequestValues($controller, ['period' => 'today', 'totals' => '1']);

        $json = json_decode($controller->getSearch()->getBody(), true);

        $this->assertStringEndsWith(':3:0:0', $json['revision']);
        $this->assertSame(1, $json['figures']['sales_count']);
        $this->assertSame(1, $json['figures']['returns_count']);
        $this->assertArrayNotHasKey('completed_sales', $json['figures']);
    }

    /**
     * Shows the cost amounts beside their labels for each setting state and hides them without receiving access.
     */
    public function testWholesalePriceSettingAndReceivingPermissionControlSlipCosts(): void
    {
        $this->requireTestDatabase();

        $settings = config(OSPOS::class)->settings;

        try {
            foreach ([false, true] as $priceIncludesVat) {
                foreach ([false, true] as $canViewReceivings) {
                    config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $priceIncludesVat;
                    $receiptData                                                  = $this->periodReceiptData();
                    $receiptData['item_profit']['cost_with_tax']                  = 2.2;
                    $overview                                                     = $this->createMock(ReportsOverview::class);
                    $overview->method('getReceiptData')->willReturn($receiptData);
                    $controller = $this->makeSalesController([
                        'reports_sales'      => true,
                        'reports_receivings' => $canViewReceivings,
                    ], $this->createMock(Sale::class));
                    $this->setProperty($controller, 'periodReports', $overview);
                    $this->setSalesRequestValues($controller, [
                        'period'     => 'range',
                        'start_date' => '2026-12-01',
                        'end_date'   => '2026-12-13',
                    ]);

                    $slip = $controller->getPrintSummary()->getBody();

                    if (! $canViewReceivings) {
                        foreach (['cost_before_vat', 'cost_with_vat', 'cost_of_items_sold', 'item_profit'] as $label) {
                            $this->assertStringNotContainsString(lang('Reports.' . $label), $slip);
                        }

                        continue;
                    }

                    $costLines = $priceIncludesVat
                        ? ['cost_before_vat' => '$2.00', 'cost_with_vat' => '$2.20']
                        : ['cost_of_items_sold' => '$2.00'];

                    foreach ($costLines as $label => $amount) {
                        $this->assertMatchesRegularExpression(
                            '~>' . preg_quote(lang('Reports.' . $label), '~') . '</bdi></td>\\s*<td class="total-value"><span dir="ltr">' . preg_quote($amount, '~') . '<~',
                            $slip,
                        );
                    }
                    $this->assertStringNotContainsString(lang($priceIncludesVat ? 'Reports.cost_of_items_sold' : 'Reports.cost_with_vat'), $slip);
                }
            }
        } finally {
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Keeps the sales page cost lines behind the existing permission and VAT-setting conditions.
     */
    public function testSalesManagePageHasConditionalCostLinesBehindReceivingPermission(): void
    {
        $this->requireTestDatabase();

        $settings = config(OSPOS::class)->settings;

        try {
            foreach ([false, true] as $priceIncludesVat) {
                foreach ([false, true] as $canViewReceivings) {
                    $html = $this->renderSalesManagePage($priceIncludesVat, $canViewReceivings);

                    if (! $canViewReceivings) {
                        foreach (['item_profit', 'cost_before_vat', 'cost_with_vat', 'cost_of_items_sold'] as $label) {
                            $this->assertStringNotContainsString(lang('Reports.' . $label), $html);
                        }

                        continue;
                    }

                    if ($priceIncludesVat) {
                        $this->assertStringContainsString(lang('Reports.cost_before_vat'), $html);
                        $this->assertStringContainsString('id="sales-period-item-cost-before-vat"', $html);
                        $this->assertStringContainsString(lang('Reports.cost_with_vat'), $html);
                        $this->assertStringContainsString('id="sales-period-item-cost-with-vat"', $html);
                        $this->assertStringNotContainsString('id="sales-period-item-cost"', $html);
                    } else {
                        $this->assertStringContainsString(lang('Reports.cost_of_items_sold'), $html);
                        $this->assertStringContainsString('id="sales-period-item-cost"', $html);
                        $this->assertStringNotContainsString('id="sales-period-item-cost-before-vat"', $html);
                        $this->assertStringNotContainsString('id="sales-period-item-cost-with-vat"', $html);
                    }
                }
            }
        } finally {
            config(OSPOS::class)->settings = $settings;
            Factories::reset('models');
        }
    }

    /**
     * Hides bought, expense, net, item profit, and drawer figures without Receiving Reports access.
     */
    public function testPeriodFiguresOmitProtectedAmountsWithoutReceivingGrant(): void
    {
        $overview = $this->createMock(ReportsOverview::class);
        $overview->expects($this->exactly(2))
            ->method('getReceiptData')
            ->with($this->isInstanceOf(DateTimeImmutable::class), $this->isInstanceOf(DateTimeImmutable::class), false)
            ->willReturn([
                'sales_total'   => ['total' => 7.0, 'lbp_total' => 630000],
                'sales_count'   => 1,
                'returns_count' => 0,
                'payments'      => ['Cash' => ['total' => 7.0]],
            ]);
        $controller = $this->makeSalesController(['reports_sales' => true, 'reports_receivings' => false], $this->createMock(Sale::class));
        $this->setSalesRequestValues($controller, [
            'period'     => 'range',
            'start_date' => '2026-12-01',
            'end_date'   => '2026-12-13',
        ]);
        $this->setProperty($controller, 'periodReports', $overview);

        $jsonBody = $controller->getPeriodFigures()->getBody();
        $data     = json_decode($jsonBody, true);

        $this->assertArrayHasKey('sold', $data);
        $this->assertArrayNotHasKey('item_profit', $data);
        $this->assertArrayNotHasKey('bought', $data);
        $this->assertArrayNotHasKey('expenses', $data);
        $this->assertArrayNotHasKey('net', $data);
        $this->assertArrayNotHasKey('drawer', $data);

        foreach (['item_profit', 'sales_before_vat', 'sales_with_vat', 'cost_of_items_sold', 'profit_before_vat', 'profit_with_vat', 'sales_period_totals'] as $label) {
            $this->assertStringNotContainsString(lang('Reports.' . $label), $jsonBody);
        }
        $body = $controller->getPrintSummary()->getBody();
        $this->assertStringContainsString(lang('Reports.sold'), $body);
        $this->assertStringNotContainsString(lang('Reports.bought'), $body);
        $this->assertStringNotContainsString(lang('Reports.expenses'), $body);
        $this->assertStringNotContainsString(lang('Reports.net'), $body);
        $this->assertStringNotContainsString('item_profit', $body);

        foreach (['item_profit', 'sales_before_vat', 'sales_with_vat', 'cost_of_items_sold', 'profit_before_vat', 'profit_with_vat', 'sales_period_totals'] as $label) {
            $this->assertStringNotContainsString(lang('Reports.' . $label), $body);
        }
        $this->assertStringNotContainsString(lang('Reports.overview_drawer_cash'), $body);
    }

    /**
     * Rejects malformed and reversed date ranges before any report query runs.
     */
    public function testPeriodEndpointsRejectBadDates(): void
    {
        $overview = $this->createMock(ReportsOverview::class);
        $overview->expects($this->never())->method('getReceiptData');

        foreach ([
            ['start_date' => '2026-13-40', 'end_date' => '2026-12-13'],
            ['start_date' => '2026-12-14', 'end_date' => '2026-12-13'],
        ] as $range) {
            $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setProperty($controller, 'periodReports', $overview);
            $this->setSalesRequestValues($controller, ['period' => 'range'] + $range);
            $response = $controller->getPeriodFigures();

            $this->assertSame(400, $response->getStatusCode());
            $this->assertArrayHasKey('error', json_decode($response->getBody(), true));
        }

        $slipController = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
        $this->setProperty($slipController, 'periodReports', $overview);
        $this->setSalesRequestValues($slipController, ['period' => 'range', 'start_date' => '2026-12-14', 'end_date' => '2026-12-13']);
        $this->assertSame(400, $slipController->getPrintSummary()->getStatusCode());
    }

    /**
     * Returns 400 for arrays and NUL bytes in date inputs across the figures and slip endpoints.
     */
    public function testPeriodEndpointsRejectArraysAndNullBytes(): void
    {
        $invalidRanges = [
            ['period' => ['range'], 'start_date' => '2026-12-01', 'end_date' => '2026-12-13'],
            ['period'     => "range\0invalid", 'start_date' => '2026-12-01', 'end_date' => '2026-12-13'],
            ['start_date' => ['2026-12-01'], 'end_date' => '2026-12-13'],
            ['start_date' => "2026-12-01\0invalid", 'end_date' => '2026-12-13'],
            ['start_date' => '2026-12-01', 'end_date' => ["2026-12-13\0"]],
        ];

        foreach ($invalidRanges as $range) {
            $query = array_replace(['period' => 'range'], $range);

            $figuresController = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setSalesRequestValues($figuresController, $query);
            $this->assertSame(400, $figuresController->getPeriodFigures()->getStatusCode());

            $slipController = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
            $this->setSalesRequestValues($slipController, $query);
            $this->assertSame(400, $slipController->getPrintSummary()->getStatusCode());
        }
    }

    /**
     * Ends every named period at 23:59:59 in date-only and timestamp modes, including the initial Today range.
     */
    public function testNamedPeriodsEndAtTheEndOfTodayInBothDateModes(): void
    {
        $today = new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
        $today = $today->setTime(0, 0);

        foreach (['', 1] as $dateMode) {
            config(OSPOS::class)->settings['date_or_time_format'] = $dateMode;
            $overview                                             = $this->createMock(ReportsOverview::class);
            $overview->expects($this->exactly(4))
                ->method('getReceiptData')
                ->with(
                    $this->isInstanceOf(DateTimeImmutable::class),
                    $this->callback(static fn (DateTimeImmutable $end): bool => $end->format('Y-m-d H:i:s') === $today->format('Y-m-d') . ' 23:59:59'),
                    false,
                )
                ->willReturn([
                    'sales_total'   => ['total' => 2.0, 'lbp_total' => 180000],
                    'sales_count'   => 1,
                    'returns_count' => 0,
                    'payments'      => [],
                ]);

            foreach (['today', 'week', 'month', 'year'] as $period) {
                $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
                $this->setProperty($controller, 'periodReports', $overview);
                $this->setSalesRequestValues($controller, ['period' => $period]);
                $response    = $controller->getPeriodFigures();
                $expectedEnd = empty($dateMode) ? $today->format('Y-m-d') : $today->format('Y-m-d') . ' 23:59:59';

                $this->assertSame(200, $response->getStatusCode());
                $this->assertSame($expectedEnd, json_decode($response->getBody(), true)['end_date']);
            }
        }
    }

    /**
     * Accepts timestamp bounds when the shop has enabled date and time filtering.
     */
    public function testPeriodFiguresAcceptTimestampBounds(): void
    {
        config(OSPOS::class)->settings['date_or_time_format'] = 1;
        $overview                                             = $this->createMock(ReportsOverview::class);
        $overview->expects($this->once())
            ->method('getReceiptData')
            ->with(
                $this->callback(static fn (DateTimeImmutable $start): bool => $start->format('Y-m-d H:i:s') === '2026-12-01 09:15:00'),
                $this->callback(static fn (DateTimeImmutable $end): bool => $end->format('Y-m-d H:i:s') === '2026-12-13 15:45:00'),
                false,
            )
            ->willReturn([
                'sales_total'   => ['total' => 2.0, 'lbp_total' => 180000],
                'sales_count'   => 1,
                'returns_count' => 0,
                'payments'      => [],
            ]);
        $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
        $this->setProperty($controller, 'periodReports', $overview);
        $this->setSalesRequestValues($controller, [
            'period'     => 'range',
            'start_date' => '2026-12-01 09:15:00',
            'end_date'   => '2026-12-13 15:45:00',
        ]);

        $response = $controller->getPeriodFigures();

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * Keeps selected receipt order and excludes kitchen-ticket markup in both till layouts.
     */
    public function testSelectedReceiptsKeepOrderAndOmitKitchenTickets(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $controller = $this->makeReceiptController($layout, static fn (int $saleId): string => 'Receipt ' . $saleId);
            $controller->expects($this->once())
                ->method('renderReceiptBatch')
                ->with($this->callback(static fn (array $data): bool => $data['receipts'] === ['Receipt 3', 'Receipt 1', 'Receipt 2']))
                ->willReturn(implode('|', ['Receipt 3', 'Receipt 1', 'Receipt 2']));

            $response = $controller->getPrintReceipts('3:1:2');

            $this->assertSame('Receipt 3|Receipt 1|Receipt 2', $response->getBody());
        }

        $salesSource = file_get_contents(APPPATH . 'Controllers/Sales.php');
        $printSource = file_get_contents(APPPATH . 'Views/sales/print_receipts.php');
        $this->assertIsString($salesSource);
        $this->assertIsString($printSource);
        $this->assertStringContainsString('view(\'sales/\' . $this->config[\'receipt_template\'], $saleData)', $salesSource);
        $this->assertStringNotContainsString('sales/kitchen_ticket', $printSource);
    }

    /**
     * A route written for one of these controllers would switch off every automatic address it has, such as /sales.
     */
    public function testPrintPagesUseAutomaticAddresses(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        $this->assertIsString($routes);
        $this->assertDoesNotMatchRegularExpression('/[\'"](Sales|Expenses)::/', $routes);
    }

    /**
     * Refuses selected receipt printing without the Reports Sales grant.
     */
    public function testSelectedReceiptPrintRequiresReportsSalesGrant(): void
    {
        $controller = $this->getMockBuilder(SalesController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['areCompletedSales', 'renderCustomerReceiptForPrint', 'renderReceiptBatch'])
            ->getMock();
        $controller->expects($this->never())->method('areCompletedSales');
        $controller->expects($this->never())->method('renderCustomerReceiptForPrint');
        $this->configureSalesController($controller, ['reports_sales' => false], $this->createMock(Sale::class), []);

        $response = $controller->getPrintReceipts('1');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('no_access/sales/reports_sales', $response->getHeaderLine('Location'));
    }

    /**
     * Rejects missing, malformed, duplicate, unknown, and incomplete receipt selections before rendering.
     */
    public function testBadReceiptIdsReturnNotFoundWithoutPrinting(): void
    {
        $renderCount = 0;
        $controller  = $this->makeReceiptController('restaurant', static function (int $saleId) use (&$renderCount): string {
            $renderCount++;

            return 'receipt';
        });

        foreach (['', '3::1', '3:3'] as $ids) {
            try {
                $controller->getPrintReceipts($ids);
                $this->fail('Expected a 404 for receipt ids: ' . $ids);
            } catch (PageNotFoundException) {
                $this->assertTrue(true);
            }
        }

        $unknown = $this->makeReceiptController('restaurant', static fn (int $saleId): string => 'receipt', false);

        try {
            $unknown->getPrintReceipts('999');
            $this->fail('Expected a 404 for an unknown or incomplete receipt.');
        } catch (PageNotFoundException) {
            $this->assertSame(0, $renderCount);
        }
    }

    /**
     * Prints every matched expense and totals amounts by payment type after the screen filters and search.
     */
    public function testExpensesPrintUsesAllFilteredRowsAndTotals(): void
    {
        $rows = [];

        for ($id = 1; $id <= 17; $id++) {
            $rows[] = (object) [
                'expense_id'    => $id,
                'date'          => '2026-12-13 10:00:00',
                'amount'        => '2.00',
                'payment_type'  => $id % 2 === 0 ? 'Card' : 'Cash',
                'category_name' => 'Food',
                'description'   => 'Market purchase',
            ];
        }
        $result = $this->createMock(ResultInterface::class);
        $result->method('getResult')->willReturn($rows);
        $expense = $this->createMock(Expense::class);
        $expense->expects($this->once())
            ->method('search')
            ->with('market', [
                'start_date'    => '2026-12-01',
                'end_date'      => '2026-12-13',
                'only_cash'     => true,
                'only_due'      => false,
                'only_check'    => false,
                'only_credit'   => false,
                'only_debit'    => false,
                'only_external' => false,
                'is_deleted'    => false,
            ], 0, 0, 'expense_id', 'asc')
            ->willReturn($result);

        $controller = $this->getMockBuilder(ExpensesController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['renderExpensesListSlip'])
            ->getMock();
        $controller->expects($this->once())
            ->method('renderExpensesListSlip')
            ->with($this->callback(static fn (array $data): bool => count($data['rows']) === 17
                    && $data['expense_total'] === '34.00'
                    && $data['payment_totals'] === ['Card' => '16.00', 'Cash' => '18.00']))
            ->willReturn('17 expenses');

        $this->configureExpensesController($controller, ['expenses' => true], $expense, [
            'search'     => 'market',
            'start_date' => '2026-12-01',
            'end_date'   => '2026-12-13',
            'filters'    => ['only_cash'],
            'sort'       => 'expense_id',
            'order'      => 'asc',
        ]);

        $response = $controller->getPrintList();

        $this->assertSame('17 expenses', $response->getBody());
    }

    /**
     * Refuses the Expenses print endpoint without the Expenses module grant.
     */
    public function testExpensesPrintRequiresExpensesModuleGrant(): void
    {
        $expense = $this->createMock(Expense::class);
        $expense->expects($this->never())->method('search');
        $controller = $this->makeExpensesController(['expenses' => false], $expense);

        $response = $controller->getPrintList();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('no_access/expenses', $response->getHeaderLine('Location'));
    }

    /**
     * Opens the period slip or selected receipts in a browser, while Expenses keeps its browser print fallback.
     */
    public function testManagePrintButtonsOpenTheRightBrowserPrintPage(): void
    {
        $sales = file_get_contents(APPPATH . 'Views/sales/manage.php');
        $this->assertIsString($sales);
        $this->assertStringContainsString('sales/printReceipts', $sales);
        $this->assertStringContainsString('sales/printSummary', $sales);
        $this->assertStringContainsString('window.open(', $sales);
        $this->assertStringNotContainsString('printdoc();', $sales);

        $expenses = file_get_contents(APPPATH . 'Views/expenses/manage.php');
        $this->assertIsString($expenses);
        $this->assertStringContainsString("if (!(window.posApp && typeof window.posApp.print === 'function'))", $expenses);
        $this->assertStringContainsString('printdoc();', $expenses);
    }

    /**
     * Sends list slips to the receipt printer and closes only after a successful desktop print.
     */
    public function testSlipPagesUseReceiptPrintAndShowRetryAfterFailure(): void
    {
        $printSource = file_get_contents(APPPATH . 'Views/partial/print_receipt.php');
        $this->assertIsString($printSource);
        $this->assertStringContainsString("window.posApp.print('<?= \$print_kind ?>')", $printSource);

        foreach (['reports/today_sales_receipt.php', 'expenses/print_list.php', 'sales/print_receipts.php'] as $path) {
            $source = file_get_contents(APPPATH . 'Views/' . $path);
            $this->assertIsString($source);
            $this->assertStringContainsString("'selected_printer' => 'receipt_printer'", $source);
            $this->assertStringContainsString("view('partial/print_slip_then_close')", $source);
            $this->assertStringContainsString('print_controls', $source);
        }

        $script = file_get_contents(APPPATH . 'Views/partial/print_slip_then_close.php');
        $this->assertIsString($script);
        $this->assertStringContainsString('if (printed) {', $script);
        $this->assertStringContainsString('window.close();', $script);

        $selectedReceipts = file_get_contents(APPPATH . 'Views/sales/print_receipts.php');
        $this->assertIsString($selectedReceipts);
        $this->assertStringContainsString('window.print();', $selectedReceipts);
        $this->assertStringContainsString("window.addEventListener('afterprint'", $selectedReceipts);
        $this->assertStringContainsString('window.close();', $selectedReceipts);

        $periodSlip = file_get_contents(APPPATH . 'Views/reports/today_sales_receipt.php');
        $this->assertIsString($periodSlip);
        $this->assertStringContainsString("window.addEventListener('afterprint'", $periodSlip);
        $this->assertStringContainsString('window.close();', $periodSlip);

        $styles = file_get_contents(APPPATH . 'Views/partial/receipt_slip_styles.php');
        $this->assertIsString($styles);
        $this->assertStringContainsString('break-before: page', $styles);
        $this->assertStringContainsString('page-break-before: always', $styles);
        $this->assertStringNotContainsString('break-after:', $styles);
        $this->assertStringContainsString('background: #fff', $styles);
        $this->assertStringContainsString('color: #222', $styles);
    }

    /**
     * Builds a Reports Sales controller with an injected request, employee, sale model, and response.
     */
    private function makeSalesController(array $grants, Sale $sale): SalesController
    {
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $this->configureSalesController($controller, $grants, $sale, []);

        return $controller;
    }

    /**
     * Skips the test when there is no test database, because the action sets the isolation level on it.
     */
    private function requireTestDatabase(): void
    {
        try {
            \Config\Database::connect('tests')->initialize();
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }
    }

    /**
     * Renders the Daily Sales page with its receiving permission and VAT-price setting.
     */
    private function renderSalesManagePage(bool $priceIncludesVat, bool $canViewReceivings): string
    {
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $priceIncludesVat;
        config(OSPOS::class)->settings['financial_year'] ??= '1';
        config(OSPOS::class)->settings['lines_per_page'] ??= 10;
        helper('tabular');
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $grant): bool => match ($grant) {
            'reports_sales'      => true,
            'reports_receivings' => $canViewReceivings,
            default              => false,
        });
        Factories::injectMock('models', Employee::class, $employee);
        $controller = $this->makeSalesController([
            'reports_sales'      => true,
            'reports_receivings' => $canViewReceivings,
        ], $this->createMock(Sale::class));
        $this->setProperty($controller, 'config', array_replace(config(OSPOS::class)->settings, ['lines_per_page' => 10]));
        $saleLibrary = $this->createMock(Sale_lib::class);
        $saleLibrary->method('get_customer')->willReturn(-1);
        $this->setProperty($controller, 'sale_lib', $saleLibrary);

        service('renderer')->setVar('controller_name', 'sales');
        ob_start();

        try {
            $controller->getManage();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Supplies query parameters to a Sales action without calling the secure controller constructor.
     *
     * @param array<string, mixed> $get Query values sent by the Daily Sales page.
     */
    private function setSalesRequestValues(SalesController $controller, array $get): void
    {
        $request = new IncomingRequest(new App(), new URI('/sales/periodFigures'), null, new UserAgent());
        $request->setGlobal('get', $get);
        $this->setProperty($controller, 'request', $request);
    }

    /**
     * Supplies representative item-profit, summary, payment, and drawer figures to JSON and slip endpoint tests.
     *
     * @return array<string, mixed> Summary, item-profit, payment, and drawer figures from ReportsOverview.
     */
    private function periodReceiptData(): array
    {
        return [
            'sales_total'   => ['total' => 7.0, 'lbp_total' => 630000],
            'sales_count'   => 1,
            'returns_count' => 1,
            'payments'      => ['Cash' => ['total' => 8.0], 'Credit Card' => ['total' => -1.0]],
            'item_profit'   => [
                'sales_before_tax'  => 6.0,
                'sales_with_tax'    => 7.0,
                'cost'              => 2.0,
                'cost_with_tax'     => 2.0,
                'profit_before_tax' => 4.0,
                'profit_with_tax'   => 5.0,
            ],
            'bought_total'    => 9.5,
            'expenses_total'  => 2.5,
            'net_total'       => -5.0,
            'drawer_cash'     => ['total' => 3.0],
            'cash_in'         => ['total' => 8.0],
            'cash_receivings' => ['total' => 3.0],
            'cash_expenses'   => ['total' => 2.0],
            'cash_accounts'   => [
                ['id' => 42, 'name' => 'Test Employee', 'username' => null, 'total' => 3.0, 'cash_in' => 8.0, 'receivings' => 3.0, 'expenses' => 2.0],
            ],
        ];
    }

    /**
     * Injects request state and the dependencies used by a Sales print action.
     */
    private function configureSalesController(SalesController $controller, array $grants, Sale $sale, array $get): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $grant): bool => $grants[$grant] ?? false);
        $employee->method('get_info')->willReturn((object) ['first_name' => 'Test', 'last_name' => 'Employee']);
        $response = service('response');
        $response->setStatusCode(200)->setBody('');
        $this->setSalesRequestValues($controller, $get);
        $this->setProperty($controller, 'response', $response);
        $this->setProperty($controller, 'session', session());
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'sale', $sale);
        $this->setProperty($controller, 'config', array_replace(config(OSPOS::class)->settings, [
            'dateformat'       => 'Y-m-d',
            'invoice_enable'   => true,
            'receipt_template' => 'receipt_default',
            'timeformat'       => 'H:i:s',
        ]));
        $controller->global_view_data = [
            'allowed_modules' => [],
            'user_info'       => (object) ['person_id' => 42, 'first_name' => 'Test', 'last_name' => 'Employee'],
            'config'          => array_replace(config(OSPOS::class)->settings, ['dateformat' => 'Y-m-d', 'timeformat' => 'H:i:s']),
        ];
        view('viewData', $controller->global_view_data);
        session()->set('person_id', 42);
    }

    /**
     * Builds a Sales controller mock for selected receipt rendering.
     *
     * @param callable(int): string $renderReceipt Receipt renderer callback.
     */
    private function makeReceiptController(string $layout, callable $renderReceipt, bool $completedSales = true): SalesController
    {
        $controller = $this->getMockBuilder(SalesController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['areCompletedSales', 'renderCustomerReceiptForPrint', 'renderReceiptBatch'])
            ->getMock();
        $controller->method('areCompletedSales')->willReturn($completedSales);
        $controller->method('renderCustomerReceiptForPrint')->willReturnCallback($renderReceipt);
        $this->configureSalesController($controller, ['reports_sales' => true], $this->createMock(Sale::class), []);
        $this->setProperty($controller, 'config', array_replace(config(OSPOS::class)->settings, [
            'receipt_template' => 'receipt_default',
            'till_layout'      => $layout,
        ]));

        return $controller;
    }

    /**
     * Builds an Expenses controller with an injected request, employee, model, and response.
     */
    private function makeExpensesController(array $grants, Expense $expense): ExpensesController
    {
        $controller = (new ReflectionClass(ExpensesController::class))->newInstanceWithoutConstructor();
        $this->configureExpensesController($controller, $grants, $expense, []);

        return $controller;
    }

    /**
     * Injects request state and the dependencies used by the Expenses print action.
     */
    private function configureExpensesController(ExpensesController $controller, array $grants, Expense $expense, array $get): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_module_grant')->willReturnCallback(static fn (string $grant): bool => $grants[$grant] ?? false);
        $employee->method('get_info')->willReturn((object) ['first_name' => 'Test', 'last_name' => 'Employee']);
        $request = new IncomingRequest(new App(), new URI('/expenses/printList'), null, new UserAgent());
        $request->setGlobal('get', $get);
        $response = service('response');
        $response->setStatusCode(200)->setBody('');
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'response', $response);
        $this->setProperty($controller, 'session', session());
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'expense', $expense);
        $controller->global_view_data = [
            'allowed_modules' => [],
            'user_info'       => (object) ['person_id' => 42, 'first_name' => 'Test', 'last_name' => 'Employee'],
            'config'          => array_replace(config(OSPOS::class)->settings, ['dateformat' => 'Y-m-d', 'timeformat' => 'H:i:s']),
        ];
        session()->set('person_id', 42);
    }

    /**
     * Sets a controller property for a unit test without invoking its secure constructor.
     */
    private function setProperty(object $controller, string $name, mixed $value): void
    {
        $controllerClass = $controller instanceof SalesController ? SalesController::class : ExpensesController::class;
        (new ReflectionClass($controllerClass))->getProperty($name)->setValue($controller, $value);
    }
}
