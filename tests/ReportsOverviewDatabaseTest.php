<?php

namespace Tests;

use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Specific_customer;
use App\Models\Reports\Specific_discount;
use App\Models\Reports\Specific_employee;
use App\Models\Reports\Specific_supplier;
use App\Models\Reports\Summary_categories;
use App\Models\Reports\Summary_customers;
use App\Models\Reports\Summary_employees;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_suppliers;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20260926000000_sale_lbp_total.php';

/**
 * Checks sales overview, period, item-profit, return, receiving, and expense figures against saved records.
 *
 * @internal
 */
final class ReportsOverviewDatabaseTest extends CIUnitTestCase
{
    private const REPORT_NOW = '2031-03-03 12:30:00';

    private ?BaseConnection $database     = null;
    private ?array $fixture               = null;
    private array $saleIds                = [];
    private array $offerIds               = [];
    private array $receivingIds           = [];
    private array $expenseIds             = [];
    private array $createdEmployeeIds     = [];
    private array $createdReportPeopleIds = [];
    private array $createdCustomerIds     = [];
    private array $createdSupplierIds     = [];
    private bool $createdExpenseCategory  = false;
    private int $expenseCategoryId        = 0;
    private int $employeeId               = 0;
    private mixed $savedRate              = null;
    private bool $hadRate                 = false;
    private mixed $savedDateMode          = null;
    private bool $hadDateMode             = false;
    private mixed $savedVatCostSetting    = null;
    private bool $hadVatCostSetting       = false;
    private bool $settingsChanged         = false;

    /**
     * Connects to the test database and saves the settings used by these report checks.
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

        $settings                                                     = config(OSPOS::class)->settings;
        $this->hadRate                                                = array_key_exists('lbp_exchange_rate', $settings);
        $this->savedRate                                              = $settings['lbp_exchange_rate'] ?? null;
        $this->hadDateMode                                            = array_key_exists('date_or_time_format', $settings);
        $this->savedDateMode                                          = $settings['date_or_time_format'] ?? null;
        $this->hadVatCostSetting                                      = array_key_exists('receiving_cost_includes_vat', $settings);
        $this->savedVatCostSetting                                    = $settings['receiving_cost_includes_vat'] ?? null;
        $this->settingsChanged                                        = true;
        config(OSPOS::class)->settings['lbp_exchange_rate']           = '90000';
        config(OSPOS::class)->settings['date_or_time_format']         = '';
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = false;

        (new \App\Database\Migrations\Migration_sale_lbp_total(Database::forge('tests')))->up();

        $employee = $this->database->table('employees')
            ->select('employees.person_id')
            ->where('employees.deleted', 0)
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($employee === null) {
            throw new RuntimeException('The test database has no active employee.');
        }
        $this->employeeId = (int) $employee->person_id;

        $category = $this->database->table('expense_categories')
            ->select('expense_category_id')
            ->orderBy('expense_category_id', 'asc')
            ->get()
            ->getRow();
        if ($category === null) {
            $this->database->table('expense_categories')->insert([
                'category_name'        => 'Reports overview fixture',
                'category_description' => '',
                'deleted'              => 0,
            ]);
            $this->expenseCategoryId      = (int) $this->database->insertID();
            $this->createdExpenseCategory = true;
        } else {
            $this->expenseCategoryId = (int) $category->expense_category_id;
        }
    }

    /**
     * Removes only this test's rows and restores the saved application settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->expenseIds !== []) {
                $this->database->table('expenses')->whereIn('expense_id', $this->expenseIds)->delete();
            }

            foreach ($this->receivingIds as $receivingId) {
                $this->database->table('receivings_items')->where('receiving_id', $receivingId)->delete();
                $this->database->table('receivings')->where('receiving_id', $receivingId)->delete();
            }

            $this->removeSales();

            if ($this->createdEmployeeIds !== []) {
                $this->database->table('employees')->whereIn('person_id', $this->createdEmployeeIds)->delete();
                $this->database->table('people')->whereIn('person_id', $this->createdEmployeeIds)->delete();
            }

            if ($this->createdCustomerIds !== []) {
                $this->database->table('customers')->whereIn('person_id', $this->createdCustomerIds)->delete();
            }

            if ($this->createdSupplierIds !== []) {
                $this->database->table('suppliers')->whereIn('person_id', $this->createdSupplierIds)->delete();
            }

            if ($this->createdReportPeopleIds !== []) {
                $this->database->table('people')->whereIn('person_id', $this->createdReportPeopleIds)->delete();
            }

            if ($this->createdExpenseCategory) {
                $this->database->table('expense_categories')->where('expense_category_id', $this->expenseCategoryId)->delete();
            }

            foreach ([
                'sales_items_taxes_temp',
                'sales_payments_temp',
                'sales_items_temp',
                'sumpay_taxes_temp',
                'sumpay_items_temp',
                'sumpay_payments_temp',
                'receivings_items_temp',
            ] as $tableName) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($tableName));
            }
        }

        if ($this->settingsChanged) {
            if ($this->hadRate) {
                config(OSPOS::class)->settings['lbp_exchange_rate'] = $this->savedRate;
            } else {
                unset(config(OSPOS::class)->settings['lbp_exchange_rate']);
            }

            if ($this->hadDateMode) {
                config(OSPOS::class)->settings['date_or_time_format'] = $this->savedDateMode;
            } else {
                unset(config(OSPOS::class)->settings['date_or_time_format']);
            }

            if ($this->hadVatCostSetting) {
                config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $this->savedVatCostSetting;
            } else {
                unset(config(OSPOS::class)->settings['receiving_cost_includes_vat']);
            }
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Uses the Summary Sales report for all tile ranges and subtracts cash receivings and expenses.
     */
    public function testTilesMatchSummarySalesAndDrawerFormula(): void
    {
        $this->seedSales();
        $this->addReceiving('2031-03-03 08:00:00', 3.0, lang('Sales.cash'), 270000);
        $this->addReceiving('2031-03-03 08:30:00', 5.0, lang('Sales.credit'), 450000);
        $this->addExpense('2031-03-03 09:00:00', 2.0, lang('Expenses.cash'));
        $this->addExpense('2031-03-03 09:30:00', 4.0, lang('Expenses.due'));

        $model    = new ReportsOverview();
        $now      = $this->reportNow();
        $overview = $model->getOverview($now, true);

        $this->assertSame(45.0, $overview['sales_today']['total']);
        $this->assertSame(45.0, $overview['sales_week']['total']);
        $this->assertSame(55.0, $overview['sales_month']['total']);
        $this->assertSame(4050000, $overview['sales_today']['lbp_total']);
        $this->assertArrayNotHasKey('lbp_total', $overview['drawer_cash']);
        $this->assertSame(20.0, $overview['drawer_cash']['total']);
        $this->assertSame(25.0, $overview['drawer_cash']['cash_in']['total']);
        $this->assertSame(['total'], array_keys($overview['drawer_cash']['cash_in']));
        $this->assertSame(3.0, $overview['drawer_cash']['receivings']['total']);
        $this->assertSame(['total'], array_keys($overview['drawer_cash']['receivings']));
        $this->assertSame(2.0, $overview['drawer_cash']['expenses']['total']);
        $this->assertSame(['total'], array_keys($overview['drawer_cash']['expenses']));

        $this->assertEqualsWithDelta($overview['sales_today']['total'], $this->summarySalesTotal('2031-03-03', '2031-03-03'), 0.001);
        $this->assertEqualsWithDelta($overview['sales_week']['total'], $this->summarySalesTotal('2031-03-03', '2031-03-03'), 0.001);
        $this->assertEqualsWithDelta($overview['sales_month']['total'], $this->summarySalesTotal('2031-03-01', '2031-03-03'), 0.001);

        $receipt = $model->getReceiptData($now->setTime(0, 0), $now, true);
        $this->assertArrayHasKey('lbp_total', $receipt['sales_total']);
        $this->assertSame(2, $receipt['sales_count']);
        $this->assertSame(1, $receipt['returns_count']);
        $this->assertSame(25.0, $receipt['payments'][lang('Sales.cash')]['total']);
        $this->assertSame(20.0, $receipt['payments'][lang('Sales.credit')]['total']);

        foreach ($receipt['payments'] as $payment) {
            $this->assertSame(['total'], array_keys($payment));
        }
        $this->assertArrayNotHasKey('lbp_total', $receipt['drawer_cash']);
        $this->assertSame(['total'], array_keys($receipt['drawer_cash']));
        $this->assertSame(['total'], array_keys($receipt['cash_receivings']));
        $this->assertSame(['total'], array_keys($receipt['cash_expenses']));
        $this->assertArrayHasKey('cash_receivings', $receipt);
        $this->assertArrayHasKey('cash_expenses', $receipt);

        $withoutReceivingAccess        = $model->getOverview($now, false);
        $receiptWithoutReceivingAccess = $model->getReceiptData($now->setTime(0, 0), $now, false);
        $this->assertArrayNotHasKey('drawer_cash', $withoutReceivingAccess);
        $this->assertArrayNotHasKey('cash_receivings', $receiptWithoutReceivingAccess);
        $this->assertArrayNotHasKey('cash_expenses', $receiptWithoutReceivingAccess);
    }

