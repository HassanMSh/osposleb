<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Daily_sales;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Summary_sales;
use App\Models\ReportsOverview;
use App\Models\Sale;
use App\Models\Show_sales;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20260926000000_sale_lbp_total.php';
require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261212045000_return_link.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';

/**
 * Checks employee-only daily sales, search, paging, drawer figures, and receipt access.
 *
 * @internal
 */
final class DailySalesDatabaseTest extends CIUnitTestCase
{
    private const DAY = '2031-03-03';

    private ?BaseConnection $database = null;
    private array $settings           = [];
    private array $savedSession       = [];
    private array $sessionKeys        = [
        'person_id',
        'sale_id', 'sales_cart', 'sales_mode', 'sale_type', 'sales_payments', 'sales_location', 'dinner_table',
        'held_version', 'suspended_id', 'suspended_version', 'sales_return_sale_discount',
        'sales_return_sale_discount_type', 'sales_return_sale_discount_share_total', 'sales_return_sale_discount_saved_rate',
    ];
    private array $saleIds               = [];
    private array $itemIds               = [];
    private array $expenseIds            = [];
    private array $employees             = [];
    private array $savedMarkers          = [];
    private int $locationId              = 0;
    private int $expenseCategoryId       = 0;
    private bool $createdExpenseCategory = false;
    private int $savedScale              = 0;

