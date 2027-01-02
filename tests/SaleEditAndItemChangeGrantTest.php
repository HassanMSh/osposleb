<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Sale;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;

/**
 * Covers the server checks on sale edit, the Daily Sales list, old receipts and till item changes (#387, #388).
 * Each guarded action must refuse a till-only cashier before it reads or changes anything, and must go on for the right grant.
 *
 * @internal
 */
final class SaleEditAndItemChangeGrantTest extends CIUnitTestCase
{
    /**
     * The grants of the cheating test's till-only cashier (#385).
     */
    private const TILL_ONLY = ['home', 'sales', 'sales_stock'];

    private const ITEM_ID = 42;

    protected function tearDown(): void
    {
        session()->remove('person_id');
        Factories::reset();

        parent::tearDown();
    }

    /**
     * Each guarded action, its arguments, the grant it needs, and how it refuses.
     *
     * @return array<string, array{string, list<int|string>, string, string}>
     */
    public static function guardedActionProvider(): array
    {
        $actions = [
            'Daily Sales list'     => ['getManage', [], 'reports_sales', 'redirect'],
            'Daily Sales row'      => ['getRow', [3], 'reports_sales', 'json'],
            'Daily Sales search'   => ['getSearch', [], 'reports_sales', 'json'],
            'old receipt'          => ['getReceipt', [3], 'reports_sales', 'redirect'],
            'old invoice'          => ['getInvoice', [3], 'reports_sales', 'redirect'],
            'email receipt'        => ['getSendReceipt', [3], 'reports_sales', 'json'],
            'email document'       => ['getSendPdf', [3, 'receipt'], 'reports_sales', 'json'],
            'sale edit form'       => ['getEdit', [3], 'sales_delete', 'redirect'],
            'sale edit save'       => ['postSave', [3], 'sales_delete', 'json'],
            'invoice number check' => ['postCheckInvoiceNumber', [], 'sales_delete', 'json'],
            'item barcode'         => ['postChangeItemNumber', [], 'items', 'json'],
            'item name'            => ['postChangeItemName', [], 'items', 'json'],
            'item description'     => ['postChangeItemDescription', [], 'items', 'json'],
        ];

        $cases = [];

        foreach (['shop', 'restaurant'] as $layout) {
            foreach ($actions as $name => $action) {
                $cases["{$layout}: {$name}"] = [$layout, ...$action];
            }
        }

        return $cases;
    }

    /**
     * A till-only cashier is refused, and no sale or item is read or changed.
     */
    #[DataProvider('guardedActionProvider')]
    public function testTillOnlyCashierIsRefused(string $layout, string $action, array $arguments, string $grant, string $refusal): void
    {
        $reached    = new RuntimeException('a guarded model was reached');
        $controller = $this->makeController($layout, self::TILL_ONLY, $reached);

        [$returned, $output] = $this->invoke($controller, $action, $arguments);

        if ($refusal === 'redirect') {
            $this->assertInstanceOf(RedirectResponse::class, $returned);
            $this->assertStringEndsWith("no_access/sales/{$grant}", $returned->getHeaderLine('Location'));
        } else {
            $this->assertSame(['success' => false, 'message' => lang('Sales.not_authorized')], json_decode($output, true));
            $this->assertSame(403, $this->getProperty($controller, 'response')->getStatusCode());
        }
    }

    /**
     * An employee with the needed grant goes past the check and reaches the sale or item.
     */
    #[DataProvider('guardedActionProvider')]
    public function testRightGrantGoesOn(string $layout, string $action, array $arguments, string $grant): void
    {
        $reached    = new RuntimeException('a guarded model was reached');
        $controller = $this->makeController($layout, [...self::TILL_ONLY, $grant], $reached);

        try {
            $this->invoke($controller, $action, $arguments);
        } catch (RuntimeException $exception) {
            $this->assertSame($reached, $exception);

            return;
        }

        $this->fail("{$action} did not reach the sale or item with the {$grant} grant.");
    }

    /**
     * The Items grant alone does not let the till change a stocked item, or an item that is not in the cart.
     */
    #[DataProvider('itemChangeProvider')]
    public function testTillRefusesItemsThatAreNotTemporaryCartLines(string $layout, string $action, array $cart): void
    {
        $reached    = new RuntimeException('an item was changed');
        $controller = $this->makeController($layout, [...self::TILL_ONLY, 'items'], $reached, $cart);

        [, $output] = $this->invoke($controller, $action, []);

        $this->assertSame(['success' => false, 'message' => lang('Sales.not_authorized')], json_decode($output, true));
        $this->assertSame(403, $this->getProperty($controller, 'response')->getStatusCode());
    }

