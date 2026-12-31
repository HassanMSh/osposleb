<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Sale;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;

/**
 * Covers the register's reduced cart-row request when editing a sale item.
 *
 * @internal
 */
final class TillEditItemTest extends CIUnitTestCase
{
    private int $previous_bcscale;

    /**
     * Loads locale helpers and injects the settings used by the edit path.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper(['cart_validation', 'currency', 'locale', 'sale']);
        $this->previous_bcscale = bcscale();
        bcscale(2);

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'currency_decimals'   => '2',
            'currency_symbol'     => '$',
            'lbp_exchange_rate'   => '90000',
            'language_code'       => 'en',
            'number_locale'       => 'en_US',
            'quantity_decimals'   => '0',
            'thousands_separator' => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    public function testSavedDecimalRoundingUsesHalfAwayFromZeroAndKeepsFittingText(): void
    {
        $cases = [
            ['0.2402', 3, '0.240'],
            ['0.2405', 3, '0.241'],
            ['-0.2405', 3, '-0.241'],
            ['-0.2404', 3, '-0.240'],
            ['0.0005', 3, '0.001'],
            ['0.0004', 3, '0.000'],
            ['-0.0004', 3, '0.000'],
            [1.0E-5, 3, '0.000'],
            ['1.0E-5', 3, '0.000'],
            [1.0015, 3, '1.002'],
            [1.0E+14, 3, '100000000000000.0000000000'],
            ['2.6755', 3, '2.676'],
            ['12.344', 2, '12.34'],
            ['12.345', 2, '12.35'],
            ['1', 3, '1'],
            ['0.24', 3, '0.24'],
            ['0.240', 3, '0.240'],
            ['-3', 2, '-3'],
        ];

        foreach ($cases as [$value, $decimals, $expected]) {
            $this->assertSame($expected, round_to_saved_decimals($value, $decimals), (string) $value);
        }
    }

    public function testTypedQuantityRoundsBeforeCartTotalsInBothLayoutsAndDisplaySettings(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            foreach ([0, 3] as $quantity_decimals) {
                foreach ([
                    ['0.2402', '0.240', '6.00'],
                    ['0.2405', '0.241', '6.025'],
                ] as [$typed_quantity, $expected_quantity, $expected_total]) {
                    config(OSPOS::class)->settings['quantity_decimals'] = (string) $quantity_decimals;
                    [$controller, $saleLibrary, $reloadException]       = $this->makeController([
                        'location'     => '1',
                        'item_id'      => '7',
                        'price'        => '2250000',
                        'quantity'     => $typed_quantity,
                        'description'  => '',
                        'serialnumber' => '',
                    ], cartLineOverrides: ['quantity' => '0.100'], layout: $layout);

                    $this->invokeEditItem($controller, $reloadException);

                    $line = $saleLibrary->get_cart()[1];
                    $this->assertSame($expected_quantity, $line['quantity'], $layout . ' quantity display ' . $quantity_decimals . ' typed ' . $typed_quantity);
                    $this->assertSame(0, bccomp($expected_total, (string) $line['exact_total'], 8), $layout . ' total display ' . $quantity_decimals . ' typed ' . $typed_quantity);
                }
            }
        }
    }

    public function testTypedPercentDiscountRoundsBeforeItsLimitAndTotalChecks(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            foreach ([
                ['12.344', '12.34', '876.60', '12.34'],
                ['12.345', '12.35', '876.50', null],
            ] as [$typed, $expected_discount, $expected_total, $limit]) {
                [$controller, $saleLibrary, $reloadException] = $this->makeController([
                    'location'      => '1',
                    'item_id'       => '7',
                    'price'         => '90000000',
                    'quantity'      => '1',
                    'discount'      => $typed,
                    'discount_type' => (string) PERCENT,
                    'description'   => '',
                    'serialnumber'  => '',
                ], discountLimit: $limit, layout: $layout);

                $this->invokeEditItem($controller, $reloadException);

                $line = $saleLibrary->get_cart()[1];
                $this->assertSame($expected_discount, $line['discount'], $layout . ' typed percent ' . $typed);
                $this->assertSame(0, bccomp($expected_total, (string) $line['exact_total'], 8), $layout . ' typed percent ' . $typed);
            }
        }
    }

    public function testTinyTypedQuantitiesShowTheExistingZeroMessageAndLeaveTheLineAlone(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['0.0004', '0.00001'] as $quantity) {
                $reload_data                                  = null;
                [$controller, $saleLibrary, $reloadException] = $this->makeController([
                    'location'     => '1',
                    'item_id'      => '7',
                    'price'        => '900000',
                    'quantity'     => $quantity,
                    'description'  => '',
                    'serialnumber' => '',
                ], expectOutOfStock: false, layout: $layout, reloadData: $reload_data);
                $before = $saleLibrary->get_cart()[1];

                $this->invokeEditItem($controller, $reloadException);

                $this->assertSame(lang('Sales.quantity_zero'), $reload_data['error'], $layout . ' typed quantity ' . $quantity);
                $this->assertSame($before, $saleLibrary->get_cart()[1], $layout . ' typed quantity ' . $quantity);
            }
        }
    }

    public function testLinkedReturnUsesRoundedQuantityForItsRemainingLimit(): void
    {
        $return_line = [
            'quantity'         => '-0.240',
            'price'            => '25.00',
            'discount'         => '0',
            'discount_type'    => PERCENT,
            'discounted_total' => '-6.00',
            'return_sale_id'   => 22,
            'return_line'      => 1,
        ];

        foreach (['shop', 'restaurant'] as $layout) {
            session()->set('sales_mode', 'return');
            [$controller, $saleLibrary, $reloadException] = $this->makeController([
                'quantity'      => '-0.2404',
                'discount'      => '0',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ], layout: $layout, cartLineOverrides: $return_line, returnableQuantity: '0.240');

            $this->invokeEditItem($controller, $reloadException);

            $this->assertSame('-0.240', $saleLibrary->get_cart()[1]['quantity'], $layout . ' accepted return');

            $reload_data                                  = null;
            [$controller, $saleLibrary, $reloadException] = $this->makeController([
                'quantity'      => '-0.2405',
                'discount'      => '0',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ], expectOutOfStock: false, layout: $layout, cartLineOverrides: $return_line, returnableQuantity: '0.240', reloadData: $reload_data);
            $before = $saleLibrary->get_cart()[1];

            $this->invokeEditItem($controller, $reloadException);

            $this->assertSame(lang('Sales.return_quantity_invalid'), $reload_data['error'], $layout . ' refused return');
            $this->assertSame($before, $saleLibrary->get_cart()[1], $layout . ' refused return');
        }
    }

    /**
     * Removes the cart shared by the controller and its sale library.
     */
    protected function tearDown(): void
    {
        session()->remove('sales_cart');
        session()->remove('sales_location');
        session()->remove('sales_payments');
        session()->remove('sales_mode');
        session()->remove('sale_type');
        session()->remove('person_id');
        bcscale($this->previous_bcscale);

        parent::tearDown();
    }

    /**
     * Stores a changed quantity when the removed discount input is absent.
     */
    public function testEditingCartLineWithoutDiscountStoresNewQuantity(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'description'  => '',
            'serialnumber' => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();

        $this->assertSame('2', $cart[1]['quantity']);
        $this->assertSame(12.0, (float) $cart[1]['price']);
        $this->assertSame('0', $cart[1]['discount']);
    }

    /**
     * Converts an edited LBP cart price to the stored dollar value.
     */
    public function testEditingCartPriceConvertsPoundsToDollars(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '120000',
            'quantity'     => '1',
            'description'  => '',
            'serialnumber' => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('1.33', $saleLibrary->get_cart()[1]['price']);
    }