    /**
     * Calculates sold, VAT-inclusive bought, all-payment expenses, and a negative net for one period only.
     */
    public function testPeriodFiguresIncludeNonCashCostsAndExcludeOutsideSales(): void
    {
        $this->saveSale('2031-03-01 23:59:59', 100.0, lang('Sales.cash'), 9000000);
        $this->saveSale('2031-03-02 10:00:00', 10.0, lang('Sales.credit'), 900000);
        $this->saveSale('2031-03-03 11:00:00', 3.0, lang('Sales.check'), -270000, SALE_TYPE_RETURN);
        $this->saveSale('2031-03-03 12:31:00', 500.0, lang('Sales.cash'), 45000000);
        $this->addReceiving('2031-03-02 10:30:00', 8.0, lang('Sales.credit'), 720000, vatAmount: 1.5);
        $this->addReceiving('2031-03-03 11:30:00', 2.0, lang('Sales.credit'), -180000, vatAmount: -0.25, quantity: -1.0);
        $this->database->query('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $this->addReceiving('2031-03-03 12:00:00', 1.0, lang('Sales.credit'), 90000, employeeId: 999999);
        } finally {
            $this->database->query('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->addReceiving('2031-03-03 12:31:00', 100.0, lang('Sales.cash'), 9000000);
        $this->addExpense('2031-03-02 11:00:00', 3.5, lang('Expenses.debit'));
        $this->addExpense('2031-03-02 11:30:00', 90.0, lang('Expenses.cash'), deleted: true);
        $this->addExpense('2031-03-03 12:31:00', 100.0, lang('Expenses.cash'));

        $start   = new DateTimeImmutable('2031-03-02 00:00:00', new DateTimeZone(date_default_timezone_get()));
        $end     = new DateTimeImmutable('2031-03-03 12:30:00', new DateTimeZone(date_default_timezone_get()));
        $model   = new ReportsOverview();
        $figures = $model->getReceiptData($start, $end, true);

        $this->assertSame(7.0, $figures['sales_total']['total']);
        $this->assertSame(1, $figures['sales_count']);
        $this->assertSame(1, $figures['returns_count']);
        $this->assertSame(8.25, $figures['bought_total']);
        $this->assertSame(3.5, $figures['expenses_total']);
        $this->assertSame(-4.75, $figures['net_total']);
        $this->assertSame(10.0, $figures['payments'][lang('Sales.credit')]['total']);
        $this->assertSame(-3.0, $figures['payments'][lang('Sales.check')]['total']);

        $withoutReceivingAccess = $model->getReceiptData($start, $end, false);
        $this->assertArrayNotHasKey('bought_total', $withoutReceivingAccess);
        $this->assertArrayNotHasKey('expenses_total', $withoutReceivingAccess);
        $this->assertArrayNotHasKey('net_total', $withoutReceivingAccess);
        $this->assertArrayNotHasKey('cash_accounts', $withoutReceivingAccess);
    }

    /**
     * Keeps External receiving and expense amounts in period costs while excluding them from drawer cash.
     */
    public function testExternalCostsStayInPeriodTotalsButOutOfDrawerCash(): void
    {
        $this->saveSale('2031-03-03 10:00:00', 500.0, lang('Sales.cash'), 45000000);
        $receivingId = $this->addReceiving('2031-03-03 10:10:00', 200.0, 'External', 18000000);
        $expenseId   = $this->addExpense('2031-03-03 10:20:00', 50.0, 'External');
        $start       = new DateTimeImmutable('2031-03-03 00:00:00', new DateTimeZone(date_default_timezone_get()));
        $end         = new DateTimeImmutable('2031-03-03 23:59:59', new DateTimeZone(date_default_timezone_get()));
        $model       = new ReportsOverview();
        $external    = $model->getReceiptData($start, $end, true);

        $this->assertSame(500.0, $external['sales_total']['total']);
        $this->assertSame(200.0, $external['bought_total']);
        $this->assertSame(50.0, $external['expenses_total']);
        $this->assertSame(250.0, $external['net_total']);
        $this->assertSame(500.0, $external['drawer_cash']['total']);
        $this->assertSame(0.0, $external['cash_receivings']['total']);
        $this->assertSame(0.0, $external['cash_expenses']['total']);

        $this->database->table('receivings')->where('receiving_id', $receivingId)->update(['payment_type' => 'Cash']);
        $this->database->table('expenses')->where('expense_id', $expenseId)->update(['payment_type' => 'Cash']);
        $cash = $model->getReceiptData($start, $end, true);

        $this->assertSame(200.0, $cash['bought_total']);
        $this->assertSame(50.0, $cash['expenses_total']);
        $this->assertSame(250.0, $cash['net_total']);
        $this->assertSame(500.0, $cash['cash_in']['total']);
        $this->assertSame(200.0, $cash['cash_receivings']['total']);
        $this->assertSame(50.0, $cash['cash_expenses']['total']);
        $this->assertSame(250.0, $cash['drawer_cash']['total']);
    }

    /**
     * Keeps an External merchant return out of drawer cash and counts a Cash return as drawer inflow.
     */
    public function testExternalMerchantReturnLowersPurchasesWithoutDrawerCash(): void
    {
        $this->addReceiving('2031-03-03 10:00:00', 20.0, 'External', 1800000);
        $this->addReceiving('2031-03-03 10:10:00', 5.0, 'External', -450000, quantity: -1.0);
        $start  = new DateTimeImmutable('2031-03-03 00:00:00', new DateTimeZone(date_default_timezone_get()));
        $end    = new DateTimeImmutable('2031-03-03 23:59:59', new DateTimeZone(date_default_timezone_get()));
        $model  = new ReportsOverview();
        $before = $model->getReceiptData($start, $end, true);

        $this->assertSame(15.0, $before['bought_total']);
        $this->assertSame(0.0, $before['drawer_cash']['total']);

        $this->addReceiving('2031-03-03 10:20:00', 7.0, 'Cash', -630000, quantity: -1.0);
        $after = $model->getReceiptData($start, $end, true);

        $this->assertSame(8.0, $after['bought_total']);
        $this->assertSame(7.0, $after['drawer_cash']['total']);
    }

    /**
     * Ignores External amounts in each drawer account while preserving that employee's Cash activity.
     */
    public function testPerAccountDrawerIgnoresExternalAndCountsCash(): void
    {
        $this->saveSale('2031-03-03 10:00:00', 10.0, lang('Sales.cash'), null);
        $this->addReceiving('2031-03-03 10:10:00', 20.0, 'External', 1800000);
        $this->addExpense('2031-03-03 10:20:00', 30.0, 'External');
        $this->addExpense('2031-03-03 10:30:00', 4.0, 'Cash');

        $overview = (new ReportsOverview())->getOverview($this->reportNow(), true);
        $accounts = $this->accountsById($overview['drawer_cash']['accounts']);
        $account  = $accounts[$this->employeeId];

        $this->assertSame(10.0, $account['cash_in']);
        $this->assertSame(0.0, $account['receivings']);
        $this->assertSame(4.0, $account['expenses']);
        $this->assertSame(6.0, $account['total']);
    }

    /**
     * Calculates saved item profit from one period summary across VAT, discounts, boxes, offers, returns, and saved costs.
     */
    public function testReceiptIncludesSavedItemProfitForTheSelectedPeriod(): void
    {
        $itemId = $this->getFixture()['item_id'];
        $this->database->table('item_offers')->insert([
            'item_id'      => $itemId,
            'box_kind'     => 'olba',
            'quantity'     => '4.000',
            'price'        => '11.00',
            'box_cost'     => '8.00',
            'offer_number' => 'profit-box-' . bin2hex(random_bytes(4)),
            'deleted'      => 0,
        ]);
        $boxOfferId       = (int) $this->database->insertID();
        $this->offerIds[] = $boxOfferId;
        $this->database->table('item_offers')->insert([
            'item_id'      => $itemId,
            'box_kind'     => null,
            'quantity'     => '3.000',
            'price'        => '4.00',
            'box_cost'     => null,
            'offer_number' => 'profit-offer-' . bin2hex(random_bytes(4)),
            'deleted'      => 0,
        ]);
        $offerId          = (int) $this->database->insertID();
        $this->offerIds[] = $offerId;

        $this->saveProfitSale('2031-03-03 08:00:00', [[
            'quantity'   => '1',
            'price'      => '15.00',
            'cost_price' => '10.00',
            'tax_rate'   => '11',
            'tax_amount' => '1.65',
        ]]);
        $this->saveProfitSale('2031-03-03 08:10:00', [[
            'quantity'   => '1',
            'price'      => '10.00',
            'cost_price' => '4.00',
        ]]);
        $this->saveProfitSale('2031-03-03 08:20:00', [
            [
                'quantity'            => '1',
                'price'               => '10.00',
                'cost_price'          => '3.00',
                'sale_discount_share' => '1.00',
            ],
            [
                'quantity'            => '1',
                'price'               => '5.00',
                'cost_price'          => '2.50',
                'sale_discount_share' => '0.50',
            ],
        ], saleDiscount: '10.00', saleDiscountType: PERCENT);
        $this->saveProfitSale('2031-03-03 08:30:00', [[
            'quantity'       => '4',
            'price'          => '3.00',
            'cost_price'     => '2.00',
            'offer_id'       => $boxOfferId,
            'offer_quantity' => '4.000',
            'offer_discount' => '1.00',
            'box_kind'       => 'olba',
        ]]);
        $this->saveProfitSale('2031-03-03 08:40:00', [[
            'quantity'       => '3',
            'price'          => '2.00',
            'cost_price'     => '1.00',
            'offer_id'       => $offerId,
            'offer_quantity' => '3.000',
            'offer_discount' => '2.00',
        ]]);
        $this->saveProfitSale('2031-03-03 08:50:00', [[
            'quantity'   => '1',
            'price'      => '20.00',
            'cost_price' => '12.00',
        ]]);
        $this->saveProfitSale('2031-03-03 08:55:00', [[
            'quantity'   => '1',
            'price'      => '11.10',
            'cost_price' => '6.00',
            'tax_rate'   => '11',
            'tax_amount' => '1.10',
            'tax_type'   => Tax_lib::TAX_TYPE_INCLUDED,
        ]]);
        $returnSourceId = $this->saveProfitSale('2031-02-28 10:00:00', [[
            'quantity'   => '1',
            'price'      => '5.00',
            'cost_price' => '2.50',
            'tax_rate'   => '11',
            'tax_amount' => '0.55',
        ]]);
        $this->saveProfitSale('2031-03-03 09:00:00', [[
            'quantity'       => '-1',
            'price'          => '5.00',
            'cost_price'     => '2.50',
            'tax_rate'       => '11',
            'tax_amount'     => '-0.55',
            'return_sale_id' => $returnSourceId,
            'return_line'    => 1,
        ]], saleType: SALE_TYPE_RETURN);
        $this->database->table('items')->where('item_id', $this->getFixture()['item_id'])->update(['cost_price' => '99.00']);

        $start    = new DateTimeImmutable('2031-03-03 00:00:00', new DateTimeZone(date_default_timezone_get()));
        $end      = new DateTimeImmutable('2031-03-03 23:59:59', new DateTimeZone(date_default_timezone_get()));
        $figures  = (new ReportsOverview())->getReceiptData($start, $end, true);
        $expected = [
            'sales_before_tax'  => 78.5,
            'sales_with_tax'    => 80.7,
            'cost'              => 46.0,
            'cost_with_tax'     => 46.0,
            'profit_before_tax' => 32.5,
        ];

        foreach ($expected as $key => $amount) {
            $this->assertSame($amount, $figures['item_profit'][$key]);
        }
        $this->assertEqualsWithDelta(34.7, $figures['item_profit']['profit_with_tax'], 0.000001);

        $this->assertSame(['total', 'lbp_total'], array_keys($figures['sales_total']));
        $this->assertSame($figures['item_profit']['sales_with_tax'], $figures['sales_total']['total']);
        $this->assertEqualsWithDelta($figures['item_profit']['sales_with_tax'], $figures['item_profit']['profit_with_tax'] + $figures['item_profit']['cost'], 0.000001);

        foreach (['sales_items_taxes_temp', 'sales_payments_temp'] as $tableName) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($tableName));
        }
        $summary = (new Summary_sales())->getSummaryData([
            'start_date'  => '2031-03-03',
            'end_date'    => '2031-03-03',
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ]);
        $this->assertSame($expected['sales_before_tax'], (float) $summary['subtotal']);
        $this->assertSame($expected['sales_with_tax'], (float) $summary['total']);
        $this->assertSame($expected['cost'], (float) $summary['cost']);
        $this->assertSame($expected['profit_before_tax'], (float) $summary['profit']);
        $this->assertSame((float) $summary['subtotal'], $figures['item_profit']['sales_before_tax']);
        $this->assertSame((float) $summary['total'], $figures['item_profit']['sales_with_tax']);
        $this->assertSame((float) $summary['cost'], $figures['item_profit']['cost']);
        $this->assertSame((float) $summary['profit'], $figures['item_profit']['profit_before_tax']);
        $this->assertEqualsWithDelta((float) $summary['total'] - (float) $summary['cost'], $figures['item_profit']['profit_with_tax'], 0.000001);

        $emptyPeriod = (new ReportsOverview())->getReceiptData(
            new DateTimeImmutable('2031-03-04 00:00:00', new DateTimeZone(date_default_timezone_get())),
            new DateTimeImmutable('2031-03-04 23:59:59', new DateTimeZone(date_default_timezone_get())),
            true,
        );
        $this->assertSame([
            'sales_before_tax'  => 0.0,
            'sales_with_tax'    => 0.0,
            'cost'              => 0.0,
            'cost_with_tax'     => 0.0,
            'profit_before_tax' => 0.0,
            'profit_with_tax'   => 0.0,
        ], $emptyPeriod['item_profit']);

        // Half a unit at 20.00 that costs 19.99 earns 0.005: without VAT both profits must be the same number.
        $this->saveProfitSale('2031-03-05 08:00:00', [[
            'quantity'   => '0.5',
            'price'      => '20.00',
            'cost_price' => '19.99',
        ]]);
        $halfUnit = (new ReportsOverview())->getReceiptData(
            new DateTimeImmutable('2031-03-05 00:00:00', new DateTimeZone(date_default_timezone_get())),
            new DateTimeImmutable('2031-03-05 23:59:59', new DateTimeZone(date_default_timezone_get())),
            true,
        );
        $this->assertSame(0.005, $halfUnit['item_profit']['profit_before_tax']);
        $this->assertSame(0.005, $halfUnit['item_profit']['profit_with_tax']);

        $withoutReceivingAccess = (new ReportsOverview())->getReceiptData($start, $end, false);
        $this->assertArrayNotHasKey('item_profit', $withoutReceivingAccess);
        $this->assertSame(['total', 'lbp_total'], array_keys($withoutReceivingAccess['sales_total']));
        $this->assertArrayNotHasKey('subtotal', $withoutReceivingAccess);
        $this->assertArrayNotHasKey('cost', $withoutReceivingAccess);
        $this->assertArrayNotHasKey('profit', $withoutReceivingAccess);
    }

