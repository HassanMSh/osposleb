<?php

namespace App\Controllers;

use App\Models\Expense;
use App\Models\Expense_category;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

class Expenses extends Secure_Controller
{
    private Expense $expense;
    private Expense_category $expense_category;

    public function __construct()
    {
        parent::__construct('expenses');

        $this->expense          = model(Expense::class);
        $this->expense_category = model(Expense_category::class);
    }

    public function getIndex(): void
    {
        $data['table_headers'] = get_expenses_manage_table_headers();

        // filters that will be loaded in the multiselect dropdown
        $data['filters'] = [
            'only_cash'     => lang('Expenses.cash_filter'),
            'only_due'      => lang('Expenses.due_filter'),
            'only_check'    => lang('Expenses.check_filter'),
            'only_credit'   => lang('Expenses.credit_filter'),
            'only_debit'    => lang('Expenses.debit_filter'),
            'only_external' => lang('Expenses.external_filter'),
            'is_deleted'    => lang('Expenses.is_deleted'),
        ];

        echo view('expenses/manage', $data);
    }

    public function getSearch(): void
    {
        $limit           = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset          = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $query           = $this->getExpenseSearchParameters();
        $expenses        = $this->expense->search($query['search'], $query['filters'], $limit, $offset, $query['sort'], $query['order']);
        $total_rows      = $this->expense->get_found_rows($query['search'], $query['filters']);
        $payments        = $this->expense->get_payments_summary($query['search'], $query['filters']);
        $payment_summary = get_expenses_manage_payments_summary($payments, $expenses);
        $data_rows       = [];

        foreach ($expenses->getResult() as $expense) {
            $data_rows[] = get_expenses_data_row($expense);
        }

        if ($total_rows > 0) {
            $data_rows[] = get_expenses_data_last_row($expenses);
        }

        $this->response->setContentType('application/json');
        echo json_encode(['total' => $total_rows, 'rows' => $data_rows, 'payment_summary' => $payment_summary]);
    }

    /**
     * Prints all expense rows matching the Expenses table's current search and filters.
     */
    public function getPrintList(): ResponseInterface
    {
        if (! $this->employee->has_module_grant('expenses', (int) $this->session->get('person_id'))) {
            return redirect()->to(site_url('no_access/expenses'));
        }

        $query    = $this->getExpenseSearchParameters();
        $expenses = $this->expense->search($query['search'], $query['filters'], 0, 0, $query['sort'], $query['order'])->getResult();
        $total    = '0';

        foreach ($expenses as $expense) {
            $amount = (string) $expense->amount;
            $total  = bcadd($total, $amount, totals_decimals());
        }
        $paymentTotals = get_expenses_payment_totals($expenses);

        $employeeInfo = $this->employee->get_info((int) $this->session->get('person_id'));
        $startDate    = strtotime(rawurldecode((string) $query['filters']['start_date']));
        $endDate      = strtotime(rawurldecode((string) $query['filters']['end_date']));
        $data         = $this->global_view_data;

        $data['rows']           = $expenses;
        $data['payment_totals'] = $paymentTotals;
        $data['expense_total']  = $total;
        $data['date_range']     = [
            'start' => date($this->global_view_data['config']['dateformat'], $startDate),
            'end'   => date($this->global_view_data['config']['dateformat'], $endDate),
        ];
        $data['printed_at'] = date($this->global_view_data['config']['dateformat'] . ' ' . $this->global_view_data['config']['timeformat']);
        $data['printed_by'] = trim($employeeInfo->first_name . ' ' . $employeeInfo->last_name);

        return $this->response->setBody($this->renderExpensesListSlip($data));
    }