    public function testEditingOfferPackCountSetsPieceQuantityAndRecalculatesOfferPrice(): void
    {
        $offer_line                                   = $this->offerCartLine();
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'quantity'      => '3',
            'discount'      => '0',
            'discount_type' => (string) PERCENT,
            'description'   => '',
            'serialnumber'  => '',
        ], cartLineOverrides: $offer_line);

        $this->invokeEditItem($controller, $reloadException);

        $edited = $saleLibrary->get_cart()[1];
        $this->assertSame(30.0, (float) $edited['quantity']);
        $this->assertSame('0.50', (string) $edited['price']);
        $this->assertSame(0, bccomp('2.25', (string) $edited['offer_discount'], 2));
        $this->assertSame(0, bccomp('12.75', (string) $edited['total'], 2));
    }

    public function testEditingOfferPackCountRefusesNonPositiveDecimalAndTextValuesWithoutChangingCart(): void
    {
        foreach (['0', '-1', '1.5', 'three'] as $pack_count) {
            [$controller, $saleLibrary, $reloadException] = $this->makeController([
                'quantity'      => $pack_count,
                'discount'      => '0',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ], expectOutOfStock: false, cartLineOverrides: $this->offerCartLine());
            $before = $saleLibrary->get_cart()[1];

            $this->invokeEditItem($controller, $reloadException);

            $this->assertSame($before, $saleLibrary->get_cart()[1], 'Pack count: ' . $pack_count);
        }
    }

    public function testOfferPackEditingLeavesLinkedReturnLinesUnchanged(): void
    {
        session()->set('sales_mode', 'return');
        $offer_line = array_merge($this->offerCartLine(), [
            'quantity'              => '-20.000',
            'return_sale_id'        => 22,
            'return_line'           => 1,
            'return_quantity_limit' => '20.000',
            'offer_discount'        => '-1.50',
            'total'                 => '-8.50',
            'discounted_total'      => '-8.50',
        ]);
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'quantity'      => '3',
            'discount'      => '0',
            'discount_type' => (string) PERCENT,
            'description'   => '',
            'serialnumber'  => '',
        ], cartLineOverrides: $offer_line);
        $before = $saleLibrary->get_cart()[1];

        $this->invokeEditItem($controller, $reloadException);

        $after = $saleLibrary->get_cart()[1];
        $this->assertSame($before['quantity'], $after['quantity']);
        $this->assertSame($before['price'], $after['price']);
        $this->assertSame($before['offer_discount'], $after['offer_discount']);
        $this->assertSame($before['return_sale_id'], $after['return_sale_id']);
    }

    public function testNormalQuantityIsStillTreatedAsPiecesNotOfferPacks(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '3',
            'description'  => '',
            'serialnumber' => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('3', $saleLibrary->get_cart()[1]['quantity']);
    }

    /**
     * Keeps a stored one-dollar price when a quantity edit posts its rounded LBP display.
     */
    #[DataProvider('priceInputVisibilityProvider')]
    public function testQuantityEditAtRate89500KeepsStoredPrice(bool $hiddenPriceInput): void
    {
        $source = file_get_contents(APPPATH . 'Views/sales/register.php');
        $this->assertIsString($source);

        $expectedPriceInput = $hiddenPriceInput
            ? "'type' => 'hidden', 'name' => 'price', 'value' => format_lbp_input(\$lbp_line['price_unit_lbp'])"
            : "'name' => 'price', 'class' => 'form-control input-sm', 'value' => format_lbp_input(\$lbp_line['price_unit_lbp'])";
        $this->assertStringContainsString($expectedPriceInput, $source);

        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '90000',
            'quantity'     => '2',
            'description'  => '',
            'serialnumber' => '',
        ], exchangeRate: '89500');

        $cart                        = $saleLibrary->get_cart();
        $cart[1]['price']            = '1.00';
        $cart[1]['total']            = '1';
        $cart[1]['discounted_total'] = '1';
        $saleLibrary->set_cart($cart);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('1.00', $saleLibrary->get_cart()[1]['price'], $hiddenPriceInput ? 'Hidden price input' : 'Visible price input');
    }

    /**
     * Prints one dollar price hint for editable, read-only, and linked-return lines.
     */
    public function testTillPrintsOneDollarPriceHintForEveryLineKind(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $cases = [
                'editable line'  => [false, true],
                'read-only line' => [false, false],
                'linked return'  => [true, true],
            ];

            foreach ($cases as $label => [$linkedReturn, $changePrice]) {
                $html      = $this->renderRegisterWithPriceLine($linkedReturn, $changePrice);
                $priceHint = '<small class="text-muted" dir="ltr">' . to_currency('1.23') . '</small>';
                $this->assertSame(1, substr_count($html, $priceHint), $label);
            }
        } finally {
            Factories::reset('models');
        }
    }

    /**
     * Shows a linked line's fixed item discount at the receipt rate when today's rate is different.
     */
    public function testLinkedReceiptDiscountShowsItsSavedExchangeRate(): void
    {
        $html = view('sales/shop_discount_cell', [
            'config'        => ['lbp_exchange_rate' => '100000'],
            'item'          => ['discount' => '1.00', 'discount_type' => FIXED, 'return_lbp_rate' => 89_500.0],
            'line'          => 1,
            'tabindex'      => 1,
            'give_discount' => false,
            'locked'        => true,
            'unit_hint'     => '',
        ]);

        $this->assertStringContainsString(format_lbp(90_000), $html);
        $this->assertStringNotContainsString(format_lbp(100_000), $html);
    }

    /**
     * Keeps a linked return's dollar price when an edit posts its receipt pounds after the current rate changes.
     */
    public function testLinkedReturnItemEditKeepsItsReceiptDollarPrice(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '895000',
            'quantity'     => '-1',
            'description'  => '',
            'serialnumber' => '',
        ], expectOutOfStock: true, exchangeRate: '100000', mockEditItem: true, cartLineOverrides: [
            'quantity'         => '-1',
            'price'            => '10.00',
            'discounted_total' => '-10.00',
            'return_sale_id'   => 12,
            'return_line'      => 1,
        ]);
        $edit_arguments = [];
        $saleLibrary->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return false;
            });

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('10.00', $edit_arguments[6]);
    }

    /**
     * Keeps the existing missing-rate refusal for linked return edits.
     */
    public function testLinkedReturnItemEditStillRefusesAMissingCurrentRate(): void
    {
        $reload_data                                  = null;
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '895000',
            'quantity'     => '-1',
            'description'  => '',
            'serialnumber' => '',
        ], expectOutOfStock: false, exchangeRate: null, cartLineOverrides: [
            'quantity'         => '-1',
            'price'            => '10.00',
            'discounted_total' => '-10.00',
            'return_sale_id'   => 12,
            'return_line'      => 1,
        ], reloadData: $reload_data);
        $cart_before = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame(lang('Common.lbp_rate_missing'), $reload_data['error']);
        $this->assertSame($cart_before, $saleLibrary->get_cart());
    }

    public function testShopAndRestaurantCartMarkupKeepTheirApprovedColumns(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $shop_html = $this->renderRegisterWithPriceLine(false, true);
            $this->assertStringContainsString('class="shop-till-layout"', $shop_html);
            $shop_head = substr($shop_html, strpos($shop_html, '<thead>'), strpos($shop_html, '</thead>') - strpos($shop_html, '<thead>'));
            $this->assertStringNotContainsString(lang('Sales.item_number'), $shop_head);
            $this->assertStringNotContainsString(lang('Sales.update'), $shop_head);
            $this->assertMatchesRegularExpression('/<th>.*?' . preg_quote(lang('Sales.total'), '/') . '<\/th>\s*<th>' . preg_quote(lang('Common.delete'), '/') . '<\/th>/s', $shop_head);
            $this->assertStringNotContainsString('cart-stock-hint', $shop_html);
            $this->assertStringContainsString('id="till_notice"', $shop_html);

            $offer_html = $this->renderRegisterWithPriceLine(false, true, layout: 'shop', lineOverrides: [
                'offer_id'       => 5,
                'offer_quantity' => '10.000',
                'offer_price'    => '4.00',
                'offer_discount' => '1.00',
                'quantity'       => '20.000',
            ]);
            $this->assertStringContainsString('class="shop-offer-packs input-group input-group-sm"', $offer_html);
            $this->assertMatchesRegularExpression('/<input(?=[^>]*name="quantity")(?=[^>]*type="number")[^>]*>/', $offer_html);

            $restaurant_html = $this->renderRegisterWithPriceLine(false, true, layout: 'restaurant');
            $this->assertStringContainsString('class="restaurant-till-layout', $restaurant_html);
            $this->assertStringNotContainsString('class="shop-offer-packs', $restaurant_html);
            $restaurant_head = substr($restaurant_html, strpos($restaurant_html, '<thead>'), strpos($restaurant_html, '</thead>') - strpos($restaurant_html, '<thead>'));
            $this->assertStringNotContainsString(lang('Sales.update'), $restaurant_head);
            $this->assertStringContainsString('restaurant-line-stepper', $restaurant_html);
            $this->assertStringContainsString('restaurant-target-button', $restaurant_html);
            $this->assertMatchesRegularExpression('/<th>.*?' . preg_quote(lang('Sales.total'), '/') . '<\/th>\s*<th>' . preg_quote(lang('Common.delete'), '/') . '<\/th>/s', $restaurant_head);
            $this->assertMatchesRegularExpression('/<input(?=[^>]*name="discount")(?=[^>]*value="0")[^>]*>/', $restaurant_html);

            $restaurant_discount_html = $this->renderRegisterWithPriceLine(false, true, true, layout: 'restaurant', lineOverrides: ['discount' => '10.00']);
            $this->assertMatchesRegularExpression('/<input(?=[^>]*name="discount")(?=[^>]*value="10")[^>]*>/', $restaurant_discount_html);

            $restaurant_offer_html = $this->renderRegisterWithPriceLine(false, true, layout: 'restaurant', lineOverrides: [
                'offer_id'       => 5,
                'offer_quantity' => '10.000',
                'offer_price'    => '4.00',
                'offer_discount' => '1.00',
                'quantity'       => '20.000',
            ]);
            $this->assertStringNotContainsString('class="shop-offer-packs', $restaurant_offer_html);
        } finally {
            Factories::reset('models');
        }
    }

    /**
     * Renders both till layouts and checks the shop helper, hidden amounts, and covered payment state.
     */
    public function testChangeHelperAndTenderFieldsFollowTillLayout(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $shopHtml   = $this->renderRegisterWithPriceLine(false, true);
            $helperAt   = strpos($shopHtml, '<div class="shop-change-box">');
            $detailsAt  = strpos($shopHtml, '<div id="payment_details">');
            $completeAt = strpos($shopHtml, 'id="complete_sale_button"');

            $this->assertNotFalse($helperAt);
            $this->assertNotFalse($detailsAt);
            $this->assertNotFalse($completeAt);
            $this->assertLessThan($detailsAt, $helperAt);
            $this->assertLessThan($completeAt, $helperAt);

            $shopDocument = new DOMDocument();
            $shopDocument->loadHTML($shopHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $shopXPath = new DOMXPath($shopDocument);
            $this->assertSame(0, $shopXPath->query('//*[@id="change_helper"]/ancestor::form')->length);

            $shopTender = $shopXPath->query('//form[@id="complete_sale_form"]//input[@id="amount_tendered"]')->item(0);
            $this->assertNotNull($shopTender);
            $this->assertSame('hidden', $shopTender->getAttribute('type'));
            $this->assertSame('2.46', $shopTender->getAttribute('value'));
            $this->assertSame(0, $shopXPath->query('//*[@id="amount_tendered_label"]')->length);

            $restaurantHtml = $this->renderRegisterWithPriceLine(false, true, layout: 'restaurant');
            $this->assertStringNotContainsString('id="change_helper"', $restaurantHtml);
            $this->assertStringContainsString('id="amount_tendered_label"', $restaurantHtml);
            $this->assertDoesNotMatchRegularExpression('/id="amount_tendered"[^>]*type="hidden"/', $restaurantHtml);
            $restaurantDocument = new DOMDocument();
            $restaurantDocument->loadHTML($restaurantHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $restaurantTender = (new DOMXPath($restaurantDocument))
                ->query('//form[@id="complete_sale_form"]//input[@id="amount_tendered"]')
                ->item(0);
            $this->assertNotNull($restaurantTender);
            $this->assertNotSame('hidden', $restaurantTender->getAttribute('type'));
            $this->assertSame('2.46', $restaurantTender->getAttribute('value'));

            $returnHtml     = $this->renderRegisterWithPriceLine(true, true);
            $returnDocument = new DOMDocument();
            $returnDocument->loadHTML($returnHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $returnTender = (new DOMXPath($returnDocument))
                ->query('//form[@id="complete_sale_form"]//input[@id="amount_tendered"]')
                ->item(0);
            $this->assertNotNull($returnTender);
            $this->assertSame('-2.46', $returnTender->getAttribute('value'));

            $quoteHtml     = $this->renderRegisterWithPriceLine(false, true, posMode: false);
            $quoteDocument = new DOMDocument();
            $quoteDocument->loadHTML($quoteHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $quoteXPath  = new DOMXPath($quoteDocument);
            $quoteTender = $quoteXPath->query('//form[@id="add_payment_form"]//input[@id="amount_tendered"]')->item(0);
            $this->assertNotNull($quoteTender);
            $this->assertSame('hidden', $quoteTender->getAttribute('type'));
            $this->assertSame('2.46', $quoteTender->getAttribute('value'));
            $this->assertSame(1, $quoteXPath->query('//*[@id="add_payment_button"]')->length);

            $restaurantQuoteHtml     = $this->renderRegisterWithPriceLine(false, true, layout: 'restaurant', posMode: false);
            $restaurantQuoteDocument = new DOMDocument();
            $restaurantQuoteDocument->loadHTML($restaurantQuoteHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $restaurantQuoteXPath  = new DOMXPath($restaurantQuoteDocument);
            $restaurantQuoteTender = $restaurantQuoteXPath
                ->query('//form[@id="add_payment_form"]//input[@id="amount_tendered"]')
                ->item(0);
            $this->assertNotNull($restaurantQuoteTender);
            $this->assertNotSame('hidden', $restaurantQuoteTender->getAttribute('type'));
            $this->assertSame('2.46', $restaurantQuoteTender->getAttribute('value'));
            $this->assertSame(1, $restaurantQuoteXPath->query('//*[@id="add_payment_button"]')->length);

            $paidShopHtml     = $this->renderRegisterWithPriceLine(false, true, paymentsCoverTotal: true);
            $paidShopDocument = new DOMDocument();
            $paidShopDocument->loadHTML($paidShopHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $paidShopXPath = new DOMXPath($paidShopDocument);
            $this->assertSame(0, $paidShopXPath->query('//*[@id="add_payment_form"]')->length);
            $this->assertSame(0, $paidShopXPath->query('//*[@id="amount_tendered"]')->length);

            $paidRestaurantHtml     = $this->renderRegisterWithPriceLine(false, true, layout: 'restaurant', paymentsCoverTotal: true);
            $paidRestaurantDocument = new DOMDocument();
            $paidRestaurantDocument->loadHTML($paidRestaurantHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
            $paidRestaurantXPath = new DOMXPath($paidRestaurantDocument);
            $disabledTender      = $paidRestaurantXPath->query('//form[@id="add_payment_form"]//input[@id="amount_tendered"]')->item(0);
            $this->assertNotNull($disabledTender);
            $this->assertTrue($disabledTender->hasAttribute('disabled'));
        } finally {
            Factories::reset('models');
        }
    }

    /**
     * Keeps Alt + 5 and its help text pointed at the cash entry for each till layout.
     */
    public function testAltFiveHelpAndTargetFollowTillLayout(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $shopHtml = $this->renderRegisterWithPriceLine(false, true);
            $this->assertStringContainsString('$("#change_helper_amount").focus();', $shopHtml);
            $this->assertStringContainsString('$("#change_helper_amount").select();', $shopHtml);

            $restaurantHtml = $this->renderRegisterWithPriceLine(false, true, layout: 'restaurant');
            $this->assertStringContainsString('$("#amount_tendered").focus();', $restaurantHtml);
            $this->assertStringContainsString('$("#amount_tendered").select();', $restaurantHtml);

            $shopHelp       = view('sales/help', ['config' => ['till_layout' => 'shop']]);
            $restaurantHelp = view('sales/help', ['config' => ['till_layout' => 'restaurant']]);
            $this->assertStringContainsString(lang('Sales.key_change_helper'), $shopHelp);
            $this->assertStringNotContainsString(lang('Sales.key_tendered'), $shopHelp);
            $this->assertStringContainsString(lang('Sales.key_tendered'), $restaurantHelp);
            $this->assertStringNotContainsString(lang('Sales.key_change_helper'), $restaurantHelp);
        } finally {
            Factories::reset('models');
        }
    }

    /**
     * Hands the change helper values over only for the trash button and the whole-sale discount, and only on the shop till.
     */
    public function testChangeHelperValuesAreKeptOnlyByTheShopTill(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $shopHtml = $this->renderRegisterWithPriceLine(false, true, true);
            $this->assertStringContainsString("$(document).on('submit', '#sale_discount_form', keepChangeHelperValues);", $shopHtml);
            $this->assertMatchesRegularExpression('/keepChangeHelperValues\(\);\s+window\.location\.href = removeUrl;/', $shopHtml);
            $this->assertSame(1, substr_count($shopHtml, 'keepChangeHelperValues();'));
            $this->assertStringContainsString('sessionStorage.removeItem(changeHelperKeepKey);', $shopHtml);

            $restaurantHtml = $this->renderRegisterWithPriceLine(false, true, true, layout: 'restaurant');
            $this->assertStringNotContainsString('ChangeHelperValues', $restaurantHtml);
        } finally {
            Factories::reset('models');
        }
    }

    /**
     * Shows the customer-paid unit only when a line discount changes it from the base price.
     */
    public function testCustomerUnitHintRequiresALineDiscount(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $itemTaxes = [[
                'line'            => 1,
                'tax_type'        => Tax_lib::TAX_TYPE_EXCLUDED,
                'item_tax_amount' => 0.1353,
            ]];
            $taxedHtml = $this->renderRegisterWithPriceLine(
                false,
                true,
                lineOverrides: ['sale_discount_share' => '0.50'],
                itemTaxes: $itemTaxes,
            );
            $this->assertStringNotContainsString('cart-unit-hint', $taxedHtml);

            $discountedHtml = $this->renderRegisterWithPriceLine(
                false,
                true,
                lineOverrides: ['discount' => '10', 'discounted_total' => '2.21'],
            );
            $this->assertStringContainsString('cart-unit-hint', $discountedHtml);
        } finally {
            Factories::reset('models');
        }
    }

    public function testMaximumDiscountNoteShowsForNonExemptCashiersOnly(): void
    {
        $note         = lang('Sales.max_discount_short', ['10']);
        $limited_html = $this->renderRegisterWithPriceLine(false, true, true, '10.00');
        $this->assertSame(1, substr_count($limited_html, $note));

        $exempt_html = $this->renderRegisterWithPriceLine(false, true, true, '10.00', true);
        $this->assertStringNotContainsString($note, $exempt_html);

        $read_only_html = $this->renderRegisterWithPriceLine(false, true, false, '10.00');
        $this->assertStringNotContainsString($note, $read_only_html);

        $restaurant_html = $this->renderRegisterWithPriceLine(false, true, true, '10.00', false, 'restaurant');
        $this->assertSame(1, substr_count($restaurant_html, $note));
    }

    /**
     * Names the two register price fields that post the same LBP value to the edit endpoint.
     */
    public static function priceInputVisibilityProvider(): array
    {
        return [
            'visible price input' => [false],
            'hidden price input'  => [true],
        ];
    }

    /**
     * Renders a minimal shop register line with one of the price-cell permission/return states.
     */
    private function renderRegisterWithPriceLine(
        bool $linkedReturn,
        bool $changePrice,
        bool $giveDiscount = false,
        ?string $discountLimit = null,
        bool $discountLimitExempt = false,
        string $layout = 'shop',
        array $lineOverrides = [],
        array $itemTaxes = [],
        bool $paymentsCoverTotal = false,
        bool $posMode = true,
    ): string {
        $cart = [1 => array_merge([
            'line'                  => 1,
            'item_id'               => 7,
            'item_number'           => '111',
            'name'                  => 'Test item',
            'item_type'             => ITEM,
            'stock_type'            => HAS_STOCK,
            'stock_name'            => 'stock',
            'in_stock'              => '10',
            'is_serialized'         => false,
            'allow_alt_description' => 0,
            'attribute_values'      => '',
            'attribute_dtvalues'    => '',
            'description'           => '',
            'serialnumber'          => '',
            'category'              => 'General',
            'item_location'         => 1,
            'price'                 => '1.23',
            'quantity'              => $linkedReturn ? '-2' : '2',
            'total'                 => $linkedReturn ? '-2.46' : '2.46',
            'discount'              => '0',
            'discount_type'         => PERCENT,
            'discounted_total'      => $linkedReturn ? '-2.46' : '2.46',
            'offer_id'              => null,
            'offer_price'           => null,
            'offer_quantity'        => null,
            'return_sale_id'        => $linkedReturn ? 12 : null,
        ], $lineOverrides)];
        $lbpTotals = get_lbp_cart_totals($cart, $itemTaxes, '90000');
        $settings  = [
            'company'                    => 'Test Shop',
            'currency_decimals'          => 2,
            'currency_symbol'            => '$',
            'dateformat'                 => 'Y-m-d',
            'dinner_table_enable'        => false,
            'invoice_enable'             => false,
            'lbp_exchange_rate'          => '90000',
            'notify_horizontal_position' => 'right',
            'notify_vertical_position'   => 'top',
            'number_locale'              => 'en_US',
            'quantity_decimals'          => 0,
            'thousands_separator'        => '1',
            'theme'                      => 'flatly',
            'timeformat'                 => 'H:i:s',
            'till_layout'                => $layout,
        ];

        return view('sales/register', [
            'user_info'                      => (object) ['person_id' => 1, 'first_name' => 'Test', 'last_name' => 'User'],
            'allowed_modules'                => [],
            'controller_name'                => 'sales',
            'modes'                          => ['sale' => 'Sale'],
            'mode'                           => $linkedReturn ? 'return' : 'sale',
            'empty_tables'                   => [],
            'selected_table'                 => '',
            'stock_locations'                => [],
            'stock_location'                 => '',
            'cart'                           => $cart,
            'restaurant_menu_items'          => [],
            'items_module_allowed'           => true,
            'change_price'                   => $changePrice,
            'give_discount'                  => $giveDiscount,
            'discount_limit'                 => $discountLimit,
            'discount_limit_exempt'          => $discountLimitExempt,
            'item_count'                     => 2,
            'total_units'                    => 2,
            'subtotal'                       => 2.46,
            'taxes'                          => [],
            'lbp_totals'                     => $lbpTotals,
            'lbp_rate'                       => '90000',
            'lbp_total'                      => $lbpTotals['total'],
            'lbp_amount_due'                 => $lbpTotals['total'],
            'total'                          => $linkedReturn ? -2.46 : 2.46,
            'payments_total'                 => 0,
            'amount_due'                     => $linkedReturn ? -2.46 : 2.46,
            'payments_cover_total'           => $paymentsCoverTotal,
            'pos_mode'                       => $posMode,
            'payments'                       => [],
            'mode_label'                     => 'Sale',
            'sale_discount_value'            => null,
            'sale_discount_type'             => null,
            'sale_discount_share_total'      => '0.00',
            'sale_discount_dollar_total'     => '0.00',
            'sale_discount_lbp_reduction'    => 0,
            'sale_discount_before_total'     => '0.00',
            'sale_discount_before_lbp_total' => 0,
            'comment'                        => '',
            'print_after_sale'               => false,
            'invoice_number'                 => '',
            'cash_mode'                      => 0,
            'non_cash_total'                 => 0,
            'cash_amount_due'                => $linkedReturn ? -2.46 : 2.46,
            'quick_category_items'           => [],
            'restaurant_target_line'         => $layout === 'restaurant' ? 1 : null,
            'config'                         => $settings,
        ]);
    }

    /**
     * Builds a two-pack offer line so the edit tests can check pack conversion independently of database fixtures.
     */
    private function offerCartLine(): array
    {
        return [
            'offer_id'         => 5,
            'offer_quantity'   => '10.000',
            'offer_price'      => '4.25',
            'offer_discount'   => '1.50',
            'quantity'         => '20.000',
            'price'            => '0.50',
            'discount'         => '0',
            'discount_type'    => PERCENT,
            'total'            => '8.50',
            'discounted_total' => '8.50',
            'serialnumber'     => '',
        ];
    }

    /**
     * Keeps the stored amount-entry total separate when a quantity-only request omits that input.
     */
    public function testQuantityOnlyEditDoesNotReplaceDiscountedTotal(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '2',
            'description'  => '',
            'serialnumber' => '',
        ], mockEditItem: true);

        $cart                 = $saleLibrary->get_cart();
        $cart[1]['item_type'] = ITEM_AMOUNT_ENTRY;
        $saleLibrary->set_cart($cart);
        $edit_item_arguments = [];
        $saleLibrary->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_item_arguments): bool {
                $edit_item_arguments = $arguments;

                return false;
            });

        $this->invokeEditItem($controller, $reloadException);

        $this->assertNull($edit_item_arguments[7]);
        $this->assertSame('10', $saleLibrary->get_cart()[1]['discounted_total']);
    }

    /**
     * Preserves the edited amount-entry total with included tax and with excluded 11 percent tax.
     */
    #[DataProvider('amountEntryTaxProvider')]
    public function testEditedAmountEntryTotalKeepsTypedLbpAmount(string $taxType, string $postedTotal, float $initialTax, float $updatedTax, int $expectedLbpTotal): void
    {
        $post = [
            'location'         => '1',
            'item_id'          => '7',
            'price'            => '900000',
            'quantity'         => '1',
            'discounted_total' => $postedTotal,
            'description'      => '',
            'serialnumber'     => '',
        ];
        $tax_rows = [[
            'line'            => 1,
            'tax_type'        => $taxType,
            'item_tax_amount' => $initialTax,
        ]];

        [$controller, $saleLibrary, $reloadException] = $this->makeController($post, itemTaxes: $tax_rows);

        $cart                        = $saleLibrary->get_cart();
        $cart[1]['item_type']        = ITEM_AMOUNT_ENTRY;
        $cart[1]['price']            = '10';
        $cart[1]['total']            = '10';
        $cart[1]['discounted_total'] = '10';
        $saleLibrary->set_cart($cart);

        $this->invokeEditItem($controller, $reloadException);

        $updated_cart = $saleLibrary->get_cart();
        $this->assertSame('2', $updated_cart[1]['quantity']);
        $this->assertSame(20.0, (float) $updated_cart[1]['discounted_total']);

        $updated_tax_rows = [[
            'line'            => 1,
            'tax_type'        => $taxType,
            'item_tax_amount' => $updatedTax,
        ]];
        $totals = get_lbp_cart_totals($updated_cart, $updated_tax_rows, 90_000);

        $this->assertSame($expectedLbpTotal, $totals['total']);
    }

    /**
     * Provides pound totals for both tax-included and 11 percent tax-excluded amount entries.
     */
    public static function amountEntryTaxProvider(): array
    {
        return [
            'included tax'            => [Tax_lib::TAX_TYPE_INCLUDED, '1800000', 2.0, 2.0, 1_800_000],
            '11 percent excluded tax' => [Tax_lib::TAX_TYPE_EXCLUDED, '1998000', 1.1, 2.2, 1_998_000],
        ];
    }

    /**
     * Refuses till edits at missing or unusable exchange rates and leaves the cart line unchanged.
     */
    #[DataProvider('invalidExchangeRateProvider')]
    public function testEditingCartRefusesAnInvalidExchangeRate(?string $exchangeRate): void
    {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '2',
            'description'  => '',
            'serialnumber' => '',
        ];

        [$controller, $saleLibrary, $reloadException] = $this->makeController($post, expectOutOfStock: false, exchangeRate: $exchangeRate);
        $cartBefore                                   = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
        $source = file_get_contents(APPPATH . 'Controllers/Sales.php');
        $this->assertIsString($source);
        $this->assertStringContainsString("lang('Common.lbp_rate_missing')", $source);
    }

    /**
     * Supplies exchange-rate values that must stop till edits before the cart changes.
     */
    public static function invalidExchangeRateProvider(): array
    {
        return [
            'missing'      => [null],
            'not a number' => ['bad-rate'],
            'zero'         => ['0'],
            'negative'     => ['-1'],
        ];
    }

    /**
     * Stores zero when the removed discount input is posted blank.
     */
    public function testEditingCartLineWithBlankDiscountStoresZero(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'discount'     => '',
            'description'  => '',
            'serialnumber' => '',
        ], cartLineOverrides: [
            'discount'         => '5',
            'discount_type'    => PERCENT,
            'discounted_total' => '9.5',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('0', $saleLibrary->get_cart()[1]['discount']);
    }

    /**
     * Keeps the existing discount and type when the shop row omits those fields.
     */
    public function testEditingCartLineWithoutDiscountFieldPreservesExistingDiscount(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '2',
            'description'  => '',
            'serialnumber' => '',
        ], cartLineOverrides: [
            'price'            => '10',
            'discount'         => '10',
            'discount_type'    => PERCENT,
            'discounted_total' => '9',
            'total'            => '10',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();
        $this->assertSame('10', $cart[1]['discount']);
        $this->assertSame((string) PERCENT, $cart[1]['discount_type']);
        $this->assertSame('18.00', $cart[1]['discounted_total']);
    }

    /**
     * Allows quantity changes on discounted lines without price or discount grants in either layout.
     */
    #[DataProvider('discountedQuantityLayoutProvider')]
    public function testQuantityChangePreservesDiscountWithoutPriceOrDiscountGrants(
        string $layout,
        string $discount,
        int $discount_type,
        ?string $posted_discount,
    ): void {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '2',
            'description'  => '',
            'serialnumber' => '',
        ];
        if ($posted_discount !== null) {
            $post['discount']      = $posted_discount;
            $post['discount_type'] = (string) $discount_type;
        }

        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            $post,
            employeeGrants: ['items' => false, 'sales_change_price' => false, 'sales_give_discount' => false],
            layout: $layout,
            cartLineOverrides: [
                'price'            => '10',
                'discount'         => $discount,
                'discount_type'    => $discount_type,
                'discounted_total' => $discount_type === PERCENT ? '9' : '9',
                'total'            => '10',
            ],
        );

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();
        $this->assertSame('2', $cart[1]['quantity']);
        $this->assertSame($discount, $cart[1]['discount']);
        $this->assertSame((string) $discount_type, $cart[1]['discount_type']);
        $this->assertSame('18.00', $cart[1]['discounted_total']);
    }

    /**
     * Refuses a fixed line discount on either till, including for the admin account.
     */
    #[DataProvider('fixedDiscountRequestProvider')]
    public function testFixedLineDiscountIsRefusedWithoutChangingCart(string $layout, string $username): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '900000',
                'quantity'      => '1',
                'description'   => '',
                'serialnumber'  => '',
                'discount'      => '1',
                'discount_type' => (string) FIXED,
            ],
            expectOutOfStock: false,
            employeeGrants: ['items' => false, 'sales_change_price' => false, 'sales_give_discount' => true],
            layout: $layout,
            cartLineOverrides: [
                'price'            => '10',
                'discount'         => '0',
                'discount_type'    => PERCENT,
                'total'            => '10',
                'discounted_total' => '10',
            ],
            username: $username,
        );
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Refuses a negative percent discount on sold and returned lines in both tills, without changing the cart.
     */
    #[DataProvider('negativeDiscountProvider')]
    public function testNegativeLineDiscountIsRefusedWithoutChangingCart(string $layout, string $quantity, string $discount): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '900000',
                'quantity'      => $quantity,
                'description'   => '',
                'serialnumber'  => '',
                'discount'      => $discount,
                'discount_type' => (string) PERCENT,
            ],
            expectOutOfStock: false,
            employeeGrants: ['sales_give_discount' => true, 'sales_return_items' => true, 'sales_return_no_receipt' => true],
            layout: $layout,
            cartLineOverrides: [
                'price'            => '10',
                'quantity'         => $quantity,
                'discount'         => '0',
                'discount_type'    => PERCENT,
                'total'            => bcmul($quantity, '10', 0),
                'discounted_total' => bcmul($quantity, '10', 0),
            ],
        );
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Provides negative discounts on a sold and a returned piece in both tills.
     */
    public static function negativeDiscountProvider(): array
    {
        return [
            'shop return, -100'       => ['shop', '-1', '-100'],
            'shop return, -0.5'       => ['shop', '-1', '-0.5'],
            'shop sale, -100'         => ['shop', '1', '-100'],
            'restaurant return, -100' => ['restaurant', '-1', '-100'],
            'restaurant sale, -100'   => ['restaurant', '1', '-100'],
        ];
    }

    /**
     * Enforces the configured percent limit on percent discounts in both tills.
     */
    #[DataProvider('maxDiscountPercentProvider')]
    public function testPercentLineDiscountRespectsTheLimitInBothTills(string $layout, string $limit, string $discount, bool $allowed): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '100000',
                'quantity'      => '1',
                'discount'      => $discount,
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ],
            expectOutOfStock: $allowed,
            employeeGrants: ['sales_give_discount' => true],
            layout: $layout,
            cartLineOverrides: ['price' => '1.00', 'total' => '1.00', 'discounted_total' => '1.00'],
            discountLimit: $limit,
        );

        if ($allowed) {
            $this->invokeEditItem($controller, $reloadException);
            $this->assertSame($discount, $saleLibrary->get_cart()[1]['discount']);
        } else {
            $cartBefore = $saleLibrary->get_cart();
            $this->invokeEditItem($controller, $reloadException);
            $this->assertSame($cartBefore, $saleLibrary->get_cart());
            $this->assertStringContainsString($limit . '%', lang('Sales.max_discount_exceeded', [$limit]));
        }
    }

    public static function maxDiscountPercentProvider(): array
    {
        return [
            'shop at zero'           => ['shop', '0', '0', true],
            'shop above zero'        => ['shop', '0', '0.01', false],
            'shop at limit'          => ['shop', '10', '10', true],
            'shop above limit'       => ['shop', '10', '15', false],
            'restaurant at limit'    => ['restaurant', '10', '10', true],
            'restaurant above limit' => ['restaurant', '10', '15', false],
        ];
    }

    /**
     * Allows the stock admin and explicit exemption holders to exceed the limit.
     */
    #[DataProvider('unlimitedDiscountEmployeeProvider')]
    public function testUnlimitedDiscountExemptions(string $username, bool $unlimitedGrant, bool $allowed): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '100000',
                'quantity'      => '1',
                'discount'      => '15',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ],
            expectOutOfStock: $allowed,
            employeeGrants: ['sales_give_discount' => true, 'sales_unlimited_discount' => $unlimitedGrant],
            exchangeRate: '100000',
            cartLineOverrides: ['price' => '1.00'],
            discountLimit: '10',
            username: $username,
        );

        if ($allowed) {
            $this->invokeEditItem($controller, $reloadException);
            $this->assertSame('15', $saleLibrary->get_cart()[1]['discount']);
        } else {
            $cartBefore = $saleLibrary->get_cart();
            $this->invokeEditItem($controller, $reloadException);
            $this->assertSame($cartBefore, $saleLibrary->get_cart());
        }
    }

    public function testUnlimitedDiscountGrantDoesNotReplaceGiveDiscountPermission(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '100000',
                'quantity'      => '1',
                'discount'      => '15',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ],
            expectOutOfStock: false,
            employeeGrants: ['sales_give_discount' => false, 'sales_unlimited_discount' => true],
            exchangeRate: '100000',
            cartLineOverrides: ['price' => '1.00'],
            discountLimit: '10',
        );
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    public static function unlimitedDiscountEmployeeProvider(): array
    {
        return [
            'stock admin'            => ['admin', false, true],
            'permission granted'     => ['cashier', true, true],
            'permission not granted' => ['cashier', false, false],
        ];
    }

    /**
     * Keeps the previous behavior for a blank limit or the no-limit value of 100.
     */
    #[DataProvider('disabledDiscountLimitProvider')]
    public function testBlankOrHundredLimitKeepsExistingHighDiscountBehavior(string $limit): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '100000',
                'quantity'      => '1',
                'discount'      => '90',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ],
            employeeGrants: ['sales_give_discount' => true],
            exchangeRate: '100000',
            cartLineOverrides: ['price' => '1.00'],
            discountLimit: $limit,
        );

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('90', $saleLibrary->get_cart()[1]['discount']);
    }

    public static function disabledDiscountLimitProvider(): array
    {
        return ['blank' => [''], 'one hundred' => ['100']];
    }

    /**
     * Converts a shop's LL fixed discount to the same rounded amount used in cart totals.
     */
    public function testFixedLbpLineDiscountAboveTheLimitIsRefused(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '100000',
                'quantity'      => '1',
                'discount'      => '20000',
                'discount_type' => (string) FIXED,
                'description'   => '',
                'serialnumber'  => '',
            ],
            expectOutOfStock: false,
            employeeGrants: ['sales_give_discount' => true],
            exchangeRate: '100000',
            cartLineOverrides: ['price' => '1.00', 'total' => '1.00', 'discounted_total' => '1.00'],
            discountLimit: '10',
        );
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Does not treat an item's offer price as a cashier discount.
     */
    public function testOfferLineDiscountIsOutsideTheCashierLimit(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'      => '1',
                'item_id'       => '7',
                'price'         => '700000',
                'quantity'      => '2',
                'discount'      => '0',
                'discount_type' => (string) PERCENT,
                'description'   => '',
                'serialnumber'  => '',
            ],
            employeeGrants: ['sales_give_discount' => true],
            exchangeRate: '100000',
            cartLineOverrides: [
                'price'            => '10.00',
                'quantity'         => '1',
                'offer_id'         => 8,
                'offer_quantity'   => '1',
                'offer_price'      => '7.00',
                'offer_discount'   => '3.00',
                'discount'         => '0',
                'total'            => '7.00',
                'discounted_total' => '7.00',
            ],
            discountLimit: '10',
        );

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('0', $saleLibrary->get_cart()[1]['discount']);
        $this->assertSame('2', $saleLibrary->get_cart()[1]['quantity']);
    }

    /**
     * Lets a cashier retain or lower a held-sale discount above the limit, but not raise it.
     */
    #[DataProvider('overLimitLineEditProvider')]
    public function testOverLimitLineCanStayOrDecreaseButCannotIncrease(string $discount, bool $postDiscount, bool $allowed): void
    {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '1000000',
            'quantity'     => '2',
            'description'  => '',
            'serialnumber' => '',
        ];
        if ($postDiscount) {
            $post['discount']      = $discount;
            $post['discount_type'] = (string) PERCENT;
        }

        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            $post,
            expectOutOfStock: $allowed,
            employeeGrants: ['sales_give_discount' => true],
            exchangeRate: '100000',
            cartLineOverrides: [
                'price'            => '10.00',
                'discount'         => '30',
                'discount_type'    => PERCENT,
                'total'            => '10.00',
                'discounted_total' => '7.00',
            ],
            discountLimit: '10',
        );

        if ($allowed) {
            $this->invokeEditItem($controller, $reloadException);
            $this->assertSame($postDiscount ? $discount : '30', $saleLibrary->get_cart()[1]['discount']);
        } else {
            $cartBefore = $saleLibrary->get_cart();
            $this->invokeEditItem($controller, $reloadException);
            $this->assertSame($cartBefore, $saleLibrary->get_cart());
        }
    }

    public static function overLimitLineEditProvider(): array
    {
        return [
            'quantity unchanged discount' => ['30', false, true],
            'lower discount'              => ['20', true, true],
            'raise discount'              => ['35', true, false],
        ];
    }

    /**
     * Rejects a fixed discount when a lower price makes its share exceed the limit.
     */
    public function testPriceReductionCannotRaiseFixedDiscountShareAboveTheLimit(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'     => '1',
                'item_id'      => '7',
                'price'        => '500000',
                'quantity'     => '1',
                'description'  => '',
                'serialnumber' => '',
            ],
            expectOutOfStock: false,
            employeeGrants: ['items' => true, 'sales_change_price' => true, 'sales_give_discount' => true],
            exchangeRate: '100000',
            cartLineOverrides: [
                'price'            => '10.00',
                'discount'         => '1.00',
                'discount_type'    => FIXED,
                'total'            => '10.00',
                'discounted_total' => '9.00',
            ],
            discountLimit: '10',
        );
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Allows quantity edits on linked return lines with a saved discount above the limit.
     */
    public function testLinkedReturnLineKeepsItsSavedDiscountAboveTheLimit(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            [
                'location'     => '1',
                'item_id'      => '7',
                'price'        => '100000',
                'quantity'     => '-2',
                'description'  => '',
                'serialnumber' => '',
            ],
            employeeGrants: ['sales_return_items' => true],
            exchangeRate: '100000',
            cartLineOverrides: [
                'price'            => '1.00',
                'quantity'         => '-1',
                'discount'         => '30',
                'discount_type'    => PERCENT,
                'return_sale_id'   => 25,
                'return_line'      => 3,
                'total'            => '-1.00',
                'discounted_total' => '-0.70',
            ],
            discountLimit: '10',
        );

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('-2', $saleLibrary->get_cart()[1]['quantity']);
        $this->assertSame('30', $saleLibrary->get_cart()[1]['discount']);
    }

    /**
     * Provides percent discount quantity edits in both till layouts.
     */
    public static function discountedQuantityLayoutProvider(): array
    {
        return [
            'shop percent'       => ['shop', '10', PERCENT, null],
            'restaurant percent' => ['restaurant', '10', PERCENT, '10'],
        ];
    }

    public static function fixedDiscountRequestProvider(): array
    {
        return [
            'shop cashier'       => ['shop', 'cashier'],
            'shop admin'         => ['shop', 'admin'],
            'restaurant cashier' => ['restaurant', 'cashier'],
            'restaurant admin'   => ['restaurant', 'admin'],
        ];
    }

    /**
     * Refuses a crafted price edit when the employee lacks the register price grants.
     */
    public function testPriceChangeWithoutPriceGrantLeavesCartUnchanged(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '990000',
            'quantity'     => '1',
            'description'  => '',
            'serialnumber' => '',
        ], expectOutOfStock: false, employeeGrants: ['items' => true, 'sales_change_price' => false]);
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Accepts the unchanged stored price when the displayed pounds are rounded at a non-round rate.
     */
    public function testUnchangedNonRoundPricePassesWithoutPriceGrant(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'      => '1',
            'item_id'       => '7',
            'price'         => '90000',
            'quantity'      => '2',
            'discount'      => '5',
            'discount_type' => (string) PERCENT,
            'description'   => '',
            'serialnumber'  => '',
        ], exchangeRate: '89500', employeeGrants: ['items' => false, 'sales_change_price' => false, 'sales_give_discount' => false], cartLineOverrides: [
            'price'            => '1.00',
            'discount'         => '5',
            'discount_type'    => PERCENT,
            'discounted_total' => '0.95',
            'total'            => '1',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('1.00', $saleLibrary->get_cart()[1]['price']);
        $this->assertSame('2', $saleLibrary->get_cart()[1]['quantity']);
    }

    /**
     * Refuses a discount change while preserving the cart line.
     */
    public function testDiscountChangeWithoutDiscountGrantLeavesCartUnchanged(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'      => '1',
            'item_id'       => '7',
            'price'         => '900000',
            'quantity'      => '1',
            'discount'      => '5',
            'discount_type' => (string) PERCENT,
            'description'   => '',
            'serialnumber'  => '',
        ], expectOutOfStock: false, employeeGrants: ['items' => true, 'sales_change_price' => true, 'sales_give_discount' => false], cartLineOverrides: [
            'price'            => '10',
            'discount'         => '0',
            'discount_type'    => PERCENT,
            'discounted_total' => '10',
            'total'            => '10',
        ]);
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Refuses a negative quantity edit without return permission in both till layouts.
     */
    #[DataProvider('tillLayoutProvider')]
    public function testNegativeQuantityEditWithoutReturnPermissionIsRefused(string $layout): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '-1',
            'description'  => '',
            'serialnumber' => '',
        ], expectOutOfStock: false, employeeGrants: [
            'items'               => false,
            'sales_change_price'  => false,
            'sales_give_discount' => true,
            'sales_return_items'  => false,
        ], layout: $layout, cartLineOverrides: ['price' => '10']);
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    public function testShopEditCannotChangeALineFromSoldToReturnedOrBack(): void
    {
        $cases = [
            'quantity sold to returned' => ['1', '-1', null],
            'quantity returned to sold' => ['-1', '1', null],
            'amount sold to returned'   => ['1', '1', '-900000'],
            'amount returned to sold'   => ['-1', '-1', '900000'],
            'zero weight to returned'   => ['0', '-1', null],
        ];

        foreach ($cases as $label => [$old_quantity, $posted_quantity, $posted_total]) {
            $post = [
                'location'     => '1',
                'item_id'      => '7',
                'price'        => '900000',
                'quantity'     => $posted_quantity,
                'description'  => '',
                'serialnumber' => '',
            ];
            if ($posted_total !== null) {
                $post['discounted_total'] = $posted_total;
            }

            $reload_data                                  = null;
            [$controller, $saleLibrary, $reloadException] = $this->makeController(
                $post,
                expectOutOfStock: false,
                cartLineOverrides: [
                    'quantity'         => $old_quantity,
                    'price'            => '10',
                    'total'            => bcmul($old_quantity, '10', 0),
                    'discounted_total' => bcmul($old_quantity, '10', 0),
                ],
                reloadData: $reload_data,
            );
            $saleLibrary->add_payment(lang('Sales.cash'), '2.00');
            $cart_before     = $saleLibrary->get_cart();
            $payments_before = $saleLibrary->get_payments();

            $this->invokeEditItem($controller, $reloadException);

            $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error'], $label);
            $this->assertSame($cart_before, $saleLibrary->get_cart(), $label);
            $this->assertSame($payments_before, $saleLibrary->get_payments(), $label);
        }
    }

    public function testShopMixedCartLineCanBeEditedWithoutChangingItsSign(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '-2',
            'description'  => '',
            'serialnumber' => '',
        ], cartLineOverrides: [
            'quantity'         => '-1',
            'price'            => '10',
            'total'            => '-10',
            'discounted_total' => '-10',
        ]);
        $cart    = $saleLibrary->get_cart();
        $cart[2] = array_merge($cart[1], [
            'item_id'          => 8,
            'quantity'         => '1',
            'total'            => '10',
            'discounted_total' => '10',
        ]);
        $saleLibrary->set_cart($cart);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('-2', $saleLibrary->get_cart()[1]['quantity']);
        $this->assertSame('1', $saleLibrary->get_cart()[2]['quantity']);
    }

    /**
     * Refuses a negative price, entered negative total, or overlarge discount without return permission.
     */
    #[DataProvider('invalidReturnEditProvider')]
    public function testNegativePriceAndTotalsAreRefusedWithoutReturnPermission(string $layout, string $kind): void
    {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '1',
            'description'  => '',
            'serialnumber' => '',
        ];
        $cart_overrides = [
            'price'            => '10',
            'discount'         => '0',
            'discount_type'    => FIXED,
            'total'            => '10',
            'discounted_total' => '10',
        ];
        $grants = [
            'items'               => true,
            'sales_change_price'  => true,
            'sales_give_discount' => true,
            'sales_return_items'  => false,
        ];

        if ($kind === 'negative price') {
            $post['price'] = '-900000';
        } elseif ($kind === 'negative total') {
            $post['discounted_total']    = '-90000';
            $cart_overrides['item_type'] = ITEM_AMOUNT_ENTRY;
        } else {
            $post['discount']      = '990000';
            $post['discount_type'] = (string) FIXED;
        }

        [$controller, $saleLibrary, $reloadException] = $this->makeController(
            $post,
            expectOutOfStock: false,
            employeeGrants: $grants,
            layout: $layout,
            cartLineOverrides: $cart_overrides,
        );
        $cartBefore = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
    }

    /**
     * Provides the three negative line outcomes for both tills.
     */
    public static function invalidReturnEditProvider(): array
    {
        $cases = [];

        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['negative price', 'negative total', 'overlarge discount'] as $kind) {
                $cases[$layout . ' ' . $kind] = [$layout, $kind];
            }
        }

        return $cases;
    }

    /**
     * Allows a line-total edit on an amount-entry item without the price permission.
     */
    public function testAmountEntryLineTotalCanChangeWithoutPricePermission(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'         => '1',
            'item_id'          => '7',
            'price'            => '900000',
            'quantity'         => '1',
            'discounted_total' => '1800000',
            'description'      => '',
            'serialnumber'     => '',
        ], employeeGrants: [
            'items'               => false,
            'sales_change_price'  => false,
            'sales_give_discount' => false,
            'sales_return_items'  => true,
        ], cartLineOverrides: [
            'item_type'        => ITEM_AMOUNT_ENTRY,
            'price'            => '10',
            'total'            => '10',
            'discounted_total' => '10',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('2', $saleLibrary->get_cart()[1]['quantity']);
        $this->assertSame('20.00', $saleLibrary->get_cart()[1]['discounted_total']);
    }

    /**
     * Renders a read-only restaurant discount with the unchanged hidden values and no edit controls.
     */
    #[DataProvider('restaurantDiscountProvider')]
    public function testRestaurantDiscountIsReadOnlyWithoutDiscountGrant(int $discount_type, string $discount): void
    {
        helper('form');
        $html = view('sales/restaurant_discount_cell', [
            'config'        => ['lbp_exchange_rate' => '90000'],
            'item'          => ['discount' => $discount, 'discount_type' => $discount_type],
            'line'          => 3,
            'tabindex'      => 1,
            'give_discount' => false,
        ]);

        $this->assertStringContainsString('name="discount"', $html);
        $this->assertStringContainsString('name="discount_type"', $html);
        $this->assertStringNotContainsString('restaurant-line-step', $html);
        $this->assertStringNotContainsString('form-control', $html);
    }

    /**
     * Supplies both discount types for the read-only restaurant cell.
     */
    public static function restaurantDiscountProvider(): array
    {
        return [
            'percent' => [PERCENT, '10'],
            'fixed'   => [FIXED, '1'],
        ];
    }

    /**
     * Supplies each till layout for shared permission rules.
     */
    public static function tillLayoutProvider(): array
    {
        return ['shop' => ['shop'], 'restaurant' => ['restaurant']];
    }

    /**
     * Keeps an explicitly posted discount when the legacy input is present.
     */
    public function testEditingCartLineWithExplicitDiscountAppliesDiscount(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'      => '1',
            'item_id'       => '7',
            'price'         => '1080000',
            'quantity'      => '2.00',
            'discount'      => '10',
            'discount_type' => (string) PERCENT,
            'description'   => '',
            'serialnumber'  => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();

        $this->assertSame('10', $cart[1]['discount']);
        $this->assertSame((string) PERCENT, $cart[1]['discount_type']);
        $this->assertSame(21.6, (float) $cart[1]['discounted_total']);
    }

    /**
     * Uses the cart line location when a hand-built request omits the location.
     */
    public function testEditingCartLineWithoutLocationDoesNotThrow(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'description'  => '',
            'serialnumber' => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('2', $saleLibrary->get_cart()[1]['quantity']);
    }

    /**
     * Treats a blank location as absent and completes the cart edit.
     */
    public function testEditingCartLineWithBlankLocationDoesNotThrowOrPartiallyEdit(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '',
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'description'  => '',
            'serialnumber' => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();

        $this->assertSame('2', $cart[1]['quantity']);
        $this->assertSame(12.0, (float) $cart[1]['price']);
        $this->assertSame('0', $cart[1]['discount']);
        $this->assertSame('24.00', $cart[1]['total']);
        $this->assertSame('24.00', $cart[1]['discounted_total']);
    }

    /**
     * Falls back to the cart line location when a non-integer location is posted.
     */
    public function testEditingCartLineWithNonIntegerLocationUsesCartLineLocation(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '+',
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'discount'     => '',
            'description'  => '',
            'serialnumber' => '',
        ]);

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();

        $this->assertSame('2', $cart[1]['quantity']);
        $this->assertSame(1, $cart[1]['item_location']);
    }

    /**
     * Uses the sale location when the cart line has no location.
     */
    public function testEditingCartLineWithoutLocationUsesSaleLocation(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'description'  => '',
            'serialnumber' => '',
        ], null, 2);

        $this->invokeEditItem($controller, $reloadException);

        $cart = $saleLibrary->get_cart();

        $this->assertArrayNotHasKey('item_location', $cart[1]);
        $this->assertSame('2', $cart[1]['quantity']);
    }

    /**
     * Posts the exact reduced field set generated by the register row form.
     */
    public function testRegisterRowFieldSetPostsWithoutRemovedInputs(): void
    {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '1080000',
            'quantity'     => '2.00',
            'description'  => '',
            'serialnumber' => '',
        ];

        [$controller, $saleLibrary, $reloadException] = $this->makeController($post);

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('2', $saleLibrary->get_cart()[1]['quantity']);
        $this->assertArrayNotHasKey('discount', $post);
        $this->assertArrayNotHasKey('discount_type', $post);
    }

    /**
     * Shows the edit error and preserves the cart when the request body is empty.
     */
    public function testEditingCartLineWithEmptyPostShowsErrorAndKeepsCartUnchanged(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([], expectOutOfStock: false);
        $cartBefore                                   = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
        $this->assertMissingEditFieldsUseTheEditError();
    }

    /**
     * Shows the edit error and preserves the cart when quantity is missing.
     */
    public function testEditingCartLineWithoutQuantityShowsErrorAndKeepsCartUnchanged(): void
    {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '1080000',
            'description'  => '',
            'serialnumber' => '',
        ];

        [$controller, $saleLibrary, $reloadException] = $this->makeController($post, expectOutOfStock: false);
        $cartBefore                                   = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
        $this->assertMissingEditFieldsUseTheEditError();
    }

    /**
     * Shows the edit error and preserves the cart when price is missing.
     */
    public function testEditingCartLineWithoutPriceShowsErrorAndKeepsCartUnchanged(): void
    {
        $post = [
            'location'     => '1',
            'item_id'      => '7',
            'quantity'     => '2.00',
            'description'  => '',
            'serialnumber' => '',
        ];

        [$controller, $saleLibrary, $reloadException] = $this->makeController($post, expectOutOfStock: false);
        $cartBefore                                   = $saleLibrary->get_cart();

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame($cartBefore, $saleLibrary->get_cart());
        $this->assertMissingEditFieldsUseTheEditError();
    }

    /**
     * Refuses a quantity of zero and keeps the cart line unchanged (issue #47).
     */
    public function testEditingCartLineToZeroQuantityKeepsCartUnchanged(): void
    {
        foreach (['0', '0.00', '0.0001'] as $quantity) {
            [$controller, $saleLibrary, $reloadException] = $this->makeController([
                'location'     => '1',
                'item_id'      => '7',
                'price'        => '900000',
                'quantity'     => $quantity,
                'description'  => '',
                'serialnumber' => '',
            ], expectOutOfStock: false);
            $cartBefore = $saleLibrary->get_cart();

            $this->invokeEditItem($controller, $reloadException);

            $this->assertSame($cartBefore, $saleLibrary->get_cart(), "Quantity {$quantity} changed the cart.");
        }
    }

    /**
     * Keeps the restaurant till's existing ability to change a sold line to a return line.
     */
    public function testRestaurantEditingCartLineToNegativeQuantityStillWorks(): void
    {
        [$controller, $saleLibrary, $reloadException] = $this->makeController([
            'location'     => '1',
            'item_id'      => '7',
            'price'        => '900000',
            'quantity'     => '-1',
            'description'  => '',
            'serialnumber' => '',
        ], layout: 'restaurant');

        $this->invokeEditItem($controller, $reloadException);

        $this->assertSame('-1', $saleLibrary->get_cart()[1]['quantity']);
    }

    /**
     * Requires every input rendered in a cart line to name that line's form.
     */
    public function testEveryCartInputNamesItsLineForm(): void
    {
        $source = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertIsString($source);

        $cartStart = strpos($source, 'foreach ($cart_display as $line => $item)');
        $cartEnd   = strpos($source, '<?= form_close() ?>', $cartStart);

        $this->assertNotFalse($cartStart);
        $this->assertNotFalse($cartEnd);

        $cartSource = substr($source, $cartStart, $cartEnd - $cartStart);
        $inputCount = preg_match_all('/form_input\(\[([^\r\n]*)\]\)/', $cartSource, $inputMatches);

        $this->assertGreaterThan(0, $inputCount);
        $this->assertStringNotContainsString('form_hidden(', $cartSource);

        foreach ($inputMatches[1] as $inputAttributes) {
            $this->assertStringContainsString('\'form\' => "cart_{$line}"', $inputAttributes);
        }
    }

    /**
     * Requires missing price or quantity to take the normal edit-error reload path.
     */
    private function assertMissingEditFieldsUseTheEditError(): void
    {
        $source = file_get_contents(APPPATH . 'Controllers/Sales.php');

        $this->assertIsString($source);
        $this->assertMatchesRegularExpression(
            '/if \(\(! \$linked_return && ! is_string\(\$price\)\) \|\| ! is_string\(\$quantity\)\) \{\s*\$data\[\'error\'\] = lang\(\'Sales\.error_editing_item\'\);\s*\$this->_reload\(\$data\);\s*return;\s*\}/',
            $source,
        );
    }

    /**
     * Builds a controller with a cart line and stops when the register reload starts.
     *
     * @param array       $post              Posted register fields.
     * @param int|null    $cartLineLocation  Location stored on the cart line.
     * @param int         $saleLocation      Location used when the line has none.
     * @param bool        $expectOutOfStock  Whether a valid edit must reach the stock check.
     * @param string|null $exchangeRate      Exchange rate used by the edit controller.
     * @param array       $itemTaxes         Per-line taxes returned by the tax-library mock.
     * @param bool        $mockEditItem      Whether to intercept the cart edit call.
     * @param array       $employeeGrants    Permission results for the logged-in employee.
     * @param string      $layout            Till layout used for discount conversion.
     * @param array       $cartLineOverrides Values replacing the default cart line.
     * @param array|null  $reloadData        Captured data passed to the register reload.
     *
     * @return array{0: SalesController, 1: Sale_lib, 2: RuntimeException}
     */
    private function makeController(
        array $post,
        ?int $cartLineLocation = 1,
        int $saleLocation = 1,
        bool $expectOutOfStock = true,
        ?string $exchangeRate = '90000',
        array $itemTaxes = [],
        bool $mockEditItem = false,
        array $employeeGrants = [],
        string $layout = 'shop',
        array $cartLineOverrides = [],
        ?string $discountLimit = null,
        string $username = 'cashier',
        string $returnableQuantity = '100',
        ?array &$reloadData = null,
    ): array {
        $reloadException = new RuntimeException('register reload reached');
        $mocked_methods  = ['out_of_stock', 'reset_cash_rounding'];

        if ($mockEditItem) {
            $mocked_methods[] = 'edit_item';
        }

        $saleLibrary = $this->getMockBuilder(Sale_lib::class)
            ->onlyMethods($mocked_methods)
            ->getMock();

        $expectedLocation = $cartLineLocation ?? $saleLocation;
        if ($expectOutOfStock) {
            $saleLibrary->expects($this->once())
                ->method('out_of_stock')
                ->with(7, $expectedLocation)
                ->willReturn('');
        } else {
            $saleLibrary->expects($this->never())
                ->method('out_of_stock');
        }
        $saleLibrary->method('reset_cash_rounding')->willReturnCallback(static function () use ($reloadException, &$reloadData): never {
            foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
                if (($frame['function'] ?? null) === '_reload' && is_array($frame['args'][0] ?? null)) {
                    $reloadData = $frame['args'][0];
                    break;
                }
            }

            throw $reloadException;
        });
        $saleLibrary->set_sale_location($saleLocation);

        $cartLine = [
            'item_id'          => 7,
            'description'      => '',
            'serialnumber'     => '',
            'quantity'         => '1',
            'price'            => '900000',
            'discount'         => '0',
            'discount_type'    => PERCENT,
            'total'            => '10',
            'discounted_total' => '10',
        ];
        $cartLine = array_merge($cartLine, $cartLineOverrides);
        if ($cartLineLocation !== null) {
            $cartLine['item_location'] = $cartLineLocation;
        }

        $saleLibrary->set_cart([1 => $cartLine]);

        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(
            static fn (string $permission_id): bool => $employeeGrants[$permission_id] ?? ($permission_id === 'sales_unlimited_discount' ? false : true),
        );
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['username' => $username, 'person_id' => 99]);

        $item = $this->createMock(Item::class);
        $item->method('get_info')->willReturn((object) ['name' => 'Test item', 'expiry_date' => null, 'reminder_date' => null]);

        $taxLibrary = $this->createMock(Tax_lib::class);
        $taxLibrary->method('get_taxes')->willReturn([[], $itemTaxes]);

        $sale = $this->createMock(Sale::class);
        $sale->method('get_returnable_line_quantity')->willReturn($returnableQuantity);

        $request = new IncomingRequest(new App(), new URI('/sales/editItem/1'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $this->assertSame($post, $request->getPost());

        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $reflection = new ReflectionClass($controller);

        $requestProperty = $reflection->getProperty('request');
        $requestProperty->setAccessible(true);
        $requestProperty->setValue($controller, $request);

        $sessionProperty = $reflection->getProperty('session');
        $sessionProperty->setAccessible(true);
        $sessionProperty->setValue($controller, session());
        session()->set('person_id', 99);

        $saleLibraryProperty = $reflection->getProperty('sale_lib');
        $saleLibraryProperty->setAccessible(true);
        $saleLibraryProperty->setValue($controller, $saleLibrary);

        $taxLibraryProperty = $reflection->getProperty('tax_lib');
        $taxLibraryProperty->setAccessible(true);
        $taxLibraryProperty->setValue($controller, $taxLibrary);

        $configProperty = $reflection->getProperty('config');
        $configProperty->setAccessible(true);
        $config                = config(OSPOS::class)->settings;
        $config['till_layout'] = $layout;
        if ($exchangeRate === null) {
            unset($config['lbp_exchange_rate']);
        } else {
            $config['lbp_exchange_rate'] = $exchangeRate;
        }
        $config['max_discount_percent'] = $discountLimit ?? '';
        $configProperty->setValue($controller, $config);

        $employeeProperty = $reflection->getProperty('employee');
        $employeeProperty->setAccessible(true);
        $employeeProperty->setValue($controller, $employee);

        $itemProperty = $reflection->getProperty('item');
        $itemProperty->setAccessible(true);
        $itemProperty->setValue($controller, $item);

        $saleProperty = $reflection->getProperty('sale');
        $saleProperty->setAccessible(true);
        $saleProperty->setValue($controller, $sale);

        return [$controller, $saleLibrary, $reloadException];
    }

    /**
     * Runs the edit action and confirms execution reached its normal reload point.
     */
    private function invokeEditItem(SalesController $controller, RuntimeException $reloadException): void
    {
        try {
            $controller->postEditItem('1');
        } catch (RuntimeException $exception) {
            $this->assertSame($reloadException, $exception, $exception::class . ': ' . $exception->getMessage());

            return;
        }

        $this->fail('The controller did not reach the register reload.');
    }
}
