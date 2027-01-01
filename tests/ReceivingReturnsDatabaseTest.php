<?php

namespace Tests;

use App\Controllers\Receivings as ReceivingsController;
use App\Controllers\Reports as ReportsController;
use App\Database\Migrations\Migration_item_barcodes;
use App\Database\Migrations\Migration_item_boxes;
use App\Database\Migrations\Migration_item_offers;
use App\Libraries\Barcode_lib;
use App\Libraries\Receiving_lib;
use App\Libraries\Token_lib;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\Reports\Detailed_receivings;
use App\Models\ReportsOverview;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use TypeError;

require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261212050000_item_offers.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';
require_once APPPATH . 'Database/Migrations/20261228000000_item_boxes.php';
require_once APPPATH . 'Database/Migrations/20261229000000_item_barcodes.php';

/**
 * Checks receiving returns through the controller and database.
 *
 * @internal
 */
final class ReceivingReturnsDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $kit_ids            = [];
    private array $receiving_ids      = [];
    private array $saved_session      = [];
    private array $saved_settings     = [];
    private int $location_id          = 0;
    private int $second_location_id   = 0;
    private int $administrator_id     = 0;

    /**
     * Connects to the seeded database and saves the receiving session and settings.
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

        if (! $this->database->tableExists('audit_log')) {
            (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
        }
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
        (new Migration_item_offers(Database::forge('tests')))->up();
        (new Migration_item_boxes(Database::forge('tests')))->up();
        (new Migration_item_barcodes(Database::forge('tests')))->up();

        helper(['currency', 'locale']);
        $this->saved_settings                                               = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        config(OSPOS::class)->settings['receiving_cost_includes_vat']       = false;
        config(OSPOS::class)->settings['lbp_exchange_rate']                 = '90000';
        config(OSPOS::class)->settings['currency_decimals']                 = '2';
        config(OSPOS::class)->settings['multi_pack_enabled']                = false;

        $session_keys = ['person_id', 'recv_cart', 'recv_stock_source', 'recv_stock_destination', 'recv_mode', 'recv_comment', 'recv_reference', 'recv_supplier_id', 'recv_currency', 'recv_exchange_rate', 'recv_print_after_sale', 'recv_processed_ops'];

        foreach ($session_keys as $key) {
            $this->saved_session[$key] = session()->has($key)
                ? ['present' => true, 'value' => session()->get($key)]
                : ['present' => false];
        }

        $administrator = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($administrator === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }
        $this->administrator_id = (int) $administrator->person_id;
        session()->set('person_id', $this->administrator_id);

        $this->location_id = (new Stock_location())->get_default_location_id('receivings');
        $this->prepareReceiving('receive', 'USD', 'shop');
    }

    /**
     * Removes saved test data and restores the session and settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();

            foreach ($this->receiving_ids as $receiving_id) {
                $this->database->table('audit_log')->where('record_type', 'receiving')->where('record_id', $receiving_id)->delete();
                $this->database->table('inventory')->where('trans_comment', 'RECV ' . $receiving_id)->delete();
                $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->delete();
                $this->database->table('receivings')->where('receiving_id', $receiving_id)->delete();
            }

            foreach ($this->kit_ids as $kit_id) {
                $this->database->table('item_kit_items')->where('item_kit_id', $kit_id)->delete();
                $this->database->table('item_kits')->where('item_kit_id', $kit_id)->delete();
            }

            foreach ($this->item_ids as $item_id) {
                $this->database->table('audit_log')->where('record_type', 'item')->where('record_id', $item_id)->delete();
                $this->database->table('item_barcodes')->where('item_id', $item_id)->delete();
                $this->database->table('item_offers')->where('item_id', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }

            if ($this->second_location_id > 0) {
                $location_permission_ids = array_column(
                    $this->database->table('permissions')->select('permission_id')->where('location_id', $this->second_location_id)->get()->getResultArray(),
                    'permission_id',
                );
                if ($location_permission_ids !== []) {
                    $this->database->table('grants')->whereIn('permission_id', $location_permission_ids)->delete();
                }
                $this->database->table('permissions')->where('location_id', $this->second_location_id)->delete();
                $this->database->table('item_quantities')->where('location_id', $this->second_location_id)->delete();
                $this->database->table('stock_locations')->where('location_id', $this->second_location_id)->delete();
            }

            $this->dropSalesReportTables();
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
        }

        foreach ($this->saved_session as $key => $state) {
            if ($state['present']) {
                session()->set($key, $state['value']);
            } else {
                session()->remove($key);
            }
        }

        config(OSPOS::class)->settings = $this->saved_settings;
        parent::tearDown();
    }

    /**
     * New cart lines count pieces while return lines loaded from an old receiving keep its multiplier.
     */
    public function testNewLinesUseOneReceivingUnitAndSavedReturnsKeepTheirStoredMultiplier(): void
    {
        $item_id = $this->createItem('3.00', 12, 0, 10, 'Receiving quantity contract item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $library->add_item((string) $item_id, 1, $this->location_id, 0, PERCENT, null, '', '', 12);

        $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);
        $this->assertSame([1 => 'x1'], $library->get_cart()[1]['receiving_quantity_choices']);
        $this->edit($library, 1, $item_id, ['receiving_quantity' => '12']);
        $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);

        $library->set_reference($this->newReference('piece-receiving'));
        $new_receiving_id = $this->complete($library);
        $this->assertSame('1.000', $this->receivingRows($new_receiving_id)[0]['receiving_quantity']);

        $legacy_line                       = $this->directLine($item_id, $this->location_id, 2, 3);
        $legacy_line['receiving_quantity'] = 12;
        $saved_id                          = $this->saveDirectReceiving([1 => $legacy_line]);
        $return_library                    = $this->prepareReceiving('return', 'USD', 'shop');
        $this->captureAction($this->makeController($return_library, ['item' => 'RECV ' . $saved_id]), 'postAdd');

        $loaded = $return_library->get_cart()[1];
        $this->assertTrue($loaded['saved_receiving']);
        $this->assertSame(12.0, (float) $loaded['receiving_quantity']);
        $this->assertSame('2.000', $this->receivingRows($saved_id)[0]['quantity_purchased']);

        // Scanning the same item again starts its own piece line instead of growing the old pack line.
        $loaded_quantity = (float) $loaded['quantity'];
        $this->assertTrue($return_library->add_item((string) $item_id, 1, $this->location_id, 0, PERCENT));
        $cart = $return_library->get_cart();
        $this->assertCount(2, $cart);
        $this->assertSame($loaded_quantity, (float) $cart[1]['quantity']);
        $this->assertSame(12.0, (float) $cart[1]['receiving_quantity']);
        $this->assertSame(1.0, (float) $cart[2]['receiving_quantity']);
    }

    /**
     * Scanning the same item never joins a box line, including a line with unknown pieces.
     */
    public function testScanningAgainKeepsPackLinesSeparateFromPieceLines(): void
    {
        $item_id = $this->createItem('1.00', 12, 0, 10, 'Scan pack separation item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');

        foreach ([120.0, 0.0] as $pack_size) {
            $library->set_cart([1 => array_merge($this->directLine($item_id, $this->location_id, 1, 1), [
                'receiving_quantity' => $pack_size,
                'pack_unit'          => 'box',
                'pack_price'         => null,
                'saved_receiving'    => true,
            ])]);
            $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
            $cart = $library->get_cart();

            $this->assertCount(2, $cart);
            $this->assertSame('box', $cart[1]['pack_unit']);
            $this->assertSame(1.0, (float) $cart[2]['quantity']);
            $this->assertSame(1.0, (float) $cart[2]['receiving_quantity']);
        }

        $library->set_cart([1 => $this->directLine($item_id, $this->location_id, 1, 1)]);
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $this->assertCount(1, $library->get_cart());
        $this->assertSame(2.0, (float) $library->get_cart()[1]['quantity']);
    }

    /**
     * Keeps old and new saved delivery amounts when the wholesale price VAT setting changes before a return.
     */
    public function testSavedReceivingVatBasisSurvivesSettingChangesAndReturns(): void
    {
        $item_id = $this->createItem('0.00', 1, 11, 0, 'Saved VAT basis item');

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = false;
            $old                                                          = $this->prepareReceiving('receive', 'USD', $layout);
            $this->assertTrue($old->add_item((string) $item_id, 1, $this->location_id, 0, FIXED, 11.10));
            $this->assertEqualsWithDelta(12.32, (float) $old->get_cart()[1]['total'], 0.000001, $layout);
            $old_id = $this->complete($old);
            $oldRow = $this->receivingRows($old_id)[0];
            $this->assertSame('0', $oldRow['price_includes_vat'], $layout);
            $this->assertSame('1.22', $oldRow['vat_amount'], $layout);

            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
            $reprint                                                      = $this->prepareReceiving('receive', 'USD', $layout);
            $reprint->copy_entire_receiving($old_id);
            $this->assertEqualsWithDelta(12.32, (float) $reprint->get_cart()[1]['total'], 0.000001, $layout);
            $old_receipt = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$old_id]);
            $this->assertStringContainsString(to_currency('11.10'), $old_receipt, $layout);
            $this->assertStringContainsString(to_currency('1.22'), $old_receipt, $layout);
            $this->assertStringContainsString(to_currency('12.32'), $old_receipt, $layout);
            $return_old = $this->prepareReceiving('return', 'USD', $layout);
            $this->assertTrue($return_old->return_entire_receiving($old_id));
            $this->assertFalse($return_old->get_cart()[1]['price_includes_vat']);
            $this->assertEqualsWithDelta(-12.32, (float) $return_old->get_cart()[1]['total'], 0.000001, $layout);
            $return_old_id  = $this->complete($return_old);
            $return_old_row = $this->receivingRows($return_old_id)[0];
            $this->assertSame('0', $return_old_row['price_includes_vat'], $layout);
            $this->assertSame('-1.22', $return_old_row['vat_amount'], $layout);

            $new = $this->prepareReceiving('receive', 'USD', $layout);
            $this->assertTrue($new->add_item((string) $item_id, 1, $this->location_id, 0, FIXED, 11.10));
            $this->assertTrue($new->get_cart()[1]['price_includes_vat']);
            $this->assertEqualsWithDelta(11.10, (float) $new->get_cart()[1]['total'], 0.000001, $layout);
            $new_id = $this->complete($new);
            $newRow = $this->receivingRows($new_id)[0];
            $this->assertSame('1', $newRow['price_includes_vat'], $layout);
            $this->assertSame('1.10', $newRow['vat_amount'], $layout);

            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = false;
            $return_new                                                   = $this->prepareReceiving('return', 'USD', $layout);
            $new_receipt                                                  = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$new_id]);
            $this->assertStringContainsString(to_currency('10.00'), $new_receipt, $layout);
            $this->assertStringContainsString(to_currency('1.10'), $new_receipt, $layout);
            $this->assertStringContainsString(to_currency('11.10'), $new_receipt, $layout);
            $this->assertTrue($return_new->return_entire_receiving($new_id));
            $this->assertTrue($return_new->get_cart()[1]['price_includes_vat']);
            $this->assertEqualsWithDelta(-11.10, (float) $return_new->get_cart()[1]['total'], 0.000001, $layout);
            $return_new_id  = $this->complete($return_new);
            $return_new_row = $this->receivingRows($return_new_id)[0];
            $this->assertSame('1', $return_new_row['price_includes_vat'], $layout);
            $this->assertSame('-1.10', $return_new_row['vat_amount'], $layout);
        }
    }

    /**
     * Restores saved VAT, free units, piece counts, box values, and costs after repeated stock-move mode changes.
     */
    public function testSavedReceivingValuesReturnAfterRequisitionInBothLayouts(): void
    {
        $cases = [
            [
                'name'               => 'Piece delivery', 'quantity' => 10, 'price' => 1.00, 'discount' => 0, 'free_quantity' => 0,
                'receiving_quantity' => 1, 'vat_rate' => 11, 'price_includes_vat' => false,
                'expected_net'       => 10.00, 'expected_vat' => 1.10, 'expected_total' => 11.10,
                'saved_vat_rate'     => '11.000', 'saved_vat_amount' => '-1.10', 'saved_free_quantity' => '0.000',
                'saved_pack_unit'    => null, 'saved_pack_price' => null,
            ],
            [
                'name'               => 'VAT inside price', 'quantity' => 10, 'price' => 1.11, 'discount' => 0, 'free_quantity' => 0,
                'receiving_quantity' => 1, 'vat_rate' => 11, 'price_includes_vat' => true,
                'expected_net'       => 10.00, 'expected_vat' => 1.10, 'expected_total' => 11.10,
                'saved_vat_rate'     => '11.000', 'saved_vat_amount' => '-1.10', 'saved_free_quantity' => '0.000',
                'saved_pack_unit'    => null, 'saved_pack_price' => null,
            ],
            [
                'name'               => 'Two boxes', 'quantity' => 2, 'price' => 0.42, 'discount' => 0, 'free_quantity' => 0,
                'receiving_quantity' => 12, 'vat_rate' => 11, 'price_includes_vat' => false,
                'expected_net'       => 10.00, 'expected_vat' => 1.10, 'expected_total' => 11.10,
                'saved_vat_rate'     => '11.000', 'saved_vat_amount' => '-1.10', 'saved_free_quantity' => '0.000',
                'saved_pack_unit'    => 'box', 'saved_pack_price' => '5.00',
            ],
            [
                'name'               => 'Free units', 'quantity' => 12, 'price' => 1.00, 'discount' => 0, 'free_quantity' => 2,
                'receiving_quantity' => 1, 'vat_rate' => 11, 'price_includes_vat' => false,
                'expected_net'       => 10.00, 'expected_vat' => 1.10, 'expected_total' => 11.10,
                'saved_vat_rate'     => '11.000', 'saved_vat_amount' => '-1.10', 'saved_free_quantity' => '-2.000',
                'saved_pack_unit'    => null, 'saved_pack_price' => null,
            ],
            [
                'name'               => 'Fixed discount', 'quantity' => 11, 'price' => 1.00, 'discount' => 1.00, 'free_quantity' => 0,
                'receiving_quantity' => 1, 'vat_rate' => 11, 'price_includes_vat' => false,
                'expected_net'       => 10.00, 'expected_vat' => 1.10, 'expected_total' => 11.10,
                'saved_vat_rate'     => '11.000', 'saved_vat_amount' => '-1.10', 'saved_free_quantity' => '0.000',
                'saved_pack_unit'    => null, 'saved_pack_price' => null,
            ],
            [
                'name'               => 'Saved without VAT', 'quantity' => 10, 'price' => 1.00, 'discount' => 0, 'free_quantity' => 0,
                'receiving_quantity' => 1, 'vat_rate' => 0, 'price_includes_vat' => false,
                'expected_net'       => 10.00, 'expected_vat' => 0.00, 'expected_total' => 10.00,
                'saved_vat_rate'     => '0.000', 'saved_vat_amount' => '0.00', 'saved_free_quantity' => '0.000',
                'saved_pack_unit'    => null, 'saved_pack_price' => null,
            ],
        ];

        foreach (['shop', 'restaurant'] as $layout) {
            $source_lines = [];

            foreach ($cases as $index => &$case) {
                $item_id         = $this->createItem((string) $case['price'], (float) $case['receiving_quantity'], 11, 0, $case['name']);
                $case['item_id'] = $item_id;
                $single_line     = $this->prepareReceiving('receive', 'USD', $layout);
                $this->assertTrue($single_line->add_item(
                    (string) $item_id,
                    (float) $case['quantity'],
                    $this->location_id,
                    (float) $case['discount'],
                    FIXED,
                    (float) $case['price'],
                    '',
                    '',
                    (float) $case['receiving_quantity'],
                    null,
                    false,
                    (float) $case['free_quantity'],
                    (float) $case['vat_rate'],
                ));
                $line                       = $single_line->get_cart()[1];
                $line['line']               = $index + 1;
                $line['price_includes_vat'] = $case['price_includes_vat'];
                if ($case['name'] === 'Two boxes') {
                    $this->ensureSavedBoxForEdit($item_id, ['pack_unit' => 'box', 'receiving_quantity' => '12']);
                    $line = array_replace($line, [
                        'price'                      => 0.42,
                        'receiving_quantity'         => 12.0,
                        'pack_unit'                  => 'box',
                        'pack_price'                 => 5.0,
                        'pack_price_manually_edited' => true,
                    ]);
                }
                $source_lines[$index + 1] = $line;
            }
            unset($case);

            $source_id = $this->saveDirectReceiving($source_lines);
            $library   = $this->prepareReceiving('return', 'USD', $layout);
            $loaded    = $this->captureAction($this->makeController($library, ['item' => 'RECV ' . $source_id]), 'postAdd');
            $this->assertStringContainsString('data-op-status="ok"', $loaded, $layout);
            $this->assertCount(count($cases), $library->get_cart(), $layout);
            $loaded_cart                                  = $library->get_cart();
            $loaded_cart[3]['pack_price_manually_edited'] = true;
            $library->set_cart($loaded_cart);

            $original = [];

            foreach ($cases as $index => $case) {
                $line = $library->get_cart()[$index + 1];
                $this->assertEqualsWithDelta(-$case['expected_net'], (float) $line['net'], 0.000001, $layout . ' ' . $case['name']);
                $this->assertEqualsWithDelta(-$case['expected_vat'], (float) $line['vat'], 0.000001, $layout . ' ' . $case['name']);
                $this->assertEqualsWithDelta(-$case['expected_total'], (float) $line['total'], 0.000001, $layout . ' ' . $case['name']);

                foreach (['vat_rate', 'free_quantity', 'quantity', 'receiving_quantity', 'pack_unit', 'pack_price', 'pack_price_manually_edited', 'price', 'unit_barcode'] as $field) {
                    $original[$case['item_id']][$field] = $line[$field] ?? null;
                }
            }

            $this->changeMode($library, 'requisition');
            $first_requisition = $library->get_cart();
            $this->changeMode($library, 'requisition');
            $this->assertSame($first_requisition, $library->get_cart(), $layout . ' repeated Requisition');
            // A line refreshed during the stock move, after its item was edited, still comes back as its box.
            $this->assertTrue($library->refresh_item($cases[2]['item_id']), $layout);
            $this->changeMode($library, 'return');

            foreach ($cases as $index => $case) {
                $line = $library->get_cart()[$index + 1];

                foreach ($original[$case['item_id']] as $field => $value) {
                    $this->assertSame($value, $line[$field] ?? null, $layout . ' ' . $case['name'] . ' ' . $field);
                }
                $this->assertArrayNotHasKey('requisition_restore', $line, $layout . ' ' . $case['name']);
                $this->assertEqualsWithDelta(-$case['expected_net'], (float) $line['net'], 0.000001, $layout . ' ' . $case['name']);
                $this->assertEqualsWithDelta(-$case['expected_vat'], (float) $line['vat'], 0.000001, $layout . ' ' . $case['name']);
                $this->assertEqualsWithDelta(-$case['expected_total'], (float) $line['total'], 0.000001, $layout . ' ' . $case['name']);
            }
            $this->assertEqualsWithDelta(-65.50, (float) $library->get_total(), 0.000001, $layout);

            $this->changeMode($library, 'receive');

            foreach ($cases as $index => $case) {
                $line = $library->get_cart()[$index + 1];
                $this->assertEqualsWithDelta($case['expected_total'], (float) $line['total'], 0.000001, $layout . ' Receive ' . $case['name']);
                if ($case['name'] === 'Fixed discount') {
                    $this->assertSame(1.0, (float) $line['discount'], $layout . ' fixed discount Receive sign');
                }
            }
            $this->changeMode($library, 'return');
            $this->assertEqualsWithDelta(-65.50, (float) $library->get_total(), 0.000001, $layout . ' back to Return');

            $library->set_reference($this->newReference('requisition-return-values'));
            $return_id = $this->complete($library);
            $rows      = $this->receivingRows($return_id);
            $this->assertCount(count($cases), $rows, $layout);

            foreach ($cases as $index => $case) {
                $row = $rows[$index];
                $this->assertSame($case['saved_vat_rate'], $row['vat_rate'], $layout . ' ' . $case['name']);
                $this->assertSame($case['saved_vat_amount'], $row['vat_amount'], $layout . ' ' . $case['name']);
                $this->assertSame($case['saved_free_quantity'], $row['free_quantity'], $layout . ' ' . $case['name']);
                $this->assertSame($case['saved_pack_unit'], $row['pack_unit'], $layout . ' ' . $case['name']);
                $this->assertSame($case['saved_pack_price'], $row['pack_price'], $layout . ' ' . $case['name']);
                $this->assertSame($case['price_includes_vat'] ? '1' : '0', $row['price_includes_vat'], $layout . ' ' . $case['name']);
                if ($case['name'] === 'Two boxes') {
                    $this->assertSame('12.000', $row['receiving_quantity'], $layout);
                    $this->assertSame('0.42', $row['item_unit_price'], $layout);
                }
            }
        }
    }

    /**
     * Returns a saved LBP delivery from Requisition to Receive with its original VAT and positive amount.
     */
    public function testSavedLbpReceivingReturnsFromRequisitionToReceiveInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $item_id = $this->createItem('90000.00', 1, 11, 0, 'Saved LBP stock item');
            $source  = $this->prepareReceiving('receive', 'LBP', $layout);
            $source->set_exchange_rate(90_000);
            $this->assertTrue($source->add_item((string) $item_id, 10, $this->location_id, 0, FIXED, 90_000, '', '', 1, null, false, 0, 11));
            $source_id = $this->complete($source);

            $library = $this->prepareReceiving('return', 'LBP', $layout);
            $this->assertTrue($library->return_entire_receiving($source_id));
            $this->assertEqualsWithDelta(-999_000.00, (float) $library->get_total(), 0.000001, $layout . ' before Requisition');
            $this->changeMode($library, 'requisition');
            $this->changeMode($library, 'receive');

            $line = $library->get_cart()[1];
            $this->assertSame(10.0, (float) $line['quantity'], $layout);
            $this->assertSame(11.0, (float) $line['vat_rate'], $layout);
            $this->assertSame(90_000.0, (float) $line['price'], $layout);
            $this->assertSame('99000.00', $line['vat'], $layout);
            $this->assertEqualsWithDelta(999_000.00, (float) $line['total'], 0.000001, $layout);
            $this->assertEqualsWithDelta(999_000.00, (float) $library->get_total(), 0.000001, $layout);
        }
    }

    /**
     * Keeps edits to a saved box as pieces, refreshes VAT on a new scan, and reads old requisition carts.
     */
    public function testEditedSavedAndNewReceivingLinesKeepTheirModeValues(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $saved_item = $this->createItem('0.42', 12, 11, 0, 'Saved edited mode item');
            $new_item   = $this->createItem('1.00', 1, 11, 0, 'New scanned mode item');
            $this->ensureSavedBoxForEdit($saved_item, ['pack_unit' => 'box', 'receiving_quantity' => '12']);
            $saved_line = array_replace($this->directLine($saved_item, $this->location_id, 12, 1.00), [
                'quantity'           => 2.0,
                'price'              => 0.42,
                'receiving_quantity' => 12.0,
                'pack_unit'          => 'box',
                'pack_price'         => 5.0,
                'free_quantity'      => 1.0,
                'vat_rate'           => 11.0,
            ]);
            $this->prepareReceiving('receive', 'USD', $layout);
            $source_id = $this->saveDirectReceiving([1 => $saved_line]);
            $library   = $this->prepareReceiving('return', 'USD', $layout);
            $this->assertTrue($library->return_entire_receiving($source_id));

            $this->changeMode($library, 'requisition');
            $this->changeMode($library, 'return');
            $cart = $library->get_cart();
            $this->assertCount(1, $cart, $layout);
            $this->assertSame(-2.0, (float) $cart[1]['quantity'], $layout);
            $this->assertSame('box', $cart[1]['pack_unit'], $layout);
            $this->assertSame(12.0, (float) $cart[1]['receiving_quantity'], $layout);
            $this->assertSame(5.0, (float) $cart[1]['pack_price'], $layout);
            $this->assertSame(-1.0, (float) $cart[1]['free_quantity'], $layout);
            $this->assertSame(11.0, (float) $cart[1]['vat_rate'], $layout);
            $this->assertEqualsWithDelta(-5.55, (float) $cart[1]['total'], 0.000001, $layout);

            $this->changeMode($library, 'requisition');
            $quantity_edit = $this->edit($library, 1, $saved_item, [
                'currency'      => 'USD', 'price' => '1.00', 'quantity' => '7', 'receiving_quantity' => '1',
                'free_quantity' => '0', 'discount' => '0', 'discount_type' => (string) FIXED, 'pack_unit' => '',
            ]);
            $this->assertStringContainsString('data-op-status="ok"', $quantity_edit, $layout);
            $this->changeMode($library, 'return');
            $line = $library->get_cart()[1];
            $this->assertSame(-7.0, (float) $line['quantity'], $layout);
            $this->assertSame(0.0, (float) $line['free_quantity'], $layout);
            $this->assertNull($line['pack_unit'], $layout);
            $this->assertSame(11.0, (float) $line['vat_rate'], $layout);
            $this->assertEqualsWithDelta(-7.77, (float) $line['total'], 0.000001, $layout);

            $this->changeMode($library, 'requisition');
            $price_edit = $this->edit($library, 1, $saved_item, [
                'currency'      => 'USD', 'price' => '1.25', 'quantity' => '7', 'receiving_quantity' => '1',
                'free_quantity' => '0', 'discount' => '0', 'discount_type' => (string) FIXED, 'pack_unit' => '',
            ]);
            $this->assertStringContainsString('data-op-status="ok"', $price_edit, $layout);
            $this->changeMode($library, 'return');
            $line = $library->get_cart()[1];
            $this->assertSame(-7.0, (float) $line['quantity'], $layout);
            $this->assertSame(1.25, (float) $line['price'], $layout);
            $this->assertSame(0.0, (float) $line['free_quantity'], $layout);
            $this->assertSame(11.0, (float) $line['vat_rate'], $layout);
            $this->assertEqualsWithDelta(-9.71, (float) $line['total'], 0.000001, $layout);

            $new_return = $this->prepareReceiving('return', 'USD', $layout);
            $this->assertTrue($new_return->add_item((string) $new_item, 2, $this->location_id, 0, FIXED, 1.00));
            $this->changeMode($new_return, 'requisition');
            $this->changeMode($new_return, 'return');
            $new_line = $new_return->get_cart()[1];
            $this->assertFalse($new_line['saved_receiving'], $layout);
            $this->assertSame(-2.0, (float) $new_line['quantity'], $layout);
            $this->assertSame(11.0, (float) $new_line['vat_rate'], $layout);
            $this->assertEqualsWithDelta(-2.22, (float) $new_line['total'], 0.000001, $layout);
        }

        $item_id = $this->createItem('1.00', 1, 11, 0, 'Legacy requisition mode item');
        $legacy  = $this->prepareReceiving('requisition', 'USD', 'shop');
        $legacy->set_cart([1 => array_replace($this->directLine($item_id, $this->location_id, 5, 1.00), [
            'saved_receiving' => true,
            'free_quantity'   => 0.0,
            'vat_rate'        => 0.0,
        ])]);
        $legacy->set_mode('return');
        $legacy->apply_mode_to_lines('requisition');
        $line = $legacy->get_cart()[1];
        $this->assertSame(-5.0, (float) $line['quantity']);
        $this->assertSame(0.0, (float) $line['vat_rate']);
        $this->assertSame(0.0, (float) $line['free_quantity']);
        $this->assertArrayNotHasKey('requisition_restore', $line);
    }

    /**
     * Keeps one hundred distinct saved receiving lines through repeated mode changes in both layouts.
     */
    public function testOneHundredSavedReceivingLinesSurviveRequisitionInBothLayouts(): void
    {
        $source_lines = [];

        for ($index = 1; $index <= 100; $index++) {
            $item_id = $this->createItem('1.00', 1, 11, 0, 'Hundred line item ' . $index);
            $line    = array_replace($this->directLine($item_id, $this->location_id, 1, 1.00, $index), [
                'vat_rate' => 11.0,
            ]);
            $source_lines[$index] = $line;
        }
        $source_id = $this->saveDirectReceiving($source_lines);

        foreach (['shop', 'restaurant'] as $layout) {
            $library = $this->prepareReceiving('return', 'USD', $layout);
            $this->assertTrue($library->return_entire_receiving($source_id));
            $before = $library->get_cart();
            $this->assertCount(100, $before, $layout);
            $this->assertCount(100, array_unique(array_column($before, 'item_id')), $layout);
            $this->assertEqualsWithDelta(-111.00, (float) $library->get_total(), 0.000001, $layout);

            $this->changeMode($library, 'requisition');
            $this->changeMode($library, 'requisition');
            $this->changeMode($library, 'return');
            $after = $library->get_cart();
            $this->assertCount(100, $after, $layout);
            $this->assertEqualsWithDelta(-111.00, (float) $library->get_total(), 0.000001, $layout);
            $this->assertSame($before[1]['quantity'], $after[1]['quantity'], $layout);
            $this->assertSame($before[100]['quantity'], $after[100]['quantity'], $layout);
        }
    }

    /**
     * Runs the VAT-price setting through receiving scan, edit, finish, receipt, reports, audit, and drawer reads.
     */
    public function testReceivingVatBasisFlowsThroughControllerReportsAndDrawerInBothLayouts(): void
    {
        $overview = new ReportsOverview();
        $today    = new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
        $start    = $today->setTime(0, 0);
        $end      = $today->setTime(23, 59, 59);

        foreach (['shop', 'restaurant'] as $layout) {
            foreach ([false, true] as $priceIncludesVat) {
                config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $priceIncludesVat;
                $item_id                                                      = $this->createItem('11.10', 1, 11, 0, 'Controller VAT basis item');
                $this->dropSalesReportTables();
                $before = $overview->getReceiptData($start, $end, true);
                $this->dropSalesReportTables();
                $library = $this->prepareReceiving('receive', 'USD', $layout);
                $scan    = $this->captureAction($this->makeController($library, ['item' => (string) $item_id]), 'postAdd');

                $expected = $priceIncludesVat
                    ? ['net' => 10.00, 'vat' => 1.10, 'total' => 11.10, 'flag' => '1']
                    : ['net' => 11.10, 'vat' => 1.22, 'total' => 12.32, 'flag' => '0'];
                $this->assertStringContainsString('data-op-status="ok"', $scan, $layout);
                $screen = $this->edit($library, 1, $item_id, [
                    'currency' => 'USD', 'price' => '11.10', 'quantity' => '1', 'receiving_quantity' => '1',
                ]);
                $cart = $library->get_cart()[1];
                $this->assertEqualsWithDelta($expected['net'], (float) $cart['net'], 0.000001, $layout);
                $this->assertSame(number_format($expected['vat'], 2, '.', ''), $cart['vat'], $layout);
                $this->assertEqualsWithDelta($expected['total'], (float) $cart['total'], 0.000001, $layout);
                $this->assertStringContainsString('data-live="subtotal-main">' . to_currency((string) $expected['net']), $screen, $layout);
                $this->assertStringContainsString('data-live="vat-main">' . to_currency((string) $expected['vat']), $screen, $layout);
                $this->assertStringContainsString('data-live="total-due-main">' . to_currency((string) $expected['total']), $screen, $layout);

                $receiving_id = $this->complete($library);
                $receipt      = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$receiving_id]);
                $line         = $this->receivingRows($receiving_id)[0];
                $this->assertStringContainsString(to_currency((string) $expected['net']), $receipt, $layout);
                $this->assertStringContainsString(to_currency((string) $expected['vat']), $receipt, $layout);
                $this->assertStringContainsString(to_currency((string) $expected['total']), $receipt, $layout);
                $this->assertSame($expected['flag'], $line['price_includes_vat'], $layout);
                $this->assertSame(number_format($expected['vat'], 2, '.', ''), $line['vat_amount'], $layout);

                $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
                $report = new Detailed_receivings();
                $report->create(['receiving_id' => $receiving_id]);
                $reportRow = $report->getDataByReceivingId((string) $receiving_id);
                $this->assertEqualsWithDelta($expected['net'], (float) $reportRow['subtotal'], 0.000001, $layout);
                $this->assertEqualsWithDelta($expected['vat'], (float) $reportRow['vat'], 0.000001, $layout);
                $this->assertEqualsWithDelta($expected['total'], (float) $reportRow['total'], 0.000001, $layout);

                $audit = $this->auditSnapshot($receiving_id);
                $this->assertEqualsWithDelta($expected['net'], (float) $audit['subtotal'], 0.000001, $layout);
                $this->assertEqualsWithDelta($expected['vat'], (float) $audit['vat'], 0.000001, $layout);
                $this->assertEqualsWithDelta($expected['total'], (float) $audit['total'], 0.000001, $layout);
                $this->assertSame((int) $expected['flag'], (int) $audit['lines'][0]['price_includes_vat'], $layout);

                $this->dropSalesReportTables();
                $after = $overview->getReceiptData($start, $end, true);
                $this->dropSalesReportTables();
                $this->assertEqualsWithDelta($expected['total'], (float) $after['bought_total'] - (float) $before['bought_total'], 0.000001, $layout);
                $this->assertEqualsWithDelta($expected['total'], (float) $after['cash_receivings']['total'] - (float) $before['cash_receivings']['total'], 0.000001, $layout);
                $this->assertEqualsWithDelta(-$expected['total'], (float) $after['drawer_cash']['total'] - (float) $before['drawer_cash']['total'], 0.000001, $layout);
            }
        }
    }

    /**
     * Saves a typed supplier return with VAT already included in its entered piece price.
     */
    public function testTypedReturnKeepsInclusiveVatPriceBasis(): void
    {
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $item_id                                                      = $this->createItem('11.10', 1, 11, 0, 'Typed inclusive return item');
        $library                                                      = $this->prepareReceiving('return', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => (string) $item_id]), 'postAdd');
        $screen = $this->edit($library, 1, $item_id, [
            'currency' => 'USD', 'price' => '11.10', 'quantity' => '1', 'receiving_quantity' => '1',
        ]);
        $cart = $library->get_cart()[1];

        $this->assertTrue($cart['price_includes_vat']);
        $this->assertEqualsWithDelta(-10.00, (float) $cart['net'], 0.000001);
        $this->assertSame('-1.10', $cart['vat']);
        $this->assertEqualsWithDelta(-11.10, (float) $cart['total'], 0.000001);
        $this->assertStringContainsString('data-live="vat-main">' . to_currency('-1.10'), $screen);
        $this->assertStringContainsString('data-live="total-due-main">' . to_currency('-11.10'), $screen);

        $receiving_id = $this->complete($library);
        $line         = $this->receivingRows($receiving_id)[0];
        $audit        = $this->auditSnapshot($receiving_id);
        $this->assertSame('-1.10', $line['vat_amount']);
        $this->assertSame('1', $line['price_includes_vat']);
        $this->assertSame(1, (int) $audit['lines'][0]['price_includes_vat']);
    }

    /**
     * Keeps a saved return line separate from a new scan when their saved VAT-price rules differ.
     */
    public function testMixedVatBasisReturnsKeepBothScannedTotalsInDetailedReport(): void
    {
        foreach ([false, true] as $savedPriceIncludesVat) {
            $item_id                                                      = $this->createItem('11.10', 1, 11, 0, 'Mixed return VAT basis item');
            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $savedPriceIncludesVat;
            $source                                                       = $this->prepareReceiving('receive', 'USD', 'shop');
            $this->captureAction($this->makeController($source, ['item' => (string) $item_id]), 'postAdd');
            $source_id = $this->complete($source);

            $currentPriceIncludesVat                                      = ! $savedPriceIncludesVat;
            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $currentPriceIncludesVat;
            $return                                                       = $this->prepareReceiving('return', 'USD', 'shop');
            $this->assertTrue($return->return_entire_receiving($source_id));
            $savedTotal = $savedPriceIncludesVat ? -11.10 : -12.32;
            $scanTotal  = $currentPriceIncludesVat ? -11.10 : -12.32;
            // The page refuses this mix now; a return saved earlier can still hold it.
            $this->assertTrue($return->add_item((string) $item_id, 1, $this->location_id));
            $cart = $return->get_cart();

            $this->assertCount(2, $cart);
            $this->assertSame($savedPriceIncludesVat, (bool) $cart[1]['price_includes_vat']);
            $this->assertSame($currentPriceIncludesVat, (bool) $cart[2]['price_includes_vat']);
            $this->assertEqualsWithDelta($savedTotal, (float) $cart[1]['total'], 0.000001);
            $this->assertEqualsWithDelta($scanTotal, (float) $cart[2]['total'], 0.000001);
            $this->assertEqualsWithDelta(-23.42, (float) $return->get_total(), 0.000001);

            $return_id = $this->complete($return);
            $savedRows = $this->receivingRows($return_id);
            $this->assertCount(2, $savedRows);
            $this->assertSame($savedPriceIncludesVat ? '1' : '0', $savedRows[0]['price_includes_vat']);
            $this->assertSame($currentPriceIncludesVat ? '1' : '0', $savedRows[1]['price_includes_vat']);
            $this->assertSame($savedPriceIncludesVat ? '-1.10' : '-1.22', $savedRows[0]['vat_amount']);
            $this->assertSame($currentPriceIncludesVat ? '-1.10' : '-1.22', $savedRows[1]['vat_amount']);

            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
            $report = new Detailed_receivings();
            $report->create(['receiving_id' => $return_id]);
            $reportData = $report->getData([
                'location_id' => 'all', 'receiving_type' => 'returns', 'definition_ids' => [],
            ]);
            $this->assertCount(2, $reportData['details'][0]);
            $detailTotals = array_map(static fn (array $detail): float => (float) $detail['total'], $reportData['details'][0]);
            sort($detailTotals);
            $this->assertEqualsWithDelta(-12.32, $detailTotals[0], 0.000001);
            $this->assertEqualsWithDelta(-11.10, $detailTotals[1], 0.000001);
        }
    }

    /**
     * Keeps a returned VAT-included line apart from a new scan of the item, so each keeps its own VAT rate and detail row.
     */
    public function testNewScanNeverJoinsAReturnedLineSavedWithVatInItsPrice(): void
    {
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $item_id                                                      = $this->createItem('11.10', 1, 5, 0, 'Returned line with an older VAT rate');
        $source                                                       = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($source, ['item' => (string) $item_id]), 'postAdd');
        $source_id = $this->complete($source);
        $this->database->table('items_taxes')->where('item_id', $item_id)->update(['percent' => '11.000']);

        $return = $this->prepareReceiving('return', 'USD', 'shop');
        $this->assertTrue($return->return_entire_receiving($source_id));
        // The page refuses this mix now; a return saved earlier can still hold it.
        $this->assertTrue($return->add_item((string) $item_id, 1, $this->location_id));
        $this->assertTrue($return->add_item((string) $item_id, 1, $this->location_id));
        $cart = $return->get_cart();

        $this->assertCount(2, $cart, 'The second new scan joins the first new scan only.');
        $this->assertSame('-0.53', $cart[1]['vat']);
        $this->assertSame('-2.20', $cart[2]['vat']);

        $return_id = $this->complete($return);
        $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $return_id]);
        $details = $report->getData(['location_id' => 'all', 'receiving_type' => 'returns', 'definition_ids' => []])['details'][0];
        $totals  = array_map(static fn (array $detail): float => (float) $detail['total'], $details);
        sort($totals);
        $this->assertCount(2, $totals);
        $this->assertEqualsWithDelta(-22.20, $totals[0], 0.000001);
        $this->assertEqualsWithDelta(-11.10, $totals[1], 0.000001);
        $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
    }

    /**
     * Scans saved box barcodes into receive and return lines and keeps a typed cost on its line.
     */
    public function testSavedBoxBarcodeAddsMatchingLinesAndCanBeReturnedByBarcodeOrReceivingNumber(): void
    {
        $item_id = $this->createItem('1.00', 1, 0, 10, 'Saved box barcode receiving item');
        $barcode = 'receiving-saved-box-' . bin2hex(random_bytes(5));
        $this->database->table('item_offers')->insert([
            'item_id'  => $item_id, 'box_kind' => 'olba', 'quantity' => 12, 'price' => null,
            'box_cost' => null, 'offer_number' => $barcode, 'deleted' => 0,
        ]);

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
        $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
        $cart = $library->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame('olba', $cart[1]['pack_unit']);
        $this->assertSame(12.0, (float) $cart[1]['receiving_quantity']);
        $this->assertSame(2.0, (float) $cart[1]['quantity']);
        $this->assertSame($barcode, $cart[1]['unit_barcode']);
        $this->assertNull($cart[1]['pack_price']);

        $this->edit($library, 1, $item_id, [
            'currency'           => 'USD',
            'pack_unit'          => 'olba',
            'price_unit'         => 'olba',
            'price'              => '15.00',
            'receiving_quantity' => '12',
        ]);
        $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
        $cart = $library->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame(2.0, (float) $cart[1]['quantity']);
        $this->assertSame(15.0, (float) $cart[1]['pack_price']);

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
        $library->set_reference($this->newReference('saved-box-delivery'));
        $delivery_id = $this->complete($library);
        $this->assertSame('olba', $this->receivingRows($delivery_id)[0]['pack_unit']);
        $this->assertNull($this->receivingRows($delivery_id)[0]['pack_price']);
        $this->assertSame('12.00', (string) $this->database->table('item_offers')->select('box_cost')->where('offer_number', $barcode)->get()->getRow()->box_cost);
        $item_audit = $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->orderBy('audit_id', 'DESC')->get()->getRowArray();
        $audit_old  = json_decode((string) ($item_audit['old_values'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $audit_new  = json_decode((string) ($item_audit['new_values'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($audit_old['boxes'][0]['box_cost']);
        $this->assertSame('12.00', $audit_new['boxes'][0]['box_cost']);

        $return_by_barcode = $this->prepareReceiving('return', 'USD', 'shop');
        $this->captureAction($this->makeController($return_by_barcode, ['item' => $barcode]), 'postAdd');
        $return_line = $return_by_barcode->get_cart()[1];
        $this->assertSame('olba', $return_line['pack_unit']);
        $this->assertSame(-1.0, (float) $return_line['quantity']);
        $this->assertSame(12.0, (float) $return_line['receiving_quantity']);
        $this->assertSame($barcode, $return_line['unit_barcode']);
        $return_by_barcode->set_reference($this->newReference('saved-box-barcode-return'));
        $barcode_return_id = $this->complete($return_by_barcode);
        $this->assertSame('olba', $this->receivingRows($barcode_return_id)[0]['pack_unit']);

        $return_by_number = $this->prepareReceiving('return', 'USD', 'shop');
        $this->captureAction($this->makeController($return_by_number, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
        $number_return_line = $return_by_number->get_cart()[1];
        $this->assertSame('olba', $number_return_line['pack_unit']);
        $this->assertSame(-1.0, (float) $number_return_line['quantity']);
        $this->assertSame(12.0, (float) $number_return_line['receiving_quantity']);
    }

    /**
     * Keeps a box's exact saved cost when only the count changes, and a typed cost when the same box is scanned again.
     */
    public function testBoxCostSurvivesCountChangesAndRescans(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 0, 'Box cost item');
        $olba    = $this->saveBox($item_id, 'olba', 6, '2.91');
        $big     = $this->saveBox($item_id, 'box', 36, null);
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
        $post = ['currency' => 'USD', 'pack_unit' => 'olba', 'price_unit' => '', 'price' => '2.91', 'receiving_quantity' => '6'];

        $this->edit($library, 1, $item_id, ['quantity' => '3'] + $post);
        $this->assertSame(2.91, (float) $library->get_cart()[1]['pack_price']);
        $this->assertSame(8.73, round((float) $library->get_cart()[1]['total'], 2));

        $this->edit($library, 1, $item_id, ['quantity' => '3', 'price' => '3.10', 'price_unit' => 'olba'] + $post);
        $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
        $this->assertCount(1, $library->get_cart());
        $this->assertSame(4.0, (float) $library->get_cart()[1]['quantity']);
        $this->assertSame(3.10, (float) $library->get_cart()[1]['pack_price']);

        // The big box has no saved cost, so it costs 36 pieces, never the small box's typed cost.
        $this->edit($library, 1, $item_id, ['quantity' => '1', 'pack_unit' => 'box', 'receiving_quantity' => '36'] + $post);
        $this->assertSame($big, $library->get_cart()[1]['unit_barcode']);
        $this->assertSame(36.0, (float) $library->get_cart()[1]['receiving_quantity']);
        $this->assertSame(17.64, (float) $library->get_cart()[1]['pack_price']);

        // A cost typed together with the box choice wins over the saved cost.
        $this->edit($library, 1, $item_id, ['quantity' => '1', 'price' => '4.00', 'price_unit' => 'olba'] + $post);
        $this->assertSame(4.0, (float) $library->get_cart()[1]['pack_price']);
        $this->assertSame(6.0, (float) $library->get_cart()[1]['receiving_quantity']);
    }

    /**
     * Raises the same piece line when a piece is scanned again after its cost was changed, in both versions.
     */
    public function testRescannedPieceJoinsItsLineAfterACostChange(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $item_id = $this->createItem('0.50', 1, 0, 0, 'Rescanned piece ' . $layout);
            $library = $this->prepareReceiving('receive', 'USD', $layout);
            $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
            $library->edit_item(1, '', '', 1, 0, FIXED, 0.75, 1, 0, null, null, true);
            $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
            $this->assertCount(1, $library->get_cart(), $layout);
            $this->assertSame(2.0, (float) $library->get_cart()[1]['quantity']);
            $this->assertSame(0.75, (float) $library->get_cart()[1]['price']);
        }
    }

    /**
     * Adds the unit that owns the scanned barcode after its item is saved, and falls back to a piece only for a new item.
     */
    public function testAssignedBarcodeAddsItsOwnUnitOnce(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 0, 'Assigned barcode item');
        $olba    = $this->saveBox($item_id, 'olba', 6, '2.91');
        $unused  = 'not-saved-' . bin2hex(random_bytes(5));

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $olba, 'item_id' => (string) $item_id, 'op' => '9801']), 'postAddAssignedBarcode');
        $this->captureAction($this->makeController($library, ['item' => $olba, 'item_id' => (string) $item_id, 'op' => '9801']), 'postAddAssignedBarcode');
        $this->assertCount(1, $library->get_cart());
        $this->assertSame('olba', $library->get_cart()[1]['pack_unit']);
        $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $unused, 'item_id' => (string) $item_id, 'new_item' => '0']), 'postAddAssignedBarcode');
        $this->assertSame([], $library->get_cart());
        $this->captureAction($this->makeController($library, ['item' => $unused, 'item_id' => (string) $item_id, 'new_item' => '1']), 'postAddAssignedBarcode');
        $this->assertCount(1, $library->get_cart());
        $this->assertNull($library->get_cart()[1]['pack_unit']);
    }

    /**
     * Resolves an extra barcode as one piece, receives it, and returns that same piece to the supplier.
     */
    public function testExtraBarcodeResolvesAndMovesStockAsOnePiece(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 10, 'Extra barcode receiving item');
        $barcode = 'receiving-extra-' . bin2hex(random_bytes(5));
        $this->database->table('item_barcodes')->insert(['item_id' => $item_id, 'barcode' => $barcode]);

        $library  = $this->prepareReceiving('receive', 'USD', 'shop');
        $resolved = $this->captureAction($this->makeController($library, ['lookup' => $barcode]), 'postResolveMissingItem');
        $this->assertSame(['item_id' => $item_id, 'kind' => 'piece'], json_decode($resolved, true));

        $assigned = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($assigned, ['item' => $barcode, 'item_id' => (string) $item_id, 'op' => '9802']), 'postAddAssignedBarcode');
        $this->assertSame($item_id, (int) $assigned->get_cart()[1]['item_id']);
        $this->assertSame(1.0, (float) $assigned->get_cart()[1]['quantity']);
        $this->assertNull($assigned->get_cart()[1]['pack_unit']);

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
        $this->assertSame($item_id, (int) $library->get_cart()[1]['item_id']);
        $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);
        $receive_id = $this->complete($library);
        $this->assertSame($item_id, (int) $this->receivingRows($receive_id)[0]['item_id']);
        $this->assertSame('11.000', (string) $this->database->table('item_quantities')->select('quantity')->where(['item_id' => $item_id, 'location_id' => $this->location_id])->get()->getRow()->quantity);

        $library = $this->prepareReceiving('return', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
        $this->assertSame($item_id, (int) $library->get_cart()[1]['item_id']);
        $this->assertSame(-1.0, (float) $library->get_cart()[1]['quantity']);
        $return_id = $this->complete($library);
        $this->assertSame($item_id, (int) $this->receivingRows($return_id)[0]['item_id']);
        $this->assertSame('10.000', (string) $this->database->table('item_quantities')->select('quantity')->where(['item_id' => $item_id, 'location_id' => $this->location_id])->get()->getRow()->quantity);
    }

    /**
     * Offers the missing-item window for barcodes only, never for a typed name.
     */
    public function testTypedNameIsNotOfferedAsAMissingBarcode(): void
    {
        $library = $this->prepareReceiving('receive', 'USD', 'shop');

        foreach (['Casitania nuts', 'nuts', 'مكسرات'] as $typed) {
            $output = $this->captureAction($this->makeController($library, ['item' => $typed]), 'postAdd');
            $this->assertStringContainsString('data-unknown-barcode=""', $output, $typed);
        }
    }

    /**
     * Saves one box for a test item and returns its barcode.
     */
    private function saveBox(int $item_id, string $kind, int $pieces, ?string $cost): string
    {
        $barcode = 'test-' . $kind . '-' . bin2hex(random_bytes(5));
        $this->database->table('item_offers')->insert([
            'item_id'  => $item_id, 'box_kind' => $kind, 'quantity' => $pieces, 'price' => null,
            'box_cost' => $cost, 'offer_number' => $barcode, 'deleted' => 0,
        ]);

        return $barcode;
    }

    /**
     * Shows no pack size for single pieces on the receipt and keeps both amounts of a cell on the same side.
     */
    public function testPieceReceiptHidesThePackSizeAndAlignsAmounts(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 0, 'Piece receipt item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 3, $this->location_id));
        $library->set_reference($this->newReference('piece-receipt'));
        $receiving_id = $this->complete($library);
        $receipt      = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$receiving_id]);

        $this->assertDoesNotMatchRegularExpression('/&nbsp;[x×] /u', $receipt);
        $this->assertStringNotContainsString('<div dir="ltr">', $receipt);
        $this->assertStringContainsString('<div><bdi dir="ltr">' . to_currency('0.50') . '</bdi></div>', $receipt);
    }

    /**
     * Shows a pound box cost that the form reads back as the same amount, with or without thousands separators.
     */
    public function testPoundCostFieldReadsBackTheSameAmount(): void
    {
        $settings = config(OSPOS::class)->settings;

        try {
            foreach (['1' => '1,500,000', '' => '1500000'] as $separator => $shown) {
                config(OSPOS::class)->settings['thousands_separator'] = (string) $separator;
                $this->assertSame($shown, format_lbp_input(1500000, true));
                $this->assertSame(1500000.0, parse_decimals(format_lbp_input(1500000, true)));
            }
            $this->assertSame('1500000', format_lbp_input(1500000));
        } finally {
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Receives a box into the item that owns it, even when another item's barcode is that item's number.
     */
    public function testBoxNeverLandsOnAnItemWhoseBarcodeIsTheOwnersNumber(): void
    {
        $owner = $this->createItem('0.50', 1, 0, 0, 'Box owner');
        $olba  = $this->saveBox($owner, 'olba', 6, '2.91');
        $other = $this->createItem('0.50', 1, 0, 0, 'Barcode twin');
        $this->database->table('items')->where('item_id', $other)->update(['item_number' => (string) $owner]);

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
        $this->assertSame($owner, (int) $library->get_cart()[1]['item_id']);
        $this->captureAction($this->makeController($library, ['item' => 'any-1', 'item_id' => (string) $owner, 'new_item' => '1']), 'postAddAssignedBarcode');
        $this->assertSame($owner, (int) $library->get_cart()[2]['item_id']);
    }

    /**
     * Returns the scanned box, not a delivery whose reference is the same number, and lets its cost be changed.
     */
    public function testReturnedBoxBeatsAReferenceAndItsCostCanBeChanged(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 100, 'Returned box');
        $olba    = $this->saveBox($item_id, 'olba', 6, '12.00');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 40, $this->location_id));
        $library->set_reference($olba);
        $delivery = $this->complete($library);

        try {
            $library = $this->prepareReceiving('return', 'USD', 'shop');
            $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
            $this->assertCount(1, $library->get_cart());
            $this->assertSame('olba', $library->get_cart()[1]['pack_unit']);
            $this->edit($library, 1, $item_id, ['currency' => 'USD', 'quantity' => '-1', 'price' => '10.00', 'price_unit' => 'olba', 'pack_unit' => 'olba', 'receiving_quantity' => '6']);
            $this->assertSame(10.0, (float) $library->get_cart()[1]['pack_price']);
            $this->assertSame(-10.0, (float) $library->get_cart()[1]['total']);
        } finally {
            $this->database->table('receivings')->where('receiving_id', $delivery)->update(['reference' => $this->newReference('returned-box')]);
        }
    }

    /**
     * Loads a box's current pieces and cost together when the browser still shows an older size.
     */
    public function testChoosingABoxUsesItsCurrentPiecesAndCost(): void
    {
        $item_id = $this->createItem('1.00', 1, 0, 0, 'Resized box');
        $this->saveBox($item_id, 'olba', 12, '12.00');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $this->edit($library, 1, $item_id, ['currency' => 'USD', 'quantity' => '1', 'price' => '6.00', 'price_unit' => '', 'pack_unit' => 'olba', 'receiving_quantity' => '6']);
        $this->assertSame(12.0, (float) $library->get_cart()[1]['receiving_quantity']);
        $this->assertSame(12.0, (float) $library->get_cart()[1]['pack_price']);
    }

    /**
     * Ignores a cost sent by an employee without the Items permission.
     */
    public function testCostNeedsTheItemsPermission(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 0, 'Protected cost');
        $olba    = $this->saveBox($item_id, 'olba', 6, '2.91');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
        $employee = $this->getMockBuilder(Employee::class)->onlyMethods(['has_grant', 'get_logged_in_employee_info'])->getMock();
        $employee->method('has_grant')->willReturn(false);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $this->administrator_id]);
        $controller = $this->makeController($library, [
            'item_id'            => (string) $item_id, 'currency' => 'USD', 'quantity' => '2', 'price' => '1.00', 'price_unit' => 'olba', 'pack_unit' => 'olba',
            'receiving_quantity' => '6', 'discount' => '0', 'discount_type' => (string) FIXED, 'description' => '', 'serialnumber' => '', 'free_quantity' => '0',
        ]);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->captureAction($controller, 'postEditItem', ['1']);
        $this->assertSame(2.0, (float) $library->get_cart()[1]['quantity']);
        $this->assertSame(2.91, (float) $library->get_cart()[1]['pack_price']);
    }

    /**
     * Keeps a box cost saved on another PC unless this receiving's cost was typed.
     */
    public function testFinishingSavesOnlyATypedBoxCost(): void
    {
        $item_id = $this->createItem('0.50', 1, 0, 0, 'Cost from two PCs');
        $olba    = $this->saveBox($item_id, 'olba', 6, '6.00');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
        $this->database->table('item_offers')->where('offer_number', $olba)->update(['box_cost' => '9.00']);
        $this->complete($library);
        $this->assertSame('9.00', (new \App\Models\Item_box())->get_for_item($item_id)[0]['box_cost']);

        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->captureAction($this->makeController($library, ['item' => $olba]), 'postAdd');
        $this->edit($library, 1, $item_id, ['currency' => 'USD', 'quantity' => '1', 'price' => '7.50', 'price_unit' => 'olba', 'pack_unit' => 'olba', 'receiving_quantity' => '6']);
        $this->edit($library, 1, $item_id, ['currency' => 'USD', 'quantity' => '2', 'price' => '7.50', 'price_unit' => '', 'pack_unit' => 'olba', 'receiving_quantity' => '6']);
        $this->complete($library);
        $this->assertSame('7.50', (new \App\Models\Item_box())->get_for_item($item_id)[0]['box_cost']);
    }

    /**
     * Exposes unknown receiving scans for repair only to shop Receive users who can edit items.
     */
    public function testUnknownBarcodeRecoveryIsRestrictedToShopReceiveMode(): void
    {
        $barcode = 'unknown-receiving-' . bin2hex(random_bytes(5));

        foreach ([
            ['shop', 'receive', true],
            ['shop', 'return', false],
            ['shop', 'requisition', false],
            ['restaurant', 'receive', false],
        ] as [$layout, $mode, $recoverable]) {
            $library = $this->prepareReceiving($mode, 'USD', $layout);
            $output  = $this->captureAction($this->makeController($library, ['item' => $barcode]), 'postAdd');
            $marker  = 'data-unknown-barcode="' . $barcode . '"';
            $this->assertSame($recoverable, str_contains($output, $marker), $layout . ' ' . $mode);
        }
    }

    /**
     * Refuses to finish an incomplete pack line and marks its pieces field for correction.
     */
    public function testIncompletePackCannotFinish(): void
    {
        $item_id = $this->createItem('1.00', 0, 0, 10, 'Incomplete small box item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $cart                          = $library->get_cart();
        $cart[1]['pack_unit']          = 'olba';
        $cart[1]['pack_price']         = null;
        $cart[1]['receiving_quantity'] = 0;
        $library->set_cart($cart);
        $receivings_before = $this->database->table('receivings')->countAllResults();

        $response = $this->captureAction($this->makeController($library, ['payment_type' => lang('Sales.cash')]), 'postComplete');

        $this->assertStringContainsString('data-op-status="error"', $response);
        $this->assertStringContainsString('data-message="' . esc(lang('Receivings.pack_pieces_required')) . '"', $response);
        $this->assertStringContainsString('receiving-pieces-input', $response);
        $this->assertStringContainsString('aria-invalid="true"', $response);
        $this->assertSame($receivings_before, $this->database->table('receivings')->countAllResults());
    }

    /**
     * Keeps box counts unchanged when switching units and expands boxes only for requisitions.
     */
    public function testPackUnitSwitchKeepsQuantityAndRequisitionConvertsToPieces(): void
    {
        $item_id = $this->createItem('0.60', 120, 0, 0, 'Pack unit switch item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $this->edit($library, 1, $item_id, [
            'currency' => 'USD', 'price' => '44.00', 'price_unit' => 'olba',
            'quantity' => '2', 'free_quantity' => '1', 'receiving_quantity' => '120', 'pack_unit' => 'olba',
        ]);
        $cart = $library->get_cart();
        $this->assertSame(2.0, (float) $cart[1]['quantity']);
        $this->assertSame(120.0, (float) $cart[1]['receiving_quantity']);

        $this->edit($library, 1, $item_id, [
            'currency' => 'USD', 'price' => '44.00', 'price_unit' => '',
            'quantity' => '2', 'free_quantity' => '1', 'receiving_quantity' => '1', 'pack_unit' => '',
        ]);
        $cart = $library->get_cart();
        $this->assertSame(2.0, (float) $cart[1]['quantity']);
        $this->assertSame(1.0, (float) $cart[1]['free_quantity']);
        $this->assertSame(1.0, (float) $cart[1]['receiving_quantity']);
        $this->assertEqualsWithDelta(0.37, (float) $cart[1]['price'], 0.000001);

        $requisition = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($requisition->add_item((string) $item_id, 1, $this->location_id));
        $this->edit($requisition, 1, $item_id, [
            'currency'      => 'USD', 'price' => '44.00', 'price_unit' => 'olba', 'quantity' => '2',
            'free_quantity' => '1', 'receiving_quantity' => '120', 'pack_unit' => 'olba',
        ]);
        $this->changeMode($requisition, 'requisition');
        $cart = $requisition->get_cart();
        $this->assertSame(240.0, (float) $cart[1]['quantity']);
        $this->assertSame(1.0, (float) $cart[1]['receiving_quantity']);
        $this->assertNull($cart[1]['pack_unit']);
        $this->assertSame(0.0, (float) $cart[1]['free_quantity']);
    }

    /**
     * Uses a posted price only when it was typed for the posted unit, so waiting or repeated saves cannot store a wrong price.
     */
    public function testUntypedPricesNeverReplaceTheBoxOrPiecePrice(): void
    {
        $item_id = $this->createItem('0.60', 120, 0, 0, 'Untyped price item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $post = ['currency' => 'USD', 'quantity' => '1', 'free_quantity' => '0'];
        $box  = fn (string $pieces, string $price, string $price_unit) => $this->edit($library, 1, $item_id, $post + [
            'price' => $price, 'price_unit' => $price_unit, 'receiving_quantity' => $pieces, 'pack_unit' => 'box',
        ]);
        $piece = fn (string $price) => $this->edit($library, 1, $item_id, $post + [
            'price' => $price, 'price_unit' => '', 'receiving_quantity' => '1', 'pack_unit' => '',
        ]);

        $box('10', '', '');
        $this->assertSame(6.0, (float) $library->get_cart()[1]['pack_price']);
        $box('20', '6.00', '');
        $this->assertSame(12.0, (float) $library->get_cart()[1]['pack_price']);
        $box('30', '6.00', '');
        $this->assertSame(18.0, (float) $library->get_cart()[1]['pack_price']);

        // The second save repeats the first after a lost answer.
        $piece('18.00');
        $piece('18.00');
        $this->assertSame(0.6, (float) $library->get_cart()[1]['price']);
        $this->assertSame('0.60', number_format((float) $library->get_cart()[1]['total'], 2));

        $box('', '', '');
        $piece('');
        $piece('');
        $this->assertSame(0.6, (float) $library->get_cart()[1]['price']);
        $this->assertNull($library->get_cart()[1]['pack_unit']);

        // A refused piece price does not block a later change to a box.
        $box('10', '-1', 'piece');
        $this->assertSame('box', $library->get_cart()[1]['pack_unit']);
        $this->assertSame(6.0, (float) $library->get_cart()[1]['pack_price']);
        $piece('');

        // A typed box price that equals the piece cost is still the price of the whole box.
        $box('', '', '');
        $box('', '0.60', 'box');
        $box('10', '0.60', '');
        $this->assertSame(0.6, (float) $library->get_cart()[1]['pack_price']);
        $this->assertSame('0.60', number_format((float) $library->get_cart()[1]['total'], 2));
    }

    /**
     * Keeps box counts at the precision the database stores, so stock and money reverse exactly.
     */
    public function testBoxCountsUseStoredPrecision(): void
    {
        $item_id = $this->createItem('0.60', 120, 0, 0, 'Box precision item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $library->edit_item(1, '', '', 1.0004, 0, FIXED, 0, 120, 0.0004, 'olba', 100.0, true);
        $line = $library->get_cart()[1];
        $this->assertSame(1.0, (float) $line['quantity']);
        $this->assertSame(0.0, (float) $line['free_quantity']);
        $this->assertSame(100.0, (float) $line['total']);
    }

    /**
     * Moves every piece of a saved box when it is turned into a stock move, also in the restaurant version.
     */
    public function testSavedBoxBecomesPiecesInRestaurantRequisition(): void
    {
        $item_id = $this->createItem('0.60', 120, 0, 0, 'Restaurant small box item');
        $library = $this->prepareReceiving('return', 'USD', 'restaurant');
        $this->assertTrue($library->add_item((string) $item_id, -1, $this->location_id));
        $cart    = $library->get_cart();
        $cart[1] = array_replace($cart[1], ['receiving_quantity' => 120, 'pack_unit' => 'olba', 'pack_price' => 44, 'price' => 0.37, 'saved_receiving' => true]);
        $library->set_cart($cart);
        $this->changeMode($library, 'requisition');
        $line = $library->get_cart()[1];
        $this->assertSame(120.0, (float) $line['quantity']);
        $this->assertSame(1.0, (float) $line['receiving_quantity']);
        $this->assertNull($line['pack_unit']);
    }

    /**
     * Saves and reprints a whole-box price with its exact displayed quantity and total.
     */
    public function testPackReceiptShowsWholePackPriceAndQuantity(): void
    {
        $item_id = $this->createItem('0.00', 0, 0, 0, 'Box receipt item');
        $library = $this->prepareReceiving('receive', 'USD', 'shop');
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $this->edit($library, 1, $item_id, [
            'currency'           => 'USD',
            'price'              => '44.00',
            'quantity'           => '1',
            'receiving_quantity' => '120',
            'price_unit'         => 'olba',
            'pack_unit'          => 'olba',
        ]);
        $library->set_reference($this->newReference('small-box-receipt'));
        $receiving_id = $this->complete($library);
        $line         = $this->receivingRows($receiving_id)[0];
        $receipt      = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$receiving_id]);

        $this->assertSame('44.00', $line['pack_price']);
        $this->assertSame('0.37', $line['item_unit_price']);
        $this->assertSame('120.000', $line['receiving_quantity']);
        $this->assertSame(120.0, $this->stockQuantity($item_id, $this->location_id));
        $this->assertStringContainsString(to_currency('44.00'), $receipt);
        $this->assertStringContainsString(lang('Receivings.unit_olba') . ' &nbsp;&nbsp;&nbsp;× ' . to_quantity_decimals(120), $receipt);
    }

    /**
     * Checks positive and negative typed quantities for percent and fixed returns.
     */
    public function testTypedReturnSignsTotalsStockWholesalePriceAndAuditMatch(): void
    {
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = true;
        $cases                                                              = [
            ['USD percent', 'USD', PERCENT, '10', '2.00', -21.60, -2.38, -23.98, -2_158_000, '3.67'],
            ['USD fixed', 'USD', FIXED, '0.50', '2.00', -23.50, -2.59, -26.09, -2_348_000, '3.63'],
            ['LBP percent', 'LBP', PERCENT, '10', '180000', -21.60, -2.38, -23.98, -2_157_840, '3.67'],
            ['LBP fixed', 'LBP', FIXED, '45000', '180000', -23.50, -2.59, -26.09, -2_347_650, '3.63'],
        ];

        foreach ($cases as [$label, $currency, $discount_type, $discount, $price, $expected_net, $expected_vat, $expected_total, $expected_lbp, $expected_cost]) {
            $results = [];

            foreach ([2, -2] as $typed_quantity) {
                $item_id            = $this->createItem('3.00', 12, 11, 100, 'Return parity item');
                $saved_receiving_id = $this->saveLegacyReceivingFixture($item_id, 12, 3.00, 11, $currency);
                $library            = $this->prepareReceiving('return', $currency, 'shop');
                $this->captureAction($this->makeController($library, ['item' => 'RECV ' . $saved_receiving_id]), 'postAdd');

                $html = $this->edit($library, 1, $item_id, [
                    'currency'           => $currency,
                    'price'              => $price,
                    'quantity'           => (string) $typed_quantity,
                    'receiving_quantity' => '12',
                    'discount'           => $discount,
                    'discount_type'      => (string) $discount_type,
                    'free_quantity'      => '1',
                ]);
                $cart   = $library->get_cart();
                $pounds = get_receiving_lbp_totals($cart, 90_000, $currency);

                $this->assertStringContainsString('data-op-status="ok"', $html, $label);
                $this->assertStringContainsString('value="-2', $html, $label);
                $this->assertSame(-2.0, (float) $cart[1]['quantity'], $label);
                $this->assertSame(-1.0, (float) $cart[1]['free_quantity'], $label);
                $this->assertEqualsWithDelta(2, (float) $cart[1]['price'], 0.000001, $label);
                $this->assertEqualsWithDelta($discount_type == FIXED ? -0.5 : 10, (float) $cart[1]['discount'], 0.000001, $label);
                $this->assertEqualsWithDelta($expected_net, (float) $cart[1]['net'], 0.000001, $label);
                $this->assertSame(number_format($expected_vat, 2, '.', ''), $cart[1]['vat'], $label);
                $this->assertEqualsWithDelta($expected_total, (float) $cart[1]['total'], 0.000001, $label);
                $this->assertSame($expected_lbp, $pounds['total'], $label);

                $reference = $this->newReference('typed-return');
                $library->set_reference($reference);
                $receiving_id = $this->complete($library);
                $header       = $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray();
                $saved_line   = $this->receivingRows($receiving_id)[0];
                $stock        = $this->stockQuantity($item_id, $this->location_id);
                $audit        = $this->auditSnapshot($receiving_id);

                $this->assertSame($expected_lbp, (int) $header['lbp_total'], $label);
                $this->assertSame('-2.000', $saved_line['quantity_purchased'], $label);
                $this->assertSame('-1.000', $saved_line['free_quantity'], $label);
                $this->assertSame('12.000', $saved_line['receiving_quantity'], $label);
                $this->assertSame('2.00', $saved_line['item_unit_price'], $label);
                $this->assertSame(number_format($expected_vat, 2, '.', ''), $saved_line['vat_amount'], $label);
                $this->assertSame('11.000', $saved_line['vat_rate'], $label);
                $this->assertSame(76.0, $stock, $label);
                $this->assertSame('-24.000', $this->database->table('inventory')->where('trans_comment', 'RECV ' . $receiving_id)->get()->getRow()->trans_inventory, $label);
                $this->assertSame($expected_cost, $this->itemCost($item_id), $label);
                $this->assertEqualsWithDelta($expected_net, (float) $audit['subtotal'], 0.000001, $label);
                $this->assertEqualsWithDelta($expected_vat, (float) $audit['vat'], 0.000001, $label);
                $this->assertEqualsWithDelta($expected_total, (float) $audit['total'], 0.000001, $label);
                $this->assertSame(-2.0, (float) $audit['lines'][0]['quantity'], $label);
                $this->assertSame($currency, $audit['receiving']['currency'], $label);
                $this->assertSame($expected_lbp, (int) $audit['receiving']['lbp_total'], $label);

                $results[] = [
                    'cart' => [
                        (float) $cart[1]['quantity'], (float) $cart[1]['free_quantity'], (float) $cart[1]['discount'],
                        (float) $cart[1]['price'], (float) $cart[1]['net'], (float) $cart[1]['vat'], (float) $cart[1]['total'],
                    ],
                    'saved' => [
                        (float) $saved_line['quantity_purchased'], (float) $saved_line['free_quantity'], (float) $saved_line['discount'],
                        (float) $saved_line['item_unit_price'], (float) $saved_line['vat_rate'], (float) $saved_line['vat_amount'],
                    ],
                    'stock' => [$stock, $this->itemCost($item_id), (float) $this->database->table('inventory')->where('trans_comment', 'RECV ' . $receiving_id)->get()->getRow()->trans_inventory],
                    'audit' => [
                        (float) $audit['subtotal'], (float) $audit['vat'], (float) $audit['total'],
                        (float) $audit['lines'][0]['quantity'], (float) $audit['lines'][0]['free_quantity'],
                        (float) $audit['lines'][0]['discount'], (float) $audit['lines'][0]['price'],
                        (float) $audit['lines'][0]['vat_amount'],
                    ],
                    'lbp' => (int) $header['lbp_total'],
                ];
            }

            $this->assertSame($results[0], $results[1], $label . ' input signs must produce the same return');
        }
    }

    /**
     * Finishes and returns priced and zero-price delivery lines in both till layouts.
     */
    public function testReturningDeliveryByNumberReversesTotalsStockAndCostAndReprintsZero(): void
    {
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = true;

        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['USD', 'LBP'] as $currency) {
                $first_item  = $this->createItem('2.00', 1, 11, 10, 'Returns priced item one');
                $second_item = $this->createItem('4.00', 1, 11, 10, 'Returns priced item two');
                $zero_item   = $this->createItem('5.00', 1, 11, 10, 'Returns zero price item');
                $library     = $this->prepareReceiving('receive', $currency, $layout);
                $library->add_item((string) $first_item, 10, $this->location_id, 0, PERCENT, 3, '', '', 1, null, false, 0, 11);
                $library->add_item((string) $second_item, 10, $this->location_id, 0, PERCENT, 6, '', '', 1, null, false, 0, 11);
                $library->add_item((string) $zero_item, 10, $this->location_id, 0, PERCENT, 0, '', '', 1, null, false, 0, 11);
                $library->set_reference($this->newReference('delivery'));

                $delivery_id = $this->complete($library);
                $source_rows = $this->receivingRows($delivery_id);
                $this->assertSame('0.00', $source_rows[2]['item_unit_price']);
                $this->assertSame(20.0, $this->stockQuantity($first_item, $this->location_id));
                $this->assertSame(20.0, $this->stockQuantity($second_item, $this->location_id));
                $this->assertSame(20.0, $this->stockQuantity($zero_item, $this->location_id));
                $this->assertSame('2.50', $this->itemCost($first_item));
                $this->assertSame('5.00', $this->itemCost($second_item));
                $this->assertSame('2.50', $this->itemCost($zero_item));
                $this->assertSame(8_991_000, (int) $this->database->table('receivings')->where('receiving_id', $delivery_id)->get()->getRow()->lbp_total);

                $library = $this->prepareReceiving('return', 'USD', $layout);
                $load    = $this->captureAction(
                    $this->makeController($library, ['item' => 'RECV ' . $delivery_id]),
                    'postAdd',
                );
                $cart = $library->get_cart();
                $this->assertStringNotContainsString(lang('Receivings.only_deliveries_returned'), $load);
                $this->assertCount(3, $cart);
                $this->assertSame(-10.0, (float) $cart[1]['quantity']);
                $this->assertSame(-10.0, (float) $cart[2]['quantity']);
                $this->assertSame(-10.0, (float) $cart[3]['quantity']);
                $this->assertSame(0.0, (float) $cart[3]['price']);
                $this->assertSame(0.0, (float) $cart[3]['total']);
                $return_cart = $cart;
                $this->changeMode($library, 'receive');
                $this->assertSame(10.0, (float) $library->get_cart()[1]['quantity']);
                $this->changeMode($library, 'return');
                $this->assertSame($return_cart, $library->get_cart());
                $cart = $library->get_cart();
                $this->assertEqualsWithDelta(-90, array_sum(array_map(static fn (array $line): float => (float) $line['net'], $cart)), 0.000001);
                $this->assertEqualsWithDelta(-9.90, array_sum(array_map(static fn (array $line): float => (float) $line['vat'], $cart)), 0.000001);
                $this->assertEqualsWithDelta(-99.90, (float) $library->get_total(), 0.000001);
                $this->assertSame(-8_991_000, get_receiving_lbp_totals($cart, 90_000, $currency)['total']);
                $this->assertSame($source_rows, $this->receivingRows($delivery_id));

                $library->set_reference($this->newReference('return-by-number'));
                $return_id = $this->complete($library);
                $this->assertSame(10.0, $this->stockQuantity($first_item, $this->location_id));
                $this->assertSame(10.0, $this->stockQuantity($second_item, $this->location_id));
                $this->assertSame(10.0, $this->stockQuantity($zero_item, $this->location_id));
                $this->assertSame('2.00', $this->itemCost($first_item));
                $this->assertSame('4.00', $this->itemCost($second_item));
                $this->assertSame('5.00', $this->itemCost($zero_item));

                foreach ([$delivery_id, $return_id] as $printed_id) {
                    $reprint = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$printed_id]);
                    $this->assertSame(1, preg_match('/<tr[^>]*>(?:(?!<\\/tr>).)*Returns zero price item.*?<\\/tr>/s', $reprint, $zero_row));
                    $this->assertStringContainsString(to_currency('0.00'), $zero_row[0]);
                    $this->assertStringNotContainsString(to_currency('5.00'), $zero_row[0]);
                    $this->assertStringContainsString(to_currency('99.90'), $reprint);
                }
                $this->assertSame($source_rows, $this->receivingRows($delivery_id));
            }
        }
    }

    /**
     * Checks cash-drawer impact for a two-unit return and a zero-price return line.
     */
    public function testCashReturnRaisesDrawerByRefundAndZeroPriceAddsNothing(): void
    {
        $priced_item = $this->createItem('10.00', 1, 0, 10, 'Cash return item');
        $zero_item   = $this->createItem('5.00', 1, 0, 10, 'Cash zero return item');
        $date        = new DateTimeImmutable('2031-03-03 12:30:00');
        $library     = $this->prepareReceiving('return', 'USD', 'shop');
        $library->add_item((string) $priced_item, 2, $this->location_id, 0, PERCENT, 10, '', '', 1, null, false, 0, 0);
        $library->add_item((string) $zero_item, 2, $this->location_id, 0, PERCENT, 0, '', '', 1, null, false, 0, 0);
        $library->set_reference($this->newReference('cash-return'));

        $return_id = $this->complete($library, lang('Sales.cash'));
        $this->database->table('receivings')->where('receiving_id', $return_id)->update(['receiving_time' => $date->format('Y-m-d H:i:s')]);
        $overview = new ReportsOverview();
        $drawer   = $overview->getOverview($date, true)['drawer_cash'];

        $this->assertSame(-20.0, (float) $this->receivingRows($return_id)[0]['quantity_purchased'] * (float) $this->receivingRows($return_id)[0]['item_unit_price']);
        $this->assertSame(0.0, (float) $this->receivingRows($return_id)[1]['item_unit_price']);
        $this->assertSame(20.0, $drawer['total']);
        $this->assertSame(-20.0, $drawer['receivings']['total']);

        $zero_only = $this->prepareReceiving('return', 'USD', 'restaurant');
        $zero_only->add_item((string) $zero_item, 2, $this->location_id, 0, PERCENT, 0, '', '', 1, null, false, 0, 0);
        $zero_only->set_reference($this->newReference('cash-zero'));
        $zero_id = $this->complete($zero_only, lang('Sales.cash'));
        $this->database->table('receivings')->where('receiving_id', $zero_id)->update(['receiving_time' => $date->format('Y-m-d H:i:s')]);

        $drawer = $overview->getOverview($date, true)['drawer_cash'];
        $this->assertSame(20.0, $drawer['total']);
        $this->assertSame(-20.0, $drawer['receivings']['total']);
        $this->assertSame('0.00', $this->receivingRows($zero_id)[0]['item_unit_price']);
    }

    /**
     * Checks wholesale defaults, repeated scans, kits, and mode changes in both till layouts.
     */
    public function testAddKitAndModeChangesKeepTheExpectedDirectionInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $receive_item = $this->createItem('4.25', 1, 0, 0, 'Default receive price');
            $return_item  = $this->createItem('6.75', 1, 0, 0, 'Default return price');
            $scan_item    = $this->createItem('2.50', 1, 0, 0, 'Scanned return item');
            $kit_item     = $this->createItem('1.50', 1, 0, 0, 'Return kit member');

            $library = $this->prepareReceiving('receive', 'USD', $layout);
            $library->add_item((string) $receive_item, 1, $this->location_id);
            $this->assertSame(4.25, (float) $library->get_cart()[1]['price']);

            $library->set_cart([]);
            $library->set_mode('return');
            $library->add_item((string) $return_item, 2, $this->location_id);
            $this->assertSame(-2.0, (float) $library->get_cart()[1]['quantity']);
            $this->assertSame(6.75, (float) $library->get_cart()[1]['price']);

            $library->set_cart([]);
            $this->captureAction($this->makeController($library, ['item' => (string) $scan_item]), 'postAdd');
            $this->captureAction($this->makeController($library, ['item' => (string) $scan_item]), 'postAdd');
            $scanned = array_values(array_filter($library->get_cart(), static fn (array $line): bool => (int) $line['item_id'] === $scan_item));
            $this->assertCount(1, $scanned);
            $this->assertSame(-2.0, (float) $scanned[0]['quantity']);
            $this->assertSame(2.50, (float) $scanned[0]['price']);

            $kit_id = $this->createKit($kit_item, 3);
            $this->captureAction($this->makeController($library, ['item' => 'KIT ' . $kit_id]), 'postAdd');
            $kit_lines = array_values(array_filter($library->get_cart(), static fn (array $line): bool => (int) $line['item_id'] === $kit_item));
            $this->assertCount(1, $kit_lines);
            $this->assertSame(-3.0, (float) $kit_lines[0]['quantity']);
            $this->assertSame(1.50, (float) $kit_lines[0]['price']);

            $fixed_item   = $this->createItem('2.00', 12, 11, 0, 'Fixed mode line');
            $percent_item = $this->createItem('2.00', 12, 11, 0, 'Percent mode line');
            $library      = $this->prepareReceiving('receive', 'USD', $layout);
            $library->add_item((string) $fixed_item, 3, $this->location_id, 1, FIXED, 2, '', '', 12, null, false, 1, 11);
            $library->add_item((string) $percent_item, 2, $this->location_id, 10, PERCENT, 2, '', '', 12, null, false, 0, 11);
            $before = $library->get_cart();
            $this->assertSame(1.0, (float) $before[1]['receiving_quantity']);
            $this->assertSame(1.0, (float) $before[2]['receiving_quantity']);

            $this->changeMode($library, 'return');
            $returned = $library->get_cart();
            $this->assertSame(-3.0, (float) $returned[1]['quantity']);
            $this->assertSame(-1.0, (float) $returned[1]['free_quantity']);
            $this->assertSame(-1.0, (float) $returned[1]['discount']);
            $this->assertSame(10.0, (float) $returned[2]['discount']);
            $this->assertSame(11.0, (float) $returned[1]['vat_rate']);

            $this->changeMode($library, 'receive');
            $this->assertSame($before, $library->get_cart());

            $this->changeMode($library, 'requisition');
            $requisition = $library->get_cart();
            $this->assertSame(3.0, (float) $requisition[1]['quantity']);
            $this->assertSame(2.0, (float) $requisition[2]['quantity']);
            $this->assertSame(0.0, (float) $requisition[1]['free_quantity']);
            $this->assertSame(0.0, (float) $requisition[1]['vat_rate']);

            $this->changeMode($library, 'return');
            $this->changeMode($library, 'requisition');
            $this->assertSame(3.0, (float) $library->get_cart()[1]['quantity']);
            $this->assertSame(2.0, (float) $library->get_cart()[2]['quantity']);
        }
    }

    /**
     * Refuses a negative Receive edit and turns stale Finish carts without saving them.
     */
    public function testNegativeReceiveAndPositiveReturnFinishGuardsSaveNothing(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $item_id = $this->createItem('2.00', 12, 11, 10, 'Finish guard item');
            $library = $this->prepareReceiving('receive', 'USD', $layout);
            $library->add_item((string) $item_id, 1, $this->location_id, 2, FIXED, 2, '', '', 12, null, false, 0, 11);
            $before          = $library->get_cart();
            $receiving_count = $this->database->table('receivings')->countAllResults();
            $negative_edit   = $this->edit($library, 1, $item_id, [
                'currency'           => 'USD', 'price' => '2.00', 'quantity' => '-2',
                'receiving_quantity' => '12', 'discount' => '0', 'discount_type' => (string) FIXED, 'free_quantity' => '0',
            ]);
            $this->assertStringContainsString('data-op-status="error"', $negative_edit);
            $this->assertStringContainsString(lang('Receivings.negative_quantity_use_return'), $negative_edit);
            $this->assertSame($before, $library->get_cart());

            $stale_receive                = $library->get_cart();
            $stale_receive[1]['quantity'] = -2;
            $library->set_cart($stale_receive);
            $receive_finish = $this->captureAction($this->makeController($library, []), 'postComplete');
            $this->assertStringContainsString(lang('Receivings.negative_quantity_use_return'), $receive_finish);
            $this->assertSame($receiving_count, $this->database->table('receivings')->countAllResults());
            $this->assertSame(-2.0, (float) $library->get_cart()[1]['quantity']);

            $stale_return                     = $library->get_cart();
            $stale_return[1]['quantity']      = 2;
            $stale_return[1]['free_quantity'] = 1;
            $library->set_cart($stale_return);
            $library->set_mode('return');
            $return_finish = $this->captureAction($this->makeController($library, []), 'postComplete');
            $this->assertStringContainsString(lang('Receivings.lines_turned_to_return'), $return_finish);
            $this->assertSame($receiving_count, $this->database->table('receivings')->countAllResults());
            $this->assertSame(-2.0, (float) $library->get_cart()[1]['quantity']);
            $this->assertSame(-1.0, (float) $library->get_cart()[1]['free_quantity']);
            $this->assertSame(-2.0, (float) $library->get_cart()[1]['discount']);
        }
    }

    /**
     * Refuses returns of old returns, mixed lines, and stock moves while preserving the open cart.
     */
    public function testOnlyPlainDeliveriesCanBeReturnedByNumber(): void
    {
        $this->createSecondLocation();
        $item_id  = $this->createItem('5.00', 1, 0, 10, 'By number item');
        $sentinel = $this->createItem('1.00', 1, 0, 0, 'Open return cart item');
        $delivery = $this->prepareReceiving('receive', 'USD', 'shop');
        $delivery->add_item((string) $item_id, 1, $this->location_id, 0, PERCENT, 5, '', '', 1, null, false, 0, 0);
        $delivery->set_reference($this->newReference('plain-delivery'));
        $delivery_id = $this->complete($delivery);

        $return_id = $this->saveDirectReceiving([
            1 => $this->directLine($item_id, $this->location_id, -1, 5),
        ]);
        $mix_id = $this->saveDirectReceiving([
            1 => $this->directLine($item_id, $this->location_id, 1, 5),
            2 => $this->directLine($item_id, $this->location_id, -1, 5, 2),
        ]);
        $move_id = $this->saveDirectReceiving([
            1 => $this->directLine($item_id, $this->second_location_id, 1, 5),
            2 => $this->directLine($item_id, $this->location_id, -1, 5, 2),
        ], true);

        $library = $this->prepareReceiving('return', 'USD', 'shop');
        $library->add_item((string) $sentinel, 1, $this->location_id, 0, PERCENT, 1, '', '', 1, null, false, 0, 0);
        $before = $library->get_cart();

        foreach ([$return_id, $mix_id, $move_id] as $rejected_id) {
            $html = $this->captureAction($this->makeController($library, ['item' => 'RECV ' . $rejected_id]), 'postAdd');
            $this->assertStringContainsString('data-op-status="error"', $html);
            $this->assertStringContainsString(lang('Receivings.only_deliveries_returned'), $html);
            $this->assertSame($before, $library->get_cart());
        }

        $loaded = $this->captureAction($this->makeController($library, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
        $this->assertStringContainsString('data-op-status="error"', $loaded);
        $this->assertStringContainsString(lang('Receivings.delivery_and_others_mixed'), $loaded);
        $this->assertSame($before, $library->get_cart());

        $library->empty_cart();
        $loaded = $this->captureAction($this->makeController($library, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
        $cart   = $library->get_cart();
        $this->assertStringContainsString('data-op-status="ok"', $loaded);
        $this->assertCount(1, $cart);
        $this->assertSame((float) -1, (float) $cart[1]['quantity']);
        $this->assertSame(5.0, (float) $cart[1]['price']);
    }

    /**
     * Checks that a caller can open a saved delivery with the same location rule as the Return scan in both till layouts.
     */
    public function testASavedDeliveryOpensWithTheSameLocationRuleAsTheReturnScan(): void
    {
        $this->createSecondLocation();

        $permission_rows = $this->database->table('permissions')
            ->select('permission_id, location_id')
            ->where('module_id', 'receivings')
            ->get()
            ->getResultArray();
        $permission_ids  = array_column($permission_rows, 'permission_id');
        $original_grants = $this->database->table('grants')
            ->where('person_id', $this->administrator_id)
            ->whereIn('permission_id', $permission_ids)
            ->get()
            ->getResultArray();
        $this->database->table('grants')
            ->where('person_id', $this->administrator_id)
            ->whereIn('permission_id', $permission_ids)
            ->delete();

        $first_permission_id          = $this->receivingPermission($this->location_id);
        $second_permission_id         = $this->receivingPermission($this->second_location_id);
        $second_location_delivery_ids = [];
        $mixed_locations_delivery_ids = [];

        try {
            $this->grantLocation($first_permission_id);

            foreach (['shop', 'restaurant'] as $layout) {
                config(OSPOS::class)->settings['till_layout'] = $layout;

                $item_id = $this->createItem('2.00', 1, 0, 10, 'Saved delivery item');
                $this->ensureStockRow($item_id, $this->second_location_id, 0);
                $first_location_delivery_id = $this->saveDirectReceiving([
                    1 => $this->directLine($item_id, $this->location_id, 1, 2),
                ]);
                $second_location_delivery_id = $this->saveDirectReceiving([
                    1 => $this->directLine($item_id, $this->second_location_id, 1, 2),
                ]);
                $second_location_delivery_ids[] = $second_location_delivery_id;
                $mixed_locations_delivery_id    = $this->saveDirectReceiving([
                    1 => $this->directLine($item_id, $this->location_id, 1, 2),
                    2 => $this->directLine($item_id, $this->second_location_id, 1, 2, 2),
                ]);
                $mixed_locations_delivery_ids[] = $mixed_locations_delivery_id;

                $this->assertSavedDeliveryOpens($first_location_delivery_id, $layout);
                $refused_text = false;

                try {
                    $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$first_location_delivery_id . 'oops']);
                } catch (TypeError) {
                    $refused_text = true;
                }
                $this->assertTrue($refused_text, $layout . ': a number with letters is not a delivery number');
                $this->assertSavedDeliveryIsRefused($second_location_delivery_id, $layout);
                $this->assertSavedDeliveryIsRefused($mixed_locations_delivery_id, $layout);

                $this->grantLocation($second_permission_id);
                $stock_move = $this->prepareReceiving('requisition', 'USD', $layout);
                $stock_move->set_stock_source($this->location_id);
                $stock_move->set_stock_destination((string) $this->second_location_id);
                $this->assertTrue($stock_move->add_item((string) $item_id, 2, $this->location_id, 0, FIXED, 2, '', '', 1, null, false, 0, 0), $layout);
                $stock_move_reference = $this->newReference('saved-stock-move');
                $stock_move->set_reference($stock_move_reference);
                $this->captureAction($this->makeController($stock_move, ['payment_type' => lang('Sales.cash')]), 'postRequisitionComplete');
                $stock_move_row = $this->database->table('receivings')->where('reference', $stock_move_reference)->get()->getRowArray();
                $this->assertNotNull($stock_move_row, $layout);
                $stock_move_id         = (int) $stock_move_row['receiving_id'];
                $this->receiving_ids[] = $stock_move_id;
                $stock_move_locations  = array_map('intval', array_column($this->receivingRows($stock_move_id), 'item_location'));
                sort($stock_move_locations);
                $this->assertSame([$this->location_id, $this->second_location_id], $stock_move_locations, $layout);

                $this->database->table('grants')
                    ->where('person_id', $this->administrator_id)
                    ->where('permission_id', $second_permission_id)
                    ->delete();
                $this->assertSavedDeliveryIsRefused($stock_move_id, $layout);

                $this->grantLocation($second_permission_id);
                $this->assertSavedDeliveryOpens($stock_move_id, $layout);
                $this->database->table('grants')
                    ->where('person_id', $this->administrator_id)
                    ->where('permission_id', $second_permission_id)
                    ->delete();

                $unknown_receiving_id = (int) $this->database->table('receivings')->selectMax('receiving_id')->get()->getRow()->receiving_id + 1_000_000;
                $this->assertTrue((new Receiving())->can_open_saved($unknown_receiving_id), $layout);

                $this->database->table('receivings')->insert([
                    'receiving_time'    => date('Y-m-d H:i:s'),
                    'supplier_id'       => null,
                    'employee_id'       => $this->administrator_id,
                    'payment_type'      => lang('Sales.cash'),
                    'comment'           => '',
                    'reference'         => $this->newReference('empty-receiving'),
                    'lbp_total'         => null,
                    'lbp_exchange_rate' => null,
                    'currency'          => 'USD',
                ]);
                $empty_receiving_id    = (int) $this->database->insertID();
                $this->receiving_ids[] = $empty_receiving_id;
                $this->assertTrue((new Receiving())->can_open_saved($empty_receiving_id), $layout);
            }

            $this->database->table('stock_locations')->where('location_id', $this->second_location_id)->update(['deleted' => 1]);

            foreach (['shop', 'restaurant'] as $layout_index => $layout) {
                config(OSPOS::class)->settings['till_layout'] = $layout;

                $deleted_location_delivery_id = $second_location_delivery_ids[$layout_index];
                $this->assertSavedDeliveryOpens($deleted_location_delivery_id, $layout);
                $this->assertSavedDeliveryOpens($mixed_locations_delivery_ids[$layout_index], $layout);

                $return_item_id = (int) $this->receivingRows($deleted_location_delivery_id)[0]['item_id'];
                $return         = $this->prepareReceiving('return', 'USD', $layout);
                $return->add_item((string) $return_item_id, 1, $this->location_id, 0, FIXED, 2, '', '', 1, null, false, 0, 0);
                $return_before = $return->get_cart();
                $return_scan   = $this->captureAction(
                    $this->makeController($return, ['item' => 'RECV ' . $deleted_location_delivery_id]),
                    'postAdd',
                );
                $this->assertStringContainsString(lang('Receivings.unable_to_add_item'), $return_scan, $layout);
                $this->assertSame($return_before, $return->get_cart(), $layout);
            }
        } finally {
            $this->database->table('grants')
                ->where('person_id', $this->administrator_id)
                ->whereIn('permission_id', $permission_ids)
                ->delete();

            foreach ($original_grants as $grant) {
                $this->database->table('grants')->insert($grant);
            }
        }
    }

    /**
     * The typed number is read in one place, so the page loads exactly the delivery that was checked.
     */
    public function testTheTypedNumberIsReadInOnePlaceSoThePageLoadsExactlyTheDeliveryThatWasChecked(): void
    {
        $this->createSecondLocation();

        foreach (['shop', 'restaurant'] as $layout) {
            $number_item         = $this->createItem('5.00', 1, 0, 0, 'Number delivery item');
            $reference_item      = $this->createItem('6.00', 1, 0, 0, 'Reference delivery item');
            $special_item        = $this->createItem('7.00', 1, 0, 0, 'RECV reference delivery item');
            $other_location_item = $this->createItem('8.00', 1, 0, 0, 'Other location delivery item');
            $kit_item            = $this->createItem('9.00', 1, 0, 0, 'Kit return item');
            $cart_item           = $this->createItem('1.00', 1, 0, 0, 'Existing return cart item');

            $number_delivery = $this->prepareReceiving('receive', 'USD', $layout);
            $number_delivery->add_item((string) $number_item, 2, $this->location_id, 0, FIXED, 5, '', '', 1, null, false, 0, 0);
            $number_delivery_id = $this->complete($number_delivery);

            $reference          = $this->newReference('plain-reference');
            $reference_delivery = $this->prepareReceiving('receive', 'USD', $layout);
            $reference_delivery->add_item((string) $reference_item, 3, $this->location_id, 0, FIXED, 6, '', '', 1, null, false, 0, 0);
            $reference_delivery->set_reference($reference);
            $reference_delivery_id = $this->complete($reference_delivery);

            $special_reference = 'RECV-INV ' . $number_delivery_id;
            $special_delivery  = $this->prepareReceiving('receive', 'USD', $layout);
            $special_delivery->add_item((string) $special_item, 4, $this->location_id, 0, FIXED, 7, '', '', 1, null, false, 0, 0);
            $special_delivery->set_reference($special_reference);
            $special_delivery_id = $this->complete($special_delivery);

            $other_location_delivery = $this->prepareReceiving('receive', 'USD', $layout);
            $other_location_delivery->add_item((string) $other_location_item, 5, $this->second_location_id, 0, FIXED, 8, '', '', 1, null, false, 0, 0);
            $other_location_delivery_id = $this->complete($other_location_delivery);

            $collision_delivery_id = null;

            foreach ([$number_delivery_id, $reference_delivery_id, $special_delivery_id] as $candidate_id) {
                if ($this->database->table('item_kits')->where('item_kit_id', $candidate_id)->countAllResults() === 0) {
                    $collision_delivery_id = $candidate_id;
                    break;
                }
            }

            while ($collision_delivery_id === null) {
                $collision_delivery = $this->prepareReceiving('receive', 'USD', $layout);
                $collision_delivery->add_item((string) $cart_item, 1, $this->location_id, 0, FIXED, 1, '', '', 1, null, false, 0, 0);
                $candidate_id = $this->complete($collision_delivery);
                if ($this->database->table('item_kits')->where('item_kit_id', $candidate_id)->countAllResults() === 0) {
                    $collision_delivery_id = $candidate_id;
                }
            }

            $return        = $this->prepareReceiving('return', 'USD', $layout);
            $assert_loaded = function (string $typed_number, int $expected_item, float $expected_quantity) use ($return, $layout): void {
                $loaded = $this->captureAction($this->makeController($return, ['item' => $typed_number]), 'postAdd');
                $cart   = array_values($return->get_cart());
                $this->assertStringContainsString('data-op-status="ok"', $loaded, $layout . ' ' . $typed_number);
                $this->assertCount(1, $cart, $layout . ' ' . $typed_number);
                $this->assertSame($expected_item, (int) $cart[0]['item_id'], $layout . ' ' . $typed_number);
                $this->assertSame($expected_quantity, (float) $cart[0]['quantity'], $layout . ' ' . $typed_number);
            };

            $assert_loaded('RECV ' . $number_delivery_id, $number_item, -2.0);
            $assert_loaded($reference, $reference_item, -3.0);
            $assert_loaded($special_reference, $special_item, -4.0);

            $return->empty_cart();
            $return->add_item((string) $cart_item, 1, $this->location_id);
            $before         = $return->get_cart();
            $stock_location = $this->getMockBuilder(Stock_location::class)
                ->onlyMethods(['get_allowed_locations', 'is_allowed_location'])
                ->getMock();
            $stock_location->method('get_allowed_locations')->willReturn([$this->location_id => 'Return test location']);
            $stock_location->method('is_allowed_location')->willReturnCallback(
                fn (int $location_id, string $module_id): bool => $location_id === $this->location_id,
            );
            $denied_controller = $this->makeController($return, ['item' => 'RECV ' . $other_location_delivery_id]);
            $this->setControllerProperty($denied_controller, 'stock_location', $stock_location);
            $denied = $this->captureAction($denied_controller, 'postAdd');
            $this->assertStringContainsString(lang('Receivings.unable_to_add_item'), $denied, $layout);
            $this->assertSame($before, $return->get_cart(), $layout);

            $missing_id = (int) $this->database->table('receivings')->selectMax('receiving_id')->get()->getRow()->receiving_id + 1_000_000;
            $missing    = $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $missing_id]), 'postAdd');
            $this->assertStringContainsString(lang('Receivings.unable_to_add_item'), $missing, $layout);
            $this->assertSame($before, $return->get_cart(), $layout);

            $this->database->table('item_kits')->insert([
                'item_kit_id' => $collision_delivery_id,
                'name'        => 'Delivery ID collision kit',
                'description' => 'Delivery ID collision kit',
            ]);
            $this->database->table('item_kit_items')->insert(['item_kit_id' => $collision_delivery_id, 'item_id' => $kit_item, 'quantity' => 3]);
            $this->kit_ids[] = $collision_delivery_id;

            $return->empty_cart();
            $kit_loaded = $this->captureAction($this->makeController($return, ['item' => 'KIT ' . $collision_delivery_id]), 'postAdd');
            $kit_cart   = array_values($return->get_cart());
            $this->assertStringContainsString('data-op-status="ok"', $kit_loaded, $layout);
            $this->assertCount(1, $kit_cart, $layout);
            $this->assertSame($kit_item, (int) $kit_cart[0]['item_id'], $layout);
            $this->assertSame(-3.0, (float) $kit_cart[0]['quantity'], $layout);

            $return->empty_cart();
            $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $collision_delivery_id]), 'postAdd');
            $before = $return->get_cart();
            $this->assertTrue($return->get_cart_line_sources()['saved_receiving'], $layout);
            $mixed = $this->captureAction($this->makeController($return, ['item' => 'KIT ' . $collision_delivery_id]), 'postAdd');
            $this->assertStringContainsString(lang('Receivings.delivery_and_others_mixed'), $mixed, $layout);
            $this->assertSame($before, $return->get_cart(), $layout);
        }
    }

    /**
     * Keeps a saved delivery's exchange rate through either intermediate mode and saves that rate on return.
     */
    public function testSavedDeliveryReturnRateSurvivesModeChangesAndIsSavedForBothCurrencies(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            foreach (['USD', 'LBP'] as $currency) {
                foreach (['receive', 'requisition'] as $intermediate_mode) {
                    $item_id                                            = $this->createItem('1.00', 1, 11, 0, 'Saved return rate item');
                    config(OSPOS::class)->settings['lbp_exchange_rate'] = '90000';
                    $delivery                                           = $this->prepareReceiving('receive', $currency, $layout);
                    // Line prices are kept in dollars in both currencies: $1.00 is 90,000 LL.
                    $delivery->add_item((string) $item_id, 10, $this->location_id, 0, FIXED, 1.00, '', '', 1, null, false, 0, 11);
                    $delivery_id = $this->complete($delivery);
                    $this->assertSame(10.0, $this->stockQuantity($item_id, $this->location_id), $layout . ' ' . $currency . ' stock after delivery');

                    config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
                    $return                                             = $this->prepareReceiving('return', $currency, $layout);
                    $loaded                                             = $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
                    $this->assertStringContainsString('data-op-status="ok"', $loaded, $layout . ' ' . $currency);
                    $this->assertSame(90_000, (int) $return->get_exchange_rate(100_000), $layout . ' ' . $currency);
                    $this->assertEqualsWithDelta(-11.10, (float) $return->get_total(), 0.000001, $layout . ' ' . $currency);

                    $this->changeMode($return, $intermediate_mode);
                    $this->assertSame(100_000, (int) $return->get_exchange_rate(100_000), $layout . ' ' . $currency . ' intermediate rate');
                    if ($intermediate_mode === 'receive') {
                        $this->assertSame(1_110_000, get_receiving_lbp_totals($return->get_cart(), 100_000, $currency)['total'], $layout . ' Receive total at today\'s rate');
                    }
                    $this->changeMode($return, 'return');
                    $this->assertSame(90_000, (int) $return->get_exchange_rate(100_000), $layout . ' ' . $currency . ' restored rate');
                    $this->assertSame(-10.0, (float) $return->get_cart()[1]['quantity'], $layout . ' ' . $currency);
                    $this->assertEqualsWithDelta(-11.10, (float) $return->get_total(), 0.000001, $layout . ' ' . $currency);

                    $return_id = $this->complete($return);
                    $header    = $this->database->table('receivings')->select('lbp_total, lbp_exchange_rate, currency')->where('receiving_id', $return_id)->get()->getRowArray();
                    $rows      = $this->receivingRows($return_id);
                    $total     = array_sum(array_map(
                        static fn (array $row): float => (float) $row['quantity_purchased'] * (float) $row['item_unit_price'] + (float) $row['vat_amount'],
                        $rows,
                    ));

                    $this->assertSame(-999_000, (int) $header['lbp_total'], $layout . ' ' . $currency . ' saved local total');
                    $this->assertSame(90_000, (int) $header['lbp_exchange_rate'], $layout . ' ' . $currency . ' saved rate');
                    $this->assertSame($currency, $header['currency'], $layout . ' ' . $currency);
                    $this->assertEqualsWithDelta(-11.10, $total, 0.000001, $layout . ' ' . $currency . ' saved total');
                    $this->assertSame(0.0, $this->stockQuantity($item_id, $this->location_id), $layout . ' ' . $currency . ' stock after delivery and return');
                }
            }
        }
    }

    /**
     * Uses today's exchange rate for empty, ordinary, cleared, deleted, and rate-less return carts.
     */
    public function testReturnExchangeRateFallsBackWhenNoSavedDeliveryLineRemains(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
            $item_id                                            = $this->createItem('1.00', 1, 0, 0, 'Return fallback item');
            $return                                             = $this->prepareReceiving('return', 'USD', $layout);
            $this->assertSame(100_000, (int) $return->get_exchange_rate(100_000), $layout . ' empty cart');

            $ordinary = $this->captureAction($this->makeController($return, ['item' => (string) $item_id]), 'postAdd');
            $this->assertStringContainsString('data-op-status="ok"', $ordinary, $layout);
            $this->assertFalse($return->get_cart()[1]['saved_receiving'], $layout);
            $this->assertSame(100_000, (int) $return->get_exchange_rate(100_000), $layout . ' ordinary return');
            $return->empty_cart();
            $this->assertSame(100_000, (int) $return->get_exchange_rate(100_000), $layout . ' cleared cart');

            $second_item                                        = $this->createItem('1.00', 1, 0, 0, 'Second saved return rate item');
            config(OSPOS::class)->settings['lbp_exchange_rate'] = '80000';
            $delivery                                           = $this->prepareReceiving('receive', 'USD', $layout);
            $delivery->add_item((string) $item_id, 1, $this->location_id, 0, FIXED, 1, '', '', 1, null, false, 0, 0);
            $delivery_id = $this->complete($delivery);

            config(OSPOS::class)->settings['lbp_exchange_rate'] = '70000';
            $second_delivery                                    = $this->prepareReceiving('receive', 'USD', $layout);
            $second_delivery->add_item((string) $second_item, 2, $this->location_id, 0, FIXED, 1, '', '', 1, null, false, 0, 0);
            $second_delivery_id = $this->complete($second_delivery);

            config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
            $return                                             = $this->prepareReceiving('return', 'USD', $layout);
            $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
            $this->assertSame(80_000, (int) $return->get_exchange_rate(100_000), $layout . ' first delivery rate');
            $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $second_delivery_id]), 'postAdd');
            $this->assertSame(70_000, (int) $return->get_exchange_rate(100_000), $layout . ' replacement delivery rate');
            $this->assertSame($second_item, (int) $return->get_cart()[1]['item_id'], $layout . ' replacement delivery lines');

            $this->database->table('receivings')->where('receiving_id', $second_delivery_id)->update(['lbp_exchange_rate' => null]);
            $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $second_delivery_id]), 'postAdd');
            $this->assertSame(100_000, (int) $return->get_exchange_rate(100_000), $layout . ' delivery without saved rate');
            $return->delete_item(1);
            $this->assertSame(100_000, (int) $return->get_exchange_rate(100_000), $layout . ' deleted loaded line');
        }

        config(OSPOS::class)->settings['lbp_exchange_rate'] = '70000';
        $item_id                                            = $this->createItem('1.00', 1, 11, 0, 'Equal return rate item');
        $delivery                                           = $this->prepareReceiving('receive', 'USD', 'shop');
        $delivery->add_item((string) $item_id, 10, $this->location_id, 0, FIXED, 1, '', '', 1, null, false, 0, 11);
        $delivery_id = $this->complete($delivery);
        $return      = $this->prepareReceiving('return', 'USD', 'shop');
        $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
        $before = $return->get_cart();
        $this->changeMode($return, 'receive');
        $this->assertSame(70_000, (int) $return->get_exchange_rate(70_000));
        $this->changeMode($return, 'return');
        $this->assertSame($before, $return->get_cart());
        $this->assertSame(70_000, (int) $return->get_exchange_rate(70_000));
        $this->assertEqualsWithDelta(-11.10, (float) $return->get_total(), 0.000001);
    }

    /**
     * Refuses delivery and ordinary lines from being combined in Return while preserving the open receiving state.
     */
    public function testReturnSourceRefusalsKeepCartModeRateAndReference(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['lbp_exchange_rate'] = '90000';
            $saved_item                                         = $this->createItem('1.00', 12, 0, 0, 'Loaded refusal item');
            $other_item                                         = $this->createItem('2.00', 1, 0, 0, 'Other refusal item');
            $kit_item                                           = $this->createItem('3.00', 1, 0, 0, 'Kit refusal item');
            $delivery                                           = $this->prepareReceiving('receive', 'USD', $layout);
            $delivery->add_item((string) $saved_item, 1, $this->location_id, 0, FIXED, 1, '', '', 12, null, false, 0, 0);
            $delivery_id = $this->complete($delivery);
            $return      = $this->prepareReceiving('return', 'USD', $layout);
            $this->captureAction($this->makeController($return, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
            $return->set_reference('saved-return-ref');

            $rejected_items = [(string) $other_item, (string) $saved_item, 'KIT ' . $this->createKit($kit_item, 2)];
            if ($layout === 'shop') {
                $rejected_items[] = $this->saveBox($other_item, 'box', 12, null);
            }

            foreach ($rejected_items as $rejected_item) {
                $before = [
                    $return->get_cart(),
                    $return->get_mode(),
                    $return->get_exchange_rate(100_000),
                    $return->get_reference(),
                ];
                $output = $this->captureAction($this->makeController($return, ['item' => $rejected_item]), 'postAdd');

                $this->assertStringContainsString('data-op-status="error"', $output, $layout . ' ' . $rejected_item);
                $this->assertStringContainsString(lang('Receivings.delivery_and_others_mixed'), $output, $layout . ' ' . $rejected_item);
                $this->assertSame($before, [
                    $return->get_cart(),
                    $return->get_mode(),
                    $return->get_exchange_rate(100_000),
                    $return->get_reference(),
                ], $layout . ' ' . $rejected_item);
            }

            $assigned_barcode = 'assigned-return-' . bin2hex(random_bytes(5));
            $before           = [$return->get_cart(), $return->get_mode(), $return->get_exchange_rate(100_000), $return->get_reference()];
            $assigned         = $this->captureAction($this->makeController($return, [
                'item'     => $assigned_barcode,
                'item_id'  => (string) $other_item,
                'new_item' => '1',
            ]), 'postAddAssignedBarcode');
            $this->assertSame('', $assigned, $layout . ' an unknown barcode is only assigned in Receive mode');
            $this->assertSame($before, [$return->get_cart(), $return->get_mode(), $return->get_exchange_rate(100_000), $return->get_reference()], $layout . ' assigned barcode');

            $ordinary = $this->prepareReceiving('return', 'USD', $layout);
            $ordinary->add_item((string) $other_item, 1, $this->location_id, 0, FIXED, 2, '', '', 1, null, false, 0, 0);
            $ordinary->set_reference('ordinary-return-ref');
            $before  = [$ordinary->get_cart(), $ordinary->get_mode(), $ordinary->get_exchange_rate(100_000), $ordinary->get_reference()];
            $refused = $this->captureAction($this->makeController($ordinary, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
            $this->assertStringContainsString('data-op-status="error"', $refused, $layout . ' delivery over ordinary lines');
            $this->assertStringContainsString(lang('Receivings.delivery_and_others_mixed'), $refused, $layout . ' delivery over ordinary lines');
            $this->assertSame($before, [$ordinary->get_cart(), $ordinary->get_mode(), $ordinary->get_exchange_rate(100_000), $ordinary->get_reference()], $layout . ' delivery over ordinary lines');
        }
    }

    /**
     * Refuses a mixed cart's move into Return and lets remaining ordinary lines use today's rate after deletion.
     */
    public function testMixedReturnModeChangeIsRefusedButDeletingLoadedLineAllowsReturn(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['lbp_exchange_rate'] = '90000';
            $saved_item                                         = $this->createItem('1.00', 1, 11, 0, 'Mixed mode saved item');
            $new_item                                           = $this->createItem('2.00', 1, 11, 0, 'Mixed mode new item');
            $delivery                                           = $this->prepareReceiving('receive', 'USD', $layout);
            $delivery->add_item((string) $saved_item, 1, $this->location_id, 0, FIXED, 1, '', '', 1, null, false, 0, 11);
            $delivery_id = $this->complete($delivery);

            config(OSPOS::class)->settings['lbp_exchange_rate'] = '100000';
            $library                                            = $this->prepareReceiving('return', 'USD', $layout);
            $this->captureAction($this->makeController($library, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
            $this->changeMode($library, 'receive');
            $added = $this->captureAction($this->makeController($library, ['item' => (string) $new_item]), 'postAdd');
            $this->assertStringContainsString('data-op-status="ok"', $added, $layout);
            $library->set_reference('mixed-cart-ref');

            $before  = [$library->get_cart(), $library->get_mode(), $library->get_exchange_rate(100_000), $library->get_reference()];
            $refused = $this->captureAction($this->makeController($library, ['mode' => 'return']), 'postChangeMode');
            $this->assertStringContainsString(lang('Receivings.delivery_and_others_mixed'), $refused, $layout);
            $this->assertSame($before, [$library->get_cart(), $library->get_mode(), $library->get_exchange_rate(100_000), $library->get_reference()], $layout);

            // The same item scanned again stays apart from the loaded line, so it cannot go back at the old rate either.
            $same = $this->prepareReceiving('return', 'USD', $layout);
            $this->captureAction($this->makeController($same, ['item' => 'RECV ' . $delivery_id]), 'postAdd');
            $this->changeMode($same, 'receive');
            $this->captureAction($this->makeController($same, ['item' => (string) $saved_item]), 'postAdd');
            $this->assertSame([1.0, 1.0], array_map(static fn (array $line): float => (float) $line['quantity'], array_values($same->get_cart())), $layout);
            $this->changeMode($same, 'return');
            $this->assertSame('receive', $same->get_mode(), $layout);

            $library = $this->prepareReceiving('receive', 'USD', $layout);
            $library->set_cart($before[0]);
            $library->delete_item(1);
            $this->assertSame(100_000, (int) $library->get_exchange_rate(100_000), $layout . ' after deleting loaded line');
            $allowed = $this->captureAction($this->makeController($library, ['mode' => 'return']), 'postChangeMode');
            $this->assertStringContainsString('data-op-status="ok"', $allowed, $layout);
            $this->assertSame('return', $library->get_mode(), $layout);
            $this->assertSame(-1.0, (float) $library->get_cart()[2]['quantity'], $layout);
            $this->assertFalse($library->get_cart()[2]['saved_receiving'], $layout);
            $this->assertSame(100_000, (int) $library->get_exchange_rate(100_000), $layout);
            $this->assertEqualsWithDelta(-2.22, (float) $library->get_total(), 0.000001, $layout);
        }
    }

    /**
     * Finishes a stock move through the requisition controller and checks the saved stock deltas.
     */
    public function testRequisitionMoveKeepsItsSourceAndDestinationStockChanges(): void
    {
        $this->createSecondLocation();

        foreach (['shop', 'restaurant'] as $layout) {
            $item_id = $this->createItem('5.00', 1, 11, 10, 'Requisition stock item');
            $this->ensureStockRow($item_id, $this->second_location_id, 0);
            $library = $this->prepareReceiving('requisition', 'USD', $layout);
            $library->set_stock_source($this->location_id);
            $library->set_stock_destination((string) $this->second_location_id);
            $library->add_item((string) $item_id, 2, $this->location_id, 0, FIXED, 5, '', '', 1, null, false, 0, 0);
            $reference = $this->newReference('stock-move');
            $library->set_reference($reference);

            $this->captureAction($this->makeController($library, ['payment_type' => lang('Sales.cash')]), 'postRequisitionComplete');
            $receiving_id          = (int) $this->database->table('receivings')->where('reference', $reference)->get()->getRow()->receiving_id;
            $this->receiving_ids[] = $receiving_id;

            $this->assertSame(8.0, $this->stockQuantity($item_id, $this->location_id));
            $this->assertSame(2.0, $this->stockQuantity($item_id, $this->second_location_id));
            $this->assertSame(['2.000', '-2.000'], array_column($this->receivingRows($receiving_id), 'quantity_purchased'));
            $this->assertSame(['0.000', '0.000'], array_column($this->receivingRows($receiving_id), 'free_quantity'));
            $this->assertSame(['0.000', '0.000'], array_column($this->receivingRows($receiving_id), 'vat_rate'));

            // A stock move left open in another tab must not finish after the mode changed to Return.
            $library = $this->prepareReceiving('requisition', 'USD', $layout);
            $library->set_stock_destination((string) $this->second_location_id);
            $library->add_item((string) $item_id, 2, $this->location_id, 0, FIXED, 5, '', '', 1, null, false, 0, 0);
            $this->changeMode($library, 'return');
            $cart     = $library->get_cart();
            $response = $this->captureAction($this->makeController($library, ['payment_type' => lang('Sales.cash')]), 'postRequisitionComplete');
            $this->assertStringContainsString(lang('Receivings.changed_line_cancelled_action'), $response);
            $this->assertSame($cart, $library->get_cart());
            $this->assertSame(8.0, $this->stockQuantity($item_id, $this->location_id));
            $this->assertSame(2.0, $this->stockQuantity($item_id, $this->second_location_id));
        }
    }

    /**
     * Prepares an empty receiving session for a layout, mode, and currency.
     */
    private function prepareReceiving(string $mode, string $currency, string $layout): Receiving_lib
    {
        $library = new Receiving_lib();
        $library->set_cart([]);
        $library->set_mode($mode);
        $library->set_currency($currency);
        $library->set_stock_source($this->location_id);
        $library->set_stock_destination((string) $this->location_id);
        $library->set_exchange_rate(null);
        $library->set_comment('');
        $library->set_reference('');
        $library->set_supplier_id(null);
        config(OSPOS::class)->settings['till_layout'] = $layout;

        return $library;
    }

    /**
     * Creates an item with tracked stock and an optional VAT rate.
     */
    private function createItem(string $cost, float $pack, float $vat, float $stock, string $name): int
    {
        $suffix = bin2hex(random_bytes(4));
        $data   = [
            'name'                  => $name,
            'category'              => 'Returns test',
            'supplier_id'           => null,
            'item_number'           => 'returns-' . $suffix,
            'description'           => 'Returns test item',
            'cost_price'            => $cost,
            'unit_price'            => '0.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => $pack,
            'allow_alt_description' => 1,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => $vat > 0 ? 1 : 0,
            'tax_exemption_reason'  => '',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($data)) {
            throw new RuntimeException('Unable to create a receiving return test item.');
        }

        $item_id          = (int) $data['item_id'];
        $this->item_ids[] = $item_id;
        if ($vat > 0) {
            $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'Returns test VAT', 'percent' => $vat]);
        }
        $this->ensureStockRow($item_id, $this->location_id, $stock);

        return $item_id;
    }

    /**
     * Adds or updates one stock row for a test item.
     */
    private function ensureStockRow(int $item_id, int $location_id, float $quantity): void
    {
        $quantity_data = ['quantity' => $quantity, 'item_id' => $item_id, 'location_id' => $location_id];
        if (! (new Item_quantity())->save_value($quantity_data, $item_id, $location_id)) {
            throw new RuntimeException('Unable to create a receiving return test stock row.');
        }
    }

    /**
     * Creates a one-item kit with a quantity greater than one.
     */
    private function createKit(int $item_id, float $quantity): int
    {
        $latest_receiving_id = (int) ($this->database->table('receivings')->selectMax('receiving_id')->get()->getRow()->receiving_id ?? 0);
        $latest_kit_id       = (int) ($this->database->table('item_kits')->selectMax('item_kit_id')->get()->getRow()->item_kit_id ?? 0);
        $kit_id              = max(1_000_000, $latest_receiving_id + 100_000, $latest_kit_id + 10_000);
        $this->database->table('item_kits')->insert([
            'item_kit_id' => $kit_id,
            'name'        => 'Returns test kit',
            'description' => 'Returns test kit',
        ]);
        $this->database->table('item_kit_items')->insert(['item_kit_id' => $kit_id, 'item_id' => $item_id, 'quantity' => $quantity]);
        $this->kit_ids[] = $kit_id;

        return $kit_id;
    }

    /**
     * Edits a line through the real AJAX controller action.
     *
     * @param array<string, string> $changes
     */
    private function edit(Receiving_lib $library, int $line, int $item_id, array $changes): string
    {
        $this->ensureSavedBoxForEdit($item_id, $changes);
        $post = array_replace([
            'item_id'            => (string) $item_id,
            'currency'           => $library->get_currency(),
            'price'              => '2.00',
            'quantity'           => '1',
            'receiving_quantity' => '1',
            'discount'           => '0',
            'discount_type'      => (string) FIXED,
            'free_quantity'      => '0',
            'description'        => '',
            'serialnumber'       => '',
            'op'                 => (string) ($library->highest_processed_op() + 1),
        ], $changes);

        return $this->captureAction($this->makeController($library, $post, '/receivings/editItem/' . $line), 'postEditItem', [$line]);
    }

    /**
     * Gives pack-unit edit fixtures a saved box unless the test already created one.
     *
     * @param array<string, mixed> $changes
     */
    private function ensureSavedBoxForEdit(int $item_id, array $changes): void
    {
        $kind = $changes['pack_unit'] ?? null;
        if (! is_string($kind) || ! in_array($kind, ['olba', 'box'], true)
                               || $this->database->table('item_offers')->where('item_id', $item_id)->where('box_kind', $kind)->where('deleted', 0)->countAllResults() > 0
        ) {
            return;
        }

        $pieces = $changes['receiving_quantity'] ?? '12';
        if (! is_numeric($pieces) || (float) $pieces < 2 || floor((float) $pieces) !== (float) $pieces) {
            $pieces = '12';
        }
        $this->database->table('item_offers')->insert([
            'item_id'      => $item_id,
            'box_kind'     => $kind,
            'quantity'     => $pieces,
            'price'        => null,
            'box_cost'     => null,
            'offer_number' => 'receiving-edit-box-' . $item_id . '-' . $kind . '-' . bin2hex(random_bytes(3)),
            'deleted'      => 0,
        ]);
    }

    /**
     * Changes mode through the controller so the previous mode is supplied to the library.
     */
    private function changeMode(Receiving_lib $library, string $mode): void
    {
        $this->captureAction($this->makeController($library, ['mode' => $mode]), 'postChangeMode');
    }

    /**
     * Completes a receiving and remembers the new database row for cleanup.
     */
    private function complete(Receiving_lib $library, ?string $payment_type = null): int
    {
        $reference = $library->get_reference();
        if ($reference === '') {
            $reference = $this->newReference('completed');
            $library->set_reference($reference);
        }

        $this->captureAction($this->makeController($library, ['payment_type' => $payment_type ?? lang('Sales.cash')]), 'postComplete');
        $receiving = $this->database->table('receivings')->where('reference', $reference)->orderBy('receiving_id', 'desc')->get()->getRow();
        if ($receiving === null) {
            throw new RuntimeException('The controller did not save the test receiving.');
        }

        $receiving_id          = (int) $receiving->receiving_id;
        $this->receiving_ids[] = $receiving_id;

        return $receiving_id;
    }

    /**
     * Saves a test receipt directly for legacy mixed and requisition fixtures.
     */
    private function saveDirectReceiving(array $cart, bool $requisition = false): int
    {
        $receiving_id = (new Receiving())->save_value(
            $cart,
            null,
            $this->administrator_id,
            'Returns test fixture',
            $this->newReference('saved-fixture'),
            lang('Sales.cash'),
            NEW_ENTRY,
            0,
            90_000,
            'USD',
            $requisition,
        );
        if ($receiving_id < 1) {
            throw new RuntimeException('Unable to create a saved receiving return fixture.');
        }
        $this->receiving_ids[] = $receiving_id;

        return $receiving_id;
    }

    /**
     * Opens, saves, and returns the row for a saved delivery with the same location rule as the Return scan.
     */
    private function assertSavedDeliveryOpens(int $receiving_id, string $layout): void
    {
        $receipt = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$receiving_id]);
        $this->assertStringContainsString('id="receipt_wrapper"', $receipt, $layout);

        $edit = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getEdit', [$receiving_id]);
        $this->assertStringContainsString('id="receivings_edit_form"', $edit, $layout);

        $header = $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $saved  = $this->captureAction($this->makeController(new Receiving_lib(), [
            'date'        => to_datetime(strtotime($header['receiving_time'])),
            'employee_id' => (string) $this->administrator_id,
            'comment'     => 'Saved delivery update',
            'reference'   => (string) $header['reference'],
        ]), 'postSave', [$receiving_id]);
        $saved_result = json_decode($saved, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($saved_result['success'], $layout);
        $this->assertSame('Saved delivery update', $this->database->table('receivings')->select('comment')->where('receiving_id', $receiving_id)->get()->getRow()->comment, $layout);

        $report = json_decode($this->reportRow($receiving_id), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey((string) $receiving_id, $report, $layout);
    }

    /**
     * Returns the same refusal seen when opening a saved delivery with the same location rule as the Return scan.
     */
    private function assertSavedDeliveryIsRefused(int $receiving_id, string $layout): void
    {
        $header_before = $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $items_before  = $this->receivingRows($receiving_id);

        $receipt = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$receiving_id]);
        $this->assertStringContainsString(lang('Error.no_permission_module'), $receipt, $layout);
        $this->assertStringNotContainsString('id="receipt_wrapper"', $receipt, $layout);

        $edit = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getEdit', [$receiving_id]);
        $this->assertSame(esc(lang('Receivings.location_not_allowed')), $edit, $layout);

        $header = $header_before;
        $saved  = $this->captureAction($this->makeController(new Receiving_lib(), [
            'date'        => to_datetime(strtotime($header['receiving_time'])),
            'employee_id' => (string) $this->administrator_id,
            'comment'     => 'Refused delivery update',
            'reference'   => (string) $header['reference'],
        ]), 'postSave', [$receiving_id]);
        $this->assertSame([
            'success' => false,
            'message' => lang('Receivings.location_not_allowed'),
        ], json_decode($saved, true, 512, JSON_THROW_ON_ERROR), $layout);

        $this->assertSame([
            'success' => false,
            'message' => lang('Receivings.location_not_allowed'),
        ], json_decode($this->reportRow($receiving_id), true, 512, JSON_THROW_ON_ERROR), $layout);

        $this->assertSame($header_before, $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray(), $layout);
        $this->assertSame($items_before, $this->receivingRows($receiving_id), $layout);
    }

    /**
     * Returns the report row for a saved delivery with the same location rule as the Return scan.
     */
    private function reportRow(int $receiving_id): string
    {
        $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));

        return $this->captureAction(
            $this->makeReportsController(),
            'getGet_detailed_receivings_row',
            [(string) $receiving_id],
        );
    }

    /**
     * Creates a report controller for a saved delivery with the same location rule as the Return scan.
     */
    private function makeReportsController(): ReportsController
    {
        $controller = (new ReflectionClass(ReportsController::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'employee', new Employee());
        $this->setControllerProperty($controller, 'detailed_receivings', new Detailed_receivings());

        return $controller;
    }

    /**
     * Returns the Receivings permission for a location used to open a saved delivery with the same location rule as the Return scan.
     */
    private function receivingPermission(int $location_id): string
    {
        $permission = $this->database->table('permissions')
            ->select('permission_id')
            ->where('module_id', 'receivings')
            ->where('location_id', $location_id)
            ->get()
            ->getRowArray();
        if ($permission === null) {
            throw new RuntimeException('No Receivings permission exists to open a saved delivery with the same location rule as the Return scan.');
        }

        return (string) $permission['permission_id'];
    }

    /**
     * Grants one location so an employee can open a saved delivery with the same location rule as the Return scan.
     */
    private function grantLocation(string $permission_id): void
    {
        if ($this->database->table('grants')->where('person_id', $this->administrator_id)->where('permission_id', $permission_id)->countAllResults() > 0) {
            return;
        }

        $this->database->table('grants')->insert([
            'permission_id' => $permission_id,
            'person_id'     => $this->administrator_id,
            'menu_group'    => '--',
        ]);
    }

    /**
     * Adds a saved legacy receiving line without applying its historical stock movement again.
     */
    private function saveLegacyReceivingFixture(int $item_id, float $receiving_quantity, float $price, float $vat_rate, string $currency = 'USD'): int
    {
        $reference = $this->newReference('legacy-receiving');
        $this->database->table('receivings')->insert([
            'receiving_time'    => date('Y-m-d H:i:s'),
            'supplier_id'       => null,
            'employee_id'       => $this->administrator_id,
            'payment_type'      => lang('Sales.cash'),
            'comment'           => '',
            'reference'         => $reference,
            'lbp_total'         => null,
            'lbp_exchange_rate' => 90_000,
            'currency'          => $currency,
        ]);
        $receiving_id = (int) $this->database->insertID();
        $this->database->table('receivings_items')->insert([
            'receiving_id'       => $receiving_id,
            'item_id'            => $item_id,
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity_purchased' => 2,
            'receiving_quantity' => $receiving_quantity,
            'discount'           => 0,
            'discount_type'      => FIXED,
            'item_cost_price'    => $price,
            'item_unit_price'    => $price,
            'item_location'      => $this->location_id,
            'free_quantity'      => 0,
            'vat_rate'           => $vat_rate,
            'vat_amount'         => 0,
        ]);
        $this->receiving_ids[] = $receiving_id;

        return $receiving_id;
    }

    /**
     * Builds one saved line for a test receipt.
     */
    private function directLine(int $item_id, int $location_id, float $quantity, float $price, int $line = 1): array
    {
        return [
            'item_id'            => $item_id,
            'line'               => $line,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => $quantity,
            'receiving_quantity' => 1,
            'discount'           => 0,
            'discount_type'      => FIXED,
            'price'              => $price,
            'item_location'      => $location_id,
            'free_quantity'      => 0,
            'vat_rate'           => 0,
        ];
    }

    /**
     * Creates a controller with the dependencies used by receiving actions.
     *
     * @param array<string, mixed> $post
     */
    private function makeController(Receiving_lib $library, array $post, string $path = '/receivings', bool $ajax = true): ReceivingsController
    {
        $employee = new Employee();
        $settings = config(OSPOS::class)->settings;
        $settings['default_receivings_discount'] ??= 0;
        $settings['default_receivings_discount_type'] ??= FIXED;
        $settings['multi_pack_enabled'] ??= false;
        view('viewData', [
            'user_info'       => $employee->get_info($this->administrator_id),
            'allowed_modules' => [],
            'controller_name' => 'receivings',
            'config'          => $settings,
            'amount_change'   => null,
            'amount_tendered' => null,
        ]);

        $controller = (new ReflectionClass(ReceivingsController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI($path), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        if ($ajax) {
            $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        }
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'receiving_lib', $library);
        $this->setControllerProperty($controller, 'token_lib', new Token_lib());
        $this->setControllerProperty($controller, 'barcode_lib', new Barcode_lib());
        $this->setControllerProperty($controller, 'item', new Item());
        $this->setControllerProperty($controller, 'item_kit', new \App\Models\Item_kit());
        $this->setControllerProperty($controller, 'receiving', new Receiving());
        $this->setControllerProperty($controller, 'stock_location', new Stock_location());
        $this->setControllerProperty($controller, 'supplier', new Supplier());
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'config', $settings);

        return $controller;
    }

    /**
     * Captures the output from a controller action.
     *
     * @param list<mixed> $arguments
     */
    private function captureAction(object $controller, string $method, array $arguments = []): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            $controller->{$method}(...$arguments);

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Returns one saved receiving's item rows in line order.
     */
    private function receivingRows(int $receiving_id): array
    {
        return $this->database->table('receivings_items')
            ->select('item_id, line, quantity_purchased, receiving_quantity, pack_price, pack_unit, free_quantity, discount, discount_type, item_unit_price, item_location, vat_rate, vat_amount, price_includes_vat')
            ->where('receiving_id', $receiving_id)
            ->orderBy('line', 'asc')
            ->get()
            ->getResultArray();
    }

    /**
     * Drops temporary sales report tables before the next report read.
     */
    private function dropSalesReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $tableName) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($tableName));
        }
    }

    /**
     * Returns the finish audit snapshot for one receiving.
     */
    private function auditSnapshot(int $receiving_id): array
    {
        $row = $this->database->table('audit_log')
            ->where('record_type', 'receiving')
            ->where('record_id', $receiving_id)
            ->where('action', 'finish')
            ->get()
            ->getRowArray();
        $this->assertNotNull($row, 'The receiving finish audit line was not written.');

        return json_decode($row['new_values'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Returns the stock count at one location.
     */
    private function stockQuantity(int $item_id, int $location_id): float
    {
        return (float) $this->database->table('item_quantities')
            ->select('quantity')
            ->where('item_id', $item_id)
            ->where('location_id', $location_id)
            ->get()
            ->getRow()
            ->quantity;
    }

    /**
     * Returns the saved wholesale price.
     */
    private function itemCost(int $item_id): string
    {
        return (string) $this->database->table('items')
            ->select('cost_price')
            ->where('item_id', $item_id)
            ->get()
            ->getRow()
            ->cost_price;
    }

    /**
     * Creates the second location needed by requisition tests.
     */
    private function createSecondLocation(): void
    {
        if ($this->second_location_id > 0) {
            return;
        }

        $name = 'Returns test ' . bin2hex(random_bytes(3));
        $data = ['location_name' => $name];
        if (! (new Stock_location())->save_value($data, NEW_ENTRY)) {
            throw new RuntimeException('Unable to create a receiving return test location.');
        }
        $this->second_location_id = (int) $this->database->table('stock_locations')->select('location_id')->where('location_name', $name)->get()->getRow()->location_id;
    }

    /**
     * Returns a short unique receiving reference.
     */
    private function newReference(string $prefix): string
    {
        return substr($prefix . '-' . bin2hex(random_bytes(5)), 0, 32);
    }

    /**
     * Sets a private controller dependency for the action test.
     */
    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $property = new ReflectionProperty($controller, $name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}
