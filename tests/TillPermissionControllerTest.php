<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use app\Libraries\Token_lib;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Sale;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use Throwable;

/**
 * Covers server-side till permission refusals before the cart or payments change.
 *
 * @internal
 */
final class TillPermissionControllerTest extends CIUnitTestCase
{
    /**
     * Clears permission-related session values used by the controller fixtures.
     */
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }
    }

    protected function tearDown(): void
    {
        foreach (['person_id', 'sale_id', 'sales_cart', 'sales_mode', 'sale_type', 'sales_payments', 'sales_location', 'dinner_table'] as $key) {
            session()->remove($key);
        }

        parent::tearDown();
    }

    /**
     * Refuses attempts to enter return mode without changing register state in either layout.
     */
    #[DataProvider('layoutProvider')]
    public function testReturnModeRequestIsRefusedWithoutChangingRegisterState(string $layout): void
    {
        $cart                                           = [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '10']];
        $payments                                       = ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '2', 'cash_adjustment' => 0]];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['mode' => 'return'],
            $cart,
            ['sales_return_items' => false],
            $layout,
        );
        $sale_library->method('get_mode')->willReturn('sale');
        $sale_library->expects($this->never())->method('set_mode');
        $sale_library->expects($this->never())->method('set_sale_type');
        $sale_library->expects($this->never())->method('clear_restaurant_target_line');
        $sale_library->expects($this->never())->method('empty_payments');
        session()->set('sales_mode', 'sale');
        session()->set('sale_type', SALE_TYPE_QUOTE);
        session()->set('dinner_table', 4);
        session()->set('sales_location', 3);
        session()->set('sales_payments', $payments);

        $this->invokeUntilReload($controller, $reload_exception, 'postChangeMode');

        $this->assertSame($cart, $sale_library->get_cart());
        $this->assertSame('sale', session()->get('sales_mode'));
        $this->assertSame(SALE_TYPE_QUOTE, session()->get('sale_type'));
        $this->assertSame(4, session()->get('dinner_table'));
        $this->assertSame(3, session()->get('sales_location'));
        $this->assertSame($payments, session()->get('sales_payments'));
    }

    /**
     * Accepts the same return-mode request when the employee has return permission.
     */
    #[DataProvider('layoutProvider')]
    public function testReturnModeRequestSucceedsWithPermission(string $layout): void
    {
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['mode' => 'return'],
            [],
            ['sales_return_items' => true],
            $layout,
        );
        $sale_library->method('get_mode')->willReturnCallback(static fn (): string => session()->get('sales_mode'));
        $sale_library->method('set_mode')->willReturnCallback(static function (string $mode): void {
            session()->set('sales_mode', $mode);
        });
        $sale_library->method('set_sale_type')->willReturnCallback(static function (int $sale_type): void {
            session()->set('sale_type', $sale_type);
        });
        $sale_library->method('empty_payments')->willReturnCallback(static function (): void {
            session()->remove('sales_payments');
        });
        session()->set('sales_mode', 'sale');
        session()->set('sale_type', SALE_TYPE_POS);
        session()->set('sales_payments', ['Cash' => ['payment_amount' => '1']]);

        $this->invokeUntilReload($controller, $reload_exception, 'postChangeMode');

        $this->assertSame('return', session()->get('sales_mode'));
        $this->assertSame(SALE_TYPE_RETURN, session()->get('sale_type'));
        $this->assertNull(session()->get('sales_payments'));
    }

    /**
     * Refuses receipt and item additions while a stored return mode lacks permission.
     */
    #[DataProvider('layoutProvider')]
    public function testAddInReturnModeDoesNotReturnReceiptOrChangeCart(string $layout): void
    {
        $cart                                           = [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '10']];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['item' => 'POS 12'],
            $cart,
            ['sales_return_items' => false],
            $layout,
            'return',
        );
        $sale_library->expects($this->never())->method('add_item');

        $sale = $this->createMock(Sale::class);
        $sale->expects($this->never())->method('is_valid_receipt');
        $this->setControllerProperty($controller, 'sale', $sale);

        $this->invokeUntilReload($controller, $reload_exception, 'postAdd');

        $this->assertSame($cart, $sale_library->get_cart());
    }

    /**
     * Refuses malformed and out-of-scope whole-sale discounts before changing the cart or payments.
     */
    #[DataProvider('saleDiscountRefusalProvider')]
    public function testSaleDiscountRefusalsLeaveCartAndPaymentsAlone(
        array $post,
        array $cart,
        array $grants,
        string $layout,
        string $mode,
        bool $missing_rate,
    ): void {
        [$controller, $sale_library, $reload_exception] = $this->makeController($post, $cart, $grants, $layout, $mode);
        $sale_library->expects($this->never())->method('set_sale_discount');
        $sale_library->expects($this->never())->method('empty_payments');
        session()->set('sales_payments', ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '2']]);

        if ($missing_rate) {
            $config = $this->getControllerProperty($controller, 'config');
            unset($config['lbp_exchange_rate']);
            $this->setControllerProperty($controller, 'config', $config);
        }

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');

        $this->assertSame($cart, $sale_library->get_cart());
        $this->assertSame(['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '2']], session()->get('sales_payments'));
    }

    /**
     * Applies a valid percentage discount and clears existing payments.
     */
    public function testSaleDiscountSuccessStoresDiscountAndClearsPayments(): void
    {
        $cart                                           = [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '10.00']];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['sale_discount' => '10', 'sale_discount_type' => (string) PERCENT],
            $cart,
            ['sales_give_discount' => true],
            'shop',
        );
        $sale_library->expects($this->once())->method('set_sale_discount')->with('10.00', PERCENT);
        $sale_library->expects($this->once())->method('empty_payments');

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');
    }

    /**
     * Refuses fixed whole-sale discount requests for both a cashier and the admin account.
     */
    #[DataProvider('fixedSaleDiscountUserProvider')]
    public function testFixedSaleDiscountIsRefusedForEveryUser(string $username): void
    {
        $cart                                           = [$this->saleLine('10.00')];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['sale_discount' => '1000', 'sale_discount_type' => (string) FIXED],
            $cart,
            ['sales_give_discount' => true],
            'shop',
            username: $username,
        );
        $sale_library->expects($this->never())->method('set_sale_discount');
        $sale_library->expects($this->never())->method('empty_payments');
        $payments = ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '2', 'cash_adjustment' => 0]];
        session()->set('sales_payments', $payments);

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');

        $this->assertSame($cart, $sale_library->get_cart());
        $this->assertSame($payments, session()->get('sales_payments'));
    }

    /**
     * Runs fixed-discount conversion only after a held sale is copied into the till.
     */
    public function testUnsuspendConvertsFixedDiscountsAfterCopyingHeldSale(): void
    {
        $cart                                           = [1 => ['item_id' => 7, 'quantity' => '1', 'discount' => '1', 'discount_type' => FIXED]];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['suspended_sale_id' => '42'],
            $cart,
            ['sales_return_items' => true, 'sales_return_no_receipt' => true],
            'shop',
        );
        $sale_library->method('get_sale_type')->willReturn(SALE_TYPE_POS);
        $sale_library->expects($this->once())->method('copy_entire_sale')->with(42);
        $sale_library->expects($this->once())->method('convert_fixed_discounts_for_resume');
        // The fake cart stands for the held sale already open on the till, so resuming another drops no new cart (#391).
        session()->set('sale_id', 41);

        $this->invokeUntilReload($controller, $reload_exception, 'postUnsuspend');
        session()->remove('sale_id');
    }

    public static function fixedSaleDiscountUserProvider(): array
    {
        return ['cashier' => ['cashier'], 'admin' => ['admin']];
    }

    /**
     * Allows a shop whole-sale discount at the configured limit.
     */
    public function testSalePercentDiscountAtTheLimitIsAllowed(): void
    {
        $cart                                           = [$this->saleLine('40.00')];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['sale_discount' => '5', 'sale_discount_type' => (string) PERCENT],
            $cart,
            ['sales_give_discount' => true],
            'shop',
            discountLimit: '10',
        );
        $sale_library->expects($this->once())->method('set_sale_discount')->with('5.00', PERCENT);
        $sale_library->expects($this->once())->method('empty_payments');

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');
    }

    /**
     * Lets a held sale keep or lower a whole-sale discount above the limit, but not raise it.
     */
    #[DataProvider('heldOverLimitSaleDiscountProvider')]
    public function testHeldOverLimitSaleDiscountCanBeLoweredButNotRaised(string $value, ?string $stored): void
    {
        $cart                                           = [$this->saleLine('40.00')];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['sale_discount' => $value, 'sale_discount_type' => (string) PERCENT],
            $cart,
            ['sales_give_discount' => true],
            'shop',
            discountLimit: '10',
        );
        $sale_library->method('get_sale_discount')->willReturn('30.00');
        $sale_library->method('get_sale_discount_type')->willReturn(PERCENT);
        if ($stored === null) {
            $sale_library->expects($this->never())->method('set_sale_discount');
        } else {
            $sale_library->expects($this->once())->method('set_sale_discount')->with($stored, PERCENT);
        }

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');
    }

    public static function heldOverLimitSaleDiscountProvider(): array
    {
        return [
            'kept'    => ['30', '30.00'],
            'lowered' => ['20', '20.00'],
            'raised'  => ['35', null],
        ];
    }

    /**
     * Rejects over-limit percent whole-sale discounts without changing the sale.
     */
    #[DataProvider('overLimitSaleDiscountProvider')]
    public function testOverLimitSaleDiscountsAreRefused(array $post): void
    {
        $cart                                           = [$this->saleLine('40.00')];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            $post,
            $cart,
            ['sales_give_discount' => true],
            'shop',
            discountLimit: '10',
        );
        $sale_library->expects($this->never())->method('set_sale_discount');
        $sale_library->expects($this->never())->method('empty_payments');

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');

        $this->assertSame($cart, $sale_library->get_cart());
        $this->assertStringContainsString('10%', lang('Sales.max_discount_exceeded', ['10']));
    }

    public static function overLimitSaleDiscountProvider(): array
    {
        return [
            'percent' => [['sale_discount' => '15', 'sale_discount_type' => (string) PERCENT]],
        ];
    }

    /**
     * Keeps large line discounts unchanged when the setting is blank or 100.
     */
    #[DataProvider('noLimitSaleSettingProvider')]
    public function testNoLimitSettingKeepsWholeSaleDiscountBehavior(string $setting): void
    {
        $cart                                           = [$this->saleLine('40.00')];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['sale_discount' => '90', 'sale_discount_type' => (string) PERCENT],
            $cart,
            ['sales_give_discount' => true],
            'shop',
            discountLimit: $setting,
        );
        $sale_library->expects($this->once())->method('set_sale_discount')->with('90.00', PERCENT);
        $sale_library->expects($this->once())->method('empty_payments');

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');
    }

    public static function noLimitSaleSettingProvider(): array
    {
        return ['blank' => [''], 'one hundred' => ['100']];
    }

    /**
     * Clears a whole-sale discount when the cashier submits a blank or zero value.
     */
    #[DataProvider('saleDiscountClearValueProvider')]
    public function testBlankOrZeroSaleDiscountClearsExistingDiscount(string $value): void
    {
        $cart                                           = [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '10.00']];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['sale_discount' => $value, 'sale_discount_type' => (string) PERCENT],
            $cart,
            ['sales_give_discount' => true],
            'shop',
        );
        $sale_library->expects($this->once())->method('set_sale_discount')->with(null, null);
        $sale_library->expects($this->once())->method('empty_payments');

        $this->invokeUntilReload($controller, $reload_exception, 'postSetSaleDiscount');
    }

    public static function saleDiscountClearValueProvider(): array
    {
        return ['blank' => [''], 'zero' => ['0']];
    }

    /**
     * Supplies crafted invalid requests for each whole-sale discount refusal.
     */
    public static function saleDiscountRefusalProvider(): array
    {
        $items         = [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '1.00']];
        $valid_percent = ['sale_discount' => '10', 'sale_discount_type' => (string) PERCENT];

        return [
            'missing permission' => [$valid_percent, $items, ['sales_give_discount' => false], 'shop', 'sale', false],
            'restaurant layout'  => [$valid_percent, $items, ['sales_give_discount' => true], 'restaurant', 'sale', false],
            'return mode'        => [$valid_percent, $items, ['sales_give_discount' => true], 'shop', 'return', false],
            'empty cart'         => [$valid_percent, [], ['sales_give_discount' => true], 'shop', 'sale', false],
            'not numeric'        => [['sale_discount' => 'abc', 'sale_discount_type' => (string) PERCENT], $items, ['sales_give_discount' => true], 'shop', 'sale', false],
            'negative value'     => [['sale_discount' => '-1', 'sale_discount_type' => (string) PERCENT], $items, ['sales_give_discount' => true], 'shop', 'sale', false],
            'invalid type'       => [['sale_discount' => '10', 'sale_discount_type' => '2'], $items, ['sales_give_discount' => true], 'shop', 'sale', false],
            'percent above 100'  => [['sale_discount' => '101', 'sale_discount_type' => (string) PERCENT], $items, ['sales_give_discount' => true], 'shop', 'sale', false],
        ];
    }

    /**
     * Refuses payment and completion requests for returns or carts with negative lines.
     */
    #[DataProvider('paymentRefusalProvider')]
    public function testReturnPaymentAndCompletionRequestsAreRefused(
        string $layout,
        string $action,
        string $mode,
        string $quantity,
        string $discounted_total,
    ): void {
        $cart                                           = [1 => ['item_id' => 7, 'quantity' => $quantity, 'discounted_total' => $discounted_total]];
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['amount_tendered' => '20'],
            $cart,
            ['sales_return_items' => false],
            $layout,
            $mode,
        );
        $payments = ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '1', 'cash_adjustment' => 0]];
        session()->set('sales_payments', $payments);
        $sale_library->expects($this->never())->method('add_payment');
        $sale_library->expects($this->never())->method('get_sale_id');

        $this->invokeUntilReload($controller, $reload_exception, $action);

        $this->assertSame($cart, $sale_library->get_cart());
        $this->assertSame($payments, session()->get('sales_payments'));
    }

    /**
     * Requires the new permission for unlinked and mixed receipt/unlinked returns in both till layouts.
     */
    #[DataProvider('noReceiptRefusalProvider')]
    public function testUnlinkedReturnRequiresNoReceiptPermission(string $layout, string $action, array $cart): void
    {
        [$controller, $sale_library, $reload_exception] = $this->makeController(
            ['amount_tendered' => '5.00'],
            $cart,
            ['sales_return_items' => true, 'sales_return_no_receipt' => false],
            $layout,
        );
        $payments = ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '1', 'cash_adjustment' => 0]];
        session()->set('sales_payments', $payments);
        $sale_library->expects($this->never())->method('add_payment');
        $sale_library->expects($this->never())->method('get_sale_id');

        $this->invokeUntilReload($controller, $reload_exception, $action);

        $this->assertSame($cart, $sale_library->get_cart());
        $this->assertSame($payments, session()->get('sales_payments'));
    }

    public static function noReceiptRefusalProvider(): array
    {
        $unlinked = [1 => ['item_id' => 7, 'quantity' => '-1', 'discounted_total' => '-5']];
        $mixed    = [
            1 => ['item_id' => 7, 'quantity' => '-1', 'discounted_total' => '-5', 'return_sale_id' => 12, 'return_line' => 1],
            2 => ['item_id' => 8, 'quantity' => '-1', 'discounted_total' => '-4'],
        ];
        $cases = [];

        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['postAddPayment', 'postAddPaymentAndComplete', 'postComplete', 'postSuspend'] as $action) {
                $cases[$layout . ' ' . $action . ' unlinked'] = [$layout, $action, $unlinked];
                $cases[$layout . ' ' . $action . ' mixed']    = [$layout, $action, $mixed];
            }
        }

        return $cases;
    }

    /**
     * Allows an unlinked return payment when the employee has both return permissions.
     */
    public function testNoReceiptReturnCanAddPaymentWithBothPermissions(): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $cart             = [1 => ['item_id' => 7, 'quantity' => '-1', 'discounted_total' => '-5']];
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_mode', 'get_sale_id', 'reset_cash_rounding', 'get_total', 'add_payment'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_mode')->willReturn('sale');
        $sale_library->method('get_sale_id')->willReturn(NEW_ENTRY);
        $sale_library->method('get_total')->willReturn('5.00');
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $sale_library->expects($this->once())->method('add_payment')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
        );
        $controller = $this->makeBareController(
            ['amount_tendered' => '5.00'],
            $sale_library,
            ['sales_return_items' => true, 'sales_return_no_receipt' => true],
            'shop',
        );
        $sale = $this->createMock(Sale::class);
        $sale->method('check_return_links')->willReturn(true);
        $this->setControllerProperty($controller, 'sale', $sale);

        try {
            $controller->postAddPayment();
        } catch (RuntimeException $exception) {
            $this->assertSame('register reload reached', $exception->getMessage());

            return;
        }

        $this->fail('The allowed payment did not reach the register reload.');
    }

    /**
     * Keeps linked return prices and discounts fixed when a till posts altered values.
     */
    #[DataProvider('layoutProvider')]
    public function testLinkedReturnEditIgnoresPostedPriceAndDiscount(string $layout): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $cart             = [1 => [
            'item_id'          => 7,
            'item_location'    => 2,
            'quantity'         => '-1.000',
            'price'            => '5.00',
            'discount'         => '10.00',
            'discount_type'    => PERCENT,
            'discounted_total' => '-4.50',
            'return_sale_id'   => 12,
            'return_line'      => 1,
        ]];
        $sale_library = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_mode', 'get_sale_id', 'get_sale_location', 'reset_cash_rounding', 'edit_item', 'empty_payments', 'get_item_total', 'get_item_id', 'out_of_stock'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_mode')->willReturn('sale');
        $sale_library->method('get_sale_id')->willReturn(NEW_ENTRY);
        $sale_library->method('get_sale_location')->willReturn(2);
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $sale_library->method('get_item_total')->willReturn('-4.50');
        $sale_library->method('get_item_id')->willReturn(7);
        $sale_library->method('out_of_stock')->willReturn('');
        $sale_library->expects($this->once())->method('edit_item')->with(
            '1',
            'Original item',
            'ABC',
            '-1',
            '10.00',
            (string) PERCENT,
            '5.00',
            null,
        );
        $sale_library->expects($this->once())->method('empty_payments');
        $controller = $this->makeBareController([
            'description'      => 'Original item',
            'serialnumber'     => 'ABC',
            'quantity'         => '-1.000',
            'price'            => '999999',
            'discount'         => '100',
            'discount_type'    => (string) FIXED,
            'discounted_total' => '123456',
        ], $sale_library, ['sales_return_items' => true], $layout);
        $sale = $this->createMock(Sale::class);
        $sale->method('get_returnable_line_quantity')->with(12, 1, NEW_ENTRY)->willReturn('1.000');
        $this->setControllerProperty($controller, 'sale', $sale);

        try {
            $controller->postEditItem('1');
        } catch (RuntimeException $exception) {
            $this->assertSame('register reload reached', $exception->getMessage());

            return;
        }

        $this->fail('The linked line edit did not reload the register.');
    }

    /**
     * Requires the no-receipt permission when editing an unlinked negative line.
     */
    #[DataProvider('layoutProvider')]
    public function testUnlinkedNegativeEditRequiresNoReceiptPermission(string $layout): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $cart             = [1 => [
            'item_id'          => 7,
            'item_location'    => 2,
            'quantity'         => '-1',
            'price'            => '5.00',
            'discount'         => '0',
            'discount_type'    => PERCENT,
            'discounted_total' => '-5.00',
        ]];
        $sale_library = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_mode', 'get_sale_id', 'reset_cash_rounding', 'get_item_total', 'edit_item', 'empty_payments'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_mode')->willReturn('sale');
        $sale_library->method('get_sale_id')->willReturn(NEW_ENTRY);
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $sale_library->method('get_item_total')->willReturn('-5.00');
        $sale_library->expects($this->never())->method('edit_item');
        $sale_library->expects($this->never())->method('empty_payments');
        $controller = $this->makeBareController([
            'description'  => 'Unlinked item',
            'serialnumber' => '',
            'quantity'     => '-1',
            'price'        => '450000',
        ], $sale_library, ['sales_return_items' => true, 'sales_return_no_receipt' => false], $layout);

        $this->invokeUntilReload($controller, $reload_exception, 'postEditItem', ['1']);
    }

    /**
     * Exercises every payment endpoint against return mode and each negative line field.
     */
    public static function paymentRefusalProvider(): array
    {
        $cases = [];

        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['postAddPayment', 'postAddPaymentAndComplete', 'postComplete', 'postSuspend'] as $action) {
                $cases[$layout . ' ' . $action . ' return mode']       = [$layout, $action, 'return', '1', '10'];
                $cases[$layout . ' ' . $action . ' negative quantity'] = [$layout, $action, 'sale', '-1', '-10'];
                $cases[$layout . ' ' . $action . ' negative total']    = [$layout, $action, 'sale', '1', '-10'];
            }
        }

        return $cases;
    }

    /**
     * Refuses to unsuspend return sales or negative lines and clears the working cart.
     */
    #[DataProvider('unsuspendRefusalProvider')]
    public function testUnsuspendRefusalLeavesWorkingCartEmpty(string $layout, int $sale_type, array $suspended_cart): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $cart_state       = [];
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['clear_all', 'copy_entire_sale', 'convert_fixed_discounts_for_resume', 'get_cart', 'get_sale_type', 'set_mode', 'set_sale_type', 'reset_cash_rounding'])
            ->getMock();
        $sale_library->expects($this->exactly(2))->method('clear_all')->willReturnCallback(static function () use (&$cart_state): void {
            $cart_state = [];
        });
        $sale_library->expects($this->once())->method('copy_entire_sale')->with(12)->willReturnCallback(static function () use (&$cart_state, $suspended_cart): void {
            $cart_state = $suspended_cart;
        });
        $sale_library->method('get_cart')->willReturnCallback(static function () use (&$cart_state): array {
            return $cart_state;
        });
        $sale_library->method('get_sale_type')->willReturn($sale_type);
        $sale_library->expects($this->once())->method('set_mode')->with('sale');
        $sale_library->expects($this->once())->method('set_sale_type')->with(SALE_TYPE_POS);
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);

        $controller = $this->makeBareController(['suspended_sale_id' => '12'], $sale_library, ['sales_return_items' => false], $layout);

        $this->invokeUntilReload($controller, $reload_exception, 'postUnsuspend');

        $this->assertSame([], $cart_state);
    }

    /**
     * Requires the no-receipt permission to resume a held return that has no source links.
     */
    #[DataProvider('layoutProvider')]
    public function testUnlinkedHeldReturnNeedsNoReceiptPermissionToResume(string $layout): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $cart             = [1 => ['item_id' => 7, 'quantity' => '-1', 'discounted_total' => '-5']];
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['clear_all', 'copy_entire_sale', 'convert_fixed_discounts_for_resume', 'get_cart', 'get_sale_type', 'set_mode', 'set_sale_type', 'reset_cash_rounding'])
            ->getMock();
        $sale_library->expects($this->exactly(2))->method('clear_all');
        $sale_library->expects($this->once())->method('copy_entire_sale')->with(12);
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_sale_type')->willReturn(SALE_TYPE_RETURN);
        $sale_library->expects($this->once())->method('set_mode')->with('sale');
        $sale_library->expects($this->once())->method('set_sale_type')->with(SALE_TYPE_POS);
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $controller = $this->makeBareController(
            ['suspended_sale_id' => '12'],
            $sale_library,
            ['sales_return_items' => true, 'sales_return_no_receipt' => false],
            $layout,
        );

        $this->invokeUntilReload($controller, $reload_exception, 'postUnsuspend');
    }

    /**
     * Resumes a linked held return when the employee has Return items.
     */
    #[DataProvider('layoutProvider')]
    public function testLinkedHeldReturnCanResumeWithReturnPermission(string $layout): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $cart             = [1 => ['item_id' => 7, 'quantity' => '-1', 'return_sale_id' => 9, 'return_line' => 1]];
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['clear_all', 'copy_entire_sale', 'convert_fixed_discounts_for_resume', 'get_cart', 'get_sale_type', 'set_mode', 'reset_cash_rounding'])
            ->getMock();
        $sale_library->expects($this->once())->method('clear_all');
        $sale_library->expects($this->once())->method('copy_entire_sale')->with(12);
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_sale_type')->willReturn(SALE_TYPE_RETURN);
        $sale_library->expects($this->once())->method('set_mode')->with('return');
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $controller = $this->makeBareController(
            ['suspended_sale_id' => '12'],
            $sale_library,
            ['sales_return_items' => true, 'sales_return_no_receipt' => false],
            $layout,
        );

        $this->invokeUntilReload($controller, $reload_exception, 'postUnsuspend');
    }

    /**
     * Covers both suspended-return type and negative-line refusal paths in both layouts.
     */
    public static function unsuspendRefusalProvider(): array
    {
        return [
            'shop return type'       => ['shop', SALE_TYPE_RETURN, [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '10']]],
            'shop negative line'     => ['shop', SALE_TYPE_POS, [1 => ['item_id' => 7, 'quantity' => '-1', 'discounted_total' => '-10']]],
            'restaurant return type' => ['restaurant', SALE_TYPE_RETURN, [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '10']]],
            'shop negative price'    => ['shop', SALE_TYPE_POS, [1 => ['item_id' => 7, 'quantity' => '1', 'price' => '-10', 'discounted_total' => '10']]],
            'restaurant negative'    => ['restaurant', SALE_TYPE_POS, [1 => ['item_id' => 7, 'quantity' => '1', 'discounted_total' => '-10']]],
        ];
    }

    /**
     * Does not ask the sale model whether a receipt is valid when return access is missing.
     */
    public function testItemSearchDoesNotSuggestReceiptWithoutReturnPermission(): void
    {
        $sale_library = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_mode'])
            ->getMock();
        $sale_library->method('get_mode')->willReturn('return');
        $controller = $this->makeBareController(['term' => 'POS 12'], $sale_library, ['sales_return_items' => false], 'shop', 'get');

        $sale = $this->createMock(Sale::class);
        $sale->expects($this->never())->method('is_valid_receipt');
        $this->setControllerProperty($controller, 'sale', $sale);

        $item = $this->createMock(Item::class);
        $item->expects($this->never())->method('get_search_suggestions');
        $this->setControllerProperty($controller, 'item', $item);

        $item_kit = $this->createMock(Item_kit::class);
        $item_kit->expects($this->never())->method('get_search_suggestions');
        $this->setControllerProperty($controller, 'item_kit', $item_kit);

        ob_start();
        $controller->getItemSearch();
        $response = ob_get_clean();

        $this->assertSame('[]', $response);
    }

    /**
     * Keeps the employee's existing customer discount off the cart without discount permission.
     */
    public function testCustomerDiscountIsNotAppliedWhenSelectingCustomerWithoutGrant(): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['set_customer', 'apply_customer_discount', 'reset_cash_rounding'])
            ->getMock();
        $sale_library->expects($this->once())->method('set_customer')->with(44);
        $sale_library->expects($this->never())->method('apply_customer_discount');
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $controller = $this->makeBareController(['customer' => '44'], $sale_library, ['sales_give_discount' => false], 'shop');

        $customer = $this->createMock(Customer::class);
        $customer->method('exists')->with(44)->willReturn(true);
        $customer->method('get_info')->with(44)->willReturn((object) ['discount' => '15', 'discount_type' => PERCENT]);
        $this->setControllerProperty($controller, 'customer', $customer);

        $this->invokeUntilReload($controller, $reload_exception, 'postSelectCustomer');
    }

    /**
     * Applies percent preferences and ignores fixed customer and global defaults.
     */
    #[DataProvider('postAddDiscountProvider')]
    public function testAddingItemUsesPercentPreferencesOnly(
        string $default_discount,
        int $default_type,
        string $customer_discount,
        int $customer_type,
        bool $give_discount,
        string $expected_discount,
    ): void {
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_mode', 'get_customer', 'get_sale_location', 'add_item', 'out_of_stock', 'reset_cash_rounding'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn([]);
        $sale_library->method('get_mode')->willReturn('sale');
        $sale_library->method('get_customer')->willReturn(44);
        $sale_library->method('get_sale_location')->willReturn(1);
        $sale_library->expects($this->once())->method('out_of_stock')->with(7, 1)->willReturn('');
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $posted_discount = null;
        $posted_type     = null;
        $sale_library->expects($this->once())->method('add_item')->willReturnCallback(
            static function (string &$item_id, int $item_location, string $quantity, string &$discount, int $discount_type) use (&$posted_discount, &$posted_type): bool {
                $posted_discount = $discount;
                $posted_type     = $discount_type;

                return true;
            },
        );

        $controller = $this->makeBareController(['item' => '7'], $sale_library, ['sales_give_discount' => $give_discount], 'shop');
        $config     = array_merge(config(OSPOS::class)->settings, [
            'default_sales_discount'      => $default_discount,
            'default_sales_discount_type' => $default_type,
            'barcode_formats'             => null,
            'till_layout'                 => 'shop',
            'till_kitchen_stock_category' => 'Kitchen stock',
        ]);
        $this->setControllerProperty($controller, 'config', $config);

        $customer = $this->createMock(Customer::class);
        $customer->method('get_info')->with(44)->willReturn((object) ['discount' => $customer_discount, 'discount_type' => $customer_type]);
        $this->setControllerProperty($controller, 'customer', $customer);
        $item = $this->createMock(Item::class);
        $item->method('get_info_by_id_or_number')->with('7', false)->willReturn(false);
        $this->setControllerProperty($controller, 'item', $item);
        $item_kit = $this->createMock(Item_kit::class);
        $item_kit->method('is_valid_item_kit')->with('7')->willReturn(false);
        $this->setControllerProperty($controller, 'item_kit', $item_kit);
        $this->setControllerProperty($controller, 'token_lib', new Token_lib());

        $this->invokeUntilReload($controller, $reload_exception, 'postAdd');

        $this->assertSame($expected_discount, $posted_discount);
        $this->assertSame(PERCENT, $posted_type);
    }

    public static function postAddDiscountProvider(): array
    {
        return [
            'percent global default when customer cannot discount' => ['2', PERCENT, '25', PERCENT, false, '2'],
            'fixed global default is ignored'                      => ['25', FIXED, '', PERCENT, true, '0'],
            'fixed customer default is ignored'                    => ['2', PERCENT, '25', FIXED, true, '0'],
            'negative global default gives no discount'            => ['-10', PERCENT, '', PERCENT, true, '0'],
            'negative customer default gives no discount'          => ['2', PERCENT, '-10', PERCENT, true, '0'],
        ];
    }

    /**
     * Adds a kit with an old fixed preference without putting that amount into the cart.
     */
    public function testAddingKitWithFixedDiscountUsesZeroPercent(): void
    {
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_mode', 'get_customer', 'get_sale_location', 'add_item_kit', 'reset_cash_rounding'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn([]);
        $sale_library->method('get_mode')->willReturn('sale');
        $sale_library->method('get_customer')->willReturn(NEW_ENTRY);
        $sale_library->method('get_sale_location')->willReturn(1);
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $posted_discount = null;
        $posted_type     = null;
        $sale_library->expects($this->once())->method('add_item_kit')->willReturnCallback(
            static function (string $kit_id, int $location, float $discount, string $discount_type, bool $price_option, bool $print_option, ?string &$warning) use (&$posted_discount, &$posted_type): bool {
                $posted_discount = $discount;
                $posted_type     = $discount_type;
                $warning         = null;

                return true;
            },
        );

        $controller = $this->makeBareController(['item' => '7'], $sale_library, ['sales_give_discount' => true], 'shop');
        $config     = array_merge(config(OSPOS::class)->settings, [
            'default_sales_discount'      => '0',
            'default_sales_discount_type' => PERCENT,
            'barcode_formats'             => null,
            'till_layout'                 => 'shop',
            'till_kitchen_stock_category' => 'Kitchen stock',
        ]);
        $this->setControllerProperty($controller, 'config', $config);

        $item = $this->createMock(Item::class);
        $item->method('get_info_by_id_or_number')->with('7', false)->willReturn(false);
        $this->setControllerProperty($controller, 'item', $item);

        $item_kit = $this->createMock(Item_kit::class);
        $item_kit->method('is_valid_item_kit')->with('7')->willReturn(true);
        $item_kit->method('get_info')->with('7')->willReturn((object) [
            'kit_item_id'       => '',
            'price_option'      => PRICE_ALL,
            'print_option'      => PRINT_ALL,
            'kit_discount'      => '25',
            'kit_discount_type' => FIXED,
        ]);
        $this->setControllerProperty($controller, 'item_kit', $item_kit);
        $this->setControllerProperty($controller, 'token_lib', new Token_lib());

        $this->invokeUntilReload($controller, $reload_exception, 'postAdd');

        $this->assertSame(0.0, (float) $posted_discount);
        $this->assertSame((string) PERCENT, $posted_type);
    }

    /**
     * Keeps the register mode conversion method private so routing cannot call it.
     */
    public function testRegisterModeConversionIsNotPublic(): void
    {
        $method = (new ReflectionClass(SalesController::class))->getMethod('change_register_mode');

        $this->assertFalse($method->isPublic());
        $this->assertTrue($method->isPrivate());
    }

    /**
     * Moves an expired unauthorized return session to sale mode before loading the register.
     */
    public function testReloadNormalizesUnauthorizedReturnModeAndOmitsItFromPicker(): void
    {
        $reload_exception = new RuntimeException('stopped after mode preparation');
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'get_mode', 'set_mode', 'set_sale_type', 'empty_payments', 'reset_cash_rounding', 'get_cart',
                'get_register_mode_options', 'get_customer', 'clear_restaurant_target_line', 'get_dinner_table', 'get_empty_tables',
            ])
            ->getMock();
        $sale_library->method('get_mode')->willReturnCallback(static fn (): string => session()->get('sales_mode'));
        $sale_library->method('set_mode')->willReturnCallback(static function (string $mode): void {
            session()->set('sales_mode', $mode);
        });
        $sale_library->method('set_sale_type')->willReturnCallback(static function (int $sale_type): void {
            session()->set('sale_type', $sale_type);
        });
        $sale_library->expects($this->once())->method('empty_payments')->willReturnCallback(static function (): void {
            session()->remove('sales_payments');
        });
        $sale_library->method('reset_cash_rounding')->willReturn(0);
        $sale_library->method('get_cart')->willReturn([]);
        $sale_library->method('get_register_mode_options')->willReturn(['sale' => 'Sale', 'sale_quote' => 'Quote', 'return' => 'Return']);
        $sale_library->method('get_customer')->willReturn(NEW_ENTRY);
        $sale_library->method('get_dinner_table')->willReturn(null);
        $sale_library->method('get_empty_tables')->willThrowException($reload_exception);

        $controller = $this->makeBareController([], $sale_library, ['sales_return_items' => false], 'shop');
        $item       = $this->createMock(Item::class);
        $item->method('get_restaurant_menu_items')->willReturn([]);
        $this->setControllerProperty($controller, 'item', $item);
        session()->set('sales_mode', 'return');
        session()->set('sale_type', SALE_TYPE_RETURN);
        session()->set('sales_payments', ['Cash' => ['payment_amount' => '1']]);

        $reload = (new ReflectionClass(SalesController::class))->getMethod('_reload');
        $reload->setAccessible(true);

        try {
            $reload->invoke($controller);
            $this->fail('Reload did not reach the register preparation stop.');
        } catch (ReflectionException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            $this->assertSame($reload_exception, $exception);
        }

        $this->assertSame('sale', session()->get('sales_mode'));
        $this->assertSame(SALE_TYPE_POS, session()->get('sale_type'));
        $this->assertNull(session()->get('sales_payments'));
        $source = file_get_contents(APPPATH . 'Controllers/Sales.php');
        $this->assertIsString($source);
        $this->assertStringContainsString("unset(\$data['modes']['return'])", $source);
    }

    /**
     * Supplies shop and restaurant layouts for shared register checks.
     */
    public static function layoutProvider(): array
    {
        return ['shop' => ['shop'], 'restaurant' => ['restaurant']];
    }

    /**
     * Builds a controller and sale library whose reload stops before rendering.
     *
     * @return array{0: SalesController, 1: Sale_lib, 2: RuntimeException}
     */
    private function makeController(
        array $post,
        array $cart,
        array $grants,
        string $layout,
        string $mode = 'sale',
        ?string $discountLimit = null,
        string $username = 'cashier',
    ): array {
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['clear_all', 'get_cart', 'get_mode', 'get_sale_type', 'is_return_mode', 'reset_cash_rounding', 'add_payment', 'add_item', 'set_mode', 'set_sale_type', 'set_sale_discount', 'get_sale_discount', 'get_sale_discount_type', 'empty_payments', 'clear_restaurant_target_line', 'get_sale_id', 'copy_entire_sale', 'convert_fixed_discounts_for_resume'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_mode')->willReturn($mode);
        $sale_library->method('get_sale_type')->willReturn(SALE_TYPE_POS);
        $sale_library->method('is_return_mode')->willReturn($mode === 'return');
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);
        $sale_library->expects($this->never())->method('add_payment');
        $sale_library->expects($this->never())->method('get_sale_id');

        return [$this->makeBareController($post, $sale_library, $grants, $layout, 'post', $discountLimit, $username), $sale_library, $reload_exception];
    }

    /**
     * Builds a controller with request, permission, and model fixtures.
     */
    private function makeBareController(
        array $post,
        Sale_lib $sale_library,
        array $grants,
        string $layout,
        string $method = 'post',
        ?string $discountLimit = null,
        string $username = 'cashier',
    ): SalesController {
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/sales/test'), null, new UserAgent());
        $request->setGlobal($method, $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $permission_id): bool => $grants[$permission_id] ?? false);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['username' => $username, 'person_id' => 1000]);
        $item = $this->createMock(Item::class);
        $item->method('get_info')->willReturn((object) ['name' => 'Test item', 'expiry_date' => null, 'reminder_date' => null]);
        $tax_lib = $this->createMock(Tax_lib::class);
        $tax_lib->method('get_taxes')->willReturn([[], []]);

        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'session', session());
        $this->setControllerProperty($controller, 'sale_lib', $sale_library);
        $sale = $this->createMock(Sale::class);
        $sale->method('check_held_sale')->willReturn(0);
        $this->setControllerProperty($controller, 'sale', $sale);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'item', $item);
        $this->setControllerProperty($controller, 'tax_lib', $tax_lib);
        $this->setControllerProperty($controller, 'config', array_merge(config(OSPOS::class)->settings, [
            'till_layout'         => $layout,
            'dateformat'          => 'Y-m-d',
            'dinner_table_enable' => false,
            'currency_decimals'   => 2,
            'lbp_exchange_rate'   => '90000',
        ]));
        $config                         = $this->getControllerProperty($controller, 'config');
        $config['max_discount_percent'] = $discountLimit ?? '';
        $this->setControllerProperty($controller, 'config', $config);
        session()->set('person_id', 1000);

        return $controller;
    }

    /**
     * Calls a controller action and confirms the refusal reaches its register reload.
     */
    private function invokeUntilReload(SalesController $controller, RuntimeException $reload_exception, string $action, array $arguments = []): void
    {
        try {
            $controller->{$action}(...$arguments);
        } catch (RuntimeException $exception) {
            $this->assertSame($reload_exception, $exception);

            return;
        }

        $this->fail('The permission refusal did not reload the register.');
    }

    /**
     * Injects one controller property for a test fixture.
     */
    private function setControllerProperty(SalesController $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass(SalesController::class))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }

    /**
     * Reads one injected property for request-specific test overrides.
     */
    private function getControllerProperty(SalesController $controller, string $name): mixed
    {
        $property = (new ReflectionClass(SalesController::class))->getProperty($name);
        $property->setAccessible(true);

        return $property->getValue($controller);
    }

    /**
     * Builds one positive, undiscounted line for whole-sale discount checks.
     *
     * @return array<string, int|string>
     */
    private function saleLine(string $total): array
    {
        return [
            'line'                => 1,
            'item_id'             => 7,
            'quantity'            => '1',
            'price'               => $total,
            'discount'            => '0',
            'discount_type'       => PERCENT,
            'discounted_total'    => $total,
            'sale_discount_share' => '0.00',
        ];
    }
}
