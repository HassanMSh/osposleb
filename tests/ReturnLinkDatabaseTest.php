<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Database\Migrations\Migration_return_link;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_box;
use App\Models\Item_taxes;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212045000_return_link.php';

/**
 * Covers receipt return links, limits, migration rollback, and concurrent register actions.
 *
 * @internal
 */
final class ReturnLinkDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database   = null;
    private array $item_ids             = [];
    private array $sale_ids             = [];
    private array $fixture_person_ids   = [];
    private int $location_id            = 0;
    private int $employee_id            = 0;
    private array $saved_settings       = [];
    private array $saved_return_markers = [];
    private mixed $saved_person_id      = null;
    private int $saved_bcscale          = 0;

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

        $this->migration()->up();
        $this->saved_return_markers = $this->database->table('app_config')
            ->whereIn('key', ['return_link_sale_id_at_update', 'return_link_sale_time_at_update'])
            ->get()
            ->getResultArray();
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
            throw new RuntimeException('The return-link tests need an active location and administrator.');
        }

        $this->location_id             = (int) $location->location_id;
        $this->employee_id             = (int) $employee->person_id;
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_merge($this->saved_settings, [
            'quantity_decimals'         => 3,
            'currency_decimals'         => 2,
            'lbp_exchange_rate'         => '90000',
            'till_layout'               => 'shop',
            'dinner_table_enable'       => false,
            'use_destination_based_tax' => false,
            'barcode_generate_if_empty' => '0',
        ]);
        $this->saved_person_id = session()->get('person_id');
        session()->set('person_id', $this->employee_id);
        $this->saved_bcscale = bcscale();
        bcscale(8);
        $_POST  = [];
        $_FILES = [];
    }

    /**
     * Deletes test sales, offer rows, and stock fixtures, then restores the test session settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->migration()->up();
            $linked_returns = [];
            if ($this->sale_ids !== []) {
                $linked_returns = array_map('intval', array_column(
                    $this->database->table('sales_items')->select('sale_id')->whereIn('return_sale_id', $this->sale_ids)->get()->getResultArray(),
                    'sale_id',
                ));
                $sale_ids = array_values(array_unique(array_merge($this->sale_ids, $linked_returns)));

                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $sale_ids)->delete();
                }
            }

            if ($this->item_ids !== []) {
                $this->database->table('item_offers')->whereIn('item_id', $this->item_ids)->delete();
            }

            foreach ($this->item_ids as $item_id) {
                $this->database->table('inventory')->where('trans_items', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }

            foreach ($this->fixture_person_ids as $person_id) {
                $this->database->table('grants')->where('person_id', $person_id)->delete();
                $this->database->table('employees')->where('person_id', $person_id)->delete();
                $this->database->table('people')->where('person_id', $person_id)->delete();
            }

            foreach (['return_link_sale_id_at_update', 'return_link_sale_time_at_update'] as $key) {
                $saved_marker = null;

                foreach ($this->saved_return_markers as $row) {
                    if ($row['key'] === $key) {
                        $saved_marker = $row;
                        break;
                    }
                }
                if ($saved_marker === null) {
                    $this->database->table('app_config')->where('key', $key)->delete();
                } else {
                    $this->database->table('app_config')->where('key', $key)->update(['value' => $saved_marker['value']]);
                }
            }
        }

        config(OSPOS::class)->settings = $this->saved_settings;
        bcscale($this->saved_bcscale);
        if ($this->saved_person_id === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->saved_person_id);
        }

        foreach (['sale_id', 'sales_cart', 'sales_mode', 'sale_type', 'sales_payments', 'sales_location', 'dinner_table', 'held_version', 'suspended_id', 'suspended_version', 'sales_return_sale_discount', 'sales_return_sale_discount_type', 'sales_return_sale_discount_share_total', 'sales_return_sale_discount_saved_rate'] as $key) {
            session()->remove($key);
        }

        $_POST                      = [];
        $_FILES                     = [];
        $this->database             = null;
        $this->item_ids             = [];
        $this->sale_ids             = [];
        $this->fixture_person_ids   = [];
        $this->saved_return_markers = [];
        parent::tearDown();
    }

    public function testReturnCartKeepsEachOriginalLineAndLoadsOnlyWhatRemainsInBothLayouts(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([
            ['item_id' => $item_id, 'line' => 1, 'quantity' => '2.000', 'price' => '5.00'],
            ['item_id' => $item_id, 'line' => 2, 'quantity' => '1.000', 'price' => '5.00'],
        ]);

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();
            $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
            $cart = array_values($library->get_cart());
            $this->assertCount(2, $cart);
            $this->assertSame([$sale_id, $sale_id], array_column($cart, 'return_sale_id'));
            $this->assertSame([1, 2], array_column($cart, 'return_line'));
            $this->assertSame(['-2.00000000', '-1.00000000'], array_column($cart, 'quantity'));
            $library->clear_all();
        }

        $this->saveReturn([
            1 => $this->linkedLine($item_id, $sale_id, 1, '-2.000', '5.00', '0.00', PERCENT, 1),
            2 => $this->linkedLine($item_id, $sale_id, 2, '-1.000', '5.00', '0.00', PERCENT, 2),
        ]);
        $library = new Sale_lib();
        $library->set_cart([1 => ['item_id' => $item_id, 'quantity' => '7.000']]);
        $error = null;
        $this->assertFalse($library->return_entire_sale('POS ' . $sale_id, $error));
        $this->assertSame('receipt_return_empty', $error);
        $this->assertSame([1 => ['item_id' => $item_id, 'quantity' => '7.000', 'sale_discount_share' => '0.00', 'exact_total' => '0.00000000']], $library->get_cart());
    }

    public function testPartialAndWeighedReturnsCountOnlyCompletedLinkedLines(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([
            ['item_id' => $item_id, 'line' => 1, 'quantity' => '2.000', 'price' => '5.00'],
            ['item_id' => $item_id, 'line' => 2, 'quantity' => '1.250', 'price' => '5.00'],
        ]);

        $data = (new Sale())->get_returnable_sale_data($sale_id);
        $this->assertSame(['2.00000000', '1.25000000'], array_column($data['items'], 'remaining_quantity'));
        $return_id = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')]);
        $this->assertSame('1.00000000', (new Sale())->get_returnable_line_quantity($sale_id, 1));
        $this->assertSame('1.25000000', (new Sale())->get_returnable_line_quantity($sale_id, 2));

        $return_id_two = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 2, '-0.500')]);
        $this->assertSame('0.75000000', (new Sale())->get_returnable_line_quantity($sale_id, 2));
        $this->assertTrue((new Sale())->delete($return_id, false, true, $this->employee_id));
        $this->assertSame('2.00000000', (new Sale())->get_returnable_line_quantity($sale_id, 1));
        $this->assertSame('0.75000000', (new Sale())->get_returnable_line_quantity($sale_id, 2));

        $this->assertTrue((new Sale())->delete($return_id_two, false, true, $this->employee_id));
        $this->assertSame('1.25000000', (new Sale())->get_returnable_line_quantity($sale_id, 2));
    }

    public function testLinkedReturnSaveRejectsZeroPositiveAndExcessQuantitiesAndKeepsTheLink(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([[
            'item_id'             => $item_id,
            'line'                => 1,
            'quantity'            => '2.000',
            'price'               => '5.25',
            'discount'            => '10.00',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '1.00',
        ]], '20.00', FIXED);

        foreach (['0.000', '0.500', '-2.001'] as $quantity) {
            $result = $this->saveReturn([
                1 => $this->linkedLine($item_id, $sale_id, 1, $quantity, '999.99', '99.00', FIXED),
            ], COMPLETED, false);
            $this->assertSame(Sale::RETURN_LINK_INVALID, $result);
        }

        $return_id = $this->saveReturn([
            1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000', '5.25', '10.00', PERCENT),
        ]);
        $returned = $this->database->table('sales_items')->where('sale_id', $return_id)->get()->getRowArray();
        $this->assertSame((string) $sale_id, (string) $returned['return_sale_id']);
        $this->assertSame('1', (string) $returned['return_line']);
    }

    public function testLinkedLinesKeepTheirTermsAndLinkOutsideReturnMode(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '2.000', 'price' => '5.00']]);

        $library = new Sale_lib();
        $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
        $library->apply_customer_discount('50.00', PERCENT);
        $cart = $library->get_cart();
        $this->assertSame(0, bccomp((string) $cart[1]['discount'], '0', 2));
        $this->assertSame(0, bccomp((string) $cart[1]['discounted_total'], '-10', 2));
        $library->clear_all();

        // Held in sale mode: reopening must not turn the line into a return without a receipt.
        $held_id = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')], SUSPENDED);
        $this->database->table('sales')->where('sale_id', $held_id)->update(['sale_type' => SALE_TYPE_POS]);
        $library->copy_entire_sale($held_id);
        $cart = $library->get_cart();
        $this->assertSame($sale_id, (int) $cart[1]['return_sale_id']);
        $this->assertSame(1, (int) $cart[1]['return_line']);
        $library->clear_all();
    }

    public function testHeldReturnKeepsItsLinkAndCannotFinishAfterAnotherRegisterUsesTheReceipt(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
        $held_id = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')], SUSPENDED);
        $version = (new Sale())->get_held_sale_version($held_id);
        $this->assertNotNull($version);

        $library = new Sale_lib();
        $library->copy_entire_sale($held_id);
        $cart = $library->get_cart();
        $this->assertSame($sale_id, (int) $cart[1]['return_sale_id']);
        $this->assertSame(1, (int) $cart[1]['return_line']);
        $library->clear_all();

        $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')]);
        $finish_cart = [1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')];
        $status      = (string) COMPLETED;
        $taxes       = [[], []];
        $result      = (new Sale())->save_value(
            $held_id,
            $status,
            $finish_cart,
            NEW_ENTRY,
            $this->employee_id,
            'Held return test',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            [],
            null,
            $taxes,
            null,
            null,
            null,
            null,
            $version,
        );
        $this->assertSame(Sale::RETURN_LINK_INVALID, $result);
        $this->assertSame(SUSPENDED, $this->saleStatus($held_id));
    }

    public function testCancelledHeldReturnDoesNotCountAndCompletedReturnMustBeDeletedBeforeItsSale(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
        $held_id = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')], SUSPENDED);
        $this->assertSame('1.00000000', (new Sale())->get_returnable_line_quantity($sale_id, 1));
        $this->assertSame(0, (new Sale())->delete_suspended_sale($held_id));
        $this->assertSame('1.00000000', (new Sale())->get_returnable_line_quantity($sale_id, 1));

        $return_id = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')]);
        $sale      = new Sale();
        $this->assertFalse($sale->delete($sale_id, false, true, $this->employee_id));
        $this->assertSame($sale_id, $sale->get_delete_blocked_sale_id());
        $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
        $this->assertTrue($sale->delete($return_id, false, true, $this->employee_id));
        $this->assertSame('1.00000000', $sale->get_returnable_line_quantity($sale_id, 1));
        $this->assertTrue($sale->delete($sale_id, false, true, $this->employee_id));
    }

    public function testDeletingReceiptAndItsReturnTogetherIsAtomicAndOrderIndependent(): void
    {
        $item_id   = $this->createItem('20.000');
        $sale_id   = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
        $return_id = $this->saveReturn([1 => $this->linkedLine($item_id, $sale_id, 1, '-1.000')]);

        $this->assertTrue((new Sale())->delete_list([$sale_id, $return_id], $this->employee_id));
        $this->assertSame(CANCELED, $this->saleStatus($sale_id));
        $this->assertSame(CANCELED, $this->saleStatus($return_id));
        $this->assertSame('20.000', $this->quantity($item_id));
    }

    public function testReceiptLookupRefusesHeldCancelledQuoteWorkOrderReturnAndOldSales(): void
    {
        $item_id        = $this->createItem('30.000');
        $held_id        = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']], null, null, SUSPENDED);
        $cancelled_id   = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']], null, null, CANCELED);
        $quote_id       = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']], null, null, COMPLETED, SALE_TYPE_QUOTE);
        $work_order_id  = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']], null, null, COMPLETED, SALE_TYPE_WORK_ORDER);
        $return_sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '-1.000', 'price' => '5.00']], null, null, COMPLETED, SALE_TYPE_RETURN);

        foreach ([$held_id, $cancelled_id, $quote_id, $work_order_id, $return_sale_id] as $invalid_id) {
            $this->assertSame('unavailable', (new Sale())->get_returnable_sale_data($invalid_id)['reason']);
        }

        $sale_id   = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
        $sale_time = (string) $this->database->table('sales')->select('sale_time')->where('sale_id', $sale_id)->get()->getRow()->sale_time;
        $this->database->table('app_config')->where('key', 'return_link_sale_id_at_update')->update(['value' => (string) $sale_id]);
        $this->database->table('app_config')->where('key', 'return_link_sale_time_at_update')->update(['value' => $sale_time]);
        $this->assertSame('old', (new Sale())->get_returnable_sale_data($sale_id)['reason']);
    }

    public function testHeldSaleFinishedAfterTheMarkerIsNotTreatedAsAnOldReceipt(): void
    {
        $item_id = $this->createItem('10.000');
        $sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']], null, null, SUSPENDED);
        $this->database->table('app_config')->where('key', 'return_link_sale_id_at_update')->update(['value' => (string) ($sale_id + 10)]);
        $this->database->table('app_config')->where('key', 'return_link_sale_time_at_update')->update(['value' => '2000-01-01 00:00:00']);
        $status = (string) COMPLETED;
        $cart   = [$this->saleLine($item_id, 1, '1.000', '5.00')];
        $taxes  = [[], []];
        $result = (new Sale())->save_value($sale_id, $status, $cart, NEW_ENTRY, $this->employee_id, 'Finish before return update test', null, null, null, SALE_TYPE_POS, [], null, $taxes);
        $this->assertSame($sale_id, $result);
        $this->assertNull((new Sale())->get_returnable_sale_data($sale_id)['reason']);
    }

    public function testWholeSaleDiscountShareIsProportionalAcrossPartReturns(): void
    {
        $item_id = $this->createItem('10.000');
        $sale_id = $this->createSale([[
            'item_id'             => $item_id,
            'line'                => 1,
            'quantity'            => '2.000',
            'price'               => '25.00',
            'sale_discount_share' => '10.00',
        ]], '20.00', FIXED);
        $library = new Sale_lib();
        $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
        $cart = $library->get_cart();
        $this->assertSame('-10.00', (string) $cart[1]['sale_discount_share']);
        $library->edit_item((string) array_key_first($cart), '', '', '-1.000', '0.00', (string) PERCENT, '25.00');
        $this->assertSame('-5.00', (string) $library->get_cart()[1]['sale_discount_share']);
        $library->clear_all();
    }

    /**
     * A linked return keeps both fixed discounts and refunds the full amount paid for the saved sale.
     */
    public function testFixedLineAndWholeSaleDiscountsArePreservedOnLinkedReturn(): void
    {
        $item_id = $this->createItem('20.000');
        $sale_id = $this->createSale([[
            'item_id'             => $item_id,
            'line'                => 1,
            'quantity'            => '2.000',
            'price'               => '5.00',
            'discount'            => '1.00',
            'discount_type'       => FIXED,
            'sale_discount_share' => '0.50',
        ]], '45000.00', FIXED);

        $sale_info = (new Sale())->get_info($sale_id)->getRowArray();
        $library   = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);

        try {
            $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
            $cart = $library->get_cart();
            $this->assertSame(FIXED, (int) $cart[1]['discount_type']);
            $this->assertSame('1.00', (string) $cart[1]['discount']);
            $this->assertSame('45000.00', (string) $library->get_sale_discount_details('90000')['value']);

            $taxes = (new Tax_lib())->get_taxes($cart);
            $this->assertSame('-7.50', number_format((float) $library->get_totals($taxes[0])['total'], 2, '.', ''));
            $this->assertSame(-675000, get_lbp_cart_totals($cart, $taxes[1], '90000')['total']);
            $this->assertSame('7.50', number_format((float) $sale_info['amount_due'], 2, '.', ''));
        } finally {
            $library->clear_all();
        }
    }

    /**
     * Full and partial shop receipt returns keep the original rate, while a completed return reprints at its own saved rate.
     */
    #[DataProvider('currentReturnRateProvider')]
    public function testShopReceiptReturnKeepsSourceRateAndReprintKeepsCompletedRate(string $current_rate): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = $current_rate;
        $item_id                                            = $this->createItem('20.000');
        $sale_id                                            = $this->createSale([
            ['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '10.00'],
            ['item_id' => $item_id, 'line' => 2, 'quantity' => '1.000', 'price' => '10.00'],
        ], null, null, COMPLETED, SALE_TYPE_POS, 1_790_000, 89_500.0, [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '20.00',
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]]);

        $library = new Sale_lib();
        $library->set_mode('return');
        $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
        $full_cart = $library->get_cart();
        $this->assertCount(2, $full_cart);
        $this->assertSame([1, 2], array_column($full_cart, 'return_line'));
        $this->assertSame([89_500.0, 89_500.0], array_column($full_cart, 'return_lbp_rate'));
        $this->assertSame(89_500.0, get_lbp_cart_rate($full_cart, $current_rate));
        $this->assertSame(-1_790_000, get_lbp_cart_totals($full_cart, [], $current_rate)['total']);

        $partial_cart = [1 => $full_cart[1]];
        $library->set_cart($partial_cart);
        $partial_line = $library->get_cart()[1];
        $library->edit_item((string) $partial_line['line'], (string) $partial_line['description'], (string) $partial_line['serialnumber'], '-0.500', (string) $partial_line['discount'], (int) $partial_line['discount_type'], (string) $partial_line['price']);
        $this->assertSame(-448_000, get_lbp_cart_totals($library->get_cart(), [], $current_rate)['total']);

        $partial_return_id = $this->saveReturn(
            $library->get_cart(),
            COMPLETED,
            true,
            -448_000,
            89_500.0,
            [[
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => '-5.00',
                'cash_refund'     => '0.00',
                'cash_adjustment' => 0,
            ]],
        );
        $this->dropSalesTempTables();
        $return_info = (new Sale())->get_info($partial_return_id)->getRowArray();
        $this->assertSame('-448000', (string) $return_info['lbp_total']);
        $this->assertSame('89500.0000', (string) $return_info['lbp_exchange_rate']);
        $saved_payment = $this->database->table('sales_payments')->where('sale_id', $partial_return_id)->get()->getRowArray();
        $this->assertSame('-5.00', (string) $saved_payment['payment_amount']);
        $detailed_report = new Detailed_sales();
        $detailed_report->create(['sale_id' => $partial_return_id, 'definition_ids' => []]);
        $detail_report = $detailed_report->getDataBySaleId($partial_return_id);
        $this->assertSame('-448000', (string) $detail_report['lbp_total']);
        $receipt_controller = new SalesController();
        $receipt_controller->initController(service('request'), service('response'), service('logger'));
        $receipt = $this->capture(static fn () => $receipt_controller->getReceipt($partial_return_id));
        $this->assertStringContainsString(format_lbp(-448_000), $receipt);
        $this->assertStringContainsString(to_currency('-5.00'), $receipt);

        $historical_return_cart = [2 => $full_cart[2]];
        unset($historical_return_cart[2]['return_lbp_rate'], $historical_return_cart[2]['return_settlement']);
        $historical_return_id = $this->saveReturn($historical_return_cart, COMPLETED, true, -1_000_000, 100_000.0);
        $reprint              = new Sale_lib();
        $reprint->set_mode('return');
        $reprint->copy_entire_sale($historical_return_id);
        $reprinted_cart = $reprint->get_cart();
        $this->dropSalesTempTables();
        $reprinted_sale = (new Sale())->get_info($historical_return_id)->getRowArray();
        $stored_values  = get_stored_sale_lbp_totals($reprinted_cart, [], $reprinted_sale, $current_rate);

        $this->assertNull(array_values($reprinted_cart)[0]['return_lbp_rate']);
        $this->assertSame(100_000.0, $stored_values['rate']);
        $this->assertSame(-1_000_000, $stored_values['total']);
    }

    public static function currentReturnRateProvider(): array
    {
        return ['today is higher' => ['100000'], 'today is lower' => ['80000']];
    }

    /**
     * A receipt without a saved rate uses today's rate, and restaurant receipt returns keep their previous calculation.
     */
    public function testMissingSourceRateAndRestaurantReturnKeepTheirExistingRateBehavior(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
        $item_id                                            = $this->createItem('20.000');
        $sale_id                                            = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '10.00']]);

        $shop_return = new Sale_lib();
        $shop_return->set_mode('return');
        $this->assertTrue($shop_return->return_entire_sale('POS ' . $sale_id));
        $shop_line = array_values($shop_return->get_cart())[0];
        $this->assertArrayHasKey('return_lbp_rate', $shop_line);
        $this->assertNull($shop_line['return_lbp_rate']);
        $this->assertSame(-1_000_000, get_lbp_cart_totals($shop_return->get_cart(), [], '100000')['total']);

        $this->database->table('sales')->where('sale_id', $sale_id)->update([
            'lbp_total'         => 895_000,
            'lbp_exchange_rate' => 89_500.0,
        ]);
        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $restaurant_return                            = new Sale_lib();
        $restaurant_return->set_mode('return');
        $this->assertTrue($restaurant_return->return_entire_sale('POS ' . $sale_id));
        $restaurant_line = array_values($restaurant_return->get_cart())[0];

        $this->assertNull($restaurant_line['return_lbp_rate']);
        $this->assertSame(-1_000_000, get_lbp_cart_totals($restaurant_return->get_cart(), [], '100000')['total']);
    }

    /**
     * Reopening the same held shop return twice restores the source discount and rate after the setting changes.
     */
    public function testHeldReturnRestoresSourceDiscountAndRateOnRepeatedResume(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
        $item_id                                            = $this->createItem('20.000');
        $sale_id                                            = $this->createSale([[
            'item_id'             => $item_id,
            'line'                => 1,
            'quantity'            => '2.000',
            'price'               => '10.00',
            'sale_discount_share' => '1.00',
        ]], '50000.00', FIXED, COMPLETED, SALE_TYPE_POS, 1_700_000, 89_500.0);
        $library = new Sale_lib();
        $library->set_mode('return');
        $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
        $expected_total = get_lbp_cart_totals($library->get_cart(), [], '100000')['total'];

        for ($round = 1; $round <= 2; $round++) {
            config(OSPOS::class)->settings['lbp_exchange_rate'] = $round === 1 ? '100000' : '110000';
            $details                                            = $library->get_sale_discount_details();
            $held_id                                            = $this->saveReturn($library->get_cart(), SUSPENDED, true, null, null, [], $details['value'], $details['type']);

            $library = new Sale_lib();
            $library->set_mode('return');
            $library->copy_entire_sale($held_id);
            $cart = $library->get_cart();

            $this->assertSame(89_500.0, $cart[1]['return_lbp_rate'], 'Round ' . $round);
            $this->assertSame('50000.00', $library->get_sale_discount_details()['value'], 'Round ' . $round);
            $this->assertSame($expected_total, get_lbp_cart_totals($cart, [], '100000')['total'], 'Round ' . $round);
        }
    }

    /**
     * A previously held mixed return opens with both its receipt and loose lines and can still be completed.
     */
    public function testOldMixedHeldReturnKeepsItsLinesAndCanComplete(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
        $receipt_item                                       = $this->createItem('20.000');
        $loose_item                                         = $this->createItem('20.000');
        $sale_id                                            = $this->createSale([[
            'item_id'             => $receipt_item,
            'line'                => 1,
            'quantity'            => '1.000',
            'price'               => '10.00',
            'sale_discount_share' => '1.00',
        ]], '50000.00', FIXED, COMPLETED, SALE_TYPE_POS, 845_000, 89_500.0);

        $return = new Sale_lib();
        $return->set_mode('return');
        $this->assertTrue($return->return_entire_sale('POS ' . $sale_id));
        $loose_item_id = (string) $loose_item;
        $discount      = '0';
        $this->assertTrue($return->add_item($loose_item_id, $this->location_id, '-1.000', $discount, PERCENT, PRICE_MODE_STANDARD, null, null, '10.00'));
        $held_discount = $return->get_sale_discount_details();
        $held_id       = $this->saveReturn($return->get_cart(), SUSPENDED, true, null, null, [], $held_discount['value'], $held_discount['type']);

        $resumed = new Sale_lib();
        $resumed->set_mode('return');
        $resumed->copy_entire_sale($held_id);
        $cart   = $resumed->get_cart();
        $linked = array_values(array_filter($cart, static fn (array $line): bool => isset($line['return_sale_id'], $line['return_line'])))[0];
        $loose  = array_values(array_filter($cart, static fn (array $line): bool => ! isset($line['return_sale_id'], $line['return_line'])))[0];

        $this->assertCount(2, $cart);
        $this->assertSame(89_500.0, $linked['return_lbp_rate']);
        $this->assertSame(-1.0, (float) $loose['quantity']);
        $this->assertSame(100_000, get_lbp_cart_rate($cart, 100_000));
        $this->assertSame(-1_845_000, get_lbp_cart_totals($cart, [], 100_000)['total']);
        $this->assertSame($held_discount['value'], $resumed->get_sale_discount_details()['value']);

        $completed_discount = $resumed->get_sale_discount_details();
        $completed_id       = $this->saveReturn($cart, COMPLETED, true, get_lbp_cart_totals($cart, [], 100_000)['total'], 100_000.0, [], $completed_discount['value'], $completed_discount['type']);
        $completed_sale     = (new Sale())->get_info($completed_id)->getRowArray();
        $saved_lines        = $this->database->table('sales_items')->where('sale_id', $completed_id)->get()->getResultArray();

        $this->assertCount(2, $saved_lines);
        $this->assertSame('100000.0000', (string) $completed_sale['lbp_exchange_rate']);
        $this->assertSame(COMPLETED, $this->saleStatus($completed_id));
    }

    /**
     * A held return shows the same refund when it is opened again, and only the receipt's line carries the receipt's discount.
     */
    #[DataProvider('tillLayoutProvider')]
    public function testHeldReturnKeepsItsRefundWhenALineHasNoReceipt(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;

        $receipt_item = $this->createItem('20.000');
        $loose_item   = $this->createItem('20.000');
        $sale_id      = $this->createSale([[
            'item_id'             => $receipt_item,
            'line'                => 1,
            'quantity'            => '1.000',
            'price'               => '10.00',
            'sale_discount_share' => '1.00',
        ]], '10.00', PERCENT);
        $library = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);

        try {
            $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
            $loose_item_id = (string) $loose_item;
            $discount      = '0.0';
            $this->assertTrue($library->add_item($loose_item_id, $this->location_id, '-1', $discount, PERCENT, PRICE_MODE_STANDARD, null, null, '10.00'));
            $before = $this->returnTotals($library);
            $this->assertSame(['-19.00', -1710000], $before);

            for ($round = 1; $round <= 2; $round++) {
                $cart    = $library->get_cart();
                $details = $library->get_sale_discount_details();
                $status  = (string) SUSPENDED;
                $taxes   = [[], []];
                $held_id = (new Sale())->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, $this->employee_id, 'Held mixed return', null, null, null, SALE_TYPE_RETURN, [], null, $taxes, null, null, $details['value'], $details['type']);
                $this->assertGreaterThan(0, $held_id);
                $this->sale_ids[] = $held_id;
                $library->clear_all();
                $library->copy_entire_sale($held_id);
                $library->set_mode('return');

                $this->assertSame($before, $this->returnTotals($library), 'Round ' . $round);
                $this->assertSame([true, false], array_map(static fn (array $line): bool => $line['sale_discount_frozen'], array_values($library->get_cart())));
            }
        } finally {
            $library->clear_all();
        }
    }

    /**
     * Provides both till layouts.
     */
    public static function tillLayoutProvider(): array
    {
        return ['shop' => ['shop'], 'restaurant' => ['restaurant']];
    }

    /**
     * Returns the refund of the open cart in dollars and, at 90,000 LL per dollar, in pounds.
     */
    private function returnTotals(Sale_lib $library): array
    {
        $cart  = $library->get_cart();
        $taxes = (new Tax_lib())->get_taxes($cart);

        return [
            number_format((float) $library->get_totals($taxes[0])['total'], 2, '.', ''),
            get_lbp_cart_totals($cart, $taxes[1], '90000')['total'],
        ];
    }

    /**
     * Completing a shop return by receipt at the till saves the pounds and the rate of the sale, with the same dollars.
     */
    public function testCompletingAReceiptReturnSavesThePoundsAndRateOfTheSale(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
        $item_id                                            = $this->createItem('20.000');
        $sale_id                                            = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '10.00']], null, null, COMPLETED, SALE_TYPE_POS, 895_000, 89_500.0);
        $library                                            = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);
        $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));
        $library->add_payment(lang('Sales.cash'), '-10.00');

        $controller = new SalesController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $receipt = $this->capture(static fn () => $controller->postComplete());

        $line = $this->database->table('sales_items')->where('return_sale_id', $sale_id)->get()->getRow();
        $this->assertNotNull($line);
        $this->sale_ids[] = (int) $line->sale_id;
        $saved            = $this->database->table('sales')->where('sale_id', $line->sale_id)->get()->getRow();
        $payment          = $this->database->table('sales_payments')->where('sale_id', $line->sale_id)->get()->getRow();
        $this->assertSame('-895000', (string) $saved->lbp_total);
        $this->assertSame('89500.0000', (string) $saved->lbp_exchange_rate);
        $this->assertSame('-10.00', (string) $payment->payment_amount);
        $this->assertStringContainsString(format_lbp(-895_000), $receipt);
        $this->assertStringContainsString(format_lbp(89_500), $receipt);
        $this->assertStringNotContainsString(format_lbp(-1_000_000), $receipt);
    }

    /**
     * An old shop sale with the same item sold and returned keeps both lines when it is opened or printed again.
     */
    public function testOldSaleWithTheSameItemSoldAndReturnedKeepsBothLines(): void
    {
        $item_id = $this->createItem('20.000');

        foreach ([SUSPENDED, COMPLETED] as $status) {
            $sale_id = $this->createSale([
                ['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '10.00'],
                ['item_id' => $item_id, 'line' => 2, 'quantity' => '-1.000', 'price' => '10.00'],
            ], null, null, $status);
            $library = new Sale_lib();
            $library->copy_entire_sale($sale_id);

            $this->assertSame([1.0, -1.0], array_map('floatval', array_column(array_values($library->get_cart()), 'quantity')));

            $scanned_id = (string) $item_id;
            $discount   = '0.00';
            $this->assertTrue($library->add_item($scanned_id, $this->location_id, '1', $discount, PERCENT, PRICE_MODE_STANDARD, null, null, '10.00'));
            $quantities = array_map('floatval', array_column($library->get_cart(), 'quantity'));
            $this->assertSame([2.0, -1.0], [array_sum(array_filter($quantities, static fn (float $quantity): bool => $quantity > 0)), array_sum(array_filter($quantities, static fn (float $quantity): bool => $quantity < 0))]);
            $library->clear_all();
        }
    }

    public function testConcurrentReturnsHaveOneWinner(): void
    {
        $item_id = $this->createItem('10.000');
        $sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
        $line    = $this->workerLine($item_id, '-1.000', $sale_id, 1);
        $results = $this->runParallelWorkers([
            $this->returnTask($line),
            $this->returnTask($line),
        ]);
        $successes = array_values(array_filter($results, static fn (array $result): bool => ($result['result'] ?? 0) > 0));
        $failures  = array_values(array_filter($results, static fn (array $result): bool => ($result['result'] ?? 0) === Sale::RETURN_LINK_INVALID));

        $this->assertCount(1, $successes, json_encode($results));
        $this->assertCount(1, $failures, json_encode($results));
        $this->sale_ids[] = (int) $successes[0]['result'];
        $this->assertSame('10.000', $this->quantity($item_id));
        $this->assertSame(1, $this->database->table('sales_items')->where('return_sale_id', $sale_id)->join('sales', 'sales.sale_id = sales_items.sale_id')->where('sales.sale_status', COMPLETED)->countAllResults());
    }

    /**
     * Keeps the receipt lock and one-winner limit when two registers return the same saved box line at once.
     */
    public function testConcurrentBoxReturnsHaveOneWinner(): void
    {
        $item_id = $this->createItem('20.000');
        $barcode = 'return-box-race-' . bin2hex(random_bytes(4));
        $box     = new Item_box();
        $this->assertNull($box->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '0',
            'price'        => '2700000',
            'offer_number' => $barcode,
        ]], 90000));
        $box_row = $box->get_by_number($barcode);
        $this->assertNotNull($box_row);
        $line = $this->saleLine($item_id, 1, '12.000', '5.00') + [
            'offer_id'       => (int) $box_row['offer_id'],
            'offer_quantity' => '6',
            'offer_discount' => '30.00',
            'box_kind'       => 'olba',
        ];
        $sale_status = (string) COMPLETED;
        $sale_lines  = [$line];
        $sale_taxes  = [[], []];
        $sale_id     = (new Sale())->save_value(NEW_ENTRY, $sale_status, $sale_lines, NEW_ENTRY, $this->employee_id, 'Concurrent box sale', null, null, null, SALE_TYPE_POS, [], null, $sale_taxes);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        $return_line = $this->workerLine($item_id, '-12.000', $sale_id, 1) + [
            'offer_id'       => (int) $box_row['offer_id'],
            'offer_quantity' => '6',
            'offer_discount' => '-30.00',
            'box_kind'       => 'olba',
        ];
        $results   = $this->runParallelWorkers([$this->returnTask($return_line), $this->returnTask($return_line)]);
        $successes = array_values(array_filter($results, static fn (array $result): bool => ($result['result'] ?? 0) > 0));
        $failures  = array_values(array_filter($results, static fn (array $result): bool => ($result['result'] ?? 0) === Sale::RETURN_LINK_INVALID));

        $this->assertCount(1, $successes, json_encode($results));
        $this->assertCount(1, $failures, json_encode($results));
        $this->sale_ids[] = (int) $successes[0]['result'];
        $this->assertSame('20.000', $this->quantity($item_id));
        $this->assertSame(1, $this->database->table('sales_items')->where('return_sale_id', $sale_id)->join('sales', 'sales.sale_id = sales_items.sale_id')->where('sales.sale_status', COMPLETED)->countAllResults());
    }

    public function testConcurrentReturnAndReceiptDeleteHaveOneWinner(): void
    {
        $item_id = $this->createItem('10.000');
        $sale_id = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
        $results = $this->runParallelWorkers([
            $this->returnTask($this->workerLine($item_id, '-1.000', $sale_id, 1)),
            array_merge($this->workerTask('delete_sale', []), ['sale_id' => $sale_id]),
        ]);
        $return_result  = $results[0]['result'] ?? 0;
        $delete_success = $results[1]['success'] ?? false;

        $this->assertNotSame($return_result > 0, $delete_success, json_encode($results));
        if ($return_result > 0) {
            $this->sale_ids[] = (int) $return_result;
            $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
        } else {
            $this->assertSame(Sale::RETURN_LINK_INVALID, $return_result);
            $this->assertSame(CANCELED, $this->saleStatus($sale_id));
        }
        $this->assertSame('10.000', $this->quantity($item_id));
    }

    public function testMigrationIsIdempotentAndRollbackLeavesExistingSaleTotalsUntouched(): void
    {
        $sales_before = $this->database->query(
            'SELECT `sale_id`, SUM(`quantity_purchased` * `item_unit_price`) AS `line_total` FROM `' . $this->database->prefixTable('sales_items') . '` GROUP BY `sale_id` ORDER BY `sale_id`',
        )->getResultArray();
        $migration = $this->migration();
        // Start from before the update, so employees added later without the box do not matter.
        $migration->down();
        $this->database->resetDataCache();
        $migration->up();
        $migration->up();
        $this->assertTrue($this->database->fieldExists('return_sale_id', 'sales_items'));
        $sales_person_ids = array_map('intval', array_column(
            $this->database->table('grants')->select('person_id')->where('permission_id', 'sales')->get()->getResultArray(),
            'person_id',
        ));

        foreach ($sales_person_ids as $person_id) {
            $this->assertSame(1, $this->database->table('grants')
                ->where('permission_id', 'sales_return_no_receipt')
                ->where('person_id', $person_id)
                ->countAllResults());
        }
        $this->assertTrue($this->database->fieldExists('return_line', 'sales_items'));
        $table = $this->database->prefixTable('sales_items');
        $this->assertGreaterThan(0, $this->database->query('SHOW INDEX FROM `' . $table . '` WHERE `Key_name` = ?', ['return_sale_line'])->getNumRows());
        $migration->down();
        $this->database->resetDataCache();
        $this->assertFalse($this->database->fieldExists('return_sale_id', 'sales_items'));
        $this->assertFalse($this->database->fieldExists('return_line', 'sales_items'));
        $this->assertSame($sales_before, $this->database->query(
            'SELECT `sale_id`, SUM(`quantity_purchased` * `item_unit_price`) AS `line_total` FROM `' . $this->database->prefixTable('sales_items') . '` GROUP BY `sale_id` ORDER BY `sale_id`',
        )->getResultArray());
        $migration->up();
        $migration->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('return_sale_id', 'sales_items'));
        $this->assertSame($sales_before, $this->database->query(
            'SELECT `sale_id`, SUM(`quantity_purchased` * `item_unit_price`) AS `line_total` FROM `' . $this->database->prefixTable('sales_items') . '` GROUP BY `sale_id` ORDER BY `sale_id`',
        )->getResultArray());
    }

    public function testNewSalesEmployeeNeedsTheNoReceiptBoxTicked(): void
    {
        $person_data = [
            'first_name'   => 'New',
            'last_name'    => 'Return Cashier',
            'gender'       => null,
            'phone_number' => '',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ];
        $employee_data = [
            'username'      => 'return-cashier-' . bin2hex(random_bytes(4)),
            'password'      => password_hash('temporary-password', PASSWORD_DEFAULT),
            'hash_version'  => 2,
            'language'      => 'english',
            'language_code' => 'en',
        ];
        $grants = [['permission_id' => 'sales']];
        $this->assertTrue((new Employee())->save_employee($person_data, $employee_data, $grants));
        $person_id                  = (int) $employee_data['person_id'];
        $this->fixture_person_ids[] = $person_id;
        $employee                   = new Employee();
        $this->assertTrue($employee->has_grant('sales', $person_id));
        $this->assertFalse($employee->has_grant('sales_return_no_receipt', $person_id));

        $this->database->table('grants')->insert([
            'permission_id' => 'sales_return_no_receipt',
            'person_id'     => $person_id,
            'menu_group'    => '--',
        ]);
        $this->assertTrue($employee->has_grant('sales_return_no_receipt', $person_id));
    }

    public function testNormalSaleKeepsItsPriceDiscountTotalAndStockChange(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $item_id                                      = $this->createItem('10.000');
            $sale_id                                      = $this->createSale([['item_id' => $item_id, 'line' => 1, 'quantity' => '1.000', 'price' => '5.00']]);
            $item                                         = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRowArray();
            $this->assertSame('1.000', (string) $item['quantity_purchased']);
            $this->assertSame('5.00', (string) $item['item_unit_price']);
            $this->assertSame('0.00', (string) $item['discount']);
            $this->assertNull($item['return_sale_id']);
            $this->assertNull($item['return_line']);
            $this->assertSame('5.00', number_format((float) (new Sale())->get_info($sale_id)->getRow()->amount_due, 2, '.', ''));
            $this->assertSame('9.000', $this->quantity($item_id));
        }
    }

    public function testLinkedReturnsKeepOriginalPerLineTvaThroughPreviewSaveReceiptAndReport(): void
    {
        $test_days = [true => '2032-12-14', false => '2032-12-15'];

        $saved_tax_included = config(OSPOS::class)->settings['tax_included'];

        foreach ([true, false] as $tax_included) {
            $layouts                                       = $tax_included ? ['shop', 'restaurant'] : ['restaurant', 'shop'];
            config(OSPOS::class)->settings['tax_included'] = $tax_included;

            $item_eleven = $this->createTaxedItem('11.0000');
            $item_five   = $this->createTaxedItem('5.0000');
            $item_exempt = $this->createItem('20.000');
            $this->database->table('items')->where('item_id', $item_eleven)->update(['name' => 'Return TVA eleven fixture']);
            $this->database->table('items')->where('item_id', $item_five)->update(['name' => 'Return TVA five fixture']);

            $prices = $tax_included
                ? ['eleven' => '1.11', 'five' => '2.10']
                : ['eleven' => '1.00', 'five' => '2.00'];
            $cart = [
                1 => $this->saleLine($item_eleven, 1, '2.000', $prices['eleven']),
                2 => $this->saleLine($item_five, 2, '1.000', $prices['five']),
                3 => $this->saleLine($item_exempt, 3, '1.000', '3.00'),
            ];

            foreach ($cart as &$line) {
                $line['stock_type']       = HAS_STOCK;
                $line['discounted_total'] = bcmul($line['quantity'], $line['price'], 2);
            }
            unset($line);

            $sale_library = new Sale_lib();
            $sale_library->set_cart($cart);
            $tax_lib     = new Tax_lib();
            $tax_details = $tax_lib->get_taxes($cart);
            $sale_totals = $sale_library->get_totals($tax_details[0]);
            $sale_lbp    = get_lbp_cart_totals($cart, $tax_details[1], '90000')['total'];

            $this->assertSame('7.32', number_format((float) $sale_totals['total'], 2, '.', ''));
            $this->assertSame(659000, $sale_lbp);

            $payments = [[
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => '7.32',
                'cash_refund'     => '0.00',
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
            ]];
            $sale_status = (string) COMPLETED;
            $sale_id     = (new Sale())->save_value(
                NEW_ENTRY,
                $sale_status,
                $cart,
                NEW_ENTRY,
                $this->employee_id,
                'Linked TVA return lifecycle test',
                null,
                null,
                null,
                SALE_TYPE_POS,
                $payments,
                null,
                $tax_details,
                $sale_lbp,
                90000.0,
            );
            $this->assertGreaterThan(0, $sale_id);
            $this->sale_ids[] = $sale_id;
            $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $test_days[$tax_included] . ' 10:00:00']);

            $source_tax_rows = $this->database->table('sales_items_taxes')->where('sale_id', $sale_id)->orderBy('line', 'asc')->get()->getResultArray();
            $this->assertSame(['11.0000', '5.0000', '0.0000'], array_column($source_tax_rows, 'percent'));
            $this->assertSame([
                $tax_included ? Tax_lib::TAX_TYPE_INCLUDED : Tax_lib::TAX_TYPE_EXCLUDED,
                $tax_included ? Tax_lib::TAX_TYPE_INCLUDED : Tax_lib::TAX_TYPE_EXCLUDED,
                $tax_included ? Tax_lib::TAX_TYPE_INCLUDED : Tax_lib::TAX_TYPE_EXCLUDED,
            ], array_column($source_tax_rows, 'tax_type'));

            $this->database->table('items_taxes')->where('item_id', $item_eleven)->update(['percent' => '25.0000']);
            $this->database->table('items_taxes')->where('item_id', $item_five)->update(['percent' => '18.0000']);

            config(OSPOS::class)->settings['tax_included'] = ! $tax_included;
            config(OSPOS::class)->settings['till_layout']  = $layouts[0];
            $return_library                                = new Sale_lib();
            $return_library->set_mode('return');
            $return_library->set_sale_type(SALE_TYPE_RETURN);
            $this->assertTrue($return_library->return_entire_sale('POS ' . $sale_id));
            $full_cart   = $return_library->get_cart();
            $full_taxes  = (new Tax_lib())->get_taxes($full_cart);
            $full_totals = $return_library->get_totals($full_taxes[0]);
            $this->assertSame('-7.32', number_format((float) $full_totals['total'], 2, '.', ''));
            $this->assertSame(['11.0000', '5.0000', '0.0000'], array_column($full_taxes[1], 'percent'));

            $partial_cart                        = [1 => $full_cart[1]];
            $partial_cart[1]['quantity']         = '-1.000';
            $partial_cart[1]['discounted_total'] = bcmul($partial_cart[1]['quantity'], $partial_cart[1]['price'], 2);
            $return_library->set_cart($partial_cart);
            $partial_cart  = $return_library->get_cart();
            $partial_taxes = (new Tax_lib())->get_taxes($partial_cart);
            $partial_total = $return_library->get_totals($partial_taxes[0])['total'];
            $partial_lbp   = get_lbp_cart_totals($partial_cart, $partial_taxes[1], '90000')['total'];
            $this->assertSame('-1.11', number_format((float) $partial_total, 2, '.', ''));
            $this->assertSame(-100000, $partial_lbp);

            $partial_id = $this->saveLinkedTvaReturn($partial_cart, $partial_taxes, $partial_lbp, '1.11');
            $this->database->table('sales')->where('sale_id', $partial_id)->update(['sale_time' => $test_days[$tax_included] . ' 11:00:00']);
            $return_library->clear_all();

            $this->dropSalesTempTables();
            $partial_info = (new Sale())->get_info($partial_id)->getRowArray();
            $this->assertSame('-1.11', number_format((float) $partial_info['amount_due'], 2, '.', ''));
            $this->assertSame('-100000', (string) $partial_info['lbp_total']);

            config(OSPOS::class)->settings['till_layout'] = $layouts[1];
            $remaining_library                            = new Sale_lib();
            $remaining_library->set_mode('return');
            $remaining_library->set_sale_type(SALE_TYPE_RETURN);
            $this->assertTrue($remaining_library->return_entire_sale('POS ' . $sale_id));
            $remaining_cart  = $remaining_library->get_cart();
            $remaining_taxes = (new Tax_lib())->get_taxes($remaining_cart);
            $remaining_total = $remaining_library->get_totals($remaining_taxes[0])['total'];
            $remaining_lbp   = get_lbp_cart_totals($remaining_cart, $remaining_taxes[1], '90000')['total'];
            $this->assertSame('-6.21', number_format((float) $remaining_total, 2, '.', ''));
            $this->assertSame(-559000, $remaining_lbp);
            $this->assertSame(['11.0000', '5.0000', '0.0000'], array_column($remaining_taxes[1], 'percent'));

            $remaining_id = $this->saveLinkedTvaReturn($remaining_cart, $remaining_taxes, $remaining_lbp, '6.21');
            $this->database->table('sales')->where('sale_id', $remaining_id)->update(['sale_time' => $test_days[$tax_included] . ' 12:00:00']);
            $remaining_library->clear_all();
            $this->sale_ids[] = $partial_id;
            $this->sale_ids[] = $remaining_id;

            $this->dropSalesTempTables();
            $remaining_info = (new Sale())->get_info($remaining_id)->getRowArray();
            $this->assertSame('-6.21', number_format((float) $remaining_info['amount_due'], 2, '.', ''));
            $this->assertSame('-559000', (string) $remaining_info['lbp_total']);
            $this->assertSame('20.000', $this->quantity($item_eleven));
            $this->assertSame('20.000', $this->quantity($item_five));
            $this->assertSame('20.000', $this->quantity($item_exempt));

            $receipt_controller = new SalesController();
            $receipt_controller->initController(service('request'), service('response'), service('logger'));
            $receipt = $this->capture(static fn () => $receipt_controller->getReceipt($partial_id));
            $this->assertStringContainsString('Return TVA eleven fixture', $receipt);
            $this->assertStringContainsString(format_lbp(-100000), $receipt);

            $tax_rows = (new Summary_taxes())->getData([
                'start_date'  => $test_days[$tax_included],
                'end_date'    => $test_days[$tax_included],
                'sale_type'   => 'complete',
                'location_id' => 'all',
            ]);
            $taxes_by_percent = [];

            foreach ($tax_rows as $tax_row) {
                $taxes_by_percent[(int) $tax_row['percent']] = (float) $tax_row['tax'];
            }
            ksort($taxes_by_percent);
            $this->assertSame([0 => 0.0, 5 => 0.0, 11 => 0.0], $taxes_by_percent);

            $report_inputs = [
                'start_date'  => $test_days[$tax_included],
                'end_date'    => $test_days[$tax_included],
                'sale_type'   => 'complete',
                'location_id' => 'all',
            ];
            $this->dropSalesTempTables();
            $sales_rows = (new Summary_sales())->getData($report_inputs);
            $this->assertSame(0.0, round(array_sum(array_column($sales_rows, 'total')), 2));
            $return_sales_rows = (new Summary_sales())->getData(array_merge($report_inputs, ['sale_type' => 'returns']));
            $this->assertSame(-7.32, round(array_sum(array_column($return_sales_rows, 'total')), 2));
            $this->assertSame(-0.32, round(array_sum(array_column($return_sales_rows, 'tax')), 2));

            $return_tax_rows = (new Summary_taxes())->getData(array_merge($report_inputs, ['sale_type' => 'returns']));
            $this->assertSame(-7.32, round(array_sum(array_column($return_tax_rows, 'total')), 2));
        }

        config(OSPOS::class)->settings['tax_included'] = $saved_tax_included;
    }

    private function createTaxedItem(string $percent): int
    {
        $item_id = $this->createItem('20.000');
        $this->database->table('items')->where('item_id', $item_id)->update(['taxable' => 1, 'tax_exemption_reason' => null]);
        $taxes = [['name' => 'TVA', 'percent' => $percent]];
        $this->assertTrue((new Item_taxes())->save_value($taxes, $item_id));

        return $item_id;
    }

    private function saveLinkedTvaReturn(array $cart, array $taxes, int $lbp_total, string $refund): int
    {
        $sale_status = (string) COMPLETED;
        $payments    = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '0.00',
            'cash_refund'     => $refund,
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]];
        $sale_id = (new Sale())->save_value(
            NEW_ENTRY,
            $sale_status,
            $cart,
            NEW_ENTRY,
            $this->employee_id,
            'Linked TVA return lifecycle test',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            $payments,
            null,
            $taxes,
            $lbp_total,
            90000.0,
        );
        $this->assertGreaterThan(0, $sale_id);

        return $sale_id;
    }

    private function dropSalesTempTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    private function capture(callable $action): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            $action();

            return ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    private function migration(): Migration_return_link
    {
        return new Migration_return_link(Database::forge('tests'));
    }

    private function createItem(string $quantity): int
    {
        $item_data = [
            'name'                  => 'Return link fixture',
            'category'              => 'Return link',
            'supplier_id'           => null,
            'item_number'           => 'return-link-' . bin2hex(random_bytes(5)),
            'description'           => 'Receipt return link test',
            'cost_price'            => '1.00',
            'unit_price'            => '5.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create a return-link test item.');
        }

        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;
        $this->database->table('item_quantities')->insert([
            'item_id'     => $item_id,
            'location_id' => $this->location_id,
            'quantity'    => $quantity,
        ]);
        (new Inventory())->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_items'     => $item_id,
            'trans_user'      => $this->employee_id,
            'trans_location'  => $this->location_id,
            'trans_comment'   => 'Return link test starting stock',
            'trans_inventory' => $quantity,
        ], false);

        return $item_id;
    }

    private function createSale(array $lines, ?string $sale_discount = null, ?int $sale_discount_type = null, int $status = COMPLETED, int $sale_type = SALE_TYPE_POS, ?int $lbp_total = null, ?float $lbp_rate = null, array $payments = []): int
    {
        $items = [];

        foreach ($lines as $index => $line) {
            $items[] = $this->saleLine(
                (int) $line['item_id'],
                (int) ($line['line'] ?? $index + 1),
                (string) $line['quantity'],
                (string) $line['price'],
                (string) ($line['discount'] ?? '0.00'),
                (int) ($line['discount_type'] ?? PERCENT),
                (string) ($line['sale_discount_share'] ?? '0.00'),
            );
        }
        $sale_status = (string) $status;
        $taxes       = [[], []];
        $sale_id     = (new Sale())->save_value(NEW_ENTRY, $sale_status, $items, NEW_ENTRY, $this->employee_id, 'Return link original sale', null, null, null, $sale_type, $payments, null, $taxes, $lbp_total, $lbp_rate, $sale_discount, $sale_discount_type);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }

    private function saleLine(int $item_id, int $line, string $quantity, string $price, string $discount = '0.00', int $discount_type = PERCENT, string $share = '0.00'): array
    {
        return [
            'item_id'             => $item_id,
            'line'                => $line,
            'description'         => '',
            'serialnumber'        => '',
            'quantity'            => $quantity,
            'discount'            => $discount,
            'discount_type'       => $discount_type,
            'sale_discount_share' => $share,
            'cost_price'          => '1.00',
            'price'               => $price,
            'item_location'       => $this->location_id,
            'print_option'        => PRINT_YES,
        ];
    }

    private function linkedLine(int $item_id, int $sale_id, int $original_line, string $quantity, string $price = '5.00', string $discount = '0.00', int $discount_type = PERCENT, int $cart_line = 1): array
    {
        return $this->saleLine($item_id, $cart_line, $quantity, $price, $discount, $discount_type) + [
            'return_sale_id'                  => $sale_id,
            'return_line'                     => $original_line,
            'return_quantity_limit'           => bcsub((new Sale())->get_returnable_line_quantity($sale_id, $original_line) ?? '0', '0', 8),
            'sale_discount_frozen'            => true,
            'sale_discount_original_quantity' => '2.000',
            'sale_discount_original_share'    => '0.00',
        ];
    }

    private function saveReturn(array $items, int $status = COMPLETED, bool $track = true, ?int $lbp_total = null, ?float $lbp_rate = null, array $payments = [], ?string $sale_discount = null, ?int $sale_discount_type = null): int
    {
        $sale_status = (string) $status;
        $taxes       = [[], []];
        $result      = (new Sale())->save_value(NEW_ENTRY, $sale_status, $items, NEW_ENTRY, $this->employee_id, 'Return link return', null, null, null, SALE_TYPE_RETURN, $payments, null, $taxes, $lbp_total, $lbp_rate, $sale_discount, $sale_discount_type);
        if ($track && $result > 0) {
            $this->sale_ids[] = $result;
        }

        return $result;
    }

    private function workerLine(int $item_id, string $quantity, int $sale_id, int $return_line): array
    {
        return [
            'item_id'        => $item_id,
            'line'           => 1,
            'quantity'       => $quantity,
            'price'          => '5.00',
            'cost_price'     => '1.00',
            'location_id'    => $this->location_id,
            'return_sale_id' => $sale_id,
            'return_line'    => $return_line,
        ];
    }

    private function returnTask(array $line): array
    {
        $task                = $this->workerTask('sale', [$line]);
        $task['sale_status'] = COMPLETED;
        $task['sale_type']   = SALE_TYPE_RETURN;

        return $task;
    }

    /**
     * Creates a database worker request with its shared test settings and lines.
     */
    private function workerTask(string $operation, array $lines): array
    {
        return [
            'operation'         => $operation,
            'lines'             => $lines,
            'employee_id'       => $this->employee_id,
            'lbp_exchange_rate' => '0',
            'quantity_decimals' => 3,
            'till_layout'       => 'shop',
            'location_id'       => $this->location_id,
        ];
    }

    private function runParallelWorkers(array $tasks): array
    {
        $launch_lock = 'ospos_return_go_' . bin2hex(random_bytes(8));
        $ready_locks = [];
        $processes   = [];
        $this->assertSame(1, (int) $this->database->query('SELECT GET_LOCK(?, 0) AS acquired', [$launch_lock])->getRow()->acquired);

        foreach ($tasks as $index => $task) {
            $ready_locks[$index] = $launch_lock . '_r' . $index;
            $task['launch_lock'] = $launch_lock;
            $task['ready_lock']  = $ready_locks[$index];
            $command             = [PHP_BINARY, TESTPATH . '_support/StockSafetyWorker.php', base64_encode(json_encode($task, JSON_THROW_ON_ERROR))];
            $pipes               = [];
            $process             = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOTPATH);
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start a return-link worker process.');
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $processes[$index] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        }

        $deadline = microtime(true) + 20;

        do {
            $ready_count = 0;

            foreach ($ready_locks as $ready_lock) {
                $owner = $this->database->query('SELECT IS_USED_LOCK(?) AS owner', [$ready_lock])->getRow()->owner;
                $ready_count += $owner === null ? 0 : 1;
            }
            if ($ready_count === count($tasks)) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        $this->assertSame(count($tasks), $ready_count, 'Every return-link worker must reach the launch barrier.');
        $this->database->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);

        $deadline = microtime(true) + 45;
        $running  = array_fill_keys(array_keys($processes), true);

        while ($running !== [] && microtime(true) < $deadline) {
            foreach (array_keys($running) as $index) {
                $entry = &$processes[$index];
                $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                $status = proc_get_status($entry['process']);
                if (! $status['running']) {
                    $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                    $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                    fclose($entry['pipes'][1]);
                    fclose($entry['pipes'][2]);
                    proc_close($entry['process']);
                    unset($running[$index]);
                }
                unset($entry);
            }
            usleep(10_000);
        }
        $this->assertSame([], $running, 'Return-link worker processes must finish before the timeout.');

        $results = [];

        foreach ($processes as $entry) {
            preg_match('/RESULT:(\{[^\n]*\})/', $entry['stdout'], $match);
            $results[] = isset($match[1]) ? json_decode($match[1], true) : ['error' => $entry['stderr'] . $entry['stdout']];
        }

        return $results;
    }

    private function saleStatus(int $sale_id): int
    {
        return (int) $this->database->table('sales')->select('sale_status')->where('sale_id', $sale_id)->get()->getRow()->sale_status;
    }

    private function quantity(int $item_id): string
    {
        $quantity = $this->database->table('item_quantities')->select('quantity')->where('item_id', $item_id)->where('location_id', $this->location_id)->get()->getRow()->quantity;

        return number_format((float) $quantity, 3, '.', '');
    }
}
