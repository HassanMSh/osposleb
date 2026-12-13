<?php

namespace Tests;

use App\Database\Migrations\Migration_item_offers;
use App\Libraries\Sale_lib;
use App\Libraries\Sale_line;
use App\Libraries\Tax_lib;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Item_offer;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_discounts;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_sales_taxes;
use App\Models\Reports\Summary_taxes;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212050000_item_offers.php';

/** @internal */
final class ItemOfferTest extends CIUnitTestCase
{
    private array $saved_settings        = [];
    private ?Sale_lib $sale_lib          = null;
    private ?BaseConnection $database    = null;
    private ?Item_offer $offer_model     = null;
    private string $offer_barcode_prefix = '';
    private array $test_barcodes         = [];
    private array $test_item_ids         = [];
    private array $test_sale_ids         = [];
    private int $saved_bcscale           = 0;

    protected function setUp(): void
    {
        parent::setUp();
        helper('currency');

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->migration()->up();
        $this->offer_model          = model(Item_offer::class);
        $this->offer_barcode_prefix = 'OfferTest_' . bin2hex(random_bytes(5)) . '_';
        $this->saved_bcscale        = bcscale();
        bcscale(8);
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'currency_decimals'   => 2,
            'quantity_decimals'   => 3,
            'lbp_exchange_rate'   => '89500',
            'till_layout'         => 'shop',
            'date_or_time_format' => '',
        ]);
        $this->sale_lib = new Sale_lib();
        $this->sale_lib->empty_cart();
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->test_barcodes !== [] && $this->database->tableExists('item_offers')) {
            $this->database->table('item_offers')->whereIn('offer_number', $this->test_barcodes)->delete();
        }
        if ($this->database !== null && $this->test_item_ids !== []) {
            foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                if ($this->test_sale_ids !== []) {
                    $this->database->table($table)->whereIn('sale_id', $this->test_sale_ids)->delete();
                }
            }
            $this->database->table('inventory')->whereIn('trans_items', $this->test_item_ids)->delete();
            $this->database->table('item_quantities')->whereIn('item_id', $this->test_item_ids)->delete();
            $this->database->table('items_taxes')->whereIn('item_id', $this->test_item_ids)->delete();
            $this->database->table('items')->whereIn('item_id', $this->test_item_ids)->delete();
        }
        if ($this->database !== null) {
            foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
            }
        }
        if ($this->sale_lib !== null) {
            $this->sale_lib->empty_cart();
        }
        config(OSPOS::class)->settings = $this->saved_settings;
        bcscale($this->saved_bcscale);
        parent::tearDown();
    }

    public function testOfferAmountAndCashierDiscountUseWholeOffers(): void
    {
        $line                   = $this->offerLine('3.000', '0.45', '3.000', '1.12');
        $line['offer_discount'] = $this->sale_lib->calculate_offer_discount('3.000', '0.45', '3.000', '1.12');

        $this->assertSame('0.23', $line['offer_discount']);
        $this->assertSame(0, bccomp('1.12', $this->sale_lib->get_cart_item_total($line), 2));

        $line['discount']      = '10';
        $line['discount_type'] = PERCENT;
        $this->assertSame('0.11', $this->sale_lib->get_cart_item_discount($line));
        $this->assertSame(0, bccomp('1.01', $this->sale_lib->get_cart_item_total($line, true), 2));

        $line                   = $this->offerLine('6.000', '0.45', '3.000', '1.12');
        $line['offer_discount'] = $this->sale_lib->calculate_offer_discount('6.000', '0.45', '3.000', '1.12');
        $line['discount']       = '0.10';
        $line['discount_type']  = FIXED;
        $this->assertSame('0.2', $this->sale_lib->get_cart_item_discount($line));
        $this->assertSame(0, bccomp('2.04', $this->sale_lib->get_cart_item_total($line, true), 2));
    }

    public function testDearerOfferHasNegativeSavingAndPoundTotalsRoundPerOffer(): void
    {
        $line                     = $this->offerLine('6.000', '0.45', '3.000', '1.50');
        $line['offer_discount']   = $this->sale_lib->calculate_offer_discount('6.000', '0.45', '3.000', '1.50');
        $line['total']            = $this->sale_lib->get_cart_item_total($line);
        $line['discounted_total'] = $this->sale_lib->get_cart_item_total($line, true);

        $this->assertSame('-0.30', $line['offer_discount']);
        $this->assertSame(0, bccomp('3.00', $line['total'], 2));
        $this->assertSame(134000, get_lbp_cart_totals([1 => $line], [], '89500')['lines'][1]['price_unit_lbp']);
        $this->assertSame(268000, get_lbp_cart_totals([1 => $line], [], '89500')['total']);

        $line                     = $this->offerLine('6.000', '0.45', '3.000', '1.12');
        $line['offer_discount']   = $this->sale_lib->calculate_offer_discount('6.000', '0.45', '3.000', '1.12');
        $line['total']            = $this->sale_lib->get_cart_item_total($line);
        $line['discounted_total'] = $this->sale_lib->get_cart_item_total($line, true);
        $this->assertSame(100000, get_lbp_cart_totals([1 => $line], [], '89500')['lines'][1]['price_unit_lbp']);
        $this->assertSame(200000, get_lbp_cart_totals([1 => $line], [], '89500')['total']);
        $this->assertSame(112000, get_lbp_cart_totals([1 => $line], [], '100000')['lines'][1]['price_unit_lbp']);
        $this->assertSame(224000, get_lbp_cart_totals([1 => $line], [], '100000')['total']);
    }

    public function testOfferPlusSinglesTaxesAndBothDiscountsUseTheOfferPrice(): void
    {
        $offer_line                     = $this->offerLine('3.000', '0.45', '3.000', '1.12');
        $offer_line['offer_discount']   = $this->sale_lib->calculate_offer_discount('3.000', '0.45', '3.000', '1.12');
        $offer_line['total']            = $this->sale_lib->get_cart_item_total($offer_line);
        $offer_line['discounted_total'] = $this->sale_lib->get_cart_item_total($offer_line, true);
        $offer_line['line']             = 1;
        $single_line                    = [
            'item_id'             => 7,
            'item_location'       => 1,
            'line'                => 2,
            'quantity'            => '1.000',
            'price'               => '0.45',
            'discount'            => '0',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '0.00',
        ];
        $single_line['discounted_total'] = $this->sale_lib->get_cart_item_total($single_line, true);
        $this->assertSame(140000, get_lbp_cart_totals([1 => $offer_line, 2 => $single_line], [], '89500')['total']);
        $three_single_lines = array_replace($single_line, ['quantity' => '3.000', 'discounted_total' => '1.35']);
        $this->assertSame(120000, get_lbp_cart_totals([1 => $three_single_lines], [], '89500')['total']);

        $offer_line['discount']            = '10';
        $offer_line['discount_type']       = PERCENT;
        $offer_line['sale_discount_share'] = '0.10';
        $this->assertSame(0, bccomp('1.01', $this->sale_lib->get_cart_item_total($offer_line, true), 2));
        $this->assertSame(0, bccomp('0.91', bcsub($this->sale_lib->get_cart_item_total($offer_line, true), '0.10', 8), 2));
        $this->assertSame(0, bccomp('0.1001', $this->sale_lib->get_item_tax('3.000', '0.45', '10', PERCENT, '11', '0.10', $offer_line), 4));

        config(OSPOS::class)->settings['tax_included'] = true;
        $this->sale_lib                                = new Sale_lib();
        $included_tax                                  = $this->sale_lib->get_item_tax('3.000', '0.45', '10', PERCENT, '11', '0.10', $offer_line);
        $this->assertSame(0, bccomp('0.090180', $included_tax, 5));
        $plain_offer_line                   = $this->offerLine('3.000', '0.45', '3.000', '1.12');
        $plain_offer_line['offer_discount'] = $this->sale_lib->calculate_offer_discount('3.000', '0.45', '3.000', '1.12');
        $this->assertSame(0, bccomp('0.110991', $this->sale_lib->get_item_tax('3.000', '0.45', '0', PERCENT, '11', '0.00', $plain_offer_line), 6));

        $offer_line['discount']      = '2.00';
        $offer_line['discount_type'] = FIXED;
        $this->assertSame('1.12', $this->sale_lib->get_cart_item_discount($offer_line));
        $this->assertSame(0, bccomp('0.00', $this->sale_lib->get_cart_item_total($offer_line, true), 2));
    }

    public function testOfferMergingRequiresTheSameSavedTermsAndDoesNotJoinSingles(): void
    {
        $cart  = [1 => array_merge($this->offerLine('3.000', '0.45', '3.000', '1.12'), ['line' => 1])];
        $offer = ['offer_id' => 8, 'offer_quantity' => '3.000', 'offer_price' => '1.12'];

        $this->assertSame(1, Sale_lib::get_shop_item_merge_line($cart, 7, 1, false, '0.45', '0', PERCENT, null, null, $offer));
        $this->assertNull(Sale_lib::get_shop_item_merge_line($cart, 7, 1, false, '0.45', '0', PERCENT));
        $this->assertNull(Sale_lib::get_shop_item_merge_line($cart, 7, 1, false, '0.45', '0', PERCENT, null, null, ['offer_id' => 9, 'offer_quantity' => '3.000', 'offer_price' => '1.12']));
        $this->assertNull(Sale_lib::get_shop_item_merge_line($cart, 7, 1, false, '0.45', '0', PERCENT, null, null, ['offer_id' => 8, 'offer_quantity' => '2.000', 'offer_price' => '1.12']));
    }

    public function testSavedSqlKeepsTheLegacyLineFormulaAndAddsOfferBranches(): void
    {
        $expression = Sale_line::sql_total_expression('sales_items', 2);
        $discount   = Sale_line::sql_discount_expression('sales_items', 2);

        $this->assertStringContainsString('sales_items.offer_id IS NOT NULL', $expression);
        $this->assertStringContainsString('ELSE CASE WHEN sales_items.discount_type = ' . PERCENT, $expression);
        $this->assertStringContainsString('sales_items.quantity_purchased * sales_items.item_unit_price - ROUND(sales_items.quantity_purchased * sales_items.item_unit_price * sales_items.discount / 100, 2)', $expression);
        $this->assertStringContainsString('LEAST(sales_items.discount', $discount);
    }

    public function testRemovedOfferBarcodeCanBeReusedAndChangedBarcodeStaysRemoved(): void
    {
        $item_one  = 2000000001;
        $item_two  = 2000000002;
        $barcode_a = $this->trackBarcode('old');
        $barcode_b = $this->trackBarcode('new');

        $this->assertNull($this->offer_model->save_for_item($item_one, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode_a,
        ]]));
        $old_offer_id = (int) $this->offer_model->get_offer_by_number($barcode_a)->offer_id;
        $this->assertNull($this->offer_model->save_for_item($item_one, []));
        $this->assertSame('1', (string) $this->offer_model->get_offer_by_number($barcode_a)->offer_deleted);

        $this->assertNull($this->offer_model->save_for_item($item_two, [[
            'quantity'     => '4.000',
            'price'        => '1.50',
            'offer_number' => $barcode_a,
        ]]));
        $this->assertSame($old_offer_id, (int) $this->offer_model->get_offer_by_number($barcode_a)->offer_id);
        $new_offer_id = (int) $this->offer_model->get_offer_by_number($barcode_a)->offer_id;

        $this->assertNull($this->offer_model->save_for_item($item_two, [[
            'offer_id'     => $new_offer_id,
            'quantity'     => '4.000',
            'price'        => '1.50',
            'offer_number' => $barcode_b,
        ]]));
        $this->assertSame('1', (string) $this->offer_model->get_offer_by_number($barcode_a)->offer_deleted);
        $this->assertSame('0', (string) $this->offer_model->get_offer_by_number($barcode_b)->offer_deleted);
        $this->assertNotSame($new_offer_id, (int) $this->offer_model->get_offer_by_number($barcode_b)->offer_id);

        $this->assertNotNull($this->offer_model->save_for_item($item_one, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => '1234567',
        ]]));
        $this->assertNotNull($this->offer_model->save_for_item($item_one, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => 'has space',
        ]]));
        $this->assertNotNull($this->offer_model->save_for_item($item_one, [
            ['quantity' => '3.000', 'price' => '1.12', 'offer_number' => $this->trackBarcode('duplicate')],
            ['quantity' => '4.000', 'price' => '1.50', 'offer_number' => $this->offer_barcode_prefix . 'duplicate'],
        ]));
    }

    public function testBarcodeOwnerChecksIncludeItemsIdsKitsAndOffers(): void
    {
        $item = $this->database->table('items')->select('item_id, item_number, name')->orderBy('item_id')->get()->getRowArray();
        if ($item !== null) {
            if ((string) $item['item_number'] !== '') {
                $this->assertSame('item', $this->offer_model->get_barcode_owner((string) $item['item_number'])['kind']);
            }
            $this->assertSame('item_id', $this->offer_model->get_barcode_owner(str_pad((string) $item['item_id'], 8, '0', STR_PAD_LEFT))['kind']);
        }

        $kit = $this->database->table('item_kits')->select('item_kit_number, name')->orderBy('item_kit_id')->get()->getRowArray();
        if ($kit !== null) {
            $this->assertSame('kit', $this->offer_model->get_barcode_owner((string) $kit['item_kit_number'])['kind']);
        }

        $barcode = $this->trackBarcode('owner');
        $this->assertNull($this->offer_model->save_for_item(2000000003, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $this->assertSame('offer', $this->offer_model->get_barcode_owner($barcode)['kind']);
        $generated = $this->offer_model->generate_offer_number();
        $this->assertMatchesRegularExpression('/^22\d{11}$/', $generated);
        $this->assertTrue($this->offer_model->is_barcode_parse_stable($generated));
        $this->assertNotNull($this->offer_model->save_for_item(2000000004, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $this->assertTrue(model(Item_kit::class)->item_number_exists($barcode));

        if ($item !== null) {
            $this->assertFalse(model(Item::class)->save_value(['item_number' => $barcode], (int) $item['item_id']));
        }
    }

    public function testGeneratedOfferBarcodeSkipsConfiguredPriceFormats(): void
    {
        $saved_formats                                    = config(OSPOS::class)->settings['barcode_formats'] ?? '[]';
        config(OSPOS::class)->settings['barcode_formats'] = json_encode(['{P:5}{I:8}']);

        try {
            $this->assertNull($this->offer_model->generate_offer_number());
            $error = $this->offer_model->save_for_item(2000000005, [[
                'quantity'     => '3.000',
                'price'        => '1.12',
                'offer_number' => '',
            ]]);

            $this->assertNotNull($error);
            $this->assertSame(0, $this->database->table('item_offers')->where('item_id', 2000000005)->countAllResults());
        } finally {
            config(OSPOS::class)->settings['barcode_formats'] = $saved_formats;
        }
    }

    public function testSaleSaveSuspendResumeReprintAndDeleteKeepTheSavedOfferSnapshot(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem();
        $barcode                               = $this->trackBarcode('saved');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $saved_offer = $this->offer_model->get_offer_by_number($barcode);
        $offer_data  = [
            'offer_id'       => (int) $saved_offer->offer_id,
            'offer_quantity' => (string) $saved_offer->quantity,
            'offer_price'    => (string) $saved_offer->price,
        ];

        $this->sale_lib->set_sale_location($location_id);
        $offer_item_id  = (string) $item_id;
        $offer_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $offer_item_id,
            item_location: $location_id,
            quantity: '3.000',
            discount: $offer_discount,
            discount_type: PERCENT,
            offer: $offer_data,
        ));
        $single_item_id  = (string) $item_id;
        $single_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $single_item_id,
            item_location: $location_id,
            quantity: '1.000',
            discount: $single_discount,
            discount_type: PERCENT,
        ));
        $second_offer_item_id  = (string) $item_id;
        $second_offer_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $second_offer_item_id,
            item_location: $location_id,
            quantity: '3.000',
            discount: $second_offer_discount,
            discount_type: PERCENT,
            offer: $offer_data,
        ));
        $this->assertCount(2, $this->sale_lib->get_cart());

        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'offer_id'     => (int) $saved_offer->offer_id,
            'quantity'     => '3.000',
            'price'        => '1.20',
            'offer_number' => $barcode,
        ]]));
        $changed_offer = $this->offer_model->get_offer_by_number($barcode);
        $changed_data  = [
            'offer_id'       => (int) $changed_offer->offer_id,
            'offer_quantity' => (string) $changed_offer->quantity,
            'offer_price'    => (string) $changed_offer->price,
        ];
        $third_offer_item_id  = (string) $item_id;
        $third_offer_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $third_offer_item_id,
            item_location: $location_id,
            quantity: '3.000',
            discount: $third_offer_discount,
            discount_type: PERCENT,
            offer: $changed_data,
        ));

        $cart = $this->sale_lib->get_cart();
        $this->assertCount(3, $cart);
        $this->assertSame('1.12', $cart[1]['offer_price']);
        $this->assertSame('1.20', $cart[3]['offer_price']);
        $tax_rows   = (new Tax_lib())->get_taxes($cart);
        $lbp_totals = get_lbp_cart_totals($cart, $tax_rows[1], '89500');
        $this->assertSame(347000, $lbp_totals['total']);

        $suspended_id = $this->saveOfferSale($cart, $employee_id, SUSPENDED, $lbp_totals['total']);
        $completed_id = $this->saveOfferSale($cart, $employee_id, COMPLETED, $lbp_totals['total'], null, null, [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '3.89',
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]]);
        $report_day = '2035-06-03';
        $this->database->table('sales')->where('sale_id', $completed_id)->update(['sale_time' => $report_day . ' 12:00:00']);
        $report_inputs = [
            'start_date'  => $report_day,
            'end_date'    => $report_day,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];
        $sale_info = (new Sale())->get_info($completed_id)->getRowArray();
        $this->assertSame(3.89, round((float) $sale_info['amount_due'], 2));

        $summary_sales = new Summary_sales();
        $summary_rows  = $summary_sales->getData($report_inputs);
        $this->assertNotEmpty($summary_rows, 'The completed offer sale should appear in the sales summary.');
        $summary_row = $summary_rows[0];
        $this->assertSame([3.89, 2.0, 1.89, 347000], [
            round((float) $summary_row['total'], 2),
            round((float) $summary_row['cost'], 2),
            round((float) $summary_row['profit'], 2),
            (int) $summary_row['lbp_total'],
        ]);
        $summary_item = (new Summary_items())->getData($report_inputs)[0];
        $this->assertSame([3.89, 2.0, 1.89], [
            round((float) $summary_item['total'], 2),
            round((float) $summary_item['cost'], 2),
            round((float) $summary_item['profit'], 2),
        ]);
        $detailed = new Detailed_sales();
        $detailed->create($report_inputs + ['definition_ids' => []]);
        $detail_row = $detailed->getDataBySaleId($completed_id);
        $this->assertSame([3.89, 2.0, 1.89, 347000], [
            round((float) $detail_row['total'], 2),
            round((float) $detail_row['cost'], 2),
            round((float) $detail_row['profit'], 2),
            (int) $detail_row['lbp_total'],
        ]);
        $payment_rows = (new Summary_payments())->getData($report_inputs);
        $sale_payment = array_values(array_filter($payment_rows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')))[0];
        $this->assertSame(3.89, round((float) $sale_payment['trans_amount'], 2));
        $tax_rows = (new Summary_taxes())->getData($report_inputs);
        $this->assertSame([3.89, 0.0, 3.89], [
            round(array_sum(array_map(static fn (array $row): float => (float) $row['subtotal'], $tax_rows)), 2),
            round(array_sum(array_map(static fn (array $row): float => (float) $row['tax'], $tax_rows)), 2),
            round(array_sum(array_map(static fn (array $row): float => (float) $row['total'], $tax_rows)), 2),
        ]);
        $sales_tax_rows = (new Summary_sales_taxes())->getData($report_inputs);
        $this->assertSame(0.0, round(array_sum(array_map(static fn (array $row): float => (float) $row['tax'], $sales_tax_rows)), 2));
        $this->assertSame([], (new Summary_discounts())->getData($report_inputs + ['discount_type' => PERCENT]));
        $this->assertSame('10.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));

        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'offer_id'     => (int) $changed_offer->offer_id,
            'quantity'     => '4.000',
            'price'        => '1.50',
            'offer_number' => $barcode,
        ]]));

        foreach ([$suspended_id, $completed_id] as $sale_id) {
            $this->sale_lib->copy_entire_sale($sale_id);
            $reopened = $this->sale_lib->get_cart();
            $this->assertCount(3, $reopened);
            $this->assertSame(0, bccomp('1.12', $reopened[1]['offer_price'], 2));
            $this->assertSame(0, bccomp('1.20', $reopened[3]['offer_price'], 2));
            $this->sale_lib->empty_cart();
        }

        $this->assertTrue((new Sale())->delete($completed_id, false, true, $employee_id));
        $this->assertSame('20.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));
    }

    public function testReceiptReturnSkipsOfferAndPreservesTheOtherLineShare(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem('0.67');
        $barcode                               = $this->trackBarcode('return');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $saved_offer    = $this->offer_model->get_offer_by_number($barcode);
        $offer_item_id  = (string) $item_id;
        $offer_discount = '0.00';
        $this->sale_lib->set_mode('sale');
        $this->sale_lib->set_sale_location($location_id);
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $offer_item_id,
            item_location: $location_id,
            quantity: '3.000',
            discount: $offer_discount,
            discount_type: PERCENT,
            offer: [
                'offer_id'       => (int) $saved_offer->offer_id,
                'offer_quantity' => (string) $saved_offer->quantity,
                'offer_price'    => (string) $saved_offer->price,
            ],
        ));
        $single_item_id  = (string) $item_id;
        $single_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $single_item_id,
            item_location: $location_id,
            quantity: '1.000',
            discount: $single_discount,
            discount_type: PERCENT,
        ));
        $this->sale_lib->set_sale_discount('16000', FIXED);
        $cart       = $this->sale_lib->get_cart();
        $tax_rows   = (new Tax_lib())->get_taxes($cart);
        $lbp_totals = get_lbp_cart_totals($cart, $tax_rows[1], '89500');
        $this->assertSame(144000, $lbp_totals['total']);
        $sale_id = $this->saveOfferSale($cart, $employee_id, COMPLETED, $lbp_totals['total'], '16000', FIXED);

        $this->sale_lib->set_mode('return');
        $return_error = null;
        $this->assertTrue($this->sale_lib->return_entire_sale('POS ' . $sale_id, $return_error));
        $this->assertSame('offer_return_skipped', $return_error);
        $return_cart = $this->sale_lib->get_cart();
        $this->assertCount(1, $return_cart);
        $return_line = array_values($return_cart)[0];
        $this->assertSame('-1.00000000', $return_line['quantity']);
        $return_taxes = (new Tax_lib())->get_taxes($return_cart);
        $this->assertSame(-54000, get_lbp_cart_totals($return_cart, $return_taxes[1], '89500')['total']);

        $offer_only_cart                           = [1 => $cart[1]];
        $offer_only_cart[1]['sale_discount_share'] = '0.00';
        $offer_only_id                             = $this->saveOfferSale($offer_only_cart, $employee_id, COMPLETED, 100000);
        $return_error                              = null;
        $this->assertFalse($this->sale_lib->return_entire_sale('POS ' . $offer_only_id, $return_error));
        $this->assertSame('offer_return_only', $return_error);

        $this->assertTrue((new Sale())->delete($sale_id, false, true, $employee_id));
        $this->assertTrue((new Sale())->delete($offer_only_id, false, true, $employee_id));
    }

    public function testBothDiscountsMatchSavedTotalsAndCashierDiscountReport(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem('0.67');
        $barcode                               = $this->trackBarcode('discount');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $saved_offer = $this->offer_model->get_offer_by_number($barcode);
        $item_ref    = (string) $item_id;
        $discount    = '0.00';
        $this->sale_lib->set_mode('sale');
        $this->sale_lib->set_sale_location($location_id);
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $item_ref,
            item_location: $location_id,
            quantity: '3.000',
            discount: $discount,
            discount_type: PERCENT,
            offer: [
                'offer_id'       => (int) $saved_offer->offer_id,
                'offer_quantity' => (string) $saved_offer->quantity,
                'offer_price'    => (string) $saved_offer->price,
            ],
        ));
        $single_ref      = (string) $item_id;
        $single_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $single_ref,
            item_location: $location_id,
            quantity: '1.000',
            discount: $single_discount,
            discount_type: PERCENT,
        ));
        $this->sale_lib->edit_item('1', '', '', '3.000', '10', (string) PERCENT, '0.67');
        $this->sale_lib->set_sale_discount('16000', FIXED);
        $cart       = $this->sale_lib->get_cart();
        $tax_rows   = (new Tax_lib())->get_taxes($cart);
        $lbp_totals = get_lbp_cart_totals($cart, $tax_rows[1], '89500');
        $this->assertSame(0, bccomp('1.50', $this->sale_lib->get_subtotal(true), 2));
        $this->assertSame(134000, $lbp_totals['total']);

        $sale_id = $this->saveOfferSale($cart, $employee_id, COMPLETED, $lbp_totals['total'], '16000', FIXED, [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '1.50',
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]]);
        $report_day = '2035-06-04';
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $report_day . ' 12:00:00']);
        $inputs = [
            'start_date'  => $report_day,
            'end_date'    => $report_day,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];

        $sale_info = (new Sale())->get_info($sale_id)->getRowArray();
        $this->assertSame(1.50, round((float) $sale_info['amount_due'], 2));
        $summary = (new Summary_sales())->getData($inputs)[0];
        $this->assertSame([1.50, 0.70, 134000], [
            round((float) $summary['total'], 2),
            round((float) $summary['profit'], 2),
            (int) $summary['lbp_total'],
        ]);
        $discount_rows = (new Summary_discounts())->getData($inputs + ['discount_type' => PERCENT]);
        $this->assertSame(0.11, round((float) $discount_rows[0]['total'], 2));
        $payment_rows = (new Summary_payments())->getData($inputs);
        $sale_payment = array_values(array_filter($payment_rows, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')))[0];
        $this->assertSame(1.50, round((float) $sale_payment['trans_amount'], 2));
        $this->assertTrue((new Sale())->delete($sale_id, false, true, $employee_id));
    }

    public function testItemModelRefusesOffersOnNonNormalOrSerializedItems(): void
    {
        $this->database->table('items')->insert([
            'name'                  => 'Offer type fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => null,
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => '2.00',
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
            'pack_name'             => 'Each',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ]);
        $item_id               = (int) $this->database->insertID();
        $this->test_item_ids[] = $item_id;
        $barcode               = $this->trackBarcode('type');

        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $item_model   = model(Item::class);
        $amount_entry = ['item_type' => ITEM_AMOUNT_ENTRY];
        $serialized   = ['is_serialized' => 1];
        $this->assertFalse($item_model->save_value($amount_entry, $item_id));
        $this->assertFalse($item_model->save_value($serialized, $item_id));
    }

    public function testSalesWithoutOffersKeepTheExistingLineFormulaInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            for ($index = 1; $index <= 25; $index++) {
                $quantity = number_format(($index % 5) + 1, 3, '.', '');
                $price    = number_format(($index * 17 % 5000 + 1) / 100, 2, '.', '');
                $discount = number_format($index % 4 === 0 ? 1.25 : $index % 7, 2, '.', '');
                $type     = $index % 2 === 0 ? PERCENT : FIXED;
                $line     = [
                    'quantity'            => $quantity,
                    'price'               => $price,
                    'discount'            => $discount,
                    'discount_type'       => $type,
                    'offer_id'            => null,
                    'sale_discount_share' => '0.00',
                ];

                $this->assertSame($this->sale_lib->get_item_total($quantity, $price, $discount, $type), $this->sale_lib->get_cart_item_total($line));
                $this->assertSame($this->sale_lib->get_item_total($quantity, $price, $discount, $type, true), $this->sale_lib->get_cart_item_total($line, true));
                $this->assertSame($this->sale_lib->get_item_discount($quantity, $price, $discount, $type), $this->sale_lib->get_cart_item_discount($line));
            }
        }
    }

    public function testMigrationCanRunTwiceAndRollBackOnlyWhenNoOfferDataExists(): void
    {
        $migration = new Migration_item_offers(Database::forge('tests'));
        $migration->up();
        $migration->up();
        $database = Database::connect('tests');
        $database->resetDataCache();

        $this->assertTrue($database->tableExists('item_offers'));

        foreach (['offer_id', 'offer_quantity', 'offer_discount'] as $column) {
            $this->assertTrue($database->fieldExists($column, 'sales_items'));
        }

        if ($database->table('item_offers')->countAllResults() > 0
            || $database->table('sales_items')->where('offer_id IS NOT NULL')->countAllResults() > 0) {
            $this->markTestSkipped('Rolling back would remove saved offer data from the test database.');
        }

        $migration->down();
        $database->resetDataCache();
        $this->assertFalse($database->tableExists('item_offers'));

        foreach (['offer_id', 'offer_quantity', 'offer_discount'] as $column) {
            $this->assertFalse($database->fieldExists($column, 'sales_items'));
        }

        $migration->down();
        $migration->up();
        $migration->up();
        $database->resetDataCache();
        $this->assertTrue($database->tableExists('item_offers'));

        foreach (['offer_id', 'offer_quantity', 'offer_discount'] as $column) {
            $this->assertTrue($database->fieldExists($column, 'sales_items'));
        }
    }

    private function offerLine(string $quantity, string $price, string $offer_quantity, string $offer_price): array
    {
        return [
            'item_id'             => 7,
            'item_location'       => 1,
            'quantity'            => $quantity,
            'price'               => $price,
            'discount'            => '0',
            'discount_type'       => PERCENT,
            'offer_id'            => 8,
            'offer_quantity'      => $offer_quantity,
            'offer_price'         => $offer_price,
            'offer_discount'      => '0.00',
            'sale_discount_share' => '0.00',
        ];
    }

    private function migration(): Migration_item_offers
    {
        return new Migration_item_offers(Database::forge('tests'));
    }

    private function trackBarcode(string $suffix): string
    {
        $barcode               = $this->offer_barcode_prefix . $suffix;
        $this->test_barcodes[] = $barcode;

        return $barcode;
    }

    /**
     * @return array{int, int, int}
     */
    private function createStockItem(string $unit_price = '0.45'): array
    {
        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        $employee = $this->database->table('employees')->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id')->get()->getRow();
        if ($location === null || $employee === null) {
            throw new RuntimeException('Item offer database coverage needs an active stock location and employee.');
        }

        $item_data = [
            'name'                  => 'Offer sale fixture',
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => 'OfferSale_' . bin2hex(random_bytes(5)),
            'description'           => 'Offer sale fixture',
            'cost_price'            => '0.20',
            'unit_price'            => $unit_price,
            'reorder_level'         => 0,
            'receiving_quantity'    => 0,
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
            'pack_name'             => 'Each',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create the item offer sale fixture.');
        }

        $item_id               = (int) $item_data['item_id'];
        $this->test_item_ids[] = $item_id;
        $this->database->table('item_quantities')->insert([
            'item_id'     => $item_id,
            'location_id' => (int) $location->location_id,
            'quantity'    => 20,
        ]);
        (new Inventory())->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_items'     => $item_id,
            'trans_user'      => (int) $employee->person_id,
            'trans_location'  => (int) $location->location_id,
            'trans_comment'   => 'Item offer test starting stock',
            'trans_inventory' => 20,
        ], false);

        return [$item_id, (int) $location->location_id, (int) $employee->person_id];
    }

    private function saveOfferSale(array $cart, int $employee_id, int $status, int $lbp_total, ?string $sale_discount = null, ?int $sale_discount_type = null, ?array $payments = []): int
    {
        $sale_status = (string) $status;
        $sales_taxes = (new Tax_lib())->get_taxes($cart);
        $sale_id     = (new Sale())->save_value(
            NEW_ENTRY,
            $sale_status,
            $cart,
            NEW_ENTRY,
            $employee_id,
            'Item offer database test',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $sales_taxes,
            $lbp_total,
            (float) config(OSPOS::class)->settings['lbp_exchange_rate'],
            $sale_discount,
            $sale_discount_type,
        );
        $this->assertGreaterThan(0, $sale_id);
        $this->test_sale_ids[] = $sale_id;

        return $sale_id;
    }
}
