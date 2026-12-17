<?php

namespace Tests;

use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Reports\Summary_discounts;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_sales_taxes;
use App\Models\Reports\Summary_taxes;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

/**
 * Covers discounts and sales tax reports with saved sales and returns.
 *
 * @internal
 */
final class DiscountAndSalesTaxReportsDatabaseTest extends CIUnitTestCase
{
    private const DISCOUNT_DAY = '2031-03-01';
    private const TAX_DAY      = '2031-04-01';
    private const FILTER_DAY   = '2031-05-01';

    private $database;
    private ?array $fixture       = null;
    private ?int $secondLocation  = null;
    private array $saleIds        = [];
    private array $savedSettings  = [];
    private bool $settingsChanged = false;

    /**
     * Connects to the test database, or skips when no database is reachable.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper('currency');

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        foreach (['currency_decimals', 'date_or_time_format', 'tax_included'] as $key) {
            $this->savedSettings[$key] = [
                'exists' => array_key_exists($key, config(OSPOS::class)->settings),
                'value'  => config(OSPOS::class)->settings[$key] ?? null,
            ];
        }

        $this->settingsChanged                                = true;
        config(OSPOS::class)->settings['currency_decimals']   = 2;
        config(OSPOS::class)->settings['date_or_time_format'] = '';
    }

    /**
     * Removes this test's rows and restores changed settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->removeFixture();
            $this->dropReportTables();
        }

        if ($this->settingsChanged) {
            foreach ($this->savedSettings as $key => $saved) {
                if ($saved['exists']) {
                    config(OSPOS::class)->settings[$key] = $saved['value'];
                } else {
                    unset(config(OSPOS::class)->settings[$key]);
                }
            }
        }

        $this->database       = null;
        $this->fixture        = null;
        $this->secondLocation = null;
        $this->saleIds        = [];
        $this->savedSettings  = [];
        parent::tearDown();
    }

    /**
     * Counts sale lines and nets percent and fixed discounts against returns.
     */
    public function testDiscountTotalsUseQuantityAndReturns(): void
    {
        $saleId = $this->saveSale(COMPLETED, SALE_TYPE_POS, [[
            'quantity'      => 10,
            'price'         => '4.75',
            'discount'      => '10.00',
            'discount_type' => PERCENT,
        ]]);
        $returnId = $this->saveSale(COMPLETED, SALE_TYPE_RETURN, [[
            'quantity'      => -10,
            'price'         => '4.75',
            'discount'      => '10.00',
            'discount_type' => PERCENT,
        ]]);
        $this->moveSaleToTime($saleId, self::DISCOUNT_DAY . ' 10:00:00');
        $this->moveSaleToTime($returnId, self::DISCOUNT_DAY . ' 11:00:00');

        $report   = new Summary_discounts();
        $complete = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'complete', PERCENT));
        $sales    = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'sales', PERCENT));
        $returns  = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'returns', PERCENT));

        $this->assertSame(4.75, (float) $sales[0]['total']);
        $this->assertSame(1, (int) $sales[0]['count']);
        $this->assertSame(0.0, (float) $complete[0]['total']);
        $this->assertSame(1, (int) $complete[0]['count']);
        $this->assertSame(-4.75, (float) $returns[0]['total']);
        $this->assertSame(0, (int) $returns[0]['count']);

        $fixedSaleId = $this->saveSale(COMPLETED, SALE_TYPE_POS, [[
            'quantity'      => 4,
            'price'         => '2.00',
            'discount'      => '0.28',
            'discount_type' => FIXED,
        ]]);
        $fixedReturnId = $this->saveSale(COMPLETED, SALE_TYPE_RETURN, [[
            'quantity'      => -4,
            'price'         => '2.00',
            'discount'      => '0.28',
            'discount_type' => FIXED,
        ]]);
        $this->moveSaleToTime($fixedSaleId, self::DISCOUNT_DAY . ' 12:00:00');
        $this->moveSaleToTime($fixedReturnId, self::DISCOUNT_DAY . ' 13:00:00');

        $fixedSale     = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'sales', FIXED));
        $fixedReturn   = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'returns', FIXED));
        $fixedComplete = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'complete', FIXED));

        $this->assertSame(1.12, (float) $fixedSale[0]['total']);
        $this->assertSame(1, (int) $fixedSale[0]['count']);
        $this->assertSame(-1.12, (float) $fixedReturn[0]['total']);
        $this->assertSame(0, (int) $fixedReturn[0]['count']);
        $this->assertSame(0.0, (float) $fixedComplete[0]['total']);
    }

    /**
     * Applies each discount and sale type filter to its matching sale only.
     */
    public function testDiscountFiltersSeparateRatesAndDiscountKinds(): void
    {
        $quoteId     = $this->saveSale(SUSPENDED, SALE_TYPE_QUOTE, [$this->line('1', '2.00', '5.00', PERCENT)]);
        $workOrderId = $this->saveSale(SUSPENDED, SALE_TYPE_WORK_ORDER, [$this->line('1', '2.00', '6.00', PERCENT)]);
        $canceledId  = $this->saveSale(CANCELED, SALE_TYPE_POS, [$this->line('1', '2.00', '7.00', PERCENT)]);
        $heldId      = $this->saveSale(SUSPENDED, SALE_TYPE_POS, [$this->line('1', '2.00', '8.00', PERCENT)]);

        foreach ([$quoteId, $workOrderId, $canceledId, $heldId] as $saleId) {
            $this->moveSaleToTime($saleId, self::DISCOUNT_DAY . ' 10:00:00');
        }

        $report        = new Summary_discounts();
        $quoteRows     = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'quotes', PERCENT));
        $workOrderRows = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'work_orders', PERCENT));
        $canceledRows  = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'canceled', PERCENT));
        $this->assertCount(1, $quoteRows);
        $this->assertCount(1, $workOrderRows);
        $this->assertCount(1, $canceledRows);
        $this->assertSame(0.1, (float) $quoteRows[0]['total']);
        $this->assertSame(0.12, (float) $workOrderRows[0]['total']);
        $this->assertSame(0.14, (float) $canceledRows[0]['total']);
        $this->assertSame([], $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'complete', PERCENT)));

        $percentSaleOne = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('2', '10.00', '5.00', PERCENT)]);
        $percentSaleTwo = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('2', '10.00', '10.00', PERCENT)]);
        $fixedSaleOne   = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('2', '10.00', '0.50', FIXED)]);
        $fixedSaleTwo   = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('2', '10.00', '1.00', FIXED)]);

        foreach ([$percentSaleOne, $percentSaleTwo, $fixedSaleOne, $fixedSaleTwo] as $saleId) {
            $this->moveSaleToTime($saleId, self::DISCOUNT_DAY . ' 12:00:00');
        }

        $percentRows = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'sales', PERCENT));
        $fixedRows   = $report->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'sales', FIXED));
        $this->assertCount(2, $percentRows);
        $this->assertCount(2, $fixedRows);
        $this->assertSame([1.0, 2.0], array_map(static fn (array $row): float => (float) $row['total'], $percentRows));
        $this->assertSame([1.0, 2.0], array_map(static fn (array $row): float => (float) $row['total'], $fixedRows));
    }

    /**
     * Rounds each weighed discount per line, as the till does, and leaves whole-sale discounts out.
     */
    public function testDiscountReportRoundsWeightedLinesAndIgnoresWholeSaleDiscounts(): void
    {
        $weighedId  = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1.255', '3.99', '15.00', PERCENT)]);
        $combinedId = $this->saveSale(
            COMPLETED,
            SALE_TYPE_POS,
            [$this->line('2', '4.75', '10.00', PERCENT, '0.50')],
            [],
            '1.00',
            PERCENT,
        );
        $this->moveSaleToTime($weighedId, self::DISCOUNT_DAY . ' 10:00:00');
        $this->moveSaleToTime($combinedId, self::DISCOUNT_DAY . ' 11:00:00');

        $rows         = (new Summary_discounts())->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'sales', PERCENT));
        $totalsByRate = [];

        foreach ($rows as $row) {
            $totalsByRate[(float) rtrim((string) $row['discount'], '%')] = [(float) $row['total'], (int) $row['count']];
        }

        $this->assertSame([0.75, 1], $totalsByRate[15.0]);
        $this->assertSame([0.95, 1], $totalsByRate[10.0]);

        // The till takes 0.02 off each of these lines, so the report shows 0.04 and not 0.03.
        $fixedId = $this->saveSale(COMPLETED, SALE_TYPE_POS, [
            $this->line('1.5', '2.00', '0.01', FIXED),
            $this->line('1.5', '2.00', '0.01', FIXED),
        ]);
        $this->moveSaleToTime($fixedId, self::DISCOUNT_DAY . ' 12:00:00');
        $fixedRows = (new Summary_discounts())->getData($this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'sales', FIXED));
        $this->assertSame([0.04, 2], [(float) $fixedRows[0]['total'], (int) $fixedRows[0]['count']]);
    }

    /**
     * Groups simple TVA rows by saved name and rate, and excludes uncompleted sales.
     */
    public function testSalesTaxReportGroupsSavedTvaAndNetsReturns(): void
    {
        $saleOne      = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('TVA', '1.10', '11.00')]);
        $saleTwo      = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('TVA', '0.60', '6.00')]);
        $exempt       = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('exempt', '0.00', '0.00')]);
        $saleToReturn = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1', '25.00')], [$this->taxRow('TVA', '2.50', '10.00', '25.0000')]);
        $return       = $this->saveSale(COMPLETED, SALE_TYPE_RETURN, [$this->line('-1', '10.00')], [$this->taxRow('TVA', '-1.00', '10.00', '-10.0000')]);
        $held         = $this->saveSale(SUSPENDED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('TVA', '50.00', '10.00', '500.0000')]);
        $canceled     = $this->saveSale(CANCELED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('TVA', '60.00', '10.00', '600.0000')]);
        $quote        = $this->saveSale(SUSPENDED, SALE_TYPE_QUOTE, [$this->line('1', '10.00')], [$this->taxRow('TVA', '70.00', '10.00', '700.0000')]);

        foreach ([$saleOne, $saleTwo, $exempt, $saleToReturn, $return, $held, $canceled, $quote] as $saleId) {
            $this->moveSaleToTime($saleId, self::TAX_DAY . ' 12:00:00');
        }

        $rows       = (new Summary_sales_taxes())->getData($this->reportInputs(self::TAX_DAY, self::TAX_DAY, 'complete'));
        $tvaRows    = array_values(array_filter($rows, static fn (array $row): bool => $row['tax_category'] === 'TVA'));
        $exemptRows = array_values(array_filter($rows, static fn (array $row): bool => $row['tax_category'] === 'exempt'));

        $this->assertCount(3, $tvaRows);
        $this->assertCount(1, $exemptRows);
        $this->assertSame(0.0, (float) $exemptRows[0]['tax']);
        $taxByRate = [];

        foreach ($tvaRows as $row) {
            $taxByRate[(float) $row['tax_rate']] = (float) $row['tax'];
        }
        ksort($taxByRate);
        $this->assertSame([6.0 => 0.6, 10.0 => 1.5, 11.0 => 1.1], $taxByRate);

        $returnOnlyId = $this->saveSale(COMPLETED, SALE_TYPE_RETURN, [$this->line('-1', '25.00')], [$this->taxRow('TVA', '-2.50', '10.00', '-25.0000')]);
        $this->moveSaleToTime($returnOnlyId, '2031-04-02 12:00:00');
        $returnRows = (new Summary_sales_taxes())->getData($this->reportInputs('2031-04-02', '2031-04-02', 'returns'));
        $this->assertCount(1, $returnRows);
        $this->assertSame('TVA', $returnRows[0]['tax_category']);
        $this->assertSame(-2.5, (float) $returnRows[0]['tax']);
    }

    /**
     * Includes both ends of a date-only range and applies exact encoded times when configured.
     */
    public function testSalesTaxReportAppliesDateAndExactTimeRanges(): void
    {
        $dateOnly = [
            ['2031-04-03 00:00:00', '1.00', '20.0000'],
            ['2031-04-03 23:59:59', '2.00', '40.0000'],
            ['2031-04-02 23:59:59', '100.00', '2000.0000'],
            ['2031-04-04 00:00:00', '200.00', '4000.0000'],
        ];

        foreach ($dateOnly as [$time, $amount, $basis]) {
            $saleId = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('TVA', $amount, '5.00', $basis)]);
            $this->moveSaleToTime($saleId, $time);
        }

        $dateRows = (new Summary_sales_taxes())->getData($this->reportInputs('2031-04-03', '2031-04-03', 'complete'));
        $this->assertCount(1, $dateRows);
        $this->assertSame(3.0, (float) $dateRows[0]['tax']);

        foreach ([
            ['2031-04-05 08:00:00', '1.00', '20.0000'],
            ['2031-04-05 07:59:59', '10.00', '200.0000'],
            ['2031-04-05 08:10:00', '2.00', '40.0000'],
            ['2031-04-05 08:10:01', '20.00', '400.0000'],
        ] as [$time, $amount, $basis]) {
            $saleId = $this->saveSale(COMPLETED, SALE_TYPE_POS, [$this->line('1', '10.00')], [$this->taxRow('TVA', $amount, '5.00', $basis)]);
            $this->moveSaleToTime($saleId, $time);
        }

        config(OSPOS::class)->settings['date_or_time_format'] = 1;
        $inputs                                               = $this->reportInputs('2031-04-05%2008%3A00%3A00', '2031-04-05%2008%3A10%3A00', 'complete');
        $timeRows                                             = (new Summary_sales_taxes())->getData($inputs);
        $this->assertCount(1, $timeRows);
        $this->assertSame(3.0, (float) $timeRows[0]['tax']);
    }

    /**
     * Keeps the sales, payment, and item tax totals after a percent-discounted partial return.
     */
    public function testExistingSalesPaymentAndTaxReportsKeepTheirTotals(): void
    {
        $savedTaxIncluded = [
            'exists' => array_key_exists('tax_included', config(OSPOS::class)->settings),
            'value'  => config(OSPOS::class)->settings['tax_included'] ?? null,
        ];
        config(OSPOS::class)->settings['tax_included'] = false;

        try {
            $saleId = $this->saveSale(
                COMPLETED,
                SALE_TYPE_POS,
                [$this->line('10', '4.75', '10.00', PERCENT, '0.00', '2.00')],
                [$this->taxRow('TVA', '4.28', '10.00', '42.7500')],
                null,
                null,
                [$this->itemTaxRow(1, 'TVA', '10.00', '4.28')],
            );
            $returnId = $this->saveSale(
                COMPLETED,
                SALE_TYPE_RETURN,
                [$this->line('-2', '4.75', '10.00', PERCENT, '0.00', '2.00')],
                [$this->taxRow('TVA', '-0.86', '10.00', '-8.5500')],
                null,
                null,
                [$this->itemTaxRow(1, 'TVA', '10.00', '-0.86')],
            );
            $this->moveSaleToTime($saleId, self::DISCOUNT_DAY . ' 10:00:00');
            $this->moveSaleToTime($returnId, self::DISCOUNT_DAY . ' 11:00:00');
            $inputs = $this->reportInputs(self::DISCOUNT_DAY, self::DISCOUNT_DAY, 'complete');

            $sales = (new Summary_sales())->getData($inputs);
            $this->assertSame(37.62, (float) $sales[0]['total']);
            $this->assertSame(18.2, (float) $sales[0]['profit']);

            $paymentRows   = (new Summary_payments())->getData($inputs);
            $salesPayments = array_values(array_filter($paymentRows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')));
            $amountsByType = array_column($salesPayments, 'trans_amount', 'trans_type');
            $this->assertSame(47.03, (float) $amountsByType[lang('Reports.code_pos')]);
            $this->assertSame(-9.41, (float) $amountsByType[lang('Sales.return')]);
            $this->assertSame(37.62, round(array_sum(array_map(static fn (array $row): float => (float) $row['trans_amount'], $salesPayments)), 2));

            $taxRows = (new Summary_taxes())->getData($inputs);
            $this->assertCount(1, $taxRows);
            $this->assertSame(3.42, (float) $taxRows[0]['tax']);
            $this->assertSame(37.62, (float) $taxRows[0]['total']);
        } finally {
            if ($savedTaxIncluded['exists']) {
                config(OSPOS::class)->settings['tax_included'] = $savedTaxIncluded['value'];
            } else {
                unset(config(OSPOS::class)->settings['tax_included']);
            }
        }
    }

    /**
     * Applies every sale type and stock location to both tax reports, with hand-checked TVA for each choice.
     */
    public function testTaxReportsFollowSaleTypeAndLocation(): void
    {
        [$shop, $depot] = $this->useTwoLocations();

        $this->saveTaxedSale(COMPLETED, SALE_TYPE_POS, [
            [$shop, '1', '4.75', '11'],
            [$depot, '1', '4.80', '11'],
            [$shop, '1', '10.00', 'exempt'],
            [$depot, '1', '3.00', null],
        ]);
        $this->saveTaxedSale(COMPLETED, SALE_TYPE_INVOICE, [[$shop, '1', '10.00', '5']]);
        $this->saveTaxedSale(COMPLETED, SALE_TYPE_RETURN, [[$shop, '-1', '4.75', '11']]);
        $this->saveTaxedSale(SUSPENDED, SALE_TYPE_QUOTE, [[$shop, '1', '20.00', '11']]);
        $this->saveTaxedSale(SUSPENDED, SALE_TYPE_WORK_ORDER, [[$depot, '1', '30.00', '11']]);
        $this->saveTaxedSale(CANCELED, SALE_TYPE_POS, [[$shop, '1', '40.00', '11']]);
        $this->saveTaxedSale(SUSPENDED, SALE_TYPE_POS, [[$shop, '1', '50.00', '11']]);

        // TVA per rate. A rate that is missing must have no row. Rate 0 is the exempt item.
        $expected = [
            'complete'    => ['all' => [0 => 0.0, 5 => 0.5, 11 => 0.53], $shop => [0 => 0.0, 5 => 0.5, 11 => 0.0], $depot => [11 => 0.53]],
            'sales'       => ['all' => [0 => 0.0, 5 => 0.5, 11 => 1.05], $shop => [0 => 0.0, 5 => 0.5, 11 => 0.52], $depot => [11 => 0.53]],
            'returns'     => ['all' => [11 => -0.52], $shop => [11 => -0.52], $depot => []],
            'quotes'      => ['all' => [11 => 2.2], $shop => [11 => 2.2], $depot => []],
            'work_orders' => ['all' => [11 => 3.3], $shop => [], $depot => [11 => 3.3]],
            'canceled'    => ['all' => [11 => 4.4], $shop => [11 => 4.4], $depot => []],
        ];

        foreach ($expected as $saleType => $locations) {
            foreach ($locations as $location => $taxes) {
                $inputs = $this->reportInputs(self::FILTER_DAY, self::FILTER_DAY, $saleType, null, (string) $location);
                $this->assertSame($taxes, $this->taxesByRate($inputs), "Taxes: {$saleType}, location {$location}");
                $this->assertSame($taxes, $this->salesTaxesByRate($inputs), "Sales Taxes: {$saleType}, location {$location}");

                // The footers must select the same sales as the Sales report.
                $sales = (new Summary_sales())->getSummaryData($inputs);
                unset($sales['lbp_total']);
                $this->assertSame($sales, (new Summary_taxes())->getSummaryData($inputs), "Taxes footer: {$saleType}, location {$location}");
                $this->assertSame($sales, (new Summary_sales_taxes())->getSummaryData($inputs), "Sales Taxes footer: {$saleType}, location {$location}");
            }
        }

        // The line without TVA has its own row, in its own location only.
        foreach ([[(string) $shop, 0], [(string) $depot, 1]] as [$location, $count]) {
            $rows = (new Summary_taxes())->getData($this->reportInputs(self::FILTER_DAY, self::FILTER_DAY, 'sales', null, $location));
            $this->assertCount($count, array_filter($rows, static fn (array $row): bool => $row['name'] === null));
        }
    }

    /**
     * Puts the missing cent in Returns, so sales and returns always add up to the unchanged combined figure.
     */
    public function testSalesAndReturnsAddUpToTheCombinedTaxes(): void
    {
        [$shop] = $this->useTwoLocations();
        $this->saveTaxedSale(COMPLETED, SALE_TYPE_POS, [[$shop, '1', '4.95', '11']]);
        $this->saveTaxedSale(COMPLETED, SALE_TYPE_RETURN, [[$shop, '-1', '1.35', '11']]);

        $inputs = fn (string $saleType): array => $this->reportInputs(self::FILTER_DAY, self::FILTER_DAY, $saleType);
        $this->assertSame([11 => 0.39], $this->taxesByRate($inputs('complete')));
        $this->assertSame([11 => 0.54], $this->taxesByRate($inputs('sales')));
        $this->assertSame([11 => -0.15], $this->taxesByRate($inputs('returns')));

        $returns = (new Summary_taxes())->getData($inputs('returns'));
        $this->assertSame([1, -1.35, -1.50], [(int) $returns[0]['count'], (float) $returns[0]['subtotal'], (float) $returns[0]['total']]);

        // Both tax reports use the same receipt-rounded amounts, including the linked return.
        $this->assertSame([11 => 0.39], $this->salesTaxesByRate($inputs('complete')));
        $this->assertSame([11 => 0.54], $this->salesTaxesByRate($inputs('sales')));
        $this->assertSame([11 => -0.15], $this->salesTaxesByRate($inputs('returns')));
    }

    /**
     * Splits the saved TVA of a discounted receipt between locations, and follows exact times.
     */
    public function testLocationsShareTheSavedTvaOfADiscountedReceipt(): void
    {
        [$shop, $depot] = $this->useTwoLocations();
        $this->saveTaxedSale(COMPLETED, SALE_TYPE_POS, [
            [$shop, '1', '10.00', '11', '1.00'],
            [$depot, '1', '5.00', '11', '0.50'],
        ], '08:00:00');
        $this->saveTaxedSale(COMPLETED, SALE_TYPE_RETURN, [
            [$shop, '-1', '10.00', '11', '-1.00'],
            [$depot, '-1', '5.00', '11', '-0.50'],
        ], '08:30:00');

        config(OSPOS::class)->settings['date_or_time_format'] = 1;
        $start                                                = rawurlencode(self::FILTER_DAY . ' 08:00:00');
        $early                                                = rawurlencode(self::FILTER_DAY . ' 08:10:00');
        $late                                                 = rawurlencode(self::FILTER_DAY . ' 08:30:00');

        foreach (['all' => 1.49, $shop => 0.99, $depot => 0.5] as $location => $tax) {
            $location = (string) $location;

            foreach (['taxesByRate', 'salesTaxesByRate'] as $report) {
                $this->assertSame([11 => $tax], $this->{$report}($this->reportInputs($start, $early, 'sales', null, $location)));
                $this->assertSame([], $this->{$report}($this->reportInputs($start, $early, 'returns', null, $location)));
                $this->assertSame([11 => -$tax], $this->{$report}($this->reportInputs($start, $late, 'returns', null, $location)));
                $this->assertSame([11 => 0.0], $this->{$report}($this->reportInputs($start, $late, 'complete', null, $location)));
            }
        }
    }

    /**
     * Returns the TVA per rate of the Taxes report, without the row for lines that have no TVA.
     *
     * @return array<int, float>
     */
    private function taxesByRate(array $inputs): array
    {
        $taxes = [];

        foreach ((new Summary_taxes())->getData($inputs) as $row) {
            if ($row['name'] !== null) {
                $taxes[(int) $row['percent']] = (float) $row['tax'];
            }
        }
        ksort($taxes);

        return $taxes;
    }

    /**
     * Returns the TVA per rate of the Sales Taxes report.
     *
     * @return array<int, float>
     */
    private function salesTaxesByRate(array $inputs): array
    {
        $taxes = [];

        foreach ((new Summary_sales_taxes())->getData($inputs) as $row) {
            $taxes[(int) $row['tax_rate']] = (float) $row['tax'];
        }
        ksort($taxes);

        return $taxes;
    }

    /**
     * Adds a second stock location and uses prices without TVA.
     *
     * @return array{0: int, 1: int} Location IDs in the order the reports share a receipt's TVA.
     */
    private function useTwoLocations(): array
    {
        config(OSPOS::class)->settings['tax_included'] = false;
        $this->database->table('stock_locations')->insert(['location_name' => 'Tax report fixture', 'deleted' => 0]);
        $this->secondLocation = (int) $this->database->insertID();

        return [$this->getFixture()['location_id'], $this->secondLocation];
    }

    /**
     * Saves a sale on the filter day with the TVA rows the till would save.
     *
     * @param list<array{0: int, 1: string, 2: string, 3: string|null, 4?: string}> $lines Location, quantity, price, rate and whole-sale discount share.
     */
    private function saveTaxedSale(int $status, int $saleType, array $lines, string $time = '12:00:00'): void
    {
        $saleLines  = [];
        $itemTaxes  = [];
        $salesTaxes = [];

        foreach ($lines as $index => $line) {
            [$location, $quantity, $price, $rate] = $line;
            $share                                = $line[4] ?? '0.00';
            $saleLines[]                          = ['location_id' => $location] + $this->line($quantity, $price, '0.00', PERCENT, $share);

            // Holding a sale saves no TVA rows.
            if ($rate === null || ($status === SUSPENDED && $saleType === SALE_TYPE_POS)) {
                continue;
            }

            $name              = $rate === 'exempt' ? 'exempt' : 'TVA';
            $percent           = $rate === 'exempt' ? '0' : $rate;
            $tax               = bcdiv(bcmul(bcsub(bcmul($quantity, $price, 4), $share, 4), $percent, 4), '100', 4);
            $itemTaxes[]       = $this->itemTaxRow($index + 1, $name, $percent, $tax);
            $salesTaxes[$rate] = $this->taxRow($name, bcadd($salesTaxes[$rate]['sale_tax_amount'] ?? '0', $tax, 4), $percent);
        }

        foreach ($salesTaxes as &$salesTax) {
            $salesTax['sale_tax_amount'] = (string) round((float) $salesTax['sale_tax_amount'], 2);
        }
        unset($salesTax);

        $saleId = $this->saveSale($status, $saleType, $saleLines, array_values($salesTaxes), null, null, $itemTaxes);
        $this->moveSaleToTime($saleId, self::FILTER_DAY . ' ' . $time);
    }

    /**
     * Drops the temporary tables the reports keep for the length of a request.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Builds one report line with the requested price and discount.
     *
     * @return array<string, mixed>
     */
    private function line(string $quantity, string $price, string $discount = '0.00', int $discountType = PERCENT, string $saleDiscountShare = '0.00', string $costPrice = '0.50'): array
    {
        return [
            'quantity'            => $quantity,
            'price'               => $price,
            'discount'            => $discount,
            'discount_type'       => $discountType,
            'sale_discount_share' => $saleDiscountShare,
            'cost_price'          => $costPrice,
        ];
    }

    /**
     * Saves a sale and remembers its ID for cleanup.
     *
     * @param list<array<string, mixed>> $lines      Sale item lines.
     * @param list<array<string, mixed>> $salesTaxes Saved tax summary rows.
     * @param list<array<string, mixed>> $itemTaxes  Saved item tax rows.
     */
    private function saveSale(int $status, int $saleType, array $lines, array $salesTaxes = [], ?string $saleDiscount = null, ?int $saleDiscountType = null, array $itemTaxes = []): int
    {
        $fixture    = $this->getFixture();
        $saleStatus = (string) $status;
        $items      = [];

        foreach ($lines as $index => $line) {
            $items[] = [
                'item_id'             => $fixture['item_id'],
                'line'                => $index + 1,
                'description'         => 'Discount and tax report fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => $line['discount'] ?? '0.00',
                'discount_type'       => $line['discount_type'] ?? PERCENT,
                'sale_discount_share' => $line['sale_discount_share'] ?? '0.00',
                'cost_price'          => $line['cost_price'] ?? '0.50',
                'price'               => $line['price'],
                'item_location'       => $line['location_id'] ?? $fixture['location_id'],
                'print_option'        => PRINT_YES,
            ];
        }

        foreach ($itemTaxes as &$itemTax) {
            $itemTax['item_id'] = $fixture['item_id'];
        }
        unset($itemTax);

        $taxes   = [$salesTaxes, $itemTaxes];
        $savedId = (new Sale())->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            1,
            'Discount and tax report test',
            null,
            null,
            null,
            $saleType,
            [],
            null,
            $taxes,
            null,
            null,
            $saleDiscount,
            $saleDiscountType,
        );

        $this->assertGreaterThan(0, $savedId);
        $this->saleIds[] = $savedId;

        return $savedId;
    }

    /**
     * Makes a saved simple tax row with no destination IDs.
     *
     * @return array<string, mixed>
     */
    private function taxRow(string $name, string $amount, string $rate, string $basis = '10.0000'): array
    {
        return [
            'jurisdiction_id'   => null,
            'tax_category_id'   => null,
            'tax_type'          => Tax_lib::TAX_TYPE_EXCLUDED,
            'tax_group'         => $name,
            'sale_tax_basis'    => $basis,
            'sale_tax_amount'   => $amount,
            'print_sequence'    => 1,
            'name'              => $name,
            'tax_rate'          => $rate,
            'sales_tax_code_id' => null,
            'rounding_code'     => 1,
        ];
    }

    /**
     * Makes a saved item tax row for the unchanged TVA summary checks.
     *
     * @return array<string, mixed>
     */
    private function itemTaxRow(int $line, string $name, string $percent, string $amount): array
    {
        return [
            'line'              => $line,
            'name'              => $name,
            'percent'           => $percent,
            'tax_type'          => Tax_lib::TAX_TYPE_EXCLUDED,
            'rounding_code'     => 1,
            'cascade_sequence'  => 0,
            'item_tax_amount'   => $amount,
            'sales_tax_code_id' => null,
            'tax_category_id'   => null,
            'jurisdiction_id'   => null,
        ];
    }

    /**
     * Moves a sale to a fixed future time for stable report results.
     */
    private function moveSaleToTime(int $saleId, string $time): void
    {
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $time]);
    }

    /**
     * Builds the report input values.
     *
     * @return array<string, mixed>
     */
    private function reportInputs(string $startDate, string $endDate, string $saleType, ?int $discountType = null, string $location = 'all'): array
    {
        $inputs = [
            'start_date'  => $startDate,
            'end_date'    => $endDate,
            'sale_type'   => $saleType,
            'location_id' => $location,
        ];

        if ($discountType !== null) {
            $inputs['discount_type'] = $discountType;
        }

        return $inputs;
    }

    /**
     * Creates one untracked item in the first active stock location.
     *
     * @return array{item_id: int, location_id: int}
     */
    private function getFixture(): array
    {
        if ($this->fixture !== null) {
            return $this->fixture;
        }

        $location = $this->database->table('stock_locations')
            ->where('deleted', 0)
            ->orderBy('location_id', 'asc')
            ->get()
            ->getRow();
        if ($location === null) {
            throw new RuntimeException('The test database has no active stock location.');
        }

        $itemData = [
            'name'                  => 'Discount and tax report fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => 'discount-tax-' . bin2hex(random_bytes(4)),
            'description'           => 'Discount and tax report fixture',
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
        if (! (new Item())->save_value($itemData)) {
            throw new RuntimeException('Unable to create the report fixture item.');
        }

        $this->fixture = [
            'item_id'     => (int) $itemData['item_id'],
            'location_id' => (int) $location->location_id,
        ];

        return $this->fixture;
    }

    /**
     * Deletes only the test's sales, related rows, and fixture item.
     */
    private function removeFixture(): void
    {
        if ($this->saleIds !== []) {
            foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
            }

            foreach ($this->saleIds as $saleId) {
                $this->database->table('inventory')->where('trans_comment', 'POS ' . $saleId)->delete();
            }
        }

        if ($this->fixture !== null) {
            $itemId = $this->fixture['item_id'];
            $this->database->table('inventory')->where('trans_items', $itemId)->delete();
            $this->database->table('item_quantities')->where('item_id', $itemId)->delete();
            $this->database->table('items_taxes')->where('item_id', $itemId)->delete();
            $this->database->table('items')->where('item_id', $itemId)->delete();
        }

        if ($this->secondLocation !== null) {
            $this->database->table('stock_locations')->where('location_id', $this->secondLocation)->delete();
        }
    }
}
