<?php

namespace Tests;

use App\Libraries\Sale_lib;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use ReflectionMethod;
use Throwable;

/**
 * Covers whole-sale share allocation through the cart API without requiring seeded item fixtures.
 *
 * @internal
 */
final class SaleDiscountTest extends CIUnitTestCase
{
    private array $saved_settings = [];
    private Sale_lib $sale_lib;

    protected function setUp(): void
    {
        parent::setUp();
        helper('cart_validation');

        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'till_layout'       => 'shop',
            'currency_decimals' => 2,
            'lbp_exchange_rate' => '90000',
        ]);
        $this->sale_lib = new Sale_lib();
        $this->sale_lib->empty_cart();
    }

    protected function tearDown(): void
    {
        if (isset($this->sale_lib)) {
            $this->sale_lib->empty_cart();
            config(OSPOS::class)->settings = $this->saved_settings;
        }
        parent::tearDown();
    }

    public function testPercentDiscountUsesLargestRemainderAndLowestLineTieBreak(): void
    {
        $this->sale_lib->set_sale_discount('0.33', PERCENT);
        $this->sale_lib->set_cart([
            3 => $this->line(3, '1.00'),
            2 => $this->line(2, '1.00'),
            1 => $this->line(1, '1.00'),
        ]);

        $cart = $this->sale_lib->get_cart();

        $this->assertSame('0.01', $cart[1]['sale_discount_share']);
        $this->assertSame('0.00', $cart[2]['sale_discount_share']);
        $this->assertSame('0.00', $cart[3]['sale_discount_share']);
        $this->assertSame('0.01', $this->sale_lib->get_sale_discount_share_total());
    }

    public function testFixedLbpPoolIsSharedAcrossDifferentLineTotals(): void
    {
        $this->sale_lib->set_sale_discount('90000', FIXED);
        $this->sale_lib->set_cart([
            1 => $this->line(1, '10.00'),
            2 => $this->line(2, '5.00'),
        ]);

        $cart = $this->sale_lib->get_cart();

        $this->assertSame('0.67', $cart[1]['sale_discount_share']);
        $this->assertSame('0.33', $cart[2]['sale_discount_share']);
        $this->assertSame('1.00', $this->sale_lib->get_sale_discount_share_total());
    }

    /**
     * Adding or editing an item passes the cart with a reference to the changed line.
     */
    public function testFixedLbpSharesStayProportionalWhenOneLineIsAReference(): void
    {
        $this->sale_lib->set_sale_discount('50000', FIXED);
        $cart = [
            1 => $this->line(1, '8.00'),
            2 => $this->line(2, '15.00'),
            3 => $this->line(3, '14.70'),
        ];
        $changed_line = &$cart[2];
        $this->sale_lib->set_cart($cart);

        $this->assertSame(['0.12', '0.22', '0.22'], array_column($this->sale_lib->get_cart(), 'sale_discount_share'));
        $this->assertSame('15.00', $changed_line['discounted_total']);
    }

    /**
     * Ten items at $1.50 show 1,340,000 LL at 89,500, which is only worth $14.97.
     */
    public function testLbpDiscountEqualToThePoundTotalLeavesNoCents(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '89500';
        $this->sale_lib                                     = new Sale_lib();
        $this->sale_lib->set_sale_discount('1340000', FIXED);
        $this->sale_lib->set_cart([1 => array_replace($this->line(1, '15.00'), ['quantity' => '10', 'price' => '1.50'])]);

        $this->assertSame('15.00', $this->sale_lib->get_sale_discount_share_total());
    }

    public function testFullDiscountCoversWeighedItemsBelowACent(): void
    {
        $this->sale_lib->set_sale_discount('100', PERCENT);
        $this->sale_lib->set_cart([1 => $this->line(1, '1.1089'), 2 => $this->line(2, '0.005')]);

        $this->assertSame('1.11', $this->sale_lib->get_sale_discount_share_total());
    }

    /**
     * Checks that rounding on entry leaves the total of a weight with three decimals and a percent with two unchanged.
     */
    public function testThreeDecimalQuantitiesKeepTheirExpectedCentTotalAcrossPricesAndDiscounts(): void
    {
        // The line total rounds gross value to cents, rounds the percent reduction to cents, then subtracts it.
        $quantities   = range(1, 2999, 13);
        $quantities[] = 2999;

        foreach ($quantities as $quantity_milli) {
            $quantity = intdiv($quantity_milli, 1000) . '.' . str_pad((string) ($quantity_milli % 1000), 3, '0', STR_PAD_LEFT);

            foreach ([1, 11, 50, 99, 100, 499, 2500, 10000] as $price_cents) {
                $price = intdiv($price_cents, 100) . '.' . str_pad((string) ($price_cents % 100), 2, '0', STR_PAD_LEFT);

                foreach ([0 => '0', 500 => '5', 1234 => '12.34'] as $discount_basis_points => $discount) {
                    $gross_milli_cents = $quantity_milli * $price_cents;
                    $gross_cents       = intdiv($gross_milli_cents + 500, 1000);
                    $discount_cents    = intdiv($gross_milli_cents * $discount_basis_points + 5_000_000, 10_000_000);
                    $expected_cents    = $gross_cents - $discount_cents;
                    $actual            = $this->sale_lib->get_cart_item_total([
                        'quantity'      => round_to_saved_decimals($quantity, 3),
                        'price'         => $price,
                        'discount'      => round_to_saved_decimals($discount, 2),
                        'discount_type' => PERCENT,
                    ], true, 8);
                    $actual_cents = (int) round((float) $actual * 100, 0, PHP_ROUND_HALF_UP);

                    $this->assertSame($expected_cents, $actual_cents, $quantity . ' x ' . $price . ' at ' . $discount . '%');
                }
            }
        }
    }

    public function testRoundDecimalStringRoundsTheThirdDecimalPlace(): void
    {
        $round = new ReflectionMethod(Sale_lib::class, 'round_decimal_string');

        $this->assertSame('1.24', $round->invoke($this->sale_lib, '1.235', 2));
        $this->assertSame('1.23', $round->invoke($this->sale_lib, '1.234', 2));
        $this->assertSame('-0.01', $round->invoke($this->sale_lib, '-0.007', 2));
    }

    public function testPartialFixedLbpReturnUsesOriginalQuantityForItsDiscount(): void
    {
        $this->sale_lib->set_mode('return');
        $this->sale_lib->set_return_sale_discount('10000.00', FIXED, '0.11', '90000.0000');
        $this->sale_lib->set_cart([
            1 => array_replace($this->line(1, '-5.00', '-0.06', true), [
                'quantity'                        => '-0.5',
                'sale_discount_original_quantity' => '1',
                'sale_discount_original_share'    => '0.11',
            ]),
        ]);

        $this->assertSame('5000.00', $this->sale_lib->get_sale_discount_details()['value']);
    }

    public function testFixedLbpDiscountDetailsKeepTheSavedRateOnReprint(): void
    {
        $this->sale_lib->set_mode('return');
        $this->sale_lib->set_return_sale_discount('50000.00', FIXED, '0.45', '89500.0000');
        $this->sale_lib->set_cart([
            1 => array_replace($this->line(1, '-10.00', '-0.45', true), [
                'quantity'                        => '-1',
                'sale_discount_original_quantity' => '1',
                'sale_discount_original_share'    => '0.45',
            ]),
        ]);

        $this->assertSame('50000.00', $this->sale_lib->get_sale_discount_details()['value']);
        $this->assertSame('50000.00', $this->sale_lib->get_sale_discount_details('89500.0000')['value']);
    }

    public function testFrozenShareDoesNotMoveWhenOtherLinesAreRecalculated(): void
    {
        $this->sale_lib->set_sale_discount('10', PERCENT);
        $this->sale_lib->set_cart([
            1 => $this->line(1, '10.00', '1.25', true),
            2 => $this->line(2, '5.00'),
        ]);

        $cart = $this->sale_lib->get_cart();

        $this->assertSame('1.25', $cart[1]['sale_discount_share']);
        $this->assertSame('0.50', $cart[2]['sale_discount_share']);
    }

    public function testEmptyingCartClearsWholeSaleDiscount(): void
    {
        $this->sale_lib->set_sale_discount('10', PERCENT);
        $this->sale_lib->set_cart([1 => $this->line(1, '10.00')]);
        $this->sale_lib->empty_cart();

        $this->assertNull($this->sale_lib->get_sale_discount());
        $this->assertSame([], $this->sale_lib->get_cart());
    }

    /**
     * Ignores an old fixed customer default instead of applying it to new lines.
     */
    public function testFixedCustomerDiscountIsIgnored(): void
    {
        $this->sale_lib->set_cart([1 => $this->line(1, '10.00')]);
        $cart_before = $this->sale_lib->get_cart();

        $this->sale_lib->apply_customer_discount('2.00', FIXED);

        $this->assertSame($cart_before, $this->sale_lib->get_cart());
    }

    public function testFullPercentDiscountZerosSubtotalAndFixedDiscountCapsAfterLineRemoval(): void
    {
        $this->sale_lib->set_sale_discount('100', PERCENT);
        $this->sale_lib->set_cart([
            1 => $this->line(1, '10.00'),
            2 => $this->line(2, '5.00'),
        ]);

        $this->assertSame(0.0, (float) $this->sale_lib->get_subtotal(true));
        $this->assertSame('15.00', $this->sale_lib->get_sale_discount_share_total());

        $this->sale_lib->set_sale_discount('90000', FIXED);
        $this->sale_lib->set_cart([1 => $this->line(1, '0.25')]);

        $this->assertSame('0.25', $this->sale_lib->get_cart()[1]['sale_discount_share']);
        $this->assertSame('0.25', $this->sale_lib->get_sale_discount_share_total());
    }

    private function line(int $number, string $discounted_total, string $share = '0.00', bool $frozen = false): array
    {
        return [
            'line'                            => $number,
            'item_id'                         => 990000 + $number,
            'quantity'                        => '1',
            'price'                           => $discounted_total,
            'discount'                        => '0.00',
            'discount_type'                   => PERCENT,
            'discounted_total'                => $discounted_total,
            'sale_discount_share'             => $share,
            'sale_discount_frozen'            => $frozen,
            'sale_discount_original_quantity' => '1',
            'sale_discount_original_share'    => $share,
        ];
    }
}
