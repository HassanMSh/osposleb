<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Discount_limit;
use App\Libraries\Email_lib;
use App\Libraries\Item_expiry;
use App\Libraries\Return_settlement;
use App\Libraries\Sale_lib;
use App\Libraries\Sale_line;
use App\Libraries\Tax_lib;
use App\Libraries\Till_layout;
use App\Libraries\Token_lib;
use App\Models\Audit_log;
use App\Models\Customer;
use App\Models\Customer_rewards;
use App\Models\Daily_sales;
use App\Models\Dinner_table;
use App\Models\Employee;
use App\Models\Giftcard;
use App\Models\Item;
use App\Models\Item_box;
use App\Models\Item_kit;
use App\Models\Item_kit_items;
use App\Models\Item_offer;
use App\Models\Reports\Sales_snapshot;
use App\Models\ReportsOverview;
use App\Models\Sale;
use App\Models\Show_sales;
use App\Models\Stock_location;
use App\Models\Tokens\Token_customer;
use App\Models\Tokens\Token_invoice_count;
use App\Models\Tokens\Token_invoice_sequence;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionException;
use stdClass;
use Throwable;

class Sales extends Secure_Controller
{
    protected $helpers = ['file', 'sale'];
    private Barcode_lib $barcode_lib;
    private Email_lib $email_lib;
    private Sale_lib $sale_lib;
    private Tax_lib $tax_lib;
    private Token_lib $token_lib;
    private Customer $customer;
    private Customer_rewards $customer_rewards;
    private Dinner_table $dinner_table;
    protected Employee $employee;
    private Item $item;
    private ?Item_offer $item_offer = null;
    private Item_kit $item_kit;
    private Sale $sale;
    private ?ReportsOverview $periodReports = null;
    private Stock_location $stock_location;
    private array $config;

