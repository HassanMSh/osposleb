<?php

namespace Tests;

use App\Controllers\Items as ItemsController;
use App\Libraries\Sale_lib;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Receiving;
use App\Models\Sale;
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
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Exercises stock and average-cost writes across real database connections.
 *
 * @internal
 */
final class MultiRegisterStockSafetyDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $sale_ids           = [];
    private array $receiving_ids      = [];
    private array $customer_ids       = [];
    private array $package_ids        = [];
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
            'receiving_calculate_average_price' => true,
            'receiving_cost_includes_vat'       => false,
            'quantity_decimals'                 => 3,
            'currency_decimals'                 => 2,
            'lbp_exchange_rate'                 => '90000',
            'till_layout'                       => 'shop',
            'use_destination_based_tax'         => false,
            'barcode_generate_if_empty'         => '0',
            'customer_reward_enable'            => false,
        ]);
        $item_model = new Item();
        $model_db   = (new ReflectionClass($item_model))->getProperty('db')->getValue($item_model);
        $this->assertSame($this->database, $model_db);
        $this->saved_person_id = session()->get('person_id');
        session()->set('person_id', $this->employee_id);
        $_POST  = [];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();
            $this->database->resetTransStatus();

            if ($this->receiving_ids !== []) {
                $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $this->receiving_ids)->delete();
                $this->database->table('receivings_items')->whereIn('receiving_id', $this->receiving_ids)->delete();
                $this->database->table('receivings')->whereIn('receiving_id', $this->receiving_ids)->delete();
            }

            if ($this->sale_ids !== []) {
                $this->database->table('customers_points')->whereIn('sale_id', $this->sale_ids)->delete();

                foreach (['sales_reward_points', 'sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->sale_ids)->delete();
                }
            }

            if ($this->customer_ids !== []) {
                $this->database->table('customers_points')->whereIn('person_id', $this->customer_ids)->delete();
                $this->database->table('customers')->whereIn('person_id', $this->customer_ids)->delete();
                $this->database->table('people')->whereIn('person_id', $this->customer_ids)->delete();
            }

            if ($this->package_ids !== []) {
                $this->database->table('customers_packages')->whereIn('package_id', $this->package_ids)->delete();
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

        $_POST               = [];
        $_FILES              = [];
        $this->database      = null;
        $this->item_ids      = [];
        $this->sale_ids      = [];
        $this->receiving_ids = [];
        $this->customer_ids  = [];
        $this->package_ids   = [];
        parent::tearDown();
    }

    /**
     * Repeats concurrent sales while both workers wait at the item's foreign-key lock.
     */
    public function testParallelSalesSerializeSameItem(): void
    {
        for ($round = 0; $round < 8; $round++) {
            $item_id = $this->createItem('1.00', 10, true);
            $tasks   = [
                $this->workerTask('sale', [['item_id' => $item_id, 'quantity' => 1, 'price' => '5.00', 'location_id' => $this->location_id]]),
                $this->workerTask('sale', [['item_id' => $item_id, 'quantity' => 1, 'price' => '5.00', 'location_id' => $this->location_id]]),
            ];
            $results = $this->runParallelWorkers($tasks, $item_id);

            foreach ($results as $result) {
                $this->assertGreaterThan(0, $result['sale_id'] ?? 0, json_encode($result));
                $this->sale_ids[] = (int) $result['sale_id'];
            }

            $this->assertSame('8.000', $this->quantity($item_id));
            $this->assertSame('8.000', $this->inventorySum($item_id));
        }
    }

    /**
     * Runs a sale and a receiving together and accepts either valid serial average-cost result.
     */
    public function testSaleDuringReceivingKeepsStockAndAverageCost(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $item_id = $this->createItem('2.00', 10, true);
            $results = $this->runParallelWorkers([
                $this->workerTask('sale', [['item_id' => $item_id, 'quantity' => 1, 'price' => '7.00', 'location_id' => $this->location_id]]),
                $this->workerTask('receiving', [['item_id' => $item_id, 'quantity' => 2, 'price' => '5.00', 'location_id' => $this->location_id]]),
            ], $item_id);

            $this->sale_ids[]      = (int) ($results[0]['sale_id'] ?? 0);
            $this->receiving_ids[] = (int) ($results[1]['receiving_id'] ?? 0);
            $this->assertGreaterThan(0, $this->sale_ids[array_key_last($this->sale_ids)]);
            $this->assertGreaterThan(0, $this->receiving_ids[array_key_last($this->receiving_ids)]);
            $this->assertSame('11.000', $this->quantity($item_id));
            $this->assertContains($this->cost($item_id), ['2.50', '2.55']);
            $this->assertSame('11.000', $this->inventorySum($item_id));
        }
    }

    /**
     * Locks opposite cart orders by item ID so neither completed sale deadlocks.
     */
    public function testOppositeCartOrdersBothComplete(): void
    {
        for ($round = 0; $round < 5; $round++) {
            $first_id  = $this->createItem('1.00', 10, true);
            $second_id = $this->createItem('1.00', 10, true);
            $forward   = [
                ['item_id' => $first_id, 'quantity' => 1, 'price' => '3.00', 'location_id' => $this->location_id],
                ['item_id' => $second_id, 'quantity' => 1, 'price' => '4.00', 'location_id' => $this->location_id],
            ];
            $reverse = array_reverse($forward);
            $results = $this->runParallelWorkers([
                $this->workerTask('sale', $forward),
                $this->workerTask('sale', $reverse),
            ]);

            foreach ($results as $result) {
                $this->assertGreaterThan(0, $result['sale_id'] ?? 0, json_encode($result));
                $this->sale_ids[] = (int) $result['sale_id'];
            }

            $this->assertSame('8.000', $this->quantity($first_id));
            $this->assertSame('8.000', $this->quantity($second_id));
            $this->assertSame('8.000', $this->inventorySum($first_id));
            $this->assertSame('8.000', $this->inventorySum($second_id));
        }
    }

    /**
     * Adds a return and a fractional receiving to a location with no quantity row.
     */
    public function testReturnsFirstQuantityRowAndDecimalInventoryStayInStep(): void
    {
        $item_id = $this->createItem('1.00', 0, false);
        $results = $this->runParallelWorkers([
            $this->workerTask('sale', [['item_id' => $item_id, 'quantity' => -0.5, 'price' => '2.00', 'location_id' => $this->location_id]]),
            $this->workerTask('receiving', [['item_id' => $item_id, 'quantity' => 2.5, 'price' => '3.00', 'location_id' => $this->location_id]]),
        ]);

        $this->sale_ids[]      = (int) ($results[0]['sale_id'] ?? 0);
        $this->receiving_ids[] = (int) ($results[1]['receiving_id'] ?? 0);
        $this->assertGreaterThan(0, $this->sale_ids[array_key_last($this->sale_ids)]);
        $this->assertGreaterThan(0, $this->receiving_ids[array_key_last($this->receiving_ids)]);
        $this->assertSame('3.000', $this->quantity($item_id));
        $this->assertSame('3.000', $this->inventorySum($item_id));
        $this->assertSame(1, $this->database->table('item_quantities')->where('item_id', $item_id)->where('location_id', $this->location_id)->countAllResults());
    }

    /**
     * Serializes two cost-changing receipts and confirms the final average matches a valid serial result.
     */
    public function testParallelReceivingsUseCurrentAverageForEveryLine(): void
    {
        for ($round = 0; $round < 5; $round++) {
            $item_id = $this->createItem('1.00', 10, true);
            $results = $this->runParallelWorkers([
                $this->workerTask('receiving', [['item_id' => $item_id, 'quantity' => 2.5, 'price' => '2.00', 'location_id' => $this->location_id]]),
                $this->workerTask('receiving', [['item_id' => $item_id, 'quantity' => 5, 'price' => '4.00', 'location_id' => $this->location_id]]),
            ], $item_id);

            foreach ($results as $result) {
                $this->assertGreaterThan(0, $result['receiving_id'] ?? 0, json_encode($result));
                $this->receiving_ids[] = (int) $result['receiving_id'];
            }

            $this->assertSame('17.500', $this->quantity($item_id));
            $this->assertSame('2.00', $this->cost($item_id));
            $this->assertSame('17.500', $this->inventorySum($item_id));
        }
    }

    /**
     * Keeps the existing sequential average when one receiving contains the same item twice.
     */
    public function testSameItemOnTwoReceivingLinesUsesUpdatedAverageForSecondLine(): void
    {
        $item_id = $this->createItem('1.00', 10, true);
        $cart    = [
            1 => $this->receivingLine($item_id, 2, '2.00', 1),
            2 => $this->receivingLine($item_id, 3, '4.00', 2),
        ];
        $receiving_id = (new Receiving())->save_value($cart, null, $this->employee_id, 'Two-line average test', 'two-line-average-test', 'Cash');
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;

        $lines = $this->database->table('receivings_items')->where('receiving_id', $receiving_id)->orderBy('line', 'asc')->get()->getResultArray();
        $this->assertSame('1.00', (string) $lines[0]['item_cost_price']);
        $this->assertSame('1.17', (string) $lines[1]['item_cost_price']);
        $this->assertEqualsWithDelta(1.73, (float) $this->cost($item_id), 0.01);
        $this->assertSame('15.000', $this->quantity($item_id));
        $this->assertSame('15.000', $this->inventorySum($item_id));
    }

    /**
     * Locks a completed sale and receiving before two workers attempt to delete each record.
     */
    public function testParallelDeletesReturnStockOnce(): void
    {
        $sale_item = $this->createItem('1.00', 10, true);
        $sale_id   = $this->createSale($sale_item, 2);
        $this->assertSame('8.000', $this->quantity($sale_item));
        $delete_sales = $this->runParallelWorkers([
            $this->deleteTask('delete_sale', $sale_id),
            $this->deleteTask('delete_sale', $sale_id),
        ]);
        $this->assertTrue($delete_sales[0]['success']);
        $this->assertTrue($delete_sales[1]['success']);
        $this->assertSame('10.000', $this->quantity($sale_item));
        $this->assertSame('10.000', $this->inventorySum($sale_item));

        $receiving_item = $this->createItem('1.00', 0, true);
        $receiving_id   = $this->createReceiving($receiving_item, 2.5, '2.00');
        $this->assertSame('2.500', $this->quantity($receiving_item));
        $delete_receivings = $this->runParallelWorkers([
            $this->deleteTask('delete_receiving', $receiving_id),
            $this->deleteTask('delete_receiving', $receiving_id),
        ]);
        $this->assertTrue($delete_receivings[0]['success']);
        $this->assertTrue($delete_receivings[1]['success']);
        $this->assertSame('0.000', $this->quantity($receiving_item));
        $this->assertSame('0.000', $this->inventorySum($receiving_item));
    }

    /**
     * The Items list joins the stock rows, so a new item saved with no stock must still get one.
     */
    public function testNewItemWithoutStockStillGetsItsStockRow(): void
    {
        $template = $this->createItem('1.00', 0, true);
        $post     = array_merge($this->itemPost($template, 0, 0, 0, 90_000), ['item_number' => '', 'low_sell_item_id' => null]);
        $result   = $this->saveItem(NEW_ENTRY, $post, 'shop');

        $this->assertTrue($result['success'], json_encode($result));
        $this->item_ids[] = (int) $result['id'];
        $this->assertSame('0.000', $this->quantity((int) $result['id']));
        $this->assertCount(1, $this->inventoryRows((int) $result['id']));
    }

    /**
     * Deleting the newest sale must not block or fail new sales of the same item, whose lines go right after it.
     */
    public function testDeletingTheNewestSaleDuringNewSalesDoesNotDeadlock(): void
    {
        $item_id  = $this->createItem('1.00', 100, true);
        $expected = 100;

        for ($round = 0; $round < 12; $round++) {
            $sale_id = $this->createSale($item_id, 1);
            $results = $this->runParallelWorkers([
                $this->deleteTask('delete_sale', $sale_id),
                $this->workerTask('sale', [['item_id' => $item_id, 'quantity' => 1, 'price' => '2.00', 'location_id' => $this->location_id]]),
                $this->workerTask('sale', [['item_id' => $item_id, 'quantity' => 1, 'price' => '2.00', 'location_id' => $this->location_id]]),
            ]);
            $expected -= 2;
            array_push($this->sale_ids, ...array_filter(array_column($results, 'sale_id'), static fn (int $id): bool => $id > 0));
            $this->assertTrue($results[0]['success'] ?? false, json_encode($results));
            $this->assertGreaterThan(0, $results[1]['sale_id'] ?? 0, json_encode($results));
            $this->assertGreaterThan(0, $results[2]['sale_id'] ?? 0, json_encode($results));
        }

        $this->assertSame($expected . '.000', $this->quantity($item_id));
        $this->assertSame($expected . '.000', $this->inventorySum($item_id));
    }

    /**
     * Two tills finishing two held sales clear and rewrite neighbouring rows, and both must be saved.
     */
    public function testFinishingTwoHeldSalesTogetherDoesNotDeadlock(): void
    {
        $first_item  = $this->createItem('1.00', 100, true);
        $second_item = $this->createItem('1.00', 100, true);

        for ($round = 0; $round < 12; $round++) {
            $first_sale  = $this->createSale($first_item, 1, SUSPENDED);
            $second_sale = $this->createSale($second_item, 1, SUSPENDED);
            $results     = $this->runParallelWorkers([
                ['sale_id' => $first_sale] + $this->workerTask('sale', [['item_id' => $first_item, 'quantity' => 1, 'price' => '2.00', 'location_id' => $this->location_id]]),
                ['sale_id' => $second_sale] + $this->workerTask('sale', [['item_id' => $second_item, 'quantity' => 1, 'price' => '2.00', 'location_id' => $this->location_id]]),
            ]);
            $this->assertSame([$first_sale, $second_sale], array_column($results, 'sale_id'), json_encode($results));
        }

        $this->assertSame('88.000', $this->quantity($first_item));
        $this->assertSame('88.000', $this->quantity($second_item));
    }

    /**
     * Two receiving lists in opposite order and a receiving of the same items must all finish.
     */
    public function testDeletingReceivingListsDuringReceivingDoesNotDeadlock(): void
    {
        $first_item  = $this->createItem('1.00', 0, true);
        $second_item = $this->createItem('1.00', 0, true);

        for ($round = 0; $round < 8; $round++) {
            $later   = $this->createReceiving($second_item, 2.5, '2.00');
            $earlier = $this->createReceiving($first_item, 2.5, '2.00');
            $results = $this->runParallelWorkers([
                ['receiving_ids' => [$later, $earlier]] + $this->deleteTask('delete_receiving_list', 0),
                ['receiving_ids' => [$earlier, $later]] + $this->deleteTask('delete_receiving_list', 0),
                $this->workerTask('receiving', [['item_id' => $second_item, 'quantity' => 1, 'price' => '2.00', 'location_id' => $this->location_id], ['item_id' => $first_item, 'quantity' => 1, 'price' => '2.00', 'location_id' => $this->location_id]]),
            ]);
            array_push($this->receiving_ids, ...array_filter(array_column($results, 'receiving_id'), static fn (int $id): bool => $id > 0));
            $this->assertTrue($results[0]['success'] ?? false, json_encode($results));
            $this->assertTrue($results[1]['success'] ?? false, json_encode($results));
            $this->assertGreaterThan(0, $results[2]['receiving_id'] ?? 0, json_encode($results));
        }

        $this->assertSame('8.000', $this->quantity($first_item));
        $this->assertSame('8.000', $this->quantity($second_item));
        $this->assertSame('8.000', $this->inventorySum($first_item));
    }

    /**
     * Proves a worker waits on an item lock and then sees the committed quantity.
     */
    public function testLockWaitThenReadsCommittedQuantity(): void
    {
        $item_id = $this->createItem('1.00', 5, true);
        $result  = $this->runParallelWorkers([
            $this->workerTask('locked_read', [], $item_id),
        ], $item_id, 12);

        $this->assertTrue($result['blocked']);
        $this->assertArrayHasKey('quantity', $result['workers'][0], json_encode($result['workers'][0]));
        $this->assertSame('12.000', $result['workers'][0]['quantity']);
    }

    public function testMultiItemSaleDoesNotDeadlockWhenLockedItemIsUpdated(): void
    {
        $item_ids = [
            $this->createItem('1.00', 100, true),
            $this->createItem('1.00', 100, true),
            $this->createItem('1.00', 100, true),
        ];
        $lines = array_map(fn (int $item_id): array => [
            'item_id'     => $item_id,
            'quantity'    => 1,
            'price'       => '5.00',
            'location_id' => $this->location_id,
        ], $item_ids);
        $result = $this->runParallelWorkers([
            $this->workerTask('sale', $lines),
        ], $item_ids[0], null, fn (): bool => $this->database->table('items')->where('item_id', $item_ids[0])->update(['deleted' => 0]));

        $this->assertTrue($result['blocked']);
        $this->assertTrue($result['during_lock_wait'], json_encode($result['during_lock_wait_error']));
        $this->assertTrue($result['committed'], json_encode($result['during_lock_wait_error']));
        $this->assertGreaterThan(0, $result['workers'][0]['sale_id'] ?? 0, json_encode($result['workers'][0]));
        $this->sale_ids[] = (int) $result['workers'][0]['sale_id'];

        foreach ($item_ids as $item_id) {
            $this->assertSame('99.000', $this->quantity($item_id));
            $this->assertSame('99.000', $this->inventorySum($item_id));
        }
    }

    public function testItemCostSaveDoesNotDeadlockWithMultiItemSale(): void
    {
        $item_ids = [
            $this->createItem('1.00', 100, true),
            $this->createItem('1.00', 100, true),
            $this->createItem('1.00', 100, true),
        ];
        $lines = array_map(fn (int $item_id): array => [
            'item_id'     => $item_id,
            'quantity'    => 1,
            'price'       => '5.00',
            'location_id' => $this->location_id,
        ], $item_ids);
        $result = $this->runParallelWorkers([
            $this->workerTask('sale', $lines),
        ], $item_ids[0], null, static function () use ($item_ids): bool {
            $item_data = ['cost_price' => '2.00'];

            return (new Item())->save_value($item_data, $item_ids[0], true);
        });

        $this->assertTrue($result['blocked']);
        $this->assertTrue($result['during_lock_wait'], json_encode($result['during_lock_wait_error']));
        $this->assertTrue($result['committed'], json_encode($result['during_lock_wait_error']));
        $this->assertGreaterThan(0, $result['workers'][0]['sale_id'] ?? 0, json_encode($result['workers'][0]));
        $this->sale_ids[] = (int) $result['workers'][0]['sale_id'];
        $this->assertSame('2.00', $this->cost($item_ids[0]));

        foreach ($item_ids as $item_id) {
            $this->assertSame('99.000', $this->quantity($item_id));
            $this->assertSame('99.000', $this->inventorySum($item_id));
        }
    }

    public function testParallelOneLineReturnsAndMultiLineSalesKeepStockInBothTillLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $first_item  = $this->createItem('1.00', 30, true);
            $second_item = $this->createItem('1.00', 30, true);

            for ($round = 0; $round < 5; $round++) {
                $source_sale = $this->createSale($first_item, 1);
                $return_task = $this->workerTask('sale', [[
                    'item_id'        => $first_item,
                    'quantity'       => -1,
                    'price'          => '5.00',
                    'location_id'    => $this->location_id,
                    'return_sale_id' => $source_sale,
                    'return_line'    => 1,
                ]]);
                $return_task['sale_type']   = SALE_TYPE_RETURN;
                $return_task['till_layout'] = $layout;
                $multi_sale_task            = $this->workerTask('sale', [
                    ['item_id' => $first_item, 'quantity' => 1, 'price' => '5.00', 'location_id' => $this->location_id],
                    ['item_id' => $second_item, 'quantity' => 1, 'price' => '5.00', 'location_id' => $this->location_id],
                ]);
                $multi_sale_task['till_layout'] = $layout;
                $results                        = $this->runParallelWorkers([$return_task, $multi_sale_task]);

                foreach ($results as $result) {
                    $this->assertGreaterThan(0, $result['sale_id'] ?? 0, json_encode($result));
                    $this->sale_ids[] = (int) $result['sale_id'];
                }
            }

            $this->assertSame('25.000', $this->quantity($first_item), $layout);
            $this->assertSame('25.000', $this->quantity($second_item), $layout);
            $this->assertSame('25.000', $this->inventorySum($first_item), $layout);
            $this->assertSame('25.000', $this->inventorySum($second_item), $layout);
        }
    }

    public function testReturningDeletedItemRestoresItAndItsStock(): void
    {
        $item_id     = $this->createItem('1.00', 10, true);
        $source_sale = $this->createSale($item_id, 1);
        $this->assertTrue((new Item())->delete($item_id));
        $return_result = $this->runParallelWorkers([[
            'sale_type' => SALE_TYPE_RETURN,
        ] + $this->workerTask('sale', [[
            'item_id'        => $item_id,
            'quantity'       => -1,
            'price'          => '5.00',
            'location_id'    => $this->location_id,
            'return_sale_id' => $source_sale,
            'return_line'    => 1,
        ]])]);

        $this->assertGreaterThan(0, $return_result[0]['sale_id'] ?? 0, json_encode($return_result[0]));
        $this->sale_ids[] = (int) $return_result[0]['sale_id'];
        $deleted          = $this->database->table('items')->select('deleted')->where('item_id', $item_id)->get()->getRow()->deleted;
        $this->assertSame(0, (int) $deleted);
        $this->assertSame('1.000', $this->quantity($item_id));
        $this->assertSame('1.000', $this->inventorySum($item_id));
    }

    public function testParallelRewardSalesForOneCustomerKeepEveryPoint(): void
    {
        config(OSPOS::class)->settings['customer_reward_enable'] = true;
        $customer_id                                             = $this->createRewardCustomer(10);
        $first_item                                              = $this->createItem('1.00', 20, true);
        $second_item                                             = $this->createItem('1.00', 20, true);

        for ($round = 0; $round < 8; $round++) {
            $tasks = [];

            foreach ([$first_item, $second_item] as $item_id) {
                $task = $this->workerTask('sale', [[
                    'item_id'     => $item_id,
                    'quantity'    => 1,
                    'price'       => '10.00',
                    'location_id' => $this->location_id,
                ]]);
                $task['customer_id']            = $customer_id;
                $task['customer_reward_enable'] = true;
                $task['payments']               = [[
                    'payment_type'   => 'Cash',
                    'payment_amount' => '10.00',
                ]];
                $tasks[] = $task;
            }

            $results = $this->runParallelWorkers($tasks);

            foreach ($results as $result) {
                $this->assertGreaterThan(0, $result['sale_id'] ?? 0, json_encode($result));
                $this->sale_ids[] = (int) $result['sale_id'];
            }

            $points = $this->database->table('customers')->select('points')->where('person_id', $customer_id)->get()->getRow()->points;
            $this->assertSame(($round + 1) * 2, (int) $points);
        }

        $this->assertSame('12.000', $this->quantity($first_item));
        $this->assertSame('12.000', $this->quantity($second_item));
        $this->assertSame('12.000', $this->inventorySum($first_item));
        $this->assertSame('12.000', $this->inventorySum($second_item));
        $this->assertSame(16, $this->database->table('sales_reward_points')->whereIn('sale_id', $this->sale_ids)->countAllResults());
    }

    public function testUpdateMultipleWaitsBeforeChangingSeveralItems(): void
    {
        $item_ids = [
            $this->createItem('1.00', 0, false),
            $this->createItem('1.00', 0, false),
            $this->createItem('1.00', 0, false),
        ];
        $result = $this->runParallelWorkers(
            [[
                'item_ids'  => $item_ids,
                'item_data' => ['name' => 'Multi item update fixture'],
            ] + $this->workerTask('update_multiple', [])],
            $item_ids[0],
            null,
            fn (): bool => $this->database->table('items')->where('item_id', $item_ids[0])->update(['cost_price' => '2.00']),
        );

        $this->assertTrue($result['blocked']);
        $this->assertTrue($result['during_lock_wait'], json_encode($result['during_lock_wait_error']));
        $this->assertTrue($result['committed'], json_encode($result['during_lock_wait_error']));
        $this->assertTrue($result['workers'][0]['success'] ?? false, json_encode($result['workers'][0]));

        foreach ($item_ids as $item_id) {
            $name = $this->itemName($item_id);
            $this->assertSame('Multi item update fixture', $name);
        }

        $this->assertSame('2.00', $this->cost($item_ids[0]));
    }

    /**
     * A till that edits an item's description waits for the item row and leaves its holder free to change the item.
     */
    public function testDescriptionEditDoesNotBlockTheHolderOfTheItem(): void
    {
        $item_id = $this->createItem('1.00', 0, false);
        $result  = $this->runParallelWorkers(
            [['description' => 'Edited at the till'] + $this->workerTask('update_description', [], $item_id)],
            $item_id,
            null,
            fn (): bool => $this->database->table('items')->where('item_id', $item_id)->update(['cost_price' => '2.00']),
        );

        $this->assertTrue($result['blocked']);
        $this->assertTrue($result['during_lock_wait'], json_encode($result['during_lock_wait_error']));
        $this->assertTrue($result['workers'][0]['success'] ?? false, json_encode($result['workers'][0]));
        $row = $this->database->table('items')->select('description, cost_price')->where('item_id', $item_id)->get()->getRowArray();
        $this->assertSame(['description' => 'Edited at the till', 'cost_price' => '2.00'], $row);
    }

    /**
     * A delivery that changes the average cost finishes while another delivery or sale shares the stock location row.
     */
    public function testAverageCostDeliveryDoesNotLockTheStockLocation(): void
    {
        $item_id = $this->createItem('1.00', 10, true);
        $this->database->transBegin();
        $this->database->query('SELECT `location_id` FROM `' . $this->database->prefixTable('stock_locations') . '` WHERE `location_id` = ? LOCK IN SHARE MODE', [$this->location_id]);
        $results = $this->runParallelWorkers([
            ['lock_wait_seconds' => 5] + $this->workerTask('receiving', [['item_id' => $item_id, 'quantity' => 10, 'price' => '3.00', 'location_id' => $this->location_id]]),
        ]);
        $this->database->transRollback();

        $this->assertGreaterThan(0, $results[0]['receiving_id'] ?? 0, json_encode($results));
        $this->receiving_ids[] = (int) $results[0]['receiving_id'];
        // 10 pieces at 1.00 and 10 pieces at 3.00 cost 40.00, so one piece costs 2.00.
        $this->assertSame('2.00', $this->cost($item_id));
        $this->assertSame('20.000', $this->quantity($item_id));
    }

    /**
     * Deleting two sales at once locks the items of both in item order, whatever the order of the sales.
     */
    public function testDeletingSeveralSalesLocksAllItemsInOrder(): void
    {
        $first_item  = $this->createItem('1.00', 10, true);
        $second_item = $this->createItem('1.00', 10, true);
        $sale_ids    = [$this->createSale($second_item, 1), $this->createSale($first_item, 1)];
        $result      = $this->runParallelWorkers(
            [['sale_ids' => $sale_ids] + $this->workerTask('delete_sale_list', [])],
            $first_item,
            null,
            static fn (): bool => (new Item())->lock_items([$second_item]) !== false,
        );

        $this->assertTrue($result['blocked']);
        $this->assertTrue($result['during_lock_wait'], json_encode($result['during_lock_wait_error']));
        $this->assertTrue($result['workers'][0]['success'] ?? false, json_encode($result['workers'][0]));

        foreach ([$first_item, $second_item] as $item_id) {
            $this->assertSame('10.000', $this->quantity($item_id));
            $this->assertSame('10.000', $this->inventorySum($item_id));
        }
    }

    /**
     * When the database stops a batch delete, no sale of the batch is cancelled and no stock comes back.
     */
    public function testBatchDeleteStoppedByTheDatabaseChangesNothing(): void
    {
        $sold_item  = $this->createItem('1.00', 10, true);
        $other_item = $this->createItem('1.00', 10, true);
        $sale_ids   = [$this->createSale($sold_item, 1), $this->createSale($sold_item, 1)];
        $lock_sale  = fn (int $sale_id): bool => $this->database->query('SELECT `sale_id` FROM `' . $this->database->prefixTable('sales') . '` WHERE `sale_id` = ? FOR UPDATE', [$sale_id]) !== false;

        $this->database->transBegin();
        $lock_sale($sale_ids[0]);
        $result = $this->runParallelWorkers(
            [['sale_ids' => $sale_ids, 'lock_wait_seconds' => 5] + $this->workerTask('delete_sale_list', [])],
            $other_item,
            null,
            function () use ($other_item, $lock_sale, $sale_ids): bool {
                // The database stops the side that changed fewer rows, so this side changes many.
                for ($cost = 2; $cost < 40; $cost++) {
                    $this->database->table('items')->where('item_id', $other_item)->update(['cost_price' => $cost]);
                }

                // Ends the inner transaction, so the locks go right after the deadlock and a careless batch could go on.
                return $lock_sale($sale_ids[1]) && $this->database->transCommit();
            },
        );

        $this->assertTrue($result['blocked']);
        $this->assertTrue($result['during_lock_wait'], json_encode($result['during_lock_wait_error']));
        $this->assertFalse($result['workers'][0]['success'] ?? null, json_encode($result['workers'][0]));
        $this->assertSame(2, $this->database->table('sales')->whereIn('sale_id', $sale_ids)->where('sale_status', COMPLETED)->countAllResults());
        $this->assertSame('8.000', $this->quantity($sold_item));
        $this->assertSame('8.000', $this->inventorySum($sold_item));
    }

    /**
     * Resets fractional stock and inventory consistently for single and list item deletion.
     */
    public function testItemDeletionKeepsFractionalInventoryAndQuantityInStep(): void
    {
        $single_id = $this->createItem('1.00', 1.125, true);
        $first_id  = $this->createItem('1.00', 2.250, true);
        $second_id = $this->createItem('1.00', 3.375, true);

        $this->assertTrue((new Item())->delete($single_id));
        $this->assertTrue((new Item())->delete_list([$second_id, $first_id]));

        foreach ([$single_id, $first_id, $second_id] as $item_id) {
            $this->assertSame('0.000', $this->quantity($item_id));
            $this->assertSame('0.000', $this->inventorySum($item_id));
            $deleted = $this->database->table('items')->select('deleted')->where('item_id', $item_id)->get()->getRow()->deleted;
            $this->assertSame(1, (int) $deleted);
        }
    }

    /**
     * Keeps quantity and average cost when unchanged and adds only the edited quantity difference.
     */
    public function testItemFormPreservesConcurrentStockAndCostInBothTillLayouts(): void
    {
        foreach (['shop', 'restaurant'] as $layout) {
            $item_id            = $this->createItem('1.00', 10, true);
            $original_inventory = $this->inventoryRows($item_id);

            $unchanged = $this->saveItem($item_id, $this->itemPost($item_id, 10, 90_000, 10, 90_000), $layout);
            $this->assertTrue($unchanged['success'], json_encode($unchanged));
            $this->assertSame('10.000', $this->quantity($item_id));
            $this->assertSame($original_inventory, $this->inventoryRows($item_id));

            $changed = $this->saveItem($item_id, $this->itemPost($item_id, 10, 90_000, 15, 90_000), $layout);
            $this->assertTrue($changed['success'], json_encode($changed));
            $this->assertSame('15.000', $this->quantity($item_id));
            $this->assertSame('5.000', $this->inventoryDelta($item_id));

            $stale_form_originals = $this->itemPost($item_id, 15, 90_000, 20, 90_000);
            $this->completeSale($item_id, 2);
            $stale_changed = $this->saveItem($item_id, $stale_form_originals, $layout);
            $this->assertTrue($stale_changed['success'], json_encode($stale_changed));
            $this->assertSame('18.000', $this->quantity($item_id));
            $location_name = (string) $this->database->table('stock_locations')->select('location_name')->where('location_id', $this->location_id)->get()->getRow()->location_name;
            $this->assertStringContainsString(lang('Items.stock_changed_while_form_open', [$location_name, '+5.000', '18.000']), $stale_changed['message']);
        }
    }

    /**
     * Keeps a receiving's new average when the open item form did not edit cost or stock.
     */
    public function testItemFormDoesNotRestoreCostFromBeforeReceiving(): void
    {
        $item_id      = $this->createItem('1.00', 10, true);
        $open_form    = $this->itemPost($item_id, 10, 90_000, 10, 90_000);
        $receiving_id = $this->createReceiving($item_id, 10, '3.00');
        $this->assertSame('2.00', $this->cost($item_id));
        $inventory_rows = $this->inventoryRows($item_id);

        $result = $this->saveItem($item_id, $open_form, 'shop');

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame('2.00', $this->cost($item_id));
        $this->assertSame('20.000', $this->quantity($item_id));
        $this->assertSame($inventory_rows, $this->inventoryRows($item_id));
        $this->assertContains($receiving_id, $this->receiving_ids);
    }

    /**
     * Refuses a legacy form with no originals when its posted stock would erase a sale.
     */
    public function testMissingFormOriginalsRefuseStaleStockWithoutSaving(): void
    {
        $item_id = $this->createItem('1.00', 10, true);
        $this->completeSale($item_id, 2);
        $post = $this->itemPost($item_id, 10, 90_000, 10, 90_000);
        unset($post['original_cost_price'], $post['original_quantity_' . $this->location_id]);
        $post['name'] = 'Must not be saved';

        $result = $this->saveItem($item_id, $post, 'shop');

        $this->assertFalse($result['success']);
        $this->assertSame(lang('Items.stock_changed_reopen_form'), $result['message']);
        $this->assertSame('Concurrent safety fixture', $this->itemName($item_id));
        $this->assertSame('8.000', $this->quantity($item_id));
    }

    /**
     * Accepts a legacy form without originals when its stock still matches the locked current value.
     */
    public function testMissingFormOriginalsKeepUnchangedCurrentStock(): void
    {
        $item_id            = $this->createItem('1.00', 10, true);
        $original_inventory = $this->inventoryRows($item_id);
        $post               = $this->itemPost($item_id, 10, 90_000, 10, 90_000);
        unset($post['original_cost_price'], $post['original_quantity_' . $this->location_id]);

        $result = $this->saveItem($item_id, $post, 'shop');

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame('10.000', $this->quantity($item_id));
        $this->assertSame($original_inventory, $this->inventoryRows($item_id));
    }

    /**
     * Treats a value rounded for display as unchanged stock.
     */
    public function testItemFormDoesNotChangeStockRoundedToDisplayedPrecision(): void
    {
        config(OSPOS::class)->settings['quantity_decimals'] = 2;
        $item_id                                            = $this->createItem('1.00', 2.555, true);
        $original_inventory                                 = $this->inventoryRows($item_id);
        $displayed_quantity                                 = to_quantity_decimals('2.555');
        $post                                               = $this->itemPost($item_id, 2.555, 90_000, 2.555, 90_000);
        $post['quantity_' . $this->location_id]             = $displayed_quantity;
        $post['original_quantity_' . $this->location_id]    = $displayed_quantity;

        $result                                             = $this->saveItem($item_id, $post, 'shop');
        config(OSPOS::class)->settings['quantity_decimals'] = 3;

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame('2.555', $this->quantity($item_id));
        $this->assertSame($original_inventory, $this->inventoryRows($item_id));
    }

    /**
     * Preserves a cart's saved unit price after the item's current retail price changes.
     */
    public function testExistingCartKeepsItsPriceAfterItemPriceChange(): void
    {
        $item_id  = $this->createItem('1.00', 5, true, '10.00');
        $sale_lib = new Sale_lib();
        $sale_lib->set_cart([]);
        $cart_item_id = (string) $item_id;
        $discount     = '0';
        $this->assertTrue($sale_lib->add_item($cart_item_id, $this->location_id, '1', $discount));
        $cart = $sale_lib->get_cart();
        $this->assertSame('10.00', (string) current($cart)['price']);

        $price_change               = $this->itemPost($item_id, 5, 90_000, 5, 90_000);
        $price_change['unit_price'] = '2250000';
        $this->assertTrue($this->saveItem($item_id, $price_change, 'shop')['success']);
        $sale_id = $this->saveSale($cart);
        $this->assertGreaterThan(0, $sale_id, 'Sale model did not complete the fixture sale.');
        $this->sale_ids[] = $sale_id;

        $saved_line = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getRow();
        $this->assertSame('10.00', (string) $saved_line->item_unit_price);
    }

    private function createItem(string $cost_price, float $quantity, bool $with_quantity_row, string $unit_price = '5.00'): int
    {
        $item_data = [
            'name'                  => 'Concurrent safety fixture',
            'category'              => 'Concurrent safety',
            'supplier_id'           => null,
            'item_number'           => 'concurrency-' . bin2hex(random_bytes(5)),
            'description'           => 'Multi-register stock test',
            'cost_price'            => $cost_price,
            'unit_price'            => $unit_price,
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
            throw new RuntimeException('Unable to create the concurrency test item.');
        }

        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;
        if ($with_quantity_row) {
            $quantity_data = ['quantity' => $quantity, 'item_id' => $item_id, 'location_id' => $this->location_id];
            if (! (new Item_quantity())->save_value($quantity_data, $item_id, $this->location_id)) {
                throw new RuntimeException('Unable to create a test quantity row.');
            }
        }

        if ($quantity != 0) {
            $this->assertNotFalse((new Inventory())->insert([
                'trans_date'      => date('Y-m-d H:i:s'),
                'trans_items'     => $item_id,
                'trans_user'      => $this->employee_id,
                'trans_location'  => $this->location_id,
                'trans_comment'   => 'Concurrent safety starting stock',
                'trans_inventory' => $quantity,
            ], false));
        }

        return $item_id;
    }

    private function createRewardCustomer(int $points_percent): int
    {
        $this->database->table('customers_packages')->insert([
            'package_name'   => 'Concurrent reward fixture ' . bin2hex(random_bytes(4)),
            'points_percent' => $points_percent,
            'deleted'        => 0,
        ]);
        $package_id          = (int) $this->database->insertID();
        $this->package_ids[] = $package_id;

        $this->database->table('people')->insert([
            'first_name'   => 'Concurrent',
            'last_name'    => 'Rewards',
            'phone_number' => '',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $customer_id = (int) $this->database->insertID();
        $this->database->table('customers')->insert([
            'person_id'      => $customer_id,
            'company_name'   => '',
            'account_number' => null,
            'taxable'        => 0,
            'employee_id'    => $this->employee_id,
            'deleted'        => 0,
            'package_id'     => $package_id,
            'points'         => 0,
        ]);
        $this->customer_ids[] = $customer_id;

        return $customer_id;
    }

    private function createSale(int $item_id, float $quantity, int $sale_status = COMPLETED): int
    {
        $sale_id = $this->saveSale([[
            'item_id'     => $item_id,
            'quantity'    => $quantity,
            'price'       => '5.00',
            'cost_price'  => $this->cost($item_id),
            'location_id' => $this->location_id,
        ]], $sale_status);
        $this->assertGreaterThan(0, $sale_id);
        $this->sale_ids[] = $sale_id;

        return $sale_id;
    }

    private function completeSale(int $item_id, float $quantity): int
    {
        $this->createSale($item_id, $quantity);

        return (int) end($this->sale_ids);
    }

    private function saveSale(array $lines, int $sale_status = COMPLETED): int
    {
        $cart = [];

        foreach ($lines as $index => $line) {
            $cart[$index + 1] = array_merge([
                'line'                => $index + 1,
                'description'         => '',
                'serialnumber'        => '',
                'discount'            => '0.00',
                'discount_type'       => PERCENT,
                'sale_discount_share' => '0.00',
                'print_option'        => 0,
            ], [
                'item_id'       => $line['item_id'],
                'quantity'      => $line['quantity'],
                'price'         => $line['price'],
                'cost_price'    => $line['cost_price'],
                'item_location' => $line['location_id'] ?? $line['item_location'],
            ]);
        }

        $taxes = [[], []];

        return (new Sale())->save_value(NEW_ENTRY, $sale_status, $cart, NEW_ENTRY, $this->employee_id, 'Concurrent stock test', null, null, null, SALE_TYPE_POS, [], null, $taxes);
    }

    private function createReceiving(int $item_id, float $quantity, string $price): int
    {
        $cart         = [1 => $this->receivingLine($item_id, $quantity, $price, 1)];
        $receiving_id = (new Receiving())->save_value($cart, null, $this->employee_id, 'Concurrent stock test', 'concurrent-delete-test', 'Cash', NEW_ENTRY, null, 0.0, null);
        $this->assertGreaterThan(0, $receiving_id);
        $this->receiving_ids[] = $receiving_id;

        return $receiving_id;
    }

    private function receivingLine(int $item_id, float $quantity, string $price, int $line): array
    {
        $net = number_format($quantity * (float) $price, 2, '.', '');

        return [
            'item_id'            => $item_id,
            'line'               => $line,
            'description'        => '',
            'serialnumber'       => '',
            'quantity'           => $quantity,
            'receiving_quantity' => 1,
            'discount'           => '0.00',
            'discount_type'      => PERCENT,
            'price'              => $price,
            'total'              => $net,
            'net'                => $net,
            'vat'                => '0.00',
            'item_location'      => $this->location_id,
            'free_quantity'      => 0,
            'vat_rate'           => 0,
        ];
    }

    private function workerTask(string $operation, array $lines, ?int $item_id = null): array
    {
        return [
            'operation'              => $operation,
            'lines'                  => $lines,
            'item_id'                => $item_id,
            'employee_id'            => $this->employee_id,
            'customer_id'            => NEW_ENTRY,
            'customer_reward_enable' => ! empty(config(OSPOS::class)->settings['customer_reward_enable']),
            'lbp_exchange_rate'      => '0',
            'quantity_decimals'      => 3,
            'location_id'            => $this->location_id,
        ];
    }

    private function deleteTask(string $operation, int $record_id): array
    {
        return array_merge($this->workerTask($operation, []), [
            $operation === 'delete_sale' ? 'sale_id' : 'receiving_id' => $record_id,
        ]);
    }

    private function runParallelWorkers(
        array $tasks,
        ?int $locked_item_id = null,
        ?float $committed_quantity = null,
        ?callable $during_lock_wait = null,
    ): array {
        $launch_lock = 'ospos_stock_go_' . bin2hex(random_bytes(8));
        $ready_locks = [];
        $processes   = [];

        $this->assertSame(1, (int) $this->database->query('SELECT GET_LOCK(?, 0) AS acquired', [$launch_lock])->getRow()->acquired);
        if ($locked_item_id !== null) {
            $this->database->transBegin();
            $locked_items = (new Item())->lock_items([$locked_item_id]);
            $this->assertNotFalse($locked_items);
            $this->assertArrayHasKey($locked_item_id, $locked_items);
            if ($committed_quantity !== null) {
                $this->database->table('item_quantities')
                    ->where('item_id', $locked_item_id)
                    ->where('location_id', $this->location_id)
                    ->update(['quantity' => $committed_quantity]);
            }
        }

        foreach ($tasks as $index => $task) {
            $ready_locks[$index] = $launch_lock . '_r' . $index;
            $task['launch_lock'] = $launch_lock;
            $task['ready_lock']  = $ready_locks[$index];
            $command             = [PHP_BINARY, TESTPATH . '_support/StockSafetyWorker.php', base64_encode(json_encode($task, JSON_THROW_ON_ERROR))];
            $pipes               = [];
            $process             = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOTPATH);
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start a stock worker process.');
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

        $this->assertSame(count($tasks), $ready_count, 'Every worker must reach the launch barrier.');
        $this->database->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);

        $blocked                = false;
        $committed              = false;
        $during_lock_wait_value = null;
        $during_lock_wait_error = null;
        if ($locked_item_id !== null) {
            $deadline = microtime(true) + 20;

            do {
                foreach ($ready_locks as $ready_lock) {
                    $owner = $this->database->query('SELECT IS_USED_LOCK(?) AS owner', [$ready_lock])->getRow()->owner;
                    if ($owner === null) {
                        continue;
                    }

                    // A worker that has stayed in the same locking read for 200 ms is waiting for this connection.
                    $waiting = $this->database->query(
                        "SELECT 1 FROM information_schema.PROCESSLIST WHERE ID = ? AND INFO LIKE '%FOR UPDATE' AND TIME_MS > 200",
                        [$owner],
                    )->getNumRows();
                    if ($waiting === 1) {
                        $blocked = true;
                        break;
                    }
                }

                if ($blocked) {
                    break;
                }

                usleep(10_000);
            } while (microtime(true) < $deadline);

            if ($blocked && $during_lock_wait !== null) {
                try {
                    $during_lock_wait_value = $during_lock_wait();
                } catch (Throwable $exception) {
                    $during_lock_wait_error = $exception->getMessage();
                }
            }

            try {
                $committed = $this->database->transCommit();
            } catch (Throwable $exception) {
                $during_lock_wait_error ??= $exception->getMessage();
            }
        }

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

        $this->assertSame([], $running, 'Stock worker processes must finish before the timeout.');
        $results = [];

        foreach ($processes as $entry) {
            preg_match('/RESULT:(\{[^\n]*\})/', $entry['stdout'], $match);
            $results[] = isset($match[1]) ? json_decode($match[1], true) : ['error' => $entry['stderr'] . $entry['stdout']];
        }

        if (count($results) === 1 && ($tasks[0]['operation'] ?? '') === 'locked_read') {
            return ['blocked' => $blocked, 'workers' => $results];
        }

        if ($during_lock_wait !== null) {
            return [
                'blocked'                => $blocked,
                'committed'              => $committed,
                'during_lock_wait'       => $during_lock_wait_value,
                'during_lock_wait_error' => $during_lock_wait_error,
                'workers'                => $results,
            ];
        }

        return $results;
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

    private function inventoryDelta(int $item_id): string
    {
        return number_format((float) $this->inventorySum($item_id) - (float) $this->startingInventory($item_id), 3, '.', '');
    }

    private function startingInventory(int $item_id): float
    {
        $row = $this->database->table('inventory')->selectSum('trans_inventory', 'quantity')->where('trans_items', $item_id)->where('trans_comment', 'Concurrent safety starting stock')->get()->getRow();

        return (float) ($row->quantity ?? 0);
    }

    private function cost(int $item_id): string
    {
        return (string) $this->database->table('items')->select('cost_price')->where('item_id', $item_id)->get()->getRow()->cost_price;
    }

    private function itemName(int $item_id): string
    {
        return (string) $this->database->table('items')->select('name')->where('item_id', $item_id)->get()->getRow()->name;
    }

    private function itemPost(int $item_id, float $original_quantity, int $original_cost_lbp, float $quantity, int $cost_lbp): array
    {
        return [
            'name'                                    => 'Concurrent safety fixture',
            'description'                             => 'Multi-register stock test',
            'category'                                => 'Concurrent safety',
            'item_type'                               => (string) ITEM,
            'stock_type'                              => (string) HAS_STOCK,
            'supplier_id'                             => '',
            'item_number'                             => (string) $this->database->table('items')->select('item_number')->where('item_id', $item_id)->get()->getRow()->item_number,
            'cost_price'                              => (string) $cost_lbp,
            'unit_price'                              => '450000',
            'reorder_level'                           => '0',
            'receiving_quantity'                      => '1',
            'qty_per_pack'                            => '1',
            'pack_name'                               => 'unit',
            'low_sell_item_id'                        => (string) $item_id,
            'hsn_code'                                => '',
            'tax_mode'                                => 'inherit',
            'tax_exemption_reason'                    => 'exempt',
            'tax_category_id'                         => '',
            'tax_names'                               => [],
            'tax_percents'                            => [],
            'creation_date'                           => '',
            'expiry_date'                             => '',
            'reminder_date'                           => '',
            'original_cost_price'                     => (string) $original_cost_lbp,
            'quantity_' . $this->location_id          => (string) $quantity,
            'original_quantity_' . $this->location_id => (string) $original_quantity,
        ];
    }

    private function saveItem(int $item_id, array $post, string $layout): array
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $request                                      = new IncomingRequest(new App(), new URI('/items/save'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $this->employee_id]);
        $controller = (new ReflectionClass(ItemsController::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'attribute', new \App\Models\Attribute());
        $this->setProperty($controller, 'inventory', new Inventory());
        $this->setProperty($controller, 'item', new Item());
        $this->setProperty($controller, 'item_quantity', new Item_quantity());
        $this->setProperty($controller, 'item_taxes', new Item_taxes());
        $this->setProperty($controller, 'stock_location', new Stock_location());
        $this->setProperty($controller, 'supplier', new Supplier());
        $this->setProperty($controller, 'config', config(OSPOS::class)->settings);

        ob_start();

        try {
            $controller->postSave($item_id);
            $response = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return json_decode($response, true) ?? ['success' => false, 'message' => $response];
    }

    private function setProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new ReflectionClass($object);

        do {
            if ($reflection->hasProperty($property)) {
                $reflection->getProperty($property)->setValue($object, $value);

                return;
            }
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        throw new RuntimeException('The controller property ' . $property . ' was not found.');
    }
}
