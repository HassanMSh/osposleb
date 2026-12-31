<?php

namespace Tests;

use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Covers when a scan on the shop till joins a cart line, and what a sale with one item on two lines shows later.
 *
 * @internal
 */
final class ShopMergeLineDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saved_settings     = [];
    private array $item_ids           = [];
    private array $sale_ids           = [];
    private int $location_id          = 0;
    private int $previous_bc_scale    = 0;

    /**
     * Connects to the test database and selects the shop till, or skips when no database is reachable.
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

        $this->previous_bc_scale = bcscale();
        bcscale(8);

        $this->saved_settings                                       = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['till_layout']               = 'shop';
        config(OSPOS::class)->settings['tax_included']              = '0';
        config(OSPOS::class)->settings['use_destination_based_tax'] = '0';

        $this->location_id = (int) $this->database->table('stock_locations')->select('location_id')->get()->getRow()->location_id;
    }

    /**
     * Removes the test sales and items and restores the settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            foreach (['sales_items_taxes', 'sales_taxes', 'sales_payments', 'sales_items', 'sales'] as $table) {
                if ($this->sale_ids !== []) {
                    $this->database->table($table)->whereIn('sale_id', $this->sale_ids)->delete();
                }
            }

            foreach (['items_taxes', 'item_quantities', 'items'] as $table) {
                if ($this->item_ids !== []) {
                    $this->database->table($table)->whereIn('item_id', $this->item_ids)->delete();
                }
            }

            config(OSPOS::class)->settings = $this->saved_settings;
            bcscale($this->previous_bc_scale);
            (new Sale_lib())->clear_all();
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Repeated scans still join one line, also when another item was scanned in between.
     */
    public function testUneditedScansShareOneLine(): void
    {
        $first  = $this->createItem(10.0);
        $second = $this->createItem(5.0);
        $cart   = $this->scan(new Sale_lib(), [$first, $second, $first]);

        $this->assertSame([$first, $second], array_map('intval', array_column($cart, 'item_id')));
        $this->assertSame([2.0, 1.0], array_map('floatval', array_column($cart, 'quantity')));
    }

    /**
     * Leaves a line with an edited price alone, so every line total equals its own price times its quantity.
     */
    public function testScanAfterPriceEditStartsNewLine(): void
    {
        $item = $this->createItem(10.0);
        $lib  = new Sale_lib();

        $this->scan($lib, [$item]);
        $lib->edit_item('1', '', '', '1', '0', null, '8.00');
        $cart = $this->scan($lib, [$item, $item]);

        $this->assertSame([8.0, 10.0], array_map('floatval', array_column($cart, 'price')));
        $this->assertSame([1.0, 2.0], array_map('floatval', array_column($cart, 'quantity')));
        $this->assertSame([8.0, 20.0], array_map('floatval', array_column($cart, 'discounted_total')));
        $this->assertSame(28.0, (float) $lib->get_total(false));
    }

    /**
     * Leaves a line with an edited discount alone.
     */
    public function testScanAfterDiscountEditStartsNewLine(): void
    {
        $item = $this->createItem(10.0);
        $lib  = new Sale_lib();

        $this->scan($lib, [$item]);
        $lib->edit_item('1', '', '', '1', '10', (string) PERCENT, '10.00');
        $cart = $this->scan($lib, [$item]);

        $this->assertSame([9.0, 10.0], array_map('floatval', array_column($cart, 'discounted_total')));
    }

    /**
     * Reopens a saved sale with one item on two lines without merging them or charging TVA twice on each line.
     */
    #[DataProvider('layoutProvider')]
    public function testSavedSaleKeepsBothLinesAndItsTax(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $item                                         = $this->createItem(10.0);
        $this->database->table('items_taxes')->insert(['item_id' => $item, 'name' => 'TVA', 'percent' => 11]);

        $lib = new Sale_lib();
        $this->scan($lib, [$item]);
        $lib->edit_item('1', '', '', '1', '0', null, '8.00');
        $this->scan($lib, [$item]);

        $cart    = $lib->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $status  = COMPLETED;
        $sale_id = model(Sale::class)->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, 1, '', null, null, null, SALE_TYPE_POS, [], null, $taxes);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        $lib->clear_all();
        $lib->copy_entire_sale($sale_id);
        $reopened       = $lib->get_cart();
        $reopened_taxes = (new Tax_lib())->get_taxes($reopened, $sale_id);

        $this->assertSame([8.0, 10.0], array_map('floatval', array_column($reopened, 'price')));
        $this->assertCount(2, $reopened_taxes[1]);
        $this->assertSame(1.98, array_sum(array_map('floatval', array_column($reopened_taxes[0], 'sale_tax_amount'))));
    }

    /**
     * Reapplies a suspended sale or quote discount when a shop till resumes and adds another line.
     */
    #[DataProvider('resumableSaleTypeProvider')]
    public function testShopResumeReappliesWholeSaleDiscountAfterAddingLine(int $sale_type): void
    {
        config(OSPOS::class)->settings['till_layout'] = 'shop';
        $item                                         = $this->createItem(10.0);
        $lib                                          = new Sale_lib();
        $lib->set_sale_discount('10.00', PERCENT);
        $this->scan($lib, [$item]);

        $cart    = $lib->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $status  = SUSPENDED;
        $sale_id = model(Sale::class)->save_value(
            NEW_ENTRY,
            $status,
            $cart,
            NEW_ENTRY,
            1,
            'Resumable discount fixture',
            null,
            null,
            null,
            $sale_type,
            [],
            null,
            $taxes,
            null,
            null,
            '10.00',
            PERCENT,
        );
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        $lib->clear_all();
        $lib->copy_entire_sale($sale_id);
        $item_id  = (string) $item;
        $discount = '0';
        $this->assertTrue($lib->add_item($item_id, $this->location_id, '1', $discount));

        $cart = array_values($lib->get_cart());
        $this->assertCount(1, $cart);
        $this->assertSame(0, bccomp($cart[0]['quantity'], '2', 8));
        $this->assertSame('2.00', $cart[0]['sale_discount_share']);
        $this->assertSame('2.00', $lib->get_sale_discount_share_total());
        $lib->clear_all();
    }

    /**
     * Provides both suspended POS sales and quotes that can resume on the shop till.
     */
    public static function resumableSaleTypeProvider(): array
    {
        return [
            'suspended sale' => [SALE_TYPE_POS],
            'quote'          => [SALE_TYPE_QUOTE],
        ];
    }

    /**
     * Supplies both till layouts.
     */
    public static function layoutProvider(): array
    {
        return ['shop' => ['shop'], 'restaurant' => ['restaurant']];
    }

    /**
     * Scans items one at a time and returns the cart lines in order.
     */
    private function scan(Sale_lib $lib, array $item_ids): array
    {
        foreach ($item_ids as $item_id) {
            $item_id  = (string) $item_id;
            $discount = '0';
            $this->assertTrue($lib->add_item($item_id, $this->location_id, '1', $discount));
        }

        return array_values($lib->get_cart());
    }

    /**
     * Creates a taxable item without stock.
     */
    private function createItem(float $unit_price): int
    {
        $this->database->table('items')->insert([
            'name'                  => 'Merge fixture',
            'category'              => 'Fixture',
            'item_number'           => 'SM' . bin2hex(random_bytes(5)),
            'description'           => '',
            'cost_price'            => 1,
            'unit_price'            => $unit_price,
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_NO_STOCK,
            'item_type'             => ITEM,
            'taxable'               => 1,
        ]);

        return $this->item_ids[] = (int) $this->database->insertID();
    }
}
