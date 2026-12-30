<?php

namespace Tests;

use App\Libraries\Sale_line;
use App\Models\Item;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Checks receipt-cent line allocation and report temporary-table reuse.
 *
 * @internal
 */
final class PaidLinesDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $sale_ids           = [];
    private array $saved_settings     = [];
    private mixed $saved_person_id    = null;
    private int $location_id          = 0;
    private int $employee_id          = 0;
    private bool $test_state_prepared = false;

    /**
     * Opens the test database and prepares two no-tax items for saved sale and report checks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        helper(['currency', 'locale']);
        $this->saved_settings  = config(OSPOS::class)->settings;
        $this->saved_person_id = session()->get('person_id');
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
            throw new RuntimeException('Paid-line tests need an active location and administrator.');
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
        $this->test_state_prepared = true;
        $this->item_ids[]          = $this->createItem('A');
        $this->item_ids[]          = $this->createItem('B');
    }

    /**
     * Removes test receipts and restores settings and the prior session person.
     */
    protected function tearDown(): void
    {
        if ($this->test_state_prepared) {
            config(OSPOS::class)->settings = $this->saved_settings;
            session()->remove('person_id');
            if ($this->saved_person_id !== null) {
                session()->set('person_id', $this->saved_person_id);
            }
        }

        if ($this->database !== null) {
            $this->dropReportTables();
            $item_sales = [];

            if ($this->item_ids !== []) {
                $item_sales = $this->database->table('sales_items')->select('sale_id')->distinct()->whereIn('item_id', $this->item_ids)->get()->getResultArray();
            }

            $sale_ids = array_unique(array_merge($this->sale_ids, array_column($item_sales, 'sale_id')));
            if ($sale_ids !== []) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $sale_ids)->delete();
                }
            }

            if ($this->item_ids !== []) {
                $this->database->table('inventory')->whereIn('trans_items', $this->item_ids)->delete();

                foreach (['items_taxes', 'item_quantities', 'items'] as $table) {
                    $this->database->table($table)->whereIn('item_id', $this->item_ids)->delete();
                }
            }

            $this->dropReportTables();
        }

        parent::tearDown();
    }

    /**
     * Keeps two weighed half-cent lines equal to the receipt total of 2.01 in both till layouts.
     */
    public function testWeighedHalfCentLinesSplitTheRoundedReceiptTotal(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day                                          = $layout === 'shop' ? '2037-02-01' : '2037-02-11';
            $sale_id                                      = $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '0.201', 'price' => '5.00'],
                ['item_id' => $this->item_ids[1], 'quantity' => '0.201', 'price' => '5.00'],
            ], '2.01', $day);

            // By hand, each line is 0.201 * 5.00 = 1.005; the receipt is 2.010, or 2.01.
            $this->assertReportsForSale($sale_id, $day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '1.01'],
                ['item_id' => $this->item_ids[1], 'line' => 2, 'paid' => '1.00'],
            ], '2.01');
        }
    }

    /**
     * Keeps the saved amount of each whole-cent line in both till layouts.
     */
    public function testWholeCentLinesKeepTheirAmounts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day                                          = $layout === 'shop' ? '2037-02-02' : '2037-02-12';
            $sale_id                                      = $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '1.00'],
                ['item_id' => $this->item_ids[1], 'quantity' => '1.000', 'price' => '2.00'],
                ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '3.00'],
            ], '6.00', $day);

            // By hand, 1.00 + 2.00 + 3.00 is 6.00; every line already has whole cents.
            $this->assertReportsForSale($sale_id, $day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '1.00'],
                ['item_id' => $this->item_ids[1], 'line' => 2, 'paid' => '2.00'],
                ['item_id' => $this->item_ids[0], 'line' => 3, 'paid' => '3.00'],
            ], '6.00');
        }
    }

    /**
     * Allocates a receipt with a return and a weighed sale to its rounded total in both till layouts.
     */
    public function testReturnAndWeighedLineKeepTheReceiptTotal(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day                                          = $layout === 'shop' ? '2037-02-03' : '2037-02-13';
            $sale_id                                      = $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '-0.200', 'price' => '5.00'],
                ['item_id' => $this->item_ids[1], 'quantity' => '0.201', 'price' => '5.00'],
            ], '0.01', $day);

            // By hand, -1.000 + 1.005 = 0.005, which rounds to 0.01. The return is -1.00 and the sale gets 1.01.
            $this->assertReportsForSale($sale_id, $day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '-1.00'],
                ['item_id' => $this->item_ids[1], 'line' => 2, 'paid' => '1.01'],
            ], '0.01');
        }
    }

    /**
     * Applies an offer, percent discount, and whole-sale discount share before rounding in both till layouts.
     */
    public function testOfferPercentAndWholeSaleDiscountShareAreIncluded(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day                                          = $layout === 'shop' ? '2037-02-04' : '2037-02-14';
            $sale_id                                      = $this->saveSale([
                [
                    'item_id'             => $this->item_ids[0],
                    'quantity'            => '3.000',
                    'price'               => '0.45',
                    'discount'            => '10.00',
                    'discount_type'       => PERCENT,
                    'offer_id'            => 1,
                    'offer_quantity'      => '3.000',
                    'offer_price'         => '1.12',
                    'offer_discount'      => '0.23',
                    'sale_discount_share' => '0.01',
                ],
                ['item_id' => $this->item_ids[1], 'quantity' => '0.201', 'price' => '5.00'],
            ], '2.01', $day);

            // By hand, the offer is 3 * 0.45 - 0.23 = 1.12; 10% rounds to 0.11, then its 0.01 share leaves 1.00.
            // The weighed line is 0.201 * 5.00 = 1.005, so the receipt is 2.005, or 2.01, and that line gets 1.01.
            $this->assertReportsForSale($sale_id, $day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '1.00'],
                ['item_id' => $this->item_ids[1], 'line' => 2, 'paid' => '1.01'],
            ], '2.01');
        }
    }

    /**
     * Keeps two rows for the same item distinct by line number in both till layouts.
     */
    public function testSameItemOnTwoLinesGetsTwoPaidRows(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day                                          = $layout === 'shop' ? '2037-02-05' : '2037-02-15';
            $sale_id                                      = $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '0.201', 'price' => '5.00'],
                ['item_id' => $this->item_ids[0], 'quantity' => '0.201', 'price' => '5.00'],
            ], '2.01', $day);

            // By hand, each line is 1.005 and the receipt is 2.010, or 2.01; line 1 gets 1.01 and line 2 gets 1.00.
            $this->assertReportsForSale($sale_id, $day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '1.01'],
                ['item_id' => $this->item_ids[0], 'line' => 2, 'paid' => '1.00'],
            ], '2.01');
        }
    }

    /**
     * Shows each period's own sales for adjacent Reports Overview periods on the same connection.
     */
    public function testReportsOverviewShowsEachPeriodsOwnSales(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $first_day                                    = $layout === 'shop' ? '2037-02-06' : '2037-02-16';
            $second_day                                   = $layout === 'shop' ? '2037-02-07' : '2037-02-17';
            $first_id                                     = $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '12.34'],
            ], '12.34', $first_day);
            $second_id = $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '2.00'],
            ], '2.00', $second_day);
            $overview = new ReportsOverview();

            // By hand, the first day has 1 * 12.34 = 12.34, and the next has 1 * 2.00 = 2.00.
            $first_start = new DateTimeImmutable($first_day . ' 00:00:00');
            $first_end   = new DateTimeImmutable($first_day . ' 23:59:59');
            $first       = $overview->getReceiptData($first_start, $first_end, false);
            $this->assertSame('12.34', $this->formatAmount((string) $first['sales_total']['total']));
            $this->assertPaidRows($first_id, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '12.34'],
            ]);

            $second_start = new DateTimeImmutable($second_day . ' 00:00:00');
            $second_end   = new DateTimeImmutable($second_day . ' 23:59:59');
            $second       = $overview->getReceiptData($second_start, $second_end, false);
            $this->assertSame('2.00', $this->formatAmount((string) $second['sales_total']['total']));
            $this->assertPaidRows($second_id, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '2.00'],
            ]);

            $this->assertReportsForSale($first_id, $first_day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '12.34'],
            ], '12.34');
            $this->assertReportsForSale($second_id, $second_day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '2.00'],
            ], '2.00');
        }
    }

    /**
     * Leaves a plain sale outside the requested period out of all three report paths.
     */
    public function testSaleOutsidePeriodDoesNotEnterPaidLines(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $outside_day                                  = $layout === 'shop' ? '2037-02-08' : '2037-02-18';
            $requested_day                                = $layout === 'shop' ? '2037-02-09' : '2037-02-19';
            $this->saveSale([
                ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '7.25'],
            ], '7.25', $outside_day);
            $inputs = $this->reportInputs($requested_day);

            // By hand, the outside sale is 1 * 7.25 = 7.25, but the requested period starts the next day.
            $this->dropReportTables();
            $this->assertSame([], (new Summary_sales())->getData($inputs));

            $this->dropReportTables();
            // The payments report always has its separator row.
            $this->assertSame(['<HR>'], array_column((new Summary_payments())->getData($inputs), 'trans_group'));

            $this->dropReportTables();
            $this->assertSame([], (new Summary_taxes())->getData($inputs));
        }
    }

    /**
     * Keeps thirds of a cent until the receipt total is rounded, in both till layouts.
     */
    public function testFixedDiscountOffersKeepThirdsOfACent(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $day                                          = $layout === 'shop' ? '2037-02-20' : '2037-02-21';
            $offer                                        = [
                'item_id'        => $this->item_ids[0],
                'quantity'       => '1.000',
                'price'          => '1.00',
                'discount'       => '0.02',
                'discount_type'  => FIXED,
                'offer_id'       => 1,
                'offer_quantity' => '3.000',
                'offer_price'    => '1.00',
            ];
            $sale_id = $this->saveSale([
                $offer,
                $offer,
                $offer,
                ['item_id' => $this->item_ids[1], 'quantity' => '0.201', 'price' => '5.00'],
            ], '3.99', $day);

            // By hand, each offer line is 1.00 - 0.02 / 3 = 0.99333..., so the running totals are 0.9933, 1.9867, 2.98,
            // and 2.98 + 1.005 = 3.985. Rounded: 0.99, 1.99, 2.98, 3.99. The lines get the steps between them.
            $this->assertReportsForSale($sale_id, $day, [
                ['item_id' => $this->item_ids[0], 'line' => 1, 'paid' => '0.99'],
                ['item_id' => $this->item_ids[0], 'line' => 2, 'paid' => '1.00'],
                ['item_id' => $this->item_ids[0], 'line' => 3, 'paid' => '0.99'],
                ['item_id' => $this->item_ids[1], 'line' => 4, 'paid' => '1.01'],
            ], '3.99');
        }
    }

    /**
     * Shows the saved VAT of an old sale that has no item lines in the payments report.
     */
    public function testPaymentsReportKeepsTheVatOfASaleWithoutLines(): void
    {
        $day     = '2037-02-22';
        $sale_id = $this->saveSale([
            ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '10.00'],
        ], '1.10', $day);
        $this->database->table('sales_items')->where('sale_id', $sale_id)->delete();
        $this->database->table('sales_taxes')->insert([
            'sale_id'        => $sale_id, 'tax_type' => 1, 'tax_group' => 'TVA 11%', 'sale_tax_basis' => '10.00', 'sale_tax_amount' => '1.10',
            'print_sequence' => 0, 'name' => 'TVA', 'tax_rate' => '11.00', 'rounding_code' => 0,
        ]);

        // By hand, the goods are 0.00 and the saved VAT on top is 1.10.
        $this->dropReportTables();
        $rows = array_values(array_filter((new Summary_payments())->getData($this->reportInputs($day)), static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')));
        $this->assertSame('1.10', $this->formatAmount((string) $rows[0]['trans_amount']));
    }

    /**
     * Adds cash rounding once per sale, whatever the number of lines and payments, and nothing without rounding.
     */
    public function testCashRoundingCountsOncePerSaleWithSeveralPayments(): void
    {
        $day   = '2037-02-23';
        $lines = [
            ['item_id' => $this->item_ids[0], 'quantity' => '1.000', 'price' => '4.00'],
            ['item_id' => $this->item_ids[1], 'quantity' => '1.000', 'price' => '6.00'],
        ];
        $rounded_id = $this->saveSale($lines, '6.00', $day);
        $this->saveSale($lines, '10.00', $day);
        $unpaid_id = $this->saveSale($lines, '10.00', $day);
        $this->database->table('sales_payments')->where('sale_id', $unpaid_id)->delete();

        foreach ([['Debit Card', '4.00', 0], ['Cash adjustment', '0.03', 1]] as [$type, $amount, $adjustment]) {
            $this->database->table('sales_payments')->insert([
                'sale_id' => $rounded_id, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => '0.00', 'cash_adjustment' => $adjustment, 'employee_id' => $this->employee_id,
            ]);
        }

        // By hand, three sales of 10.00 are 30.00, and only the first has 0.03 of rounding: 30.03.
        $this->dropReportTables();
        $rows = (new Summary_sales())->getData($this->reportInputs($day));
        $this->assertSame('30.03', $this->formatAmount((string) $rows[0]['total']));

        $this->dropReportTables();
        $summary = (new Summary_sales())->getSummaryData($this->reportInputs($day));
        $this->assertSame('30.03', $this->formatAmount((string) $summary['total']));
    }

    /**
     * Adds the lines of a long sale with large prices to its exact rounded total.
     */
    public function testLongSaleWithLargePricesAddsToItsReceiptTotal(): void
    {
        $day     = '2037-02-24';
        $line    = ['item_id' => $this->item_ids[0], 'quantity' => '1.001', 'price' => '1000005.00'];
        $sale_id = $this->saveSale(array_fill(0, 120, $line), '120120600.60', $day);

        // By hand, each line is 1.001 * 1,000,005.00 = 1,001,005.005, so 120 lines are 120,120,600.60. The running totals
        // round to 1,001,005.01 and 2,002,010.01, so the lines take turns: 1,001,005.01, 1,001,005.00, and so on.
        $expected = [];

        for ($number = 1; $number <= 120; $number++) {
            $expected[] = ['item_id' => $this->item_ids[0], 'line' => $number, 'paid' => $number % 2 === 1 ? '1001005.01' : '1001005.00'];
        }
        $this->assertReportsForSale($sale_id, $day, $expected, '120120600.60');
    }

    /**
     * Checks each line's paid amount and the Sales summary, payment, and Taxes reports against hand-worked cents.
     *
     * @param list<array{item_id:int, line:int, paid:string}> $expected_paid_lines Expected ordered line amounts.
     */
    private function assertReportsForSale(int $sale_id, string $day, array $expected_paid_lines, string $expected_total): void
    {
        $inputs = $this->reportInputs($day);

        $this->dropReportTables();
        $summary_rows = (new Summary_sales())->getData($inputs);
        $this->assertCount(1, $summary_rows);
        $this->assertSame($expected_total, $this->formatAmount((string) $summary_rows[0]['total']));
        $this->assertPaidRows($sale_id, $expected_paid_lines);

        $this->dropReportTables();
        $payment_rows = (new Summary_payments())->getData($inputs);
        $sale_rows    = array_values(array_filter($payment_rows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')));
        $this->assertCount(1, $sale_rows);
        $this->assertSame($expected_total, $this->formatAmount((string) $sale_rows[0]['trans_amount']));
        $this->assertPaidRows($sale_id, $expected_paid_lines);

        $this->dropReportTables();
        $tax_rows  = (new Summary_taxes())->getData($inputs);
        $tax_total = '0.00';

        foreach ($tax_rows as $tax_row) {
            $tax_total = bcadd($tax_total, (string) $tax_row['total'], 2);
        }
        $this->assertSame($expected_total, $this->formatAmount($tax_total));
    }

    /**
     * Checks the paid amount of every line of one sale, in line order.
     *
     * @param list<array{item_id:int, line:int, paid:string}> $expected_paid_lines Expected ordered line amounts.
     */
    private function assertPaidRows(int $sale_id, array $expected_paid_lines): void
    {
        $sql = Sale_line::sql_paid_lines(
            $this->database->prefixTable('sales'),
            $this->database->prefixTable('sales_items'),
            'sales.sale_id = ' . $sale_id,
            totals_decimals(),
        );
        $rows   = $this->database->query('SELECT * FROM (' . $sql . ') AS paid_lines ORDER BY line, item_id')->getResultArray();
        $actual = array_map(fn (array $row): array => [
            'item_id' => (int) $row['item_id'],
            'line'    => (int) $row['line'],
            'paid'    => $this->formatAmount((string) $row['paid']),
        ], $rows);

        $this->assertSame($expected_paid_lines, $actual);

        foreach ($rows as $row) {
            $this->assertSame(0, bccomp((string) $row['paid'], $this->formatAmount((string) $row['paid']), 30), 'A paid amount has more than whole cents.');
        }
    }

    /**
     * Saves one completed sale with the supplied line amounts and explicit report date.
     *
     * @param list<array<string, mixed>> $lines Item lines containing item_id, quantity, price, and optional discount fields.
     */
    private function saveSale(array $lines, string $payment, string $day): int
    {
        $items = [];

        foreach ($lines as $index => $line) {
            $items[] = [
                'item_id'             => $line['item_id'],
                'line'                => $index + 1,
                'description'         => 'Paid-line fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => $line['discount'] ?? '0.00',
                'discount_type'       => $line['discount_type'] ?? PERCENT,
                'sale_discount_share' => $line['sale_discount_share'] ?? '0.0000',
                'cost_price'          => '0.50',
                'price'               => $line['price'],
                'item_location'       => $this->location_id,
                'print_option'        => PRINT_YES,
                'offer_id'            => $line['offer_id'] ?? null,
                'offer_quantity'      => $line['offer_quantity'] ?? null,
                'offer_price'         => $line['offer_price'] ?? null,
                'offer_discount'      => $line['offer_discount'] ?? '0.00',
            ];
        }

        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $payment,
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]];
        $sale_status = (string) COMPLETED;
        $sale_taxes  = [[], []];
        $sale_id     = (new Sale())->save_value(NEW_ENTRY, $sale_status, $items, NEW_ENTRY, $this->employee_id, 'Paid-line fixture', null, null, null, SALE_TYPE_POS, $payments, null, $sale_taxes);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $day . ' 12:00:00']);

        return $sale_id;
    }

    /**
     * Creates a no-tax fixture item with an independent item number.
     */
    private function createItem(string $suffix): int
    {
        $item_data = [
            'name'                  => 'Paid-line fixture ' . $suffix,
            'category'              => 'Paid-line fixture',
            'supplier_id'           => null,
            'item_number'           => 'paid-line-' . strtolower($suffix) . '-' . bin2hex(random_bytes(5)),
            'description'           => 'Paid-line database test item',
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
            throw new RuntimeException('Unable to create the paid-line test item.');
        }

        return (int) $item_data['item_id'];
    }

    /**
     * Returns the date and sale type fields accepted by the three report models.
     *
     * @return array{start_date:string, end_date:string, sale_type:string, location_id:string} Report filters.
     */
    private function reportInputs(string $day): array
    {
        return ['start_date' => $day, 'end_date' => $day, 'sale_type' => 'complete', 'location_id' => 'all'];
    }

    /**
     * Formats report output to the configured currency precision for comparisons with hand-worked cents.
     */
    private function formatAmount(string $amount): string
    {
        return bcadd($amount, '0', 2);
    }

    /**
     * Drops the temporary tables shared by sale and summary report queries.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }
}