    public function __construct()
    {
        parent::__construct('sales');

        $this->session     = session();
        $this->barcode_lib = new Barcode_lib();
        $this->email_lib   = new Email_lib();
        $this->sale_lib    = new Sale_lib();
        $this->tax_lib     = new Tax_lib();
        $this->token_lib   = new Token_lib();
        $this->config      = config(OSPOS::class)->settings;

        $this->customer         = model(Customer::class);
        $this->sale             = model(Sale::class);
        $this->item             = model(Item::class);
        $this->item_offer       = model(Item_offer::class);
        $this->item_kit         = model(Item_kit::class);
        $this->stock_location   = model(Stock_location::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table     = model(Dinner_table::class);
        $this->employee         = model(Employee::class);
    }

    public function getIndex(): void
    {
        $this->session->set('allow_temp_items', 1);
        $this->_reload();    // TODO: Hungarian Notation
    }

    /**
     * Loads the signed-in employee's Daily Sales page.
     */
    public function getDaily(): void
    {
        $this->readWithoutLocks();
        $now                   = $this->getSalesLocalNow();
        $employeeInfo          = $this->employee->get_info((int) $this->session->get('person_id'));
        $data                  = $this->global_view_data;
        $data['daily_url']     = site_url('sales/dailyList');
        $data['date']          = $now->format($this->config['dateformat']);
        $data['employee_name'] = trim($employeeInfo->first_name . ' ' . $employeeInfo->last_name);

        echo view('sales/daily', $data);
    }

    /**
     * Returns the signed-in employee's page of today's sales and optional receipt figures.
     */
    public function getDailyList(): ResponseInterface
    {
        $this->readWithoutLocks();
        [$start, $end]    = $this->getPeriodDateBounds('today', '', '');
        $requestedSearch  = $this->request->getGet('search');
        $requestedPage    = $this->request->getGet('page', FILTER_SANITIZE_NUMBER_INT);
        $search           = is_string($requestedSearch) ? trim($requestedSearch) : '';
        $page             = max(1, is_string($requestedPage) ? (int) $requestedPage : 1);
        $perPage          = max(1, (int) ($this->config['lines_per_page'] ?? 25));
        $employeeId       = (int) $this->session->get('person_id');
        $result           = model(Daily_sales::class)->getPage($start, $end, $employeeId, $search, $page, $perPage);
        $requestedFigures = $this->request->getGet('figures');
        $figures          = null;

        if ($requestedFigures === '1') {
            $receipt = $this->getPeriodReportsModel()->getEmployeeReceiptData($start, $end, $employeeId);
            $figures = [
                'sold'        => to_currency($receipt['sales_total']['total']),
                'sold_lbp'    => $receipt['sales_total']['lbp_total'] === null ? lang('Reports.overview_lbp_unavailable') : format_lbp($receipt['sales_total']['lbp_total']),
                'drawer'      => to_currency($receipt['drawer_cash']['total']),
                'drawer_note' => $this->getDrawerNote($receipt),
            ];
        }

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON([
            'date'    => $start->format($this->config['dateformat']),
            'total'   => $result['total'],
            'page'    => $result['page'],
            'pages'   => $result['pages'],
            'html'    => view('sales/daily_list', $result + ['time_format' => str_replace(':s', '', $this->config['timeformat'])]),
            'figures' => $figures,
        ]);
    }

    /**
     * Explains a drawer total as signed amounts with their names, or returns null when no cash was paid out.
     *
     * @param array<string, mixed> $receipt Figures of one employee from ReportsOverview::getEmployeeReceiptData().
     *
     * @return list<array{sign: string, amount: string, label: string}>|null
     */
    private function getDrawerNote(array $receipt): ?array
    {
        $paidOut = array_filter([
            'daily_sales_expenses'   => (float) $receipt['cash_expenses']['total'],
            'daily_sales_deliveries' => (float) $receipt['cash_receivings']['total'],
        ], static fn (float $amount): bool => $amount !== 0.0);
        if ($paidOut === [] || max($paidOut) < 0) {
            return null;
        }

        $cashIn = (float) $receipt['cash_in']['total'];
        $note   = $cashIn === 0.0 ? [] : [['sign' => '', 'amount' => to_currency($cashIn), 'label' => lang('Sales.daily_sales_cash')]];

        foreach ($paidOut as $label => $amount) {
            $note[] = ['sign' => $amount > 0 ? '−' : '+', 'amount' => to_currency(abs($amount)), 'label' => lang('Sales.' . $label)];
        }

        return $note;
    }

    /**
     * Returns the signed-in employee's copy-marked receipt fragment without recording a print.
     */
    public function getDailyReceipt(int $sale_id): ResponseInterface
    {
        $this->readWithoutLocks();
        [$start, $end] = $this->getPeriodDateBounds('today', '', '');
        if (! $this->isOwnCompletedDailySale($sale_id, (int) $this->session->get('person_id'), $start, $end)) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response->setBody($this->renderReceiptPreview($sale_id));
    }

    /**
     * Prints the signed-in employee's own completed receipt from today and records the copy.
     */
    public function getDailyPrint(int $sale_id): ResponseInterface
    {
        $this->readWithoutLocks();
        [$start, $end] = $this->getPeriodDateBounds('today', '', '');
        if (! $this->isOwnCompletedDailySale($sale_id, (int) $this->session->get('person_id'), $start, $end)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $data             = $this->global_view_data;
        $data['receipts'] = [$this->renderCustomerReceipt($sale_id, true)];

        return $this->response->setBody($this->renderReceiptBatch($data));
    }

    /**
     * Prints the signed-in employee's sales, payments, counts, and cash drawer figures for today.
     */
    public function getDailySummary(): ResponseInterface
    {
        $this->readWithoutLocks();
        [$start, $end]       = $this->getPeriodDateBounds('today', '', '');
        $employeeId          = (int) $this->session->get('person_id');
        $figures             = $this->getPeriodReportsModel()->getEmployeeReceiptData($start, $end, $employeeId);
        $employeeInfo        = $this->employee->get_info($employeeId);
        $now                 = $this->getSalesLocalNow();
        $data                = $this->global_view_data;
        $data['period_data'] = $figures;
        $data['date_range']  = [
            'start' => $this->formatDisplayDate($start),
            'end'   => $this->formatDisplayDate($end),
        ];
        $data['printed_by']                  = trim(html_entity_decode((string) ($employeeInfo->first_name . ' ' . $employeeInfo->last_name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $data['printed_at']                  = $now->format($this->config['dateformat'] . ' ' . $this->config['timeformat']);
        $data['include_receiving_lines']     = false;
        $data['receiving_cost_includes_vat'] = false;
        $data['employee_drawer']             = [
            'cash_in'    => $figures['cash_in']['total'],
            'receivings' => $figures['cash_receivings']['total'],
            'expenses'   => $figures['cash_expenses']['total'],
            'total'      => $figures['drawer_cash']['total'],
        ];

        return $this->response->setBody($this->renderPeriodSalesSlip($data));
    }

    /**
     * Loads the Show sales list. Used in app/Views/sales/manage.php.
     * Needs Sales Reports (`reports_sales`); without it the employee is sent to the "no access" page.
     *
     * @noinspection PhpUnused
     */
    public function getManage(): ?ResponseInterface
    {
        if (($refusal = $this->noAccessUnlessGranted('reports_sales')) !== null) {
            return $refusal;
        }

        $data['table_headers'] = get_sales_manage_table_headers();

        [$periodStart, $periodEnd]           = $this->getPeriodDateBounds('today', '', '');
        $data['period_start']                = $this->formatPeriodBoundary($periodStart);
        $data['period_end']                  = $this->formatPeriodBoundary($periodEnd);
        $data['can_view_receivings']         = $this->hasSalesPermission('reports_receivings');
        $data['receiving_cost_includes_vat'] = ! empty($this->config['receiving_cost_includes_vat'] ?? false);
        $data['period_title']                = lang('Reports.period_show_sales') . ' — ' . lang('Sales.show_sales_all_users') . ' — ' . lang('Reports.sales_period_today') . ' ' . $this->formatDisplayDate($periodStart);

        echo view('sales/manage', $data);

        return null;
    }

    /**
     * Returns one Daily Sales row. Needs Sales Reports (`reports_sales`).
     */
    public function getRow(int $row_id): void
    {
        if ($this->refuseJsonUnlessGranted('reports_sales')) {
            return;
        }

        $this->readWithoutLocks();
        $sale_info = $this->sale->get_info($row_id)->getRow();
        $data_row  = get_sale_data_row($sale_info);

        $this->response->setContentType('application/json');
        echo json_encode($data_row);
    }

    /**
     * Lists completed sales and selected-period figures from one held sales snapshot. Needs Sales Reports (`reports_sales`).
     */
    public function getSearch(): ResponseInterface
    {
        if (! $this->hasSalesPermission('reports_sales')) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $employeeId = $this->getRequestedSalesEmployeeId();
        if ($employeeId === false) {
            return $this->response->setStatusCode(400)->setJSON(['error' => lang('Sales.invalid_employee_id')]);
        }

        $this->readWithoutLocks();

        $period    = $this->request->getGet('period') ?? 'range';
        $startDate = $this->request->getGet('start_date');
        $endDate   = $this->request->getGet('end_date');
        $range     = $this->getPeriodDateBounds($period, is_string($startDate) ? $startDate : '', is_string($endDate) ? $endDate : '');
        if ($range === null) {
            return $this->response->setStatusCode(400)->setJSON(['error' => lang('Sales.invalid_date_range')]);
        }

        [$start, $end] = $range;
        $searchValue   = $this->request->getGet('search', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $search        = is_string($searchValue) ? trim($searchValue) : '';
        $validReceipt  = $this->sale->is_valid_receipt($search);
        $headers       = sales_headers();
        if ($this->config['invoice_enable']) {
            $headers[] = ['invoice_number' => lang('Sales.invoice_number')];
        }
        $sortValue  = $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $sort       = $this->sanitizeSortColumn($headers, is_string($sortValue) ? $sortValue : null, 'sale_id');
        $order      = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $offset     = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $limitValue = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $limit      = is_string($limitValue) ? (int) $limitValue : 0;
        $showTotals = $this->request->getGet('totals') === '1';
        $showSales  = model(Show_sales::class);
        // Read before the sales are copied, so a later edit always gives the next answer another revision.
        $lastSaleChange = $showSales->getLastSaleChange();
        $users          = $showTotals ? $showSales->getUsers($start, $end) : null;
        $figures        = null;

        try {
            if ($showTotals) {
                $showSales->holdSnapshot($start, $end, $employeeId);
                $figures = $this->buildPeriodFigures($start, $end, $employeeId, $period, $users);
            }
            $result = $showSales->getPage(
                $start,
                $end,
                $employeeId,
                $search,
                $validReceipt,
                $sort,
                is_string($order) ? $order : 'desc',
                max(0, is_string($offset) ? (int) $offset : 0),
                $limit > 0 ? $limit : max(1, (int) ($this->config['lines_per_page'] ?? 25)),
                $showTotals,
            );
        } finally {
            if ($showTotals) {
                model(Sales_snapshot::class)->release();
            }
        }

        $dataRows = [];

        foreach ($result['sales'] as $sale) {
            $dataRows[] = get_sale_data_row((object) $sale);
        }

        $paymentSummary = '';
        if ($showTotals) {
            if ($result['count'] > 0 && $result['totals'] !== null) {
                $dataRows[] = [
                    'sale_id'         => '-',
                    'sale_time'       => lang('Sales.total'),
                    'amount_due'      => to_currency($result['totals']['amount_due']),
                    'amount_tendered' => to_currency($result['totals']['amount_tendered']),
                    'change_due'      => to_currency($result['totals']['change_due']),
                ];
            }
            $paymentSummary = get_sales_manage_payments_summary($result['payments']);
        }

        $response = [
            'total'           => $result['count'],
            'rows'            => $dataRows,
            'payment_summary' => $paymentSummary,
            'totals_included' => $showTotals,
            // The page keeps its totals only while the dates, the sales, their edits and the cost access stay the same.
            'revision' => implode(':', [
                $this->formatPeriodBoundary($start),
                $this->formatPeriodBoundary($end),
                $result['completed_sales'],
                $lastSaleChange,
                (int) $this->hasSalesPermission('reports_receivings'),
            ]),
            // A sale was edited or deleted while this answer was built, so its parts can differ.
            'stale' => $showSales->getLastSaleChange() !== $lastSaleChange,
        ];
        if ($figures !== null) {
            $response['figures'] = $figures;
        }

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($response);
    }

    /**
     * Returns the selected period's sales figures and, when granted, item profit, costs, and drawer data as JSON.
     */
    public function getPeriodFigures(): ResponseInterface
    {
        if (! $this->hasSalesPermission('reports_sales')) {
            return $this->response->setStatusCode(403)->setJSON(['error' => lang('Sales.not_authorized')]);
        }

        $employeeId = $this->getRequestedSalesEmployeeId();
        if ($employeeId === false) {
            return $this->response->setStatusCode(400)->setJSON(['error' => lang('Sales.invalid_employee_id')]);
        }

        $period = $this->request->getGet('period') ?? 'range';
        $range  = $this->getPeriodDateBounds(
            $period,
            $this->request->getGet('start_date') ?? '',
            $this->request->getGet('end_date') ?? '',
        );
        if ($range === null) {
            return $this->response->setStatusCode(400)->setJSON(['error' => lang('Sales.invalid_date_range')]);
        }

        [$start, $end] = $range;

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($this->buildPeriodFigures($start, $end, $employeeId, $period));
    }

    /**
     * Builds the selected period's sales figures and, when granted, item profit, costs, and drawer data.
     *
     * @return array<string, mixed> Formatted sales figures for the selected employee and period.
     */
    private function buildPeriodFigures(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?int $employeeId,
        mixed $period,
        ?array $users = null,
    ): array {
        $periodReports = $this->getPeriodReportsModel();
        $includeCosts  = $this->hasSalesPermission('reports_receivings');
        $showSales     = model(Show_sales::class);
        $users ??= $showSales->getUsers($start, $end);
        if ($employeeId === null) {
            $figures   = $periodReports->getReceiptData($start, $end, $includeCosts);
            $userLabel = lang('Sales.show_sales_all_users');
        } else {
            $figures = $includeCosts
                ? $periodReports->getShowSalesEmployeeReceiptData($start, $end, $employeeId)
                : $periodReports->getEmployeeSalesReceiptData($start, $end, $employeeId);
            $userLabel = $this->getPeriodUserLabel($users, $showSales, $employeeId);
        }
        $startDisplay = $this->formatDisplayDate($start);
        $endDisplay   = $this->formatDisplayDate($end);
        $dateLabel    = $this->getSalesTitleDate($period, $startDisplay, $endDisplay);
        $result       = [
            'start_date'      => $this->formatPeriodBoundary($start),
            'end_date'        => $this->formatPeriodBoundary($end),
            'users'           => $users,
            'users_all_label' => lang('Sales.show_sales_all_users'),
            'employee_id'     => $employeeId,
            'user_label'      => $userLabel,
            'title'           => lang('Reports.period_show_sales') . ' — ' . $userLabel . ' — ' . $dateLabel,
            'sold'            => [
                'store' => to_currency($figures['sales_total']['total']),
                'lbp'   => $figures['sales_total']['lbp_total'] === null ? lang('Reports.overview_lbp_unavailable') : format_lbp($figures['sales_total']['lbp_total']),
            ],
            'sales_count'   => $figures['sales_count'],
            'returns_count' => $figures['returns_count'],
            'payments'      => array_map(static fn (string $type, array $payment): array => [
                'type'   => $type,
                'amount' => to_currency($payment['total']),
            ], array_keys($figures['payments']), array_values($figures['payments'])),
        ];

        if ($includeCosts) {
            $drawer = $figures['drawer_cash']['total'];
            $result += [
                'item_profit' => [
                    'sales_before_tax'  => to_currency($figures['item_profit']['sales_before_tax']),
                    'sales_with_tax'    => to_currency($figures['item_profit']['sales_with_tax']),
                    'cost'              => to_currency($figures['item_profit']['cost']),
                    'cost_with_tax'     => to_currency($figures['item_profit']['cost_with_tax']),
                    'profit_before_tax' => to_currency($figures['item_profit']['profit_before_tax']),
                    'profit_with_tax'   => to_currency($figures['item_profit']['profit_with_tax']),
                ],
                'drawer' => [
                    'cash_in'    => to_currency($figures['cash_in']['total']),
                    'receivings' => to_currency($figures['cash_receivings']['total']),
                    'expenses'   => to_currency($figures['cash_expenses']['total']),
                    'total'      => to_currency($drawer),
                    'accounts'   => $periodReports->formatDrawerAccounts($figures['cash_accounts'], (float) $drawer),
                ],
            ];
            if ($employeeId === null) {
                $result += [
                    'bought'   => to_currency($figures['bought_total']),
                    'expenses' => to_currency($figures['expenses_total']),
                    'net'      => to_currency($figures['net_total']),
                ];
            }
        }

        return $result;
    }

    /**
     * Renders the selected period's short sales receipt with costs only when Receiving Reports access allows them.
     */
    public function getPrintSummary(): ResponseInterface
    {
        if (! $this->hasSalesPermission('reports_sales')) {
            return redirect()->to(site_url('no_access/sales/reports_sales'));
        }

        $employeeId = $this->getRequestedSalesEmployeeId();
        if ($employeeId === false) {
            return $this->response->setStatusCode(400)->setBody(esc(lang('Sales.invalid_employee_id')));
        }

        $range = $this->getPeriodDateBounds(
            $this->request->getGet('period') ?? 'range',
            $this->request->getGet('start_date') ?? '',
            $this->request->getGet('end_date') ?? '',
        );
        if ($range === null) {
            return $this->response->setStatusCode(400)->setBody(esc(lang('Sales.invalid_date_range')));
        }

        [$start, $end] = $range;
        $now           = $this->getSalesLocalNow();
        $includeCosts  = $this->hasSalesPermission('reports_receivings');
        $figures       = $employeeId === null
            ? $this->getPeriodReportsModel()->getReceiptData($start, $end, $includeCosts)
            : ($includeCosts
                ? $this->getPeriodReportsModel()->getShowSalesEmployeeReceiptData($start, $end, $employeeId)
                : $this->getPeriodReportsModel()->getEmployeeSalesReceiptData($start, $end, $employeeId));
        if ($includeCosts) {
            if (isset($figures['cash_accounts'])) {
                $figures['cash_accounts'] = $this->getPeriodReportsModel()->formatDrawerAccounts(
                    $figures['cash_accounts'],
                    (float) $figures['drawer_cash']['total'],
                );
            }
        }

        $employeeInfo        = $this->employee->get_info((int) $this->session->get('person_id'));
        $data                = $this->global_view_data;
        $data['period_data'] = $figures;
        $data['date_range']  = [
            'start' => $this->formatDisplayDate($start),
            'end'   => $this->formatDisplayDate($end),
        ];
        $data['printed_by']              = trim(html_entity_decode((string) ($employeeInfo->first_name . ' ' . $employeeInfo->last_name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $data['printed_at']              = $now->format($this->config['dateformat'] . ' ' . $this->config['timeformat']);
        $data['include_receiving_lines'] = $includeCosts;
        $data['include_period_totals']   = $includeCosts && $employeeId === null;
        if ($employeeId === null) {
            $data['period_user_name'] = lang('Sales.show_sales_all_users');
        } else {
            $showSales                = model(Show_sales::class);
            $users                    = $showSales->getUsers($start, $end);
            $data['period_user_name'] = $this->getPeriodUserLabel($users, $showSales, $employeeId);
        }
        $data['receiving_cost_includes_vat'] = ! empty($this->config['receiving_cost_includes_vat'] ?? false);

        return $this->response->setBody($this->renderPeriodSalesSlip($data));
    }

    /**
     * Prints selected completed customer receipts in the order supplied by the table.
     */
    public function getPrintReceipts(string $ids = ''): ResponseInterface
    {
        if (! $this->employee->has_grant('reports_sales', (int) $this->session->get('person_id'))) {
            return redirect()->to(site_url('no_access/sales/reports_sales'));
        }

        if ($ids === '' || preg_match('/\A[1-9][0-9]*(?::[1-9][0-9]*)*\z/', $ids) !== 1) {
            throw PageNotFoundException::forPageNotFound(lang('Sales.no_sales_to_display'));
        }

        $saleIds = array_map('intval', explode(':', $ids));
        if (count(array_unique($saleIds)) !== count($saleIds) || ! $this->areCompletedSales($saleIds)) {
            throw PageNotFoundException::forPageNotFound(lang('Sales.no_sales_to_display'));
        }

        $receipts = [];

        foreach ($saleIds as $saleId) {
            $receipts[] = $this->renderCustomerReceiptForPrint($saleId);
        }

        $data = $this->global_view_data;

        $data['receipts'] = $receipts;

        return $this->response->setBody($this->renderReceiptBatch($data));
    }

    /**
     * Returns a completed sale receipt preview without recording a reprint.
     */
    public function getReceiptPreview(int $sale_id): ResponseInterface
    {
        if (! $this->hasSalesPermission('reports_sales')) {
            return redirect()->to(site_url('no_access/sales/reports_sales'));
        }

        $this->readWithoutLocks();
        if (! $this->areCompletedSales([$sale_id])) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response->setBody($this->renderReceiptPreview($sale_id));
    }

    /**
     * Returns the requested employee id, null for All users, or false for malformed input.
     */
    private function getRequestedSalesEmployeeId(): false|int|null
    {
        $employeeId = $this->request->getGet('employee_id');
        if ($employeeId === null || $employeeId === '' || $employeeId === 'all') {
            return null;
        }
        if (! is_string($employeeId) || preg_match('/\A[0-9]+\z/', $employeeId) !== 1 || (int) $employeeId < 1) {
            return false;
        }

        return (int) $employeeId;
    }

    /**
     * Finds an employee in the period's user options.
     *
     * @param list<array{id: int, name: string, username: string|null, deleted: bool, label: string}> $users Period users.
     *
     * @return array{id: int, name: string, username: string|null, deleted: bool, label: string}|null Matching employee or null.
     */
    private function findPeriodUser(array $users, int $employeeId): ?array
    {
        foreach ($users as $user) {
            if ($user['id'] === $employeeId) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Returns the selected employee label and disambiguates an out-of-period selection against users with sales.
     *
     * @param list<array{id: int, name: string, username: string|null, deleted: bool, label: string}> $users Period user options, updated when needed.
     */
    private function getPeriodUserLabel(array &$users, Show_sales $showSales, int $employeeId): string
    {
        $periodUser = $this->findPeriodUser($users, $employeeId);
        if ($periodUser !== null) {
            return $periodUser['label'];
        }

        $selectedUser = $showSales->getUser($employeeId);
        $selectedName = mb_strtolower(trim($selectedUser['name']));
        if ($selectedName === '') {
            return $selectedUser['label'];
        }

        $hasSameName = false;

        foreach ($users as $periodUser) {
            if (mb_strtolower(trim($periodUser['name'])) === $selectedName) {
                $hasSameName = true;
                break;
            }
        }
        if (! $hasSameName) {
            return $selectedUser['label'];
        }

        foreach ($users as &$periodUser) {
            if (mb_strtolower(trim($periodUser['name'])) === $selectedName) {
                $periodUser['label'] = $periodUser['name'] . ($periodUser['username'] === null ? '' : ' (' . $periodUser['username'] . ')')
                    . ($periodUser['deleted'] ? ' ' . lang('Sales.show_sales_deleted') : '');
            }
        }
        unset($periodUser);

        return $selectedUser['name'] . ($selectedUser['username'] === null ? '' : ' (' . $selectedUser['username'] . ')')
            . ($selectedUser['deleted'] ? ' ' . lang('Sales.show_sales_deleted') : '');
    }

    /**
     * Formats the title's date range using the server's selected period and configured date format.
     */
    private function getSalesTitleDate(mixed $period, string $start, string $end): string
    {
        if ($period === 'today') {
            return lang('Reports.sales_period_today') . ' ' . $start;
        }

        return $start === $end ? $start : $start . ' – ' . $end;
    }

    /**
     * Resolves a named sales period or validates the date range sent by the page.
     *
     * Named periods end at 23:59:59 today, date-only ranges include their entire end date, and timestamp ranges keep supplied times.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null Valid inclusive bounds, or null for malformed or reversed dates.
     */
    private function getPeriodDateBounds(mixed $period, mixed $startDate, mixed $endDate): ?array
    {
        if (! is_string($period) || ! is_string($startDate) || ! is_string($endDate)) {
            return null;
        }
        if (str_contains($period, "\0") || str_contains($startDate, "\0") || str_contains($endDate, "\0")) {
            return null;
        }

        $now      = $this->getSalesLocalNow();
        $today    = $now->setTime(0, 0);
        $timezone = $now->getTimezone();
        $endOfDay = $today->setTime(23, 59, 59);

        if ($period === 'today') {
            return [$today, $endOfDay];
        }
        if ($period === 'week') {
            return [$today->modify('monday this week'), $endOfDay];
        }
        if ($period === 'month') {
            return [$today->modify('first day of this month'), $endOfDay];
        }
        if ($period === 'year') {
            return [$today->setDate((int) $today->format('Y'), 1, 1), $endOfDay];
        }
        if ($period !== 'range') {
            return null;
        }

        $format  = empty($this->config['date_or_time_format']) ? 'Y-m-d' : 'Y-m-d H:i:s';
        $pattern = empty($this->config['date_or_time_format'])
            ? '/\A\d{4}-\d{2}-\d{2}\z/'
            : '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/';
        if (preg_match($pattern, $startDate) !== 1 || preg_match($pattern, $endDate) !== 1) {
            return null;
        }

        try {
            $start  = DateTimeImmutable::createFromFormat('!' . $format, $startDate, $timezone);
            $errors = DateTimeImmutable::getLastErrors();
            if ($start === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $start->format($format) !== $startDate) {
                return null;
            }

            $end    = DateTimeImmutable::createFromFormat('!' . $format, $endDate, $timezone);
            $errors = DateTimeImmutable::getLastErrors();
            if ($end === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $end->format($format) !== $endDate) {
                return null;
            }
            if (empty($this->config['date_or_time_format'])) {
                $end = $end->setTime(23, 59, 59);
            }
            if ($start > $end) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return [$start, $end];
    }

    /**
     * Returns the report model used by Daily Sales and Show sales period summaries.
     */
    private function getPeriodReportsModel(): ReportsOverview
    {
        if ($this->periodReports === null) {
            $this->readWithoutLocks();
            $this->periodReports = model(ReportsOverview::class);
        }

        return $this->periodReports;
    }

    /**
     * Returns the current time in the configured application timezone.
     */
    private function getSalesLocalNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Formats a report boundary for whichever date mode the shop has configured.
     */
    private function formatPeriodBoundary(DateTimeImmutable $dateTime): string
    {
        return empty($this->config['date_or_time_format']) ? $dateTime->format('Y-m-d') : $dateTime->format('Y-m-d H:i:s');
    }

    /**
     * Formats a displayed period endpoint with a time only when the shop filters reports by timestamp.
     */
    private function formatDisplayDate(DateTimeImmutable $dateTime): string
    {
        $format = empty($this->config['date_or_time_format'])
            ? $this->config['dateformat']
            : $this->config['dateformat'] . ' ' . $this->config['timeformat'];

        return $dateTime->format($format);
    }

    /**
     * Renders the shared Reports overview receipt view for a selected sales period.
     */
    protected function renderPeriodSalesSlip(array $data): string
    {
        return view('reports/today_sales_receipt', $data);
    }

    /**
     * Renders one print page containing all selected customer receipts.
     */
    protected function renderReceiptBatch(array $data): string
    {
        return view('sales/print_receipts', $data);
    }

    /**
     * Confirms that every requested receipt exists and is completed before any receipt is rendered.
     *
     * @param array<int, int> $saleIds Requested receipts.
     */
    protected function areCompletedSales(array $saleIds): bool
    {
        $rows = db_connect()->table('sales')
            ->select('sale_id, sale_status')
            ->whereIn('sale_id', $saleIds)
            ->get()
            ->getResultArray();

        if (count($rows) !== count($saleIds)) {
            return false;
        }

        $completedIds = array_map(static fn (array $row): int => (int) $row['sale_id'], array_filter($rows, static fn (array $row): bool => (int) $row['sale_status'] === COMPLETED));

        return count($completedIds) === count($saleIds);
    }

    /**
     * Renders a customer receipt copy, optionally without a restaurant kitchen ticket.
     * Each receipt printed from Show sales is a reprint and gets its own audit line (#390).
     */
    protected function renderCustomerReceiptForPrint(int $saleId): string
    {
        return $this->renderCustomerReceipt($saleId, true);
    }

    /**
     * Renders the copy-marked customer receipt, recording a reprint only when the caller prints it.
     */
    protected function renderCustomerReceipt(int $saleId, bool $recordReprint): string
    {
        $this->dropSaleReceiptTemporaryTables();

        try {
            $saleData = $this->_load_sale_data($saleId, true);

            if ($recordReprint && ! $this->recordReprint($saleId, 'receipt')) {
                return $this->reprintNotRecordedMessage();
            }

            $saleData['reprint_time'] = to_receipt_datetime(time());

            return view('sales/' . $this->config['receipt_template'], $saleData);
        } finally {
            $this->dropSaleReceiptTemporaryTables();
        }
    }

    /**
     * Renders one receipt inside the shared print-hidden preview wrapper used by Daily Sales and Show sales.
     */
    protected function renderReceiptPreview(int $saleId): string
    {
        return '<style media="print">.daily-sales-preview { display: none !important; }</style>'
            . '<div class="daily-sales-preview">' . $this->renderCustomerReceipt($saleId, false) . '</div>';
    }

    /**
     * Confirms the sale is completed, belongs to the signed-in employee, and falls inside today's bounds.
     */
    private function isOwnCompletedDailySale(int $saleId, int $employeeId, DateTimeImmutable $start, DateTimeImmutable $end): bool
    {
        return db_connect()->table('sales')
            ->where('sale_id', $saleId)
            ->where('employee_id', $employeeId)
            ->where('sale_status', COMPLETED)
            ->where('sale_time >=', $start->format('Y-m-d H:i:s'))
            ->where('sale_time <=', $end->format('Y-m-d H:i:s'))
            ->countAllResults() === 1;
    }

    /**
     * Removes per-sale summary tables so the next receipt cannot reuse the prior sale's data.
     */
    protected function dropSaleReceiptTemporaryTables(): void
    {
        $database = db_connect();

        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $database->query('DROP TEMPORARY TABLE IF EXISTS ' . $database->prefixTable($table));
        }
    }

    /**
     * Gets item, kit, shop box, and returnable receipt suggestions, hiding kitchen stock items in restaurant mode.
     *
     * @noinspection PhpUnused
     */
    public function getItemSearch(): void
    {
        $suggestions = [];
        $receipt     = $search = $this->request->getGet('term') != ''
            ? $this->request->getGet('term')
            : null;

        if ($this->sale_lib->get_mode() === 'return') {
            if (! $this->hasSalesPermission('sales_return_items')) {
                echo json_encode($suggestions);

                return;
            }

            if ($this->sale->is_valid_receipt($receipt)) {
                $sale_id       = (int) explode(' ', $receipt)[1];
                $include_boxes = Till_layout::get_layout($this->config) === 'shop';
                if ($this->sale->get_returnable_sale_data($sale_id, $include_boxes)['reason'] === null) {
                    // If a returnable receipt or invoice was found, suggest its POS number.
                    $suggestions[] = $receipt;
                }
            }

            if (! $this->hasSalesPermission('sales_return_no_receipt')) {
                echo json_encode($suggestions);

                return;
            }
        }
        $kitchen_stock_category = Till_layout::get_layout($this->config) === 'restaurant'
            ? (string) ($this->config['till_kitchen_stock_category'] ?? '')
            : null;
        $suggestions = array_merge($suggestions, $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true, 25, $kitchen_stock_category));
        if (Till_layout::get_layout($this->config) === 'shop' && $this->sale_lib->get_mode() !== 'return' && is_string($search)) {
            $suggestions = array_merge($suggestions, model(Item_box::class)->get_search_suggestions($search));
        }
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        echo json_encode($suggestions);
    }

    public function suggest_search(): void
    {
        $search = $this->request->getPost('term') != ''
            ? $this->request->getPost('term')
            : null;

        $suggestions = $this->sale->get_search_suggestions($search);

        echo json_encode($suggestions);
    }

    /**
     * Set a given customer. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function postSelectCustomer(): void
    {
        $customer_id = (int) $this->request->getPost('customer', FILTER_SANITIZE_NUMBER_INT);
        if ($this->customer->exists($customer_id)) {
            $this->sale_lib->set_customer($customer_id);
            $discount      = $this->customer->get_info($customer_id)->discount;
            $discount_type = $this->customer->get_info($customer_id)->discount_type;

            // Apply customer default discount to items that have 0 discount
            if ($discount != '' && $this->hasSalesPermission('sales_give_discount')) {
                $this->sale_lib->apply_customer_discount($discount, $discount_type);
            }
        }

        $this->_reload();
    }

    /**
     * Changes the register mode for sales receipts, quotes, or returns and resets the restaurant add-on target.
     * In the shop till, refuses a mode change that would leave sold and returned lines together.
     *
     * @noinspection PhpUnused
     */
    public function postChangeMode(): void
    {
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if (! in_array($mode, ['sale', 'sale_quote', 'return'], true)) {
            throw PageNotFoundException::forPageNotFound();
        }

        if ($mode === 'return' && ! $this->hasSalesPermission('sales_return_items')) {
            $this->reloadWithPermissionError('return_not_allowed');

            return;
        }

        $cart         = $this->sale_lib->get_cart();
        $shop_layout  = Till_layout::get_layout($this->config) === 'shop';
        $current_mode = $this->sale_lib->get_mode();

        if ($shop_layout && $mode !== $current_mode && (
            ($mode === 'return' && $this->cartHasQuantitySign($cart, 1))
            || ($current_mode === 'return' && $mode !== 'return' && $this->cartHasQuantitySign($cart, -1))
        )) {
            $this->_reload(['error' => lang('Sales.sold_returned_items_mixed')]);

            return;
        }

        $sold_box_in_cart = ! $shop_layout && $mode === 'return' && array_filter(
            $cart,
            static fn (array $item): bool => ($item['box_kind'] ?? null) !== null,
        ) !== [];
        if ($sold_box_in_cart) {
            $this->_reload(['error' => lang('Items.box_remove_before_return')]);

            return;
        }

        if ($mode !== $this->sale_lib->get_mode()) {
            $this->sale_lib->clear_restaurant_target_line();
        }

        $this->sale_lib->set_mode($mode);

        if ($mode == 'sale') {
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        } elseif ($mode == 'sale_quote') {
            $this->sale_lib->set_sale_type(SALE_TYPE_QUOTE);
        } else {
            $this->sale_lib->set_sale_type(SALE_TYPE_RETURN);
        }

        if ($this->config['dinner_table_enable']) {
            $occupied_dinner_table = $this->request->getPost('dinner_table', FILTER_SANITIZE_NUMBER_INT);
            $released_dinner_table = $this->sale_lib->get_dinner_table();
            $occupied              = $this->dinner_table->is_occupied($released_dinner_table);

            if ($occupied && ($occupied_dinner_table != $released_dinner_table)) {
                $this->dinner_table->swap_tables($released_dinner_table, $occupied_dinner_table);
            }

            $this->sale_lib->set_dinner_table($occupied_dinner_table);
        }

        $stock_location = $this->request->getPost('stock_location', FILTER_SANITIZE_NUMBER_INT);

        if (! $stock_location || $stock_location == $this->sale_lib->get_sale_location()) {
            // TODO: The code below was removed in 2017 by @steveireland. We either need to reinstate some of it or remove this entire if block but we can't leave an empty if block
            //            $dinner_table = $this->request->getPost('dinner_table');
            //            $this->sale_lib->set_dinner_table($dinner_table);
        } elseif ($this->stock_location->is_allowed_location($stock_location, 'sales')) {
            $this->sale_lib->set_sale_location($stock_location);
        }

        $this->sale_lib->empty_payments();

        $this->_reload();
    }

    /**
     * Selects an existing main cart line for restaurant add-ons and reloads the register.
     */
    public function postSetTargetLine(string $line): void
    {
        $line_number = filter_var($line, FILTER_VALIDATE_INT);
        $cart        = $this->sale_lib->get_cart();

        if (
            Till_layout::get_layout($this->config) === 'restaurant'
            && $line_number !== false
            && isset($cart[$line_number])
            && ! Till_layout::is_addon_category($cart[$line_number]['category'] ?? null, $this->config)
        ) {
            $this->sale_lib->set_restaurant_target_line($line_number);
        }

        $this->_reload();
    }

    /**
     * Sets the register mode that matches a reloaded sale type.
     *
     * Invoices complete immediately, so they are not normally reloaded from
     * the held-sales list. If one is encountered, receipt mode is the
     * supported fallback because invoice mode is no longer in the picker.
     */
    private function change_register_mode(int $sale_type): void
    {
        $mode = match ($sale_type) {
            SALE_TYPE_QUOTE   => 'sale_quote',
            SALE_TYPE_INVOICE => 'sale',
            SALE_TYPE_RETURN  => 'return',
            default           => 'sale', // SALE_TYPE_POS
        };

        $this->sale_lib->set_mode($mode);
    }

    /**
     * Returns the till completion label for a supported register mode.
     *
     * Invoice mode is no longer in the register picker, so get_mode() normalises
     * it to sale and this arm is unreachable today. It keeps the original
     * invoice label so restoring the mode later does not silently mislabel the
     * completion button.
     */
    private function get_register_mode_label(string $mode): string
    {
        return match ($mode) {
            'sale_quote'   => lang('Sales.quote'),
            'return'       => lang('Sales.return'),
            'sale_invoice' => lang('Sales.invoice'),
            default        => lang('Sales.mode_sale'),
        };
    }

    /**
     * Sets the sales comment. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetComment(): void
    {
        $this->sale_lib->set_comment($this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
    }

    /**
     * Applies or clears the shop till's whole-sale discount.
     */
    public function postSetSaleDiscount(): void
    {
        if (! $this->hasSalesPermission('sales_give_discount')) {
            $this->reloadWithPermissionError('discount_not_allowed');

            return;
        }

        if (Till_layout::get_layout($this->config) === 'restaurant') {
            $this->reloadWithSaleDiscountError('sale_discount_shop_only');

            return;
        }
        if ($this->sale_lib->is_return_mode()) {
            $this->reloadWithSaleDiscountError('sale_discount_return_mode');

            return;
        }

        $cart = $this->sale_lib->get_cart();
        if ($cart === []) {
            $this->reloadWithSaleDiscountError('sale_discount_items_required');

            return;
        }

        $raw_type = $this->request->getPost('sale_discount_type');
        $type     = $raw_type === null ? PERCENT : filter_var($raw_type, FILTER_VALIDATE_INT);
        if ($type === FIXED) {
            $this->reloadWithSaleDiscountError('discount_percent_only');

            return;
        }
        if ($type !== PERCENT) {
            $this->reloadWithSaleDiscountError('sale_discount_invalid');

            return;
        }

        $raw_value = $this->request->getPost('sale_discount');
        if (! is_string($raw_value)) {
            $this->reloadWithSaleDiscountError('sale_discount_invalid');

            return;
        }
        $raw_value = trim($raw_value);
        if ($raw_value === '') {
            $this->sale_lib->set_sale_discount(null, null);
            $this->sale_lib->empty_payments();
            $this->reloadWithSaleDiscountSuccess();

            return;
        }

        $parsed_value = parse_decimals($raw_value);
        if ($parsed_value === false || ! is_numeric($parsed_value)) {
            $this->reloadWithSaleDiscountError('sale_discount_invalid');

            return;
        }

        $value = (string) $parsed_value;
        if (bccomp($value, '0', 8) < 0) {
            $this->reloadWithSaleDiscountError('sale_discount_invalid');

            return;
        }
        if (bccomp($value, '0', 8) === 0) {
            $this->sale_lib->set_sale_discount(null, null);
            $this->sale_lib->empty_payments();
            $this->reloadWithSaleDiscountSuccess();

            return;
        }

        if (bccomp($value, '100', 8) > 0) {
            $this->reloadWithSaleDiscountError('sale_discount_percent_invalid');

            return;
        }

        $currency_decimals  = max(0, min(2, (int) ($this->config['currency_decimals'] ?? 2)));
        $rounding_increment = $currency_decimals === 0
            ? '0.5'
            : '0.' . str_repeat('0', $currency_decimals) . '5';
        $stored_value = bcadd($value, $rounding_increment, $currency_decimals);
        if (! str_contains($stored_value, '.')) {
            $stored_value .= '.00';
        } else {
            $stored_value .= str_repeat('0', max(0, 2 - strlen(substr(strrchr($stored_value, '.'), 1))));
        }
        $discount_percent = $stored_value;

        $discount_limit = Discount_limit::limit($this->config);
        if (
            $discount_limit !== null
            && ! $this->isUnlimitedDiscountEmployee()
            && ! Discount_limit::allows($discount_limit, $discount_percent)
            && bccomp($discount_percent, $this->currentSaleDiscountPercent($cart) ?? '0', 8) > 0
        ) {
            $this->reloadWithSaleDiscountError('max_discount_exceeded', 'Sales', [Discount_limit::format($discount_limit)]);

            return;
        }

        $this->sale_lib->set_sale_discount($stored_value, $type);
        $this->sale_lib->empty_payments();
        $this->reloadWithSaleDiscountSuccess();
    }

    /**
     * Sets the invoice number. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetInvoiceNumber(): void
    {
        $this->sale_lib->set_invoice_number($this->request->getPost('sales_invoice_number', FILTER_SANITIZE_NUMBER_INT));
    }

    public function postSetPaymentType(): void    // TODO: This function does not appear to be called anywhere in the code.
    {
        $this->sale_lib->set_payment_type(lang('Sales.cash'));
        $this->_reload();    // TODO: Hungarian notation.
    }

    /**
     * Sets PrintAfterSale flag. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): void
    {
        $this->sale_lib->set_print_after_sale($this->request->getPost('sales_print_after_sale') != 'false');
    }

    /**
     * Sets the flag to include prices in the work order. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetPriceWorkOrders(): void
    {
        $price_work_orders = parse_decimals($this->request->getPost('price_work_orders'));
        $this->sale_lib->set_price_work_orders($price_work_orders);
    }

    /**
     * Sets the flag to email receipt to the customer. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetEmailReceipt(): void
    {
        $this->sale_lib->set_email_receipt($this->request->getPost('email_receipt', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
    }

    /**
     * Refreshes linked return amounts before adding a cash payment to the sale.
     *
     * @noinspection PhpUnused
     */
    public function postAddPayment(): void
    {
        if ($this->refuseUnauthorizedReturn(true)) {
            return;
        }

        if ($this->refreshReturnAmountsOrReload()) {
            return;
        }

        $data = $this->recordPayment();

        $this->_reload($data);
    }

    /**
     * Refreshes linked return amounts, then adds a cash payment and completes the sale when it is paid in full.
     * Refuses without recording the payment when a cart line has a quantity of zero.
     * Used by app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function postAddPaymentAndComplete(): void
    {
        $cart = $this->sale_lib->get_cart();
        if ($this->refuseUnauthorizedReturn(true, $cart)) {
            return;
        }

        if ($this->cartHasZeroQuantity($cart)) {
            $this->_reload(['error' => lang('Sales.quantity_zero')]);

            return;
        }

        if ($this->refuseEndedHeldSale()) {
            return;
        }

        if ($this->refreshReturnAmountsOrReload()) {
            return;
        }

        $data = $this->recordPayment();

        if (isset($data['error'])) {
            $this->_reload($data);

            return;
        }

        $this->sale_lib->reset_cash_rounding();
        $cart        = $this->sale_lib->get_cart();
        $tax_details = $this->tax_lib->get_taxes($cart);
        $totals      = $this->sale_lib->get_totals($tax_details[0]);

        if ($totals['payments_cover_total']) {
            $this->postComplete();

            return;
        }

        $this->_reload($data);
    }

    /**
     * Validates and records the current payment, rounding typed cash to the configured currency precision.
     */
    private function recordPayment(): array
    {
        $data         = [];
        $giftcard     = model(Giftcard::class);
        $payment_type = lang('Sales.cash');

        if ($payment_type !== lang('Sales.giftcard')) {
            $rules    = ['amount_tendered' => 'trim|required|decimal_locale'];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric')];
        } else {
            $rules    = ['amount_tendered' => 'trim|required'];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric_giftcard')];
        }

        if (! $this->validate($rules, $messages)) {
            $data['error'] = $payment_type === lang('Sales.giftcard')
                ? lang('Sales.must_enter_numeric_giftcard')
                : lang('Sales.must_enter_numeric');
        } else {
            if ($payment_type === lang('Sales.giftcard')) {
                // In the case of giftcard payment the register input amount_tendered becomes the giftcard number
                $amount_tendered = parse_decimals($this->request->getPost('amount_tendered'));
                $giftcard_num    = $amount_tendered;

                $payments                       = $this->sale_lib->get_payments();
                $payment_type                   = $payment_type . ':' . $giftcard_num;
                $current_payments_with_giftcard = isset($payments[$payment_type]) ? $payments[$payment_type]['payment_amount'] : 0;
                $cur_giftcard_value             = $giftcard->get_giftcard_value($giftcard_num);
                $cur_giftcard_customer          = $giftcard->get_giftcard_customer($giftcard_num);
                $customer_id                    = $this->sale_lib->get_customer();

                if (isset($cur_giftcard_customer) && $cur_giftcard_customer != $customer_id) {
                    $data['error'] = lang('Giftcards.cannot_use', [$giftcard_num]);
                } elseif (($cur_giftcard_value - $current_payments_with_giftcard) <= 0 && $this->sale_lib->get_mode() === 'sale') {
                    $data['error'] = lang('Giftcards.remaining_balance', [$giftcard_num, $cur_giftcard_value]);
                } else {
                    $new_giftcard_value = $giftcard->get_giftcard_value($giftcard_num) - $this->sale_lib->get_amount_due();
                    $new_giftcard_value = max($new_giftcard_value, 0);
                    $this->sale_lib->set_giftcard_remainder($new_giftcard_value);
                    $new_giftcard_value = str_replace('$', '\$', to_currency($new_giftcard_value));
                    $data['warning']    = lang('Giftcards.remaining_balance', [$giftcard_num, $new_giftcard_value]);
                    $amount_tendered    = min($this->sale_lib->get_amount_due(), $giftcard->get_giftcard_value($giftcard_num));

                    $this->sale_lib->add_payment($payment_type, $amount_tendered);
                }
            } elseif ($payment_type === lang('Sales.rewards')) {
                $customer_id = $this->sale_lib->get_customer();
                $package_id  = $this->customer->get_info($customer_id)->package_id;
                if (! empty($package_id)) {
                    $package_name = $this->customer_rewards->get_name($package_id);    // TODO: this variable is never used.
                    $points       = $this->customer->get_info($customer_id)->points;
                    $points       = ($points == null ? 0 : $points);

                    $payments                      = $this->sale_lib->get_payments();
                    $current_payments_with_rewards = isset($payments[$payment_type]) ? $payments[$payment_type]['payment_amount'] : 0;
                    $cur_rewards_value             = $points;

                    if (($cur_rewards_value - $current_payments_with_rewards) <= 0) {
                        $data['error'] = lang('Sales.rewards_remaining_balance') . to_currency($cur_rewards_value);
                    } else {
                        $new_reward_value = $points - $this->sale_lib->get_amount_due();
                        $new_reward_value = max($new_reward_value, 0);
                        $this->sale_lib->set_rewards_remainder($new_reward_value);
                        $new_reward_value = str_replace('$', '\$', to_currency($new_reward_value));
                        $data['warning']  = lang('Sales.rewards_remaining_balance') . $new_reward_value;
                        $amount_tendered  = min($this->sale_lib->get_amount_due(), $points);

                        $this->sale_lib->add_payment($payment_type, $amount_tendered);
                    }
                }
            } elseif ($payment_type === lang('Sales.cash') && $this->isPositiveAmountOnReturn()) {
                // A positive amount on a return would raise the refund still due, so the till only reloaded (#413).
                $data['error'] = lang('Sales.return_refund_must_be_negative');
            } elseif ($payment_type === lang('Sales.cash')) {
                $amount_due      = $this->sale_lib->get_total();
                $sales_total     = $this->sale_lib->get_total(false);
                $amount_tendered = Return_settlement::round(parse_decimals($this->request->getPost('amount_tendered')), totals_decimals());
                $this->sale_lib->add_payment($payment_type, $amount_tendered);
                $cash_adjustment_amount = $amount_due - $sales_total;
                if ($cash_adjustment_amount != 0) {
                    $this->session->set('cash_mode', CASH_MODE_TRUE);
                    $this->sale_lib->add_payment(lang('Sales.cash_adjustment'), $cash_adjustment_amount, CASH_ADJUSTMENT_TRUE);
                }
            } else {
                $amount_tendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->add_payment($payment_type, $amount_tendered);
            }
        }

        return $data;
    }

    /**
     * Tells whether the posted amount is above zero while the till is in Return mode, where the refund is entered as a negative amount.
     */
    private function isPositiveAmountOnReturn(): bool
    {
        if (! $this->sale_lib->is_return_mode()) {
            return false;
        }

        $amount_tendered = parse_decimals((string) $this->request->getPost('amount_tendered'));

        return is_float($amount_tendered) && $amount_tendered > 0;
    }

    /**
     * Removes a valid payment id from the current sale and reloads the register.
     *
     * @noinspection PhpUnused
     */
    public function getDeletePayment(string $payment_id): void
    {
        $decoded_payment_id = decode_payment_id($payment_id);

        if ($decoded_payment_id !== false) {
            $this->sale_lib->delete_payment($decoded_payment_id);
        }

        $this->_reload();    // TODO: Hungarian notation
    }

    /**
     * Adds an item, kit, shop offer, or box and refuses shop lines with a wrong sign or a mixed cart.
     *
     * @noinspection PhpUnused
     */
    public function postAdd(): void
    {
        $data        = [];
        $cart_before = $this->sale_lib->get_cart();

        if ($this->sale_lib->get_mode() === 'return' && ! $this->hasSalesPermission('sales_return_items')) {
            $this->reloadWithPermissionError('return_not_allowed', $cart_before);

            return;
        }

        $discount      = $this->config['default_sales_discount'];
        $discount_type = $this->config['default_sales_discount_type'];
        if ((int) $discount_type === FIXED) {
            $discount      = '0';
            $discount_type = PERCENT;
        }

        // Check if any discount is assigned to the selected customer
        $customer_id = $this->sale_lib->get_customer();
        if ($customer_id != NEW_ENTRY) {
            // Load the customer discount if any
            $customer_discount      = $this->customer->get_info($customer_id)->discount;
            $customer_discount_type = $this->customer->get_info($customer_id)->discount_type;
            if ($customer_discount != '' && $this->hasSalesPermission('sales_give_discount')) {
                if ((int) $customer_discount_type === FIXED) {
                    $discount      = '0';
                    $discount_type = PERCENT;
                } else {
                    $discount      = $customer_discount;
                    $discount_type = $customer_discount_type;
                }
            }
        }
        // A saved negative discount would raise the price, so the line gets none.
        $discount = (float) $discount < 0 ? '0' : $discount;

        $item_id_or_number_or_item_kit_or_receipt = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $scanned_text                             = mb_substr(trim((string) $this->request->getPost('item')), 0, 60);
        $mode                                     = $this->sale_lib->get_mode();
        $shop_layout                              = Till_layout::get_layout($this->config) !== 'restaurant';
        $scan_barcode                             = trim((string) $item_id_or_number_or_item_kit_or_receipt);
        $any_offer                                = $shop_layout ? $this->itemOfferModel()->get_offer_by_number($scan_barcode) : null;
        $offer_info                               = $any_offer !== null && (int) $any_offer->offer_deleted === 0 ? $any_offer : null;
        $any_box                                  = $shop_layout ? model(Item_box::class)->get_by_number($scan_barcode, true) : null;
        $box_info                                 = $any_box !== null && (int) $any_box['deleted'] === 0 ? $any_box : null;

        if ($mode === 'return' && $offer_info !== null) {
            $this->_reload(['error' => lang('Items.offer_return_forbidden')]);

            return;
        }
        if ($offer_info === null && $box_info === null) {
            $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);
            $quantity = ($mode == 'return') ? -$quantity : $quantity;
        }
        $item_location = $this->sale_lib->get_sale_location();

        $item_info                 = $this->item->get_info_by_id_or_number($item_id_or_number_or_item_kit_or_receipt, false);
        $hidden_kitchen_stock_item = is_object($item_info)
            && Till_layout::is_kitchen_stock_category($item_info->category ?? null, $this->config);

        if ($box_info !== null) {
            if ($mode === 'return' && ! $this->hasSalesPermission('sales_return_no_receipt')) {
                $this->reloadWithPermissionError('return_no_receipt_not_allowed', $cart_before);

                return;
            }
            if ($box_info['item_deleted'] === null || (int) $box_info['item_deleted'] !== 0) {
                $data['error'] = lang('Items.box_item_deleted');
            } elseif ((int) $box_info['item_type'] !== ITEM || (int) $box_info['is_serialized'] !== 0 || (int) $box_info['stock_type'] !== HAS_STOCK) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $lbp_rate       = $this->config['lbp_exchange_rate'] ?? null;
                $box_till_price = model(Item_box::class)->get_till_price(
                    $box_info,
                    is_numeric($lbp_rate) ? (float) $lbp_rate : null,
                    (int) ($this->config['currency_decimals'] ?? 2),
                );
                $box_price = $box_till_price['price'] ?? null;
                if ($box_till_price === null) {
                    $data['error'] = lang('Common.lbp_rate_missing');
                }

                if (! isset($data['error'])) {
                    $box_item_id  = (string) $box_info['item_id'];
                    $box_discount = '0.00';
                    $box_quantity = $mode === 'return'
                        ? bcsub('0', (string) $box_info['quantity'], 8)
                        : (string) $box_info['quantity'];
                    if ($this->shopCartAddWouldMixReturnSources($cart_before, $mode)) {
                        $data['error'] = lang('Sales.receipt_and_loose_returns_mixed');
                    } elseif ($this->shopCartAddWouldBeRefused($cart_before, $box_quantity, $mode)) {
                        $data['error'] = lang('Sales.sold_returned_items_mixed');
                    } elseif (! $this->sale_lib->add_item(
                        item_id: $box_item_id,
                        item_location: $item_location,
                        quantity: $box_quantity,
                        discount: $box_discount,
                        discount_type: PERCENT,
                        offer: [
                            'offer_id'       => (int) $box_info['offer_id'],
                            'offer_quantity' => (string) $box_info['quantity'],
                            'offer_price'    => (string) $box_price,
                            'box_kind'       => (string) $box_info['box_kind'],
                        ],
                    )) {
                        $data['error'] = lang('Sales.unable_to_add_item');
                    } else {
                        $data['warning'] = $this->sale_lib->out_of_stock($box_item_id, $item_location);
                    }
                }
            }
        } elseif ($offer_info !== null) {
            if ($offer_info->item_deleted === null || (int) $offer_info->item_deleted !== 0) {
                $data['error'] = lang('Items.offer_item_deleted');
            } elseif ((int) $offer_info->item_type !== ITEM || (int) $offer_info->is_serialized !== 0) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $offer_item_id  = (string) $offer_info->item_id;
                $offer_discount = '0.00';
                if ($this->shopCartAddWouldBeRefused($cart_before, (string) $offer_info->quantity, $mode)) {
                    $data['error'] = lang('Sales.sold_returned_items_mixed');
                } elseif (! $this->sale_lib->add_item(
                    $offer_item_id,
                    $item_location,
                    (string) $offer_info->quantity,
                    $offer_discount,
                    PERCENT,
                    PRICE_MODE_STANDARD,
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    false,
                    null,
                    null,
                    null,
                    false,
                    null,
                    null,
                    null,
                    null,
                    null,
                    [
                        'offer_id'       => (int) $offer_info->offer_id,
                        'offer_quantity' => (string) $offer_info->quantity,
                        'offer_price'    => (string) $offer_info->price,
                    ],
                )) {
                    $data['error'] = lang('Sales.unable_to_add_item');
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock($offer_item_id, $item_location);
                }
            }
        } elseif ($hidden_kitchen_stock_item) {
            $data['error'] = lang('Sales.unable_to_add_item');
        } elseif ($mode == 'return' && $this->sale->is_valid_receipt($item_id_or_number_or_item_kit_or_receipt)) {
            $return_error = null;
            if ($shop_layout && $this->cartHasLooseReturnLine($cart_before)) {
                $data['error'] = lang('Sales.receipt_and_loose_returns_mixed');
            } elseif ($shop_layout && $this->cartHasQuantitySign($cart_before, 1)) {
                $data['error'] = lang('Sales.sold_returned_items_mixed');
            } elseif (! $this->sale_lib->return_entire_sale($item_id_or_number_or_item_kit_or_receipt, $return_error)) {
                $data['error'] = $return_error === 'offer_return_only'
                    ? lang('Items.offer_return_only')
                    : (in_array($return_error, ['box_return_only', 'box_offer_return_only'], true)
                        ? lang('Items.' . $return_error)
                        : lang('Sales.' . $return_error));
            } elseif ($return_error === 'offer_return_skipped') {
                $data['warning'] = lang('Items.offer_return_skipped');
            } elseif (in_array($return_error, ['box_return_skipped', 'box_offer_return_skipped'], true)) {
                $data['warning'] = lang('Items.' . $return_error);
            }
        } elseif (($mode === 'return' || bccomp((string) $quantity, '0', 8) < 0) && ! $this->hasSalesPermission('sales_return_no_receipt')) {
            $this->reloadWithPermissionError('return_no_receipt_not_allowed', $cart_before);

            return;
        } elseif ($this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            // Add kit item to order if one is assigned
            $pieces = explode(' ', $item_id_or_number_or_item_kit_or_receipt);

            $item_kit_id      = (count($pieces) > 1) ? $pieces[1] : $item_id_or_number_or_item_kit_or_receipt;
            $item_kit_info    = $this->item_kit->get_info($item_kit_id);
            $kit_item_id      = $item_kit_info->kit_item_id;
            $kit_price_option = $item_kit_info->price_option;
            $kit_print_option = $item_kit_info->print_option; // 0-all, 1-priced, 2-kit-only

            // Kit parts are added with their saved quantities in every mode, so each part has to fit the cart too.
            $kit_quantities = array_merge([$quantity], array_column(model(Item_kit_items::class)->get_info((int) $item_kit_id), 'quantity'));
            if ($this->shopCartAddWouldMixReturnSources($cart_before, $mode)) {
                $data['error'] = lang('Sales.receipt_and_loose_returns_mixed');
                $this->_reload($data);

                return;
            }

            foreach ($kit_quantities as $kit_quantity) {
                if ($this->shopCartAddWouldBeRefused($cart_before, (string) $kit_quantity, $mode)) {
                    $data['error'] = lang('Sales.sold_returned_items_mixed');
                    $this->_reload($data);

                    return;
                }
            }

            if ((int) $item_kit_info->kit_discount_type === FIXED) {
                $discount      = '0';
                $discount_type = PERCENT;
            } elseif ($discount_type == $item_kit_info->kit_discount_type) {
                if ($item_kit_info->kit_discount > $discount) {
                    $discount = $item_kit_info->kit_discount;
                }
            } else {
                $discount      = $item_kit_info->kit_discount;
                $discount_type = $item_kit_info->kit_discount_type;
            }
            $discount = (float) $discount < 0 ? '0' : $discount;

            $print_option = PRINT_ALL; // Always include in list of items on invoice // TODO: This variable is never used in the code

            if (! empty($kit_item_id)) {
                if (! $this->sale_lib->add_item($kit_item_id, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option, $price)) {
                    $data['error'] = lang('Sales.unable_to_add_item');
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock($item_kit_id, $item_location);
                }
            }

            // Add item kit items to order
            $stock_warning = null;
            if (! $this->sale_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } elseif ($stock_warning != null) {
                $data['warning'] = $stock_warning;
            }
        } else {
            if (is_object($item_info) && $this->shopCartAddWouldMixReturnSources($cart_before, $mode)) {
                $data['error'] = lang('Sales.receipt_and_loose_returns_mixed');
            } elseif (is_object($item_info) && $this->shopCartAddWouldBeRefused($cart_before, (string) $quantity, $mode)) {
                $data['error'] = lang('Sales.sold_returned_items_mixed');
            } elseif ($item_id_or_number_or_item_kit_or_receipt == '' || ! $this->sale_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_STANDARD, null, null, $price)) {
                if ($any_offer !== null && (int) $any_offer->offer_deleted !== 0) {
                    $data['error'] = lang('Items.offer_removed');
                } elseif ($any_box !== null && (int) $any_box['deleted'] !== 0) {
                    $data['error'] = lang('Items.box_removed');
                } elseif ($scanned_text !== '') {
                    // Name what was scanned and what to do next (#356).
                    $data['error'] = lang('Sales.item_not_found', [isolate_direction((string) $scanned_text)]);
                } else {
                    $data['error'] = lang('Sales.unable_to_add_item');
                }
            } else {
                $data['warning'] = $this->sale_lib->out_of_stock($item_id_or_number_or_item_kit_or_receipt, $item_location);
            }
        }

        Item_expiry::append_cart_warning($data, $cart_before, $this->sale_lib->get_cart(), fn (int $id): object => $this->item->get_info($id), $this->config);

        $this->_reload($data);
    }

    /**
     * Edit an item in the sale. Used in app/Views/sales/register.php
     *
     * Converts posted LBP prices, restaurant fixed discounts, and amount-entry totals to dollars before editing a cart line.
     * Rounds regular quantities and posted percent discounts to the decimals kept on saved sale lines.
     * Rejects percent discounts above 100, and negative discounts on every line that does not come from a receipt.
     * Refuses the edit when the LBP exchange rate is missing or invalid.
     * Rejects missing or non-string price and quantity values before validation.
     * Rejects a quantity of zero, so a cart line cannot be sold for nothing. Negative
     * quantities stay allowed because returns use them.
     * Keeps an absent discount field, treats a sent blank as zero, and resolves invalid location
     * fields from the cart line or sale location for stock checks.
     * Saved box lines keep their box terms, and linked shop box returns accept only a whole count within the remaining receipt limit.
     *
     * @noinspection PhpUnused
     */
    public function postEditItem(string $line): void
    {
        $data = [];

        $cart                     = $this->sale_lib->get_cart();
        $line_item                = $cart[$line] ?? [];
        $linked_return            = isset($line_item['return_sale_id'], $line_item['return_line']);
        $offer_line               = ($line_item['offer_id'] ?? null) !== null;
        $box_line                 = ($line_item['box_kind'] ?? null) !== null;
        $posted_fields            = $this->request->getPost();
        $box_return_pack_editable = $box_line
            && $linked_return
            && Till_layout::get_layout($this->config) === 'shop'
            && $this->sale_lib->get_mode() === 'return';
        $offer_pack_editable = $offer_line
            && Till_layout::get_layout($this->config) === 'shop'
            && $this->sale_lib->get_mode() !== 'return'
            && ! $linked_return;

        if ($offer_pack_editable || $box_return_pack_editable) {
            $posted_offer_count = is_array($posted_fields) ? ($posted_fields['quantity'] ?? null) : null;
            if (! is_string($posted_offer_count) || preg_match('/^[0-9]+$/', $posted_offer_count) !== 1 || bccomp($posted_offer_count, '1', 0) < 0) {
                $this->_reload(['error' => $box_return_pack_editable
                    ? lang('Items.box_return_quantity_invalid')
                    : ($box_line ? lang('Items.box_pack_quantity_invalid') : lang('Sales.offer_pack_quantity_invalid'))]);

                return;
            }
            if ($box_return_pack_editable) {
                $requested_pieces = bcmul($posted_offer_count, (string) ($line_item['offer_quantity'] ?? '0'), 8);
                if (bccomp((string) ($line_item['return_quantity_limit'] ?? '0'), $requested_pieces, 8) < 0) {
                    $this->_reload(['error' => lang('Items.box_return_quantity_invalid')]);

                    return;
                }
            }
        }

        if (! $linked_return && is_array($posted_fields) && isset($posted_fields['discount_type']) && filter_var($posted_fields['discount_type'], FILTER_VALIDATE_INT) === FIXED) {
            $this->_reload(['error' => lang('Sales.discount_percent_only')]);

            return;
        }
        $price    = $linked_return       || $offer_line ? (string) ($line_item['price'] ?? '0') : $this->request->getPost('price');
        $quantity = $offer_pack_editable || $box_return_pack_editable
            ? $posted_offer_count
            : ($offer_line ? (string) ($line_item['quantity'] ?? '0') : $this->request->getPost('quantity'));

        if ((! $linked_return && ! is_string($price)) || ! is_string($quantity)) {
            $data['error'] = lang('Sales.error_editing_item');
            $this->_reload($data);

            return;
        }

        $lbp_rate = $this->config['lbp_exchange_rate'] ?? null;

        if (! is_numeric($lbp_rate) || (float) $lbp_rate <= 0) {
            $data['error'] = lang('Common.lbp_rate_missing');
            $this->_reload($data);

            return;
        }

        $rules = $offer_line
            ? [
                'discount'      => 'trim|permit_empty|decimal_locale',
                'discount_type' => 'required|in_list[' . PERCENT . ']',
            ]
            : ['quantity' => 'trim|required|decimal_locale'];
        if (! $linked_return && ! $offer_line) {
            $rules += [
                'price'            => 'trim|required|decimal_locale',
                'discount'         => 'trim|permit_empty|decimal_locale',
                'discounted_total' => 'trim|permit_empty|decimal_locale',
            ];
        }

        if ($this->validate($rules)) {
            $description  = $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $serialnumber = $this->request->getPost('serialnumber', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $price_lbp    = $linked_return       || $offer_line ? null : parse_decimals($this->request->getPost('price'));
            $quantity     = $offer_pack_editable || $box_return_pack_editable
                ? bcmul($posted_offer_count, (string) $line_item['offer_quantity'], quantity_decimals())
                : ($offer_line
                    ? (string) $line_item['quantity']
                    : round_to_saved_decimals(parse_decimals($this->request->getPost('quantity')), 3));
            if ($box_return_pack_editable) {
                $quantity = bcsub('0', $quantity, quantity_decimals());
            }
            $currency_decimals = (int) ($this->config['currency_decimals'] ?? 2);
            $discount_posted   = is_array($posted_fields) && array_key_exists('discount', $posted_fields);
            $discount_type     = $this->request->getPost('discount_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $discount_input    = $this->request->getPost('discount');

            if ($linked_return) {
                $discount      = (string) ($line_item['discount'] ?? '0');
                $discount_type = (int) ($line_item['discount_type'] ?? PERCENT);
            } elseif (! $discount_posted) {
                $discount      = (string) ($line_item['discount'] ?? '0');
                $discount_type = $line_item['discount_type'] ?? null;
            } else {
                if ($discount_input === null || $discount_input === '' || (is_string($discount_input) && trim($discount_input) === '')) {
                    $discount_input = '0';
                }

                $discount = $discount_type
                    ? parse_quantity($discount_input)
                    : parse_decimals($discount_input);
            }

            $result_discount_type = $discount_type !== null
                ? (int) $discount_type
                : (int) ($line_item['discount_type'] ?? PERCENT);
            if (! $linked_return && (float) $discount < 0) {
                $data['error'] = lang('Sales.error_editing_item');
                $this->_reload($data);

                return;
            }
            if (! $linked_return && $discount_posted && $result_discount_type === PERCENT) {
                $discount = round_to_saved_decimals($discount, 2);
            }

            if ($result_discount_type === PERCENT && (float) $discount > 100) {
                $data['error'] = lang('Sales.error_editing_item');
                $this->_reload($data);

                return;
            }

            $item_location = $offer_line ? (int) $line_item['item_location'] : $this->request->getPost('location', FILTER_VALIDATE_INT);
            if (! $offer_line && ! is_int($item_location)) {
                $item_location = $cart[$line]['item_location'] ?? $this->sale_lib->get_sale_location();
            }

            if ($linked_return || $offer_line) {
                $price = (string) $line_item['price'];
            } else {
                $price = lbp_to_dollar_string(
                    (string) $price_lbp,
                    $lbp_rate,
                    $line_item['price'] ?? null,
                    true,
                    $currency_decimals,
                );
            }

            $posted_discounted_total = $linked_return || $offer_line ? null : $this->request->getPost('discounted_total');
            $discounted_total        = null;

            if (is_string($posted_discounted_total) && trim($posted_discounted_total) !== '') {
                $discounted_total_lbp = parse_decimals($posted_discounted_total);
                $tax_details          = $this->tax_lib->get_taxes($cart);
                $lbp_totals           = get_lbp_cart_totals($cart, $tax_details[1], $lbp_rate);
                $shown_line_total     = $lbp_totals['lines'][$line]['line_total_lbp'] ?? null;
                $discounted_total     = lbp_to_dollar_string(
                    (string) $discounted_total_lbp,
                    $lbp_rate,
                    $line_item['discounted_total'] ?? null,
                    true,
                    $currency_decimals,
                    $shown_line_total,
                );

                $current_discounted_total = (float) ($line_item['discounted_total'] ?? 0);
                $excluded_tax_total       = (float) ($lbp_totals['lines'][$line]['excluded_tax_total_usd'] ?? 0);
                $excluded_tax_rate        = $current_discounted_total != 0.0 ? $excluded_tax_total / $current_discounted_total : 0.0;
                if (bccomp((string) ($line_item['sale_discount_share'] ?? '0'), '0', 2) !== 0) {
                    // The line total on screen is before the whole-sale discount, but the tax amount is after it.
                    $excluded_tax_rate = (float) (Tax_lib::get_excluded_tax_data_by_line($tax_details[1])['rates'][(string) $line] ?? 0) / 100;
                }
                if ((float) $discounted_total !== $current_discounted_total && $current_discounted_total != 0.0 && $excluded_tax_rate != 0.0) {
                    if (1 + $excluded_tax_rate != 0.0) {
                        $discounted_total = number_format((float) $discounted_total / (1 + $excluded_tax_rate), $currency_decimals, '.', '');
                    }
                }
            }

            if (! $offer_line && is_quantity_zero($quantity)) {
                $data['error'] = lang('Sales.quantity_zero');
                $this->_reload($data);

                return;
            }

            if ($linked_return) {
                $remaining = $this->sale->get_returnable_line_quantity(
                    (int) $line_item['return_sale_id'],
                    (int) $line_item['return_line'],
                    $this->sale_lib->get_sale_id(),
                );
                if (bccomp((string) $quantity, '0', 8) >= 0 || $remaining === null || bccomp(bcsub('0', (string) $quantity, 8), $remaining, 8) > 0) {
                    $this->_reload(['error' => lang('Sales.return_quantity_invalid')]);

                    return;
                }
            }

            $person_id        = $this->session->get('person_id');
            $may_change_price = $this->employee->has_grant('items', $person_id)
                && $this->employee->has_grant('sales_change_price', $person_id);
            if (! $offer_line && ! $may_change_price && bccomp($price, (string) ($line_item['price'] ?? '0'), 8) !== 0) {
                $this->reloadWithPermissionError('price_change_not_allowed');

                return;
            }

            $has_return_permission = $this->hasSalesPermission('sales_return_items');
            if (! $has_return_permission && (
                (float) $price < 0
                || ($discounted_total !== null && (float) $discounted_total < 0)
            )) {
                $this->reloadWithPermissionError('return_not_allowed');

                return;
            }

            if (! $this->hasSalesPermission('sales_give_discount')) {
                $current_discount      = (string) ($line_item['discount'] ?? '0');
                $current_discount_type = (int) ($line_item['discount_type'] ?? PERCENT);
                $same_discount         = bccomp((string) $discount, $current_discount, 8) === 0;
                $both_discounts_zero   = bccomp((string) $discount, '0', 8) === 0 && bccomp($current_discount, '0', 8) === 0;

                if (! $same_discount || (! $both_discounts_zero && $result_discount_type !== $current_discount_type)) {
                    $this->reloadWithPermissionError('discount_not_allowed');

                    return;
                }
            }

            $result_quantity = $quantity;
            if ($discounted_total != null && $discounted_total != ($line_item['discounted_total'] ?? null)) {
                if ((float) $price === 0.0) {
                    $data['error'] = lang('Sales.error_editing_item');
                    $this->_reload($data);

                    return;
                }
                $result_quantity = $this->sale_lib->get_quantity_sold($discounted_total, $price);
            }

            $result_line = array_merge($line_item, [
                'quantity'      => $result_quantity,
                'price'         => $price,
                'discount'      => $discount,
                'discount_type' => $result_discount_type,
            ]);
            if ($offer_pack_editable || $box_return_pack_editable) {
                $result_line['offer_discount'] = $this->sale_lib->calculate_offer_discount(
                    (string) $result_quantity,
                    (string) $price,
                    (string) $line_item['offer_quantity'],
                    (string) $line_item['offer_price'],
                );
            }
            $result_total            = $this->sale_lib->get_cart_item_total($result_line);
            $result_discounted_total = $this->sale_lib->get_cart_item_total($result_line, true);

            if (! $linked_return && $this->hasSalesPermission('sales_return_items') && ! $this->hasSalesPermission('sales_return_no_receipt') && (
                bccomp((string) $result_quantity, '0', 8) < 0
                || bccomp((string) $price, '0', 8) < 0
                || bccomp((string) $result_total, '0', 8) < 0
                || bccomp((string) $result_discounted_total, '0', 8) < 0
            )) {
                $this->reloadWithPermissionError('return_no_receipt_not_allowed');

                return;
            }

            if (! $has_return_permission && (
                (float) $result_quantity < 0
                || (float) $price < 0
                || (float) $result_total < 0
                || (float) $result_discounted_total < 0
            )) {
                $this->reloadWithPermissionError('return_not_allowed');

                return;
            }

            $discount_limit = Discount_limit::limit($this->config);
            if (! $linked_return && $discount_limit !== null && ! $this->isUnlimitedDiscountEmployee()) {
                $new_discount_percent     = Discount_limit::line_percent($result_line, $this->sale_lib);
                $current_discount_percent = Discount_limit::line_percent($line_item, $this->sale_lib);

                if (
                    $new_discount_percent !== null
                    && ! Discount_limit::allows($discount_limit, $new_discount_percent)
                    && bccomp($new_discount_percent, $current_discount_percent ?? '0', 8) > 0
                ) {
                    $this->reloadWithPermissionError('max_discount_exceeded', null, [Discount_limit::format($discount_limit)]);

                    return;
                }
            }

            $old_quantity_sign    = bccomp((string) ($line_item['quantity'] ?? '0'), '0', 8);
            $result_quantity_sign = bccomp((string) $result_quantity, '0', 8);
            if (Till_layout::get_layout($this->config) === 'shop' && (
                ($old_quantity_sign > 0 && $result_quantity_sign < 0)
                || ($old_quantity_sign < 0 && $result_quantity_sign > 0)
                || ($old_quantity_sign === 0 && $this->shopCartAddWouldBeRefused(array_diff_key($cart, [$line => true]), (string) $result_quantity, $this->sale_lib->get_mode()))
            )) {
                $this->_reload(['error' => lang('Sales.sold_returned_items_mixed')]);

                return;
            }

            // Taking pieces off a sale line is logged as a void of those pieces (#391).
            // A line turned negative becomes a return, which the saved sale records, so it is not logged here.
            $old_quantity = (string) ($line_item['quantity'] ?? '0');
            if (! $linked_return && bccomp($old_quantity, '0', 8) > 0 && bccomp((string) $result_quantity, '0', 8) >= 0 && bccomp((string) $result_quantity, $old_quantity, 8) < 0) {
                $removed             = $line_item;
                $removed['quantity'] = bcsub($old_quantity, (string) $result_quantity, 8);
                if (! $this->recordVoid('void_qty', [$line => $removed], $cart)) {
                    $this->_reload(['error' => lang('Sales.void_not_recorded')]);

                    return;
                }
            }

            $this->sale_lib->edit_item($line, $description, $serialnumber, $quantity, $discount, $discount_type, $price, $discounted_total);

            $this->sale_lib->empty_payments();

            $data['warning'] = $this->sale_lib->out_of_stock($this->sale_lib->get_item_id($line), $item_location);
        } else {
            $data['error'] = lang('Sales.error_editing_item');
        }

        $this->_reload($data);
    }

    /**
     * Deletes an item specified in the parameter from the shopping cart. Used in app/Views/sales/register.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function getDeleteItem(int $item_id): void
    {
        // Here $item_id is the cart line. A removed line is logged as a void (#391).
        // On the restaurant till a main line goes together with its add-ons, so all of them are logged.
        $cart    = $this->sale_lib->get_cart();
        $removed = [];
        if (isset($cart[$item_id])) {
            $removed = [$item_id => $cart[$item_id]];
            if (Till_layout::get_layout($this->config) === 'restaurant') {
                $removed = [];

                foreach (Sale_lib::delete_restaurant_line_group($cart, $item_id, $this->sale_lib->get_restaurant_target_line(), $this->config)['deleted_lines'] as $deleted) {
                    $removed[(int) $deleted['line']] = $deleted;
                }
            }
        }
        if ($removed !== [] && ! $this->recordVoid('void_line', $removed, $cart)) {
            $this->_reload(['error' => lang('Sales.void_not_recorded')]);

            return;
        }

        $this->sale_lib->delete_item($item_id);

        $this->sale_lib->empty_payments();

        $this->_reload();    // TODO: Hungarian notation
    }

    /**
     * Remove the current customer from the sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function getRemoveCustomer(): void
    {
        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->sale_lib->delete_payment(lang('Sales.rewards'));
        $this->sale_lib->clear_invoice_number();
        $this->sale_lib->clear_quote_number();
        $this->sale_lib->remove_customer();

        $this->_reload();    // TODO: Hungarian notation
    }

    /**
     * Completes a cash-only sale without buyer data and supplies rounded LBP receipt totals.
     * Provides sale status and type to the receipt so kitchen-ticket eligibility is clear.
     * Builds a day-first timestamp when the completed sale is rendered as a receipt.
     * Refuses to complete while any cart line has a quantity of zero.
     * Refreshes linked return amounts before it calculates totals or saves the sale.
     * Refuses a receipt return whose payments refund more than the return is worth.
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): void    // TODO: this function is huge.  Probably should be refactored.
    {
        $cart = $this->sale_lib->get_cart();
        if ($this->refuseUnauthorizedReturn(true, $cart)) {
            return;
        }

        if ($this->cartHasZeroQuantity($cart)) {
            $this->_reload(['error' => lang('Sales.quantity_zero')]);

            return;
        }

        if ($this->refuseEndedHeldSale()) {
            return;
        }

        if ($this->refreshReturnAmountsOrReload()) {
            return;
        }

        $cart                 = $this->sale_lib->get_cart();
        $sale_id              = $this->sale_lib->get_sale_id();
        $data                 = [];
        $data['dinner_table'] = $this->sale_lib->get_dinner_table();

        $data['cart'] = $cart;

        $data['include_hsn']          = (bool) $this->config['include_hsn'];
        $transaction_timestamp        = time();
        $data['transaction_time']     = to_datetime($transaction_timestamp);
        $data['transaction_date']     = to_date($transaction_timestamp);
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');
        $data['comments']             = $this->sale_lib->get_comment();
        $employee_id                  = $this->employee->get_logged_in_employee_info()->person_id;
        $employee_info                = $this->employee->get_info($employee_id);
        $data['employee']             = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ': ' . $this->config['account_number'];
        }

        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $this->config['tax_id'];
        }

        $data['invoice_number_enabled'] = $this->sale_lib->is_invoice_mode();
        $data['cur_giftcard_value']     = $this->sale_lib->get_giftcard_remainder();
        $data['cur_rewards_value']      = $this->sale_lib->get_rewards_remainder();
        $data['print_after_sale']       = $this->session->get('sales_print_after_sale');
        $data['price_work_orders']      = $this->sale_lib->is_price_work_orders();
        $data['email_receipt']          = $this->sale_lib->is_email_receipt();
        $customer_id                    = $this->sale_lib->get_customer();
        if ($this->sale_lib->is_invoice_mode()) {
            $customer_id = NEW_ENTRY;
        }
        $invoice_number            = $this->sale_lib->get_invoice_number();
        $data['invoice_number']    = $invoice_number;
        $work_order_number         = $this->sale_lib->get_work_order_number();
        $data['work_order_number'] = $work_order_number;
        $quote_number              = $this->sale_lib->get_quote_number();
        $data['quote_number']      = $quote_number;
        $customer_info             = $this->_load_customer_data($customer_id, $data);

        if ($customer_info != null) {
            $data['customer_comments'] = $customer_info->comments;
            $data['tax_id']            = $customer_info->tax_id;
        }
        $tax_details                         = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code
        $lbp_rate                            = get_lbp_cart_rate($data['cart'], $this->config['lbp_exchange_rate'] ?? 0);
        $data['taxes']                       = $tax_details[0];
        $data['lbp_totals']                  = get_lbp_cart_totals($data['cart'], $tax_details[1], $lbp_rate);
        $data['lbp_total']                   = $data['lbp_totals']['total'];
        $data['lbp_rate']                    = $lbp_rate;
        $data['discount']                    = $this->sale_lib->get_discount();
        $sale_discount_data                  = $this->sale_lib->get_sale_discount_details((string) $lbp_rate);
        $data['sale_discount_value']         = $sale_discount_data['value'];
        $data['sale_discount_type']          = $sale_discount_data['type'];
        $data['sale_discount_share_total']   = $sale_discount_data['share_total'];
        $data['sale_discount_lbp_reduction'] = (int) ($data['lbp_totals']['sale_discount_reduction_lbp'] ?? 0);
        $data['sale_discount_dollar_total']  = $this->saleDiscountDollarReduction($data['cart'], $tax_details[0]);
        $data['payments']                    = $this->sale_lib->get_payments();

        // Completed sales keep the pound total the till showed and the rate used for it.
        $saved_lbp_rate  = lbp_rate_to_save($data['lbp_rate']);
        $saved_lbp_total = $saved_lbp_rate === null ? null : $data['lbp_total'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);

        // A till page opened before the amount changed can still send the old, higher refund.
        if ($this->sale_lib->refund_is_too_high((string) $totals['total'])) {
            $this->sale_lib->empty_payments();
            $this->_reload(['error' => lang('Sales.return_amount_changed')]);

            return;
        }

        $data['subtotal']             = $totals['subtotal'];
        $data['total']                = $totals['total'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_rounding']        = $this->session->get('cash_rounding');
        $data['cash_mode']            = $this->session->get('cash_mode');    // TODO: Duplicated code
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total']           = $totals['cash_total'];
        $data['non_cash_total']       = $totals['total'];
        $data['cash_amount_due']      = $totals['cash_amount_due'];
        $data['non_cash_amount_due']  = $totals['amount_due'];

        if ($data['cash_mode']) {    // TODO: Convert this to ternary notation
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['amount_due'] = $totals['amount_due'];
        }
        $data['sale_discount_before_total'] = bcadd((string) $data['total'], $data['sale_discount_dollar_total'], totals_decimals());

        $data['amount_change'] = $data['amount_due'] * -1;

        if ($data['amount_change'] > 0) {
            // Save cash refund to the cash payment transaction if found, if not then add as new Cash transaction

            if (array_key_exists(lang('Sales.cash'), $data['payments'])) {
                $data['payments'][lang('Sales.cash')]['cash_refund'] = $data['amount_change'];
            } else {
                $payment = [
                    lang('Sales.cash') => [
                        'payment_type'   => lang('Sales.cash'),
                        'payment_amount' => 0,
                        'cash_refund'    => $data['amount_change'],
                    ],
                ];

                $data['payments'] += $payment;
            }
        }

        $data['print_price_info'] = true;

        if ($this->sale_lib->is_invoice_mode()) {
            $invoice_format = $this->config['sales_invoice_format'];

            // Generate final invoice number (if using the invoice in sales by receipt mode then the invoice number can be manually entered or altered in some way
            if (! empty($invoice_format) && $invoice_number == null) {
                // The user can retain the default encoded format or can manually override it.  It still passes through the rendering step.
                $invoice_number = $this->token_lib->render($invoice_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_invoice_number_exists($invoice_number)) {
                $data['error'] = lang('Sales.invoice_number_duplicate', [$invoice_number]);
                $this->_reload($data);
            } else {
                $data['invoice_number'] = $invoice_number;
                $data['sale_status']    = COMPLETED;
                $sale_type              = SALE_TYPE_INVOICE;

                // The PHP file name is the same as the invoice_type key
                $invoice_view = $this->config['invoice_type'];

                // Save the data to the sales table
                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details, $saved_lbp_total, $saved_lbp_rate, $data['sale_discount_value'], $data['sale_discount_type'], $this->sale_lib->get_held_version());
                if ($this->handleInvalidLinkedReturnResult((int) $data['sale_id_num'])) {
                    return;
                }
                if (in_array($data['sale_id_num'], [Sale::HELD_SALE_ENDED, Sale::HELD_SALE_CHANGED], true)) {
                    $this->_reload(['error' => $this->heldSaleMessage($data['sale_id_num'])]);

                    return;
                }
                $data['sale_id'] = 'POS ' . $data['sale_id_num'];

                // Resort and filter cart lines for printing
                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

                if ($data['sale_id_num'] == NEW_ENTRY) {
                    // The cart is still in the session, so show the register again instead of an empty page.
                    $data['error'] = lang('Sales.transaction_failed');
                    $this->_reload($data);
                } else {
                    $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
                    echo view('sales/' . $invoice_view, $data);
                    $this->sale_lib->clear_all();
                }
            }
        } elseif ($this->sale_lib->is_work_order_mode()) {
            if (! ($data['price_work_orders'] == 1)) {
                $data['print_price_info'] = false;
            }

            $data['sales_work_order']        = lang('Sales.work_order');
            $data['work_order_number_label'] = lang('Sales.work_order_number');

            if ($work_order_number == null) {
                // Generate work order number
                $work_order_format = $this->config['work_order_format'];
                $work_order_number = $this->token_lib->render($work_order_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_work_order_number_exists($work_order_number)) {
                $data['error'] = lang('Sales.work_order_number_duplicate');
                $this->_reload($data);
            } else {
                $data['work_order_number'] = $work_order_number;
                $data['sale_status']       = SUSPENDED;
                $sale_type                 = SALE_TYPE_WORK_ORDER;

                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details, null, null, $data['sale_discount_value'], $data['sale_discount_type'], $this->sale_lib->get_held_version());

                if ($this->handleInvalidLinkedReturnResult((int) $data['sale_id_num'])) {
                    return;
                }

                if (in_array($data['sale_id_num'], [Sale::HELD_SALE_ENDED, Sale::HELD_SALE_CHANGED], true)) {
                    $this->_reload(['error' => $this->heldSaleMessage($data['sale_id_num'])]);

                    return;
                }

                if ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error'] = lang('Sales.transaction_failed');
                    $this->_reload($data);

                    return;
                }

                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

                $data['barcode'] = null;

                echo view('sales/work_order', $data);
                $this->sale_lib->clear_mode();
                $this->sale_lib->clear_all();
            }
        } elseif ($this->sale_lib->is_quote_mode()) {
            $data['sales_quote']        = lang('Sales.quote');
            $data['quote_number_label'] = lang('Sales.quote_number');

            if ($quote_number == null) {
                // Generate quote number
                $quote_format = $this->config['sales_quote_format'];
                $quote_number = $this->token_lib->render($quote_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_quote_number_exists($quote_number)) {
                $data['error'] = lang('Sales.quote_number_duplicate');
                $this->_reload($data);
            } else {
                $data['quote_number'] = $quote_number;
                $data['sale_status']  = SUSPENDED;
                $sale_type            = SALE_TYPE_QUOTE;

                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details, null, null, $data['sale_discount_value'], $data['sale_discount_type'], $this->sale_lib->get_held_version());

                if ($this->handleInvalidLinkedReturnResult((int) $data['sale_id_num'])) {
                    return;
                }

                if (in_array($data['sale_id_num'], [Sale::HELD_SALE_ENDED, Sale::HELD_SALE_CHANGED], true)) {
                    $this->_reload(['error' => $this->heldSaleMessage($data['sale_id_num'])]);

                    return;
                }

                if ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error'] = lang('Sales.transaction_failed');
                    $this->_reload($data);

                    return;
                }

                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart']    = $this->sale_lib->sort_and_filter_cart($data['cart']);
                $data['barcode'] = null;

                echo view('sales/quote', $data);
                $this->sale_lib->clear_mode();
                $this->sale_lib->clear_all();
            }
        } else {
            // Save the data to the sales table
            $data['sale_status'] = COMPLETED;
            if ($this->sale_lib->is_return_mode()) {
                $sale_type = SALE_TYPE_RETURN;
            } else {
                $sale_type = SALE_TYPE_POS;
            }
            $data['sale_type'] = $sale_type;

            $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details, $saved_lbp_total, $saved_lbp_rate, $data['sale_discount_value'], $data['sale_discount_type'], $this->sale_lib->get_held_version());

            if ($this->handleInvalidLinkedReturnResult((int) $data['sale_id_num'])) {
                return;
            }

            if (in_array($data['sale_id_num'], [Sale::HELD_SALE_ENDED, Sale::HELD_SALE_CHANGED], true)) {
                $this->_reload(['error' => $this->heldSaleMessage($data['sale_id_num'])]);

                return;
            }

            $data['sale_id'] = 'POS ' . $data['sale_id_num'];

            $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

            if ($data['sale_id_num'] == NEW_ENTRY) {
                // The cart is still in the session, so show the register again instead of an empty page.
                $data['error'] = lang('Sales.transaction_failed');
                $this->_reload($data);
            } else {
                $data['barcode']          = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
                $data['transaction_time'] = to_receipt_datetime($transaction_timestamp);
                echo view('sales/receipt', $data);
                $this->sale_lib->clear_all();
            }
        }
    }

    /**
     * Emails a sales document PDF to a customer, using day-first dates for receipt output.
     * The document number is HTML-escaped before it goes into the HTML email message, because it is stored as typed.
     * Needs Sales Reports (`reports_sales`), the same as opening an old receipt (#387).
     *
     * @noinspection PhpUnused
     */
    public function getSendPdf(int $sale_id, string $type = 'invoice'): bool
    {
        if ($this->refuseJsonUnlessGranted('reports_sales')) {
            return false;
        }

        $sale_data = $this->_load_sale_data($sale_id, $type === 'receipt');

        $result  = false;
        $message = lang('Sales.invoice_no_email');

        if (! empty($sale_data['customer_email'])) {
            $to      = $sale_data['customer_email'];
            $number  = array_key_exists($type . '_number', $sale_data) ? $sale_data[$type . '_number'] : '';
            $subject = lang('Sales.' . $type) . ' ' . $number;

            $text   = $this->config['invoice_email_message'];
            $tokens = [
                new Token_invoice_sequence(esc($number)),
                new Token_invoice_count('POS ' . $sale_data['sale_id']),
                new Token_customer((array) $sale_data),
            ];
            $text                  = $this->token_lib->render($text, $tokens);
            $sale_data['mimetype'] = mime_content_type(FCPATH . 'uploads/' . $this->config['company_logo']);

            // Generate email attachment: invoice in PDF format
            $view = Services::renderer();
            $html = $view->setData($sale_data)->render("sales/{$type}_email", $sale_data);

            // Load PDF helper
            helper(['dompdf', 'file']);
            $filename = sys_get_temp_dir() . '/' . lang('Sales.' . $type) . '-' . str_replace('/', '-', $number) . '.pdf';
            if (file_put_contents($filename, create_pdf($html)) !== false) {
                $result = $this->email_lib->sendEmail($to, $subject, $text, $filename);
            }

            $message = lang($result ? 'Sales.' . $type . '_sent' : 'Sales.' . $type . '_unsent') . ' ' . $to;
        }

        echo json_encode(['success' => $result, 'message' => $message, 'id' => $sale_id]);

        return $result;
    }

    /**
     * Emails sales receipt to customer. Used in app/Views/sales/receipt.php
     * Needs Sales Reports (`reports_sales`), the same as opening an old receipt (#387).
     *
     * @noinspection PhpUnused
     */
    public function getSendReceipt(int $sale_id): bool
    {
        if ($this->refuseJsonUnlessGranted('reports_sales')) {
            return false;
        }

        $sale_data = $this->_load_sale_data($sale_id, true);

        $result  = false;
        $message = lang('Sales.receipt_no_email');

        if (! empty($sale_data['customer_email'])) {
            $sale_data['barcode'] = $this->barcode_lib->generate_receipt_barcode($sale_data['sale_id']);

            $to      = $sale_data['customer_email'];
            $subject = lang('Sales.receipt');

            $view = Services::renderer();
            $text = $view->setData($sale_data)->render('sales/receipt_email');

            $result = $this->email_lib->sendEmail($to, $subject, $text);

            $message = lang($result ? 'Sales.receipt_sent' : 'Sales.receipt_unsent') . ' ' . $to;
        }

        echo json_encode(['success' => $result, 'message' => $message, 'id' => $sale_id]);

        return $result;
    }

    private function _load_customer_data(int $customer_id, array &$data, bool $stats = false): array|stdClass|string|null    // TODO: Hungarian notation
    {
        $customer_info = '';

        if ($customer_id != NEW_ENTRY) {
            $customer_info       = $this->customer->get_info($customer_id);
            $data['customer_id'] = $customer_id;

            if (! empty($customer_info->company_name)) {
                $data['customer'] = $customer_info->company_name;
            } else {
                $data['customer'] = $customer_info->first_name . ' ' . $customer_info->last_name;
            }

            $data['first_name']       = $customer_info->first_name;
            $data['last_name']        = $customer_info->last_name;
            $data['customer_email']   = $customer_info->email;
            $data['customer_address'] = $customer_info->address_1;

            if (! empty($customer_info->zip) || ! empty($customer_info->city)) {
                $data['customer_location'] = $customer_info->zip . ' ' . $customer_info->city . "\n" . $customer_info->state;
            } else {
                $data['customer_location'] = '';
            }

            $data['customer_account_number'] = $customer_info->account_number;
            $data['customer_discount']       = $customer_info->discount;
            $data['customer_discount_type']  = $customer_info->discount_type;
            $package_id                      = $this->customer->get_info($customer_id)->package_id;

            if ($package_id != null) {
                $package_name                             = $this->customer_rewards->get_name($package_id);
                $points                                   = $this->customer->get_info($customer_id)->points;
                $data['customer_rewards']['package_id']   = $package_id;
                $data['customer_rewards']['points']       = empty($points) ? 0 : $points;
                $data['customer_rewards']['package_name'] = $package_name;
            }

            if ($stats) {
                $cust_stats             = $this->customer->get_stats($customer_id);
                $data['customer_total'] = empty($cust_stats) ? 0 : $cust_stats->total;
            }

            $data['customer_info'] = implode("\n", [
                $data['customer'],
                $data['customer_address'],
                $data['customer_location'],
            ]);

            if ($data['customer_account_number']) {
                $data['customer_info'] .= "\n" . lang('Sales.account_number') . ': ' . $data['customer_account_number'];
            }

            if ($customer_info->tax_id != '') {
                $data['customer_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $customer_info->tax_id;
            }
            $data['tax_id'] = $customer_info->tax_id;
        }

        return $customer_info;
    }

    /**
     * Loads an existing sale for a receipt, invoice, print, or email without changing the sale open on the till.
     *
     * The saved sale is worked out in the same session values as the open sale, through the Sale_lib
     * instances used by Sales and Tax_lib, so the whole session is put back before anything is shown.
     *
     * @param int  $sale_id          Sale identifier.
     * @param bool $receipt_datetime Whether to use the receipt date format.
     *
     * @return array<string, mixed> Sale data, including status and type, for the selected view.
     */
    private function _load_sale_data(int $sale_id, bool $receipt_datetime = false): array    // TODO: Hungarian notation
    {
        $open_session = $_SESSION ?? [];
        $this->readWithoutLocks();

        try {
            return $this->readSaleDataThroughSession($sale_id, $receipt_datetime);
        } finally {
            $_SESSION = $open_session;
        }
    }

    /**
     * Replaces till session values with a saved sale and reads saved tax, paid-gap, LBP, and date values.
     * Only _load_sale_data may call this, because it puts the open sale back.
     * Sales saved with a pound total show that total and its exchange rate; older sales use the current rate.
     *
     * @param int  $sale_id          Sale identifier.
     * @param bool $receipt_datetime Whether to use the receipt date format.
     *
     * @return array<string, mixed> Sale data, including status and type, for the selected view.
     */
    private function readSaleDataThroughSession(int $sale_id, bool $receipt_datetime): array
    {
        $this->sale_lib->clear_all();
        $cash_rounding         = $this->sale_lib->reset_cash_rounding();
        $data['cash_rounding'] = $cash_rounding;

        $sale_info = $this->sale->get_info($sale_id)->getRowArray();
        $this->sale_lib->copy_entire_sale($sale_id);
        $data                          = [];
        $data['cart']                  = $this->sale_lib->get_cart();
        $data['payments']              = $this->sale_lib->get_payments();
        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        $tax_details = $this->tax_lib->get_taxes($data['cart'], $sale_id);
        // A reprint shows the TVA saved when the sale was completed, so later setting or rate changes cannot alter it.
        $saved_taxes = $this->sale->get_sales_taxes($sale_id);
        if ($saved_taxes !== []) {
            $tax_details[0] = $saved_taxes;
        }
        // A receipt return can hold a settled last part, so its pound rows use the TVA saved per line.
        $lbp_taxes                           = array_filter(array_column($data['cart'], 'return_sale_id')) === [] ? $tax_details[1] : $this->sale->get_saved_item_taxes($sale_id);
        $lbp_values                          = get_stored_sale_lbp_totals($data['cart'], $lbp_taxes, $sale_info, $this->config['lbp_exchange_rate'] ?? 0);
        $data['lbp_rate']                    = $lbp_values['rate'];
        $data['lbp_totals']                  = $lbp_values['lbp_totals'];
        $data['lbp_total']                   = $lbp_values['total'];
        $sale_discount_data                  = $this->sale_lib->get_sale_discount_details((string) $lbp_values['rate']);
        $data['sale_discount_value']         = $sale_discount_data['value'];
        $data['sale_discount_type']          = $sale_discount_data['type'];
        $data['sale_discount_share_total']   = $sale_discount_data['share_total'];
        $data['sale_discount_lbp_reduction'] = (int) ($lbp_values['lbp_totals']['sale_discount_reduction_lbp'] ?? 0);
        $data['sale_discount_dollar_total']  = $this->saleDiscountDollarReduction($data['cart'], $tax_details[0], $sale_id);
        $data['taxes']                       = $this->sale->get_sales_taxes($sale_id);
        $data['discount']                    = $this->sale_lib->get_discount();
        $sale_timestamp                      = strtotime($sale_info['sale_time']);
        $data['transaction_time']            = $receipt_datetime ? to_receipt_datetime($sale_timestamp) : to_datetime($sale_timestamp);
        $data['transaction_date']            = to_date($sale_timestamp);
        $data['show_stock_locations']        = $this->stock_location->show_locations('sales');

        $data['include_hsn'] = (bool) $this->config['include_hsn'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0], $this->sale->get_paid_difference($sale_id) === '0.00');
        $this->session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);
        $data['subtotal']             = $totals['subtotal'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode']            = $this->session->get('cash_mode');    // TODO: Duplicated code.
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total']           = $totals['cash_total'];
        $data['non_cash_total']       = $totals['total'];
        $data['cash_amount_due']      = $totals['cash_amount_due'];
        $data['non_cash_amount_due']  = $totals['amount_due'];

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total']      = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total']      = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }
        $data['sale_discount_before_total'] = bcadd((string) $data['total'], $data['sale_discount_dollar_total'], totals_decimals());

        $data['amount_change'] = $data['amount_due'] * -1;

        $employee_info    = $this->employee->get_info($this->sale_lib->get_employee());
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);
        $this->_load_customer_data($this->sale_lib->get_customer(), $data);

        $data['sale_id_num']    = $sale_id;
        $data['sale_id']        = 'POS ' . $sale_id;
        $data['comments']       = $sale_info['comment'];
        $data['invoice_number'] = $sale_info['invoice_number'];
        $data['quote_number']   = $sale_info['quote_number'];
        $data['sale_status']    = $sale_info['sale_status'];
        $data['sale_type']      = $sale_info['sale_type'];

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);    // TODO: Duplicated code.

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ': ' . $this->config['account_number'];
        }
        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $this->config['tax_id'];
        }

        $data['barcode']           = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale']  = false;
        $data['price_work_orders'] = false;

        $data['mode_label'] = $this->get_register_mode_label($this->sale_lib->get_mode());

        $invoice_type         = $this->config['invoice_type'];
        $data['invoice_view'] = $invoice_type;

        return $data;
    }

    /**
     * Prepares the cart, target line, taxes, LBP totals, and menu data for the register.
     *
     * @param array $data Additional values passed from the current action.
     */
    private function _reload(array $data = []): void    // TODO: Hungarian notation
    {
        $sale_id = $this->session->get('sale_id');    // TODO: This variable is never used

        if ($sale_id == '') {
            $sale_id = NEW_ENTRY;
            $this->session->set('sale_id', NEW_ENTRY);
        }
        $cash_rounding = $this->sale_lib->reset_cash_rounding();

        $has_return_permission = $this->hasSalesPermission('sales_return_items');
        if (! $has_return_permission && $this->sale_lib->get_mode() === 'return') {
            $this->sale_lib->set_mode('sale');
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
            $this->sale_lib->empty_payments();
        }

        // cash_rounding indicates only that the site is configured for cash rounding
        $data['cash_rounding'] = $cash_rounding;

        $data['cart'] = $this->sale_lib->get_cart();
        if (Till_layout::get_layout($this->config) === 'restaurant') {
            $data['restaurant_menu_items'] = $this->item->get_restaurant_menu_items();
            $restaurant_target_line        = Sale_lib::resolve_restaurant_target_line(
                $data['cart'],
                $this->sale_lib->get_restaurant_target_line(),
                $this->config,
            );
            if ($restaurant_target_line === null) {
                $this->sale_lib->clear_restaurant_target_line();
            } else {
                $this->sale_lib->set_restaurant_target_line($restaurant_target_line);
            }
            $data['restaurant_target_line'] = $restaurant_target_line;
        } else {
            $data['quick_category_items'] = $this->item->get_restaurant_menu_items(true);
            $data['quick_offers']         = $this->itemOfferModel()->get_quick_offers();
            $box_model                    = model(Item_box::class);
            $lbp_rate                     = $this->config['lbp_exchange_rate'] ?? null;
            $data['quick_boxes']          = array_map(fn (array $box): array => $box + ['till_price' => $box_model->get_till_price(
                $box,
                is_numeric($lbp_rate) ? (float) $lbp_rate : null,
                (int) ($this->config['currency_decimals'] ?? 2),
            )], $box_model->get_quick_boxes());
            $this->sale_lib->clear_restaurant_target_line();
            $data['restaurant_target_line'] = null;
        }
        $customer_info = $this->_load_customer_data($this->sale_lib->get_customer(), $data, true);

        $data['modes'] = $this->sale_lib->get_register_mode_options();
        if (! $has_return_permission) {
            unset($data['modes']['return']);
        }
        $data['mode']                        = $this->sale_lib->get_mode();
        $data['selected_table']              = $this->sale_lib->get_dinner_table();
        $data['empty_tables']                = $this->sale_lib->get_empty_tables($data['selected_table']);
        $data['stock_locations']             = $this->stock_location->get_allowed_locations('sales');
        $data['stock_location']              = $this->sale_lib->get_sale_location();
        $data['tax_exclusive_subtotal']      = $this->sale_lib->get_subtotal(true, true);
        $tax_details                         = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code.
        $lbp_rate                            = get_lbp_cart_rate($data['cart'], $this->config['lbp_exchange_rate'] ?? 0);
        $data['lbp_totals']                  = get_lbp_cart_totals($data['cart'], $tax_details[1], $lbp_rate);
        $data['lbp_total']                   = $data['lbp_totals']['total'];
        $data['lbp_rate']                    = $lbp_rate;
        $data['taxes']                       = $tax_details[0];
        $data['discount']                    = $this->sale_lib->get_discount();
        $sale_discount_data                  = $this->sale_lib->get_sale_discount_details((string) $lbp_rate);
        $data['sale_discount_value']         = $sale_discount_data['value'];
        $data['sale_discount_type']          = $sale_discount_data['type'];
        $data['sale_discount_share_total']   = $sale_discount_data['share_total'];
        $data['sale_discount_lbp_reduction'] = (int) ($data['lbp_totals']['sale_discount_reduction_lbp'] ?? 0);
        $data['sale_discount_dollar_total']  = $this->saleDiscountDollarReduction($data['cart'], $tax_details[0]);
        $data['payments']                    = $this->sale_lib->get_payments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);

        $data['lbp_amount_due'] = $totals['payments_cover_total']
            ? 0
            : round_lbp_to_whole_pound($data['lbp_total'] - $totals['payment_total'] * (float) $lbp_rate);

        $data['item_count']           = $totals['item_count'];
        $data['total_units']          = $totals['total_units'];
        $data['subtotal']             = $totals['subtotal'];
        $data['total']                = $totals['total'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];

        // cash_mode indicates whether this sale is going to be processed using cash_rounding
        $cash_mode                    = $this->session->get('cash_mode');
        $data['cash_mode']            = $cash_mode;
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];    // TODO: Duplicated code.
        $data['cash_total']           = $totals['cash_total'];
        $data['non_cash_total']       = $totals['total'];
        $data['cash_amount_due']      = $totals['cash_amount_due'];
        $data['non_cash_amount_due']  = $totals['amount_due'];

        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        if ($data['cash_mode'] && ($data['selected_payment_type'] == lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total']      = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total']      = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }
        $data['sale_discount_before_total'] = bcadd((string) $data['total'], $data['sale_discount_dollar_total'], totals_decimals());

        $data['amount_change'] = $data['amount_due'] * -1;

        $data['comment']       = $this->sale_lib->get_comment();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();

        $data['payment_options'] = get_payment_options();

        $data['items_module_allowed']  = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['change_price']          = $this->employee->has_grant('sales_change_price', $this->employee->get_logged_in_employee_info()->person_id);
        $data['give_discount']         = $this->hasSalesPermission('sales_give_discount');
        $data['discount_limit']        = Discount_limit::limit($this->config);
        $data['discount_limit_exempt'] = $data['discount_limit'] !== null && $this->isUnlimitedDiscountEmployee();

        $temp_invoice_number = $this->sale_lib->get_invoice_number();
        $invoice_format      = $this->config['sales_invoice_format'];

        if ($temp_invoice_number == null || $temp_invoice_number == '') {
            $temp_invoice_number = $this->token_lib->render($invoice_format, [], false);
        }

        $data['invoice_number'] = $temp_invoice_number;

        $data['print_after_sale']  = $this->sale_lib->is_print_after_sale();
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();

        $data['pos_mode'] = $data['mode'] == 'sale' || $data['mode'] == 'return';

        $data['quote_number']      = $this->sale_lib->get_quote_number();
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();

        $data['mode_label'] = $this->get_register_mode_label($this->sale_lib->get_mode());

        echo view('sales/register', $data);
    }

