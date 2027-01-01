<?php

namespace Tests;

use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Reports\Sale_batches;
use App\Models\Reports\Sales_totals;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20260926000000_sale_lbp_total.php';

/**
 * Checks batched sales report working tables and overview totals against hand-worked sale amounts.
 *
 * @internal
 */
final class BigReportsDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saleIds            = [];
    private array $savedSettings      = [];
    private mixed $savedPersonId      = null;
    private array $savedSessionLimits = [];
    private int $itemId               = 0;
    private int $locationId           = 0;
    private int $employeeId           = 0;
    private bool $testStatePrepared   = false;

    /**
     * Connects to the report test database and prepares one no-stock item for the saved sales.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper(['currency', 'locale']);

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->savedSettings           = config(OSPOS::class)->settings;
        $this->savedPersonId           = session()->get('person_id');
        $this->savedSessionLimits      = $this->database->query('SELECT @@SESSION.max_heap_table_size AS heap_size, @@SESSION.tmp_table_size AS tmp_size')->getRowArray();
        config(OSPOS::class)->settings = array_merge($this->savedSettings, [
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
        ]);

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRow();
        $employee = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($location === null || $employee === null) {
            throw new RuntimeException('Big report tests need an active location and administrator.');
        }

        $this->locationId = (int) $location->location_id;
        $this->employeeId = (int) $employee->person_id;
        session()->set('person_id', $this->employeeId);
        $this->testStatePrepared = true;
        $this->itemId            = $this->createItem();

        (new \App\Database\Migrations\Migration_sale_lbp_total(Database::forge('tests')))->up();
    }

    /**
     * Removes fixture receipts and restores the session limits, settings, and prior logged-in person.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->dropOldReportTables();

            if ($this->saleIds !== []) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
                }
            }

            if ($this->itemId > 0) {
                $this->database->table('inventory')->where('trans_items', $this->itemId)->delete();
                $this->database->table('items')->where('item_id', $this->itemId)->delete();
            }

            if ($this->savedSessionLimits !== []) {
                $this->database->query('SET SESSION max_heap_table_size = ' . (int) $this->savedSessionLimits['heap_size']);
                $this->database->query('SET SESSION tmp_table_size = ' . (int) $this->savedSessionLimits['tmp_size']);
            }
        }

        if ($this->testStatePrepared) {
            config(OSPOS::class)->settings = $this->savedSettings;
            session()->remove('person_id');
            if ($this->savedPersonId !== null) {
                session()->set('person_id', $this->savedPersonId);
            }
        }

        $this->database           = null;
        $this->saleIds            = [];
        $this->savedSettings      = [];
        $this->savedSessionLimits = [];
        $this->itemId             = 0;
        $this->locationId         = 0;
        $this->employeeId         = 0;
        $this->testStatePrepared  = false;
        parent::tearDown();
    }

    /**
     * Runs sales, tax, payment, Daily Sales, detailed sales, and overview paths with a 16 KB MEMORY limit.
     */
    public function testReportsUseBatchedDiskTablesWhenSessionMemoryIsSmall(): void
    {
        $day      = '2037-01-10';
        $oldHeap  = (int) $this->savedSessionLimits['heap_size'];
        $oldTmp   = (int) $this->savedSessionLimits['tmp_size'];
        $payments = [['payment_type' => lang('Sales.cash'), 'payment_amount' => '1.10', 'cash_refund' => '0.00', 'cash_adjustment' => 0]];

        try {
            $this->database->query('SET SESSION max_heap_table_size = 16384');
            $this->database->query('SET SESSION tmp_table_size = 16384');

            for ($index = 0; $index < 600; $index++) {
                $this->saveSale(
                    $day . ' 12:00:00',
                    [['quantity' => '1', 'price' => '1.00']],
                    $payments,
                    COMPLETED,
                    SALE_TYPE_POS,
                    [$this->saleTax('TVA', '0.10', '10')],
                    [$this->itemTax(1, 'TVA', '10', '0.10', Tax_lib::TAX_TYPE_EXCLUDED)],
                );
            }

            $inputs = $this->reportInputs($day, $day);
            $rows   = (new Summary_sales())->getData($inputs);
            $this->assertCount(1, $rows);
            $this->assertSame(600, (int) $rows[0]['sales']);
            $this->assertAmount('660.00', (string) $rows[0]['total']); // 600 receipts × ($1.00 + $0.10 TVA).

            $this->dropOldReportTables();
            $taxReport = new Summary_taxes();
            $taxRows   = $taxReport->getData($inputs);
            $taxFooter = $taxReport->getSummaryData($inputs);
            $this->assertCount(1, $taxRows);
            $this->assertSame(600, (int) $taxRows[0]['count']);
            $this->assertAmount('660.00', (string) $taxRows[0]['total']);
            $this->assertAmount('660.00', (string) $taxFooter['total']);

            $this->dropOldReportTables();
            $paymentRows = (new Summary_payments())->getData($inputs);
            $salesRows   = array_values(array_filter($paymentRows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')));
            $this->assertCount(1, $salesRows);
            $this->assertSame(600, (int) $salesRows[0]['trans_sales']);
            $this->assertAmount('660.00', (string) $salesRows[0]['trans_amount']);

            $this->dropOldReportTables();
            $saleSearch = (new Sale())->search('', $this->saleSearchFilters($day), 1, 0);
            $this->assertCount(1, $saleSearch->getResultArray());
            $this->assertAmount('1.10', (string) $saleSearch->getRow()->total);

            $this->dropOldReportTables();
            (new Sale())->create_temp_table($inputs);
            $this->assertSame(600, (int) $this->database->table('sales_items_temp')->countAllResults());

            $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable($day . ' 23:59:59', new DateTimeZone(date_default_timezone_get())), false);
            $this->assertAmount('660.00', number_format($overview['sales_today']['total'], 2, '.', ''));
        } finally {
            $this->database->query('SET SESSION max_heap_table_size = ' . $oldHeap);
            $this->database->query('SET SESSION tmp_table_size = ' . $oldTmp);
        }
    }

    /**
     * Counts 501 amount-distinct sales once across three batches, including gaps and an empty range.
     */
    public function testBatchesCountEveryMatchingSaleAcrossIdGapsAndReturnEmptyRanges(): void
    {
        $day = '2037-02-10';

        for ($amount = 1; $amount <= 501; $amount++) {
            if ($amount % 100 === 0) {
                $this->saveSale('2037-02-09 09:00:00', [['quantity' => '1', 'price' => '99.00']], [], CANCELED);
            }

            $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => number_format($amount, 2, '.', '')]]);
        }

        $inputs = $this->reportInputs($day, $day);
        $rows   = (new Summary_sales())->getData($inputs);
        $this->assertCount(1, $rows);
        $this->assertSame(501, (int) $rows[0]['sales']);
        $this->assertAmount('125751.00', (string) $rows[0]['total']); // The hand sum is 501 × (1 + 501) / 2.

        $this->dropOldReportTables();
        (new Sale())->create_temp_table($inputs);
        $this->assertSame(501, (int) $this->database->table('sales_items_temp')->countAllResults());
        $this->assertSame(501, (int) $this->database->table('sales_items_temp')->select('sale_id')->distinct()->countAllResults());

        $emptyInputs = $this->reportInputs('2037-03-01', '2037-03-01');
        $this->dropOldReportTables();
        $this->assertSame([], (new Summary_sales())->getData($emptyInputs));
        $emptyTotal = (new Sales_totals())->getTotals('2037-03-01 00:00:00', '2037-03-01 23:59:59');
        $this->assertAmount('0.00', (string) $emptyTotal[0]['total']);
    }

    /**
     * Compares the light per-sale total with Summary Sales for discounts, returns, rounding, and saved TVA forms.
     */
    public function testLightTotalsMatchSummarySalesForSavedSaleCases(): void
    {
        $day = '2037-03-20';
        $this->saveSale($day . ' 08:00:00', [['quantity' => '0.5', 'price' => '1.01']]);
        $this->saveSale($day . ' 08:05:00', [
            ['quantity' => '1', 'price' => '1.00'],
            ['quantity' => '-1', 'price' => '0.25'],
        ]);
        $this->saveSale($day . ' 08:10:00', [['quantity' => '-1', 'price' => '2.00']], [], COMPLETED, SALE_TYPE_RETURN);
        $this->saveSale($day . ' 08:15:00', [[
            'quantity'       => '2',
            'price'          => '10.00',
            'discount'       => '10.00',
            'discount_type'  => PERCENT,
            'offer_id'       => 1,
            'offer_quantity' => '2.000',
            'offer_price'    => '18.00',
        ]]);
        $this->saveSale($day . ' 08:20:00', [[
            'quantity'       => '2',
            'price'          => '10.00',
            'discount'       => '3.00',
            'discount_type'  => FIXED,
            'offer_id'       => 2,
            'offer_quantity' => '2.000',
            'offer_price'    => '17.00',
        ]]);
        $this->saveSale(
            $day . ' 08:25:00',
            [['quantity' => '1', 'price' => '5.00', 'sale_discount_share' => '1.00']],
            [],
            COMPLETED,
            SALE_TYPE_POS,
            [],
            [],
            '1.00',
            FIXED,
        );
        $this->saveSale($day . ' 08:30:00', [['quantity' => '1', 'price' => '10.00']], [
            ['payment_type' => lang('Sales.cash'), 'payment_amount' => '10.00', 'cash_refund' => '0.00', 'cash_adjustment' => 0],
            ['payment_type' => lang('Sales.cash'), 'payment_amount' => '0.02', 'cash_refund' => '0.00', 'cash_adjustment' => 1],
        ]);
        $this->saveSale(
            $day . ' 08:35:00',
            [['quantity' => '1', 'price' => '1.10']],
            [],
            COMPLETED,
            SALE_TYPE_POS,
            [$this->saleTax('TVA', '0.10', '10', Tax_lib::TAX_TYPE_INCLUDED)],
            [$this->itemTax(1, 'TVA', '10', '0.10', Tax_lib::TAX_TYPE_INCLUDED)],
        );
        $this->saveSale(
            $day . ' 08:40:00',
            [['quantity' => '1', 'price' => '1.00']],
            [],
            COMPLETED,
            SALE_TYPE_POS,
            [$this->saleTax('TVA', '0.10', '10')],
            [$this->itemTax(1, 'TVA', '10', '0.10', Tax_lib::TAX_TYPE_EXCLUDED)],
        );
        $this->saveSale(
            $day . ' 08:45:00',
            [['quantity' => '1', 'price' => '1.00']],
            [],
            COMPLETED,
            SALE_TYPE_POS,
            [],
            [$this->itemTax(1, 'TVA', '10', '0.10', Tax_lib::TAX_TYPE_EXCLUDED)],
        );
        $this->saveSale(
            $day . ' 08:50:00',
            [['quantity' => '1', 'price' => '1.10'], ['quantity' => '1', 'price' => '1.10']],
            [],
            COMPLETED,
            SALE_TYPE_POS,
            [$this->saleTax('TVA', '0.10', '10')],
            [
                $this->itemTax(1, 'TVA', '10', '0.05', Tax_lib::TAX_TYPE_INCLUDED),
                $this->itemTax(2, 'TVA', '10', '0.05', Tax_lib::TAX_TYPE_EXCLUDED),
            ],
        );
        $this->saveSale(
            $day . ' 08:52:00',
            [['quantity' => '1', 'price' => '1.10'], ['quantity' => '1', 'price' => '1.10']],
            [],
            COMPLETED,
            SALE_TYPE_POS,
            [$this->saleTax('TVA', '0.01', '10')],
            [
                $this->itemTax(1, 'TVA', '10', '0.006', Tax_lib::TAX_TYPE_INCLUDED),
                $this->itemTax(2, 'TVA', '10', '0.006', Tax_lib::TAX_TYPE_EXCLUDED),
            ],
        );
        $this->saveSale($day . ' 08:55:00', [['quantity' => '1', 'price' => '99.00']], [], SUSPENDED);
        $this->saveSale($day . ' 08:56:00', [['quantity' => '1', 'price' => '99.00']], [], CANCELED);

        $inputs  = $this->reportInputs($day, $day);
        $summary = (new Summary_sales())->getSummaryData($inputs);
        $totals  = (new Sales_totals())->getTotals($day . ' 00:00:00', $day . ' 23:59:59');

        // Hand sum: .51 + .75 - 2 + 18 + 17 + 4 + 10.02 + 1.10 + 1.10 + 1.10 + 2.25 + 2.20 = 56.03.
        // The last receipt has one cent of VAT for both lines: the included line gets it, so nothing is added on top.
        $this->assertAmount('56.03', (string) $summary['total']);
        $this->assertAmount('56.03', (string) $totals[0]['total']);

        $receipts = ['08:00' => '0.51', '08:05' => '0.75', '08:10' => '-2.00', '08:15' => '18.00', '08:20' => '17.00', '08:25' => '4.00', '08:30' => '10.02', '08:35' => '1.10', '08:40' => '1.10', '08:45' => '1.10', '08:50' => '2.25', '08:52' => '2.20', '08:55' => '0.00'];

        foreach ($receipts as $time => $expected) {
            $receipt = (new Sales_totals())->getTotals($day . ' ' . $time . ':00', $day . ' ' . $time . ':59');
            $this->assertSame($expected, bcadd((string) $receipt[0]['total'], '0', 2), $time);
        }
    }

    /**
     * Ranks a week crossing month end, chooses the earliest tied period, and returns null before any sales.
     */
    public function testBestSalesPeriodsUseOneDayPassAndPreserveTies(): void
    {
        $this->saveSale('2037-01-20 10:00:00', [['quantity' => '1', 'price' => '500000.00']]);
        $this->saveSale('2037-01-31 10:00:00', [['quantity' => '1', 'price' => '500000.00']]);
        $this->saveSale('2037-02-01 10:00:00', [['quantity' => '1', 'price' => '500000.00']]);
        $this->saveSale('2037-02-07 10:00:00', [['quantity' => '1', 'price' => '500000.00']]);

        $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable('2037-02-28 23:59:59', new DateTimeZone(date_default_timezone_get())), false);
        $this->assertSame('2037-01-20', $overview['best_sales']['day']['start']);
        $this->assertSame(500000.0, $overview['best_sales']['day']['total']);
        $this->assertSame('2037-01-26', $overview['best_sales']['week']['start']);
        $this->assertSame('2037-02-01', $overview['best_sales']['week']['end']);
        $this->assertSame(1000000.0, $overview['best_sales']['week']['total']); // Jan 31 and Feb 1 share one Monday week.
        $this->assertSame('2037-01-01', $overview['best_sales']['month']['start']); // January and February each total $1,000,000, above any sale of the seeded database.
        $this->assertSame(1000000.0, $overview['best_sales']['month']['total']);

        $emptyOverview = (new ReportsOverview())->getOverview(new DateTimeImmutable('1900-01-01 00:00:00', new DateTimeZone(date_default_timezone_get())), false);
        $this->assertSame(['day' => null, 'week' => null, 'month' => null], $emptyOverview['best_sales']);
    }

    /**
     * Rebuilds paid lines after sale data changes even when the caller drops only its existing working tables.
     */
    public function testPaidLinesDoNotStayStaleAcrossReportsOnOneConnection(): void
    {
        $day    = '2037-04-05';
        $saleId = $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => '10.00']]);
        $inputs = $this->reportInputs($day, $day);

        $first = (new Summary_sales())->getSummaryData($inputs);
        $this->assertAmount('10.00', (string) $first['total']);

        $this->database->table('sales_items')->where('sale_id', $saleId)->update(['item_unit_price' => '20.00']);
        $this->dropOldReportTables();

        $second = (new Summary_sales())->getSummaryData($inputs);
        $this->assertAmount('20.00', (string) $second['total']);
    }

    /**
     * An empty report must not leave an empty paid-lines table in place of a later full-period report.
     */
    public function testEmptyPeriodThenFullPeriodRebuildsPaidLines(): void
    {
        $day = '2037-05-06';
        $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => '10.00']]);

        $emptyInputs = $this->reportInputs('2037-05-05', '2037-05-05');
        $this->assertSame([], (new Summary_sales())->getData($emptyInputs));

        $fullInputs = $this->reportInputs($day, $day);
        $fullReport = (new Summary_sales())->getSummaryData($fullInputs);
        $this->assertAmount('10.00', (string) $fullReport['total']);
    }

    /**
     * One report object asked for two days in a row gives each day its own total, without old tables in between.
     */
    public function testTotalsFollowTheAskedDatesOnOneReportObject(): void
    {
        $this->saveSale('2037-06-01 10:00:00', [['quantity' => '1', 'price' => '10.00']]);
        $this->saveSale('2037-06-02 10:00:00', [['quantity' => '1', 'price' => '20.00']]);
        $report = new Summary_sales();

        $rows = $report->getData($this->reportInputs('2037-06-01', '2037-06-01'));
        $this->assertAmount('10.00', (string) $rows[0]['total']);
        $footer = $report->getSummaryData($this->reportInputs('2037-06-02', '2037-06-02'));
        $this->assertAmount('20.00', (string) $footer['total']);
        $this->assertSame([], $report->getData($this->reportInputs('2037-06-03', '2037-06-03')));
        $footer = $report->getSummaryData($this->reportInputs('2037-06-01', '2037-06-01'));
        $this->assertAmount('10.00', (string) $footer['total']);
    }

    /**
     * Asking for the payments report again does not add the VAT a second time, and another day gets its own sales.
     */
    public function testPaymentsReportCanRunAgainOnOneConnection(): void
    {
        foreach (['2037-06-04' => '10.00', '2037-06-05' => '20.00'] as $day => $price) {
            $this->saveSale(
                $day . ' 10:00:00',
                [['quantity' => '1', 'price' => $price]],
                [['payment_type' => lang('Sales.cash'), 'payment_amount' => bcadd($price, '1.00', 2), 'cash_refund' => '0.00', 'cash_adjustment' => 0]],
                COMPLETED,
                SALE_TYPE_POS,
                [$this->saleTax('TVA', '1.00', '10')],
                [$this->itemTax(1, 'TVA', '10', '1.00', Tax_lib::TAX_TYPE_EXCLUDED)],
            );
        }

        $totals = [];

        foreach (['2037-06-04', '2037-06-04', '2037-06-05'] as $day) {
            foreach ((new Summary_payments())->getData($this->reportInputs($day, $day)) as $row) {
                if ($row['trans_group'] === lang('Reports.trans_sales')) {
                    $totals[] = bcadd((string) $row['trans_amount'], '0', 2);
                }
            }
        }

        $this->assertSame(['11.00', '11.00', '21.00'], $totals); // Goods $10 and $20, each with $1 VAT on top.
    }

    /**
     * Searching a second day, then opening a receipt, shows that day's payment and that receipt's total.
     */
    public function testSaleSearchAndReceiptDoNotReuseAnotherDaysPayments(): void
    {
        $saleIds = [];

        foreach (['2037-06-06' => '10.00', '2037-06-07' => '20.00'] as $day => $price) {
            $saleIds[$day] = $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => $price]], [
                ['payment_type' => lang('Sales.cash'), 'payment_amount' => $price, 'cash_refund' => '0.00', 'cash_adjustment' => 0],
                ['payment_type' => lang('Sales.cash'), 'payment_amount' => '0.02', 'cash_refund' => '0.00', 'cash_adjustment' => 1],
            ]);
        }

        $sale = new Sale();

        foreach (['2037-06-06' => ['10.02', '10.00'], '2037-06-07' => ['20.02', '20.00']] as $day => [$total, $tendered]) {
            $row = $sale->search('', $this->saleSearchFilters($day), 10, 0)->getRowArray();
            $this->assertAmount($total, (string) $row['amount_due']);
            $this->assertAmount($tendered, (string) $row['amount_tendered']);
            $this->assertSame(1, $sale->get_found_rows('', $this->saleSearchFilters($day)));
        }

        foreach (['2037-06-07' => '20.02', '2037-06-06' => '10.02'] as $day => $total) {
            $this->assertAmount($total, (string) $sale->get_info($saleIds[$day])->getRowArray()['amount_due']);
        }

        $sale->create_temp_table(['sale_id' => $saleIds['2037-06-06']]);
        $sale->create_temp_table(['sale_id' => $saleIds['2037-06-07']]);
        $rows = $this->database->table('sales_items_temp')->get()->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertSame($saleIds['2037-06-07'], (int) $rows[0]['sale_id']);
        $this->assertAmount('20.02', (string) $rows[0]['total']);
    }

    /**
     * With prices shown in whole units, saved cash rounding keeps its cents in the light total as in Summary Sales.
     */
    public function testLightTotalKeepsSavedCashRoundingWithoutDecimals(): void
    {
        config(OSPOS::class)->settings['currency_decimals'] = 0;
        $day                                                = '2037-06-08';
        $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => '10.03']], [
            ['payment_type' => lang('Sales.cash'), 'payment_amount' => '0.02', 'cash_refund' => '0.00', 'cash_adjustment' => 1],
        ]);

        $summary = (new Summary_sales())->getSummaryData($this->reportInputs($day, $day));
        $totals  = (new Sales_totals())->getTotals($day . ' 00:00:00', $day . ' 23:59:59');
        $this->assertAmount('10.02', (string) $summary['total']); // Goods round to 10, plus 0.02 saved rounding.
        $this->assertAmount('10.02', (string) $totals[0]['total']);

        foreach (['2037-06-09' => '0.01', '2037-06-10' => '0.02'] as $saleDay => $rounding) {
            $this->saveSale($saleDay . ' 10:00:00', [['quantity' => '1', 'price' => '500000.00']], [
                ['payment_type' => lang('Sales.cash'), 'payment_amount' => $rounding, 'cash_refund' => '0.00', 'cash_adjustment' => 1],
            ]);
        }

        $now      = new DateTimeImmutable('2037-06-10 23:59:59', new DateTimeZone(date_default_timezone_get()));
        $overview = new ReportsOverview();
        $best     = $overview->getOverview($now, false)['best_sales']['day'];
        $this->assertSame('2037-06-10', $best['start']); // One cent more than the day before.
        $this->assertSame(500000.02, $best['total']);
        $this->assertSame([500000.01, 500000.02], array_slice($overview->getGraphData('day', $now)['values'], -2));
    }

    /**
     * The count of a Daily Sales request keeps the sale its list shows, also when its payment is changed in between.
     */
    public function testSaleCountReadsTheSamePaymentsAsTheList(): void
    {
        $day    = '2037-06-11';
        $saleId = $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => '10.00']], [
            ['payment_type' => lang('Sales.cash'), 'payment_amount' => '10.00', 'cash_refund' => '0.00', 'cash_adjustment' => 0],
        ]);
        $this->database->table('sales_payments')->where('sale_id', $saleId)->update(['payment_type' => lang('Sales.credit')]); // As in old sales.
        $filters = array_merge($this->saleSearchFilters($day), ['only_creditcard' => true]);
        $sale    = new Sale();

        $this->assertCount(1, $sale->search('', $filters, 10, 0)->getResultArray());
        $this->database->table('sales_payments')->where('sale_id', $saleId)->update(['payment_type' => lang('Sales.cash')]);
        $this->assertSame(1, $sale->get_found_rows('', $filters));
        $this->assertSame(0, (new Sale())->get_found_rows('', $filters)); // A new request sees the change.
    }

    /**
     * A group of sales that cannot be saved stops the report instead of leaving its sales out of the total.
     */
    public function testAFailedGroupStopsTheReport(): void
    {
        $day = '2037-06-12';
        $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => '10.00']]);
        $debug  = $this->database->DBDebug;
        $select = fn (string $where): string => 'SELECT sales.sale_id FROM ' . $this->database->prefixTable('sales') . ' AS sales WHERE ' . $where
            . (str_contains($where, 'BETWEEN 0 AND 0') ? '' : ' AND missing_column = 1');
        model(Sale_batches::class)->drop('sales_paid_lines_temp');
        $this->setPrivateProperty($this->database, 'DBDebug', false); // As in production.

        try {
            $this->expectException(DatabaseException::class);
            model(Sale_batches::class)->fill('sales_paid_lines_temp', 'PRIMARY KEY(sale_id)', "DATE(sales.sale_time) = '" . $day . "'", $select);
        } finally {
            $this->setPrivateProperty($this->database, 'DBDebug', $debug);
            model(Sale_batches::class)->drop('sales_paid_lines_temp');
        }
    }

    /**
     * Creates one no-stock item used by all database fixtures.
     */
    private function createItem(): int
    {
        $item = [
            'name'                  => 'Big report fixture ' . bin2hex(random_bytes(4)),
            'category'              => 'Big report fixture',
            'supplier_id'           => null,
            'item_number'           => 'big-report-' . bin2hex(random_bytes(5)),
            'description'           => 'Big reports database test item',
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
        if (! (new Item())->save_value($item)) {
            throw new RuntimeException('Unable to create the big report test item.');
        }

        return (int) $item['item_id'];
    }

    /**
     * Saves a report sale with explicit line, tax, payment, status, and time fields.
     *
     * @param list<array<string, mixed>> $lines      Line quantity, price, and optional discount or offer values.
     * @param list<array<string, mixed>> $payments   Saved payment rows.
     * @param list<array<string, mixed>> $salesTaxes Saved receipt-level tax rows.
     * @param list<array<string, mixed>> $itemTaxes  Saved per-line tax rows.
     */
    private function saveSale(
        string $saleTime,
        array $lines,
        array $payments = [],
        int $status = COMPLETED,
        int $saleType = SALE_TYPE_POS,
        array $salesTaxes = [],
        array $itemTaxes = [],
        ?string $saleDiscount = null,
        ?int $saleDiscountType = null,
    ): int {
        $saleStatus = (string) $status;
        $items      = [];

        foreach ($lines as $index => $line) {
            $items[] = [
                'item_id'             => $this->itemId,
                'line'                => $index + 1,
                'description'         => 'Big report fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => $line['discount'] ?? '0.00',
                'discount_type'       => $line['discount_type'] ?? PERCENT,
                'sale_discount_share' => $line['sale_discount_share'] ?? '0.00',
                'cost_price'          => '0.50',
                'price'               => $line['price'],
                'item_location'       => $this->locationId,
                'print_option'        => PRINT_YES,
                'offer_id'            => $line['offer_id'] ?? null,
                'offer_quantity'      => $line['offer_quantity'] ?? null,
                'offer_price'         => $line['offer_price'] ?? null,
                'offer_discount'      => $line['offer_discount'] ?? '0.00',
            ];
        }

        foreach ($itemTaxes as &$itemTax) {
            $itemTax['item_id'] = $this->itemId;
        }
        unset($itemTax);

        $taxes  = [$salesTaxes, $itemTaxes];
        $saleId = (new Sale())->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $this->employeeId,
            'Big report fixture',
            null,
            null,
            null,
            $saleType,
            $payments,
            null,
            $taxes,
            null,
            null,
            $saleDiscount,
            $saleDiscountType,
        );
        if ($saleId < 1) {
            throw new RuntimeException('Unable to create a big report fixture sale.');
        }

        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime]);

        return $saleId;
    }

    /**
     * Builds a saved receipt-level tax row with the requested amount and tax type.
     *
     * @return array<string, mixed> Saved sale tax row.
     */
    private function saleTax(string $name, string $amount, string $rate, int $taxType = Tax_lib::TAX_TYPE_EXCLUDED): array
    {
        return [
            'jurisdiction_id'   => null,
            'tax_category_id'   => null,
            'tax_type'          => $taxType,
            'tax_group'         => $name,
            'sale_tax_basis'    => '1.0000',
            'sale_tax_amount'   => $amount,
            'print_sequence'    => 1,
            'name'              => $name,
            'tax_rate'          => $rate,
            'sales_tax_code_id' => null,
            'rounding_code'     => 1,
        ];
    }

    /**
     * Builds a saved line tax row with a literal amount and type.
     *
     * @return array<string, mixed> Saved item tax row.
     */
    private function itemTax(int $line, string $name, string $rate, string $amount, int $taxType): array
    {
        return [
            'line'              => $line,
            'name'              => $name,
            'percent'           => $rate,
            'tax_type'          => $taxType,
            'rounding_code'     => 1,
            'cascade_sequence'  => 0,
            'item_tax_amount'   => $amount,
            'sales_tax_code_id' => null,
            'tax_category_id'   => null,
            'jurisdiction_id'   => null,
        ];
    }

    /**
     * Returns standard Summary Sales filters for one complete sale date.
     *
     * @return array{start_date: string, end_date: string, sale_type: string, location_id: string} Report filters.
     */
    private function reportInputs(string $start, string $end): array
    {
        return ['start_date' => $start, 'end_date' => $end, 'sale_type' => 'complete', 'location_id' => 'all'];
    }

    /**
     * Returns the filters consumed by Sale::search for an all-location date range.
     *
     * @return array<string, mixed> Daily Sales search filters.
     */
    private function saleSearchFilters(string $day): array
    {
        return [
            'start_date'        => $day,
            'end_date'          => $day,
            'location_id'       => 'all',
            'selected_customer' => false,
            'only_invoices'     => false,
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'only_creditcard'   => false,
            'is_valid_receipt'  => false,
        ];
    }

    /**
     * Compares report decimals at the configured currency precision.
     */
    private function assertAmount(string $expected, string $actual): void
    {
        $this->assertSame($expected, bcadd($actual, '0', 2));
    }

    /**
     * Drops only the pre-existing report tables; the paid-line table is intentionally omitted.
     */
    private function dropOldReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }
}
