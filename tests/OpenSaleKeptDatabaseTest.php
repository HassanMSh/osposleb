<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Libraries\Token_lib;
use App\Models\Item;
use App\Models\Item_offer;
use App\Models\Sale;
use App\Models\Tokens\Token_customer;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * Checks that showing, printing, or emailing a saved sale leaves the sale open on the till alone.
 *
 * @internal
 */
final class OpenSaleKeptDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saved_settings     = [];
    private array $saved_session      = [];
    private array $item_ids           = [];
    private array $sale_ids           = [];
    private int $saved_bcscale        = 0;
    private int $location_id          = 0;
    private int $employee_id          = 0;

    /**
     * Connects to the test database and logs in an administrator with the till settings used here.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper(['currency', 'locale', 'sale']);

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
            throw new RuntimeException('The open-sale tests need an active location and administrator.');
        }

        $this->dropReportTables();
        $this->location_id   = (int) $location->location_id;
        $this->employee_id   = (int) $employee->person_id;
        $this->saved_bcscale = bcscale();
        bcscale(8);
        $this->saved_session = $_SESSION ?? [];
        $_SESSION            = ['person_id' => $this->employee_id];

        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'currency_decimals'   => 2,
            'quantity_decimals'   => 3,
            'dateformat'          => 'Y-m-d',
            'timeformat'          => 'H:i:s',
            'dinner_table_enable' => false,
            'invoice_type'        => 'invoice',
            'lbp_exchange_rate'   => '89500',
            'receipt_template'    => 'receipt_default',
        ]);
    }

    /**
     * Removes the fixtures and restores the session and settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->dropReportTables();
            if ($this->sale_ids !== []) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->sale_ids)->delete();
                }
            }
            if ($this->item_ids !== []) {
                $this->database->table('inventory')->whereIn('trans_items', $this->item_ids)->delete();

                foreach (['item_offers', 'item_quantities', 'items_taxes', 'items'] as $table) {
                    $this->database->table($table)->whereIn('item_id', $this->item_ids)->delete();
                }
            }
            config(OSPOS::class)->settings = $this->saved_settings;
            $_SESSION                      = $this->saved_session;
            bcscale($this->saved_bcscale);
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Drops the temporary sale tables, which stay on the shared test connection between tests.
     * In the app they end with the request.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Every page that loads a saved sale leaves each kind of open sale as it was.
     */
    #[DataProvider('openSaleProvider')]
    public function testSavedSaleDocumentsKeepTheOpenSale(string $layout, string $open_sale): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;

        $old_item  = $this->createItem('Old sale item', '4.00');
        $old_sale  = $this->createSale($old_item, '3.000', '4.00');
        $old_sales = $old_sale . ':' . $this->createSale($old_item, '1.000', '4.00');
        $open_item = $this->createItem('Open sale item', '2.50');
        $this->{$open_sale}($open_item, $layout);

        $controller = new SalesController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $before = $_SESSION;
        $this->assertNotEmpty($before['sales_cart']);

        $documents = [
            'receipt'            => static fn () => $controller->getReceipt($old_sale),
            'invoice'            => static fn () => $controller->getInvoice($old_sale),
            'selected receipts'  => static fn () => $controller->getPrintReceipts($old_sales),
            'emailed receipt'    => static fn () => $controller->getSendReceipt($old_sale),
            'emailed invoice'    => static fn () => $controller->getSendPdf($old_sale),
            'emailed quote'      => static fn () => $controller->getSendPdf($old_sale, 'quote'),
            'emailed work order' => static fn () => $controller->getSendPdf($old_sale, 'work_order'),
        ];

        foreach ($documents as $name => $show) {
            $output = $this->capture($show);
            $this->assertSame($before, $_SESSION, "{$name} changed the open sale.");
            if (! str_starts_with($name, 'emailed')) {
                $this->assertStringContainsString('Old sale item', $output, $name);
                $this->assertStringNotContainsString('Open sale item', $output, $name);
            }
        }
    }

    /**
     * The open sales a cashier can have in each till version.
     */
    public static function openSaleProvider(): array
    {
        return [
            'shop sale with payment and discounts'       => ['shop', 'openSale'],
            'shop offer line'                            => ['shop', 'openOffer'],
            'shop return linked to its receipt'          => ['shop', 'openReturn'],
            'shop reopened held sale'                    => ['shop', 'openHeldSale'],
            'restaurant order with payment and discount' => ['restaurant', 'openSale'],
            'restaurant return linked to its receipt'    => ['restaurant', 'openReturn'],
            'restaurant reopened held order'             => ['restaurant', 'openHeldSale'],
        ];
    }

    /**
     * A saved sale that cannot be loaded must not cost the cashier the open sale either.
     */
    public function testOpenSaleIsKeptWhenTheSavedSaleFailsToLoad(): void
    {
        config(OSPOS::class)->settings['till_layout'] = 'shop';
        $this->openSale($this->createItem('Open sale item', '2.50'), 'shop');
        $controller = new SalesController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $before = $_SESSION;

        try {
            $this->capture(static fn () => $controller->getReceipt(999999999));
            $this->fail('A receipt that does not exist should not be shown.');
        } catch (Throwable $exception) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $exception);
        }

        $this->assertSame($before, $_SESSION);
    }

    /**
     * The email text names the customer of the saved sale, not the customer of the open sale.
     */
    public function testEmailTextUsesTheCustomerOfTheSavedSale(): void
    {
        (new Sale_lib())->set_customer($this->employee_id);
        $tokens = [new Token_customer(['first_name' => 'Rana', 'last_name' => 'Test'])];

        $this->assertSame('Dear Rana Test,', (new Token_lib())->render('Dear {CU},', $tokens));
        $this->assertSame($this->employee_id, (new Sale_lib())->get_customer());
    }

    /**
     * A finished receiving returns to Receivings after printing; a finished sale returns to the till.
     */
    public function testEachReceiptReturnsToItsOwnPageAfterPrinting(): void
    {
        $settings = config(OSPOS::class)->settings;
        $partial  = static fn (array $data): string => view('partial/print_receipt', $data + ['selected_printer' => 'receipt_printer', 'config' => $settings], ['saveData' => false]);

        $this->assertStringContainsString('printdocThenReturn("' . site_url('sales') . '"', $partial(['print_after_sale' => true, 'return_page' => null]));
        $this->assertStringContainsString('printdocThenReturn("' . site_url('receivings') . '"', $partial(['print_after_sale' => true, 'return_page' => 'receivings']));
        $this->assertStringNotContainsString('$(window).on(', $partial(['print_after_sale' => false, 'return_page' => 'receivings']));

        $receiving = (string) file_get_contents(APPPATH . 'Views/receivings/receipt.php');
        $this->assertStringContainsString("'return_page' => 'receivings'", $receiving);
    }

    /**
     * Fills the till with a customer sale that uses every stored field the version has.
     */
    private function openSale(int $item_id, string $layout): void
    {
        $library = $this->addOpenLine($item_id);
        $library->set_mode('sale');
        $library->set_sale_type(SALE_TYPE_POS);
        $library->edit_item('1', '', '', '2.000', '10', (string) PERCENT, '2.25');
        $library->set_comment('Open sale note');
        $library->set_customer(-1);
        $library->set_sale_location($this->location_id);
        $library->set_email_receipt('1');
        $library->set_print_after_sale(true);
        $library->reset_cash_rounding();
        $library->add_payment(lang('Sales.cash'), '1.00');
        if ($layout === 'restaurant') {
            $library->set_restaurant_target_line(1);
        } else {
            $library->set_sale_discount('5.00', PERCENT);
        }
    }

    /**
     * Fills the till with one offer line.
     */
    private function openOffer(int $item_id): void
    {
        $this->database->table('item_offers')->insert([
            'item_id'      => $item_id,
            'quantity'     => '3.000',
            'price'        => '6.00',
            'offer_number' => 'open-sale-' . bin2hex(random_bytes(5)),
        ]);
        $offer = model(Item_offer::class)->find((int) $this->database->insertID());
        $this->assertNotNull($offer);
        $library = $this->addOpenLine($item_id, '3.000', [
            'offer_id'       => (int) (is_array($offer) ? $offer['offer_id'] : $offer->offer_id),
            'offer_quantity' => '3.000',
            'offer_price'    => '6.00',
            'offer_discount' => '0.00',
        ]);
        $this->assertNotNull($library->get_cart()[1]['offer_id']);
    }

    /**
     * Fills the till with a return that is linked to its receipt.
     */
    private function openReturn(int $item_id): void
    {
        $receipt = $this->createSale($item_id, '2.000', '2.50');
        $library = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);
        $this->assertTrue($library->return_entire_sale('POS ' . $receipt));
        $this->assertSame($receipt, $library->get_cart()[1]['return_sale_id']);
    }

    /**
     * Reopens a held sale, which also stores its number and version.
     */
    private function openHeldSale(int $item_id): void
    {
        $held    = $this->createSale($item_id, '2.000', '2.50', SUSPENDED);
        $library = new Sale_lib();
        $library->copy_entire_sale($held);
        $library->set_mode('sale');
        $this->assertSame($held, $library->get_sale_id());
        $this->assertNotNull($library->get_held_version());
    }

    /**
     * Adds one line to the open sale.
     */
    private function addOpenLine(int $item_id, string $quantity = '1.000', ?array $offer = null): Sale_lib
    {
        $library  = new Sale_lib();
        $id       = (string) $item_id;
        $discount = '0';
        $this->assertTrue($library->add_item($id, $this->location_id, $quantity, $discount, PERCENT, offer: $offer));

        return $library;
    }

    /**
     * Returns what a controller action prints or sends back.
     */
    private function capture(callable $action): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            $result = $action();

            return ob_get_contents() . ($result instanceof ResponseInterface ? $result->getBody() : '');
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Creates an untaxed item with stock.
     */
    private function createItem(string $name, string $price): int
    {
        $item = [
            'name'                  => $name,
            'category'              => 'Open sale',
            'supplier_id'           => null,
            'item_number'           => 'open-sale-' . bin2hex(random_bytes(5)),
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => $price,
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
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        $this->assertTrue((new Item())->save_value($item));
        $item_id          = (int) $item['item_id'];
        $this->item_ids[] = $item_id;
        $this->database->table('item_quantities')->insert(['item_id' => $item_id, 'location_id' => $this->location_id, 'quantity' => '50.000']);

        return $item_id;
    }

    /**
     * Saves a one-line sale.
     */
    private function createSale(int $item_id, string $quantity, string $price, int $status = COMPLETED): int
    {
        $items = [[
            'item_id'             => $item_id,
            'line'                => 1,
            'description'         => '',
            'serialnumber'        => '',
            'quantity'            => $quantity,
            'discount'            => '0.00',
            'discount_type'       => PERCENT,
            'sale_discount_share' => '0.00',
            'cost_price'          => '1.00',
            'price'               => $price,
            'item_location'       => $this->location_id,
            'print_option'        => PRINT_YES,
        ]];
        $sale_status = (string) $status;
        $taxes       = [[], []];
        $sale_id     = (new Sale())->save_value(NEW_ENTRY, $sale_status, $items, NEW_ENTRY, $this->employee_id, '', null, null, null, SALE_TYPE_POS, [], null, $taxes);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }
}
