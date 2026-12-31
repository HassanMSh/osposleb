<?php

namespace Tests;

use App\Controllers\Receivings as ReceivingsController;
use App\Libraries\Barcode_lib;
use App\Libraries\Receiving_lib;
use App\Libraries\Token_lib;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Receiving;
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
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * Exercises background receiving edits against the real controller and database.
 *
 * @internal
 */
final class ReceivingBackgroundSaveDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $receiving_ids      = [];
    private array $saved_session      = [];
    private array $saved_settings     = [];
    private array $location_ids       = [];
    private int $location_id          = 0;
    private int $administrator_id     = 0;

    /**
     * Connects to the test database and saves the receiving session and settings.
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

        helper(['currency', 'locale']);

        foreach (['receiving_calculate_average_price', 'receiving_cost_includes_vat', 'lbp_exchange_rate', 'currency_decimals', 'till_layout'] as $key) {
            $this->saved_settings[$key] = [
                'present' => array_key_exists($key, config(OSPOS::class)->settings),
                'value'   => config(OSPOS::class)->settings[$key] ?? null,
            ];
        }
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        config(OSPOS::class)->settings['receiving_cost_includes_vat']       = false;
        config(OSPOS::class)->settings['lbp_exchange_rate']                 = '90000';
        config(OSPOS::class)->settings['currency_decimals']                 = '2';

        $session_keys = ['person_id', 'recv_cart', 'recv_stock_source', 'recv_stock_destination', 'recv_mode', 'recv_comment', 'recv_reference', 'recv_supplier_id', 'recv_currency', 'recv_exchange_rate', 'recv_print_after_sale', 'recv_payment_type', 'recv_processed_ops'];

        foreach ($session_keys as $key) {
            $this->saved_session[$key] = session()->has($key)
                ? ['present' => true, 'value' => session()->get($key)]
                : ['present' => false];
        }

        $location = $this->database->table('stock_locations')
            ->where('deleted', 0)
            ->orderBy('location_id', 'asc')
            ->get()
            ->getRow();
        if ($location === null) {
            throw new RuntimeException('The test database has no active stock location.');
        }
        $this->location_id = (int) $location->location_id;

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
        $this->prepareReceiving('receive', 'USD');
    }

    /**
     * Removes test receipts, barcode rows, offers, and items, then restores session and settings.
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

            foreach ($this->item_ids as $item_id) {
                $this->database->table('item_barcodes')->where('item_id', $item_id)->delete();
                $this->database->table('item_offers')->where('item_id', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }

            foreach ($this->location_ids as $location_id) {
                $permissions    = $this->database->table('permissions')->select('permission_id')->where('location_id', $location_id)->get()->getResultArray();
                $permission_ids = array_column($permissions, 'permission_id');
                if ($permission_ids !== []) {
                    $this->database->table('grants')->whereIn('permission_id', $permission_ids)->delete();
                }
                $this->database->table('permissions')->where('location_id', $location_id)->delete();
                $this->database->table('item_quantities')->where('location_id', $location_id)->delete();
                $this->database->table('stock_locations')->where('location_id', $location_id)->delete();
            }
        }

        foreach ($this->saved_session as $key => $state) {
            if ($state['present']) {
                session()->set($key, $state['value']);
            } else {
                session()->remove($key);
            }
        }

        foreach ($this->saved_settings as $key => $state) {
            if ($state['present']) {
                config(OSPOS::class)->settings[$key] = $state['value'];
            } else {
                unset(config(OSPOS::class)->settings[$key]);
            }
        }

        parent::tearDown();
    }

    /**
     * Saves a USD edit through AJAX and checks its hard-coded totals and saved database line.
     */
    public function testUsdEditTotalsAndCompleteRowsMatchReceivingLibrary(): void
    {
        $item_id = $this->createItem(12, 11);
        $library = new Receiving_lib();
        $library->add_item((string) $item_id, 2, $this->location_id, 0, FIXED, 2, '', '', 12, null, false, 1, 11);

        $html = $this->edit($library, 1, $item_id, [
            'op'                 => '9001',
            'currency'           => 'USD',
            'price'              => '2.00',
            'quantity'           => '3',
            'receiving_quantity' => '12',
            'discount'           => '10',
            'discount_type'      => (string) PERCENT,
            'free_quantity'      => '1',
        ]);
        $cart   = $library->get_cart();
        $pounds = get_receiving_lbp_totals($cart, 90000, 'USD');

        $this->assertStringContainsString('class="receivings-page"', $html);
        $this->assertStringNotContainsString('<!DOCTYPE html', $html);
        $this->assertStringContainsString('receiving-discount-type" form="cart_1"', $html);
        $this->assertStringContainsString('name="discount_type" value="' . (string) PERCENT . '" form="cart_1"', $html);
        $this->assertSame(1.0, (float) $cart[1]['receiving_quantity']);
        $this->assertSame(3.6, (float) $cart[1]['net']);
        $this->assertSame('0.40', $cart[1]['vat']);
        $this->assertSame(4.0, (float) $cart[1]['total']);
        $this->assertSame(360_000, $pounds['total']);

        $reference = 'background-save-' . bin2hex(random_bytes(4));
        $library->set_reference($reference);
        $direct = new Receiving_lib();
        $direct->set_cart($cart);
        $direct_cart = $direct->get_cart();
        $this->assertSame($cart[1]['quantity'], $direct_cart[1]['quantity']);
        $this->assertSame($cart[1]['receiving_quantity'], $direct_cart[1]['receiving_quantity']);
        $this->assertSame($cart[1]['free_quantity'], $direct_cart[1]['free_quantity']);
        $this->assertSame($cart[1]['discount'], $direct_cart[1]['discount']);

        $this->complete($library);
        $line = $this->database->table('receivings_items')->where('item_id', $item_id)->orderBy('receiving_id', 'desc')->get()->getRowArray();
        $this->assertNotNull($line);
        $this->assertSame('3.000', $line['quantity_purchased']);
        $this->assertSame('1.000', $line['receiving_quantity']);
        $this->assertSame('1.000', $line['free_quantity']);
        $this->assertSame((float) $direct_cart[1]['discount'], (float) $line['discount']);
        $this->assertSame((string) $direct_cart[1]['discount_type'], (string) $line['discount_type']);
        $this->assertSame('2.00', $line['item_unit_price']);
        $this->assertSame('11.000', $line['vat_rate']);
        $this->assertSame('0.40', $line['vat_amount']);
        $direct->clear_all();
        $library->clear_all();
    }

    /**
     * Saves one delivery as a normal form post and again one field at a time in the background.
     *
     * Both must leave the same cart, totals, and saved database rows.
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('provideFieldByFieldSavesMatchANormalPost')]
    public function testFieldByFieldSavesMatchANormalPost(string $mode, string $currency, array $fields): void
    {
        $item_id = $this->createItem(12, 11);
        $results = [];

        foreach (['normal', 'background'] as $way) {
            $this->prepareReceiving($mode, $currency);
            $library = new Receiving_lib();
            $library->add_item((string) $item_id, $mode === 'return' ? -1 : 1, $this->location_id);
            $start = [
                'price'              => $currency === 'LBP' ? '180000' : '2.00',
                'quantity'           => $mode === 'return' ? '-1' : '1',
                'receiving_quantity' => (string) (float) $library->get_cart()[1]['receiving_quantity'],
                'discount'           => '0',
                'discount_type'      => (string) PERCENT,
                'free_quantity'      => '0',
                'description'        => '',
            ];
            if ($way === 'normal') {
                $html = $this->edit($library, 1, $item_id, array_merge($start, $fields, ['op' => '']), false);
                $this->assertStringContainsString('<!doctype html', strtolower($html));
            } else {
                $values = $start;

                foreach ($fields as $name => $value) {
                    $values[$name] = $value;
                    $html          = $this->edit($library, 1, $item_id, $values + ['op' => (string) ($library->highest_processed_op() + 1)]);
                    $this->assertStringContainsString('data-op-status="ok"', $html, $name);
                }
            }

            $cart      = $library->get_cart();
            $reference = 'parity-' . $way . '-' . bin2hex(random_bytes(4));
            $library->set_reference($reference);
            $this->complete($library);
            $receiving = $this->database->table('receivings')->where('reference', $reference)->get()->getRowArray();
            $this->assertNotNull($receiving);
            $line = $this->database->table('receivings_items')->where('receiving_id', $receiving['receiving_id'])->get()->getRowArray();
            $this->assertNotNull($line);
            $stock = $this->database->table('inventory')->where('trans_comment', 'RECV ' . $receiving['receiving_id'])->get()->getRowArray();
            $this->assertNotNull($stock);
            unset($receiving['receiving_id'], $receiving['receiving_time'], $receiving['reference'], $line['receiving_id'], $cart[1]['in_stock']);
            $results[$way] = [
                'cart'      => $cart,
                'pounds'    => get_receiving_lbp_totals($cart, 90000, $currency),
                'receiving' => $receiving,
                'line'      => $line,
                'stock'     => $stock['trans_inventory'],
            ];
            $library->clear_all();
        }

        $this->assertSame((float) $fields['quantity'], (float) $results['normal']['line']['quantity_purchased']);
        $this->assertNotSame(0.0, (float) $results['normal']['line']['vat_amount']);
        $this->assertNotSame(0.0, (float) $results['normal']['line']['free_quantity']);
        $this->assertSame($results['normal'], $results['background']);
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function provideFieldByFieldSavesMatchANormalPost(): iterable
    {
        $fixed = (string) FIXED;

        yield 'USD, percent discount' => ['receive', 'USD', ['quantity' => '7', 'price' => '2.35', 'free_quantity' => '2', 'discount' => '10', 'receiving_quantity' => '12', 'description' => 'A&B <box>']];

        yield 'USD, fixed discount' => ['receive', 'USD', ['quantity' => '9', 'price' => '0.95', 'free_quantity' => '1', 'discount_type' => $fixed, 'discount' => '2.35', 'receiving_quantity' => '1', 'description' => '']];

        yield 'LL, percent discount' => ['receive', 'LBP', ['quantity' => '5', 'price' => '40000', 'free_quantity' => '2', 'discount' => '7', 'receiving_quantity' => '12', 'description' => 'LL']];

        yield 'LL, fixed discount' => ['receive', 'LBP', ['quantity' => '5', 'price' => '187000', 'free_quantity' => '1', 'discount_type' => $fixed, 'discount' => '50000', 'receiving_quantity' => '12', 'description' => '']];

        yield 'USD return' => ['return', 'USD', ['quantity' => '-4', 'price' => '2.11', 'free_quantity' => '1', 'discount_type' => $fixed, 'discount' => '0.50', 'receiving_quantity' => '12', 'description' => 'broken']];

        yield 'LL return' => ['return', 'LBP', ['quantity' => '-3', 'price' => '187000', 'free_quantity' => '1', 'discount' => '5', 'receiving_quantity' => '12', 'description' => '']];
    }

    /**
     * Checks fixed LBP discounts, supplier returns, and the controller's AJAX line identity and validation guards.
     */
    public function testLbpFixedDiscountReturnAndRefusedOrStaleEdits(): void
    {
        $item_id = $this->createItem(12, 11);
        $library = new Receiving_lib();
        $library->set_currency('LBP');
        $library->add_item((string) $item_id, 2, $this->location_id, 0, FIXED, 2, '', '', 12, null, false, 1, 11);
        $html = $this->edit($library, 1, $item_id, [
            'op'                 => '9101',
            'currency'           => 'LBP',
            'price'              => '180000',
            'quantity'           => '3',
            'receiving_quantity' => '12',
            'discount'           => '9000',
            'discount_type'      => (string) FIXED,
            'free_quantity'      => '1',
        ]);
        $cart   = $library->get_cart();
        $pounds = get_receiving_lbp_totals($cart, 90000, 'LBP');

        $this->assertStringNotContainsString('<!DOCTYPE html', $html);
        $this->assertSame(1.0, (float) $cart[1]['receiving_quantity']);
        $this->assertSame(3.9, (float) $cart[1]['net']);
        $this->assertSame('0.43', $cart[1]['vat']);
        $this->assertSame(4.33, (float) $cart[1]['total']);
        $this->assertSame(389_610, $pounds['total']);

        $library->clear_all();
        $this->prepareReceiving('return', 'USD');
        $return_library = new Receiving_lib();
        $return_library->set_mode('return');
        $return_library->add_item((string) $item_id, -3, $this->location_id, 0.1, FIXED, 2, '', '', 12, null, false, 1, 11);
        $return_html = $this->edit($return_library, 1, $item_id, [
            'op'                 => '9102',
            'currency'           => 'USD',
            'price'              => '2.00',
            'quantity'           => '-3',
            'receiving_quantity' => '12',
            'discount'           => '0.10',
            'discount_type'      => (string) FIXED,
            'free_quantity'      => '1',
        ]);
        $return_cart = $return_library->get_cart();
        $this->assertStringContainsString('data-op-status="ok"', $return_html);
        $this->assertSame(1.0, (float) $return_cart[1]['receiving_quantity']);
        $this->assertSame(-3.9, (float) $return_cart[1]['net']);
        $this->assertSame('-0.43', $return_cart[1]['vat']);
        $this->assertSame(-4.33, (float) $return_cart[1]['total']);

        $before = $return_cart[1];
        $stale  = $this->edit($return_library, 1, $item_id, [
            'op'                 => '9100',
            'currency'           => 'USD',
            'price'              => '4.00',
            'quantity'           => '-3',
            'receiving_quantity' => '12',
            'discount'           => '0.10',
            'discount_type'      => (string) FIXED,
            'free_quantity'      => '1',
        ]);
        $this->assertStringContainsString('data-op-status="stale"', $stale);
        $this->assertSame($before['price'], $return_library->get_cart()[1]['price']);

        $mismatch = $this->edit($return_library, 1, $item_id + 1, [
            'op'                 => '9103', 'currency' => 'USD', 'price' => '4.00', 'quantity' => '-3',
            'receiving_quantity' => '12', 'discount' => '0.10', 'discount_type' => (string) FIXED, 'free_quantity' => '1',
        ]);
        $this->assertStringContainsString(lang('Receivings.changed_line_cancelled_action'), $mismatch);
        $this->assertSame($before['price'], $return_library->get_cart()[1]['price']);

        $refused = $this->edit($return_library, 1, $item_id, [
            'op'                 => '9104', 'currency' => 'USD', 'price' => '4.00', 'quantity' => '0',
            'receiving_quantity' => '12', 'discount' => '0.10', 'discount_type' => (string) FIXED, 'free_quantity' => '1',
        ]);
        $this->assertStringContainsString('data-op-status="error"', $refused);
        $this->assertSame($before['price'], $return_library->get_cart()[1]['price']);
        $return_library->clear_all();
    }

    /**
     * Piece-based new lines ignore item pack defaults, while negative line edits remain refused.
     */
    public function testNegativeReceivingPackSizeIsRefusedWithoutBlockingFinish(): void
    {
        $this->assertSame('Pieces per carton cannot be negative. Use 1 if you buy by the piece.', lang('Receivings.pack_size_non_negative', [], 'en'));
        $this->assertSame('الكمية في الكرتونة لا يمكن أن تكون سالبة. اترك 1 إذا كنت تشتري بالقطعة.', lang('Receivings.pack_size_non_negative', [], 'ar-LB'));
        $item_id = $this->createItem(12, 11);

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;

            foreach (['receive', 'return'] as $mode) {
                $this->prepareReceiving($mode, 'USD');
                $library  = new Receiving_lib();
                $quantity = $mode === 'return' ? -1 : 1;
                $this->assertTrue($library->add_item((string) $item_id, $quantity, $this->location_id));
                $before = $library->get_cart()[1];

                $html = $this->edit($library, 1, $item_id, [
                    'op'                 => '940' . ($layout === 'shop' ? '1' : '2') . ($mode === 'receive' ? '1' : '2'),
                    'quantity'           => (string) $quantity,
                    'receiving_quantity' => '-12',
                ]);

                $this->assertStringContainsString('data-op-status="error"', $html);
                $this->assertStringContainsString('data-message="' . esc(lang('Receivings.pack_size_non_negative')) . '"', $html);
                $this->assertSame((float) $before['receiving_quantity'], (float) $library->get_cart()[1]['receiving_quantity']);
                $this->assertStringContainsString('id="finish_receiving_button"', $html);
                $this->assertStringNotContainsString('id="finish_receiving_button" class="btn btn-success receiving-finish-button" disabled', $html);

                $library->clear_all();
            }
        }

        $negative_pack_item = $this->createItem(-12, 0);

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $this->prepareReceiving('receive', 'USD');
            $library = new Receiving_lib();

            $this->assertTrue($library->add_item((string) $negative_pack_item, 1, $this->location_id));
            $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);
            $library->clear_all();

            $kit_items = $this->createMock(Item_kit_items::class);
            $kit_items->method('get_info')->willReturn([['item_id' => $negative_pack_item, 'quantity' => '1.000']]);
            $this->setControllerProperty($library, 'item_kit_items', $kit_items);
            $this->assertTrue($library->add_item_kit('KIT 1', $this->location_id, 0, FIXED));
            $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);
            $library->clear_all();

            $kit_controller = $this->makeController($library, ['item' => 'KIT 1', 'op' => $layout === 'shop' ? '9421' : '9422']);
            $item_kit       = $this->createMock(Item_kit::class);
            $item_kit->method('is_valid_item_kit')->willReturn(true);
            $this->setControllerProperty($kit_controller, 'item_kit', $item_kit);
            $kit_reply = $this->captureAction($kit_controller, 'postAdd');
            $this->assertStringContainsString('data-op-status="ok"', $kit_reply);
            $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);
            $library->clear_all();

            $reply = $this->captureAction($this->makeController($library, ['item' => (string) $negative_pack_item, 'op' => $layout === 'shop' ? '9411' : '9412']), 'postAdd');
            $this->assertStringContainsString('data-op-status="ok"', $reply);
            $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);
            $library->clear_all();

            $zero_pack_item = $this->createItem(0, 0);
            $this->assertTrue($library->add_item((string) $zero_pack_item, 1, $this->location_id));
            $this->assertSame(1.0, (float) $library->get_cart()[1]['receiving_quantity']);
            $library->clear_all();
        }
    }

    /**
     * Refuses new returns with a historical negative pack while still allowing the old receipt to print.
     */
    public function testHistoricalNegativePackIsPrintableButCannotBeReturnedOrCompleted(): void
    {
        $item_id = $this->createItem(1, 0);
        $library = new Receiving_lib();
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $reference = 'historical-pack-' . bin2hex(random_bytes(4));
        $library->set_reference($reference);
        $this->complete($library);

        $receiving_id = (int) $this->database->table('receivings')->where('reference', $reference)->get()->getRow()->receiving_id;
        $line         = $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $this->database->table('items')->where('item_id', $item_id)->update(['receiving_quantity' => -12]);
        $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->update(['receiving_quantity' => -12]);
        $quantity_before = (float) $this->database->table('item_quantities')->where(['item_id' => $item_id, 'location_id' => $this->location_id])->get()->getRow()->quantity;

        $return_library = new Receiving_lib();
        $this->prepareReceiving('return', 'USD');
        $return_reply = $this->captureAction(
            $this->makeController($return_library, ['item' => 'RECV ' . $receiving_id, 'op' => '9501']),
            'postAdd',
        );
        $this->assertStringContainsString('data-op-status="error"', $return_reply);
        $this->assertStringContainsString('data-message="' . esc(lang('Receivings.pack_size_non_negative')) . '"', $return_reply);
        $this->assertSame([], $return_library->get_cart());

        $this->assertTrue($return_library->add_item(
            (string) $item_id,
            -1,
            (int) $line['item_location'],
            (float) $line['discount'],
            (int) $line['discount_type'],
            (float) $line['item_unit_price'],
            (string) $line['description'],
            (string) $line['serialnumber'],
            -12,
            $receiving_id,
            true,
            0,
            0,
        ));
        $blocked_reference = 'blocked-return-' . bin2hex(random_bytes(4));
        $blocked_reply     = $this->captureAction(
            $this->makeController($return_library, ['recv_reference' => $blocked_reference]),
            'postComplete',
        );
        $this->assertStringContainsString(lang('Receivings.pack_size_non_negative'), $blocked_reply);
        $this->assertSame($quantity_before, (float) $this->database->table('item_quantities')->where(['item_id' => $item_id, 'location_id' => $this->location_id])->get()->getRow()->quantity);
        $this->assertSame(0, $this->database->table('receivings')->where('reference', $blocked_reference)->countAllResults());

        $receipt = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getReceipt', [$receiving_id]);
        $this->assertStringContainsString('Background save test', $receipt);
        $return_library->clear_all();
    }

    /**
     * Keeps requisition lines in the cart if the new item default prevents a safe transfer.
     */
    public function testRequisitionCompletesWhenItemPackDefaultBecomesNegative(): void
    {
        $item_id = $this->createItem(1, 0);
        $name    = 'Background destination ' . bin2hex(random_bytes(4));
        $data    = ['location_name' => $name];
        $this->assertTrue((new Stock_location())->save_value($data, NEW_ENTRY));
        $destination_id       = (int) $this->database->table('stock_locations')->where('location_name', $name)->get()->getRow()->location_id;
        $this->location_ids[] = $destination_id;

        $library = new Receiving_lib();
        $this->prepareReceiving('requisition', 'USD');
        $library->set_stock_source($this->location_id);
        $library->set_stock_destination((string) $destination_id);
        $reference = 'blocked-requisition-' . bin2hex(random_bytes(4));
        $library->set_reference($reference);
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $this->database->table('items')->where('item_id', $item_id)->update(['receiving_quantity' => -12]);

        $reply = $this->captureAction($this->makeController($library, []), 'postRequisitionComplete');
        $cart  = $library->get_cart();
        $this->assertStringContainsString('RECV ', $reply);
        $this->assertSame([], $cart);
        $header = $this->database->table('receivings')->where('reference', $reference)->get()->getRowArray();
        $this->assertNotNull($header);
        $this->receiving_ids[] = (int) $header['receiving_id'];
        $rows                  = $this->database->table('receivings_items')->where('receiving_id', $header['receiving_id'])->orderBy('line')->get()->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertSame(['1.000', '-1.000'], array_column($rows, 'quantity_purchased'));
        $this->assertSame(['1.000', '1.000'], array_column($rows, 'receiving_quantity'));
        $library->clear_all();
    }

    /**
     * Keeps a valid payment selection on refusals, saves it, and clears it after finish or cancel.
     */
    public function testReceivingPaymentTypePersistsUntilFinishOrCancel(): void
    {
        $payment_options = (new Receiving())->get_payment_options();
        $payment_type    = array_keys($payment_options)[1];
        $this->assertArrayHasKey($payment_type, $payment_options);

        $item_id = $this->createItem(1, 0);
        $library = new Receiving_lib();
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $cart                = $library->get_cart();
        $cart[1]['quantity'] = 0;
        $library->set_cart($cart);

        $refused = $this->captureAction($this->makeController($library, ['payment_type' => $payment_type]), 'postComplete');
        $this->assertStringContainsString(lang('Receivings.quantity_zero'), $refused);
        $this->assertStringContainsString('value="' . esc($payment_type, 'attr') . '" selected="selected"', $refused);
        $this->assertSame($payment_type, $library->get_payment_type());

        $this->captureAction($this->makeController($library, ['payment_type' => 'not-an-option']), 'postSetPaymentType');
        $this->assertSame($payment_type, $library->get_payment_type());

        $other_type = array_keys($payment_options)[5];
        $this->captureAction($this->makeController($library, ['payment_type' => $other_type]), 'postSetPaymentType');
        $reloaded = $this->captureAction($this->makeController(new Receiving_lib(), []), 'getIndex');
        $this->assertStringContainsString('value="' . esc($other_type, 'attr') . '" selected="selected"', $reloaded);

        $library->clear_all();
        $this->assertTrue($library->add_item((string) $item_id, 1, $this->location_id));
        $reference = 'payment-type-' . bin2hex(random_bytes(4));
        $library->set_reference($reference);
        $this->captureAction($this->makeController($library, ['payment_type' => $payment_type, 'recv_reference' => $reference]), 'postComplete');
        $saved = $this->database->table('receivings')->where('reference', $reference)->get()->getRow();
        $this->assertNotNull($saved);
        $this->receiving_ids[] = (int) $saved->receiving_id;
        $this->assertSame($payment_type, $saved->payment_type);
        $this->assertNull($library->get_payment_type());

        $library->set_payment_type($payment_type);
        $this->captureAction($this->makeController($library, []), 'postCancelReceiving');
        $this->assertNull($library->get_payment_type());
    }

    /**
     * Applies an add operation once, and returns the same partial for its retry.
     */
    public function testRepeatedAddOperationCountsOnceAndReturnsOnlyPartial(): void
    {
        $item_id = $this->createItem(1, 0);
        $library = new Receiving_lib();
        $post    = ['item' => (string) $item_id, 'op' => '9201'];
        $first   = $this->captureAction($this->makeController($library, $post), 'postAdd');
        $second  = $this->captureAction($this->makeController($library, $post), 'postAdd');

        $this->assertCount(1, $library->get_cart());
        $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);
        $this->assertStringContainsString('class="receivings-page"', $first);
        $this->assertStringContainsString('class="receivings-page"', $second);
        $this->assertStringNotContainsString('<!DOCTYPE html', $second);
        $library->clear_all();
    }

    /**
     * Leaves a failed add operation unrecorded so its retry can add once.
     */
    public function testAddThatThrowsCanBeRetriedWithTheSameOperationNumber(): void
    {
        session()->set('recv_processed_ops', []);
        $item_id                 = $this->createItem(1, 0);
        $library                 = new ReceivingBackgroundSaveThrowOnceLibrary();
        $library->throwOnNextAdd = true;
        $post                    = ['item' => (string) $item_id, 'op' => '9204'];

        try {
            $this->captureAction($this->makeController($library, $post), 'postAdd');
            $this->fail('The injected add failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected receiving add failure.', $exception->getMessage());
        }

        $this->assertSame([], $library->get_cart());
        $this->captureAction($this->makeController($library, $post), 'postAdd');
        $this->captureAction($this->makeController($library, $post), 'postAdd');

        $this->assertCount(1, $library->get_cart());
        $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);
        $library->clear_all();
    }

    /**
     * Restores the original cart when a kit or delivery return throws partway through.
     */
    public function testKitAndDeliveryReturnRestoreCartAfterASecondLineThrows(): void
    {
        $first_item  = $this->createItem(1, 0);
        $second_item = $this->createItem(1, 0);
        $original    = new Receiving_lib();
        $original->add_item((string) $first_item, 3, $this->location_id);
        $original_cart = $original->get_cart();

        $kit_items = $this->createMock(Item_kit_items::class);
        $kit_items->method('get_info')->willReturn([
            ['item_id' => $first_item, 'quantity' => '1.000'],
            ['item_id' => $second_item, 'quantity' => '1.000'],
        ]);
        $kit_library = new ReceivingBackgroundSaveThrowOnceLibrary();
        $kit_library->set_cart($original_cart);
        (new ReflectionProperty(Receiving_lib::class, 'item_kit_items'))->setValue($kit_library, $kit_items);
        $kit_library->throwOnAddCall = 2;

        try {
            $kit_library->add_item_kit('KIT 1', $this->location_id, 0, FIXED);
            $this->fail('The injected second kit line failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected receiving add failure.', $exception->getMessage());
        }
        $this->assertSame($original_cart, $kit_library->get_cart());
        $kit_library->throwOnAddCall = 0;
        $this->assertTrue($kit_library->add_item_kit('KIT 1', $this->location_id, 0, FIXED));
        // 3 pieces were there and the kit adds 1 of each item.
        $this->assertCount(2, $kit_library->get_cart());
        $this->assertSame(4.0, (float) $kit_library->get_cart()[1]['quantity']);
        $this->assertSame(1.0, (float) $kit_library->get_cart()[2]['quantity']);
        $kit_library->clear_all();

        $source = new Receiving_lib();
        $source->add_item((string) $first_item, 1, $this->location_id);
        $source->add_item((string) $second_item, 1, $this->location_id);
        $reference = 'retry-return-' . bin2hex(random_bytes(4));
        $source->set_reference($reference);
        $this->complete($source);
        $receiving_id = end($this->receiving_ids);

        $return_library = new ReceivingBackgroundSaveThrowOnceLibrary();
        $return_library->add_item((string) $first_item, 4, $this->location_id);
        $return_library->set_currency('LBP');
        $return_library->set_comment('open comment');
        $before_return                  = $return_library->get_cart();
        $return_library->throwOnAddCall = 3;

        try {
            $return_library->return_entire_receiving('RECV ' . $receiving_id);
            $this->fail('The injected second return line failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected receiving add failure.', $exception->getMessage());
        }
        $this->assertSame($before_return, $return_library->get_cart());
        $this->assertSame('LBP', $return_library->get_currency());
        $this->assertSame('open comment', $return_library->get_comment());
        $return_library->throwOnAddCall = 0;
        $this->assertTrue($return_library->return_entire_receiving('RECV ' . $receiving_id));
        $returned = array_values($return_library->get_cart());
        $this->assertCount(2, $returned);
        $this->assertSame(-1.0, (float) $returned[0]['quantity']);
        $this->assertSame(-1.0, (float) $returned[1]['quantity']);

        $original->clear_all();
        $kit_library->clear_all();
        $return_library->clear_all();
        $source->clear_all();
    }

    /**
     * Includes each language's own retry button name in the no-answer message.
     */
    public function testNoAnswerTextNamesTheTryAgainButtonInEachLanguage(): void
    {
        $buttons = [
            'en'    => 'Try again',
            'ar-LB' => 'أعد المحاولة',
            'ar-EG' => 'حاول مرة أخرى',
        ];

        foreach ($buttons as $language => $button) {
            $messages = require APPPATH . 'Language/' . $language . '/Receivings.php';
            $this->assertStringContainsString($button, $messages['no_answer'], $language);
            $this->assertSame($button, $messages['try_again'], $language);
        }
    }

    /**
     * Keeps delete, currency, refresh, and small value saves at one result when resent.
     */
    public function testRepeatedDeleteCurrencyRefreshAndSmallValuesKeepOneResult(): void
    {
        session()->set('recv_processed_ops', []);
        $item_id = $this->createItem(1, 0);

        $delete_library = new Receiving_lib();
        $delete_library->add_item((string) $item_id, 1, $this->location_id);
        $delete_controller = $this->makeController($delete_library, []);
        $delete_request    = new IncomingRequest(new App(), new URI('/receivings/deleteItem/1'), null, new UserAgent());
        $delete_request->setGlobal('get', ['op' => '9701', 'item_id' => (string) $item_id]);
        $delete_request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $this->setControllerProperty($delete_controller, 'request', $delete_request);
        $this->captureAction($delete_controller, 'getDeleteItem', [1]);
        $this->captureAction($this->makeDeleteController($delete_library, '9701', $item_id), 'getDeleteItem', [1]);
        $this->assertSame([], $delete_library->get_cart());

        $this->prepareReceiving('receive', 'USD');
        $currency_library = new Receiving_lib();
        $currency_library->add_item((string) $item_id, 1, $this->location_id);
        $currency_post = ['currency' => 'LBP', 'op' => '9702'];
        $this->captureAction($this->makeController($currency_library, $currency_post), 'postChangeCurrency');
        $this->captureAction($this->makeController($currency_library, $currency_post), 'postChangeCurrency');
        $this->assertSame('LBP', $currency_library->get_currency());
        $this->assertSame(1.0, (float) $currency_library->get_cart()[1]['quantity']);

        $refresh_post = ['item_id' => (string) $item_id, 'op' => '9703'];
        $this->captureAction($this->makeController($currency_library, $refresh_post), 'postRefreshItem');
        $this->captureAction($this->makeController($currency_library, $refresh_post), 'postRefreshItem');
        $this->assertSame(1.0, (float) $currency_library->get_cart()[1]['quantity']);

        $payment_type = array_key_first((new Receiving())->get_payment_options());
        $this->captureAction($this->makeController($currency_library, ['supplier_id' => '']), 'postSetSupplier');
        $this->captureAction($this->makeController($currency_library, ['supplier_id' => '']), 'postSetSupplier');
        $this->assertNull($currency_library->get_supplier_id());
        $this->captureAction($this->makeController($currency_library, ['recv_reference' => 'retry-reference']), 'postSetReference');
        $this->captureAction($this->makeController($currency_library, ['recv_reference' => 'retry-reference']), 'postSetReference');
        $this->assertSame('retry-reference', $currency_library->get_reference());
        $this->captureAction($this->makeController($currency_library, ['recv_print_after_sale' => '1']), 'postSetPrintAfterSale');
        $this->captureAction($this->makeController($currency_library, ['recv_print_after_sale' => '1']), 'postSetPrintAfterSale');
        $this->assertTrue($currency_library->is_print_after_sale());
        $this->captureAction($this->makeController($currency_library, ['payment_type' => $payment_type]), 'postSetPaymentType');
        $this->captureAction($this->makeController($currency_library, ['payment_type' => $payment_type]), 'postSetPaymentType');
        $this->assertSame($payment_type, $currency_library->get_payment_type());

        $delete_library->clear_all();
        $currency_library->clear_all();
    }

    /**
     * Returns live barcode owners for both layouts, including on a repeated add operation.
     */
    public function testRefusedScanOwnerAnswerCoversBarcodeKindsLayoutsAndRepeatedAdd(): void
    {
        session()->set('recv_processed_ops', []);
        $suffix       = bin2hex(random_bytes(4));
        $main_id      = $this->createItem(1, 0);
        $extra_id     = $this->createItem(1, 0);
        $box_id       = $this->createItem(1, 0);
        $offer_id     = $this->createItem(1, 0);
        $deleted_id   = $this->createItem(1, 0);
        $main_code    = 'refused-main-' . $suffix;
        $extra_code   = 'refused-extra-' . $suffix;
        $box_code     = 'refused-box-' . $suffix;
        $offer_code   = 'refused-offer-' . $suffix;
        $deleted_code = 'refused-deleted-' . $suffix;
        $unknown_code = 'refused-unknown-' . $suffix;

        $this->database->table('items')->where('item_id', $main_id)->update(['item_number' => $main_code]);
        $this->database->table('items')->where('item_id', $deleted_id)->update(['item_number' => $deleted_code, 'deleted' => 1]);
        $this->database->table('item_barcodes')->insert(['item_id' => $extra_id, 'barcode' => $extra_code]);
        $this->database->table('item_offers')->insert([
            'item_id'  => $box_id, 'box_kind' => 'box', 'quantity' => '6.000', 'price' => null,
            'box_cost' => '10.00', 'offer_number' => $box_code, 'show_in_quick' => 0, 'deleted' => 0,
        ]);
        $this->database->table('item_offers')->insert([
            'item_id'  => $offer_id, 'box_kind' => null, 'quantity' => '3.000', 'price' => '1.00',
            'box_cost' => null, 'offer_number' => $offer_code, 'show_in_quick' => 0, 'deleted' => 0,
        ]);

        $codes = [$main_code, $extra_code, $box_code, $offer_code, $unknown_code, $deleted_code];

        foreach (['shop', 'restaurant'] as $index => $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $this->prepareReceiving('receive', 'USD');
            $library = new Receiving_lib();
            $post    = ['item' => (string) $main_id, 'op' => (string) (9601 + $index), 'refused_scan_codes' => $codes];

            $first    = $this->captureAction($this->makeController($library, $post), 'postAdd');
            $expected = [['code' => $main_code, 'item_id' => $main_id]];
            if ($layout === 'shop') {
                $expected = array_merge($expected, [
                    ['code' => $extra_code, 'item_id' => $extra_id],
                    ['code' => $box_code, 'item_id' => $box_id],
                    ['code' => $offer_code, 'item_id' => $offer_id],
                ]);
            }
            $this->assertStringContainsString('data-refused-scan-owners=', $first);
            $this->assertSame($expected, $this->readRefusedScanOwners($first));
            $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);

            $second = $this->captureAction($this->makeController($library, $post), 'postAdd');
            $this->assertStringContainsString('data-refused-scan-owners=', $second);
            $this->assertSame($expected, $this->readRefusedScanOwners($second));
            $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);
            $library->clear_all();

            if ($layout === 'shop') {
                $this->prepareReceiving('receive', 'USD');
                $assigned_library = new Receiving_lib();
                $assigned_post    = [
                    'item'               => $main_code, 'item_id' => (string) $main_id, 'op' => '9603',
                    'refused_scan_codes' => $codes,
                ];
                $assigned_first = $this->captureAction($this->makeController($assigned_library, $assigned_post), 'postAddAssignedBarcode');
                $this->assertSame($expected, $this->readRefusedScanOwners($assigned_first));
                $this->assertSame(1.0, (float) $assigned_library->get_cart()[1]['quantity']);

                $assigned_second = $this->captureAction($this->makeController($assigned_library, $assigned_post), 'postAddAssignedBarcode');
                $this->assertSame($expected, $this->readRefusedScanOwners($assigned_second));
                $this->assertSame(1.0, (float) $assigned_library->get_cart()[1]['quantity']);
                $assigned_library->clear_all();
            }
        }
    }

    /**
     * Omits owner data when an add has no refused codes to resolve.
     */
    public function testAddWithoutRefusedCodesReturnsNoOwnerAttribute(): void
    {
        session()->set('recv_processed_ops', []);
        $item_id = $this->createItem(1, 0);
        $library = new Receiving_lib();
        $reply   = $this->captureAction($this->makeController($library, ['item' => (string) $item_id, 'op' => '9603']), 'postAdd');

        $this->assertStringNotContainsString('data-refused-scan-owners=', $reply);
        $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);
        $library->clear_all();
    }

    /**
     * Answers only for the text codes of a posted list, and only for the first 200 of them.
     */
    public function testRefusedCodeListSkipsOddValuesAndStopsAtTwoHundredCodes(): void
    {
        session()->set('recv_processed_ops', []);
        $item_id = $this->createItem(1, 0);
        $code    = 'refused-<b>&"-' . bin2hex(random_bytes(4));
        $this->database->table('items')->where('item_id', $item_id)->update(['item_number' => $code]);
        $owner  = [['code' => $code, 'item_id' => $item_id]];
        $filler = array_map(static fn (int $number): string => 'refused-none-' . $number, range(1, 200));

        $lists = [
            'text instead of a list'   => [$code, []],
            'odd values are skipped'   => [['', ['x'], $code], $owner],
            'code number 200 answered' => [array_merge(array_slice($filler, 0, 199), [$code]), $owner],
            'code number 201 left out' => [array_merge($filler, [$code]), []],
        ];
        $op = 9610;

        foreach ($lists as $name => [$codes, $expected]) {
            $library = new Receiving_lib();
            $reply   = $this->captureAction($this->makeController($library, [
                'item' => (string) $item_id, 'op' => (string) $op++, 'refused_scan_codes' => $codes,
            ]), 'postAdd');
            $this->assertSame($expected, $this->readRefusedScanOwners($reply), $name);
            $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity'], $name);
            $library->clear_all();
        }
    }

    /**
     * Refuses a scan again when it is resent after its answer was lost, and adds it once when it becomes valid.
     */
    public function testRefusedAddOperationIsRefusedAgainAndNeverCountsTwice(): void
    {
        $library = new Receiving_lib();
        $code    = 'unknown-' . bin2hex(random_bytes(4));
        $post    = ['item' => $code, 'op' => '9202'];

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $answer = $this->captureAction($this->makeController($library, $post), 'postAdd');
            $this->assertStringContainsString('data-op-status="error"', $answer);
            $this->assertStringContainsString('data-message="' . esc(lang('Receivings.unable_to_add_item')) . '"', $answer);
            $this->assertSame([], $library->get_cart());
        }

        $this->database->table('items')->where('item_id', $this->createItem(1, 0))->update(['item_number' => $code]);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $answer = $this->captureAction($this->makeController($library, $post), 'postAdd');
            $this->assertStringContainsString('data-op-status="ok"', $answer);
            $this->assertCount(1, $library->get_cart());
            $this->assertSame(1.0, (float) $library->get_cart()[1]['quantity']);
        }
        $library->clear_all();
    }

    /**
     * Creates the common initial receiving session state.
     */
    private function prepareReceiving(string $mode, string $currency): void
    {
        $library = new Receiving_lib();
        $library->set_cart([]);
        $library->set_mode($mode);
        $library->set_currency($currency);
        $library->set_stock_source($this->location_id);
        $library->set_stock_destination((string) $this->location_id);
        $library->set_exchange_rate(null);
    }

    /**
     * Creates an item with a tracked stock row and optional per-item VAT.
     */
    private function createItem(float $pack, float $vat): int
    {
        $suffix = bin2hex(random_bytes(4));
        $data   = [
            'name'                  => 'Background save test ' . $suffix,
            'category'              => 'Background save test',
            'supplier_id'           => null,
            'item_number'           => 'background-' . $suffix,
            'description'           => 'Background save test item',
            'cost_price'            => '2.00',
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
            throw new RuntimeException('Unable to create the receiving background test item.');
        }
        $item_id          = (int) $data['item_id'];
        $this->item_ids[] = $item_id;
        if ($vat > 0) {
            $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'Background test VAT', 'percent' => $vat]);
        }
        $quantity = ['quantity' => 0, 'item_id' => $item_id, 'location_id' => $this->location_id];
        if (! (new Item_quantity())->save_value($quantity, $item_id, $this->location_id)) {
            throw new RuntimeException('Unable to create the receiving background test stock row.');
        }

        return $item_id;
    }

    /**
     * Runs a real controller edit with an AJAX request and returns its rendered partial.
     *
     * @param array<string, string> $changes
     */
    private function edit(Receiving_lib $library, int $line, int $item_id, array $changes, bool $ajax = true): string
    {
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
            'op'                 => '9300',
        ], $changes);

        return $this->captureAction($this->makeController($library, $post, '/receivings/editItem/' . $line, $ajax), 'postEditItem', [$line]);
    }

    /**
     * Saves the current cart through the controller and tracks the receiving for cleanup.
     */
    private function complete(Receiving_lib $library): void
    {
        $reference  = $library->get_reference();
        $controller = $this->makeController($library, ['payment_type' => 'Cash', 'amount_tendered' => '', 'recv_reference' => $reference]);
        $this->captureAction($controller, 'postComplete');
        $receiving = $this->database->table('receivings')->where('reference', $reference)->orderBy('receiving_id', 'desc')->get()->getRow();
        if ($receiving !== null) {
            $this->receiving_ids[] = (int) $receiving->receiving_id;
        }
    }

    /**
     * Reads the escaped owner list from a receiving partial.
     *
     * @return list<array{code: string, item_id: int}>
     */
    private function readRefusedScanOwners(string $html): array
    {
        preg_match('/data-refused-scan-owners="([^"]*)"/', $html, $matches);
        $json = html_entity_decode($matches[1] ?? '', ENT_QUOTES | ENT_HTML5);
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Creates a controller with the database-backed dependencies used by receiving actions.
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
        $this->setControllerProperty($controller, 'item_kit', new Item_kit());
        $this->setControllerProperty($controller, 'receiving', new Receiving());
        $this->setControllerProperty($controller, 'stock_location', new Stock_location());
        $this->setControllerProperty($controller, 'supplier', new Supplier());
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'config', $settings);

        return $controller;
    }

    /**
     * Counts a repeated line edit as saved, and does not let an older reference replace a newer one.
     */
    public function testRepeatedEditIsAnsweredAsSavedAndALateReferenceIsIgnored(): void
    {
        session()->set('recv_processed_ops', []);
        $item_id = $this->createItem(1, 0);
        $library = new Receiving_lib();
        $library->add_item((string) $item_id, 1, $this->location_id);
        $edit = [
            'op'                 => '9801', 'currency' => 'USD', 'price' => '2.00', 'quantity' => '5',
            'receiving_quantity' => '1', 'discount' => '0', 'discount_type' => (string) FIXED, 'free_quantity' => '0',
        ];

        $this->assertStringContainsString('data-op-status="ok"', $this->edit($library, 1, $item_id, $edit));
        $this->assertStringContainsString('data-op-status="ok"', $this->edit($library, 1, $item_id, $edit));
        $this->assertSame(5.0, (float) $library->get_cart()[1]['quantity']);

        $this->captureAction($this->makeController($library, ['recv_reference' => 'A', 'op' => '9802']), 'postSetReference');
        $this->captureAction($this->makeController($library, ['recv_reference' => 'B', 'op' => '9803']), 'postSetReference');
        $late = $this->captureAction($this->makeController($library, ['recv_reference' => 'A', 'op' => '9802']), 'postSetReference');
        $this->assertStringContainsString('data-op-status="ok"', $late);
        $this->assertSame('B', $library->get_reference());

        // 9800 never reached the server before 9803 did.
        $never_saved = $this->captureAction($this->makeController($library, ['recv_reference' => 'C', 'op' => '9800']), 'postSetReference');
        $this->assertStringContainsString('data-op-status="stale"', $never_saved);
        $this->assertSame('B', $library->get_reference());
        $library->clear_all();
    }

    /**
     * Gives the converted amount paid again when a currency change is repeated.
     */
    public function testRepeatedCurrencyChangeKeepsTheAmountPaid(): void
    {
        session()->set('recv_processed_ops', []);
        $this->prepareReceiving('receive', 'USD');
        $library = new Receiving_lib();
        $library->add_item((string) $this->createItem(1, 0), 1, $this->location_id);
        $library->set_exchange_rate(90000);
        $post = ['currency' => 'LBP', 'amount_tendered' => '10', 'op' => '9811'];

        // $10.00 x 90,000 = 900,000 LL.
        foreach (['first', 'repeated'] as $try) {
            // The page keeps its values between two renders in one process; a real request starts empty.
            service('renderer')->resetData();
            $html = $this->captureAction($this->makeController($library, $post), 'postChangeCurrency');
            $this->assertMatchesRegularExpression('/id="amount_tendered"[^>]*value="900,?000"|value="900,?000"[^>]*id="amount_tendered"/', $html, $try);
        }

        // The currency went back to dollars in another tab, so 900,000 must not show as dollars.
        $library->set_currency('USD');
        service('renderer')->resetData();
        $html = $this->captureAction($this->makeController($library, $post), 'postChangeCurrency');
        $this->assertDoesNotMatchRegularExpression('/value="900,?000"/', $html);
        $library->clear_all();
    }

    /**
     * Creates a GET delete request with an operation number.
     */
    private function makeDeleteController(Receiving_lib $library, string $op, int $item_id): ReceivingsController
    {
        $controller = $this->makeController($library, [], '/receivings/deleteItem/1');
        $request    = new IncomingRequest(new App(), new URI('/receivings/deleteItem/1'), null, new UserAgent());
        $request->setGlobal('get', ['op' => $op, 'item_id' => (string) $item_id]);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $this->setControllerProperty($controller, 'request', $request);

        return $controller;
    }

    /**
     * Captures the output from one controller action.
     *
     * @param list<mixed> $arguments
     */
    private function captureAction(ReceivingsController $controller, string $method, array $arguments = []): string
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
     * Sets a private controller dependency for the action test.
     */
    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $property = new ReflectionProperty($controller, $name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}