    /**
     * Removes the saved VAT from cost at report time for included, added, and multiple taxes without changing saved sales.
     */
    public function testVatInclusiveWholesaleCostUsesSavedSaleTaxRowsInReports(): void
    {
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $return_source_id                                             = $this->saveProfitSale('2031-06-01 08:00:00', [[
            'quantity'   => '1',
            'price'      => '15.00',
            'cost_price' => '11.10',
            'taxes'      => [
                ['rate' => '5', 'amount' => '0.75', 'type' => Tax_lib::TAX_TYPE_EXCLUDED],
                ['rate' => '6', 'amount' => '0.90', 'type' => Tax_lib::TAX_TYPE_EXCLUDED],
            ],
        ]]);
        $this->saveProfitSale('2031-06-02 08:00:00', [[
            'quantity'   => '1',
            'price'      => '11.10',
            'cost_price' => '11.10',
            'taxes'      => [['rate' => '11', 'amount' => '1.10', 'type' => Tax_lib::TAX_TYPE_INCLUDED]],
        ]]);
        $this->saveProfitSale('2031-06-03 08:00:00', [[
            'quantity'   => '1',
            'price'      => '15.00',
            'cost_price' => '11.10',
        ]]);
        $this->saveProfitSale('2031-06-04 08:00:00', [[
            'quantity'   => '-1',
            'price'      => '15.00',
            'cost_price' => '11.10',
            'taxes'      => [
                ['rate' => '5', 'amount' => '-0.75', 'type' => Tax_lib::TAX_TYPE_EXCLUDED],
                ['rate' => '6', 'amount' => '-0.90', 'type' => Tax_lib::TAX_TYPE_EXCLUDED],
            ],
            'return_sale_id' => $return_source_id,
            'return_line'    => 1,
        ]], saleType: SALE_TYPE_RETURN);

        $added = $this->receiptForDate('2031-06-01');
        $this->assertSame(15.0, $added['sales_before_tax']);
        $this->assertSame(16.65, $added['sales_with_tax']);
        $this->assertSame(10.0, $added['cost']);
        $this->assertSame(11.1, $added['cost_with_tax']);
        $this->assertSame(5.0, $added['profit_before_tax']);
        $this->assertSame(5.55, $added['profit_with_tax']);

        $summary = $this->withCleanSalesReportTables(static fn (): array => (new Summary_sales())->getSummaryData([
            'start_date'  => '2031-06-01',
            'end_date'    => '2031-06-01',
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ]));
        $this->assertSame(10.0, (float) $summary['cost']);
        $this->assertArrayNotHasKey('cost_with_vat', $summary, 'The report footer prints every key it gets.');
        $this->assertSame(5.0, (float) $summary['profit']);

        $included = $this->receiptForDate('2031-06-02');
        $this->assertSame(10.0, $included['sales_before_tax']);
        $this->assertSame(11.1, $included['sales_with_tax']);
        $this->assertSame(10.0, $included['cost']);
        $this->assertSame(11.1, $included['cost_with_tax']);
        $this->assertSame(0.0, $included['profit_before_tax']);

        $untaxed = $this->receiptForDate('2031-06-03');
        $this->assertSame(11.1, $untaxed['cost']);
        $this->assertSame(11.1, $untaxed['cost_with_tax']);
        $this->assertSame(3.9, $untaxed['profit_before_tax']);

        $returned = $this->receiptForDate('2031-06-04');
        $this->assertSame(-10.0, $returned['cost']);
        $this->assertSame(-11.1, $returned['cost_with_tax']);
        $this->assertSame(-5.0, $returned['profit_before_tax']);

        $sale_id              = $this->saleIds[0];
        [$sale_row, $tax_row] = $this->withCleanSalesReportTables(function () use ($sale_id): array {
            (new Sale())->create_temp_table(['sale_id' => $sale_id]);

            return [
                $this->database->table('sales_items_temp')->where('sale_id', $sale_id)->get()->getRowArray(),
                $this->database->table('sales_items_taxes_temp')->where('sale_id', $sale_id)->get()->getRowArray(),
            ];
        });
        $this->assertSame(10.0, (float) $sale_row['cost']);
        $this->assertSame(5.0, (float) $sale_row['profit']);
        $this->assertSame(11.0, (float) $tax_row['percent']);

        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = false;
        $legacy                                                       = $this->receiptForDate('2031-06-01');
        $this->assertSame(11.1, $legacy['cost']);
        $this->assertSame(3.9, $legacy['profit_before_tax']);
    }

