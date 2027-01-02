<?php

namespace Tests;

use App\Controllers\Reports as ReportsController;
use App\Libraries\Tax_lib;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Receiving;
use App\Models\Reports\Detailed_receivings;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Paged_report;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Specific_customer;
use App\Models\Reports\Specific_discount;
use App\Models\Reports\Specific_employee;
use App\Models\Reports\Specific_supplier;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Checks shared paged reports against saved rows, filters, and hand-worked totals.
 *
 * @internal
 */
final class PagedReportsDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DAY = '2037-08-14';

    private ?BaseConnection $database  = null;
    private array $savedSettings       = [];
    private array $savedSession        = [];
    private array $saleIds             = [];
    private array $receivingIds        = [];
    private array $itemIds             = [];
    private array $locationIds         = [];
    private array $peopleIds           = [];
    private array $supplierIds         = [];
    private int $employeeId            = 0;
    private int $customerId            = 0;
    private int $supplierId            = 0;
    private int $locationId            = 0;
    private int $otherLocationId       = 0;
    private bool $createdOtherLocation = false;
    private int $plainItemId           = 0;
    private int $merchantItemId        = 0;

    /**
     * Connects to the report test database and creates isolated people, items, and locations.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper(['currency', 'locale', 'sale', 'tabular']);

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->savedSettings           = config(OSPOS::class)->settings;
        $this->savedSession            = $_SESSION ?? [];
        config(OSPOS::class)->settings = array_merge($this->savedSettings, [
            'barcode_generate_if_empty'         => '0',
            'currency_decimals'                 => 2,
            'tax_decimals'                      => 2,
            'quantity_decimals'                 => 3,
            'date_or_time_format'               => '',
            'tax_included'                      => false,
            'use_destination_based_tax'         => false,
            'receiving_calculate_average_price' => false,
            'receiving_cost_includes_vat'       => false,
            'till_layout'                       => 'shop',
            'lbp_exchange_rate'                 => '90000',
        ]);

        $employee = $this->database->table('employees')->select('person_id')->where('deleted', 0)->orderBy('person_id')->get()->getRow();
        $location = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($employee === null || $location === null) {
            throw new RuntimeException('Paged report tests need an active employee and stock location.');
        }
        $this->employeeId    = (int) $employee->person_id;
        $this->locationId    = (int) $location->location_id;
        $this->locationIds[] = $this->locationId;
        session()->set('person_id', $this->employeeId);
        $this->otherLocationId = $this->findOrCreateOtherLocation();
        $this->customerId      = $this->createCustomer();
        $this->supplierId      = $this->createSupplier();
        $this->plainItemId     = $this->createItem('Paged report no merchant', null);
        $this->merchantItemId  = $this->createItem('Paged report merchant', $this->supplierId);
    }

    /**
     * Removes fixture transactions, temporary tables, and restores test session settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            (new Sales_snapshot())->drop();
            $this->dropReportTables();
            if ($this->saleIds !== []) {
                $this->database->table('audit_log')->where('record_type', 'sale')->whereIn('record_id', $this->saleIds)->delete();

                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
                }
            }
            if ($this->receivingIds !== []) {
                $this->database->table('audit_log')->where('record_type', 'receiving')->whereIn('record_id', $this->receivingIds)->delete();

                foreach (['receivings_items', 'receivings'] as $table) {
                    $this->database->table($table)->whereIn('receiving_id', $this->receivingIds)->delete();
                }
            }
            if ($this->itemIds !== []) {
                $this->database->table('audit_log')->where('record_type', 'item')->whereIn('record_id', $this->itemIds)->delete();
                $this->database->table('inventory')->whereIn('trans_items', $this->itemIds)->delete();
                $this->database->table('item_quantities')->whereIn('item_id', $this->itemIds)->delete();
                $this->database->table('items_taxes')->whereIn('item_id', $this->itemIds)->delete();
                $this->database->table('items')->whereIn('item_id', $this->itemIds)->delete();
            }
            if ($this->supplierIds !== []) {
                $this->database->table('suppliers')->whereIn('person_id', $this->supplierIds)->delete();
            }
            if ($this->customerId > 0) {
                $this->database->table('customers')->where('person_id', $this->customerId)->delete();
            }
            if ($this->peopleIds !== []) {
                $this->database->table('people')->whereIn('person_id', $this->peopleIds)->delete();
            }
            if ($this->createdOtherLocation && $this->otherLocationId > 0) {
                $this->database->table('stock_locations')->where('location_id', $this->otherLocationId)->delete();
            }
            $this->database->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        $_SESSION                      = $this->savedSession;
        config(OSPOS::class)->settings = $this->savedSettings;
        Services::resetSingle('request');
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Matches each paged sales key query to its working rows across types, payment choices, ties, and date edges.
     */
    public function testSaleReportKeysMatchWorkingRowsAndKeepFilterOrder(): void
    {
        $before        = $this->saveSale('2037-08-13 23:59:59', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '1.00']]);
        $posOne        = $this->saveSale(self::REPORT_DAY . ' 10:00:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '2.00']]);
        $posTwo        = $this->saveSale(self::REPORT_DAY . ' 10:00:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '3.00']]);
        $invoice       = $this->saveSale(self::REPORT_DAY . ' 10:01:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '4.00']], SALE_TYPE_INVOICE);
        $return        = $this->saveSale(self::REPORT_DAY . ' 10:02:00', [['item_id' => $this->plainItemId, 'quantity' => '-1', 'price' => '5.00']], SALE_TYPE_RETURN);
        $quote         = $this->saveSale(self::REPORT_DAY . ' 10:03:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '6.00']], SALE_TYPE_QUOTE, SUSPENDED);
        $workOrder     = $this->saveSale(self::REPORT_DAY . ' 10:04:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '7.00']], SALE_TYPE_WORK_ORDER, SUSPENDED);
        $cancelled     = $this->saveSale(self::REPORT_DAY . ' 10:05:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '8.00']], SALE_TYPE_POS, CANCELED);
        $otherLocation = $this->saveSale(self::REPORT_DAY . ' 10:06:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '9.00', 'location' => $this->otherLocationId]]);
        $after         = $this->saveSale('2037-08-15 00:00:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '9.00']]);
        $dayInputs     = ['start_date' => self::REPORT_DAY, 'end_date' => self::REPORT_DAY, 'location_id' => 'all'];

        $reports = [
            new Detailed_sales(),
            new Specific_customer(),
            new Specific_employee(),
            new Specific_discount(),
            new Specific_supplier(),
        ];

        foreach ($reports as $report) {
            $inputs = $dayInputs + ['sale_type' => 'all'];
            if ($report instanceof Specific_customer) {
                $inputs += ['customer_id' => $this->customerId, 'payment_type' => 'all'];
            } elseif ($report instanceof Specific_employee) {
                $inputs += ['employee_id' => $this->employeeId];
            } elseif ($report instanceof Specific_discount) {
                $inputs += ['discount' => '0', 'discount_type' => PERCENT];
            } elseif ($report instanceof Specific_supplier) {
                $inputs += ['supplier_id' => 'none'];
            }

            foreach (['complete', 'sales', 'quotes', 'work_orders', 'canceled', 'returns', 'all'] as $type) {
                $inputs['sale_type'] = $type;
                $this->assertReportKeysMatchRows($report, $inputs);
            }
        }

        $detailed = new Detailed_sales();

        foreach ([
            'complete'    => [$posOne, $posTwo, $invoice, $return, $otherLocation],
            'sales'       => [$posOne, $posTwo, $invoice, $otherLocation],
            'quotes'      => [$quote],
            'work_orders' => [$workOrder],
            'canceled'    => [$cancelled],
            'returns'     => [$return],
            'all'         => [$posOne, $posTwo, $invoice, $return, $quote, $workOrder, $cancelled, $otherLocation],
        ] as $type => $expected) {
            $inputs = $dayInputs + ['sale_type' => $type];
            $this->assertSame($expected, $detailed->getKeys($inputs), 'Sale type: ' . $type);
        }
        $this->assertNotContains($before, $detailed->getKeys($dayInputs + ['sale_type' => 'all']));
        $this->assertNotContains($after, $detailed->getKeys($dayInputs + ['sale_type' => 'all']));
        $this->assertSame([$otherLocation], $detailed->getKeys(array_merge($dayInputs, ['sale_type' => 'all', 'location_id' => (string) $this->otherLocationId])));

        $merchant       = new Specific_supplier();
        $merchantInputs = $dayInputs + ['sale_type' => 'all', 'supplier_id' => 'none'];
        $this->assertSame(
            array_map(fn (int $saleId): string => $saleId . '_' . $this->plainItemId, [$posOne, $posTwo, $invoice, $return, $quote, $workOrder, $cancelled, $otherLocation]),
            $merchant->getKeys($merchantInputs),
        );
        $this->assertFalse($merchant->matchesSearch(['key' => '123_456', 'id' => 123, 'type_code' => 'POS'], '456'));
        $this->assertTrue($merchant->matchesSearch(['key' => '123_456', 'id' => 123, 'type_code' => 'POS'], '123'));
    }

    /**
     * Matches every customer payment filter to its translated payment label and the invoice special case.
     */
    public function testCustomerReportKeysMatchEveryPaymentChoice(): void
    {
        $saleIds = [];

        foreach ([
            'cash'   => lang('Sales.cash'),
            'due'    => lang('Sales.due'),
            'check'  => lang('Sales.check'),
            'credit' => lang('Sales.credit'),
            'debit'  => lang('Sales.debit'),
        ] as $choice => $label) {
            $saleIds[$choice] = $this->saveSale(self::REPORT_DAY . ' 11:' . str_pad((string) count($saleIds), 2, '0', STR_PAD_LEFT) . ':00', [
                ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '10.00'],
            ], SALE_TYPE_POS, COMPLETED, [[
                'payment_type' => lang('Sales.cash'), 'payment_amount' => '10.00', 'cash_refund' => '0.00', 'cash_adjustment' => 0,
            ]]);
            // The till takes cash only, so the other kinds exist only in sales from before.
            $this->database->table('sales_payments')->where('sale_id', $saleIds[$choice])->update(['payment_type' => $label]);
        }
        $saleIds['invoices'] = $this->saveSale(self::REPORT_DAY . ' 11:06:00', [['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '12.00']], SALE_TYPE_INVOICE);

        $report = new Specific_customer();
        $inputs = [
            'start_date'  => self::REPORT_DAY,
            'end_date'    => self::REPORT_DAY,
            'sale_type'   => 'all',
            'customer_id' => $this->customerId,
            'location_id' => 'all',
        ];

        foreach ($saleIds as $choice => $saleId) {
            $inputs['payment_type'] = $choice;
            $this->assertSame([$saleId], $report->getKeys($inputs), 'Customer payment choice: ' . $choice);
            $this->assertReportKeysMatchRows($report, $inputs);
        }

        // A sale without a payment or a customer keeps them as null, which the table shows as a dash.
        $this->database->table('sales')->where('sale_id', $saleIds['invoices'])->update(['comment' => '', 'customer_id' => null]);
        $address = ['specific_employees', [self::REPORT_DAY, self::REPORT_DAY, (string) $this->employeeId, 'all']];
        $row     = $this->reportPart(...[...$address, ['part' => 'rows', 'ids' => (string) $saleIds['invoices']]])['body']['rows'][0];
        $this->assertNull($row['payment_type']);
        $this->assertSame('', $row['comment']);
        $this->assertNull($row['customer_name']);
        $this->assertSame([$saleIds['cash']], $this->reportPart(...[...$address, ['part' => 'search', 'search' => lang('Sales.cash')]])['body']['ids']);
        // The edit button and its address are not text on the screen.
        $this->assertSame([], $this->reportPart(...[...$address, ['part' => 'search', 'search' => 'modal-dlg']])['body']['ids']);
        $this->database->table('sales')->where('sale_id', $saleIds['invoices'])->update(['customer_id' => $this->customerId]);

        // An unknown payment choice leaves no sale out, and the type Sales holds receipts and invoices.
        $inputs['payment_type'] = 'unknown-option';
        $inputs['sale_type']    = 'sales';
        $this->assertSame(array_values($saleIds), $report->getKeys($inputs));
    }

    /**
     * Keeps discount totals on matching lines while opened lines preserve both saved lines separately.
     */
    public function testDiscountSummaryFiltersLinesButOpenedLinesRemainWholeAndUngrouped(): void
    {
        $saleId = $this->saveSale(self::REPORT_DAY . ' 12:00:00', [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '10.00', 'discount' => '50.00', 'discount_type' => PERCENT],
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '10.00', 'discount' => '0.00', 'discount_type' => PERCENT],
        ]);
        $inputs = [
            'start_date'    => self::REPORT_DAY,
            'end_date'      => self::REPORT_DAY,
            'sale_type'     => 'all',
            'discount'      => '50',
            'discount_type' => PERCENT,
            'location_id'   => 'all',
        ];
        $report = new Specific_discount();
        $report->create($inputs);
        $rows = $report->getSummaryRows($inputs);
        $this->assertSame([$saleId], $report->getKeys($inputs));
        $this->assertCount(1, $rows);
        $this->assertSame('1.000', to_quantity_decimals($rows[0]['items_purchased']));
        // Hand math: the matching $10.00 line is discounted by 50%, so it contributes $5.00; the other $10.00 line is excluded.
        $this->assertSame('5.00', bcadd((string) $report->getSummaryData($inputs)['total'], '0', 2));

        $lines = $report->getSaleLines($saleId, []);
        $this->assertCount(2, $lines);
        $this->assertSame(['1.000', '1.000'], array_map(static fn (array $row): string => to_quantity_decimals($row['quantity_purchased']), $lines));

        foreach ([new Specific_customer(), new Specific_employee(), new Specific_discount()] as $lineReport) {
            $lineReport->create(['sale_ids' => [$saleId]]);
            $this->assertCount(2, $lineReport->getSaleLines($saleId, []));
        }
        $legacyData = $report->getData($inputs);
        $this->assertCount(2, $legacyData['details'][0]);
    }

    /**
     * Keeps included TVA, added TVA, a return, and a canceled row at their hand-calculated receipt amounts.
     */
    public function testSalesKeepIncludedAddedTaxReturnsAndCanceledAmounts(): void
    {
        $included = $this->saveSale(self::REPORT_DAY . ' 12:30:00', [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '10.00'],
        ], SALE_TYPE_POS, COMPLETED, [], [
            [$this->saleTax('TVA', '0.91', '10', Tax_lib::TAX_TYPE_INCLUDED)],
            [$this->itemTax(1, 'TVA', '10', '0.91', Tax_lib::TAX_TYPE_INCLUDED)],
        ]);
        $added = $this->saveSale(self::REPORT_DAY . ' 12:31:00', [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '10.00'],
        ], SALE_TYPE_POS, COMPLETED, [], [
            [$this->saleTax('TVA', '1.00', '10', Tax_lib::TAX_TYPE_EXCLUDED)],
            [$this->itemTax(1, 'TVA', '10', '1.00', Tax_lib::TAX_TYPE_EXCLUDED)],
        ]);
        $returned = $this->saveSale(self::REPORT_DAY . ' 12:32:00', [
            ['item_id' => $this->plainItemId, 'quantity' => '-1', 'price' => '2.00'],
        ], SALE_TYPE_RETURN);
        $cancelled = $this->saveSale(self::REPORT_DAY . ' 12:33:00', [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '4.00'],
        ], SALE_TYPE_POS, CANCELED);

        $inputs = ['start_date' => self::REPORT_DAY, 'end_date' => self::REPORT_DAY, 'sale_type' => 'all', 'location_id' => 'all'];
        $report = new Detailed_sales();
        $report->create($inputs);
        $rows = array_column($report->getSummaryRows($inputs), null, 'sale_id');

        // $10.00 including 10% TVA is $9.09 goods plus $0.91 TVA.
        $this->assertSame('9.09', bcadd((string) $rows[$included]['subtotal'], '0', 2));
        $this->assertSame('0.91', bcadd((string) $rows[$included]['tax'], '0', 2));
        $this->assertSame('10.00', bcadd((string) $rows[$included]['total'], '0', 2));
        // $10.00 goods plus 10% TVA is $1.00 tax and $11.00 total.
        $this->assertSame('10.00', bcadd((string) $rows[$added]['subtotal'], '0', 2));
        $this->assertSame('1.00', bcadd((string) $rows[$added]['tax'], '0', 2));
        $this->assertSame('11.00', bcadd((string) $rows[$added]['total'], '0', 2));
        // A one-unit return at $2.00 records -$2.00; a canceled one-unit sale keeps its saved $4.00 row.
        $this->assertSame('-2.00', bcadd((string) $rows[$returned]['total'], '0', 2));
        $this->assertSame('4.00', bcadd((string) $rows[$cancelled]['total'], '0', 2));
    }

    /**
     * Preserves cents when a customer-narrowed snapshot copies the whole cash-rounded sale.
     */
    public function testNarrowSnapshotKeepsAllSaleLinesAndCashRoundingCents(): void
    {
        config(OSPOS::class)->settings['currency_decimals'] = 0;
        $saleId                                             = $this->saveSale(self::REPORT_DAY . ' 13:00:00', [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'price' => '5.00'],
            ['item_id' => $this->merchantItemId, 'quantity' => '1', 'price' => '5.03'],
        ], SALE_TYPE_POS, COMPLETED, [
            ['payment_type' => lang('Sales.cash'), 'payment_amount' => '10.00', 'cash_refund' => '0.00', 'cash_adjustment' => 0],
            ['payment_type' => lang('Sales.cash'), 'payment_amount' => '0.02', 'cash_refund' => '0.00', 'cash_adjustment' => 1],
        ]);
        $report = new Specific_customer();
        $inputs = [
            'start_date'   => self::REPORT_DAY,
            'end_date'     => self::REPORT_DAY,
            'sale_type'    => 'all',
            'customer_id'  => $this->customerId,
            'payment_type' => 'all',
            'location_id'  => 'all',
        ];
        $snapshot = new Sales_snapshot();
        $snapshot->take(self::REPORT_DAY, self::REPORT_DAY);
        $report->create($inputs);
        $whole = $report->getSummaryData($inputs);
        $snapshot->take(self::REPORT_DAY, self::REPORT_DAY, null, $report->getSnapshotCondition($inputs));
        $report->create($inputs);
        $narrowed = $report->getSummaryData($inputs);

        // Hand math: $10.03 of goods rounds to $10.00 at zero currency decimals, then the saved $0.02 adjustment is added.
        $this->assertSame('10.02', bcadd((string) $whole['total'], '0', 2));
        $this->assertSame(bcadd((string) $whole['total'], '0', 2), bcadd((string) $narrowed['total'], '0', 2));
        $this->assertSame([$saleId], $report->getKeys($inputs));
        $snapshot->drop();
    }

    /**
     * Matches receiving keys and page totals across type, location, merchant, newest order, and removed rows.
     */
    public function testReceivingKeysFiltersOrderingIncompletePoundsAndRemovedRows(): void
    {
        $merchantReceipt = $this->saveReceiving(self::REPORT_DAY . ' 09:00:00', $this->supplierId, [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'location' => $this->locationId],
            ['item_id' => $this->merchantItemId, 'quantity' => '2', 'location' => $this->otherLocationId],
        ], 180000);
        $return = $this->saveReceiving(self::REPORT_DAY . ' 10:00:00', $this->supplierId, [
            ['item_id' => $this->plainItemId, 'quantity' => '-1', 'location' => $this->locationId],
        ], 90000, false, true);
        $requisition = $this->saveReceiving(self::REPORT_DAY . ' 11:00:00', $this->supplierId, [
            ['item_id' => $this->plainItemId, 'quantity' => '0', 'location' => $this->locationId],
        ], 0, true);
        $noMerchant = $this->saveReceiving(self::REPORT_DAY . ' 12:00:00', null, [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'location' => $this->locationId],
        ], 90000);
        $inputs = [
            'start_date'     => self::REPORT_DAY,
            'end_date'       => self::REPORT_DAY,
            'receiving_type' => 'all',
            'location_id'    => 'all',
            'supplier_id'    => 'all',
            'definition_ids' => [],
        ];
        $report = new Detailed_receivings();

        foreach (['all', 'receiving', 'returns', 'requisitions', 'unknown'] as $type) {
            $inputs['receiving_type'] = $type;
            $this->assertReportKeysMatchRows($report, $inputs);
        }
        $inputs['receiving_type'] = 'receiving';
        $inputs['location_id']    = (string) $this->locationId;
        $this->assertSame([$merchantReceipt, $noMerchant], $report->getKeys($inputs));
        $inputs['location_id'] = (string) $this->otherLocationId;
        $this->assertSame([$merchantReceipt], $report->getKeys($inputs));
        $inputs['location_id']    = 'all';
        $inputs['receiving_type'] = 'returns';
        $this->assertSame([$return], $report->getKeys($inputs));
        $inputs['receiving_type'] = 'requisitions';
        $this->assertSame([$requisition], $report->getKeys($inputs));
        $inputs['receiving_type'] = 'all';
        $inputs['supplier_id']    = (string) $this->supplierId;
        $this->assertSame([$merchantReceipt, $return, $requisition], $report->getKeys($inputs));
        $inputs['supplier_id'] = 'all';
        $inputs['order']       = 'newest';
        $this->assertSame([$noMerchant, $requisition, $return, $merchantReceipt], $report->getKeys($inputs));

        $filtered                   = $inputs + ['receiving_ids' => [$merchantReceipt, $return, $requisition]];
        $filtered['order']          = '';
        $filtered['receiving_type'] = 'all';
        $filtered['supplier_id']    = (string) $this->supplierId;
        $filtered['location_id']    = (string) $this->locationId;
        $report->create($filtered);
        $pageSummary = $report->getSummaryData($filtered);
        $pageRows    = $report->getSummaryRows($filtered);
        $this->assertSame([$merchantReceipt, $return, $requisition], array_map(static fn (array $row): int => (int) $row['receiving_id'], $pageRows));
        $this->assertNull($pageRows[0]['lbp_total']);

        $this->dropReceivingTempTable();
        $wholeInputs                   = $inputs;
        $wholeInputs['order']          = '';
        $wholeInputs['receiving_type'] = 'all';
        $wholeInputs['supplier_id']    = (string) $this->supplierId;
        $wholeInputs['location_id']    = (string) $this->locationId;
        $report->create($wholeInputs);
        $wholeSummary = $report->getSummaryData($wholeInputs);
        // A location slice leaves one of the two merchant receipt lines out, so its saved 180000 LBP total is incomplete in both paths.
        $this->assertSame($wholeSummary['lbp_total'], $pageSummary['lbp_total']);
        $this->assertSame(bcadd((string) $wholeSummary['total'], '0', 2), bcadd((string) $pageSummary['total'], '0', 2));
        $limitedInputs = $wholeInputs + ['last_receiving_id' => $return];
        $this->dropReceivingTempTable();
        $report->create($limitedInputs);
        $this->assertSame([$merchantReceipt, $return], $report->getKeys($limitedInputs));

        // A receiving with quantities 1 and 0 is not in the list of transfers, but its 0 line counts in their footer.
        // Its number is the newest, so the footer may not stop at the newest number in the list.
        $mixed = $this->saveReceiving(self::REPORT_DAY . ' 13:00:00', $this->supplierId, [
            ['item_id' => $this->plainItemId, 'quantity' => '1', 'location' => $this->locationId],
            ['item_id' => $this->merchantItemId, 'quantity' => '0', 'location' => $this->locationId],
        ], 90000);
        $transfers = [self::REPORT_DAY, self::REPORT_DAY, 'requisitions'];
        $listed    = $this->reportPart('detailed_receivings', $transfers, ['part' => 'ids'])['body'];
        $this->assertSame(['ids' => [$requisition], 'last' => $mixed], $listed);
        // One of its two lines is left out, so the pound total is unknown and stays empty.
        $footer = $this->reportPart('detailed_receivings', $transfers, ['part' => 'totals', 'last' => (string) $listed['last']])['body'];
        $this->assertStringEndsWith('<span dir="ltr"></span></div>', $footer['html']);
        $this->assertSame([1, $requisition], [$footer['count'], $footer['id_sum']]);

        // Two reads after each other on one connection each give their own receivings.
        $report->create(['receiving_ids' => [$merchantReceipt]] + $wholeInputs);
        $report->create(['location_id' => 'all', 'supplier_id' => 'all'] + $wholeInputs);
        $this->assertSame([$merchantReceipt, $return, $requisition, $noMerchant, $mixed], array_map(static fn (array $row): int => (int) $row['receiving_id'], $report->getSummaryRows(['location_id' => 'all'] + $wholeInputs)));

        $rowPart = $this->receivingPart(['part' => 'rows', 'ids' => (string) $merchantReceipt]);
        $this->assertArrayNotHasKey('profit', $rowPart['rows'][0]);
        $linePart = $this->reportPart('detailed_receivings', [self::REPORT_DAY, self::REPORT_DAY, 'all'], ['part' => 'lines', 'row_id' => (string) $merchantReceipt]);
        $this->assertSame(200, $linePart['status']);
        $this->assertCount(2, $linePart['body']['details']);

        $this->dropReceivingTempTable();
        $report->create(['receiving_ids' => [$noMerchant], 'receiving_type' => 'all', 'location_id' => 'all', 'supplier_id' => 'all']);
        $this->database->table('receivings_items')->where('receiving_id', $noMerchant)->delete();
        $this->database->table('receivings')->where('receiving_id', $noMerchant)->delete();
        // The totals count the rows they were made of, so the page notices a receiving that is gone from its list.
        $this->assertSame(['count' => 1, 'id_sum' => $noMerchant], $report->getRowCheck(['receiving_type' => 'all', 'location_id' => 'all', 'supplier_id' => 'all']));
        $part = $this->receivingPart(['part' => 'rows', 'ids' => (string) $noMerchant]);
        $this->assertSame([], $part['rows']);
        $this->assertTrue($part['changed']);
    }

    /**
     * Rejects malformed row keys and unknown parts with HTTP 400 responses.
     */
    public function testPagedPartValidationRejectsWrongKeysAndParts(): void
    {
        $this->assertNull((new Detailed_sales())->validateKeys('1-2_bad'));
        $this->assertNull((new Detailed_sales())->validateKeys(str_repeat('9', 40)));
        $this->assertNull((new Specific_supplier())->validateKeys('12-13'));
        $this->assertSame(['12_9', '13_8'], (new Specific_supplier())->validateKeys('12_9-13_8'));
        $this->assertNull((new Specific_supplier())->validateKeys(implode('-', array_fill(0, 501, '12_9'))));

        foreach ([
            ['detailed_sales', [self::REPORT_DAY, self::REPORT_DAY, 'all', 'all']],
            ['specific_customers', [self::REPORT_DAY, self::REPORT_DAY, (string) $this->customerId, 'all', 'all']],
            ['specific_employees', [self::REPORT_DAY, self::REPORT_DAY, (string) $this->employeeId, 'all']],
            ['specific_discounts', [self::REPORT_DAY, self::REPORT_DAY, '0', 'all', (string) PERCENT]],
            ['specific_suppliers', [self::REPORT_DAY, self::REPORT_DAY, 'none', 'all']],
            ['detailed_receivings', [self::REPORT_DAY, self::REPORT_DAY, 'all']],
        ] as [$method, $arguments]) {
            $wrongPart = $this->reportPart($method, $arguments, ['part' => 'not-a-part']);
            $this->assertSame(400, $wrongPart['status'], $method);
            $this->assertStringContainsString('no-store', $wrongPart['cache']);
            $wrongKeys = $this->reportPart($method, $arguments, ['part' => 'rows', 'ids' => 'not-an-id']);
            $this->assertSame(400, $wrongKeys['status'], $method);
            $wrongLast = $this->reportPart($method, $arguments, ['part' => 'ids', 'last' => 'not-an-id']);
            $this->assertSame(400, $wrongLast['status'], $method);
            $wrongField = $this->reportPart($method, $arguments, ['part' => 'values', 'field' => 'not-a-column']);
            $this->assertSame(400, $wrongField['status'], $method);
            $wrongLineKey = $this->reportPart($method, $arguments, ['part' => 'lines', 'row_id' => 'not-an-id']);
            $this->assertSame(400, $wrongLineKey['status'], $method);
        }
        $merchantLines = $this->reportPart('specific_suppliers', [self::REPORT_DAY, self::REPORT_DAY, 'none', 'all'], ['part' => 'lines', 'row_id' => '1']);
        $this->assertSame(400, $merchantLines['status']);
    }

    /**
     * Creates a reportable sale with one saved line per supplied input row.
     *
     * @param list<array<string, mixed>>                                          $lines
     * @param list<array<string, mixed>>                                          $payments
     * @param array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} $taxes
     */
    private function saveSale(string $saleTime, array $lines, int $saleType = SALE_TYPE_POS, int $status = COMPLETED, array $payments = [], array $taxes = [[], []]): int
    {
        $items = [];

        foreach ($lines as $index => $line) {
            $items[] = [
                'item_id'             => (int) ($line['item_id'] ?? $this->plainItemId),
                'line'                => $index + 1,
                'description'         => '',
                'serialnumber'        => '',
                'quantity'            => (string) $line['quantity'],
                'discount'            => (string) ($line['discount'] ?? '0.00'),
                'discount_type'       => (int) ($line['discount_type'] ?? PERCENT),
                'sale_discount_share' => '0.00',
                'cost_price'          => '1.00',
                'price'               => (string) $line['price'],
                'item_location'       => (int) ($line['location'] ?? $this->locationId),
                'print_option'        => PRINT_YES,
            ];
        }

        foreach ($taxes[1] as &$itemTax) {
            $itemTax['item_id'] ??= $this->plainItemId;
        }
        unset($itemTax);
        $statusText = (string) $status;
        $saleId     = (new Sale())->save_value(
            NEW_ENTRY,
            $statusText,
            $items,
            $this->customerId,
            $this->employeeId,
            'Paged report fixture',
            null,
            null,
            null,
            $saleType,
            $payments,
            null,
            $taxes,
        );
        if ($saleId < 1) {
            throw new RuntimeException('Unable to save a paged report sale fixture.');
        }
        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $saleTime]);

        return $saleId;
    }

    /**
     * Saves a receiving with typed line signs, locations, supplier, and optional requisition or return status.
     *
     * @param list<array{item_id: int, quantity: string, location: int}> $lines
     */
    private function saveReceiving(string $receivingTime, ?int $supplierId, array $lines, int $lbpTotal, bool $requisition = false, bool $return = false): int
    {
        $cart = [];

        foreach ($lines as $index => $line) {
            $cart[$index + 1] = [
                'item_id'       => $line['item_id'], 'line' => $index + 1, 'description' => '', 'serialnumber' => '',
                'quantity'      => $line['quantity'], 'receiving_quantity' => 1, 'discount' => '0.00',
                'discount_type' => PERCENT, 'price' => '10.00', 'item_location' => $line['location'],
                'free_quantity' => 0, 'vat_rate' => 0,
            ];
        }
        $receivingId = (new Receiving())->save_value(
            $cart,
            $supplierId,
            $this->employeeId,
            'Paged report fixture',
            'paged-receiving-' . bin2hex(random_bytes(4)),
            'Cash',
            NEW_ENTRY,
            $lbpTotal,
            90000.0,
            'USD',
            $requisition,
            $return,
        );
        if ($receivingId < 1) {
            throw new RuntimeException('Unable to save a paged report receiving fixture.');
        }
        $this->receivingIds[] = $receivingId;
        $this->database->table('receivings')->where('receiving_id', $receivingId)->update(['receiving_time' => $receivingTime]);

        return $receivingId;
    }

    /**
     * Builds one saved sale tax row with an explicitly hand-calculated amount.
     */
    private function saleTax(string $name, string $amount, string $rate, int $taxType): array
    {
        return [
            'jurisdiction_id' => null, 'tax_category_id' => null, 'tax_type' => $taxType, 'tax_group' => $name,
            'sale_tax_basis'  => '10.0000', 'sale_tax_amount' => $amount, 'print_sequence' => 1,
            'name'            => $name, 'tax_rate' => $rate, 'sales_tax_code_id' => null, 'rounding_code' => 1,
        ];
    }

    /**
     * Builds one item tax row for a saved sale line.
     */
    private function itemTax(int $line, string $name, string $rate, string $amount, int $taxType): array
    {
        return [
            'item_id'           => $this->plainItemId,
            'line'              => $line, 'name' => $name, 'percent' => $rate, 'tax_type' => $taxType,
            'rounding_code'     => 1, 'cascade_sequence' => 0, 'item_tax_amount' => $amount,
            'sales_tax_code_id' => null, 'tax_category_id' => null, 'jurisdiction_id' => null,
        ];
    }

    /**
     * Creates a stock item assigned to the requested merchant and seeds both location quantities.
     */
    private function createItem(string $name, ?int $supplierId): int
    {
        $item = [
            'name'            => $name, 'category' => 'Paged report fixture', 'supplier_id' => $supplierId,
            'item_number'     => 'paged-' . bin2hex(random_bytes(5)), 'description' => '', 'cost_price' => '1.00',
            'unit_price'      => '10.00', 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0,
            'is_serialized'   => 0, 'deleted' => 0, 'stock_type' => HAS_STOCK, 'item_type' => ITEM,
            'tax_category_id' => null, 'taxable' => 0, 'tax_exemption_reason' => 'exempt', 'pic_filename' => '',
            'qty_per_pack'    => 1, 'pack_name' => 'Each', 'low_sell_item_id' => 0, 'hsn_code' => '',
        ];
        if (! (new Item())->save_value($item)) {
            throw new RuntimeException('Unable to create a paged report item.');
        }
        $itemId          = (int) $item['item_id'];
        $this->itemIds[] = $itemId;

        foreach (array_unique([$this->locationId, $this->otherLocationId]) as $locationId) {
            $this->database->table('item_quantities')->insert(['item_id' => $itemId, 'location_id' => $locationId, 'quantity' => '500.000']);
        }

        return $itemId;
    }

    /**
     * Creates a test customer person with the tax flag needed by saved tax fixtures.
     */
    private function createCustomer(): int
    {
        $this->database->table('people')->insert($this->personRow('Paged', 'Customer'));
        $personId          = (int) $this->database->insertID();
        $this->peopleIds[] = $personId;
        $this->database->table('customers')->insert(['person_id' => $personId, 'employee_id' => $this->employeeId, 'taxable' => 1, 'deleted' => 0]);

        return $personId;
    }

    /**
     * Creates the merchant person and goods-supplier row used by both report families.
     */
    private function createSupplier(): int
    {
        $this->database->table('people')->insert($this->personRow('Paged', 'Merchant'));
        $personId          = (int) $this->database->insertID();
        $this->peopleIds[] = $personId;
        $this->database->table('suppliers')->insert([
            'person_id'      => $personId, 'company_name' => 'Paged merchant', 'agency_name' => '',
            'account_number' => 'paged-' . bin2hex(random_bytes(4)), 'category' => GOODS_SUPPLIER,
            'tax_id'         => '', 'deleted' => 0,
        ]);
        $this->supplierIds[] = $personId;

        return $personId;
    }

    /**
     * Returns an empty-address person row for test customer and merchant fixtures.
     *
     * @return array<string, string>
     */
    private function personRow(string $firstName, string $lastName): array
    {
        return [
            'first_name' => $firstName, 'last_name' => $lastName, 'phone_number' => '', 'email' => '',
            'address_1'  => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ];
    }

    /**
     * Creates a second test location when the database has only its default location.
     */
    private function findOrCreateOtherLocation(): int
    {
        $locations = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getResultArray();
        if (isset($locations[1])) {
            $other               = (int) $locations[1]['location_id'];
            $this->locationIds[] = $other;

            return $other;
        }
        $this->database->table('stock_locations')->insert(['location_name' => 'Paged report ' . bin2hex(random_bytes(3)), 'deleted' => 0]);
        $other                      = (int) $this->database->insertID();
        $this->createdOtherLocation = true;
        $this->locationIds[]        = $other;

        return $other;
    }

    /**
     * Asserts that a report's light key query exactly matches its prepared summary row order.
     */
    private function assertReportKeysMatchRows(Paged_report $report, array $inputs): void
    {
        $report->create($inputs);
        $rowKeys = array_map(static fn (array $row): int|string => $report->rowKey($row), $report->getSummaryRows($inputs));
        $this->assertSame($rowKeys, $report->getKeys($inputs), $report::class);
        $numbers = array_map(static fn (int|string $key): int => (int) array_sum(explode('_', (string) $key)), $rowKeys);
        $this->assertSame(['count' => count($numbers), 'id_sum' => array_sum($numbers)], $report->getRowCheck($inputs), $report::class);
    }

    /**
     * Requests one part through a report action with an isolated request and report dependencies.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $query
     *
     * @return array{status: int, body: array<string, mixed>, cache: string}
     */
    private function reportPart(string $method, array $arguments, array $query): array
    {
        $controller = (new ReflectionClass(ReportsController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . $method . '/' . implode('/', $arguments)), null, new UserAgent());
        $request->setGlobal('get', $query);
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'response', Services::response());
        $this->setControllerProperty($controller, 'config', config(OSPOS::class)->settings);
        $attribute = $this->createMock(Attribute::class);
        $attribute->method('get_definitions_by_flags')->willReturn([]);
        $this->setControllerProperty($controller, 'attribute', $attribute);
        $this->setControllerProperty($controller, 'detailed_sales', new Detailed_sales());
        $this->setControllerProperty($controller, 'detailed_receivings', new Detailed_receivings());
        $employee = $this->createMock(Employee::class);
        $employee->method('has_module_grant')->willReturn(true);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'stock_location', new Stock_location());
        $this->setControllerProperty($controller, 'supplier', new Supplier());
        $this->setControllerProperty($controller, 'customer', model(\App\Models\Customer::class));

        $response = $controller->{$method}(...$arguments);

        return [
            'status' => $response->getStatusCode(),
            'body'   => json_decode((string) $response->getBody(), true) ?? [],
            'cache'  => $response->getHeaderLine('Cache-Control'),
        ];
    }

    /**
     * Requests the detailed receiving rows part for a selected id list.
     *
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function receivingPart(array $query): array
    {
        $result = $this->reportPart('detailed_receivings', [self::REPORT_DAY, self::REPORT_DAY, 'all'], $query);

        return $result['body'];
    }

    /**
     * Sets one controller property whether it is declared locally or on a parent class.
     */
    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $reflection = new ReflectionClass($controller);

        while (! $reflection->hasProperty($name) && $reflection->getParentClass() !== false) {
            $reflection = $reflection->getParentClass();
        }
        $reflection->getProperty($name)->setValue($controller, $value);
    }

    /**
     * Drops all temporary report tables used by this connection.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_paid_lines_temp', 'sales_payments_temp', 'sales_items_temp', 'receivings_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Drops the receiving working table before comparing a fresh full-period report.
     */
    private function dropReceivingTempTable(): void
    {
        $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable('receivings_items_temp'));
    }
}
