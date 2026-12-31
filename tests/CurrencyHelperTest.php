<?php

namespace Tests;

use App\Libraries\Tax_lib;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use ReflectionClass;

/**
 * Covers the display-only Lebanese pound conversion and register change maths.
 *
 * @internal
 */
final class CurrencyHelperTest extends CIUnitTestCase
{
    /**
     * Loads the currency helper with an in-memory exchange-rate setting.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper('currency');

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'lbp_exchange_rate'   => '89500',
            'currency_decimals'   => '2',
            'number_locale'       => 'en_US',
            'thousands_separator' => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    /**
     * Keeps the legacy exact conversion available to existing callers.
     */
    public function testPoundConversionKeepsExactAmount(): void
    {
        $this->assertSame(4_090_150, to_lbp('45.70'));
        $this->assertSame(1_104_430, to_lbp('12.34'));
        $this->assertSame(1_107_115, to_lbp('12.37'));
        $this->assertSame(89_500, to_lbp('1.00'));
        $this->assertSame(268_500, to_lbp('3.00'));
    }

    /**
     * Formats the pound amount with separators and the LL marker.
     */
    public function testPoundFormattingUsesThousandsSeparatorsAndMarker(): void
    {
        $this->assertSame('4,090,150 LL', format_lbp(to_lbp('45.70')));
    }

    /**
     * Applies rule R at exact 500-pound boundaries and mirrors negative amounts.
     */
    public function testThousandRoundingUsesIntegerBoundariesAndMirrorsReturns(): void
    {
        $this->assertSame(110_000, round_lbp_to_thousand(109_800));
        $this->assertSame(25_000, round_lbp_to_thousand(25_200));
        $this->assertSame(110_000, round_lbp_to_thousand(109_500));
        $this->assertSame(109_000, round_lbp_to_thousand(109_499));
        $this->assertSame(-110_000, round_lbp_to_thousand(-109_800));
        $this->assertSame(-25_000, round_lbp_to_thousand(-25_200));
        $this->assertSame(-110_000, round_lbp_to_thousand(-109_500));
        $this->assertSame(-109_000, round_lbp_to_thousand(-109_499));
    }

    /**
     * Rounds each cart unit before multiplying by quantity and totals the lines.
     */
    public function testCartTotalsRoundUnitsBeforeMultiplyingQuantity(): void
    {
        $cart = [
            1 => ['line' => 1, 'price' => 1.22, 'quantity' => 3, 'discounted_total' => 3.66],
            2 => ['line' => 2, 'price' => 0.28, 'quantity' => 2, 'discounted_total' => 0.56],
        ];

        $totals = get_lbp_cart_totals($cart, [], 90_000);

        $this->assertSame(330_000, $totals['lines'][1]['line_total_lbp']);
        $this->assertSame(50_000, $totals['lines'][2]['line_total_lbp']);
        $this->assertSame(380_000, $totals['total']);
    }

