<?php

namespace Tests;

use App\Database\Migrations\Migration_item_boxes;
use App\Database\Migrations\Migration_item_offers;
use App\Libraries\Receiving_lib;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\Reports\Detailed_receivings;
use App\Models\ReportsOverview;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use ReflectionMethod;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212050000_item_offers.php';
require_once APPPATH . 'Database/Migrations/20261228000000_item_boxes.php';

/**
 * Covers receiving cost averages, first deliveries, returns, and invalid rates.
 *
 * @internal
 */
final class ReceivingAverageCostDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database     = null;
    private array $item_ids               = [];
    private array $receiving_ids          = [];
    private bool $had_average_setting     = false;
    private mixed $saved_average_setting  = null;
    private bool $had_rate_setting        = false;
    private mixed $saved_rate_setting     = null;
    private bool $had_vat_cost_setting    = false;
    private mixed $saved_vat_cost_setting = null;
    private int $location_id              = 0;
    private int $administrator_id         = 0;

    /**
     * Connects to the test database and saves the settings that these tests change.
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

        (new Migration_item_offers(Database::forge('tests')))->up();
        (new Migration_item_boxes(Database::forge('tests')))->up();

        $settings                                                           = config(OSPOS::class)->settings;
        $this->had_average_setting                                          = array_key_exists('receiving_calculate_average_price', $settings);
        $this->saved_average_setting                                        = $settings['receiving_calculate_average_price'] ?? null;
        $this->had_rate_setting                                             = array_key_exists('lbp_exchange_rate', $settings);
        $this->saved_rate_setting                                           = $settings['lbp_exchange_rate'] ?? null;
        $this->had_vat_cost_setting                                         = array_key_exists('receiving_cost_includes_vat', $settings);
        $this->saved_vat_cost_setting                                       = $settings['receiving_cost_includes_vat'] ?? null;
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = true;
        config(OSPOS::class)->settings['lbp_exchange_rate']                 = '90000';
        config(OSPOS::class)->settings['receiving_cost_includes_vat']       = false;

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
    }

    /**
     * Removes test items and receipts, then restores the saved application settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();

            foreach ($this->receiving_ids as $receiving_id) {
                $this->database->table('inventory')->where('trans_comment', 'RECV ' . $receiving_id)->delete();
                $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->delete();
                $this->database->table('receivings')->where('receiving_id', $receiving_id)->delete();
            }

            foreach ($this->item_ids as $item_id) {
                $this->database->table('item_offers')->where('item_id', $item_id)->delete();
                $this->database->table('audit_log')->where('record_type', 'item')->where('record_id', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }
        }

        if ($this->had_average_setting) {
            config(OSPOS::class)->settings['receiving_calculate_average_price'] = $this->saved_average_setting;
        } else {
            unset(config(OSPOS::class)->settings['receiving_calculate_average_price']);
        }

        if ($this->had_rate_setting) {
            config(OSPOS::class)->settings['lbp_exchange_rate'] = $this->saved_rate_setting;
        } else {
            unset(config(OSPOS::class)->settings['lbp_exchange_rate']);
        }

        if ($this->had_vat_cost_setting) {
            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $this->saved_vat_cost_setting;
        } else {
            unset(config(OSPOS::class)->settings['receiving_cost_includes_vat']);
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Rounds the case 1 average of exactly 91,500 LL up to 92,000 LL, saved as $1.02.
     *
     * The issue table lists 91,494 LL, the old code's average cut to 4 decimals.
     */
    public function testCase01ExactHalfAverageRoundsUp(): void
    {
        $item_id = $this->createStockItem('1.00', 10);
        $this->completeReceiving($item_id, 2, '1.10');

        $this->assertSame('1.02', $this->savedCost($item_id));
    }

    /**
     * Rounds an average of 91,350 LL down to 91,000 LL, saved as $1.01.
     */
    public function testAverageRoundsDown(): void
    {
        $item_id = $this->createStockItem('1.00', 10);
        $this->completeReceiving($item_id, 2, '1.09');

        $this->assertSame('1.01', $this->savedCost($item_id));
    }

    /**
     * Rounds the case 2 average up to $1.67 at a 90,000 LL exchange rate.
     */
    public function testCase02RoundsUp(): void
    {
        $item_id = $this->createStockItem('1.50', 10);
        $this->completeReceiving($item_id, 5, '2.00');

        $this->assertSame('1.67', $this->savedCost($item_id));
    }

    /**
     * Rounds the case 3 exact half upward to $1.26 at a 90,000 LL exchange rate.
     */
    public function testCase03ExactHalfRoundsUp(): void
    {
        $item_id = $this->createStockItem('1.00', 10);
        $this->completeReceiving($item_id, 10, '1.50');

        $this->assertSame('1.26', $this->savedCost($item_id));
    }

    /**
     * Keeps the case 4 average on its existing 1,000 LL step.
     */
    public function testCase04AlreadyOnStep(): void
    {
        $item_id = $this->createStockItem('1.00', 10);
        $this->completeReceiving($item_id, 10, '2.00');

        $this->assertSame('1.50', $this->savedCost($item_id));
    }

    /**
     * Rounds the case 5 cheap average to $0.09.
     */
    public function testCase05CheapItemRoundsToEightThousandPounds(): void
    {
        $item_id = $this->createStockItem('0.08', 10);
        $this->completeReceiving($item_id, 10, '0.09');

        $this->assertSame('0.09', $this->savedCost($item_id));
    }

    /**
     * Rounds the case 6 cheap average to $0.02.
     */
    public function testCase06CheapItemRoundsToTwoThousandPounds(): void
    {
        $item_id = $this->createStockItem('0.02', 10);
        $this->completeReceiving($item_id, 10, '0.03');

        $this->assertSame('0.02', $this->savedCost($item_id));
    }

    /**
     * Rounds the case 7 supplier return average to $1.50.
     */
    public function testCase07ReturnRoundsToOneHundredThirtyFiveThousandPounds(): void
    {
        $item_id = $this->createStockItem('1.67', 15);
        $this->completeReceiving($item_id, -5, '2.00');

        $this->assertSame('1.50', $this->savedCost($item_id));
    }

    /**
     * Leaves the case 8 cost unchanged when the average setting is off.
     */
    public function testCase08UntickedSettingLeavesCostUnchanged(): void
    {
        $item_id                                                            = $this->createStockItem('1.00', 10);
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        $this->completeReceiving($item_id, 2, '1.10');

        $this->assertSame('1.00', $this->savedCost($item_id));
    }

    /**
     * Leaves the case 9 cost unchanged when the paid price matches the current cost.
     */
    public function testCase09SamePriceLeavesCostUnchanged(): void
    {
        $item_id = $this->createStockItem('1.00', 10);
        $this->completeReceiving($item_id, 10, '1.00');

        $this->assertSame('1.00', $this->savedCost($item_id));
    }

    /**
     * Sets the case 10 cost to the first delivery price without averaging.
     */
    public function testCase10FirstDeliveryUsesPricePaid(): void
    {
        $item_id = $this->createStockItem('0.00', 0);
        $this->completeReceiving($item_id, 10, '1.20');

        $this->assertSame('1.20', $this->savedCost($item_id));
    }

    /**
     * Spreads the amount paid after free units over every received unit, optionally including VAT.
     */
    public function testFreeUnitsSetCostFromPaidAmountWithOptionalVat(): void
    {
        $item_id = $this->createStockItem('0.00', 0);
        $this->completeReceiving($item_id, 12, '10.00', 90_000.0, 2, 11);

        $this->assertSame('8.33', $this->savedCost($item_id));
        $this->assertSame('12.000', $this->savedQuantity($item_id));

        $item_id                                                      = $this->createStockItem('0.00', 0);
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $drawer_before                                                = $this->cashReceivingTotal();
        $receiving_id                                                 = $this->completeReceiving($item_id, 12, '11.10', 90_000.0, 2, 11, 'USD');

        $this->assertSame('9.25', $this->savedCost($item_id));
        $this->assertSame('12.000', $this->savedQuantity($item_id));
        $line = $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $this->assertSame('2.000', $line['free_quantity']);
        $this->assertSame('11.000', $line['vat_rate']);
        $this->assertSame('11.00', $line['vat_amount']);
        $this->assertSame('1', $line['price_includes_vat']);

        $this->database->query('DROP TEMPORARY TABLE IF EXISTS `' . $this->database->prefixTable('receivings_items_temp') . '`');
        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $receiving_id]);
        $report_row = $report->getDataByReceivingId((string) $receiving_id);
        $this->assertSame('USD', $report_row['currency']);
        $this->assertEqualsWithDelta(100, (float) $report_row['subtotal'], 0.000001);
        $this->assertEqualsWithDelta(111, (float) $report_row['total'], 0.000001);
        $this->assertEqualsWithDelta(11, (float) $report_row['vat'], 0.000001);
        $this->assertEqualsWithDelta(111, $this->cashReceivingTotal() - $drawer_before, 0.000001);
    }

    /**
     * Saves a box's paid cost without changing the item's default receiving quantity.
     */
    public function testBoxPriceStockReportAndReturnUseSavedPackPrice(): void
    {
        helper('currency');
        $session_before = $_SESSION ?? [];
        $item_id        = $this->createStockItem('0.00', 0);
        $this->database->table('item_offers')->insert([
            'item_id'  => $item_id, 'box_kind' => 'olba', 'quantity' => 120, 'price' => null,
            'box_cost' => null, 'offer_number' => 'receiving-box-' . bin2hex(random_bytes(4)), 'deleted' => 0,
        ]);
        $item_receiving_quantity = $this->database->table('items')->select('receiving_quantity')->where('item_id', $item_id)->get()->getRow()->receiving_quantity;
        $cart                    = [1 => [
            'item_id'            => $item_id,
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => 3,
            'receiving_quantity' => 120,
            'pack_price'         => 60,
            'pack_unit'          => 'olba',
            'discount'           => 0,
            'discount_type'      => FIXED,
            'price'              => 0.50,
            'total'              => '133.2000000000000000',
            'net'                => '120.0000000000000000',
            'vat'                => '13.20',
            'item_location'      => $this->location_id,
            'free_quantity'      => 1,
            'vat_rate'           => 11,
        ]];
        $lbp_total    = get_receiving_lbp_totals($cart, 90_000, 'USD')['total'];
        $receiving_id = (new Receiving())->save_value(
            $cart,
            null,
            $this->administrator_id,
            'Box pack test',
            'olba-pack-test',
            'Cash',
            NEW_ENTRY,
            $lbp_total,
            90_000,
            'USD',
        );
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;

        $line = $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $this->assertSame('60.00', $line['pack_price']);
        $this->assertSame('olba', $line['pack_unit']);
        $this->assertSame('0.50', $line['item_unit_price']);
        $this->assertSame('13.20', $line['vat_amount']);
        $receiving_audit = $this->database->table('audit_log')->where('record_type', 'receiving')->where('record_id', $receiving_id)->where('action', 'finish')->get()->getRowArray();
        $audit_line      = json_decode((string) $receiving_audit['new_values'], true, 512, JSON_THROW_ON_ERROR)['lines'][0];
        $this->assertSame('60.00', $audit_line['pack_price']);
        $this->assertSame('olba', $audit_line['pack_unit']);
        $this->assertSame($item_receiving_quantity, $this->database->table('items')->select('receiving_quantity')->where('item_id', $item_id)->get()->getRow()->receiving_quantity);
        $this->assertSame('60.00', $this->database->table('item_offers')->select('box_cost')->where('item_id', $item_id)->where('box_kind', 'olba')->get()->getRow()->box_cost);
        $this->assertSame('360.000', $this->savedQuantity($item_id));
        $this->assertSame('360.000', $this->database->table('inventory')->where('trans_comment', 'RECV ' . $receiving_id)->get()->getRow()->trans_inventory);

        $this->database->query('DROP TEMPORARY TABLE IF EXISTS `' . $this->database->prefixTable('receivings_items_temp') . '`');
        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $receiving_id]);
        $this->assertEqualsWithDelta(133.20, (float) $report->getDataByReceivingId((string) $receiving_id)['total'], 0.000001);

        try {
            $library = new Receiving_lib();
            $library->copy_entire_receiving($receiving_id);
            $this->assertEqualsWithDelta(133.20, (float) $library->get_total(), 0.000001);
            $library->set_mode('return');
            $this->assertTrue($library->return_entire_receiving('RECV ' . $receiving_id));
            $this->assertEqualsWithDelta(-133.20, (float) $library->get_total(), 0.000001);
        } finally {
            $_SESSION = $session_before;
        }

        $already_sized_item = $this->createStockItem('0.00', 0);
        $this->database->table('items')->where('item_id', $already_sized_item)->update(['receiving_quantity' => 12]);
        $box_item        = $this->createStockItem('0.00', 0);
        $other_pack_cart = [
            1 => [
                'item_id'       => $already_sized_item, 'line' => 1, 'description' => '', 'serialnumber' => '',
                'quantity'      => 1, 'receiving_quantity' => 120, 'pack_price' => 60, 'pack_unit' => 'olba',
                'discount'      => 0, 'discount_type' => FIXED, 'price' => 0.50, 'total' => '60', 'net' => '60', 'vat' => '0',
                'item_location' => $this->location_id, 'free_quantity' => 0, 'vat_rate' => 0,
            ],
            2 => [
                'item_id'       => $box_item, 'line' => 2, 'description' => '', 'serialnumber' => '',
                'quantity'      => 1, 'receiving_quantity' => 10, 'pack_price' => 5, 'pack_unit' => 'box',
                'discount'      => 0, 'discount_type' => FIXED, 'price' => 0.50, 'total' => '5', 'net' => '5', 'vat' => '0',
                'item_location' => $this->location_id, 'free_quantity' => 0, 'vat_rate' => 0,
            ],
        ];
        $other_id = (new Receiving())->save_value($other_pack_cart, null, $this->administrator_id, 'Pack save rule test', 'pack-save-rule-test', 'Cash', NEW_ENTRY, null, 90_000, 'USD');
        $this->assertGreaterThan(0, $other_id);
        $this->receiving_ids[] = $other_id;
        $this->assertSame('12.000', $this->database->table('items')->select('receiving_quantity')->where('item_id', $already_sized_item)->get()->getRow()->receiving_quantity);
        $this->assertSame('1.000', $this->database->table('items')->select('receiving_quantity')->where('item_id', $box_item)->get()->getRow()->receiving_quantity);
    }

    /**
     * Reverses saved free units, fixed discounts, VAT rates, currency, and pound totals exactly.
     */
    public function testWholeSupplierReturnReversesSavedVatAndPoundTotals(): void
    {
        $item_id = $this->createStockItem('0.00', 0);
        $cart    = [
            1 => [
                'item_id'       => $item_id, 'line' => 1, 'description' => '', 'serialnumber' => '',
                'quantity'      => 12, 'receiving_quantity' => 1, 'discount' => 5, 'discount_type' => FIXED,
                'price'         => 10, 'total' => 105.45, 'net' => 95, 'vat' => 10.45, 'item_location' => $this->location_id,
                'free_quantity' => 2, 'vat_rate' => 11,
            ],
            2 => [
                'item_id'       => $item_id, 'line' => 2, 'description' => '', 'serialnumber' => '',
                'quantity'      => 1, 'receiving_quantity' => 1, 'discount' => 0, 'discount_type' => FIXED,
                'price'         => 20, 'total' => 21, 'net' => 20, 'vat' => 1, 'item_location' => $this->location_id,
                'free_quantity' => 0, 'vat_rate' => 5,
            ],
        ];
        $pound_total  = get_receiving_lbp_totals($cart, 90_000, 'USD')['total'];
        $receiving_id = (new Receiving())->save_value(
            $cart,
            null,
            $this->administrator_id,
            'Whole return VAT test',
            'whole-return-vat-test',
            'Cash',
            NEW_ENTRY,
            $pound_total,
            90_000.0,
            'USD',
        );
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;
        $this->database->table('items')->where('item_id', $item_id)->update(['taxable' => 1]);
        $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'Changed tax', 'percent' => 55]);

        $session_keys  = ['recv_cart', 'recv_currency', 'recv_exchange_rate', 'recv_mode', 'recv_comment', 'recv_reference'];
        $session_state = [];

        foreach ($session_keys as $key) {
            $session_state[$key] = session()->has($key) ? ['present' => true, 'value' => session()->get($key)] : ['present' => false];
        }

        try {
            session()->set('recv_cart', []);
            $library = new Receiving_lib();
            $library->return_entire_receiving('RECV ' . $receiving_id);
            $returned = $library->get_cart();

            $this->assertCount(2, $returned);
            $this->assertSame(-12.0, (float) $returned[1]['quantity']);
            $this->assertSame(-2.0, (float) $returned[1]['free_quantity']);
            $this->assertSame(-5.0, (float) $returned[1]['discount']);
            $this->assertSame(11.0, (float) $returned[1]['vat_rate']);
            $this->assertEqualsWithDelta(-95, (float) $returned[1]['net'], 0.000001);
            $this->assertSame('-10.45', $returned[1]['vat']);
            $this->assertEqualsWithDelta(-105.45, (float) $returned[1]['total'], 0.000001);
            $this->assertSame(5.0, (float) $returned[2]['vat_rate']);
            $this->assertSame('-1.00', $returned[2]['vat']);

            $return_pounds = get_receiving_lbp_totals($returned, 90_000, 'USD')['total'];
            $this->assertSame(-$pound_total, $return_pounds);
            $this->assertSame('USD', $library->get_currency());
        } finally {
            foreach ($session_state as $key => $state) {
                if ($state['present']) {
                    session()->set($key, $state['value']);
                } else {
                    session()->remove($key);
                }
            }
        }
    }

    /**
     * Keeps pack details separate, preserves the old piece rollup, and subtracts per-piece cost for packs.
     */
    public function testDetailedReportSeparatesPackLinesAndUsesTheirPieceCost(): void
    {
        helper('currency');
        config(OSPOS::class)->settings['receiving_calculate_average_price'] = false;
        $item_id                                                            = $this->createStockItem('0.50', 10);
        $line                                                               = fn (int $number, float $quantity, float $receiving_quantity, float $price, ?float $pack_price, ?string $pack_unit): array => [
            'item_id'       => $item_id, 'line' => $number, 'description' => '', 'serialnumber' => '',
            'quantity'      => $quantity, 'receiving_quantity' => $receiving_quantity, 'pack_price' => $pack_price,
            'pack_unit'     => $pack_unit, 'discount' => 0, 'discount_type' => FIXED, 'price' => $price,
            'total'         => '0.00', 'net' => '0.00', 'vat' => '0.00', 'item_location' => $this->location_id,
            'free_quantity' => 0, 'vat_rate' => 0,
        ];
        $cart = [
            1 => $line(1, 1, 120, 0.37, 44, 'olba'),
            2 => $line(2, 1, 1, 0.60, null, null),
            3 => $line(3, 1, 1, 0.60, null, null),
        ];
        $lbp_total    = get_receiving_lbp_totals($cart, 90_000, 'USD')['total'];
        $receiving_id = (new Receiving())->save_value(
            $cart,
            null,
            $this->administrator_id,
            'Pack report detail test',
            'pack-report-detail-test',
            'Cash',
            NEW_ENTRY,
            $lbp_total,
            90_000,
            'USD',
        );
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;

        $this->database->query('DROP TEMPORARY TABLE IF EXISTS `' . $this->database->prefixTable('receivings_items_temp') . '`');
        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $receiving_id]);
        $temp_rows = $this->database->table('receivings_items_temp')->select('line, profit')->orderBy('line')->get()->getResultArray();
        $this->assertSame(-16.0, round((float) $temp_rows[0]['profit'], 2));

        $report_data = $report->getData([
            'start_date'  => date('Y-m-d'), 'end_date' => date('Y-m-d'), 'receiving_type' => 'all',
            'location_id' => 'all', 'definition_ids' => [], 'supplier_id' => 'all',
        ]);
        $this->assertCount(2, $report_data['details'][0]);
        $pack_detail  = null;
        $piece_detail = null;

        foreach ($report_data['details'][0] as $detail) {
            if ((float) $detail['receiving_quantity'] === 120.0) {
                $pack_detail = $detail;
            } else {
                $piece_detail = $detail;
            }
        }
        $this->assertNotNull($pack_detail);
        $this->assertNotNull($piece_detail);
        $this->assertStringContainsString(lang('Receivings.unit_olba'), (string) $pack_detail['name']);
        $this->assertSame(1.0, (float) $pack_detail['quantity_purchased']);
        $this->assertSame(44.0, (float) $pack_detail['total']);
        $this->assertSame(1.0, (float) $piece_detail['quantity_purchased']);
        $this->assertSame(0.6, (float) $piece_detail['total']);
        $this->assertSame(-15.8, round((float) $report->getDataByReceivingId((string) $receiving_id)['profit'], 2));
    }

    /**
     * Reprints an old supplier return with the same total as the report, although its fixed discount was stored positive.
     */
    public function testOldReturnReprintMatchesTheReport(): void
    {
        $item_id      = $this->createStockItem('10.00', 50);
        $receiving_id = $this->completeReceiving($item_id, -12, '10.00');
        $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->update(['discount' => 5, 'discount_type' => FIXED]);
        $this->database->query('DROP TEMPORARY TABLE IF EXISTS `' . $this->database->prefixTable('receivings_items_temp') . '`');
        $report = new Detailed_receivings();
        $report->create(['receiving_id' => $receiving_id]);

        try {
            $library = new Receiving_lib();
            $library->copy_entire_receiving($receiving_id);
            $this->assertSame(-125.0, (float) $library->get_total());
            $this->assertSame(-125.0, (float) $report->getDataByReceivingId((string) $receiving_id)['total']);
        } finally {
            $library->clear_all();
        }
    }

    /**
     * Keeps the wholesale price when a fixed discount is larger than the line.
     */
    public function testDiscountLargerThanTheLineLeavesCostUnchanged(): void
    {
        $item_id = $this->createStockItem('2.00', 0);
        $cart    = [1 => [
            'item_id'       => $item_id, 'line' => 1, 'description' => '', 'serialnumber' => '',
            'quantity'      => 1, 'receiving_quantity' => 1, 'discount' => 5, 'discount_type' => FIXED,
            'price'         => 2, 'item_location' => $this->location_id,
            'free_quantity' => 0, 'vat_rate' => 0,
        ]];
        $this->receiving_ids[] = (new Receiving())->save_value($cart, null, $this->administrator_id, 'Large discount', 'large-discount-test', 'Cash', NEW_ENTRY, null, 90_000.0, 'USD');

        $this->assertSame('2.00', $this->savedCost($item_id));
    }

    /**
     * Updates an edited item's lines without adding the item again, and keeps typed costs, saved lines, and pack sizes.
     */
    public function testEditedItemRefreshesItsLinesOnly(): void
    {
        $edited_id = $this->createStockItem('1.00', 0);
        $other_id  = $this->createStockItem('4.00', 0);
        $make_line = fn (int $line, int $item_id, array $changes = []): array => $changes + [
            'line'                  => $line, 'item_id' => $item_id, 'item_location' => $this->location_id, 'item_number' => '', 'name' => 'Old name',
            'description'           => '', 'serialnumber' => '', 'quantity' => 2, 'price' => '1.00', 'discount' => 0, 'discount_type' => FIXED,
            'receiving_quantity'    => 12, 'receiving_quantity_choices' => [12 => 'x12', 1 => 'x1'], 'free_quantity' => 1, 'vat_rate' => 11,
            'price_manually_edited' => false, 'saved_receiving' => false,
        ];
        $library = new Receiving_lib();
        $this->database->table('items')->where('item_id', $edited_id)->update(['name' => 'New name', 'cost_price' => '3.00', 'receiving_quantity' => 1, 'taxable' => 0]);

        try {
            $library->set_cart([
                1 => $make_line(1, $edited_id),
                2 => $make_line(2, $edited_id, ['price_manually_edited' => true]),
                3 => $make_line(3, $edited_id, ['saved_receiving' => true]),
                4 => $make_line(4, $other_id),
                5 => $make_line(5, $edited_id, [
                    'pack_unit'                  => 'olba',
                    'pack_price'                 => 12.00,
                    'pack_price_manually_edited' => false,
                    'piece_price_before_pack'    => 1.00,
                    'price'                      => 1.00,
                ]),
                6 => $make_line(6, $edited_id, [
                    'pack_unit'                  => 'olba',
                    'pack_price'                 => 18.00,
                    'pack_price_manually_edited' => true,
                    'piece_price_before_pack'    => 1.00,
                    'price'                      => 1.50,
                ]),
            ]);
            $this->assertTrue($library->refresh_item($edited_id));
            $cart = $library->get_cart();

            $this->assertCount(6, $cart);
            $this->assertSame('New name', $cart[1]['name']);
            $this->assertSame(3.0, (float) $cart[1]['price']);
            $this->assertSame(0.0, (float) $cart[1]['vat_rate']);
            $this->assertSame(36.0, (float) $cart[1]['total']);
            $this->assertSame(2, $cart[1]['quantity']);
            $this->assertContains('x12', $cart[1]['receiving_quantity_choices']);
            $this->assertSame(1.0, (float) $cart[2]['price']);
            $this->assertSame(0.0, (float) $cart[2]['vat_rate']);
            $this->assertSame(1.0, (float) $cart[3]['price']);
            $this->assertSame(11.0, (float) $cart[3]['vat_rate']);
            $this->assertSame('Old name', $cart[4]['name']);
            $this->assertSame('olba', $cart[5]['pack_unit']);
            $this->assertSame(12.0, (float) $cart[5]['receiving_quantity']);
            $this->assertSame(36.0, (float) $cart[5]['pack_price']);
            $this->assertSame(3.0, (float) $cart[5]['price']);
            $this->assertSame('olba', $cart[6]['pack_unit']);
            $this->assertSame(12.0, (float) $cart[6]['receiving_quantity']);
            $this->assertSame(18.0, (float) $cart[6]['pack_price']);
            $this->assertSame(1.5, (float) $cart[6]['price']);
            $this->assertFalse($library->refresh_item(999_999_999));
        } finally {
            $library->clear_all();
        }
    }

    /**
     * Shows a stock move without free units or VAT, and restores the item's VAT when the mode changes back.
     */
    public function testStockMoveLinesHaveNoVatOrFreeUnits(): void
    {
        $item_id = $this->createStockItem('10.00', 0);
        $this->database->table('items')->where('item_id', $item_id)->update(['taxable' => 1]);
        $this->database->table('items_taxes')->insert(['item_id' => $item_id, 'name' => 'TVA', 'percent' => 11]);
        $library = new Receiving_lib();

        try {
            $library->clear_all();
            $library->add_item((string) $item_id, 12, $this->location_id);
            $this->assertEqualsWithDelta(133.2, (float) $library->get_total(), 0.000001);
            $library->edit_item(1, '', '', 12, 0, PERCENT, 10, 1, 2);
            $this->assertEqualsWithDelta(111, (float) $library->get_total(), 0.000001);

            $library->set_mode('requisition');
            $library->apply_mode_to_lines();
            $this->assertEqualsWithDelta(120, (float) $library->get_total(), 0.000001);

            $library->set_mode('receive');
            $library->apply_mode_to_lines();
            $this->assertEqualsWithDelta(133.2, (float) $library->get_total(), 0.000001);
        } finally {
            $library->clear_all();
        }
    }

    /**
     * Keeps requisitions out of wholesale cost and receiving free-unit and VAT totals.
     */
    public function testRequisitionLeavesWholesaleCostAlone(): void
    {
        $item_id                                                      = $this->createStockItem('2.00', 5);
        config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
        $cart                                                         = [1 => [
            'item_id'       => $item_id, 'line' => 1, 'description' => '', 'serialnumber' => '',
            'quantity'      => 3, 'receiving_quantity' => 1, 'discount' => 4, 'discount_type' => FIXED,
            'price'         => 10, 'total' => 18, 'net' => 18, 'vat' => 0, 'item_location' => $this->location_id,
            'free_quantity' => 1, 'vat_rate' => 11,
        ]];

        $receiving_id = (new Receiving())->save_value(
            $cart,
            null,
            $this->administrator_id,
            'Requisition test',
            'average-cost-requisition-test',
            null,
            NEW_ENTRY,
            null,
            90_000.0,
            null,
            true,
        );
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;

        $this->assertSame('2.00', $this->savedCost($item_id));
        $this->assertSame('8.000', $this->savedQuantity($item_id));
        $line = $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $this->assertSame('0.000', $line['free_quantity']);
        $this->assertSame('0.000', $line['vat_rate']);
        $this->assertSame('0.00', $line['vat_amount']);
        $receiving = $this->database->table('receivings')->where('receiving_id', $receiving_id)->get()->getRowArray();
        $this->assertNull($receiving['currency']);
    }

    /**
     * Sets the case 11 cost to the paid price when starting stock is negative.
     */
    public function testCase11NegativeStockUsesPricePaid(): void
    {
        $item_id = $this->createStockItem('1.00', -5);
        $this->completeReceiving($item_id, 10, '2.00');

        $this->assertSame('2.00', $this->savedCost($item_id));
    }

    /**
     * Completes the case 12 full supplier return and keeps its cost unchanged.
     */
    public function testCase12FullReturnLeavesCostUnchangedAndCompletes(): void
    {
        $item_id      = $this->createStockItem('1.67', 5);
        $receiving_id = $this->completeReceiving($item_id, -5, '2.00');

        $this->assertGreaterThan(0, $receiving_id);
        $this->assertSame('1.67', $this->savedCost($item_id));
        $this->assertSame('0.000', $this->savedQuantity($item_id));
    }

    /**
     * Completes a delivery that brings negative stock exactly to zero without changing cost.
     */
    public function testDeliveryThatCoversNegativeStockToZeroLeavesCostUnchanged(): void
    {
        $item_id      = $this->createStockItem('1.00', -10);
        $receiving_id = $this->completeReceiving($item_id, 10, '2.00');

        $this->assertGreaterThan(0, $receiving_id);
        $this->assertSame('1.00', $this->savedCost($item_id));
        $this->assertSame('0.000', $this->savedQuantity($item_id));
    }

    /**
     * Leaves the cost unchanged when a supplier return takes total stock below zero.
     */
    public function testReturnBelowZeroLeavesCostUnchanged(): void
    {
        $item_id      = $this->createStockItem('1.00', 2);
        $receiving_id = $this->completeReceiving($item_id, -3, '2.00');

        $this->assertGreaterThan(0, $receiving_id);
        $this->assertSame('1.00', $this->savedCost($item_id));
        $this->assertSame('-1.000', $this->savedQuantity($item_id));
    }

    /**
     * Keeps the unrounded dollar average when the configured exchange rate is missing.
     */
    public function testMissingExchangeRateKeepsDollarAverage(): void
    {
        $item_id = $this->createStockItem('1.00', 10);
        unset(config(OSPOS::class)->settings['lbp_exchange_rate']);
        $this->completeReceiving($item_id, 2, '1.10', null);

        $this->assertSame('1.02', $this->savedCost($item_id));
    }

    /**
     * Keeps the unrounded dollar average when the configured exchange rate is zero.
     */
    public function testZeroExchangeRateKeepsDollarAverage(): void
    {
        $item_id                                            = $this->createStockItem('1.00', 10);
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '0';
        $this->completeReceiving($item_id, 2, '1.10', 0.0);

        $this->assertSame('1.02', $this->savedCost($item_id));
    }

    /**
     * Raises a non-zero negative average to the 1,000 LL minimum.
     */
    public function testNegativeAverageUsesOneThousandPoundMinimum(): void
    {
        $item_id = $this->createStockItem('1.00', 5);
        $this->completeReceiving($item_id, -4, '3.00');

        $this->assertSame('0.01', $this->savedCost($item_id));
    }

    /**
     * Keeps an exact zero average at zero instead of applying the minimum.
     */
    public function testExactZeroAverageRemainsZero(): void
    {
        $item_id = $this->createStockItem('1.00', 5);
        $this->completeReceiving($item_id, -4, '1.25');

        $this->assertSame('0.00', $this->savedCost($item_id));
    }

    /**
     * Rounds an average of exactly 90,500 LL up to 91,000 LL, saved as $1.01.
     */
    public function testExactHalfAverageNotCutBeforeRounding(): void
    {
        $item_id = $this->createStockItem('1.00', 4);
        $this->completeReceiving($item_id, 5, '1.01');

        $this->assertSame('1.01', $this->savedCost($item_id));
    }

    /**
     * Rounds an average of 91,499.5 LL down to 91,000 LL instead of rounding to a whole pound first.
     */
    public function testAverageJustBelowHalfRoundsDown(): void
    {
        $item_id = $this->createStockItem('1.01', 601);
        $this->completeReceiving($item_id, 1199, '1.02');

        $this->assertSame('1.01', $this->savedCost($item_id));
    }

    /**
     * Applies the 1,000 LL minimum to a tiny non-zero average left by a cent-priced return.
     */
    public function testTinyReturnAverageUsesOneThousandPoundMinimum(): void
    {
        $item_id = $this->createStockItem('1.00', 1009);
        $this->completeReceiving($item_id, -999, '1.01');

        $this->assertSame('0.01', $this->savedCost($item_id));
    }

    /**
     * Saves case 1 as $1.02 when 91,000 LL is converted at the 89,500 rate.
     */
    public function testCase01At89500ExchangeRate(): void
    {
        $item_id                                            = $this->createStockItem('1.00', 10);
        config(OSPOS::class)->settings['lbp_exchange_rate'] = '89500';
        $this->completeReceiving($item_id, 2, '1.10', 89_500.0);

        $this->assertSame('1.02', $this->savedCost($item_id));
    }

    /**
     * Creates one item with the requested starting cost and quantity.
     */
    private function createStockItem(string $cost_price, float $quantity): int
    {
        $item_data = [
            'name'                  => 'Average cost test ' . bin2hex(random_bytes(3)),
            'category'              => 'Average cost test',
            'supplier_id'           => null,
            'item_number'           => 'average-cost-' . bin2hex(random_bytes(4)),
            'description'           => 'Average cost test item',
            'cost_price'            => $cost_price,
            'unit_price'            => '0.00',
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
        $item = new Item();
        if (! $item->save_value($item_data)) {
            throw new RuntimeException('Unable to create an average cost test item.');
        }

        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;
        $quantity_data    = ['quantity' => $quantity, 'item_id' => $item_id, 'location_id' => $this->location_id];
        if (! (new Item_quantity())->save_value($quantity_data, $item_id, $this->location_id)) {
            throw new RuntimeException('Unable to create an average cost test stock row.');
        }

        return $item_id;
    }

    /**
     * Saves one receipt or supplier return and records its new database id for cleanup.
     */
    private function completeReceiving(int $item_id, float $quantity, string $price, ?float $rate = 90_000.0, float $free_quantity = 0, float $vat_rate = 0, ?string $currency = null): int
    {
        $priceIncludesVat = ! empty(config(OSPOS::class)->settings['receiving_cost_includes_vat'] ?? false);
        $gross            = ($quantity - $free_quantity) * (float) $price;
        if ($priceIncludesVat) {
            $line_total = $gross;
            $vat        = round($line_total * $vat_rate / (100 + $vat_rate), 2, PHP_ROUND_HALF_UP);
            $net        = $line_total - $vat;
        } else {
            $net        = $gross;
            $vat        = round($net * $vat_rate / 100, 2, PHP_ROUND_HALF_UP);
            $line_total = $net + $vat;
        }
        $line_total = number_format($line_total, 2, '.', '');
        $cart       = [1 => [
            'item_id'            => $item_id,
            'line'               => 1,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => $quantity,
            'receiving_quantity' => 1,
            'discount'           => '0.00',
            'discount_type'      => PERCENT,
            'price'              => $price,
            'total'              => $line_total,
            'net'                => number_format($net, 2, '.', ''),
            'vat'                => number_format($vat, 2, '.', ''),
            'item_location'      => $this->location_id,
            'free_quantity'      => $free_quantity,
            'vat_rate'           => $vat_rate,
            'price_includes_vat' => $priceIncludesVat,
        ]];

        $lbp_total = $currency === null ? null : get_receiving_lbp_totals($cart, $rate ?? 0, $currency)['total'];

        $receiving_id = (new Receiving())->save_value(
            $cart,
            null,
            $this->administrator_id,
            'Average cost test',
            'average-cost-test',
            'Cash',
            NEW_ENTRY,
            $lbp_total,
            $rate,
            $currency,
        );
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;

        return $receiving_id;
    }

    /**
     * Returns the cash receiving total used by the drawer for the test date range.
     */
    private function cashReceivingTotal(): float
    {
        $overview = new ReportsOverview();
        $method   = new ReflectionMethod(ReportsOverview::class, 'getDrawerFigures');
        $method->setAccessible(true);

        return $method->invoke($overview, new DateTimeImmutable('2026-01-01 00:00:00'), new DateTimeImmutable('2027-01-01 00:00:00'))['receivings']['total'];
    }

    /**
     * Returns the saved two-decimal item cost.
     */
    private function savedCost(int $item_id): string
    {
        return (string) $this->database->table('items')
            ->select('cost_price')
            ->where('item_id', $item_id)
            ->get()
            ->getRow()
            ->cost_price;
    }

    /**
     * Returns the saved stock quantity for the test item's location.
     */
    private function savedQuantity(int $item_id): string
    {
        return (string) $this->database->table('item_quantities')
            ->select('quantity')
            ->where('item_id', $item_id)
            ->where('location_id', $this->location_id)
            ->get()
            ->getRow()
            ->quantity;
    }
}