    /**
     * Builds the shared search, filter, and order values used by Expenses table actions.
     *
     * @return array{search: string, filters: array, sort: string, order: string}
     */
    private function getExpenseSearchParameters(): array
    {
        $filters = [
            'start_date'    => $this->request->getGet('start_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'end_date'      => $this->request->getGet('end_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'only_cash'     => false,
            'only_due'      => false,
            'only_check'    => false,
            'only_credit'   => false,
            'only_debit'    => false,
            'only_external' => false,
            'is_deleted'    => false,
        ];
        $requestFilters = array_fill_keys($this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [], true);

        return [
            'search'  => (string) $this->request->getGet('search'),
            'filters' => array_merge($filters, $requestFilters),
            'sort'    => $this->sanitizeSortColumn(expense_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'expense_id'),
            'order'   => $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
        ];
    }

    /**
     * Renders the 80 mm Expenses list slip.
     */
    protected function renderExpensesListSlip(array $data): string
    {
        return view('expenses/print_list', $data);
    }

    public function getView(int $expense_id = NEW_ENTRY): void
    {
        $data                          = [];    // TODO: Duplicated code
        $data['expenses_info']         = $this->expense->get_info($expense_id);
        $data['payment_type_selected'] = stored_payment_type(
            (string) ($data['expenses_info']->payment_type ?: 'Cash'),
            FIXED_EXPENSE_PAYMENT_TYPES,
        );

        $expense_categories = [];

        foreach ($this->expense_category->get_all(0, 0, true)->getResultArray() as $row) {
            $expense_categories[$row['expense_category_id']] = $row['category_name'];
        }
        $data['expense_categories'] = $expense_categories;

        $expense_id = $data['expenses_info']->expense_id;

        if ($expense_id == NEW_ENTRY) {
            $data['expenses_info']->date        = date('Y-m-d H:i:s');
            $data['expenses_info']->employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        }

        $employee_info         = $this->employee->get_info((int) $data['expenses_info']->employee_id);
        $data['employee_name'] = trim(($employee_info->first_name ?? '') . ' ' . ($employee_info->last_name ?? ''));

        $data['payments'] = [];

        foreach ($this->expense->get_expense_payment($expense_id)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->{$property} = $value;
            }

            $data['payments'][] = $payment;
        }

        // Don't allow gift card to be a payment option in a sale transaction edit because it's a complex change
        $data['payment_options'] = $this->expense->get_payment_options();

        echo view('expenses/form', $data);
    }

    public function getRow(int $row_id): void
    {
        $expense_info = $this->expense->get_info($row_id);
        $data_row     = get_expenses_data_row($expense_info);

        $this->response->setContentType('application/json');
        echo json_encode($data_row);
    }

    public function postSave(int $expense_id = NEW_ENTRY): void
    {
        $config         = config(OSPOS::class)->settings;
        $newdate        = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $is_new_expense = $expense_id == NEW_ENTRY || ! $this->expense->exists($expense_id);

        $date_formatter = date_create_from_format($config['dateformat'] . ' ' . $config['timeformat'], $newdate);

        $expense_data = [
            'date'                => $date_formatter->format('Y-m-d H:i:s'),
            'supplier_id'         => $this->request->getPost('supplier_id') == '' ? null : $this->request->getPost('supplier_id', FILTER_SANITIZE_NUMBER_INT),
            'supplier_tax_code'   => $this->request->getPost('supplier_tax_code', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'amount'              => parse_decimals($this->request->getPost('amount')),
            'tax_amount'          => parse_decimals($this->request->getPost('tax_amount')),
            'payment_type'        => stored_payment_type((string) $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS), FIXED_EXPENSE_PAYMENT_TYPES),
            'expense_category_id' => $this->request->getPost('expense_category_id', FILTER_SANITIZE_NUMBER_INT),
            'description'         => $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'deleted'             => $this->request->getPost('deleted') != null,
        ];

        if ($is_new_expense) {
            $expense_data['employee_id'] = $this->employee->get_logged_in_employee_info()->person_id;
        } else {
            $existing_payment_type = $this->expense->get_info($expense_id)->payment_type;
            $existing_payment_type = stored_payment_type((string) ($existing_payment_type ?: 'Cash'), FIXED_EXPENSE_PAYMENT_TYPES);

            if ($existing_payment_type === $expense_data['payment_type']) {
                unset($expense_data['payment_type']);
            }
        }

        if ($this->expense->save_value($expense_data, $expense_id)) {
            // New Expense
            if ($is_new_expense) {
                echo json_encode(['success' => true, 'message' => lang('Expenses.successful_adding'), 'id' => $expense_data['expense_id']]);
            } else { // Existing Expense
                echo json_encode(['success' => true, 'message' => lang('Expenses.successful_updating'), 'id' => $expense_id]);
            }
        } else { // Failure
            echo json_encode(['success' => false, 'message' => lang('Expenses.error_adding_updating'), 'id' => NEW_ENTRY]);
        }
    }

    public function postDelete(): void
    {
        $expenses_to_delete = $this->request->getPost('ids', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($this->expense->delete_list($expenses_to_delete)) {
            echo json_encode(['success' => true, 'message' => lang('Expenses.successful_deleted') . ' ' . count($expenses_to_delete) . ' ' . lang('Expenses.one_or_multiple'), 'ids' => $expenses_to_delete]);
        } else {
            echo json_encode(['success' => false, 'message' => lang('Expenses.cannot_be_deleted'), 'ids' => $expenses_to_delete]);
        }
    }
}
