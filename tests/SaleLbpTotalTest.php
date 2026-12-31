<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers the pound total and exchange rate saved with a sale, without a database.
 *
 * @internal
 */
final class SaleLbpTotalTest extends CIUnitTestCase
{
    /**
     * Loads the currency helper.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper('currency');
    }

    /**
     * Saves only a usable exchange rate, so a sale without one keeps both pound columns empty.
     */
    public function testOnlyAPositiveRateIsSaved(): void
    {
        $this->assertSame(90000.0, lbp_rate_to_save('90000'));
        $this->assertSame(89500.5, lbp_rate_to_save(89500.5));
        $this->assertNull(lbp_rate_to_save(null));
        $this->assertNull(lbp_rate_to_save(''));
        $this->assertNull(lbp_rate_to_save('abc'));
        $this->assertNull(lbp_rate_to_save('0'));
        $this->assertNull(lbp_rate_to_save(-1));
    }

    /**
     * Shows a report pound sum only when no sale in the group is missing its saved total.
     */
    public function testReportPoundSumIsBlankWhenAnySaleIsMissing(): void
    {
        $this->assertSame(200000, complete_lbp_total(['lbp_total' => '200000', 'sale_count' => '2', 'missing_count' => '0']));
        $this->assertSame(0, complete_lbp_total(['lbp_total' => null, 'sale_count' => '0', 'missing_count' => null]));
        $this->assertNull(complete_lbp_total(['lbp_total' => '90000', 'sale_count' => '2', 'missing_count' => '1']));
        $this->assertNull(complete_lbp_total(null));
    }

    /**
     * Gives a return a negative pound total, so saved sales and returns net out in reports.
     */
    public function testReturnCartHasNegativePoundTotal(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => -2, 'price' => '1.22', 'discounted_total' => '-2.44'],
        ];

        $totals = get_lbp_cart_totals($cart, [], 90000);

        $this->assertSame(110000, $totals['lines'][1]['customer_unit_lbp']);
        $this->assertSame(-220000, $totals['total']);
    }

    /**
     * Shows a saved sale with its saved total and rate even after the rate setting changed.
     */
    public function testStoredSaleUsesSavedTotalAndRate(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => 1, 'price' => '4.22', 'discounted_total' => '4.22'],
        ];
        $sale_info = ['lbp_total' => '380000', 'lbp_exchange_rate' => '90000.0000'];

        $values = get_stored_sale_lbp_totals($cart, [], $sale_info, '100000');

        $this->assertSame(90000.0, $values['rate']);
        $this->assertSame(380000, $values['total']);
        $this->assertSame(380000, $values['lbp_totals']['lines'][1]['customer_unit_lbp']);
    }

    /**
     * Keeps old weighed receipt lines and their saved whole-sale discount row on the prior calculation.
     */
    public function testStoredLegacyWeighedReceiptKeepsItsLineAndDiscountAmounts(): void
    {
        $cart = [
            1 => [
                'line'             => 1,
                'quantity'         => '0.950',
                'price'            => '2.35',
                'discounted_total' => '2.2325',
                'exact_total'      => '2.23250000',
            ],
            2 => [
                'line'             => 2,
                'quantity'         => '1.000',
                'price'            => '0.50',
                'discounted_total' => '0.5000',
                'exact_total'      => '0.50000000',
            ],
        ];
        $old_receipt = get_stored_sale_lbp_totals($cart, [], ['lbp_total' => '246400', 'lbp_exchange_rate' => '90000'], '100000');

        // The old line amounts are 201,400 and 45,000, which add to the saved 246,400 LL.
        $this->assertSame(246_400, $old_receipt['total']);
        $this->assertSame([201_400, 45_000], array_column($old_receipt['lbp_totals']['lines'], 'line_total_lbp'));

        $cart[1]['sale_discount_value'] = '10';
        $cart[1]['sale_discount_type']  = PERCENT;
        $discounted                     = get_stored_sale_lbp_totals($cart, [], ['lbp_total' => '221400', 'lbp_exchange_rate' => '90000'], '100000');

        // The old line amounts stay 201,400 and 45,000; the 10% sale reduction rounds to 25,000.
        $this->assertSame(221_400, $discounted['total']);
        $this->assertSame([201_400, 45_000], array_column($discounted['lbp_totals']['lines'], 'line_total_lbp'));
        $this->assertSame(25_000, $discounted['lbp_totals']['sale_discount_reduction_lbp']);
    }

    /**
     * Shows a sale from before the pound total was saved at the current rate, as before.
     */
    public function testOlderSaleUsesCurrentRate(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => 1, 'price' => '4.22', 'discounted_total' => '4.22'],
        ];
        $sale_info = ['lbp_total' => null, 'lbp_exchange_rate' => null];

        $values = get_stored_sale_lbp_totals($cart, [], $sale_info, '100000');

        $this->assertSame('100000', $values['rate']);
        $this->assertSame(422000, $values['total']);
        $this->assertSame(422000, get_stored_sale_lbp_totals($cart, [], null, '100000')['total']);
    }

    /**
     * Does not trust a saved total without a usable saved rate.
     */
    public function testSavedTotalWithoutRateFallsBackToCurrentRate(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => 1, 'price' => '1.00', 'discounted_total' => '1.00'],
        ];
        $sale_info = ['lbp_total' => '5000', 'lbp_exchange_rate' => '0'];

        $values = get_stored_sale_lbp_totals($cart, [], $sale_info, 89500);

        $this->assertSame(89500, $values['rate']);
        $this->assertSame(90000, $values['total']);
    }
}