    /**
     * Loads the receipt of a saved sale, from Daily Sales or the sale edit form.
     * Needs Sales Reports (`reports_sales`), so a till-only cashier cannot reprint old receipts (#387).
     * The receipt shown right after a sale is rendered by postComplete() and is not affected.
     * Any receipt opened here is a reprint: it is marked as a copy and gets an audit line (#390).
     *
     * @noinspection PhpUnused
     */
    public function getReceipt(int $sale_id): ?ResponseInterface
    {
        if (($refusal = $this->noAccessUnlessGranted('reports_sales')) !== null) {
            return $refusal;
        }

        $data = $this->_load_sale_data($sale_id, true);

        if (! $this->recordReprint($sale_id, 'receipt')) {
            echo $this->reprintNotRecordedMessage();

            return null;
        }

        $data['reprint_time'] = to_receipt_datetime(time());
        echo view('sales/receipt', $data);

        return null;
    }

    /**
     * Loads the invoice of a saved sale from Daily Sales. Needs Sales Reports (`reports_sales`).
     * The invoice is a reprint: it is marked as a copy and gets an audit line (#390).
     */
    public function getInvoice(int $sale_id): ?ResponseInterface
    {
        if (($refusal = $this->noAccessUnlessGranted('reports_sales')) !== null) {
            return $refusal;
        }

        $data = $this->_load_sale_data($sale_id);

        if (! $this->recordReprint($sale_id, 'invoice')) {
            echo $this->reprintNotRecordedMessage();

            return null;
        }

        $data['reprint_time'] = to_datetime(time());

        echo view('sales/' . $data['invoice_view'], $data);

        return null;
    }

