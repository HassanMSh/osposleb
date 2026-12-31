<?php

namespace Tests;

use App\Controllers\Items as ItemsController;
use App\Controllers\Reports as ReportsController;
use App\Database\Migrations\Migration_sale_lbp_total;
use App\Libraries\Tax_lib;
use App\Models\Reports\Specific_supplier;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_suppliers;
use App\Models\Sale;
use App\Models\Supplier;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20260926000000_sale_lbp_total.php';

/**
 * Covers merchant summaries, detailed filters, and the detailed report picker.
 *
 * @internal
 */
final class MerchantsReportDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DATE = '2035-07-18';

    private ?BaseConnection $database = null;
    private array $saleIds            = [];
    private array $itemIds            = [];
    private array $supplierIds        = [];
    private array $peopleIds          = [];
    private array $savedSettings      = [];
    private int $employeeId           = 0;
    private int $locationId           = 0;

    /**
     * Connects to the test database and selects an employee and location for report fixtures.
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

        (new Migration_sale_lbp_total(Database::forge('tests')))->up();
        $this->savedSettings                                  = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings['date_or_time_format'] = '';

        $employee = $this->database->table('employees')
            ->select('person_id')
            ->where('deleted', 0)
            ->orderBy('person_id', 'asc')
            ->get()
            ->getRow();
        $location = $this->database->table('stock_locations')
            ->select('location_id')
            ->where('deleted', 0)
            ->orderBy('location_id', 'asc')
            ->get()
            ->getRow();

        if ($employee === null || $location === null) {
            throw new RuntimeException('The test database needs an active employee and stock location.');
        }

        $this->employeeId = (int) $employee->person_id;
        $this->locationId = (int) $location->location_id;
    }

    /**
     * Removes report tables and only the sale, item, supplier, and people rows created by each test.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->dropReportTables();

            if ($this->saleIds !== []) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
                }
            }

            if ($this->itemIds !== []) {
                $this->database->table('inventory')->whereIn('trans_items', $this->itemIds)->delete();
                $this->database->table('items_taxes')->whereIn('item_id', $this->itemIds)->delete();
                $this->database->table('item_quantities')->whereIn('item_id', $this->itemIds)->delete();
                $this->database->table('items')->whereIn('item_id', $this->itemIds)->delete();
            }

            if ($this->supplierIds !== []) {
                $this->database->table('suppliers')->whereIn('person_id', $this->supplierIds)->delete();
            }

            if ($this->peopleIds !== []) {
                $this->database->table('people')->whereIn('person_id', $this->peopleIds)->delete();
            }
        }

        if ($this->savedSettings !== []) {
            config(OSPOS::class)->settings = $this->savedSettings;
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Includes active, deleted, and no-merchant sales and returns, with report sums matching Summary Sales.
     */
    public function testSummaryRowsAndMoneyMatchSummarySalesForSalesAndReturns(): void
    {
        $activeSupplier  = $this->createSupplier('Active Goods', 'Ada', 'Active');
        $deletedSupplier = $this->createSupplier('Deleted Goods', 'Del', 'Eted', GOODS_SUPPLIER, 1);
        $activeItem      = $this->createItem('Active merchant item', $activeSupplier);
        $deletedItem     = $this->createItem('Deleted merchant item', $deletedSupplier);
        $noMerchantOne   = $this->createItem('No merchant item one', null);
        $noMerchantTwo   = $this->createItem('No merchant item two', null);

        $sourceSale = $this->saveSale(self::REPORT_DATE . ' 09:00:00', [
            ['item_id' => $activeItem, 'quantity' => '2', 'price' => '10.00', 'cost_price' => '4.00', 'tax' => '2.20'],
            ['item_id' => $deletedItem, 'quantity' => '1', 'price' => '7.00', 'cost_price' => '3.00', 'tax' => '0.77'],
            ['item_id' => $noMerchantOne, 'quantity' => '1', 'price' => '5.00', 'cost_price' => '2.00', 'tax' => '0.55'],
            ['item_id' => $noMerchantTwo, 'quantity' => '1', 'price' => '8.00', 'cost_price' => '4.00', 'tax' => '0.88'],
        ]);
        $this->saveSale(self::REPORT_DATE . ' 10:00:00', [[
            'item_id'        => $noMerchantOne,
            'quantity'       => '-1',
            'price'          => '5.00',
            'cost_price'     => '2.00',
            'tax'            => '-0.55',
            'return_sale_id' => $sourceSale,
            'return_line'    => 3,
        ]], SALE_TYPE_RETURN);

        $allInputs      = ['start_date' => self::REPORT_DATE, 'end_date' => self::REPORT_DATE, 'sale_type' => 'complete', 'location_id' => 'all'];
        $completeRows   = $this->getSupplierRows($allInputs);
        $merchantLabels = array_column($completeRows, 'supplier');

        $this->assertSame([
            'Active Goods (Ada Active)',
            'Deleted Goods (Del Eted)',
            lang('Receivings.no_merchant'),
        ], $merchantLabels);
        $this->assertCount(3, $completeRows, 'Both no-merchant items and the return must share one row.');

        foreach (['complete', 'sales', 'returns'] as $saleType) {
            foreach (['all', (string) $this->locationId] as $locationId) {
                $this->assertSupplierMoneyMatchesSummarySales([
                    'start_date'  => self::REPORT_DATE,
                    'end_date'    => self::REPORT_DATE,
                    'sale_type'   => $saleType,
                    'location_id' => $locationId,
                ]);
            }
        }
    }

    /**
     * Does not emit a no-merchant row when only a merchant item was sold in the selected period.
     */
    public function testSummaryOmitsNoMerchantRowWithoutNoMerchantSales(): void
    {
        $supplierId = $this->createSupplier('Only Merchant', 'Only', 'Merchant');
        $itemId     = $this->createItem('Only merchant item', $supplierId);
        $date       = '2035-07-19';
        $this->saveSale($date . ' 09:00:00', [[
            'item_id'    => $itemId,
            'quantity'   => '1',
            'price'      => '4.00',
            'cost_price' => '2.00',
            'tax'        => '0.44',
        ]]);

        $rows = $this->getSupplierRows([
            'start_date'  => $date,
            'end_date'    => $date,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ]);

        $this->assertCount(1, $rows);
        $this->assertNotSame(lang('Receivings.no_merchant'), $rows[0]['supplier']);
    }

    /**
     * Filters the detailed report by NULL and numeric merchant IDs, and checks picker order and escaping.
     */
    public function testSpecificSupplierFilterAndPicker(): void
    {
        $activeSupplier  = $this->createSupplier('Alpha &amp; Goods', 'Alice', 'Smith');
        $deletedSupplier = $this->createSupplier('Zulu Deleted', 'Zed', 'Person', GOODS_SUPPLIER, 1);
        $costSupplier    = $this->createSupplier('Cost Merchant', 'Cost', 'O&#039;Neil', COST_SUPPLIER);
        $activeItem      = $this->createItem('Active report item', $activeSupplier);
        $noMerchantItem  = $this->createItem('Unassigned report item', null);
        $sourceSale      = $this->saveSale(self::REPORT_DATE . ' 09:00:00', [
            ['item_id' => $activeItem, 'quantity' => '1', 'price' => '10.00', 'cost_price' => '4.00', 'tax' => '1.10'],
            ['item_id' => $noMerchantItem, 'quantity' => '1', 'price' => '5.00', 'cost_price' => '2.00', 'tax' => '0.55'],
        ]);
        $this->saveSale(self::REPORT_DATE . ' 10:00:00', [[
            'item_id'        => $noMerchantItem,
            'quantity'       => '-1',
            'price'          => '5.00',
            'cost_price'     => '2.00',
            'tax'            => '-0.55',
            'return_sale_id' => $sourceSale,
            'return_line'    => 2,
        ]], SALE_TYPE_RETURN);

        $inputs = [
            'start_date'  => self::REPORT_DATE,
            'end_date'    => self::REPORT_DATE,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];
        $summaryRows = $this->getSupplierRows($inputs);
        $noMerchant  = $summaryRows[1];

        $specific = new Specific_supplier();
        $this->dropReportTables();
        $specific->create($inputs + ['supplier_id' => 'none']);
        $noneInputs  = $inputs + ['supplier_id' => 'none'];
        $noneRows    = $specific->getData($noneInputs);
        $noneSummary = $specific->getSummaryData($noneInputs);

        $this->assertCount(2, $noneRows);
        $this->assertSame(['Unassigned report item', 'Unassigned report item'], array_column($noneRows, 'name'));

        foreach (['subtotal', 'tax', 'total', 'cost', 'profit'] as $column) {
            $this->assertEqualsWithDelta((float) $noMerchant[$column], (float) $noneSummary[$column], 0.00001, $column);
        }

        $this->dropReportTables();
        $specific->create($inputs + ['supplier_id' => (string) $activeSupplier]);
        $activeInputs = $inputs + ['supplier_id' => (string) $activeSupplier];
        $activeRows   = $specific->getData($activeInputs);
        $this->assertCount(1, $activeRows);
        $this->assertSame('Active report item', $activeRows[0]['name']);

        $this->dropReportTables();
        $specific->create($inputs + ['supplier_id' => '0']);
        $this->assertSame([], $specific->getData($inputs + ['supplier_id' => '0']));

        $controller = (new ReflectionClass(ReportsController::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'supplier', new Supplier());
        $optionsMethod = (new ReflectionClass(ReportsController::class))->getMethod('specificSupplierOptions');
        $options       = $optionsMethod->invoke($controller);
        helper('form');
        $pickerHtml = form_dropdown('supplier_id', $options);

        $this->assertSame('none', array_key_first($options));
        $this->assertArrayHasKey($activeSupplier, $options);
        $this->assertArrayHasKey($deletedSupplier, $options);
        $this->assertArrayHasKey($costSupplier, $options);
        $this->assertStringContainsString('Alpha &amp; Goods (Alice Smith)', $pickerHtml);
        $this->assertStringNotContainsString('&amp;amp;', $pickerHtml);
        $this->assertStringContainsString('Cost Merchant (Cost O&#039;Neil)', $pickerHtml);
        $this->assertStringContainsString('Zulu Deleted (Zed Person) (' . lang('Reports.deleted') . ')', $pickerHtml);
    }

    /**
     * Keeps selected cost and deleted merchants, excludes unrelated options, and escapes names once.
     */
    public function testItemMerchantOptionsRetainSelectionAndEscapeLabels(): void
    {
        $activeId   = $this->createSupplier('A &amp; B', 'A', 'B');
        $xssId      = $this->createSupplier('Bulk <img src=x onerror=alert(1)>', 'Bulk', 'Merchant');
        $costId     = $this->createSupplier('Cost <img src=x onerror=alert(1)>', 'Cost', 'Merchant', COST_SUPPLIER);
        $deletedId  = $this->createSupplier('Deleted &amp; Name', 'Del', 'Eted', GOODS_SUPPLIER, 1);
        $otherId    = $this->createSupplier('Other Deleted', 'Other', 'Deleted', GOODS_SUPPLIER, 1);
        $controller = (new ReflectionClass(ItemsController::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'supplier', new Supplier());
        $optionsMethod = (new ReflectionClass(ItemsController::class))->getMethod('supplierOptions');

        helper('form');
        $costOptions = $optionsMethod->invoke($controller, $costId);
        $costHtml    = form_dropdown('supplier_id', $costOptions, (string) $costId);
        $this->assertStringContainsString('<option value="' . $costId . '" selected="selected">Cost &lt;img src=x onerror=alert(1)&gt;</option>', $costHtml);
        $this->assertStringContainsString('A &amp; B', $costHtml);
        $this->assertStringNotContainsString('&amp;amp;', $costHtml);
        $this->assertStringNotContainsString('Other Deleted', $costHtml);

        $activeOptions = $optionsMethod->invoke($controller, $activeId);
        $activeHtml    = form_dropdown('supplier_id', $activeOptions, (string) $activeId);
        $this->assertStringContainsString('<option value="' . $activeId . '" selected="selected">A &amp; B</option>', $activeHtml);
        $noneHtml = form_dropdown('supplier_id', $activeOptions, '');
        $this->assertStringContainsString('<option value="" selected="selected">' . lang('Items.none') . '</option>', $noneHtml);

        $deletedOptions = $optionsMethod->invoke($controller, $deletedId);
        $deletedHtml    = form_dropdown('supplier_id', $deletedOptions, (string) $deletedId);
        $this->assertStringContainsString('<option value="' . $deletedId . '" selected="selected">Deleted &amp; Name (' . lang('Reports.deleted') . ')</option>', $deletedHtml);
        $this->assertArrayNotHasKey($otherId, $deletedOptions);

        $bulkHtml = form_dropdown('supplier_id', $optionsMethod->invoke($controller));
        $this->assertStringContainsString('A &amp; B', $bulkHtml);
        $this->assertStringContainsString('<option value="' . $xssId . '">Bulk &lt;img src=x onerror=alert(1)&gt;</option>', $bulkHtml);
        $this->assertStringNotContainsString('Bulk <img', $bulkHtml);
        $this->assertStringNotContainsString('Cost &lt;img', $bulkHtml);
        $this->assertArrayHasKey('', $optionsMethod->invoke($controller));
        $missingOptions = $optionsMethod->invoke($controller, 99999999);
        $this->assertArrayNotHasKey(99999999, $missingOptions);
    }

    /**
     * Sums each supplier column and compares both the report footer and Summary Sales.
     *
     * @param array{start_date: string, end_date: string, sale_type: string, location_id: string} $inputs Report filters.
     */
    private function assertSupplierMoneyMatchesSummarySales(array $inputs): void
    {
        $rows = $this->getSupplierRows($inputs);
        $this->dropReportTables();
        $supplierSummary = (new Summary_suppliers())->getSummaryData($inputs);
        $this->dropReportTables();
        $salesSummary = (new Summary_sales())->getSummaryData($inputs);

        foreach (['subtotal', 'tax', 'total', 'cost', 'profit'] as $column) {
            $rowTotal = array_sum(array_map(static fn (array $row): float => (float) $row[$column], $rows));
            $this->assertEqualsWithDelta((float) $supplierSummary[$column], $rowTotal, 0.00001, $inputs['sale_type'] . ' ' . $inputs['location_id'] . ' ' . $column);
            $this->assertEqualsWithDelta((float) $salesSummary[$column], $rowTotal, 0.00001, $inputs['sale_type'] . ' Summary Sales ' . $column);
        }
    }

    /**
     * Runs Summary Suppliers after clearing sales report temporary tables.
     *
     * @return list<array<string, mixed>>
     */
    private function getSupplierRows(array $inputs): array
    {
        $this->dropReportTables();

        return (new Summary_suppliers())->getData($inputs);
    }

    /**
     * Creates a supplier and its matching person row.
     */
    private function createSupplier(string $companyName, string $firstName, string $lastName, int $category = GOODS_SUPPLIER, int $deleted = 0): int
    {
        $this->database->table('people')->insert([
            'first_name'   => $firstName,
            'last_name'    => $lastName,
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
            'account_number' => 'merchant-report-' . bin2hex(random_bytes(4)),
            'category'       => $category,
            'tax_id'         => '',
            'deleted'        => $deleted,
        ]);
        $this->peopleIds[]   = $personId;
        $this->supplierIds[] = $personId;

        return $personId;
    }

    /**
     * Creates a test item assigned to the given merchant, or to no merchant.
     */
    private function createItem(string $name, ?int $supplierId): int
    {
        $this->database->table('items')->insert([
            'name'                  => $name,
            'category'              => 'Merchant report fixture',
            'supplier_id'           => $supplierId,
            'item_number'           => 'merchant-report-' . bin2hex(random_bytes(5)),
            'description'           => $name,
            'cost_price'            => '2.00',
            'unit_price'            => '5.00',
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
     * Saves completed lines with their saved TVA, then moves the sale to the fixture date.
     *
     * @param list<array<string, mixed>> $lines Sale line values.
     */
    private function saveSale(string $saleTime, array $lines, int $saleType = SALE_TYPE_POS): int
    {
        $items       = [];
        $taxByRate   = [];
        $itemTaxRows = [];

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $items[]    = [
                'item_id'             => $line['item_id'],
                'line'                => $lineNumber,
                'description'         => 'Merchant report fixture',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => '0.00',
                'discount_type'       => PERCENT,
                'sale_discount_share' => '0.00',
                'cost_price'          => $line['cost_price'],
                'price'               => $line['price'],
                'item_location'       => $this->locationId,
                'print_option'        => PRINT_YES,
                'return_sale_id'      => $line['return_sale_id'] ?? null,
                'return_line'         => $line['return_line'] ?? null,
            ];

            if ((float) $line['tax'] === 0.0) {
                continue;
            }

            $rate          = '11';
            $itemTaxRows[] = [
                'item_id'           => $line['item_id'],
                'line'              => $lineNumber,
                'name'              => 'TVA',
                'percent'           => $rate,
                'tax_type'          => Tax_lib::TAX_TYPE_EXCLUDED,
                'rounding_code'     => 1,
                'cascade_sequence'  => 0,
                'item_tax_amount'   => $line['tax'],
                'sales_tax_code_id' => null,
                'tax_category_id'   => null,
                'jurisdiction_id'   => null,
            ];
            $taxByRate[$rate] ??= [
                'jurisdiction_id'   => null,
                'tax_category_id'   => null,
                'tax_type'          => Tax_lib::TAX_TYPE_EXCLUDED,
                'tax_group'         => 'TVA',
                'sale_tax_basis'    => '0.0000',
                'sale_tax_amount'   => '0.00',
                'print_sequence'    => count($taxByRate) + 1,
                'name'              => 'TVA',
                'tax_rate'          => $rate,
                'sales_tax_code_id' => null,
                'rounding_code'     => 1,
            ];
            $taxByRate[$rate]['sale_tax_amount'] = number_format((float) $taxByRate[$rate]['sale_tax_amount'] + (float) $line['tax'], 2, '.', '');
        }

        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => '0.00',
            'cash_refund'     => '0.00',
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]];
        $saleStatus = (string) COMPLETED;
        $salesTaxes = [array_values($taxByRate), $itemTaxRows];
        $saleId     = (new Sale())->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $this->employeeId,
            'Merchant report fixture',
            null,
            null,
            null,
            $saleType,
            $payments,
            null,
            $salesTaxes,
        );

        if ($saleId < 1) {
            throw new RuntimeException('Unable to create a merchant report sale fixture.');
        }

        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime]);

        return $saleId;
    }

    /**
     * Drops the temporary tables used by sales report models.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $tableName) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($tableName));
        }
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