    /**
     * Applies the saved VAT cost basis through every sales report that shows cost or profit.
     */
    public function testSalesCostReportsUseSavedVatForTaxedUntaxedAndReturnRows(): void
    {
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $fixture                                                      = $this->getFixture();
        $customerId                                                   = $this->createReportCustomer();
        $supplierId                                                   = $this->createReportSupplier();
        $this->database->table('items')->where('item_id', $fixture['item_id'])->update(['supplier_id' => $supplierId]);

        $returnSourceId = $this->saveProfitSale('2031-06-30 08:00:00', [[
            'quantity'   => '1',
            'price'      => '15.00',
            'cost_price' => '11.10',
            'tax_rate'   => '11',
            'tax_amount' => '1.65',
        ]], customerId: $customerId);

        $scenarios = [
            'taxed' => [
                'date'  => '2031-07-01',
                'lines' => [[
                    'quantity' => '1', 'price' => '15.00', 'cost_price' => '11.10',
                    'tax_rate' => '11', 'tax_amount' => '1.65',
                ]],
                'cost'      => 10.00,
                'profit'    => 5.00,
                'sale_type' => SALE_TYPE_POS,
            ],
            'untaxed' => [
                'date'  => '2031-07-02',
                'lines' => [[
                    'quantity' => '1', 'price' => '15.00', 'cost_price' => '11.10',
                ]],
                'cost'      => 11.10,
                'profit'    => 3.90,
                'sale_type' => SALE_TYPE_POS,
            ],
            'two-rate' => [
                'date'  => '2031-07-03',
                'lines' => [[
                    'quantity' => '1', 'price' => '15.00', 'cost_price' => '11.10',
                    'taxes'    => [
                        ['rate' => '5', 'amount' => '0.75', 'type' => Tax_lib::TAX_TYPE_EXCLUDED],
                        ['rate' => '6', 'amount' => '0.90', 'type' => Tax_lib::TAX_TYPE_EXCLUDED],
                    ],
                ]],
                'cost'      => 10.00,
                'profit'    => 5.00,
                'sale_type' => SALE_TYPE_POS,
            ],
            'included' => [
                'date'  => '2031-07-04',
                'lines' => [[
                    'quantity' => '1', 'price' => '11.10', 'cost_price' => '11.10',
                    'tax_rate' => '11', 'tax_amount' => '1.10', 'tax_type' => Tax_lib::TAX_TYPE_INCLUDED,
                ]],
                'cost'      => 10.00,
                'profit'    => 0.00,
                'sale_type' => SALE_TYPE_POS,
            ],
            'added' => [
                'date'  => '2031-07-05',
                'lines' => [[
                    'quantity' => '1', 'price' => '15.00', 'cost_price' => '11.10',
                    'tax_rate' => '11', 'tax_amount' => '1.65', 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED,
                ]],
                'cost'      => 10.00,
                'profit'    => 5.00,
                'sale_type' => SALE_TYPE_POS,
            ],
            'return' => [
                'date'  => '2031-07-06',
                'lines' => [[
                    'quantity'       => '-1', 'price' => '15.00', 'cost_price' => '11.10',
                    'tax_rate'       => '11', 'tax_amount' => '-1.65',
                    'return_sale_id' => $returnSourceId, 'return_line' => 1,
                ]],
                'cost'      => -10.00,
                'profit'    => -5.00,
                'sale_type' => SALE_TYPE_RETURN,
            ],
        ];

        $reports = [
            'Summary Sales'      => static fn (array $inputs): array => (new Summary_sales())->getSummaryData($inputs),
            'Summary Items'      => static fn (array $inputs): array => (new Summary_items())->getData($inputs)[0] ?? [],
            'Summary Categories' => static fn (array $inputs): array => (new Summary_categories())->getData($inputs)[0] ?? [],
            'Summary Customers'  => static fn (array $inputs): array => (new Summary_customers())->getData($inputs)[0] ?? [],
            'Summary Suppliers'  => static fn (array $inputs): array => (new Summary_suppliers())->getData($inputs)[0] ?? [],
            'Summary Employees'  => static fn (array $inputs): array => (new Summary_employees())->getData($inputs)[0] ?? [],
            'Detailed Sales'     => static function (array $inputs): array {
                $report = new Detailed_sales();
                $report->create($inputs);

                return $report->getData($inputs)['summary'][0] ?? [];
            },
            'Specific Customer' => static function (array $inputs): array {
                $report = new Specific_customer();
                $report->create($inputs);

                return $report->getData($inputs)['summary'][0] ?? [];
            },
            'Specific Employee' => static function (array $inputs): array {
                $report = new Specific_employee();
                $report->create($inputs);

                return $report->getData($inputs)['summary'][0] ?? [];
            },
            'Specific Discount' => static function (array $inputs): array {
                $report = new Specific_discount();
                $report->create($inputs);

                return $report->getData($inputs)['summary'][0] ?? [];
            },
            'Specific Supplier' => static function (array $inputs): array {
                $report = new Specific_supplier();
                $report->create($inputs);

                return $report->getData($inputs)[0] ?? [];
            },
        ];

        foreach ($scenarios as $scenarioName => $scenario) {
            $this->saveProfitSale(
                $scenario['date'] . ' 08:00:00',
                $scenario['lines'],
                $scenario['sale_type'],
                customerId: $customerId,
            );
            $inputs = [
                'start_date'     => $scenario['date'],
                'end_date'       => $scenario['date'],
                'sale_type'      => 'complete',
                'location_id'    => 'all',
                'customer_id'    => $customerId,
                'employee_id'    => $this->employeeId,
                'payment_type'   => 'all',
                'discount'       => 0,
                'discount_type'  => PERCENT,
                'supplier_id'    => $supplierId,
                'definition_ids' => [],
            ];

            foreach ($reports as $reportName => $report) {
                $row = $this->withCleanSalesReportTables(static fn (): array => $report($inputs));
                $this->assertEqualsWithDelta($scenario['cost'], (float) ($row['cost'] ?? 0), 0.000001, $scenarioName . ' / ' . $reportName . ' cost');
                $this->assertEqualsWithDelta($scenario['profit'], (float) ($row['profit'] ?? 0), 0.000001, $scenarioName . ' / ' . $reportName . ' profit');
            }
        }
    }