    /**
     * Loads an existing sale edit form with cash-only payment choices.
     * Changing a completed sale needs `sales_delete`, the same grant as deleting it (#387).
     */
    public function getEdit(int $sale_id): ?ResponseInterface
    {
        if (($refusal = $this->noAccessUnlessGranted('sales_delete')) !== null) {
            return $refusal;
        }

        $this->readWithoutLocks();
        $data = [];

        $sale_info                      = $this->sale->get_info($sale_id)->getRowArray();
        $data['selected_customer_id']   = $sale_info['customer_id'];
        $data['selected_customer_name'] = $sale_info['customer_name'];
        $employee_info                  = $this->employee->get_info($sale_info['employee_id']);
        $data['selected_employee_id']   = $sale_info['employee_id'];
        $data['selected_employee_name'] = html_entity_decode($employee_info->first_name . ' ' . $employee_info->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $data['sale_info']              = $sale_info;
        $balance_due                    = round($sale_info['amount_due'] - $sale_info['amount_tendered'] + $sale_info['cash_refund'], totals_decimals(), PHP_ROUND_HALF_UP);

        if (! $this->sale_lib->reset_cash_rounding() && $balance_due < 0) {
            $balance_due = 0;
        }

        $data['payments'] = [];

        foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->{$property} = $value;
            }
            $payment->payment_type = localize_payment_type((string) $payment->payment_type);
            $data['payments'][]    = $payment;
        }