/**
 * Throws once before adding a line to exercise a failed background save.
 */
final class ReceivingBackgroundSaveThrowOnceLibrary extends Receiving_lib
{
    public bool $throwOnNextAdd = false;
    public int $throwOnAddCall  = 0;
    private int $addCalls       = 0;

    public function add_item(string $itemId, float $quantity = 1, ?int $itemLocation = null, float $discount = 0, int $discountType = 0, ?float $price = null, ?string $description = null, ?string $serialNumber = null, ?float $receivingQuantity = null, ?int $receivingId = null, bool $includeDeleted = false, ?float $freeQuantity = null, ?float $vatRate = null, ?string $packUnit = null, ?float $packPrice = null, ?string $unitBarcode = null, bool $addById = false, bool $priceIncludesVat = false): bool
    {
        $this->addCalls++;
        if ($this->throwOnNextAdd || $this->addCalls === $this->throwOnAddCall) {
            $this->throwOnNextAdd = false;
            $this->throwOnAddCall = 0;

            throw new RuntimeException('Injected receiving add failure.');
        }

        return parent::add_item($itemId, $quantity, $itemLocation, $discount, $discountType, $price, $description, $serialNumber, $receivingQuantity, $receivingId, $includeDeleted, $freeQuantity, $vatRate, $packUnit, $packPrice, $unitBarcode, $addById, $priceIncludesVat);
    }
}
