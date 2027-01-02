<?php

namespace Tests;

use App\Libraries\Tax_lib;
use App\Models\Item;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Sale_batches;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

/**
 * Checks the paged Detailed Sales model against hand-worked fixture sales and stable id ordering.
 *
 * @internal
 */
final class DetailedSalesPagesDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $saleIds            = [];
    private array $savedSettings      = [];
    private mixed $savedPersonId      = null;
    private bool $testStatePrepared   = false;
    private int $itemId               = 0;
    private int $locationId           = 0;
    private int $otherLocationId      = 0;
    private int $employeeId           = 0;

    /**
     * Connects to the report test database and prepares one no-stock item for saved fixture sales.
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

        $this->savedSettings           = config(OSPOS::class)->settings;
        $this->savedPersonId           = session()->get('person_id');
        config(OSPOS::class)->settings = array_merge($this->savedSettings, [
            'currency_decimals'         => 2,
            'tax_decimals'              => 2,
            'quantity_decimals'         => 3,
            'number_locale'             => 'en_US',
            'thousands_separator'       => 1,
            'date_or_time_format'       => '',
            'tax_included'              => false,
            'use_destination_based_tax' => false,
            'till_layout'               => 'shop',
            'lbp_exchange_rate'         => '90000',
        ]);

        $location = $this->database->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'asc')->get()->getResultArray();
        $employee = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($location === [] || $employee === null) {
            throw new RuntimeException('Detailed sales page tests need an active location and administrator.');
        }

        $this->locationId      = (int) $location[0]['location_id'];
        $this->otherLocationId = isset($location[1]) ? (int) $location[1]['location_id'] : 0;
        $this->employeeId      = (int) $employee->person_id;
        session()->set('person_id', $this->employeeId);
        $this->testStatePrepared = true;
        $this->itemId            = $this->createItem();
    }

    /**
     * Removes fixture sales and restores the saved settings and employee session.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->dropSalesTempTables();
            if ($this->saleIds !== []) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', array_values(array_unique($this->saleIds)))->delete();
                }
            }
            if ($this->itemId > 0) {
                $this->database->table('inventory')->where('trans_items', $this->itemId)->delete();
                $this->database->table('item_quantities')->where('item_id', $this->itemId)->delete();
                $this->database->table('items')->where('item_id', $this->itemId)->delete();
            }
        }

        if ($this->testStatePrepared) {
            config(OSPOS::class)->settings = $this->savedSettings;
            session()->remove('person_id');
            if ($this->savedPersonId !== null) {
                session()->set('person_id', $this->savedPersonId);
            }
        }

        $this->database          = null;
        $this->saleIds           = [];
        $this->savedSettings     = [];
        $this->savedPersonId     = null;
        $this->testStatePrepared = false;
        $this->itemId            = 0;
        $this->locationId        = 0;
        $this->otherLocationId   = 0;
        $this->employeeId        = 0;
        parent::tearDown();
    }

    /**
     * Returns exactly the selected sales for every report type, including ties and the optional item location.
     */
    public function testIdsMatchSummaryRowsAndKeepTimeThenIdOrder(): void
    {
        $day = '2037-05-10';
        $tax = [
            $this->saleTax('TVA', '0.99', '11', Tax_lib::TAX_TYPE_INCLUDED),
        ];
        $includedTax  = [$this->itemTax(1, 'TVA', '11', '0.99', Tax_lib::TAX_TYPE_INCLUDED)];
        $first        = $this->saveSale($day . ' 10:00:00', [['quantity' => '2', 'price' => '5.00']], COMPLETED, SALE_TYPE_POS, $tax, $includedTax);
        $return       = $this->saveSale($day . ' 10:01:00', [['quantity' => '-1', 'price' => '5.00']], COMPLETED, SALE_TYPE_RETURN);
        $quote        = $this->saveSale($day . ' 10:02:00', [['quantity' => '1', 'price' => '5.00']], SUSPENDED, SALE_TYPE_QUOTE);
        $canceled     = $this->saveSale($day . ' 10:03:00', [['quantity' => '1', 'price' => '5.00']], CANCELED, SALE_TYPE_POS);
        $twoLocations = $this->saveSale($day . ' 10:04:00', [
            ['quantity' => '1', 'price' => '2.00', 'location' => $this->locationId],
            ['quantity' => '1', 'price' => '3.00', 'location' => $this->otherLocationId ?: $this->locationId],
        ]);
        $sameSecondOne = $this->saveSale($day . ' 11:00:15', [['quantity' => '1', 'price' => '4.00']]);
        $sameSecondTwo = $this->saveSale($day . ' 11:00:15', [['quantity' => '1', 'price' => '6.00']]);
        $before        = $this->saveSale('2037-05-09 23:59:59', [['quantity' => '1', 'price' => '50.00']]);
        $after         = $this->saveSale('2037-05-11 00:00:00', [['quantity' => '1', 'price' => '60.00']]);
        $baseIds       = [$first, $return, $quote, $canceled, $twoLocations, $sameSecondOne, $sameSecondTwo];
        $inputs        = $this->reportInputs($day, $day, 'all');

        foreach (['complete', 'sales', 'returns', 'quotes', 'canceled', 'all'] as $type) {
            $inputs['sale_type'] = $type;
            $expected            = match ($type) {
                'complete' => [$first, $return, $twoLocations, $sameSecondOne, $sameSecondTwo],
                'sales'    => [$first, $twoLocations, $sameSecondOne, $sameSecondTwo],
                'returns'  => [$return],
                'quotes'   => [$quote],
                'canceled' => [$canceled],
                default    => $baseIds,
            };
            $ids = $this->detailedSales()->getKeys($inputs);
            $this->assertSame($expected, $ids, 'Unexpected exact ids for type ' . $type . '.');

            $this->detailedSales()->create($inputs);
            $summaryIds = array_map(static fn (array $row): int => (int) $row['sale_id'], $this->detailedSales()->getSummaryRows($inputs));
            $this->assertSame($ids, $summaryIds, 'The id query and summary query must select the same rows.');
        }

        if ($this->otherLocationId > 0) {
            $inputs['sale_type']   = 'all';
            $inputs['location_id'] = (string) $this->otherLocationId;
            $locationIds           = $this->detailedSales()->getKeys($inputs);
            $this->assertSame([$twoLocations], $locationIds);
            $this->detailedSales()->create($inputs);
            $locationSummaryIds = array_map(static fn (array $row): int => (int) $row['sale_id'], $this->detailedSales()->getSummaryRows($inputs));
            $this->assertSame($locationIds, $locationSummaryIds);
        }

        $inputs['sale_type']   = 'all';
        $inputs['location_id'] = 'all';
        $ids                   = $this->detailedSales()->getKeys($inputs);
        $this->assertNotContains($before, $ids);
        $this->assertNotContains($after, $ids);
    }

    /**
     * Keeps chosen id order and verifies the included-tax receipt with amounts worked out from $10 paid.
     */
    public function testSaleIdsRowsAndLastSaleLimitPreserveReceiptAmounts(): void
    {
        $day   = '2037-05-12';
        $first = $this->saveSale(
            $day . ' 10:00:00',
            [['quantity' => '2', 'price' => '5.00']],
            COMPLETED,
            SALE_TYPE_POS,
            [$this->saleTax('TVA', '0.99', '11', Tax_lib::TAX_TYPE_INCLUDED)],
            [$this->itemTax(1, 'TVA', '11', '0.99', Tax_lib::TAX_TYPE_INCLUDED)],
        );
        $later  = $this->saveSale($day . ' 10:01:00', [['quantity' => '1', 'price' => '2.00']]);
        $inputs = $this->reportInputs($day, $day, 'sales');

        $this->detailedSales()->create($inputs);
        $periodRows  = $this->detailedSales()->getSummaryRows($inputs);
        $periodFirst = array_values(array_filter($periodRows, static fn (array $row): bool => (int) $row['sale_id'] === $first))[0];
        // Hand math: $10.00 paid includes 11% TVA, so $10 / 1.11 = $9.009..., rounded to $9.01; the VAT rounds to $0.99.
        $this->assertSame('9.01', bcadd((string) $periodFirst['subtotal'], '0', 2));
        $this->assertSame('0.99', bcadd((string) $periodFirst['tax'], '0', 2));
        $this->assertSame('10.00', bcadd((string) $periodFirst['total'], '0', 2));

        $this->detailedSales()->create(['sale_ids' => [$later, $first], 'sale_type' => 'all', 'location_id' => 'all']);
        $requestedRows = $this->detailedSales()->getSummaryRows(['sale_type' => 'all', 'location_id' => 'all']);
        $byId          = array_column($requestedRows, null, 'sale_id');
        $this->assertSame([$first, $later], array_map(static fn (array $row): int => (int) $row['sale_id'], $requestedRows));
        $this->assertSame('9.01', bcadd((string) $byId[$first]['subtotal'], '0', 2));
        $this->assertSame('0.99', bcadd((string) $byId[$first]['tax'], '0', 2));
        $this->assertSame('10.00', bcadd((string) $byId[$first]['total'], '0', 2));

        $limited = $inputs + ['last_sale_id' => $first];
        $this->detailedSales()->create($limited);
        $limitedRows = $this->detailedSales()->getSummaryRows($limited);
        $this->assertSame([$first], array_map(static fn (array $row): int => (int) $row['sale_id'], $limitedRows));
        $this->assertSame('10.00', bcadd((string) $this->detailedSales()->getSummaryData($limited)['total'], '0', 2));
        $this->assertSame(['count' => 1, 'id_sum' => $first], $this->detailedSales()->getRowCheck($limited));
        $limitedValues = array_column($limitedRows, 'total', 'sale_id');
        $this->assertArrayNotHasKey($later, $limitedValues);
        $formattedRows = array_map(static fn (array $row): array => ['id' => (int) $row['sale_id'], 'total' => '$' . number_format((float) $row['total'], 2, '.', '')], $limitedRows);
        $this->assertSame([], $this->searchRows($formattedRows, '2.00'));
    }

    /**
     * Preserves getData's summary/details/rewards shape and searches formatted values like bootstrap-table.
     */
    public function testDataShapeAndFormattedSearchRules(): void
    {
        $day = '2037-05-13';
        $this->saveSale($day . ' 10:00:00', [['quantity' => '4', 'price' => '10.00']]);
        $inputs = $this->reportInputs($day, $day, 'all') + ['definition_ids' => []];
        $this->detailedSales()->create($inputs);
        $data = $this->detailedSales()->getData($inputs);
        $this->assertSame(['summary', 'details', 'rewards'], array_keys($data));
        $this->assertCount(1, $data['summary']);
        $this->assertArrayHasKey(0, $data['details']);
        $this->assertArrayHasKey(0, $data['rewards']);

        $rows = [
            ['id' => 1, 'type_code' => 'POS', 'quantity' => '4.000', 'customer_name' => 'مريم', 'total' => '$10.00', 'comment' => null, 'edit' => '<a class="modal-dlg">sale</a>'],
            ['id' => 2, 'type_code' => 'RET', 'quantity' => '2.000', 'customer_name' => 'Other', 'total' => '$2.00', 'comment' => null, 'edit' => '<a class="modal-dlg">sale</a>'],
        ];
        $report = $this->detailedSales();
        $this->assertSame([1], array_column($this->searchRows($rows, 'pos'), 'id'));
        $this->assertSame([1], array_column($this->searchRows($rows, 'POS'), 'id'));
        $this->assertSame([1], array_column($this->searchRows($rows, 'مريم'), 'id'));
        $this->assertSame([1], array_column($this->searchRows($rows, '10.00'), 'id'));
        $this->assertSame([1], array_column($this->searchRows($rows, '>3'), 'id'));
        $this->assertSame([], $this->searchRows($rows, 'modal'));
        $this->assertSame([], $this->searchRows($rows, 'null'));
        $this->assertTrue($report->isSortableSummaryField('total'));
        $this->assertFalse($report->isSortableSummaryField('payment_type'));
    }

    /**
     * Rejects invalid id requests and proves a failed report-table fill raises instead of returning fewer rows.
     */
    public function testPageInputValidationAndFailedFill(): void
    {
        $report = $this->detailedSales();
        $this->assertNull($this->detailedSales()->validateKeys('12-nope'));
        $this->assertNull($this->detailedSales()->validateKeys(implode('-', range(1, 501))));
        $this->assertNull($this->detailedSales()->validateKeys(str_repeat('9', 40)));
        $this->assertSame([12, 13], $this->detailedSales()->validateKeys('12-13'));
        $this->assertFalse($report->isSortableSummaryField('unknown_column'));

        $day = '2037-05-14';
        $this->saveSale($day . ' 10:00:00', [['quantity' => '1', 'price' => '1.00']]);
        $debug  = $this->database->DBDebug;
        $table  = 'detailed_sales_failed_fill_temp';
        $select = fn (string $where): string => 'SELECT sales.sale_id FROM ' . $this->database->prefixTable('sales') . ' AS sales WHERE (' . $where . ')'
            . (str_contains($where, 'BETWEEN 0 AND 0') ? '' : ' AND missing_column = 1');
        $this->setPrivateProperty($this->database, 'DBDebug', false); // As in production.

        try {
            $this->expectException(DatabaseException::class);
            (new Sale_batches())->fill($table, 'PRIMARY KEY(sale_id)', "DATE(sales.sale_time) = '" . $day . "'", $select);
        } finally {
            $this->setPrivateProperty($this->database, 'DBDebug', $debug);
            (new Sale_batches())->drop($table);
        }
    }

    /**
     * Returns the formatted rows that match the search text.
     */
    private function searchRows(array $rows, string $text): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $this->detailedSales()->matchesSearch($row, $text)));
    }

    /**
     * Creates one untracked-stock item used by all report fixtures.
     */
    private function createItem(): int
    {
        $item = [
            'name'                  => 'Detailed sales fixture مريم',
            'category'              => 'Detailed sales fixture',
            'supplier_id'           => null,
            'item_number'           => 'detailed-sales-' . bin2hex(random_bytes(5)),
            'description'           => 'Detailed sales fixture',
            'cost_price'            => '0.50',
            'unit_price'            => '1.00',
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
        ];
        if (! (new Item())->save_value($item)) {
            throw new RuntimeException('Unable to create the detailed sales test item.');
        }

        return (int) $item['item_id'];
    }

    /**
     * Saves a fixture receipt and remembers it for cleanup.
     *
     * @param list<array<string, mixed>> $lines      Sale lines with quantity, price, and optional location.
     * @param list<array<string, mixed>> $salesTaxes Saved sale tax rows.
     * @param list<array<string, mixed>> $itemTaxes  Saved item tax rows.
     */
    private function saveSale(string $saleTime, array $lines, int $status = COMPLETED, int $saleType = SALE_TYPE_POS, array $salesTaxes = [], array $itemTaxes = []): int
    {
        $items = [];

        foreach ($lines as $index => $line) {
            $items[] = [
                'item_id'             => $this->itemId,
                'line'                => $index + 1,
                'description'         => 'مريم',
                'serialnumber'        => '',
                'quantity'            => $line['quantity'],
                'discount'            => '0.00',
                'discount_type'       => PERCENT,
                'sale_discount_share' => '0.00',
                'cost_price'          => '0.50',
                'price'               => $line['price'],
                'item_location'       => $line['location'] ?? $this->locationId,
                'print_option'        => PRINT_YES,
            ];
        }

        foreach ($itemTaxes as &$itemTax) {
            $itemTax['item_id'] = $this->itemId;
        }
        unset($itemTax);

        $taxes      = [$salesTaxes, $itemTaxes];
        $saleStatus = (string) $status;
        $saleId     = (new Sale())->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $this->employeeId,
            'Detailed sales fixture',
            null,
            null,
            null,
            $saleType,
            [],
            null,
            $taxes,
            null,
            null,
        );
        if ($saleId < 1) {
            throw new RuntimeException('Unable to create the detailed sales fixture sale.');
        }
        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime]);

        return $saleId;
    }

    /**
     * Builds a saved receipt-level tax row.
     */
    private function saleTax(string $name, string $amount, string $rate, int $taxType): array
    {
        return [
            'jurisdiction_id'   => null,
            'tax_category_id'   => null,
            'tax_type'          => $taxType,
            'tax_group'         => $name,
            'sale_tax_basis'    => '1.0000',
            'sale_tax_amount'   => $amount,
            'print_sequence'    => 1,
            'name'              => $name,
            'tax_rate'          => $rate,
            'sales_tax_code_id' => null,
            'rounding_code'     => 1,
        ];
    }

    /**
     * Builds one saved item tax row.
     */
    private function itemTax(int $line, string $name, string $rate, string $amount, int $taxType): array
    {
        return [
            'line'              => $line,
            'name'              => $name,
            'percent'           => $rate,
            'tax_type'          => $taxType,
            'rounding_code'     => 1,
            'cascade_sequence'  => 0,
            'item_tax_amount'   => $amount,
            'sales_tax_code_id' => null,
            'tax_category_id'   => null,
            'jurisdiction_id'   => null,
        ];
    }

    /**
     * Builds the date and type filters consumed by Detailed Sales.
     */
    private function reportInputs(string $start, string $end, string $type): array
    {
        return ['start_date' => $start, 'end_date' => $end, 'sale_type' => $type, 'location_id' => 'all'];
    }

    /**
     * Creates the report model bound to the test database.
     */
    private function detailedSales(): Detailed_sales
    {
        return new Detailed_sales();
    }

    /**
     * Drops connection-local report working tables made by a test.
     */
    private function dropSalesTempTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_paid_lines_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }
}