    /**
     * @return array<string, array{string, string, array}>
     */
    public static function itemChangeProvider(): array
    {
        $carts = [
            'stocked item in the cart' => [1 => ['item_id' => self::ITEM_ID, 'item_type' => ITEM, 'name' => 'Whisky']],
            'item not in the cart'     => [1 => ['item_id' => self::ITEM_ID + 1, 'item_type' => ITEM_TEMP, 'name' => 'Other']],
            'empty cart'               => [],
        ];

        $cases = [];

        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['postChangeItemNumber', 'postChangeItemName', 'postChangeItemDescription'] as $action) {
                foreach ($carts as $name => $cart) {
                    $cases["{$layout}: {$action}, {$name}"] = [$layout, $action, $cart];
                }
            }
        }

        return $cases;
    }

    /**
     * The Daily Sales list shows the edit column only to employees who may change a completed sale.
     */
    public function testDailySalesEditColumnFollowsSalesDelete(): void
    {
        $this->injectSettings();

        $this->injectEmployee([...self::TILL_ONLY, 'reports_sales']);
        $this->assertFalse(can_edit_completed_sales());
        $this->assertNotContains('edit', array_column(json_decode(get_sales_manage_table_headers(), true), 'field'));

        $this->injectEmployee([...self::TILL_ONLY, 'reports_sales', 'sales_delete']);
        $this->assertTrue(can_edit_completed_sales());
        $this->assertContains('edit', array_column(json_decode(get_sales_manage_table_headers(), true), 'field'));
    }

    /**
     * Builds a Sales controller whose sale, item and sale library throw $reached from any call except reading the cart.
     */
    private function makeController(string $layout, array $grants, RuntimeException $reached, ?array $cart = null): SalesController
    {
        $post = [
            'item_id'          => (string) self::ITEM_ID,
            'item_number'      => '1111',
            'item_name'        => 'Whisky',
            'item_description' => 'Changed',
            'date'             => '2026-12-16 10:00:00',
            'invoice_number'   => 'INV-1',
            'employee_id'      => '2',
            'sale_id'          => '3',
        ];
        $request = new IncomingRequest(new App(), new URI('/sales/test'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('get', ['start_date' => '2026-12-16', 'end_date' => '2026-12-16']);
        $request->setGlobal('request', $post);

        $employee = $this->injectEmployee($grants, $reached);

        $sale_library = $this->getMockBuilder(Sale_lib::class)->disableOriginalConstructor()->getMock();
        $sale_library->method('get_cart')->willReturn($cart ?? [1 => ['item_id' => self::ITEM_ID, 'item_type' => ITEM_TEMP, 'name' => 'Temporary']]);
        $sale_library->method('get_customer')->willThrowException($reached);
        $sale_library->method('clear_all')->willThrowException($reached);
        $sale_library->method('set_cart')->willThrowException($reached);

        $sale = $this->createMock(Sale::class);
        $sale->method('get_info')->willThrowException($reached);
        $sale->method('is_valid_receipt')->willThrowException($reached);
        $sale->method('get_sale_payments')->willThrowException($reached);
        $sale->method('check_invoice_number_exists')->willThrowException($reached);

        $item = $this->createMock(Item::class);
        $item->method('exists_by_item_id')->willThrowException($reached);
        $item->method('save_value')->willThrowException($reached);
        $item->method('update_item_name')->willThrowException($reached);
        $item->method('update_item_description')->willThrowException($reached);

        $this->injectSettings();

        // The isolation level is set on the database connection, which this test does not have.
        $controller = $this->getMockBuilder(SalesController::class)->disableOriginalConstructor()->onlyMethods(['readWithoutLocks'])->getMock();
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'response', service('response', null, false));
        $this->setProperty($controller, 'session', session());
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'sale_lib', $sale_library);
        $this->setProperty($controller, 'sale', $sale);
        $this->setProperty($controller, 'item', $item);
        $this->setProperty($controller, 'config', [
            'till_layout'    => $layout,
            'invoice_enable' => false,
            'dateformat'     => 'Y-m-d',
            'timeformat'     => 'H:i:s',
        ]);
        session()->set('person_id', 1000);

        return $controller;
    }

    /**
     * Makes model(Employee::class) and the controller answer grant checks from the given list.
     * With $reached, asking for the cost grant throws it: the Show sales page asks that only after its own check.
     */
    private function injectEmployee(array $grants, ?RuntimeException $reached = null): Employee
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static function (string $permission_id) use ($grants, $reached): bool {
            if ($reached !== null && $permission_id === 'reports_receivings') {
                throw $reached;
            }

            return in_array($permission_id, $grants, true);
        });
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 1000, 'username' => 'c1']);
        Factories::injectMock('models', Employee::class, $employee);

        return $employee;
    }

    /**
     * Gives config(OSPOS::class) fixed settings, so the Daily Sales headers need no database.
     */
    private function injectSettings(): void
    {
        $settings           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $settings->settings = ['invoice_enable' => false];
        Factories::injectMock('config', OSPOS::class, $settings);
    }

    /**
     * Calls an action and returns what it returned and its answer, whether echoed or in the returned response.
     *
     * @return array{mixed, string}
     */
    private function invoke(SalesController $controller, string $action, array $arguments): array
    {
        $level = ob_get_level();
        ob_start();

        try {
            $returned = $controller->{$action}(...$arguments);
            $output   = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        if ($output === '' && $returned instanceof ResponseInterface) {
            $output = (string) $returned->getBody();
        }

        return [$returned, $output];
    }

    private function setProperty(SalesController $object, string $name, mixed $value): void
    {
        $property = (new ReflectionClass(SalesController::class))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($object, $value);
    }

    private function getProperty(SalesController $object, string $name): mixed
    {
        $property = (new ReflectionClass(SalesController::class))->getProperty($name);
        $property->setAccessible(true);

        return $property->getValue($object);
    }
}
