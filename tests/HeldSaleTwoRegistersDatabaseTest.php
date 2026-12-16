<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Covers held sale changes and competing register actions on independent connections.
 *
 * @internal
 */
final class HeldSaleTwoRegistersDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $sale_ids           = [];
    private int $location_id          = 0;
    private int $employee_id          = 0;
    private array $saved_settings     = [];
    private mixed $saved_person_id    = null;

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

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getRow();
        if ($location === null) {
            throw new RuntimeException('The test database has no active stock location.');
        }

        $employee = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($employee === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }

        $this->location_id             = (int) $location->location_id;
        $this->employee_id             = (int) $employee->person_id;
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_merge($this->saved_settings, [
            'quantity_decimals'         => 3,
            'currency_decimals'         => 2,
            'lbp_exchange_rate'         => '90000',
            'till_layout'               => 'shop',
            'max_discount_percent'      => '10.00',
            'dinner_table_enable'       => false,
            'use_destination_based_tax' => false,
            'barcode_generate_if_empty' => '0',
        ]);
        $this->saved_person_id = session()->get('person_id');
        session()->set('person_id', $this->employee_id);
        $_POST  = [];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();

            if ($this->sale_ids !== []) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->sale_ids)->delete();
                }
            }

            foreach ($this->item_ids as $item_id) {
                $this->database->table('inventory')->where('trans_items', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }
        }

        config(OSPOS::class)->settings = $this->saved_settings;
        if ($this->saved_person_id === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->saved_person_id);
        }

        foreach (['sale_id', 'sales_cart', 'sales_mode', 'sale_type', 'sales_payments', 'sales_location', 'dinner_table', 'held_version', 'suspended_id', 'suspended_version'] as $key) {
            session()->remove($key);
        }

        $_POST          = [];
        $_FILES         = [];
        $this->database = null;
        $this->item_ids = [];
        $this->sale_ids = [];
        parent::tearDown();
    }

    /**
     * Only one of two registers can finish the same held sale.
     */
    public function testBothRegistersFinishWithOneWinner(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $item_id             = $this->createItem(10);
            $line                = $this->line($item_id);
            [$sale_id, $version] = $this->createHeldSale([$line]);
            $results             = $this->runParallelWorkers([
                $this->finishTask($sale_id, $version, [$line]),
                $this->finishTask($sale_id, $version, [$line]),
            ]);

            $this->assertWinnerAndLoser($results, Sale::HELD_SALE_ENDED);
            $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
            $this->assertSaleRows($sale_id, 1, 1);
            $this->assertSame('9.000', $this->quantity($item_id));
            $this->assertSame('9.000', $this->inventorySum($item_id));
            $this->assertCount(2, $this->inventoryRows($item_id));
        }
    }

    /**
     * Serializes a finish against a held sale cancel.
     */
    public function testFinishAndCancelHaveOneWinner(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $item_id             = $this->createItem(10);
            $line                = $this->line($item_id);
            [$sale_id, $version] = $this->createHeldSale([$line]);
            $results             = $this->runParallelWorkers([
                $this->finishTask($sale_id, $version, [$line]),
                $this->cancelTask($sale_id, $version),
            ]);

            $finish_won = ($results[0]['result'] ?? null) === $sale_id;
            $cancel_won = ($results[1]['result'] ?? null) === 0;
            $this->assertNotSame($finish_won, $cancel_won, json_encode($results));
            $this->assertSame(Sale::HELD_SALE_ENDED, $finish_won ? $results[1]['result'] : $results[0]['result']);

            if ($finish_won) {
                $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
                $this->assertSaleRows($sale_id, 1, 1);
                $this->assertSame('9.000', $this->quantity($item_id));
                $this->assertSame('9.000', $this->inventorySum($item_id));
                $this->assertCount(2, $this->inventoryRows($item_id));
            } else {
                $this->assertSame(CANCELED, $this->saleStatus($sale_id));
                $this->assertSaleRows($sale_id, 1, 1);
                $this->assertSame('10.000', $this->quantity($item_id));
                $this->assertSame('10.000', $this->inventorySum($item_id));
                $this->assertCount(1, $this->inventoryRows($item_id));
            }
        }
    }

    /**
     * Only one of two registers can cancel the same held sale.
     */
    public function testBothRegistersCancelWithOneWinner(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $item_id             = $this->createItem(10);
            [$sale_id, $version] = $this->createHeldSale([$this->line($item_id)]);
            $results             = $this->runParallelWorkers([
                $this->cancelTask($sale_id, $version),
                $this->cancelTask($sale_id, $version),
            ]);

            $this->assertSame([Sale::HELD_SALE_ENDED, 0], $this->sortedResults($results));
            $this->assertSame(CANCELED, $this->saleStatus($sale_id));
            $this->assertSaleRows($sale_id, 1, 1);
            $this->assertSame('10.000', $this->quantity($item_id));
            $this->assertSame('10.000', $this->inventorySum($item_id));
            $this->assertCount(1, $this->inventoryRows($item_id));
        }
    }

    /**
     * A changed and re-held sale rejects the other register's old version.
     */
    public function testReholdWithExtraLineAndPaymentRefusesOldFinish(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $first_item          = $this->createItem(10);
            $second_item         = $this->createItem(8);
            $first_line          = $this->line($first_item);
            [$sale_id, $version] = $this->createHeldSale([$first_line]);
            $updated_lines       = [$first_line, $this->line($second_item, 2)];
            $rehold              = $this->saleTask($sale_id, $version, $updated_lines, SUSPENDED, [
                $this->cashPayment('5.00'),
                $this->cashPayment('2.00'),
            ]);
            $rehold['comment'] = 'Updated on register';
            $results           = $this->runParallelWorkers([
                $rehold,
                $this->finishTask($sale_id, $version, [$first_line]),
            ]);

            if (($results[0]['result'] ?? null) === $sale_id) {
                $this->assertSame(Sale::HELD_SALE_CHANGED, $results[1]['result']);
                $this->assertSame(SUSPENDED, $this->saleStatus($sale_id));
                $this->assertSaleRows($sale_id, 2, 2);
                $this->assertSame('10.000', $this->quantity($first_item));
                $this->assertSame('8.000', $this->quantity($second_item));
                $this->assertSame('10.000', $this->inventorySum($first_item));
                $this->assertSame('8.000', $this->inventorySum($second_item));
                $this->assertCount(1, $this->inventoryRows($first_item));
                $this->assertCount(1, $this->inventoryRows($second_item));
            } else {
                $this->assertSame(Sale::HELD_SALE_ENDED, $results[0]['result']);
                $this->assertSame($sale_id, $results[1]['result']);
                $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
                $this->assertSaleRows($sale_id, 1, 1);
                $this->assertSame('9.000', $this->quantity($first_item));
                $this->assertSame('8.000', $this->quantity($second_item));
                $this->assertSame('9.000', $this->inventorySum($first_item));
                $this->assertSame('8.000', $this->inventorySum($second_item));
                $this->assertCount(2, $this->inventoryRows($first_item));
                $this->assertCount(1, $this->inventoryRows($second_item));
            }
        }
    }

    /**
     * Discarding a held sale through the guarded API serializes with a finish.
     */
    public function testDiscardAndFinishHaveOneWinner(): void
    {
        for ($round = 0; $round < 4; $round++) {
            $item_id             = $this->createItem(10);
            $line                = $this->line($item_id);
            [$sale_id, $version] = $this->createHeldSale([$line]);
            $results             = $this->runParallelWorkers([
                $this->finishTask($sale_id, $version, [$line]),
                $this->cancelTask($sale_id, $version),
            ]);

            $this->assertNotSame(($results[0]['result'] ?? null) === $sale_id, ($results[1]['result'] ?? null) === 0, json_encode($results));
            $this->assertSame(Sale::HELD_SALE_ENDED, ($results[0]['result'] ?? null) === $sale_id ? $results[1]['result'] : $results[0]['result']);
            $this->assertSame(($results[0]['result'] ?? null) === $sale_id ? COMPLETED : CANCELED, $this->saleStatus($sale_id));
            $this->assertSame(($results[0]['result'] ?? null) === $sale_id ? 9 : 10, (int) $this->quantity($item_id));
            $this->assertSame(($results[0]['result'] ?? null) === $sale_id ? 2 : 1, count($this->inventoryRows($item_id)));
            $this->assertSaleRows($sale_id, 1, 1);
        }
    }

    /**
     * Keeps the existing completed-sale delete behavior while checking stock across a finish race.
     */
    public function testSaleDeleteAndFinishKeepInventoryBalanced(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $item_id                = $this->createItem(10);
            $line                   = $this->line($item_id);
            [$sale_id, $version]    = $this->createHeldSale([$line]);
            $delete_task            = $this->workerTask('delete_sale', [], null);
            $delete_task['sale_id'] = $sale_id;
            $results                = $this->runParallelWorkers([
                $this->finishTask($sale_id, $version, [$line]),
                $delete_task,
            ]);

            $this->assertTrue($results[1]['success'] ?? false, json_encode($results));
            $this->assertContains($results[0]['result'] ?? null, [$sale_id, Sale::HELD_SALE_ENDED]);
            $this->assertSame(CANCELED, $this->saleStatus($sale_id));
            $this->assertSaleRows($sale_id, 1, 1);
            $this->assertSame('10.000', $this->quantity($item_id));
            $this->assertSame('10.000', $this->inventorySum($item_id));
            $this->assertSame(($results[0]['result'] ?? null) === $sale_id ? 3 : 1, count($this->inventoryRows($item_id)));
        }
    }

    /**
     * Re-holding identical saved content leaves the other register's version valid.
     */
    public function testReholdWithoutChangesStillAllowsFinish(): void
    {
        $item_id             = $this->createItem(10);
        $line                = $this->line($item_id);
        [$sale_id, $version] = $this->createHeldSale([$line]);
        $reheld              = $this->runParallelWorkers([$this->saleTask($sale_id, $version, [$line], SUSPENDED, [$this->cashPayment('5.00')])]);

        $this->assertSame($sale_id, $reheld[0]['result']);
        $this->assertSame($version, (new Sale())->get_held_sale_version($sale_id));
        $finished = $this->runParallelWorkers([$this->finishTask($sale_id, $version, [$line])]);

        $this->assertSame($sale_id, $finished[0]['result']);
        $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
        $this->assertSaleRows($sale_id, 1, 1);
        $this->assertSame('9.000', $this->quantity($item_id));
        $this->assertSame('9.000', $this->inventorySum($item_id));
        $this->assertCount(2, $this->inventoryRows($item_id));
    }

    /**
     * Second finishes are refused for invoice, work order, quote, and return held-sale types.
     */
    public function testSecondFinishIsRefusedForEveryHeldSaleType(): void
    {
        foreach ([SALE_TYPE_INVOICE, SALE_TYPE_WORK_ORDER, SALE_TYPE_QUOTE, SALE_TYPE_RETURN] as $sale_type) {
            for ($round = 0; $round < 3; $round++) {
                $item_id             = $this->createItem(10);
                $line                = $this->line($item_id, $sale_type === SALE_TYPE_RETURN ? -1 : 1);
                [$sale_id, $version] = $this->createHeldSale([$line], $sale_type);
                $results             = $this->runParallelWorkers([
                    $this->finishTask($sale_id, $version, [$line], $sale_type),
                    $this->finishTask($sale_id, $version, [$line], $sale_type),
                ]);

                $this->assertWinnerAndLoser($results, Sale::HELD_SALE_ENDED);
                $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
                $this->assertSaleRows($sale_id, 1, 1);
                $expected_quantity = $sale_type === SALE_TYPE_RETURN ? '11.000' : '9.000';
                $this->assertSame($expected_quantity, $this->quantity($item_id));
                $this->assertSame($expected_quantity, $this->inventorySum($item_id));
                $this->assertCount(2, $this->inventoryRows($item_id));
            }
        }
    }

    /**
     * Supports the ordinary open, finish, change, re-hold, and cancel flow with whole-sale discounts.
     */
    public function testSingleRegisterLifecycleWorksInBothLayoutsWithDiscount(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            $first_item                                   = $this->createItem(10);
            $first_line                                   = $this->line($first_item);
            [$first_sale, $first_version]                 = $this->createHeldSale([$first_line], SALE_TYPE_POS, '10.00', PERCENT);
            $first_finish                                 = $this->saveSaleTask($first_sale, $first_version, [$first_line], COMPLETED, SALE_TYPE_POS, '10.00', PERCENT);
            $this->assertSame($first_sale, $first_finish);
            $this->assertSame('10.00', (string) (new Sale())->get_sale_discount_data($first_sale)['sale_discount']);
            $this->assertSame('9.000', $this->quantity($first_item));

            $second_item                    = $this->createItem(8);
            $second_line                    = $this->line($second_item, 1, 1);
            [$second_sale, $second_version] = $this->createHeldSale([$first_line], SALE_TYPE_POS, '10.00', PERCENT);
            $changed_lines                  = [$first_line, $second_line];
            $this->assertSame($second_sale, $this->saveSaleTask($second_sale, $second_version, $changed_lines, SUSPENDED, SALE_TYPE_POS, '10.00', PERCENT, 'Changed then held'));
            $changed_version = (new Sale())->get_held_sale_version($second_sale);
            $this->assertNotSame($second_version, $changed_version);
            $this->assertSame($second_sale, $this->saveSaleTask($second_sale, $changed_version, $changed_lines, COMPLETED, SALE_TYPE_POS, '10.00', PERCENT, 'Changed then held'));
            $this->assertSame('8.000', $this->quantity($first_item));
            $this->assertSame('7.000', $this->quantity($second_item));
            $this->assertSame('10.00', (string) (new Sale())->get_sale_discount_data($second_sale)['sale_discount']);

            $third_item                   = $this->createItem(5);
            [$third_sale, $third_version] = $this->createHeldSale([$this->line($third_item)]);
            $this->assertSame(0, (new Sale())->delete_suspended_sale($third_sale, $third_version));
            $this->assertSame(CANCELED, $this->saleStatus($third_sale));
            $this->assertSame('5.000', $this->quantity($third_item));
            $this->assertSame('5.000', $this->inventorySum($third_item));
        }
    }

    /**
     * Changes to saved sale content change the version; sale time does not.
     */
    public function testVersionTracksLinesPaymentsDiscountAndCommentButNotSaleTime(): void
    {
        $item_id   = $this->createItem(10);
        [$sale_id] = $this->createHeldSale([$this->line($item_id)]);
        $sale      = new Sale();
        $version   = $sale->get_held_sale_version($sale_id);
        $sales     = $this->database->prefixTable('sales');
        $items     = $this->database->prefixTable('sales_items');
        $payments  = $this->database->prefixTable('sales_payments');

        $this->database->query('UPDATE `' . $items . '` SET `description` = ? WHERE `sale_id` = ?', ['Changed line', $sale_id]);
        $this->assertNotSame($version, $sale->get_held_sale_version($sale_id));
        $this->database->query('UPDATE `' . $items . '` SET `description` = ? WHERE `sale_id` = ?', ['', $sale_id]);

        $this->database->query('UPDATE `' . $payments . '` SET `payment_amount` = ? WHERE `sale_id` = ?', ['6.00', $sale_id]);
        $this->assertNotSame($version, $sale->get_held_sale_version($sale_id));
        $this->database->query('UPDATE `' . $payments . '` SET `payment_amount` = ? WHERE `sale_id` = ?', ['5.00', $sale_id]);

        $this->database->query('UPDATE `' . $sales . '` SET `sale_discount` = ?, `sale_discount_type` = ? WHERE `sale_id` = ?', ['10.00', PERCENT, $sale_id]);
        $this->assertNotSame($version, $sale->get_held_sale_version($sale_id));
        $this->database->query('UPDATE `' . $sales . '` SET `sale_discount` = NULL, `sale_discount_type` = NULL WHERE `sale_id` = ?', [$sale_id]);

        $this->database->query('UPDATE `' . $sales . '` SET `comment` = ? WHERE `sale_id` = ?', ['Changed comment', $sale_id]);
        $this->assertNotSame($version, $sale->get_held_sale_version($sale_id));
        $this->database->query('UPDATE `' . $sales . '` SET `comment` = ? WHERE `sale_id` = ?', ['Held sale test', $sale_id]);

        foreach (['invoice_number', 'quote_number', 'work_order_number'] as $number) {
            $this->database->query('UPDATE `' . $sales . '` SET `' . $number . '` = ? WHERE `sale_id` = ?', ['held-test-' . $sale_id, $sale_id]);
            $this->assertNotSame($version, $sale->get_held_sale_version($sale_id));
            $this->database->query('UPDATE `' . $sales . '` SET `' . $number . '` = NULL WHERE `sale_id` = ?', [$sale_id]);
        }

        $this->database->query('UPDATE `' . $sales . '` SET `sale_time` = ? WHERE `sale_id` = ?', ['2020-01-02 03:04:05', $sale_id]);
        $this->assertSame($version, $sale->get_held_sale_version($sale_id));
        $this->assertSame(0, $sale->check_held_sale($sale_id));
        $this->assertSame(Sale::HELD_SALE_CHANGED, $sale->check_held_sale($sale_id, ''));
        $this->assertSame(Sale::HELD_SALE_ENDED, $sale->check_held_sale(999999999));
    }

    /**
     * Captures a held sale version before copying it and keeps the quote version for discard.
     */
    public function testSaleLibraryKeepsHeldAndSuspendedVersions(): void
    {
        $item_id             = $this->createItem(10);
        [$sale_id, $version] = $this->createHeldSale([$this->line($item_id)], SALE_TYPE_QUOTE);
        $sale_library        = new Sale_lib();

        $sale_library->copy_entire_sale($sale_id);
        $this->assertSame($version, $sale_library->get_held_version());

        $sale_library->set_suspended_id($sale_id);
        $this->assertSame($version, $sale_library->get_suspended_version());
        $sale_library->clear_all();
        $this->assertNull($sale_library->get_held_version());
        $this->assertSame($version, $sale_library->get_suspended_version());
    }

    /**
     * Converts fixed line and whole-sale discounts only when held POS and quote sales are resumed.
     */
    public function testResumedHeldSalesAndQuotesConvertFixedDiscountsToPercent(): void
    {
        $previous_bcscale = bcscale();
        bcscale(8);

        try {
            foreach ([SALE_TYPE_POS, SALE_TYPE_QUOTE] as $sale_type) {
                $item_id               = $this->createItem(10);
                $line                  = $this->line($item_id);
                $line['discount']      = '1.00';
                $line['discount_type'] = FIXED;
                [$sale_id]             = $this->createHeldSale([$line], $sale_type, '90000.00', FIXED);

                $sale_library = new Sale_lib();
                $sale_library->copy_entire_sale($sale_id);
                $sale_library->convert_fixed_discounts_for_resume();

                $cart = $sale_library->get_cart();
                $this->assertSame('20.00', $cart[1]['discount']);
                $this->assertSame(PERCENT, (int) $cart[1]['discount_type']);
                $this->assertSame('25.00', $sale_library->get_sale_discount());
                $this->assertSame(PERCENT, $sale_library->get_sale_discount_type());
                $this->assertFalse(\App\Libraries\Discount_limit::allows('10.00', $cart[1]['discount']));
                $this->assertFalse(\App\Libraries\Discount_limit::allows('10.00', $sale_library->get_sale_discount()));
                $this->assertSame('4.00000000', $cart[1]['discounted_total']);
                $this->assertSame('1.00', $cart[1]['sale_discount_share']);
                $this->assertSame('3.00000000', $sale_library->get_total(false));
            }
        } finally {
            bcscale($previous_bcscale);
        }
    }

    /**
     * A resumed held return converts its unlinked fixed lines but keeps lines linked to a receipt.
     */
    public function testResumedHeldReturnConvertsOnlyUnlinkedFixedLines(): void
    {
        $previous_bcscale = bcscale();
        bcscale(8);
        $sale_library = new Sale_lib();

        try {
            $sale_library->set_sale_type(SALE_TYPE_RETURN);
            $sale_library->set_cart([
                1 => ['item_id' => 1, 'line' => 1, 'quantity' => '-2', 'price' => '5.00', 'discount' => '1.00', 'discount_type' => FIXED, 'sale_discount_share' => '0.00'],
                2 => ['item_id' => 2, 'line' => 2, 'quantity' => '-1', 'price' => '4.00', 'discount' => '1.00', 'discount_type' => FIXED, 'sale_discount_share' => '0.00', 'return_sale_id' => 7, 'return_line' => 1],
            ]);

            $sale_library->convert_fixed_discounts_for_resume();

            $cart = $sale_library->get_cart();
            $this->assertSame('20.00', $cart[1]['discount']);
            $this->assertSame(PERCENT, (int) $cart[1]['discount_type']);
            $this->assertSame('-8.00000000', $cart[1]['discounted_total']);
            $this->assertSame('1.00', $cart[2]['discount']);
            $this->assertSame(FIXED, (int) $cart[2]['discount_type']);
            $this->assertNull($sale_library->get_sale_discount());
        } finally {
            $sale_library->clear_all();
            bcscale($previous_bcscale);
        }
    }

    /**
     * Refuses stale controller finishes before recording payment or rendering a quote number.
     */
    public function testControllerRefusedFinishKeepsCartAndUsesNoQuoteNumber(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $item_id             = $this->createItem(10);
            $line                = $this->line($item_id);
            [$sale_id, $version] = $this->createHeldSale([$line]);
            $this->assertSame($sale_id, $this->saveSaleTask($sale_id, $version, [$line], COMPLETED));
            $cart             = [1 => ['item_id' => $item_id, 'quantity' => '1', 'price' => '5.00', 'discounted_total' => '5.00']];
            $reload_exception = new RuntimeException('register reload reached');
            $sale_library     = $this->makeControllerSaleLibrary($cart, $sale_id, $version, $reload_exception, ['sale_quote']);
            $sale_library->expects($this->never())->method('clear_all');
            $controller = $this->makeController([], $sale_library, $layout, $reload_exception);
            $token_lib  = $this->createMock(Token_lib::class);
            $token_lib->expects($this->never())->method('render');
            $this->setControllerProperty($controller, 'token_lib', $token_lib);

            $this->invokeUntilReload($controller, $reload_exception, 'postComplete');
            $this->assertSame($cart, $sale_library->get_cart());
            $this->assertSame($sale_id, $sale_library->get_sale_id());
            $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
            $this->assertSame('9.000', $this->quantity($item_id));

            $payment_exception = new RuntimeException('payment reload reached');
            $payment_library   = $this->makeControllerSaleLibrary($cart, $sale_id, $version, $payment_exception, ['sale_quote']);
            $payment_library->expects($this->never())->method('clear_all');
            $payment_library->expects($this->never())->method('add_payment');
            $payment_controller = $this->makeController(['amount_tendered' => '5.00'], $payment_library, $layout, $payment_exception);
            $payments           = ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '1.00']];
            session()->set('sales_payments', $payments);
            $this->invokeUntilReload($payment_controller, $payment_exception, 'postAddPaymentAndComplete');
            $this->assertSame($cart, $payment_library->get_cart());
            $this->assertSame($sale_id, $payment_library->get_sale_id());
            $this->assertSame($payments, session()->get('sales_payments'));
        }
    }

    /**
     * Clears the stale register cart after another register finishes the held sale.
     */
    public function testCancelAfterFinishClearsOnlyThisCart(): void
    {
        $item_id             = $this->createItem(10);
        $line                = $this->line($item_id);
        [$sale_id, $version] = $this->createHeldSale([$line]);
        $this->assertSame($sale_id, $this->saveSaleTask($sale_id, $version, [$line], COMPLETED));
        $cart             = [1 => ['item_id' => $item_id, 'quantity' => '1']];
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->makeControllerSaleLibrary($cart, $sale_id, $version, $reload_exception, ['sale_quote']);
        $sale_library->expects($this->once())->method('clear_all')->willReturnCallback(static function () use (&$cart): void {
            $cart = [];
        });
        $controller = $this->makeController([], $sale_library, 'shop', $reload_exception);

        $this->invokeUntilReload($controller, $reload_exception, 'postCancel');

        $this->assertSame([], $cart);
        $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
        $this->assertSame('9.000', $this->quantity($item_id));
        $this->assertSame(1, $this->database->table('sales_payments')->where('sale_id', $sale_id)->countAllResults());
    }

    /**
     * Does not copy a completed sale from a suspended list left open on another register.
     */
    public function testUnsuspendFinishedSaleOpensNothing(): void
    {
        $item_id             = $this->createItem(10);
        $line                = $this->line($item_id);
        [$sale_id, $version] = $this->createHeldSale([$line]);
        $this->assertSame($sale_id, $this->saveSaleTask($sale_id, $version, [$line], COMPLETED));
        $cart             = [1 => ['item_id' => 999, 'quantity' => '1']];
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->makeControllerSaleLibrary($cart, NEW_ENTRY, null, $reload_exception, []);
        $sale_library->expects($this->once())->method('clear_all')->willReturnCallback(static function () use (&$cart): void {
            $cart = [];
        });
        $sale_library->expects($this->never())->method('copy_entire_sale');
        $controller = $this->makeController(['suspended_sale_id' => (string) $sale_id], $sale_library, 'restaurant', $reload_exception);

        $this->invokeUntilReload($controller, $reload_exception, 'postUnsuspend');

        $this->assertSame([], $cart);
        $this->assertSame(COMPLETED, $this->saleStatus($sale_id));
        $this->assertSame('9.000', $this->quantity($item_id));
    }

    /**
     * A discard opened before a change leaves the re-held sale alone.
     */
    public function testDiscardRefusesAChangedHeldSale(): void
    {
        $item_id             = $this->createItem(10);
        [$sale_id, $version] = $this->createHeldSale([$this->line($item_id)]);
        $this->database->table('sales')->where('sale_id', $sale_id)->update(['comment' => 'Changed on another register']);
        $reload_exception = new RuntimeException('register reload reached');
        $sale_library     = $this->makeControllerSaleLibrary([], NEW_ENTRY, null, $reload_exception, []);
        $sale_library->method('get_suspended_id')->willReturn($sale_id);
        $sale_library->method('get_suspended_version')->willReturn($version);
        $controller = $this->makeController([], $sale_library, 'shop', $reload_exception);

        $this->invokeUntilReload($controller, $reload_exception, 'getDiscardSuspendedSale');

        $this->assertSame(SUSPENDED, $this->saleStatus($sale_id));
        $this->assertSame('Changed on another register', (string) $this->database->table('sales')->select('comment')->where('sale_id', $sale_id)->get()->getRow()->comment);
        $this->assertSame('10.000', $this->quantity($item_id));
        $this->assertCount(1, $this->inventoryRows($item_id));
    }

    private function createItem(float $quantity): int
    {
        $item_data = [
            'name'                  => 'Held sale race fixture',
            'category'              => 'Held sale race',
            'supplier_id'           => null,
            'item_number'           => 'held-sale-' . bin2hex(random_bytes(5)),
            'description'           => 'Held sale two-register test',
            'cost_price'            => '1.00',
            'unit_price'            => '5.00',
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
            throw new RuntimeException('Unable to create a held-sale test item.');
        }

        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;
        $this->database->table('item_quantities')->insert([
            'item_id'     => $item_id,
            'location_id' => $this->location_id,
            'quantity'    => $quantity,
        ]);
        (new Inventory())->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_items'     => $item_id,
            'trans_user'      => $this->employee_id,
            'trans_location'  => $this->location_id,
            'trans_comment'   => 'Held sale test starting stock',
            'trans_inventory' => $quantity,
        ], false);

        return $item_id;
    }

    private function line(int $item_id, float $quantity = 1, int $line = 1): array
    {
        return [
            'item_id'     => $item_id,
            'line'        => $line,
            'quantity'    => $quantity,
            'price'       => '5.00',
            'cost_price'  => '1.00',
            'location_id' => $this->location_id,
        ];
    }

    private function createHeldSale(array $lines, int $sale_type = SALE_TYPE_POS, ?string $discount = null, ?int $discount_type = null): array
    {
        $sale_id = $this->saveSaleTask(NEW_ENTRY, null, $lines, SUSPENDED, $sale_type, $discount, $discount_type, 'Held sale test');
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return [$sale_id, (new Sale())->get_held_sale_version($sale_id)];
    }

    private function saveSaleTask(
        int $sale_id,
        ?string $version,
        array $lines,
        int $status,
        int $sale_type = SALE_TYPE_POS,
        ?string $discount = null,
        ?int $discount_type = null,
        string $comment = 'Held sale test',
        ?array $payments = null,
    ): int {
        $cart = [];

        foreach ($lines as $index => $line) {
            $cart[$index + 1] = [
                'item_id'             => $line['item_id'],
                'line'                => $index + 1,
                'description'         => (string) ($line['description'] ?? ''),
                'serialnumber'        => (string) ($line['serialnumber'] ?? ''),
                'quantity'            => $line['quantity'],
                'receiving_quantity'  => 1,
                'discount'            => (string) ($line['discount'] ?? '0.00'),
                'discount_type'       => (int) ($line['discount_type'] ?? PERCENT),
                'sale_discount_share' => '0.00',
                'cost_price'          => $line['cost_price'],
                'price'               => $line['price'],
                'item_location'       => $line['location_id'],
                'print_option'        => 0,
            ];
        }

        $status_value = (string) $status;
        $taxes        = [[], []];
        $payment_rows = $payments ?? [$this->cashPayment('5.00')];

        return (new Sale())->save_value(
            $sale_id,
            $status_value,
            $cart,
            NEW_ENTRY,
            $this->employee_id,
            $comment,
            null,
            null,
            null,
            $sale_type,
            $payment_rows,
            null,
            $taxes,
            null,
            null,
            $discount,
            $discount_type,
            $version,
        );
    }

    private function cashPayment(string $amount): array
    {
        return [
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $amount,
            'cash_refund'     => 0,
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ];
    }

    private function workerTask(string $operation, array $lines, ?int $item_id = null): array
    {
        return [
            'operation'         => $operation,
            'lines'             => $lines,
            'item_id'           => $item_id,
            'employee_id'       => $this->employee_id,
            'lbp_exchange_rate' => '0',
            'quantity_decimals' => 3,
            'location_id'       => $this->location_id,
        ];
    }

    private function saleTask(int $sale_id, ?string $version, array $lines, int $status, array $payments): array
    {
        return array_merge($this->workerTask('sale', $lines), [
            'sale_id'      => $sale_id,
            'held_version' => $version,
            'sale_status'  => $status,
            'sale_type'    => SALE_TYPE_POS,
            'payments'     => $payments,
            'comment'      => 'Held sale test',
        ]);
    }

    private function finishTask(int $sale_id, ?string $version, array $lines, int $sale_type = SALE_TYPE_POS): array
    {
        $task              = $this->saleTask($sale_id, $version, $lines, COMPLETED, [$this->cashPayment('5.00')]);
        $task['sale_type'] = $sale_type;

        return $task;
    }

    private function cancelTask(int $sale_id, ?string $version): array
    {
        $task                 = $this->workerTask('cancel_held', []);
        $task['sale_id']      = $sale_id;
        $task['held_version'] = $version;

        return $task;
    }

    private function runParallelWorkers(array $tasks): array
    {
        $launch_lock = 'ospos_held_go_' . bin2hex(random_bytes(8));
        $ready_locks = [];
        $processes   = [];
        $this->assertSame(1, (int) $this->database->query('SELECT GET_LOCK(?, 0) AS acquired', [$launch_lock])->getRow()->acquired);

        foreach ($tasks as $index => $task) {
            $ready_locks[$index] = $launch_lock . '_r' . $index;
            $task['launch_lock'] = $launch_lock;
            $task['ready_lock']  = $ready_locks[$index];
            $command             = [PHP_BINARY, TESTPATH . '_support/StockSafetyWorker.php', base64_encode(json_encode($task, JSON_THROW_ON_ERROR))];
            $pipes               = [];
            $process             = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOTPATH);
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start a held-sale worker process.');
            }

            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $processes[$index] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        }

        $deadline = microtime(true) + 20;

        do {
            $ready_count = 0;

            foreach ($ready_locks as $ready_lock) {
                $owner = $this->database->query('SELECT IS_USED_LOCK(?) AS owner', [$ready_lock])->getRow()->owner;
                $ready_count += $owner === null ? 0 : 1;
            }
            if ($ready_count === count($tasks)) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->assertSame(count($tasks), $ready_count, 'Every held-sale worker must reach the launch barrier.');
        $this->database->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);

        $deadline = microtime(true) + 45;
        $running  = array_fill_keys(array_keys($processes), true);

        while ($running !== [] && microtime(true) < $deadline) {
            foreach (array_keys($running) as $index) {
                $entry = &$processes[$index];
                $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                $status = proc_get_status($entry['process']);
                if (! $status['running']) {
                    $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                    $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                    fclose($entry['pipes'][1]);
                    fclose($entry['pipes'][2]);
                    proc_close($entry['process']);
                    unset($running[$index]);
                }
                unset($entry);
            }
            usleep(10_000);
        }

        $this->assertSame([], $running, 'Held-sale worker processes must finish before the timeout.');
        $results = [];

        foreach ($processes as $entry) {
            preg_match('/RESULT:(\{[^\n]*\})/', $entry['stdout'], $match);
            $results[] = isset($match[1]) ? json_decode($match[1], true) : ['error' => $entry['stderr'] . $entry['stdout']];
        }

        return $results;
    }

    private function assertWinnerAndLoser(array $results, int $loser_result): void
    {
        $successes = array_values(array_filter($results, static fn (array $result): bool => ($result['result'] ?? 0) > 0));
        $failures  = array_values(array_filter($results, static fn (array $result): bool => ($result['result'] ?? 0) < 0));
        $this->assertCount(1, $successes, json_encode($results));
        $this->assertCount(1, $failures, json_encode($results));
        $this->assertSame($loser_result, $failures[0]['result']);
    }

    private function sortedResults(array $results): array
    {
        $values = array_column($results, 'result');
        sort($values, SORT_NUMERIC);

        return $values;
    }

    private function assertSaleRows(int $sale_id, int $line_count, int $payment_count): void
    {
        $this->assertSame($line_count, $this->database->table('sales_items')->where('sale_id', $sale_id)->countAllResults());
        $this->assertSame($payment_count, $this->database->table('sales_payments')->where('sale_id', $sale_id)->countAllResults());
    }

    private function saleStatus(int $sale_id): int
    {
        return (int) $this->database->table('sales')->select('sale_status')->where('sale_id', $sale_id)->get()->getRow()->sale_status;
    }

    private function quantity(int $item_id): string
    {
        $row = $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $this->location_id)->get()->getRow();

        return number_format((float) ($row->quantity ?? 0), 3, '.', '');
    }

    private function inventorySum(int $item_id): string
    {
        $sum = $this->database->table('inventory')->selectSum('trans_inventory', 'quantity')->where('trans_items', $item_id)->where('trans_location', $this->location_id)->get()->getRow()->quantity;

        return number_format((float) $sum, 3, '.', '');
    }

    private function inventoryRows(int $item_id): array
    {
        return $this->database->table('inventory')->select('trans_inventory')->where('trans_items', $item_id)->orderBy('trans_id', 'asc')->get()->getResultArray();
    }

    private function makeControllerSaleLibrary(array $cart, int $sale_id, ?string $version, RuntimeException $reload_exception, array $modes): Sale_lib
    {
        $sale_library = $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_mode', 'get_sale_id', 'get_held_version', 'get_dinner_table', 'get_suspended_id', 'get_suspended_version', 'reset_cash_rounding', 'clear_all', 'copy_entire_sale', 'add_payment'])
            ->getMock();
        $sale_library->method('get_cart')->willReturn($cart);
        $sale_library->method('get_mode')->willReturn($modes[0] ?? 'sale');
        $sale_library->method('get_sale_id')->willReturn($sale_id);
        $sale_library->method('get_held_version')->willReturn($version);
        $sale_library->method('get_dinner_table')->willReturn(null);
        $sale_library->method('reset_cash_rounding')->willThrowException($reload_exception);

        return $sale_library;
    }

    private function makeController(array $post, Sale_lib $sale_library, string $layout, RuntimeException $reload_exception): SalesController
    {
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/sales/test'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(true);

        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'session', session());
        $this->setControllerProperty($controller, 'sale_lib', $sale_library);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'sale', new Sale());
        $this->setControllerProperty($controller, 'tax_lib', new Tax_lib());
        $this->setControllerProperty($controller, 'config', array_merge(config(OSPOS::class)->settings, [
            'till_layout'         => $layout,
            'dateformat'          => 'Y-m-d',
            'dinner_table_enable' => false,
            'currency_decimals'   => 2,
            'lbp_exchange_rate'   => '90000',
        ]));
        session()->set('person_id', $this->employee_id);
        session()->set('sale_id', $sale_library->get_sale_id());

        return $controller;
    }

    private function invokeUntilReload(SalesController $controller, RuntimeException $reload_exception, string $action): void
    {
        try {
            $controller->{$action}();
        } catch (RuntimeException $exception) {
            $this->assertSame($reload_exception, $exception);

            return;
        }

        $this->fail('The controller action did not reach its register reload.');
    }

    private function setControllerProperty(SalesController $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass(SalesController::class))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}
