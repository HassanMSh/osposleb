<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Database\Migrations\Migration_sale_discount;
use App\Database\Migrations\Migration_sale_lbp_total;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_categories;
use App\Models\Reports\Summary_employees;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20260926000000_sale_lbp_total.php';
require_once APPPATH . 'Database/Migrations/20261212020001_sale_discount.php';

/**
 * Covers the saved pound total through the migration, the sale model and the sales summary report.
 *
 * @internal
 */
final class SaleLbpTotalDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DAY_ONE = '2031-03-01';
    private const REPORT_DAY_TWO = '2031-03-02';

    private $database;
    private ?array $fixture           = null;
    private array $sale_ids           = [];
    private array $extra_location_ids = [];
    private array $extra_item_ids     = [];

    /**
     * Connects to the test database and applies the migration, or skips when no database is reachable.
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

        // A failing migration must fail the test, not skip it.
        $this->migration()->up();
        $this->saleDiscountMigration()->up();
    }

    /**
     * Removes the sales and item created by the test and leaves the migration applied.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->migration()->up();
            $this->saleDiscountMigration()->up();
            $this->removeFixture();

            foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
            }
            if ($this->extra_location_ids !== []) {
                $this->database->table('stock_locations')->whereIn('location_id', $this->extra_location_ids)->delete();
            }
        }

        $this->database           = null;
        $this->fixture            = null;
        $this->sale_ids           = [];
        $this->extra_location_ids = [];
        $this->extra_item_ids     = [];
        parent::tearDown();
    }

    /**
     * Adds both columns, removes them on rollback, and can add them again.
     */
    public function testMigrationAddsAndRemovesColumns(): void
    {
        $this->assertTrue($this->database->fieldExists('lbp_total', 'sales'));
        $this->assertTrue($this->database->fieldExists('lbp_exchange_rate', 'sales'));

        if ($this->database->table('sales')->where('lbp_total IS NOT NULL')->countAllResults() > 0) {
            $this->markTestSkipped('Rolling back would erase saved pound totals in this database.');
        }

        $this->migration()->up();
        $this->migration()->down();
        $this->database->resetDataCache();
        $this->assertFalse($this->database->fieldExists('lbp_total', 'sales'));
        $this->assertFalse($this->database->fieldExists('lbp_exchange_rate', 'sales'));

        $this->migration()->down();
        $this->migration()->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('lbp_total', 'sales'));
        $this->assertTrue($this->database->fieldExists('lbp_exchange_rate', 'sales'));
    }

    /**
     * Adds, removes, and restores the discount columns without changing existing sale and line data.
     */
    public function testSaleDiscountMigrationIsIdempotentAndKeepsOldSales(): void
    {
        $active_sales  = $this->database->table('sales')->where('sale_discount IS NOT NULL')->countAllResults();
        $active_shares = $this->database->table('sales_items')->where('sale_discount_share !=', 0)->countAllResults();
        if ($active_sales > 0 || $active_shares > 0) {
            $this->markTestSkipped('Rolling back would remove saved whole-sale discounts in this database.');
        }

        $sales_before = $this->database->query('SELECT sale_id, sale_time, sale_status, sale_type, lbp_total, lbp_exchange_rate FROM ' . $this->database->prefixTable('sales') . ' ORDER BY sale_id')->getResultArray();
        $items_before = $this->database->query('SELECT sale_id, item_id, line, quantity_purchased, discount, discount_type, item_unit_price FROM ' . $this->database->prefixTable('sales_items') . ' ORDER BY sale_id, line')->getResultArray();

        try {
            $this->saleDiscountMigration()->up();
            $this->saleDiscountMigration()->down();
            $this->saleDiscountMigration()->down();
            $this->database->resetDataCache();
            $this->assertFalse($this->database->fieldExists('sale_discount', 'sales'));
            $this->assertFalse($this->database->fieldExists('sale_discount_type', 'sales'));
            $this->assertFalse($this->database->fieldExists('sale_discount_share', 'sales_items'));
            $this->saleDiscountMigration()->up();
            $this->saleDiscountMigration()->up();
            $this->database->resetDataCache();
            $this->assertTrue($this->database->fieldExists('sale_discount', 'sales'));
            $this->assertTrue($this->database->fieldExists('sale_discount_type', 'sales'));
            $this->assertTrue($this->database->fieldExists('sale_discount_share', 'sales_items'));
        } finally {
            $this->saleDiscountMigration()->up();
            $this->database->resetDataCache();
        }

        $this->assertSame($sales_before, $this->database->query('SELECT sale_id, sale_time, sale_status, sale_type, lbp_total, lbp_exchange_rate FROM ' . $this->database->prefixTable('sales') . ' ORDER BY sale_id')->getResultArray());
        $this->assertSame($items_before, $this->database->query('SELECT sale_id, item_id, line, quantity_purchased, discount, discount_type, item_unit_price FROM ' . $this->database->prefixTable('sales_items') . ' ORDER BY sale_id, line')->getResultArray());
    }

    /**
     * Stores a whole-sale share once, then returns the same sale and a fractional part with matching LL totals.
     */
    public function testSavedDiscountIsUsedForSaleReportsAndFullAndPartialReturns(): void
    {
        $sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1], 81000, 90000.0, '10.00', PERCENT, ['0.10']);
        $this->moveSaleToDay($sale_id, self::REPORT_DAY_ONE);

        $sale_row = $this->getSaleRow($sale_id);
        $item_row = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
        $info     = (new Sale())->get_info($sale_id)->getRowArray();

        $this->assertSame('10.00', (string) $sale_row['sale_discount']);
        $this->assertSame((string) PERCENT, (string) $sale_row['sale_discount_type']);
        $this->assertSame('0.10', (string) $item_row['sale_discount_share']);
        $this->assertSame('0.90', number_format((float) $info['amount_due'], 2, '.', ''));

        $summary = new Summary_sales();
        $inputs  = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'complete');
        $row     = $summary->getData($inputs)[0];
        $this->assertSame(0.9, (float) $row['total']);
        $this->assertSame(0.4, (float) $row['profit']);

        $item_row = (new Summary_items())->getData($inputs)[0];
        $this->assertSame(0.9, (float) $item_row['total']);
        $this->assertSame(0.4, (float) $item_row['profit']);

        $tax_rows = (new Summary_taxes())->getData($inputs);
        $this->assertSame(0.9, round(array_sum(array_map(static fn (array $tax_row): float => (float) $tax_row['total'], $tax_rows)), 2));

        $payment_rows = (new Summary_payments())->getData($inputs);
        $sale_row     = array_values(array_filter($payment_rows, static fn (array $payment_row): bool => $payment_row['trans_group'] === lang('Reports.trans_sales')))[0];
        $this->assertSame(0.9, (float) $sale_row['trans_amount']);

        $detailed = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $detail_row = $detailed->getDataBySaleId($sale_id);
        $this->assertSame(0.9, (float) $detail_row['total']);
        $this->assertSame(0.4, (float) $detail_row['profit']);

        $sale_library     = new Sale_lib();
        $previous_bcscale = bcscale();
        bcscale(8);

        try {
            $sale_library->set_mode('return');
            $sale_library->return_entire_sale('POS ' . $sale_id);
            $return_cart  = $sale_library->get_cart();
            $return_taxes = (new Tax_lib())->get_taxes($return_cart);
            $return_lbp   = get_lbp_cart_totals($return_cart, $return_taxes[1], '90000')['total'];

            $this->assertSame('-0.90', number_format((float) $sale_library->get_subtotal(true), 2, '.', ''));
            $this->assertSame(-81000, $return_lbp);

            $sale_library->edit_item('1', '', '', '-0.5', '0', (string) PERCENT, '1.00');
            $partial_cart  = $sale_library->get_cart();
            $partial_taxes = (new Tax_lib())->get_taxes($partial_cart);
            $partial_lbp   = get_lbp_cart_totals($partial_cart, $partial_taxes[1], '90000')['total'];

            $this->assertSame('-0.05', $partial_cart[1]['sale_discount_share']);
            $this->assertSame(-40000, $partial_lbp);
        } finally {
            bcscale($previous_bcscale);
            $sale_library->clear_all();
        }
    }

    /**
     * A fixed per-item discount applies once per unit in the TVA report, matching the saved sale total.
     */
    public function testFixedPerItemDiscountMultipliesByQuantityInTaxReport(): void
    {
        $sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [3], 270000, 90000.0, null, null, [], '0.10', FIXED);
        $this->moveSaleToDay($sale_id, self::REPORT_DAY_TWO);

        $sale_info = (new Sale())->get_info($sale_id)->getRowArray();
        $tax_rows  = (new Summary_taxes())->getData($this->reportInputs(self::REPORT_DAY_TWO, self::REPORT_DAY_TWO, 'complete'));

        $this->assertSame(2.7, (float) $sale_info['amount_due']);
        $this->assertSame(2.7, round(array_sum(array_map(static fn (array $row): float => (float) $row['total'], $tax_rows)), 2));
    }

    /**
     * The TVA report adds the tax on top of a line that has both discounts: (3 x 0.90 - 0.20) + 10%.
     */
    public function testTaxReportTotalIncludesTaxAfterBothDiscounts(): void
    {
        $sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [3], 248000, 90000.0, '18000.00', FIXED, ['0.20'], '0.10', FIXED);
        $this->moveSaleToDay($sale_id, self::REPORT_DAY_TWO);
        $line = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
        $this->database->table('sales_items_taxes')->where('sale_id', $sale_id)->delete();
        $this->database->table('sales_items_taxes')->insert([
            'sale_id'         => $sale_id,
            'item_id'         => $line['item_id'],
            'line'            => $line['line'],
            'name'            => 'TVA',
            'percent'         => '10.0000',
            'tax_type'        => Tax_lib::TAX_TYPE_EXCLUDED,
            'rounding_code'   => 1,
            'item_tax_amount' => '0.2500',
        ]);

        $tax_rows = (new Summary_taxes())->getData($this->reportInputs(self::REPORT_DAY_TWO, self::REPORT_DAY_TWO, 'complete'));
        $tax_row  = array_values(array_filter($tax_rows, static fn (array $row): bool => $row['name'] === 'TVA'))[0];

        $this->assertSame([2.5, 0.25, 2.75], [(float) $tax_row['subtotal'], (float) $tax_row['tax'], (float) $tax_row['total']]);
    }

    /**
     * Reprinting an old sale with fixed line and whole-sale discounts keeps its saved totals and pound total.
     */
    public function testFixedDiscountReceiptAndSalesReportKeepSavedTotals(): void
    {
        $sale_id    = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [3], 225000, 90000.0, '18000.00', FIXED, ['0.20'], '0.10', FIXED);
        $report_day = (new DateTimeImmutable('2037-01-01'))->modify('+' . ($sale_id % 300) . ' days')->format('Y-m-d');
        $this->moveSaleToDay($sale_id, $report_day);

        $saved_sale_row = $this->getSaleRow($sale_id);
        $sale_before    = (new Sale())->get_info($sale_id)->getRowArray();
        $item_before    = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
        $saved_settings = config(OSPOS::class)->settings;
        $saved_session  = $_SESSION ?? [];
        $saved_bcscale  = bcscale();
        bcscale(8);
        config(OSPOS::class)->settings = array_replace($saved_settings, [
            'date_or_time_format'         => '',
            'currency_decimals'           => 2,
            'lbp_exchange_rate'           => '90000',
            'receipt_template'            => 'receipt_default',
            'receipt_show_total_discount' => true,
        ]);
        $employee = $this->database->table('grants')->where('permission_id', 'config')->orderBy('person_id')->get()->getRowArray();
        $_SESSION = ['person_id' => (int) $employee['person_id']];

        try {
            $controller = new SalesController();
            $controller->initController(service('request'), service('response'), service('logger'));
            $level = ob_get_level();
            ob_start();

            try {
                $controller->getReceipt($sale_id);
                $receipt = ob_get_contents();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }

            $this->assertStringContainsString(to_currency($sale_before['amount_due']), $receipt);
            $this->assertStringContainsString(to_currency('0.10'), $receipt);
            $this->assertStringContainsString(format_lbp(18000), $receipt);
            $this->assertStringContainsString(format_lbp(225000), $receipt);

            $this->dropSalesTempTables();
            $report = (new Summary_sales())->getData($this->reportInputs($report_day, $report_day, 'complete'))[0];
            $this->assertSame((float) $sale_before['amount_due'], (float) $report['total']);
            $this->assertSame((int) $sale_before['lbp_total'], (int) $report['lbp_total']);
            $this->assertSame($saved_sale_row['sale_discount'], $this->getSaleRow($sale_id)['sale_discount']);
            $this->assertSame($saved_sale_row['sale_discount_type'], $this->getSaleRow($sale_id)['sale_discount_type']);

            $item_after = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
            $this->assertSame($item_before['discount'], $item_after['discount']);
            $this->assertSame($item_before['discount_type'], $item_after['discount_type']);
        } finally {
            config(OSPOS::class)->settings = $saved_settings;
            $_SESSION                      = $saved_session;
            bcscale($saved_bcscale);
        }
    }

    /**
     * A full fixed-LL return at the saved rate is the exact opposite of the completed sale.
     */
    public function testFullFixedLbpReturnMatchesSavedSaleTotals(): void
    {
        $sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1], 80000, 90000.0, '10000.00', FIXED, ['0.11']);

        $sale_info      = (new Sale())->get_info($sale_id)->getRowArray();
        $sale_library   = new Sale_lib();
        $previous_scale = bcscale();
        bcscale(8);

        try {
            $sale_library->set_mode('return');
            $sale_library->return_entire_sale('POS ' . $sale_id);
            $return_cart  = $sale_library->get_cart();
            $return_taxes = (new Tax_lib())->get_taxes($return_cart);
            $return_lbp   = get_lbp_cart_totals($return_cart, $return_taxes[1], '90000')['total'];

            $this->assertSame('0.89', number_format((float) $sale_info['amount_due'], 2, '.', ''));
            $this->assertSame('-0.89', number_format((float) $sale_library->get_subtotal(true), 2, '.', ''));
            $this->assertSame(-80000, $return_lbp);
        } finally {
            bcscale($previous_scale);
            $sale_library->clear_all();
        }
    }

    /**
     * Saves the pound total and rate of a completed sale and clears them when the row is saved as suspended.
     */
    public function testSaveWritesAndClearsPoundValues(): void
    {
        $sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1], 380000, 90000.0);

        $row = $this->getSaleRow($sale_id);
        $this->assertSame('380000', (string) $row['lbp_total']);
        $this->assertSame('90000.0000', (string) $row['lbp_exchange_rate']);

        $info = (new Sale())->get_info($sale_id)->getRowArray();
        $this->assertSame('380000', (string) $info['lbp_total']);
        $this->assertSame('90000.0000', (string) $info['lbp_exchange_rate']);

        // Only a held sale can be saved again.
        (new Sale())->update_sale_status($sale_id, SUSPENDED);
        $this->saveSale($sale_id, SUSPENDED, SALE_TYPE_POS, [1]);

        $row = $this->getSaleRow($sale_id);
        $this->assertNull($row['lbp_total']);
        $this->assertNull($row['lbp_exchange_rate']);
    }

    /**
     * Counts each sale once however many item lines it has, and nets returns against sales.
     */
    public function testSummaryCountsEachSaleOnceAndNetsReturns(): void
    {
        $sale_id   = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1, 2, 3], 300000, 90000.0);
        $return_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_RETURN, [-1], -100000, 90000.0);
        $this->moveSaleToDay($sale_id, self::REPORT_DAY_ONE);
        $this->moveSaleToDay($return_id, self::REPORT_DAY_ONE);

        $report = new Summary_sales();
        $inputs = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'complete');
        $rows   = $report->getData($inputs);

        $this->assertCount(1, $rows);
        $this->assertSame(200000, $rows[0]['lbp_total']);
        $this->assertSame(200000, $report->getSummaryData($inputs)['lbp_total']);

        $sales_only = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'sales');
        $this->assertSame(300000, $report->get_lbp_totals($sales_only, false)[0]['lbp_total'] + 0);

        $returns_only = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'returns');
        $this->assertSame(-100000, $report->get_lbp_totals($returns_only, false)[0]['lbp_total'] + 0);
    }

    /**
     * Sales search and Daily Sales inputs count one cash adjustment per sale, even when several lines match.
     */
    public function testSearchCountsCashAdjustmentOnceAcrossLinesAndFilters(): void
    {
        $fixture        = $this->getFixture();
        $second_item_id = $this->createAdditionalItem('Cash adjustment second line');
        $sale_id        = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1, 1]);
        $this->moveSaleToDay($sale_id, self::REPORT_DAY_ONE);
        $this->database->table('stock_locations')->insert(['location_name' => 'Cash adjustment filter ' . bin2hex(random_bytes(4)), 'deleted' => 0]);
        $second_location_id         = (int) $this->database->insertID();
        $this->extra_location_ids[] = $second_location_id;
        $saleLine                   = $this->database->table('sales_items');
        $saleLine->where(['sale_id' => $sale_id, 'line' => 1])->update(['item_unit_price' => '0.09', 'item_location' => $fixture['location_id']]);
        $saleLine->where(['sale_id' => $sale_id, 'line' => 2])->update(['item_id' => $second_item_id, 'item_unit_price' => '0.06', 'item_location' => $second_location_id]);
        $this->database->table('sales_items_taxes')->where(['sale_id' => $sale_id, 'line' => 2])->update(['item_id' => $second_item_id]);
        $this->database->table('sales_items_taxes')->insertBatch([
            [
                'sale_id'         => $sale_id,
                'item_id'         => $fixture['item_id'],
                'line'            => 1,
                'name'            => 'TVA',
                'percent'         => '11.0000',
                'tax_type'        => 1,
                'rounding_code'   => 1,
                'item_tax_amount' => '0.0100',
            ],
            [
                'sale_id'         => $sale_id,
                'item_id'         => $second_item_id,
                'line'            => 2,
                'name'            => 'TVA',
                'percent'         => '11.0000',
                'tax_type'        => 1,
                'rounding_code'   => 1,
                'item_tax_amount' => '0.0100',
            ],
        ]);
        $this->database->table('sales_payments')->insertBatch([
            [
                'sale_id'         => $sale_id,
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => '0.20',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'employee_id'     => 1,
            ],
            [
                'sale_id'         => $sale_id,
                'payment_type'    => lang('Sales.cash_adjustment'),
                'payment_amount'  => '0.03',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_TRUE,
                'employee_id'     => 1,
            ],
        ]);

        $filters = [
            'start_date'        => self::REPORT_DAY_ONE,
            'end_date'          => self::REPORT_DAY_ONE,
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'is_valid_receipt'  => false,
            'selected_customer' => false,
            'only_invoices'     => false,
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'only_creditcard'   => false,
        ];
        $sale       = new Sale();
        $storedSale = $sale->get_info($sale_id)->getRow();
        $row        = $sale->search('', $filters)->getRow();

        $this->assertSame('0.20', number_format((float) $row->total, 2, '.', ''));
        $this->assertSame('0.20', number_format((float) $storedSale->amount_due, 2, '.', ''));
        $paymentSummary = $sale->get_payments_summary('', $filters);
        $paymentsByType = array_column($paymentSummary, 'payment_amount', 'payment_type');
        $this->assertSame('0.20', number_format((float) $paymentsByType[lang('Sales.cash')], 2, '.', ''));

        $inputs       = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'complete');
        $salesSummary = (new Summary_sales())->getData($inputs);
        $itemsSummary = (new Summary_items())->getData($inputs);
        $this->assertSame(0.20, (float) $salesSummary[0]['total']);
        $this->assertSame(0.20, round(array_sum(array_column($itemsSummary, 'total')), 2));
        $categorySummary = (new Summary_categories())->getData($inputs);
        $employeeSummary = (new Summary_employees())->getData($inputs);
        $this->assertSame(0.20, (float) $categorySummary[0]['total']);
        $this->assertSame(0.20, (float) $employeeSummary[0]['total']);

        $detailed = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $detailedData = $detailed->getData($inputs + ['definition_ids' => []]);
        $this->assertSame(0.20, (float) $detailedData['summary'][0]['total']);
        $detailsByItem = array_column($detailedData['details'][0], null, 'name');
        $this->assertSame(0.13, (float) $detailsByItem['Pound total fixture']['total']);
        $this->assertSame(0.07, (float) $detailsByItem['Cash adjustment second line']['total']);
        $this->assertSame(0.20, (float) $detailed->getDataBySaleId($sale_id)['total']);

        $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable(self::REPORT_DAY_ONE . ' 23:59:59'), true);
        $this->assertSame(0.20, $overview['sales_today']['total']);
        $this->assertSame(0.20, $overview['drawer_cash']['total']);
        $this->assertSame(0.20, $overview['drawer_cash']['cash_in']['total']);
        $this->assertSame(0.20, $overview['drawer_cash']['accounts'][0]['cash_in']);

        $this->dropSalesTempTables();
        $filters['location_id'] = (string) $fixture['location_id'];
        $filteredRow            = $sale->search('', $filters)->getRow();
        $this->assertSame('0.13', number_format((float) $filteredRow->total, 2, '.', ''));

        $inputs['location_id'] = (string) $fixture['location_id'];
        $filteredSummary       = (new Summary_sales())->getData($inputs);
        $this->assertSame(0.13, (float) $filteredSummary[0]['total']);

        $inputs['location_id'] = (string) $second_location_id;
        $filteredSales         = (new Summary_sales())->getData($inputs);
        $this->assertSame(0.07, (float) $filteredSales[0]['total']);
        $filteredCategory = (new Summary_categories())->getData($inputs);
        $this->assertSame(0.07, (float) $filteredCategory[0]['total']);
        $detailed->create($inputs + ['definition_ids' => []]);
        $filteredDetailed = $detailed->getData($inputs + ['definition_ids' => []]);
        $this->assertSame(0.07, (float) $filteredDetailed['summary'][0]['total']);
        $this->assertSame(0.20, (float) $filteredSummary[0]['total'] + (float) $filteredSales[0]['total']);
    }

    /**
     * Keeps a one-line cash adjustment and ordinary split payments at their saved amounts.
     */
    public function testSearchPreservesSingleLineAdjustmentAndSplitPaymentTotals(): void
    {
        $single_line_sale = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1]);
        $split_sale       = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1, 1]);
        $this->moveSaleToDay($single_line_sale, self::REPORT_DAY_TWO);
        $this->moveSaleToDay($split_sale, self::REPORT_DAY_TWO);

        $this->database->table('sales_items')->where(['sale_id' => $single_line_sale, 'line' => 1])->update(['item_unit_price' => '0.10']);
        $this->database->table('sales_items')->where(['sale_id' => $split_sale, 'line' => 1])->update(['item_unit_price' => '0.10']);
        $this->database->table('sales_items')->where(['sale_id' => $split_sale, 'line' => 2])->update(['item_unit_price' => '0.07']);
        $this->database->table('sales_payments')->insertBatch([
            [
                'sale_id'         => $single_line_sale,
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => '0.10',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'employee_id'     => 1,
            ],
            [
                'sale_id'         => $single_line_sale,
                'payment_type'    => lang('Sales.cash_adjustment'),
                'payment_amount'  => '0.03',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_TRUE,
                'employee_id'     => 1,
            ],
            [
                'sale_id'         => $split_sale,
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => '0.10',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'employee_id'     => 1,
            ],
            [
                'sale_id'         => $split_sale,
                'payment_type'    => lang('Sales.credit'),
                'payment_amount'  => '0.07',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'employee_id'     => 1,
            ],
        ]);
        $filters = [
            'start_date'        => self::REPORT_DAY_TWO,
            'end_date'          => self::REPORT_DAY_TWO,
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'is_valid_receipt'  => false,
            'selected_customer' => false,
            'only_invoices'     => false,
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'only_creditcard'   => false,
        ];
        $sale        = new Sale();
        $single_info = $sale->get_info($single_line_sale)->getRow();
        $this->dropSalesTempTables();
        $split_info = $sale->get_info($split_sale)->getRow();
        $this->dropSalesTempTables();
        $rows         = $sale->search('', $filters)->getResult();
        $totals_by_id = [];

        foreach ($rows as $row) {
            $totals_by_id[(int) $row->sale_id] = number_format((float) $row->total, 2, '.', '');
        }

        $this->assertSame('0.13', $totals_by_id[$single_line_sale]);
        $this->assertSame('0.17', $totals_by_id[$split_sale]);
        $this->assertSame('0.13', number_format((float) $single_info->amount_due, 2, '.', ''));
        $this->assertSame('0.17', number_format((float) $split_info->amount_due, 2, '.', ''));
        $payments = $sale->get_payments_summary('', $filters);
        $this->assertSame('0.30', number_format(array_sum(array_column($payments, 'payment_amount')), 2, '.', ''));
    }

    /**
     * Leaves the pound total blank for a day that has a sale without a saved pound total.
     */
    public function testDayWithOlderSaleShowsBlankPoundTotal(): void
    {
        $new_sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1], 90000, 90000.0);
        $old_sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1]);
        $day_two_id  = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [2], 180000, 90000.0);
        $this->moveSaleToDay($new_sale_id, self::REPORT_DAY_ONE);
        $this->moveSaleToDay($old_sale_id, self::REPORT_DAY_ONE);
        $this->moveSaleToDay($day_two_id, self::REPORT_DAY_TWO);

        $report = new Summary_sales();
        $inputs = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_TWO, 'complete');
        $rows   = array_column($report->getData($inputs), 'lbp_total', 'sale_date');

        $this->assertArrayHasKey(self::REPORT_DAY_ONE, $rows);
        $this->assertNull($rows[self::REPORT_DAY_ONE]);
        $this->assertSame(180000, $rows[self::REPORT_DAY_TWO]);
        $this->assertNull($report->getSummaryData($inputs)['lbp_total']);
    }

    /**
     * Shows each sale's saved pound total in the detailed report, and nets the footer once per sale.
     */
    public function testDetailedReportShowsPoundTotalPerSale(): void
    {
        $sale_id   = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1, 2, 3], 300000, 90000.0);
        $return_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_RETURN, [-1], -100000, 90000.0);
        $this->moveSaleToDay($sale_id, self::REPORT_DAY_ONE);
        $this->moveSaleToDay($return_id, self::REPORT_DAY_ONE);

        $report = new Detailed_sales();
        $inputs = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'complete') + ['definition_ids' => []];
        $report->create($inputs);

        $rows = array_column($report->getData($inputs)['summary'], 'lbp_total', 'sale_id');
        $this->assertSame('300000', (string) $rows[$sale_id]);
        $this->assertSame('-100000', (string) $rows[$return_id]);
        $this->assertSame(200000, $report->getSummaryData($inputs)['lbp_total']);
        $this->assertSame('300000', (string) $report->getDataBySaleId($sale_id)['lbp_total']);

        $returns_only = $this->reportInputs(self::REPORT_DAY_ONE, self::REPORT_DAY_ONE, 'returns');
        $this->assertSame(-100000, $report->getSummaryData($returns_only)['lbp_total']);
    }

    /**
     * Leaves an older sale's pound cell and the detailed report footer blank.
     */
    public function testDetailedReportLeavesOlderSaleBlank(): void
    {
        $new_sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1], 90000, 90000.0);
        $old_sale_id = $this->saveSale(NEW_ENTRY, COMPLETED, SALE_TYPE_POS, [1]);
        $this->moveSaleToDay($new_sale_id, self::REPORT_DAY_TWO);
        $this->moveSaleToDay($old_sale_id, self::REPORT_DAY_TWO);

        $report = new Detailed_sales();
        $inputs = $this->reportInputs(self::REPORT_DAY_TWO, self::REPORT_DAY_TWO, 'complete') + ['definition_ids' => []];
        $report->create($inputs);

        $rows = array_column($report->getData($inputs)['summary'], 'lbp_total', 'sale_id');
        $this->assertSame('90000', (string) $rows[$new_sale_id]);
        $this->assertNull($rows[$old_sale_id]);
        $this->assertNull($report->getSummaryData($inputs)['lbp_total']);
    }

    /**
     * Returns the migration under test, bound to the test database.
     */
    private function migration(): Migration_sale_lbp_total
    {
        return new Migration_sale_lbp_total(Database::forge('tests'));
    }

    private function saleDiscountMigration(): Migration_sale_discount
    {
        return new Migration_sale_discount(Database::forge('tests'));
    }

    /**
     * Saves a sale with one cart line per quantity and remembers it for cleanup.
     *
     * @param list<int> $quantities Quantity of each cart line; negative for a return.
     */
    private function saveSale(int $sale_id, int $status, int $sale_type, array $quantities, ?int $lbp_total = null, ?float $lbp_rate = null, ?string $sale_discount = null, ?int $sale_discount_type = null, array $sale_discount_shares = [], string $item_discount = '0.00', int $item_discount_type = PERCENT): int
    {
        $fixture     = $this->getFixture();
        $sale_status = (string) $status;
        $items       = [];

        foreach ($quantities as $index => $quantity) {
            $items[] = [
                'item_id'             => $fixture['item_id'],
                'line'                => $index + 1,
                'description'         => 'Pound total fixture',
                'serialnumber'        => '',
                'quantity'            => $quantity,
                'discount'            => $item_discount,
                'discount_type'       => $item_discount_type,
                'sale_discount_share' => $sale_discount_shares[$index] ?? '0.00',
                'cost_price'          => '0.50',
                'price'               => '1.00',
                'item_location'       => $fixture['location_id'],
                'print_option'        => PRINT_YES,
            ];
        }

        $taxes    = [[], []];
        $saved_id = (new Sale())->save_value(
            $sale_id,
            $sale_status,
            $items,
            NEW_ENTRY,
            1,
            'Pound total test',
            null,
            null,
            null,
            $sale_type,
            [],
            null,
            $taxes,
            $lbp_total,
            $lbp_rate,
            $sale_discount,
            $sale_discount_type,
        );

        $this->assertGreaterThan(0, $saved_id);
        $this->sale_ids[] = $saved_id;

        return $saved_id;
    }

    /**
     * Reads one sale row straight from the table.
     *
     * @return array<string, mixed>
     */
    private function getSaleRow(int $sale_id): array
    {
        $row = $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRowArray();
        if ($row === null) {
            throw new RuntimeException('The saved sale is missing.');
        }

        return $row;
    }

    /**
     * Moves a sale to a fixed future day so report totals include only this test's sales.
     */
    private function moveSaleToDay(int $sale_id, string $day): void
    {
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $day . ' 12:00:00']);
    }

    /**
     * Builds sales summary report filters.
     *
     * @return array{start_date: string, end_date: string, sale_type: string, location_id: string}
     */
    private function reportInputs(string $start_date, string $end_date, string $sale_type): array
    {
        return [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => 'all',
        ];
    }

    /**
     * Drops the temporary sale tables so a new input filter set can recreate them on this DB connection.
     */
    private function dropSalesTempTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Creates one untracked-stock item in the first active stock location.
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

        $item_data = [
            'name'                  => 'Pound total fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => 'lbp-total-' . bin2hex(random_bytes(4)),
            'description'           => 'Pound total fixture',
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
        $item = new Item();
        if (! $item->save_value($item_data)) {
            throw new RuntimeException('Unable to create the pound total item fixture.');
        }

        $this->fixture = [
            'item_id'     => (int) $item_data['item_id'],
            'location_id' => (int) $location->location_id,
        ];

        return $this->fixture;
    }

    /**
     * Copies the untracked item fixture so detailed sales has one row per distinct item.
     */
    private function createAdditionalItem(string $name): int
    {
        $fixture = $this->getFixture();
        $item    = $this->database->table('items')->where('item_id', $fixture['item_id'])->get()->getRowArray();
        if ($item === null) {
            throw new RuntimeException('The pound total item fixture is missing.');
        }

        unset($item['item_id']);
        $suffix              = bin2hex(random_bytes(4));
        $item['name']        = $name;
        $item['description'] = $name;
        $item['item_number'] = 'lbp-total-' . $suffix;
        $this->database->table('items')->insert($item);
        $item_id = (int) $this->database->insertID();
        if ($item_id < 1) {
            throw new RuntimeException('Unable to create the second pound total item fixture.');
        }

        $this->extra_item_ids[] = $item_id;

        return $item_id;
    }

    /**
     * Deletes the sales and the item created by the test.
     */
    private function removeFixture(): void
    {
        $sale_ids = array_values(array_unique($this->sale_ids));

        if ($sale_ids !== []) {
            foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                $this->database->table($table)->whereIn('sale_id', $sale_ids)->delete();
            }
        }

        if ($this->fixture !== null) {
            $item_id = $this->fixture['item_id'];
            $this->database->table('inventory')->where('trans_items', $item_id)->delete();
            $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
            $this->database->table('items')->where('item_id', $item_id)->delete();
        }

        foreach ($this->extra_item_ids as $item_id) {
            $this->database->table('inventory')->where('trans_items', $item_id)->delete();
            $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
            $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
            $this->database->table('items')->where('item_id', $item_id)->delete();
        }
    }
}
