<?php

namespace Tests;

use App\Controllers\Items as ItemsController;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Stock_location;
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
 * Exercises stock adjustments with real employee and stock-location grants.
 *
 * @internal
 */
final class ItemsInventoryLocationDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saved_settings     = [];
    private mixed $saved_person_id    = null;
    private array $item_ids           = [];
    private int $location_id          = 0;
    private int $admin_id             = 0;
    private int $employee_id          = 0;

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

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($location === null) {
            throw new RuntimeException('The test database has no active stock location.');
        }
        $admin = $this->database->table('employees')->select('person_id')->where('deleted', 0)->orderBy('person_id')->get()->getRow();
        if ($admin === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }

        $this->location_id                            = (int) $location->location_id;
        $this->admin_id                               = (int) $admin->person_id;
        $this->saved_settings                         = config(OSPOS::class)->settings;
        $this->saved_person_id                        = session()->get('person_id');
        config(OSPOS::class)->settings['till_layout'] = 'shop';

        $suffix = bin2hex(random_bytes(4));
        $this->database->table('people')->insert([
            'first_name'   => 'Inventory',
            'last_name'    => 'Test ' . $suffix,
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
        $this->employee_id = (int) $this->database->insertID();
        $this->database->table('employees')->insert([
            'username'     => 'inventory-test-' . $suffix,
            'password'     => 'unused',
            'person_id'    => $this->employee_id,
            'deleted'      => 0,
            'hash_version' => 2,
        ]);
        $this->database->table('grants')->insert(['permission_id' => 'items', 'person_id' => $this->employee_id]);
        session()->set('person_id', $this->employee_id);
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();

            foreach ($this->item_ids as $item_id) {
                $this->database->table('inventory')->where('trans_items', $item_id)->delete();
                $this->database->table('item_quantities')->where('item_id', $item_id)->delete();
                $this->database->table('items_taxes')->where('item_id', $item_id)->delete();
                $this->database->table('items')->where('item_id', $item_id)->delete();
            }
            if ($this->employee_id > 0) {
                $this->database->table('grants')->where('person_id', $this->employee_id)->delete();
                $this->database->table('employees')->where('person_id', $this->employee_id)->delete();
                $this->database->table('people')->where('person_id', $this->employee_id)->delete();
            }
        }

        config(OSPOS::class)->settings = $this->saved_settings;
        if ($this->saved_person_id === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->saved_person_id);
        }

        parent::tearDown();
    }

    /**
     * Refuses an ungranted location without changing stock, and keeps allowed employee and admin adjustments working.
     */
    public function testInventoryAdjustmentRequiresLocationAccessForBothTillLayouts(): void
    {
        $item_id        = $this->createItem(5);
        $quantity_model = new Item_quantity();

        foreach (['shop', 'restaurant'] as $layout) {
            config(OSPOS::class)->settings['till_layout'] = $layout;
            session()->set('person_id', $this->employee_id);
            $beforeInventoryRows = $this->database->table('inventory')->where('trans_items', $item_id)->countAllResults();
            $refused             = $this->saveInventory($item_id, $this->location_id, '3', $this->employee_id);

            $this->assertFalse($refused['success']);
            $this->assertSame(lang('Items.stock_location_not_allowed'), $refused['message']);
            $this->assertSame(5.0, (float) $quantity_model->get_item_quantity($item_id, $this->location_id)->quantity);
            $this->assertSame($beforeInventoryRows, $this->database->table('inventory')->where('trans_items', $item_id)->countAllResults());

            $this->database->table('grants')->insert(['permission_id' => 'items_stock', 'person_id' => $this->employee_id]);
            $employeeAdjustment = $this->saveInventory($item_id, $this->location_id, '2', $this->employee_id);
            $this->assertTrue($employeeAdjustment['success']);
            $this->assertSame(7.0, (float) $quantity_model->get_item_quantity($item_id, $this->location_id)->quantity);
            $stock_line = $this->database->table('audit_log')->where(['record_type' => 'stock', 'record_id' => $item_id])->orderBy('audit_id', 'desc')->get()->getRowArray();
            $this->assertNotNull($stock_line);
            $this->assertSame('adjust', $stock_line['action']);
            $this->assertSame((string) $this->employee_id, (string) $stock_line['employee_id']);
            $this->assertSame('2', (string) json_decode((string) $stock_line['new_values'], true)['quantity_change']);
            $this->assertSame('Location grant test', json_decode((string) $stock_line['new_values'], true)['comment']);

            session()->set('person_id', $this->admin_id);
            $adminAdjustment = $this->saveInventory($item_id, $this->location_id, '1', $this->admin_id);
            $this->assertTrue($adminAdjustment['success']);
            $this->assertSame(8.0, (float) $quantity_model->get_item_quantity($item_id, $this->location_id)->quantity);
            $stock_line = $this->database->table('audit_log')->where(['record_type' => 'stock', 'record_id' => $item_id])->orderBy('audit_id', 'desc')->get()->getRowArray();
            $this->assertNotNull($stock_line);
            $this->assertSame((string) $this->admin_id, (string) $stock_line['employee_id']);
            $this->assertSame('1', (string) json_decode((string) $stock_line['new_values'], true)['quantity_change']);

            $this->database->table('grants')->where('person_id', $this->employee_id)->where('permission_id', 'items_stock')->delete();
            $this->database->table('item_quantities')->where('item_id', $item_id)->update(['quantity' => 5]);
            $this->database->table('inventory')->where('trans_items', $item_id)->delete();
        }
    }

    private function createItem(float $quantity): int
    {
        $item_data = [
            'name'                  => 'Inventory location test ' . bin2hex(random_bytes(4)),
            'category'              => 'Inventory location test',
            'supplier_id'           => null,
            'item_number'           => 'inventory-location-' . bin2hex(random_bytes(4)),
            'description'           => 'Inventory location test item',
            'cost_price'            => '1.00',
            'unit_price'            => '2.00',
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
            throw new RuntimeException('Unable to create the inventory location test item.');
        }

        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;
        $quantity_data    = ['quantity' => $quantity, 'item_id' => $item_id, 'location_id' => $this->location_id];
        if (! (new Item_quantity())->save_value($quantity_data, $item_id, $this->location_id)) {
            throw new RuntimeException('Unable to create inventory location test stock.');
        }

        return $item_id;
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function saveInventory(int $item_id, int $location_id, string $change, int $employee_id): array
    {
        $post    = ['stock_location' => (string) $location_id, 'newquantity' => $change, 'trans_comment' => 'Location grant test'];
        $request = new IncomingRequest(new App(), new URI('/items/saveInventory/' . $item_id), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $employee_id]);
        $controller = (new ReflectionClass(ItemsController::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'inventory', new Inventory());
        $this->setProperty($controller, 'item', new Item());
        $this->setProperty($controller, 'item_quantity', new Item_quantity());
        $this->setProperty($controller, 'stock_location', new Stock_location());

        ob_start();

        try {
            $controller->postSaveInventory($item_id);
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
