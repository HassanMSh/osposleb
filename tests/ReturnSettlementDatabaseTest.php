<?php

namespace Tests;

use App\Database\Migrations\Migration_return_link;
use App\Libraries\Return_settlement;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_box;
use App\Models\Item_taxes;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212045000_return_link.php';

/**
 * Checks saved receipt return amounts, historical cost, and concurrent return protection.
 *
 * @internal
 */
final class ReturnSettlementDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $sale_ids           = [];
    private int $location_id          = 0;
    private int $employee_id          = 0;
    private array $saved_settings     = [];
    private array $saved_markers      = [];
    private mixed $saved_person_id    = null;
    private int $saved_bcscale        = 0;

    /**
     * Opens the clean test database and sets deterministic return currency and stock settings.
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

        $this->migration()->up();
        $this->saved_markers = $this->database->table('app_config')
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
            throw new RuntimeException('Return settlement tests need an active location and administrator.');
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
            'tax_included'              => false,
            'use_destination_based_tax' => false,
            'barcode_generate_if_empty' => '0',
        ]);
        $this->saved_person_id = session()->get('person_id');
        session()->set('person_id', $this->employee_id);
        $this->saved_bcscale = bcscale();
        bcscale(8);
    }

    /**
     * Removes fixture rows and restores the shared settings and return-link migration markers.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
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

            foreach ($this->item_ids as $item_id) {
                $this->database->table('inventory')->where('trans_items', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('item_offers')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }

            foreach (['return_link_sale_id_at_update', 'return_link_sale_time_at_update'] as $key) {
                $saved = null;

                foreach ($this->saved_markers as $marker) {
                    if ($marker['key'] === $key) {
                        $saved = $marker;
                        break;
                    }
                }
                if ($saved === null) {
                    $this->database->table('app_config')->where('key', $key)->delete();
                } else {
                    $this->database->table('app_config')->where('key', $key)->update(['value' => $saved['value']]);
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
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Saves three one-piece returns as 230,000, 230,000, and the exact 227,000 LL remainder in both till layouts.
     */
    public function testThreePartRefundAndReceiptVersusLooseCostsInBothLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $item_id                                      = $this->createItem('50', '2.83', '1.20');
            $sale_id                                      = $this->createSale($item_id, '3.000', '2.83', '10.00', PERCENT, 687000, 90000.0);
            $this->database->table('items')->where('item_id', $item_id)->update(['cost_price' => '3.00']);

            $saved_amounts = [];
            $saved_lbp     = [];

            for ($part = 0; $part < 3; $part++) {
                $library    = $this->returnOneItem($sale_id);
                $cart       = $library->get_cart();
                $taxes      = (new Tax_lib())->get_taxes($cart);
                $lbp_totals = get_lbp_cart_totals($cart, $taxes[1], '90000');
                $return_id  = $this->saveReturn($library, $cart, $taxes, $lbp_totals, true);
                $saved      = $this->database->table('sales_items')->where('sale_id', $return_id)->get()->getRowArray();
                $this->assertNotNull($saved);
                $this->assertSame('1.20', bcadd((string) $saved['item_cost_price'], '0', 2));
                $saved_amounts[] = (string) $this->database->query(
                    'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
                    [$return_id],
                )->getRow()->line_amount;
                $saved_lbp[] = $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total;

                // The restaurant till keeps its own pound calculation.
                if ($layout === 'shop') {
                    $this->assertSame([-230000, -230000, -227000][$part], (int) $saved_lbp[$part]);
                }
            }

            $this->assertSame(['-2.55', '-2.55', '-2.54'], array_map(static fn (string $amount): string => bcadd($amount, '0', 2), $saved_amounts));
            $saved_total = array_reduce($saved_amounts, static fn (string $total, string $amount): string => bcadd($total, $amount, 2), '0.00');
            $this->assertSame('-7.64', $saved_total);
            $this->assertSame(-3, (int) array_sum(array_column($this->database->table('sales_items')->whereIn('sale_id', array_slice($this->sale_ids, -3))->get()->getResultArray(), 'quantity_purchased')));

            foreach ([false, true] as $cost_includes_vat) {
                config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $cost_includes_vat;
                $cost_total                                                   = '0.00';
                $profit_total                                                 = '0.00';

                foreach (array_slice($this->sale_ids, -4) as $report_sale_id) {
                    $this->dropReportTables();
                    (new Sale())->create_temp_table(['sale_id' => $report_sale_id]);
                    $report_row   = $this->database->table('sales_items_temp')->where('sale_id', $report_sale_id)->get()->getRowArray();
                    $cost_total   = bcadd($cost_total, (string) $report_row['cost'], 2);
                    $profit_total = bcadd($profit_total, (string) $report_row['profit'], 2);
                }
                $this->assertSame('0.00', $cost_total);
                $this->assertSame('0.00', $profit_total);
            }

            $filters = [
                'start_date'        => date('Y-m-d'),
                'end_date'          => date('Y-m-d'),
                'sale_type'         => 'all',
                'location_id'       => 'all',
                'is_valid_receipt'  => true,
                'selected_customer' => false,
                'only_invoices'     => false,
                'only_cash'         => false,
                'only_due'          => false,
                'only_check'        => false,
                'only_creditcard'   => false,
            ];

            foreach ([false, true] as $cost_includes_vat) {
                config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $cost_includes_vat;
                $search_cost                                                  = '0.00';
                $search_profit                                                = '0.00';

                foreach (array_slice($this->sale_ids, -4) as $report_sale_id) {
                    $this->dropReportTables();
                    $row           = (new Sale())->search('POS ' . $report_sale_id, $filters)->getRow();
                    $search_cost   = bcadd($search_cost, (string) $row->cost, 2);
                    $search_profit = bcadd($search_profit, (string) $row->profit, 2);
                }
                $this->assertSame('0.00', $search_cost);
                $this->assertSame('0.00', $search_profit);
            }
        }

        $loose_item = $this->createItem('20', '2.83', '1.20');
        $this->database->table('items')->where('item_id', $loose_item)->update(['cost_price' => '3.00']);
        $loose = new Sale_lib();
        $loose->clear_all();
        $loose->set_mode('return');
        $loose->set_sale_type(SALE_TYPE_RETURN);
        $loose_item_number = (string) $loose_item;
        $discount          = '0.00';
        $this->assertTrue($loose->add_item($loose_item_number, $this->location_id, '-1.000', $discount, PERCENT));
        $loose_cart  = $loose->get_cart();
        $loose_taxes = (new Tax_lib())->get_taxes($loose_cart);
        $loose_lbp   = get_lbp_cart_totals($loose_cart, $loose_taxes[1], '90000');
        $loose_id    = $this->saveReturn($loose, $loose_cart, $loose_taxes, $loose_lbp, false);
        $loose_row   = $this->database->table('sales_items')->where('sale_id', $loose_id)->get()->getRowArray();
        $this->assertNull($loose_row['return_sale_id']);
        $this->assertSame('3.00', bcadd((string) $loose_row['item_cost_price'], '0', 2));
    }

    /**
     * Returns a 0.60 percent sale discount on a two-piece line as 89,000 then 90,000 LL.
     */
    public function testPercentSaleDiscountLeavesTheFinalThousandLbpRemainder(): void
    {
        $item_id       = $this->createItem('20', '1.00', '0.40');
        $sale_id       = $this->createSale($item_id, '2.000', '1.00', '0.00', PERCENT, 179000, 90000.0, '0.60', PERCENT, '0.01');
        $saved_lbp     = [];
        $saved_amounts = [];

        for ($part = 0; $part < 2; $part++) {
            $library         = $this->returnOneItem($sale_id);
            $cart            = $library->get_cart();
            $taxes           = (new Tax_lib())->get_taxes($cart);
            $lbp             = get_lbp_cart_totals($cart, $taxes[1], '90000');
            $return_id       = $this->saveReturn($library, $cart, $taxes, $lbp, true);
            $saved_lbp[]     = (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total;
            $saved_amounts[] = (string) $this->database->query(
                'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
                [$return_id],
            )->getRow()->line_amount;
        }

        $this->assertSame([-89000, -90000], $saved_lbp);
        $this->assertSame('-1.99', array_reduce($saved_amounts, static fn (string $total, string $amount): string => bcadd($total, $amount, 2), '0.00'));
    }

    /**
     * Returns the full receipt in one cart and saves the exact dollars and LL that the source sale recorded.
     */
    public function testWholeReceiptReturnMatchesTheSavedPaidTotals(): void
    {
        $item_id       = $this->createItem('20', '2.83', '1.20');
        $source_id     = $this->createSale($item_id, '3.000', '2.83', '10.00', PERCENT, 687000, 90000.0);
        $source_amount = (string) $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
            [$source_id],
        )->getRow()->line_amount;
        $library = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);
        $this->assertTrue($library->return_entire_sale('POS ' . $source_id));
        $cart          = $library->get_cart();
        $taxes         = (new Tax_lib())->get_taxes($cart);
        $lbp           = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $return_id     = $this->saveReturn($library, $cart, $taxes, $lbp, true);
        $return_amount = (string) $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
            [$return_id],
        )->getRow()->line_amount;

        $this->assertSame('0.00', bcadd($source_amount, $return_amount, 2));
        $source_lbp = (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $source_id)->get()->getRow()->lbp_total;
        $return_lbp = (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total;
        $this->assertSame(0, $source_lbp + $return_lbp);
        $this->assertSame(-687000, $return_lbp);
    }

    /**
     * Saves included TVA at scale four, returns old and new receipts, and settles a two-line receipt in both till layouts.
     */
    public function testIncludedVatReceiptsAndReturnsSettleSavedDollarsAndLbp(): void
    {
        $previousScale = bcscale();
        bcscale(4);
        config(OSPOS::class)->settings['tax_included'] = true;

        try {
            foreach (['shop', 'restaurant'] as $layout) {
                config(OSPOS::class)->settings['till_layout'] = $layout;
                $item_id                                      = $this->createTaxedItem('11.0000', '50.00');
                $sale                                         = $this->saveIncludedSale([$item_id]);
                $saved_tax                                    = $this->database->table('sales_taxes')->where('sale_id', $sale['sale_id'])->get()->getRowArray();
                $saved_line_tax                               = $this->database->table('sales_items_taxes')->where('sale_id', $sale['sale_id'])->get()->getRowArray();

                $this->assertSame('50.00', $sale['total'], $layout . ' sale total');
                $this->assertSame(4_500_000, $sale['lbp_total'], $layout . ' LL total at 90,000 LL/USD');
                $this->assertSame('4.9500', (string) $saved_tax['sale_tax_amount'], $layout . ' saved receipt TVA');
                $this->assertSame('4.9549', (string) $saved_line_tax['item_tax_amount'], $layout . ' saved line TVA');
            }

            config(OSPOS::class)->settings['till_layout'] = 'shop';
            $old_item_id                                  = $this->createTaxedItem('11.0000', '50.00');
            $old_sale                                     = $this->saveIncludedSale([$old_item_id]);
            $this->database->table('sales_taxes')->where('sale_id', $old_sale['sale_id'])->update(['sale_tax_amount' => '4.96']);
            $old_return       = $this->returnSpecificLine($old_sale['sale_id'], 1, '-1.000');
            $old_return_cart  = $old_return->get_cart();
            $old_return_taxes = (new Tax_lib())->get_taxes($old_return_cart);
            $old_return_id    = $this->saveReturn($old_return, $old_return_cart, $old_return_taxes, get_lbp_cart_totals($old_return_cart, $old_return_taxes[1], '90000'), true);

            $this->assertSame(-4.96, (float) $this->database->table('sales_taxes')->where('sale_id', $old_return_id)->get()->getRow()->sale_tax_amount);
            $this->assertSame('0.00', $this->savedSaleTotal($old_sale['sale_id'], $old_return_id));
            $this->assertSame(0.0, (float) $this->database->table('sales_taxes')->selectSum('sale_tax_amount', 'total')->whereIn('sale_id', [$old_sale['sale_id'], $old_return_id])->get()->getRow()->total);

            $new_item_id      = $this->createTaxedItem('11.0000', '50.00');
            $new_sale         = $this->saveIncludedSale([$new_item_id]);
            $new_return       = $this->returnSpecificLine($new_sale['sale_id'], 1, '-1.000');
            $new_return_cart  = $new_return->get_cart();
            $new_return_taxes = (new Tax_lib())->get_taxes($new_return_cart);
            $new_return_id    = $this->saveReturn($new_return, $new_return_cart, $new_return_taxes, get_lbp_cart_totals($new_return_cart, $new_return_taxes[1], '90000'), true);

            $this->assertSame(-4.95, (float) $this->database->table('sales_taxes')->where('sale_id', $new_return_id)->get()->getRow()->sale_tax_amount);
            $this->assertSame('0.00', $this->savedSaleTotal($new_sale['sale_id'], $new_return_id));
            $this->assertSame(0.0, (float) $this->database->table('sales_taxes')->selectSum('sale_tax_amount', 'total')->whereIn('sale_id', [$new_sale['sale_id'], $new_return_id])->get()->getRow()->total);

            $first_item_id  = $this->createTaxedItem('11.0000', '50.00');
            $second_item_id = $this->createTaxedItem('11.0000', '50.00');
            $two_line_sale  = $this->saveIncludedSale([$first_item_id, $second_item_id]);
            $this->assertSame('9.9100', (string) $this->database->table('sales_taxes')->where('sale_id', $two_line_sale['sale_id'])->get()->getRow()->sale_tax_amount);
            $two_line_returns = [];

            foreach ([1, 2] as $line) {
                $return             = $this->returnSpecificLine($two_line_sale['sale_id'], $line, '-1.000');
                $return_cart        = $return->get_cart();
                $return_taxes       = (new Tax_lib())->get_taxes($return_cart);
                $two_line_returns[] = $this->saveReturn($return, $return_cart, $return_taxes, get_lbp_cart_totals($return_cart, $return_taxes[1], '90000'), true);
            }

            $this->assertSame('0.00', $this->savedSaleTotal($two_line_sale['sale_id'], ...$two_line_returns));
            $this->assertSame(0.0, (float) $this->database->table('sales_taxes')->selectSum('sale_tax_amount', 'total')->whereIn('sale_id', [$two_line_sale['sale_id'], ...$two_line_returns])->get()->getRow()->total);
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Saves $1.20 of included TVA on 4.033 kg at $2.99, because 12.05867 x 11 / 111 is 1.195003, and the customer pays $12.06.
     */
    public function testIncludedVatOfAWeighedLineUsesItsFullAmount(): void
    {
        $previousScale = bcscale();
        bcscale(4);
        config(OSPOS::class)->settings['tax_included'] = true;

        try {
            $sale   = $this->saveIncludedSale([$this->createTaxedItem('11.0000', '2.99')], ['4.033']);
            $return = $this->returnSpecificLine($sale['sale_id'], 1, '-4.033');
            $cart   = $return->get_cart();
            $taxes  = (new Tax_lib())->get_taxes($cart);

            $this->assertSame('12.06', $sale['total']);
            $this->assertSame('1.2000', (string) $this->database->table('sales_taxes')->where('sale_id', $sale['sale_id'])->get()->getRow()->sale_tax_amount);
            $this->assertSame(-1.20, (float) array_values($taxes[0])[0]['sale_tax_amount']);

            $first      = $this->returnSpecificLine($sale['sale_id'], 1, '-2.000');
            $first_cart = $first->get_cart();
            $first_tax  = (new Tax_lib())->get_taxes($first_cart);
            $this->assertSame(-0.59, (float) array_values($first_tax[0])[0]['sale_tax_amount'], '5.98 x 11 / 111 is 0.5926');
            $this->saveReturn($first, $first_cart, $first_tax, get_lbp_cart_totals($first_cart, $first_tax[1], '90000'), true);
            $last      = $this->returnSpecificLine($sale['sale_id'], 1, '-2.033');
            $last_cart = $last->get_cart();
            $this->assertSame(-0.61, (float) array_values((new Tax_lib())->get_taxes($last_cart)[0])[0]['sale_tax_amount'], 'The last part gives back the rest of 1.20');
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Gives a free item sold with a $50.00 item no TVA in the reports, and returns $4.95 for the $50.00 item in any order.
     */
    public function testFreeLineGetsNoVatFromTheRoundingOfAnotherLine(): void
    {
        $previousScale = bcscale();
        bcscale(4);
        config(OSPOS::class)->settings['tax_included'] = true;

        try {
            foreach ([[1, 2], [2, 1]] as $return_order) {
                $sale        = $this->saveIncludedSale([$this->createTaxedItem('11.0000', '50.00'), $this->createTaxedItem('11.0000', '0.00')]);
                $allocations = array_column((new Sale())->get_saved_tax_allocations($sale['sale_id']), 'tax_amount', 'line');
                $this->assertSame(4.95, (float) $allocations[1]);
                $this->assertSame(0.0, (float) $allocations[2]);

                foreach ($return_order as $line) {
                    $return    = $this->returnSpecificLine($sale['sale_id'], $line, '-1.000');
                    $cart      = $return->get_cart();
                    $taxes     = (new Tax_lib())->get_taxes($cart);
                    $return_id = $this->saveReturn($return, $cart, $taxes, get_lbp_cart_totals($cart, $taxes[1], '90000'), true);
                    $saved     = $this->database->table('sales_taxes')->selectSum('sale_tax_amount', 'total')->where('sale_id', $return_id)->get()->getRow();
                    $this->assertSame($line === 1 ? -4.95 : 0.0, (float) $saved->total);
                }
            }
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Saves $4.95 of included TVA on a $50.00 offer and on a $50.00 box, and returns the box for exactly what its receipt saved.
     */
    public function testIncludedVatOfferAndBoxKeepSavedReceiptAmounts(): void
    {
        $previousScale = bcscale();
        bcscale(4);
        config(OSPOS::class)->settings['tax_included'] = true;

        try {
            foreach ([null, 'olba'] as $box_kind) {
                $item_id = $this->createTaxedItem('11.0000', '10.00');
                $this->database->table('item_offers')->insert([
                    'item_id'      => $item_id,
                    'quantity'     => '6.000',
                    'price'        => '50.00',
                    'offer_number' => 'included-vat-' . bin2hex(random_bytes(4)),
                    'box_kind'     => $box_kind,
                    'deleted'      => 0,
                ]);
                $offer_id = (int) $this->database->insertID();
                $library  = new Sale_lib();
                $library->clear_all();
                $library->set_mode('sale');
                $library->set_sale_type(SALE_TYPE_POS);
                $external_item_id = (string) $item_id;
                $discount         = '0.00';
                $this->assertTrue($library->add_item(
                    $external_item_id,
                    $this->location_id,
                    '6.000',
                    $discount,
                    PERCENT,
                    offer: [
                        'offer_id'       => $offer_id,
                        'offer_quantity' => '6.000',
                        'offer_price'    => '50.00',
                        'offer_discount' => '10.00',
                        'box_kind'       => $box_kind,
                    ],
                ));

                $cart  = $library->get_cart();
                $taxes = (new Tax_lib())->get_taxes($cart);
                $lbp   = get_lbp_cart_totals($cart, $taxes[1], '90000');
                $this->assertSame(0, bccomp('50.00', (string) $library->get_totals($taxes[0])['total'], 4));
                $status  = (string) COMPLETED;
                $sale_id = (new Sale())->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, $this->employee_id, 'Included TVA offer', null, null, null, SALE_TYPE_POS, [], null, $taxes, (int) $lbp['total'], 90000.0);
                $this->assertGreaterThan(0, $sale_id);
                $this->sale_ids[] = $sale_id;
                $this->assertSame('4.9500', (string) $this->database->table('sales_taxes')->where('sale_id', $sale_id)->get()->getRow()->sale_tax_amount);

                if ($box_kind === null) {
                    continue;
                }

                $return       = $this->returnSpecificLine($sale_id, 1, '-6.000');
                $return_cart  = $return->get_cart();
                $return_taxes = (new Tax_lib())->get_taxes($return_cart);
                $return_lbp   = get_lbp_cart_totals($return_cart, $return_taxes[1], '90000');
                $return_id    = $this->saveReturn($return, $return_cart, $return_taxes, $return_lbp, true);

                $this->assertSame(-4.95, (float) $this->database->table('sales_taxes')->where('sale_id', $return_id)->get()->getRow()->sale_tax_amount);
                $this->assertSame('0.00', $this->savedSaleTotal($sale_id, $return_id));
            }
        } finally {
            bcscale($previousScale);
        }
    }

    /**
     * Returns two fixed-discount lines in reverse order and gives the last line the receipt's exact remaining LL.
     */
    public function testFixedSaleDiscountSettlesMultipleLinesInMixedOrder(): void
    {
        $first_item  = $this->createItem('20', '1.00', '0.40');
        $second_item = $this->createItem('20', '2.00', '0.80');
        $items       = [
            $this->saleLine($first_item, 1, '1.000', '1.00', '0.00', PERCENT, '0.40', '0.01'),
            $this->saleLine($second_item, 2, '1.000', '2.00', '0.00', PERCENT, '0.80', '0.09'),
        ];
        $source_id = $this->createSaleWithLines($items, 261000, 90000.0, '9000.00', FIXED);

        $returned_lbp     = [];
        $returned_amounts = [];
        $return_ids       = [];

        foreach ([2, 1] as $source_line) {
            $library            = $this->returnSpecificLine($source_id, $source_line, '-1.000');
            $cart               = $library->get_cart();
            $taxes              = (new Tax_lib())->get_taxes($cart);
            $lbp                = get_lbp_cart_totals($cart, $taxes[1], '90000');
            $return_id          = $this->saveReturn($library, $cart, $taxes, $lbp, true);
            $return_ids[]       = $return_id;
            $returned_lbp[]     = (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total;
            $returned_amounts[] = (string) $this->database->query(
                'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
                [$return_id],
            )->getRow()->line_amount;
        }

        $this->assertSame([-172000, -89000], $returned_lbp);
        $this->assertSame('-2.90', array_reduce($returned_amounts, static fn (string $total, string $amount): string => bcadd($total, $amount, 2), '0.00'));
        $this->assertSame(-261000, array_sum($returned_lbp));

        $reprint = new Sale_lib();
        $reprint->copy_entire_sale($return_ids[0]);
        $reprinted_cart  = $reprint->get_cart();
        $reprinted_taxes = (new Tax_lib())->get_taxes($reprinted_cart);
        $reprinted_lbp   = get_lbp_cart_totals($reprinted_cart, $reprinted_taxes[1], '90000');
        $this->assertSame(-180000, array_sum(array_column($reprinted_lbp['lines'], 'line_total_lbp')));
        $this->assertSame(-8000, $reprinted_lbp['sale_discount_reduction_lbp']);
        $this->assertSame(-172000, $reprinted_lbp['total']);
    }

    /**
     * Saves percent and fixed line discounts in parts and confirms their stored net and LBP totals cancel the source rows.
     */
    public function testPercentAndFixedLineDiscountsSettleFromSavedRows(): void
    {
        foreach ([[PERCENT, '10.00', '7.64'], [FIXED, '0.28', '7.65']] as [$discount_type, $discount, $expected_net]) {
            $item_id          = $this->createItem('20', '2.83', '1.20');
            $source_id        = $this->createSale($item_id, '3.000', '2.83', $discount, $discount_type, 690000, 90000.0);
            $returned_amounts = [];
            $returned_lbp     = [];

            for ($part = 0; $part < 3; $part++) {
                $library            = $this->returnSpecificLine($source_id, 1, '-1.000');
                $cart               = $library->get_cart();
                $taxes              = (new Tax_lib())->get_taxes($cart);
                $lbp                = get_lbp_cart_totals($cart, $taxes[1], '90000');
                $return_id          = $this->saveReturn($library, $cart, $taxes, $lbp, true);
                $returned_amounts[] = (string) $this->database->query(
                    'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
                    [$return_id],
                )->getRow()->line_amount;
                $returned_lbp[] = (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total;
            }

            $source_amount = (string) $this->database->query(
                'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
                [$source_id],
            )->getRow()->line_amount;
            $this->assertSame($expected_net, bcadd($source_amount, '0', 2));
            $this->assertSame('0.00', array_reduce($returned_amounts, static fn (string $total, string $amount): string => bcadd($total, $amount, 2), $source_amount));
            $this->assertSame(0, 690000 + array_sum($returned_lbp));
        }
    }

    /**
     * Returns a saved box in whole-box parts and leaves the 1,000 LL paid for the offer line, which cannot be returned.
     */
    public function testSavedBoxReturnsInPartsAndReceiptOffersStayExcluded(): void
    {
        $normal_item = $this->createItem('20', '1.00', '0.40');
        $box_item    = $this->createItem('20', '2.83', '1.20');
        $offer_item  = $this->createItem('20', '0.01', '0.01');
        $box         = new Item_box();
        $this->assertNull($box->save_for_item($box_item, [[
            'box_kind'     => 'olba',
            'quantity'     => '2',
            'box_cost'     => '1.00',
            'price'        => '180000',
            'offer_number' => 'return-settlement-box-' . bin2hex(random_bytes(4)),
        ]], 90000));
        $box_row      = $box->get_for_item($box_item)[0];
        $offer_number = 'return-settlement-offer-' . bin2hex(random_bytes(4));
        $this->database->table('item_offers')->insert([
            'item_id'      => $offer_item,
            'quantity'     => '1.000',
            'price'        => '0.01',
            'offer_number' => $offer_number,
            'deleted'      => 0,
        ]);
        $offer_id = (int) $this->database->insertID();
        $items    = [
            $this->saleLine($normal_item, 1, '1.000', '1.00', '0.00', PERCENT, '0.40'),
            $this->saleLine($box_item, 2, '4.000', '2.83', '0.00', PERCENT, '1.20') + [
                'offer_id'       => (int) $box_row['offer_id'],
                'offer_quantity' => '2.000',
                'offer_discount' => '7.32',
                'box_kind'       => 'olba',
            ],
            $this->saleLine($offer_item, 3, '1.000', '0.01', '0.00', PERCENT, '0.01') + [
                'offer_id'       => $offer_id,
                'offer_quantity' => '1.000',
                'offer_discount' => '0.00',
            ],
        ];
        $source_id = $this->createSaleWithLines($items, 451000, 90000.0);
        $library   = $this->returnSpecificLine($source_id, 2, '-2.000');
        $cart      = $library->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame(2, (int) $cart[array_key_first($cart)]['return_line']);
        $taxes     = (new Tax_lib())->get_taxes($cart);
        $lbp       = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $return_id = $this->saveReturn($library, $cart, $taxes, $lbp, true);
        $saved     = $this->database->table('sales_items')->where('sale_id', $return_id)->get()->getRowArray();

        $this->assertSame(2, (int) $saved['return_line']);
        $this->assertSame('olba', $saved['box_kind']);
        $this->assertSame('-2.00', bcadd((string) $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
            [$return_id],
        )->getRow()->line_amount, '0', 2));
        $this->assertSame(-180000, (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total);
        $this->assertSame(0, $this->database->table('sales_items')->where('sale_id', $return_id)->where('return_line', 3)->countAllResults());

        $second_box_return = $this->returnSpecificLine($source_id, 2, '-2.000');
        $second_box_cart   = $second_box_return->get_cart();
        $second_box_taxes  = (new Tax_lib())->get_taxes($second_box_cart);
        $second_box_lbp    = get_lbp_cart_totals($second_box_cart, $second_box_taxes[1], '90000');
        $second_box_id     = $this->saveReturn($second_box_return, $second_box_cart, $second_box_taxes, $second_box_lbp, true);
        $this->assertSame(-180000, (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $second_box_id)->get()->getRow()->lbp_total);

        $normal_return = $this->returnSpecificLine($source_id, 1, '-1.000');
        $normal_cart   = $normal_return->get_cart();
        $normal_taxes  = (new Tax_lib())->get_taxes($normal_cart);
        $normal_lbp    = get_lbp_cart_totals($normal_cart, $normal_taxes[1], '90000');
        $this->saveReturn($normal_return, $normal_cart, $normal_taxes, $normal_lbp, true);
        $return_totals = $this->database->table('sales')->selectSum('lbp_total', 'total')->whereIn('sale_id', array_slice($this->sale_ids, -3))->get()->getRow();
        $this->assertSame(-450000, (int) $return_totals->total);
    }

    /**
     * Returns a 1.355 weighed line in separate quantities and keeps the combined saved net and LL within the paid total.
     */
    public function testWeighedLinePartsSettleTheSavedRemainder(): void
    {
        $item_id    = $this->createItem('20', '2.83', '1.20');
        $source_id  = $this->createSale($item_id, '1.355', '2.83', '10.00', PERCENT, 345000, 90000.0);
        $return_ids = [];

        foreach (['-0.355', '-1.000'] as $quantity) {
            $library      = $this->returnSpecificLine($source_id, 1, $quantity);
            $cart         = $library->get_cart();
            $taxes        = (new Tax_lib())->get_taxes($cart);
            $lbp          = get_lbp_cart_totals($cart, $taxes[1], '90000');
            $return_ids[] = $this->saveReturn($library, $cart, $taxes, $lbp, true);
        }

        $amounts = $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id IN (?, ?, ?)',
            [$source_id, ...$return_ids],
        )->getResultArray();
        $this->assertSame(0, bccomp(array_reduce($amounts, static fn (string $total, array $row): string => bcadd($total, (string) $row['line_amount'], 8), '0'), '0', 8));
        $lbp_rows = $this->database->table('sales')->select('lbp_total')->whereIn('sale_id', [$source_id, ...$return_ids])->get()->getResultArray();
        $this->assertSame(0, (int) array_sum(array_column($lbp_rows, 'lbp_total')));
    }

    /**
     * Keeps an old mixed receipt's 201,400 LL weighed line intact while returning its piece and weighed line in parts.
     */
    public function testOldMixedReceiptReturnsKeepItsSavedLbpAcrossParts(): void
    {
        $weight_item = $this->createItem('5', '2.35', '1.20');
        $piece_item  = $this->createItem('5', '0.50', '0.20');
        $sale_id     = $this->createSaleWithLines([
            $this->saleLine($weight_item, 1, '0.950', '2.35', '0.00', PERCENT, '1.20'),
            $this->saleLine($piece_item, 2, '1.000', '0.50', '0.00', PERCENT, '0.20'),
        ], 246400, 90000.0);

        $piece_return = $this->returnSpecificLine($sale_id, 2, '-1.000');
        $piece_cart   = $piece_return->get_cart();
        $piece_taxes  = (new Tax_lib())->get_taxes($piece_cart);
        $piece_lbp    = get_lbp_cart_totals($piece_cart, $piece_taxes[1], '90000');
        $piece_id     = $this->saveReturn($piece_return, $piece_cart, $piece_taxes, $piece_lbp, true);
        $this->assertSame(-45_000, $piece_lbp['total']);

        $first_return = $this->returnSpecificLine($sale_id, 1, '-0.500');
        $first_cart   = $first_return->get_cart();
        $first_taxes  = (new Tax_lib())->get_taxes($first_cart);
        $first_lbp    = get_lbp_cart_totals($first_cart, $first_taxes[1], '90000');
        $first_id     = $this->saveReturn($first_return, $first_cart, $first_taxes, $first_lbp, true);
        $this->assertSame(-106_000, $first_lbp['total']);

        $last_return = $this->returnSpecificLine($sale_id, 1, '-0.450');
        $last_cart   = $last_return->get_cart();
        $last_taxes  = (new Tax_lib())->get_taxes($last_cart);
        $last_lbp    = get_lbp_cart_totals($last_cart, $last_taxes[1], '90000');
        $last_id     = $this->saveReturn($last_return, $last_cart, $last_taxes, $last_lbp, true);
        $this->assertSame(-95_400, $last_lbp['total']);

        $saved_total = $this->database->table('sales')->selectSum('lbp_total', 'total')->whereIn('sale_id', [$sale_id, $piece_id, $first_id, $last_id])->get()->getRow();
        $this->assertSame(0, (int) $saved_total->total);

        $full_sale_id = $this->createSaleWithLines([
            $this->saleLine($weight_item, 1, '0.950', '2.35', '0.00', PERCENT, '1.20'),
            $this->saleLine($piece_item, 2, '1.000', '0.50', '0.00', PERCENT, '0.20'),
        ], 246400, 90000.0);
        $full_return = new Sale_lib();
        $full_return->set_mode('return');
        $full_return->set_sale_type(SALE_TYPE_RETURN);
        $this->assertTrue($full_return->return_entire_sale('POS ' . $full_sale_id));
        $full_cart  = $full_return->get_cart();
        $full_taxes = (new Tax_lib())->get_taxes($full_cart);
        $full_lbp   = get_lbp_cart_totals($full_cart, $full_taxes[1], '90000');
        $full_id    = $this->saveReturn($full_return, $full_cart, $full_taxes, $full_lbp, true);
        $full_lines = [];

        foreach ($full_cart as $key => $item) {
            $full_lines[(int) $item['return_line']] = $full_lbp['lines'][$key]['line_total_lbp'];
        }
        ksort($full_lines);

        $this->assertSame(-246_400, $full_lbp['total']);
        $this->assertSame([1 => -201_400, 2 => -45_000], $full_lines);
        $full_saved_total = $this->database->table('sales')->selectSum('lbp_total', 'total')->whereIn('sale_id', [$full_sale_id, $full_id])->get()->getRow();
        $this->assertSame(0, (int) $full_saved_total->total);
    }

    /**
     * Settles a new weighed receipt in two parts so the final return takes the exact remaining LL and dollars.
     */
    public function testNewWeighedReceiptPartsFinishAtZeroPoundsAndDollars(): void
    {
        $item_id = $this->createItem('5', '2.35', '1.20');
        $sale_id = $this->createSale($item_id, '0.950', '2.35', '0.00', PERCENT, 201000, 90000.0);

        $first    = $this->returnSpecificLine($sale_id, 1, '-0.500');
        $cart     = $first->get_cart();
        $taxes    = (new Tax_lib())->get_taxes($cart);
        $lbp      = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $first_id = $this->saveReturn($first, $cart, $taxes, $lbp, true);
        $this->assertSame(-106_000, $lbp['total']);

        $last    = $this->returnSpecificLine($sale_id, 1, '-0.450');
        $cart    = $last->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $lbp     = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $last_id = $this->saveReturn($last, $cart, $taxes, $lbp, true);
        $this->assertSame(-95_000, $lbp['total']);

        $saved_lbp = $this->database->table('sales')->selectSum('lbp_total', 'total')->whereIn('sale_id', [$sale_id, $first_id, $last_id])->get()->getRow();
        $this->assertSame(0, (int) $saved_lbp->total);
        $line_amounts = $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id IN (?, ?, ?)',
            [$sale_id, $first_id, $last_id],
        )->getResultArray();
        $this->assertSame('0.00', array_reduce($line_amounts, static fn (string $total, array $row): string => bcadd($total, (string) $row['line_amount'], 2), '0.00'));
    }

    /**
     * Uses a saved legacy partial return before setting the final part of that weighed line to its remaining LL value.
     */
    public function testOldPartialWeighedReturnIsAccountedForBeforeTheLastPart(): void
    {
        $item_id  = $this->createItem('5', '0.55', '0.20');
        $sale_id  = $this->createSale($item_id, '0.255', '0.55', '0.00', PERCENT, 12495, 90000.0);
        $old_item = $this->saleLine($item_id, 1, '-0.055', '0.55', '0.00', PERCENT, '0.20') + [
            'return_sale_id' => $sale_id,
            'return_line'    => 1,
        ];
        $old_status = (string) COMPLETED;
        $old_items  = [$old_item];
        $old_taxes  = [[], []];
        // The old calculation used 50,000 LL/kg x 0.055 kg = 2,750 LL for this saved partial return.
        $old_id = (new Sale())->save_value(
            NEW_ENTRY,
            $old_status,
            $old_items,
            NEW_ENTRY,
            $this->employee_id,
            'Old partial weighed return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            [],
            null,
            $old_taxes,
            -2750,
            90000.0,
        );
        $this->assertGreaterThan(0, $old_id);
        $this->sale_ids[] = $old_id;

        $last    = $this->returnSpecificLine($sale_id, 1, '-0.200');
        $cart    = $last->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $lbp     = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $last_id = $this->saveReturn($last, $cart, $taxes, $lbp, true);

        // The source held 12,495 LL and the old return took 2,750, so its last 0.200 kg refunds 9,745 LL.
        $this->assertSame(-9_745, $lbp['total']);
        $saved_lbp = $this->database->table('sales')->selectSum('lbp_total', 'total')->whereIn('sale_id', [$sale_id, $old_id, $last_id])->get()->getRow();
        $this->assertSame(0, (int) $saved_lbp->total);
    }

    /**
     * Rebuilds an old unsettled partial return from its saved row, then caps the new last part at the true source remainder.
     */
    public function testOldPartialReturnAmountsAreIncludedInTheRemainingBalance(): void
    {
        $item_id   = $this->createItem('20', '2.83', '1.20');
        $source_id = $this->createSale($item_id, '2.000', '2.83', '10.00', PERCENT, 460000, 90000.0);
        $old_item  = $this->saleLine($item_id, 1, '-1.000', '2.83', '10.00', PERCENT, '1.20') + [
            'return_sale_id' => $source_id,
            'return_line'    => 1,
        ];
        $old_status = (string) COMPLETED;
        $old_taxes  = [[], []];
        $old_items  = [$old_item];
        $old_id     = (new Sale())->save_value(NEW_ENTRY, $old_status, $old_items, NEW_ENTRY, $this->employee_id, 'Old partial return', null, null, null, SALE_TYPE_RETURN, [], null, $old_taxes, -230000, 90000.0);
        $this->assertGreaterThan(0, $old_id);
        $this->sale_ids[] = $old_id;

        $library = $this->returnSpecificLine($source_id, 1, '-1.000');
        $cart    = $library->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $lbp     = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $new_id  = $this->saveReturn($library, $cart, $taxes, $lbp, true);
        $amounts = $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id IN (?, ?, ?)',
            [$source_id, $old_id, $new_id],
        )->getResultArray();
        $this->assertSame('0.00', array_reduce($amounts, static fn (string $total, array $row): string => bcadd($total, (string) $row['line_amount'], 2), '0.00'));
        $this->assertSame(-230000, (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $new_id)->get()->getRow()->lbp_total);

        $reprint = new Sale_lib();
        $reprint->copy_entire_sale($old_id);
        $reprinted_cart = $reprint->get_cart();
        $reprinted_line = $reprinted_cart[array_key_first($reprinted_cart)];
        $this->assertNull($reprinted_line['return_settlement']);
        $reprinted_amount = bcsub(
            $reprint->get_cart_item_total($reprinted_line, true),
            (string) $reprinted_line['sale_discount_share'],
            2,
        );
        $this->assertSame('-2.55', $reprinted_amount);
    }

    /**
     * Twelve pieces of $0.05 cost 54,000 LL, and one piece alone rounds up to 5,000 LL, so the last two give less.
     */
    public function testRoundedCheapPartsNeverExceedTheSavedLbpTotal(): void
    {
        $source_id    = $this->createSale($this->createItem('20', '0.05', '0.01'), '12.000', '0.05', '0.00', PERCENT, 54000, 90000.0);
        $returned_lbp = [];

        for ($part = 0; $part < 12; $part++) {
            $library        = $this->returnSpecificLine($source_id, 1, '-1.000');
            $cart           = $library->get_cart();
            $taxes          = (new Tax_lib())->get_taxes($cart);
            $lbp            = get_lbp_cart_totals($cart, $taxes[1], '90000');
            $return_id      = $this->saveReturn($library, $cart, $taxes, $lbp, true);
            $returned_lbp[] = (int) $this->database->table('sales')->select('lbp_total')->where('sale_id', $return_id)->get()->getRow()->lbp_total;
        }

        $this->assertSame([...array_fill(0, 10, -5000), -4000, 0], $returned_lbp);
    }

    /**
     * Reopens a completed return for printing without attaching live settlement metadata or changing saved terms.
     */
    public function testCompletedReturnCopyKeepsItsSavedAmountsForReprinting(): void
    {
        $item_id     = $this->createItem('20', '2.83', '1.20');
        $sale_id     = $this->createSale($item_id, '2.000', '2.83', '10.00', PERCENT, 458000, 90000.0);
        $first       = $this->returnOneItem($sale_id);
        $first_cart  = $first->get_cart();
        $first_taxes = (new Tax_lib())->get_taxes($first_cart);
        $first_lbp   = get_lbp_cart_totals($first_cart, $first_taxes[1], '90000');
        $this->saveReturn($first, $first_cart, $first_taxes, $first_lbp, true);

        $library      = $this->returnOneItem($sale_id);
        $cart         = $library->get_cart();
        $taxes        = (new Tax_lib())->get_taxes($cart);
        $lbp          = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $return_id    = $this->saveReturn($library, $cart, $taxes, $lbp, true);
        $saved        = $this->database->table('sales_items')->where('sale_id', $return_id)->get()->getRowArray();
        $saved_amount = (string) $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
            [$return_id],
        )->getRow()->line_amount;

        $reprint = new Sale_lib();
        $reprint->copy_entire_sale($return_id);
        $reprinted = $reprint->get_cart()[array_key_first($reprint->get_cart())];
        $this->assertNull($reprinted['return_settlement']);
        $this->assertSame((string) $saved['quantity_purchased'], (string) $reprinted['quantity']);
        $this->assertSame((string) $saved['sale_discount_share'], (string) $reprinted['sale_discount_share']);
        $this->assertSame('-2.54', bcadd($saved_amount, '0', 2));
    }

    /**
     * Makes a deleted earlier return available again and refreshes an already open cart to the larger balance.
     */
    public function testDeletingAnEarlierReturnRestoresItsAmount(): void
    {
        $item_id         = $this->createItem('20', '2.83', '1.20');
        $sale_id         = $this->createSale($item_id, '2.000', '2.83', '10.00', PERCENT, 458000, 90000.0);
        $first           = $this->returnOneItem($sale_id);
        $first_cart      = $first->get_cart();
        $first_taxes     = (new Tax_lib())->get_taxes($first_cart);
        $first_lbp       = get_lbp_cart_totals($first_cart, $first_taxes[1], '90000');
        $first_return_id = $this->saveReturn($first, $first_cart, $first_taxes, $first_lbp, true);

        $open_return = $this->returnOneItem($sale_id);
        $this->database->table('sales_items_taxes')->where('sale_id', $first_return_id)->delete();
        $this->database->table('sales_taxes')->where('sale_id', $first_return_id)->delete();
        $this->database->table('sales_items')->where('sale_id', $first_return_id)->delete();
        $this->database->table('sales_payments')->where('sale_id', $first_return_id)->delete();
        $this->database->table('sales')->where('sale_id', $first_return_id)->delete();

        $refresh = $open_return->refresh_return_settlement();
        $this->assertTrue($refresh['quantity_available']);
        $this->assertTrue($refresh['amount_changed']);
        $cart  = $open_return->get_cart();
        $taxes = (new Tax_lib())->get_taxes($cart);
        $lbp   = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $this->assertSame(-230000, $lbp['total']);
    }

    /**
     * Refuses a stale second return, then refreshes it to the last saved dollar and LBP amount.
     */
    public function testTwoOpenReturnsUseTheNewLastPartAmount(): void
    {
        $item_id        = $this->createItem('20', '2.83', '1.20');
        $sale_id        = $this->createSale($item_id, '2.000', '2.83', '10.00', PERCENT, 458000, 90000.0);
        $first_library  = $this->returnOneItem($sale_id);
        $second_library = $this->returnOneItem($sale_id);
        $second_cart    = $second_library->get_cart();
        $first_cart     = $first_library->get_cart();
        $first_taxes    = (new Tax_lib())->get_taxes($first_cart);
        $first_lbp      = get_lbp_cart_totals($first_cart, $first_taxes[1], '90000');
        $this->saveReturn($first_library, $first_cart, $first_taxes, $first_lbp, true);

        $second_library->set_cart($second_cart);
        $second_taxes = (new Tax_lib())->get_taxes($second_cart);
        $second_lbp   = get_lbp_cart_totals($second_cart, $second_taxes[1], '90000');
        $discount     = $second_library->get_sale_discount_details('90000');
        $status       = (string) COMPLETED;
        $refused      = (new Sale())->save_value(NEW_ENTRY, $status, $second_cart, NEW_ENTRY, $this->employee_id, 'Concurrent return', null, null, null, SALE_TYPE_RETURN, [], null, $second_taxes, $second_lbp['total'], 90000.0, $discount['value'], $discount['type']);
        $this->assertSame(Sale::RETURN_AMOUNT_CHANGED, $refused);

        $refresh = $second_library->refresh_return_settlement();
        $this->assertTrue($refresh['quantity_available']);
        $this->assertTrue($refresh['amount_changed']);
        $refreshed_cart  = $second_library->get_cart();
        $refreshed_taxes = (new Tax_lib())->get_taxes($refreshed_cart);
        $refreshed_lbp   = get_lbp_cart_totals($refreshed_cart, $refreshed_taxes[1], '90000');
        $this->assertSame(-228000, $refreshed_lbp['total']);
        $saved_id     = $this->saveReturn($second_library, $refreshed_cart, $refreshed_taxes, $refreshed_lbp, true);
        $saved_amount = $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id = ? LIMIT 1',
            [$saved_id],
        )->getRow()->line_amount;
        $this->assertSame('-2.54', bcadd((string) $saved_amount, '0', 2));
    }

    /**
     * Reopens a held linked return after another return and keeps the source line's saved cost and current balance.
     */
    public function testHeldLinkedReturnResumesWithSourceCostAndRemainingAmount(): void
    {
        $item_id       = $this->createItem('20', '2.83', '1.20');
        $sale_id       = $this->createSale($item_id, '2.000', '2.83', '10.00', PERCENT, 458000, 90000.0);
        $held_library  = $this->returnOneItem($sale_id);
        $held_cart     = $held_library->get_cart();
        $held_taxes    = (new Tax_lib())->get_taxes($held_cart);
        $held_discount = $held_library->get_sale_discount_details('90000');
        $held_status   = (string) SUSPENDED;
        $held_id       = (new Sale())->save_value(NEW_ENTRY, $held_status, $held_cart, NEW_ENTRY, $this->employee_id, 'Held linked return', null, null, null, SALE_TYPE_RETURN, [], null, $held_taxes, null, null, $held_discount['value'], $held_discount['type']);
        $this->assertGreaterThan(0, $held_id);
        $this->sale_ids[] = $held_id;

        $other_library   = $this->returnOneItem($sale_id);
        $other_cart      = $other_library->get_cart();
        $other_taxes     = (new Tax_lib())->get_taxes($other_cart);
        $other_lbp       = get_lbp_cart_totals($other_cart, $other_taxes[1], '90000');
        $other_return_id = $this->saveReturn($other_library, $other_cart, $other_taxes, $other_lbp, true);
        $this->database->table('sales')->where('sale_id', $other_return_id)->update(['sale_time' => date('Y-m-d H:i:s', strtotime('-1 day'))]);

        $this->database->table('items')->where('item_id', $item_id)->update(['cost_price' => '3.00']);
        $resumed = new Sale_lib();
        $resumed->copy_entire_sale($held_id);
        $cart = $resumed->get_cart();
        $this->assertSame('1.20', bcadd((string) $cart[array_key_first($cart)]['cost_price'], '0', 2));
        $taxes = (new Tax_lib())->get_taxes($cart);
        $lbp   = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $this->assertSame(-228000, $lbp['total']);
        $saved_id = $this->saveReturn($resumed, $cart, $taxes, $lbp, true, $held_id);
        $saved    = $this->database->table('sales_items')->where('sale_id', $saved_id)->get()->getRowArray();
        $this->assertSame('1.20', bcadd((string) $saved['item_cost_price'], '0', 2));
    }

    /**
     * Treats two saved held rows linked to one source line together and gives the final cart line the remaining net and TVA.
     */
    public function testHeldRowsLinkedToOneSourceLineShareTheFinalRemainder(): void
    {
        config(OSPOS::class)->settings['tax_included'] = true;
        $item_id                                       = $this->createTaxedItem('11.0000', '0.05');
        $source_library                                = new Sale_lib();
        $source_item                                   = (string) $item_id;
        $discount                                      = '0.00';
        $this->assertTrue($source_library->add_item($source_item, $this->location_id, '2.000', $discount, PERCENT));
        $source_cart   = $source_library->get_cart();
        $source_taxes  = (new Tax_lib())->get_taxes($source_cart);
        $source_lbp    = get_lbp_cart_totals($source_cart, $source_taxes[1], '90000');
        $source_status = (string) COMPLETED;
        $source_id     = (new Sale())->save_value(NEW_ENTRY, $source_status, $source_cart, NEW_ENTRY, $this->employee_id, 'Duplicate linked source line', null, null, null, SALE_TYPE_POS, [], null, $source_taxes, $source_lbp['total'], 90000.0);
        $this->assertGreaterThan(0, $source_id);
        $this->sale_ids[] = $source_id;

        $held_cart = [];

        for ($line = 1; $line <= 2; $line++) {
            $held_cart[$line] = $this->saleLine($item_id, $line, '-1.000', '0.05', '0.00', PERCENT, '1.20') + [
                'return_sale_id' => $source_id,
                'return_line'    => 1,
            ];
        }
        $held_taxes  = (new Tax_lib())->get_taxes($held_cart);
        $held_status = (string) SUSPENDED;
        $held_id     = (new Sale())->save_value(NEW_ENTRY, $held_status, $held_cart, NEW_ENTRY, $this->employee_id, 'Duplicate linked held lines', null, null, null, SALE_TYPE_RETURN, [], null, $held_taxes);
        $this->assertGreaterThan(0, $held_id);
        $this->sale_ids[] = $held_id;

        $resumed = new Sale_lib();
        $resumed->copy_entire_sale($held_id);
        $cart = $resumed->get_cart();
        $this->assertCount(2, $cart);
        $finishing = array_filter($cart, static fn (array $item): bool => ! empty($item['return_settlement_finishes_line']));
        $this->assertCount(1, $finishing);
        $taxes     = (new Tax_lib())->get_taxes($cart);
        $lbp       = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $return_id = $this->saveReturn($resumed, $cart, $taxes, $lbp, true, $held_id);

        $amount_rows = $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id IN (?, ?)',
            [$source_id, $return_id],
        )->getResultArray();
        $this->assertSame('0.00', array_reduce($amount_rows, static fn (string $total, array $row): string => bcadd($total, (string) $row['line_amount'], 2), '0.00'));
        $tax_total = $this->database->table('sales_taxes')->selectSum('sale_tax_amount', 'total')->whereIn('sale_id', [$source_id, $return_id])->get()->getRow();
        $this->assertSame('0.00', bcadd((string) $tax_total->total, '0', 2));
    }

    /**
     * Returns saved included and added TVA at two rates exactly, even after the current item rates change.
     */
    public function testFinishingReturnsReverseSavedVatForBothRatesAndTaxModes(): void
    {
        foreach ([true, false] as $included) {
            config(OSPOS::class)->settings['tax_included'] = $included;
            (new Sale_lib())->clear_all();
            $first_price    = '0.05';
            $second_price   = '0.10';
            $first_item     = $this->createTaxedItem('11.0000', $first_price);
            $second_item    = $this->createTaxedItem('5.0000', $second_price);
            $source_library = new Sale_lib();
            $first_id       = (string) $first_item;
            $second_id      = (string) $second_item;
            $discount       = '0.00';
            $this->assertTrue($source_library->add_item($first_id, $this->location_id, '2.000', $discount, PERCENT));
            $this->assertTrue($source_library->add_item($second_id, $this->location_id, '1.000', $discount, PERCENT));
            $source_cart    = $source_library->get_cart();
            $source_taxes   = (new Tax_lib())->get_taxes($source_cart);
            $source_total   = $source_library->get_totals($source_taxes[0])['total'];
            $source_lbp     = get_lbp_cart_totals($source_cart, $source_taxes[1], '90000');
            $status         = (string) COMPLETED;
            $source_sale_id = (new Sale())->save_value(NEW_ENTRY, $status, $source_cart, NEW_ENTRY, $this->employee_id, 'Saved TVA source', null, null, null, SALE_TYPE_POS, [], null, $source_taxes, $source_lbp['total'], 90000.0);
            $this->assertGreaterThan(0, $source_sale_id);
            $this->sale_ids[] = $source_sale_id;
            $this->database->table('items_taxes')->whereIn('item_id', [$first_item, $second_item])->update(['percent' => '19.0000']);

            $return_ids       = [];
            $return_total     = '0.00';
            $return_lbp_total = 0;

            foreach ([[1, '-1.000'], [1, '-1.000'], [2, '-1.000']] as [$source_line, $quantity]) {
                $return_library = $this->returnSpecificLine($source_sale_id, $source_line, $quantity);
                $return_cart    = $return_library->get_cart();
                $return_taxes   = (new Tax_lib())->get_taxes($return_cart);
                $return_total   = bcadd($return_total, (string) $return_library->get_totals($return_taxes[0])['total'], 2);
                $return_lbp     = get_lbp_cart_totals($return_cart, $return_taxes[1], '90000');
                $return_lbp_total += (int) $return_lbp['total'];
                $return_ids[] = $this->saveReturn($return_library, $return_cart, $return_taxes, $return_lbp, true);
            }
            $this->assertSame('0.00', bcadd((string) $source_total, $return_total, 2));
            $this->assertSame(0, (int) $source_lbp['total'] + $return_lbp_total);

            $saved_tax_totals = $this->database->table('sales_taxes')
                ->select('name, tax_rate, SUM(sale_tax_amount) AS total_tax')
                ->whereIn('sale_id', [$source_sale_id, ...$return_ids])
                ->groupBy('name, tax_rate')
                ->get()
                ->getResultArray();

            foreach ($saved_tax_totals as $tax_total) {
                $this->assertSame('0.00', bcadd((string) $tax_total['total_tax'], '0', 2));
            }
            $net_rows = $this->database->query(
                'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id IN (?, ?, ?, ?)',
                [$source_sale_id, ...$return_ids],
            )->getResultArray();
            $net_total = array_reduce($net_rows, static fn (string $total, array $row): string => bcadd($total, (string) $row['line_amount'], 2), '0.00');
            $this->assertSame('0.00', $net_total);

            $source_rates = array_column($this->database->table('sales_items_taxes')->where('sale_id', $source_sale_id)->orderBy('line', 'asc')->get()->getResultArray(), 'percent');
            $return_rates = array_values(array_unique(array_column($this->database->table('sales_items_taxes')->whereIn('sale_id', $return_ids)->orderBy('line', 'asc')->get()->getResultArray(), 'percent')));
            $this->assertSame(['11.0000', '5.0000'], $source_rates);
            $this->assertSame(['11.0000', '5.0000'], $return_rates);
        }
    }

    /**
     * Clears a refund typed before the hold when the other returns leave less than that amount.
     */
    public function testHeldReturnDropsAPaymentThatIsNowTooHigh(): void
    {
        $item_id = $this->createItem('20', '2.83', '1.20');
        $sale_id = $this->createSale($item_id, '3.000', '2.83', '10.00', PERCENT, 687000, 90000.0);
        $held    = [];

        foreach ([1, 2] as $attempt) {
            $library  = $this->returnOneItem($sale_id);
            $cart     = $library->get_cart();
            $taxes    = (new Tax_lib())->get_taxes($cart);
            $status   = (string) SUSPENDED;
            $payments = [['payment_type' => lang('Sales.cash'), 'payment_amount' => '-2.55', 'cash_refund' => '0.00', 'cash_adjustment' => 0]];
            $held_id  = (new Sale())->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, $this->employee_id, 'Held paid return ' . $attempt, null, null, null, SALE_TYPE_RETURN, $payments, null, $taxes);
            $this->assertGreaterThan(0, $held_id);
            $this->sale_ids[] = $held_id;
            $held[]           = $held_id;
        }

        $resumed = new Sale_lib();
        $resumed->copy_entire_sale($held[0]);
        $this->assertCount(1, $resumed->get_payments());

        for ($part = 0; $part < 2; $part++) {
            $library = $this->returnOneItem($sale_id);
            $cart    = $library->get_cart();
            $taxes   = (new Tax_lib())->get_taxes($cart);
            $this->saveReturn($library, $cart, $taxes, get_lbp_cart_totals($cart, $taxes[1], '90000'), true);
        }

        $resumed = new Sale_lib();
        $resumed->copy_entire_sale($held[1]);
        $this->assertSame([], $resumed->get_payments());
        $this->assertSame(-227000, get_lbp_cart_totals($resumed->get_cart(), [], '90000')['total']);
    }

    /**
     * Four weighed lines of $0.006 cost $0.02 together, so returning them one at a time never gives back a third cent.
     */
    public function testLinesThatRoundUpAloneNeverPassTheReceiptTotal(): void
    {
        $lines = [];

        for ($line = 1; $line <= 4; $line++) {
            $lines[] = $this->saleLine($this->createItem('20', '0.06', '0.01'), $line, '0.100', '0.06', '0.00', PERCENT, '0.01');
        }
        $sale_id  = $this->createSaleWithLines($lines, 4000, 90000.0);
        $returned = '0.00';

        for ($line = 1; $line <= 4; $line++) {
            $library  = $this->returnSpecificLine($sale_id, $line, '-0.100');
            $cart     = $library->get_cart();
            $taxes    = (new Tax_lib())->get_taxes($cart);
            $returned = bcadd($returned, Return_settlement::round((string) $library->get_totals($taxes[0])['total'], 2), 2);
            $this->assertLessThanOrEqual(0, bccomp('-0.02', $returned, 2));
            $this->saveReturn($library, $cart, $taxes, get_lbp_cart_totals($cart, $taxes[1], '90000'), true);
        }
        $this->assertSame('-0.02', $returned);
    }

    /**
     * Returns 96 grams that cost $0.11 with VAT in six small parts, where the last part only gives back the VAT cent.
     */
    public function testTinyPartsDoNotRoundUpPastThePaidAmount(): void
    {
        config(OSPOS::class)->settings['tax_included'] = false;

        $library = new Sale_lib();
        $library->clear_all();
        $item_id  = (string) $this->createTaxedItem('11.0000', '1.00');
        $discount = '0.00';
        $this->assertTrue($library->add_item($item_id, $this->location_id, '0.096', $discount, PERCENT));
        $cart    = $library->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $lbp     = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $status  = (string) COMPLETED;
        $sale_id = (new Sale())->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, $this->employee_id, 'Tiny weighed sale', null, null, null, SALE_TYPE_POS, [], null, $taxes, $lbp['total'], 90000.0);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;
        $this->assertSame('0.11', Return_settlement::round((string) $library->get_totals($taxes[0])['total'], 2));
        $returned = '0.00';

        foreach (['-0.019', '-0.018', '-0.018', '-0.018', '-0.018', '-0.005'] as $quantity) {
            $return       = $this->returnSpecificLine($sale_id, 1, $quantity);
            $return_cart  = $return->get_cart();
            $return_taxes = (new Tax_lib())->get_taxes($return_cart);
            $returned     = bcadd($returned, Return_settlement::round((string) $return->get_totals($return_taxes[0])['total'], 2), 2);
            $this->saveReturn($return, $return_cart, $return_taxes, get_lbp_cart_totals($return_cart, $return_taxes[1], '90000'), true);
        }
        $this->assertSame('-0.11', $returned);
    }

    /**
     * Sells real receipts at the till in both layouts and returns them in parts, checking dollars, pounds and VAT of each part.
     *
     * Every receipt ends at zero, and no part charges the customer.
     */
    public function testPartsOfRealReceiptsGiveBackExactlyWhatWasPaid(): void
    {
        // Included VAT, whole-sale percent, lines [price, VAT, quantity, line percent], parts [line => quantity], refunds [dollars, pounds, VAT].
        $receipts = [
            'one VAT cent left on two lines' => [true, null, [['0.05', '11.0000', '3', '0'], ['12.49', null, '4', '10'], ['7.77', '11.0000', '2', '0']],
                [[1 => '1', 3 => '2'], [1 => '2'], [2 => '4']], [['-15.59', -1403000, '-1.54'], ['-0.10', -10000, '-0.01'], ['-44.96', -4048000, '0.00']]],
            // 1.11 x 90,000 = 99,900, so 100,000 LL per kilo: 9,600 is paid as 10,000. Each of the first five parts (1,900 or 1,800) gives back 2,000, which leaves 0.
            '96 grams in six parts' => [false, null, [['1.00', '11.0000', '0.096', '0']],
                [[1 => '0.019'], [1 => '0.018'], [1 => '0.018'], [1 => '0.018'], [1 => '0.018'], [1 => '0.005']],
                [['-0.02', -2000, '0.00'], ['-0.02', -2000, '0.00'], ['-0.02', -2000, '0.00'], ['-0.02', -2000, '0.00'], ['-0.02', -2000, '0.00'], ['-0.01', 0, '-0.01']]],
            // 0.55 x 90,000 = 49,500, so 50,000 LL per kilo: 13,000 paid. Half is 6,500, given back as 7,000, which leaves 6,000.
            '260 grams in halves' => [true, null, [['0.55', null, '0.260', '0']],
                [[1 => '0.130'], [1 => '0.130']], [['-0.07', -7000, '0.00'], ['-0.07', -6000, '0.00']]],
            // 1.000 kg is 50,000 LL. Three parts of 0.250 are 12,500, given back as 13,000 each, which leaves 11,000 for the last one.
            'one kilo in quarters' => [true, null, [['0.55', null, '1.000', '0']],
                [[1 => '0.250'], [1 => '0.250'], [1 => '0.250'], [1 => '0.250']], [['-0.14', -13000, '0.00'], ['-0.14', -13000, '0.00'], ['-0.14', -13000, '0.00'], ['-0.13', -11000, '0.00']]],
            'free pieces' => [true, '100', [['1.05', null, '4', '10']],
                [[1 => '1'], [1 => '1'], [1 => '1'], [1 => '1']], [['0.00', 0, '0.00'], ['0.00', 0, '0.00'], ['0.00', 0, '0.00'], ['0.00', 0, '0.00']]],
        ];

        foreach (['shop', 'restaurant'] as $layout) {
            foreach ($receipts as $name => [$included, $whole_sale, $lines, $parts, $refunds]) {
                // Only the shop till has a discount on the whole sale.
                if ($layout === 'restaurant' && $whole_sale !== null) {
                    continue;
                }
                config(OSPOS::class)->settings['till_layout']  = $layout;
                config(OSPOS::class)->settings['tax_included'] = $included;
                $library                                       = new Sale_lib();
                $library->clear_all();

                foreach ($lines as [$price, $vat, $quantity, $discount]) {
                    $item_id = (string) ($vat === null ? $this->createItem('50', $price, '0.01') : $this->createTaxedItem($vat, $price));
                    $this->assertTrue($library->add_item($item_id, $this->location_id, $quantity, $discount, PERCENT));
                }
                if ($whole_sale !== null) {
                    $library->set_sale_discount($whole_sale, PERCENT);
                }
                $cart  = $library->get_cart();
                $taxes = (new Tax_lib())->get_taxes($cart);
                $lbp   = get_lbp_cart_totals($cart, $taxes[1], '90000')['total'];
                $paid  = Return_settlement::round((string) $library->get_totals($taxes[0])['total'], 2);
                $sale  = $library->get_sale_discount_details();
                $state = (string) COMPLETED;
                $id    = (new Sale())->save_value(NEW_ENTRY, $state, $cart, NEW_ENTRY, $this->employee_id, 'Real receipt', null, null, null, SALE_TYPE_POS, [], null, $taxes, (int) $lbp, 90000.0, $sale['value'], $sale['type']);
                $this->assertGreaterThan(0, $id);
                $this->sale_ids[] = $id;
                $given            = [];

                foreach ($parts as $part) {
                    $return = new Sale_lib();
                    $return->clear_all();
                    $return->set_mode('return');
                    $return->set_sale_type(SALE_TYPE_RETURN);
                    $this->assertTrue($return->return_entire_sale('POS ' . $id));

                    foreach ($return->get_cart() as $key => $item) {
                        if (isset($part[(int) $item['return_line']])) {
                            $return->edit_item((string) $key, '', '', '-' . $part[(int) $item['return_line']], (string) $item['discount'], (int) $item['discount_type'], (string) $item['price']);
                        } else {
                            $return->delete_item((int) $key);
                        }
                    }
                    $return_cart  = $return->get_cart();
                    $return_taxes = (new Tax_lib())->get_taxes($return_cart);
                    $return_lbp   = get_lbp_cart_totals($return_cart, $return_taxes[1], '90000');
                    $return_total = bcadd(Return_settlement::round((string) $return->get_totals($return_taxes[0])['total'], 2), '0', 2);
                    $return_id    = $this->saveReturn($return, $return_cart, $return_taxes, $return_lbp, true);
                    $return_vat   = $this->database->table('sales_taxes')->selectSum('sale_tax_amount', 'total')->where('sale_id', $return_id)->get()->getRow()->total;
                    $given[]      = [$return_total, (int) $return_lbp['total'], bcadd((string) ($return_vat ?? '0'), '0', 2)];
                }
                // The restaurant till keeps its own pound calculation, so its pounds are not compared.
                if ($layout === 'restaurant') {
                    $lbp     = 0;
                    $given   = array_map(static fn (array $part): array => [$part[0], 0, $part[2]], $given);
                    $refunds = array_map(static fn (array $part): array => [$part[0], 0, $part[2]], $refunds);
                }
                $this->assertSame($refunds, $given, $layout . ': ' . $name);
                $this->assertSame('0.00', array_reduce($given, static fn (string $left, array $part): string => bcadd($left, $part[0], 2), $paid), $layout . ': ' . $name);
                $this->assertSame(0, (int) $lbp + array_sum(array_column($given, 1)), $layout . ': ' . $name);
            }
        }
    }

    /**
     * A weighed line with VAT on top and a discount that rounds on half a cent takes its pounds from the exact amount.
     */
    public function testWeighedLineWithVatOnTopAndDiscountUsesTheExactAmount(): void
    {
        config(OSPOS::class)->settings['tax_included'] = false;

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $library                                      = new Sale_lib();
            $library->clear_all();
            $item_id  = (string) $this->createTaxedItem('11.0000', '1.25');
            $discount = '80.00';
            $this->assertTrue($library->add_item($item_id, $this->location_id, '0.955', $discount, PERCENT));
            $cart  = $library->get_cart();
            $taxes = (new Tax_lib())->get_taxes($cart);

            // 1.19375 less 80% (0.955, so 0.96) = 0.23375, with VAT 0.2594625, per kilo 0.27169 x 90,000 = 24,452: 24,000 x 0.955 = 22,920.
            $this->assertSame(23000, get_lbp_cart_totals($cart, $taxes[1], '90000')['total'], $layout);
        }
    }

    /**
     * A receipt with a paid offer that was given away with a 100% discount gives no pounds back.
     */
    public function testFreeReceiptWithAnOfferGivesNoPoundsBack(): void
    {
        $offer_item = $this->createItem('20', '1.00', '0.40');
        $this->database->table('item_offers')->insert(['item_id' => $offer_item, 'quantity' => '1.000', 'price' => '1.00', 'offer_number' => 'return-free-offer-' . bin2hex(random_bytes(4)), 'deleted' => 0]);
        $lines = [
            $this->saleLine($this->createItem('20', '0.05', '0.01'), 1, '3.000', '0.05', '0.00', PERCENT, '0.01', '0.15'),
            $this->saleLine($offer_item, 2, '1.000', '1.00', '0.00', PERCENT, '0.40', '1.00') + ['offer_id' => (int) $this->database->insertID(), 'offer_quantity' => '1.000', 'offer_discount' => '0.00'],
        ];
        $library = $this->returnSpecificLine($this->createSaleWithLines($lines, 0, 90000.0, '100.00', PERCENT), 1, '-3.000');
        $cart    = $library->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);

        $this->assertSame(0, (int) get_lbp_cart_totals($cart, $taxes[1], '90000')['total']);
        $this->assertSame('0.00', Return_settlement::round((string) $library->get_totals($taxes[0])['total'], 2));
    }

    /**
     * Refuses a dollar refund that is saved in cents above the worth of a receipt return, and accepts the exact and a lower one.
     */
    public function testRefundAboveTheReturnIsTooHigh(): void
    {
        $sale_id = $this->createSale($this->createItem('20', '2.83', '1.20'), '3.000', '2.83', '10.00', PERCENT, 687000, 90000.0);
        $library = $this->returnOneItem($sale_id);
        $this->assertFalse($library->refund_is_too_high());

        foreach (['-2.54' => false, '-2.55' => false, '-2.556' => true, '-2.56' => true] as $payment => $too_high) {
            $library->empty_payments();
            $library->add_payment(lang('Sales.cash'), (string) $payment);
            $this->assertSame($too_high, $library->refund_is_too_high(), (string) $payment);
        }
        $library->empty_payments();
    }

    /**
     * Takes back the saved wholesale cost, before VAT when the setting says that costs include VAT.
     */
    public function testReturnedCostFollowsTheCostIncludesVatSetting(): void
    {
        config(OSPOS::class)->settings['tax_included'] = true;
        $item_id                                       = $this->createTaxedItem('11.0000', '11.10');
        $this->database->table('items')->where('item_id', $item_id)->update(['cost_price' => '5.55']);
        $library = new Sale_lib();
        $library->clear_all();
        $item     = (string) $item_id;
        $discount = '0.00';
        $this->assertTrue($library->add_item($item, $this->location_id, '1.000', $discount, PERCENT));
        $cart    = $library->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $status  = (string) COMPLETED;
        $sale_id = (new Sale())->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, $this->employee_id, 'Cost with VAT', null, null, null, SALE_TYPE_POS, [], null, $taxes, 999000, 90000.0);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;
        $this->database->table('items')->where('item_id', $item_id)->update(['cost_price' => '9.99']);

        $return       = $this->returnSpecificLine($sale_id, 1, '-1.000');
        $return_cart  = $return->get_cart();
        $return_taxes = (new Tax_lib())->get_taxes($return_cart);
        $return_id    = $this->saveReturn($return, $return_cart, $return_taxes, get_lbp_cart_totals($return_cart, $return_taxes[1], '90000'), true);

        foreach ([[false, '-5.55', '-4.45'], [true, '-5.00', '-5.00']] as [$cost_includes_vat, $cost, $profit]) {
            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = $cost_includes_vat;
            $this->dropReportTables();
            (new Sale())->create_temp_table(['sale_id' => $return_id]);
            $row = $this->database->table('sales_items_temp')->where('sale_id', $return_id)->get()->getRowArray();
            $this->assertSame([$cost, $profit], [bcadd((string) $row['cost'], '0', 2), bcadd((string) $row['profit'], '0', 2)]);
        }
    }

    /**
     * Shows the last part's 1,000 LL discount row again on the reprint, even when the percent alone rounds to zero.
     */
    public function testReprintKeepsTheDiscountRowOfTheLastPart(): void
    {
        $item_id   = $this->createItem('20', '1.00', '0.40');
        $sale_id   = $this->createSale($item_id, '2.000', '1.00', '0.00', PERCENT, 179000, 90000.0, '0.40', PERCENT, '0.01');
        $return_id = 0;
        $lbp       = [];

        for ($part = 0; $part < 2; $part++) {
            $library   = $this->returnOneItem($sale_id);
            $cart      = $library->get_cart();
            $taxes     = (new Tax_lib())->get_taxes($cart);
            $lbp       = get_lbp_cart_totals($cart, $taxes[1], '90000');
            $return_id = $this->saveReturn($library, $cart, $taxes, $lbp, true);
        }
        $this->assertSame([-89000, -1000], [$lbp['total'], $lbp['sale_discount_reduction_lbp']]);

        $sale    = $this->database->table('sales')->where('sale_id', $return_id)->get()->getRowArray();
        $reprint = new Sale_lib();
        $reprint->copy_entire_sale($return_id);
        $stored = get_stored_sale_lbp_totals($reprint->get_cart(), [], $sale, '90000');
        $this->assertSame([-89000, -1000], [$stored['total'], $stored['lbp_totals']['sale_discount_reduction_lbp']]);
    }

    /**
     * Creates one taxable or untaxed inventory item with starting stock and a known wholesale cost.
     */
    private function createItem(string $quantity, string $price, string $cost): int
    {
        $item_data = [
            'name'                  => 'Return settlement fixture',
            'category'              => 'Return settlement',
            'supplier_id'           => null,
            'item_number'           => 'return-settlement-' . bin2hex(random_bytes(5)),
            'description'           => 'Return settlement test item',
            'cost_price'            => $cost,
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
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'unit',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! (new Item())->save_value($item_data)) {
            throw new RuntimeException('Unable to create a return settlement test item.');
        }
        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;
        $this->database->table('item_quantities')->insert(['item_id' => $item_id, 'location_id' => $this->location_id, 'quantity' => $quantity]);
        (new Inventory())->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_items'     => $item_id,
            'trans_user'      => $this->employee_id,
            'trans_location'  => $this->location_id,
            'trans_comment'   => 'Return settlement starting stock',
            'trans_inventory' => $quantity,
        ], false);

        return $item_id;
    }

    /**
     * Creates an item and saves its source TVA rate for included or added tax return tests.
     */
    private function createTaxedItem(string $percent, string $price): int
    {
        $item_id = $this->createItem('20', $price, '1.20');
        $this->database->table('items')->where('item_id', $item_id)->update(['taxable' => 1, 'tax_exemption_reason' => null]);
        $taxes = [['name' => 'TVA ' . $percent, 'percent' => $percent]];
        $this->assertTrue((new Item_taxes())->save_value($taxes, $item_id));

        return $item_id;
    }

    /**
     * Saves one source receipt with its saved line terms, cost, and optional LBP total.
     */
    private function createSale(int $item_id, string $quantity, string $price, string $discount, int $discount_type, ?int $lbp_total, ?float $lbp_rate, ?string $sale_discount = null, ?int $sale_discount_type = null, string $sale_discount_share = '0.00'): int
    {
        $items = [$this->saleLine($item_id, 1, $quantity, $price, $discount, $discount_type, '1.20', $sale_discount_share)];

        return $this->createSaleWithLines($items, $lbp_total, $lbp_rate, $sale_discount, $sale_discount_type);
    }

    /**
     * Saves a source receipt with the supplied line rows and receipt-level discounts.
     */
    private function createSaleWithLines(array $items, ?int $lbp_total, ?float $lbp_rate, ?string $sale_discount = null, ?int $sale_discount_type = null): int
    {
        $status  = (string) COMPLETED;
        $taxes   = [[], []];
        $sale_id = (new Sale())->save_value(NEW_ENTRY, $status, $items, NEW_ENTRY, $this->employee_id, 'Return settlement source', null, null, null, SALE_TYPE_POS, [], null, $taxes, $lbp_total, $lbp_rate, $sale_discount, $sale_discount_type);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }

    /**
     * Builds the saved sale-line fields used by source receipts and return saves.
     */
    private function saleLine(int $item_id, int $line, string $quantity, string $price, string $discount, int $discount_type, string $cost, string $sale_discount_share = '0.00'): array
    {
        return [
            'item_id'             => $item_id,
            'line'                => $line,
            'description'         => '',
            'serialnumber'        => '',
            'quantity'            => $quantity,
            'discount'            => $discount,
            'discount_type'       => $discount_type,
            'sale_discount_share' => $sale_discount_share,
            'cost_price'          => $cost,
            'price'               => $price,
            'item_location'       => $this->location_id,
            'print_option'        => PRINT_YES,
        ];
    }

    /**
     * Loads a receipt return and changes its cart to one returned piece.
     */
    private function returnOneItem(int $sale_id): Sale_lib
    {
        return $this->returnSpecificLine($sale_id, 1, '-1.00000000');
    }

    /**
     * Opens a source receipt, keeps one linked line at the requested negative quantity, and drops other lines.
     */
    private function returnSpecificLine(int $sale_id, int $source_line, string $quantity): Sale_lib
    {
        $library = new Sale_lib();
        $library->set_mode('return');
        $library->set_sale_type(SALE_TYPE_RETURN);
        $this->assertTrue($library->return_entire_sale('POS ' . $sale_id));

        foreach ($library->get_cart() as $line => $item) {
            if ((int) ($item['return_line'] ?? 0) !== $source_line) {
                $library->delete_item((int) $line);
            }
        }

        $cart      = $library->get_cart();
        $line      = array_key_first($cart);
        $cart_item = $cart[$line];
        $this->assertSame($source_line, (int) ($cart_item['return_line'] ?? 0));
        $library->edit_item(
            (string) $line,
            (string) $cart_item['description'],
            (string) $cart_item['serialnumber'],
            $quantity,
            (string) $cart_item['discount'],
            (string) $cart_item['discount_type'],
            (string) $cart_item['price'],
        );

        return $library;
    }

    /**
     * Saves a completed or held return and tracks the resulting row for fixture cleanup.
     */
    private function saveReturn(Sale_lib $library, array &$cart, array &$taxes, array $lbp, bool $save_lbp, int $sale_id = NEW_ENTRY): int
    {
        $discount = $library->get_sale_discount_details('90000');
        $status   = (string) COMPLETED;
        $result   = (new Sale())->save_value(
            $sale_id,
            $status,
            $cart,
            NEW_ENTRY,
            $this->employee_id,
            'Return settlement return',
            null,
            null,
            null,
            SALE_TYPE_RETURN,
            [],
            null,
            $taxes,
            $save_lbp ? (int) $lbp['total'] : null,
            $save_lbp ? 90000.0 : null,
            $discount['value'],
            $discount['type'],
            $sale_id === NEW_ENTRY ? null : $library->get_held_version(),
        );
        $this->assertGreaterThan(0, $result);
        if ($sale_id === NEW_ENTRY) {
            $this->sale_ids[] = $result;
        }

        return $result;
    }

    /**
     * Saves an actual included TVA sale and returns its customer-paid dollar and LL totals.
     *
     * @param list<int>    $item_ids   Distinct taxable items saved as separate sale lines.
     * @param list<string> $quantities Quantity of each line, one when left out.
     *
     * @return array{sale_id: int, total: string, lbp_total: int}
     */
    private function saveIncludedSale(array $item_ids, array $quantities = []): array
    {
        $library = new Sale_lib();
        $library->clear_all();
        $library->set_mode('sale');
        $library->set_sale_type(SALE_TYPE_POS);

        foreach ($item_ids as $index => $item_id) {
            $external_item_id = (string) $item_id;
            $discount         = '0.00';
            $this->assertTrue($library->add_item($external_item_id, $this->location_id, $quantities[$index] ?? '1.000', $discount, PERCENT));
        }

        $cart    = $library->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart);
        $total   = Return_settlement::round((string) $library->get_totals($taxes[0])['total'], 2);
        $lbp     = get_lbp_cart_totals($cart, $taxes[1], '90000');
        $status  = (string) COMPLETED;
        $sale_id = (new Sale())->save_value(
            NEW_ENTRY,
            $status,
            $cart,
            NEW_ENTRY,
            $this->employee_id,
            'Included TVA sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            [],
            null,
            $taxes,
            (int) $lbp['total'],
            90000.0,
        );
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return ['sale_id' => $sale_id, 'total' => $total, 'lbp_total' => (int) $lbp['total']];
    }

    /**
     * Sums saved sale-line totals in cents for one sale and its completed returns.
     */
    private function savedSaleTotal(int $sale_id, int ...$related_sale_ids): string
    {
        $ids  = [$sale_id, ...$related_sale_ids];
        $rows = $this->database->query(
            'SELECT ' . \App\Libraries\Sale_line::sql_total_expression('sales_items', 2) . ' AS line_amount FROM ' . $this->database->prefixTable('sales_items') . ' AS sales_items WHERE sale_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids,
        )->getResultArray();
        $total = '0.00';

        foreach ($rows as $row) {
            $total = bcadd($total, (string) $row['line_amount'], 2);
        }

        return $total;
    }

    /**
     * Drops only this connection's temporary report tables before rebuilding one sale summary.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_temp', 'sales_items_taxes_temp', 'sales_payments_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Creates the return-link migration object used to set up and restore receipt eligibility.
     */
    private function migration(): Migration_return_link
    {
        return new Migration_return_link(Database::forge('tests'));
    }
}