    /**
     * Connects to the test database and prepares three employees, one stock-free location, and stable money settings.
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

        (new \App\Database\Migrations\Migration_sale_lbp_total(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_return_link(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
        $this->savedMarkers = $this->database->table('app_config')
            ->whereIn('key', ['return_link_sale_id_at_update', 'return_link_sale_time_at_update'])
            ->get()
            ->getResultArray();
        $this->settings     = config(OSPOS::class)->settings;
        $this->savedScale   = bcscale();
        $this->savedSession = [];

        foreach ($this->sessionKeys as $key) {
            $this->savedSession[$key] = session()->get($key);
        }
        config(OSPOS::class)->settings = array_merge($this->settings, [
            'barcode_generate_if_empty' => '0',
            'currency_decimals'         => 2,
            'date_or_time_format'       => '',
            'dinner_table_enable'       => false,
            'lbp_exchange_rate'         => '90000',
            'quantity_decimals'         => 3,
            'tax_included'              => false,
            'till_layout'               => 'shop',
            'use_destination_based_tax' => false,
        ]);
        bcscale(8);

        foreach (['one', 'two', 'three'] as $name) {
            $this->database->table('people')->insert([
                'first_name' => 'Cashier', 'last_name' => $name, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
                'city'       => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
            ]);
            $personId          = (int) $this->database->insertID();
            $this->employees[] = $personId;
            $this->database->table('employees')->insert(['username' => 'daily-' . bin2hex(random_bytes(5)), 'password' => 'unused', 'person_id' => $personId, 'hash_version' => 2]);
        }

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRow();
        if ($location === null) {
            throw new RuntimeException('Daily sales tests need one active stock location.');
        }
        $this->locationId = (int) $location->location_id;
        session()->set('person_id', $this->employees[0]);

        $category = $this->database->table('expense_categories')->select('expense_category_id')->orderBy('expense_category_id', 'asc')->get()->getRow();
        if ($category === null) {
            $this->database->table('expense_categories')->insert([
                'category_name'        => 'Daily sales fixture',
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
     * Removes only this test's sales, returns, items, expense, and audit rows, then restores session settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            foreach (['sales', 'sales_items_taxes_temp', 'sales_payments_temp', 'sales_paid_lines_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp', 'receivings_items_temp', 'sales_daily_snapshot'] as $table) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
            }

            if ($this->saleIds !== []) {
                $this->database->table('audit_log')->where('record_type', 'sale')->whereIn('record_id', $this->saleIds)->delete();

                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
                }
            }

            if ($this->expenseIds !== []) {
                $this->database->table('expenses')->whereIn('expense_id', $this->expenseIds)->delete();
            }

            foreach ($this->itemIds as $itemId) {
                $this->database->table('inventory')->where('trans_items', $itemId)->delete();
                $this->database->table('item_quantities')->where('item_id', $itemId)->delete();
                $this->database->table('items_taxes')->where('item_id', $itemId)->delete();
                $this->database->table('item_offers')->where('item_id', $itemId)->delete();
                $this->database->table('items')->where('item_id', $itemId)->delete();
            }
            if ($this->employees !== []) {
                $this->database->table('employees')->whereIn('person_id', $this->employees)->delete();
                $this->database->table('people')->whereIn('person_id', $this->employees)->delete();
            }
            if ($this->createdExpenseCategory) {
                $this->database->table('expense_categories')->where('expense_category_id', $this->expenseCategoryId)->delete();
            }

            foreach (['return_link_sale_id_at_update', 'return_link_sale_time_at_update'] as $key) {
                $saved = null;

                foreach ($this->savedMarkers as $marker) {
                    if ($marker['key'] === $key) {
                        $saved = $marker;
                        break;
                    }
                }
                if ($saved === null) {
                    $this->database->table('app_config')->where('key', $key)->delete();
                } else {
                    $this->database->table('app_config')->replace($saved);
                }
            }
        }

        config(OSPOS::class)->settings = $this->settings;
        bcscale($this->savedScale);

        foreach ($this->savedSession as $key => $value) {
            if ($value === null) {
                session()->remove($key);
            } else {
                session()->set($key, $value);
            }
        }
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Attributes a sale and each part return to the cashier who saved it, and keeps paid-out cash out of sold totals.
     */
    public function testEmployeeFiguresAndDrawerFollowTheCashierOnEachSaleAndReturn(): void
    {
        [$rice, $milk, $cardItem] = [$this->createItem('أرز يومي', '5.00'), $this->createItem('حليب يومي', '2.00'), $this->createItem('قهوة يومية', '10.00')];
        $sale                     = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($rice, 1, '8.000', '5.00', '0.00', '4.40'),
            $this->line($milk, 2, '5.000', '2.00', '0.00', '1.10'),
        ], 55.50, 4_995_000);
        $this->savePartReturn($sale, 1, '-4.000', $this->employees[1], self::DAY . ' 09:00:00', -22.20, -1_998_000);
        $this->savePartReturn($sale, 1, '-4.000', $this->employees[2], self::DAY . ' 09:30:00', -22.20, -1_998_000);
        $this->savePartReturn($sale, 2, '-5.000', $this->employees[0], self::DAY . ' 10:00:00', -11.10, -999_000);

        $start   = $this->bound(self::DAY, '00:00:00');
        $end     = $this->bound(self::DAY, '23:59:59');
        $reports = new ReportsOverview();
        $one     = $reports->getEmployeeReceiptData($start, $end, $this->employees[0]);
        $two     = $reports->getEmployeeReceiptData($start, $end, $this->employees[1]);
        $three   = $reports->getEmployeeReceiptData($start, $end, $this->employees[2]);

        $this->assertSame(44.40, $one['sales_total']['total']);
        $this->assertSame(3_996_000, $one['sales_total']['lbp_total']);
        $this->assertSame(-22.20, $two['sales_total']['total']);
        $this->assertSame(-1_998_000, $two['sales_total']['lbp_total']);
        $this->assertSame(-22.20, $three['sales_total']['total']);
        $this->assertSame(-1_998_000, $three['sales_total']['lbp_total']);
        $this->assertSame(44.40, $one['drawer_cash']['total']);
        $this->assertSame(-22.20, $two['drawer_cash']['total']);
        $this->assertSame(-22.20, $three['drawer_cash']['total']);
        $this->assertSame(1, $one['sales_count']);
        $this->assertSame(1, $one['returns_count']);
        $this->assertArrayNotHasKey('item_profit', $one);
        $this->assertArrayNotHasKey('bought_total', $one);
        $this->assertArrayNotHasKey('net_total', $one);
        $this->assertArrayNotHasKey('cash_accounts', $one);

        $this->addExpense(self::DAY . ' 11:00:00', 8.00, $this->employees[0]);
        $discounted = $this->saveSale($this->employees[0], self::DAY . ' 11:30:00', [
            $this->line($cardItem, 1, '3.000', '10.00', '10.00', '2.97'),
        ], 29.97, 2_697_300, lang('Sales.credit'));
        $after = $reports->getEmployeeReceiptData($start, $end, $this->employees[0]);
        $this->assertSame(74.37, $after['sales_total']['total']);
        $this->assertSame(6_693_300, $after['sales_total']['lbp_total']);
        $this->assertSame(36.40, $after['drawer_cash']['total']);
        $this->assertSame(44.40, $after['payments'][lang('Sales.cash')]['total']);
        $this->assertSame(29.97, $after['payments'][lang('Sales.credit')]['total']);
        $this->assertSame(8.00, $after['cash_expenses']['total']);
        $this->assertSame(0.0, $two['cash_expenses']['total']);
        $this->assertSame($discounted, (int) $this->database->table('sales')->select('sale_id')->where('employee_id', $this->employees[0])->where('sale_time', self::DAY . ' 11:30:00')->get()->getRow()->sale_id);

        $all = $reports->getReceiptData($start, $end, true);
        $this->assertSame(29.97, $all['sales_total']['total']);
        $this->assertEqualsWithDelta(29.97, $after['sales_total']['total'] + $two['sales_total']['total'] + $three['sales_total']['total'], 0.000001);
        $this->assertSame(-8.00, $all['drawer_cash']['total']);
        $accountIndex = array_search($this->employees[0], array_column($all['cash_accounts'], 'id'), true);
        $this->assertNotFalse($accountIndex);
        $this->assertSame(36.40, $all['cash_accounts'][$accountIndex]['total']);
        $this->assertNotNull((new Sale())->get_returnable_sale_data($sale)['reason']);
    }

    /**
     * Checks the $55.50 sale and $22.20 return by hand, then proves the selected employee's drawer excludes other cashiers.
     */
    public function testShowSalesAttributesSaleReturnAndDrawerToEachEmployee(): void
    {
        // One $50.00 item plus $5.50 TVA is $55.50. A 0.4 return is -(0.4 * $50.00 + $2.20) = -$22.20; together they are $33.30.
        $item   = $this->createItem('Show sales return fixture', '50.00');
        $saleId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '50.00', '0.00', '5.50'),
        ], 55.50, 4_995_000);
        $this->savePartReturn($saleId, 1, '-0.400', $this->employees[1], self::DAY . ' 09:00:00', -22.20, -1_998_000);
        $start = $this->bound(self::DAY, '00:00:00');
        $end   = $this->bound(self::DAY, '23:59:59');
        $show  = new Show_sales();

        $all   = $show->getPage($start, $end, null, '', false, 'sale_id', 'asc', 0, 25, true);
        $first = $show->getPage($start, $end, $this->employees[0], '', false, 'sale_id', 'asc', 0, 25, true);
        $other = $show->getPage($start, $end, $this->employees[1], '', false, 'sale_id', 'asc', 0, 25, true);

        $this->assertSame(2, $all['count']);
        $this->assertSame(1, $first['count']);
        $this->assertSame(1, $other['count']);
        $this->assertEqualsWithDelta(33.30, (float) $all['totals']['amount_due'], 0.000001);
        $this->assertEqualsWithDelta(55.50, (float) $first['totals']['amount_due'], 0.000001);
        $this->assertEqualsWithDelta(-22.20, (float) $other['totals']['amount_due'], 0.000001);

        $reports   = new ReportsOverview();
        $allData   = $reports->getReceiptData($start, $end, true);
        $firstData = $reports->getShowSalesEmployeeReceiptData($start, $end, $this->employees[0]);
        $otherData = $reports->getShowSalesEmployeeReceiptData($start, $end, $this->employees[1]);
        $this->assertEqualsWithDelta(33.30, $allData['sales_total']['total'], 0.000001);
        $this->assertEqualsWithDelta(55.50, $firstData['sales_total']['total'], 0.000001);
        $this->assertEqualsWithDelta(-22.20, $otherData['sales_total']['total'], 0.000001);
        $this->assertSame(2_997_000, $allData['sales_total']['lbp_total']);
        $this->assertSame(4_995_000, $firstData['sales_total']['lbp_total']);
        $this->assertSame(-1_998_000, $otherData['sales_total']['lbp_total']);
        $this->assertSame(1, $allData['sales_count']);
        $this->assertSame(1, $allData['returns_count']);
        $this->assertSame(1, $firstData['sales_count']);
        $this->assertSame(0, $firstData['returns_count']);
        $this->assertSame(0, $otherData['sales_count']);
        $this->assertSame(1, $otherData['returns_count']);
        $this->assertEqualsWithDelta($allData['sales_total']['total'], $firstData['sales_total']['total'] + $otherData['sales_total']['total'], 0.000001);
        $this->assertSame($allData['sales_total']['lbp_total'], $firstData['sales_total']['lbp_total'] + $otherData['sales_total']['lbp_total']);
        $this->assertSame($allData['sales_count'], $firstData['sales_count'] + $otherData['sales_count']);
        $this->assertSame($allData['returns_count'], $firstData['returns_count'] + $otherData['returns_count']);
        $this->assertEqualsWithDelta(33.30, $allData['drawer_cash']['total'], 0.000001);
        $this->assertEqualsWithDelta(55.50, $firstData['drawer_cash']['total'], 0.000001);
        $this->assertEqualsWithDelta(-22.20, $otherData['drawer_cash']['total'], 0.000001);
        $this->assertEqualsWithDelta($allData['drawer_cash']['total'], $firstData['drawer_cash']['total'] + $otherData['drawer_cash']['total'], 0.000001);
        $this->assertSame([$this->employees[0]], array_column($firstData['cash_accounts'], 'id'));
        $this->assertSame([$this->employees[1]], array_column($otherData['cash_accounts'], 'id'));
        $this->assertArrayHasKey('item_profit', $firstData);
        $this->assertArrayNotHasKey('bought_total', $firstData);
        $this->assertArrayNotHasKey('expenses_total', $firstData);
        $this->assertArrayNotHasKey('net_total', $firstData);
    }

    /**
     * Shows $8.00 missing from the drawer of a cashier who paid an expense and sold nothing.
     */
    public function testShowSalesKeepsTheDrawerOfACashierWithoutSales(): void
    {
        $this->addExpense(self::DAY . ' 11:00:00', 8.00, $this->employees[0]);
        $data = (new ReportsOverview())->getShowSalesEmployeeReceiptData($this->bound(self::DAY, '00:00:00'), $this->bound(self::DAY, '23:59:59'), $this->employees[0]);

        $this->assertSame(-8.00, $data['drawer_cash']['total']);
        $this->assertSame(0.0, $data['sales_total']['total']);
        $this->assertSame(0.0, $data['item_profit']['profit_with_tax']);
    }

    /**
     * Compares whole-period figures to Sale::search across percent and amount discounts, mixed VAT, weight, rounding, card change, and a return.
     */
    public function testShowSalesTotalsMatchOldSearchForMixedSales(): void
    {
        // By hand: $9.00 after 10% off plus $0.99 TVA; $7 after a $1 discount; $5.00 weighted goods plus $0.55 TVA;
        // mixed VAT is $10.00 + $11.10 goods plus $1.10 added TVA; rounded cash is $10.03 + $0.02; the card sale is $3.33;
        // a $2.00 sale and its full return cancel. The period amount due is $58.12.
        $items = [
            $this->createItem('Show sales percent discount', '10.00'),
            $this->createItem('Show sales amount discount', '8.00'),
            $this->createItem('Show sales weighed', '20.00'),
            $this->createItem('Show sales mixed external', '10.00'),
            $this->createItem('Show sales mixed included', '11.10'),
            $this->createItem('Show sales rounding', '10.03'),
            $this->createItem('Show sales card', '3.00'),
            $this->createItem('Show sales return', '2.00'),
        ];
        $percentLine                 = $this->line($items[0], 1, '1.000', '10.00', '10.00', '0.99');
        $amountLine                  = $this->line($items[1], 1, '1.000', '8.00', '1.00', '0.00');
        $amountLine['discount_type'] = FIXED;
        $weightLine                  = $this->line($items[2], 1, '0.250', '20.00', '0.00', '0.55');
        $mixedLines                  = [
            $this->line($items[3], 1, '1.000', '10.00', '0.00', '1.10'),
            $this->line($items[4], 2, '1.000', '11.10', '0.00', '1.10', null, null, PERCENT, Tax_lib::TAX_TYPE_INCLUDED),
        ];
        $percentSale = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [$percentLine], 9.99, 899_100);
        $amountSale  = $this->saveSale($this->employees[0], self::DAY . ' 08:10:00', [$amountLine], 7.00, 630_000);
        $weightSale  = $this->saveSale($this->employees[0], self::DAY . ' 08:20:00', [$weightLine], 5.55, 499_500);
        $mixedSale   = $this->saveSale($this->employees[0], self::DAY . ' 08:30:00', $mixedLines, 22.20, 1_998_000);
        $roundSale   = $this->saveSale($this->employees[0], self::DAY . ' 08:40:00', [$this->line($items[5], 1, '1.000', '10.03', '0.00', '0.00')], 10.03, 902_700);
        $this->addPayment($roundSale, $this->employees[0], lang('Sales.cash_adjustment'), 0.02, self::DAY . ' 08:40:00');
        $this->database->table('sales_payments')->where('sale_id', $roundSale)->where('payment_amount', '0.02')->update(['cash_adjustment' => 1]);
        $cardSale     = $this->saveSale($this->employees[0], self::DAY . ' 08:50:00', [$this->line($items[6], 1, '1.000', '3.00', '0.00', '0.33')], 5.33, 299_700, 'Credit Card');
        $returnSource = $this->saveSale($this->employees[0], self::DAY . ' 09:00:00', [$this->line($items[7], 1, '1.000', '2.00', '0.00', '0.00')], 2.00, 180_000);
        $returnSale   = $this->savePartReturn($returnSource, 1, '-1.000', $this->employees[1], self::DAY . ' 09:10:00', -2.00, -180_000);

        $start   = $this->bound(self::DAY, '00:00:00');
        $end     = $this->bound(self::DAY, '23:59:59');
        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $start->format('Y-m-d H:i:s'),
            'end_date'          => $end->format('Y-m-d H:i:s'),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_invoices'     => false,
            'is_valid_receipt'  => false,
        ];
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot                                             = new Sales_snapshot();
        $snapshot->take($filters['start_date'], $filters['end_date']);
        $saleModel   = new Sale();
        $oldRows     = $saleModel->search('', $filters, 0, 0, 'sales.sale_time', 'desc')->getResultArray();
        $oldPayments = $saleModel->get_payments_summary('', $filters);
        $snapshot->drop();

        $show = (new Show_sales())->getPage($start, $end, null, '', false, 'sale_id', 'asc', 0, 25, true);
        $this->assertSame(8, $show['count']);
        $this->assertEqualsWithDelta(58.12, (float) $show['totals']['amount_due'], 0.000001);
        $this->assertSame($oldPayments, $show['payments']);

        foreach (['amount_due', 'amount_tendered', 'change_due'] as $field) {
            $this->assertEqualsWithDelta(array_sum(array_column($oldRows, $field)), (float) $show['totals'][$field], 0.000001, $field);
        }
        $this->assertContains($percentSale, array_map('intval', array_column($show['sales'], 'sale_id')));
        $this->assertContains($amountSale, array_map('intval', array_column($show['sales'], 'sale_id')));
        $this->assertContains($weightSale, array_map('intval', array_column($show['sales'], 'sale_id')));
        $this->assertContains($mixedSale, array_map('intval', array_column($show['sales'], 'sale_id')));
        $this->assertContains($roundSale, array_map('intval', array_column($show['sales'], 'sale_id')));
        $this->assertContains($cardSale, array_map('intval', array_column($show['sales'], 'sale_id')));
        $this->assertContains($returnSale, array_map('intval', array_column($show['sales'], 'sale_id')));
    }

    /**
     * Keeps the legacy empty-search behavior when the user types zero.
     */
    public function testShowSalesZeroSearchMatchesEmptySearch(): void
    {
        // By hand: one $10.00 item with no TVA has $10.00 due and tendered, $0.00 change, and $10.00 cash payments.
        $item = $this->createItem('Show sales zero search fixture', '10.00');
        $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $show  = new Show_sales();
        $start = $this->bound(self::DAY, '00:00:00');
        $end   = $this->bound(self::DAY, '23:59:59');
        $empty = $show->getPage($start, $end, null, '', false, 'sale_id', 'asc', 0, 25, true);
        $zero  = $show->getPage($start, $end, null, '0', false, 'sale_id', 'asc', 0, 25, true);

        $this->assertSame(1, $empty['count']);
        $this->assertSame($empty['count'], $zero['count']);
        $this->assertSame($empty['totals'], $zero['totals']);
        $this->assertSame($empty['payments'], $zero['payments']);
    }

    /**
     * Counts completed sales independently from the text used to filter the rows and payments.
     */
    public function testShowSalesCompletedCountIgnoresSearchText(): void
    {
        $item = $this->createItem('Show sales count fixture', '10.00');
        $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $this->saveSale($this->employees[1], self::DAY . ' 09:00:00', [
            $this->line($item, 1, '2.000', '10.00', '0.00', '0.00'),
        ], 20.00, 1_800_000);
        $show  = new Show_sales();
        $start = $this->bound(self::DAY, '00:00:00');
        $end   = $this->bound(self::DAY, '23:59:59');
        $all   = $show->getPage($start, $end, null, '', false, 'sale_id', 'asc', 0, 25, true);
        $none  = $show->getPage($start, $end, null, 'no matching customer', false, 'sale_id', 'asc', 0, 25, true);

        $this->assertSame(2, $all['completed_sales']);
        $this->assertSame(0, $none['count']);
        $this->assertSame(2, $none['completed_sales']);
    }

    /**
     * Keeps figures and the Show sales page on a held copy while another connection saves a sale.
     */
    public function testHeldSalesSnapshotKeepsFiguresAndPageTogetherUntilRelease(): void
    {
        // By hand: two untaxed $10.00 sales total $20.00; the held copy has one sale and $10.00 until release.
        $item    = $this->createItem('Held Show sales snapshot fixture', '10.00');
        $firstId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $employeeId                                           = $this->employees[0];
        $start                                                = $this->bound(self::DAY, '00:00:00');
        $end                                                  = $this->bound(self::DAY, '23:59:59');
        $previousMode                                         = config(OSPOS::class)->settings['date_or_time_format'] ?? '';
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot                                             = new Sales_snapshot();
        $writer                                               = Database::connect(config(Database::class)->tests, false);
        $writer->initialize();
        Factories::injectMock('models', Sales_snapshot::class, $snapshot);

        try {
            $snapshot->hold($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $employeeId);
            $writer->table('sales')->insert([
                'sale_time'         => self::DAY . ' 09:00:00',
                'customer_id'       => null,
                'employee_id'       => $employeeId,
                'comment'           => 'Sale saved during held snapshot test',
                'sale_status'       => COMPLETED,
                'sale_type'         => SALE_TYPE_POS,
                'lbp_total'         => 900_000,
                'lbp_exchange_rate' => 90_000,
            ]);
            $laterId         = (int) $writer->insertID();
            $this->saleIds[] = $laterId;
            $writer->table('sales_items')->insert([
                'sale_id'             => $laterId,
                'item_id'             => $item,
                'line'                => 1,
                'description'         => 'Held snapshot fixture',
                'serialnumber'        => '',
                'quantity_purchased'  => '1.000',
                'discount'            => '0.00',
                'discount_type'       => PERCENT,
                'sale_discount_share' => '0.00',
                'item_cost_price'     => '1.00',
                'item_unit_price'     => '10.00',
                'item_location'       => $this->locationId,
                'print_option'        => PRINT_YES,
            ]);
            $writer->table('sales_payments')->insert([
                'sale_id'         => $laterId,
                'payment_type'    => stored_payment_type('Cash'),
                'payment_amount'  => '10.00',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'employee_id'     => $employeeId,
                'payment_time'    => self::DAY . ' 09:00:00',
            ]);

            $figures = (new ReportsOverview())->getEmployeeSalesReceiptData($start, $end, $employeeId);
            $page    = (new Show_sales())->getPage($start, $end, $employeeId, '', false, 'sale_id', 'asc', 0, 25, true);

            $this->assertSame(1, $figures['sales_count']);
            $this->assertEqualsWithDelta(10.00, (float) $figures['sales_total']['total'], 0.000001);
            $this->assertSame(1, $page['count']);
            $this->assertSame([$firstId], array_map('intval', array_column($page['sales'], 'sale_id')));
            $this->assertEqualsWithDelta(10.00, (float) $page['totals']['amount_due'], 0.000001);

            $snapshot->release();

            $afterRelease = (new Show_sales())->getPage($start, $end, $employeeId, '', false, 'sale_id', 'asc', 0, 25, true);
            $this->assertSame(1, $this->database->table('sales')->where('sale_id', $laterId)->countAllResults());
            $this->assertSame(2, $afterRelease['count']);
            $this->assertContains($laterId, array_map('intval', array_column($afterRelease['sales'], 'sale_id')));
            $this->assertEqualsWithDelta(20.00, (float) $afterRelease['totals']['amount_due'], 0.000001);
        } finally {
            $snapshot->release();
            Factories::reset('models');
            $writer->close();
            config(OSPOS::class)->settings['date_or_time_format'] = $previousMode;
        }
    }

    /**
     * Refuses a different period while held, then restores the connection's real sales table on release.
     */
    public function testHeldSalesSnapshotRejectsDifferentTakeAndReleaseCleansUp(): void
    {
        $item   = $this->createItem('Held period mismatch fixture', '10.00');
        $saleId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $previousMode                                         = config(OSPOS::class)->settings['date_or_time_format'] ?? '';
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot                                             = new Sales_snapshot();
        $start                                                = $this->bound(self::DAY, '00:00:00')->format('Y-m-d H:i:s');
        $end                                                  = $this->bound(self::DAY, '23:59:59')->format('Y-m-d H:i:s');

        try {
            $snapshot->hold($start, $end, $this->employees[0]);
            $this->assertSame(1, $this->database->table('sales')->where('sale_id', $saleId)->countAllResults());

            try {
                $snapshot->take($start, $this->bound('2031-03-04', '23:59:59')->format('Y-m-d H:i:s'), $this->employees[0]);
                $this->fail('A different period should not replace a held sales snapshot.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('already held', $exception->getMessage());
            }
        } finally {
            $snapshot->release();
            config(OSPOS::class)->settings['date_or_time_format'] = $previousMode;
        }

        $this->assertSame(1, $this->database->table('sales')->where('sale_id', $saleId)->countAllResults());
    }

    /**
     * Advances the cached report revision for sale edits and deletes, but ignores receipt reprints.
     */
    public function testLastSaleChangeTracksEditsAndDeletesOnly(): void
    {
        $item   = $this->createItem('Sale revision fixture', '10.00');
        $saleId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $showSales = new Show_sales();
        $before    = $showSales->getLastSaleChange();
        $audit     = [
            'created_at'    => self::DAY . ' 10:00:00',
            'employee_id'   => $this->employees[0],
            'employee_name' => 'Daily Sales Test',
            'record_type'   => 'sale',
            'record_id'     => $saleId,
            'old_values'    => null,
            'new_values'    => null,
        ];

        $this->database->table('audit_log')->insert($audit + ['action' => 'reprint']);
        $this->assertSame($before, $showSales->getLastSaleChange());
        $this->database->table('audit_log')->insert($audit + ['action' => 'edit']);
        $afterEdit = $showSales->getLastSaleChange();
        $this->assertGreaterThan($before, $afterEdit);
        $this->database->table('audit_log')->insert($audit + ['action' => 'delete']);
        $this->assertGreaterThan($afterEdit, $showSales->getLastSaleChange());
    }

    /**
     * Normalizes a valid hash-prefixed receipt once for rows, amount totals, and payments.
     */
    public function testShowSalesHashPrefixedReceiptSearchMatchesRowsTotalsAndPayments(): void
    {
        // By hand: sale 42 contains $10.00 with no TVA, so due, tendered, and cash payments are each $10.00.
        $item   = $this->createItem('Show sales receipt search fixture', '10.00');
        $saleId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $page = (new Show_sales())->getPage(
            $this->bound(self::DAY, '00:00:00'),
            $this->bound(self::DAY, '23:59:59'),
            null,
            '#POS ' . $saleId,
            true,
            'sale_id',
            'asc',
            0,
            25,
            true,
        );

        $this->assertSame(1, $page['count']);
        $this->assertSame([$saleId], array_map('intval', array_column($page['sales'], 'sale_id')));
        $this->assertEqualsWithDelta(10.00, (float) $page['totals']['amount_due'], 0.000001);
        $this->assertEqualsWithDelta(10.00, (float) $page['totals']['amount_tendered'], 0.000001);
        $this->assertCount(1, $page['payments']);
        $this->assertSame(lang('Sales.cash'), $page['payments'][0]['payment_type']);
        $this->assertEqualsWithDelta(10.00, (float) $page['payments'][0]['payment_amount'], 0.000001);
    }

    /**
     * Drops employee report snapshots and temporary payment tables before another all-user sales page uses the connection.
     */
    public function testShowSalesPageSurvivesEmployeeFiguresOnSameConnection(): void
    {
        // By hand: the $10.00 and $20.00 sales total $30.00 due and tendered, with no TVA on either fixture.
        $item    = $this->createItem('Show sales connection fixture', '10.00');
        $firstId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $secondId = $this->saveSale($this->employees[1], self::DAY . ' 09:00:00', [
            $this->line($item, 1, '2.000', '10.00', '0.00', '0.00'),
        ], 20.00, 1_800_000);
        $previousMode                                         = config(OSPOS::class)->settings['date_or_time_format'] ?? '';
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $start                                                = $this->bound(self::DAY, '00:00:00');
        $end                                                  = $this->bound(self::DAY, '23:59:59');
        $filters                                              = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $start->format('Y-m-d H:i:s'),
            'end_date'          => $end->format('Y-m-d H:i:s'),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_invoices'     => false,
            'is_valid_receipt'  => false,
        ];
        $saleModel = new Sale();
        $search    = static fn (): array => $saleModel->search('', $filters, 0, 0, 'sales.sale_id', 'asc')->getResultArray();
        $amounts   = static function (array $rows) use ($firstId, $secondId): array {
            $amounts = [];

            foreach ($rows as $row) {
                if (in_array((int) $row['sale_id'], [$firstId, $secondId], true)) {
                    $amounts[(int) $row['sale_id']] = [
                        'amount_due'      => (float) $row['amount_due'],
                        'amount_tendered' => (float) $row['amount_tendered'],
                    ];
                }
            }
            ksort($amounts);

            return $amounts;
        };

        try {
            $before = $amounts($search());
            (new ReportsOverview())->getShowSalesEmployeeReceiptData($start, $end, $this->employees[0]);
            $after = $amounts($search());
        } finally {
            config(OSPOS::class)->settings['date_or_time_format'] = $previousMode;
        }

        $this->assertSame($before, $after);
        $this->assertSame([
            $firstId  => ['amount_due' => 10.0, 'amount_tendered' => 10.0],
            $secondId => ['amount_due' => 20.0, 'amount_tendered' => 20.0],
        ], $after);
    }

    /**
     * Drops every report working table after a summary model fails halfway through scoped figures.
     */
    public function testShowSalesFailedEmployeeFiguresRestoreTheRealSalesTable(): void
    {
        $item   = $this->createItem('Show sales cleanup fixture', '10.00');
        $saleId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);
        $outsideId = $this->saveSale($this->employees[0], '2031-03-04 08:00:00', [
            $this->line($item, 1, '1.000', '10.00', '0.00', '0.00'),
        ], 10.00, 900_000);

        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_paid_lines_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $prefixedTable = $this->database->prefixTable($table);
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $prefixedTable);
            $this->database->query('CREATE TEMPORARY TABLE ' . $prefixedTable . ' (id INT)');
        }
        $summary = $this->createMock(Summary_sales::class);
        $summary->method('getSummaryData')->willThrowException(new RuntimeException('injected summary failure'));
        Factories::injectMock('models', Summary_sales::class, $summary);
        $reports = new ReportsOverview();

        try {
            $reports->getEmployeeSalesReceiptData(
                $this->bound(self::DAY, '00:00:00'),
                $this->bound(self::DAY, '23:59:59'),
                $this->employees[0],
            );
            $this->fail('The injected summary failure was not raised.');
        } catch (RuntimeException $exception) {
            $this->assertSame('injected summary failure', $exception->getMessage());
        } finally {
            Factories::reset('models');
        }

        $visibleSaleIds = array_map('intval', array_column(
            $this->database->table('sales')->select('sale_id')->whereIn('sale_id', [$saleId, $outsideId])->orderBy('sale_id', 'asc')->get()->getResultArray(),
            'sale_id',
        ));
        $this->assertSame([$saleId, $outsideId], $visibleSaleIds);

        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_paid_lines_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            try {
                $this->database->query('SELECT 1 FROM ' . $this->database->prefixTable($table) . ' LIMIT 1');
                $exists = true;
            } catch (Throwable) {
                $exists = false;
            }
            $this->assertFalse($exists, $table . ' should be dropped after the failed report.');
        }
    }

    /**
     * Sorts legacy Arabic and English cash labels together using the same localized label as the visible rows.
     */
    public function testShowSalesPaymentTypeSortLocalizesLegacyCashLabels(): void
    {
        // By hand, in English: both cash labels become Cash, and Cash comes before Credit Card.
        $previousLocale = service('language')->getLocale();
        service('language')->setLocale('en');
        $item      = $this->createItem('Show sales payment sort fixture', '1.00');
        $englishId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000, lang('Sales.cash', [], 'en'));
        $arabicId = $this->saveSale($this->employees[0], self::DAY . ' 08:01:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000, lang('Sales.cash', [], 'en'));
        $creditId = $this->saveSale($this->employees[0], self::DAY . ' 08:02:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000, lang('Sales.credit', [], 'en'));
        $this->database->table('sales_payments')->where('sale_id', $arabicId)->update(['payment_type' => lang('Sales.cash', [], 'ar-LB')]);
        $storedArabicLabel = $this->database->table('sales_payments')->select('payment_type')->where('sale_id', $arabicId)->get()->getRow()->payment_type;

        $page = (new Show_sales())->getPage(
            $this->bound(self::DAY, '00:00:00'),
            $this->bound(self::DAY, '23:59:59'),
            null,
            '',
            false,
            'payment_type',
            'asc',
            0,
            25,
            false,
        );
        service('language')->setLocale($previousLocale);
        $saleIds            = array_map('intval', array_column($page['sales'], 'sale_id'));
        $englishPosition    = array_search($englishId, $saleIds, true);
        $arabicPosition     = array_search($arabicId, $saleIds, true);
        $creditCardPosition = array_search($creditId, $saleIds, true);

        $this->assertNotFalse($englishPosition);
        $this->assertNotFalse($arabicPosition);
        $this->assertNotFalse($creditCardPosition);
        $this->assertSame('نقدي', $storedArabicLabel);
        $this->assertLessThan($creditCardPosition, $englishPosition);
        $this->assertLessThan($creditCardPosition, $arabicPosition);
    }

    /**
     * Keeps an unpaid sale's empty tendered amount ahead of zero and negative payment amounts.
     */
    public function testShowSalesAmountTenderedSortKeepsUnpaidSaleEmpty(): void
    {
        // By hand: no payment is NULL, a $0.00 payment is zero, and a -$1.00 payment is negative; NULL sorts first ascending.
        $item     = $this->createItem('Show sales tender sort fixture', '1.00');
        $unpaidId = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000);
        $zeroId = $this->saveSale($this->employees[0], self::DAY . ' 08:01:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000);
        $negativeId = $this->saveSale($this->employees[0], self::DAY . ' 08:02:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000);
        $this->database->table('sales_payments')->where('sale_id', $unpaidId)->delete();
        $this->database->table('sales_payments')->where('sale_id', $zeroId)->update(['payment_amount' => '0.00']);
        $this->database->table('sales_payments')->where('sale_id', $negativeId)->update(['payment_amount' => '-1.00']);

        $page = (new Show_sales())->getPage(
            $this->bound(self::DAY, '00:00:00'),
            $this->bound(self::DAY, '23:59:59'),
            null,
            '',
            false,
            'amount_tendered',
            'asc',
            0,
            25,
            false,
        );
        $saleIds          = array_map('intval', array_column($page['sales'], 'sale_id'));
        $unpaidPosition   = array_search($unpaidId, $saleIds, true);
        $zeroPosition     = array_search($zeroId, $saleIds, true);
        $negativePosition = array_search($negativeId, $saleIds, true);

        $this->assertSame($unpaidId, $saleIds[0]);
        $this->assertNotFalse($unpaidPosition);
        $this->assertNotFalse($zeroPosition);
        $this->assertNotFalse($negativePosition);
        $this->assertLessThan($zeroPosition, $unpaidPosition);
        $this->assertLessThan($negativePosition, $unpaidPosition);
    }

    /**
     * Lists duplicate names with usernames and keeps only deleted employees who made a sale in the period.
     */
    public function testShowSalesUserListLabelsDuplicateAndDeletedEmployees(): void
    {
        $item = $this->createItem('Show sales employee fixture', '1.00');
        $this->database->table('people')->whereIn('person_id', [$this->employees[0], $this->employees[1]])
            ->update(['first_name' => 'Same', 'last_name' => 'Name']);
        $this->database->table('employees')->where('person_id', $this->employees[2])->update(['deleted' => 1]);

        foreach (array_slice($this->employees, 0, 3) as $index => $employeeId) {
            $this->saveSale($employeeId, self::DAY . ' ' . sprintf('%02d:00:00', $index + 8), [
                $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
            ], 1.00, 90_000);
        }

        $this->database->table('people')->insert([
            'first_name' => 'No Sale', 'last_name' => 'Deleted', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city'       => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $deletedWithoutSale = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'username' => 'daily-no-sale-' . bin2hex(random_bytes(4)), 'password' => 'unused', 'person_id' => $deletedWithoutSale, 'hash_version' => 2, 'deleted' => 1,
        ]);
        $this->employees[] = $deletedWithoutSale;

        $users         = (new Show_sales())->getUsers($this->bound(self::DAY, '00:00:00'), $this->bound(self::DAY, '23:59:59'));
        $userIds       = array_column($users, 'id');
        $firstUser     = $users[array_search($this->employees[0], $userIds, true)];
        $secondUser    = $users[array_search($this->employees[1], $userIds, true)];
        $deletedUser   = $users[array_search($this->employees[2], $userIds, true)];
        $firstAccount  = $this->database->table('employees')->select('username')->where('person_id', $this->employees[0])->get()->getRow()->username;
        $secondAccount = $this->database->table('employees')->select('username')->where('person_id', $this->employees[1])->get()->getRow()->username;

        $this->assertContains($this->employees[0], $userIds);
        $this->assertContains($this->employees[1], $userIds);
        $this->assertContains($this->employees[2], $userIds);
        $this->assertNotContains($deletedWithoutSale, $userIds);
        $this->assertStringContainsString('(' . $firstAccount . ')', $firstUser['label']);
        $this->assertStringContainsString('(' . $secondAccount . ')', $secondUser['label']);
        $this->assertTrue($deletedUser['deleted']);
        $this->assertStringContainsString(lang('Sales.show_sales_deleted'), $deletedUser['label']);
    }

    /**
     * Decodes stored HTML entities in Show sales user labels and drawer account names.
     */
    public function testShowSalesDecodesEncodedEmployeeNamesAndUsernames(): void
    {
        $item = $this->createItem('Show sales encoded employee fixture', '1.00');
        $this->database->table('people')->where('person_id', $this->employees[0])->update([
            'first_name' => 'O&#039;Neil',
            'last_name'  => '',
        ]);
        $this->database->table('employees')->where('person_id', $this->employees[0])->update(['username' => 'o&#039;neil']);
        $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [
            $this->line($item, 1, '1.000', '1.00', '0.00', '0.00'),
        ], 1.00, 90_000);
        $show    = new Show_sales();
        $start   = $this->bound(self::DAY, '00:00:00');
        $end     = $this->bound(self::DAY, '23:59:59');
        $users   = $show->getUsers($start, $end);
        $user    = $show->getUser($this->employees[0]);
        $figures = (new ReportsOverview())->getShowSalesEmployeeReceiptData($start, $end, $this->employees[0]);

        $this->assertSame("O'Neil", $users[0]['label']);
        $this->assertSame("o'neil", $users[0]['username']);
        $this->assertSame("O'Neil", $user['label']);
        $this->assertSame("o'neil", $user['username']);
        $this->assertSame("O'Neil", $figures['cash_accounts'][0]['name']);
    }

    /**
     * Checks every Show sales sort in both directions against an independently sorted 60-sale result over three pages.
     */
    public function testShowSalesSortsEveryColumnAcrossThreePages(): void
    {
        $items = [
            $this->createItem('Show sales one', '1.00'),
            $this->createItem('Show sales two', '2.00'),
            $this->createItem('Show sales three', '3.00'),
        ];
        $day   = '2031-03-06';
        $types = ['Cash', 'Credit Card', 'Check'];

        for ($index = 0; $index < 60; $index++) {
            $amount = (float) (($index % 3) + 1);
            $saleId = $this->saveSale(
                $this->employees[$index % count($this->employees)],
                $day . ' ' . sprintf('%02d:%02d:00', 8 + ($index % 4), $index % 5),
                [$this->line($items[$index % count($items)], 1, '1.000', number_format($amount, 2, '.', ''), '0.00', '0.00')],
                $amount,
                (int) round($amount * 90000),
                $types[$index % count($types)],
            );
            $paid = $amount + ($index % 4);
            $this->database->table('sales_payments')->where('sale_id', $saleId)->update(['payment_amount' => number_format($paid, 2, '.', '')]);
            $this->database->table('sales')->where('sale_id', $saleId)->update([
                'invoice_number' => 'INV-' . str_pad((string) (60 - $index), 3, '0', STR_PAD_LEFT),
            ]);
        }

        $start   = $this->bound($day, '00:00:00');
        $end     = $this->bound($day, '23:59:59');
        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $start->format('Y-m-d H:i:s'),
            'end_date'          => $end->format('Y-m-d H:i:s'),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_invoices'     => false,
            'is_valid_receipt'  => false,
        ];
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot                                             = new Sales_snapshot();
        $snapshot->take($filters['start_date'], $filters['end_date']);
        $saleModel   = new Sale();
        $oldRows     = $saleModel->search('', $filters, 0, 0, 'sales.sale_time', 'desc')->getResultArray();
        $oldPayments = $saleModel->get_payments_summary('', $filters);
        $snapshot->drop();

        $expectedTotals = [];

        foreach (['amount_due', 'amount_tendered', 'change_due'] as $field) {
            $expectedTotals[$field] = array_sum(array_column($oldRows, $field));
        }

        $show = new Show_sales();
        $all  = $show->getPage($start, $end, null, '', false, 'sale_id', 'asc', 0, 25, true);
        $this->assertSame(60, $all['count']);
        $this->assertSame($oldPayments, $all['payments']);

        foreach ($expectedTotals as $field => $amount) {
            $this->assertEqualsWithDelta($amount, (float) $all['totals'][$field], 0.000001, $field);
        }

        foreach (['sale_id', 'sale_time', 'employee_name', 'amount_due', 'amount_tendered', 'change_due', 'payment_type', 'invoice_number'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $expectedRows = $oldRows;
                if ($sort === 'payment_type') {
                    // The list sorts by the payment text that the row shows, not by the saved label.
                    foreach ($expectedRows as &$expectedRow) {
                        $expectedRow['payment_type'] = localize_payment_type_summary((string) $expectedRow['payment_type']);
                    }
                    unset($expectedRow);
                }
                usort($expectedRows, static function (array $left, array $right) use ($direction, $sort): int {
                    $numeric = in_array($sort, ['sale_id', 'amount_due', 'amount_tendered', 'change_due'], true);
                    $compare = $numeric
                        ? ((float) $left[$sort] <=> (float) $right[$sort])
                        : strnatcasecmp((string) $left[$sort], (string) $right[$sort]);
                    if ($compare === 0) {
                        $compare = (int) $left['sale_id'] <=> (int) $right['sale_id'];
                    }

                    return $direction === 'asc' ? $compare : -$compare;
                });
                $actualIds = [];

                for ($offset = 0; $offset < 60; $offset += 25) {
                    $page      = $show->getPage($start, $end, null, '', false, $sort, $direction, $offset, 25, false);
                    $actualIds = array_merge($actualIds, array_column($page['sales'], 'sale_id'));
                }

                $this->assertSame(array_column($expectedRows, 'sale_id'), $actualIds, $sort . ' ' . $direction);
                $this->assertCount(60, array_unique($actualIds), $sort . ' ' . $direction . ' has no repeated or missing sale');
            }
        }
    }

    /**
     * Searches every page for literal item text, receipt ids, signed dollar totals, and saved pound totals.
     */
    public function testSearchUsesReceiptItemAmountAndPoundPrefixesAcrossTheWholeDay(): void
    {
        $special    = $this->createItem('أرز%_جاهز!', '33.30');
        $large      = $this->createItem('صندوق كبير', '330.00');
        $five       = $this->createItem('عصير مرتجع', '5.00');
        $sale33     = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [$this->line($special, 1, '1.000', '33.30', '0.00', '0.00')], 33.30, 2_997_000);
        $sale330    = $this->saveSale($this->employees[0], self::DAY . ' 08:10:00', [$this->line($large, 1, '1.000', '330.00', '0.00', '0.00')], 330.00, 29_700_000);
        $fiveSale   = $this->saveSale($this->employees[0], self::DAY . ' 08:20:00', [$this->line($five, 1, '1.000', '5.00', '0.00', '0.55')], 5.55, 499_500);
        $fiveReturn = $this->savePartReturn($fiveSale, 1, '-1.000', $this->employees[0], self::DAY . ' 08:30:00', -5.55, -499_500);
        $daily      = new Daily_sales();
        $start      = $this->bound(self::DAY, '00:00:00');
        $end        = $this->bound(self::DAY, '23:59:59');
        $idsFor     = static fn (array $page): array => array_column($page['sales'], 'sale_id');

        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], (string) $sale33, 1, 25)));
        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], 'POS ' . $sale33, 1, 25)));
        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], 'أرز%_', 1, 25)));
        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], '$33.30', 1, 25)));
        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], '33.3', 1, 25)));
        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], '٣٣٫٣', 1, 25)));
        $this->assertContains($sale33, $idsFor($daily->getPage($start, $end, $this->employees[0], '2997', 1, 25)));
        $this->assertContains($sale330, $idsFor($daily->getPage($start, $end, $this->employees[0], '33', 1, 25)));
        $this->assertContains($fiveReturn, $idsFor($daily->getPage($start, $end, $this->employees[0], '5.55', 1, 25)));
        $this->assertSame(0, $daily->getPage($start, $end, $this->employees[0], 'zzz', 1, 25)['total']);
        $this->assertSame([$sale330], $idsFor($daily->getPage($start, $end, $this->employees[0], "\u{200F}٢٩٬٧٠٠٬٠٠٠", 1, 25)));

        $other = $daily->getPage($start, $end, $this->employees[1], (string) $sale33, 1, 25);
        $this->assertSame(0, $other['total']);
        $this->assertSame(0, $daily->getPage($start, $end, $this->employees[1], 'أرز%_', 1, 25)['total']);
        $this->assertSame(0, $daily->getPage($start, $end, $this->employees[1], '33.3', 1, 25)['total']);
    }

    /**
     * Keeps VAT in the list and its search after another cashier's figures were read on the same connection.
     */
    public function testListKeepsItsVatAfterAnotherCashiersFigures(): void
    {
        $item  = $this->createItem('Taxed item', '10.00');
        $own   = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [$this->line($item, 1, '1.000', '10.00', '0.00', '1.10')], 11.10, 999_000);
        $daily = new Daily_sales();
        $start = $this->bound(self::DAY, '00:00:00');
        $end   = $this->bound(self::DAY, '23:59:59');
        $this->saveSale($this->employees[1], self::DAY . ' 09:00:00', [$this->line($item, 1, '2.000', '10.00', '0.00', '2.20')], 22.20, 1_998_000);

        $this->assertSame([11.10], array_column($daily->getPage($start, $end, $this->employees[0], '', 1, 25)['sales'], 'total'));
        $this->assertSame(22.20, (new ReportsOverview())->getEmployeeReceiptData($start, $end, $this->employees[1])['sales_total']['total']);
        $this->assertSame([11.10], array_column($daily->getPage($start, $end, $this->employees[0], '', 1, 25)['sales'], 'total'));
        (new ReportsOverview())->getEmployeeReceiptData($start, $end, $this->employees[1]);
        $this->assertSame([$own], array_column($daily->getPage($start, $end, $this->employees[0], '11.10', 1, 25)['sales'], 'sale_id'));
    }

    /**
     * Names only real payments in a row, so cash rounding never looks like a second payment.
     */
    public function testRowPaymentLeavesOutCashRounding(): void
    {
        $item    = $this->createItem('Rounded item', '10.03');
        $rounded = $this->saveSale($this->employees[0], self::DAY . ' 08:00:00', [$this->line($item, 1, '1.000', '10.03', '0.00', '0.00')], 10.03, 902_700);
        $split   = $this->saveSale($this->employees[0], self::DAY . ' 09:00:00', [$this->line($item, 1, '1.000', '10.03', '0.00', '0.00')], 4.03, 902_700);
        $this->addPayment($split, $this->employees[0], lang('Sales.credit'), 6.00, self::DAY . ' 09:00:00');
        $this->addPayment($rounded, $this->employees[0], lang('Sales.cash_adjustment'), 0.02, self::DAY . ' 08:00:00');
        $this->database->table('sales_payments')->where('sale_id', $rounded)->where('payment_amount', '0.02')->update(['cash_adjustment' => 1]);
        $sales  = (new Daily_sales())->getPage($this->bound(self::DAY, '00:00:00'), $this->bound(self::DAY, '23:59:59'), $this->employees[0], '', 1, 25)['sales'];
        $labels = array_column($sales, 'payment_type', 'sale_id');

        $this->assertSame(lang('Sales.cash'), $labels[$rounded]);
        $this->assertSame(10.05, array_column($sales, 'total', 'sale_id')[$rounded]);
        $this->assertStringContainsString(lang('Sales.cash') . ' 4.03', $labels[$split]);
        $this->assertStringContainsString(lang('Sales.credit') . ' 6.00', $labels[$split]);
    }

    /**
     * Explains the drawer only when cash was paid out, and never lists a zero part.
     */
    public function testDrawerNoteNeedsCashPaidOut(): void
    {
        $controller = $this->makeController($this->employees[0]);
        $noteMethod = (new ReflectionClass(SalesController::class))->getMethod('getDrawerNote');
        $signs      = static fn (float $cash, float $expenses, float $deliveries): ?array => ($note = $noteMethod->invoke($controller, [
            'cash_in' => ['total' => $cash], 'cash_expenses' => ['total' => $expenses], 'cash_receivings' => ['total' => $deliveries],
        ])) === null ? null : array_column($note, 'sign');

        $this->assertNull($signs(50.00, 0.00, 0.00));
        $this->assertNull($signs(50.00, 0.00, -7.00));
        $this->assertSame(['−'], $signs(0.00, 8.00, 0.00));
        $this->assertSame(['', '−'], $signs(88.25, 8.00, 0.00));
        $this->assertSame(['', '−', '+'], $signs(88.25, 8.00, -7.00));
    }

    /**
     * Keeps day bounds exact, excludes non-completed rows, and clamps a stable 60-sale page set.
     */
    public function testDayBoundariesStatusesPagingAndSnapshotEmployeeFilter(): void
    {
        $item  = $this->createItem('Paging fixture', '1.00');
        $today = '2031-03-04';
        $this->saveSale($this->employees[0], '2031-03-03 23:59:59', [$this->line($item, 1, '1.000', '1.00', '0.00', '0.00')], 1.00, 90_000);
        $midnight = $this->saveSale($this->employees[0], $today . ' 00:00:00', [$this->line($item, 1, '1.000', '1.00', '0.00', '0.00')], 1.00, 90_000);
        $late     = $this->saveSale($this->employees[0], $today . ' 23:59:59', [$this->line($item, 1, '1.000', '1.00', '0.00', '0.00')], 1.00, 90_000);
        $this->saveSale($this->employees[0], $today . ' 12:00:00', [$this->line($item, 1, '1.000', '1.00', '0.00', '0.00')], 1.00, 90_000, lang('Sales.cash'), SUSPENDED);
        $this->saveSale($this->employees[0], $today . ' 12:01:00', [$this->line($item, 1, '1.000', '1.00', '0.00', '0.00')], 1.00, 90_000, lang('Sales.cash'), CANCELED);

        $start = $this->bound($today, '00:00:00');
        $end   = $this->bound($today, '23:59:59');
        $daily = new Daily_sales();

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            foreach (['', 'H:i:s'] as $dateMode) {
                config(OSPOS::class)->settings['date_or_time_format'] = $dateMode;
                $page                                                 = $daily->getPage($start, $end, $this->employees[0], '', 1, 25);
                $this->assertSame(2, $page['total'], $layout . ' / ' . $dateMode);
                $this->assertSame([$late, $midnight], array_column($page['sales'], 'sale_id'), $layout . ' / ' . $dateMode);
            }
        }

        $snapshot                                             = new Sales_snapshot();
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';
        $snapshot->take($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $this->employees[0]);
        $this->assertSame(4, $this->database->table('sales')->countAllResults());
        $snapshot->takeSales([]);
        $this->assertSame(0, $this->database->table('sales')->countAllResults());
        $snapshot->drop();

        $lastPageItem = $this->createItem('Unique last page marker', '1.00');
        $pagingDay    = '2031-03-05';
        $sameTime     = $pagingDay . ' 10:00:00';
        $saleIds      = [];

        for ($index = 1; $index <= 60; $index++) {
            $pagingItem = $index === 60 ? $lastPageItem : $item;
            $saleIds[]  = $this->saveSale($this->employees[0], $sameTime, [$this->line($pagingItem, 1, '1.000', '1.00', '0.00', '0.00')], 1.00, 90_000);
        }

        $pageStart = $this->bound($pagingDay, '00:00:00');
        $pageEnd   = $this->bound($pagingDay, '23:59:59');
        $first     = $daily->getPage($pageStart, $pageEnd, $this->employees[0], '', 1, 25);
        $second    = $daily->getPage($pageStart, $pageEnd, $this->employees[0], '', 2, 25);
        $third     = $daily->getPage($pageStart, $pageEnd, $this->employees[0], '', 3, 25);
        $clamped   = $daily->getPage($pageStart, $pageEnd, $this->employees[0], '', 99, 25);
        $matched   = $daily->getPage($pageStart, $pageEnd, $this->employees[0], 'Unique last page marker', 1, 25);
        $allIds    = array_merge(array_column($first['sales'], 'sale_id'), array_column($second['sales'], 'sale_id'), array_column($third['sales'], 'sale_id'));

        $this->assertSame([60, 3, 1], [$first['total'], $first['pages'], $first['page']]);
        $this->assertSame([25, 25, 10], [count($first['sales']), count($second['sales']), count($third['sales'])]);
        $this->assertCount(60, array_unique($allIds));
        $this->assertSame(3, $clamped['page']);
        $this->assertSame([$saleIds[59]], array_column($matched['sales'], 'sale_id'));
        $this->assertSame($saleIds[59], $first['sales'][0]['sale_id']);
    }

    /**
     * Confirms that viewing an employee receipt logs nothing, printing logs one copy, and foreign receipts return 404.
     */
    public function testReceiptOwnershipAndPrintAuditKeepTheOpenCart(): void
    {
        $item        = $this->createItem('Today receipt item', '4.00');
        $today       = (new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
        $ownId       = $this->saveSale($this->employees[0], $today . ' 10:00:00', [$this->line($item, 1, '1.000', '4.00', '0.00', '0.00')], 4.00, 360_000);
        $otherId     = $this->saveSale($this->employees[1], $today . ' 10:01:00', [$this->line($item, 1, '1.000', '4.00', '0.00', '0.00')], 4.00, 360_000);
        $yesterdayId = $this->saveSale($this->employees[0], $this->bound($today, '00:00:00')->modify('-1 second')->format('Y-m-d H:i:s'), [$this->line($item, 1, '1.000', '4.00', '0.00', '0.00')], 4.00, 360_000);
        $sessionCart = ['open' => 'keep me'];
        session()->set('sales_cart', $sessionCart);
        config(OSPOS::class)->settings['till_layout'] = 'shop';
        $controller                                   = $this->makeController($this->employees[0]);
        $start                                        = $this->bound($today, '00:00:00');
        $end                                          = $this->bound($today, '23:59:59');
        $ownerCheck                                   = (new ReflectionClass(SalesController::class))->getMethod('isOwnCompletedDailySale');
        $this->assertTrue($ownerCheck->invoke($controller, $ownId, $this->employees[0], $start, $end));
        $this->assertFalse($ownerCheck->invoke($controller, $otherId, $this->employees[0], $start, $end));

        $before = (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0);

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $controller                                   = $this->makeController($this->employees[0]);
            $preview                                      = (string) $controller->getDailyReceipt($ownId)->getBody();
            $this->assertStringContainsString('<div class="daily-sales-preview">receipt view</div>', $preview, $layout);
            $this->assertStringContainsString('<style media="print">.daily-sales-preview { display: none !important; }</style>', $preview, $layout);
        }
        $this->assertSame([false], $controller->recordedPrints);
        $this->assertSame($before, (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0));
        $this->assertSame($sessionCart, session()->get('sales_cart'));

        $showController = $this->makeController($this->employees[0]);
        $employee       = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(true);
        $this->setProperty($showController, 'employee', $employee);
        $showPreview = (string) $showController->getReceiptPreview($ownId)->getBody();
        $this->assertStringContainsString('<div class="daily-sales-preview">receipt view</div>', $showPreview);
        $this->assertSame([false], $showController->recordedPrints);
        $this->assertSame($before, (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0));

        $this->assertSame('printed receipt', $controller->getDailyPrint($ownId)->getBody());
        $this->assertSame([false, true], $controller->recordedPrints);
        $line = $this->database->table('audit_log')->where('audit_id >', $before)->get()->getRowArray();
        $this->assertNotNull($line);
        $this->assertSame(1, $this->database->table('audit_log')->where('audit_id >', $before)->countAllResults());
        $this->assertSame($this->employees[0], (int) $line['employee_id']);
        $this->assertSame('reprint', $line['action']);
        $this->assertSame('receipt', json_decode($line['new_values'], true)['document']);
        $this->assertSame($sessionCart, session()->get('sales_cart'));

        foreach ([$otherId, $yesterdayId, $ownId + 1_000_000] as $refusedId) {
            $this->assertNotFound(static fn () => $controller->getDailyReceipt($refusedId));
            $this->assertNotFound(static fn () => $controller->getDailyPrint($refusedId));
        }
        $this->assertSame(1, $this->database->table('audit_log')->where('audit_id >', $before)->countAllResults());
    }

    /**
     * Confirms a Show sales preview writes no audit row and printing its copy through printReceipts writes one.
     */
    public function testShowSalesPreviewDoesNotAuditButPrintReceiptsDoes(): void
    {
        $item   = $this->createItem('Show sales receipt fixture', '4.00');
        $saleId = $this->saveSale($this->employees[0], self::DAY . ' 10:00:00', [
            $this->line($item, 1, '1.000', '4.00', '0.00', '0.00'),
        ], 4.00, 360_000);
        $controller = $this->makeController($this->employees[0]);
        $employee   = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $grant): bool => $grant === 'reports_sales');
        $this->setProperty($controller, 'employee', $employee);
        $before = (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0);

        $suspendedId = $this->saveSale($this->employees[0], self::DAY . ' 10:01:00', [
            $this->line($item, 1, '1.000', '4.00', '0.00', '0.00'),
        ], 4.00, 360_000);
        $this->database->table('sales')->where('sale_id', $suspendedId)->update(['sale_status' => SUSPENDED]);
        $this->assertNotFound(static fn () => $controller->getReceiptPreview($suspendedId));

        $preview = $controller->getReceiptPreview($saleId);
        $this->assertSame(200, $preview->getStatusCode());
        $this->assertSame($before, (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0));
        $this->assertSame('printed receipt', $controller->getPrintReceipts((string) $saleId)->getBody());
        $this->assertSame(1, $this->database->table('audit_log')->where('audit_id >', $before)->countAllResults());
    }

    /**
     * Creates one stock-free item for saved sale fixtures.
     */
    private function createItem(string $name, string $price): int
    {
        $data = [
            'name'                  => $name,
            'category'              => 'Daily sales test',
            'supplier_id'           => null,
            'item_number'           => 'daily-' . bin2hex(random_bytes(5)),
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => $price,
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
        if (! (new Item())->save_value($data)) {
            throw new RuntimeException('Unable to save a Daily Sales item fixture.');
        }

        $itemId          = (int) $data['item_id'];
        $this->itemIds[] = $itemId;

        return $itemId;
    }

    /**
     * Builds one saved line with hand-entered price, quantity, discount, and tax values.
     *
     * @return array<string, mixed> Sale::save_value() line input.
     */
    private function line(int $itemId, int $number, string $quantity, string $price, string $discount, string $taxAmount, ?int $returnSaleId = null, ?int $returnLine = null, int $discountType = PERCENT, string $taxType = Tax_lib::TAX_TYPE_EXCLUDED): array
    {
        return [
            'item_id'        => $itemId,
            'line'           => $number,
            'description'    => '',
            'serialnumber'   => '',
            'quantity'       => $quantity,
            'discount'       => $discount,
            'discount_type'  => $discountType,
            'cost_price'     => '1.00',
            'price'          => $price,
            'item_location'  => $this->locationId,
            'print_option'   => PRINT_YES,
            'tax_amount'     => $taxAmount,
            'tax_rate'       => '11',
            'tax_type'       => $taxType,
            'return_sale_id' => $returnSaleId,
            'return_line'    => $returnLine,
        ];
    }

    /**
     * Saves a completed or suspended receipt and its payment through Sale::save_value().
     *
     * @param list<array<string, mixed>> $lines Sale line values from line().
     */
    private function saveSale(int $employeeId, string $saleTime, array $lines, float $total, ?int $lbpTotal, string $paymentType = 'Cash', int $status = COMPLETED): int
    {
        $items      = [];
        $taxRows    = [];
        $taxByRate  = [];
        $saleStatus = (string) $status;

        foreach ($lines as $line) {
            $itemId  = (int) $line['item_id'];
            $items[] = [
                'item_id'             => $itemId,
                'line'                => (int) $line['line'],
                'description'         => '',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => $line['discount'],
                'discount_type'       => $line['discount_type'] ?? PERCENT,
                'sale_discount_share' => '0.00',
                'cost_price'          => '1.00',
                'price'               => $line['price'],
                'item_location'       => $this->locationId,
                'print_option'        => PRINT_YES,
                'return_sale_id'      => $line['return_sale_id'],
                'return_line'         => $line['return_line'],
            ];
            $taxAmount = (string) $line['tax_amount'];
            if ((float) $taxAmount === 0.0) {
                continue;
            }
            $taxRows[] = [
                'item_id'           => $itemId,
                'line'              => (int) $line['line'],
                'name'              => 'TVA',
                'percent'           => '11',
                'tax_type'          => $line['tax_type'] ?? Tax_lib::TAX_TYPE_EXCLUDED,
                'rounding_code'     => 1,
                'cascade_sequence'  => 0,
                'item_tax_amount'   => $taxAmount,
                'sales_tax_code_id' => null,
                'tax_category_id'   => null,
                'jurisdiction_id'   => null,
            ];
            $taxByRate['11'] ??= [
                'jurisdiction_id'   => null,
                'tax_category_id'   => null,
                'tax_type'          => $line['tax_type'] ?? Tax_lib::TAX_TYPE_EXCLUDED,
                'tax_group'         => 'TVA',
                'sale_tax_basis'    => '0.0000',
                'sale_tax_amount'   => '0.00',
                'print_sequence'    => 1,
                'name'              => 'TVA',
                'tax_rate'          => '11',
                'sales_tax_code_id' => null,
                'rounding_code'     => 1,
            ];
            $taxByRate['11']['sale_tax_amount'] = number_format((float) $taxByRate['11']['sale_tax_amount'] + (float) $taxAmount, 2, '.', '');
        }

        $salesTaxes = [array_values($taxByRate), $taxRows];
        $saleId     = (new Sale())->save_value(NEW_ENTRY, $saleStatus, $items, NEW_ENTRY, $employeeId, 'Daily sales fixture', null, null, null, SALE_TYPE_POS, [], null, $salesTaxes, $lbpTotal, $lbpTotal === null ? null : 90000.0);
        if ($saleId < 1) {
            throw new RuntimeException('Unable to save a Daily Sales receipt fixture.');
        }

        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime, 'sale_type' => SALE_TYPE_POS, 'sale_status' => $status]);
        if ($status === COMPLETED) {
            $this->addPayment($saleId, $employeeId, $paymentType, $total, $saleTime);
        }

        return $saleId;
    }

    /**
     * Saves a linked partial return through Sale_lib and Sale::save_value().
     */
    private function savePartReturn(int $saleId, int $sourceLine, string $quantity, int $employeeId, string $saleTime, float $total, int $lbpTotal): int
    {
        session()->set('person_id', $employeeId);
        $library = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);
        if (! $library->return_entire_sale('POS ' . $saleId)) {
            throw new RuntimeException('Unable to open the Daily Sales return fixture.');
        }

        foreach ($library->get_cart() as $lineNumber => $cartItem) {
            if ((int) ($cartItem['return_line'] ?? 0) !== $sourceLine) {
                $library->delete_item((int) $lineNumber);
            }
        }
        $cart       = $library->get_cart();
        $lineNumber = array_key_first($cart);
        $cartItem   = $cart[$lineNumber];
        $this->assertSame($sourceLine, (int) ($cartItem['return_line'] ?? 0));
        $library->edit_item((string) $lineNumber, (string) $cartItem['description'], (string) $cartItem['serialnumber'], $quantity, (string) $cartItem['discount'], (string) $cartItem['discount_type'], (string) $cartItem['price']);
        $cart     = $library->get_cart();
        $taxes    = (new Tax_lib())->get_taxes($cart);
        $discount = $library->get_sale_discount_details('90000');
        $status   = (string) COMPLETED;
        $returnId = (new Sale())->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, $employeeId, 'Daily sales return fixture', null, null, null, SALE_TYPE_RETURN, [], null, $taxes, $lbpTotal, 90000.0, $discount['value'], $discount['type']);
        if ($returnId < 1) {
            throw new RuntimeException('Unable to save a linked Daily Sales return fixture.');
        }

        $this->saleIds[] = $returnId;
        $this->database->table('sales')->where('sale_id', $returnId)->update(['sale_time' => $saleTime, 'sale_type' => SALE_TYPE_RETURN, 'sale_status' => COMPLETED]);
        $this->addPayment($returnId, $employeeId, lang('Sales.cash'), $total, $saleTime);
        $this->assertSame($lbpTotal, (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $returnId)->get()->getRow()->lbp_total);

        return $returnId;
    }

    /**
     * Adds one paid amount after a sale was saved through the native sale writer.
     */
    private function addPayment(int $saleId, int $employeeId, string $paymentType, float $amount, string $paymentTime): void
    {
        $this->database->table('sales_payments')->insert([
            'sale_id'         => $saleId,
            'payment_type'    => stored_payment_type($paymentType),
            'payment_amount'  => number_format($amount, 2, '.', ''),
            'cash_refund'     => '0.00',
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
            'employee_id'     => $employeeId,
            'payment_time'    => $paymentTime,
        ]);
    }

    /**
     * Adds one expense paid by the selected cashier.
     */
    private function addExpense(string $date, float $amount, int $employeeId): void
    {
        $this->database->table('expenses')->insert([
            'date'                => $date,
            'amount'              => $amount,
            'payment_type'        => lang('Expenses.cash'),
            'expense_category_id' => $this->expenseCategoryId,
            'description'         => 'Daily sales fixture',
            'employee_id'         => $employeeId,
            'deleted'             => 0,
        ]);
        $this->expenseIds[] = (int) $this->database->insertID();
    }

    /**
     * Returns one date bound in the configured shop timezone.
     */
    private function bound(string $date, string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($date . ' ' . $time, new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Builds a controller harness whose receipt render and print batch avoid changing the test cart.
     */
    private function makeController(int $employeeId): DailySalesControllerHarness
    {
        $controller = (new ReflectionClass(DailySalesControllerHarness::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'session', session());
        $this->setProperty($controller, 'response', Services::response());
        $this->setProperty($controller, 'config', config(OSPOS::class)->settings);
        $controller->global_view_data = ['config' => config(OSPOS::class)->settings];
        session()->set('person_id', $employeeId);

        return $controller;
    }

    /**
     * Sets a protected or private controller property for a focused action test.
     */
    private function setProperty(object $object, string $name, mixed $value): void
    {
        $class = new ReflectionClass($object);

        while (! $class->hasProperty($name) && $class->getParentClass() !== false) {
            $class = $class->getParentClass();
        }
        $property = $class->getProperty($name);
        $property->setValue($object, $value);
    }

    /**
     * Asserts that an inaccessible receipt takes the same not-found route as a missing one.
     */
    private function assertNotFound(callable $action): void
    {
        try {
            $action();
        } catch (PageNotFoundException) {
            return;
        }

        $this->fail('A receipt outside the signed-in employee’s completed sales for today must return 404.');
    }
}

/**
 * Uses the real ownership, response, and audit paths while substituting only receipt HTML rendering.
 */
final class DailySalesControllerHarness extends SalesController
{
    public array $recordedPrints = [];

    /**
     * Returns test receipt HTML and writes the same reprint audit entry as the real renderer on print.
     */
    protected function renderCustomerReceipt(int $saleId, bool $recordReprint): string
    {
        $this->recordedPrints[] = $recordReprint;

        if ($recordReprint && ! $this->recordReprint($saleId, 'receipt')) {
            return 'print failed';
        }

        return $recordReprint ? 'printed receipt' : 'receipt view';
    }

    /**
     * Returns the one printed receipt used by the controller action test.
     */
    protected function renderReceiptBatch(array $data): string
    {
        return implode('', $data['receipts']);
    }
}