    /**
     * Sorts Daily Sales rows by the employee who saved the sale and includes the user field in the table whitelist.
     */
    public function testSalesSearchCanSortByUser(): void
    {
        $amy     = $this->createEmployee('Amy', 'Cashier', 'amy-sort');
        $zoe     = $this->createEmployee('Zoe', 'Cashier', 'zoe-sort');
        $zoeSale = $this->saveSale('2031-03-03 10:00:00', 5.0, lang('Sales.cash'), 450000);
        $amySale = $this->saveSale('2031-03-03 11:00:00', 4.0, lang('Sales.cash'), 360000);
        $this->database->table('sales')->where('sale_id', $amySale)->update(['employee_id' => $amy]);
        $this->database->table('sales')->where('sale_id', $zoeSale)->update(['employee_id' => $zoe]);
        helper('tabular');

        $filters = [
            'start_date'        => '2031-03-03',
            'end_date'          => '2031-03-03',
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
        $ascending = (new Sale())->search('', $filters, 0, 0, 'employee_name', 'asc')->getResultArray();
        $names     = array_column($ascending, 'employee_name');
        $headers   = array_merge(...sales_headers());

        $this->assertContains('employee_name', array_keys($headers));
        $this->assertSame(['Amy Cashier', 'Zoe Cashier'], $names);
    }

    /**
     * Attributes every cash source to its saved employee and keeps the account breakdown equal to the old drawer total.
     */
    public function testCashPerAccountUsesSavedEmployeesAndMatchesTheWholeDrawer(): void
    {
        $sameNameA         = $this->createEmployee('Shared', 'Cashier', 'shared-a');
        $sameNameB         = $this->createEmployee('Shared', 'Cashier', 'shared-b');
        $arabic            = $this->createEmployee('ليان سليم اسم طويل جدا', 'حساب المتجر', 'arabic-cashier');
        $deleted           = $this->createEmployee('Deleted', 'Cashier', 'deleted-cashier', 1);
        $zeroNet           = $this->createEmployee('Zero', 'Cashier', 'zero-cashier');
        $noActivity        = $this->createEmployee('No', 'Cash', 'no-cash-record');
        $arabicCash        = require APPPATH . 'Language/ar-LB/Sales.php';
        $arabicExpenseCash = require APPPATH . 'Language/ar-EG/Expenses.php';

        $refundedSale = $this->saveSale('2031-03-03 08:00:00', 10.0, lang('Sales.cash'), null);
        $this->database->table('sales')->where('sale_id', $refundedSale)->update(['employee_id' => $sameNameA]);
        $this->database->table('sales_payments')->where('sale_id', $refundedSale)->update([
            'employee_id' => $sameNameB,
            'cash_refund' => 2.0,
        ]);

        $adjustedSale = $this->saveSale('2031-03-03 08:10:00', 6.0, lang('Sales.cash'), null);
        $this->database->table('sales')->where('sale_id', $adjustedSale)->update(['employee_id' => $sameNameB]);
        $this->database->table('sales_payments')->where('sale_id', $adjustedSale)->update(['employee_id' => $sameNameA]);
        $this->database->table('sales_payments')->insert([
            'sale_id'         => $adjustedSale,
            'payment_type'    => lang('Sales.cash_adjustment'),
            'payment_amount'  => -1.0,
            'cash_refund'     => 0.0,
            'cash_adjustment' => CASH_ADJUSTMENT_TRUE,
            'employee_id'     => $sameNameA,
        ]);

        $arabicSale = $this->saveSale('2031-03-03 08:20:00', 5.0, $arabicCash['cash'], null);
        $this->database->table('sales')->where('sale_id', $arabicSale)->update(['employee_id' => $arabic]);

        $returnSale = $this->saveSale('2031-03-03 08:30:00', 2.0, lang('Sales.cash'), null, SALE_TYPE_RETURN);
        $this->database->table('sales')->where('sale_id', $returnSale)->update(['employee_id' => $deleted]);

        $zeroSale = $this->saveSale('2031-03-03 08:40:00', 1.0, lang('Sales.cash'), null);
        $this->database->table('sales')->where('sale_id', $zeroSale)->update(['employee_id' => $zeroNet]);
        $this->database->table('sales_payments')->where('sale_id', $zeroSale)->update(['cash_refund' => 1.0]);

        $editedSale = $this->saveSale('2031-03-03 08:50:00', 4.0, lang('Sales.cash'), null);
        $this->database->table('sales')->where('sale_id', $editedSale)->update(['employee_id' => $sameNameA]);

        $nonCashSale = $this->saveSale('2031-03-03 09:00:00', 100.0, lang('Sales.credit'), null);
        $this->database->table('sales')->where('sale_id', $nonCashSale)->update(['employee_id' => $arabic]);

        $heldSale = $this->saveSale('2031-03-03 09:10:00', 50.0, lang('Sales.cash'), null);
        $this->database->table('sales')->where('sale_id', $heldSale)->update(['employee_id' => $sameNameA, 'sale_status' => SUSPENDED]);
        $canceledSale = $this->saveSale('2031-03-03 09:20:00', 70.0, lang('Sales.cash'), null);
        $this->database->table('sales')->where('sale_id', $canceledSale)->update(['employee_id' => $sameNameB, 'sale_status' => CANCELED]);

        $this->addReceiving('2031-03-03 09:30:00', 3.0, lang('Sales.cash'), 270000, $sameNameA, 0.30);
        $this->addReceiving('2031-03-03 09:40:00', 1.0, $arabicCash['cash'], 90000, $sameNameB, 0.10);
        $this->addReceiving('2031-03-03 09:50:00', 2.0, $arabicCash['cash'], -180000, $arabic, -0.20, -1.0);
        $this->addReceiving('2031-03-03 10:00:00', 0.5, lang('Sales.cash'), 45000, $deleted, 0.05);

        $this->addExpense('2031-03-03 10:10:00', 1.0, lang('Expenses.cash'), $sameNameA);
        $this->addExpense('2031-03-03 10:20:00', 0.3, $arabicExpenseCash['cash'], $sameNameB);
        $this->addExpense('2031-03-03 10:30:00', 0.5, lang('Expenses.cash'), $deleted);
        $this->addExpense('2031-03-03 10:40:00', 9.0, lang('Expenses.cash'), $sameNameB, true);
        $this->addExpense('2031-03-03 10:50:00', 2.0, lang('Expenses.due'), $arabic);
        $this->addOrphanCashExpense('2031-03-03 11:00:00', 0.25);

        $model      = new ReportsOverview();
        $now        = $this->reportNow();
        $beforeEdit = $model->getOverview($now, true)['drawer_cash'];
        $beforeById = $this->accountsById($beforeEdit['accounts']);
        $this->assertSame(12.0, $beforeById[$sameNameA]['cash_in']);
        $this->assertSame(6.0, $beforeById[$sameNameB]['cash_in']);

        $this->database->table('sales')->where('sale_id', $editedSale)->update(['employee_id' => $sameNameB]);
        $overview = $model->getOverview($now, true);
        $drawer   = $overview['drawer_cash'];
        $byId     = $this->accountsById($drawer['accounts']);

        $this->assertSame(21.0, $drawer['cash_in']['total']);
        $this->assertSame(2.75, $drawer['receivings']['total']);
        $this->assertSame(2.05, $drawer['expenses']['total']);
        $this->assertSame(16.2, $drawer['total']);
        $this->assertSame(8.0, $byId[$sameNameA]['cash_in']);
        $this->assertSame(10.0, $byId[$sameNameB]['cash_in']);
        $this->assertSame(3.3, $byId[$sameNameA]['receivings']);
        $this->assertSame(1.1, $byId[$sameNameB]['receivings']);
        $this->assertSame(-2.2, $byId[$arabic]['receivings']);
        $this->assertSame(-2.0, $byId[$deleted]['cash_in']);
        $this->assertSame(0.0, $byId[$zeroNet]['total']);
        $this->assertSame(0.3, $byId[$sameNameB]['expenses']);
        $this->assertArrayHasKey('unknown', $byId);
        $this->assertSame(lang('Reports.overview_unknown_account'), $byId['unknown']['name']);
        $this->assertSame(-0.25, $byId['unknown']['total']);
        $this->assertArrayNotHasKey($noActivity, $byId);
        $this->assertStringStartsWith('shared-a-', $byId[$sameNameA]['username']);
        $this->assertStringStartsWith('shared-b-', $byId[$sameNameB]['username']);
        $this->assertSame($drawer['total'], round(array_sum(array_column($drawer['accounts'], 'total')), 2));

        $receipt = $model->getReceiptData($now->setTime(0, 0), $now, true);
        $this->assertSame($drawer['accounts'], $receipt['cash_accounts']);
        $this->assertSame($drawer['total'], $receipt['drawer_cash']['total']);
        $this->assertArrayNotHasKey('cash_accounts', $model->getReceiptData($now->setTime(0, 0), $now, false));
    }

    /**
     * Omits drawer cash and its parts from receipt data without Receiving Reports access.
     */
    public function testReceiptOmitsDrawerCashWhenReceivingReportPermissionIsMissing(): void
    {
        $this->seedSales();

        $receipt = (new ReportsOverview())->getReceiptData($this->reportNow()->setTime(0, 0), $this->reportNow(), false);

        $this->assertArrayNotHasKey('drawer_cash', $receipt);
        $this->assertArrayNotHasKey('cash_receivings', $receipt);
        $this->assertArrayNotHasKey('cash_expenses', $receipt);
        $this->assertArrayHasKey('sales_total', $receipt);
        $this->assertArrayHasKey('payments', $receipt);
    }

    /**
     * Returns dollar-only payment and drawer shapes in both till layouts while keeping saved sales pounds.
     */
    public function testReceiptAmountsKeepTheirShapesInBothTillLayouts(): void
    {
        $this->seedSales();
        $savedSettings = config(OSPOS::class)->settings;

        try {
            foreach (['shop', 'restaurant'] as $layout) {
                config(OSPOS::class)->settings['till_layout'] = $layout;
                $receipt                                      = (new ReportsOverview())->getReceiptData($this->reportNow()->setTime(0, 0), $this->reportNow(), true);

                $this->assertArrayHasKey('lbp_total', $receipt['sales_total'], $layout);
                $this->assertArrayNotHasKey('lbp_total', $receipt['drawer_cash'], $layout);

                foreach ($receipt['payments'] as $payment) {
                    $this->assertSame(['total'], array_keys($payment), $layout);
                }

                $this->assertSame(['total'], array_keys($receipt['drawer_cash']), $layout);
                $this->assertSame(['total'], array_keys($receipt['cash_receivings']), $layout);
                $this->assertSame(['total'], array_keys($receipt['cash_expenses']), $layout);
            }
        } finally {
            config(OSPOS::class)->settings = $savedSettings;
        }
    }

    /**
     * Compares the three periods by currency amounts and starts both weekly ranges on Monday.
     */
    public function testComparisonsUseMoneyDifferencesAndMondayWeekStart(): void
    {
        $this->saveSale('2031-03-03 10:00:00', 100.4, lang('Sales.cash'), 9036000);
        $this->saveSale('2031-03-02 10:00:00', 110.0, lang('Sales.cash'), 9900000);
        $this->saveSale('2031-03-01 10:00:00', 500.0, lang('Sales.cash'), 45000000);
        $this->saveSale('2031-02-24 10:00:00', 90.0, lang('Sales.cash'), 8100000);
        $this->saveSale('2031-02-23 10:00:00', 800.0, lang('Sales.cash'), 72000000);
        $this->saveSale('2031-02-03 10:00:00', 210.0, lang('Sales.cash'), 18900000);

        $model    = new ReportsOverview();
        $overview = $model->getOverview($this->reportNow(), false);

        $this->assertSame(100.4, $overview['sales_week']['total']);
        $this->assertSame('worse', $overview['comparisons']['today']['status']);
        $this->assertSame(9.6, $overview['comparisons']['today']['difference']);
        $this->assertSame('better', $overview['comparisons']['week']['status']);
        $this->assertSame(10.4, $overview['comparisons']['week']['difference']);
        $this->assertSame('better', $overview['comparisons']['month']['status']);
        $this->assertSame(500.4, $overview['comparisons']['month']['difference']);
    }

    /**
     * Excludes yesterday's sales after the current clock time in both configured date modes.
     */
    public function testComparisonCutoffMatchesTimestampMode(): void
    {
        $this->saveSale('2031-03-02 12:00:00', 3.0, lang('Sales.cash'), 270000);
        $this->saveSale('2031-03-02 12:31:00', 20.0, lang('Sales.cash'), 1800000);
        $this->saveSale('2031-03-03 12:00:00', 4.0, lang('Sales.cash'), 360000);

        foreach (['', 'H:i:s'] as $dateMode) {
            config(OSPOS::class)->settings['date_or_time_format'] = $dateMode;
            $overview                                             = (new ReportsOverview())->getOverview($this->reportNow(), false);

            $this->assertSame('better', $overview['comparisons']['today']['status'], $dateMode);
            $this->assertSame(1.0, $overview['comparisons']['today']['difference'], $dateMode);
        }
    }

    /**
     * Includes February's final second when clamping, while keeping the clock time for matching days.
     */
    public function testMonthComparisonClampsToShortPreviousMonth(): void
    {
        $this->saveSale('2031-02-28 12:00:00', 2.0, lang('Sales.cash'), 180000);
        $this->saveSale('2031-02-28 23:59:59', 9.0, lang('Sales.cash'), 810000);
        $this->saveSale('2031-03-31 12:00:00', 4.0, lang('Sales.cash'), 360000);
        $now = new DateTimeImmutable('2031-03-31 12:30:00', new DateTimeZone(date_default_timezone_get()));

        $overview = (new ReportsOverview())->getOverview($now, false);

        $this->assertSame('worse', $overview['comparisons']['month']['status']);
        $this->assertSame(7.0, $overview['comparisons']['month']['difference']);

        $this->saveSale('2031-03-28 12:00:00', 3.0, lang('Sales.cash'), 270000);
        $this->saveSale('2031-03-28 12:31:00', 20.0, lang('Sales.cash'), 1800000);
        $this->saveSale('2031-04-28 12:00:00', 4.0, lang('Sales.cash'), 360000);
        $sameDayNow = new DateTimeImmutable('2031-04-28 12:30:00', new DateTimeZone(date_default_timezone_get()));
        $sameDay    = (new ReportsOverview())->getOverview($sameDayNow, false)['comparisons']['month'];

        $this->assertSame('better', $sameDay['status']);
        $this->assertSame(1.0, $sameDay['difference']);
    }

    /**
     * Treats a difference that rounds to zero in the store currency as the same amount.
     */
    public function testComparisonIsSameWhenDifferenceRoundsToZero(): void
    {
        $currentSaleId  = $this->saveSale('2031-03-03 10:00:00', 1.0, lang('Sales.cash'), 90000);
        $previousSaleId = $this->saveSale('2031-03-02 10:00:00', 1.0, lang('Sales.cash'), 90000);
        $this->database->table('sales_items')->where('sale_id', $currentSaleId)->update(['quantity_purchased' => 1.001]);
        $this->database->table('sales_items')->where('sale_id', $previousSaleId)->update(['quantity_purchased' => 1.004]);

        $comparison = (new ReportsOverview())->getOverview($this->reportNow(), false)['comparisons']['today'];

        $this->assertSame('same', $comparison['status']);
        $this->assertSame(0.0, $comparison['difference']);
    }

    /**
     * Shows today's full total as a better comparison when the earlier period has no sales.
     */
    public function testComparisonWithZeroEarlierTotalUsesFullCurrentTotal(): void
    {
        $this->saveSale('2031-03-03 10:00:00', 12.34, lang('Sales.cash'), 1110600);

        $comparison = (new ReportsOverview())->getOverview($this->reportNow(), false)['comparisons']['today'];

        $this->assertSame('better', $comparison['status']);
        $this->assertSame(12.34, $comparison['difference']);
    }

    /**
     * Compares a positive current total with a negative earlier total using the absolute difference.
     */
    public function testComparisonWithNegativeEarlierTotalUsesAbsoluteDifference(): void
    {
        $this->saveSale('2031-03-03 10:00:00', 5.0, lang('Sales.cash'), 450000);
        $this->saveSale('2031-03-02 10:00:00', 3.0, lang('Sales.cash'), -270000, SALE_TYPE_RETURN);

        $comparison = (new ReportsOverview())->getOverview($this->reportNow(), false)['comparisons']['today'];

        $this->assertSame('better', $comparison['status']);
        $this->assertSame(8.0, $comparison['difference']);
    }

    /**
     * Finds all-time best periods in SQL, subtracts returns, and picks the earliest tie.
     */
    public function testBestPeriodsSubtractReturnsAndChooseEarliestTies(): void
    {
        $scale = 1_000_000;
        $this->saveSale('1986-02-10 10:00:00', 25.0 * $scale, lang('Sales.cash'), 2250000 * $scale);
        $this->saveSale('1986-02-10 11:00:00', 5.0 * $scale, lang('Sales.cash'), -450000 * $scale, SALE_TYPE_RETURN);
        $this->saveSale('1986-02-24 10:00:00', 15.0 * $scale, lang('Sales.cash'), 1350000 * $scale);
        $this->saveSale('1986-02-24 11:00:00', 5.0 * $scale, lang('Sales.cash'), -450000 * $scale, SALE_TYPE_RETURN);
        $this->saveSale('1986-03-01 10:00:00', 10.0 * $scale, lang('Sales.cash'), 900000 * $scale);
        $this->saveSale('1986-03-03 10:00:00', 20.0 * $scale, lang('Sales.cash'), 1800000 * $scale);

        $now  = new DateTimeImmutable('1986-03-03 12:30:00', new DateTimeZone(date_default_timezone_get()));
        $best = (new ReportsOverview())->getOverview($now, false)['best_sales'];

        $this->assertSame('1986-02-10', $best['day']['start']);
        $this->assertSame(20_000_000.0, $best['day']['total']);
        $this->assertSame(1_800_000_000_000, $best['day']['lbp_total']);
        $this->assertSame('1986-02-10', $best['week']['start']);
        $this->assertSame('1986-02-16', $best['week']['end']);
        $this->assertSame(20_000_000.0, $best['week']['total']);
        $this->assertSame('1986-02-01', $best['month']['start']);
        $this->assertSame(30_000_000.0, $best['month']['total']);
        $this->assertSame(2_700_000_000_000, $best['month']['lbp_total']);
    }

    /**
     * Returns empty best-period rows for a future date range with no transactions.
     */
    public function testBestPeriodQueryReturnsEmptyForSalesFreeDateRange(): void
    {
        $summarySales = new Summary_sales();
        $inputs       = [
            'start_date'  => '9999-01-01',
            'end_date'    => '9999-01-31',
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];

        foreach (['day', 'week', 'month'] as $period) {
            foreach (['sales_items_taxes_temp', 'sales_payments_temp'] as $tableName) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($tableName));
            }

            $this->assertNull($summarySales->getBestPeriodData($inputs, $period), $period);
        }
    }

    /**
     * Excludes future-timestamped sales from tiles, receipt figures, and every graph range.
     */
    public function testDateOnlyReportsStopAtTheCurrentTimestamp(): void
    {
        $this->saveSale('2031-03-03 13:00:00', 99.0, lang('Sales.cash'), 8910000);
        $model = new ReportsOverview();
        $now   = $this->reportNow();

        $overview = $model->getOverview($now, true);
        $this->assertSame(0.0, $overview['sales_today']['total']);
        $this->assertSame(0.0, $overview['sales_week']['total']);
        $this->assertSame(0.0, $overview['sales_month']['total']);
        $this->assertSame(0.0, $overview['drawer_cash']['total']);
        $this->assertSame(0.0, $overview['drawer_cash']['cash_in']['total']);

        $receipt = $model->getReceiptData($now->setTime(0, 0), $now, true);
        $this->assertSame(0.0, $receipt['sales_total']['total']);
        $this->assertSame(0, $receipt['sales_count']);
        $this->assertSame([], $receipt['payments']);
        $this->assertSame(0.0, $receipt['drawer_cash']['total']);

        foreach (['hour', 'day', 'week', 'month', 'year'] as $period) {
            $graph = $model->getGraphData($period, $now);
            $this->assertSame(0.0, array_sum($graph['values']), $period);
        }

        $this->assertSame('', config(OSPOS::class)->settings['date_or_time_format']);
    }

    /**
     * Returns empty periods as zero and fills every requested chart bucket for all five ranges.
     */
    public function testGraphReturnsTheRightSalesInEveryBucket(): void
    {
        $this->seedSales();
        $model = new ReportsOverview();
        $now   = $this->reportNow();

        $hour = $model->getGraphData('hour', $now);
        $this->assertCount(24, $hour['labels']);
        $this->assertSame(30.0, $hour['values'][9]);
        $this->assertSame(20.0, $hour['values'][10]);
        $this->assertSame(-5.0, $hour['values'][11]);
        $this->assertSame(0.0, $hour['values'][23]);

        $day = $model->getGraphData('day', $now);
        $this->assertCount(30, $day['labels']);
        $this->assertSame(45.0, $this->valueForLabel($day, '03/03'));
        $this->assertSame(10.0, $this->valueForLabel($day, '02/03'));
        $this->assertSame(7.0, $this->valueForLabel($day, '28/02'));
        $this->assertSame(0.0, $day['values'][0]);

        $week = $model->getGraphData('week', $now);
        $this->assertCount(12, $week['labels']);
        $this->assertSame(45.0, $this->valueForLabel($week, '03/03'));
        $this->assertSame(17.0, $this->valueForLabel($week, '24/02'));
        $this->assertSame(0.0, $week['values'][0]);

        $month = $model->getGraphData('month', $now);
        $this->assertCount(12, $month['labels']);
        $this->assertSame(7.0, $this->valueForLabel($month, lang('Calendar.february') . ' 2031'));
        $this->assertSame(55.0, $this->valueForLabel($month, lang('Calendar.march') . ' 2031'));
        $this->assertSame(0.0, $month['values'][0]);

        $year = $model->getGraphData('year', $now);
        $this->assertCount(5, $year['labels']);
        $this->assertSame(62.0, $this->valueForLabel($year, '2031'));
        $this->assertSame(0.0, $this->valueForLabel($year, '2027'));
    }

    /**
     * Leaves the pound total unknown when any completed sale has no saved pound amount.
     */
    public function testMissingSavedSalePoundTotalRemainsUnknown(): void
    {
        $this->seedSales();
        $this->saveSale('2031-03-03 12:00:00', 1.0, lang('Sales.cash'), null);

        $overview = (new ReportsOverview())->getOverview($this->reportNow(), false);

        $this->assertSame(46.0, $overview['sales_today']['total']);
        $this->assertNull($overview['sales_today']['lbp_total']);
    }

    /**
     * Counts cash payment labels from English and Arabic for both request languages and merges receipt rows.
     */
    public function testCashPaymentsAreRecognizedAcrossLanguagesAndMergedOnReceipt(): void
    {
        $this->saveSale('2031-03-03 09:00:00', 8.0, 'Cash', 720000);
        $this->saveSale('2031-03-03 09:30:00', 12.0, 'نقدي', 1080000);
        $this->saveSale('2031-03-03 10:00:00', 4.0, 'Credit Card', 360000);
        $this->addReceiving('2031-03-03 08:00:00', 2.0, 'Cash', 180000);
        $this->addReceiving('2031-03-03 08:30:00', 3.0, 'نقدي', 270000);
        $this->addReceiving('2031-03-03 08:45:00', 10.0, 'Credit Card', 900000);
        $this->addExpense('2031-03-03 09:00:00', 1.0, 'Cash');
        $this->addExpense('2031-03-03 09:15:00', 2.0, 'نقدي');
        $this->addExpense('2031-03-03 09:30:00', 4.0, 'نقدا');
        $this->addExpense('2031-03-03 09:45:00', 10.0, 'Credit Card');

        $language     = service('language');
        $request      = service('request');
        $savedLocale  = $language->getLocale();
        $savedRequest = $request->getLocale();
        $now          = $this->reportNow();

        try {
            foreach ([['en', 'Cash'], ['ar-LB', 'نقدي']] as [$locale, $cashLabel]) {
                $language->setLocale($locale);
                $request->setLocale($locale);

                $model    = new ReportsOverview();
                $overview = $model->getOverview($now, true);
                $receipt  = $model->getReceiptData($now->setTime(0, 0), $now, true);

                $this->assertSame(8.0, $overview['drawer_cash']['total'], $locale);
                $this->assertSame(20.0, $overview['drawer_cash']['cash_in']['total'], $locale);
                $this->assertSame(5.0, $overview['drawer_cash']['receivings']['total'], $locale);
                $this->assertSame(7.0, $overview['drawer_cash']['expenses']['total'], $locale);
                $this->assertSame(20.0, $receipt['payments'][$cashLabel]['total'], $locale);
                $this->assertCount(2, $receipt['payments'], $locale);
                $this->assertSame(5.0, $receipt['cash_receivings']['total'], $locale);
                $this->assertSame(7.0, $receipt['cash_expenses']['total'], $locale);
            }
        } finally {
            $language->setLocale($savedLocale);
            $request->setLocale($savedRequest);
        }
    }

    /**
     * Seeds sales on Sunday, Monday, and the last day of the previous month.
     */
    private function seedSales(): void
    {
        $this->saveSale('2031-03-02 14:00:00', 10.0, lang('Sales.cash'), 900000);
        $this->saveSale('2031-03-03 09:00:00', 30.0, lang('Sales.cash'), 2700000);
        $this->saveSale('2031-03-03 10:00:00', 20.0, lang('Sales.credit'), 1800000);
        $this->saveSale('2031-03-03 11:00:00', 5.0, lang('Sales.cash'), -450000, SALE_TYPE_RETURN);
        $this->saveSale('2031-02-28 12:00:00', 7.0, lang('Sales.cash'), 630000);
    }

    /**
     * Saves a completed sale or return, sets its report date and stores its payment type.
     */
    private function saveSale(string $saleTime, float $amount, string $paymentType, ?int $lbpTotal, int $saleType = SALE_TYPE_POS): int
    {
        $fixture    = $this->getFixture();
        $saleStatus = (string) COMPLETED;
        $quantity   = $saleType === SALE_TYPE_RETURN ? -1 : 1;
        $paidAmount = $quantity * $amount;
        $items      = [[
            'item_id'       => $fixture['item_id'],
            'line'          => 1,
            'description'   => 'Reports overview fixture',
            'serialnumber'  => '',
            'quantity'      => $quantity,
            'discount'      => '0.00',
            'discount_type' => PERCENT,
            'cost_price'    => '0.50',
            'price'         => number_format($amount, 2, '.', ''),
            'item_location' => $fixture['location_id'],
            'print_option'  => PRINT_YES,
        ]];
        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $paidAmount,
            'cash_refund'     => 0,
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]];
        $taxes  = [[], []];
        $saleId = (new Sale())->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $this->employeeId,
            'Reports overview fixture',
            null,
            null,
            null,
            $saleType,
            $payments,
            null,
            $taxes,
            $lbpTotal,
            $lbpTotal === null ? null : 90000.0,
        );

        if ($saleId < 1) {
            throw new RuntimeException('Unable to create a Reports overview sale fixture.');
        }

        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime]);
        $this->database->table('sales_payments')->where('sale_id', $saleId)->update(['payment_type' => $paymentType]);

        return $saleId;
    }

    /**
     * Saves report lines with their saved TVA, discounts, offer data, return links, and item cost snapshots.
     *
     * @param list<array<string, mixed>> $lines Saved sale-line values.
     */
    private function saveProfitSale(
        string $saleTime,
        array $lines,
        int $saleType = SALE_TYPE_POS,
        ?string $saleDiscount = null,
        ?int $saleDiscountType = null,
        int $customerId = NEW_ENTRY,
    ): int {
        $fixture     = $this->getFixture();
        $items       = [];
        $taxByRate   = [];
        $itemTaxRows = [];
        $this->database->table('items')->where('item_id', $fixture['item_id'])->update(['cost_price' => $lines[0]['cost_price']]);

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $items[]    = [
                'item_id'             => $fixture['item_id'],
                'line'                => $lineNumber,
                'description'         => 'Reports overview profit fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => '0.00',
                'discount_type'       => PERCENT,
                'sale_discount_share' => $line['sale_discount_share'] ?? '0.00',
                'cost_price'          => $line['cost_price'],
                'price'               => $line['price'],
                'item_location'       => $fixture['location_id'],
                'print_option'        => PRINT_YES,
                'return_sale_id'      => $line['return_sale_id'] ?? null,
                'return_line'         => $line['return_line'] ?? null,
                'offer_id'            => $line['offer_id'] ?? null,
                'offer_quantity'      => $line['offer_quantity'] ?? null,
                'offer_discount'      => $line['offer_discount'] ?? '0.00',
                'box_kind'            => $line['box_kind'] ?? null,
            ];

            if (! isset($line['tax_rate']) && ! isset($line['taxes'])) {
                continue;
            }

            $taxes = $line['taxes'] ?? [[
                'rate'   => $line['tax_rate'],
                'amount' => $line['tax_amount'],
                'type'   => $line['tax_type'] ?? Tax_lib::TAX_TYPE_EXCLUDED,
            ]];

            foreach ($taxes as $tax) {
                $rate          = (string) $tax['rate'];
                $taxAmount     = (string) $tax['amount'];
                $taxType       = $tax['type'] ?? Tax_lib::TAX_TYPE_EXCLUDED;
                $itemTaxRows[] = [
                    'item_id'           => $fixture['item_id'],
                    'line'              => $lineNumber,
                    'name'              => 'TVA',
                    'percent'           => $rate,
                    'tax_type'          => $taxType,
                    'rounding_code'     => 1,
                    'cascade_sequence'  => 0,
                    'item_tax_amount'   => $taxAmount,
                    'sales_tax_code_id' => null,
                    'tax_category_id'   => null,
                    'jurisdiction_id'   => null,
                ];

                if (! isset($taxByRate[$rate])) {
                    $taxByRate[$rate] = [
                        'jurisdiction_id'   => null,
                        'tax_category_id'   => null,
                        'tax_type'          => $taxType,
                        'tax_group'         => 'TVA',
                        'sale_tax_basis'    => '0.0000',
                        'sale_tax_amount'   => '0.00',
                        'print_sequence'    => count($taxByRate) + 1,
                        'name'              => 'TVA',
                        'tax_rate'          => $rate,
                        'sales_tax_code_id' => null,
                        'rounding_code'     => 1,
                    ];
                }
                $taxByRate[$rate]['sale_tax_amount'] = number_format((float) $taxByRate[$rate]['sale_tax_amount'] + (float) $taxAmount, 2, '.', '');
            }
        }

        $salesTaxes = [array_values($taxByRate), $itemTaxRows];
        $saleStatus = (string) COMPLETED;
        $payments   = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '0.00',
            'cash_refund'     => '0.00',
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]];
        $saleId = (new Sale())->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            $customerId,
            $this->employeeId,
            'Reports overview profit fixture',
            null,
            null,
            null,
            $saleType,
            $payments,
            null,
            $salesTaxes,
            null,
            null,
            $saleDiscount,
            $saleDiscountType,
        );

        if ($saleId < 1) {
            throw new RuntimeException('Unable to create a Reports overview profit sale fixture.');
        }

        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime]);

        return $saleId;
    }

    /**
     * Returns permission-gated item profit for one full test date.
     *
     * @return array<string, float> Item profit values for the selected date.
     */
    private function receiptForDate(string $date): array
    {
        $timezone = new DateTimeZone(date_default_timezone_get());
        $figures  = $this->withCleanSalesReportTables(static fn (): array => (new ReportsOverview())->getReceiptData(
            new DateTimeImmutable($date . ' 00:00:00', $timezone),
            new DateTimeImmutable($date . ' 23:59:59', $timezone),
            true,
        ));

        return $figures['item_profit'];
    }

    /**
     * Adds a saved receiving total for report cost and drawer calculations.
     */
    private function addReceiving(
        string $receivingTime,
        float $amount,
        string $paymentType,
        int $lbpTotal,
        ?int $employeeId = null,
        float $vatAmount = 0.0,
        float $quantity = 1.0,
    ): int {
        $fixture = $this->getFixture();
        $this->database->table('receivings')->insert([
            'receiving_time'    => $receivingTime,
            'supplier_id'       => null,
            'employee_id'       => $employeeId ?? $this->employeeId,
            'comment'           => 'Reports overview fixture',
            'payment_type'      => $paymentType,
            'reference'         => null,
            'lbp_total'         => $lbpTotal,
            'lbp_exchange_rate' => 90000,
        ]);
        $receivingId          = (int) $this->database->insertID();
        $this->receivingIds[] = $receivingId;
        $this->database->table('receivings_items')->insert([
            'receiving_id'       => $receivingId,
            'item_id'            => $fixture['item_id'],
            'description'        => 'Reports overview fixture',
            'serialnumber'       => '',
            'line'               => 1,
            'quantity_purchased' => $quantity,
            'item_cost_price'    => 0.5,
            'item_unit_price'    => $amount,
            'discount'           => 0,
            'discount_type'      => PERCENT,
            'item_location'      => $fixture['location_id'],
            'receiving_quantity' => 1,
            'vat_amount'         => $vatAmount,
        ]);

        return $receivingId;
    }

    /**
     * Adds a saved expense for a payment type and date.
     */
    private function addExpense(string $date, float $amount, string $paymentType, ?int $employeeId = null, bool $deleted = false): int
    {
        $this->database->table('expenses')->insert([
            'date'                => $date,
            'amount'              => $amount,
            'payment_type'        => $paymentType,
            'expense_category_id' => $this->expenseCategoryId,
            'description'         => 'Reports overview fixture',
            'employee_id'         => $employeeId ?? $this->employeeId,
            'deleted'             => $deleted ? 1 : 0,
        ]);
        $expenseId          = (int) $this->database->insertID();
        $this->expenseIds[] = $expenseId;

        return $expenseId;
    }

    /**
     * Adds a cash expense whose saved employee row is missing so the report uses Unknown account.
     */
    private function addOrphanCashExpense(string $date, float $amount): void
    {
        $this->database->query('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $this->addExpense($date, $amount, lang('Expenses.cash'), 999999);
        } finally {
            $this->database->query('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * Creates a separate test employee, optionally soft-deleted, and returns the saved person ID.
     */
    private function createEmployee(string $firstName, string $lastName, string $username, int $deleted = 0): int
    {
        $this->database->table('people')->insert([
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'phone_number' => '',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $employeeId = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'username'     => $username . '-' . bin2hex(random_bytes(3)),
            'password'     => password_hash('reports-overview-test', PASSWORD_DEFAULT),
            'person_id'    => $employeeId,
            'deleted'      => $deleted,
            'hash_version' => 2,
        ]);
        $this->createdEmployeeIds[] = $employeeId;

        return $employeeId;
    }

    /**
     * Indexes the per-account results by employee ID, with missing employees under `unknown`.
     *
     * @param list<array{id: int|null, name: string, username: string|null, total: float, cash_in: float, receivings: float, expenses: float}> $accounts Account rows.
     *
     * @return array<int|string, array<string, mixed>> Account rows by ID.
     */
    private function accountsById(array $accounts): array
    {
        $indexed = [];

        foreach ($accounts as $account) {
            $indexed[$account['id'] ?? 'unknown'] = $account;
        }

        return $indexed;
    }

    /**
     * Returns the current Summary Sales total for a date range.
     */
    private function summarySalesTotal(string $start, string $end): float
    {
        $summary = $this->withCleanSalesReportTables(static fn (): array => (new Summary_sales())->getSummaryData([
            'start_date'  => $start,
            'end_date'    => $end,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ]));

        return (float) ($summary['total'] ?? 0);
    }

    /**
     * Runs one sales report with new temporary tables and drops them when the query ends.
     *
     * @param callable(): array $report Report query for one fixture.
     *
     * @return array<string, mixed> The report row returned by the query.
     */
    private function withCleanSalesReportTables(callable $report): array
    {
        $this->dropSalesReportTables();

        try {
            return $report();
        } finally {
            $this->dropSalesReportTables();
        }
    }

    /**
     * Drops the temporary tables created by sales report models.
     */
    private function dropSalesReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $tableName) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($tableName));
        }
    }

    /**
     * Creates a temporary customer with a people row for summary and specific customer reports.
     */
    private function createReportCustomer(): int
    {
        $personId = $this->createReportPerson('VAT', 'Customer');
        $this->database->table('customers')->insert([
            'person_id'      => $personId,
            'company_name'   => 'VAT report customer',
            'account_number' => 'vat-customer-' . bin2hex(random_bytes(4)),
            'taxable'        => 1,
            'tax_id'         => '',
            'deleted'        => 0,
        ]);
        $this->createdCustomerIds[] = $personId;

        return $personId;
    }

    /**
     * Creates a temporary supplier with a people row for summary and specific supplier reports.
     */
    private function createReportSupplier(): int
    {
        $personId = $this->createReportPerson('VAT', 'Supplier');
        $this->database->table('suppliers')->insert([
            'person_id'      => $personId,
            'company_name'   => 'VAT report supplier',
            'agency_name'    => '',
            'account_number' => 'vat-supplier-' . bin2hex(random_bytes(4)),
            'category'       => 0,
            'tax_id'         => '',
            'deleted'        => 0,
        ]);
        $this->createdSupplierIds[] = $personId;

        return $personId;
    }

    /**
     * Creates a people row used by a temporary customer or supplier fixture.
     */
    private function createReportPerson(string $firstName, string $lastName): int
    {
        $this->database->table('people')->insert([
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'phone_number' => '',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId                       = (int) $this->database->insertID();
        $this->createdReportPeopleIds[] = $personId;

        return $personId;
    }

    /**
     * Returns the seeded item and first active location, creating the item once per test.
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
            'name'                  => 'Reports overview fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => 'reports-overview-' . bin2hex(random_bytes(4)),
            'description'           => 'Reports overview fixture',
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
            throw new RuntimeException('Unable to create the Reports overview item fixture.');
        }

        $this->fixture = [
            'item_id'     => (int) $itemData['item_id'],
            'location_id' => (int) $location->location_id,
        ];

        return $this->fixture;
    }

    /**
     * Removes the sales, payment rows, inventory entries, and item created by this test.
     */
    private function removeSales(): void
    {
        if ($this->saleIds !== []) {
            foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $tableName) {
                $this->database->table($tableName)->whereIn('sale_id', $this->saleIds)->delete();
            }

            foreach ($this->saleIds as $saleId) {
                $this->database->table('inventory')->where('trans_comment', 'POS ' . $saleId)->delete();
            }
        }

        if ($this->offerIds !== [] && $this->database->tableExists('item_offers')) {
            $this->database->table('item_offers')->whereIn('offer_id', $this->offerIds)->delete();
        }

        if ($this->fixture !== null) {
            $itemId = $this->fixture['item_id'];
            $this->database->table('inventory')->where('trans_items', $itemId)->delete();
            $this->database->table('item_quantities')->where('item_id', $itemId)->delete();
            $this->database->table('items_taxes')->where('item_id', $itemId)->delete();
            $this->database->table('items')->where('item_id', $itemId)->delete();
        }
    }

    /**
     * Builds the fixed test time in the configured application timezone.
     */
    private function reportNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::REPORT_NOW, new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Returns one chart value by its display label.
     *
     * @param array{labels: list<string>, values: list<float>} $graph Chart data.
     */
    private function valueForLabel(array $graph, string $label): float
    {
        $index = array_search($label, $graph['labels'], true);

        if ($index === false) {
            throw new RuntimeException('The chart does not contain label ' . $label . '.');
        }

        return $graph['values'][$index];
    }
}
