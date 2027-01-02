<?php

namespace Tests;

use App\Controllers\Reports as ReportsController;
use App\Controllers\Sales as SalesController;
use App\Models\Employee;
use App\Models\Receiving;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Specific_discount;
use App\Models\Reports\Specific_employee;
use App\Models\Reports\Summary_customers;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\Services;
use DOMDocument;
use RuntimeException;
use Throwable;

/**
 * Checks that names and phone numbers are shown as typed.
 *
 * @internal
 */
final class NamesShownAsTypedDatabaseTest extends CIUnitTestCase
{
    private const REPORT_DATE = '2035-07-18';

    private ?BaseConnection $database  = null;
    private array $savedSession        = [];
    private array $savedEmployeeNames  = [];
    private array $saleIds             = [];
    private array $receivingIds        = [];
    private int $employeeId            = 0;
    private int $customerId            = 0;
    private int $itemId                = 0;
    private int $locationId            = 0;
    private string $itemQuantityBefore = '';
    private int $inventoryStartId      = 0;

    /**
     * Connects to the test database used by the report header builders.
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

        $employee = $this->database->table('employees')
            ->select('employees.person_id, people.first_name, people.last_name')
            ->join('people', 'people.person_id = employees.person_id')
            ->where('employees.deleted', 0)->orderBy('employees.person_id')->get()->getRow();
        $location = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($employee === null || $location === null) {
            throw new RuntimeException('The test database needs an active employee and stock location.');
        }
        $this->employeeId         = (int) $employee->person_id;
        $this->locationId         = (int) $location->location_id;
        $this->savedEmployeeNames = ['first_name' => $employee->first_name, 'last_name' => $employee->last_name];
        $this->savedSession       = $_SESSION ?? [];
        session()->set('person_id', $this->employeeId);
        helper(['currency', 'sale', 'tabular']);
        $this->createReportFixtures();
    }

    /**
     * Releases the test database connection.
     */
    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
        if ($this->database !== null) {
            $this->dropReportTables();
            if ($this->saleIds !== []) {
                $this->database->table('inventory')->where('trans_id >', $this->inventoryStartId)->where('trans_items', $this->itemId)->where('trans_user', $this->employeeId)->delete();

                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->whereIn('sale_id', $this->saleIds)->delete();
                }
            }
            if ($this->receivingIds !== []) {
                foreach (['receivings_items', 'receivings'] as $table) {
                    $this->database->table($table)->whereIn('receiving_id', $this->receivingIds)->delete();
                }
            }
            if ($this->itemId > 0) {
                $this->database->table('item_quantities')->where('item_id', $this->itemId)->where('location_id', $this->locationId)->update(['quantity' => $this->itemQuantityBefore]);
                $this->database->table('item_quantities')->where('item_id', $this->itemId)->delete();
                $this->database->table('items_taxes')->where('item_id', $this->itemId)->delete();
                $this->database->table('items')->where('item_id', $this->itemId)->delete();
            }
            if ($this->customerId > 0) {
                $this->database->table('customers')->where('person_id', $this->customerId)->delete();
                $this->database->table('people')->where('person_id', $this->customerId)->delete();
            }
            if ($this->employeeId > 0 && $this->savedEmployeeNames !== []) {
                $this->database->table('people')->where('person_id', $this->employeeId)->update($this->savedEmployeeNames);
            }
        }
        Services::resetSingle('request');
        $this->database?->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->database = null;
        parent::tearDown();
    }

    /**
     * Checks that names and phone numbers are shown as typed and links, pictures and icons still work.
     */
    public function testNameAndPhoneColumnsAreShownAsTyped(): void
    {
        foreach ([
            get_customer_manage_table_headers(),
            get_people_manage_table_headers(),
            get_suppliers_manage_table_headers(),
        ] as $headers) {
            $columns = json_decode($headers, true, 512, JSON_THROW_ON_ERROR);
            $phone   = array_values(array_filter($columns, static fn (array $column): bool => $column['field'] === 'phone_number'))[0];
            $this->assertTrue($phone['escape']);

            foreach (['edit', 'email', 'messages'] as $field) {
                $column = array_values(array_filter($columns, static fn (array $candidate): bool => $candidate['field'] === $field));
                if ($column !== []) {
                    $this->assertFalse($column[0]['escape']);
                }
            }
        }

        foreach ([
            (new Summary_customers())->getDataColumns(),
            (new Specific_employee())->getDataColumns()['summary'],
            (new Specific_discount())->getDataColumns()['summary'],
        ] as $headers) {
            $columns      = json_decode(transform_headers($headers, true), true, 512, JSON_THROW_ON_ERROR);
            $customerName = array_values(array_filter($columns, static fn (array $column): bool => $column['field'] === 'customer_name'))[0];
            $this->assertTrue($customerName['escape']);
        }

        foreach ([get_customer_manage_table_headers(), get_people_manage_table_headers(), get_suppliers_manage_table_headers(), get_items_manage_table_headers(), get_cashups_manage_table_headers()] as $headers) {
            $columns = json_decode($headers, true, 512, JSON_THROW_ON_ERROR);

            foreach (['item_pic', 'note'] as $field) {
                $column = array_values(array_filter($columns, static fn (array $candidate): bool => $candidate['field'] === $field));
                if ($column !== []) {
                    $this->assertFalse($column[0]['escape']);
                }
            }
        }
    }

    /**
     * Shows names and phone numbers as typed for employees, merchants, and customers.
     */
    public function testRowsShowNamesAndPhoneNumbersAsTyped(): void
    {
        $typedName  = 'Mira <b>VIP</b>';
        $typedPhone = '03/123 456 <i>x</i>';
        $employee   = (object) [
            'person_id'    => 17,
            'last_name'    => $this->encoded("O'Neil"),
            'first_name'   => $this->encoded($typedName),
            'email'        => '',
            'phone_number' => $this->encoded($typedPhone),
        ];
        $employeeRow = get_person_data_row($employee);
        $this->assertSame("O'Neil", $employeeRow['last_name']);
        $this->assertSame($typedName, $employeeRow['first_name']);
        $this->assertSame($typedPhone, $employeeRow['phone_number']);

        $merchant = (object) [
            'person_id'    => 18,
            'company_name' => $this->encoded('A & B "Market"'),
            'agency_name'  => $this->encoded($typedName),
            'category'     => $this->encoded('مواد غذائية'),
            'last_name'    => $this->encoded("O'Neil"),
            'first_name'   => $this->encoded('ليلى'),
            'email'        => '',
            'phone_number' => $this->encoded($typedPhone),
        ];
        $merchantRow = get_supplier_data_row($merchant);
        $this->assertSame('A & B "Market"', $merchantRow['company_name']);
        $this->assertSame($typedName, $merchantRow['agency_name']);
        $this->assertSame('مواد غذائية', $merchantRow['category']);
        $this->assertSame("O'Neil", $merchantRow['last_name']);
        $this->assertSame('ليلى', $merchantRow['first_name']);
        $this->assertSame($typedPhone, $merchantRow['phone_number']);

        $customer = (object) [
            'person_id'    => 19,
            'last_name'    => 'A &amp; B',
            'first_name'   => $typedName,
            'email'        => '',
            'phone_number' => $typedPhone,
        ];
        $customerRow = get_customer_data_row($customer, (object) ['total' => 0]);
        $this->assertSame('A &amp; B', $customerRow['last_name']);
        $this->assertSame($typedName, $customerRow['first_name']);
        $this->assertSame($typedPhone, $customerRow['phone_number']);

        $itemRow = get_item_data_row((object) [
            'item_id'      => 26, 'item_number' => 'NAME-26', 'name' => 'Fixture item', 'category' => 'Fixture',
            'company_name' => $this->encoded('A & B "Market"'), 'cost_price' => '1.00', 'unit_price' => '2.00',
            'quantity'     => '1.000', 'tax_category_id' => null, 'taxable' => 0, 'tax_exemption_reason' => 'exempt',
            'item_taxes'   => '', 'pic_filename' => '', 'multi_pack_enabled' => false,
        ]);
        $this->assertSame('A & B "Market"', $itemRow['company_name']);

        $saleRow = get_sale_data_row((object) [
            'sale_id'        => 23, 'sale_time' => '2035-07-18 10:00:00', 'employee_name' => $this->encoded("O'Neil"),
            'amount_due'     => '2.00', 'amount_tendered' => '2.00', 'change_due' => '0.00', 'payment_type' => 'Cash',
            'invoice_number' => '',
        ]);
        $this->assertSame("O'Neil", $saleRow['employee_name']);

        $expenseRow = get_expenses_data_row((object) [
            'expense_id'        => 24, 'date' => '2035-07-18', 'supplier_name' => $this->encoded('A & B "Market"'),
            'supplier_tax_code' => '', 'amount' => '2.00', 'tax_amount' => '0.00', 'payment_type' => 'Cash',
            'category_name'     => 'Other', 'description' => '', 'first_name' => $this->encoded('Mira <b>VIP</b>'),
            'last_name'         => $this->encoded('ليلى'),
        ]);
        $this->assertSame('A & B "Market"', $expenseRow['supplier_name']);
        $this->assertSame('Mira <b>VIP</b> ليلى', $expenseRow['created_by']);

        $cashUpRow = get_cash_up_data_row((object) [
            'cashup_id'           => 25, 'open_date' => '2035-07-18 09:00:00', 'open_first_name' => $this->encoded("O'Neil"),
            'open_last_name'      => $this->encoded('ليلى'), 'open_amount_cash' => '2.00', 'transfer_amount_cash' => '0.00',
            'close_date'          => '2035-07-18 10:00:00', 'close_first_name' => $this->encoded('Mira <b>VIP</b>'),
            'close_last_name'     => $this->encoded('A & B "Market"'), 'closed_amount_cash' => '2.00', 'note' => '',
            'closed_amount_due'   => '0.00', 'closed_amount_card' => '0.00', 'closed_amount_check' => '0.00',
            'closed_amount_total' => '2.00',
        ]);
        $this->assertSame("O'Neil ليلى", $cashUpRow['open_employee_id']);
        $this->assertSame('Mira <b>VIP</b> A & B "Market"', $cashUpRow['close_employee_id']);
    }

    /**
     * Shows an email address as typed, as one mail link.
     */
    public function testEmailLinksShowTheAddressAsTyped(): void
    {
        $email  = "a'<b>@x.test";
        $person = (object) [
            'person_id'    => 20,
            'last_name'    => '',
            'first_name'   => '',
            'email'        => $email,
            'phone_number' => '',
        ];

        $row = get_person_data_row($person);
        $this->assertEmailLink($row['email'], $email);
        $this->assertStringContainsString('mailto:', $row['email']);

        $customer    = (object) ['person_id' => 21, 'last_name' => '', 'first_name' => '', 'email' => $email, 'phone_number' => ''];
        $customerRow = get_customer_data_row($customer, (object) ['total' => 0]);
        $this->assertEmailLink($customerRow['email'], $email);

        $supplier = (object) [
            'person_id'    => 22,
            'company_name' => '',
            'agency_name'  => '',
            'category'     => '',
            'last_name'    => '',
            'first_name'   => '',
            'email'        => $email,
            'phone_number' => '',
        ];
        $supplierRow = get_supplier_data_row($supplier);
        $this->assertEmailLink($supplierRow['email'], $email);
    }

    /**
     * Checks that the reports show employee names as typed.
     */
    public function testReportControllersShowEmployeeNamesAsTyped(): void
    {
        $reports = [
            ['specific_customers', [self::REPORT_DATE, self::REPORT_DATE, (string) $this->customerId, 'complete', 'all'], 'employee_name', "O'Neil ليلى"],
            ['specific_employees', [self::REPORT_DATE, self::REPORT_DATE, (string) $this->employeeId, 'complete'], 'customer_name', 'Name test Customer'],
            ['specific_discounts', [self::REPORT_DATE, self::REPORT_DATE, '0', 'complete', (string) PERCENT], 'employee_name', "O'Neil ليلى"],
            ['detailed_receivings', [self::REPORT_DATE, self::REPORT_DATE, 'receiving'], 'employee_name', "O'Neil ليلى"],
        ];

        $summaryRows = $this->reportRows($this->openReport('summary_employees', self::REPORT_DATE, self::REPORT_DATE, 'complete'));
        $this->assertNotEmpty($summaryRows);
        $this->assertSame("O'Neil ليلى", $summaryRows[0]['employee_name']);

        foreach ($reports as [$report, $arguments, $field, $expected]) {
            $ids  = $this->pagedReportPart($report, $arguments, ['part' => 'ids'])['ids'];
            $rows = $this->pagedReportPart($report, $arguments, ['part' => 'rows', 'ids' => implode('-', $ids)])['rows'];
            $this->assertNotEmpty($rows);
            $this->assertSame($expected, $rows[0][$field]);
        }
    }

    /**
     * Shows both names of a Detailed Sales row as typed, and finds the sale by the typed employee name.
     */
    public function testDetailedSalesShowsAndFindsNamesAsTyped(): void
    {
        $this->database->table('people')->where('person_id', $this->customerId)->update(['first_name' => 'Mira <b>VIP</b>', 'last_name' => 'A & B "Market"']);
        $sale_id = $this->saleIds[0];
        $row     = $this->detailedSalesPart(['part' => 'rows', 'ids' => (string) $sale_id])['rows'][0];
        $this->assertSame("O'Neil ليلى", $row['employee_name']);
        $this->assertSame('Mira <b>VIP</b> A & B "Market"', $row['customer_name']);
        $this->assertSame([$sale_id], $this->detailedSalesPart(['part' => 'search', 'search' => "O'Neil"])['ids']);
        $this->assertSame([], $this->detailedSalesPart(['part' => 'search', 'search' => '&#039;'])['ids']);

        service('response')->setContentType('text/html');
        $single = json_decode($this->openReport('get_detailed_sales_row', (string) $sale_id), true, 512, JSON_THROW_ON_ERROR)[$sale_id];
        $this->assertSame("O'Neil ليلى", $single['employee_name']);
        $this->assertStringStartsWith('application/json', service('response')->getHeaderLine('Content-Type'));
    }

    /**
     * Shows the employee of a sale, and the employees to choose from, as typed in the sale edit window.
     */
    public function testSaleEditWindowShowsTheEmployeeAsTyped(): void
    {
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'sales/edit/' . $this->saleIds[0]), null, new UserAgent());
        Services::injectMock('request', $request);
        $controller = new SalesController();
        $controller->initController($request, service('response'), service('logger'));
        ob_start();

        try {
            $controller->getEdit($this->saleIds[0]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertSame(1, preg_match('/<input[^>]*name="employee_name"[^>]*value="([^"]*)"/', $output, $match));
        $this->assertSame("O'Neil ليلى", html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->assertContains(['value' => (string) $this->employeeId, 'label' => "O'Neil ليلى"], array_map(
            static fn (array $suggestion): array => ['value' => (string) $suggestion['value'], 'label' => $suggestion['label']],
            model(Employee::class)->get_search_suggestions('Neil', 25, true),
        ));
    }

    /**
     * Shows the choices for one employee and one customer as typed.
     */
    public function testReportChoicesShowNamesAsTyped(): void
    {
        $this->database->table('people')->where('person_id', $this->customerId)->update(['first_name' => 'Mira <b>VIP</b>', 'last_name' => 'A & B "Market"']);

        foreach ([['specific_customers', $this->customerId, 'Mira <b>VIP</b> A & B "Market"'], ['specific_employees', $this->employeeId, "O'Neil ليلى"]] as [$form, $person_id, $typed]) {
            $output = $this->openReport($form);
            $this->assertSame(1, preg_match('/<option value="' . $person_id . '"[^>]*>(.*?)<\/option>/s', $output, $match));
            $this->assertStringNotContainsString('<', $match[1]);
            $this->assertSame($typed, html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }

    /**
     * Creates one encoded employee, customer sale, and receiving for controller output checks.
     */
    private function createReportFixtures(): void
    {
        $this->database->table('people')->where('person_id', $this->employeeId)->update([
            'first_name' => $this->encoded("O'Neil"), 'last_name' => $this->encoded('ليلى'),
        ]);
        $this->database->table('people')->insert([
            'first_name' => 'Name test', 'last_name' => 'Customer', 'phone_number' => '', 'email' => '',
            'address_1'  => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $this->customerId = (int) $this->database->insertID();
        $this->database->table('customers')->insert([
            'person_id' => $this->customerId, 'employee_id' => $this->employeeId, 'taxable' => 1, 'deleted' => 0,
        ]);
        $this->database->table('items')->insert([
            'name'            => 'Name report item', 'category' => 'Name test', 'supplier_id' => null,
            'item_number'     => 'name-report-' . bin2hex(random_bytes(5)), 'description' => '', 'cost_price' => '1.00',
            'unit_price'      => '2.00', 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0,
            'is_serialized'   => 0, 'deleted' => 0, 'stock_type' => HAS_STOCK, 'item_type' => ITEM,
            'tax_category_id' => null, 'taxable' => 0, 'tax_exemption_reason' => 'exempt', 'pic_filename' => '',
            'qty_per_pack'    => 1, 'pack_name' => 'Each', 'low_sell_item_id' => 0, 'hsn_code' => '',
        ]);
        $this->itemId = (int) $this->database->insertID();
        $this->database->table('item_quantities')->insert(['item_id' => $this->itemId, 'location_id' => $this->locationId, 'quantity' => '20.000']);
        $this->itemQuantityBefore = '20.000';
        $this->inventoryStartId   = (int) ($this->database->table('inventory')->selectMax('trans_id')->get()->getRow()->trans_id ?? 0);

        $items = [[
            'item_id'  => $this->itemId, 'line' => 1, 'description' => '', 'serialnumber' => '', 'quantity' => '1',
            'discount' => '0.00', 'discount_type' => PERCENT, 'sale_discount_share' => '0.00', 'cost_price' => '1.00',
            'price'    => '2.00', 'item_location' => $this->locationId, 'print_option' => PRINT_YES,
        ]];
        $status = (string) COMPLETED;
        $taxes  = [[], []];
        $saleId = (new Sale())->save_value(NEW_ENTRY, $status, $items, $this->customerId, $this->employeeId, '', null, null, null, SALE_TYPE_POS, [], null, $taxes);
        if ($saleId < 1) {
            throw new RuntimeException('Unable to save the name report sale fixture.');
        }
        $this->saleIds[] = $saleId;
        $this->database->table('sales')->where('sale_id', $saleId)->update(['sale_time' => self::REPORT_DATE . ' 10:00:00']);

        $receivingId = (new Receiving())->save_value([1 => [
            'item_id'            => $this->itemId, 'line' => 1, 'description' => '', 'serialnumber' => '', 'quantity' => 1,
            'receiving_quantity' => 1, 'discount' => '0.00', 'discount_type' => PERCENT, 'price' => '1.00',
            'total'              => '1.00', 'net' => '1.00', 'vat' => '0.00', 'item_location' => $this->locationId,
            'free_quantity'      => 0, 'vat_rate' => 0,
        ]], null, $this->employeeId, 'Name report test', 'name-report-' . bin2hex(random_bytes(4)), 'Cash');
        if ($receivingId < 1) {
            throw new RuntimeException('Unable to save the name report receiving fixture.');
        }
        $this->receivingIds[] = $receivingId;
        $this->database->table('receivings')->where('receiving_id', $receivingId)->update(['receiving_time' => self::REPORT_DATE . ' 11:00:00']);
    }

    /**
     * Drops temporary report tables used by the controller calls.
     */
    private function dropReportTables(): void
    {
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'receivings_items_temp'] as $table) {
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->database->prefixTable($table));
        }
    }

    /**
     * Opens a report by its address and returns what it prints. Without arguments it is the form where a name is chosen.
     */
    private function openReport(string $report, string ...$arguments): string
    {
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . $report . '/' . implode('/', $arguments)), null, new UserAgent());
        Services::injectMock('request', $request);
        $controller = new ReportsController();
        $controller->initController($request, service('response'), service('logger'));
        $method = match (true) {
            $arguments === []                    => substr($report, 0, -1) . '_input',
            $report === 'get_detailed_sales_row' => 'getGet_detailed_sales_row',
            default                              => $report,
        };
        ob_start();

        try {
            $controller->{$method}(...$arguments);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            (new Sales_snapshot())->drop();
        }
    }

    /**
     * Asks the Detailed Sales report for one part of its answer, as the page does.
     */
    private function detailedSalesPart(array $query): array
    {
        $address = ['detailed_sales', self::REPORT_DATE, self::REPORT_DATE, 'all', 'all'];
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . implode('/', $address)), null, new UserAgent());
        $request->setGlobal('get', $query);
        Services::injectMock('request', $request);
        $controller = new ReportsController();
        $controller->initController($request, service('response'), service('logger'));

        try {
            return json_decode((string) $controller->detailed_sales(...array_slice($address, 1))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            (new Sales_snapshot())->drop();
        }
    }

    /**
     * Requests one paged report part from the report's own address.
     */
    private function pagedReportPart(string $report, array $arguments, array $query): array
    {
        $address = [$report, ...$arguments];
        $request = new IncomingRequest(new App(), new SiteURI(new App(), 'reports/' . implode('/', $address)), null, new UserAgent());
        $request->setGlobal('get', $query);
        Services::injectMock('request', $request);
        $controller = new ReportsController();
        $controller->initController($request, service('response'), service('logger'));

        try {
            return json_decode((string) $controller->{$report}(...$arguments)->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            (new Sales_snapshot())->drop();
        }
    }

    /**
     * Extracts summary rows embedded by non-paged tabular report views.
     */
    private function reportRows(string $output): array
    {
        $this->assertSame(1, preg_match('/data: (\[.*?\]),\s*iconSize:/s', $output, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Checks that the link is one mail link that shows the typed address.
     */
    private function assertEmailLink(string $html, string $email): void
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $this->assertTrue($document->loadHTML('<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NONET));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $anchors = $document->getElementsByTagName('a');
        $this->assertSame(1, $anchors->length);
        $anchor = $anchors->item(0);
        $this->assertSame(1, $anchor->attributes->length);
        $this->assertStringStartsWith('mailto:', $anchor->getAttribute('href'));
        $this->assertSame($email, $anchor->textContent);
        $this->assertSame(0, $document->getElementsByTagName('b')->length);
    }

    /**
     * Applies the input filter used for saved employee and merchant values.
     */
    private function encoded(string $value): string
    {
        return filter_var($value, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    }
}
