<?php

namespace Tests;

use App\Models\Item;
use App\Models\Reports\Summary_payments;
use App\Models\ReportsOverview;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private array $saleIds = [];
    private ?int $itemId   = null;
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
            if ($this->saleIds !== []) {
                $this->database->table('sales_payments')->whereIn('sale_id', $this->saleIds)->delete();
                $this->database->table('sales_items')->whereIn('sale_id', $this->saleIds)->delete();
                $this->database->table('sales')->whereIn('sale_id', $this->saleIds)->delete();
            }

            if ($this->itemId !== null) {
                foreach (['item_quantities', 'items_taxes', 'items'] as $table) {
                    $this->database->table($table)->where('item_id', $this->itemId)->delete();
                }
            }

            foreach (['sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp', 'sales_payments_temp', 'sales_items_taxes_temp'] as $table) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
            }

            config(OSPOS::class)->settings['date_or_time_format'] = $this->savedDateFormat;
            config(OSPOS::class)->settings['till_layout']         = $this->savedTillLayout;
        }

        $this->useLocale($this->savedLocale);
        $this->saleIds = [];
        $this->itemId  = null;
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
            $receipt  = (new ReportsOverview())->getTodayReceiptData($now, true);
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