        $data['payment_type_new']   = PAYMENT_TYPE_UNASSIGNED;
        $data['payment_amount_new'] = $balance_due;

        $data['balance_due'] = $balance_due != 0;

        // Existing-sale edits expose cash only. Internal rounding rows are preserved on save.
        $payment_options = $this->sale->get_payment_options(false, false);

        $data['payment_options'] = $payment_options;
        $data['refund_options']  = [lang('Sales.cash') => lang('Sales.cash')];

        // Set up a slightly modified list of payment types for new payment entry
        $payment_options['--'] = lang('Common.none_selected_text');

        $data['new_payment_options'] = $payment_options;

        echo view('sales/form', $data);

        return null;
    }

    /**
     * @throws ReflectionException
     */
    public function postDelete(int $sale_id = NEW_ENTRY, bool $update_inventory = true): void
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant   = $this->employee->has_grant('sales_delete', $employee_id);

        if (! $has_grant) {
            echo json_encode(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            if ($this->sale->delete_list($sale_ids, $employee_id, $update_inventory)) {
                echo json_encode([
                    'success' => true,
                    'message' => lang('Sales.successfully_deleted') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids,
                ]);
            } else {
                $blocked_sale_id = $this->sale->get_delete_blocked_sale_id();
                $message         = $blocked_sale_id === null
                    ? lang('Sales.unsuccessfully_deleted')
                    : lang('Sales.delete_return_first', [$blocked_sale_id]);
                echo json_encode(['success' => false, 'message' => $message]);
            }
        }
    }

    /**
     * Saves an existing sale edit and accepts only cash payment changes.
     * It updates the sales table and payment rows after validating all posted payment types.
     * The invoice number is stored as typed, so views escape it only once.
     * Needs `sales_delete`, the same grant as deleting a sale (#387).
     *
     * @throws PageNotFoundException When a non-cash payment type is posted.
     * @throws ReflectionException
     */
    public function postSave(int $sale_id = NEW_ENTRY): void
    {
        if ($this->refuseJsonUnlessGranted('sales_delete')) {
            return;
        }

        $newdate        = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $employee_id    = $this->employee->get_logged_in_employee_info()->person_id;
        $date_formatter = date_create_from_format($this->config['dateformat'] . ' ' . $this->config['timeformat'], $newdate);
        $sale_time      = $date_formatter->format('Y-m-d H:i:s');

        $sale_data = [
            'sale_time'      => $sale_time,
            'customer_id'    => $this->request->getPost('customer_id') != '' ? $this->request->getPost('customer_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'employee_id'    => $this->request->getPost('employee_id') != '' ? $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment'        => $this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'invoice_number' => $this->postedInvoiceNumber(),
        ];

        // In order to maintain tradition the only element that can change on prior payments is the payment type
        $amount_tendered    = 0;
        $number_of_payments = $this->request->getPost('number_of_payments', FILTER_SANITIZE_NUMBER_INT);
        $existing_payments  = [];

        foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $existing_payment) {
            $existing_payments[$existing_payment->payment_id] = (int) $existing_payment->cash_adjustment === CASH_ADJUSTMENT_TRUE;
        }

        for ($i = 0; $i < $number_of_payments; $i++) {
            $payment_id     = $this->request->getPost("payment_id_{$i}", FILTER_SANITIZE_NUMBER_INT);
            $payment_type   = $this->request->getPost("payment_type_{$i}", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $payment_amount = parse_decimals($this->request->getPost("payment_amount_{$i}"));
            $refund_type    = $this->request->getPost("refund_type_{$i}", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $cash_refund    = parse_decimals($this->request->getPost("refund_amount_{$i}"));

            $this->assertCashPaymentType($payment_type);
            if ($refund_type !== null) {
                $this->assertCashPaymentType($refund_type);
            } elseif ($cash_refund > 0) {
                throw PageNotFoundException::forPageNotFound();
            }

            $cash_adjustment = $existing_payments[$payment_id] ?? CASH_ADJUSTMENT_FALSE;

            if (! $cash_adjustment) {
                $amount_tendered += $payment_amount - $cash_refund;
            }

            // Non-cash positive refund amounts are rejected above, but retain this
            // normalization for compatibility with the upstream update shape.
            if ($refund_type !== null && empty(strstr($refund_type, lang('Sales.cash'))) && $cash_refund > 0) {
                // Change it to be a new negative payment (a "non-cash refund")
                $payment_type = stored_payment_type($refund_type);
                $payment_amount -= $cash_refund;
                $cash_refund = 0.00;
            }

            $sale_data['payments'][] = [
                'payment_id'      => $payment_id,
                'payment_type'    => $payment_type,
                'payment_amount'  => $payment_amount,
                'cash_refund'     => $cash_refund,
                'cash_adjustment' => $cash_adjustment,
                'employee_id'     => $employee_id,
            ];
        }

        $payment_id         = NEW_ENTRY;
        $payment_amount_new = $this->request->getPost('payment_amount_new');
        $payment_type       = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $payment_type ??= PAYMENT_TYPE_UNASSIGNED;

        $this->assertCashPaymentType($payment_type, true);

        if ($payment_type != PAYMENT_TYPE_UNASSIGNED && ! empty($payment_amount_new)) {
            $payment_amount  = parse_decimals($payment_amount_new);
            $cash_refund     = 0;
            $cash_adjustment = CASH_ADJUSTMENT_FALSE;
            $amount_tendered += $payment_amount;
            $sale_info = $this->sale->get_info($sale_id)->getRowArray();

            if ($amount_tendered > $sale_info['amount_due']) {
                $cash_refund = $amount_tendered - $sale_info['amount_due'];
            }

            $sale_data['payments'][] = [
                'payment_id'      => $payment_id,
                'payment_type'    => $payment_type,
                'payment_amount'  => $payment_amount,
                'cash_refund'     => $cash_refund,
                'cash_adjustment' => $cash_adjustment,
                'employee_id'     => $employee_id,
            ];
        }

        // The stock lines move to the new date and the audit line is written in the same transaction (#389).
        if ($this->sale->update_with_audit($sale_id, $sale_data, (int) $employee_id)) {
            echo json_encode(['success' => true, 'message' => lang('Sales.successfully_updated'), 'id' => $sale_id]);
        } else {
            echo json_encode(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $sale_id]);
        }
    }

    /**
     * Rejects a posted payment type that is not Cash.
     *
     * @param mixed $payment_type     The submitted payment type.
     * @param bool  $allow_unassigned Whether the empty new-payment option is valid.
     *
     * @throws PageNotFoundException When the payment type is not allowed.
     */
    private function assertCashPaymentType(mixed $payment_type, bool $allow_unassigned = false): void
    {
        if ($allow_unassigned && $payment_type === PAYMENT_TYPE_UNASSIGNED) {
            return;
        }

        if (! is_string($payment_type) || ! in_array($payment_type, get_translated_payment_labels('Sales.cash'), true)) {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    /**
     * Returns true when any line in the current cart has a quantity of zero.
     */
    private function cartHasZeroQuantity(array $cart): bool
    {
        foreach ($cart as $line) {
            if (is_quantity_zero($line['quantity'] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether the cart contains at least one sold line (positive) or returned line (negative).
     */
    private function cartHasQuantitySign(array $cart, int $sign): bool
    {
        foreach ($cart as $line) {
            $line_sign = bccomp((string) ($line['quantity'] ?? '0'), '0', 8);
            if (($sign > 0 && $line_sign > 0) || ($sign < 0 && $line_sign < 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether a shop add has the wrong sign for the current mode or would introduce the opposite sign into an unmixed cart.
     */
    private function shopCartAddWouldBeRefused(array $cart, string $quantity, string $mode): bool
    {
        if (Till_layout::get_layout($this->config) !== 'shop') {
            return false;
        }

        $quantity_sign = bccomp($quantity, '0', 8);
        if ($quantity_sign === 0) {
            return false;
        }

        $expected_sign = $mode === 'return' ? -1 : 1;
        if ($quantity_sign !== $expected_sign) {
            return true;
        }

        if ($this->cartHasQuantitySign($cart, 1) && $this->cartHasQuantitySign($cart, -1)) {
            return false;
        }

        return $this->cartHasQuantitySign($cart, -$expected_sign);
    }

    /**
     * Returns true when a no-receipt return would be added to a shop cart with receipt-linked return lines.
     */
    private function shopCartAddWouldMixReturnSources(array $cart, string $mode): bool
    {
        return Till_layout::get_layout($this->config) === 'shop'
            && $mode === 'return'
            && $this->cartHasLinkedReturnLine($cart);
    }

    /**
     * Returns true when the cart has at least one line linked to a source receipt.
     */
    private function cartHasLinkedReturnLine(array $cart): bool
    {
        foreach ($cart as $line) {
            if (isset($line['return_sale_id'], $line['return_line'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when the cart has a negative quantity with no source receipt link.
     */
    private function cartHasLooseReturnLine(array $cart): bool
    {
        foreach ($cart as $line) {
            if (bccomp((string) ($line['quantity'] ?? '0'), '0', 8) < 0 && ! isset($line['return_sale_id'], $line['return_line'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether this sale is in return mode or contains a negative line.
     */
    private function cartIsReturn(array $cart): bool
    {
        if ($this->sale_lib->get_mode() === 'return') {
            return true;
        }

        return $this->cartHasNegativeLines($cart);
    }

    /**
     * Returns whether any cart line has a negative quantity, price, or total.
     */
    private function cartHasNegativeLines(array $cart): bool
    {
        foreach ($cart as $line) {
            if ((float) ($line['quantity'] ?? 0) < 0 || (float) ($line['price'] ?? 0) < 0 || (float) ($line['discounted_total'] ?? 0) < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true if a negative cart line has no server-created receipt link.
     */
    private function cartHasUnlinkedReturn(array $cart): bool
    {
        foreach ($cart as $line) {
            $is_negative = bccomp((string) ($line['quantity'] ?? '0'), '0', 8) < 0
                || bccomp((string) ($line['price'] ?? '0'), '0', 8) < 0
                || bccomp((string) ($line['discounted_total'] ?? '0'), '0', 8) < 0;
            $is_linked = isset($line['return_sale_id'], $line['return_line']);
            if ($is_negative && ! $is_linked) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuses a return unless both the return permission and, when needed, the no-receipt permission are present.
     */
    private function refuseUnauthorizedReturn(bool $check_linked_returns = false, ?array $cart = null): bool
    {
        $cart ??= $this->sale_lib->get_cart();
        if (! $this->hasSalesPermission('sales_return_items') && $this->cartIsReturn($cart)) {
            $this->reloadWithPermissionError('return_not_allowed', $cart);

            return true;
        }
        if (! $this->hasSalesPermission('sales_return_no_receipt') && $this->cartHasUnlinkedReturn($cart)) {
            $this->reloadWithPermissionError('return_no_receipt_not_allowed', $cart);

            return true;
        }

        $has_links = array_filter(array_column($cart, 'return_sale_id')) !== [];
        if ($check_linked_returns && $has_links && ! $this->sale->check_return_links($cart, $this->sale_lib->get_sale_id())) {
            $this->_reload(['error' => lang('Sales.return_receipt_changed')]);

            return true;
        }

        return false;
    }

    /**
     * Handles invalid quantity and changed-amount results for linked returns rejected under the source-sale lock.
     */
    private function handleInvalidLinkedReturnResult(int $result): bool
    {
        if ($result === Sale::RETURN_AMOUNT_CHANGED) {
            $refresh = $this->sale_lib->refresh_return_settlement();
            $this->sale_lib->empty_payments();
            $message = $refresh['quantity_available']
                ? lang('Sales.return_amount_changed')
                : lang('Sales.return_receipt_changed');
            $this->_reload(['error' => $message]);

            return true;
        }

        if ($result !== Sale::RETURN_LINK_INVALID) {
            return false;
        }

        $this->sale_lib->empty_payments();
        $this->_reload(['error' => lang('Sales.return_receipt_changed')]);

        return true;
    }

    /**
     * Refreshes receipt-linked return amounts before a payment is recorded or a sale is completed.
     */
    private function refreshReturnAmountsOrReload(): bool
    {
        $refresh = $this->sale_lib->refresh_return_settlement();
        if (! $refresh['quantity_available']) {
            $this->sale_lib->empty_payments();
            $this->_reload(['error' => lang('Sales.return_receipt_changed')]);

            return true;
        }
        if (! $refresh['amount_changed']) {
            return false;
        }

        $this->sale_lib->empty_payments();
        $this->_reload(['error' => lang('Sales.return_amount_changed')]);

        return true;
    }

    /**
     * Checks a till-specific sales permission for the logged-in employee.
     */
    private function hasSalesPermission(string $permission_id): bool
    {
        return $this->employee->has_grant($permission_id, $this->session->get('person_id'));
    }

    /**
     * Writes the audit line for lines taken off the till before the sale was saved (#391).
     * Keeps each removed line with its total before VAT, the sum of those (amount), the total to pay shown at that moment
     * (cart_total, VAT included) and the cart's size.
     *
     * @param string                   $action  void (whole cart cancelled), void_line (line deleted) or void_qty (quantity lowered).
     * @param array<int|string, array> $removed The removed cart lines, with the removed quantity.
     * @param array<int|string, array> $cart    The cart before the change.
     */
    protected function recordVoid(string $action, array $removed, array $cart): bool
    {
        $lines  = [];
        $amount = '0';

        foreach ($removed as $line => $item) {
            // Return lines take money back, not in, so they are not voids and would cancel real voids out.
            if (bccomp((string) ($item['quantity'] ?? '0'), '0', 8) <= 0) {
                continue;
            }
            $item += ['price' => '0', 'discount' => '0', 'discount_type' => PERCENT];
            $total   = $this->sale_lib->get_cart_item_total($item, true);
            $amount  = bcadd($amount, $total, 8);
            $lines[] = [
                'line'          => (int) $line,
                'item_id'       => (int) ($item['item_id'] ?? 0),
                'name'          => html_entity_decode((string) ($item['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'quantity'      => (string) ($item['quantity'] ?? '0'),
                'price'         => (string) ($item['price'] ?? '0'),
                'discount'      => (string) ($item['discount'] ?? '0'),
                'discount_type' => (int) ($item['discount_type'] ?? 0),
                'total'         => $total,
            ];
        }

        if ($lines === []) {
            return true;
        }

        // The total to pay shown on the till at that moment, VAT included. The void is still logged if it cannot be worked out.
        try {
            $cart_copy  = $cart;
            $cart_total = (string) $this->sale_lib->get_totals($this->tax_lib->get_taxes($cart_copy)[0])['total'];
        } catch (Throwable $exception) {
            log_message('error', 'The cart total of a void could not be worked out: ' . $exception->getMessage());
            $cart_total = null;
        }

        return (new Audit_log(db_connect()))->insert([
            'employee_id' => (int) $this->session->get('person_id'),
            'action'      => $action,
            'record_type' => 'cart',
            'record_id'   => 0,
            'old_values'  => [
                'lines'      => $lines,
                'amount'     => bcadd($amount, '0', totals_decimals()),
                'cart_total' => $cart_total,
                'cart_lines' => count($cart),
                'mode'       => $this->sale_lib->get_mode(),
            ],
        ]);
    }

    /**
     * Writes the audit line for a reprinted receipt or invoice of a saved sale (#390).
     * Returns false when the line could not be saved, so the copy is not shown without a trace.
     */
    protected function recordReprint(int $sale_id, string $document): bool
    {
        $database = db_connect();
        $sale     = $database->table('sales')
            ->select('sale_time, sale_status, employee_id')
            ->where('sale_id', $sale_id)
            ->get()
            ->getRowArray();
        if ($sale === null) {
            return false;
        }

        return (new Audit_log($database))->insert([
            'employee_id' => (int) $this->session->get('person_id'),
            'action'      => 'reprint',
            'record_type' => 'sale',
            'record_id'   => $sale_id,
            'new_values'  => [
                'document'         => $document,
                'sale_time'        => $sale['sale_time'],
                'sale_status'      => (int) $sale['sale_status'],
                'sale_employee_id' => (int) $sale['employee_id'],
            ],
        ]);
    }

    /**
     * Returns the page shown when a reprint could not be logged.
     */
    protected function reprintNotRecordedMessage(): string
    {
        return '<div class="alert alert-danger">' . esc(lang('Sales.reprint_not_recorded')) . '</div>';
    }

    /**
     * Returns a redirect to the "no access" page when the employee lacks the grant, or null when they hold it.
     */
    private function noAccessUnlessGranted(string $permission_id): ?ResponseInterface
    {
        if ($this->hasSalesPermission($permission_id)) {
            return null;
        }

        return redirect()->to(site_url("no_access/sales/{$permission_id}"));
    }

    /**
     * Echoes a JSON refusal with status 403 and returns true when the employee lacks the grant.
     */
    private function refuseJsonUnlessGranted(string $permission_id): bool
    {
        if ($this->hasSalesPermission($permission_id)) {
            return false;
        }

        $this->response->setStatusCode(403);
        echo json_encode(['success' => false, 'message' => lang('Sales.not_authorized')]);

        return true;
    }

    /**
     * Returns the cart key of a temporary item in the current cart, or null.
     * The till lets an employee with the Items grant change only these lines (#388).
     */
    private function temporaryCartLineKey(int $item_id): int|string|null
    {
        foreach ($this->sale_lib->get_cart() as $key => $line) {
            if ((int) ($line['item_id'] ?? 0) === $item_id && (int) ($line['item_type'] ?? 0) === ITEM_TEMP) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Echoes a JSON refusal and returns true unless the employee has the Items grant and the item is a temporary item in the cart.
     */
    private function refuseItemChangeFromTill(int $item_id): bool
    {
        if ($this->refuseJsonUnlessGranted('items')) {
            return true;
        }

        if ($this->temporaryCartLineKey($item_id) === null) {
            $this->response->setStatusCode(403);
            echo json_encode(['success' => false, 'message' => lang('Sales.not_authorized')]);

            return true;
        }

        return false;
    }

    /**
     * Returns the whole-sale discount already on the cart as a percent of the LL items total, or null when there is none.
     * A held sale can carry a discount above the limit; the cashier may keep or lower it, but not raise it.
     */
    private function currentSaleDiscountPercent(array $cart): ?string
    {
        $value = $this->sale_lib->get_sale_discount();
        $type  = $this->sale_lib->get_sale_discount_type();
        if ($value === null || $type === null) {
            return null;
        }
        if ($type === PERCENT) {
            return $value;
        }

        $rate = get_lbp_cart_rate($cart, $this->config['lbp_exchange_rate'] ?? null);
        if (! is_numeric($rate) || (float) $rate <= 0) {
            return null;
        }
        $tax_details = $this->tax_lib->get_taxes($cart);
        $lbp_totals  = get_lbp_cart_totals($cart, $tax_details[1], $rate);
        $items_total = array_sum(array_column($lbp_totals['lines'], 'line_total_lbp'));
        if ($items_total <= 0) {
            return null;
        }

        return bcdiv(bcmul($value, '100', 8), (string) $items_total, 8);
    }

    /**
     * Checks the stock admin account and the explicit unlimited-discount grant.
     */
    private function isUnlimitedDiscountEmployee(): bool
    {
        $employee_info = $this->employee->get_logged_in_employee_info();

        return Discount_limit::is_exempt(
            $employee_info->username ?? null,
            $this->hasSalesPermission('sales_unlimited_discount'),
        );
    }

    /**
     * Returns the signed whole-sale reduction including the excluded TVA it removes.
     * The baseline tax rows are resolved by Tax_lib so saved receipts keep their saved rates.
     */
    private function saleDiscountDollarReduction(array $cart, array $taxes, int $sale_id = -1): string
    {
        $baseline_cart = $cart;
        $share_total   = '0.00';

        foreach ($baseline_cart as &$item) {
            $share_total                 = bcadd($share_total, (string) ($item['sale_discount_share'] ?? '0.00'), 8);
            $item['sale_discount_share'] = '0.00';
        }
        unset($item);

        if (bccomp($share_total, '0', 8) === 0) {
            return '0.00';
        }

        $baseline_taxes = $this->tax_lib->get_taxes($baseline_cart, $sale_id)[0];
        $before_tax     = '0.00';
        $after_tax      = '0.00';

        foreach ($baseline_taxes as $tax) {
            if (($tax['tax_type'] ?? null) === Tax_lib::TAX_TYPE_EXCLUDED) {
                $before_tax = bcadd($before_tax, (string) $tax['sale_tax_amount'], 8);
            }
        }

        foreach ($taxes as $tax) {
            if (($tax['tax_type'] ?? null) === Tax_lib::TAX_TYPE_EXCLUDED) {
                $after_tax = bcadd($after_tax, (string) $tax['sale_tax_amount'], 8);
            }
        }

        $reduction = bcadd($share_total, bcsub($before_tax, $after_tax, 8), 8);
        $decimals  = max(0, min(2, (int) ($this->config['currency_decimals'] ?? 2)));
        $increment = $decimals === 0 ? '0.5' : '0.' . str_repeat('0', $decimals) . '5';

        return bccomp($reduction, '0', 8) < 0
            ? bcsub($reduction, $increment, $decimals)
            : bcadd($reduction, $increment, $decimals);
    }

    /**
     * Shows a permission error and any shop item date notices for the supplied cart.
     */
    private function reloadWithPermissionError(string $message, ?array $cart = null, array $parameters = []): void
    {
        $data = [];
        Item_expiry::append_cart_warning(
            $data,
            [],
            $cart ?? $this->sale_lib->get_cart(),
            fn (int $id): object => $this->item->get_info($id),
            $this->config,
        );
        $data['error'] = lang('Sales.' . $message, $parameters);

        $this->_reload($data);
    }

    /**
     * Reloads with a message and returns true when the opened held sale was ended or changed on another register.
     * Runs before a payment is added or a document number is used; save_value() checks again with the sale locked.
     */
    private function refuseEndedHeldSale(): bool
    {
        $sale_id = $this->sale_lib->get_sale_id();

        if ($sale_id == NEW_ENTRY) {
            return false;
        }

        $held_check = $this->sale->check_held_sale($sale_id, $this->sale_lib->get_held_version());

        if ($held_check == 0) {
            return false;
        }

        $this->_reload(['error' => $this->heldSaleMessage($held_check)]);

        return true;
    }

    /**
     * Returns the message for a held sale that changed on another register.
     */
    private function heldSaleMessage(int $result, bool $left = false): string
    {
        if ($result === Sale::HELD_SALE_ENDED) {
            return lang($left ? 'Sales.held_sale_left_ended' : 'Sales.held_sale_ended');
        }

        return lang($left ? 'Sales.held_sale_left_changed' : 'Sales.held_sale_changed');
    }

    /**
     * Reloads with an error and any active expiry notices.
     */
    private function reloadWithSaleDiscountError(string $message, string $language = 'Sales', array $parameters = []): void
    {
        $data          = $this->saleDiscountExpiryWarning();
        $data['error'] = lang($language . '.' . $message, $parameters);

        $this->_reload($data);
    }

    /**
     * Reloads a successful discount edit while keeping active item-date notices visible.
     */
    private function reloadWithSaleDiscountSuccess(): void
    {
        $this->_reload($this->saleDiscountExpiryWarning());
    }

    /**
     * Returns any active shop item-date notice for the current cart.
     */
    private function saleDiscountExpiryWarning(): array
    {
        $data = [];
        Item_expiry::append_cart_warning(
            $data,
            [],
            $this->sale_lib->get_cart(),
            fn (int $id): object => $this->item->get_info($id),
            $this->config,
        );

        return $data;
    }

    /**
     * Returns the posted invoice number as typed, trimmed, or null when it is blank.
     *
     * The value is stored raw, not HTML-encoded, because every view escapes it on output.
     * Encoding it here as well made receipts print an ampersand as `&amp;`.
     */
    private function postedInvoiceNumber(): ?string
    {
        $invoice_number = $this->request->getPost('invoice_number');

        if (! is_string($invoice_number) || trim($invoice_number) === '') {
            return null;
        }

        return trim($invoice_number);
    }

    /**
     * This is used to cancel a suspended pos sale, quote.
     * Completed sales (POS Sales or Invoiced Sales) can not be removed from the system
     * Work orders can be canceled but are not physically removed from the sales history.
     * Used in app/Views/sales/register.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postCancel(): void
    {
        $sale_id = $this->sale_lib->get_sale_id();
        $data    = [];
        if ($sale_id != NEW_ENTRY && $sale_id != '') {
            $result = $this->sale->delete_suspended_sale(
                $sale_id,
                $this->sale_lib->get_held_version(),
                $this->sale_lib->get_dinner_table(),
                (int) $this->session->get('person_id'),
            );

            if ($result == -1) {
                $this->_reload(['error' => lang('Sales.transaction_failed')]);

                return;
            }
            if ($result == Sale::HELD_SALE_ENDED || $result == Sale::HELD_SALE_CHANGED) {
                $data['error'] = $this->heldSaleMessage($result, true);
            }
        } else {
            // A cart that was never saved leaves no other trace, so the cancel is logged as a void (#391).
            $cart = $this->sale_lib->get_cart();
            if ($cart !== [] && ! $this->recordVoid('void', $cart, $cart)) {
                $this->_reload(['error' => lang('Sales.void_not_recorded')]);

                return;
            }

            $this->sale_lib->remove_temp_items();
        }

        $this->sale_lib->clear_all();
        $this->_reload($data);    // TODO: Hungarian notation
    }

    /**
     * Discards the suspended sale. Used in app/Views/sales/quote.php
     *
     * @noinspection PhpUnused
     */
    public function getDiscardSuspendedSale(): void
    {
        $suspended_id = $this->sale_lib->get_suspended_id();
        $result       = $this->sale->delete_suspended_sale($suspended_id, $this->sale_lib->get_suspended_version(), null, (int) $this->session->get('person_id'));
        // A failed discard (including an audit line that could not be written, #389) keeps the cart and the saved sale.
        if ($result == -1) {
            $this->_reload(['error' => lang('Sales.transaction_failed')]);

            return;
        }
        $this->sale_lib->clear_all();
        $data = [];
        if ($result == Sale::HELD_SALE_ENDED || $result == Sale::HELD_SALE_CHANGED) {
            $data['error'] = $this->heldSaleMessage($result, true);
        }
        $this->_reload($data);    // TODO: Hungarian notation
    }

    /**
     * Suspend the current sale.
     * If the current sale is already suspended then update the existing suspended sale otherwise create
     * it as a new suspended sale. Used in app/Views/sales/register.php.
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postSuspend(): void
    {
        if ($this->refuseUnauthorizedReturn()) {
            return;
        }

        $sale_id           = $this->sale_lib->get_sale_id();
        $dinner_table      = $this->sale_lib->get_dinner_table();
        $cart              = $this->sale_lib->get_cart();
        $payments          = $this->sale_lib->get_payments();
        $employee_id       = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id       = $this->sale_lib->get_customer();
        $invoice_number    = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number      = $this->sale_lib->get_quote_number();
        $sale_type         = $this->sale_lib->get_sale_type();

        if ($sale_type == '') {
            $sale_type = SALE_TYPE_POS;
        }

        $comment     = $this->sale_lib->get_comment();
        $sale_status = SUSPENDED;

        $data               = [];
        $sales_taxes        = [[], []];
        $sale_discount_data = $this->sale_lib->get_sale_discount_details();

        $result = $this->sale->save_value($sale_id, $sale_status, $cart, $customer_id, $employee_id, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes, null, null, $sale_discount_data['value'], $sale_discount_data['type'], $this->sale_lib->get_held_version());

        if ($this->handleInvalidLinkedReturnResult($result)) {
            return;
        }

        if (in_array($result, [Sale::HELD_SALE_ENDED, Sale::HELD_SALE_CHANGED], true)) {
            $this->_reload(['error' => $this->heldSaleMessage($result)]);

            return;
        }

        if ($result == '-1') {
            $data['error'] = lang('Sales.unsuccessfully_suspended_sale');
        } else {
            $data['success'] = lang('Sales.successfully_suspended_sale');
        }

        $this->sale_lib->clear_all();

        $this->_reload($data);    // TODO: Hungarian notation
    }

    /**
     * List suspended sales
     */
    public function getSuspended(): void
    {
        $data                    = [];
        $customer_id             = $this->sale_lib->get_customer();
        $data['suspended_sales'] = $this->sale->get_all_suspended($customer_id);

        // Show the subtotal and the number of pieces, so held sales can be told apart (#356).
        // A held sale has no tax rows yet (tax is worked out when it is completed), so only
        // the amount before tax can be shown.
        $decimals = totals_decimals();
        $builder  = db_connect()->table('sales_items AS sales_items');

        foreach ($data['suspended_sales'] as &$suspended_sale) {
            $row = $builder
                ->select('SUM(sales_items.quantity_purchased) AS quantity, ROUND(SUM(' . Sale_line::sql_total_expression('sales_items', $decimals) . '), ' . $decimals . ') AS subtotal', false)
                ->where('sale_id', (int) $suspended_sale['sale_id'])
                ->get()
                ->getRowArray() ?? [];
            $suspended_sale['quantity'] = isset($row['quantity']) ? (float) $row['quantity'] : null;
            $suspended_sale['subtotal'] = $row['subtotal'] ?? null;
        }
        unset($suspended_sale);

        echo view('sales/suspended', $data);
    }

    /**
     * Unsuspended sales are now left in the tables and are only removed
     * when they are intentionally cancelled. Used in app/Views/sales/suspended.php.
     *
     * @noinspection PhpUnused
     */
    public function postUnsuspend(): void
    {
        $sale_id = $this->request->getPost('suspended_sale_id', FILTER_SANITIZE_NUMBER_INT);

        // Resuming a held sale replaces the cart on the till. A new cart that is dropped this way is logged as a void (#391);
        // a resumed held sale stays saved, so dropping its copy is not.
        $cart    = $this->sale_lib->get_cart();
        $open_id = $this->session->get('sale_id');
        if ($cart !== [] && ($open_id == '' || $open_id == NEW_ENTRY) && ! $this->recordVoid('void', $cart, $cart)) {
            $this->_reload(['error' => lang('Sales.void_not_recorded')]);

            return;
        }
        $this->sale_lib->clear_all();

        if ($sale_id > 0) {
            if ($this->sale->check_held_sale((int) $sale_id) != 0) {
                $this->_reload(['error' => lang('Sales.held_sale_not_available')]);

                return;
            }
            $this->sale_lib->copy_entire_sale($sale_id);
            $this->sale_lib->convert_fixed_discounts_for_resume();
        }

        $cart = $this->sale_lib->get_cart();
        if ((! $this->hasSalesPermission('sales_return_items') && (
            $this->sale_lib->get_sale_type() === SALE_TYPE_RETURN
            || $this->cartHasNegativeLines($cart)
        )) || (! $this->hasSalesPermission('sales_return_no_receipt') && $this->cartHasUnlinkedReturn($cart))) {
            $this->sale_lib->clear_all();
            $this->sale_lib->set_mode('sale');
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
            $this->reloadWithPermissionError(
                ! $this->hasSalesPermission('sales_return_items') ? 'return_not_allowed' : 'return_no_receipt_not_allowed',
                $cart,
            );

            return;
        }

        // Set current register mode to reflect that of unsuspended order type
        $this->change_register_mode($this->sale_lib->get_sale_type());

        $this->_reload();    // TODO: Hungarian notation
    }

    /**
     * Show Keyboard shortcut modal. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function getSalesKeyboardHelp(): void
    {
        echo view('sales/help', ['config' => $this->config]);
    }

    /**
     * Check the validity of an invoice number. Used in app/Views/sales/form.php.
     * Compares the invoice number as typed, matching how the sale edit save stores it.
     * Part of the sale edit form, so it needs `sales_delete` as well.
     *
     * @noinspection PhpUnused
     */
    public function postCheckInvoiceNumber(): void
    {
        if ($this->refuseJsonUnlessGranted('sales_delete')) {
            return;
        }

        $sale_id        = $this->request->getPost('sale_id', FILTER_SANITIZE_NUMBER_INT);
        $invoice_number = $this->postedInvoiceNumber();
        $exists         = ! empty($invoice_number) && $this->sale->check_invoice_number_exists($invoice_number, $sale_id);
        echo ! $exists ? 'true' : 'false';
    }

    public function get_filtered(array $cart): array
    {
        $filtered_cart = [];

        foreach ($cart as $id => $item) {
            if ($item['print_option'] == PRINT_ALL) { // Always include
                $filtered_cart[$id] = $item;
            } elseif ($item['print_option'] == PRINT_PRICED && $item['price'] != 0) {  // Include only if the price is not zero
                $filtered_cart[$id] = $item;
            }
            // print_option 2 is never included
        }

        return $filtered_cart;
    }

    /**
     * Updates the barcode of a temporary item in the cart and returns localized JSON.
     * Needs the Items grant, and refuses any item that is not a temporary item in the current cart (#388).
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemNumber(): void
    {
        $item_id            = (int) $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $item_number        = $this->request->getPost('item_number');
        $posted_item_number = $item_number;
        $item_data          = ['item_number' => $item_number];

        if ($this->refuseItemChangeFromTill($item_id)) {
            return;
        }

        if (! $this->item->exists_by_item_id($item_id)) {
            echo json_encode(['success' => false, 'message' => lang('Items.cannot_find_item')]);

            return;
        }

        if (! $this->item->save_value($item_data, $item_id)) {
            $duplicate_number = $item_number;

            $existing_item = $duplicate_number === null || $duplicate_number === ''
                ? null
                : $this->item->get_item_number_owner((string) $duplicate_number, (string) $item_id);
            $existing_offer = $duplicate_number === null || $duplicate_number === '' ? null : $this->itemOfferModel()->get_live_extra_barcode((string) $duplicate_number);
            $message        = $existing_offer !== null
                ? lang('Items.offer_barcode_taken', [isolate_direction((string) $existing_offer->name)])
                : ($existing_item === null
                    ? lang('Items.error_adding_updating')
                    : lang((int) $existing_item->deleted === 1 ? 'Items.item_number_duplicate_deleted' : 'Items.item_number_duplicate', [isolate_direction((string) $existing_item->name), $existing_item->item_id]));

            echo json_encode(['success' => false, 'message' => $message]);

            return;
        }

        $item_number = $item_data['item_number'];
        $cart        = $this->sale_lib->get_cart();
        $x           = $this->temporaryCartLineKey($item_id);
        if ($x !== null) {
            $cart[$x]['item_number'] = $item_number;
        }
        $this->sale_lib->set_cart($cart);
        $message        = lang('Items.successful_updating');
        $barcode_notice = Items::automaticBarcodeNotice($posted_item_number, $item_number);
        $response       = ['success' => true, 'message' => $message, 'item_number' => $item_number];
        if ($barcode_notice !== null) {
            $response['barcode_notice'] = $barcode_notice;
        }
        echo json_encode($response);
    }

    /**
     * Changes the name of a temporary item in the cart unless the sanitized stored name is longer than 255 characters.
     * Needs the Items grant, and refuses any item that is not a temporary item in the current cart (#388).
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemName(): void
    {
        $item_id = (int) $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $name    = $this->request->getPost('item_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($this->refuseItemChangeFromTill($item_id)) {
            return;
        }

        $validation_error = Items::getItemNameValidationError((string) $name);

        if ($validation_error !== null) {
            echo json_encode(['success' => false, 'message' => $validation_error]);

            return;
        }

        if (! $this->item->update_item_name($item_id, $name)) {
            echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating')]);

            return;
        }

        $cart = $this->sale_lib->get_cart();
        $x    = $this->temporaryCartLineKey($item_id);

        if ($x !== null) {
            $cart[$x]['name'] = $name;
        }

        $this->sale_lib->set_cart($cart);
        echo json_encode(['success' => true, 'message' => lang('Items.successful_updating')]);
    }

    /**
     * Updates the description of a temporary item in the cart. Used in app/Views/sales/register.php
     * Needs the Items grant, and refuses any item that is not a temporary item in the current cart (#388).
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemDescription(): void
    {
        $item_id     = (int) $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $description = $this->request->getPost('item_description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($this->refuseItemChangeFromTill($item_id)) {
            return;
        }

        $this->item->update_item_description($item_id, $description);

        $cart = $this->sale_lib->get_cart();
        $x    = $this->temporaryCartLineKey($item_id);

        if ($x !== null) {
            $cart[$x]['description'] = $description;
        }

        $this->sale_lib->set_cart($cart);
    }

    public function search_cart_for_item_id(int $search_item_id, array $shopping_cart): int|string|null
    {
        foreach ($shopping_cart as $key => $val) {
            if ($val['item_id'] === $search_item_id) {
                return $key;
            }
        }

        return null;
    }

    private function itemOfferModel(): Item_offer
    {
        return $this->item_offer ??= model(Item_offer::class);
    }
}
