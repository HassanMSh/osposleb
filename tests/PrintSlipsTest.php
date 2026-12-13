<?php

namespace Tests;

use App\Controllers\Expenses as ExpensesController;
use App\Controllers\Sales as SalesController;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Sale;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Covers the Daily Sales and Expenses print flows used by the Till desktop app.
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
            'address'                   => 'Test address',
            'company'                   => 'Test shop',
            'currency_decimals'         => 2,
            'currency_symbol'           => '$',
            'dateformat'                => 'Y-m-d',
            'invoice_enable'            => true,
            'lbp_exchange_rate'         => '90000',
            'number_locale'             => 'en_US',
            'receipt_font_size'         => 12,
            'receipt_show_company_name' => true,
            'theme'                     => 'flatly',
            'timeformat'                => 'H:i:s',
            'thousands_separator'       => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    /**
     * Refuses Daily Sales printing without the Reports Sales grant.
     */
    public function testDailySalesPrintRequiresReportsSalesGrant(): void
    {
        $sales = $this->createMock(Sale::class);
        $sales->expects($this->never())->method('search');
        $controller = $this->makeSalesController(['reports_sales' => false], $sales);

        $response = $controller->getPrintDaily();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('no_access/sales/reports_sales', $response->getHeaderLine('Location'));
    }

    /**
     * Loads every filtered Daily Sales row in the same search and sort order, without a page limit.
     */
    public function testDailySalesPrintUsesAllMatchingRowsAndScreenFilters(): void
    {
        $rows = [];

        for ($id = 1; $id <= 35; $id++) {
            $rows[] = (object) ['sale_id' => $id, 'sale_time' => '2026-12-13 10:00:00', 'total' => '1.00'];
        }

        $result = $this->createMock(ResultInterface::class);
        $result->method('getResult')->willReturn($rows);
        $sale = $this->createMock(Sale::class);
        $sale->method('is_valid_receipt')->with('Hamra')->willReturn(false);
        $sale->expects($this->once())
            ->method('search')
            ->with('Hamra', [
                'sale_type'         => 'all',
                'location_id'       => 'all',
                'start_date'        => '2026-12-01',
                'end_date'          => '2026-12-13',
                'only_cash'         => true,
                'only_due'          => false,
                'only_check'        => false,
                'selected_customer' => false,
                'only_creditcard'   => false,
                'only_invoices'     => true,
                'is_valid_receipt'  => false,
            ], 0, 0, 'sale_time', 'desc')
            ->willReturn($result);

        $controller = $this->getMockBuilder(SalesController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDailySalesPrintTotals', 'renderDailySalesSlip'])
            ->getMock();
        $controller->expects($this->once())
            ->method('getDailySalesPrintTotals')
            ->with($rows, range(1, 35), $this->anything())
            ->willReturn(['payments' => [], 'sales_total' => '35.00', 'lbp_total' => 3150000, 'sales_count' => 35, 'returns_count' => 0]);
        $controller->expects($this->once())
            ->method('renderDailySalesSlip')
            ->with($this->callback(static fn (array $data): bool => count($data['rows']) === 35
                && array_map(static fn (object $sale): int => (int) $sale->sale_id, $data['rows']) === range(1, 35)
                && $data['show_sale_date']))
            ->willReturn('35 rows');

        $this->configureSalesController($controller, ['reports_sales' => true], $sale, [
            'search'     => 'Hamra',
            'start_date' => '2026-12-01',
            'end_date'   => '2026-12-13',
            'filters'    => ['only_cash', 'only_invoices'],
            'sort'       => 'sale_time',
            'order'      => 'desc',
        ]);

        $response = $controller->getPrintDaily();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('35 rows', $response->getBody());
    }

    /**
     * Includes completed returns in store and pound totals, and marks missing saved pounds unavailable.
     */
    public function testDailySalesTotalsIncludeReturnsAndDetectMissingPounds(): void
    {
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $summarize  = new ReflectionMethod(SalesController::class, 'summarizeDailySalesPrintRows');
        $sales      = [
            (object) ['total' => '10.00'],
            (object) ['total' => '-3.00'],
        ];
        $metadata = [
            ['sale_id' => 1, 'sale_type' => SALE_TYPE_POS, 'lbp_total' => 900000],
            ['sale_id' => 2, 'sale_type' => SALE_TYPE_RETURN, 'lbp_total' => -270000],
        ];
        $payments = [
            ['sale_id' => 1, 'payment_type' => 'Cash', 'payment_amount' => '10.00'],
            ['sale_id' => 2, 'payment_type' => 'Cash', 'payment_amount' => '-3.00'],
        ];

        $summarize->setAccessible(true);
        $totals = $summarize->invoke($controller, $sales, [1, 2], $metadata, $payments, []);

        $this->assertSame('7.00', $totals['sales_total']);
        $this->assertSame(1, $totals['sales_count']);
        $this->assertSame(1, $totals['returns_count']);
        $this->assertSame(630000, $totals['lbp_total']);
        $this->assertSame('7.00', $totals['payments'][0]['payment_amount']);
        $this->assertSame([['type' => 'Cash', 'amount' => '10.00']], $totals['payments_by_sale'][1]);
        $this->assertSame([['type' => 'Cash', 'amount' => '-3.00']], $totals['payments_by_sale'][2]);

        $metadata[1]['lbp_total'] = null;
        $totals                   = $summarize->invoke($controller, $sales, [1, 2], $metadata, $payments, []);

        $this->assertNull($totals['lbp_total']);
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
     * The printed total equals the printed lines when a saved sale total holds more decimals than the currency shows.
     */
    public function testDailySalesTotalRoundsEachSaleBeforeAdding(): void
    {
        $controller = $this->makeSalesController(['reports_sales' => true], $this->createMock(Sale::class));
        $sales      = [(object) ['sale_id' => 1, 'total' => '3.4278'], (object) ['sale_id' => 2, 'total' => '7.0672'], (object) ['sale_id' => 3, 'total' => '-6.7600']];
        $summary    = (new ReflectionClass(SalesController::class))->getMethod('summarizeDailySalesPrintRows')
            ->invoke($controller, $sales, [1, 2, 3], [], [], []);

        $this->assertSame(0, bccomp('3.74', $summary['sales_total'], 2));
    }

    /**
     * Restores the entire raw session when rendering a selected receipt throws.
     */
    public function testReceiptBatchRestoresSessionAfterPrintingAndAfterAnException(): void
    {
        $renderReceipt = static function (int $saleId): string {
            $_SESSION['sales_cart'] = ['receipt' => $saleId];
            unset($_SESSION['sales_customer'], $_SESSION['sale_id']);

            return 'receipt ' . $saleId;
        };
        $controller = $this->makeReceiptController('restaurant', $renderReceipt);
        $controller->method('renderReceiptBatch')->willReturn('batch');
        $_SESSION['sales_cart']               = ['open' => ['item' => 'A']];
        $_SESSION['sales_customer']           = 18;
        $_SESSION['sales_mode']               = 'return';
        $_SESSION['sales_payments']           = [['payment_type' => 'Cash', 'payment_amount' => 4]];
        $_SESSION['sale_id']                  = 71;
        $_SESSION['sales_sale_discount']      = '12.00';
        $_SESSION['sales_sale_discount_type'] = PERCENT;
        $_SESSION['suspended_id']             = 92;
        $before                               = $_SESSION;

        $response = $controller->getPrintReceipts('1:2');

        $this->assertSame('batch', $response->getBody());
        $this->assertSame($before, $_SESSION);

        $controller = $this->makeReceiptController('restaurant', static function (int $saleId): string {
            $_SESSION['sales_cart'] = ['receipt' => $saleId];
            unset($_SESSION['sales_customer'], $_SESSION['sale_id']);
            if ($saleId === 2) {
                throw new RuntimeException('render failed');
            }

            return 'receipt';
        });
        $_SESSION = $before;

        try {
            $controller->getPrintReceipts('1:2');
            $this->fail('Expected the receipt renderer to throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame('render failed', $exception->getMessage());
        }

        $this->assertSame($before, $_SESSION);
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
                'start_date'  => '2026-12-01',
                'end_date'    => '2026-12-13',
                'only_cash'   => true,
                'only_due'    => false,
                'only_check'  => false,
                'only_credit' => false,
                'only_debit'  => false,
                'is_deleted'  => false,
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
     * Keeps normal browser printing on the current page when posApp is not available.
     */
    public function testManagePrintButtonsKeepTheBrowserPrintFallback(): void
    {
        foreach (['sales/manage.php', 'expenses/manage.php'] as $path) {
            $source = file_get_contents(APPPATH . 'Views/' . $path);
            $this->assertIsString($source);
            $this->assertStringContainsString("if (!(window.posApp && typeof window.posApp.print === 'function'))", $source);
            $this->assertStringContainsString('printdoc();', $source);
            $this->assertStringContainsString('window.open(', $source);
        }
    }

    /**
     * Sends list slips to the receipt printer and closes only after a successful desktop print.
     */
    public function testSlipPagesUseReceiptPrintAndShowRetryAfterFailure(): void
    {
        $printSource = file_get_contents(APPPATH . 'Views/partial/print_receipt.php');
        $this->assertIsString($printSource);
        $this->assertStringContainsString("window.posApp.print('<?= \$print_kind ?>')", $printSource);

        foreach (['sales/print_daily.php', 'expenses/print_list.php', 'sales/print_receipts.php'] as $path) {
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
     * Injects request state and the dependencies used by a Sales print action.
     */
    private function configureSalesController(SalesController $controller, array $grants, Sale $sale, array $get): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $grant): bool => $grants[$grant] ?? false);
        $employee->method('get_info')->willReturn((object) ['first_name' => 'Test', 'last_name' => 'Employee']);
        $request = new IncomingRequest(new App(), new URI('/sales/printDaily'), null, new UserAgent());
        $request->setGlobal('get', $get);
        $response = service('response');
        $response->setStatusCode(200)->setBody('');
        $this->setProperty($controller, 'request', $request);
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
