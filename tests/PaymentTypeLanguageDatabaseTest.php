<?php

namespace Tests;

use App\Controllers\Expenses as ExpensesController;
use App\Libraries\Audit_log_format;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Item;
use App\Models\Receiving;
use App\Models\Reports\Detailed_receivings;
use App\Models\Reports\Summary_payments;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Covers historical multilingual payment rows and fixed-value sales (#371, #425).
 *
 * Historical rows keep the cashier's word, while newly saved rows use the fixed English value.
 *
 * @internal
 */
final class PaymentTypeLanguageDatabaseTest extends CIUnitTestCase
{
    private const DAY = '2032-07-01';

    private $database;
    private array $saleIds          = [];
    private array $expenseIds       = [];
    private array $receivingIds     = [];
    private ?int $expenseCategoryId = null;
    private ?int $itemId            = null;
    private string $savedLocale;
    private mixed $savedDateFormat = null;
    private mixed $savedTillLayout = null;

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        $this->savedLocale = service('language')->getLocale();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->savedDateFormat                                = config(OSPOS::class)->settings['date_or_time_format'] ?? null;
        $this->savedTillLayout                                = config(OSPOS::class)->settings['till_layout'] ?? null;
        config(OSPOS::class)->settings['date_or_time_format'] = '';
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->receivingIds !== []) {
                $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $this->receivingIds)->delete();
                $this->database->table('receivings_items')->whereIn('receiving_id', $this->receivingIds)->delete();
                $this->database->table('receivings')->whereIn('receiving_id', $this->receivingIds)->delete();
            }

            if ($this->expenseIds !== []) {
                $this->database->table('expenses')->whereIn('expense_id', $this->expenseIds)->delete();
            }

            if ($this->expenseCategoryId !== null) {
                $this->database->table('expense_categories')->where('expense_category_id', $this->expenseCategoryId)->delete();
            }

            if ($this->saleIds !== []) {
                $this->database->table('sales_payments')->whereIn('sale_id', $this->saleIds)->delete();
                $this->database->table('sales_items')->whereIn('sale_id', $this->saleIds)->delete();
                $this->database->table('sales')->whereIn('sale_id', $this->saleIds)->delete();
            }

            if ($this->itemId !== null) {
                $this->database->table('inventory')->where('trans_items', $this->itemId)->delete();

                foreach (['item_quantities', 'items_taxes', 'items'] as $table) {
                    $this->database->table($table)->where('item_id', $this->itemId)->delete();
                }
            }

            foreach (['sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp', 'sales_payments_temp', 'sales_items_taxes_temp', 'receivings_items_temp'] as $table) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
            }

            config(OSPOS::class)->settings['date_or_time_format'] = $this->savedDateFormat;
            config(OSPOS::class)->settings['till_layout']         = $this->savedTillLayout;
        }

        $this->useLocale($this->savedLocale);
        $this->saleIds      = [];
        $this->expenseIds   = [];
        $this->receivingIds = [];
        $this->itemId       = null;
        parent::tearDown();
    }

    /**
     * Shows one cash row in the Payments report, which the cash-up also reads, for an English and an Arabic viewer.
     */
    public function testPaymentsReportCountsBothCashWordsAsOneRow(): void
    {
        $this->saveSale('Cash', '10.00', '1.25');
        $this->saveSale('نقدي', '20.00', '0.50');
        $this->saveSale('نقدي', '5.00');
        $this->useLocale('ar-LB');
        $fixedSaleId = $this->saveSaleThroughModel(false);
        $this->database->table('sales')->where('sale_id', $fixedSaleId)->update(['sale_time' => self::DAY . ' 10:00:00']);

        foreach (['en' => 'Cash', 'ar-LB' => 'نقدي'] as $locale => $cash) {
            $this->useLocale($locale);
            $rows = array_values(array_filter(
                (new Summary_payments())->getData(['start_date' => self::DAY, 'end_date' => self::DAY, 'sale_type' => 'complete', 'location_id' => 'all']),
                static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_payments'),
            ));

            $this->assertSame([$cash], array_column($rows, 'trans_type'), "Payments rows for {$locale}");
            $this->assertSame(4, (int) $rows[0]['trans_sales']);
            $this->assertEqualsWithDelta(43.25, (float) $rows[0]['trans_amount'], 0.001);
            $this->assertEqualsWithDelta(45.00, (float) $rows[0]['trans_payments'], 0.001);
            $this->assertEqualsWithDelta(1.75, (float) $rows[0]['trans_refunded'], 0.001);

            $now      = new DateTimeImmutable(self::DAY . ' 12:00:00');
            $overview = (new ReportsOverview())->getOverview($now, true);
            $receipt  = (new ReportsOverview())->getReceiptData($now->setTime(0, 0), $now, true);
            $this->assertSame(43.25, $overview['drawer_cash']['total'], "Drawer cash for {$locale}");
            $this->assertSame(43.25, $overview['drawer_cash']['cash_in']['total'], "Cash sales for {$locale}");
            $this->assertSame(43.25, $receipt['drawer_cash']['total'], "Receipt drawer cash for {$locale}");
            $this->assertSame(43.25, $receipt['payments'][$cash]['total'], "Receipt cash total for {$locale}");
        }
    }

    /**
     * Shows one cash line in the Daily Sales footer, and the "only cash" filter keeps both words.
     */
    public function testDailySalesFooterAndCashFilterIncludeBothWords(): void
    {
        $this->saveSale('Cash', '10.00');
        $this->saveSale('نقدي', '20.00');
        $this->useLocale('ar-LB');
        $fixedSaleId = $this->saveSaleThroughModel(false);
        $this->database->table('sales')->where('sale_id', $fixedSaleId)->update(['sale_time' => self::DAY . ' 10:00:00']);

        foreach (['en' => 'Cash', 'ar-LB' => 'نقدي'] as $locale => $cash) {
            $this->useLocale($locale);

            foreach ([false, true] as $onlyCash) {
                $rows = (new Sale())->get_payments_summary('', $this->filters($onlyCash));

                $this->assertSame([$cash], array_column($rows, 'payment_type'), "{$locale}, only cash: " . var_export($onlyCash, true));
                $this->assertSame(3, (int) $rows[0]['count']);
                $this->assertEqualsWithDelta(40.00, (float) $rows[0]['payment_amount'], 0.001);
            }
        }
    }

    /**
     * Saves the till's Arabic cash and cash adjustment as fixed English values in both till layouts.
     */
    #[DataProvider('tillLayouts')]
    public function testSaleSavedInArabicUsesFixedPaymentValues(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $sale_id = $this->saveSaleThroughModel();

        $types = array_column(
            $this->database->table('sales_payments')->select('payment_type')->where('sale_id', $sale_id)->orderBy('payment_id')->get()->getResultArray(),
            'payment_type',
        );

        $this->assertSame(['Cash', 'Cash Adjustment'], $types);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tillLayouts(): array
    {
        return ['shop' => ['shop'], 'restaurant' => ['restaurant']];
    }

    /**
     * Finds sales of both cash words in the Daily Sales list with the "only cash" filter.
     */
    public function testSalesListCashFilterFindsBothWords(): void
    {
        $this->saveSale('Cash', '10.00', '0.00', true);
        $this->saveSale('نقدي', '20.00', '0.00', true);
        $this->useLocale('ar-LB');
        $fixedSaleId = $this->saveSaleThroughModel(false);
        $this->database->table('sales')->where('sale_id', $fixedSaleId)->update(['sale_time' => self::DAY . ' 10:00:00']);

        foreach (['en', 'ar-LB'] as $locale) {
            $this->useLocale($locale);

            $this->assertSame(3, (new Sale())->get_found_rows('', $this->filters(true)), $locale);
        }
    }

    /**
     * Saves Arabic Cash and External expenses with fixed values and leaves old Arabic cash words unchanged.
     */
    #[DataProvider('tillLayouts')]
    public function testArabicExpenseSaveUsesFixedValueAndUnchangedLegacyCashKeepsItsWord(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $newExpenseId = $this->saveExpenseThroughController(NEW_ENTRY, lang('Expenses.cash'));
        $this->assertSame('Cash', $this->database->table('expenses')->select('payment_type')->where('expense_id', $newExpenseId)->get()->getRow()->payment_type);

        $externalExpenseId = $this->saveExpenseThroughController(NEW_ENTRY, lang('Expenses.external'));
        $storedExternal    = $this->database->table('expenses')->select('payment_type')->where('expense_id', $externalExpenseId)->get()->getRow()->payment_type;
        $this->assertSame('External', $storedExternal);

        foreach (['en', 'ar-LB', 'ar-EG'] as $locale) {
            $this->useLocale($locale);
            $this->assertSame(lang('Expenses.external'), localize_payment_type($storedExternal, FIXED_EXPENSE_PAYMENT_TYPES), "Expense label in {$locale}");
        }

        foreach (['نقدي', 'نقدا'] as $legacyType) {
            $expenseId = $this->insertExpense($legacyType, '10.00');
            $this->saveExpenseThroughController($expenseId, 'Cash');

            $this->assertSame($legacyType, $this->database->table('expenses')->select('payment_type')->where('expense_id', $expenseId)->get()->getRow()->payment_type);
        }
    }

    /**
     * Finds every Arabic and fixed payment value from either UI language and merges expense cash totals.
     */
    public function testExpenseFiltersSummaryRowsAndPrintTotalsMergeLegacyAndFixedTypes(): void
    {
        helper('tabular');
        $this->insertExpense('نقدي', '10.00');
        $this->insertExpense('نقدا', '20.00');
        $this->insertExpense('Cash', '30.00');
        $this->insertExpense('External', '40.00');
        $this->insertExpense('خارجي', '50.00');

        foreach (['due' => 'Due', 'check' => 'Check', 'credit' => 'Credit Card', 'debit' => 'Debit Card'] as $filter => $fixed) {
            $salesLine = 'Sales.' . $filter;
            $this->insertExpense((string) lang($salesLine, [], 'ar-LB'), '1.00');
            $this->insertExpense($fixed, '2.00');
        }

        foreach (['en' => 'Cash', 'ar-LB' => 'نقدي'] as $locale => $cashLabel) {
            $this->useLocale($locale);
            $cashFilters = $this->expenseFilters(['only_cash' => true]);
            $cashRows    = (new Expense())->search('', $cashFilters, 0, 0)->getResult();
            $cashSummary = (new Expense())->get_payments_summary('', $cashFilters);
            $htmlSummary = get_expenses_manage_payments_summary($cashSummary, (new Expense())->search('', $cashFilters, 0, 0));
            $printTotals = get_expenses_payment_totals($cashRows);

            $this->assertCount(3, $cashRows, "Cash rows for {$locale}");
            $this->assertCount(3, $cashSummary, "Raw cash groups for {$locale}");
            $this->assertSame(['Cash' => '60.00'], $printTotals, "Print cash total for {$locale}");
            $this->assertSame(1, substr_count($htmlSummary, $cashLabel . ':'));
            $this->assertStringContainsString(to_currency(60), $htmlSummary);

            $externalFilters = $this->expenseFilters(['only_external' => true]);
            $externalRows    = (new Expense())->search('', $externalFilters, 0, 0)->getResult();
            $externalSummary = (new Expense())->get_payments_summary('', $externalFilters);
            $externalHtml    = get_expenses_manage_payments_summary($externalSummary, (new Expense())->search('', $externalFilters, 0, 0));

            $this->assertCount(2, $externalRows, "External rows for {$locale}");
            $this->assertCount(2, $externalSummary, "External groups for {$locale}");
            $this->assertEqualsWithDelta(90.0, (float) array_sum(array_column($externalSummary, 'amount')), 0.001, "External total for {$locale}");
            $this->assertSame(1, substr_count($externalHtml, lang('Expenses.external') . ':'));
            $this->assertStringContainsString(to_currency(90), $externalHtml);

            $cashUpsFilters = $cashFilters;
            unset($cashUpsFilters['only_external']);
            $cashUpsSummary = (new Expense())->get_payments_summary('', $cashUpsFilters);
            $cashUpsRows    = (new Expense())->search('', $cashUpsFilters, 0, 0)->getResult();
            $this->assertEqualsWithDelta(60.0, (float) array_sum(array_column($cashUpsSummary, 'amount')), 0.001, "Cashups filter without only_external for {$locale}");
            $this->assertCount(3, $cashUpsRows, "Expense list filter without only_external for {$locale}");

            foreach (['due', 'check', 'credit', 'debit'] as $filter) {
                $rows = (new Expense())->search('', $this->expenseFilters(['only_' . $filter => true]), 0, 0)->getResult();
                $this->assertCount(2, $rows, "{$filter} rows for {$locale}");
            }
        }
    }

    /**
     * Stores new Arabic receiving cash as Cash, translates report and audit output, and counts both in cash-up.
     */
    #[DataProvider('tillLayouts')]
    public function testArabicReceivingCashIsFixedLocalizedAndCountedByCashUp(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $expenseId = $this->insertExpense('Cash', '7.00');

        $locationId  = (int) $this->database->table('stock_locations')->where('deleted', 0)->get()->getRow()->location_id;
        $receivingId = (new Receiving())->save_value([[
            'item_id'            => $this->getItemId(),
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => 1,
            'receiving_quantity' => 1,
            'discount'           => '0.00',
            'discount_type'      => PERCENT,
            'price'              => '5.00',
            'item_location'      => $locationId,
            'free_quantity'      => 0,
            'vat_rate'           => 0,
        ]], null, 1, 'Fixed receiving fixture', 'payment-language-receiving', lang('Sales.cash'), NEW_ENTRY, null, null, 'USD');

        $this->assertGreaterThan(0, $receivingId);
        $this->receivingIds[] = $receivingId;
        $this->database->table('receivings')->where('receiving_id', $receivingId)->update(['receiving_time' => self::DAY . ' 10:00:00']);
        $this->assertSame('Cash', $this->database->table('receivings')->select('payment_type')->where('receiving_id', $receivingId)->get()->getRow()->payment_type);

        $audit = $this->database->table('audit_log')->where('record_type', 'receiving')->where('record_id', $receivingId)->get()->getRowArray();
        $this->assertNotNull($audit);
        $snapshot = json_decode((string) $audit['new_values'], true);
        $this->assertSame('Cash', $snapshot['receiving']['payment_type']);

        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $receivingId]);

        foreach (['en' => 'Cash', 'ar-LB' => 'نقدي'] as $locale => $cashLabel) {
            $this->useLocale($locale);
            $row = $report->getDataByReceivingId((string) $receivingId);

            $this->assertSame($cashLabel, $row['payment_type'], "Detailed receiving for {$locale}");
            $auditLines    = Audit_log_format::describe(null, $snapshot);
            $receivingLine = current(array_filter(
                $auditLines,
                static fn (string $line): bool => str_starts_with($line, 'receiving: '),
            ));
            $this->assertIsString($receivingLine);
            $this->assertStringContainsString('"payment_type":"' . $cashLabel . '"', $receivingLine, "Receiving audit for {$locale}");

            $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable(self::DAY . ' 12:00:00'), true);
            $this->assertSame(5.0, $overview['drawer_cash']['receivings']['total'], "Receiving drawer cash for {$locale}");
            $this->assertSame(7.0, $overview['drawer_cash']['expenses']['total'], "Expense drawer cash for {$locale}");
        }

        // A receiving and an expense saved before this fix keep their Arabic word and read the same way.
        $this->database->table('receivings')->where('receiving_id', $receivingId)->update(['payment_type' => 'نقدي']);
        $this->insertExpense('نقدا', '3.00');
        $report->create(['receiving_id' => $receivingId]);

        foreach (['en' => 'Cash', 'ar-LB' => 'نقدي'] as $locale => $cashLabel) {
            $this->useLocale($locale);

            $this->assertSame($cashLabel, $report->getDataByReceivingId((string) $receivingId)['payment_type'], "Old detailed receiving for {$locale}");

            $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable(self::DAY . ' 12:00:00'), true);
            $this->assertSame(5.0, $overview['drawer_cash']['receivings']['total'], "Old receiving drawer cash for {$locale}");
            $this->assertSame(10.0, $overview['drawer_cash']['expenses']['total'], "Old and new expense drawer cash for {$locale}");
        }
    }

    /**
     * Stores an Arabic External receiving as External and localizes its detailed report and audit values.
     */
    #[DataProvider('tillLayouts')]
    public function testArabicExternalReceivingStoresFixedAndLocalizes(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $locationId  = (int) $this->database->table('stock_locations')->where('deleted', 0)->get()->getRow()->location_id;
        $receivingId = (new Receiving())->save_value([[
            'item_id'            => $this->getItemId(),
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => 1,
            'receiving_quantity' => 1,
            'discount'           => '0.00',
            'discount_type'      => PERCENT,
            'price'              => '5.00',
            'item_location'      => $locationId,
            'free_quantity'      => 0,
            'vat_rate'           => 0,
        ]], null, 1, 'External receiving fixture', 'external-receiving', lang('Sales.external'), NEW_ENTRY, null, null, 'USD');

        $this->assertGreaterThan(0, $receivingId);
        $this->receivingIds[] = $receivingId;
        $this->database->table('receivings')->where('receiving_id', $receivingId)->update(['receiving_time' => self::DAY . ' 10:00:00']);
        $this->assertSame('External', $this->database->table('receivings')->select('payment_type')->where('receiving_id', $receivingId)->get()->getRow()->payment_type);

        $audit = $this->database->table('audit_log')->where('record_type', 'receiving')->where('record_id', $receivingId)->get()->getRowArray();
        $this->assertNotNull($audit);
        $snapshot = json_decode((string) $audit['new_values'], true);
        $this->assertSame('External', $snapshot['receiving']['payment_type']);

        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $receivingId]);

        foreach (['en' => 'External', 'ar-LB' => 'خارجي', 'ar-EG' => 'خارجي'] as $locale => $externalLabel) {
            $this->useLocale($locale);
            $this->assertSame($externalLabel, $report->getDataByReceivingId((string) $receivingId)['payment_type'], "Detailed receiving for {$locale}");

            $auditLines    = Audit_log_format::describe(null, $snapshot);
            $receivingLine = current(array_filter(
                $auditLines,
                static fn (string $line): bool => str_starts_with($line, 'receiving: '),
            ));
            $this->assertIsString($receivingLine);
            $this->assertStringContainsString('"payment_type":"' . $externalLabel . '"', $receivingLine, "Receiving audit for {$locale}");

            $receipt = (new ReportsOverview())->getReceiptData(new DateTimeImmutable(self::DAY . ' 00:00:00'), new DateTimeImmutable(self::DAY . ' 23:59:59'), true);
            $this->assertSame(5.0, $receipt['bought_total'], "Purchase total for {$locale}");
            $this->assertSame(0.0, $receipt['drawer_cash']['total'], "External receiving drawer cash for {$locale}");
        }
    }

    /**
     * Moves an edited expense from Cash to External and back in both till layouts.
     */
    #[DataProvider('tillLayouts')]
    public function testChangingExpenseCashToExternalAndBackUpdatesDrawer(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $settings  = config(OSPOS::class)->settings;
        $date      = date($settings['dateformat'] . ' ' . $settings['timeformat'], strtotime(self::DAY . ' 10:00:00'));
        $expenseId = $this->saveExpenseThroughController(NEW_ENTRY, lang('Expenses.cash'), $date);
        $start     = new DateTimeImmutable(self::DAY . ' 00:00:00');
        $end       = new DateTimeImmutable(self::DAY . ' 23:59:59');
        $reports   = new ReportsOverview();

        $this->assertSame(-10.0, $reports->getReceiptData($start, $end, true)['drawer_cash']['total']);

        $this->saveExpenseThroughController($expenseId, lang('Expenses.external'), $date);
        $this->assertSame(0.0, $reports->getReceiptData($start, $end, true)['drawer_cash']['total']);

        $this->saveExpenseThroughController($expenseId, lang('Expenses.cash'), $date);
        $this->assertSame(-10.0, $reports->getReceiptData($start, $end, true)['drawer_cash']['total']);
    }

    /**
     * Saves one completed sale with one payment on the test day.
     */
    private function saveSale(string $paymentType, string $amount, string $cashRefund = '0.00', bool $withLine = false): void
    {
        $this->database->table('sales')->insert([
            'sale_time'   => self::DAY . ' 10:00:00',
            'employee_id' => 1,
            'comment'     => 'Payment language fixture',
            'sale_status' => COMPLETED,
            'sale_type'   => SALE_TYPE_POS,
        ]);
        $saleId          = (int) $this->database->insertID();
        $this->saleIds[] = $saleId;

        $this->database->table('sales_payments')->insert([
            'sale_id'        => $saleId,
            'payment_type'   => $paymentType,
            'payment_amount' => $amount,
            'cash_refund'    => $cashRefund,
        ]);

        if ($withLine) {
            // The sales list starts from the sale lines, so it needs one.
            $this->database->table('sales_items')->insert([
                'sale_id'            => $saleId,
                'item_id'            => $this->getItemId(),
                'line'               => 1,
                'description'        => '',
                'serialnumber'       => '',
                'quantity_purchased' => 1,
                'item_cost_price'    => '0.50',
                'item_unit_price'    => $amount,
                'discount'           => 0,
                'discount_type'      => PERCENT,
                'item_location'      => (int) $this->database->table('stock_locations')->where('deleted', 0)->get()->getRow()->location_id,
                'print_option'       => PRINT_YES,
            ]);
        }
    }

    /**
     * Saves a complete sale through the model in the current locale and returns its id.
     */
    private function saveSaleThroughModel(bool $withAdjustment = true): int
    {
        $location_id = (int) $this->database->table('stock_locations')->where('deleted', 0)->get()->getRow()->location_id;
        $items       = [[
            'item_id'       => $this->getItemId(),
            'line'          => 1,
            'description'   => 'Fixed payment language fixture',
            'serialnumber'  => '',
            'quantity'      => 1,
            'discount'      => '0.00',
            'discount_type' => PERCENT,
            'cost_price'    => '0.50',
            'price'         => '10.00',
            'item_location' => $location_id,
            'print_option'  => PRINT_YES,
        ]];
        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '10.00',
            'cash_refund'     => '0.00',
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]];
        if ($withAdjustment) {
            $payments[] = [
                'payment_type'    => lang('Sales.cash_adjustment'),
                'payment_amount'  => '0.05',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_TRUE,
            ];
        }
        $sale_status = (string) COMPLETED;
        $taxes       = [[], []];
        $sale_id     = (new Sale())->save_value(NEW_ENTRY, $sale_status, $items, NEW_ENTRY, 1, 'Fixed payment fixture', null, null, null, SALE_TYPE_POS, $payments, null, $taxes);

        $this->assertGreaterThan(0, $sale_id);
        $this->saleIds[] = $sale_id;

        return $sale_id;
    }

    /**
     * Creates one untracked, untaxed item for the sale lines.
     */
    private function getItemId(): int
    {
        if ($this->itemId !== null) {
            return $this->itemId;
        }

        $item = [
            'name'                  => 'Payment language fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => 'payment-language-' . bin2hex(random_bytes(4)),
            'description'           => '',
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
        $this->assertTrue((new Item())->save_value($item));
        $this->itemId = (int) $item['item_id'];

        return $this->itemId;
    }

    /**
     * Saves one expense through the same controller path used by the form and returns its id.
     */
    private function saveExpenseThroughController(int $expenseId, string $paymentType, ?string $date = null): int
    {
        helper('locale');
        $settings = config(OSPOS::class)->settings;
        $post     = [
            'date'                => $date ?? date($settings['dateformat'] . ' ' . $settings['timeformat']),
            'supplier_id'         => '',
            'supplier_tax_code'   => '',
            'amount'              => '10.00',
            'tax_amount'          => '0.00',
            'payment_type'        => $paymentType,
            'expense_category_id' => (string) $this->getExpenseCategoryId(),
            'description'         => 'Payment language fixture',
        ];
        $request = new IncomingRequest(new App(), new URI('/expenses/save/' . $expenseId), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 1]);
        $controller = (new ReflectionClass(ExpensesController::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'expense', new Expense());

        ob_start();

        try {
            $controller->postSave($expenseId);
            $response = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $result = json_decode($response, true);
        $this->assertIsArray($result);
        $this->assertTrue($result['success'] ?? false, (string) ($result['message'] ?? $response));
        $savedId            = (int) $result['id'];
        $this->expenseIds[] = $savedId;

        return $savedId;
    }

    /**
     * Inserts a historical expense with its original payment word.
     */
    private function insertExpense(string $paymentType, string $amount, string $date = self::DAY . ' 10:00:00'): int
    {
        $this->database->table('expenses')->insert([
            'date'                => $date,
            'amount'              => $amount,
            'payment_type'        => $paymentType,
            'expense_category_id' => $this->getExpenseCategoryId(),
            'description'         => 'Payment language fixture',
            'employee_id'         => 1,
            'deleted'             => 0,
        ]);
        $expenseId          = (int) $this->database->insertID();
        $this->expenseIds[] = $expenseId;

        return $expenseId;
    }

    private function getExpenseCategoryId(): int
    {
        if ($this->expenseCategoryId !== null) {
            return $this->expenseCategoryId;
        }

        $this->database->table('expense_categories')->insert([
            'category_name'        => 'Payment language fixture ' . bin2hex(random_bytes(4)),
            'category_description' => '',
            'deleted'              => 0,
        ]);
        $this->expenseCategoryId = (int) $this->database->insertID();

        return $this->expenseCategoryId;
    }

    /**
     * @param array<string, bool> $selected
     *
     * @return array<string, mixed>
     */
    private function expenseFilters(array $selected = []): array
    {
        return array_merge([
            'start_date'    => self::DAY,
            'end_date'      => self::DAY,
            'is_deleted'    => 0,
            'only_cash'     => false,
            'only_external' => false,
            'only_due'      => false,
            'only_check'    => false,
            'only_credit'   => false,
            'only_debit'    => false,
        ], $selected);
    }

    private function setControllerProperty(object $controller, string $property, mixed $value): void
    {
        $reflection = new ReflectionClass($controller);

        do {
            if ($reflection->hasProperty($property)) {
                $reflection->getProperty($property)->setValue($controller, $value);

                return;
            }
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        throw new RuntimeException('The controller property ' . $property . ' was not found.');
    }

    /**
     * @return array<string, mixed> Daily Sales filters for the test day.
     */
    private function filters(bool $onlyCash): array
    {
        return [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => self::DAY,
            'end_date'          => self::DAY,
            'only_cash'         => $onlyCash,
            'only_due'          => false,
            'only_check'        => false,
            'only_creditcard'   => false,
            'only_invoices'     => false,
            'is_valid_receipt'  => false,
            'selected_customer' => false,
        ];
    }

    private function useLocale(string $locale): void
    {
        service('request')->setLocale($locale);
        service('language')->setLocale($locale);
    }
}
