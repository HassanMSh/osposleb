<?php

namespace Tests;

use App\Controllers\Receivings as ReceivingsController;
use App\Libraries\Receiving_lib;
use App\Libraries\Sale_lib;
use App\Models\Item;
use App\Models\Receiving;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * Checks that showing a saved receiving leaves the open receiving and the open sale alone.
 *
 * @internal
 */
final class OpenReceivingKeptDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saved_settings     = [];
    private array $saved_session      = [];
    private array $saved_post         = [];
    private array $item_ids           = [];
    private array $receiving_ids      = [];
    private int $saved_bcscale        = 0;
    private int $location_id          = 0;
    private int $employee_id          = 0;

    /**
     * Connects to the test database and logs in an administrator with the settings used here.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper(['currency', 'locale']);

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        $employee = $this->database->table('grants')->where('permission_id', 'config')->orderBy('person_id')->get()->getRow();
        if ($location === null || $employee === null) {
            throw new RuntimeException('The open-receiving tests need an active location and administrator.');
        }

        $this->location_id   = (int) $location->location_id;
        $this->employee_id   = (int) $employee->person_id;
        $this->saved_bcscale = bcscale();
        bcscale(8);
        $this->saved_session = $_SESSION ?? [];
        $_SESSION            = ['person_id' => $this->employee_id];
        $this->saved_post    = (array) service('request')->getPost();

        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'currency_decimals'                 => 2,
            'quantity_decimals'                 => 3,
            'dateformat'                        => 'Y-m-d',
            'timeformat'                        => 'H:i:s',
            'lbp_exchange_rate'                 => '89500',
            'multi_pack_enabled'                => false,
            'receiving_calculate_average_price' => false,
        ]);
    }

    /**
     * Removes the fixtures and restores the session, request, and settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->receiving_ids !== []) {
                $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $this->receiving_ids)->delete();
                $this->database->table('receivings_items')->whereIn('receiving_id', $this->receiving_ids)->delete();
                $this->database->table('receivings')->whereIn('receiving_id', $this->receiving_ids)->delete();
            }
            if ($this->item_ids !== []) {
                $this->database->table('inventory')->whereIn('trans_items', $this->item_ids)->delete();

                foreach (['item_quantities', 'items_taxes', 'items'] as $table) {
                    $this->database->table($table)->whereIn('item_id', $this->item_ids)->delete();
                }
            }
            config(OSPOS::class)->settings = $this->saved_settings;
            service('request')->setGlobal('post', $this->saved_post);
            $_SESSION = $this->saved_session;
            bcscale($this->saved_bcscale);
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Receipts of a saved delivery, return, and stock move leave each kind of open receiving as it was.
     */
    #[DataProvider('openReceivingProvider')]
    public function testSavedReceivingReceiptsKeepTheOpenReceiving(string $layout, string $mode, string $currency): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;

        $old_item = $this->createItem('Old receiving item');
        $receipts = [
            'delivery'   => $this->saveReceiving($old_item, 3.0, 'USD'),
            'return'     => $this->saveReceiving($old_item, -3.0, 'LBP'),
            'stock move' => $this->saveReceiving($old_item, 3.0, null),
        ];
        $this->openReceiving($this->createItem('Open receiving item'), $mode, $currency);
        $this->openSale($old_item);
        $before = $_SESSION;
        $this->assertNotEmpty($before['recv_cart']);
        $this->assertNotEmpty($before['sales_cart']);

        foreach ($receipts as $name => $receiving_id) {
            $output = $this->showReceipt($receiving_id);

            $this->assertSame($before, $_SESSION, "The receipt of a {$name} changed what was open.");
            $this->assertStringContainsString('RECV ' . $receiving_id, $output, $name);
            $this->assertStringContainsString('Old receiving item', $output, $name);
            $this->assertStringNotContainsString('Open receiving item', $output, $name);
        }
    }

    /**
     * The receivings that can be open in each till version.
     */
    public static function openReceivingProvider(): array
    {
        return [
            'shop delivery in dollars'       => ['shop', 'receive', 'USD'],
            'shop delivery in pounds'        => ['shop', 'receive', 'LBP'],
            'shop return'                    => ['shop', 'return', 'USD'],
            'shop stock move'                => ['shop', 'requisition', 'USD'],
            'restaurant delivery in dollars' => ['restaurant', 'receive', 'USD'],
            'restaurant delivery in pounds'  => ['restaurant', 'receive', 'LBP'],
            'restaurant return'              => ['restaurant', 'return', 'USD'],
            'restaurant stock move'          => ['restaurant', 'requisition', 'USD'],
        ];
    }

    /**
     * A receipt shows the same content whatever is open. An open stock move used to hide its payment row.
     */
    public function testReceiptDoesNotDependOnTheOpenReceiving(): void
    {
        $receiving_id = $this->saveReceiving($this->createItem('Old receiving item'), 3.0, 'USD');
        // This saved receipt predates piece-based receiving lines and must retain its multiplier.
        $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->update([
            'receiving_quantity' => 12,
            'vat_amount'         => '4.75',
        ]);
        $this->database->table('receivings')->where('receiving_id', $receiving_id)->update(['lbp_total' => 4_291_525]);
        $open_item = $this->createItem('Open receiving item');
        $expected  = $this->receiptBody($this->showReceipt($receiving_id));
        $this->assertStringContainsString('Cash', $expected);
        // Net is 2.00 x (3 - 1 free) x 12 - 10% = 43.20, and 11% VAT on it is 4.75.
        $this->assertStringContainsString('47.95', $expected);

        foreach (['receive', 'return', 'requisition'] as $mode) {
            $_SESSION = ['person_id' => $this->employee_id];
            $this->openReceiving($open_item, $mode, 'LBP');
            $this->assertSame($expected, $this->receiptBody($this->showReceipt($receiving_id)), $mode);
        }
    }

    /**
     * A saved receiving that cannot be loaded must not cost the employee the open one either.
     */
    public function testOpenReceivingIsKeptWhenTheSavedOneFailsToLoad(): void
    {
        $this->openReceiving($this->createItem('Open receiving item'), 'receive', 'USD');
        $before = $_SESSION;

        try {
            $this->showReceipt(999999999);
            $this->fail('A receipt that does not exist should not be shown.');
        } catch (Throwable $exception) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $exception);
        }

        $this->assertSame($before, $_SESSION);
    }

    /**
     * An error halfway through loading the saved receiving puts the open one back too.
     */
    public function testOpenReceivingIsKeptWhenLoadingStopsHalfway(): void
    {
        $receiving_id = $this->saveReceiving($this->createItem('Old receiving item'), 3.0, 'USD');
        $this->openReceiving($this->createItem('Open receiving item'), 'receive', 'USD');
        $before = $_SESSION;

        $library = $this->getMockBuilder(Receiving_lib::class)->onlyMethods(['get_total'])->getMock();
        $library->expects($this->once())->method('get_total')->willReturnCallback(function () use ($before): never {
            $this->assertNotSame($before['recv_cart'], $_SESSION['recv_cart']);

            throw new RuntimeException('Loading stopped halfway.');
        });
        $controller = $this->makeController();
        (new ReflectionProperty($controller, 'receiving_lib'))->setValue($controller, $library);

        try {
            $this->capture(static fn () => $controller->getReceipt($receiving_id));
            $this->fail('The loading error should be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Loading stopped halfway.', $exception->getMessage());
        }

        $this->assertSame($before, $_SESSION);
    }

    /**
     * After an old receipt was shown, the open receiving is saved with its own lines and then emptied.
     */
    public function testOpenReceivingCanStillBeFinishedAfterAnOldReceipt(): void
    {
        $old_receipt = $this->saveReceiving($this->createItem('Old receiving item'), 3.0, 'USD');
        $open_item   = $this->createItem('Open receiving item');
        $this->openReceiving($open_item, 'receive', 'USD');
        (new Receiving_lib())->set_supplier_id(null);
        $this->showReceipt($old_receipt);
        // Finishing an empty receiving ends PHP on its error page, so stop here when the lines are gone.
        $this->assertCount(2, (new Receiving_lib())->get_cart());

        service('request')->setGlobal('post', ['payment_type' => 'Cash', 'amount_tendered' => '']);
        $output = $this->capture(fn () => $this->makeController()->postComplete());

        $lines = $this->database->table('receivings_items')->where('item_id', $open_item)->get()->getResultArray();
        $this->assertCount(1, $lines);
        $this->receiving_ids[] = (int) $lines[0]['receiving_id'];
        $this->assertStringContainsString('RECV ' . $lines[0]['receiving_id'], $output);
        $this->assertSame('4.000', $lines[0]['quantity_purchased']);
        $this->assertSame('1.000', $lines[0]['free_quantity']);
        $this->assertSame('1.25', $lines[0]['item_unit_price']);
        $this->assertSame([], (new Receiving_lib())->get_cart());
        $this->assertSame('', (new Receiving_lib())->get_reference());
    }

    /**
     * Returning a whole receiving by its number still loads it into the open receiving on purpose.
     */
    public function testWholeReceivingIsStillLoadedForReturn(): void
    {
        $item_id      = $this->createItem('Old receiving item');
        $receiving_id = $this->saveReceiving($item_id, 3.0, 'LBP');
        $library      = new Receiving_lib();
        $library->set_mode('return');
        $library->return_entire_receiving('RECV ' . $receiving_id);
        $this->showReceipt($receiving_id);

        $cart = $library->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame($item_id, (int) $cart[1]['item_id']);
        $this->assertSame(-3.0, (float) $cart[1]['quantity']);
        $this->assertSame('LBP', $library->get_currency());
        $this->assertSame(89500.0, (float) $library->get_exchange_rate(null));
    }

    /**
     * Opens a receiving that uses every stored field, including a price of 0 and recent background saves.
     */
    private function openReceiving(int $item_id, string $mode, string $currency): void
    {
        $sign    = $mode === 'return' ? -1 : 1;
        $library = new Receiving_lib();
        $library->set_mode($mode);
        $library->set_currency($currency);
        $library->set_stock_source($this->location_id);
        $library->set_stock_destination((string) $this->location_id);
        $this->assertTrue($library->add_item((string) $item_id, $sign * 4.0, $this->location_id, $sign * 0.5, FIXED, 1.25, 'Open note', 'SN-1', 12, null, false, $sign * 1.0, 11));
        $this->assertTrue($library->add_item((string) $this->createItem('Second open item'), $sign * 2.0, $this->location_id, 7.5, PERCENT, 0.0, null, null, 1, null, false, 0, 0));
        $library->set_comment('Open receiving note');
        $library->set_reference('OPEN-326');
        $library->set_supplier_id(987654);
        $library->set_exchange_rate(88000.0);
        $library->set_print_after_sale(true);
        $library->record_processed_op(7001);
        $library->record_processed_op(7002);
    }

    /**
     * Puts one line in the sale that is open on the till.
     */
    private function openSale(int $item_id): void
    {
        $library  = new Sale_lib();
        $id       = (string) $item_id;
        $quantity = '2.000';
        $discount = '0';
        $this->assertTrue($library->add_item($id, $this->location_id, $quantity, $discount, PERCENT));
        $library->set_comment('Open sale note');
    }

    /**
     * Saves a receiving with a free unit, a discount, and VAT, or a plain stock move when it has no currency.
     */
    private function saveReceiving(int $item_id, float $quantity, ?string $currency): int
    {
        $open_session = $_SESSION;
        $is_move      = $currency === null;
        $library      = new Receiving_lib();
        $library->clear_all();
        $library->set_mode($is_move ? 'requisition' : 'receive');
        $library->add_item((string) $item_id, $quantity, $this->location_id, $is_move ? 0 : 10, PERCENT, 2.0, '', '', 12, null, false, $is_move ? 0 : ($quantity <=> 0), $is_move ? 0 : 11);
        $cart   = $library->get_cart();
        $totals = get_receiving_lbp_totals($cart, 89500, $currency);
        $saved  = model(Receiving::class)->save_value($cart, null, $this->employee_id, 'Old note', 'OLD-326', 'Cash', $this->location_id, $totals['total'], 89500.0, $currency, $is_move);
        $this->assertGreaterThan(0, $saved);
        $this->receiving_ids[] = $saved;
        $_SESSION              = $open_session;

        return $saved;
    }

    /**
     * Creates an item with a stock row.
     */
    private function createItem(string $name): int
    {
        $suffix = bin2hex(random_bytes(4));
        $data   = [
            'name'                  => $name,
            'category'              => 'Open receiving test',
            'supplier_id'           => null,
            'item_number'           => 'open-receiving-' . $suffix,
            'description'           => '',
            'cost_price'            => '2.00',
            'unit_price'            => '3.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 12,
            'allow_alt_description' => 1,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 1,
            'tax_exemption_reason'  => '',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($data)) {
            throw new RuntimeException('Unable to create the open-receiving test item.');
        }
        $this->item_ids[] = (int) $data['item_id'];
        $this->database->table('item_quantities')->insert(['item_id' => $data['item_id'], 'location_id' => $this->location_id, 'quantity' => 100]);

        return (int) $data['item_id'];
    }

    /**
     * Builds the real controller for the current settings.
     */
    private function makeController(): ReceivingsController
    {
        $controller = new ReceivingsController();
        $controller->initController(service('request'), service('response'), service('logger'));

        return $controller;
    }

    /**
     * Returns the receipt page of a saved receiving.
     */
    private function showReceipt(int $receiving_id): string
    {
        return $this->capture(fn () => $this->makeController()->getReceipt($receiving_id));
    }

    /**
     * Returns the printed part of a receipt page.
     */
    private function receiptBody(string $page): string
    {
        $start = strpos($page, '<div id="receipt_wrapper">');
        $end   = strpos($page, '<div id="barcode">');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($page, $start, $end - $start);
    }

    /**
     * Returns what a controller action prints.
     */
    private function capture(callable $action): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            $action();

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
