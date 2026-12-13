<?php

namespace Tests;

use App\Controllers\Receivings as ReceivingsController;
use App\Libraries\Barcode_lib;
use App\Libraries\Receiving_lib;
use App\Libraries\Token_lib;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Item_kit;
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

        foreach (['receiving_calculate_average_price', 'receiving_cost_includes_vat', 'lbp_exchange_rate', 'currency_decimals'] as $key) {
            $this->saved_settings[$key] = [
                'present' => array_key_exists($key, config(OSPOS::class)->settings),
                'value'   => config(OSPOS::class)->settings[$key] ?? null,
            ];
        }
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        config(OSPOS::class)->settings['receiving_cost_includes_vat']       = false;
        config(OSPOS::class)->settings['lbp_exchange_rate']                 = '90000';
        config(OSPOS::class)->settings['currency_decimals']                 = '2';

        $session_keys = ['person_id', 'recv_cart', 'recv_stock_source', 'recv_stock_destination', 'recv_mode', 'recv_comment', 'recv_reference', 'recv_supplier_id', 'recv_currency', 'recv_exchange_rate', 'recv_print_after_sale', 'recv_processed_ops'];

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
     * Removes test receipts and items, then restores session and settings.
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
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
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
        $this->assertSame(43.2, (float) $cart[1]['net']);
        $this->assertSame('4.75', $cart[1]['vat']);
        $this->assertSame(47.95, (float) $cart[1]['total']);
        $this->assertSame(4_316_000, $pounds['total']);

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
        $this->assertSame('12.000', $line['receiving_quantity']);
        $this->assertSame('1.000', $line['free_quantity']);
        $this->assertSame((float) $direct_cart[1]['discount'], (float) $line['discount']);
        $this->assertSame((string) $direct_cart[1]['discount_type'], (string) $line['discount_type']);
        $this->assertSame('2.00', $line['item_unit_price']);
        $this->assertSame('11.000', $line['vat_rate']);
        $this->assertSame('4.75', $line['vat_amount']);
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
        $this->assertSame(47.9, (float) $cart[1]['net']);
        $this->assertSame('5.27', $cart[1]['vat']);
        $this->assertSame(53.17, (float) $cart[1]['total']);
        $this->assertSame(4_785_210, $pounds['total']);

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
        $this->assertSame(-47.9, (float) $return_cart[1]['net']);
        $this->assertSame('-5.27', $return_cart[1]['vat']);
        $this->assertSame(-53.17, (float) $return_cart[1]['total']);

        $before = $return_cart[1];
        $stale  = $this->edit($return_library, 1, $item_id, [
            'op'                 => '9101',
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
