<?php

namespace Tests;

use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_sales_taxes;
use App\Models\Reports\Summary_taxes;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Covers report rounding and historical TVA behavior using the tax saved with each sale.
 *
 * @internal
 */
final class SavedTvaReportsDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DAY = '2036-02-01';

    private $database;
    private ?array $fixture      = null;
    private ?int $secondLocation = null;
    private array $saleIds       = [];
    private array $savedSettings = [];
    private mixed $savedPersonId = null;
    private int $savedBcscale    = 0;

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

        $this->savedSettings           = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_merge($this->savedSettings, [
            'currency_decimals'         => 2,
            'tax_decimals'              => 2,
            'quantity_decimals'         => 3,
            'date_or_time_format'       => '',
            'tax_included'              => false,
            'use_destination_based_tax' => false,
            'till_layout'               => 'shop',
            'dinner_table_enable'       => false,
            'barcode_generate_if_empty' => '0',
        ]);
        $this->savedBcscale = bcscale();
        bcscale(8);
        $this->savedPersonId = session()->get('person_id');
        $_POST               = [];
        $_FILES              = [];
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->removeFixture();
            $this->dropReportTables();
        }

        config(OSPOS::class)->settings = $this->savedSettings;
        bcscale($this->savedBcscale);
        if ($this->savedPersonId === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->savedPersonId);
        }

        foreach (['sale_id', 'sales_cart', 'sales_mode', 'sale_type', 'sales_payments', 'sales_location', 'cash_mode', 'cash_rounding'] as $key) {
            session()->remove($key);
        }

        $_POST               = [];
        $_FILES              = [];
        $this->database      = null;
        $this->fixture       = null;
        $this->saleIds       = [];
        $this->savedSettings = [];
        $this->savedBcscale  = 0;
        parent::tearDown();
    }

    /**
     * Uses whole-receipt TVA for summary, detail, and Daily Sales amounts in both till layouts.
     */
    public function testSummaryDetailedAndDailySalesUseSavedReceiptTva(): void
    {
        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $restaurant                                   = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
            ['quantity' => '1', 'price' => '0.75', 'rate' => '11', 'line_tax' => '0.0825'],
            ['quantity' => '1', 'price' => '3.99', 'rate' => '5', 'line_tax' => '0.1995'],
        ], [
            ['rate' => '11', 'amount' => '0.63'],
            ['rate' => '5', 'amount' => '0.20'],
        ], '10.57');

        config(OSPOS::class)->settings['till_layout'] = 'shop';
        $sameSaleInShop                               = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
            ['quantity' => '1', 'price' => '0.75', 'rate' => '11', 'line_tax' => '0.0825'],
            ['quantity' => '1', 'price' => '3.99', 'rate' => '5', 'line_tax' => '0.1995'],
        ], [
            ['rate' => '11', 'amount' => '0.63'],
            ['rate' => '5', 'amount' => '0.20'],
        ], '10.57');
        $threeItems = $this->saveTaxedSale([
            ['quantity' => '3', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.8250'],
        ], [['rate' => '11', 'amount' => '0.83']], '8.33');

        $twoRates = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
            ['quantity' => '1', 'price' => '3.99', 'rate' => '5', 'line_tax' => '0.1995'],
        ], [
            ['rate' => '11', 'amount' => '0.28'],
            ['rate' => '5', 'amount' => '0.20'],
        ], '6.97');

        $inputs  = $this->reportInputs();
        $summary = (new Summary_sales())->getData($inputs);
        $this->assertSame(2.97, (float) $summary[0]['tax']);
        $this->assertSame(36.44, (float) $summary[0]['total']);

        $detailed = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $detailedRows   = $detailed->getData($inputs + ['definition_ids' => []])['summary'];
        $detailedBySale = array_column($detailedRows, null, 'sale_id');
        $this->assertSame(0.83, (float) $detailedBySale[$restaurant]['tax']);
        $this->assertSame(10.57, (float) $detailedBySale[$restaurant]['total']);
        $this->assertSame(0.83, (float) $detailedBySale[$sameSaleInShop]['tax']);
        $this->assertSame(10.57, (float) $detailedBySale[$sameSaleInShop]['total']);

        $filters = [
            'start_date'        => self::REPORT_DAY,
            'end_date'          => self::REPORT_DAY,
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'selected_customer' => false,
            'only_invoices'     => false,
            'only_cash'         => false,
            'only_creditcard'   => false,
            'only_due'          => false,
            'only_check'        => false,
            'is_valid_receipt'  => false,
        ];
        $dailyRows   = (new Sale())->search('', $filters)->getResultArray();
        $dailyBySale = array_column($dailyRows, null, 'sale_id');
        $this->assertSame(10.57, (float) $dailyBySale[$restaurant]['amount_due']);
        $this->assertSame(10.57, (float) $dailyBySale[$sameSaleInShop]['amount_due']);
        $this->assertSame(8.33, (float) $dailyBySale[$threeItems]['amount_due']);
        $this->assertSame(6.97, (float) $dailyBySale[$twoRates]['amount_due']);
        $this->assertSame(36.44, round(array_sum(array_column($dailyRows, 'amount_due')), 2));

        helper('tabular');
        $footer = get_sale_data_last_row((new Sale())->search('', $filters));
        $this->assertSame(to_currency('36.44'), $footer['amount_due']);

        $period = (new ReportsOverview())->getReceiptData(
            new DateTimeImmutable(self::REPORT_DAY . ' 00:00:00'),
            new DateTimeImmutable(self::REPORT_DAY . ' 23:59:59'),
            false,
        );
        $this->assertSame(36.44, $period['sales_total']['total']);
    }

    /**
     * Keeps a $50.00 included receipt at $4.95 in saved and reported TVA for both till layouts.
     */
    public function testIncludedReceiptTvaAgreesAcrossSavedRowsAndReportsInBothLayouts(): void
    {
        $previousScale = bcscale();
        bcscale(4);

        try {
            foreach (['shop', 'restaurant'] as $layout) {
                if ($this->saleIds !== []) {
                    $this->database->table('sales')->whereIn('sale_id', $this->saleIds)->update(['sale_time' => '2036-01-31 12:00:00']);
                }
                $this->dropReportTables();

                config(OSPOS::class)->settings['till_layout'] = $layout;
                $saleId                                       = $this->saveTaxedSale([
                    ['quantity' => '1', 'price' => '50.00', 'rate' => '11', 'line_tax' => '4.9550', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
                ], [
                    ['rate' => '11', 'amount' => '4.95', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
                ], '50.00');
                $location     = $this->getFixture()['location_id'];
                $savedTax     = $this->database->table('sales_taxes')->where('sale_id', $saleId)->get()->getRowArray();
                $savedLineTax = $this->database->table('sales_items_taxes')->where('sale_id', $saleId)->get()->getRowArray();

                $this->assertSame('4.9500', (string) $savedTax['sale_tax_amount']);
                $this->assertSame('4.9550', (string) $savedLineTax['item_tax_amount']);

                $inputs               = $this->reportInputs();
                $taxRows              = (new Summary_taxes())->getData($inputs);
                $tvaRow               = array_values(array_filter($taxRows, static fn (array $row): bool => $row['name'] === 'TVA'))[0];
                $locationTaxRows      = (new Summary_taxes())->getData($this->reportInputs((string) $location));
                $locationTvaRow       = array_values(array_filter($locationTaxRows, static fn (array $row): bool => $row['name'] === 'TVA'))[0];
                $salesTaxRows         = (new Summary_sales_taxes())->getData($inputs);
                $locationSalesTaxRows = (new Summary_sales_taxes())->getData($this->reportInputs((string) $location));
                $summary              = (new Summary_sales())->getData($inputs);
                $detailed             = new Detailed_sales();
                $detailed->create($inputs + ['definition_ids' => []]);
                $detailedRows   = $detailed->getData($inputs + ['definition_ids' => []])['summary'];
                $detailedBySale = array_column($detailedRows, null, 'sale_id');

                $this->assertSame(4.95, (float) $tvaRow['tax'], $layout . ' all-location TVA report');
                $this->assertSame(4.95, (float) $locationTvaRow['tax'], $layout . ' sale-location TVA report');
                $this->assertSame(4.95, round(array_sum(array_column($salesTaxRows, 'tax')), 2), $layout . ' all-location sale TVA report');
                $this->assertSame(4.95, round(array_sum(array_column($locationSalesTaxRows, 'tax')), 2), $layout . ' sale-location sale TVA report');
                $this->assertSame(4.95, (float) $summary[0]['tax'], $layout . ' summary sales report');
                $this->assertSame(4.95, (float) $detailedBySale[$saleId]['tax'], $layout . ' detailed sales data');
            }
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Reports five separate $50.00 included receipts as $24.75 of saved TVA.
     */
    public function testFiveIncludedReceiptsReportTwentyFourDollarsAndSeventyFiveCentsTva(): void
    {
        for ($sale = 0; $sale < 5; $sale++) {
            $this->saveTaxedSale([
                ['quantity' => '1', 'price' => '50.00', 'rate' => '11', 'line_tax' => '4.9550', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
            ], [
                ['rate' => '11', 'amount' => '4.95', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
            ], '50.00');
        }

        $inputs       = $this->reportInputs();
        $taxRows      = (new Summary_taxes())->getData($inputs);
        $tvaRow       = array_values(array_filter($taxRows, static fn (array $row): bool => $row['name'] === 'TVA'))[0];
        $salesTaxRows = (new Summary_sales_taxes())->getData($inputs);
        $summary      = (new Summary_sales())->getData($inputs);

        $this->assertSame(24.75, (float) $tvaRow['tax']);
        $this->assertSame(24.75, round(array_sum(array_column($salesTaxRows, 'tax')), 2));
        $this->assertSame(24.75, (float) $summary[0]['tax']);
    }

    /**
     * Keeps a historical $4.96 receipt TVA in every report even when its line row is $4.9550.
     */
    public function testHistoricalIncludedReceiptKeepsItsSavedHigherCentInReports(): void
    {
        $saleId = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '50.00', 'rate' => '11', 'line_tax' => '4.9550', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
        ], [
            ['rate' => '11', 'amount' => '4.96', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
        ], '50.00');

        $savedTax     = $this->database->table('sales_taxes')->where('sale_id', $saleId)->get()->getRowArray();
        $savedLineTax = $this->database->table('sales_items_taxes')->where('sale_id', $saleId)->get()->getRowArray();
        $inputs       = $this->reportInputs();
        $taxRows      = (new Summary_taxes())->getData($inputs);
        $salesTaxRows = (new Summary_sales_taxes())->getData($inputs);
        $summary      = (new Summary_sales())->getData($inputs);
        $detailed     = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $detailedRows   = $detailed->getData($inputs + ['definition_ids' => []])['summary'];
        $detailedBySale = array_column($detailedRows, null, 'sale_id');

        $this->assertSame('4.9600', (string) $savedTax['sale_tax_amount']);
        $this->assertSame('4.9550', (string) $savedLineTax['item_tax_amount']);
        $this->assertSame(4.96, (float) $taxRows[0]['tax']);
        $this->assertSame(4.96, round(array_sum(array_column($salesTaxRows, 'tax')), 2));
        $this->assertSame(4.96, (float) $summary[0]['tax']);
        $this->assertSame(4.96, (float) $detailedBySale[$saleId]['tax']);
    }

    /**
     * Uses the sale-level saved TVA, splits it over locations, and includes cash rounding in the tax report.
     */
    public function testTaxesRowsMatchSavedTvaLocationSplitsAndCashRounding(): void
    {
        $locationOne = $this->getFixture()['location_id'];
        $this->database->table('stock_locations')->insert(['location_name' => 'Saved TVA second location', 'deleted' => 0]);
        $this->secondLocation = (int) $this->database->insertID();

        $splitSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750', 'location_id' => $locationOne],
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750', 'location_id' => $this->secondLocation],
        ], [['rate' => '11', 'amount' => '0.55']], '5.55');

        $roundingSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.75', '0.03');

        $inputs  = $this->reportInputs();
        $taxRows = (new Summary_taxes())->getData($inputs);
        $tvaRow  = array_values(array_filter($taxRows, static fn (array $row): bool => $row['name'] === 'TVA'))[0];
        $this->assertSame(0.83, (float) $tvaRow['tax']);
        $this->assertSame(8.33, (float) $tvaRow['total']);

        $salesTaxes = (new Summary_sales_taxes())->getData($inputs);
        $this->assertSame(0.83, round(array_sum(array_column($salesTaxes, 'tax')), 2));

        $cashRow = array_values(array_filter($taxRows, static fn (array $row): bool => $row['name'] === lang('Reports.cash_rounding')))[0];
        $this->assertSame(1, (int) $cashRow['count']);
        $this->assertSame(-0.03, (float) $cashRow['subtotal']);
        $this->assertSame(0.0, (float) $cashRow['tax']);
        $this->assertSame(-0.03, (float) $cashRow['total']);
        $footer = (new Summary_taxes())->getSummaryData($inputs);

        foreach (['subtotal', 'tax', 'total'] as $column) {
            $this->assertSame(round((float) $footer[$column], 2), round(array_sum(array_column($taxRows, $column)), 2));
        }
        $secondLocationRows = (new Summary_taxes())->getData($this->reportInputs((string) $this->secondLocation));
        $this->assertCount(0, array_filter($secondLocationRows, static fn (array $row): bool => $row['name'] === lang('Reports.cash_rounding')));

        $upToFirst  = (new Summary_taxes())->getData($this->reportInputs((string) $locationOne));
        $upToSecond = (new Summary_taxes())->getData($this->reportInputs((string) $this->secondLocation));
        $firstTax   = array_sum(array_map(static fn (array $row): float => (float) $row['tax'], array_filter($upToFirst, static fn (array $row): bool => $row['name'] === 'TVA')));
        $secondTax  = array_sum(array_map(static fn (array $row): float => (float) $row['tax'], array_filter($upToSecond, static fn (array $row): bool => $row['name'] === 'TVA')));
        $this->assertSame(0.56, $firstTax);
        $this->assertSame(0.27, $secondTax);
        $this->assertSame(0.56, round(array_sum(array_column((new Summary_sales_taxes())->getData($this->reportInputs((string) $locationOne)), 'tax')), 2));
        $this->assertSame(0.27, round(array_sum(array_column((new Summary_sales_taxes())->getData($this->reportInputs((string) $this->secondLocation)), 'tax')), 2));
        $this->assertSame(0.83, round($firstTax + $secondTax, 2));

        $this->assertGreaterThan(0, $splitSale);
        $this->assertGreaterThan(0, $roundingSale);
    }

    /**
     * Falls back to rounded running item TVA for old or unusual sales without a matching sale-level row.
     */
    public function testLineTaxReportsFallBackWhenSavedSaleTaxRowIsMissing(): void
    {
        $saleId = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');
        $this->database->table('sales_taxes')->where('sale_id', $saleId)->delete();

        $inputs  = $this->reportInputs();
        $summary = (new Summary_sales())->getData($inputs);
        $this->assertSame(0.28, (float) $summary[0]['tax']);
        $this->assertSame(2.78, (float) $summary[0]['total']);

        $detailed = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $details = $detailed->getDataBySaleId($saleId);
        $this->assertSame(0.28, (float) $details['tax']);
        $this->assertSame(2.78, (float) $details['total']);

        $taxes = (new Summary_taxes())->getData($inputs);
        $this->assertSame(0.28, (float) $taxes[0]['tax']);
        $this->assertSame(2.78, (float) $taxes[0]['total']);
    }

    /**
     * Applies the selected date or exact-time range to the Taxes report and saved TVA allocation.
     */
    public function testTaxesReportHonorsExactTimeRanges(): void
    {
        $firstSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');
        $secondSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');
        $outsideSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');
        $this->database->table('sales')->where('sale_id', $firstSale)->update(['sale_time' => self::REPORT_DAY . ' 08:00:00']);
        $this->database->table('sales')->where('sale_id', $secondSale)->update(['sale_time' => self::REPORT_DAY . ' 08:10:00']);
        $this->database->table('sales')->where('sale_id', $outsideSale)->update(['sale_time' => self::REPORT_DAY . ' 08:10:01']);

        config(OSPOS::class)->settings['date_or_time_format'] = 1;
        $inputs                                               = [
            'start_date'  => rawurlencode(self::REPORT_DAY . ' 08:00:00'),
            'end_date'    => rawurlencode(self::REPORT_DAY . ' 08:10:00'),
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];
        $rows = (new Summary_taxes())->getData($inputs);
        $this->assertCount(1, $rows);
        $this->assertSame(0.56, (float) $rows[0]['tax']);
        $this->assertSame(5.56, (float) $rows[0]['total']);
    }

    /**
     * Nets a linked return from the receipt-rounded sales total for the Taxes report rate row.
     */
    public function testTaxesRateRowsUseReceiptRoundedAmountsAndNetLinkedReturns(): void
    {
        $firstExempt = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.00'],
        ], [], '2.00');
        $saleOne = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');
        $discountedSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'discount' => '10.00', 'rate' => '11', 'line_tax' => '0.2475'],
            ['quantity' => '1', 'price' => '2.50', 'discount' => '10.00', 'rate' => '11', 'line_tax' => '0.2475'],
        ], [['rate' => '11', 'amount' => '0.50']], '5.00');
        $offerLikeSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.00', 'rate' => '11', 'line_tax' => '0.2200'],
            ['quantity' => '1', 'price' => '2.00', 'rate' => '11', 'line_tax' => '0.2200'],
            ['quantity' => '1', 'price' => '2.00', 'rate' => '11', 'line_tax' => '0.2200'],
        ], [['rate' => '11', 'amount' => '0.66']], '6.66');
        $returnableSale = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');
        $return = $this->saveTaxedSale([
            ['quantity' => '-1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '-0.2750', 'return_sale_id' => $returnableSale, 'return_line' => 1],
        ], [['rate' => '11', 'amount' => '-0.28']], '-2.78', '0.00', SALE_TYPE_RETURN);
        $secondExemptLocation = $this->database->table('stock_locations')->insert(['location_name' => 'Saved TVA exempt location', 'deleted' => 0]);
        $this->secondLocation = (int) $this->database->insertID();
        $secondExempt         = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.00', 'location_id' => $this->secondLocation],
        ], [], '2.00');

        $inputs = $this->reportInputs();
        $rows   = (new Summary_taxes())->getData($inputs);
        $tva    = array_values(array_filter($rows, static fn (array $row): bool => $row['name'] === 'TVA' && (float) $row['percent'] === 11.0))[0];
        $this->assertSame(1.44, (float) $tva['tax']);
        $this->assertSame(14.44, (float) $tva['total']);

        $rowTotals = [];

        foreach (['subtotal', 'tax', 'total'] as $column) {
            $rowTotals[$column] = round(array_sum(array_column($rows, $column)), 2);
        }
        $footer = (new Summary_taxes())->getSummaryData($inputs);
        $this->assertSame(round((float) $footer['subtotal'], 2), $rowTotals['subtotal']);
        $this->assertSame(round((float) $footer['tax'], 2), $rowTotals['tax']);
        $this->assertSame(round((float) $footer['total'], 2), $rowTotals['total']);
        $this->assertSame(1.44, round(array_sum(array_column((new Summary_sales_taxes())->getData($inputs), 'tax')), 2));

        $salesRows = (new Summary_taxes())->getData($this->reportInputs());
        $this->assertCount(1, array_filter($salesRows, static fn (array $row): bool => $row['name'] === 'TVA'));
        $this->assertGreaterThan(0, $firstExempt);
        $this->assertGreaterThan(0, $saleOne);
        $this->assertGreaterThan(0, $discountedSale);
        $this->assertGreaterThan(0, $offerLikeSale);
        $this->assertGreaterThan(0, $return);
        $this->assertGreaterThan(0, $secondExempt);
    }

    /**
     * The till saves one TVA row per rate, even when a return mixes an included linked line and a new added line.
     * Included 2.50 at 11%: 0.2477; added 2.50 at 11%: 0.2750. Saved row: -0.53 (one row, first line's type).
     */
    public function testMixedIncludedAndAddedLinesShareTheSavedRateRow(): void
    {
        $this->saveTaxedSale([
            ['quantity' => '-1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '-0.2477', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
            ['quantity' => '-1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '-0.2750', 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED],
        ], [['rate' => '11', 'amount' => '-0.53', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED]], '-5.28', '0.00', SALE_TYPE_RETURN);

        $inputs = $this->reportInputs();
        $footer = (new Summary_taxes())->getSummaryData($inputs);
        $this->assertSame(-0.53, round((float) $footer['tax'], 2));
        $this->assertSame(-0.53, round(array_sum(array_column((new Summary_taxes())->getData($inputs), 'tax')), 2));
        $this->assertSame(-0.53, round(array_sum(array_column((new Summary_sales_taxes())->getData($inputs), 'tax')), 2));
    }

    /**
     * Uses each saved receipt's included or added choice after the current setting changes.
     */
    public function testReprintedReceiptUsesSavedTaxTypeAfterSettingChanges(): void
    {
        $included = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.25', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED],
        ], [['rate' => '11', 'amount' => '0.25', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED]], '2.50');
        $added = $this->saveTaxedSale([
            ['quantity' => '1', 'price' => '2.50', 'rate' => '11', 'line_tax' => '0.2750'],
        ], [['rate' => '11', 'amount' => '0.28']], '2.78');

        $saleLibrary                                   = new Sale_lib();
        config(OSPOS::class)->settings['tax_included'] = false;
        $saleLibrary->copy_entire_sale($included);
        $saleLibrary->set_customer(NEW_ENTRY);
        $this->assertSame(NEW_ENTRY, $saleLibrary->get_customer());
        $this->assertSame(1, $this->database->table('sales_items_taxes')->where('sale_id', $included)->countAllResults());
        $cart = $saleLibrary->get_cart();
        $this->assertNotEmpty($cart);
        $cartLine = reset($cart);
        $this->assertSame('2.50', (string) $cartLine['price']);
        $this->assertSame('1.000', (string) $cartLine['quantity']);
        $this->assertSame('0.00', (string) $cartLine['discount']);
        $this->assertSame(2.50, round((float) $saleLibrary->get_cart_item_total($cartLine, true), 2));
        $this->assertNotEmpty((new Sale())->get_sales_item_taxes($included, (int) $cartLine['item_id'], (int) $cartLine['line']));
        $taxes       = (new Tax_lib())->get_taxes($cart, $included);
        $includedTax = array_values($taxes[0])[0];
        $this->assertSame(Tax_lib::TAX_TYPE_INCLUDED, (string) $includedTax['tax_type']);
        $this->assertSame(0.25, round((float) $includedTax['sale_tax_amount'], 2));
        $this->assertSame(2.50, round((float) $saleLibrary->get_totals($taxes[0])['total'], 2));

        config(OSPOS::class)->settings['tax_included'] = true;
        $saleLibrary->clear_all();
        $saleLibrary->copy_entire_sale($added);
        $saleLibrary->set_customer(NEW_ENTRY);
        $cart     = $saleLibrary->get_cart();
        $taxes    = (new Tax_lib())->get_taxes($cart, $added);
        $addedTax = array_values($taxes[0])[0];
        $this->assertSame(Tax_lib::TAX_TYPE_EXCLUDED, (string) $addedTax['tax_type']);
        $this->assertSame(0.28, round((float) $addedTax['sale_tax_amount'], 2));
        $this->assertSame(2.78, round((float) $saleLibrary->get_totals($taxes[0])['total'], 2));

        $reportRows = (new Summary_taxes())->getData($this->reportInputs());
        $this->assertCount(1, $reportRows);
        $this->assertSame(4.75, (float) $reportRows[0]['subtotal']);
        $this->assertSame(0.53, (float) $reportRows[0]['tax']);
        $this->assertSame(5.28, (float) $reportRows[0]['total']);
    }

    private function saveTaxedSale(array $lines, array $taxRows, string $payment, string $cashAdjustment = '0.00', int $saleType = SALE_TYPE_POS): int
    {
        $fixture        = $this->getFixture();
        $items          = [];
        $itemTaxes      = [];
        $groupedTaxes   = [];
        $saleTypeByRate = [];

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $items[]    = [
                'item_id'             => $fixture['item_id'],
                'line'                => $lineNumber,
                'description'         => 'Saved TVA report fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => $line['discount'] ?? '0.00',
                'discount_type'       => $line['discount_type'] ?? PERCENT,
                'sale_discount_share' => $line['sale_discount_share'] ?? '0.00',
                'cost_price'          => '0.50',
                'price'               => $line['price'],
                'item_location'       => $line['location_id'] ?? $fixture['location_id'],
                'print_option'        => PRINT_YES,
                'return_sale_id'      => $line['return_sale_id'] ?? null,
                'return_line'         => $line['return_line'] ?? null,
            ];
            if (! isset($line['rate'])) {
                continue;
            }
            $rate        = (string) $line['rate'];
            $type        = (string) ($line['tax_type'] ?? Tax_lib::TAX_TYPE_EXCLUDED);
            $itemTaxes[] = [
                'item_id'           => $fixture['item_id'],
                'line'              => $lineNumber,
                'name'              => 'TVA',
                'percent'           => $rate,
                'tax_type'          => $type,
                'rounding_code'     => 1,
                'cascade_sequence'  => 0,
                'item_tax_amount'   => $line['line_tax'],
                'sales_tax_code_id' => null,
                'tax_category_id'   => null,
                'jurisdiction_id'   => null,
            ];
            $saleTypeByRate[$rate] = $type;
        }

        foreach ($taxRows as $row) {
            $rate           = (string) $row['rate'];
            $groupedTaxes[] = [
                'jurisdiction_id'   => null,
                'tax_category_id'   => null,
                'tax_type'          => (string) ($row['tax_type'] ?? $saleTypeByRate[$rate] ?? Tax_lib::TAX_TYPE_EXCLUDED),
                'tax_group'         => 'TVA',
                'sale_tax_basis'    => '0.0000',
                'sale_tax_amount'   => $row['amount'],
                'print_sequence'    => count($groupedTaxes) + 1,
                'name'              => 'TVA',
                'tax_rate'          => $rate,
                'sales_tax_code_id' => null,
                'rounding_code'     => 1,
            ];
        }

        $status   = COMPLETED;
        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $payment,
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]];
        if ($cashAdjustment !== '0.00') {
            $payments[] = [
                'payment_type'    => lang('Sales.cash_adjustment'),
                'payment_amount'  => '-' . ltrim($cashAdjustment, '-'),
                'cash_refund'     => '0.00',
                'cash_adjustment' => 1,
            ];
        }

        $taxDetails = [$groupedTaxes, $itemTaxes];
        $saleId     = (new Sale())->save_value(NEW_ENTRY, $status, $items, NEW_ENTRY, 1, 'Saved TVA report fixture', null, null, null, $saleType, $payments, null, $taxDetails);
        $this->assertGreaterThan(0, $saleId);
        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => self::REPORT_DAY . ' 12:00:00']);

        return $saleId;
    }

    private function getFixture(): array
    {
        if ($this->fixture !== null) {
            return $this->fixture;
        }

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRow();
        if ($location === null) {
            throw new RuntimeException('The saved TVA tests need an active stock location.');
        }

        $itemData = [
            'name'                  => 'Saved TVA report fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => 'saved-tva-' . bin2hex(random_bytes(4)),
            'description'           => 'Saved TVA report fixture',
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
            throw new RuntimeException('Unable to create the saved TVA fixture item.');
        }

        return $this->fixture = ['item_id' => (int) $itemData['item_id'], 'location_id' => (int) $location->location_id];
    }

    private function reportInputs(string $location = 'all'): array
    {
        return ['start_date' => self::REPORT_DAY, 'end_date' => self::REPORT_DAY, 'sale_type' => 'complete', 'location_id' => $location];
    }

    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    private function removeFixture(): void
    {
        if ($this->saleIds !== []) {
            foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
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