    /**
     * Rounds each weighed line after using the full dollar amount to calculate its pound unit price.
     */
    public function testWeighedLinesUseExactAmountsAndRoundEachLineToThousands(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => '0.950', 'price' => '2.35', 'discounted_total' => '2.2325', 'exact_total' => '2.23250000'],
            2 => ['line' => 2, 'quantity' => '0.255', 'price' => '0.55', 'discounted_total' => '0.1402', 'exact_total' => '0.14025000'],
            3 => ['line' => 3, 'quantity' => '0.250', 'price' => '4.50', 'discounted_total' => '1.1250', 'exact_total' => '1.12500000'],
            4 => ['line' => 4, 'quantity' => '0.250', 'price' => '2.00', 'discounted_total' => '0.5000', 'exact_total' => '0.50000000'],
        ];

        $totals = get_lbp_cart_totals($cart, [], '90000');

        // 2.35 x 0.950 gives a 212,000 LL unit; 201,400 rounds to 201,000.
        $this->assertSame(201_000, $totals['lines'][1]['line_total_lbp']);
        // 0.55 x 0.255 gives a 50,000 LL unit; 12,750 rounds to 13,000.
        $this->assertSame(13_000, $totals['lines'][2]['line_total_lbp']);
        // 4.50 x 0.250 gives a 405,000 LL unit; 101,250 rounds to 101,000.
        $this->assertSame(101_000, $totals['lines'][3]['line_total_lbp']);
        // 2.00 x 0.250 gives a 180,000 LL unit and an unchanged 45,000 LL line.
        $this->assertSame(45_000, $totals['lines'][4]['line_total_lbp']);
        $this->assertSame(360_000, $totals['total']);
    }

    /**
     * Adds fractional excluded TVA from the exact amount only when it undoes a four-decimal cut.
     */
    public function testWeighedExcludedVatUsesExactTaxBasisWhenItMatchesTheSavedAmount(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => '0.255', 'price' => '0.50', 'discounted_total' => '0.1275', 'exact_total' => '0.12750000'],
        ];
        $taxes = [[
            'line'            => 1,
            'tax_type'        => Tax_lib::TAX_TYPE_EXCLUDED,
            'item_tax_amount' => '0.0127',
            'percent'         => '10',
        ]];

        $totals = get_lbp_cart_totals($cart, $taxes, '90000');

        // The exact 10% VAT is $0.01275, so the taxable $0.55/kg rounds to 50,000 LL/kg.
        $this->assertSame(50_000, $totals['lines'][1]['customer_unit_lbp']);
        $this->assertSame(13_000, $totals['lines'][1]['line_total_lbp']);
        $this->assertEqualsWithDelta(0.14025, $totals['lines'][1]['line_total_usd'], 0.00000001);

        $legacy = get_lbp_cart_totals($cart, $taxes, '90000', false);
        $this->assertSame(49_000, $legacy['lines'][1]['customer_unit_lbp']);
        $this->assertSame(12_495, $legacy['lines'][1]['line_total_lbp']);

        $taxes[0]['item_tax_amount'] = '0.0200';
        $amount_based                = get_lbp_cart_totals($cart, $taxes, '90000');
        $this->assertSame(52_000, $amount_based['lines'][1]['customer_unit_lbp']);
        $this->assertEqualsWithDelta(0.1475, $amount_based['lines'][1]['line_total_usd'], 0.00000001);
    }

    /**
     * Keeps fractional line and whole-sale discounts on the exact amount before rounding each line.
     */
    public function testWeighedLineAndWholeSaleDiscountsUseRoundedLinePounds(): void
    {
        $line_discount = [1 => [
            'line'             => 1,
            'quantity'         => '0.950',
            'price'            => '2.35',
            'discount'         => '10',
            'discount_type'    => PERCENT,
            'discounted_total' => '2.0125',
            'exact_total'      => '2.01250000',
        ]];
        $sale_discount = [1 => [
            'line'                => 1,
            'quantity'            => '0.950',
            'price'               => '2.35',
            'discounted_total'    => '2.2325',
            'exact_total'         => '2.23250000',
            'sale_discount_value' => '10',
            'sale_discount_type'  => PERCENT,
        ]];

        $line_totals = get_lbp_cart_totals($line_discount, [], '90000');
        $sale_totals = get_lbp_cart_totals($sale_discount, [], '90000');

        // The 10% item discount rounds to $0.22, leaving $2.0125; $190,658/kg rounds to 191,000.
        $this->assertSame(191_000, $line_totals['lines'][1]['customer_unit_lbp']);
        $this->assertSame(181_000, $line_totals['total']);
        // 10% of the 201,000 LL line display is a 20,000 LL sale reduction.
        $this->assertSame(20_000, $sale_totals['sale_discount_reduction_lbp']);
        $this->assertSame(181_000, $sale_totals['total']);
    }

    /**
     * Preserves the prior unrounded weighed result when a saved sale needs the legacy calculation.
     */
    public function testLegacyWeighedTotalsUseDiscountedAmountWithoutLineRounding(): void
    {
        $cart = [1 => [
            'line'             => 1,
            'quantity'         => '0.255',
            'price'            => '0.55',
            'discounted_total' => '0.1402',
            'exact_total'      => '0.14025000',
        ]];

        $legacy = get_lbp_cart_totals($cart, [], '90000', false);
        $new    = get_lbp_cart_totals($cart, [], '90000');

        $this->assertSame(12_495, $legacy['total']);
        $this->assertSame(13_000, $new['total']);

        $cart[1]['quantity']         = '-0.255';
        $cart[1]['discounted_total'] = '-0.1402';
        $cart[1]['exact_total']      = '-0.14025000';
        $this->assertSame(-13_000, get_lbp_cart_totals($cart, [], '90000')['total']);
    }

    /**
     * Keeps whole pieces and sold-whole offers unchanged with the legacy and current weighed rules.
     */
    public function testWholePiecesAndOffersKeepTheirPoundTotals(): void
    {
        $cart = [
            1 => ['line' => 1, 'quantity' => '2', 'price' => '1.22', 'discounted_total' => '2.44', 'exact_total' => '2.44000000'],
            2 => [
                'line'             => 2,
                'quantity'         => '6',
                'price'            => '2.00',
                'discounted_total' => '10.00',
                'exact_total'      => '10.00000000',
                'offer_id'         => 4,
                'offer_quantity'   => '6',
                'offer_price'      => '10.00',
                'offer_discount'   => '2.00',
            ],
            3 => [
                'line'             => 3,
                'quantity'         => '12',
                'price'            => '2.00',
                'discounted_total' => '20.00',
                'exact_total'      => '20.00000000',
                'offer_id'         => 5,
                'offer_quantity'   => '6',
                'offer_price'      => '10.00',
                'offer_discount'   => '4.00',
                'box_kind'         => 'olba',
            ],
        ];

        $current = get_lbp_cart_totals($cart, [], '90000');
        $legacy  = get_lbp_cart_totals($cart, [], '90000', false);

        $this->assertSame(220_000, $current['lines'][1]['line_total_lbp']);
        $this->assertSame(900_000, $current['lines'][2]['line_total_lbp']);
        $this->assertSame(1_800_000, $current['lines'][3]['line_total_lbp']);
        $this->assertSame($legacy['total'], $current['total']);
        $this->assertSame(
            array_column($legacy['lines'], 'line_total_lbp'),
            array_column($current['lines'], 'line_total_lbp'),
        );
    }

    /**
     * Keeps piece and box receipt returns at their saved rate when today's rate rises or falls.
     */
    public function testLinkedPieceAndBoxReturnsKeepTheirReceiptRate(): void
    {
        $piece = [
            1 => [
                'line'             => 1,
                'price'            => '-10.00',
                'quantity'         => '-1',
                'discounted_total' => '-10.00',
                'return_sale_id'   => 7,
                'return_line'      => 1,
                'return_lbp_rate'  => 89_500.0,
            ],
        ];
        $box = [
            1 => [
                'line'             => 1,
                'price'            => '0.45',
                'quantity'         => '-12',
                'discounted_total' => '-20.00',
                'offer_id'         => 4,
                'offer_quantity'   => '6',
                'offer_price'      => '10.00',
                'return_sale_id'   => 7,
                'return_line'      => 1,
                'return_lbp_rate'  => 89_500.0,
            ],
        ];

        foreach (['100000', '80000'] as $current_rate) {
            $this->assertSame(89_500.0, get_lbp_cart_rate($piece, $current_rate));
            $this->assertSame(-895_000, get_lbp_cart_totals($piece, [], $current_rate)['total']);
            $this->assertSame(-1_790_000, get_lbp_cart_totals($box, [], $current_rate)['total']);
        }
    }

    /**
     * Uses today's rate for a linked receipt without a saved rate and for mixed or different-source carts.
     */
    public function testCartRateFallsBackWhenReceiptRatesAreMissingOrMixed(): void
    {
        $receipt_line = [
            'quantity'         => '-1',
            'price'            => '-10.00',
            'discounted_total' => '-10.00',
            'return_sale_id'   => 7,
            'return_line'      => 1,
        ];
        $missing_rate    = [1 => $receipt_line + ['return_lbp_rate' => null]];
        $loose_line      = [2 => ['quantity' => '-1', 'price' => '10.00', 'discounted_total' => '-10.00']];
        $different_rates = [
            1 => $receipt_line + ['return_lbp_rate' => 89_500.0],
            2 => $receipt_line + ['return_lbp_rate' => 90_000.0],
        ];
        $mixed = [1 => $receipt_line + ['return_lbp_rate' => 89_500.0]] + $loose_line;

        $this->assertSame('100000', get_lbp_cart_rate($missing_rate, '100000'));
        $this->assertSame('100000', get_lbp_cart_rate($mixed, '100000'));
        $this->assertSame('100000', get_lbp_cart_rate($different_rates, '100000'));
        $this->assertSame(-1_000_000, get_lbp_cart_totals($missing_rate, [], '100000')['total']);
        $this->assertSame(-1_895_000, get_lbp_cart_totals($mixed, [], '100000')['total']);
    }

    /**
     * Converts item discounts and included or excluded TVA at the linked receipt's rate.
     */
    public function testLinkedReturnLineDiscountAndTvaUseTheReceiptRate(): void
    {
        $cart = [
            1 => [
                'line'             => 1,
                'price'            => '-10.00',
                'quantity'         => '-1',
                'discount'         => '10',
                'discount_type'    => PERCENT,
                'discounted_total' => '-9.00',
                'return_sale_id'   => 7,
                'return_line'      => 1,
                'return_lbp_rate'  => 89_500.0,
            ],
            2 => [
                'line'             => 2,
                'price'            => '-10.00',
                'quantity'         => '-1',
                'discounted_total' => '-10.00',
                'return_sale_id'   => 7,
                'return_line'      => 2,
                'return_lbp_rate'  => 89_500.0,
            ],
        ];
        $item_taxes = [
            ['line' => 1, 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED, 'item_tax_amount' => '-0.99', 'percent' => '11'],
            ['line' => 2, 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED, 'item_tax_amount' => '-1.00', 'percent' => '10'],
        ];
        $totals = get_lbp_cart_totals($cart, $item_taxes, '100000');

        $this->assertSame(-806_000, $totals['lines'][1]['line_total_lbp']);
        $this->assertSame(-985_000, $totals['lines'][2]['line_total_lbp']);
        $this->assertSame(-1_791_000, $totals['total']);
        $this->assertSame(-9.0, $totals['lines'][1]['line_total_usd']);
        $this->assertSame(-11.0, $totals['lines'][2]['line_total_usd']);
    }

    /**
     * Applies percent and fixed receipt discounts at the same saved rate as the returned lines.
     */
    public function testLinkedReturnWholeSaleDiscountUsesReceiptRateForPoundsAndDollars(): void
    {
        $cart = [
            1 => [
                'line'                             => 1,
                'quantity'                         => '-1',
                'price'                            => '-10.00',
                'discounted_total'                 => '-10.00',
                'sale_discount_share'              => '-0.50',
                'sale_discount_frozen'             => true,
                'sale_discount_original_quantity'  => '1',
                'sale_discount_original_share'     => '0.50',
                'sale_discount_return_value'       => '50000.00',
                'sale_discount_return_type'        => FIXED,
                'sale_discount_return_share_total' => '0.50',
                'sale_discount_return_saved_rate'  => '89500.0000',
                'return_sale_id'                   => 7,
                'return_line'                      => 1,
                'return_lbp_rate'                  => 89_500.0,
            ],
        ];
        $baseline = [1 => ['line_total_lbp' => -895_000]];
        $fixed    = get_sale_discount_lbp_reduction($cart, [], '100000', $baseline, -895_000);

        $this->assertSame(-50_000, $fixed['reduction']);
        $this->assertEqualsWithDelta(-50_000 / 89_500, $fixed['dollars'], 0.000001);

        $cart[1]['sale_discount_return_value'] = '10';
        $cart[1]['sale_discount_return_type']  = PERCENT;
        $percent                               = get_sale_discount_lbp_reduction($cart, [], '100000', $baseline, -895_000);

        $this->assertSame(-90_000, $percent['reduction']);
        $this->assertEqualsWithDelta(-90_000 / 89_500, $percent['dollars'], 0.000001);
    }

    /**
     * Uses discounted dollars and adds only excluded TVA to the customer unit.
     */
    public function testCartTotalsIncludeDiscountAndExcludedTaxInCustomerUnit(): void
    {
        $cart = [
            1 => ['line' => 1, 'price' => 10.0, 'quantity' => 2, 'discounted_total' => 18.0],
            2 => ['line' => 2, 'price' => 10.0, 'quantity' => 1, 'discounted_total' => 10.0],
        ];
        $item_taxes = [
            ['line' => 1, 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED, 'item_tax_amount' => 1.8],
            ['line' => 2, 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED, 'item_tax_amount' => 1.1],
        ];

        $totals = get_lbp_cart_totals($cart, $item_taxes, 90_000);

        $this->assertSame(810_000, $totals['lines'][1]['customer_unit_lbp']);
        $this->assertSame(1_620_000, $totals['lines'][1]['line_total_lbp']);
        $this->assertSame(999_000, $totals['lines'][2]['customer_unit_lbp']);
    }

    /**
     * Percentage reductions use the rounded line pounds shown on the till, not raw dollars times the rate.
     */
    public function testPercentDiscountUsesShownLinePounds(): void
    {
        $cart = [
            1 => [
                'line'                => 1,
                'price'               => '0.28',
                'quantity'            => '100',
                'discounted_total'    => '28.00',
                'sale_discount_value' => '20.1',
                'sale_discount_type'  => PERCENT,
            ],
        ];

        $totals = get_lbp_cart_totals($cart, [], '89500');

        $this->assertSame(2_500_000, $totals['lines'][1]['line_total_lbp']);
        $this->assertSame(503_000, $totals['sale_discount_reduction_lbp']);
        $this->assertSame(1_997_000, $totals['total']);
    }

    /**
     * A full fixed-LL return scales the saved LL discount to today's rate while preserving its dollar value.
     */
    public function testFixedLbpReturnScalesDiscountToCurrentRate(): void
    {
        $cart = [
            1 => [
                'line'                             => 1,
                'price'                            => '-10.00',
                'quantity'                         => '-1',
                'discounted_total'                 => '-10.00',
                'sale_discount_share'              => '-0.45',
                'sale_discount_frozen'             => true,
                'sale_discount_return_value'       => '50000.00',
                'sale_discount_return_type'        => FIXED,
                'sale_discount_return_share_total' => '0.45',
                'sale_discount_return_saved_rate'  => '100000.0000',
            ],
        ];
        $item_taxes = [[
            'line'            => 1,
            'tax_type'        => Tax_lib::TAX_TYPE_EXCLUDED,
            'item_tax_amount' => '-1.05',
            'name'            => 'VAT',
            'percent'         => '11',
        ]];

        $totals = get_lbp_cart_totals($cart, $item_taxes, '110000');

        $this->assertSame(-1_221_000, $totals['lines'][1]['line_total_lbp']);
        $this->assertSame(-55_000, $totals['sale_discount_reduction_lbp']);
        $this->assertSame(-1_166_000, $totals['total']);
    }

    public function testFixedLbpReturnRoundsToThousandPoundsWhenTheRateChanged(): void
    {
        $cart = [
            1 => [
                'line'                             => 1,
                'quantity'                         => '-1',
                'price'                            => '-10.00',
                'discounted_total'                 => '-10.00',
                'sale_discount_share'              => '-0.45',
                'sale_discount_frozen'             => true,
                'sale_discount_return_value'       => '50000.00',
                'sale_discount_return_type'        => FIXED,
                'sale_discount_return_share_total' => '0.45',
                'sale_discount_return_saved_rate'  => '89500.0000',
            ],
        ];

        $reduction = get_sale_discount_lbp_reduction($cart, [], '90000', [], -1_000_000)['reduction'];

        $this->assertSame(-50_000, $reduction);
    }

    public function testPercentReturnLeavesAnAddedLineUndiscounted(): void
    {
        $discount = ['sale_discount_return_value' => '10', 'sale_discount_return_type' => PERCENT, 'sale_discount_return_share_total' => '1.00'];
        $cart     = [
            1 => ['line' => 1, 'quantity' => '-1', 'price' => '10', 'discounted_total' => '-10', 'sale_discount_share' => '-1.00', 'sale_discount_frozen' => true] + $discount,
            2 => ['line' => 2, 'quantity' => '-1', 'price' => '5', 'discounted_total' => '-5', 'sale_discount_share' => '0.00', 'sale_discount_frozen' => false] + $discount,
        ];

        $this->assertSame(-1_400_000, get_lbp_cart_totals($cart, [], '100000')['total']);
    }

    public function testFullPercentDiscountNeverGoesBelowZeroPounds(): void
    {
        $cart = [1 => ['line' => 1, 'quantity' => '0.5', 'price' => '0.01', 'discounted_total' => '0.005', 'sale_discount_share' => '0.01', 'sale_discount_value' => '100', 'sale_discount_type' => PERCENT]];

        $this->assertSame(0, get_lbp_cart_totals($cart, [], '100000')['total']);
    }

    public function testFractionalFixedLbpReturnProratesByOriginalQuantity(): void
    {
        $cart = [
            1 => [
                'line'                             => 1,
                'quantity'                         => '-0.5',
                'discounted_total'                 => '-5.00',
                'sale_discount_share'              => '-0.06',
                'sale_discount_frozen'             => true,
                'sale_discount_original_quantity'  => '1',
                'sale_discount_original_share'     => '0.11',
                'sale_discount_return_value'       => '10000.00',
                'sale_discount_return_type'        => FIXED,
                'sale_discount_return_share_total' => '0.11',
                'sale_discount_return_saved_rate'  => '90000.0000',
            ],
        ];

        $reduction = get_sale_discount_lbp_reduction($cart, [], '90000', [], -100_000)['reduction'];

        $this->assertSame(-5_000, $reduction);
    }

    /**
     * Keeps stored dollars on unchanged input and converts new pound entries to cents.
     */
    public function testPostedPoundsPreserveStoredPricesAndConvertNewValues(): void
    {
        $this->assertSame('1.22', lbp_to_dollar_string('110000', 90_000, '1.22'));
        $this->assertSame('1.22', lbp_to_dollar_string('110000', 90_000));
        $this->assertSame('0.28', lbp_to_dollar_string('25000', 90_000));

        $cost_shown = round_lbp_to_thousand(1.23 * 90_000);

        $this->assertSame(111_000, $cost_shown);
        $this->assertSame('1.23', lbp_to_dollar_string('111000', 90_000, '1.23', true));
        $this->assertSame('1.23', lbp_to_dollar_string('110700', 90_000, '1.23', false));
        $this->assertSame('110000', format_lbp_input(110_000));
    }

    /**
     * Converts receiving LL prices with the sales helper and rounds line values like the till.
     */
    public function testReceivingLbpPriceConvertsToDollarUnitPriceAndRoundedLineTotal(): void
    {
        $price  = lbp_to_dollar_string('425000', 89_500);
        $totals = get_receiving_lbp_totals([
            1 => ['price' => $price, 'quantity' => 5, 'receiving_quantity' => 1, 'total' => '23.75'],
        ], 89_500);

        $this->assertSame('4.75', $price);
        $this->assertSame(425_000, $totals['lines'][1]['price_lbp']);
        $this->assertSame(2_125_000, $totals['lines'][1]['total_lbp']);
        $this->assertSame(2_125_000, $totals['total']);

        $screen_unit_price = lbp_to_dollar_string('85000', 89_500);
        $screen_totals     = get_receiving_lbp_totals([
            1 => ['price' => $screen_unit_price, 'quantity' => 5, 'receiving_quantity' => 1, 'total' => '4.75'],
        ], 89_500);

        $this->assertSame('0.95', $screen_unit_price);
        $this->assertSame(425_000, $screen_totals['total']);
    }

    /**
     * Calculates LL totals in the selected receiving currency and preserves legacy calculations without it.
     */
    public function testReceivingCurrencyTotalsUseTypedLbpAndDollarLines(): void
    {
        $free_units = get_receiving_lbp_totals([
            1 => [
                'price'    => '1.11', 'quantity' => 12, 'free_quantity' => 2, 'receiving_quantity' => 1,
                'discount' => 0, 'discount_type' => FIXED, 'vat_rate' => 0, 'net' => '10.00', 'vat' => '0.00', 'total' => '10.00',
            ],
        ], 90_000, 'LBP');
        $taxed_lbp = get_receiving_lbp_totals([
            1 => [
                'price'    => '0.56', 'quantity' => 12, 'free_quantity' => 0, 'receiving_quantity' => 1,
                'discount' => 0, 'discount_type' => FIXED, 'vat_rate' => 11, 'net' => '6.72', 'vat' => '0.74', 'total' => '7.46',
            ],
        ], 90_000, 'LBP');
        $dollar = get_receiving_lbp_totals([
            1 => [
                'price'    => '10.00', 'quantity' => 12, 'free_quantity' => 2, 'receiving_quantity' => 1,
                'discount' => 0, 'discount_type' => FIXED, 'vat_rate' => 11, 'net' => '100.00', 'vat' => '11.00', 'total' => '111.00',
            ],
        ], 90_000, 'USD');

        $this->assertSame(1_000_000, $free_units['total']);
        $this->assertSame(600_000, $taxed_lbp['subtotal']);
        $this->assertSame(66_000, $taxed_lbp['vat']);
        $this->assertSame(666_000, $taxed_lbp['total']);
        $this->assertSame(9_990_000, $dollar['total']);
        $this->assertSame(9_000_000, $dollar['subtotal']);
        $this->assertSame(990_000, $dollar['vat']);
    }

    /**
     * Keeps a 10,000 LL fixed discount at $0.11 after thousand-pound display rounding.
     */
    public function testPostedPoundsPreserveAStoredPriceThatWouldDriftAtRate89500(): void
    {
        $this->assertSame(90_000, round_lbp_to_thousand(1.00 * 89_500));
        $this->assertSame('1.01', lbp_to_dollar_string('90000', 89_500));
        $this->assertSame('1.00', lbp_to_dollar_string('90000', 89_500, '1.00'));
    }

    /**
     * Converts fixed discounts entered in Lebanese pounds and preserves an unchanged displayed value.
     */
    public function testFixedDiscountLbpConversionUsesCurrencyDecimalsAndPreservesStoredValue(): void
    {
        $stored_discount = lbp_to_dollar_string('10000', '89500', null, false, 2);
        $shown_lbp       = round_lbp_to_thousand((float) $stored_discount * 89_500);

        $this->assertSame('0.11', $stored_discount);
        $this->assertSame(10_000, $shown_lbp);
        $this->assertSame('10000', format_lbp_input($shown_lbp));
        $this->assertSame('0.11', lbp_to_dollar_string((string) $shown_lbp, '89500', $stored_discount, false, 2, $shown_lbp));
    }

    /**
     * Confirms plain pound digits parse under the English and Lebanese number locales.
     */
    public function testPlainIntegerPoundsParseInEnglishAndArabicLocales(): void
    {
        $settings = config(OSPOS::class)->settings;

        foreach (['en_US', 'ar_LB'] as $locale) {
            config(OSPOS::class)->settings['number_locale'] = $locale;
            $this->assertSame(110_000.0, parse_decimals('110000'));
        }

        config(OSPOS::class)->settings = $settings;
    }

    /**
     * Calculates pound change from the rounded LBP sale total.
     */
    public function testChangeFiguresUseTheRoundedLbpSaleTotal(): void
    {
        $sale_total_lbp = 380_000;
        $change_lbp     = 400_000 - $sale_total_lbp;
        $change_dollars = $change_lbp / 90_000;

        $this->assertSame(20_000, $change_lbp);
        $this->assertSame(0.22, round($change_dollars, 2));
        $this->assertSame(70_000, 5 * 90_000 - $sale_total_lbp);
        $this->assertSame(0.78, round(5 - 4.22, 2));
    }

    /**
     * Confirms the conversion helper only reads settings and leaves the sale data untouched.
     */
    public function testConversionDoesNotWriteStoredValues(): void
    {
        $before = config(OSPOS::class)->settings;

        to_lbp('45.70');

        $this->assertSame($before, config(OSPOS::class)->settings);
    }

    /**
     * Translates the internal exemption reasons and leaves a shop tax name alone.
     */
    public function testTaxGroupLabelTranslatesExemptionReasonsOnly(): void
    {
        $this->assertSame(lang('Items.tax_reason_exempt'), format_tax_group_label('exempt'));
        $this->assertSame(lang('Items.tax_reason_zero_rated'), format_tax_group_label('zero-rated'));
        $this->assertSame('VAT', format_tax_group_label('VAT'));
        $this->assertSame('', format_tax_group_label(null));
    }

    /**
     * Resolves exemption labels in English and Lebanese Arabic.
     */
    public function testTaxGroupLabelsResolveInEnglishAndLebaneseArabic(): void
    {
        $language = service('language');
        $request  = service('request');

        $labels = [
            'en'    => ['Exempt', 'Zero-rated'],
            'ar-LB' => ['معفى', 'معدل صفري'],
        ];

        foreach ($labels as $locale => [$exempt, $zeroRated]) {
            $request->setLocale($locale);
            $language->setLocale($locale);

            $this->assertSame($exempt, format_tax_group_label('exempt'));
            $this->assertSame($zeroRated, format_tax_group_label('zero-rated'));
        }
    }

    /**
     * Keeps every tax-group label in the register and both receipts translated.
     */
    public function testEveryTaxGroupLabelGoesThroughTheHelper(): void
    {
        $views = [
            'Views/sales/register.php',
            'Views/sales/receipt_default.php',
            'Views/sales/receipt_short.php',
        ];

        foreach ($views as $view) {
            $source = file_get_contents(APPPATH . $view);

            $this->assertIsString($source);

            $raw     = substr_count($source, '$tax[\'tax_group\']');
            $wrapped = substr_count($source, 'format_tax_group_label($tax[\'tax_group\'])');

            $this->assertSame($raw, $wrapped, $view . ' uses a tax group name without the translating helper.');
        }
    }

    /**
     * Uses the cart marker for both taxed and untaxed receipt lines.
     */
    public function testReceiptTaxMarkerUsesExistingCartFlag(): void
    {
        $this->assertSame('*', format_receipt_tax_marker('T'));
        $this->assertSame('*', format_receipt_tax_marker('ض'));
        $this->assertSame('', format_receipt_tax_marker(' '));
        $this->assertSame('', format_receipt_tax_marker(null));
    }

    /**
     * Keeps the dollar and pound totals paired in both receipt templates.
     */
    public function testBothReceiptTemplatesUseTheSameDisplayTotal(): void
    {
        foreach (['receipt_default.php', 'receipt_short.php'] as $template) {
            $source = file_get_contents(APPPATH . 'Views/sales/' . $template);

            $this->assertIsString($source);
            $this->assertStringContainsString('format_receipt_tax_marker', $source);
            $this->assertStringContainsString('format_lbp($lbp_total)', $source);
            $this->assertStringContainsString("lang('Sales.total_to_pay')", $source);
        }
    }

    /**
     * Keeps the register change helper read-only, with both change figures based on the rounded LBP total (#449).
     */
    public function testRegisterChangeHelperUsesRoundedLbpTotalWithoutWriting(): void
    {
        $source = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertIsString($source);
        $this->assertStringContainsString('id="change_helper_amount"', $source);
        $this->assertStringContainsString('const tenderedPounds = isPoundTender ? amount : Math.round(amount * rate);', $source);
        $this->assertStringContainsString('const changePounds = tenderedPounds - changeHelperPoundsTotal;', $source);
        $this->assertStringContainsString('const changeDollars = changePounds / rate;', $source);
        $this->assertStringContainsString('if (!Number.isFinite(rate) || rate <= 0)', $source);

        $helper_start = strpos($source, 'function updateChangeHelper');
        $helper_end   = strpos($source, '// Add Keyboard Shortcuts', $helper_start);
        $helper_code  = substr($source, $helper_start, $helper_end - $helper_start);

        $this->assertStringContainsString("$('#change_helper_dollars').text(formatChangeDollars(0));", $helper_code);
        $this->assertStringContainsString("$('#change_helper_pounds').text(formatChangePounds(0));", $helper_code);
        $this->assertStringNotContainsString('$.post', $helper_code);
        $this->assertStringNotContainsString('add_payment_form', $helper_code);
    }

    /**
     * Exposes the current LBP sale total, and no dollar total, on the fragment read by scan updates.
     */
    public function testRegisterChangeHelperTotalUsesOverallSaleAttribute(): void
    {
        $source = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertIsString($source);
        $this->assertStringContainsString('data-change-helper-pounds-total="<?= esc((string) $lbp_total, \'attr\') ?>"', $source);
        $this->assertStringContainsString("\$sale.attr('data-change-helper-pounds-total')", $source);
        $this->assertStringContainsString('data-change-helper-rate="<?= esc((string) (float) $lbp_rate, \'attr\') ?>"', $source);
        $this->assertStringContainsString("changeHelperRate = Number(\$sale.attr('data-change-helper-rate'));", $source);
        $this->assertStringContainsString('const rate = changeHelperRate;', $source);
        $this->assertStringContainsString('!Number.isFinite(responsePoundsTotal)', $source);
        $this->assertStringContainsString("const changeHelperAmount = \$('#change_helper_amount').val();", $source);
        $this->assertStringContainsString("\$('#change_helper_amount').val(changeHelperAmount);", $source);
        $this->assertStringNotContainsString('changeHelperTotal', $source);
    }

    /**
     * Keeps the exchange rate outside stored, report, and drawer calculations.
     */
    public function testExchangeRateIsUsedOnlyByDisplayCode(): void
    {
        $helper_source   = file_get_contents(APPPATH . 'Helpers/currency_helper.php');
        $register_source = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertIsString($helper_source);
        $this->assertIsString($register_source);
        $this->assertStringNotContainsString('insert(', $helper_source);
        $this->assertStringNotContainsString('update(', $helper_source);
        $this->assertStringNotContainsString('delete(', $helper_source);
        $change_start   = strpos($register_source, 'id="change_helper"');
        $payment_start  = strpos($register_source, 'id="payment_details"');
        $change_section = substr($register_source, $change_start, $payment_start - $change_start);

        $this->assertStringNotContainsString('amount_tendered', $change_section);
    }

    /**
     * Keeps receipt, register, and report dollar totals on the existing cent formatter.
     */
    public function testDollarTotalsUseTheSameSourceAcrossScreensAndReports(): void
    {
        foreach (['receipt_default.php', 'receipt_short.php', 'register.php'] as $template) {
            $source = file_get_contents(APPPATH . 'Views/sales/' . $template);

            $this->assertIsString($source);
            $this->assertStringContainsString('to_currency($total)', $source);
        }

        $reports = file_get_contents(APPPATH . 'Controllers/Reports.php');

        $this->assertIsString($reports);
        $this->assertStringContainsString("'total'     => to_currency(\$row['total'])", $reports);
    }

    /**
     * Confirms pound display code is absent from reports and drawer calculations.
     */
    public function testReportsAndDrawerCalculationsDoNotReadTheExchangeRate(): void
    {
        $paths = array_merge(
            glob(APPPATH . 'Models/Reports/*.php') ?: [],
            [
                APPPATH . 'Controllers/Reports.php',
                APPPATH . 'Controllers/Cashups.php',
                APPPATH . 'Models/Cashup.php',
            ],
        );

        foreach ($paths as $path) {
            $source = file_get_contents($path);

            $this->assertIsString($source);
            $this->assertStringNotContainsString('lbp_exchange_rate', $source, $path);
            $this->assertStringNotContainsString('to_lbp(', $source, $path);
        }

        $tabular = file_get_contents(APPPATH . 'Helpers/tabular_helper.php');

        $this->assertIsString($tabular);
        $this->assertStringNotContainsString('to_lbp(', $tabular);
        $this->assertSame(1, substr_count($tabular, 'lbp_exchange_rate'), 'Only the Items list row may read the exchange rate.');

        $item_row_start = strpos($tabular, 'function get_item_data_row(');
        $item_row_end   = strpos($tabular, "\nfunction ", $item_row_start + 1);
        $rate_position  = strpos($tabular, 'lbp_exchange_rate');

        $this->assertIsInt($item_row_start);
        $this->assertTrue($rate_position > $item_row_start && $rate_position < $item_row_end, 'The exchange rate is read outside get_item_data_row().');
    }

    /**
     * An old held return with a loose line still gives back the receipt's fixed LL discount in the pounds of the receipt.
     */
    public function testMixedHeldReturnKeepsTheFixedDiscountAtTheReceiptRate(): void
    {
        $line = ['line' => 1, 'quantity' => '-1', 'price' => '10', 'discounted_total' => '-10'];
        $cart = [
            1 => $line + [
                'return_sale_id'                   => 5,
                'return_line'                      => 1,
                'return_lbp_rate'                  => 89_500.0,
                'sale_discount_frozen'             => true,
                'sale_discount_original_quantity'  => '1',
                'sale_discount_original_share'     => '0.50',
                'sale_discount_return_value'       => '45000.00',
                'sale_discount_return_type'        => FIXED,
                'sale_discount_return_share_total' => '0.50',
                'sale_discount_return_saved_rate'  => '89500.0000',
            ],
            2 => array_merge($line, ['line' => 2]),
        ];

        // -(895,000 - 45,000) for the receipt line and -1,000,000 for the loose line.
        $totals = get_lbp_cart_totals($cart, [], '100000');
        $this->assertSame(-45000, $totals['sale_discount_reduction_lbp']);
        $this->assertSame(-1_850_000, $totals['total']);
    }

    /**
     * The last part of a return keeps the line amounts of its first print, whether it was saved with rounded pounds or before.
     */
    public function testSavedLastPartOfAReturnKeepsItsLineAmounts(): void
    {
        $line = [
            'line'             => 1,
            'quantity'         => '-0.130',
            'price'            => '0.55',
            'discounted_total' => '-0.0715',
            'exact_total'      => '-0.07150000',
        ];

        // 0.55 x 90,000 = 49,500, so 50,000 LL per kilo; x 0.130 = 6,500, rounded to 7,000. The last part held 5,000.
        $this->assertSame(-7000, get_saved_sale_lbp_totals([1 => $line], [], '90000', -5000)['lines'][1]['line_total_lbp']);
        // A return saved before the rounding shows the unrounded 6,500, for a full match and for a last part of 5,495.
        $this->assertSame(-6500, get_saved_sale_lbp_totals([1 => $line], [], '90000', -6500)['lines'][1]['line_total_lbp']);
        $this->assertSame(-6500, get_saved_sale_lbp_totals([1 => $line], [], '90000', -5495)['lines'][1]['line_total_lbp']);
    }
}
