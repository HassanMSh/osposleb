<?php

namespace Tests;

use App\Controllers\Sales;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Checks the Daily Sales page, its receipt links, and the till button without a database.
 *
 * @internal
 */
final class DailySalesTest extends CIUnitTestCase
{
    /**
     * Keeps the till button available to every cashier with the Sales module.
     */
    public function testTillButtonOpensDailySalesWithoutReportsPermissionCheck(): void
    {
        $register = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertIsString($register);
        $this->assertStringContainsString('"{$controller_name}/daily"', $register);
        $this->assertStringContainsString("'id' => 'sales_takings_button'", $register);
        $this->assertStringNotContainsString("has_grant('reports_sales'", $register);
    }

    /**
     * Sends a sale receipt back to Daily Sales and a permitted reprint back to Show sales.
     */
    public function testReceiptPagesChooseDailySalesOrShowSalesFromReprintAccess(): void
    {
        foreach (['receipt.php', 'invoice.php', 'tax_invoice.php'] as $view) {
            $source = file_get_contents(APPPATH . 'Views/sales/' . $view);
            $this->assertIsString($source);
            $this->assertStringContainsString("'sales/daily'", $source, $view);
            $this->assertStringContainsString("'sales/manage'", $source, $view);
            $this->assertStringContainsString("'id' => 'show_takings_button'", $source, $view);
            $this->assertStringContainsString('empty($daily_sales_copy)', $source, $view);
            $this->assertStringContainsString('! empty($reprint_time)', $source, $view);
            $this->assertStringContainsString("has_grant('reports_sales'", $source, $view);
        }
    }

    /**
     * Keeps Daily Sales fixed to today's signed-in employee despite unrelated query parameters.
     */
    public function testDailyListDoesNotReadRequestedDateOrEmployeeFilters(): void
    {
        $controller = file_get_contents(APPPATH . 'Controllers/Sales.php');
        $start = strpos($controller, 'public function getDailyList(): ResponseInterface');
        $end = strpos($controller, 'public function getDailyReceipt(', $start);

        $this->assertIsString($controller);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $action = substr($controller, $start, $end - $start);
        $this->assertStringContainsString("getPeriodDateBounds('today', '', '')", $action);
        $this->assertStringContainsString('$this->session->get(\'person_id\')', $action);
        foreach (['employee_id', 'start_date', 'period', 'filters'] as $parameter) {
            $this->assertStringNotContainsString("getGet('{$parameter}')", $action);
        }
    }

    /**
     * Keeps the daily list rows and embedded receipt out of the browser's unlogged print path.
     */
    public function testDailyPageAndListExposeAccessibleRowsAndHideBrowserPrinting(): void
    {
        $page = file_get_contents(APPPATH . 'Views/sales/daily.php');
        $list = file_get_contents(APPPATH . 'Views/sales/daily_list.php');

        $this->assertIsString($page);
        $this->assertIsString($list);
        $this->assertStringContainsString('class="print_hide"', $page);
        $this->assertStringContainsString('aria-expanded="false"', $list);
        $this->assertStringContainsString('daily-sales-pages', $list);
        $this->assertStringContainsString('data-receipt-url=', $list);
        $this->assertStringContainsString('data-print-url=', $list);
        $this->assertStringContainsString('<bdi dir="ltr"></bdi>', $page);
        $controller = file_get_contents(APPPATH . 'Controllers/Sales.php');
        $receipt = file_get_contents(APPPATH . 'Views/sales/receipt.php');
        $this->assertIsString($controller);
        $this->assertIsString($receipt);
        $this->assertStringContainsString('$this->renderCustomerReceipt($sale_id, false, false, true, true)', $controller);
        $this->assertStringContainsString('($include_kitchen_ticket ?? true)', $receipt);
        $this->assertStringContainsString('empty($daily_sales_embedded)', $receipt);
        $this->assertStringNotContainsString('sales/manage', $page);
    }

    /**
     * Keeps the old report list permission and the new daily controller actions distinct.
     */
    public function testDailyActionsAreAvailableAlongsideTheProtectedReportList(): void
    {
        $this->assertTrue(method_exists(Sales::class, 'getDaily'));
        $this->assertTrue(method_exists(Sales::class, 'getDailyList'));
        $this->assertTrue(method_exists(Sales::class, 'getDailyReceipt'));
        $this->assertTrue(method_exists(Sales::class, 'getDailyPrint'));
        $this->assertTrue(method_exists(Sales::class, 'getDailySummary'));
        $this->assertStringContainsString("noAccessUnlessGranted('reports_sales')", file_get_contents(APPPATH . 'Controllers/Sales.php'));
    }
}
