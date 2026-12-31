<?php

namespace Tests;

use App\Controllers\Item_kits as ItemKitsController;
use App\Controllers\Items as ItemsController;
use App\Controllers\Sales as SalesController;
use App\Database\Migrations\Migration_item_barcodes;
use App\Database\Migrations\Migration_item_boxes;
use App\Database\Migrations\Migration_item_offers;
use App\Database\Migrations\Migration_item_offers_show_in_quick;
use App\Database\Migrations\Migration_sales_item_boxes;
use App\Libraries\Barcode_lib;
use App\Libraries\Sale_lib;
use App\Libraries\Sale_line;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_barcode;
use App\Models\Item_box;
use App\Models\Item_kit;
use App\Models\Item_kit_items;
use App\Models\Item_offer;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Specific_customer;
use App\Models\Reports\Specific_employee;
use App\Models\Reports\Specific_supplier;
use App\Models\Reports\Summary_categories;
use App\Models\Reports\Summary_customers;
use App\Models\Reports\Summary_discounts;
use App\Models\Reports\Summary_employees;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_sales_taxes;
use App\Models\Reports\Summary_suppliers;
use App\Models\Reports\Summary_taxes;
use App\Models\ReportsOverview;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Supplier;
use App\Models\Tax;
use App\Models\Tax_category;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Picqer\Barcode\BarcodeGeneratorSVG;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212050000_item_offers.php';
require_once APPPATH . 'Database/Migrations/20261220100000_item_offers_show_in_quick.php';
require_once APPPATH . 'Database/Migrations/20261228000000_item_boxes.php';
require_once APPPATH . 'Database/Migrations/20261228010000_sales_item_boxes.php';
require_once APPPATH . 'Database/Migrations/20261229000000_item_barcodes.php';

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
    private array $test_person_ids       = [];
    private int $saved_bcscale           = 0;

    /**
     * Prepares database migrations, shop settings, and the sale library used by item barcode and offer tests.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper(['currency', 'sale']);
        session()->remove([
            'sales_customer', 'sales_employee', 'sales_cart', 'sales_mode', 'sales_location', 'sales_sale_discount',
            'sales_sale_discount_type', 'sale_id', 'sales_payments', 'sale_type', 'dinner_table', 'person_id',
        ]);

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->migration()->up();
        $this->quickOffersMigration()->up();
        $this->boxesMigration()->up();
        $this->salesItemBoxesMigration()->up();
        $this->itemBarcodesMigration()->up();
        $this->offer_model          = model(Item_offer::class);
        $this->offer_barcode_prefix = 'OfferTest_' . bin2hex(random_bytes(5)) . '_';
        $this->saved_bcscale        = bcscale();
        bcscale(8);
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'currency_decimals'        => 2,
            'quantity_decimals'        => 3,
            'lbp_exchange_rate'        => '89500',
            'till_layout'              => 'shop',
            'date_or_time_format'      => '',
            'allow_duplicate_barcodes' => false,
        ]);
        $this->sale_lib = new Sale_lib();
        $this->sale_lib->empty_cart();
    }

    /**
     * Removes fixture rows and restores session, settings, precision, and temporary tables.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if (! $this->database->tableExists('item_offers')) {
                $this->migration()->up();
            }
            $this->quickOffersMigration()->up();
            $this->boxesMigration()->up();
            $this->salesItemBoxesMigration()->up();
            $this->itemBarcodesMigration()->up();
        }
        if ($this->database !== null && $this->test_barcodes !== [] && $this->database->tableExists('item_offers')) {
            $this->database->table('item_offers')->whereIn('offer_number', $this->test_barcodes)->delete();
        }
        if ($this->database !== null && $this->test_item_ids !== []) {
            foreach (['sales_reward_points', 'sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                if ($this->test_sale_ids !== []) {
                    $this->database->table($table)->whereIn('sale_id', $this->test_sale_ids)->delete();
                }
            }
            $this->database->table('inventory')->whereIn('trans_items', $this->test_item_ids)->delete();
            $this->database->table('item_quantities')->whereIn('item_id', $this->test_item_ids)->delete();
            $this->database->table('attribute_links')->whereIn('item_id', $this->test_item_ids)->delete();
            $this->database->table('items_taxes')->whereIn('item_id', $this->test_item_ids)->delete();
            $this->database->table('item_barcodes')->whereIn('item_id', $this->test_item_ids)->delete();
            $this->database->table('items')->whereIn('item_id', $this->test_item_ids)->delete();
        }
        if ($this->database !== null && $this->test_person_ids !== []) {
            foreach (['customers', 'suppliers', 'employees', 'grants', 'people'] as $table) {
                if ($this->database->tableExists($table)) {
                    $this->database->table($table)->whereIn('person_id', $this->test_person_ids)->delete();
                }
            }
        }
        if ($this->database !== null) {
            foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
            }
        }
        if ($this->sale_lib !== null) {
            $this->sale_lib->empty_cart();
        }
        session()->remove([
            'sales_customer', 'sales_employee', 'sales_cart', 'sales_mode', 'sales_location', 'sales_sale_discount',
            'sales_sale_discount_type', 'sale_id', 'sales_payments', 'sale_type', 'dinner_table', 'person_id',
        ]);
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

    /**
     * Checks saved report SQL for percent-rounding caps while retaining offer fixed-discount handling.
     */
    public function testSavedSqlCapsPercentRoundingAndKeepsOfferBranches(): void
    {
        $expression = Sale_line::sql_total_expression('sales_items', 2);
        $discount   = Sale_line::sql_discount_expression('sales_items', 2);

        $this->assertStringContainsString('sales_items.offer_id IS NOT NULL', $expression);
        $this->assertStringContainsString('ELSE CASE WHEN sales_items.discount_type = ' . PERCENT, $expression);
        $this->assertStringContainsString('sales_items.quantity_purchased * sales_items.item_unit_price - CASE WHEN sales_items.item_unit_price >= 0', $expression);
        $this->assertStringContainsString('ABS(ROUND((sales_items.quantity_purchased * sales_items.item_unit_price)', $discount);
        $this->assertStringContainsString('sales_items.item_unit_price >= 0', $discount);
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

    public function testSaveForItemReportsGeneratedOffersButNotGivenBarcodes(): void
    {
        [$item_id]      = $this->createStockItem();
        $manual_barcode = $this->trackBarcode('reported-manual');
        $generated      = [];

        $this->assertNull($this->offer_model->save_for_item($item_id, [
            ['quantity' => '3.000', 'price' => '1.12', 'offer_number' => $manual_barcode],
            ['quantity' => '6.000', 'price' => '1.50', 'offer_number' => ''],
        ], $generated));

        $this->assertCount(1, $generated);
        $this->assertSame('6.000', $generated[0]['quantity']);
        $this->assertSame('1.50', $generated[0]['price']);
        $this->assertMatchesRegularExpression('/^22\d{11}$/', $generated[0]['barcode']);
        $this->assertNotSame($manual_barcode, $generated[0]['barcode']);
        $this->test_barcodes[] = $generated[0]['barcode'];
    }

    /**
     * Saves an automatically numbered offer through the controller's locked item transaction.
     */
    public function testItemsPostSaveLocksAndSavesGeneratedOfferBarcode(): void
    {
        $response = $this->saveItemThroughController($this->itemSavePost([
            'name'   => 'Generated offer lock fixture',
            'offers' => [['quantity' => '3', 'price_lbp' => '100000', 'offer_number' => '', 'show_in_quick' => '0']],
        ]));
        $this->assertTrue($response['success'], $response['message'] ?? 'The generated offer barcode should save.');
        $item_id               = (int) $response['id'];
        $this->test_item_ids[] = $item_id;
        $offer                 = $this->offer_model->get_for_item($item_id)[0] ?? null;
        $this->assertIsArray($offer);
        $this->test_barcodes[] = (string) $offer['offer_number'];
        $this->assertMatchesRegularExpression('/^22\d{11}$/', (string) $offer['offer_number']);
        $this->assertSame('offer', $this->offer_model->get_barcode_owner((string) $offer['offer_number'])['kind']);
    }

    /**
     * Confirms the improved POST auto route resolves the public check URL to its verb-prefixed controller method.
     */
    public function testExtraBarcodeCheckUrlResolvesThroughPostAutoRoute(): void
    {
        $routes        = service('routes');
        $previous_verb = $routes->getHTTPVerb();

        try {
            $router = service('router', $routes, null, false);
            $routes->setHTTPVerb('POST');
            $router->handle('items/checkExtraBarcode');
            $this->assertSame(ItemsController::class, ltrim($router->controllerName(), '\\'));
            $this->assertSame('postCheckExtraBarcode', $router->methodName());
        } finally {
            $routes->setHTTPVerb($previous_verb);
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
        $offer_info = $this->offer_model->get_offer_by_number($barcode);
        $offer_data = [
            'offer_id'       => (int) $offer_info->offer_id,
            'offer_quantity' => (string) $offer_info->quantity,
            'offer_price'    => (string) $offer_info->price,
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
            'offer_id'     => (int) $offer_info->offer_id,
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

    public function testCustomerDiscountUsesItsRequestedTypeForNormalLines(): void
    {
        $line = [
            'item_id'             => 7,
            'item_location'       => 1,
            'quantity'            => '3.000',
            'price'               => '0.45',
            'discount'            => '0',
            'discount_type'       => FIXED,
            'total'               => '1.35',
            'discounted_total'    => '1.35',
            'sale_discount_share' => '0.00',
        ];
        $expected = $this->sale_lib->get_item_total('3.000', '0.45', '10', PERCENT, true);

        $this->sale_lib->set_cart([1 => $line]);
        $this->sale_lib->apply_customer_discount('10', PERCENT);

        $cart = $this->sale_lib->get_cart();
        $this->assertSame('10', $cart[1]['discount']);
        $this->assertSame($expected, $cart[1]['discounted_total']);
    }

    public function testCustomerDiscountDoesNotChangeOfferLines(): void
    {
        $normal                     = $this->offerLine('3.000', '0.45', '3.000', '1.12');
        $normal['offer_id']         = null;
        $normal['total']            = '1.35';
        $normal['discounted_total'] = '1.35';
        $offer                      = $this->offerLine('3.000', '0.45', '3.000', '1.12');
        $offer['offer_discount']    = '0.23';
        $offer['total']             = '1.12';
        $offer['discounted_total']  = '1.12';

        $this->sale_lib->set_cart([1 => $normal, 2 => $offer]);
        $this->sale_lib->apply_customer_discount('10', PERCENT);

        $cart = $this->sale_lib->get_cart();
        $this->assertSame('10', $cart[1]['discount']);
        $this->assertSame('0', $cart[2]['discount']);
        $this->assertSame('1.12', $cart[2]['discounted_total']);
    }

    public function testOfferOnAZeroPricedItemKeepsItsPrintedDiscountAndDestinationTax(): void
    {
        $offer                    = $this->offerLine('3.000', '0.00', '3.000', '1.12');
        $offer['offer_discount']  = '-1.12';
        $offer['discount']        = '10';
        $offer['discount_type']   = PERCENT;
        $offer['line']            = 1;
        $offer['print_option']    = PRINT_YES;
        $offer['tax_category_id'] = 1;
        $free                     = array_merge($offer, ['line' => 2, 'offer_id' => null, 'offer_price' => null, 'offer_discount' => '0.00']);

        $printed = array_column($this->sale_lib->sort_and_filter_cart([1 => $offer, 2 => $free]), null, 'line');
        $this->assertSame('10', $printed[1]['discount']);
        $this->assertSame(0.0, $printed[2]['discount']);

        $tax = $this->createMock(Tax::class);
        $tax->method('get_taxes')->willReturn([[
            'tax_rate'         => '11', 'tax_rounding_code' => '1', 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED, 'tax_group' => 'TVA', 'tax_group_sequence' => 1,
            'cascade_sequence' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1,
            'jurisdiction_id'  => 1, 'tax_category_id' => 1, 'cascade_tax_flag' => 0,
        ]]);
        $tax_lib = $this->getMockBuilder(Tax_lib::class)->onlyMethods(['get_applicable_tax_code'])->getMock();
        $tax_lib->method('get_applicable_tax_code')->willReturn(1);
        (new ReflectionProperty(Tax_lib::class, 'tax'))->setValue($tax_lib, $tax);
        $taxes      = [];
        $item_taxes = [];

        $this->assertTrue($tax_lib->apply_destination_tax($offer, '', '', 1, 'sale', NEW_ENTRY, $taxes, $item_taxes, 1));
        $this->assertFalse($tax_lib->apply_destination_tax($free, '', '', 1, 'sale', NEW_ENTRY, $taxes, $item_taxes, 2));
        $this->assertCount(1, $taxes);
    }

    public function testTillShowsTheOfferPriceOnceAndEditsOfferPackCount(): void
    {
        $cart = [1 => array_merge($this->offerLine('6.000', '0.45', '3.000', '1.12'), [
            'line'                  => 1,
            'item_number'           => '111',
            'name'                  => 'Pepsi',
            'item_type'             => ITEM,
            'stock_type'            => HAS_STOCK,
            'stock_name'            => 'stock',
            'in_stock'              => '10',
            'is_serialized'         => 0,
            'allow_alt_description' => 0,
            'attribute_values'      => '',
            'attribute_dtvalues'    => '',
            'description'           => '',
            'serialnumber'          => '',
            'category'              => 'Drinks',
            'discount'              => '0',
            'discount_type'         => PERCENT,
            'offer_discount'        => '0.46',
            'discounted_total'      => '2.24',
        ])];
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        try {
            $html = view('sales/register', [
                'user_info'                  => (object) ['person_id' => 1, 'first_name' => 'Test', 'last_name' => 'User'],
                'allowed_modules'            => [],
                'controller_name'            => 'sales',
                'modes'                      => ['sale' => 'Sale'],
                'mode'                       => 'sale',
                'empty_tables'               => [],
                'selected_table'             => '',
                'stock_locations'            => [],
                'stock_location'             => '',
                'cart'                       => $cart,
                'items_module_allowed'       => true,
                'change_price'               => true,
                'give_discount'              => true,
                'item_count'                 => 1,
                'total_units'                => 6,
                'subtotal'                   => 2.24,
                'taxes'                      => [],
                'lbp_totals'                 => get_lbp_cart_totals($cart, [], '89500'),
                'lbp_rate'                   => '89500',
                'lbp_total'                  => 200000,
                'lbp_amount_due'             => 200000,
                'total'                      => 2.24,
                'payments_total'             => 0,
                'amount_due'                 => 2.24,
                'payments_cover_total'       => false,
                'pos_mode'                   => true,
                'payments'                   => [],
                'payment_options'            => [],
                'selected_payment_type'      => '',
                'mode_label'                 => 'Sale',
                'sale_discount_value'        => null, 'sale_discount_type' => null, 'sale_discount_share_total' => '0.00', 'sale_discount_dollar_total' => '0.00', 'sale_discount_lbp_reduction' => 0,
                'sale_discount_before_total' => '0.00', 'sale_discount_before_lbp_total' => 0,
                'comment'                    => '',
                'print_after_sale'           => false,
                'invoice_number'             => '',
                'cash_mode'                  => 0,
                'non_cash_total'             => 2.24,
                'cash_amount_due'            => 2.24,
                'quick_category_items'       => [],
                'restaurant_target_line'     => null,
                'config'                     => config(OSPOS::class)->settings,
            ]);
        } finally {
            Factories::reset('models');
        }

        $this->assertStringContainsString('value="2"', $html);
        $this->assertStringContainsString('× ' . to_quantity_decimals('3'), $html);
        $this->assertStringContainsString(lang('Sales.quick_offer_pieces', ['6']), $html);
        $this->assertStringContainsString(lang('Sales.offer_tag'), $html);
        $this->assertSame(1, substr_count($html, '100,000 LL'));
        $this->assertSame(1, substr_count($html, '>' . to_currency('1.12') . '<'));
        $this->assertStringNotContainsString('>' . to_currency('0.45') . '<', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="price"/', $html);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="quantity")(?=[^>]*type="number")[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="discount"/', $html);
    }

    public function testItemFormShowsSavedPiecesAsAWholeNumber(): void
    {
        $html = view('items/offers_fields', [
            'offer_rows' => [['offer_id' => 5, 'quantity' => '3.000', 'price' => '1.12', 'offer_number' => 'OFR-3', 'show_in_quick' => 1]],
            'lbp_rate'   => 89500.0,
        ]);

        $this->assertStringContainsString('name="offers[0][quantity]" value="3"', $html);
        $this->assertStringContainsString('name="offers[0][show_in_quick]" value="1" checked', $html);
        $this->assertStringContainsString(lang('Items.show_in_quick_window'), $html);
        $this->assertStringContainsString('<div class="item-offer-actions"><label class="checkbox-inline">', $html);
        $this->assertStringContainsString('<div class="btn-toolbar">', $html);
        $this->assertStringContainsString('data-remove-offer', $html);
        $this->assertMatchesRegularExpression('/data-remove-offer[^>]*>.*?<\/button><\/div><\/div><\/div>/s', $html);
        $this->assertStringContainsString('target="_blank" rel="noopener" href="' . site_url('items/printOfferLabel/5') . '" data-print-offer-label', $html);
        $this->assertStringContainsString("type: 'number', min: 1, max: 500, step: 1, value: 1, id: 'offer_label_copies'", $html);
        $this->assertStringContainsString(".attr('for', 'offer_label_copies')", $html);
        $this->assertStringContainsString("toggleClass('has-error', !valid)", $html);
        $this->assertStringContainsString("addClass('alert alert-danger')", $html);
        $this->assertStringContainsString("$('#item_form').on('click', '[data-print-offer-label]'", $html);
        $this->assertMatchesRegularExpression('/on\(.keyup., .\[data-print-offer-label\]., function\(event\) \{\s+if \(event\.which === 13\) \{\s+event\.stopPropagation/', $html);
        $this->assertMatchesRegularExpression('/getModal\(\)\.get\(0\)\.addEventListener\(.keydown.,.*?addEventListener\(.keyup., stopEnterRelease, true\)/s', $html);
    }

    public function testPrintOfferLabelDefaultsToOneCopyAndPrintsRequestedCount(): void
    {
        [$offer_id, $barcode] = $this->createOfferLabelFixture();

        $default_html = $this->renderOfferLabel($offer_id);
        $this->assertSame(1, substr_count($default_html, '<div class="barcode">'));
        $this->assertStringContainsString($barcode, $default_html);

        $multiple_html = $this->renderOfferLabel($offer_id, '4');
        $this->assertSame(4, substr_count($multiple_html, '<div class="barcode">'));
        $this->assertSame(4, substr_count($multiple_html, '<bdi dir="ltr">' . $barcode . '</bdi>'));
    }

    public function testPrintOfferLabelRejectsInvalidCopyCounts(): void
    {
        [$offer_id] = $this->createOfferLabelFixture();

        foreach (['0', '501', '1.5', '', 'x'] as $copies) {
            $html = $this->renderOfferLabel($offer_id, $copies);
            $this->assertStringContainsString(lang('Items.offer_copies_invalid'), $html, 'copies query=' . var_export($copies, true));
            $this->assertStringNotContainsString('<div class="barcode">', $html, 'copies query=' . var_export($copies, true));
        }
    }

    public function testQuickOffersMigrationAddsDefaultColumnAndCanRunUpDownAndUpAgain(): void
    {
        if ($this->database->table('item_offers')->where('show_in_quick', 1)->countAllResults() > 0) {
            $this->markTestSkipped('Rolling back would remove existing quick-window offer choices.');
        }

        $migration = $this->quickOffersMigration();
        $migration->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('show_in_quick', 'item_offers'));

        $migration->down();
        $this->database->resetDataCache();
        $this->assertFalse($this->database->fieldExists('show_in_quick', 'item_offers'));

        $migration->up();
        $migration->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('show_in_quick', 'item_offers'));

        $item_id = $this->createPlainItem('Quick offer migration default');
        $barcode = $this->trackBarcode('quick-migration-default');
        $this->database->table('item_offers')->insert([
            'item_id'      => $item_id,
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
            'deleted'      => 0,
        ]);
        $this->assertSame('0', (string) $this->database->table('item_offers')->where('offer_number', $barcode)->get()->getRow('show_in_quick'));
    }

    public function testQuickOfferSelectionPersistsAndReusedDeletedOfferTakesNewValue(): void
    {
        $item_id = $this->createPlainItem('Quick offer selection fixture');
        $barcode = $this->trackBarcode('quick-selection');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'      => '3',
            'price'         => '1.12',
            'offer_number'  => $barcode,
            'show_in_quick' => 1,
        ]]));
        $saved = $this->offer_model->get_for_item($item_id)[0];
        $this->assertSame('1', (string) $saved['show_in_quick']);

        $this->assertNull($this->offer_model->save_for_item($item_id, []));
        $other_item_id = $this->createPlainItem('Quick offer reuse fixture');
        $this->assertNull($this->offer_model->save_for_item($other_item_id, [[
            'quantity'      => '4',
            'price'         => '1.50',
            'offer_number'  => $barcode,
            'show_in_quick' => 0,
        ]]));
        $reused = $this->offer_model->get_for_item($other_item_id)[0];
        $this->assertSame((int) $saved['offer_id'], (int) $reused['offer_id']);
        $this->assertSame('0', (string) $reused['show_in_quick']);
    }

    public function testItemsPostSaveStoresQuickOfferSelectionAndUncheckedMeansOff(): void
    {
        $barcode = $this->trackBarcode('quick-post-save');
        $saved   = $this->saveItemThroughController($this->itemSavePost([
            'name'   => 'Quick offer post save fixture',
            'offers' => [[
                'quantity'      => '3',
                'price_lbp'     => '100000',
                'offer_number'  => $barcode,
                'show_in_quick' => '1',
            ]],
        ]));
        $this->assertTrue($saved['success'], $saved['message'] ?? 'Selected quick offer should save.');
        $item_id               = (int) $saved['id'];
        $this->test_item_ids[] = $item_id;
        $offer                 = $this->offer_model->get_for_item($item_id)[0];
        $this->assertSame('1', (string) $offer['show_in_quick']);

        $updated = $this->saveItemThroughController($this->itemSavePost([
            'name'   => 'Quick offer post save fixture',
            'offers' => [[
                'offer_id'     => (string) $offer['offer_id'],
                'quantity'     => '3',
                'price_lbp'    => '100000',
                'offer_number' => $barcode,
            ]],
        ]), $item_id);
        $this->assertTrue($updated['success'], $updated['message'] ?? 'Unchecked quick offer should save.');
        $this->assertSame('0', (string) $this->offer_model->get_for_item($item_id)[0]['show_in_quick']);
    }

    public function testGetQuickOffersFiltersAndOrdersQuickWindowRows(): void
    {
        $alpha_id      = $this->createPlainItem('A Quick Offer', '');
        $beta_id       = $this->createPlainItem('B Quick Offer', '');
        $hidden_id     = $this->createPlainItem('C Hidden Offer', '');
        $deleted_id    = $this->createPlainItem('D Deleted Item Offer', '');
        $serialized_id = $this->createPlainItem('E Serialized Offer', '');
        $this->database->table('items')->where('item_id', $deleted_id)->update(['deleted' => 1]);
        $this->database->table('items')->where('item_id', $serialized_id)->update(['is_serialized' => 1]);

        $alpha_six     = $this->trackBarcode('quick-alpha-six');
        $alpha_three   = $this->trackBarcode('quick-alpha-three');
        $beta_four     = $this->trackBarcode('quick-beta-four');
        $hidden        = $this->trackBarcode('quick-hidden');
        $deleted       = $this->trackBarcode('quick-deleted');
        $serialized    = $this->trackBarcode('quick-serialized');
        $alpha_removed = $this->trackBarcode('quick-alpha-removed');

        $offer_rows_by_item = [
            $alpha_id      => [[$alpha_six, '6', 1], [$alpha_three, '3', 1], [$alpha_removed, '2', 1]],
            $beta_id       => [[$beta_four, '4', 1]],
            $hidden_id     => [[$hidden, '3', 0]],
            $deleted_id    => [[$deleted, '3', 1]],
            $serialized_id => [[$serialized, '3', 1]],
        ];

        foreach ($offer_rows_by_item as $item_id => $offer_rows) {
            $offers = [];

            foreach ($offer_rows as [$barcode, $quantity, $show]) {
                $offers[] = [
                    'quantity'      => (string) $quantity,
                    'price'         => '1.12',
                    'offer_number'  => $barcode,
                    'show_in_quick' => $show,
                ];
            }
            $this->assertNull($this->offer_model->save_for_item((int) $item_id, $offers));
        }
        $this->database->table('item_offers')->where('offer_number', $alpha_removed)->update(['deleted' => 1]);

        $all_barcodes = array_column($this->offer_model->get_quick_offers(), 'offer_number');

        foreach ([$hidden, $deleted, $serialized, $alpha_removed] as $excluded) {
            $this->assertNotContains($excluded, $all_barcodes);
        }

        $test_barcodes = [$alpha_three, $alpha_six, $beta_four];
        $offers        = array_values(array_filter(
            $this->offer_model->get_quick_offers(),
            static fn (array $offer): bool => in_array($offer['offer_number'], $test_barcodes, true),
        ));
        $this->assertSame($test_barcodes, array_column($offers, 'offer_number'));
        $this->assertSame(['A Quick Offer', 'A Quick Offer', 'B Quick Offer'], array_column($offers, 'name'));
    }

    public function testQuickWindowViewShowsOffersFirstAndHandlesEmptyStates(): void
    {
        $barcode = $this->trackBarcode('quick-view');
        $offer   = ['offer_id' => 3, 'offer_number' => $barcode, 'quantity' => '3.000', 'price' => '1.12', 'name' => 'Quick View Item'];
        $items   = [['item_id' => 8, 'name' => 'Quick Category Item', 'category' => 'Drinks', 'unit_price' => '0.45']];
        $html    = view('sales/quick_categories', [
            'quick_category_items' => $items,
            'quick_offers'         => [$offer],
            'config'               => config(OSPOS::class)->settings,
        ]);
        $this->assertLessThan(strpos($html, 'Drinks'), strpos($html, lang('Sales.quick_offers')));
        $this->assertStringContainsString('class="btn btn-default quick-category-item quick-offer-item"', $html);
        $this->assertStringContainsString('value="' . esc($barcode, 'attr') . '"', $html);
        $this->assertStringContainsString(lang('Sales.quick_offer_pieces', [3]), $html);
        $this->assertStringContainsString(format_lbp(round_lbp_to_thousand(1.12 * 89500)), $html);
        $this->assertStringContainsString(to_currency('1.12'), $html);

        $only_offers = view('sales/quick_categories', [
            'quick_category_items' => [],
            'quick_offers'         => [$offer],
            'config'               => config(OSPOS::class)->settings,
        ]);
        $this->assertStringNotContainsString(lang('Sales.quick_categories_empty'), $only_offers);
        $empty = view('sales/quick_categories', ['quick_category_items' => [], 'quick_offers' => [], 'config' => config(OSPOS::class)->settings]);
        $this->assertStringContainsString(lang('Sales.quick_categories_empty'), $empty);
        $this->assertStringNotContainsString(lang('Sales.quick_offers'), $empty);
    }

    /**
     * Saves, retains, clears, and filters the box quick-window flag while preserving box barcode ownership.
     */
    public function testQuickBoxesSaveFlagAndUseLiveItemRules(): void
    {
        $boxes            = new Item_box();
        [$item_id]        = $this->createStockItem();
        [$second_item_id] = $this->createStockItem();
        $barcode          = $this->trackBarcode('quick-box-live');
        $changed_barcode  = $this->trackBarcode('quick-box-changed');
        $this->assertNull($boxes->save_for_item($item_id, [[
            'box_kind'     => 'olba', 'quantity' => '6', 'box_cost' => '1', 'price' => null,
            'offer_number' => $barcode, 'show_in_quick' => 1,
        ]], 89500));
        $saved = $boxes->get_for_item($item_id)[0];
        $this->assertSame('1', (string) $saved['show_in_quick']);

        $this->assertNull($boxes->save_for_item($item_id, [[
            'offer_id' => (string) $saved['offer_id'], 'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '1',
            'price'    => null, 'offer_number' => $changed_barcode,
        ]], 89500));
        $kept = $boxes->get_for_item($item_id)[0];
        $this->assertSame('1', (string) $kept['show_in_quick']);
        $this->assertSame($changed_barcode, $kept['offer_number']);

        $this->assertNull($boxes->save_for_item($item_id, [[
            'offer_id' => (string) $kept['offer_id'], 'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '1',
            'price'    => null, 'offer_number' => $changed_barcode, 'show_in_quick' => 0,
        ]], 89500));
        $this->assertSame('0', (string) $boxes->get_for_item($item_id)[0]['show_in_quick']);
        $this->assertNotContains($changed_barcode, array_column($boxes->get_quick_boxes(), 'offer_number'));

        $this->assertNull($boxes->save_for_item($item_id, [[
            'offer_id' => (string) $boxes->get_for_item($item_id)[0]['offer_id'], 'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '1',
            'price'    => null, 'offer_number' => $barcode, 'show_in_quick' => 1,
        ]], 89500));
        $this->assertContains($barcode, array_column($boxes->get_quick_boxes(), 'offer_number'));
        $this->assertNull($boxes->save_for_item($item_id, [], 89500));
        $this->assertNotContains($barcode, array_column($boxes->get_quick_boxes(), 'offer_number'));
        $this->assertNull($boxes->save_for_item($item_id, [[
            'box_kind'     => 'olba', 'quantity' => '6', 'box_cost' => '1', 'price' => null,
            'offer_number' => $barcode, 'show_in_quick' => 0,
        ]], 89500));
        $this->assertNotContains($barcode, array_column($boxes->get_quick_boxes(), 'offer_number'));
        $this->assertNull($boxes->save_for_item($item_id, [], 89500));
        $this->assertNull($boxes->save_for_item($item_id, [[
            'box_kind'     => 'box', 'quantity' => '12', 'box_cost' => '1', 'price' => null,
            'offer_number' => $barcode, 'show_in_quick' => 1,
        ]], 89500));
        $readded = $boxes->get_for_item($item_id)[0];
        $this->assertSame('1', (string) $readded['show_in_quick']);
        $this->assertSame('box', $readded['box_kind']);
        $small_barcode = $this->trackBarcode('quick-box-small');
        $this->assertNull($boxes->save_for_item($item_id, [
            ['offer_id' => (string) $readded['offer_id'], 'box_kind' => 'box', 'quantity' => '12', 'box_cost' => '1', 'price' => null, 'offer_number' => $barcode, 'show_in_quick' => 1],
            ['box_kind' => 'olba', 'quantity' => '4', 'box_cost' => '1', 'price' => null, 'offer_number' => $small_barcode, 'show_in_quick' => 1],
        ], 89500));

        $deleted_barcode = $this->trackBarcode('quick-box-deleted-item');
        $this->assertNull($boxes->save_for_item($second_item_id, [[
            'box_kind'     => 'olba', 'quantity' => '4', 'box_cost' => '1', 'price' => null,
            'offer_number' => $deleted_barcode, 'show_in_quick' => 1,
        ]], 89500));
        $this->database->table('items')->where('item_id', $second_item_id)->update(['deleted' => 1]);

        $quick = $boxes->get_quick_boxes();
        $this->assertSame([$small_barcode, $barcode], array_column($quick, 'offer_number'));
        $this->assertSame(['olba', 'box'], array_column($quick, 'box_kind'));
        $this->assertNotContains($deleted_barcode, array_column($quick, 'offer_number'));
        $this->database->table('items')->where('item_id', $item_id)->update(['stock_type' => HAS_NO_STOCK]);
        $this->assertNotContains($barcode, array_column($boxes->get_quick_boxes(), 'offer_number'));
    }

    /**
     * Saves box quick-window selections from the item form and treats a tick-only row as empty.
     */
    public function testItemsPostSaveStoresQuickBoxSelectionAndUncheckedMeansOff(): void
    {
        $barcode = $this->trackBarcode('quick-box-post-save');
        $saved   = $this->saveItemThroughController($this->itemSavePost([
            'name'  => 'Quick box post save fixture',
            'boxes' => [
                ['box_kind' => '', 'quantity' => '', 'cost_lbp' => '', 'price_lbp' => '', 'offer_number' => '', 'show_in_quick' => '1'],
                ['box_kind' => 'olba', 'quantity' => '6', 'cost_lbp' => '0', 'price_lbp' => '', 'offer_number' => $barcode, 'show_in_quick' => '1'],
            ],
        ]));
        $this->assertTrue($saved['success'], $saved['message'] ?? 'Selected quick box should save.');
        $item_id               = (int) $saved['id'];
        $this->test_item_ids[] = $item_id;
        $box                   = (new Item_box())->get_for_item($item_id)[0];
        $this->assertSame('1', (string) $box['show_in_quick']);
        $this->assertCount(1, (new Item_box())->get_for_item($item_id));

        $updated = $this->saveItemThroughController($this->itemSavePost([
            'name'  => 'Quick box post save fixture',
            'boxes' => [[
                'offer_id'  => (string) $box['offer_id'], 'box_kind' => 'olba', 'quantity' => '6', 'cost_lbp' => '0',
                'price_lbp' => '', 'offer_number' => $barcode, 'show_in_quick' => '1',
            ]],
        ]), $item_id);
        $this->assertTrue($updated['success'], $updated['message'] ?? 'Ticked quick box should remain selected.');
        $this->assertSame('1', (string) (new Item_box())->get_for_item($item_id)[0]['show_in_quick']);

        $updated = $this->saveItemThroughController($this->itemSavePost([
            'name'  => 'Quick box post save fixture',
            'boxes' => [[
                'offer_id'  => (string) $box['offer_id'], 'box_kind' => 'olba', 'quantity' => '6', 'cost_lbp' => '0',
                'price_lbp' => '', 'offer_number' => $barcode,
            ]],
        ]), $item_id);
        $this->assertTrue($updated['success'], $updated['message'] ?? 'Unticked quick box should save.');
        $this->assertSame('0', (string) (new Item_box())->get_for_item($item_id)[0]['show_in_quick']);
    }

    /**
     * Renders boxes after offers, counts their cart packs, and keeps the window populated by boxes alone.
     */
    public function testQuickBoxesViewUsesBarcodeAndCartPackCount(): void
    {
        $this->assertSame('Boxes', lang('Sales.quick_boxes', [], 'en'));
        $this->assertSame('الفئات السريعة', lang('Sales.quick_categories', [], 'ar-LB'));
        $this->assertSame('الفئات السريعة', lang('Sales.quick_categories', [], 'ar-EG'));
        $this->assertSame('العلب والصناديق', lang('Sales.quick_boxes', [], 'ar-LB'));
        $this->assertSame('العلب والصناديق', lang('Sales.quick_boxes', [], 'ar-EG'));
        $barcode = $this->trackBarcode('quick-box-view');
        $offer   = ['offer_id' => 13, 'offer_number' => 'offer-view', 'quantity' => '3', 'price' => '1.00', 'name' => 'Offer'];
        $box     = ['offer_id' => 14, 'offer_number' => $barcode, 'box_kind' => 'olba', 'quantity' => '6', 'price' => '5.36', 'unit_price' => '0.45', 'name' => 'Quick Box', 'till_price' => ['price' => '5.36', 'price_lbp' => 480000]];
        $html    = view('sales/quick_categories', [
            'quick_category_items' => [['item_id' => 7, 'name' => 'Plain item', 'category' => 'Snacks', 'unit_price' => '1.00']], 'quick_offers' => [$offer], 'quick_boxes' => [$box],
            'cart'                 => [['offer_id' => 14, 'offer_quantity' => '6', 'quantity' => '12.000']],
            'config'               => config(OSPOS::class)->settings,
        ]);
        $this->assertStringContainsString('<section id="quick-category-offers"', $html);
        $this->assertStringContainsString('<section id="quick-category-boxes"', $html);
        $this->assertStringContainsString('<section id="quick-category-section-Snacks"', $html);
        $this->assertLessThan(strpos($html, '<section id="quick-category-boxes"'), strpos($html, '<section id="quick-category-offers"'));
        $this->assertStringContainsString('value="' . esc($barcode, 'attr') . '"', $html);
        $this->assertStringContainsString(lang('Receivings.unit_olba') . ' · ' . lang('Sales.quick_offer_pieces', [6]), $html);
        $this->assertStringContainsString('<span class="quick-category-count" dir="ltr">× 2', $html);
        $this->assertLessThan(strpos($html, '<section id="quick-category-section-Snacks"'), strpos($html, '<section id="quick-category-boxes"'));
        $this->assertMatchesRegularExpression('~data-section="quick-category-boxes">\s*<span>' . preg_quote(lang('Sales.quick_boxes'), '~') . '</span><small>1</small>~', $html);
        $this->assertStringContainsString(format_lbp(480000), $html);
        $this->assertStringContainsString(to_currency('5.36'), $html);
        $only_box = view('sales/quick_categories', ['quick_category_items' => [], 'quick_offers' => [], 'quick_boxes' => [$box], 'config' => config(OSPOS::class)->settings]);
        $this->assertStringNotContainsString(lang('Sales.quick_categories_empty'), $only_box);
        $this->assertStringContainsString(lang('Sales.quick_boxes'), $only_box);
        $boxes     = new Item_box();
        $price_box = ['price' => null, 'unit_price' => '0.45', 'quantity' => '12'];
        $this->assertSame(['price' => '5.36', 'price_lbp' => 480000], $boxes->get_till_price($price_box, 89500.0, 2));
        $price_box['price'] = '6.00';
        $this->assertSame(['price' => '6.00', 'price_lbp' => 537000], $boxes->get_till_price($price_box, 89500.0, 2));
        $this->assertSame(['price' => '6.00', 'price_lbp' => null], $boxes->get_till_price($price_box, null, 2));
        $price_box['price'] = null;
        $this->assertNull($boxes->get_till_price($price_box, null, 2));
    }

    public function testSalesPostEditItemIgnoresForgedOfferTermsAndAppliesPercentPerOffer(): void
    {
        [$item_id, $location_id]  = $this->createStockItem();
        $line                     = $this->offerLine('6.000', '0.45', '3.000', '1.12');
        $line['item_id']          = $item_id;
        $line['item_location']    = $location_id;
        $line['line']             = 1;
        $line['offer_discount']   = '0.46';
        $line['total']            = '2.24';
        $line['discounted_total'] = '2.24';
        $line['description']      = '';
        $line['serialnumber']     = '';

        foreach ([
            'percent' => ['10', PERCENT],
        ] as $case => [$discount, $discount_type]) {
            $this->sale_lib->empty_cart();
            $this->sale_lib->set_cart([1 => $line]);
            [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
            $sale_lib->set_cart([1 => $line]);
            $controller = $this->makeSalesController([
                'description'      => 'Forged description',
                'serialnumber'     => 'FORGED',
                'quantity'         => '2',
                'price'            => '888888',
                'discount'         => $discount,
                'discount_type'    => (string) $discount_type,
                'discounted_total' => '1',
                'location'         => '999999',
            ], $sale_lib, 'shop', ['sales_give_discount' => true]);

            $this->invokeUntilRegisterReload($controller, $reload_exception, 'postEditItem', ['1']);

            $edited = $sale_lib->get_cart()[1];
            $this->assertSame('6.000', $edited['quantity'], $case);
            $this->assertSame('0.45', $edited['price'], $case);
            $this->assertSame($location_id, $edited['item_location'], $case);
            $this->assertSame((int) $discount_type, (int) $edited['discount_type'], $case);
            $this->assertSame(180000, get_lbp_cart_totals([1 => $edited], [], '89500')['total'], $case);
        }
    }

    public function testSalesPostEditItemRefusesOfferDiscountWithoutPermissionAndAboveOfferPrice(): void
    {
        [$item_id, $location_id]  = $this->createStockItem();
        $line                     = $this->offerLine('6.000', '0.45', '3.000', '1.12');
        $line['item_id']          = $item_id;
        $line['item_location']    = $location_id;
        $line['line']             = 1;
        $line['offer_discount']   = '0.46';
        $line['total']            = '2.24';
        $line['discounted_total'] = '2.24';
        $line['description']      = '';
        $line['serialnumber']     = '';

        foreach ([
            'without grant'     => ['10', PERCENT, []],
            'above 100 percent' => ['101', PERCENT, ['sales_give_discount' => true]],
        ] as $case => [$discount, $discount_type, $grants]) {
            [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
            $sale_lib->set_cart([1 => $line]);
            $controller = $this->makeSalesController([
                'discount'      => $discount,
                'discount_type' => (string) $discount_type,
            ], $sale_lib, 'shop', $grants);

            $this->invokeUntilRegisterReload($controller, $reload_exception, 'postEditItem', ['1']);

            // 6 x $0.45 - $0.46 for the offers = $2.24.
            $this->assertSame($line + ['exact_total' => '2.24000000'], $sale_lib->get_cart()[1], $case);
        }
    }

    public function testSalesPostAddScansOfferAndSingleSeparatelyAndKeepsOfferDiscountAtZero(): void
    {
        [$item_id, $location_id] = $this->createStockItem('0.45');
        $barcode                 = $this->trackBarcode('scan');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $saved_offer = $this->offer_model->get_offer_by_number($barcode);
        $item_number = (string) $this->database->table('items')->where('item_id', $item_id)->get()->getRow('item_number');
        $this->sale_lib->empty_cart();
        $this->sale_lib->set_customer(70001);
        $this->sale_lib->set_sale_location($location_id);
        $customer = $this->createMock(Customer::class);
        $customer->method('get_info')->willReturn((object) ['discount' => '15', 'discount_type' => PERCENT]);

        foreach ([$barcode, $barcode, $barcode, $item_number] as $scan_index => $scan) {
            if ($scan_index === 2) {
                $this->assertNull($this->offer_model->save_for_item($item_id, [[
                    'offer_id'     => (int) $saved_offer->offer_id,
                    'quantity'     => '3.000',
                    'price'        => '1.20',
                    'offer_number' => $barcode,
                ]]));
            }
            [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
            $sale_lib->set_cart($this->sale_lib->get_cart());
            $sale_lib->set_sale_location($location_id);
            $sale_lib->set_customer($scan_index === 3 ? NEW_ENTRY : 70001);
            $controller = $this->makeSalesController(
                ['item' => $scan],
                $sale_lib,
                'shop',
                ['sales_give_discount' => true],
                $customer,
                $scan_index === 3 ? ['default_sales_discount' => '0'] : [],
            );

            $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');
            $this->sale_lib = $sale_lib;

            $cart = $sale_lib->get_cart();
            if ($scan_index === 0) {
                $this->assertCount(1, $cart);
                $this->assertSame('3.000', $cart[1]['quantity']);
                $this->assertSame('0.00', $cart[1]['discount']);
                $this->assertSame(100000, get_lbp_cart_totals($cart, [], '89500')['total']);
            } elseif ($scan_index === 1) {
                $this->assertCount(1, $cart);
                $this->assertSame(0, bccomp('6.000', (string) $cart[1]['quantity'], 8));
                $this->assertSame(200000, get_lbp_cart_totals($cart, [], '89500')['total']);
            } elseif ($scan_index === 2) {
                $this->assertCount(2, $cart);
                $this->assertSame('1.20', $cart[2]['offer_price']);
                $this->assertSame(307000, get_lbp_cart_totals($cart, [], '89500')['total']);
            } else {
                $this->assertCount(3, $cart);
                $this->assertNull($cart[3]['offer_id']);
                $this->assertSame(347000, get_lbp_cart_totals($cart, [], '89500')['total']);
            }
        }
    }

    public function testSalesPostAddRefusesLiveOffersInReturnModeAndLeavesRemovedOffersUsableAsItems(): void
    {
        [$item_id, $location_id] = $this->createStockItem('0.45');
        $barcode                 = $this->trackBarcode('return-scan');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $this->sale_lib->empty_cart();
        $this->sale_lib->set_sale_location($location_id);
        $this->sale_lib->set_mode('return');
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
        $sale_lib->set_cart([1 => [
            'item_id'             => $item_id,
            'item_location'       => $location_id,
            'line'                => 1,
            'quantity'            => '1.000',
            'price'               => '0.45',
            'discount'            => '0',
            'discount_type'       => PERCENT,
            'discounted_total'    => '0.45',
            'sale_discount_share' => '0.00',
        ]]);
        $sale_lib->set_sale_location($location_id);
        $sale_lib->set_mode('return');
        $before     = $sale_lib->get_cart();
        $controller = $this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', ['sales_return_items' => true]);

        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');
        $this->assertSame($before, $sale_lib->get_cart());

        $this->assertNull($this->offer_model->save_for_item($item_id, []));
        $item_data = ['item_number' => $barcode];
        $this->assertTrue((new Item())->save_value($item_data, $item_id));
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
        $sale_lib->empty_cart();
        $sale_lib->set_sale_location($location_id);
        $sale_lib->set_mode('return');
        $controller = $this->makeSalesController(
            ['item' => $barcode],
            $sale_lib,
            'shop',
            ['sales_return_items' => true, 'sales_return_no_receipt' => true],
        );
        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');

        $cart = $sale_lib->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame(0, bccomp('-1.000', (string) $cart[1]['quantity'], 8));
        $this->assertNull($cart[1]['offer_id']);
    }

    /**
     * Sells and returns an extra barcode through the till and sale save code while changing stock on its one item.
     */
    public function testExtraBarcodeSalesAndReceiptAndLooseReturnsMoveOneItemsStock(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem();
        $barcode                               = $this->trackBarcode('sales-and-returns');
        $this->assertNull((new Item_barcode())->save_changes_for_item($item_id, [$barcode], []));

        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
        $sale_lib->empty_cart();
        $sale_lib->set_sale_location($location_id);
        $sale_lib->set_mode('sale');
        $this->invokeUntilRegisterReload(
            $this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []),
            $reload_exception,
            'postAdd',
        );
        $sold_cart = $sale_lib->get_cart();
        $this->assertCount(1, $sold_cart);
        $this->assertSame($item_id, (int) $sold_cart[1]['item_id']);
        $this->assertSame(0, bccomp('1.000', (string) $sold_cart[1]['quantity'], 8));
        $main_barcode = (string) $this->database->table('items')->select('item_number')->where('item_id', $item_id)->get()->getRow('item_number');
        $this->assertSame($main_barcode, $sold_cart[1]['item_number']);
        $tax_rows = (new Tax_lib())->get_taxes($sold_cart);
        $sale_id  = $this->saveOfferSale($sold_cart, $employee_id, COMPLETED, get_lbp_cart_totals($sold_cart, $tax_rows[1], '89500')['total']);
        $this->assertSame('19.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));
        $this->assertSame($item_id, (int) $this->database->table('sales_items')->select('item_id')->where('sale_id', $sale_id)->get()->getRow('item_id'));

        $this->assertNull((new Item_barcode())->save_changes_for_item($item_id, [], [$barcode]));
        [$new_owner_id, $new_owner_location, $new_owner_employee] = $this->createStockItem();
        $this->assertSame($location_id, $new_owner_location);
        $this->assertSame($employee_id, $new_owner_employee);
        $this->assertNull((new Item_barcode())->save_changes_for_item($new_owner_id, [$barcode], []));
        $this->assertSame($item_id, (int) $this->database->table('sales_items')->select('item_id')->where('sale_id', $sale_id)->get()->getRow('item_id'));
        $report_day = '2036-12-29';
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $report_day . ' 12:00:00']);
        $report_inputs = ['start_date' => $report_day, 'end_date' => $report_day, 'sale_type' => 'complete', 'location_id' => 'all'];
        $this->database->table('items')->where('item_id', $new_owner_id)->update(['name' => 'New barcode owner fixture']);
        $summary_rows = (new Summary_items())->getData($report_inputs);
        $item_name    = (string) $this->database->table('items')->select('name')->where('item_id', $item_id)->get()->getRow('name');
        $this->assertNotSame('New barcode owner fixture', $item_name);
        $this->assertSame([$item_name], array_column($summary_rows, 'name'));
        $detailed = new Detailed_sales();
        $detailed->create($report_inputs + ['definition_ids' => []]);
        $this->assertSame($sale_id, (int) $detailed->getDataBySaleId($sale_id)['sale_id']);
        $detail_lines = array_merge(...array_values($detailed->getData($report_inputs + ['definition_ids' => []])['details']));
        $this->assertSame([$item_name], array_column($detail_lines, 'name'));
        $reprint = new Sale_lib();
        $reprint->empty_cart();
        $reprint->copy_entire_sale($sale_id);
        $reprinted = array_values($reprint->get_cart());
        $this->assertCount(1, $reprinted);
        $this->assertSame($item_id, (int) $reprinted[0]['item_id']);
        $this->assertSame($main_barcode, $reprinted[0]['item_number']);
        $reprint->empty_cart();

        [$new_owner_sale, $new_owner_reload] = $this->makeSaleLibraryStoppingAtReload();
        $new_owner_sale->empty_cart();
        $new_owner_sale->set_sale_location($location_id);
        $new_owner_sale->set_mode('sale');
        $this->invokeUntilRegisterReload(
            $this->makeSalesController(['item' => $barcode], $new_owner_sale, 'shop', []),
            $new_owner_reload,
            'postAdd',
        );
        $new_owner_cart = $new_owner_sale->get_cart();
        $this->assertCount(1, $new_owner_cart);
        $this->assertSame($new_owner_id, (int) $new_owner_cart[1]['item_id']);
        $new_owner_main_barcode = (string) $this->database->table('items')->select('item_number')->where('item_id', $new_owner_id)->get()->getRow('item_number');
        $this->assertSame($new_owner_main_barcode, $new_owner_cart[1]['item_number']);
        $new_owner_taxes = (new Tax_lib())->get_taxes($new_owner_cart);
        $this->saveOfferSale($new_owner_cart, $employee_id, COMPLETED, get_lbp_cart_totals($new_owner_cart, $new_owner_taxes[1], '89500')['total']);
        $this->assertSame('19.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $new_owner_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));

        $receipt_return = new Sale_lib();
        $receipt_return->empty_cart();
        $receipt_return->set_sale_location($location_id);
        $receipt_return->set_mode('return');
        $return_error = null;
        $this->assertTrue($receipt_return->return_entire_sale('POS ' . $sale_id, $return_error));
        $receipt_return_cart = $receipt_return->get_cart();
        $this->assertCount(1, $receipt_return_cart);
        $this->assertSame($item_id, (int) $receipt_return_cart[1]['item_id']);
        $this->assertSame(-1.0, (float) $receipt_return_cart[1]['quantity']);
        $this->saveBarcodeReturn($receipt_return_cart, $employee_id);
        $this->assertSame('20.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));
        $this->assertSame('19.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $new_owner_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));

        [$loose_return, $loose_reload] = $this->makeSaleLibraryStoppingAtReload();
        $loose_return->empty_cart();
        $loose_return->set_sale_location($location_id);
        $loose_return->set_mode('return');
        $this->invokeUntilRegisterReload(
            $this->makeSalesController(
                ['item' => $barcode],
                $loose_return,
                'shop',
                ['sales_return_items' => true, 'sales_return_no_receipt' => true],
            ),
            $loose_reload,
            'postAdd',
        );
        $loose_cart = $loose_return->get_cart();
        $this->assertCount(1, $loose_cart);
        $this->assertSame($new_owner_id, (int) $loose_cart[1]['item_id']);
        $this->assertSame(-1.0, (float) $loose_cart[1]['quantity']);
        $this->saveBarcodeReturn($loose_cart, $employee_id);
        $this->assertSame('20.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $new_owner_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));
    }

    /**
     * Adds a saved box barcode on the shop till at the rounded piece-price total.
     */
    public function testShopSalesTillAddsSavedBoxBarcodeAtRoundedPiecePrice(): void
    {
        [$item_id, $location_id] = $this->createStockItem('0.45');
        $barcode                 = $this->trackBarcode('sales-box-refused');
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '12',
            'box_cost'     => '1.34',
            'price'        => null,
            'offer_number' => $barcode,
        ]], 89500));
        $reload_data                   = null;
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->empty_cart();
        $sale_lib->set_sale_location($location_id);
        $controller = $this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []);

        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');

        $this->assertArrayNotHasKey('error', $reload_data ?? []);
        $this->assertCount(1, $sale_lib->get_cart());
        $box_line = array_values($sale_lib->get_cart())[0];
        $this->assertSame('olba', $box_line['box_kind']);
        $this->assertSame('12.000', number_format((float) $box_line['quantity'], 3, '.', ''));
        $this->assertSame('5.36', $box_line['offer_price']);
        $this->assertSame(480000, get_lbp_cart_totals($sale_lib->get_cart(), [], '89500')['total']);
    }

    /**
     * Shows the same box price in LL and dollars on the quick window as the cart line made by scanning that box.
     */
    public function testQuickBoxPriceMatchesTheScannedCartLine(): void
    {
        $rate = (float) config(OSPOS::class)->settings['lbp_exchange_rate'];

        foreach ([['0.45', '12', null], ['0.45', '12', '537000'], ['0.01', '2', null]] as $case => [$unit_price, $pieces, $price]) {
            [$item_id, $location_id] = $this->createStockItem($unit_price);
            $barcode                 = $this->trackBarcode('quick-box-price-' . $case);
            $this->assertNull((new Item_box())->save_for_item($item_id, [[
                'box_kind'      => 'olba',
                'quantity'      => $pieces,
                'box_cost'      => '0',
                'price'         => $price,
                'offer_number'  => $barcode,
                'show_in_quick' => 1,
            ]], $rate));
            [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
            $sale_lib->empty_cart();
            $sale_lib->set_sale_location($location_id);
            $this->invokeUntilRegisterReload($this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []), $reload_exception, 'postAdd');

            $cart       = $sale_lib->get_cart();
            $line       = array_key_first($cart);
            $quick      = array_column((new Item_box())->get_quick_boxes(), null, 'offer_number')[$barcode];
            $till_price = (new Item_box())->get_till_price($quick, $rate, 2);
            $this->assertSame((float) $cart[$line]['offer_price'], (float) $till_price['price']);
            $this->assertSame((int) get_lbp_cart_totals($cart, [], (string) $rate)['lines'][$line]['price_unit_lbp'], (int) $till_price['price_lbp']);
            $this->assertGreaterThan(0, (float) $till_price['price']);
            $html = view('sales/quick_categories', [
                'quick_category_items' => [],
                'quick_offers'         => [],
                'quick_boxes'          => [$quick + ['till_price' => $till_price]],
                'cart'                 => [],
                'config'               => config(OSPOS::class)->settings,
            ]);
            $this->assertStringContainsString('<strong>' . format_lbp(get_lbp_cart_totals($cart, [], (string) $rate)['lines'][$line]['price_unit_lbp']) . '</strong>', $html);
            $this->assertStringContainsString('<small>' . to_currency($cart[$line]['offer_price']) . '</small>', $html);
        }

        // Two pieces at 1,000 LL become $0.02, which the cart shows as 3,000 LL at this rate.
        $this->assertSame(
            ['price' => '0.02', 'price_lbp' => 3000],
            (new Item_box())->get_till_price(['price' => null, 'unit_price' => '0.01', 'quantity' => '2'], 130000.0, 2),
        );
    }

    /**
     * Keeps small boxes, big boxes, and single pieces on separate shop cart lines with translated box counts.
     */
    public function testShopTillScansBothBoxNamesAndPiecesAsSeparateLines(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '90000';
        [$item_id, $location_id]                            = $this->createStockItem('0.50');
        $small_barcode                                      = $this->trackBarcode('small-box-sale');
        $big_barcode                                        = $this->trackBarcode('big-box-sale');
        $box_model                                          = new Item_box();
        $this->assertNull($box_model->save_for_item($item_id, [
            ['box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => null, 'offer_number' => $small_barcode],
            ['box_kind' => 'box', 'quantity' => '12', 'box_cost' => '0', 'price' => '540000', 'offer_number' => $big_barcode],
        ], 90000));

        $cart = [];

        foreach ([$small_barcode, $small_barcode, $big_barcode] as $barcode) {
            [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload();
            $sale_lib->set_cart($cart);
            $sale_lib->set_mode('sale');
            $sale_lib->set_sale_location($location_id);
            $controller = $this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', [], null, [
                'default_sales_discount' => '0',
                'lbp_exchange_rate'      => '90000',
            ]);
            $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');
            $cart = $sale_lib->get_cart();
        }

        $sale_lib->set_mode('sale');
        $piece_item_id  = (string) $item_id;
        $piece_discount = '0.00';
        $this->assertTrue($sale_lib->add_item($piece_item_id, $location_id, '1.000', $piece_discount, PERCENT));
        $cart = $sale_lib->get_cart();
        $this->assertCount(3, $cart);
        $this->assertSame(['olba', 'box', null], array_values(array_column($cart, 'box_kind')));
        $this->assertSame('12.000', number_format((float) $cart[1]['quantity'], 3, '.', ''));
        $this->assertSame(0, bccomp('3.00', (string) $cart[1]['offer_price'], 8));
        $this->assertSame(0, bccomp('6.00', (string) $cart[2]['offer_price'], 8));
        $this->assertSame(540000, get_lbp_cart_totals([$cart[1]], [], '90000')['total']);
        $this->assertSame([], $this->offer_model->get_for_item($item_id));
        $quick_offer_ids = array_column($this->offer_model->get_quick_offers(), 'offer_id');
        $this->assertNotContains((int) $box_model->get_by_number($big_barcode)['offer_id'], $quick_offer_ids);
        $this->assertNull($this->offer_model->get_label_info((int) $box_model->get_by_number($big_barcode)['offer_id']));
        $this->assertSame($big_barcode, $box_model->get_search_suggestions('big-box-sale')[0]['value']);

        $search_lib = new Sale_lib();
        $search_lib->set_mode('sale');
        $search_controller = $this->makeSalesController([], $search_lib, 'shop', []);
        $request_property  = new ReflectionProperty(SalesController::class, 'request');
        $request_property->getValue($search_controller)->setGlobal('get', ['term' => 'Offer sale fixture']);
        ob_start();

        try {
            $search_controller->getItemSearch();
            $suggestions_json = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $suggestions = json_decode((string) $suggestions_json, true);
        $this->assertIsArray($suggestions);
        $box_suggestions = array_values(array_filter($suggestions, static fn (array $suggestion): bool => ($suggestion['kind'] ?? null) === 'box'));
        $this->assertEqualsCanonicalizing([$small_barcode, $big_barcode], array_column($box_suggestions, 'value'));

        $language             = service('language');
        $request              = service('request');
        $saved_locale         = $language->getLocale();
        $saved_request_locale = $request->getLocale();

        try {
            foreach (['ar-LB' => '2 علبة × 6', 'en' => '2 Small box × 6'] as $locale => $expected) {
                $language->setLocale($locale);
                $request->setLocale($locale);
                $display = preg_replace('/[\x{2066}\x{2069}]/u', '', sale_line_display_quantity($cart[1]));
                $this->assertSame($expected, $display, $locale);
                $summary = view('sales/offer_summary', ['item' => $cart[1]]);
                $this->assertStringContainsString(esc(lang('Receivings.unit_olba')), $summary, $locale);
                $receipt_data = [
                    'transaction_time'     => '28/12/2026 12:00:00',
                    'sale_id'              => 'POS 1',
                    'sale_id_num'          => 1,
                    'invoice_number'       => '',
                    'employee'             => 'Test employee',
                    'cart'                 => [$cart[1]],
                    'discount'             => 0.0,
                    'prediscount_subtotal' => 0.0,
                    'subtotal'             => 0.0,
                    'taxes'                => [],
                    'total'                => 0.0,
                    'lbp_total'            => 0,
                    'payments'             => [],
                    'amount_change'        => 0.0,
                    'barcode'              => '',
                    'config'               => config(OSPOS::class)->settings,
                ];
                $receipt = view('sales/receipt_default', $receipt_data);
                $receipt = preg_replace('/[\x{2066}\x{2069}]/u', '', $receipt);
                $this->assertStringContainsString($expected, $receipt, $locale);
            }
        } finally {
            $language->setLocale($saved_locale);
            $request->setLocale($saved_request_locale);
        }
    }

    /**
     * Saves box totals once, applies tax and both discounts, and restores held or completed box snapshots after removal.
     */
    public function testBoxSaleDiscountTaxReportsAndReprintsKeepSavedTerms(): void
    {
        config(OSPOS::class)->settings = array_replace(config(OSPOS::class)->settings, [
            'lbp_exchange_rate'         => '90000',
            'tax_included'              => false,
            'use_destination_based_tax' => false,
            'default_tax_1_name'        => '',
            'default_tax_1_rate'        => '',
            'date_or_time_format'       => '',
        ]);
        [$item_id, $location_id, $employee_id] = $this->createStockItem('0.50');
        $this->database->table('items')->where('item_id', $item_id)->update(['taxable' => 1]);
        $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'Box sale TVA', 'percent' => '11']);
        $small_barcode = $this->trackBarcode('report-small-box');
        $big_barcode   = $this->trackBarcode('report-big-box');
        $box_model     = new Item_box();
        $this->assertNull($box_model->save_for_item($item_id, [
            ['box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => null, 'offer_number' => $small_barcode],
            ['box_kind' => 'box', 'quantity' => '12', 'box_cost' => '0', 'price' => '540000', 'offer_number' => $big_barcode],
        ], 90000));
        $small = $box_model->get_by_number($small_barcode);
        $big   = $box_model->get_by_number($big_barcode);
        $this->assertNotNull($small);
        $this->assertNotNull($big);

        $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->update(['quantity' => 100]);
        $this->sale_lib = new Sale_lib();
        $this->sale_lib->empty_cart();
        $this->sale_lib->set_mode('sale');
        $this->sale_lib->set_sale_location($location_id);
        $small_item_id  = (string) $item_id;
        $small_discount = '10';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $small_item_id,
            item_location: $location_id,
            quantity: '12.000',
            discount: $small_discount,
            discount_type: PERCENT,
            offer: [
                'offer_id'       => (int) $small['offer_id'],
                'offer_quantity' => (string) $small['quantity'],
                'offer_price'    => '3.00',
                'box_kind'       => 'olba',
            ],
        ));
        $big_item_id  = (string) $item_id;
        $big_discount = '0';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $big_item_id,
            item_location: $location_id,
            quantity: '12.000',
            discount: $big_discount,
            discount_type: PERCENT,
            offer: [
                'offer_id'       => (int) $big['offer_id'],
                'offer_quantity' => (string) $big['quantity'],
                'offer_price'    => (string) $big['price'],
                'box_kind'       => 'box',
            ],
        ));
        $piece_item_id  = (string) $item_id;
        $piece_discount = '0';
        $this->assertTrue($this->sale_lib->add_item($piece_item_id, $location_id, '1.000', $piece_discount, PERCENT));
        $this->sale_lib->set_sale_discount('5', PERCENT);

        $cart     = $this->sale_lib->get_cart();
        $tax_rows = (new Tax_lib())->get_taxes($cart);
        $this->assertNotEmpty($tax_rows[0]);
        $this->assertGreaterThan(0, (float) ($cart[1]['sale_discount_share'] ?? 0));
        $this->assertSame(60, $this->moneyInCents($this->sale_lib->get_cart_item_discount($cart[1])));
        $tax_total = array_sum(array_map(static fn (array $tax): float => (float) $tax['sale_tax_amount'], $tax_rows[0]));
        $this->assertGreaterThan(0, $tax_total);
        $totals    = $this->sale_lib->get_totals($tax_rows[0]);
        $lbp_total = get_lbp_cart_totals($cart, $tax_rows[1], '90000')['total'];
        $held_id   = $this->saveOfferSale($cart, $employee_id, SUSPENDED, $lbp_total, '5', PERCENT);

        $this->assertNull($box_model->save_for_item($item_id, [[
            'offer_id'     => (int) $small['offer_id'],
            'box_kind'     => 'olba',
            'quantity'     => '8',
            'box_cost'     => '0',
            'price'        => '900000',
            'offer_number' => $small_barcode,
        ]], 90000));
        $this->sale_lib->copy_entire_sale($held_id);
        $resumed_cart = $this->sale_lib->get_cart();
        $this->assertSame('olba', $resumed_cart[1]['box_kind']);
        $this->assertSame('6.000', number_format((float) $resumed_cart[1]['offer_quantity'], 3, '.', ''));
        $this->assertSame(0, bccomp('3.00', (string) $resumed_cart[1]['offer_price'], 8));
        $this->assertSame('box', $resumed_cart[2]['box_kind']);
        $this->assertSame(0, bccomp('6.00', (string) $resumed_cart[2]['offer_price'], 8));

        $resume_taxes  = (new Tax_lib())->get_taxes($resumed_cart);
        $resume_totals = $this->sale_lib->get_totals($resume_taxes[0]);
        $resume_lbp    = get_lbp_cart_totals($resumed_cart, $resume_taxes[1], '90000')['total'];
        $completed_id  = $this->saveOfferSale($resumed_cart, $employee_id, COMPLETED, $resume_lbp, '5', PERCENT, [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => (string) $resume_totals['total'],
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]]);
        $report_day = '2035-06-28';
        $this->database->table('sales')->where('sale_id', $completed_id)->update(['sale_time' => $report_day . ' 12:00:00']);
        $saved_lines = $this->database->table('sales_items')->where('sale_id', $completed_id)->orderBy('line')->get()->getResultArray();
        $this->assertSame(['olba', 'box', null], array_column($saved_lines, 'box_kind'));
        $this->assertSame(0, bccomp('5.00', (string) array_sum(array_map(static fn (array $line): float => (float) $line['item_cost_price'] * (float) $line['quantity_purchased'], $saved_lines)), 2));
        $this->assertSame('75.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));

        $inputs        = ['start_date' => $report_day, 'end_date' => $report_day, 'sale_type' => 'complete', 'location_id' => 'all'];
        $summary_sales = (new Summary_sales())->getData($inputs);
        $this->assertCount(1, $summary_sales);
        $this->assertSame($this->moneyInCents($resume_totals['total']), $this->moneyInCents($summary_sales[0]['total']));
        $summary_item = (new Summary_items())->getData($inputs)[0];
        $this->assertSame($this->moneyInCents($resume_totals['total']), $this->moneyInCents($summary_item['total']));
        $this->assertSame(500, $this->moneyInCents($summary_item['cost']));
        $detailed = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $detail_data        = $detailed->getData($inputs + ['definition_ids' => []]);
        $detail_lines       = array_values($detail_data['details'])[0];
        $display_quantities = array_map(
            static fn (string $quantity): string => (string) preg_replace('/[\x{2066}\x{2069}]/u', '', $quantity),
            array_column($detail_lines, 'display_quantity'),
        );
        $this->assertCount(3, $detail_lines);
        $this->assertContains('2 ' . lang('Receivings.unit_olba') . ' × 6', $display_quantities);
        $this->assertContains('1 ' . lang('Receivings.unit_box') . ' × 12', $display_quantities);
        $this->assertContains('1.000', $display_quantities);
        $report_tax = array_sum(array_map(static fn (array $tax): float => (float) $tax['tax'], (new Summary_taxes())->getData($inputs)));
        $this->assertSame($this->moneyInCents($tax_total), $this->moneyInCents($report_tax));
        $discount_report = (new Summary_discounts())->getData($inputs + ['discount_type' => PERCENT]);
        $this->assertSame(60, $this->moneyInCents(array_sum(array_map(static fn (array $discount): float => (float) $discount['total'], $discount_report))));

        $this->assertNull($box_model->save_for_item($item_id, [], 90000));
        $this->sale_lib->copy_entire_sale($completed_id);
        $reprinted_cart = $this->sale_lib->get_cart();
        $this->assertSame('olba', $reprinted_cart[1]['box_kind']);
        $this->assertSame(0, bccomp('3.00', (string) $reprinted_cart[1]['offer_price'], 8));
        $this->assertSame('box', $reprinted_cart[2]['box_kind']);
        $this->assertSame(0, bccomp('6.00', (string) $reprinted_cart[2]['offer_price'], 8));
    }

    /**
     * Sells and returns the piece that now owns a barcode a removed box used before.
     */
    public function testARemovedBoxDoesNotBlockTheItemThatNowOwnsItsBarcode(): void
    {
        [$item_id, $location_id] = $this->createStockItem('0.50');
        $barcode                 = $this->trackBarcode('box-now-piece');
        $box                     = new Item_box();
        $this->assertNull($box->save_for_item($item_id, [[
            'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => null, 'offer_number' => $barcode,
        ]], 90000));
        $this->assertNull($box->save_for_item($item_id, [], 90000));

        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_sale_location($location_id);
        $this->invokeUntilRegisterReload($this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []), $reload, 'postAdd');
        $this->assertSame(lang('Items.box_removed'), $reload_data['error']);

        $this->database->table('items')->where('item_id', $item_id)->update(['item_number' => $barcode]);
        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->empty_cart();
        $sale_lib->set_sale_location($location_id);
        $this->invokeUntilRegisterReload($this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []), $reload, 'postAdd');
        $this->assertArrayNotHasKey('error', $reload_data ?? []);
        $line = array_values($sale_lib->get_cart())[0];
        $this->assertNull($line['box_kind']);
        $this->assertSame(1.0, (float) $line['quantity']);
    }

    /**
     * Sells a box from the item that owns it, even when another item's barcode is that item's number.
     */
    public function testBoxIsSoldFromItsOwnItemAndBlocksSwitchingToReturn(): void
    {
        [$owner, $location_id] = $this->createStockItem('0.50');
        [$twin]                = $this->createStockItem('0.50');
        $this->database->table('items')->where('item_id', $twin)->update(['item_number' => (string) $owner]);
        $barcode = $this->trackBarcode('box-id-twin');
        $this->assertNull((new Item_box())->save_for_item($owner, [[
            'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => null, 'offer_number' => $barcode,
        ]], 90000));

        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->empty_cart();
        $sale_lib->set_mode('sale');
        $sale_lib->set_sale_location($location_id);
        $this->invokeUntilRegisterReload($this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []), $reload, 'postAdd');
        $this->assertSame($owner, (int) array_values($sale_lib->get_cart())[0]['item_id']);

        $this->invokeUntilRegisterReload($this->makeSalesController(['mode' => 'return'], $sale_lib, 'shop', ['sales_return_items' => true]), $reload, 'postChangeMode');
        $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error']);
        $this->assertSame('sale', $sale_lib->get_mode());
    }

    #[DataProvider('shopModeChangeSignCases')]
    public function testShopModeChangeRefusesToMixSoldAndReturnedLineKinds(string $kind, string $current_mode, string $next_mode, string $quantity): void
    {
        $line = ['item_id' => 7, 'quantity' => $quantity];
        if ($kind === 'offer') {
            $line['offer_id'] = 3;
        } elseif ($kind === 'box') {
            $line['box_kind'] = 'olba';
        }

        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_cart([1 => $line]);
        $sale_lib->set_mode($current_mode);
        $sale_lib->set_sale_type(match ($current_mode) {
            'return'     => SALE_TYPE_RETURN,
            'sale_quote' => SALE_TYPE_QUOTE,
            default      => SALE_TYPE_POS,
        });
        $sale_lib->add_payment(lang('Sales.cash'), '2.00');
        $cart_before      = $sale_lib->get_cart();
        $payments_before  = $sale_lib->get_payments();
        $sale_type_before = $sale_lib->get_sale_type();

        $controller = $this->makeSalesController(['mode' => $next_mode], $sale_lib, 'shop', ['sales_return_items' => true]);
        $this->invokeUntilRegisterReload($controller, $reload, 'postChangeMode');

        $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error']);
        $this->assertSame($cart_before, $sale_lib->get_cart());
        $this->assertSame($current_mode, $sale_lib->get_mode());
        $this->assertSame($sale_type_before, $sale_lib->get_sale_type());
        $this->assertSame($payments_before, $sale_lib->get_payments());
    }

    public static function shopModeChangeSignCases(): array
    {
        $cases = [];

        foreach (['piece', 'offer', 'box'] as $kind) {
            $cases[$kind . ' sold to return']    = [$kind, 'sale', 'return', '1'];
            $cases[$kind . ' returned to sale']  = [$kind, 'return', 'sale', '-1'];
            $cases[$kind . ' returned to quote'] = [$kind, 'return', 'sale_quote', '-1'];
        }

        return $cases;
    }

    public function testShopModeChangeAllowsSameModeAndAnEmptyCart(): void
    {
        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_cart([1 => ['item_id' => 7, 'quantity' => '-1']]);
        $sale_lib->set_mode('sale');
        $sale_lib->set_sale_type(SALE_TYPE_POS);
        $sale_lib->add_payment(lang('Sales.cash'), '2.00');
        $cart_before = $sale_lib->get_cart();
        $controller  = $this->makeSalesController(['mode' => 'sale'], $sale_lib, 'shop', ['sales_return_items' => true]);
        $this->invokeUntilRegisterReload($controller, $reload, 'postChangeMode');
        $this->assertArrayNotHasKey('error', $reload_data ?? []);
        $this->assertSame($cart_before, $sale_lib->get_cart());
        $this->assertSame('sale', $sale_lib->get_mode());

        $reload_data = null;
        $sale_lib->empty_cart();
        $sale_lib->set_mode('sale');
        $controller = $this->makeSalesController(['mode' => 'return'], $sale_lib, 'shop', ['sales_return_items' => true]);
        $this->invokeUntilRegisterReload($controller, $reload, 'postChangeMode');
        $this->assertArrayNotHasKey('error', $reload_data ?? []);
        $this->assertSame([], $sale_lib->get_cart());
        $this->assertSame('return', $sale_lib->get_mode());
    }

    public function testRestaurantBoxModeChangeKeepsItsExistingRefusal(): void
    {
        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_cart([1 => ['item_id' => 7, 'box_kind' => 'olba', 'quantity' => '6']]);
        $sale_lib->set_mode('sale');
        $controller = $this->makeSalesController(['mode' => 'return'], $sale_lib, 'restaurant', ['sales_return_items' => true]);
        $this->invokeUntilRegisterReload($controller, $reload, 'postChangeMode');

        $this->assertSame(lang('Items.box_remove_before_return'), $reload_data['error']);
        $this->assertSame('sale', $sale_lib->get_mode());
        $this->assertSame('6', $sale_lib->get_cart()[1]['quantity']);
    }

    public function testShopPostAddRefusesAQuantityTokenWithTheWrongModeSign(): void
    {
        [$item_id, $location_id] = $this->createStockItem();
        $item_number             = (string) $this->database->table('items')->where('item_id', $item_id)->get()->getRow('item_number');

        foreach (['sale', 'sale_quote', 'return'] as $mode) {
            $reload_data         = null;
            [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
            $sale_lib->empty_cart();
            $sale_lib->set_sale_location($location_id);
            $sale_lib->set_mode($mode);
            $sale_lib->set_sale_type(match ($mode) {
                'sale_quote' => SALE_TYPE_QUOTE,
                'return'     => SALE_TYPE_RETURN,
                default      => SALE_TYPE_POS,
            });
            $sale_lib->add_payment(lang('Sales.cash'), '2.00');
            $payments_before  = $sale_lib->get_payments();
            $sale_type_before = $sale_lib->get_sale_type();
            $controller       = $this->makeSalesController(
                ['item' => $item_number],
                $sale_lib,
                'shop',
                ['sales_return_items' => true, 'sales_return_no_receipt' => true],
            );
            $token_lib = new class () extends Token_lib {
                public function parse_barcode(?string &$quantity, ?string &$price, ?string &$item_id_or_number_or_item_kit_or_receipt): void
                {
                    $quantity = '-1';
                }
            };
            $this->setControllerProperty($controller, 'token_lib', $token_lib);

            $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

            $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error'], $mode);
            $this->assertSame([], $sale_lib->get_cart(), $mode);
            $this->assertSame($mode, $sale_lib->get_mode(), $mode);
            $this->assertSame($sale_type_before, $sale_lib->get_sale_type(), $mode);
            $this->assertSame($payments_before, $sale_lib->get_payments(), $mode);
        }

        $reload_data               = null;
        [$restaurant_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $restaurant_lib->set_sale_location($location_id);
        $restaurant_lib->set_mode('sale');
        $restaurant_controller = $this->makeSalesController(
            ['item' => $item_number],
            $restaurant_lib,
            'restaurant',
            ['sales_return_items' => true, 'sales_return_no_receipt' => true],
        );
        $token_lib = new class () extends Token_lib {
            public function parse_barcode(?string &$quantity, ?string &$price, ?string &$item_id_or_number_or_item_kit_or_receipt): void
            {
                $quantity = '-1';
            }
        };
        $this->setControllerProperty($restaurant_controller, 'token_lib', $token_lib);
        $this->invokeUntilRegisterReload($restaurant_controller, $reload, 'postAdd');

        $this->assertArrayNotHasKey('error', $reload_data ?? []);
        $this->assertSame('-1', $restaurant_lib->get_cart()[1]['quantity']);
    }

    public function testShopPostAddRefusesPieceOfferBoxAndKitLinesThatWouldMixTheCart(): void
    {
        [$item_id, $location_id] = $this->createStockItem();
        $item_number             = (string) $this->database->table('items')->where('item_id', $item_id)->get()->getRow('item_number');
        $offer_barcode           = $this->trackBarcode('mix-offer');
        $box_barcode             = $this->trackBarcode('mix-box');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity' => '3.000', 'price' => '1.20', 'offer_number' => $offer_barcode,
        ]]));
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => '540000', 'offer_number' => $box_barcode,
        ]], 90000));

        $kit = $this->createMock(Item_kit::class);
        $kit->method('is_valid_item_kit')->willReturn(true);
        $kit->method('get_info')->willReturn((object) [
            'kit_item_id'       => '',
            'price_option'      => PRICE_OPTION_ALL,
            'print_option'      => PRINT_ALL,
            'kit_discount_type' => PERCENT,
            'kit_discount'      => '0',
        ]);

        $cases = [
            ['piece sale into return cart', $item_number, 'sale', '-1'],
            ['piece return into sale cart', $item_number, 'return', '1'],
            ['offer into return cart', $offer_barcode, 'sale', '-1'],
            ['box into return cart', $box_barcode, 'sale', '-1'],
            ['box return into sale cart', $box_barcode, 'return', '1'],
            ['kit into return cart', 'KIT 77', 'sale', '-1'],
            ['kit return into sale cart', 'KIT 77', 'return', '1'],
        ];

        foreach ($cases as [$label, $scan, $mode, $existing_quantity]) {
            $reload_data         = null;
            [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
            $sale_lib->set_sale_location($location_id);
            $sale_lib->set_mode($mode);
            $sale_lib->set_sale_type($mode === 'return' ? SALE_TYPE_RETURN : ($mode === 'sale_quote' ? SALE_TYPE_QUOTE : SALE_TYPE_POS));
            $sale_lib->set_cart([1 => ['item_id' => 99, 'quantity' => $existing_quantity]]);
            $sale_lib->add_payment(lang('Sales.cash'), '2.00');
            $mode_before      = $sale_lib->get_mode();
            $sale_type_before = $sale_lib->get_sale_type();
            $cart_before      = $sale_lib->get_cart();
            $payments_before  = $sale_lib->get_payments();
            $controller       = $this->makeSalesController(
                ['item' => $scan],
                $sale_lib,
                'shop',
                ['sales_return_items' => true, 'sales_return_no_receipt' => true],
            );
            if (str_contains($label, 'kit')) {
                $this->setControllerProperty($controller, 'item_kit', $kit);
            }

            $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

            $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error'], $label);
            $this->assertSame($cart_before, $sale_lib->get_cart(), $label);
            $this->assertSame($payments_before, $sale_lib->get_payments(), $label);
            $this->assertSame($mode_before, $sale_lib->get_mode(), $label);
            $this->assertSame($sale_type_before, $sale_lib->get_sale_type(), $label);
        }
    }

    /**
     * Refuses a shop kit with a negative part, because it would put sold and returned lines in one cart.
     */
    public function testShopPostAddRefusesAKitWithANegativePart(): void
    {
        [$item_id, $location_id] = $this->createStockItem();
        $kit                     = $this->createMock(Item_kit::class);
        $kit->method('is_valid_item_kit')->willReturn(true);
        $kit->method('get_info')->willReturn((object) [
            'kit_item_id'       => '',
            'price_option'      => PRICE_OPTION_ALL,
            'print_option'      => PRINT_ALL,
            'kit_discount_type' => PERCENT,
            'kit_discount'      => '0',
        ]);
        $this->database->table('item_kits')->insert(['name' => 'Negative part kit', 'description' => '', 'item_kit_number' => null]);
        $kit_id = (int) $this->database->insertID();

        try {
            $this->database->table('item_kit_items')->insert(['item_kit_id' => $kit_id, 'item_id' => $item_id, 'quantity' => '-1', 'kit_sequence' => 1]);
            $reload_data         = null;
            [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
            $sale_lib->set_sale_location($location_id);
            $sale_lib->set_mode('sale');
            $controller = $this->makeSalesController(['item' => 'KIT ' . $kit_id], $sale_lib, 'shop', ['sales_return_items' => true, 'sales_return_no_receipt' => true]);
            $this->setControllerProperty($controller, 'item_kit', $kit);

            $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

            $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error']);
            $this->assertSame([], $sale_lib->get_cart());
        } finally {
            $this->database->table('item_kit_items')->where('item_kit_id', $kit_id)->delete();
            $this->database->table('item_kits')->where('item_kit_id', $kit_id)->delete();
        }
    }

    public function testShopPostAddRefusesReceiptScanWhenCartHasSoldLines(): void
    {
        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_mode('return');
        $sale_lib->set_sale_type(SALE_TYPE_RETURN);
        $sale_lib->set_cart([1 => ['item_id' => 7, 'quantity' => '1']]);
        $sale_lib->add_payment(lang('Sales.cash'), '-2.00');
        $cart_before     = $sale_lib->get_cart();
        $payments_before = $sale_lib->get_payments();
        $sale            = $this->createMock(Sale::class);
        $sale->expects($this->once())->method('is_valid_receipt')->with('POS 123')->willReturn(true);
        $controller = $this->makeSalesController(['item' => 'POS 123'], $sale_lib, 'shop', ['sales_return_items' => true]);
        $this->setControllerProperty($controller, 'sale', $sale);

        $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

        $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error']);
        $this->assertSame($cart_before, $sale_lib->get_cart());
        $this->assertSame($payments_before, $sale_lib->get_payments());
        $this->assertSame('return', $sale_lib->get_mode());
        $this->assertSame(SALE_TYPE_RETURN, $sale_lib->get_sale_type());
    }

    /**
     * Refuses both receipt and loose return mixing in the shop while leaving the existing cart and payments intact.
     */
    public function testShopPostAddRefusesReceiptAndLooseReturnMixingBothWays(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem();
        $item_number                           = (string) $this->database->table('items')->where('item_id', $item_id)->get()->getRow('item_number');
        $box_barcode                           = $this->trackBarcode('linked-return-box-mix');
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '0',
            'price'        => '540000',
            'offer_number' => $box_barcode,
        ]], 90000));
        $kit = $this->createMock(Item_kit::class);
        $kit->method('is_valid_item_kit')->willReturn(true);
        $kit->method('get_info')->willReturn((object) [
            'kit_item_id'       => '',
            'price_option'      => PRICE_OPTION_ALL,
            'print_option'      => PRINT_ALL,
            'kit_discount_type' => PERCENT,
            'kit_discount'      => '0',
        ]);

        foreach ([$item_number, $box_barcode, 'KIT 77'] as $scan) {
            $reload_data         = null;
            [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
            $sale_lib->set_mode('return');
            $sale_lib->set_sale_type(SALE_TYPE_RETURN);
            $sale_lib->set_sale_location($location_id);
            $sale_lib->set_cart([1 => [
                'item_id'          => $item_id,
                'quantity'         => '-1.000',
                'price'            => '-10.00',
                'discounted_total' => '-10.00',
                'return_sale_id'   => 90001,
                'return_line'      => 1,
            ]]);
            $sale_lib->add_payment(lang('Sales.cash'), '-2.00');
            $cart_before     = $sale_lib->get_cart();
            $payments_before = $sale_lib->get_payments();
            $controller      = $this->makeSalesController(
                ['item' => $scan],
                $sale_lib,
                'shop',
                ['sales_return_items' => true, 'sales_return_no_receipt' => true],
            );
            if ($scan === 'KIT 77') {
                $this->setControllerProperty($controller, 'item_kit', $kit);
            }

            $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

            $this->assertSame(lang('Sales.receipt_and_loose_returns_mixed'), $reload_data['error'], $scan);
            $this->assertSame($cart_before, $sale_lib->get_cart(), $scan);
            $this->assertSame($payments_before, $sale_lib->get_payments(), $scan);
        }

        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_mode('return');
        $sale_lib->set_sale_type(SALE_TYPE_RETURN);
        $sale_lib->set_sale_location($location_id);
        $sale_lib->set_cart([1 => [
            'item_id'          => $item_id,
            'quantity'         => '-1.000',
            'price'            => '10.00',
            'discounted_total' => '-10.00',
        ]]);
        $sale_lib->add_payment(lang('Sales.cash'), '-2.00');
        $cart_before     = $sale_lib->get_cart();
        $payments_before = $sale_lib->get_payments();
        $sale            = $this->createMock(Sale::class);
        $sale->expects($this->once())->method('is_valid_receipt')->with('POS 123')->willReturn(true);
        $sale->expects($this->never())->method('get_returnable_sale_data');
        $controller = $this->makeSalesController(['item' => 'POS 123'], $sale_lib, 'shop', ['sales_return_items' => true]);
        $this->setControllerProperty($controller, 'sale', $sale);

        $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

        $this->assertSame(lang('Sales.receipt_and_loose_returns_mixed'), $reload_data['error']);
        $this->assertSame($cart_before, $sale_lib->get_cart());
        $this->assertSame($payments_before, $sale_lib->get_payments());
    }

    /**
     * Scanning a second receipt still replaces existing linked return lines in the shop.
     */
    public function testShopReceiptScanReplacesExistingLinkedReturnLines(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem();
        $source                                = new Sale_lib();
        $source->set_sale_location($location_id);
        $source_item_id  = (string) $item_id;
        $source_discount = '0';
        $this->assertTrue($source->add_item($source_item_id, $location_id, '1.000', $source_discount, PERCENT));
        $source_cart = $source->get_cart();
        $source_id   = $this->saveOfferSale($source_cart, $employee_id, COMPLETED, get_lbp_cart_totals($source_cart, [], '89500')['total']);

        $reload_data         = null;
        [$sale_lib, $reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_mode('return');
        $sale_lib->set_sale_type(SALE_TYPE_RETURN);
        $sale_lib->set_sale_location($location_id);
        $sale_lib->set_cart([1 => [
            'item_id'          => $item_id,
            'quantity'         => '-1.000',
            'price'            => '-10.00',
            'discounted_total' => '-10.00',
            'return_sale_id'   => $source_id + 100,
            'return_line'      => 1,
        ]]);
        $controller = $this->makeSalesController(['item' => 'POS ' . $source_id], $sale_lib, 'shop', ['sales_return_items' => true]);

        $this->invokeUntilRegisterReload($controller, $reload, 'postAdd');

        $this->assertArrayNotHasKey('error', $reload_data ?? []);
        $this->assertSame([$source_id], array_values(array_unique(array_column($sale_lib->get_cart(), 'return_sale_id'))));
    }

    /**
     * Refuses to sell a saved box once its item no longer keeps stock, because the sale would not take its pieces out.
     */
    public function testBoxOfAnItemWithoutStockIsRefused(): void
    {
        [$item_id, $location_id] = $this->createStockItem('0.45');
        $barcode                 = $this->trackBarcode('no-stock-box');
        $this->assertNull((new Item_box())->save_for_item($item_id, [['box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => null, 'offer_number' => $barcode]], 90000));
        $this->database->table('items')->where('item_id', $item_id)->update(['stock_type' => HAS_NO_STOCK]);
        $reload_data                   = null;
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->empty_cart();
        $sale_lib->set_mode('sale');
        $sale_lib->set_sale_location($location_id);
        $this->invokeUntilRegisterReload($this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []), $reload_exception, 'postAdd');
        $this->assertSame(lang('Sales.unable_to_add_item'), $reload_data['error']);
        $this->assertSame([], $sale_lib->get_cart());
    }

    /**
     * Requires no-receipt permission for shop box scans, adds whole boxes at their current prices, and keeps restaurant scans unknown.
     */
    public function testNoReceiptBoxReturnsRequirePermissionAndUseCurrentPrice(): void
    {
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '90000';
        [$item_id, $location_id]                            = $this->createStockItem('0.45');
        $priced_barcode                                     = $this->trackBarcode('box-return-priced');
        $derived_barcode                                    = $this->trackBarcode('box-return-derived');
        $box                                                = new Item_box();
        $this->assertNull($box->save_for_item($item_id, [
            ['box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => '269100', 'offer_number' => $priced_barcode],
            ['box_kind' => 'box', 'quantity' => '12', 'box_cost' => '0', 'price' => null, 'offer_number' => $derived_barcode],
        ], 90000));

        $reload_data                   = null;
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_mode('return');
        $sale_lib->set_sale_location($location_id);
        $controller = $this->makeSalesController(['item' => $priced_barcode], $sale_lib, 'shop', ['sales_return_items' => true]);
        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');
        $this->assertSame(lang('Sales.return_no_receipt_not_allowed'), $reload_data['error']);
        $this->assertSame([], $sale_lib->get_cart());

        $sale_lib->set_mode('return');
        $sale_lib->set_sale_location($location_id);

        foreach ([$priced_barcode, $priced_barcode, $derived_barcode] as $barcode) {
            $reload_data = null;
            $controller  = $this->makeSalesController(
                ['item' => $barcode],
                $sale_lib,
                'shop',
                ['sales_return_items' => true, 'sales_return_no_receipt' => true],
                null,
                ['lbp_exchange_rate' => '90000'],
            );
            $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');
        }

        $cart = array_values($sale_lib->get_cart());
        $this->assertCount(2, $cart);
        $this->assertSame(['olba', 'box'], array_column($cart, 'box_kind'));
        $this->assertSame(['-12.00000000', '-12.00000000'], array_column($cart, 'quantity'));
        $this->assertSame(0, bccomp('2.99', (string) $cart[0]['offer_price'], 2));
        $rounded_piece_lbp  = round_lbp_to_thousand(0.45 * 90000);
        $expected_box_price = lbp_to_dollar_string((string) ($rounded_piece_lbp * 12), '90000', null, true, 2);
        $this->assertSame(0, bccomp($expected_box_price, (string) $cart[1]['offer_price'], 2));

        $before_discount = $sale_lib->get_cart();
        $reload_data     = null;
        $this->invokeUntilRegisterReload($this->makeSalesController(['discount' => '-100', 'discount_type' => (string) PERCENT], $sale_lib, 'shop', ['sales_return_items' => true, 'sales_return_no_receipt' => true, 'sales_discounts' => true]), $reload_exception, 'postEditItem', [(string) array_key_first($before_discount)]);
        $this->assertSame(lang('Sales.error_editing_item'), $reload_data['error']);
        $this->assertSame($before_discount, $sale_lib->get_cart());

        foreach (['sale', 'sale_quote'] as $other_mode) {
            $reload_data = null;
            $this->invokeUntilRegisterReload($this->makeSalesController(['mode' => $other_mode], $sale_lib, 'shop', ['sales_return_items' => true]), $reload_exception, 'postChangeMode');
            $this->assertSame(lang('Sales.sold_returned_items_mixed'), $reload_data['error']);
            $this->assertSame('return', $sale_lib->get_mode());
        }

        $restaurant_barcode = $this->trackBarcode('restaurant-box-unknown');
        $this->assertNull($box->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '0',
            'price'        => null,
            'offer_number' => $restaurant_barcode,
        ]], 90000));
        $reload_data                          = null;
        [$restaurant_lib, $restaurant_reload] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $restaurant_lib->empty_cart();
        $restaurant_lib->set_mode('sale');
        $restaurant_controller = $this->makeSalesController(['item' => $restaurant_barcode], $restaurant_lib, 'restaurant', []);
        $this->invokeUntilRegisterReload($restaurant_controller, $restaurant_reload, 'postAdd');
        $this->assertSame(lang('Sales.item_not_found', [isolate_direction($restaurant_barcode)]), $reload_data['error']);
        $this->assertSame([], $restaurant_lib->get_cart());
    }

    /**
     * Returns boxes with pieces from a mixed shop receipt, keeps offer refusal text, and leaves the restaurant receipt result unchanged.
     */
    public function testMixedReceiptReturnsShopBoxesAndPiecesButSkipsOffers(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem('0.45');
        $box_barcode                           = $this->trackBarcode('mixed-return-box');
        $offer_barcode                         = $this->trackBarcode('mixed-return-offer');
        $box_model                             = new Item_box();
        $this->assertNull($box_model->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '0',
            'price'        => '270000',
            'offer_number' => $box_barcode,
        ]], 90000));
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3',
            'price'        => '1.25',
            'offer_number' => $offer_barcode,
        ]]));
        $box   = $box_model->get_by_number($box_barcode);
        $offer = $this->offer_model->get_offer_by_number($offer_barcode);

        $source = new Sale_lib();
        $source->set_mode('sale');
        $source->set_sale_location($location_id);
        $box_item_id  = (string) $item_id;
        $box_discount = '0';
        $this->assertTrue($source->add_item($box_item_id, $location_id, '6.000', $box_discount, PERCENT, offer: [
            'offer_id'       => (int) $box['offer_id'],
            'offer_quantity' => '6',
            'offer_price'    => '3.00',
            'box_kind'       => 'olba',
        ]));
        $piece_item_id  = (string) $item_id;
        $piece_discount = '0';
        $this->assertTrue($source->add_item($piece_item_id, $location_id, '1.000', $piece_discount, PERCENT));
        $offer_item_id  = (string) $item_id;
        $offer_discount = '0';
        $this->assertTrue($source->add_item($offer_item_id, $location_id, '3.000', $offer_discount, PERCENT, offer: [
            'offer_id'       => (int) $offer->offer_id,
            'offer_quantity' => (string) $offer->quantity,
            'offer_price'    => (string) $offer->price,
        ]));
        $source_cart = $source->get_cart();
        $sale_id     = $this->saveOfferSale($source_cart, $employee_id, COMPLETED, get_lbp_cart_totals($source_cart, [], '89500')['total']);

        $return_error = null;
        $source->set_mode('return');
        $this->assertTrue($source->return_entire_sale('POS ' . $sale_id, $return_error));
        $this->assertSame('offer_return_skipped', $return_error);
        $shop_return = array_values($source->get_cart());
        $this->assertCount(2, $shop_return);
        $box_return   = array_values(array_filter($shop_return, static fn (array $line): bool => ($line['box_kind'] ?? null) === 'olba'))[0];
        $piece_return = array_values(array_filter($shop_return, static fn (array $line): bool => ($line['box_kind'] ?? null) === null))[0];
        $this->assertSame('-6.00000000', $box_return['quantity']);
        $this->assertSame(0, bccomp('-3.00', (string) $box_return['discounted_total'], 2));
        $this->assertSame('-1.00000000', $piece_return['quantity']);
        $this->assertSame($sale_id, (int) $box_return['return_sale_id']);
        $this->assertSame(1, (int) $box_return['return_line']);

        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $restaurant                                   = new Sale_lib();
        $restaurant->set_mode('return');
        $return_error = null;
        $this->assertTrue($restaurant->return_entire_sale('POS ' . $sale_id, $return_error));
        $this->assertSame('box_offer_return_skipped', $return_error);
        $restaurant_return = array_values($restaurant->get_cart());
        $this->assertCount(1, $restaurant_return);
        $this->assertNull($restaurant_return[0]['box_kind']);
        $this->assertSame('-1.00000000', $restaurant_return[0]['quantity']);
    }

    /**
     * Returns a changed or removed shop box at its saved price and allocates the source discount remainder to the final box return.
     */
    public function testShopReceiptBoxReturnsKeepSavedTermsAndRefundEveryBoxExactly(): void
    {
        config(OSPOS::class)->settings = array_replace(config(OSPOS::class)->settings, [
            'lbp_exchange_rate' => '90000',
            'till_layout'       => 'shop',
            'tax_included'      => false,
        ]);
        [$item_id, $location_id, $employee_id] = $this->createStockItem('0.45');
        $this->database->table('items')->where('item_id', $item_id)->update(['taxable' => 1]);
        $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'Box return TVA', 'percent' => '11']);
        $barcode   = $this->trackBarcode('receipt-box-return');
        $box_model = new Item_box();
        $this->assertNull($box_model->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '0',
            'price'        => '269100',
            'offer_number' => $barcode,
        ]], 90000));
        $box = $box_model->get_by_number($barcode);
        $this->assertNotNull($box);

        $source = new Sale_lib();
        $source->empty_cart();
        $source->set_mode('sale');
        $source->set_sale_location($location_id);
        $box_item_id  = (string) $item_id;
        $box_discount = '10';
        $this->assertTrue($source->add_item(
            item_id: $box_item_id,
            item_location: $location_id,
            quantity: '18.000',
            discount: $box_discount,
            discount_type: PERCENT,
            offer: [
                'offer_id'       => (int) $box['offer_id'],
                'offer_quantity' => '6',
                'offer_price'    => '2.99',
                'box_kind'       => 'olba',
            ],
        ));
        $source->set_sale_discount('7', PERCENT);
        $source_cart     = $source->get_cart();
        $source_taxes    = (new Tax_lib())->get_taxes($source_cart);
        $source_totals   = $source->get_totals($source_taxes[0]);
        $source_lbp      = get_lbp_cart_totals($source_cart, $source_taxes[1], '90000')['total'];
        $source_discount = $source->get_sale_discount_details('90000');
        $sale_id         = $this->saveOfferSale(
            $source_cart,
            $employee_id,
            COMPLETED,
            $source_lbp,
            $source_discount['value'],
            $source_discount['type'],
        );
        $source_share = (string) array_values($source_cart)[0]['sale_discount_share'];
        $this->assertSame(1, bccomp($source_share, '0', 2));
        $this->assertNotSame(0, bccomp(bcmul(bcdiv($source_share, '3', 2), '3', 2), $source_share, 2), 'The discount must not divide evenly over three boxes.');
        $this->assertSame(90000.0, (float) $this->database->table('sales')->select('lbp_exchange_rate')->where('sale_id', $sale_id)->get()->getRow()->lbp_exchange_rate);
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
        $this->assertNull($box_model->save_for_item($item_id, [[
            'offer_id'     => (int) $box['offer_id'],
            'box_kind'     => 'olba',
            'quantity'     => '8',
            'box_cost'     => '0',
            'price'        => '360000',
            'offer_number' => $barcode,
        ]], 90000));
        $this->assertSame(8.0, (float) $box_model->get_by_number($barcode)['quantity']);

        $held_return = new Sale_lib();
        $held_return->set_mode('return');
        $held_return->set_sale_type(SALE_TYPE_RETURN);
        $held_return->set_sale_location($location_id);
        $this->assertTrue($held_return->return_entire_sale('POS ' . $sale_id));
        $held_line = array_values($held_return->get_cart())[0];
        $this->assertSame(90000.0, $held_line['return_lbp_rate']);
        $held_return->edit_item((string) $held_line['line'], (string) $held_line['description'], (string) $held_line['serialnumber'], '-6.000', (string) $held_line['discount'], (int) $held_line['discount_type'], (string) $held_line['price']);
        $held_cart     = $held_return->get_cart();
        $held_status   = (string) SUSPENDED;
        $held_taxes    = [[], []];
        $held_discount = $held_return->get_sale_discount_details('90000');
        $held_id       = (new Sale())->save_value(
            NEW_ENTRY,
            $held_status,
            $held_cart,
            NEW_ENTRY,
            $employee_id,
            'Held whole box return test',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            [],
            null,
            $held_taxes,
            null,
            null,
            $held_discount['value'],
            $held_discount['type'],
        );
        $this->assertGreaterThan(0, $held_id);
        $this->test_sale_ids[] = $held_id;
        $resumed_return        = new Sale_lib();
        $resumed_return->set_mode('return');
        $resumed_return->copy_entire_sale($held_id);
        $resumed_line = array_values($resumed_return->get_cart())[0];
        $this->assertSame('olba', $resumed_line['box_kind']);
        $this->assertSame(90000.0, $resumed_line['return_lbp_rate']);
        $this->assertSame(-6.0, (float) $resumed_line['quantity']);
        $this->assertSame(18.0, (float) $resumed_line['return_quantity_limit']);

        $returned_total = '0.00';
        $returned_share = '0.00';
        $returned_lbp   = 0;
        $return_ids     = [];

        for ($return_number = 0; $return_number < 3; $return_number++) {
            $return_lib = new Sale_lib();
            $return_lib->set_mode('return');
            $return_lib->set_sale_type(SALE_TYPE_RETURN);
            $return_lib->set_sale_location($location_id);
            $return_error = null;
            $this->assertTrue($return_lib->return_entire_sale('POS ' . $sale_id, $return_error));
            $this->assertNull($return_error);
            $return_line = array_values($return_lib->get_cart())[0];
            $this->assertSame('olba', $return_line['box_kind']);
            $this->assertSame('6.000', number_format((float) $return_line['offer_quantity'], 3, '.', ''));
            $this->assertSame(0, bccomp('2.99', (string) $return_line['offer_price'], 2));
            $this->assertSame(-6.0 * (3 - $return_number), (float) $return_line['quantity']);
            $return_lib->edit_item(
                (string) $return_line['line'],
                (string) $return_line['description'],
                (string) $return_line['serialnumber'],
                '-6.000',
                (string) $return_line['discount'],
                (int) $return_line['discount_type'],
                (string) $return_line['price'],
            );

            $return_cart    = $return_lib->get_cart();
            $return_line    = array_values($return_cart)[0];
            $returned_share = bcadd($returned_share, (string) $return_line['sale_discount_share'], 2);
            $return_taxes   = (new Tax_lib())->get_taxes($return_cart);
            $return_totals  = $return_lib->get_totals($return_taxes[0]);
            $return_lbp     = get_lbp_cart_totals($return_cart, $return_taxes[1], '90000')['total'];
            $this->assertSame($return_lbp, get_lbp_cart_totals($return_cart, $return_taxes[1], '100000')['total']);
            $returned_total = bcadd($returned_total, (string) $return_totals['total'], 2);
            $returned_lbp += $return_lbp;

            $return_status   = (string) COMPLETED;
            $return_discount = $return_lib->get_sale_discount_details('90000');
            $return_id       = (new Sale())->save_value(
                NEW_ENTRY,
                $return_status,
                $return_cart,
                NEW_ENTRY,
                $employee_id,
                'Whole box return test',
                null,
                null,
                null,
                SALE_TYPE_RETURN,
                [],
                null,
                $return_taxes,
                $return_lbp,
                90000.0,
                $return_discount['value'],
                $return_discount['type'],
            );
            $this->assertGreaterThan(0, $return_id);
            $this->test_sale_ids[] = $return_id;
            $return_ids[]          = $return_id;
            if (count($return_ids) === 1) {
                $this->assertNull($box_model->save_for_item($item_id, [], 90000));
            }
        }

        $this->assertSame(bcsub('0', $source_share, 2), $returned_share);
        $this->assertLessThanOrEqual(0.0101, abs((float) $source_totals['total'] + (float) $returned_total), 'Only the VAT rounding of separate receipts may differ.');
        $this->assertLessThanOrEqual(1500, abs($source_lbp + $returned_lbp), 'Each return receipt rounds to a full thousand on its own.');
        $this->assertSame('20.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));
        $this->assertSame('empty', (new Sale())->get_returnable_sale_data($sale_id, true)['reason']);

        foreach ($return_ids as $completed_id) {
            $reprint = new Sale_lib();
            $reprint->set_mode('return');
            $reprint->copy_entire_sale($completed_id);
            $saved_share    = (new Sale())->get_sale_items_ordered($completed_id)->getRow()->sale_discount_share;
            $reprinted_line = array_values($reprint->get_cart())[0];
            $this->assertSame(0, bccomp((string) $saved_share, (string) $reprinted_line['sale_discount_share'], 2), 'A completed return keeps its saved discount share.');
            $this->assertNull($reprinted_line['return_lbp_rate'], 'A completed return keeps its own saved exchange rate.');
        }

        $saved_return = (new Sale())->get_sale_items_ordered($return_ids[2])->getRow();
        $this->assertNotNull($saved_return);
        $report_line = add_report_display_quantities([get_object_vars($saved_return)])[0];
        $this->assertSame('-1 ' . lang('Receivings.unit_olba') . ' × 6', preg_replace('/[\x{2066}\x{2069}]/u', '', $report_line['display_quantity']));

        $reopened = new Sale_lib();
        $reopened->set_mode('return');
        $reopened->copy_entire_sale($return_ids[2]);
        $reopened_line = array_values($reopened->get_cart())[0];
        $this->assertSame('olba', $reopened_line['box_kind']);
        $this->assertSame(-6.0, (float) $reopened_line['quantity']);
        $this->assertSame(6.0, (float) $reopened_line['return_quantity_limit']);
        $this->assertSame(0, bccomp('2.99', (string) $reopened_line['offer_price'], 2));
        $receipt = view('sales/receipt_default', [
            'transaction_time'     => '28/12/2026 12:00:00',
            'sale_id'              => 'POS ' . $return_ids[2],
            'sale_id_num'          => $return_ids[2],
            'invoice_number'       => '',
            'employee'             => 'Test employee',
            'cart'                 => [$reopened_line],
            'discount'             => 0.0,
            'prediscount_subtotal' => 0.0,
            'subtotal'             => 0.0,
            'taxes'                => [],
            'total'                => 0.0,
            'lbp_total'            => 0,
            'payments'             => [],
            'amount_change'        => 0.0,
            'barcode'              => '',
            'config'               => config(OSPOS::class)->settings,
        ]);
        $this->assertStringContainsString('-1 ' . lang('Receivings.unit_olba') . ' × 6', preg_replace('/[\x{2066}\x{2069}]/u', '', $receipt));
    }

    /**
     * Refuses zero and fractional shop box lines for linked, no-receipt, and held returns at sale-save time.
     */
    public function testSaleSaveRefusesZeroAndPartialBoxReturnQuantities(): void
    {
        [$item_id, $location_id, $employee_id] = $this->createStockItem('0.45');
        $barcode                               = $this->trackBarcode('box-return-whole-save');
        $box                                   = new Item_box();
        $this->assertNull($box->save_for_item($item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '0',
            'price'        => '270000',
            'offer_number' => $barcode,
        ]], 90000));
        $box_row = $box->get_by_number($barcode);
        $source  = new Sale_lib();
        $source->set_mode('sale');
        $source->set_sale_location($location_id);
        $item_id_text = (string) $item_id;
        $box_discount = '0';
        $this->assertTrue($source->add_item($item_id_text, $location_id, '12.000', $box_discount, PERCENT, offer: [
            'offer_id'       => (int) $box_row['offer_id'],
            'offer_quantity' => '6',
            'offer_price'    => '3.00',
            'box_kind'       => 'olba',
        ]));
        $source_cart = $source->get_cart();
        $sale_id     = $this->saveOfferSale($source_cart, $employee_id, COMPLETED, get_lbp_cart_totals($source_cart, [], '90000')['total']);

        $return_lib = new Sale_lib();
        $return_lib->set_mode('return');
        $return_lib->set_sale_location($location_id);
        $this->assertTrue($return_lib->return_entire_sale('POS ' . $sale_id));
        $return_line                   = array_values($return_lib->get_cart())[0];
        $reload_data                   = null;
        [$edit_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $edit_lib->set_cart($return_lib->get_cart());
        $edit_lib->set_mode('return');
        $before_edit = $edit_lib->get_cart();

        foreach (['1.5', '0', 'text', '3'] as $bad_count) {
            $reload_data = null;
            $controller  = $this->makeSalesController(['quantity' => $bad_count], $edit_lib, 'shop', ['sales_return_items' => true]);
            $this->invokeUntilRegisterReload($controller, $reload_exception, 'postEditItem', ['1']);
            $this->assertSame(lang('Items.box_return_quantity_invalid'), $reload_data['error']);
            $this->assertSame($before_edit, $edit_lib->get_cart());
        }

        foreach (['-3.000', '0.000', '-18.000'] as $bad_quantity) {
            $invalid_line                   = $return_line;
            $invalid_line['quantity']       = $bad_quantity;
            $invalid_line['line']           = 1;
            $invalid_line['offer_discount'] = $return_lib->calculate_offer_discount($bad_quantity, (string) $return_line['price'], (string) $return_line['offer_quantity'], (string) $return_line['offer_price']);
            $invalid_status                 = (string) COMPLETED;
            $invalid_lines                  = [1 => $invalid_line];
            $invalid_taxes                  = [[], []];
            $result                         = (new Sale())->save_value(
                NEW_ENTRY,
                $invalid_status,
                $invalid_lines,
                NEW_ENTRY,
                $employee_id,
                'Invalid partial box return test',
                null,
                null,
                null,
                SALE_TYPE_RETURN,
                [],
                null,
                $invalid_taxes,
            );
            $this->assertSame(Sale::RETURN_LINK_INVALID, $result, $bad_quantity);
        }

        $unlinked_line = $return_line;
        unset($unlinked_line['return_sale_id'], $unlinked_line['return_line'], $unlinked_line['return_quantity_limit']);
        $unlinked_line['quantity'] = '-3.000';
        $held_status               = (string) SUSPENDED;
        $unlinked_lines            = [1 => $unlinked_line];
        $held_taxes                = [[], []];
        $held_result               = (new Sale())->save_value(
            NEW_ENTRY,
            $held_status,
            $unlinked_lines,
            NEW_ENTRY,
            $employee_id,
            'Invalid held partial box return test',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            [],
            null,
            $held_taxes,
        );
        $this->assertSame(Sale::RETURN_LINK_INVALID, $held_result);

        $unlinked_lines[1]['quantity']                = '-6.000';
        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $this->assertSame(Sale::RETURN_LINK_INVALID, (new Sale())->save_value(NEW_ENTRY, $held_status, $unlinked_lines, NEW_ENTRY, $employee_id, 'Restaurant box return test', null, null, null, SALE_TYPE_RETURN, [], null, $held_taxes));
    }

    /**
     * Adds the saved box marker idempotently, drops only that marker on rollback, and restores it on the next upgrade.
     */
    public function testSalesItemBoxMigrationRunsUpTwiceDownAndUp(): void
    {
        $migration = $this->salesItemBoxesMigration();
        $this->database->resetDataCache();
        if ($this->database->table('sales_items')->where('box_kind IS NOT NULL', null, false)->countAllResults() > 0) {
            $this->markTestSkipped('Rolling back would remove existing box sale history from the test database.');
        }

        $migration->up();
        $migration->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('box_kind', 'sales_items'));
        $migration->down();
        $migration->down();
        $this->database->resetDataCache();
        $this->assertFalse($this->database->fieldExists('box_kind', 'sales_items'));
        $this->assertTrue($this->database->tableExists('item_offers'));
        $migration->up();
        $migration->up();
        $this->database->resetDataCache();
        $this->assertTrue($this->database->fieldExists('box_kind', 'sales_items'));
    }

    public function testRestaurantPostAddTreatsAnOfferBarcodeAsUnknown(): void
    {
        [$item_id] = $this->createStockItem('0.45');
        $barcode   = $this->trackBarcode('restaurant');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $reload_data                                  = null;
        [$sale_lib, $reload_exception]                = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->empty_cart();
        $controller = $this->makeSalesController(['item' => $barcode], $sale_lib, 'restaurant', []);

        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');

        // The message names what was scanned (#356).
        $this->assertSame(lang('Sales.item_not_found', [isolate_direction($barcode)]), $reload_data['error']);
        $this->assertSame([], $sale_lib->get_cart());
    }

    public function testItemsPostSaveRejectsOfferBarcodesThatDifferOnlyByCase(): void
    {
        $upper_barcode = 'ABC-1';
        if ($this->offer_model->get_barcode_owner($upper_barcode) !== null) {
            $upper_barcode .= '-' . bin2hex(random_bytes(4));
        }
        $lower_barcode = strtolower($upper_barcode);
        $item_name     = 'Case-colliding offer barcodes';
        $response      = $this->saveItemThroughController($this->itemSavePost([
            'name'   => $item_name,
            'offers' => [
                ['quantity' => '3', 'price_lbp' => '100000', 'offer_number' => $upper_barcode],
                ['quantity' => '4', 'price_lbp' => '150000', 'offer_number' => $lower_barcode],
            ],
        ]));

        $this->assertFalse($response['success']);
        $this->assertSame(lang('Items.offer_row_error', [2, lang('Items.offer_barcode_duplicate')]), $response['message']);
        $this->assertSame(0, $this->database->table('items')->where('name', $item_name)->countAllResults());
        $this->assertSame(0, $this->database->table('item_offers')->where('offer_number', $upper_barcode)->countAllResults());
    }

    public function testSalesPostAddShowsDifferentErrorsForRemovedOffersAndDeletedOfferItems(): void
    {
        [$item_id, $location_id] = $this->createStockItem();
        $barcode                 = $this->trackBarcode('post-add-errors');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));

        $this->database->table('items')->where('item_id', $item_id)->update(['deleted' => 1]);
        $reload_data                   = null;
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_sale_location($location_id);
        $controller = $this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []);
        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');

        $this->assertSame(lang('Items.offer_item_deleted'), $reload_data['error']);
        $this->assertSame([], $sale_lib->get_cart());

        $this->database->table('items')->where('item_id', $item_id)->update(['deleted' => 0]);
        $this->assertNull($this->offer_model->save_for_item($item_id, []));
        $reload_data                   = null;
        [$sale_lib, $reload_exception] = $this->makeSaleLibraryStoppingAtReload($reload_data);
        $sale_lib->set_sale_location($location_id);
        $controller = $this->makeSalesController(['item' => $barcode], $sale_lib, 'shop', []);
        $this->invokeUntilRegisterReload($controller, $reload_exception, 'postAdd');

        $this->assertSame(lang('Items.offer_removed'), $reload_data['error']);
        $this->assertSame([], $sale_lib->get_cart());
    }

    public function testItemsPostSaveCreatesUpdatesSwapsAndReusesOfferBarcodesAtomically(): void
    {
        $barcode_a = $this->trackBarcode('form-a');
        $barcode_b = $this->trackBarcode('form-b');
        $response  = $this->saveItemThroughController($this->itemSavePost([
            'name'       => 'Item form offer fixture',
            'cost_price' => '20000',
            'unit_price' => '40000',
            'offers'     => [
                ['quantity' => '3', 'price_lbp' => '100000', 'offer_number' => $barcode_a],
                ['quantity' => '4', 'price_lbp' => '150000', 'offer_number' => $barcode_b],
            ],
        ]));

        $this->assertTrue($response['success'], $response['message'] ?? 'New item with offers should save.');
        $item_id               = (int) $response['id'];
        $this->test_item_ids[] = $item_id;
        $offers                = $this->offer_model->get_for_item($item_id);
        $this->assertCount(2, $offers);
        $offer_a = array_values(array_filter($offers, static fn (array $row): bool => $row['offer_number'] === $barcode_a))[0];
        $offer_b = array_values(array_filter($offers, static fn (array $row): bool => $row['offer_number'] === $barcode_b))[0];
        $this->assertSame('1.12', $offer_a['price']);

        config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
        $response                                           = $this->saveItemThroughController($this->itemSavePost([
            'name'       => 'Item form offer fixture updated',
            'cost_price' => '20000',
            'unit_price' => '40000',
            'offers'     => [
                ['offer_id' => (string) $offer_a['offer_id'], 'quantity' => '3', 'price_lbp' => '112000', 'offer_number' => $barcode_b],
                ['offer_id' => (string) $offer_b['offer_id'], 'quantity' => '4', 'price_lbp' => '150000', 'offer_number' => $barcode_a],
            ],
        ]), $item_id);
        $this->assertTrue($response['success'], $response['message'] ?? 'Offer barcodes should swap in one save.');
        $offers             = $this->offer_model->get_for_item($item_id);
        $offer_a_after_swap = array_values(array_filter($offers, static fn (array $row): bool => $row['offer_number'] === $barcode_a))[0];
        $offer_b_after_swap = array_values(array_filter($offers, static fn (array $row): bool => $row['offer_number'] === $barcode_b))[0];
        $this->assertSame('4.000', $offer_a_after_swap['quantity']);
        $this->assertSame('1.50', $offer_a_after_swap['price']);
        $this->assertSame('3.000', $offer_b_after_swap['quantity']);
        $this->assertSame('1.12', $offer_b_after_swap['price'], 'Saving an unchanged 112,000 LL amount at a 100,000 rate keeps its stored dollars.');

        $response = $this->saveItemThroughController($this->itemSavePost([
            'name'       => 'Item form offer fixture re-added',
            'cost_price' => '20000',
            'unit_price' => '40000',
            'offers'     => [
                ['quantity' => '3', 'price_lbp' => '112000', 'offer_number' => $barcode_b],
            ],
        ]), $item_id);
        $this->assertTrue($response['success'], $response['message'] ?? 'A removed barcode should be reusable in the same save.');
        $active = $this->offer_model->get_for_item($item_id);
        $this->assertCount(1, $active);
        $this->assertSame($barcode_b, $active[0]['offer_number']);
        $this->assertSame((int) $offer_b['offer_id'], (int) $active[0]['offer_id']);
        $this->assertSame('1.12', $active[0]['price']);
    }

    public function testItemsPostSaveRollsBackItemAndOffersWhenAnyOfferRowIsInvalid(): void
    {
        $item_id   = $this->createPlainItem('Offer atomic validation item');
        $barcode_a = $this->trackBarcode('atomic-a');
        $barcode_b = $this->trackBarcode('atomic-b');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode_a,
        ]]));
        $original_item   = $this->database->table('items')->where('item_id', $item_id)->get()->getRowArray();
        $original_offers = $this->offer_model->get_for_item($item_id);
        $response        = $this->saveItemThroughController($this->itemSavePost([
            'name'       => 'Must roll back with offer validation',
            'cost_price' => '20000',
            'unit_price' => '40000',
            'offers'     => [
                ['offer_id' => (string) $original_offers[0]['offer_id'], 'quantity' => '3', 'price_lbp' => '100000', 'offer_number' => $barcode_a],
                ['quantity' => '4', 'price_lbp' => '150000', 'offer_number' => 'invalid barcode'],
            ],
        ]), $item_id);

        $this->assertFalse($response['success']);
        $this->assertSame($original_item['name'], $this->database->table('items')->where('item_id', $item_id)->get()->getRow('name'));
        $this->assertSame($original_offers, $this->offer_model->get_for_item($item_id));

        $other_item_id = $this->createPlainItem('Foreign offer target');
        $before        = $this->database->table('items')->where('item_id', $other_item_id)->get()->getRow('name');
        $foreign       = $this->saveItemThroughController($this->itemSavePost([
            'name'   => 'Foreign offer ID must roll back',
            'offers' => [[
                'offer_id'     => (string) $original_offers[0]['offer_id'],
                'quantity'     => '3',
                'price_lbp'    => '100000',
                'offer_number' => $barcode_b,
            ]],
        ]), $other_item_id);
        $this->assertFalse($foreign['success']);
        $this->assertSame($before, $this->database->table('items')->where('item_id', $other_item_id)->get()->getRow('name'));
        $this->assertSame([], $this->offer_model->get_for_item($other_item_id));
        $this->assertSame($original_offers, $this->offer_model->get_for_item($item_id));
    }

    public function testItemsPostSaveRejectsOfferRowsForNonNormalTemporaryAndSerializedItems(): void
    {
        $item_count = $this->database->table('items')->countAllResults();
        $cases      = [
            'amount entry' => [(string) ITEM_AMOUNT_ENTRY, false],
            'temporary'    => [(string) ITEM_TEMP, false],
            'kit'          => [(string) ITEM_KIT, false],
            'serialized'   => [(string) ITEM, true],
        ];

        foreach ($cases as $case => [$item_type, $serialized]) {
            $post = $this->itemSavePost([
                'name'      => 'Rejected ' . $case . ' offer item',
                'item_type' => $item_type,
                'offers'    => [[
                    'quantity'     => '3',
                    'price_lbp'    => '100000',
                    'offer_number' => $this->trackBarcode('refused-' . str_replace(' ', '-', $case)),
                ]],
            ]);
            if ($serialized) {
                $post['is_serialized'] = '1';
            }

            $response = $this->saveItemThroughController($post);
            $this->assertFalse($response['success'], $case);
            $this->assertSame(lang('Items.offer_item_type_error'), $response['message'], $case);
        }

        $this->assertSame($item_count, $this->database->table('items')->countAllResults());
    }

    /**
     * Leaves restaurant item saves unchanged when callers include shop-only offer or box fields.
     */
    public function testRestaurantItemsPostSaveIgnoresPostedOffers(): void
    {
        $barcode  = $this->trackBarcode('restaurant-form');
        $response = $this->saveItemThroughController($this->itemSavePost([
            'name'       => 'Restaurant item ignores offer data',
            'cost_price' => '90000',
            'boxes'      => [[
                'box_kind'     => 'olba',
                'quantity'     => '12',
                'cost_lbp'     => '120000',
                'price_lbp'    => '',
                'offer_number' => $this->trackBarcode('restaurant-box-form'),
            ]],
            'offers' => [[
                'quantity'     => '3',
                'price_lbp'    => '100000',
                'offer_number' => $barcode,
            ]],
        ]), NEW_ENTRY, 'restaurant');

        $this->assertTrue($response['success'], $response['message'] ?? 'Restaurant item should save without shop offer data.');
        $this->test_item_ids[] = (int) $response['id'];
        $this->assertSame([], $this->offer_model->get_for_item((int) $response['id']));
        $this->assertSame([], (new Item_box())->get_for_item((int) $response['id']));
        $this->assertSame('1.01', (string) $this->database->table('items')->select('cost_price')->where('item_id', (int) $response['id'])->get()->getRow()->cost_price);
    }

    /**
     * Saves a shop box without changing offer reads, derives an untouched piece cost, and ignores boxes in restaurant saves.
     */
    public function testShopItemFormSavesBoxesSeparatelyAndRestaurantIgnoresPostedBoxes(): void
    {
        session()->set('person_id', 1);
        $box_barcode   = $this->trackBarcode('box-form');
        $offer_barcode = $this->trackBarcode('offer-next-to-box');
        $piece_barcode = $this->trackBarcode('piece-next-to-box');
        $post          = $this->itemSavePost([
            'name'                        => 'Item form with saved box',
            'item_number'                 => $piece_barcode,
            'stock_type'                  => (string) HAS_STOCK,
            'cost_price'                  => '0',
            'box_cost_piece_cost_touched' => '0',
            'boxes'                       => [[
                'box_kind'     => 'olba',
                'quantity'     => '12',
                'cost_lbp'     => '120000',
                'price_lbp'    => '',
                'offer_number' => $box_barcode,
            ]],
        ]);
        $response = $this->saveItemThroughController($post);
        $this->assertTrue($response['success'], $response['message'] ?? 'A valid shop item box should save.');
        $item_id               = (int) $response['id'];
        $this->test_item_ids[] = $item_id;

        $boxes = (new Item_box())->get_for_item($item_id);
        $this->assertCount(1, $boxes);
        $this->assertSame('olba', $boxes[0]['box_kind']);
        $this->assertSame('12.000', number_format((float) $boxes[0]['quantity'], 3, '.', ''));
        $this->assertSame('1.34', $boxes[0]['box_cost']);
        $this->assertNull($boxes[0]['price']);
        $this->assertSame('0.11', (string) $this->database->table('items')->select('cost_price')->where('item_id', $item_id)->get()->getRow()->cost_price);
        $item_audit     = $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->orderBy('audit_id', 'DESC')->get()->getRowArray();
        $audited_values = json_decode((string) ($item_audit['new_values'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('olba', $audited_values['boxes'][0]['box_kind']);
        $this->assertSame($box_barcode, $audited_values['boxes'][0]['offer_number']);

        $post['boxes'][0]['offer_id'] = (string) $boxes[0]['offer_id'];
        $unchanged                    = $this->saveItemThroughController($post, $item_id);
        $this->assertTrue($unchanged['success'], $unchanged['message'] ?? 'The unchanged box should save again.');
        $this->assertSame('1.34', (new Item_box())->get_for_item($item_id)[0]['box_cost']);

        // A form opened before another PC changed the boxes must not undo that change.
        $old_version = (new Item_box())->get_version((new Item_box())->get_for_item($item_id));
        $this->database->table('item_offers')->where('offer_number', $box_barcode)->update(['box_cost' => '2.00']);
        $stale = $this->saveItemThroughController(['boxes_version' => $old_version] + $post, $item_id);
        $this->assertFalse($stale['success']);
        $this->assertSame(lang('Items.boxes_changed_elsewhere'), $stale['message']);
        $this->assertSame('2.00', (new Item_box())->get_for_item($item_id)[0]['box_cost']);
        $current = $this->saveItemThroughController(['boxes_version' => (new Item_box())->get_version((new Item_box())->get_for_item($item_id))] + $post, $item_id);
        $this->assertTrue($current['success'], $current['message'] ?? 'A current form should save.');

        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3',
            'price'        => '2.24',
            'offer_number' => $offer_barcode,
        ]]));
        $this->assertCount(1, $this->offer_model->get_for_item($item_id));
        $this->assertNull($this->offer_model->get_live_offer($box_barcode));
        $this->assertNull($this->offer_model->get_label_info((int) $boxes[0]['offer_id']));
        $this->assertSame([], $this->offer_model->get_receiving_search_suggestions($box_barcode));
        $this->assertNotContains($box_barcode, array_column($this->offer_model->get_quick_offers(), 'offer_number'));
        $box_suggestions = (new Item_box())->get_search_suggestions($piece_barcode);
        $this->assertCount(1, $box_suggestions);
        $this->assertSame($box_barcode, $box_suggestions[0]['value']);

        $html = view('items/boxes_fields', [
            'box_rows'                  => [array_merge($boxes[0], ['show_in_quick' => 1])],
            'lbp_rate'                  => 89500.0,
            'show_boxes'                => true,
            'is_new_item'               => false,
            'receiving_scanned_barcode' => '',
            'receiving_box_full_code'   => '',
        ]);
        $this->assertStringContainsString(lang('Items.box_add'), $html);
        $this->assertStringContainsString(lang('Items.box_kind_olba'), $html);
        $this->assertStringContainsString(lang('Items.box_kind_box'), $html);
        $this->assertStringContainsString('name="boxes[0][show_in_quick]" value="1" checked', $html);
        $this->assertStringContainsString(lang('Items.show_in_quick_categories'), $html);
        $blank_html = view('items/boxes_fields', [
            'box_rows'                  => [[]], 'lbp_rate' => 89500.0, 'show_boxes' => true, 'is_new_item' => true,
            'receiving_scanned_barcode' => '', 'receiving_box_full_code' => '',
        ]);
        $this->assertMatchesRegularExpression('/name="boxes\[0\]\[show_in_quick\]" value="1"(?! checked)/', $blank_html);

        $restaurant_barcode = $this->trackBarcode('restaurant-box-ignored');
        $restaurant         = $this->saveItemThroughController($this->itemSavePost([
            'name'  => 'Restaurant ignores saved boxes',
            'boxes' => [[
                'box_kind'     => 'box',
                'quantity'     => '24',
                'cost_lbp'     => '240000',
                'price_lbp'    => '',
                'offer_number' => $restaurant_barcode,
            ]],
        ]), NEW_ENTRY, 'restaurant');
        $this->assertTrue($restaurant['success'], $restaurant['message'] ?? 'Restaurant item save should ignore posted boxes.');
        $this->test_item_ids[] = (int) $restaurant['id'];
        $this->assertSame([], (new Item_box())->get_for_item((int) $restaurant['id']));
    }

    /**
     * Gives two empty box barcodes different generated numbers, keeps them on the next save, and replaces only a cleared one.
     */
    public function testShopItemFormGeneratesEmptyBoxBarcodes(): void
    {
        $box_model = new Item_box();
        $row       = static fn (string $kind, string $pieces, string $barcode = ''): array => [
            'box_kind'     => $kind,
            'quantity'     => $pieces,
            'cost_lbp'     => '120000',
            'price_lbp'    => '540000',
            'offer_number' => $barcode,
        ];
        $empty_row = ['box_kind' => '', 'quantity' => '', 'cost_lbp' => '', 'price_lbp' => '', 'offer_number' => ''];
        $notice    = static fn (array $box): string => lang('Items.box_barcode_created_automatically', [lang('Items.box_kind_' . $box['box_kind']), (string) (int) $box['quantity'], $box['offer_number']]);

        $main     = $this->trackBarcode('generated-box-main');
        $queries  = [];
        $listener = static function (object $query) use (&$queries): void {
            $queries[] = $query->getQuery();
        };
        // Without a main barcode or automatic main barcodes, only the empty boxes need the ownership lock.
        $settings                                                   = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['barcode_generate_if_empty'] = '0';
        Events::on('DBQuery', $listener);

        try {
            $created = $this->saveItemThroughController($this->itemSavePost([
                'name'  => 'Generated box barcodes',
                'boxes' => [$row('olba', '6'), $row('box', '12')],
            ]));
        } finally {
            Events::removeListener('DBQuery', $listener);
            config(OSPOS::class)->settings = $settings;
        }
        $this->assertTrue($created['success'], $created['message'] ?? 'Boxes without barcodes should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;
        $boxes                 = $box_model->get_for_item($item_id);
        $numbers               = array_column($boxes, 'offer_number');
        array_push($this->test_barcodes, ...$numbers);
        $this->assertCount(2, array_unique($numbers));

        foreach ($numbers as $number) {
            $this->assertStringContainsString($number, $created['barcode_notice']);
            $this->assertMatchesRegularExpression('/^22\d{11}$/', $number);
        }
        $this->assertSame(implode("\n", array_map($notice, $boxes)), $created['barcode_notice']);
        $this->assertNotSame([], array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'barcode_generate_if_empty') && str_contains($sql, 'FOR UPDATE')), 'An empty box barcode must take the barcode ownership lock.');

        $saved_row = static fn (array $box, string $barcode): array => ['offer_id' => (string) $box['offer_id']] + $row($box['box_kind'], (string) (int) $box['quantity'], $barcode);
        $unchanged = $this->saveItemThroughController($this->itemSavePost(['item_number' => $main, 'boxes' => [$saved_row($boxes[0], $numbers[0]), $saved_row($boxes[1], $numbers[1]), $empty_row]]), $item_id);
        $this->assertTrue($unchanged['success'], $unchanged['message'] ?? 'The unchanged boxes should save.');
        $this->assertArrayNotHasKey('barcode_notice', $unchanged);
        $this->assertSame($numbers, array_column($box_model->get_for_item($item_id), 'offer_number'));

        $taken_barcode = $this->trackBarcode('generated-box-taken');
        $this->database->table('items')->where('item_id', $this->createPlainItem('Generated box taken owner'))->update(['item_number' => $taken_barcode]);
        // $1.00 shows as 90,000 LL, which would convert back to $1.01 if the saved cost were not kept.
        $this->database->table('item_offers')->where('offer_number', $numbers[0])->update(['box_cost' => '1.00']);
        $before  = $box_model->get_for_item($item_id);
        $refused = $this->saveItemThroughController($this->itemSavePost(['item_number' => $main, 'boxes' => [$saved_row($before[0], ''), $saved_row($before[1], $taken_barcode)]]), $item_id);
        $this->assertFalse($refused['success']);
        $this->assertSame($before, $box_model->get_for_item($item_id));

        $cleared = $this->saveItemThroughController($this->itemSavePost(['item_number' => $main, 'boxes' => [['cost_lbp' => '90000'] + $saved_row($before[0], ''), $saved_row($before[1], $numbers[1])]]), $item_id);
        $this->assertTrue($cleared['success'], $cleared['message'] ?? 'A cleared box barcode should be replaced.');
        $after                 = $box_model->get_for_item($item_id);
        $this->test_barcodes[] = $after[0]['offer_number'];
        $this->assertNotContains($after[0]['offer_number'], $numbers);
        $this->assertSame($numbers[1], $after[1]['offer_number']);
        $this->assertSame([$before[0]['box_cost'], $before[0]['price']], [$after[0]['box_cost'], $after[0]['price']]);
        $this->assertSame($notice($after[0]), $cleared['barcode_notice']);
        $this->assertNull($box_model->get_by_number($numbers[0]));
    }

    /**
     * Finds a box by its generated number at the till and in Receivings, and refuses that number for another item.
     */
    public function testGeneratedBoxBarcodeIsFoundAndReserved(): void
    {
        $box     = ['box_kind' => 'olba', 'quantity' => '6', 'cost_lbp' => '120000', 'price_lbp' => '540000', 'offer_number' => ''];
        $name    = 'Generated search ' . bin2hex(random_bytes(6));
        $created = $this->saveItemThroughController($this->itemSavePost(['name' => $name, 'boxes' => [$box]]));
        $this->assertTrue($created['success'], $created['message'] ?? 'The box should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;
        $barcode               = (string) (new Item_box())->get_for_item($item_id)[0]['offer_number'];
        $this->test_barcodes[] = $barcode;

        // The till and Receivings both scan with get_by_number and search with get_search_suggestions.
        $this->assertSame($item_id, (int) (new Item_box())->get_by_number($barcode)['item_id']);
        $this->assertSame([$barcode], array_column((new Item_box())->get_search_suggestions($name), 'value'));
        $this->assertSame([$barcode], array_column((new Item_box())->get_search_suggestions($barcode), 'value'));

        foreach ([['item_number' => $barcode], ['boxes' => [['offer_number' => $barcode] + $box]]] as $clash) {
            $refused = $this->saveItemThroughController($this->itemSavePost(['name' => 'Generated barcode clash'] + $clash));
            $this->assertFalse($refused['success']);
        }
    }

    /**
     * Still asks where a scanned unknown barcode belongs when a box barcode is empty, and uses it as typed on a box.
     */
    public function testReceivingScanIsNotReplacedByAGeneratedBoxBarcode(): void
    {
        $scan    = $this->trackBarcode('receiving-box-scan');
        $main    = $this->trackBarcode('receiving-box-main');
        $item_id = $this->createPlainItem('Receiving scan with empty box barcode');
        $post    = fn (string $barcode): array => $this->itemSavePost([
            'item_number'               => $main,
            'receiving_scanned_barcode' => $scan,
            'boxes'                     => [['box_kind' => 'box', 'quantity' => '12', 'cost_lbp' => '120000', 'price_lbp' => '', 'offer_number' => $barcode]],
        ]);

        $refused = $this->saveItemThroughController($post(''), $item_id);
        $this->assertFalse($refused['success']);
        $this->assertSame(lang('Items.extra_barcode_receiving_choose'), $refused['message']);
        $this->assertSame([], (new Item_box())->get_for_item($item_id));

        $placed = $this->saveItemThroughController($post($scan), $item_id);
        $this->assertTrue($placed['success'], $placed['message'] ?? 'The scanned barcode should be saved on the box.');
        $this->assertArrayNotHasKey('barcode_notice', $placed);
        $this->assertSame([$scan], array_column((new Item_box())->get_for_item($item_id), 'offer_number'));
    }

    /**
     * Creates no box and no box notice from an empty box barcode in the restaurant layout.
     */
    public function testRestaurantIgnoresABoxWithAnEmptyBarcode(): void
    {
        $response = $this->saveItemThroughController($this->itemSavePost([
            'name'        => 'Restaurant empty box barcode',
            'item_number' => $this->trackBarcode('restaurant-empty-box'),
            'boxes'       => [['box_kind' => 'olba', 'quantity' => '6', 'cost_lbp' => '120000', 'price_lbp' => '', 'offer_number' => '']],
        ]), NEW_ENTRY, 'restaurant');
        $this->assertTrue($response['success'], $response['message'] ?? 'The restaurant item should save.');
        $this->test_item_ids[] = (int) $response['id'];
        $this->assertArrayNotHasKey('barcode_notice', $response);
        $this->assertSame([], (new Item_box())->get_for_item((int) $response['id']));
    }

    /**
     * Applies barcode changes before box saves so one removed extra barcode can become the item's box barcode.
     */
    public function testItemsPostSaveMovesExtraBarcodeToOwnBoxAtomically(): void
    {
        $barcode = $this->trackBarcode('extra-to-own-box');
        $created = $this->saveItemThroughController($this->itemSavePost([
            'name'                 => 'Extra barcode box move fixture',
            'extra_barcodes_added' => [$barcode],
        ]));
        $this->assertTrue($created['success'], $created['message'] ?? 'The item with an extra barcode should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;
        $this->assertSame([$barcode], (new Item_barcode())->get_for_item($item_id));

        $moved = $this->saveItemThroughController($this->itemSavePost([
            'name'                   => 'Extra barcode moved to box',
            'extra_barcodes_removed' => [$barcode],
            'boxes'                  => [[
                'box_kind'     => 'box',
                'quantity'     => '12',
                'cost_lbp'     => '120000',
                'price_lbp'    => '',
                'offer_number' => $barcode,
            ]],
        ]), $item_id);

        $this->assertTrue($moved['success'], $moved['message'] ?? 'The extra barcode should be reusable as the item box barcode.');
        $this->assertSame([], (new Item_barcode())->get_for_item($item_id));
        $boxes = (new Item_box())->get_for_item($item_id);
        $this->assertCount(1, $boxes);
        $this->assertSame($barcode, $boxes[0]['offer_number']);
    }

    /**
     * Allows a removed extra barcode to become the main barcode in the same save and refuses it while it remains listed.
     */
    public function testItemsPostSaveMovesExtraBarcodeToMainBarcodeAtomically(): void
    {
        $barcode = $this->trackBarcode('extra-to-main');
        $created = $this->saveItemThroughController($this->itemSavePost([
            'name'                 => 'Extra barcode main move fixture',
            'extra_barcodes_added' => [$barcode],
        ]));
        $this->assertTrue($created['success'], $created['message'] ?? 'The item with an extra barcode should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;

        $refused = $this->saveItemThroughController($this->itemSavePost([
            'name'        => 'Extra barcode still listed',
            'item_number' => $barcode,
        ]), $item_id);
        $this->assertFalse($refused['success']);
        $this->assertStringContainsString($barcode, $refused['message']);
        $this->assertSame([$barcode], (new Item_barcode())->get_for_item($item_id));

        $moved = $this->saveItemThroughController($this->itemSavePost([
            'name'                   => 'Extra barcode moved to main',
            'item_number'            => $barcode,
            'extra_barcodes_removed' => [$barcode],
        ]), $item_id);
        $this->assertTrue($moved['success'], $moved['message'] ?? 'The removed extra barcode should be reusable as the main barcode.');
        $this->assertSame($barcode, (string) $this->database->table('items')->select('item_number')->where('item_id', $item_id)->get()->getRow('item_number'));
        $this->assertSame([], (new Item_barcode())->get_for_item($item_id));
    }

    /**
     * Ignores posted extra barcode changes in the restaurant layout and keeps saved shop barcodes intact.
     */
    public function testRestaurantPostSaveKeepsSavedExtraBarcodes(): void
    {
        $existing = $this->trackBarcode('restaurant-existing-extra');
        $posted   = $this->trackBarcode('restaurant-posted-extra');
        $created  = $this->saveItemThroughController($this->itemSavePost([
            'name'                 => 'Restaurant extra barcode fixture',
            'extra_barcodes_added' => [$existing],
        ]));
        $this->assertTrue($created['success'], $created['message'] ?? 'The initial extra barcode should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;

        $restaurant = $this->saveItemThroughController($this->itemSavePost([
            'name'                   => 'Restaurant ignores extra barcode changes',
            'extra_barcodes_added'   => [$posted],
            'extra_barcodes_removed' => [$existing],
        ]), $item_id, 'restaurant');

        $this->assertTrue($restaurant['success'], $restaurant['message'] ?? 'Restaurant item save should ignore extra barcode changes.');
        $this->assertSame([$existing], (new Item_barcode())->get_for_item($item_id));
        $owner = (new Item_barcode())->get_owner($posted);
        $this->assertNull($owner);
    }

    /**
     * Rolls back item edits and barcode diffs when a later box validation fails in the same save.
     */
    public function testItemsPostSaveRollsBackExtraBarcodeChangesWhenBoxSaveFails(): void
    {
        $existing = $this->trackBarcode('extra-rollback-existing');
        $added    = $this->trackBarcode('extra-rollback-added');
        $created  = $this->saveItemThroughController($this->itemSavePost([
            'name'                 => 'Extra barcode rollback fixture',
            'extra_barcodes_added' => [$existing],
        ]));
        $this->assertTrue($created['success'], $created['message'] ?? 'The initial extra barcode should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;

        $failed = $this->saveItemThroughController($this->itemSavePost([
            'name'                   => 'This edit must roll back',
            'extra_barcodes_added'   => [$added],
            'extra_barcodes_removed' => [$existing],
            'boxes'                  => [[
                'box_kind'     => 'box',
                'quantity'     => '12',
                'cost_lbp'     => '120000',
                'price_lbp'    => '',
                'offer_number' => 'invalid barcode',
            ]],
        ]), $item_id);

        $this->assertFalse($failed['success']);
        $this->assertSame('Extra barcode rollback fixture', $this->database->table('items')->select('name')->where('item_id', $item_id)->get()->getRow('name'));
        $this->assertSame([$existing], (new Item_barcode())->get_for_item($item_id));
        $this->assertNull((new Item_barcode())->get_owner($added));
    }

    /**
     * Replaces the main barcode and keeps the old one as an extra barcode in the same save.
     */
    public function testOldMainBarcodeCanBecomeAnExtraWhenItIsReplaced(): void
    {
        $old     = $this->trackBarcode('old-main');
        $new     = $this->trackBarcode('new-main');
        $created = $this->saveItemThroughController($this->itemSavePost(['name' => 'Replaced main fixture', 'item_number' => $old]));
        $this->assertTrue($created['success'], $created['message'] ?? 'The item should save.');
        $item_id               = (int) $created['id'];
        $this->test_item_ids[] = $item_id;

        $this->assertTrue($this->checkExtraBarcodeThroughController($old, $item_id, $new));
        $this->assertIsString($this->checkExtraBarcodeThroughController($old, $item_id, $old));
        $this->database->table('items')->where('item_id', $item_id)->update(['item_number' => '1234567']);
        $this->assertIsString($this->checkExtraBarcodeThroughController('1234567', $item_id, $new), 'A code the save refuses must be refused in the form too.');
        $this->database->table('items')->where('item_id', $item_id)->update(['item_number' => $old]);

        $kept = $this->saveItemThroughController($this->itemSavePost(['name' => 'Replaced main fixture', 'item_number' => $old, 'extra_barcodes_added' => [$old]]), $item_id);
        $this->assertFalse($kept['success']);
        $saved = $this->saveItemThroughController($this->itemSavePost(['name' => 'Replaced main fixture', 'item_number' => $new, 'extra_barcodes_added' => [$old]]), $item_id);
        $this->assertTrue($saved['success'], $saved['message'] ?? 'The old main barcode should become an extra one.');
        $this->assertSame($new, $this->database->table('items')->select('item_number')->where('item_id', $item_id)->get()->getRow('item_number'));
        $this->assertSame([$old], (new Item_barcode())->get_for_item($item_id));
    }

    /**
     * Lets the main barcode field take this item's own extra barcode only after it is removed from the list.
     */
    public function testMainBarcodeCheckAllowsOwnExtraOnlyAfterRemoval(): void
    {
        $owner_id = $this->createPlainItem('Main barcode check owner');
        $other_id = $this->createPlainItem('Main barcode check target');
        $barcode  = $this->trackBarcode('main-check');
        $this->assertNull((new Item_barcode())->save_changes_for_item($owner_id, [$barcode], []));
        $check = function (int $item_id, string $removed) use ($barcode): mixed {
            $controller = $this->makeItemsController([
                'item_number'            => $barcode,
                'item_id'                => (string) $item_id,
                'extra_barcodes_removed' => $removed,
            ]);
            ob_start();
            $controller->postCheckItemNumber();

            return json_decode((string) ob_get_clean(), true);
        };

        $this->assertTrue($check($owner_id, 'OTHER-CODE,' . strtoupper($barcode)));
        $this->assertIsString($check($owner_id, ''));
        $this->assertIsString($check($other_id, $barcode));
    }

    /**
     * Reports an extra barcode owner by name and allows the same item's saved extra barcode.
     */
    public function testExtraBarcodeCheckEndpointNamesOwnerAndAllowsOwnBarcode(): void
    {
        $owner_id = $this->createPlainItem('Extra barcode validation owner');
        $other_id = $this->createPlainItem('Extra barcode validation target');
        $barcode  = $this->trackBarcode('background-check');
        $this->assertNull((new Item_barcode())->save_changes_for_item($owner_id, [$barcode], []));
        $owner_name = (string) $this->database->table('items')->select('name')->where('item_id', $owner_id)->get()->getRow('name');

        $response = $this->checkExtraBarcodeThroughController($barcode, $other_id);
        $this->assertIsArray($response);
        $this->assertSame($barcode, $response['barcode']);
        $this->assertSame($owner_name, $response['owner']);
        $this->assertStringContainsString($barcode, $response['message']);
        $this->assertStringContainsString($owner_name, $response['message']);
        $this->assertTrue($this->checkExtraBarcodeThroughController($barcode, $owner_id));
    }

    /**
     * Refuses invalid box counts, duplicate names, fractional pieces, negative cost, and zero selling price.
     */
    public function testBoxFormValidationRejectsInvalidRowsOnTheServer(): void
    {
        $row = fn (string $suffix, string $kind = 'olba', string $pieces = '12', string $cost = '120000', string $price = ''): array => [
            'box_kind'     => $kind,
            'quantity'     => $pieces,
            'cost_lbp'     => $cost,
            'price_lbp'    => $price,
            'offer_number' => $this->trackBarcode($suffix),
        ];
        $cases = [
            'three rows'        => [$row('three-a'), $row('three-b', 'box'), $row('three-c', 'olba')],
            'duplicate name'    => [$row('duplicate-a'), $row('duplicate-b')],
            'invalid name'      => [$row('invalid-name', 'crate')],
            'fractional pieces' => [$row('fractional', 'olba', '12.5')],
            'short barcode'     => [['offer_number' => '1234567'] + $row('short-barcode')],
            'missing cost'      => [$row('missing-cost', 'olba', '12', '')],
            'negative cost'     => [$row('negative-cost', 'olba', '12', '-1')],
            'negative price'    => [$row('negative-price', 'olba', '12', '120000', '-1')],
            'zero price'        => [$row('zero-price', 'olba', '12', '120000', '0')],
        ];
        $duplicate_barcode_rows                    = [$row('duplicate-barcode-a'), $row('duplicate-barcode-b', 'box')];
        $duplicate_barcode_rows[1]['offer_number'] = $duplicate_barcode_rows[0]['offer_number'];
        $cases['duplicate barcode']                = $duplicate_barcode_rows;

        foreach ($cases as $case => $boxes) {
            $response = $this->saveItemThroughController($this->itemSavePost([
                'name'       => 'Rejected box ' . $case,
                'stock_type' => (string) HAS_STOCK,
                'boxes'      => $boxes,
            ]));
            $this->assertFalse($response['success'], $case);
        }
    }

    /**
     * Refuses boxes on unsupported item types and refuses changing an item with boxes to one of those types.
     */
    public function testBoxesRefuseUnsupportedTypesAndTypeChanges(): void
    {
        foreach ([
            'amount entry' => (string) ITEM_AMOUNT_ENTRY,
            'temporary'    => (string) ITEM_TEMP,
            'kit'          => (string) ITEM_KIT,
        ] as $label => $item_type) {
            $response = $this->saveItemThroughController($this->itemSavePost([
                'name'      => 'Box rejected ' . $label,
                'item_type' => $item_type,
                'boxes'     => [[
                    'box_kind'     => 'olba',
                    'quantity'     => '12',
                    'cost_lbp'     => '120000',
                    'price_lbp'    => '',
                    'offer_number' => $this->trackBarcode('box-type-' . str_replace(' ', '-', $label)),
                ]],
            ]));
            $this->assertFalse($response['success'], $label);
            $this->assertSame(lang('Items.box_item_type_error'), $response['message'], $label);
        }

        $barcode    = $this->trackBarcode('box-type-serialized');
        $serialized = $this->itemSavePost([
            'name'          => 'Box rejected serialized item',
            'is_serialized' => '1',
            'boxes'         => [[
                'box_kind'     => 'olba',
                'quantity'     => '12',
                'cost_lbp'     => '120000',
                'price_lbp'    => '',
                'offer_number' => $barcode,
            ]],
        ]);
        $serialized_response = $this->saveItemThroughController($serialized);
        $this->assertFalse($serialized_response['success']);
        $this->assertSame(lang('Items.box_item_type_error'), $serialized_response['message']);

        $existing_barcode  = $this->trackBarcode('box-type-change');
        $existing_response = $this->saveItemThroughController($this->itemSavePost([
            'name'  => 'Box item cannot change type',
            'boxes' => [[
                'box_kind'     => 'box',
                'quantity'     => '24',
                'cost_lbp'     => '240000',
                'price_lbp'    => '',
                'offer_number' => $existing_barcode,
            ]],
        ]));
        $this->assertTrue($existing_response['success']);
        $existing_item_id      = (int) $existing_response['id'];
        $this->test_item_ids[] = $existing_item_id;
        $type_change           = $this->saveItemThroughController($this->itemSavePost([
            'name'      => 'Box item cannot change type',
            'item_type' => (string) ITEM_TEMP,
            'boxes'     => [],
        ]), $existing_item_id);
        $this->assertFalse($type_change['success']);
        $this->assertSame(lang('Items.box_item_type_error'), $type_change['message']);
    }

    /**
     * Enforces the shared barcode namespace when a box conflicts with an item, offer, kit, or CSV import.
     */
    public function testSavedBoxBarcodeClashesWithItemsOffersKitsAndImportInBothDirections(): void
    {
        [$box_item_id, $location_id, $employee_id] = $this->createStockItem();
        $box_barcode                               = $this->trackBarcode('box-shared');
        $this->assertNull((new Item_box())->save_for_item($box_item_id, [[
            'box_kind'     => 'box',
            'quantity'     => '24',
            'box_cost'     => '2.00',
            'price'        => null,
            'offer_number' => $box_barcode,
        ]], 89500));

        $offer_item_id         = $this->createPlainItem('Offer cannot reuse box barcode');
        $this->test_item_ids[] = $offer_item_id;
        $offer_error           = $this->offer_model->save_for_item($offer_item_id, [[
            'quantity'     => '3',
            'price'        => '1.12',
            'offer_number' => $box_barcode,
        ]]);
        $this->assertNotNull($offer_error);

        $offer_barcode = $this->trackBarcode('offer-shared');
        $this->assertNull($this->offer_model->save_for_item($offer_item_id, [[
            'quantity'     => '3',
            'price'        => '1.12',
            'offer_number' => $offer_barcode,
        ]]));
        $other_item_id         = $this->createPlainItem('Box cannot reuse offer barcode');
        $this->test_item_ids[] = $other_item_id;
        $box_error             = (new Item_box())->save_for_item($other_item_id, [[
            'box_kind'     => 'olba',
            'quantity'     => '6',
            'box_cost'     => '1.00',
            'price'        => null,
            'offer_number' => $offer_barcode,
        ]], 89500);
        $this->assertNotNull($box_error);

        $item_error = $this->saveItemThroughController($this->itemSavePost([
            'name'        => 'Item cannot reuse box barcode',
            'item_number' => $box_barcode,
        ]));
        $this->assertFalse($item_error['success']);
        $this->assertSame($location_id, (int) $this->database->table('item_quantities')->where('item_id', $box_item_id)->get()->getRow('location_id'));
        $this->assertOfferBarcodeRejectedByCsvImport($box_barcode, $employee_id);
        $this->assertOfferBarcodeRejectedByItemKitEndpoints($box_barcode);
        $this->assertSame('box', $this->offer_model->get_live_extra_barcode($box_barcode)->box_kind);
    }

    /**
     * Lets one item swap its two box barcodes, move a removed box's barcode to the other box, and reuse it for an offer.
     */
    public function testBoxBarcodesCanBeSwappedAndReused(): void
    {
        $item_id               = $this->createPlainItem('Box barcode swap');
        $this->test_item_ids[] = $item_id;
        $boxes                 = new Item_box();
        $first                 = $this->trackBarcode('box-one');
        $second                = $this->trackBarcode('box-two');
        $row                   = static fn (string $kind, string $barcode, ?string $id = null): array => [
            'offer_id' => $id, 'box_kind' => $kind, 'quantity' => $kind === 'olba' ? '6' : '36', 'box_cost' => '100000', 'price' => null, 'offer_number' => $barcode,
        ];
        $barcodes = static fn (): array => array_column($boxes->get_for_item($item_id), 'offer_number', 'box_kind');

        $this->assertNull($boxes->save_for_item($item_id, [$row('olba', $first), $row('box', $second)], 89500));
        $ids = array_column($boxes->get_for_item($item_id), 'offer_id', 'box_kind');
        $this->assertNull($boxes->save_for_item($item_id, [$row('olba', $second, $ids['olba']), $row('box', $first, $ids['box'])], 89500));
        $this->assertSame(['olba' => $second, 'box' => $first], $barcodes());

        $ids = array_column($boxes->get_for_item($item_id), 'offer_id', 'box_kind');
        $this->assertNull($boxes->save_for_item($item_id, [$row('box', $first, $ids['box'])], 89500));
        $this->assertNull($boxes->save_for_item($item_id, [$row('box', $second, $ids['box'])], 89500));
        $this->assertSame(['box' => $second], $barcodes());

        $this->assertNull($this->offer_model->save_for_item($item_id, [['quantity' => '3', 'price' => '1.12', 'offer_number' => $first]]));
        $this->assertSame([$first], array_column($this->offer_model->get_for_item($item_id), 'offer_number'));
        $this->assertSame(['box' => $second], $barcodes());
    }

    #[DataProvider('duplicateOfferBarcodeSettingProvider')]
    public function testEveryItemAndKitBarcodePathRefusesALiveOfferWhenDuplicatesAreAllowed(bool $allow_duplicates): void
    {
        [$owner_item_id, $location_id, $employee_id] = $this->createStockItem();
        $barcode                                     = $this->trackBarcode('exclusive-' . (int) $allow_duplicates);
        $this->assertNull($this->offer_model->save_for_item($owner_item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        config(OSPOS::class)->settings['allow_duplicate_barcodes'] = $allow_duplicates;

        $post_save = $this->saveItemThroughController($this->itemSavePost([
            'name'        => 'Attempt item duplicate ' . (int) $allow_duplicates,
            'item_number' => $barcode,
        ]));
        $this->assertFalse($post_save['success']);
        $this->assertSame(lang('Items.offer_barcode_taken', ['Offer sale fixture']), $post_save['message']);
        $this->assertSame(0, $this->database->table('items')->where('item_number', $barcode)->countAllResults());

        $items_controller = $this->makeItemsController(['item_number' => $barcode, 'item_id' => '']);
        ob_start();
        $items_controller->postCheckItemNumber();
        $check_result = json_decode((string) ob_get_clean(), true);
        $this->assertSame(lang('Items.offer_barcode_taken', ['Offer sale fixture']), $check_result);

        $target_item_id = $this->createPlainItem('Barcode change target ' . (int) $allow_duplicates);
        $target_barcode = $this->database->table('items')->where('item_id', $target_item_id)->get()->getRow('item_number');
        $sale_library   = new Sale_lib();
        $sale_library->empty_cart();
        // The till changes only a temporary item in the cart, and only with the Items grant (#388).
        $sale_library->set_cart([1 => ['item_id' => $target_item_id, 'item_number' => $target_barcode, 'item_type' => ITEM_TEMP]]);
        $sales_controller = $this->makeSalesController([
            'item_id'     => (string) $target_item_id,
            'item_number' => $barcode,
        ], $sale_library, 'shop', ['items' => true]);
        ob_start();
        $sales_controller->postChangeItemNumber();
        $change_result = json_decode((string) ob_get_clean(), true);
        $this->assertFalse($change_result['success']);
        $this->assertSame(lang('Items.offer_barcode_taken', [isolate_direction('Offer sale fixture')]), $change_result['message']);
        $this->assertSame($target_barcode, $this->database->table('items')->where('item_id', $target_item_id)->get()->getRow('item_number'));

        $this->assertOfferBarcodeRejectedByCsvImport($barcode, $employee_id);
        $this->assertOfferBarcodeRejectedByItemKitEndpoints($barcode);
        $this->assertSame($location_id, (int) $this->database->table('item_quantities')->where('item_id', $owner_item_id)->get()->getRow('location_id'));
    }

    public static function duplicateOfferBarcodeSettingProvider(): array
    {
        return [
            'duplicates disabled' => [false],
            'duplicates enabled'  => [true],
        ];
    }

    #[DataProvider('offerAgreementProvider')]
    public function testOfferCartSaleReprintStockAndEveryReportAgreeToTheCent(string $tva_mode, string $rate): void
    {
        $rate_is_89500                 = $rate === '89500';
        $single_price                  = $rate_is_89500 ? '0.45' : '0.40';
        $offer_price                   = $rate_is_89500 ? '1.12' : '1.00';
        $included                      = $tva_mode === 'included';
        config(OSPOS::class)->settings = array_replace(config(OSPOS::class)->settings, [
            'lbp_exchange_rate'         => $rate,
            'tax_included'              => $included,
            'use_destination_based_tax' => false,
            'default_tax_1_name'        => '',
            'default_tax_1_rate'        => '',
            'date_or_time_format'       => '',
        ]);

        [$item_id, $location_id, $employee_id] = $this->createStockItem($single_price);
        $customer_id                           = $this->createReportParty('customers', 'Offer', 'Customer', [
            'taxable'       => 1,
            'discount'      => '0',
            'discount_type' => PERCENT,
            'deleted'       => 0,
        ]);
        $supplier_id = $this->createReportParty('suppliers', 'Offer', 'Supplier', [
            'company_name' => 'Item offer report supplier',
            'deleted'      => 0,
            'category'     => GOODS_SUPPLIER,
        ]);
        $this->database->table('items')->where('item_id', $item_id)->update([
            'supplier_id'          => $supplier_id,
            'taxable'              => $tva_mode === 'exempt' ? 0 : 1,
            'tax_exemption_reason' => 'exempt',
        ]);
        if (in_array($tva_mode, ['included', 'added', 'exempt'], true)) {
            $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'Offer agreement TVA', 'percent' => '11']);
        }

        $barcode = $this->trackBarcode('agreement-' . $tva_mode . '-' . $rate);
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => $offer_price,
            'offer_number' => $barcode,
        ]]));
        $saved_offer    = $this->offer_model->get_offer_by_number($barcode);
        $this->sale_lib = new Sale_lib();
        $this->sale_lib->empty_cart();
        $this->sale_lib->set_mode('sale');
        $this->sale_lib->set_sale_location($location_id);
        $this->sale_lib->set_customer($customer_id);

        $offer_item_id  = (string) $item_id;
        $offer_discount = '0.00';
        $this->assertTrue($this->sale_lib->add_item(
            item_id: $offer_item_id,
            item_location: $location_id,
            quantity: '6.000',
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
        $cart       = $this->sale_lib->get_cart();
        $offer_line = null;
        $offer_key  = null;

        foreach ($cart as $line_key => $line) {
            if (($line['offer_id'] ?? null) !== null) {
                $offer_line = $line;
                $offer_key  = (string) $line_key;
            }
        }
        $this->assertIsArray($offer_line);
        $this->assertNotNull($offer_key);
        $this->sale_lib->edit_item($offer_key, '', '', (string) $offer_line['quantity'], '10', (string) PERCENT, (string) $offer_line['price']);
        $this->sale_lib->set_sale_discount('10000', FIXED);
        $cart       = $this->sale_lib->get_cart();
        $offer_line = $cart[$offer_key];
        $this->assertSame('10', (string) $offer_line['discount']);
        $this->assertGreaterThan(0, (float) $offer_line['sale_discount_share']);
        $tax_lib   = new Tax_lib();
        $tax_rows  = $tax_lib->get_taxes($cart);
        $totals    = $this->sale_lib->get_totals($tax_rows[0]);
        $lbp_total = get_lbp_cart_totals($cart, $tax_rows[1], $rate)['total'];
        $payments  = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => (string) $totals['total'],
            'cash_refund'     => '0.00',
            'cash_adjustment' => 0,
        ]];
        $sale_id = $this->saveOfferSale(
            $cart,
            $employee_id,
            COMPLETED,
            $lbp_total,
            '10000',
            FIXED,
            $payments,
            $customer_id,
        );
        $report_day = '2035-06-20';
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['sale_time' => $report_day . ' 12:00:00']);

        $saved_sale = (new Sale())->get_info($sale_id)->getRowArray();
        $expected   = $this->moneyInCents($totals['total']);
        $this->assertSame($expected, $this->moneyInCents($saved_sale['amount_due']));
        $this->assertSame($lbp_total, (int) $saved_sale['lbp_total']);
        $saved_lines = $this->database->table('sales_items')->where('sale_id', $sale_id)->orderBy('line')->get()->getResultArray();
        $this->assertCount(2, $saved_lines);
        $saved_offer_line = array_values(array_filter($saved_lines, static fn (array $line): bool => $line['offer_id'] !== null))[0];
        $this->assertSame('6.000', number_format((float) $saved_offer_line['quantity_purchased'], 3, '.', ''));
        $this->assertSame((int) $saved_offer->offer_id, (int) $saved_offer_line['offer_id']);
        $this->assertSame(0, bccomp((string) $offer_line['offer_discount'], (string) $saved_offer_line['offer_discount'], 2));
        $saved_sale_row = $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRowArray();
        $this->assertSame('10000.00', (string) $saved_sale_row['sale_discount']);
        $this->assertSame(FIXED, (int) $saved_sale_row['sale_discount_type']);
        $this->assertSame(
            $this->moneyInCents(array_sum(array_map(static fn (array $line): float => (float) $line['sale_discount_share'], $cart))),
            $this->moneyInCents(array_sum(array_map(static fn (array $line): float => (float) $line['sale_discount_share'], $saved_lines))),
        );
        $saved_cost = array_sum(array_map(static fn (array $line): float => (float) $line['item_cost_price'] * (float) $line['quantity_purchased'], $saved_lines));
        $this->assertSame('13.000', number_format((float) $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $location_id)->get()->getRow()->quantity, 3, '.', ''));

        $inputs = [
            'start_date'  => $report_day,
            'end_date'    => $report_day,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];
        $summary_sales = (new Summary_sales())->getData($inputs);
        $this->assertCount(1, $summary_sales, 'The offer sale should appear in the sales summary.');
        $this->assertSame($expected, $this->moneyInCents($summary_sales[0]['total']));
        $this->assertSame($lbp_total, (int) $summary_sales[0]['lbp_total']);
        $expected_profit = $this->moneyInCents($summary_sales[0]['subtotal']) - $this->moneyInCents($saved_cost);
        $this->assertSame($expected_profit, $this->moneyInCents($summary_sales[0]['profit']));

        foreach ([
            'items'      => (new Summary_items())->getData($inputs),
            'categories' => (new Summary_categories())->getData($inputs),
            'customers'  => (new Summary_customers())->getData($inputs),
            'employees'  => (new Summary_employees())->getData($inputs),
            'suppliers'  => (new Summary_suppliers())->getData($inputs),
        ] as $report_name => $rows) {
            $this->assertNotEmpty($rows, $report_name . ' report should include the offer sale.');
            $this->assertSame($expected, $this->moneyInCents(array_sum(array_map(static fn (array $row): float => (float) $row['total'], $rows))), $report_name);
            $this->assertSame($expected_profit, $this->moneyInCents(array_sum(array_map(static fn (array $row): float => (float) $row['profit'], $rows))), $report_name . ' profit');
        }

        $report_payments = (new Summary_payments())->getData($inputs);
        $sales_payment   = array_values(array_filter($report_payments, static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_sales')))[0];
        $this->assertSame($expected, $this->moneyInCents($sales_payment['trans_amount']));
        $report_taxes = (new Summary_taxes())->getData($inputs);
        $tax_total    = array_sum(array_map(static fn (array $row): float => (float) $row['tax'], $report_taxes));
        $this->assertSame($this->moneyInCents(array_sum(array_map(static fn (array $tax): float => (float) $tax['sale_tax_amount'], $tax_rows[0]))), $this->moneyInCents($tax_total));
        $sales_tax_report = (new Summary_sales_taxes())->getData($inputs);
        $this->assertSame($this->moneyInCents($tax_total), $this->moneyInCents(array_sum(array_map(static fn (array $row): float => (float) $row['tax'], $sales_tax_report))));
        $discount_report = (new Summary_discounts())->getData($inputs + ['discount_type' => PERCENT]);
        $this->assertSame($this->moneyInCents($this->sale_lib->get_cart_item_discount($offer_line)), $this->moneyInCents(array_sum(array_map(static fn (array $row): float => (float) $row['total'], $discount_report))));

        $detailed = new Detailed_sales();
        $detailed->create($inputs + ['definition_ids' => []]);
        $detailed_row = $detailed->getDataBySaleId($sale_id);
        $this->assertSame($expected, $this->moneyInCents($detailed_row['total']));
        $this->assertSame($expected_profit, $this->moneyInCents($detailed_row['profit']));

        $specific_inputs   = $inputs + ['payment_type' => 'all'];
        $specific_customer = new Specific_customer();
        $specific_customer->create($specific_inputs);
        $customer_rows = $specific_customer->getData($specific_inputs + ['customer_id' => $customer_id])['summary'];
        $this->assertCount(1, $customer_rows);
        $this->assertSame($expected, $this->moneyInCents($customer_rows[0]['total']));
        $this->assertSame($expected_profit, $this->moneyInCents($customer_rows[0]['profit']));
        $specific_employee = new Specific_employee();
        $specific_employee->create($specific_inputs);
        $employee_rows = $specific_employee->getData($specific_inputs + ['employee_id' => $employee_id])['summary'];
        $this->assertCount(1, $employee_rows);
        $this->assertSame($expected, $this->moneyInCents($employee_rows[0]['total']));
        $this->assertSame($expected_profit, $this->moneyInCents($employee_rows[0]['profit']));
        $specific_supplier = new Specific_supplier();
        $specific_supplier->create($specific_inputs);
        $supplier_rows = $specific_supplier->getData($specific_inputs + ['supplier_id' => $supplier_id]);
        $this->assertNotEmpty($supplier_rows);
        $this->assertSame($expected, $this->moneyInCents(array_sum(array_map(static fn (array $row): float => (float) $row['total'], $supplier_rows))));
        $this->assertSame($expected_profit, $this->moneyInCents(array_sum(array_map(static fn (array $row): float => (float) $row['profit'], $supplier_rows))));

        $overview = (new ReportsOverview())->getOverview(new DateTimeImmutable($report_day . ' 23:59:59'), false);
        $this->assertSame($expected, $this->moneyInCents($overview['sales_today']['total']));
        $this->assertSame($lbp_total, (int) $overview['sales_today']['lbp_total']);

        $this->sale_lib->copy_entire_sale($sale_id);
        $reprinted_cart  = $this->sale_lib->get_cart();
        $reprinted_taxes = (new Tax_lib())->get_taxes($reprinted_cart);
        $reprinted_total = $this->sale_lib->get_totals($reprinted_taxes[0]);
        $this->assertSame($expected, $this->moneyInCents($reprinted_total['total']));
        $this->assertSame($lbp_total, get_lbp_cart_totals($reprinted_cart, $reprinted_taxes[1], $rate)['total']);
        $this->assertCount(2, $reprinted_cart);
        $this->assertCount(1, array_filter($reprinted_cart, static fn (array $line): bool => ($line['offer_id'] ?? null) !== null));
    }

    public static function offerAgreementProvider(): array
    {
        $cases = [];

        foreach (['none', 'included', 'added', 'exempt'] as $tva_mode) {
            foreach (['89500', '100000'] as $rate) {
                $cases[$tva_mode . ' TVA at ' . $rate] = [$tva_mode, $rate];
            }
        }

        return $cases;
    }

    public function testMigrationCanRunTwiceAndRollBackOnlyWhenNoOfferDataExists(): void
    {
        $migration = new Migration_item_offers(Database::forge('tests'));
        $migration->up();
        $migration->up();
        $this->boxesMigration()->up();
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
        $this->boxesMigration()->up();
        $database->resetDataCache();
        $this->assertTrue($database->tableExists('item_offers'));

        foreach (['offer_id', 'offer_quantity', 'offer_discount'] as $column) {
            $this->assertTrue($database->fieldExists($column, 'sales_items'));
        }
    }

    /**
     * Preserves ordinary offers through an idempotent box migration rollback and never revives a deleted box.
     */
    public function testBoxMigrationRunsUpDownAndUpWithoutTurningBoxesIntoOffers(): void
    {
        $database = Database::connect('tests');
        $this->boxesMigration()->up();
        $database->resetDataCache();
        if ($database->table('item_offers')->countAllResults() > 0
            || $database->table('sales_items')->where('offer_id IS NOT NULL')->countAllResults() > 0
        ) {
            $this->markTestSkipped('Rolling back would change unrelated offer data in the test database.');
        }

        $item_id       = $this->createPlainItem('Box migration rollback fixture');
        $box_barcode   = $this->trackBarcode('migration-box');
        $offer_barcode = $this->trackBarcode('migration-offer');
        $database->table('item_offers')->insertBatch([
            ['item_id' => $item_id, 'box_kind' => 'olba', 'quantity' => 12, 'price' => null, 'box_cost' => '1.34', 'offer_number' => $box_barcode, 'deleted' => 0],
            ['item_id' => $item_id, 'box_kind' => null, 'quantity' => 3, 'price' => null, 'box_cost' => null, 'offer_number' => $offer_barcode, 'deleted' => 0],
        ]);

        $migration = $this->boxesMigration();
        $migration->up();
        $migration->up();
        $migration->down();
        $migration->down();
        $database->resetDataCache();
        $this->assertFalse($database->fieldExists('box_kind', 'item_offers'));
        $this->assertFalse($database->fieldExists('box_cost', 'item_offers'));
        $this->assertSame(1, (int) $database->table('item_offers')->where('offer_number', $box_barcode)->get()->getRow('deleted'));
        $this->assertSame('0.00', (string) $database->table('item_offers')->where('offer_number', $offer_barcode)->get()->getRow('price'));

        $migration->up();
        $migration->up();
        $database->resetDataCache();
        $this->assertTrue($database->fieldExists('box_kind', 'item_offers'));
        $this->assertSame([], (new Item_box())->get_for_item($item_id));
        $this->assertCount(1, $this->offer_model->get_for_item($item_id));
    }

    private function makeSaleLibraryStoppingAtReload(?array &$reload_data = null): array
    {
        $reload_exception = new RuntimeException('register reload reached');
        $sale_lib         = $this->getMockBuilder(Sale_lib::class)
            ->onlyMethods(['reset_cash_rounding'])
            ->getMock();
        $sale_lib->method('reset_cash_rounding')->willReturnCallback(static function () use ($reload_exception, &$reload_data): never {
            foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
                if (($frame['function'] ?? null) === '_reload' && is_array($frame['args'][0] ?? null)) {
                    $reload_data = $frame['args'][0];
                    break;
                }
            }

            throw $reload_exception;
        });

        return [$sale_lib, $reload_exception];
    }

    private function makeSalesController(array $post, Sale_lib $sale_lib, string $layout, array $grants, ?Customer $customer = null, array $config_overrides = []): SalesController
    {
        $request = new IncomingRequest(new App(), new URI('/sales/item-offer-test'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturnCallback(static fn (string $permission): bool => $grants[$permission] ?? false);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 1]);
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'session', session());
        $this->setControllerProperty($controller, 'sale_lib', $sale_lib);
        $this->setControllerProperty($controller, 'sale', new Sale());
        $this->setControllerProperty($controller, 'item', new Item());
        $this->setControllerProperty($controller, 'item_offer', $this->offer_model);
        $this->setControllerProperty($controller, 'item_kit', new Item_kit());
        $this->setControllerProperty($controller, 'token_lib', new Token_lib());
        $this->setControllerProperty($controller, 'customer', $customer ?? new Customer());
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'stock_location', new Stock_location());
        $this->setControllerProperty($controller, 'config', array_replace(config(OSPOS::class)->settings, [
            'till_layout'                 => $layout,
            'default_sales_discount'      => '25',
            'default_sales_discount_type' => PERCENT,
            'lbp_exchange_rate'           => '89500',
            'currency_decimals'           => 2,
            'dateformat'                  => 'Y-m-d',
            'timeformat'                  => 'H:i:s',
            'line_sequence'               => '0',
            'sales_invoice_format'        => '',
            'dinner_table_enable'         => false,
        ], $config_overrides));
        session()->set('person_id', 1);

        return $controller;
    }

    private function invokeUntilRegisterReload(SalesController $controller, RuntimeException $reload_exception, string $method, array $arguments = []): void
    {
        try {
            $controller->{$method}(...$arguments);
        } catch (RuntimeException $exception) {
            $this->assertSame($reload_exception, $exception);

            return;
        }

        $this->fail('The item offer controller action did not reach the register reload.');
    }

    private function makeItemsController(array $post, string $layout = 'shop', ?Employee $employee = null): ItemsController
    {
        $request = new IncomingRequest(new App(), new URI('/items/item-offer-test'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        if ($employee === null) {
            $employee = $this->createMock(Employee::class);
            $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $this->getTestEmployeeId()]);
        }
        $controller = (new ReflectionClass(ItemsController::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'session', session());
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'attribute', new Attribute());
        $this->setControllerProperty($controller, 'inventory', new Inventory());
        $this->setControllerProperty($controller, 'item', new Item());
        $this->setControllerProperty($controller, 'item_kit', new Item_kit());
        $this->setControllerProperty($controller, 'item_quantity', new Item_quantity());
        $this->setControllerProperty($controller, 'item_taxes', new Item_taxes());
        $this->setControllerProperty($controller, 'stock_location', new Stock_location());
        $this->setControllerProperty($controller, 'supplier', new Supplier());
        $this->setControllerProperty($controller, 'tax_category', new Tax_category());
        $this->setControllerProperty($controller, 'config', array_replace(config(OSPOS::class)->settings, [
            'barcode_generate_if_empty' => '0',
            'currency_decimals'         => 2,
            'lbp_exchange_rate'         => (string) (config(OSPOS::class)->settings['lbp_exchange_rate'] ?? '89500'),
            'till_layout'               => $layout,
            'use_destination_based_tax' => false,
            'dateformat'                => 'Y-m-d',
        ]));

        return $controller;
    }

    /**
     * @return array{int, string}
     */
    private function createOfferLabelFixture(): array
    {
        $item_id = $this->createPlainItem('Offer label print fixture');
        $barcode = $this->trackBarcode('label-print');
        $this->assertNull($this->offer_model->save_for_item($item_id, [[
            'quantity'     => '3.000',
            'price'        => '1.12',
            'offer_number' => $barcode,
        ]]));
        $offer = $this->offer_model->get_offer_by_number($barcode);
        $this->assertNotNull($offer);

        return [(int) $offer->offer_id, $barcode];
    }

    private function renderOfferLabel(int $offer_id, ?string $copies = null): string
    {
        $get     = $copies === null ? [] : ['copies' => $copies];
        $request = new IncomingRequest(new App(), new URI('/items/printOfferLabel/' . $offer_id), null, new UserAgent());
        $request->setGlobal('get', $get);
        $request->setGlobal('request', $get);
        $controller = $this->makeItemsController([]);
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'barcode_lib', new Barcode_lib());
        ob_start();

        try {
            $controller->getPrintOfferLabel($offer_id);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Prints a saved box label and checks its till price, type, barcode, and copy count.
     */
    public function testBoxLabelUsesTillPriceAndRejectsWrongRowsAndInvalidRequests(): void
    {
        $item_id = $this->createPlainItem('Box label fixture');
        $this->database->table('items')->where('item_id', $item_id)->update(['unit_price' => '0.50']);
        $barcode = $this->trackBarcode('box-label');
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind' => 'box', 'quantity' => '12', 'box_cost' => '0', 'price' => null, 'offer_number' => $barcode,
        ]], 89500));
        $box = $this->database->table('item_offers')->where('offer_number', $barcode)->get()->getRowArray();
        $this->assertIsArray($box);

        $markup = $this->renderItemLabelAction('getPrintBoxLabel', (int) $box['offer_id'], '2');
        $this->assertSame(2, substr_count($markup, '<table>'));
        $this->assertStringContainsString(lang('Items.box_kind_box') . ' × 12 · <span dir="ltr">540,000 LL</span>', $markup);
        $this->assertStringContainsString('<desc>' . esc($barcode) . '</desc>', $markup);
        $this->assertStringContainsString('<bdi dir="ltr">' . esc($barcode) . '</bdi>', $markup);
        $this->assertStringContainsString('<bdi dir="auto">Box label fixture</bdi>', $markup);

        $this->assertSame((int) $box['offer_id'], (int) (new Item_box())->get_by_number($barcode)['offer_id']);
        $this->assertStringContainsString(lang('Items.offer_copies_invalid'), $this->renderItemLabelAction('getPrintBoxLabel', (int) $box['offer_id'], '501'));
        $this->assertStringContainsString(lang('Common.lbp_rate_missing'), $this->renderItemLabelAction('getPrintBoxLabel', (int) $box['offer_id'], null, ['lbp_exchange_rate' => '0']));

        // At this rate one cent is more than 1,000 LL, so the till charges 0.15 dollars, not 2 x 8,000 LL.
        $this->database->table('items')->where('item_id', $item_id)->update(['unit_price' => '0.07']);
        $this->database->table('item_offers')->where('offer_id', $box['offer_id'])->update(['quantity' => 2]);
        $this->assertStringContainsString('17,000 LL', $this->renderItemLabelAction('getPrintBoxLabel', (int) $box['offer_id'], null, ['lbp_exchange_rate' => '110000']));

        // Bars stay Code 128 when the settings say EAN 13.
        config(OSPOS::class)->settings = array_replace(config(OSPOS::class)->settings, ['barcode_type' => 'EAN13']);
        $this->assertStringContainsString($this->code128Bars($barcode), $this->renderItemLabelAction('getPrintBoxLabel', (int) $box['offer_id']));

        $own_price_barcode = $this->trackBarcode('box-own-price-label');
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '0', 'price' => '250000', 'offer_number' => $own_price_barcode,
        ]], 89500));
        $own_box = $this->database->table('item_offers')->where('offer_number', $own_price_barcode)->get()->getRowArray();
        $this->assertIsArray($own_box);
        $own_markup = $this->renderItemLabelAction('getPrintBoxLabel', (int) $own_box['offer_id']);
        $this->assertStringContainsString(lang('Items.box_kind_olba') . ' × 6 · <span dir="ltr">250,000 LL</span>', $own_markup);

        $generated_item_id = $this->createPlainItem('Generated box barcode fixture');
        $generated_boxes   = [];
        $this->assertNull((new Item_box())->save_for_item($generated_item_id, [[
            'box_kind' => 'box', 'quantity' => '12', 'box_cost' => '0', 'price' => null, 'offer_number' => '',
        ]], 89500, $generated_boxes));
        $generated_box = $this->database->table('item_offers')->where('offer_number', $generated_boxes[0]['barcode'])->get()->getRowArray();
        $this->assertIsArray($generated_box);
        $this->assertStringContainsString('<desc>' . esc($generated_boxes[0]['barcode']) . '</desc>', $this->renderItemLabelAction('getPrintBoxLabel', (int) $generated_box['offer_id']));

        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->renderItemLabelAction('getPrintOfferLabel', (int) $own_box['offer_id']);
    }

    /**
     * Rejects an offer ID, a removed box, and an unknown ID on the box label route.
     */
    public function testBoxLabelRouteRejectsOfferRemovedBoxAndUnknownIds(): void
    {
        [$offer_id] = $this->createOfferLabelFixture();

        try {
            $this->renderItemLabelAction('getPrintBoxLabel', $offer_id);
            $this->fail('An offer ID must not print through the box route.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            $this->assertTrue(true);
        }

        $item_id = $this->createPlainItem('Removed box label fixture');
        $barcode = $this->trackBarcode('removed-box-label');
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind' => 'box', 'quantity' => '12', 'box_cost' => '0', 'price' => null, 'offer_number' => $barcode,
        ]], 89500));
        $box = $this->database->table('item_offers')->where('offer_number', $barcode)->get()->getRowArray();
        $this->assertIsArray($box);
        $this->database->table('item_offers')->where('offer_id', $box['offer_id'])->update(['deleted' => 1]);

        foreach ([(int) $box['offer_id'], PHP_INT_MAX] as $missing_id) {
            try {
                $this->renderItemLabelAction('getPrintBoxLabel', $missing_id);
                $this->fail('Removed and unknown box IDs must not print.');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * Prints saved extra barcode IDs as Code 128 with the item's regular configured label rows.
     */
    public function testExtraBarcodeLabelUsesSavedBarcodeWithoutChangingItemData(): void
    {
        $item_id = $this->createPlainItem('Extra barcode label fixture');
        $barcode = 'extra/+?label';
        $this->database->table('item_barcodes')->insert(['item_id' => $item_id, 'barcode' => $barcode]);
        $barcode_id                    = (int) $this->database->insertID();
        $before                        = $this->database->table('items')->where('item_id', $item_id)->get()->getRowArray();
        config(OSPOS::class)->settings = array_replace(config(OSPOS::class)->settings, [
            'barcode_content'    => 'id', 'barcode_type' => 'EAN13', 'barcode_first_row' => 'name',
            'barcode_second_row' => 'unit_price', 'barcode_third_row' => 'item_code',
        ]);

        $markup = $this->renderItemLabelAction('getPrintExtraBarcodeLabel', $barcode_id, '2');
        $this->assertSame(2, substr_count($markup, '<table>'));
        $this->assertStringContainsString('<desc>' . esc($barcode) . '</desc>', $markup);
        $this->assertStringContainsString('<bdi dir="ltr">' . esc($barcode) . '</bdi>', $markup);
        $this->assertStringContainsString('Extra barcode label fixture', $markup);
        $this->assertStringContainsString($this->code128Bars($barcode), $markup);
        $this->assertStringContainsString(to_currency($before['unit_price']), $markup);
        $this->assertStringContainsString(lang('Items.offer_copies_invalid'), $this->renderItemLabelAction('getPrintExtraBarcodeLabel', $barcode_id, '0'));
        $this->assertSame($item_id, (int) (new Item_barcode())->get_owner($barcode)->item_id);
        $this->assertSame($before, $this->database->table('items')->where('item_id', $item_id)->get()->getRowArray());

        try {
            $this->renderItemLabelAction('getPrintExtraBarcodeLabel', PHP_INT_MAX);
            $this->fail('An unknown additional barcode ID must not print.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            $this->assertTrue(true);
        }
    }

    /**
     * Shows label buttons on saved boxes and extra barcodes only, not on rows added before saving.
     */
    public function testLabelButtonsShowOnlyOnSavedBoxesAndExtraBarcodes(): void
    {
        $shared = ['receiving_scanned_barcode' => '', 'receiving_box_full_code' => '', 'receiving_scan_requires_choice' => false];
        $boxes  = view('items/boxes_fields', $shared + [
            'box_rows' => [
                ['offer_id' => 7, 'box_kind' => 'box', 'quantity' => '12.000', 'price' => null, 'box_cost' => '1.00', 'offer_number' => 'BOX-7'],
                ['box_kind' => 'olba', 'offer_number' => 'BOX-NEW'],
            ],
            'lbp_rate' => 89500.0, 'show_boxes' => true, 'is_new_item' => false,
        ]);
        $this->assertSame(1, substr_count($boxes, ' data-print-offer-label>'));
        $this->assertStringContainsString('items/printBoxLabel/7', html_entity_decode($boxes, ENT_QUOTES | ENT_HTML5));

        $extra = view('items/barcodes_fields', $shared + [
            'extra_barcodes' => [22 => 'EXTRA-2', 11 => 'EXTRA-1'], 'show_extra_barcodes' => true,
            'item_info'      => (object) ['item_id' => 1],
        ]);
        $this->assertSame(2, substr_count($extra, ' data-print-offer-label>'));
        $this->assertMatchesRegularExpression('/data-barcode="EXTRA-2".*?printExtraBarcodeLabel\/22.*?data-barcode="EXTRA-1".*?printExtraBarcodeLabel\/11/s', html_entity_decode($extra, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * Returns the Code 128 bars of a barcode at the label height in the settings.
     */
    private function code128Bars(string $barcode): string
    {
        return (new BarcodeGeneratorSVG())->getBarcode($barcode, BarcodeGeneratorSVG::TYPE_CODE_128, 2, (new Barcode_lib())->get_barcode_config()['barcode_height']);
    }

    /**
     * Renders one item label endpoint with an isolated request and configuration override.
     *
     * @param array<string, mixed> $config_overrides
     */
    private function renderItemLabelAction(string $method, int $id, ?string $copies = null, array $config_overrides = []): string
    {
        $get     = $copies === null ? [] : ['copies' => $copies];
        $request = new IncomingRequest(new App(), new URI('/items/label-test/' . $id), null, new UserAgent());
        $request->setGlobal('get', $get);
        $request->setGlobal('request', $get);
        $controller = $this->makeItemsController([]);
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'barcode_lib', new Barcode_lib());
        $this->setControllerProperty($controller, 'config', array_replace(config(OSPOS::class)->settings, $config_overrides));
        ob_start();

        try {
            $controller->{$method}($id);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function itemSavePost(array $overrides = []): array
    {
        $post = array_replace([
            'name'                 => 'Item offer form fixture',
            'description'          => '',
            'category'             => 'Test',
            'item_type'            => (string) ITEM,
            'stock_type'           => (string) HAS_NO_STOCK,
            'supplier_id'          => '',
            'item_number'          => '',
            'cost_price'           => '20000',
            'unit_price'           => '40000',
            'reorder_level'        => '0',
            'receiving_quantity'   => '1',
            'qty_per_pack'         => '1',
            'pack_name'            => 'Each',
            'low_sell_item_id'     => (string) NEW_ENTRY,
            'hsn_code'             => '',
            'tax_mode'             => 'inherit',
            'tax_exemption_reason' => 'exempt',
            'tax_category_id'      => '',
            'tax_names'            => [],
            'tax_percents'         => [],
            'creation_date'        => '',
            'expiry_date'          => '',
            'reminder_date'        => '',
            'offers'               => [],
        ], $overrides);

        foreach ((new Stock_location())->get_undeleted_all()->getResultArray() as $location) {
            $post['quantity_' . $location['location_id']] ??= '0';
        }

        return $post;
    }

    private function saveItemThroughController(array $post, int $item_id = NEW_ENTRY, string $layout = 'shop'): array
    {
        $controller = $this->makeItemsController($post, $layout);
        ob_start();

        try {
            $controller->postSave($item_id);
            $response = json_decode((string) ob_get_contents(), true);
        } finally {
            ob_end_clean();
        }

        return is_array($response) ? $response : ['success' => false, 'message' => 'Invalid JSON response from Items::postSave.'];
    }

    /**
     * Returns one extra-barcode validation result from the real Items controller endpoint.
     */
    private function checkExtraBarcodeThroughController(string $barcode, int $item_id, string $main_barcode = ''): array|bool|string
    {
        $controller = $this->makeItemsController(['barcode' => $barcode, 'item_id' => (string) $item_id, 'main_barcode' => $main_barcode]);
        ob_start();

        try {
            $controller->postCheckExtraBarcode();
            $response = json_decode((string) ob_get_contents(), true);
        } finally {
            ob_end_clean();
        }

        return is_array($response) || is_bool($response) || is_string($response) ? $response : false;
    }

    private function createPlainItem(string $name, string $category = 'Test'): int
    {
        $item_data = [
            'name'                  => $name,
            'category'              => $category,
            'supplier_id'           => null,
            'item_number'           => 'ItemOffer_' . bin2hex(random_bytes(6)),
            'description'           => '',
            'cost_price'            => '0.20',
            'unit_price'            => '0.45',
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
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create the plain item offer fixture.');
        }

        $this->test_item_ids[] = (int) $item_data['item_id'];

        foreach ((new Stock_location())->get_undeleted_all()->getResultArray() as $location) {
            $this->database->table('item_quantities')->insert([
                'item_id'     => (int) $item_data['item_id'],
                'location_id' => (int) $location['location_id'],
                'quantity'    => 0,
            ]);
        }

        return (int) $item_data['item_id'];
    }

    private function createReportParty(string $table, string $first_name, string $last_name, array $values = []): int
    {
        $person_id = $this->insertFixtureRow('people', [
            'first_name' => $first_name,
            'last_name'  => $last_name,
            'deleted'    => 0,
        ]);
        $this->test_person_ids[] = $person_id;

        $party_table = $table === 'customers' ? 'customers' : 'suppliers';
        $defaults    = $party_table === 'customers'
            ? [
                'account_number' => 'OfferCustomer_' . bin2hex(random_bytes(4)),
                'taxable'        => 1,
                'discount'       => '0',
                'discount_type'  => PERCENT,
                'deleted'        => 0,
                'points'         => 0,
                'date'           => date('Y-m-d'),
            ]
            : [
                'company_name'   => $first_name . ' ' . $last_name,
                'account_number' => 'OfferSupplier_' . bin2hex(random_bytes(4)),
                'deleted'        => 0,
                'category'       => GOODS_SUPPLIER,
            ];
        $this->insertFixtureRow($party_table, array_replace(['person_id' => $person_id], $defaults, $values));

        return $person_id;
    }

    private function insertFixtureRow(string $table, array $values): int
    {
        $known_fields = array_flip($this->database->getFieldNames($table));
        $values       = array_intersect_key($values, $known_fields);

        foreach ($this->database->getFieldData($table) as $field) {
            if (array_key_exists($field->name, $values) || $field->primary_key || $field->default !== null || $field->nullable) {
                continue;
            }

            $type = strtolower((string) $field->type);
            if (str_contains($type, 'int') || str_contains($type, 'decimal') || str_contains($type, 'numeric') || str_contains($type, 'float')) {
                $values[$field->name] = 0;
            } elseif (str_contains($type, 'date') || str_contains($type, 'time')) {
                $values[$field->name] = date('Y-m-d H:i:s');
            } else {
                $values[$field->name] = '';
            }
        }

        if (! $this->database->table($table)->insert($values)) {
            throw new RuntimeException('Unable to create the item offer ' . $table . ' fixture.');
        }

        return (int) $this->database->insertID();
    }

    private function moneyInCents(mixed $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    private function getTestEmployeeId(): int
    {
        $employee = $this->database->table('employees')->select('person_id')->where('deleted', 0)->orderBy('person_id')->get()->getRow();
        if ($employee === null) {
            throw new RuntimeException('Item offer controller coverage needs an active employee.');
        }

        return (int) $employee->person_id;
    }

    private function assertOfferBarcodeRejectedByCsvImport(string $barcode, int $employee_id): void
    {
        $csv_path = tempnam(__DIR__, 'item-offer-import-');
        if ($csv_path === false) {
            throw new RuntimeException('Unable to create the item offer CSV fixture.');
        }

        file_put_contents($csv_path, implode("\n", [
            'Id,Barcode,"Item Name",Category,"Supplier ID","Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level",Description,"Allow Alt Description","Item has Serial Number",Image,HSN',
            '0,"' . str_replace('"', '""', $barcode) . '",CSV offer duplicate,Test,,20000,40000,,,,,0,Description,0,0,,',
        ]));
        $old_files           = $_FILES;
        $_FILES['file_path'] = [
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'items.csv',
            'tmp_name' => $csv_path,
            'type'     => 'text/csv',
            'size'     => filesize($csv_path),
        ];
        session()->set('person_id', $employee_id);
        $controller = $this->makeItemsController([], 'shop', new Employee());
        ob_start();

        try {
            $controller->postImportCsvFile();
            $response = json_decode((string) ob_get_contents(), true);
        } finally {
            ob_end_clean();
            $_FILES = $old_files;
            unlink($csv_path);
        }

        $this->assertIsArray($response);
        $this->assertFalse($response['success'] ?? true);
        $this->assertSame(0, $this->database->table('items')->where('name', 'CSV offer duplicate')->countAllResults());
    }

    private function assertOfferBarcodeRejectedByItemKitEndpoints(string $barcode): void
    {
        $request = new IncomingRequest(new App(), new URI('/item_kits/checkItemNumber'), null, new UserAgent());
        $request->setGlobal('post', ['item_kit_number' => $barcode, 'item_kit_id' => '']);
        $request->setGlobal('request', ['item_kit_number' => $barcode, 'item_kit_id' => '']);
        $controller = (new ReflectionClass(ItemKitsController::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'item_kit', new Item_kit());
        $this->setControllerProperty($controller, 'item_kit_items', new Item_kit_items());
        ob_start();
        $controller->postCheckItemNumber();
        $check_result = ob_get_clean();
        $this->assertSame('false', $check_result);

        $save_request = new IncomingRequest(new App(), new URI('/item_kits/save'), null, new UserAgent());
        $save_post    = [
            'name'              => 'Offer barcode kit',
            'item_kit_number'   => $barcode,
            'kit_item_id'       => '',
            'kit_discount'      => '0',
            'kit_discount_type' => (string) PERCENT,
            'price_option'      => (string) PRICE_ALL,
            'print_option'      => (string) PRINT_ALL,
            'description'       => '',
        ];
        $save_request->setGlobal('post', $save_post);
        $save_request->setGlobal('request', $save_post);
        $save_controller = (new ReflectionClass(ItemKitsController::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($save_controller, 'request', $save_request);
        $this->setControllerProperty($save_controller, 'item_kit', new Item_kit());
        $this->setControllerProperty($save_controller, 'item_kit_items', new Item_kit_items());
        ob_start();
        $save_controller->postSave(NEW_ENTRY);
        $save_result = json_decode((string) ob_get_clean(), true);
        $this->assertFalse($save_result['success']);
        $this->assertSame(0, $this->database->table('item_kits')->where('item_kit_number', $barcode)->countAllResults());
    }

    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass($controller))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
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

    private function quickOffersMigration(): Migration_item_offers_show_in_quick
    {
        return new Migration_item_offers_show_in_quick(Database::forge('tests'));
    }

    /**
     * Returns the idempotent migration for saved box fields.
     */
    private function boxesMigration(): Migration_item_boxes
    {
        return new Migration_item_boxes(Database::forge('tests'));
    }

    /**
     * Returns the idempotent migration for saved box names on sales.
     */
    private function salesItemBoxesMigration(): Migration_sales_item_boxes
    {
        return new Migration_sales_item_boxes(Database::forge('tests'));
    }

    /**
     * Returns the idempotent migration for extra item barcodes.
     */
    private function itemBarcodesMigration(): Migration_item_barcodes
    {
        return new Migration_item_barcodes(Database::forge('tests'));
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

    private function saveOfferSale(array $cart, int $employee_id, int $status, int $lbp_total, ?string $sale_discount = null, ?int $sale_discount_type = null, ?array $payments = [], int $customer_id = NEW_ENTRY): int
    {
        $sale_status = (string) $status;
        $sales_taxes = (new Tax_lib())->get_taxes($cart);
        $sale_id     = (new Sale())->save_value(
            NEW_ENTRY,
            $sale_status,
            $cart,
            $customer_id,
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

    /**
     * Saves a completed return cart through the real sale model and records its ID for cleanup.
     */
    private function saveBarcodeReturn(array $cart, int $employee_id): int
    {
        $tax_rows    = (new Tax_lib())->get_taxes($cart);
        $lbp_total   = get_lbp_cart_totals($cart, $tax_rows[1], '89500')['total'];
        $sale_status = (string) COMPLETED;
        $sale_id     = (new Sale())->save_value(
            NEW_ENTRY,
            $sale_status,
            $cart,
            NEW_ENTRY,
            $employee_id,
            'Extra item barcode return test',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            [],
            null,
            $tax_rows,
            $lbp_total,
            89500.0,
        );
        $this->assertGreaterThan(0, $sale_id);
        $this->test_sale_ids[] = $sale_id;

        return $sale_id;
    }
}
