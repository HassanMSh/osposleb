<?php

namespace Tests;

use App\Controllers\Items as ItemsController;
use App\Database\Migrations\Migration_item_barcodes;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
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

require_once APPPATH . 'Database/Migrations/20261229000000_item_barcodes.php';

/**
 * Covers CSV merchant assignment, blank-cell behavior, validation, and import rollback.
 *
 * @internal
 */
final class CsvImportMerchantDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $itemIds            = [];
    private array $supplierIds        = [];
    private array $peopleIds          = [];
    private array $locations          = [];
    private array $savedSettings      = [];
    private mixed $savedPersonId      = null;
    private int $employeeId           = 0;
    private int $goodsSupplierId      = 0;
    private int $costSupplierId       = 0;
    private int $deletedSupplierId    = 0;

    /**
     * Connects to the test database and creates active and deleted merchant fixtures.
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

        (new Migration_item_barcodes(Database::forge('tests')))->up();
        $this->savedSettings           = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_merge($this->savedSettings, [
            'barcode_generate_if_empty' => '0',
            'currency_decimals'         => '2',
            'lbp_exchange_rate'         => '90000',
            'till_layout'               => 'shop',
            'use_destination_based_tax' => false,
        ]);
        $this->savedPersonId = session()->get('person_id');
        session()->remove('person_id');

        $employee = $this->database->table('employees')
            ->select('person_id')
            ->where('deleted', 0)
            ->orderBy('person_id', 'asc')
            ->get()
            ->getRow();
        if ($employee === null) {
            throw new RuntimeException('The test database has no active employee.');
        }
        $this->employeeId = (int) $employee->person_id;

        foreach ($this->database->table('stock_locations')->select('location_id, location_name')->where('deleted', 0)->get()->getResultArray() as $location) {
            $this->locations[(int) $location['location_id']] = (string) $location['location_name'];
        }

        $this->goodsSupplierId   = $this->createSupplier('CSV Goods', GOODS_SUPPLIER, 0);
        $this->costSupplierId    = $this->createSupplier('CSV Cost', COST_SUPPLIER, 0);
        $this->deletedSupplierId = $this->createSupplier('CSV Deleted', GOODS_SUPPLIER, 1);
    }

    /**
     * Removes fixture rows, item audit lines for fixture IDs, and restores session and config state.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->supplierIds !== []) {
                // An import that wrongly succeeds leaves items a failed assertion never recorded.
                $importedIds   = array_column($this->database->table('items')->select('item_id')->whereIn('supplier_id', $this->supplierIds)->get()->getResultArray(), 'item_id');
                $this->itemIds = array_values(array_unique(array_map('intval', [...$this->itemIds, ...$importedIds])));
            }

            if ($this->itemIds !== [] && $this->database->tableExists('audit_log')) {
                $this->database->table('audit_log')->where('record_type', 'item')->whereIn('record_id', $this->itemIds)->delete();
            }

            if ($this->itemIds !== []) {
                foreach (['attribute_links', 'item_barcodes', 'items_taxes', 'item_quantities', 'inventory'] as $table) {
                    $column = $table === 'inventory' ? 'trans_items' : 'item_id';
                    $this->database->table($table)->whereIn($column, $this->itemIds)->delete();
                }
                $this->database->table('items')->whereIn('item_id', $this->itemIds)->delete();
            }

            if ($this->supplierIds !== []) {
                $this->database->table('suppliers')->whereIn('person_id', $this->supplierIds)->delete();
            }

            if ($this->peopleIds !== []) {
                $this->database->table('people')->whereIn('person_id', $this->peopleIds)->delete();
            }
        }

        if ($this->savedPersonId === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->savedPersonId);
        }
        if ($this->savedSettings !== []) {
            config(OSPOS::class)->settings = $this->savedSettings;
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Saves new-item merchant IDs, changes an item's merchant, and keeps it when the cell is empty.
     */
    public function testValidSupplierIdsAndBlankCells(): void
    {
        $existingItemId = $this->createItem('Existing merchant item', $this->goodsSupplierId);
        $newItemName    = 'New merchant import ' . bin2hex(random_bytes(3));
        $emptyItemName  = 'Empty merchant import ' . bin2hex(random_bytes(3));

        $response = $this->runImport([
            $this->csvRow(0, $newItemName, (string) $this->goodsSupplierId),
            $this->csvRow($existingItemId, 'Updated merchant item', (string) $this->costSupplierId),
            $this->csvRow($existingItemId, 'Updated merchant item', '   '),
            $this->csvRow(0, $emptyItemName, ''),
        ]);

        $this->assertTrue($response['success'], $response['message'] ?? '');
        $newItem = $this->database->table('items')->where('name', $newItemName)->get()->getRowArray();
        $this->assertNotNull($newItem);
        $this->itemIds[] = (int) $newItem['item_id'];
        $this->assertSame($this->goodsSupplierId, (int) $newItem['supplier_id']);
        $this->assertSame($this->costSupplierId, (int) $this->itemRow($existingItemId)['supplier_id']);
        $emptyItem = $this->itemRowByName($emptyItemName);
        $this->assertNotNull($emptyItem);
        $this->itemIds[] = (int) $emptyItem['item_id'];
        $this->assertNull($emptyItem['supplier_id']);

        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $restaurantResponse                           = $this->runImport([$this->csvRow($existingItemId, 'Restaurant merchant update', (string) $this->goodsSupplierId)]);
        $this->assertTrue($restaurantResponse['success']);
        $this->assertSame($this->goodsSupplierId, (int) $this->itemRow($existingItemId)['supplier_id']);
    }

    /**
     * Rejects invalid IDs with line-specific messages and rolls back a valid row in the same file.
     */
    public function testInvalidSupplierIdsRefuseTheWholeFile(): void
    {
        $existingItemId = $this->createItem('Unchanged merchant item', $this->goodsSupplierId);
        $before         = $this->itemRow($existingItemId);
        $unknownId      = $this->database->table('suppliers')->selectMax('person_id')->get()->getRow()->person_id + 10000;
        $validName      = 'Must roll back ' . bin2hex(random_bytes(3));
        $invalidIds     = [
            (string) $unknownId,
            (string) $this->deletedSupplierId,
            '<b>text</b>',
            '0',
            '-2',
            '1.5',
        ];
        $rows = [$this->csvRow(0, $validName, (string) $this->goodsSupplierId)];

        foreach ($invalidIds as $index => $invalidId) {
            $rows[] = $this->csvRow(0, 'Invalid merchant row ' . $index, $invalidId);
        }
        $rows[] = $this->csvRow($existingItemId, 'Should not update', (string) $this->deletedSupplierId);

        $response = $this->runImport($rows);

        $this->assertFalse($response['success']);

        foreach ($invalidIds as $index => $invalidId) {
            $lineNumber = $index + 3;
            $this->assertStringContainsString($lineNumber . ':', $response['message']);
            $this->assertStringContainsString(lang('Items.csv_import_supplier_invalid', [$invalidId]), $response['message']);
        }
        $this->assertStringContainsString('9:', $response['message']);
        $this->assertStringContainsString(lang('Items.csv_import_supplier_invalid', [(string) $this->deletedSupplierId]), $response['message']);
        $this->assertNull($this->itemRowByName($validName));
        $this->assertSame($before['name'], $this->itemRow($existingItemId)['name']);
        $this->assertSame($this->goodsSupplierId, (int) $this->itemRow($existingItemId)['supplier_id']);
    }

    /**
     * Creates a supplier and its matching person row.
     */
    private function createSupplier(string $companyName, int $category, int $deleted): int
    {
        $this->database->table('people')->insert([
            'first_name'   => 'CSV',
            'last_name'    => 'Merchant',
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
        $personId = (int) $this->database->insertID();
        $this->database->table('suppliers')->insert([
            'person_id'      => $personId,
            'company_name'   => $companyName,
            'agency_name'    => '',
            'account_number' => 'csv-merchant-' . bin2hex(random_bytes(4)),
            'category'       => $category,
            'tax_id'         => '',
            'deleted'        => $deleted,
        ]);
        $this->supplierIds[] = $personId;
        $this->peopleIds[]   = $personId;

        return $personId;
    }

    /**
     * Creates a test item with an optional merchant.
     */
    private function createItem(string $name, ?int $supplierId): int
    {
        $this->database->table('items')->insert([
            'name'                  => $name,
            'category'              => 'CSV merchant fixture',
            'supplier_id'           => $supplierId,
            'item_number'           => 'csv-merchant-' . bin2hex(random_bytes(5)),
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => '2.00',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => HAS_NO_STOCK,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'Each',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ]);
        $itemId          = (int) $this->database->insertID();
        $this->itemIds[] = $itemId;

        return $itemId;
    }

    /**
     * Builds a complete item import row with zero stock at every allowed location.
     *
     * @return list<int|string>
     */
    private function csvRow(int $itemId, string $name, string $supplierId): array
    {
        $row = [
            $itemId,
            '',
            $name,
            'CSV merchant fixture',
            $supplierId,
            '1.00',
            '2.00',
            '',
            '',
            '',
            '',
            '0',
            '',
            '0',
            '0',
            '',
            '',
        ];

        foreach ($this->locations as $_locationName) {
            $row[] = '0';
        }

        return $row;
    }

    /**
     * Runs the uploaded CSV through the real import controller and returns its JSON response.
     *
     * @param list<list<int|string>> $rows CSV data rows.
     *
     * @return array{success: bool, message: string}
     */
    private function runImport(array $rows): array
    {
        $header = [
            'Id', 'Barcode', 'Item Name', 'Category', 'Supplier ID', 'Cost Price', 'Unit Price', 'Tax 1 Name', 'Tax 1 Percent',
            'Tax 2 Name', 'Tax 2 Percent', 'Reorder Level', 'Description', 'Allow Alt Description', 'Item has Serial Number', 'Image', 'HSN',
        ];

        foreach ($this->locations as $locationName) {
            $header[] = 'location_' . $locationName;
        }

        $stream = fopen('php://temp', 'r+b');
        fputcsv($stream, $header);

        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }
        rewind($stream);
        $csvContent = stream_get_contents($stream);
        fclose($stream);
        $csvPath = tempnam(sys_get_temp_dir(), 'ospos-csv-merchant-');
        file_put_contents($csvPath, $csvContent);

        $oldFiles            = $_FILES;
        $_FILES['file_path'] = [
            'error'    => UPLOAD_ERR_OK,
            'name'     => 'items.csv',
            'tmp_name' => $csvPath,
            'type'     => 'text/csv',
            'size'     => filesize($csvPath),
        ];

        ob_start();

        try {
            $this->makeItemsController()->postImportCsvFile();
            $response = json_decode((string) ob_get_clean(), true);
        } catch (Throwable $exception) {
            ob_end_clean();

            throw $exception;
        } finally {
            $_FILES = $oldFiles;
            unlink($csvPath);
        }

        return $response ?? [];
    }

    private function makeItemsController(): ItemsController
    {
        $request  = new IncomingRequest(new App(), new URI('/items/importCsv'), null, new UserAgent());
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $this->employeeId]);
        $stockLocation = $this->createMock(Stock_location::class);
        $stockLocation->method('get_allowed_locations')->willReturn($this->locations);

        $controller = (new ReflectionClass(ItemsController::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'attribute', new Attribute());
        $this->setProperty($controller, 'inventory', new Inventory());
        $this->setProperty($controller, 'item', new Item());
        $this->setProperty($controller, 'item_quantity', new Item_quantity());
        $this->setProperty($controller, 'item_taxes', new Item_taxes());
        $this->setProperty($controller, 'stock_location', $stockLocation);
        $this->setProperty($controller, 'supplier', new Supplier());
        $this->setProperty($controller, 'config', config(OSPOS::class)->settings);

        return $controller;
    }

    private function itemRow(int $itemId): array
    {
        return $this->database->table('items')->where('item_id', $itemId)->get()->getRowArray();
    }

    private function itemRowByName(string $name): ?array
    {
        return $this->database->table('items')->where('name', $name)->get()->getRowArray();
    }

    private function setProperty(object $target, string $name, mixed $value): void
    {
        $reflection = new ReflectionClass($target);

        do {
            if ($reflection->hasProperty($name)) {
                $reflection->getProperty($name)->setValue($target, $value);

                return;
            }
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        throw new RuntimeException('The controller property ' . $name . ' was not found.');
    }
}
