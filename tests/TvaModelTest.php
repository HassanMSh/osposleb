<?php

namespace Tests;

use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Appconfig;
use App\Models\Customer;
use App\Models\Enums\Rounding_mode;
use App\Models\Item;
use App\Models\Item_taxes;
use App\Models\Sale;
use App\Models\Tax;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * Covers part A of the TVA phase: resolution and rounding rules.
 *
 * @internal
 */
final class TvaModelTest extends CIUnitTestCase
{
    /**
     * Sets stable currency settings for the tax-library unit tests.
     */
    protected function setUp(): void
    {
        parent::setUp();

        bcscale(8);
    }

    /**
     * An inheriting item uses the current global rate and name.
     */
    public function testInheritingItemUsesTheGlobalRateAndName(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11'],
            [1 => ['taxable' => 1]],
        );
        $cart = [$this->makeCartLine(1, 100)];

        $tax = $this->firstTax($taxLib->get_taxes($cart));

        $this->assertSame('VAT', $tax['tax_group']);
        $this->assertSame('11', $tax['tax_rate']);
        $this->assertSame(11.0, $tax['sale_tax_amount']);
    }

    /**
     * A rate saved through app configuration is used by the next calculation.
     */
    public function testInheritingItemUsesTheChangedGlobalRateSavedInSettings(): void
    {
        try {
            $database = Database::connect();
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $appconfig             = model(Appconfig::class);
        $had_rate              = $appconfig->exists('default_tax_1_rate');
        $original_rate         = $appconfig->get_value('default_tax_1_rate');
        $had_tax_included      = $appconfig->exists('tax_included');
        $original_tax_included = $appconfig->get_value('tax_included');
        $item_info             = [1 => ['taxable' => 1]];
        $cart                  = [$this->makeCartLine(1, 100)];

        try {
            $this->assertTrue($appconfig->save(['tax_included' => false]));
            $this->assertTrue($appconfig->save(['default_tax_1_rate' => '11']));
            $firstTaxLib = $this->makeTaxLibrary([], $item_info, [], [], true);

            $this->assertSame(11.0, $this->firstTax($firstTaxLib->get_taxes($cart))['sale_tax_amount']);

            $this->assertTrue($appconfig->save(['default_tax_1_rate' => '12']));
            $nextTaxLib = $this->makeTaxLibrary([], $item_info, [], [], true);

            $this->assertSame(12.0, $this->firstTax($nextTaxLib->get_taxes($cart))['sale_tax_amount']);
        } finally {
            if ($had_rate) {
                $appconfig->save(['default_tax_1_rate' => $original_rate]);
            } else {
                $appconfig->delete('default_tax_1_rate');
                config(OSPOS::class)->update_settings();
            }

            if ($had_tax_included) {
                $appconfig->save(['tax_included' => $original_tax_included]);
            } else {
                $appconfig->delete('tax_included');
                config(OSPOS::class)->update_settings();
            }
        }
    }

    /**
     * An item with stored rates ignores the global rate.
     */
    public function testOwnItemRateOverridesTheGlobalRate(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11'],
            [1 => ['taxable' => 1]],
            [1 => [['name' => 'Own TVA', 'percent' => '5']]],
        );
        $cart = [$this->makeCartLine(1, 100)];

        $tax = $this->firstTax($taxLib->get_taxes($cart));

        $this->assertSame('5', $tax['tax_rate']);
        $this->assertSame(5.0, $tax['sale_tax_amount']);
    }

    /**
     * A switched-off item records its reason and carries no TVA.
     */
    public function testUntaxedItemIsRecordedAsExemptWithoutTva(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11'],
            [1 => ['taxable' => 0, 'tax_exemption_reason' => 'exempt']],
        );
        $cart = [$this->makeCartLine(1, 100)];

        $details = $taxLib->get_taxes($cart);
        $tax     = $this->firstTax($details);

        $this->assertSame('exempt', $tax['name']);
        $this->assertSame(0.0, $tax['sale_tax_amount']);
        $this->assertSame('exempt', $details[1][0]['name']);
        $this->assertSame(lang('Sales.nontaxed_ind'), $cart[0]['taxed_flag']);
    }

    /**
     * A tax-inclusive price splits into the expected net and TVA amounts.
     */
    public function testTaxInclusiveLineMath(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => true],
            [1 => ['taxable' => 1]],
        );
        $cart = [$this->makeCartLine(1, 111)];

        $tax = $this->firstTax($taxLib->get_taxes($cart));

        $this->assertSame(111.0, (float) $tax['sale_tax_basis']);
        $this->assertSame(11.0, (float) $tax['sale_tax_amount']);
        $this->assertSame(100.0, (float) $tax['sale_tax_basis'] - (float) $tax['sale_tax_amount']);
    }

    /**
     * Keeps the included price unchanged while rounding $50.00 to $4.95 and $1.16 to $0.11 at 11% with the app BC scale.
     */
    public function testIncludedVatUsesFullPrecisionWithApplicationBcscale(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(
                ['default_tax_1_rate' => '11', 'tax_included' => true],
                [1 => ['taxable' => 1]],
            );
            $cart = [$this->makeCartLine(1, 50.00)];

            $fiftyTax = $this->firstTax($taxLib->get_taxes($cart));
            $this->assertSame(4.95, (float) $fiftyTax['sale_tax_amount']);
            $this->assertSame('50.00', $cart[0]['price']);
            $this->assertSame('50.00', $cart[0]['discounted_total']);

            $cart      = [$this->makeCartLine(1, 1.16)];
            $oneSixTax = $this->firstTax($taxLib->get_taxes($cart));
            $this->assertSame(0.11, (float) $oneSixTax['sale_tax_amount']);
            $this->assertSame('1.16', $cart[0]['price']);
            $this->assertSame('1.16', $cart[0]['discounted_total']);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Matches the integer half-up rule for every cent from $0.01 through $200.00 at four included TVA rates.
     */
    public function testIncludedVatMatchesIntegerRuleAcrossRatesAndCents(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(['tax_included' => true]);
            // A mock would keep a record of all 80,000 calls and use up the memory.
            $this->writePrivateProperty($taxLib, 'sale_lib', new class () extends Sale_lib {
                public function __construct()
                {
                }

                public function get_item_total(string $quantity, string $price, string $discount, int $discount_type, bool $include_discount = false, ?int $scale = null): string
                {
                    return bcmul($quantity, $price, $scale);
                }
            });
            $wrong = [];
            $rates = [
                ['text' => '11', 'numerator' => 11, 'denominator' => 1],
                ['text' => '5', 'numerator' => 5, 'denominator' => 1],
                ['text' => '8.875', 'numerator' => 8875, 'denominator' => 1000],
                ['text' => '16', 'numerator' => 16, 'denominator' => 1],
            ];

            foreach ($rates as $rate) {
                for ($cents = 1; $cents <= 20000; $cents++) {
                    $price   = sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
                    $actual  = $taxLib->get_included_tax('1.000', $price, '0.00', PERCENT, $rate['text'], 2, Rounding_mode::HALF_UP);
                    $rounded = number_format(round((float) $actual, 2, PHP_ROUND_HALF_UP), 2, '.', '');
                    if ($rounded !== $this->expectedIncludedTax($cents, $rate['numerator'], $rate['denominator'])) {
                        $wrong[] = $price . ' at ' . $rate['text'] . '% gave ' . $rounded;
                    }
                }
            }
            $this->assertSame([], $wrong);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Accumulates included TVA once per rate, including mixed rates and an exempt line.
     */
    public function testIncludedVatRoundsTheRateGroupOnceAndKeepsRatesSeparate(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(
                ['default_tax_1_rate' => '11', 'tax_included' => true],
                [
                    1 => ['taxable' => 1],
                    2 => ['taxable' => 1],
                    3 => ['taxable' => 0, 'tax_exemption_reason' => 'exempt'],
                ],
                [2 => [['name' => 'Reduced TVA', 'percent' => '5']]],
            );
            $twoLines = [$this->makeCartLine(1, 50.00, 1), $this->makeCartLine(1, 50.00, 2)];
            $grouped  = $this->firstTax($taxLib->get_taxes($twoLines));
            $this->assertSame(9.91, (float) $grouped['sale_tax_amount']);
            $this->assertSame('100.00', number_format(array_sum(array_map(static fn (array $line): float => (float) $line['price'], $twoLines)), 2, '.', ''));

            $fiveQuantity = [$this->makeCartLine(1, 50.00, 1, 5)];
            $this->assertSame(24.77, (float) $this->firstTax($taxLib->get_taxes($fiveQuantity))['sale_tax_amount']);

            $mixed = [
                $this->makeCartLine(1, 50.00, 1),
                $this->makeCartLine(2, 50.00, 2),
                $this->makeCartLine(3, 50.00, 3),
            ];
            $details = $taxLib->get_taxes($mixed);
            $this->assertSame(4.95, (float) $this->findTaxGroup($details[0], 'VAT')['sale_tax_amount']);
            $this->assertSame(2.38, (float) $this->findTaxGroup($details[0], 'Reduced TVA')['sale_tax_amount']);
            $this->assertSame('exempt', $details[1][2]['name']);
            $this->assertSame(0.0, (float) $details[1][2]['item_tax_amount']);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Splits the TVA of three $0.69 lines into saved line amounts that add up to 0.2051, because 2.07 x 11 / 111 is 0.205135 and rounds to $0.21.
     */
    public function testSavedLineVatRoundsToTheReceiptVat(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(['default_tax_1_rate' => '11', 'tax_included' => true], [1 => ['taxable' => 1]]);
            $cart   = [$this->makeCartLine(1, 0.69, 1), $this->makeCartLine(1, 0.69, 2), $this->makeCartLine(1, 0.69, 3)];

            $details = $taxLib->get_taxes($cart);
            $this->assertSame(['0.0683', '0.0684', '0.0684'], array_column($details[1], 'item_tax_amount'));
            $this->assertSame(0.21, (float) $this->firstTax($details)['sale_tax_amount']);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Treats a default rate of 11 and an item rate of 11.0000 as one rate, so 1.06 x 11 / 111 = 0.105045 leaves nothing for the free last line.
     */
    public function testSavedLineVatJoinsTheSameRateWrittenInTwoWays(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(
                ['default_tax_1_rate' => '11', 'tax_included' => true],
                [1 => ['taxable' => 1], 2 => ['taxable' => 1]],
                [2 => [['name' => 'VAT', 'percent' => '11.0000']]],
            );
            $cart = [$this->makeCartLine(1, 0.01, 1), $this->makeCartLine(2, 1.05, 2), $this->makeCartLine(1, 0.00, 3)];

            $details = $taxLib->get_taxes($cart);
            $this->assertSame(['0.0009', '0.1041', '0.0000'], array_column($details[1], 'item_tax_amount'));
            $this->assertSame(0.11, (float) $this->firstTax($details)['sale_tax_amount']);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Keeps ten small weighed lines at $0.04, because 0.45409 x 11 / 111 is 0.0449999 and must not grow to half a cent while it is added up.
     */
    public function testManyWeighedLinesDoNotAddUpToAnotherCent(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(['default_tax_1_rate' => '11', 'tax_included' => true], [1 => ['taxable' => 1]]);
            $cart   = [];

            for ($line = 1; $line <= 9; $line++) {
                $cart[] = ['quantity' => '0.150'] + $this->makeCartLine(1, 0.29, $line);
            }
            $cart[] = ['quantity' => '0.569'] + $this->makeCartLine(1, 0.11, 10);

            $this->assertSame(0.04, (float) $this->firstTax($taxLib->get_taxes($cart))['sale_tax_amount']);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Applies item discounts, a whole-sale share, and decimal quantity before included TVA is split from the line net.
     */
    public function testIncludedVatUsesDiscountedSharedAndDecimalQuantityNets(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib          = $this->makeTaxLibrary(['tax_included' => true]);
            $discountedNet   = $taxLib->get_included_tax('1.000', '100.00', '10.00', PERCENT, '11', 2, Rounding_mode::HALF_UP, '5.00');
            $decimalQuantity = $taxLib->get_included_tax('1.250', '10.00', '0.00', PERCENT, '11', 2, Rounding_mode::HALF_UP);

            $this->assertSame('8.42', number_format(round((float) $discountedNet, 2, PHP_ROUND_HALF_UP), 2, '.', ''));
            $this->assertSame($this->expectedIncludedTax(8500, 11, 1), number_format(round((float) $discountedNet, 2, PHP_ROUND_HALF_UP), 2, '.', ''));
            $this->assertSame('1.24', number_format(round((float) $decimalQuantity, 2, PHP_ROUND_HALF_UP), 2, '.', ''));
            $this->assertSame($this->expectedIncludedTax(1250, 11, 1), number_format(round((float) $decimalQuantity, 2, PHP_ROUND_HALF_UP), 2, '.', ''));
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Keeps added TVA on top of the original $50.00 and $1.16 prices at $5.50 and $0.13.
     */
    public function testAddedVatKeepsOriginalPricesAndExpectedAmounts(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(
                ['default_tax_1_rate' => '11', 'tax_included' => false],
                [1 => ['taxable' => 1]],
            );
            $fifty  = [$this->makeCartLine(1, 50.00)];
            $oneSix = [$this->makeCartLine(1, 1.16)];

            $fiftyTax  = $this->firstTax($taxLib->get_taxes($fifty));
            $oneSixTax = $this->firstTax($taxLib->get_taxes($oneSix));
            $this->assertSame(5.50, (float) $fiftyTax['sale_tax_amount']);
            $this->assertSame(0.13, (float) $oneSixTax['sale_tax_amount']);
            $this->assertSame('50.00', $fifty[0]['price']);
            $this->assertSame('1.16', $oneSix[0]['price']);
            $this->assertSame('55.50', number_format((float) $fifty[0]['price'] + (float) $fiftyTax['sale_tax_amount'], 2, '.', ''));
            $this->assertSame('1.29', number_format((float) $oneSix[0]['price'] + (float) $oneSixTax['sale_tax_amount'], 2, '.', ''));
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Rounds four destination-based included lines of $0.24 once to $0.10, because 0.96 x 11 / 111 is 0.095135.
     */
    public function testDestinationIncludedVatAccumulationKeepsItsScale(): void
    {
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = ['currency_decimals' => '2', 'tax_decimals' => '2'];
        Factories::injectMock('config', OSPOS::class, $ospos);

        $previousScale = bcscale();
        bcscale(4);

        try {
            $taxLib = $this->makeTaxLibrary(
                ['use_destination_based_tax' => true, 'default_tax_code' => 1, 'tax_included' => true],
            );
            $tax = $this->createMock(Tax::class);
            $tax->method('get_taxes')->willReturn([[
                'cascade_sequence'     => 0,
                'rate_jurisdiction_id' => null,
                'rate_tax_category_id' => null,
                'tax_group'            => 'TVA',
                'tax_group_sequence'   => 1,
                'tax_rate'             => '11',
                'tax_rounding_code'    => Rounding_mode::HALF_UP,
                'tax_type'             => Tax_lib::TAX_TYPE_INCLUDED,
            ]]);
            $this->writePrivateProperty($taxLib, 'tax', $tax);

            $taxes     = [];
            $itemTaxes = [];

            foreach ([1, 2, 3, 4] as $line) {
                $item                    = $this->makeCartLine(1, 0.24, $line);
                $item['tax_category_id'] = 1;
                $taxLib->apply_destination_tax($item, '', '', 0, 'sale', -1, $taxes, $itemTaxes, $line);
            }
            $taxLib->round_taxes($taxes, 2);
            $this->assertSame(0.10, (float) array_values($taxes)[0]['sale_tax_amount']);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Applies a whole-sale share before excluded and included TVA are calculated.
     */
    public function testWholeSaleShareLowersExcludedAndIncludedTaxBases(): void
    {
        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $excluded = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => false],
            [1 => ['taxable' => 1]],
        );
        $excluded_cart = [$this->makeCartLine(1, 100, 1, 1, 0, '10.00')];
        $excluded_tax  = $this->firstTax($excluded->get_taxes($excluded_cart));

        $this->assertSame(90.0, (float) $excluded_tax['sale_tax_basis']);
        $this->assertSame(9.9, (float) $excluded_tax['sale_tax_amount']);

        $included = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => true],
            [1 => ['taxable' => 1]],
        );
        $included_cart = [$this->makeCartLine(1, 111, 1, 1, 0, '11.00')];
        $included_tax  = $this->firstTax($included->get_taxes($included_cart));

        $this->assertSame(100.0, (float) $included_tax['sale_tax_basis']);
        $this->assertSame(9.91, (float) $included_tax['sale_tax_amount']);
    }

    /**
     * Applies each proportional share to the tax base for its own taxable or exempt line.
     */
    public function testWholeSaleShareKeepsMixedTaxAndExemptLinesSeparate(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => false],
            [1 => ['taxable' => 1], 2 => ['taxable' => 0, 'tax_exemption_reason' => 'exempt']],
        );
        $cart = [
            $this->makeCartLine(1, 100, 1, 1, 0, '10.00'),
            $this->makeCartLine(2, 50, 2, 1, 0, '5.00'),
        ];

        $details       = $taxLib->get_taxes($cart);
        $taxes_by_line = array_column($details[1], null, 'line');

        $this->assertSame(9.9, (float) $taxes_by_line[1]['item_tax_amount']);
        $this->assertSame(0.0, (float) $taxes_by_line[2]['item_tax_amount']);
        $this->assertSame('exempt', $taxes_by_line[2]['name']);
    }

    /**
     * Applies a whole-sale share in the destination-based tax path too.
     */
    public function testDestinationTaxUsesTheDiscountedLineBase(): void
    {
        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'use_destination_based_tax' => true, 'default_tax_code' => 1],
            [1 => ['taxable' => 1]],
        );
        $tax = $this->createMock(Tax::class);
        $tax->method('get_taxes')->willReturn([[
            'cascade_sequence'     => 0,
            'rate_jurisdiction_id' => null,
            'rate_tax_category_id' => null,
            'tax_group'            => 'VAT',
            'tax_group_sequence'   => 1,
            'tax_rate'             => '11',
            'tax_rounding_code'    => Rounding_mode::HALF_UP,
            'tax_type'             => Tax_lib::TAX_TYPE_EXCLUDED,
        ]]);
        $this->writePrivateProperty($taxLib, 'tax', $tax);

        $item                    = $this->makeCartLine(1, 100, 1, 1, 0, '10.00');
        $item['tax_category_id'] = 1;
        $taxes                   = [];
        $item_taxes              = [];
        $taxLib->apply_destination_tax($item, '', '', 0, 'sale', -1, $taxes, $item_taxes, 1);

        $this->assertSame(90.0, (float) array_values($taxes)[0]['sale_tax_basis']);
        $this->assertSame(9.9, (float) array_values($taxes)[0]['sale_tax_amount']);
        $this->assertSame(9.9, (float) $item_taxes[0]['item_tax_amount']);
    }

    /**
     * The ADR 0005 basket keeps its total, pound display, TVA, and exempt line.
     */
    public function testAdrBasketKeepsTotalsAndExemptLine(): void
    {
        helper('currency');

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = ['lbp_exchange_rate' => '89500'];
        Factories::injectMock('config', OSPOS::class, $ospos);

        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => true],
            [
                1 => ['taxable' => 1],
                2 => ['taxable' => 1],
                3 => ['taxable' => 0, 'tax_exemption_reason' => 'exempt'],
                4 => ['taxable' => 1],
            ],
        );
        $cart = [
            $this->makeCartLine(1, 1.10, 1, 2),
            $this->makeCartLine(2, 2.50, 2),
            $this->makeCartLine(3, 1.00, 3),
            $this->makeCartLine(4, 40.00, 4),
        ];

        $details = $taxLib->get_taxes($cart);
        $taxes   = array_values($details[0]);
        $total   = 2 * 1.10 + 2.50 + 1.00 + 40.00;
        $tax     = $this->findTaxGroup($taxes, 'VAT');
        $exempt  = $this->findTaxGroup($taxes, 'exempt');

        $this->assertSame(45.70, round($total, 2));
        $this->assertSame(4_090_000, get_lbp_cart_totals($cart, $details[1], 89_500)['total']);
        $this->assertSame(4.43, (float) $tax['sale_tax_amount']);
        $this->assertSame(0.0, (float) $exempt['sale_tax_amount']);
        $this->assertSame('0', $exempt['tax_rate']);
    }

    /**
     * Full-precision inclusive lines are rounded once after aggregation.
     */
    public function testAdrRoundingCaseProducesFourteenPointEightyFive(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => true],
            [1 => ['taxable' => 1]],
        );
        $cart = [];

        for ($line = 1; $line <= 14; $line++) {
            $cart[] = $this->makeCartLine(1, 10.70, $line);
        }

        $tax = $this->firstTax($taxLib->get_taxes($cart));

        $this->assertSame(149.80, (float) $tax['sale_tax_basis']);
        $this->assertSame(14.85, (float) $tax['sale_tax_amount']);
    }

    /**
     * Historical tax rows remain stable after a global rate change.
     */
    public function testHistoricalSaleUsesItsStoredTvaAfterRateChange(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '20', 'tax_included' => true],
            [1 => ['taxable' => 1]],
            [1 => [['name' => 'VAT', 'percent' => '25']]],
            [1 => [['name' => 'VAT', 'percent' => '11']]],
        );
        $cart = [$this->makeCartLine(1, 111)];

        $tax = $this->firstTax($taxLib->get_taxes($cart, 42));

        $this->assertSame('11', $tax['tax_rate']);
        $this->assertSame(11.0, (float) $tax['sale_tax_amount']);
    }

    /**
     * Returns, voids, and discounts reuse the original sale's TVA rate.
     */
    public function testReturnsVoidsAndDiscountsUseOriginalSaleTva(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '20', 'tax_included' => true],
            [1 => ['taxable' => 1]],
            [1 => [['name' => 'VAT', 'percent' => '25']]],
            [1 => [['name' => 'VAT', 'percent' => '11']]],
        );

        $returnCart   = [$this->makeCartLine(1, 111, 1, -1)];
        $voidCart     = [$this->makeCartLine(1, 111)];
        $discountCart = [$this->makeCartLine(1, 111, 1, 1, 10)];

        $this->assertSame('-1', $returnCart[0]['quantity']);
        $this->assertSame(-11.0, (float) $this->firstTax($taxLib->get_taxes($returnCart, 42))['sale_tax_amount']);
        $this->assertSame(11.0, (float) $this->firstTax($taxLib->get_taxes($voidCart, 42))['sale_tax_amount']);
        $this->assertSame(9.9, (float) $this->firstTax($taxLib->get_taxes($discountCart, 42))['sale_tax_amount']);
    }

    /**
     * Receipt-linked return lines use the saved rate automatically in the cart preview and completion path.
     */
    public function testLinkedReturnCartUsesTheSavedLineRateAfterAnItemRateChange(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '20', 'tax_included' => false],
            [1 => ['taxable' => 1]],
            [1 => [['name' => 'VAT', 'percent' => '25']]],
            [1 => [['name' => 'VAT', 'percent' => '11']]],
        );
        $returnCart                      = [$this->makeCartLine(1, 1.00, 2, -1)];
        $returnCart[0]['return_sale_id'] = 42;
        $returnCart[0]['return_line']    = 2;

        $tax = $this->firstTax($taxLib->get_taxes($returnCart));

        $this->assertSame('11', $tax['tax_rate']);
        $this->assertSame(-0.11, (float) $tax['sale_tax_amount']);
    }

    /**
     * Linked lines use their own historical rates, including exempt rows, when one sale has several rates.
     */
    public function testLinkedReturnUsesSavedRateForEachLineAndPreservesExemptItems(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '20', 'tax_included' => false],
            [1 => ['taxable' => 1], 2 => ['taxable' => 1]],
            [
                1 => [['name' => 'VAT', 'percent' => '25']],
                2 => [['name' => 'VAT', 'percent' => '25']],
            ],
            [
                1 => ['by_line' => [
                    1 => [['name' => 'VAT', 'percent' => '11', 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED]],
                    2 => [['name' => 'VAT', 'percent' => '5', 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED]],
                ]],
                2 => ['by_line' => [
                    3 => [['name' => 'exempt', 'percent' => '0', 'tax_reason' => 'exempt', 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED]],
                ]],
            ],
        );
        $returnCart = [
            $this->makeCartLine(1, 1.00, 1, -1),
            $this->makeCartLine(1, 2.00, 2, -1),
            $this->makeCartLine(2, 3.00, 3, -1),
        ];

        foreach ($returnCart as &$line) {
            $line['return_sale_id'] = 42;
            $line['return_line']    = $line['line'];
        }
        unset($line);

        $details = $taxLib->get_taxes($returnCart);
        $by_line = array_column($details[1], null, 'line');

        $this->assertSame('11', $by_line[1]['percent']);
        $this->assertSame(-0.11, (float) $by_line[1]['item_tax_amount']);
        $this->assertSame('5', $by_line[2]['percent']);
        $this->assertSame(-0.10, (float) $by_line[2]['item_tax_amount']);
        $this->assertSame('exempt', $by_line[3]['name']);
        $this->assertSame(0.0, (float) $by_line[3]['item_tax_amount']);
    }

    /**
     * Linked inclusive TVA stays inclusive when the current item rate has changed.
     */
    public function testLinkedReturnKeepsTheSavedInclusiveTvaTypeAndRate(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '20', 'tax_included' => false],
            [1 => ['taxable' => 1]],
            [1 => [['name' => 'VAT', 'percent' => '25']]],
            [
                1 => ['by_line' => [
                    1 => [['name' => 'VAT', 'percent' => '11', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED]],
                ]],
            ],
        );
        $returnCart                      = [$this->makeCartLine(1, 1.11, 1, -1)];
        $returnCart[0]['return_sale_id'] = 42;
        $returnCart[0]['return_line']    = 1;

        $tax = $this->firstTax($taxLib->get_taxes($returnCart));

        $this->assertSame(Tax_lib::TAX_TYPE_INCLUDED, $tax['tax_type']);
        $this->assertSame('11', $tax['tax_rate']);
        $this->assertSame(-0.11, (float) $tax['sale_tax_amount']);
    }

    /**
     * A typed LL amount comes off the VAT-included total and Tax_lib recalculates TVA on the reduced base.
     */
    public function testFixedLbpDiscountReducesFinalAmountIncludingExcludedTva(): void
    {
        $taxLib = $this->makeTaxLibrary(
            ['default_tax_1_rate' => '11', 'tax_included' => false],
            [1 => ['taxable' => 1]],
        );
        $cart                           = [$this->makeCartLine(1, 10.00)];
        $cart[0]['sale_discount_share'] = '0.45';
        $cart[0]['sale_discount_value'] = '50000.00';
        $cart[0]['sale_discount_type']  = FIXED;

        $details = $taxLib->get_taxes($cart);
        $total   = bcadd(bcsub('10.00', '0.45', 2), (string) $this->firstTax($details)['sale_tax_amount'], 2);
        $lbp     = get_lbp_cart_totals($cart, $details[1], '100000');

        $this->assertSame(1.05, (float) $this->firstTax($details)['sale_tax_amount']);
        $this->assertSame('10.60', $total);
        $this->assertSame(1_060_000, $lbp['total']);
        $this->assertSame(50_000, $lbp['sale_discount_reduction_lbp']);

        $fully_discounted                           = [$this->makeCartLine(1, 10.00)];
        $fully_discounted[0]['sale_discount_share'] = '10.00';
        $fully_discounted[0]['sale_discount_value'] = '1110000.00';
        $fully_discounted[0]['sale_discount_type']  = FIXED;
        $full_details                               = $taxLib->get_taxes($fully_discounted);
        $full_lbp                                   = get_lbp_cart_totals($fully_discounted, $full_details[1], '100000');

        $this->assertSame(0.0, (float) array_sum(array_column($full_details[0], 'sale_tax_amount')));
        $this->assertSame(0, $full_lbp['total']);
    }

    /**
     * The migration contains the one-query untaxed-item preservation update.
     */
    public function testMigrationPreservesCurrentlyUntaxedItems(): void
    {
        $migration = file_get_contents(APPPATH . 'Database/Migrations/20260920000000_tva_model.php');

        $this->assertIsString($migration);
        $this->assertStringContainsString('SET taxable = 0', $migration);
        $this->assertStringContainsString('WHERE NOT EXISTS', $migration);
        $this->assertStringContainsString('items_taxes.item_id = items.item_id', $migration);
    }

    /**
     * Creates a tax library with test doubles for its data sources.
     *
     * @param bool $useApplicationConfig Build the library through its constructor so it reads live app settings.
     */
    private function makeTaxLibrary(
        array $configOverrides = [],
        array $itemInfo = [],
        array $itemTaxInfo = [],
        array $storedTaxInfo = [],
        bool $useApplicationConfig = false,
    ): Tax_lib {
        $saleLib = $this->createMock(Sale_lib::class);
        $saleLib->method('get_mode')->willReturn('sale');
        $saleLib->method('get_customer')->willReturn(-1);
        $saleLib->method('get_item_total')->willReturnCallback(
            static function (string $quantity, string $price, string $discount, int $discountType, bool $includeDiscount): string {
                $total = bcmul($quantity, $price, 8);

                if (! $includeDiscount) {
                    return $total;
                }

                $discountAmount = $discountType === PERCENT
                    ? round((float) bcmul($total, bcdiv($discount, '100', 8), 8), 2, PHP_ROUND_HALF_UP)
                    : round((float) bcmul($quantity, $discount, 8), 2, PHP_ROUND_HALF_UP);

                return bcsub($total, (string) $discountAmount, 8);
            },
        );
        $saleLib->method('get_cart_item_total')->willReturnCallback(
            static fn (array $item, bool $includeDiscount = false): string => $saleLib->get_item_total(
                (string) $item['quantity'],
                (string) $item['price'],
                (string) $item['discount'],
                (int) $item['discount_type'],
                $includeDiscount,
            ),
        );

        $customer = $this->createMock(Customer::class);
        $customer->method('get_info')->willReturn((object) [
            'taxable'           => 1,
            'city'              => '',
            'state'             => '',
            'sales_tax_code_id' => 0,
        ]);

        $item = $this->createMock(Item::class);
        $item->method('get_info')->willReturnCallback(
            static fn (int $itemId): object => (object) array_merge(
                ['taxable' => 1, 'tax_exemption_reason' => 'exempt'],
                $itemInfo[$itemId] ?? [],
            ),
        );

        $itemTaxes = $this->createMock(Item_taxes::class);
        $itemTaxes->method('get_info')->willReturnCallback(
            static fn (int $itemId): array => $itemTaxInfo[$itemId] ?? [],
        );

        $sale = $this->createMock(Sale::class);
        $sale->method('get_sales_item_taxes')->willReturnCallback(static function (int $saleId, int $itemId, ?int $line = null) use ($storedTaxInfo): array {
            if ($line !== null && isset($storedTaxInfo[$itemId]['by_line'][$line])) {
                return $storedTaxInfo[$itemId]['by_line'][$line];
            }

            return $storedTaxInfo[$itemId] ?? [];
        });

        $taxLib = $useApplicationConfig
            ? new Tax_lib()
            : (new ReflectionClass(Tax_lib::class))->newInstanceWithoutConstructor();
        $this->writePrivateProperty($taxLib, 'sale_lib', $saleLib);
        $this->writePrivateProperty($taxLib, 'customer', $customer);
        $this->writePrivateProperty($taxLib, 'item', $item);
        $this->writePrivateProperty($taxLib, 'item_taxes', $itemTaxes);
        $this->writePrivateProperty($taxLib, 'sale', $sale);
        if (! $useApplicationConfig) {
            $this->writePrivateProperty($taxLib, 'config', array_merge([
                'use_destination_based_tax' => false,
                'tax_included'              => false,
                'currency_decimals'         => '2',
                'tax_decimals'              => '2',
                'default_tax_1_rate'        => '11',
                'default_tax_1_name'        => 'VAT',
            ], $configOverrides));
        }

        return $taxLib;
    }

    /**
     * Creates one cart line for the tax-library tests.
     */
    private function makeCartLine(int $itemId, float $price, int $line = 1, int $quantity = 1, float $discount = 0, string $saleDiscountShare = '0.00'): array
    {
        return [
            'item_id'             => $itemId,
            'line'                => $line,
            'quantity'            => (string) $quantity,
            'price'               => number_format($price, 2, '.', ''),
            'discounted_total'    => number_format($price * $quantity * (1 - $discount / 100), 2, '.', ''),
            'discount'            => number_format($discount, 2, '.', ''),
            'discount_type'       => PERCENT,
            'sale_discount_share' => $saleDiscountShare,
            'tax_category_id'     => null,
        ];
    }

    /**
     * Returns the first sale-level tax row.
     */
    private function firstTax(array $details): array
    {
        return array_values($details[0])[0];
    }

    /**
     * Finds one tax group by its displayed name.
     */
    private function findTaxGroup(array $taxes, string $taxGroup): array
    {
        foreach ($taxes as $tax) {
            if ($tax['tax_group'] === $taxGroup) {
                return $tax;
            }
        }

        $this->fail("Tax group {$taxGroup} was not found.");
    }

    /**
     * Writes a private property for a controlled test double setup.
     */
    private function writePrivateProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new ReflectionProperty($object, $property);
        $reflection->setValue($object, $value);
    }

    /**
     * Calculates expected included TVA cents from integer cents and an exact rational rate.
     */
    private function expectedIncludedTax(int $priceCents, int $rateNumerator, int $rateDenominator): string
    {
        $taxRateDenominator = 100 * $rateDenominator + $rateNumerator;
        $taxCents           = intdiv(2 * $priceCents * $rateNumerator + $taxRateDenominator, 2 * $taxRateDenominator);

        return sprintf('%d.%02d', intdiv($taxCents, 100), $taxCents % 100);
    }
}
