<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Libraries\Sale_line;
use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Item_taxes;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Checks half-cent totals, report allocations, and linked refunds.
 *
 * @internal
 */
final class HalfCentDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DAY = '2036-02-01';

    private ?BaseConnection $database = null;
    private int $item_id              = 0;
    private int $location_id          = 0;
    private int $employee_id          = 0;
    private array $sale_ids           = [];
    private array $saved_settings     = [];
    private mixed $saved_person_id    = null;
    private int $saved_bcscale        = 0;
    private bool $test_state_prepared = false;

    /**
     * Opens the test database and sets currency, quantity, and report settings for half-cent cases.
     */
    protected function setUp(): void
    {
        class_exists(Tax_lib::class);
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        helper(['cart_validation', 'currency', 'locale']);
        $this->saved_settings  = config(OSPOS::class)->settings;
        $this->saved_person_id = session()->get('person_id');
        $this->saved_bcscale   = bcscale();
        $location              = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRow();
        $employee              = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($location === null || $employee === null) {
            throw new RuntimeException('Half-cent tests need an active location and administrator.');
        }

        $this->location_id             = (int) $location->location_id;
        $this->employee_id             = (int) $employee->person_id;
        config(OSPOS::class)->settings = array_merge($this->saved_settings, [
            'currency_decimals'         => 2,
            'tax_decimals'              => 2,
            'quantity_decimals'         => 3,
            'number_locale'             => 'en_US',
            'thousands_separator'       => 1,
            'date_or_time_format'       => '',
            'tax_included'              => false,
            'use_destination_based_tax' => false,
            'till_layout'               => 'shop',
            'lbp_exchange_rate'         => '90000',
            'dinner_table_enable'       => false,
            'barcode_generate_if_empty' => '0',
        ]);
        session()->set('person_id', $this->employee_id);
        bcscale(8);
        $this->test_state_prepared = true;
        $this->item_id             = $this->createItem();
    }

    /**
     * Removes test receipts and restores settings, session values, and the prior decimal scale.
     */
    protected function tearDown(): void
    {
        if ($this->test_state_prepared) {
            config(OSPOS::class)->settings = $this->saved_settings;
            bcscale($this->saved_bcscale);

            foreach ([
                'sale_id',
                'sales_cart',
                'sales_mode',
                'sale_type',
                'sales_payments',
                'sales_location',
                'cash_mode',
                'cash_rounding',
                'sales_sale_discount',
                'sales_sale_discount_type',
                'sales_return_sale_discount',
                'sales_return_sale_discount_type',
                'sales_return_sale_discount_share_total',
                'sales_return_sale_discount_saved_rate',
                'person_id',
            ] as $key) {
                session()->remove($key);
            }
            if ($this->saved_person_id !== null) {
                session()->set('person_id', $this->saved_person_id);
            }
        }

        if ($this->database !== null) {
            $this->dropReportTables();
            if ($this->item_id !== 0) {
                $item_sales = $this->database->table('sales_items')->select('sale_id')->distinct()->where('item_id', $this->item_id)->get()->getResultArray();
                $sale_ids   = array_unique(array_merge($this->sale_ids, array_column($item_sales, 'sale_id')));
                if ($sale_ids !== []) {
                    foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                        $this->database->table($table)->whereIn('sale_id', $sale_ids)->delete();
                    }
                }
                $this->database->table('inventory')->where('trans_items', $this->item_id)->delete();

                foreach (['items_taxes', 'item_quantities', 'items'] as $table) {
                    $this->database->table($table)->where('item_id', $this->item_id)->delete();
                }
            }
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Checks every gram from 50 g to 2 kg at the requested prices against integer half-up arithmetic and payment-box entry.
     */
    public function testWeighedTotalsAndPaymentBoxRoundHalfUpForBothSignsAndLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();

            foreach ([50, 450, 500, 1000, 1250, 1299, 1500] as $unit_cents) {
                for ($grams = 50; $grams <= 2000; $grams++) {
                    foreach ([1, -1] as $sign) {
                        $quantity = $this->gramsToQuantity($grams * $sign);
                        $cart     = [1 => $this->cartLine($this->item_id, $quantity, $this->centsToAmount($unit_cents), 1)];
                        session()->set('sales_cart', $cart);
                        session()->set('sales_payments', []);
                        $library->set_mode($sign < 0 ? 'return' : 'sale');

                        $expected_cents = intdiv($unit_cents * $grams + 500, 1000) * $sign;
                        $totals         = $library->get_totals([]);
                        $this->assertSame($this->centsToAmount($expected_cents), (string) $totals['total'], $layout . ' ' . $quantity . ' kg at ' . $unit_cents . ' cents');

                        $payment_box = to_currency_no_money((string) $totals['amount_due']);
                        $library->add_payment(lang('Sales.cash'), $payment_box);
                        $covered = $library->get_totals([]);
                        $this->assertTrue($covered['payments_cover_total'], $layout . ' payment box did not cover ' . $payment_box);
                        $this->assertSame('0.0000', bcadd((string) $covered['amount_due'], '0', 4));
                    }
                }
            }
        }
    }

    /**
     * Returns legacy receipt totals at the caller's BCMath default scale when whole-cent rounding is disabled.
     */
    public function testLegacyTotalsKeepTheDefaultBcscale(): void
    {
        bcscale(4);
        session()->set('sales_cart', [1 => $this->cartLine($this->item_id, '0.250', '0.50', 1)]);
        $taxes = [];

        $this->assertSame('0.1250', (new Sale_lib())->get_totals($taxes, false)['total']);
    }

    /**
     * Stores the full line amount before discount sharing and uses the weighed pound rule in both till layouts.
     */
    public function testExactWeighedPoundTotalsAreSetInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();
            $library->set_cart([1 => $this->cartLine($this->item_id, '0.255', '0.55', 1)]);
            $cart = $library->get_cart();
            $lbp  = get_lbp_cart_totals($cart, [], '90000');

            $this->assertSame('0.14025000', $cart[1]['exact_total'], $layout);
            $this->assertSame(13_000, $lbp['lines'][1]['line_total_lbp'], $layout);
        }
    }

    /**
     * Keeps a return's rounded goods total at zero when discount shares make its exact amount slightly positive.
     */
    public function testReturnGoodsDoNotRoundUpPastZero(): void
    {
        session()->set('sales_cart', [
            1 => $this->cartLine($this->item_id, '-0.005', '1.00', 1, ['sale_discount_share' => '-0.01']),
        ]);
        $library = new Sale_lib();

        $this->assertSame('0.00', $library->get_totals([])['total']);
        $this->assertSame('-0.01', $library->get_totals([
            ['tax_type' => Tax_lib::TAX_TYPE_EXCLUDED, 'sale_tax_amount' => '-0.01'],
        ])['total']);
    }

    /**
     * Checks cart line display amounts at positive and negative half-cent boundaries.
     */
    public function testLineCurrencyRoundsHalfCentValuesForDisplay(): void
    {
        $this->assertStringContainsString('0.13', to_line_currency('0.1250'));
        $this->assertSame(to_currency('-0.13'), to_line_currency('-0.1250'));
        $this->assertNotSame(to_currency('0.13'), to_line_currency('-0.1250'));
        $this->assertStringContainsString('3.83', to_line_currency('3.8250'));
        $this->assertStringContainsString('0.12', to_line_currency('0.1249'));
        $this->assertStringContainsString('12.49', to_line_currency('12.4900'));
    }

    /**
     * Keeps full percent discounts free and preserves other discount and whole-piece display amounts.
     */
    public function testPercentDiscountsAndTillLineDisplayKeepTheirExpectedAmounts(): void
    {
        $library = new Sale_lib();
        $free    = $this->cartLine($this->item_id, '0.250', '0.50', 1, ['discount' => '100.00']);

        // 0.250 × $0.50 = $0.125; a 100% discount uses the exact worth and leaves zero LL.
        $this->assertSame('0.12500000', $library->get_cart_item_discount($free, 8));
        $this->assertSame('0.00000000', $library->get_cart_item_total($free, true, 8));
        $offer_free = array_merge($free, [
            'offer_id'       => 7,
            'offer_quantity' => '1.000',
            'offer_price'    => '0.50',
            'offer_discount' => '0.00',
        ]);
        $this->assertSame('0.12500000', $library->get_cart_item_discount($offer_free, 8));
        $this->assertSame('0.00000000', $library->get_cart_item_total($offer_free, true, 8));
        $free['discounted_total'] = $library->get_cart_item_total($free, true, 8);
        $free['total']            = $free['discounted_total'];
        $this->assertSame(0, get_lbp_cart_totals([1 => $free], [], '90000')['total']);

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $layout_library                               = new Sale_lib();
            $this->assertSame('0.12500000', $layout_library->get_cart_item_discount($free, 8), $layout);
            session()->set('sales_cart', [1 => $free]);
            $this->assertSame('0.00', (string) $layout_library->get_totals([])['total'], $layout);

            // Two $0.125 lines each use their exact worth as the discount; both lines and their sum are zero.
            session()->set('sales_cart', [
                1 => $free,
                2 => $this->cartLine($this->item_id, '0.250', '0.50', 2, ['discount' => '100.00']),
            ]);
            $this->assertSame('0.00', (string) $layout_library->get_totals([])['total'], $layout);

            // A returned line is -$0.125 gross and gets a -$0.125 discount, leaving zero.
            $returned = $this->cartLine($this->item_id, '-0.250', '0.50', 1, ['discount' => '100.00']);
            $this->assertSame('-0.12500000', $layout_library->get_cart_item_discount($returned, 8), $layout);
            $this->assertSame('0.00000000', $layout_library->get_cart_item_total($returned, true, 8), $layout);
            session()->set('sales_cart', [1 => $returned]);
            $layout_library->set_mode('return');
            $this->assertSame('0.00', (string) $layout_library->get_totals([])['total'], $layout);
        }
        config(OSPOS::class)->settings['till_layout'] = 'shop';
        $library                                      = new Sale_lib();

        // 0.250 × $0.50 × 50% = $0.0625, rounded to $0.06; $0.125 - $0.06 = $0.065, rounded to $0.07.
        $half_discount = $this->cartLine($this->item_id, '0.250', '0.50', 1, ['discount' => '50.00']);
        $this->assertSame('0.06', $library->get_cart_item_discount($half_discount, 8));
        $this->assertSame('0.06500000', $library->get_cart_item_total($half_discount, true, 8));
        session()->set('sales_cart', [1 => $half_discount]);
        $this->assertSame('0.07', (string) $library->get_totals([])['total']);

        // 1 × $0.50 at 100% stays zero; 3 × $1.15 at 10% takes $0.35 from $3.45 and stays $3.10.
        $this->assertSame('0.5', $library->get_item_discount('1.000', '0.50', '100.00', PERCENT, 8));
        $this->assertSame('0.00000000', $library->get_item_total('1.000', '0.50', '100.00', PERCENT, true, 8));
        $this->assertSame('0.35', $library->get_item_discount('3.000', '1.15', '10.00', PERCENT, 8));
        $this->assertSame('3.10000000', $library->get_item_total('3.000', '1.15', '10.00', PERCENT, true, 8));

        // 0.250 × -$0.50 = -$0.125; a 100% discount uses that exact worth. A fixed $0.60 discount is unchanged.
        $this->assertSame('-0.12500000', $library->get_item_discount('0.250', '-0.50', '100.00', PERCENT, 8));
        $this->assertSame('0.00000000', $library->get_item_total('0.250', '-0.50', '100.00', PERCENT, true, 8));
        $negative_price_offer = array_merge($this->cartLine($this->item_id, '0.250', '-0.50', 1, ['discount' => '100.00']), [
            'offer_id'       => 7,
            'offer_quantity' => '1.000',
            'offer_price'    => '-0.50',
            'offer_discount' => '0.00',
        ]);
        $this->assertSame('-0.12500000', $library->get_cart_item_discount($negative_price_offer, 8));
        $this->assertSame('0.00000000', $library->get_cart_item_total($negative_price_offer, true, 8));
        $negative_price_offer_return = array_merge($negative_price_offer, ['quantity' => '-0.250']);
        $this->assertSame('0.12500000', $library->get_cart_item_discount($negative_price_offer_return, 8));
        $this->assertSame('0.00000000', $library->get_cart_item_total($negative_price_offer_return, true, 8));
        $this->assertSame('0.15', $library->get_item_discount('0.250', '0.50', '0.60', FIXED, 8));

        $sale_id = $this->saveSale([
            ['quantity' => '0.250', 'price' => '0.50', 'discount' => '100.00'],
        ], '0.00', '2036-05-01', null, 0, 90000.0);
        $this->assertSame('0.00', (new Sale())->get_paid_difference($sale_id));
        $this->assertSame(0, (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $sale_id)->get()->getRow()->lbp_total);
        $saved_line_total = $this->database->query(
            'SELECT ' . Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
            [$sale_id],
        )->getRowArray()['line_amount'];
        $this->assertSame(0, bccomp((string) $saved_line_total, '0', 8));
        $this->dropReportTables();
        $this->assertSame(0.0, (float) (new Summary_sales())->getData($this->reportInputs('2036-05-01'))[0]['total']);

        // $0.525 at whole quantity uses existing currency formatting ($0.52); fractional quantity uses half-up ($0.53).
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $this->assertStringContainsString('0.52', to_till_line_currency('0.5250', '1.000'), $layout);
            $this->assertStringContainsString('0.53', to_till_line_currency('0.5250', '0.500'), $layout);
        }
    }

    /**
     * Checks that a 100% weighed discount leaves no dollars, VAT, or Lebanese pounds in either till layout.
     */
    public function testFullPercentWeighedDiscountIsFreeWithAndWithoutVatInBothLayouts(): void
    {
        $this->addTaxRate();

        // 0.550 × $1.99 = $1.0945, so a 100% discount leaves $0.00. On a $1.00 line, included TVA is $1 - $1 / 1.11 = $0.099... → $0.10;
        // added TVA is $0.11, and $1.11 × 90,000 LL = 99,900 LL → 100,000 LL.
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            foreach ([false, true] as $tax_included) {
                config(OSPOS::class)->settings['tax_included'] = $tax_included;
                $library                                       = new Sale_lib();
                $cases                                         = [
                    [
                        'lines' => [['0.550', '1.99', '100.00']],
                        'tax'   => '0.00',
                        'lbp'   => 0,
                    ],
                    [
                        'lines' => [['0.550', '1.99', '100.00'], ['0.550', '1.99', '100.00']],
                        'tax'   => '0.00',
                        'lbp'   => 0,
                    ],
                    [
                        'lines' => [['0.550', '1.99', '100.00'], ['1.000', '1.00', '0.00']],
                        'tax'   => $tax_included ? '0.10' : '0.11',
                        'lbp'   => $tax_included ? 90000 : 100000,
                    ],
                ];

                foreach ($cases as $case_index => $case) {
                    $cart = [];

                    foreach ($case['lines'] as $index => [$quantity, $price, $discount]) {
                        $line                     = $this->cartLine($this->item_id, $quantity, $price, $index + 1, ['discount' => $discount]);
                        $line['discounted_total'] = $library->get_cart_item_total($line, true, 8);
                        $line['total']            = $line['discounted_total'];
                        $cart[$index + 1]         = $line;
                    }

                    $library->set_cart($cart);
                    $taxes     = (new Tax_lib())->get_taxes($cart);
                    $tax_total = array_reduce($taxes[0], static fn (string $sum, array $tax): string => bcadd($sum, (string) $tax['sale_tax_amount'], 2), '0.00');
                    $total     = (string) $library->get_totals($taxes[0])['total'];
                    $expected  = $case_index === 2 ? ($tax_included ? '1.00' : '1.11') : '0.00';
                    $lbp_total = get_lbp_cart_totals($cart, $taxes[1], '90000')['total'];

                    foreach ($cart as $line) {
                        if ((string) $line['discount'] === '100.00') {
                            $this->assertSame(0, bccomp($library->get_cart_item_total($line, true, 8), '0', 8), $layout);
                        }
                    }
                    $this->assertSame($expected, $total, $layout);
                    $this->assertSame($case['tax'], $tax_total, $layout);
                    $this->assertSame($case['lbp'], $lbp_total, $layout);
                }
            }
        }
    }

    /**
     * Checks saved free lines, report totals, full returns, and the unchanged cent rounding for other discounts.
     */
    public function testFullPercentWeighedDiscountSavesAndReturnsAtZero(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout']   = $layout;
            config(OSPOS::class)->settings['tax_included']  = false;
            config(OSPOS::class)->settings['line_sequence'] = '0';
            $day_number                                     = $layout === 'shop' ? 1 : 5;
            $free_day                                       = '2036-06-' . str_pad((string) $day_number, 2, '0', STR_PAD_LEFT);
            $mixed_day                                      = '2036-06-' . str_pad((string) ($day_number + 1), 2, '0', STR_PAD_LEFT);

            $free_case_sale = $this->saveSale([
                ['quantity' => '0.550', 'price' => '1.99', 'discount' => '100.00'],
                ['quantity' => '0.550', 'price' => '1.99', 'discount' => '100.00'],
            ], '0.00', $free_day, null, 0, 90000.0);
            $mixed_sale = $this->saveSale([
                ['quantity' => '0.550', 'price' => '1.99', 'discount' => '100.00'],
                ['quantity' => '1.000', 'price' => '1.00'],
            ], '1.00', $mixed_day, null, 90000, 90000.0);
            // 0.250 × -$0.50 = -$0.125; its exact 100% discount leaves a saved line total of $0.00.
            $negative_price_sale = $this->saveSale([
                ['quantity' => '0.250', 'price' => '-0.50', 'discount' => '100.00'],
            ], '0.00', '2036-06-07', null, 0, 90000.0);

            foreach ([$free_case_sale, $mixed_sale] as $sale_id) {
                $this->assertSame('0.00', (new Sale())->get_paid_difference($sale_id), $layout);
                $free_lines = $this->database->query(
                    'SELECT ' . Sale_line::sql_discount_expression('sales_items', 2) . ' AS line_discount, '
                    . Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount '
                    . 'FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items '
                    . 'WHERE sale_id = ? AND discount = 100.00 ORDER BY line',
                    [$sale_id],
                )->getResultArray();
                $this->assertNotEmpty($free_lines, $layout);

                foreach ($free_lines as $free_line) {
                    $this->assertSame(0, bccomp((string) $free_line['line_amount'], '0', 8), $layout);
                    $this->assertSame(0, bccomp((string) $free_line['line_discount'], '1.0945', 8), $layout);
                }
            }

            $this->dropReportTables();
            $this->assertSame(0.0, (float) (new Summary_sales())->getData($this->reportInputs($free_day))[0]['total'], $layout);
            $this->dropReportTables();
            $this->assertSame(1.0, (float) (new Summary_sales())->getData($this->reportInputs($mixed_day))[0]['total'], $layout);

            $negative_line = $this->database->query(
                'SELECT ' . Sale_line::sql_discount_expression('sales_items', 2) . ' AS line_discount, '
                . Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount '
                . 'FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items '
                . 'WHERE sale_id = ? LIMIT 1',
                [$negative_price_sale],
            )->getRowArray();
            $this->assertSame(0, bccomp((string) $negative_line['line_discount'], '-0.125', 8), $layout);
            $this->assertSame(0, bccomp((string) $negative_line['line_amount'], '0', 8), $layout);

            $refund = $this->returnInParts($mixed_sale, ['-0.550']);
            $this->assertSame('-1.00', $refund['dollars'], $layout);
            $this->assertSame(-90000, $refund['lbp'], $layout);
        }

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();

            // 0.250 × -$0.50 = -$0.125; a 100% discount leaves zero for sold and returned lines.
            $this->assertSame('0.00000000', $library->get_item_total('0.250', '-0.50', '100.00', PERCENT, true, 8), $layout);
            $this->assertSame('0.00000000', $library->get_item_total('-0.250', '-0.50', '100.00', PERCENT, true, 8), $layout);

            $offer_half_cent = array_merge($this->cartLine($this->item_id, '0.550', '1.99', 1, ['discount' => '100.00']), [
                'offer_id'       => 7,
                'offer_quantity' => '1.000',
                'offer_price'    => '1.99',
                'offer_discount' => '0.00',
            ]);
            $this->assertSame('1.09450000', $library->get_cart_item_discount($offer_half_cent, 8), $layout);
            $this->assertSame('0.00000000', $library->get_cart_item_total($offer_half_cent, true, 8), $layout);
            $offer_half_cent_return = array_merge($offer_half_cent, ['quantity' => '-0.550']);
            $this->assertSame('-1.09450000', $library->get_cart_item_discount($offer_half_cent_return, 8), $layout);
            $this->assertSame('0.00000000', $library->get_cart_item_total($offer_half_cent_return, true, 8), $layout);

            $negative_price_offer = array_merge($this->cartLine($this->item_id, '0.250', '-0.50', 1, ['discount' => '100.00']), [
                'offer_id'       => 7,
                'offer_quantity' => '1.000',
                'offer_price'    => '-0.50',
                'offer_discount' => '0.00',
            ]);
            $this->assertSame('0.00000000', $library->get_cart_item_total($negative_price_offer, true, 8), $layout);
            $negative_price_offer_return = array_merge($negative_price_offer, ['quantity' => '-0.250']);
            $this->assertSame('0.00000000', $library->get_cart_item_total($negative_price_offer_return, true, 8), $layout);

            // 0.550 × $1.99 = $1.0945; at 99%, $1.083555 rounds to a $1.08 discount and leaves $0.0145.
            $this->assertSame('1.08', $library->get_item_discount('0.550', '1.99', '99.00', PERCENT, 8), $layout);
            $this->assertSame('0.01450000', $library->get_item_total('0.550', '1.99', '99.00', PERCENT, true, 8), $layout);

            // 0.250 × $0.50 × 50% = $0.0625, rounded to $0.06; $0.125 - $0.06 = $0.065.
            $this->assertSame('0.06500000', $library->get_item_total('0.250', '0.50', '50.00', PERCENT, true, 8), $layout);

            // 3 × $1.15 = $3.45; 10% rounds from $0.345 to a $0.35 discount and leaves $3.10.
            $this->assertSame('3.10000000', $library->get_item_total('3.000', '1.15', '10.00', PERCENT, true, 8), $layout);

            $offer = $this->cartLine($this->item_id, '1.000', '1.50', 1, [
                'discount'       => '100.00',
                'offer_id'       => 7,
                'offer_quantity' => '1.000',
                'offer_price'    => '1.00',
                'offer_discount' => '0.50',
            ]);
            $this->assertSame('0.00000000', $library->get_cart_item_total($offer, true, 8), $layout);

            $regression_sale = $this->saveSale([
                ['quantity' => '0.550', 'price' => '1.99', 'discount' => '99.00'],
                ['quantity' => '0.250', 'price' => '0.50', 'discount' => '50.00'],
                ['quantity' => '3.000', 'price' => '1.15', 'discount' => '10.00'],
            ], '3.18', '2036-06-03', null);
            $sql_lines = $this->database->query(
                'SELECT ' . Sale_line::sql_discount_expression('sales_items', 2) . ' AS line_discount, '
                . Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount '
                . 'FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items '
                . 'WHERE sale_id = ? ORDER BY line',
                [$regression_sale],
            )->getResultArray();
            $this->assertCount(3, $sql_lines, $layout);

            foreach ([['1.08', '0.0145'], ['0.06', '0.065'], ['0.35', '3.10']] as $index => [$discount, $total]) {
                $this->assertSame(0, bccomp((string) $sql_lines[$index]['line_discount'], $discount, 8), $layout);
                $this->assertSame(0, bccomp((string) $sql_lines[$index]['line_amount'], $total, 8), $layout);
            }
        }
    }

    /**
     * Sweeps weighed quantities and prices to confirm full discounts leave no dollars or pounds on sold or returned lines.
     */
    public function testFullPercentDiscountSweepLeavesNoWeighedRemainders(): void
    {
        $wrong = [];

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();

            foreach (['0.55', '1.25', '1.99', '3.49', '7.99'] as $price) {
                for ($grams = 5; $grams <= 2000; $grams++) {
                    foreach ([$grams, -$grams] as $signed_grams) {
                        $line                     = $this->cartLine($this->item_id, $this->gramsToQuantity($signed_grams), $price, 1, ['discount' => '100.00']);
                        $line['discounted_total'] = $library->get_cart_item_total($line, true, 8);
                        $line['total']            = $line['discounted_total'];
                        $line_total               = $library->get_cart_item_total($line, true, 8);
                        $lbp_total                = get_lbp_cart_totals([$line], [], '90000')['total'];

                        if (bccomp($line_total, '0', 8) !== 0 || $lbp_total !== 0) {
                            $wrong[] = [
                                'layout'     => $layout,
                                'grams'      => $signed_grams,
                                'price'      => $price,
                                'line_total' => $line_total,
                                'lbp_total'  => $lbp_total,
                            ];
                        }
                    }
                }
            }
        }

        $this->assertSame([], $wrong, 'Wrong full-discount cases: ' . json_encode(array_slice($wrong, 0, 10), JSON_THROW_ON_ERROR));
    }

    /**
     * Reconciles three old sales whose saved cash change was rounded half up but displayed half even.
     */
    public function testLegacyCashChangeParityKeepsDisplayedPaymentsAndRefunds(): void
    {
        $cases = [
            [
                'line'                => ['quantity' => '0.303', 'price' => '5.00'],
                'payment'             => '1.52',
                'cash_refund'         => '0.01',
                'paid_difference'     => '0.00',
                'full_return_dollars' => '-1.52',
                'return_quantity'     => '-0.303',
            ],
            [
                'line'                => ['quantity' => '0.303', 'price' => '5.00'],
                'payment'             => '2.00',
                'cash_refund'         => '0.49',
                'paid_difference'     => '0.00',
                'full_return_dollars' => '-1.52',
                'return_quantity'     => '-0.303',
            ],
            [
                'line'                => ['quantity' => '0.255', 'price' => '15.00'],
                'payment'             => '4.00',
                'cash_refund'         => '0.18',
                'paid_difference'     => '-0.01',
                'full_return_dollars' => '-3.82',
                'return_quantity'     => '-0.255',
            ],
        ];

        foreach ($cases as $case) {
            $sale_id = $this->saveSale(
                [$case['line']],
                $case['payment'],
                self::REPORT_DAY,
                null,
                null,
                null,
                $case['cash_refund'],
            );
            $this->assertSame($case['paid_difference'], (new Sale())->get_paid_difference($sale_id));
            $refunds = $this->returnInParts($sale_id, [$case['return_quantity']]);
            $this->assertSame($case['full_return_dollars'], $refunds['dollars']);
        }
    }

    /**
     * Settles old rounded free-line receipts and new exact-free receipts in both till layouts.
     */
    public function testSavedDiscountRuleControlsFullAndPartReturnsInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            // Old: the free line is $0.125 - ROUND($0.125, 2) = -$0.005; $4.195 - $0.005 = $4.19.
            // New: the free line is exactly $0.00, so $4.195 rounds to $4.20.
            foreach ([['5.00', '0.81'], ['4.19', '0.00']] as [$payment, $cash_refund]) {
                $lines = [
                    ['quantity' => '0.250', 'price' => '0.50', 'discount' => '100.00'],
                    ['quantity' => '0.500', 'price' => '8.39'],
                ];
                $lbp_total = $layout === 'shop' && $payment === '5.00' ? 377000 : null;
                $full_sale = $this->saveSale($lines, $payment, self::REPORT_DAY, null, $lbp_total, $lbp_total === null ? null : 90000.0, $cash_refund);
                $this->assertSame('0.00', (new Sale())->get_paid_difference($full_sale), $layout);
                $this->assertSame(
                    Sale_line::sql_total_expression('sales_items', 2),
                    Sale_line::sql_total_expression('sales_items', 2, true),
                    $layout,
                );
                $legacy_free = $this->database->query(
                    'SELECT ' . Sale_line::sql_total_expression('sales_items', 2, false) . ' AS line_amount FROM '
                    . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? AND line = 1',
                    [$full_sale],
                )->getRowArray()['line_amount'];
                $this->assertSame(0, bccomp((string) $legacy_free, '-0.005', 8), $layout);
                $full_refund = $this->returnInParts($full_sale, [[1 => '-0.250', 2 => '-0.500']]);
                $this->assertSame('-4.19', $full_refund['dollars'], $layout);
                if ($lbp_total !== null) {
                    $this->assertSame(-$lbp_total, $full_refund['lbp'], $layout);
                    $this->assertSame(0, $lbp_total + $full_refund['lbp'], $layout);
                }

                $parts_sale   = $this->saveSale($lines, $payment, self::REPORT_DAY, null, $lbp_total, $lbp_total === null ? null : 90000.0, $cash_refund);
                $parts_refund = $this->returnInParts($parts_sale, [
                    [1 => '-0.250', 2 => '-0.200'],
                    [2 => '-0.300'],
                ]);
                $this->assertSame('-4.19', $parts_refund['dollars'], $layout);
                if ($lbp_total !== null) {
                    $this->assertSame(-$lbp_total, $parts_refund['lbp'], $layout);
                    $this->assertSame(0, $lbp_total + $parts_refund['lbp'], $layout);
                }
            }

            // New receipts paid exactly, or with even or odd cash change, all refund $4.20.
            foreach ([['4.20', '0.00'], ['5.00', '0.80'], ['4.25', '0.05']] as [$payment, $cash_refund]) {
                $lines = [
                    ['quantity' => '0.250', 'price' => '0.50', 'discount' => '100.00'],
                    ['quantity' => '0.500', 'price' => '8.39'],
                ];
                $full_sale = $this->saveSale($lines, $payment, self::REPORT_DAY, null, null, null, $cash_refund);
                $this->assertSame('0.00', (new Sale())->get_paid_difference($full_sale), $layout);
                $full_refund = $this->returnInParts($full_sale, [[1 => '-0.250', 2 => '-0.500']]);
                $this->assertSame('-4.20', $full_refund['dollars'], $layout);

                $parts_sale   = $this->saveSale($lines, $payment, self::REPORT_DAY, null, null, null, $cash_refund);
                $parts_refund = $this->returnInParts($parts_sale, [
                    [1 => '-0.250', 2 => '-0.200'],
                    [2 => '-0.300'],
                ]);
                $this->assertSame('-4.20', $parts_refund['dollars'], $layout);
            }

            // Old: 1.0945 - 1.09 = +0.0045 and 3.8205, so L = $3.83. New: the free line is zero and W = $3.82.
            $rest_lines = [
                ['quantity' => '0.550', 'price' => '1.99', 'discount' => '100.00'],
                ['quantity' => '0.283', 'price' => '13.50'],
            ];
            $old_rest_sale = $this->saveSale($rest_lines, '3.83', self::REPORT_DAY, null);
            $this->assertSame('0.00', (new Sale())->get_paid_difference($old_rest_sale), $layout);
            $old_rest_refund = $this->returnInParts($old_rest_sale, [[1 => '-0.550', 2 => '-0.283']]);
            $this->assertSame('-3.83', $old_rest_refund['dollars'], $layout);

            foreach ([['3.82', '0.00'], ['3.87', '0.05']] as [$payment, $cash_refund]) {
                $new_rest_sale   = $this->saveSale($rest_lines, $payment, self::REPORT_DAY, null, null, null, $cash_refund);
                $new_rest_refund = $this->returnInParts($new_rest_sale, [
                    [1 => '-0.550', 2 => '-0.100'],
                    [2 => '-0.183'],
                ]);
                $this->assertSame('-3.82', $new_rest_refund['dollars'], $layout);
            }

            // Old paid total is $4.00. The first old return paid back $1.49; the remaining 0.167 kg is worth $2.51.
            $parts_source = $this->saveSale([
                ['quantity' => '0.250', 'price' => '0.50', 'discount' => '100.00'],
                ['quantity' => '0.250', 'price' => '0.50', 'discount' => '100.00'],
                ['quantity' => '0.267', 'price' => '15.00'],
            ], '4.00', self::REPORT_DAY, null);
            $this->assertSame('0.00', (new Sale())->get_paid_difference($parts_source), $layout);
            $prior_return = $this->saveLinkedLegacyReturn($parts_source, [
                ['line' => 1, 'quantity' => '-0.250', 'price' => '0.50', 'discount' => '100.00'],
                ['line' => 2, 'quantity' => '-0.250', 'price' => '0.50', 'discount' => '100.00'],
                ['line' => 3, 'quantity' => '-0.100', 'price' => '15.00'],
            ], '-1.49');
            $this->assertSame('-1.49', $this->savedPayment($prior_return), $layout);
            $state = (new Sale())->get_return_settlement_state($parts_source);
            $this->assertSame($state['fingerprint'], (new Sale())->get_return_settlement_state($parts_source)['fingerprint'], $layout);
            $last_part = $this->returnInParts($parts_source, [['3' => '-0.167']]);
            $this->assertSame('-2.51', $last_part['dollars'], $layout);
            $this->assertSame('-4.00', bcadd('-1.49', $last_part['dollars'], 2), $layout);

            // Receipt 60524: L = .975 - .49 - .04 + 1.3068 - 1.31 + 4.05 - .30 = $4.1918, rounded to $4.19.
            $receipt_60524 = $this->saveSale([
                ['quantity' => '1.300', 'price' => '0.75', 'discount' => '50.00', 'sale_discount_share' => '0.04'],
                ['quantity' => '2.376', 'price' => '0.55', 'discount' => '100.00'],
                ['quantity' => '0.270', 'price' => '15.00', 'sale_discount_share' => '0.30'],
            ], '5.00', self::REPORT_DAY, null, null, null, '0.81', '7.50', PERCENT);
            $receipt_60524_refund = $this->returnInParts($receipt_60524, [[1 => '-1.300', 2 => '-2.376', 3 => '-0.270']]);
            $this->assertSame('-4.19', $receipt_60524_refund['dollars'], $layout);

            // Receipt 61134: source L = ROUND(-.005 + 21.795 - .005, 2) = $21.79.
            // Old return L = ROUND(.005 - 10.005 + .00376, 2) = -$10.00; the last part must return $11.79.
            $receipt_61134 = $this->saveSale([
                ['quantity' => '2.637', 'price' => '15.00', 'discount' => '100.00'],
                ['quantity' => '1.571', 'price' => '15.00', 'sale_discount_share' => '1.77'],
                ['quantity' => '0.500', 'price' => '3.33', 'discount' => '100.00'],
            ], '21.79', self::REPORT_DAY, null, null, null, '0.00', '7.50', PERCENT);
            $old_receipt_return = $this->saveLinkedLegacyReturn($receipt_61134, [
                ['line' => 1, 'quantity' => '-0.275', 'price' => '15.00', 'discount' => '100.00'],
                ['line' => 2, 'quantity' => '-0.721', 'price' => '15.00', 'sale_discount_share' => '-0.81'],
                ['line' => 3, 'quantity' => '-0.128', 'price' => '3.33', 'discount' => '100.00'],
            ], '-10.00', '7.50', PERCENT);
            $this->assertSame('-10.00', $this->savedPayment($old_receipt_return), $layout);
            $state = (new Sale())->get_return_settlement_state($receipt_61134);
            $this->assertSame($state['fingerprint'], (new Sale())->get_return_settlement_state($receipt_61134)['fingerprint'], $layout);
            $remaining_return = $this->returnInParts($receipt_61134, [[1 => '-2.362', 2 => '-0.850', 3 => '-0.372']]);
            $this->assertSame('-11.79', $remaining_return['dollars'], $layout);
            $this->assertSame('-21.79', bcadd('-10.00', $remaining_return['dollars'], 2), $layout);
        }
    }

    /**
     * Checks weighed examples, line and whole-sale discounts, included TVA, and rounded pound lines.
     */
    public function testExamplesDiscountBasketsVatAndRoundedLbpValues(): void
    {
        config(OSPOS::class)->settings['till_layout'] = 'shop';
        $library                                      = new Sale_lib();

        foreach ([
            ['quantity' => '0.250', 'price' => '0.50', 'cents' => 13],
            ['quantity' => '0.255', 'price' => '15.00', 'cents' => 383],
            ['quantity' => '0.250', 'price' => '4.50', 'cents' => 113],
            ['quantity' => '0.375', 'price' => '1.00', 'cents' => 38],
        ] as $example) {
            session()->set('sales_cart', [1 => $this->cartLine($this->item_id, $example['quantity'], $example['price'], 1)]);
            $this->assertSame($this->centsToAmount($example['cents']), (string) $library->get_totals([])['total']);
        }

        session()->set('sales_cart', [1 => $this->cartLine($this->item_id, '0.255', '15.00', 1, ['discount' => '15.00'])]);
        $line_discount_totals = $library->get_totals([]);
        $this->assertSame('0.57', to_currency_no_money($library->get_discount()));
        $this->assertSame('3.26', (string) $line_discount_totals['total']);
        $this->assertSame('3.83', to_currency_no_money((string) $line_discount_totals['prediscount_subtotal']));

        $discounted = [
            1 => $this->cartLine($this->item_id, '0.255', '15.00', 1, ['discount' => '15.00']),
            2 => $this->cartLine($this->item_id, '1.000', '2.50', 2),
            3 => $this->cartLine($this->item_id, '0.250', '4.50', 3),
        ];

        foreach ([['10.00', PERCENT], ['5000', FIXED]] as [$sale_discount, $discount_type]) {
            $library->set_sale_discount(null, null);
            $library->set_cart($discounted);
            $library->set_sale_discount($sale_discount, $discount_type);
            $discounted_totals = $library->get_totals([]);
            $this->assertSame((string) $library->get_total(false), (string) $discounted_totals['total']);
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', (string) $library->get_total(false));
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', (string) $discounted_totals['total']);
        }

        session()->set('sales_cart', [1 => $this->cartLine($this->item_id, '1.000', '50.00', 1)]);
        $included = $library->get_totals([['tax_type' => Tax_lib::TAX_TYPE_INCLUDED, 'sale_tax_amount' => '4.95']]);
        $this->assertSame('50.00', (string) $included['total']);
        $this->assertSame('45.05', (string) $included['subtotal']);

        $this->addTaxRate();

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            foreach ([false, true] as $tax_included) {
                config(OSPOS::class)->settings['tax_included'] = $tax_included;
                $library                                       = new Sale_lib();

                foreach ([
                    [1 => $this->cartLine($this->item_id, '1.000', '50.00', 1)],
                    [
                        1 => $this->cartLine($this->item_id, '0.255', '15.00', 1, ['discount' => '15.00', 'sale_discount_share' => '0.25']),
                        2 => $this->cartLine($this->item_id, '1.000', '2.50', 2, ['sale_discount_share' => '0.50']),
                    ],
                ] as $basket) {
                    session()->set('sales_cart', $basket);
                    $taxes  = (new Tax_lib())->get_taxes($basket);
                    $totals = $library->get_totals($taxes[0]);
                    $total  = $library->get_total(false);
                    $tax    = array_reduce($taxes[0], static fn (string $sum, array $row): string => bcadd($sum, (string) $row['sale_tax_amount'], 2), '0.00');
                    if (count($basket) === 1) {
                        $this->assertSame($tax_included ? '4.95' : '5.50', $tax);
                    }
                    $this->assertSame((string) $totals['total'], $total);
                    $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', $total);
                    $this->assertSame($total, bcadd((string) $totals['subtotal'], $tax, 2));
                }
            }
        }

        // Fractional lines round their unit-price product to the nearest 1,000 LL; whole quantities keep their current values.
        $lbp_cases = [
            [$this->cartLine($this->item_id, '0.250', '0.50', 1, ['discounted_total' => '0.1250']), 11000],
            [$this->cartLine($this->item_id, '0.255', '15.00', 1, ['discounted_total' => '3.8250']), 344000],
            [$this->cartLine($this->item_id, '0.250', '4.50', 1, ['discounted_total' => '1.1250']), 101000],
            [$this->cartLine($this->item_id, '0.375', '1.00', 1, ['discounted_total' => '0.3750']), 34000],
            [$this->cartLine($this->item_id, '1.000', '10.00', 1, ['discount' => '15.00', 'discounted_total' => '8.5000']), 765000],
            [$this->cartLine($this->item_id, '1.000', '10.00', 1, ['discounted_total' => '10.0000', 'sale_discount_value' => '10', 'sale_discount_type' => PERCENT]), 810000],
            [$this->cartLine($this->item_id, '1.000', '10.00', 1, ['discounted_total' => '10.0000', 'sale_discount_value' => '5000', 'sale_discount_type' => FIXED]), 895000],
        ];

        foreach ($lbp_cases as [$line, $expected_lbp]) {
            $this->assertSame($expected_lbp, get_lbp_cart_totals([1 => $line], [], '90000')['total']);
        }
    }

    /**
     * Checks that weighed line cents add to saved payments and match detailed, summary, item, tax, and payment reports.
     */
    public function testSavedWeighedLinesAndReportsAgreeInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day_one                                      = $layout === 'shop' ? self::REPORT_DAY : '2036-02-03';
            $day_two                                      = $layout === 'shop' ? '2036-02-02' : '2036-02-04';
            $two_lines                                    = $this->saveSale([
                ['quantity' => '0.250', 'price' => '0.50', 'line_tax' => '0.0125'],
                ['quantity' => '0.250', 'price' => '0.50', 'line_tax' => '0.0125'],
            ], '0.25', $day_one, '0.02');
            $first_single  = $this->saveSale([['quantity' => '0.250', 'price' => '0.50', 'line_tax' => '0.0125']], '0.13', $day_two, '0.01');
            $second_single = $this->saveSale([['quantity' => '0.250', 'price' => '0.50', 'line_tax' => '0.0125']], '0.13', $day_two, '0.01');

            $sale = new Sale();
            $this->assertSame('0.00', $sale->get_paid_difference($two_lines));
            $this->assertSame(0.25, (float) $sale->get_info($two_lines)->getRowArray()['amount_due']);

            $day_one_inputs = $this->reportInputs($day_one);
            $this->dropReportTables();
            $detailed = new Detailed_sales();
            $detailed->create($day_one_inputs + ['definition_ids' => []]);
            $detailed_row = $detailed->getData($day_one_inputs + ['definition_ids' => []])['summary'][0];
            $this->assertSame(0.25, (float) $detailed_row['total']);
            $this->dropReportTables();
            $this->assertSame(0.25, (float) (new Summary_sales())->getData($day_one_inputs)[0]['total']);
            $this->dropReportTables();
            $this->assertSame(0.25, (float) (new Summary_items())->getData($day_one_inputs)[0]['total']);
            $this->dropReportTables();
            $tax_rows = (new Summary_taxes())->getData($day_one_inputs);
            $this->assertSame(0.25, (float) $tax_rows[0]['total']);
            $this->assertSame(0.02, (float) $tax_rows[0]['tax']);

            $day_two_inputs = $this->reportInputs($day_two);
            $this->dropReportTables();
            $this->assertSame(0.26, (float) (new Summary_sales())->getData($day_two_inputs)[0]['total']);
            $this->dropReportTables();
            $payment_rows = (new Summary_payments())->getData($day_two_inputs);
            $sale_row     = array_values(array_filter($payment_rows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')))[0];
            $this->assertSame(0.26, (float) $sale_row['trans_amount']);
            $this->assertSame(0.26, (float) $sale_row['trans_payments']);
            $this->assertSame(0.0, (float) $sale_row['trans_due']);
            $this->assertGreaterThan(0, $first_single);
            $this->assertGreaterThan(0, $second_single);
        }
    }

    /**
     * Checks a five-decimal weighed receipt returned in four parts and a legacy one-cent underpayment returned in full and parts.
     */
    public function testFourPartReturnsHonorPaidDollarsAndLegacyOneCentGap(): void
    {
        // The earlier 43.4950 USD line used a 279,611,000 LL unit, then multiplied by .014 at 90,000 LL per dollar.
        $source_lbp = 3914554;
        $this->addTaxRate();
        $source_line = ['quantity' => '0.014', 'price' => '3106.79', 'line_tax' => '4.31'];
        $new_sale    = $this->saveSale([$source_line], '43.50', self::REPORT_DAY, '4.31', $source_lbp, 90000.0);
        $this->assertSame('0.00', (new Sale())->get_paid_difference($new_sale));
        $new_refunds = $this->returnInParts($new_sale, ['-0.003', '-0.004', '-0.003', '-0.004']);
        $this->assertSame('-43.50', $new_refunds['dollars']);
        $this->assertSame('-4.31', $new_refunds['taxes']);
        $this->assertSame(-$source_lbp, $new_refunds['lbp']);

        $old_full = $this->saveSale([$source_line], '43.49', self::REPORT_DAY, '4.31', $source_lbp, 90000.0);
        $this->assertSame('-0.01', (new Sale())->get_paid_difference($old_full));
        $old_full_refund = $this->returnInParts($old_full, ['-0.014']);
        $this->assertSame('-43.49', $old_full_refund['dollars']);
        $this->assertSame('-4.31', $old_full_refund['taxes']);
        $this->assertSame(-$source_lbp, $old_full_refund['lbp']);

        $old_parts = $this->saveSale([$source_line], '43.49', self::REPORT_DAY, '4.31', $source_lbp, 90000.0);
        $this->assertSame('-0.01', (new Sale())->get_paid_difference($old_parts));
        $old_part_refund = $this->returnInParts($old_parts, ['-0.003', '-0.004', '-0.003', '-0.004']);
        $this->assertSame('-43.49', $old_part_refund['dollars']);
        $this->assertSame('-4.31', $old_part_refund['taxes']);
        $this->assertSame(-$source_lbp, $old_part_refund['lbp']);

        $controller = new SalesController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $reflection = new ReflectionClass(SalesController::class);
        $method     = $reflection->getMethod('readSaleDataThroughSession');
        $method->setAccessible(true);
        bcscale(4);
        $reprinted = $method->invoke($controller, $old_full, true);
        bcscale(8);
        $this->assertSame('43.49', to_currency_no_money((string) $reprinted['payments_total']));
    }

    /**
     * Checks that the detailed report shows the till's cent when one sale holds returned and sold weighed goods.
     */
    public function testExchangesReportTheSameCentAsTheTill(): void
    {
        // Lines [quantity, price] and the exact sum rounded half away from zero, by hand.
        $exchanges = [
            [[['-0.255', '15.00'], ['1.000', '10.00']], '6.18'],                       // -3.825 + 10 = 6.175
            [[['0.250', '0.50'], ['-1.000', '0.13']], '-0.01'],                        // 0.125 - 0.13 = -0.005
            [[['-0.250', '0.50'], ['0.250', '0.50'], ['0.250', '4.50']], '1.13'],      // -0.125 + 0.125 + 1.125 = 1.125
            [[['-0.250', '4.50'], ['-0.250', '0.50'], ['1.000', '1.00']], '-0.25'],    // -1.125 - 0.125 + 1 = -0.25
        ];

        foreach ($exchanges as $index => [$lines, $expected]) {
            $cart = [];

            foreach ($lines as $key => [$quantity, $price]) {
                $cart[$key + 1] = $this->cartLine($this->item_id, $quantity, $price, $key + 1);
            }
            session()->set('sales_cart', $cart);
            $this->assertSame($expected, (string) (new Sale_lib())->get_totals([])['total'], 'till ' . $index);

            $day = '2036-03-' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
            $this->saveSale(array_map(static fn (array $line): array => ['quantity' => $line[0], 'price' => $line[1]], $lines), $expected, $day, null);
            $inputs = $this->reportInputs($day);
            $this->dropReportTables();
            $this->assertSame((float) $expected, (float) (new Summary_sales())->getData($inputs)[0]['total'], 'summary ' . $index);
            $this->dropReportTables();
            $detailed = new Detailed_sales();
            $detailed->create($inputs + ['definition_ids' => []]);
            $this->assertSame((float) $expected, (float) $detailed->getData($inputs + ['definition_ids' => []])['summary'][0]['total'], 'detailed ' . $index);
        }
    }

    /**
     * Checks that a free or nearly free weighed sale and the last grams of a return keep the till's cent in every total.
     */
    public function testRestsOfHalfACentNeverPayOutOrCharge(): void
    {
        // Lines [quantity, price, whole-sale discount share] and the total by hand.
        $sales = [
            [[['0.250', '0.50', '0.13']], '0.00'],                                                    // 0.125 - 0.13 = -0.005, free
            [[['0.500', '0.25', '0.13']], '0.00'],                                                    // the case of issue 557
            [[['0.250', '0.50', '0.13'], ['1.000', '0.50', '0.49'], ['0.250', '0.50', '0.12']], '0.01'], // 0.75 - 0.74
            [[['1.000', '-5.00', '0.00']], '-5.00'],                                                  // a negative price keeps its amount
            [[['-1.000', '-5.00', '0.00']], '5.00'],
            [[['-0.010', '0.50', '-0.01']], '0.00'],                                                  // -0.005 + 0.01 = 0.005, nothing left
        ];

        foreach ($sales as $index => [$lines, $expected]) {
            $cart = [];

            foreach ($lines as $key => [$quantity, $price, $share]) {
                $cart[$key + 1] = $this->cartLine($this->item_id, $quantity, $price, $key + 1, ['sale_discount_share' => $share]);
            }
            session()->set('sales_cart', $cart);
            $this->assertSame($expected, (string) (new Sale_lib())->get_totals([])['total'], 'till ' . $index);

            $day     = '2036-04-' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
            $sale_id = $this->saveSale(array_map(static fn (array $line): array => ['quantity' => $line[0], 'price' => $line[1]], $lines), $expected, $day, null);

            foreach ($lines as $key => [, , $share]) {
                $this->database->table('sales_items')->where(['sale_id' => $sale_id, 'line' => $key + 1])->update(['sale_discount_share' => $share]);
            }
            $this->assertSame((float) $expected, (float) (new Sale())->get_info($sale_id)->getRowArray()['amount_due'], 'saved ' . $index);
            $this->dropReportTables();
            $this->assertSame((float) $expected, (float) (new Summary_sales())->getData($this->reportInputs($day))[0]['total'], 'summary ' . $index);
        }
    }

    /**
     * Returns no legacy gap when a receipt has no payments or an explicit cash-adjustment row.
     */
    public function testPaidDifferenceIgnoresMissingPaymentsAndCashAdjustments(): void
    {
        $without_payment = $this->saveSale([['quantity' => '0.250', 'price' => '0.50']], '0.13', self::REPORT_DAY, null);
        $this->database->table('sales_payments')->where('sale_id', $without_payment)->delete();
        $this->assertSame('0.00', (new Sale())->get_paid_difference($without_payment));

        $with_adjustment = $this->saveSale([['quantity' => '0.250', 'price' => '0.50']], '0.12', self::REPORT_DAY, null);
        $this->database->table('sales_payments')->where('sale_id', $with_adjustment)->update(['cash_adjustment' => 1]);
        $this->assertSame('0.00', (new Sale())->get_paid_difference($with_adjustment));
    }

    /**
     * Rounds a typed 0.995 cash amount half up before Sale_lib stores the payment.
     */
    public function testTypedCashPaymentOfNineHundredNinetyFiveThousandthsSavesOneDollar(): void
    {
        $controller = $this->getMockBuilder(SalesController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['validate'])
            ->getMock();
        $controller->method('validate')->willReturn(true);
        $request = new IncomingRequest(new App(), new URI('/sales/addPaymentAndComplete'), null, new UserAgent());
        $request->setGlobal('post', ['amount_tendered' => '0.995']);
        $request->setGlobal('request', ['amount_tendered' => '0.995']);
        $library    = new Sale_lib();
        $reflection = new ReflectionClass(SalesController::class);
        $reflection->getProperty('request')->setValue($controller, $request);
        $reflection->getProperty('session')->setValue($controller, session());
        $reflection->getProperty('sale_lib')->setValue($controller, $library);

        $method = $reflection->getMethod('recordPayment');
        $method->setAccessible(true);
        $method->invoke($controller);

        $this->assertSame('1.00', $library->get_payments()[lang('Sales.cash')]['payment_amount']);
    }

    /**
     * Sends the register's one-press endpoint through payment, completion, and printed line display in both layouts.
     */
    public function testOnePressHalfCentPaymentCompletesInBothLayouts(): void
    {
        bcscale(4);

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();
            $library->set_mode('sale');
            $library->set_sale_type(SALE_TYPE_POS);
            session()->set('sales_cart', [1 => $this->cartLine($this->item_id, '0.250', '0.50', 1)]);
            session()->set('sales_payments', []);
            session()->set('sale_id', NEW_ENTRY);
            session()->set('sales_location', $this->location_id);
            $request = new IncomingRequest(new App(), new URI('/sales/addPaymentAndComplete'), null, new UserAgent());
            $request->setGlobal('post', ['amount_tendered' => '0.13']);
            $request->setGlobal('request', ['amount_tendered' => '0.13']);
            $controller = new SalesController();
            $controller->initController($request, service('response'), service('logger'));
            $buffer_level = ob_get_level();
            ob_start();

            try {
                $controller->postAddPaymentAndComplete();
            } finally {
                while (ob_get_level() > $buffer_level) {
                    ob_end_clean();
                }
            }

            $sale_id          = (int) $this->database->table('sales')->selectMax('sale_id', 'sale_id')->get()->getRow()->sale_id;
            $this->sale_ids[] = $sale_id;
            $saved_payment    = $this->database->table('sales_payments')->where('sale_id', $sale_id)->get()->getRowArray();
            $this->assertSame('0.13', (string) $saved_payment['payment_amount'], $layout);
            $this->assertSame(0.13, (float) (new Sale())->get_info($sale_id)->getRowArray()['amount_due'], $layout);

            $reflection = new ReflectionClass(SalesController::class);
            $method     = $reflection->getMethod('readSaleDataThroughSession');
            $method->setAccessible(true);
            $page = view('sales/receipt_default', $method->invoke($controller, $sale_id, true));
            $row  = substr($page, (int) strpos($page, 'Half-cent fixture'));
            $this->assertSame(1, preg_match('/<td class="total-value">(.*?)<\/td>/s', $row, $total_cell), $layout);
            $this->assertStringContainsString('0.13', strip_tags($total_cell[1]), $layout);
        }
    }

    /**
     * Checks saved quantity and percent precision, cart totals, and held-sale reopen in both till layouts.
     */
    public function testAddedWeightsAndDefaultPercentAreSavedAtColumnPrecisionInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $this->database->table('items')->where('item_id', $this->item_id)->update(['unit_price' => '25.00']);

            foreach ([
                ['0.2402', '0.240', '6.00', 540_000],
                ['0.2405', '0.241', '6.03', 542_000],
            ] as [$typed, $saved_quantity, $expected_total, $expected_lbp]) {
                foreach ([0, 3] as $quantity_decimals) {
                    config(OSPOS::class)->settings['quantity_decimals'] = $quantity_decimals;
                    $library                                            = new Sale_lib();
                    $library->empty_cart();
                    $item_id  = (string) $this->item_id;
                    $discount = '0';
                    $this->assertTrue($library->add_item($item_id, $this->location_id, $typed, $discount, PERCENT), $layout . ' ' . $typed);

                    $line = $library->get_cart()[1];
                    $this->assertSame($saved_quantity, $line['quantity'], $layout . ' quantity display ' . $quantity_decimals);
                    $this->assertSame(0, bccomp($typed === '0.2402' ? '6.00' : '6.025', (string) $line['discounted_total'], 8), $layout . ' line total ' . $typed);
                    $totals = $library->get_totals([]);
                    $this->assertSame($expected_total, (string) $totals['total'], $layout . ' charged total ' . $typed);
                    $this->assertSame($expected_lbp, get_lbp_cart_totals($library->get_cart(), [], 90000)['total'], $layout . ' charged pounds ' . $typed);

                    // 240 g x 2,500 cents / 1,000 = 600 cents; 241 g gives 602.5 cents, displayed as 603.
                    $sale_id = $this->saveSale([
                        [
                            'quantity'      => (string) $line['quantity'],
                            'price'         => (string) $line['price'],
                            'discount'      => (string) $line['discount'],
                            'discount_type' => (int) $line['discount_type'],
                        ],
                    ], $expected_total, '2036-02-01', null, $expected_lbp, 90000.0);
                    $saved_line = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
                    $saved_sale = (new Sale())->get_info($sale_id)->getRowArray();
                    $this->assertSame($saved_quantity, (string) $saved_line['quantity_purchased'], $layout . ' saved quantity ' . $typed);
                    $this->assertSame(0, bccomp($expected_total, (string) $saved_sale['amount_due'], 2), $layout . ' saved total ' . $typed);
                    $this->assertSame($expected_lbp, (int) $saved_sale['lbp_total'], $layout . ' saved pounds ' . $typed);
                }
            }

            $this->database->table('items')->where('item_id', $this->item_id)->update(['unit_price' => '1000.00']);
            config(OSPOS::class)->settings['default_sales_discount']      = '12.344';
            config(OSPOS::class)->settings['default_sales_discount_type'] = PERCENT;
            $library                                                      = new Sale_lib();
            $library->empty_cart();
            $item_id  = (string) $this->item_id;
            $discount = (string) config(OSPOS::class)->settings['default_sales_discount'];
            $this->assertTrue($library->add_item($item_id, $this->location_id, '1', $discount, PERCENT), $layout . ' default percent');
            $line = $library->get_cart()[1];
            $this->assertSame('12.344', $discount, 'The caller keeps the default setting value.');
            $this->assertSame('12.34', $line['discount'], $layout . ' applied default percent');
            $this->assertSame(0, bccomp('876.60', (string) $line['discounted_total'], 8), $layout . ' default discount total');
            $sale_id = $this->saveSale([
                [
                    'quantity'      => (string) $line['quantity'],
                    'price'         => (string) $line['price'],
                    'discount'      => (string) $line['discount'],
                    'discount_type' => (int) $line['discount_type'],
                ],
            ], '876.60', '2036-02-01', null, 78_894_000, 90000.0);
            $saved_line = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
            $saved_sale = (new Sale())->get_info($sale_id)->getRowArray();
            $this->assertSame('12.34', (string) $saved_line['discount'], $layout . ' saved default discount');
            $this->assertSame(0, bccomp('876.60', (string) $saved_sale['amount_due'], 2), $layout . ' saved default total');
        }
    }

    public function testHeldSaleReopensWithSavedWeightAndPercentAndKeepsFixedDiscount(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $this->database->table('items')->where('item_id', $this->item_id)->update(['unit_price' => '50.00']);
            $sale_id = $this->saveSale([
                ['quantity' => '0.240', 'price' => '50.00', 'discount' => '12.35'],
            ], '10.52', '2036-02-01', null, 947_000, 90000.0, status: SUSPENDED);

            $library = new Sale_lib();
            $library->copy_entire_sale($sale_id);
            $line = $library->get_cart()[1];
            $this->assertSame('0.240', $line['quantity'], $layout . ' held quantity');
            $this->assertSame('12.35', $line['discount'], $layout . ' held percent');
            $this->assertSame('10.52', (string) $library->get_totals([])['total'], $layout . ' held total');

            $this->database->table('items')->where('item_id', $this->item_id)->update(['unit_price' => '10.00']);
            $fixed_sale_id = $this->saveSale([
                ['quantity' => '1', 'price' => '10.00', 'discount' => '1.23', 'discount_type' => FIXED],
            ], '8.77', '2036-02-01', null, 789_000, 90000.0, status: SUSPENDED);
            $library->copy_entire_sale($fixed_sale_id);
            $fixed_line = $library->get_cart()[1];
            $this->assertSame('1.23', $fixed_line['discount'], $layout . ' copied fixed discount');
            $this->assertSame(FIXED, (int) $fixed_line['discount_type'], $layout . ' copied fixed discount type');
        }
    }

    /**
     * Creates a no-tax item fixture for cart and saved-report calculations.
     */
    private function createItem(): int
    {
        $item_data = [
            'name'                  => 'Half-cent fixture',
            'category'              => 'Half-cent',
            'supplier_id'           => null,
            'item_number'           => 'half-cent-' . bin2hex(random_bytes(5)),
            'description'           => 'Half-cent test item',
            'cost_price'            => '0.50',
            'unit_price'            => '1.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_NO_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'Each',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create the half-cent test item.');
        }

        return (int) $item_data['item_id'];
    }

    /**
     * Adds an 11% item TVA row so get_total() and get_totals() can be compared with included and added tax.
     */
    private function addTaxRate(): void
    {
        $this->database->table('items')->where('item_id', $this->item_id)->update(['taxable' => 1, 'tax_exemption_reason' => null]);
        $taxes = [['name' => 'TVA 11', 'percent' => '11.0000']];
        $this->assertTrue((new Item_taxes())->save_value($taxes, $this->item_id));
    }

    /**
     * Builds a cart line with the values needed by Sale_lib and Lebanese-pound display helpers.
     *
     * @return array<string, mixed> The unpersisted cart line.
     */
    private function cartLine(int $item_id, string $quantity, string $price, int $line, array $overrides = []): array
    {
        $item = [
            'item_id'             => $item_id,
            'item_number'         => '',
            'name'                => 'Half-cent fixture',
            'category'            => 'Half-cent',
            'attribute_values'    => '',
            'line'                => $line,
            'stock_type'          => HAS_NO_STOCK,
            'quantity'            => $quantity,
            'price'               => $price,
            'discount'            => '0.00',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '0.00',
            'discounted_total'    => bcmul($quantity, $price, 4),
            'total'               => bcmul($quantity, $price, 4),
            'offer_id'            => null,
            'offer_discount'      => '0.00',
            'item_location'       => $this->location_id,
            'print_option'        => PRINT_YES,
            'description'         => 'Half-cent fixture',
            'serialnumber'        => '',
            'cost_price'          => '0.50',
        ];

        return array_merge($item, $overrides);
    }

    /**
     * Saves a completed receipt with optional included TVA, saved cash change, pound total, and report date.
     *
     * @param list<array{quantity: string, price: string, line_tax?: string, discount?: string, discount_type?: int, sale_discount_share?: string}> $lines              Receipt lines to save.
     * @param string                                                                                                                                $cash_refund        Saved cash change excluded from the customer's paid amount.
     * @param string|null                                                                                                                           $sale_discount      Saved whole-sale discount value.
     * @param int|null                                                                                                                              $sale_discount_type Saved whole-sale discount type.
     * @param int                                                                                                                                   $status             Saved sale status.
     */
    private function saveSale(
        array $lines,
        string $payment,
        string $day,
        ?string $tax_total,
        ?int $lbp_total = null,
        ?float $lbp_rate = null,
        string $cash_refund = '0.00',
        ?string $sale_discount = null,
        ?int $sale_discount_type = null,
        int $status = COMPLETED,
    ): int {
        $items      = [];
        $line_taxes = [];

        foreach ($lines as $index => $line) {
            $line_number = $index + 1;
            $items[]     = [
                'item_id'             => $this->item_id,
                'line'                => $line_number,
                'description'         => 'Half-cent fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => (string) ($line['discount'] ?? '0.00'),
                'discount_type'       => (int) ($line['discount_type'] ?? PERCENT),
                'sale_discount_share' => (string) ($line['sale_discount_share'] ?? '0.00'),
                'cost_price'          => '0.50',
                'price'               => $line['price'],
                'item_location'       => $this->location_id,
                'print_option'        => PRINT_YES,
            ];
            if (isset($line['line_tax'])) {
                $line_taxes[] = [
                    'item_id'           => $this->item_id,
                    'line'              => $line_number,
                    'name'              => 'TVA',
                    'percent'           => '11.0000',
                    'tax_type'          => Tax_lib::TAX_TYPE_INCLUDED,
                    'rounding_code'     => 1,
                    'cascade_sequence'  => 0,
                    'item_tax_amount'   => $line['line_tax'],
                    'sales_tax_code_id' => null,
                    'tax_category_id'   => null,
                    'jurisdiction_id'   => null,
                ];
            }
        }

        $tax_rows = $tax_total === null ? [] : [[
            'jurisdiction_id'   => null,
            'tax_category_id'   => null,
            'tax_type'          => Tax_lib::TAX_TYPE_INCLUDED,
            'tax_group'         => 'TVA',
            'sale_tax_basis'    => '0.0000',
            'sale_tax_amount'   => $tax_total,
            'print_sequence'    => 1,
            'name'              => 'TVA',
            'tax_rate'          => '11.0000',
            'sales_tax_code_id' => null,
            'rounding_code'     => 1,
        ]];
        $tax_details = [$tax_rows, $line_taxes];
        $payments    = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $payment,
            'cash_refund'     => $cash_refund,
            'cash_adjustment' => 0,
        ]];
        $status  = (string) $status;
        $sale_id = (new Sale())->save_value(
            NEW_ENTRY,
            $status,
            $items,
            NEW_ENTRY,
            $this->employee_id,
            'Half-cent fixture',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $tax_details,
            $lbp_total,
            $lbp_rate,
            $sale_discount,
            $sale_discount_type,
        );
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $day . ' 12:00:00']);

        return $sale_id;
    }

    /**
     * Saves a linked return with its historical payment amount, without running the current till return calculation.
     *
     * @param list<array{line: int, quantity: string, price: string, discount?: string, discount_type?: int, sale_discount_share?: string}> $lines Return lines linked to the receipt.
     */
    private function saveLinkedLegacyReturn(
        int $source_sale_id,
        array $lines,
        string $payment,
        ?string $sale_discount = null,
        ?int $sale_discount_type = null,
    ): int {
        $items = [];

        foreach ($lines as $line) {
            $line_number         = $line['line'];
            $items[$line_number] = $this->cartLine(
                $this->item_id,
                $line['quantity'],
                $line['price'],
                $line_number,
                [
                    'discount'            => (string) ($line['discount'] ?? '0.00'),
                    'discount_type'       => (int) ($line['discount_type'] ?? PERCENT),
                    'sale_discount_share' => (string) ($line['sale_discount_share'] ?? '0.00'),
                    'return_sale_id'      => $source_sale_id,
                    'return_line'         => $line_number,
                ],
            );
        }

        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $payment,
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]];
        $sales_taxes = [[], []];
        $status      = (string) COMPLETED;
        $sale_id     = (new Sale())->save_value(
            NEW_ENTRY,
            $status,
            $items,
            NEW_ENTRY,
            $this->employee_id,
            'Earlier half-cent return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $sales_taxes,
            null,
            null,
            $sale_discount,
            $sale_discount_type,
        );
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }

    /**
     * Reads the saved total payment for a fixture document.
     */
    private function savedPayment(int $sale_id): string
    {
        return (string) $this->database->table('sales_payments')->selectSum('payment_amount')->where('sale_id', $sale_id)->get()->getRow()->payment_amount;
    }

    /**
     * Opens one source receipt, returns each listed part, and saves the dollar and pound totals for every completed return.
     *
     * @param list<array<int, string>|string> $quantities Negative quantities that add to the receipt quantity, optionally keyed by source line.
     *
     * @return array{dollars: string, taxes: string, lbp: int} Total cash, TVA, and saved pounds returned by all parts.
     */
    private function returnInParts(int $sale_id, array $quantities): array
    {
        $refunded     = '0.00';
        $refunded_tax = '0.00';
        $refunded_lbp = 0;

        foreach ($quantities as $quantity) {
            $library = new Sale_lib();
            $library->set_mode('return');
            $library->set_sale_type(SALE_TYPE_RETURN);
            $error = null;
            $this->assertTrue($library->return_entire_sale('POS ' . $sale_id, $error), (string) $error);

            $cart  = $library->get_cart();
            $parts = is_array($quantity) ? $quantity : [$cart[array_key_first($cart)]['return_line'] => $quantity];

            foreach ($parts as $line => $line_quantity) {
                // A finished line is left out of the next part, so the cart can number the others differently.
                $line = array_search((string) $line, array_map(static fn (array $item): string => (string) $item['return_line'], $cart), true);
                $this->assertNotFalse($line, 'Missing return line');
                $item = $cart[$line];
                $library->edit_item((string) $line, (string) $item['description'], (string) $item['serialnumber'], $line_quantity, (string) $item['discount'], (string) $item['discount_type'], (string) $item['price']);
            }
            $cart     = $library->get_cart();
            $taxes    = (new Tax_lib())->get_taxes($cart);
            $total    = (string) $library->get_totals($taxes[0])['total'];
            $payments = [['payment_type' => lang('Sales.cash'), 'payment_amount' => $total, 'cash_refund' => '0.00', 'cash_adjustment' => 0]];
            $lbp      = get_lbp_cart_totals($cart, $taxes[1], '90000');
            $refunded_lbp += (int) $lbp['total'];
            $status    = (string) COMPLETED;
            $discount  = $library->get_sale_discount_details('90000');
            $return_id = (new Sale())->save_value(
                NEW_ENTRY,
                $status,
                $cart,
                NEW_ENTRY,
                $this->employee_id,
                'Half-cent return',
                null,
                null,
                null,
                SALE_TYPE_RETURN,
                $payments,
                null,
                $taxes,
                (int) $lbp['total'],
                90000.0,
                $discount['value'],
                $discount['type'],
            );
            $this->assertGreaterThan(0, $return_id);
            $this->sale_ids[] = $return_id;
            $saved_refund     = (string) $this->database->table('sales_payments')->selectSum('payment_amount')->where('sale_id', $return_id)->get()->getRow()->payment_amount;
            $refunded         = bcadd($refunded, $saved_refund, 2);
            $saved_tax        = $this->database->table('sales_taxes')->selectSum('sale_tax_amount')->where('sale_id', $return_id)->get()->getRow()->sale_tax_amount ?? '0.00';
            $refunded_tax     = bcadd($refunded_tax, (string) $saved_tax, 2);
        }

        return ['dollars' => $refunded, 'taxes' => $refunded_tax, 'lbp' => $refunded_lbp];
    }

    /**
     * Converts integer grams to a three-decimal kilogram string without floating point.
     */
    private function gramsToQuantity(int $grams): string
    {
        $magnitude = abs($grams);
        $quantity  = intdiv($magnitude, 1000) . '.' . str_pad((string) ($magnitude % 1000), 3, '0', STR_PAD_LEFT);

        return $grams < 0 ? '-' . $quantity : $quantity;
    }

    /**
     * Converts integer cents to a fixed two-decimal string for independent expected values.
     */
    private function centsToAmount(int $cents): string
    {
        $magnitude = abs($cents);
        $amount    = intdiv($magnitude, 100) . '.' . str_pad((string) ($magnitude % 100), 2, '0', STR_PAD_LEFT);

        return $cents < 0 ? '-' . $amount : $amount;
    }

    /**
     * Returns date and sale type fields accepted by all requested report models.
     */
    private function reportInputs(string $day): array
    {
        return ['start_date' => $day, 'end_date' => $day, 'sale_type' => 'complete', 'location_id' => 'all'];
    }

    /**
     * Drops report temporary tables between queries so each report reads its own fixture date range.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }
}
