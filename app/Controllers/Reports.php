<?php

namespace App\Controllers;

use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Receiving;
use App\Models\Reports\Detailed_receivings;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Inventory_low;
use App\Models\Reports\Inventory_summary;
use App\Models\Reports\Paged_report;
use App\Models\Reports\Paged_sales_report;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Specific_customer;
use App\Models\Reports\Specific_discount;
use App\Models\Reports\Specific_employee;
use App\Models\Reports\Specific_supplier;
use App\Models\Reports\Summary_categories;
use App\Models\Reports\Summary_customers;
use App\Models\Reports\Summary_discounts;
use App\Models\Reports\Summary_employees;
use App\Models\Reports\Summary_expenses_categories;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_sales_taxes;
use App\Models\Reports\Summary_suppliers;
use App\Models\Reports\Summary_taxes;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use Throwable;

class Reports extends Secure_Controller
{
    private Attribute $attribute;
    private array $config;
    private Customer $customer;
    private Stock_location $stock_location;
    private Summary_sales $summary_sales;
    private Summary_sales_taxes $summary_sales_taxes;
    private Summary_categories $summary_categories;
    private Summary_expenses_categories $summary_expenses_categories;
    private Summary_customers $summary_customers;
    private Summary_items $summary_items;
    private Summary_suppliers $summary_suppliers;
    private Summary_employees $summary_employees;
    private Summary_taxes $summary_taxes;
    private Summary_discounts $summary_discounts;
    private Summary_payments $summary_payments;
    private Detailed_sales $detailed_sales;
    private Supplier $supplier;
    private Detailed_receivings $detailed_receivings;
    private Inventory_summary $inventory_summary;

    /**
     * Checks access to the opened report. Its figures are read without holding up registers, and a report over a
     * period of sales uses the sales as they were when it was opened.
     */
    public function __construct()
    {
        parent::__construct('reports');
        $this->readWithoutLocks();
        $request        = Services::request();
        $method_name    = $request->getUri()->getSegment(2);
        $report_part    = $request->getGet('part');
        $exploder       = explode('_', $method_name);
        $has_permission = true;

        $this->attribute                   = config(Attribute::class);
        $this->config                      = config(OSPOS::class)->settings;
        $this->customer                    = model(Customer::class);
        $this->stock_location              = model(Stock_location::class);
        $this->summary_sales               = model(Summary_sales::class);
        $this->summary_sales_taxes         = model(Summary_sales_taxes::class);
        $this->summary_categories          = model(Summary_categories::class);
        $this->summary_expenses_categories = model(Summary_expenses_categories::class);
        $this->summary_customers           = model(Summary_customers::class);
        $this->summary_items               = model(Summary_items::class);
        $this->summary_suppliers           = model(Summary_suppliers::class);
        $this->summary_employees           = model(Summary_employees::class);
        $this->summary_taxes               = model(Summary_taxes::class);
        $this->summary_discounts           = model(Summary_discounts::class);
        $this->summary_payments            = model(Summary_payments::class);
        $this->detailed_sales              = model(Detailed_sales::class);
        $this->supplier                    = model(Supplier::class);
        $this->detailed_receivings         = model(Detailed_receivings::class);
        $this->inventory_summary           = model(Inventory_summary::class);

        if (count($exploder) > 1) {
            preg_match('/(?:inventory)|([^_.]*)(?:_graph|_row)?$/', $method_name, $matches);
            preg_match('/^(.*?)([sy])?$/', array_pop($matches), $matches);
            $submodule_id = $matches[1] . ((count($matches) > 2) ? $matches[2] : 's');

            // Check access to report submodule
            if (! $this->employee->has_grant('reports_' . $submodule_id, $this->employee->get_logged_in_employee_info()->person_id)) {
                redirect('no_access/reports/reports_' . $submodule_id);
                $has_permission = false;
            }
        }

        $reads_sales_period = str_starts_with($method_name, 'summary_')
            || str_starts_with($method_name, 'graphical_summary_')
            || str_starts_with($method_name, 'specific_')
            || $method_name === 'detailed_sales';

        $paged_methods = ['detailed_sales', 'specific_customers', 'specific_employees', 'specific_discounts', 'specific_suppliers', 'detailed_receivings'];
        if (in_array($method_name, $paged_methods, true) && $report_part !== null && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // The Detailed Sales page itself shows no sales yet, and its rows and lines are read for chosen sales only.
        $reads_chosen_sales = in_array($method_name, $paged_methods, true);

        if ($has_permission && $reads_sales_period && ! $reads_chosen_sales && ! str_contains($method_name, 'expenses') && $request->getUri()->getTotalSegments() >= 4) {
            model(Sales_snapshot::class)->take(
                (string) $request->getUri()->getSegment(3),
                (string) $request->getUri()->getSegment(4),
            );
        }

        helper('report');
    }

    public function index(): void
    {
        $this->getIndex();
    }

    /**
     * Initial Report listing screen
     */
    public function getIndex(): void
    {
        $person_id       = $this->session->get('person_id');
        $grants          = $this->employee->get_employee_grants($this->session->get('person_id'));
        $permissions_ids = array_column($grants, 'permission_id');

        $data = [
            'person_id'      => $person_id,
            'grants'         => $grants,
            'permission_ids' => $permissions_ids,
        ];

        echo view('reports/listing', $data);
    }

    /**
     * Summary Sales Report.
     */
    public function summary_sales(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void    // TODO: Perhaps these need to be passed as an array?  Too many parameters in the signature.
    {   // TODO: Duplicated code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_sales->getData($inputs);
        $summary     = $this->summary_sales->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'sale_date' => to_date(strtotime($row['sale_date'])),
                'sales'     => to_quantity_decimals($row['sales']),
                'quantity'  => to_quantity_decimals($row['quantity_purchased']),
                'subtotal'  => to_currency($row['subtotal']),
                'tax'       => to_currency_tax($row['tax']),
                'total'     => to_currency($row['total']),
                'lbp_total' => $row['lbp_total'] === null ? '' : format_lbp($row['lbp_total']),
                'cost'      => to_currency($row['cost']),
                'profit'    => to_currency($row['profit']),
            ];
        }

        $data = [
            'title'        => lang('Reports.sales_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_sales->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Categories report.
     */
    public function summary_categories(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_categories->getData($inputs);
        $summary     = $this->summary_categories->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'category' => $row['category'],
                'quantity' => to_quantity_decimals($row['quantity_purchased']),
                'subtotal' => to_currency($row['subtotal']),
                'tax'      => to_currency_tax($row['tax']),
                'total'    => to_currency($row['total']),
                'cost'     => to_currency($row['cost']),
                'profit'   => to_currency($row['profit']),
            ];
        }

        $data = [
            'title'        => lang('Reports.categories_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_categories->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Expenses by Categories report.
     */
    public function summary_expenses_categories(string $start_date, string $end_date, string $sale_type): void
    {
        $this->clearCache();

        $inputs = ['start_date' => $start_date, 'end_date' => $end_date, 'sale_type' => $sale_type];    // TODO: Duplicated Code

        $report_data = $this->summary_expenses_categories->getData($inputs);
        $summary     = $this->summary_expenses_categories->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'category_name'    => $row['category_name'],
                'count'            => $row['count'],
                'total_amount'     => to_currency($row['total_amount']),
                'total_tax_amount' => to_currency($row['total_tax_amount']),
            ];
        }

        $data = [
            'title'        => lang('Reports.expenses_categories_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_expenses_categories->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Customers report.
     */
    public function summary_customers(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [    // TODO: Duplicated Code
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_customers->getData($inputs);
        $summary     = $this->summary_customers->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'customer_name' => $row['customer'],
                'sales'         => to_quantity_decimals($row['sales']),
                'quantity'      => to_quantity_decimals($row['quantity_purchased']),
                'subtotal'      => to_currency($row['subtotal']),
                'tax'           => to_currency_tax($row['tax']),
                'total'         => to_currency($row['total']),
                'cost'          => to_currency($row['cost']),
                'profit'        => to_currency($row['profit']),
            ];
        }

        $data = [
            'title'        => lang('Reports.customers_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_customers->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Suppliers report.
     */
    public function summary_suppliers(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_suppliers->getData($inputs);
        $summary     = $this->summary_suppliers->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'supplier_name' => html_entity_decode((string) $row['supplier'], ENT_QUOTES | ENT_HTML5),
                'quantity'      => to_quantity_decimals($row['quantity_purchased']),
                'subtotal'      => to_currency($row['subtotal']),
                'tax'           => to_currency_tax($row['tax']),
                'total'         => to_currency($row['total']),
                'cost'          => to_currency($row['cost']),
                'profit'        => to_currency($row['profit']),
            ];
        }

        $data = [
            'title'        => lang('Reports.suppliers_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_suppliers->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Items report.
     */
    public function summary_items(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_items->getData($inputs);
        $summary     = $this->summary_items->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'item_name'  => $row['name'],
                'category'   => $row['category'],
                'cost_price' => $row['cost_price'],
                'unit_price' => $row['unit_price'],
                'quantity'   => to_quantity_decimals($row['quantity_purchased']),
                'subtotal'   => to_currency($row['subtotal']),
                'tax'        => to_currency_tax($row['tax']),
                'total'      => to_currency($row['total']),
                'cost'       => to_currency($row['cost']),
                'profit'     => to_currency($row['profit']),
            ];
        }

        $data = [
            'title'        => lang('Reports.items_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_items->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Employees report, showing employee names as typed.
     */
    public function summary_employees(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_employees->getData($inputs);
        $summary     = $this->summary_employees->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'employee_name' => html_entity_decode((string) $row['employee'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'sales'         => to_quantity_decimals($row['sales']),
                'quantity'      => to_quantity_decimals($row['quantity_purchased']),
                'subtotal'      => to_currency($row['subtotal']),
                'tax'           => to_currency_tax($row['tax']),
                'total'         => to_currency($row['total']),
                'cost'          => to_currency($row['cost']),
                'profit'        => to_currency($row['profit']),
            ];
        }

        $data = [
            'title'        => lang('Reports.employees_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_employees->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Taxes report.
     */
    public function summary_taxes(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicate Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_taxes->getData($inputs);
        $summary     = $this->summary_taxes->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'tax_name'     => $row['name'],
                'tax_percent'  => $row['percent'],
                'report_count' => $row['count'],
                'subtotal'     => to_currency($row['subtotal']),
                'tax'          => to_currency_tax($row['tax']),
                'total'        => to_currency($row['total']),
            ];
        }

        $data = [
            'title'        => lang('Reports.taxes_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_taxes->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Sales Taxes report
     */
    public function summary_sales_taxes(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_sales_taxes->getData($inputs);
        $summary     = $this->summary_sales_taxes->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'reporting_authority' => $row['reporting_authority'],
                'jurisdiction_name'   => $row['jurisdiction_name'],
                'tax_category'        => format_tax_group_label($row['tax_category']),
                'tax_rate'            => $row['tax_rate'],
                'tax'                 => to_currency_tax($row['tax']),
            ];
        }

        $data = [
            'title'        => lang('Reports.sales_taxes_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_sales_taxes->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Discounts report input. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function summary_discounts_input(): void
    {
        $this->clearCache();

        $stock_locations               = $data = $this->stock_location->get_allowed_locations('sales');
        $stock_locations['all']        = lang('Reports.all');
        $data['stock_locations']       = array_reverse($stock_locations, true);
        $data['mode']                  = 'sale';
        $data['discount_type_options'] = ['0' => lang('Reports.discount_percent'), '1' => lang('Reports.discount_fixed')];
        $data['sale_type_options']     = $this->get_sale_type_options();

        echo view('reports/date_input', $data);
    }

    /**
     * Summary Discounts report
     */
    public function summary_discounts(string $start_date, string $end_date, string $sale_type, string $location_id = 'all', int $discount_type = 0): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'    => $start_date,
            'end_date'      => $end_date,
            'sale_type'     => $sale_type,
            'location_id'   => $location_id,
            'discount_type' => $discount_type,
        ];

        $report_data = $this->summary_discounts->getData($inputs);
        $summary     = $this->summary_discounts->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'total'    => to_currency($row['total']),
                'discount' => $row['discount'],
                'count'    => $row['count'],
            ];
        }

        $data = [
            'title'        => lang('Reports.discounts_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_discounts->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Summary Payments report
     */
    public function summary_payments(string $start_date, string $end_date): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];

        $report_data = $this->summary_payments->getData($inputs);
        $summary     = $this->summary_payments->getSummaryData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            if ($row['trans_group'] == '<HR>') {
                $tabular_data[] = [
                    'trans_group'    => '--',
                    'trans_type'     => '--',
                    'trans_sales'    => '--',
                    'trans_amount'   => '--',
                    'trans_payments' => '--',
                    'trans_refunded' => '--',
                    'trans_due'      => '--',
                ];
            } else {
                if (empty($row['trans_type'])) {
                    $row['trans_type'] = lang('Reports.trans_nopay_sales');
                }

                $tabular_data[] = [
                    'trans_group'    => $row['trans_group'],
                    'trans_type'     => $row['trans_type'],
                    'trans_sales'    => $row['trans_sales'],
                    'trans_amount'   => to_currency($row['trans_amount']),
                    'trans_payments' => to_currency($row['trans_payments']),
                    'trans_refunded' => to_currency($row['trans_refunded']),
                    'trans_due'      => to_currency($row['trans_due']),
                ];
            }
        }

        $data = [
            'title'        => lang('Reports.payments_summary_report'),
            'subtitle'     => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'headers'      => $this->summary_payments->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $summary,
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Input for reports that require only a date range. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function date_input(): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $stock_locations           = $data = $this->stock_location->get_allowed_locations('sales');
        $stock_locations['all']    = lang('Reports.all');
        $data['stock_locations']   = array_reverse($stock_locations, true);
        $data['mode']              = 'sale';
        $data['sale_type_options'] = $this->get_sale_type_options();

        echo view('reports/date_input', $data);
    }

    /**
     * Input for reports that require only a date range. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function date_input_only(): void
    {
        $this->clearCache();

        $data = [];
        echo view('reports/date_input', $data);
    }

    /**
     * Input for reports that require only a date range. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function date_input_sales(): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $stock_locations           = $data = $this->stock_location->get_allowed_locations('sales');
        $stock_locations['all']    = lang('Reports.all');
        $data['stock_locations']   = array_reverse($stock_locations, true);
        $data['mode']              = 'sale';
        $data['sale_type_options'] = $this->get_sale_type_options();

        echo view('reports/date_input', $data);
    }

    /**
     * Receivings date input. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function date_input_recv(): void
    {
        $stock_locations          = $data = $this->stock_location->get_allowed_locations('receivings');
        $stock_locations['all']   = lang('Reports.all');
        $data['stock_locations']  = array_reverse($stock_locations, true);
        $data['mode']             = 'receiving';
        $data['supplier_options'] = $this->supplierReportOptions();

        echo view('reports/date_input', $data);
    }

    /**
     * Graphical Expenses by Categories report. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function graphical_summary_expenses_categories(string $start_date, string $end_date, string $sale_type): void
    {
        $this->clearCache();

        $inputs = [
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'sale_type'  => $sale_type,
        ];

        $report_data = $this->summary_expenses_categories->getData($inputs);
        $summary     = $this->summary_expenses_categories->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $labels[] = $row['category_name'];
            $series[] = [
                'meta'  => $row['category_name'] . ' ' . round($row['total_amount'] / $summary['expenses_total_amount'] * 100, 2) . '%',
                'value' => $row['total_amount'],
            ];
        }

        $data = [
            'title'          => lang('Reports.expenses_categories_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary sales report
     */
    public function graphical_summary_sales(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_sales->getData($inputs);
        $summary     = $this->summary_sales->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $date     = to_date(strtotime($row['sale_date']));
            $labels[] = $date;
            $series[] = ['meta' => $date, 'value' => $row['total']];
        }

        $data = [
            'title'          => lang('Reports.sales_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/line',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'yaxis_title'    => lang('Reports.revenue'),
            'xaxis_title'    => lang('Reports.date'),
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary items report
     */
    public function graphical_summary_items(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_items->getData($inputs);
        $summary     = $this->summary_items->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $labels[] = $row['name'];
            $series[] = $row['total'];
        }

        $data = [
            'title'          => lang('Reports.items_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/hbar',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'yaxis_title'    => lang('Reports.items'),
            'xaxis_title'    => lang('Reports.revenue'),
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary customers report.
     */
    public function graphical_summary_categories(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_categories->getData($inputs);
        $summary     = $this->summary_categories->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $labels[] = $row['category'];
            $series[] = ['meta' => $row['category'] . ' ' . round($row['total'] / $summary['total'] * 100, 2) . '%', 'value' => $row['total']];
        }

        $data = [
            'title'          => lang('Reports.categories_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary suppliers report
     */
    public function graphical_summary_suppliers(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_suppliers->getData($inputs);
        $summary     = $this->summary_suppliers->getSummaryData($inputs);
        $total       = (float) ($summary['total'] ?? 0);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $supplier   = html_entity_decode((string) $row['supplier'], ENT_QUOTES | ENT_HTML5);
            $labels[]   = $supplier;
            $percentage = $total == 0.0 ? 0 : round($row['total'] / $total * 100, 2);
            $series[]   = ['meta' => $supplier . ' ' . $percentage . '%', 'value' => $row['total']];
        }

        $data = [
            'title'          => lang('Reports.suppliers_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary employees report, with employee names shown as typed in the chart labels.
     */
    public function graphical_summary_employees(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_employees->getData($inputs);
        $summary     = $this->summary_employees->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $employee = html_entity_decode((string) $row['employee'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $labels[] = $employee;
            $series[] = ['meta' => $employee . ' ' . round($row['total'] / $summary['total'] * 100, 2) . '%', 'value' => $row['total']];
        }

        $data = [
            'title'          => lang('Reports.employees_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary taxes report
     */
    public function graphical_summary_taxes(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_taxes->getData($inputs);
        $summary     = $this->summary_taxes->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            // The cash rounding row has no rate, so it is labelled by its name.
            $label    = $row['percent'] === '' ? $row['name'] : $row['percent'];
            $labels[] = $label;
            // A sale and its full return leave a total of zero, which has no shares.
            $share    = (float) $summary['total'] === 0.0 ? 0 : round($row['total'] / $summary['total'] * 100, 2);
            $series[] = ['meta' => $label . ' ' . $share . '%', 'value' => $row['total']];
        }

        $data = [
            'title'          => lang('Reports.taxes_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary sales taxes report
     */
    public function graphical_summary_sales_taxes(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_sales_taxes->getData($inputs);
        $summary     = $this->summary_sales_taxes->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $tax_category = format_tax_group_label($row['tax_category']);
            $labels[]     = empty($row['jurisdiction_name']) ? $tax_category : $row['jurisdiction_name'];
            $series[]     = ['meta' => $row['tax_rate'] . '%', 'value' => $row['tax']];
        }

        $data = [
            'title'          => lang('Reports.sales_taxes_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary customers report.
     */
    public function graphical_summary_customers(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_customers->getData($inputs);
        $summary     = $this->summary_customers->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $labels[] = $row['customer'];
            $series[] = $row['total'];
        }

        $data = [
            'title'          => lang('Reports.customers_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/hbar',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'yaxis_title'    => lang('Reports.customers'),
            'xaxis_title'    => lang('Reports.revenue'),
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary discounts report. Used in app/Config/Routes.php
     *
     * @param string $start_date  Start date of the report
     * @param string $end_date    End date of the report
     * @param string $location_id ID of the location to be reported or 'all' if none is specified
     *
     * @noinspection PhpUnused
     */
    public function graphical_summary_discounts(string $start_date, string $end_date, string $sale_type, string $location_id = 'all', int $discount_type = 0): void
    {   // TODO: Duplicated Code
        $this->clearCache();

        $inputs = [
            'start_date'    => $start_date,
            'end_date'      => $end_date,
            'sale_type'     => $sale_type,
            'location_id'   => $location_id,
            'discount_type' => $discount_type,
        ];

        $report_data = $this->summary_discounts->getData($inputs);
        $summary     = $this->summary_discounts->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            $labels[] = $row['discount'];
            $series[] = $row['count'];
        }

        $data = [
            'title'          => lang('Reports.discounts_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/bar',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'yaxis_title'    => lang('Reports.count'),
            'xaxis_title'    => lang('Reports.discount'),
            'show_currency'  => false,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Graphical summary payments report
     */
    public function graphical_summary_payments(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): void
    {
        $this->clearCache();

        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'sale_type'   => $sale_type,
            'location_id' => $location_id,
        ];

        $report_data = $this->summary_payments->getData($inputs);
        $summary     = $this->summary_payments->getSummaryData($inputs);

        $labels = [];
        $series = [];

        foreach ($report_data as $row) {
            if ($row['trans_group'] == lang('Reports.trans_payments') && ! empty($row['trans_amount'])) {
                $labels[] = $row['trans_type'];
                $series[] = ['meta' => $row['trans_type'] . ' ' . round($row['trans_amount'] / $summary['total'] * 100, 2) . '%', 'value' => $row['trans_amount']];
            }
        }

        $data = [
            'title'          => lang('Reports.payments_summary_report'),
            'subtitle'       => $this->_get_subtitle_report(['start_date' => $start_date, 'end_date' => $end_date]),
            'chart_type'     => 'reports/graphs/pie',
            'labels_1'       => $labels,
            'series_data_1'  => $series,
            'summary_data_1' => $summary,
            'show_currency'  => true,
        ];

        echo view('reports/graphical', $data);
    }

    /**
     * Gets the specific customer input view. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_customer_input(): void
    {
        $this->clearCache();

        $data                        = [];
        $data['specific_input_name'] = lang('Reports.customer');
        $customers                   = [];

        foreach ($this->customer->get_all()->getResult() as $customer) {
            if (isset($customer->company_name)) {
                $customers[$customer->person_id] = esc($customer->first_name . ' ' . $customer->last_name . '  [ ' . $customer->company_name . ' ] ');
            } else {
                $customers[$customer->person_id] = esc($customer->first_name . ' ' . $customer->last_name);
            }
        }
        $data['specific_input_data'] = $customers;
        $data['sale_type_options']   = $this->get_sale_type_options();

        $data['payment_type'] = $this->get_payment_type();
        echo view('reports/specific_customer_input', $data);
    }

    public function get_payment_type(): array
    {
        return [
            'all'      => lang('Common.none_selected_text'),
            'cash'     => lang('Sales.cash'),
            'due'      => lang('Sales.due'),
            'check'    => lang('Sales.check'),
            'credit'   => lang('Sales.credit'),
            'debit'    => lang('Sales.debit'),
            'invoices' => lang('Sales.invoice'),
        ];
    }

    /**
     * Returns the paged customer report or the requested JSON part, with employee names shown as typed. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_customers(string $start_date, string $end_date, string $customer_id, string $sale_type, string $payment_type): ResponseInterface
    {
        $this->clearCache();
        $inputs = ['start_date' => $start_date, 'end_date' => $end_date, 'customer_id' => $customer_id, 'sale_type' => $sale_type, 'payment_type' => $payment_type];
        $report = model(Specific_customer::class);
        if ($this->request->getGet('part') !== null) {
            return $this->reportPart($report, $inputs, fn (array $row, bool $withEdit = true): array => $this->formatSaleSummaryRow($row, ['id', 'type_code', 'sale_time', 'quantity', 'employee_name', 'subtotal', 'tax', 'total', 'cost', 'profit', 'payment_type', 'comment', 'edit'], $withEdit), fn (array $lines, array $rewards): array => $this->formatSaleLines($lines, $rewards));
        }

        $customer = $this->customer->get_info($customer_id);

        return $this->pagedReportPage($report, $inputs, $customer->first_name . ' ' . $customer->last_name . ' ' . lang('Reports.report'), $this->_get_subtitle_report($inputs), true, true, (bool) $this->config['customer_reward_enable']);
    }

    /**
     * Detailed employee report input form. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_employee_input(): void
    {
        $this->clearCache();

        $data                        = [];
        $data['specific_input_name'] = lang('Reports.employee');

        $employees = [];

        foreach ($this->employee->get_all()->getResult() as $employee) {
            $employees[$employee->person_id] = $employee->first_name . ' ' . $employee->last_name;
        }
        $data['specific_input_data'] = $employees;
        $data['sale_type_options']   = $this->get_sale_type_options();

        echo view('reports/specific_input', $data);
    }

    /**
     * Returns the paged employee report or the requested JSON part, with the employee name shown as typed in the title. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_employees(string $start_date, string $end_date, string $employee_id, string $sale_type): ResponseInterface
    {
        $this->clearCache();
        $inputs = ['start_date' => $start_date, 'end_date' => $end_date, 'employee_id' => $employee_id, 'sale_type' => $sale_type];
        $report = model(Specific_employee::class);
        if ($this->request->getGet('part') !== null) {
            return $this->reportPart($report, $inputs, fn (array $row, bool $withEdit = true): array => $this->formatSaleSummaryRow($row, ['id', 'type_code', 'sale_time', 'quantity', 'customer_name', 'subtotal', 'tax', 'total', 'cost', 'profit', 'payment_type', 'comment', 'edit'], $withEdit), fn (array $lines, array $rewards): array => $this->formatSaleLines($lines, $rewards));
        }

        $employee = $this->employee->get_info($employee_id);
        $title    = html_entity_decode((string) $employee->first_name, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . html_entity_decode((string) $employee->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . lang('Reports.report');

        return $this->pagedReportPage($report, $inputs, $title, $this->_get_subtitle_report($inputs), true, true, (bool) $this->config['customer_reward_enable']);
    }

    /**
     * Detailed discount report with employee names shown as typed. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_discount_input(): void
    {
        $this->clearCache();

        $data                        = [];
        $data['specific_input_name'] = lang('Reports.discount');

        $discounts = [];

        for ($i = 0; $i <= 100; $i += 10) {
            $discounts[$i] = $i . '%';
        }
        $data['specific_input_data']   = $discounts;
        $data['discount_type_options'] = ['0' => lang('Reports.discount_percent'), '1' => lang('Reports.discount_fixed')];
        $data['sale_type_options']     = $this->get_sale_type_options();

        echo view('reports/specific_input', $data);
    }

    /**
     * Returns the paged discount report or the requested JSON part. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_discounts(string $start_date, string $end_date, string $discount, string $sale_type, string $discount_type): ResponseInterface
    {
        $this->clearCache();
        $inputs = ['start_date' => $start_date, 'end_date' => $end_date, 'discount' => $discount, 'sale_type' => $sale_type, 'discount_type' => $discount_type];
        $report = model(Specific_discount::class);
        if ($this->request->getGet('part') !== null) {
            return $this->reportPart($report, $inputs, fn (array $row, bool $withEdit = true): array => $this->formatSaleSummaryRow($row, ['id', 'type_code', 'sale_time', 'quantity', 'employee_name', 'customer_name', 'subtotal', 'tax', 'total', 'cost', 'profit', 'payment_type', 'comment', 'edit'], $withEdit), fn (array $lines, array $rewards): array => $this->formatSaleLines($lines, $rewards));
        }

        return $this->pagedReportPage($report, $inputs, $discount . '% ' . lang('Reports.discount') . ' ' . lang('Reports.report'), $this->_get_subtitle_report($inputs), true, true, (bool) $this->config['customer_reward_enable']);
    }

    /**
     * Returns one Detailed Sales row for the legacy report lookup address.
     *
     * @noinspection PhpUnused
     */
    public function getGet_detailed_sales_row(string $sale_id): void
    {
        $this->clearCache();

        $inputs = ['sale_id' => $sale_id];

        $this->detailed_sales->create($inputs);

        $report_data = $this->detailed_sales->getDataBySaleId($sale_id);

        $summary_data = [
            'sale_id'       => $report_data['sale_id'],
            'sale_time'     => to_datetime(strtotime($report_data['sale_time'])),
            'quantity'      => to_quantity_decimals($report_data['items_purchased']),
            'employee_name' => html_entity_decode((string) $report_data['employee_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'customer_name' => $report_data['customer_name'],
            'subtotal'      => to_currency($report_data['subtotal']),
            'tax'           => to_currency_tax($report_data['tax']),
            'total'         => to_currency($report_data['total']),
            'lbp_total'     => $report_data['lbp_total'] === null ? '' : format_lbp($report_data['lbp_total']),
            'cost'          => to_currency($report_data['cost']),
            'profit'        => to_currency($report_data['profit']),
            'payment_type'  => $report_data['payment_type'],
            'comment'       => $report_data['comment'],
            'edit'          => anchor(
                'sales/edit/' . $report_data['sale_id'],
                '<span class="glyphicon glyphicon-edit"></span>',
                [
                    'class' => 'modal-dlg print_hide',
                    ...($report_data['sale_status'] == CANCELED ? [] : ['data-btn-delete' => lang('Common.delete')]),
                    'data-btn-submit' => lang('Common.submit'),
                    'title'           => lang('Sales.update'),
                ],
            ),
        ];

        service('response')->setContentType('application/json');
        echo json_encode([$sale_id => $summary_data]);
    }

    /**
     * Detailed Supplier report input form. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function specific_supplier_input(): void
    {
        $this->clearCache();

        $data                        = [];
        $data['specific_input_name'] = lang('Reports.supplier');

        $data['specific_input_data'] = $this->specificSupplierOptions();
        $data['sale_type_options']   = $this->get_sale_type_options();

        echo view('reports/specific_input', $data);
    }

    /**
     * Returns the paged merchant report or the requested JSON part.
     */
    public function specific_suppliers(string $start_date, string $end_date, string $supplier_id, string $sale_type): ResponseInterface
    {
        $this->clearCache();
        $inputs = [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'supplier_id' => $supplier_id,
            'sale_type'   => $sale_type,
        ];
        $report = model(Specific_supplier::class);
        if ($this->request->getGet('part') !== null) {
            return $this->reportPart($report, $inputs, fn (array $row, bool $withEdit = false): array => $this->formatMerchantSummaryRow($row));
        }

        if ($supplier_id === 'none') {
            $supplier_title = lang('Receivings.no_merchant');
        } else {
            $supplier_info  = $this->supplier->get_info(ctype_digit($supplier_id) ? (int) $supplier_id : null);
            $supplier_title = html_entity_decode($supplier_info->company_name . ' (' . $supplier_info->first_name . ' ' . $supplier_info->last_name . ')', ENT_QUOTES | ENT_HTML5);
        }
        return $this->pagedReportPage($report, $inputs, $supplier_title . ' ' . lang('Reports.report'), $this->_get_subtitle_report($inputs), false, false, false, null, null, null, null, null, null, 'key');
    }

    public function get_sale_type_options(): array
    {
        $sale_type_options             = [];
        $sale_type_options['complete'] = lang('Reports.complete');
        $sale_type_options['sales']    = lang('Reports.completed_sales');
        if ($this->config['invoice_enable']) {
            $sale_type_options['quotes'] = lang('Reports.quotes');
            if ($this->config['work_order_enable']) {
                $sale_type_options['work_orders'] = lang('Reports.work_orders');
            }
        }
        $sale_type_options['canceled'] = lang('Reports.canceled');
        $sale_type_options['returns']  = lang('Reports.returns');

        return $sale_type_options;
    }

    /**
     * Returns the Detailed Sales page or one of its JSON parts.
     */
    public function detailed_sales(string $start_date, string $end_date, string $sale_type, string $location_id = 'all'): ResponseInterface
    {
        $this->clearCache();

        $definition_names   = $this->attribute->get_definitions_by_flags(Attribute::SHOW_IN_SALES);
        $columns            = $this->detailed_sales->getDataColumns();
        $columns['details'] = array_merge($columns['details'], $definition_names);
        $inputs = ['start_date' => $start_date, 'end_date' => $end_date, 'sale_type' => $sale_type, 'location_id' => $location_id];
        if ($this->request->getGet('part') !== null) {
            return $this->reportPart(
                $this->detailed_sales,
                $inputs,
                fn (array $row, bool $withEdit = true): array => $this->formatSaleSummaryRow($row, ['id', 'type_code', 'sale_time', 'quantity', 'employee_name', 'customer_name', 'subtotal', 'tax', 'total', 'lbp_total', 'cost', 'profit', 'payment_type', 'comment', 'edit'], $withEdit),
                fn (array $lines, array $rewards): array => $this->formatSaleLines($lines, $rewards, $definition_names, true),
                lang('Reports.detailed_sales_load_failed'),
            );
        }

        return $this->pagedReportPage(
            $this->detailed_sales,
            $inputs,
            lang('Reports.detailed_sales_report'),
            $this->_get_subtitle_report($inputs),
            true,
            true,
            (bool) $this->config['customer_reward_enable'],
            $columns,
            'sales',
            lang('Reports.detailed_sales_loading'),
            lang('Reports.detailed_sales_load_failed'),
            lang('Reports.detailed_sales_lines_loading'),
            lang('Reports.detailed_sales_export_note'),
        );
    }

    /**
     * Serves one paged report JSON part from the existing report address.
     */
    private function reportPart(Paged_report $report, array $inputs, callable $rowFormatter, ?callable $lineFormatter = null, ?string $failedText = null): ResponseInterface
    {
        if (strtoupper($this->request->getMethod()) !== 'GET') {
            return $this->pagedReportJson(['error' => 'Method not allowed.'], 405);
        }

        $part = $this->request->getGet('part');
        if (! is_string($part) || ! in_array($part, ['ids', 'rows', 'values', 'search', 'totals', 'lines'], true)) {
            return $this->pagedReportJson(['error' => 'Invalid report part.'], 400);
        }
        if ($part === 'lines' && $lineFormatter === null) {
            return $this->pagedReportJson(['error' => 'This report has no item details.'], 400);
        }

        $last = null;
        if (in_array($part, ['ids', 'values', 'search', 'totals'], true) && $this->request->getGet('last') !== null) {
            $last = $this->parseWholeNumber($this->request->getGet('last'));
            if ($last === null) {
                return $this->pagedReportJson(['error' => 'Invalid last row id.'], 400);
            }
            $inputs[$report instanceof Detailed_receivings ? 'last_receiving_id' : 'last_sale_id'] = $last;
        }

        try {
            if ($part === 'rows') {
                $requested = $this->request->getGet('ids');
                $keys      = is_string($requested) ? $report->validateKeys($requested) : null;
                if ($keys === null) {
                    return $this->pagedReportJson(['error' => 'Invalid row ids.'], 400);
                }
                if ($keys === []) {
                    return $this->pagedReportJson(['rows' => [], 'changed' => false]);
                }

                if ($report instanceof Detailed_receivings) {
                    $rowInputs = [
                        'receiving_ids'  => array_map('intval', $keys),
                        'receiving_type' => $inputs['receiving_type'],
                        'location_id'    => $inputs['location_id'],
                        'supplier_id'    => 'all',
                        'definition_ids' => [],
                    ];
                } else {
                    $saleIds  = array_map(static fn (int|string $key): int => (int) explode('_', (string) $key, 2)[0], $keys);
                    $rowInputs = array_merge($inputs, ['sale_ids' => $saleIds, 'sale_type' => 'all', 'include_sale_filters' => false]);
                    model(Sales_snapshot::class)->takeSales($saleIds);
                }
                $report->create($rowInputs);
                $rowsByKey = [];
                foreach ($report->eachSummaryRow($rowInputs) as $row) {
                    $rowsByKey[(string) $report->rowKey($row)] = $rowFormatter($row, true);
                }

                $rows    = [];
                $changed = false;
                foreach ($keys as $key) {
                    $key = (string) $key;
                    if (! isset($rowsByKey[$key])) {
                        $changed = true;
                        continue;
                    }
                    $rows[] = $rowsByKey[$key];
                }

                return $this->pagedReportJson(['rows' => $rows, 'changed' => $changed]);
            }

            if ($part === 'lines') {
                $requestedKey = $this->request->getGet('row_id');
                if (! is_string($requestedKey)) {
                    $requestedKey = $this->request->getGet('sale_id');
                }
                $keys = is_string($requestedKey) ? $report->validateKeys($requestedKey) : null;
                if ($keys === null || count($keys) !== 1) {
                    return $this->pagedReportJson(['error' => 'Invalid row id.'], 400);
                }
                $rowId = (int) explode('_', (string) $keys[0], 2)[0];

                if ($report instanceof Detailed_receivings) {
                    $lineInputs = ['receiving_ids' => [$rowId], 'receiving_type' => 'all', 'location_id' => 'all', 'supplier_id' => 'all', 'definition_ids' => []];
                    $report->create($lineInputs);
                    $exists = $report->getSummaryRows($lineInputs) !== [];
                    if (! $exists) {
                        return $this->pagedReportJson(['details' => [], 'rewards' => [], 'changed' => true]);
                    }
                    $definitions = $this->attribute->get_definitions_by_flags(Attribute::SHOW_IN_RECEIVINGS);
                    $lines       = $report->getReceivingLines($rowId, array_keys($definitions));
                    $formatted   = $lineFormatter($lines, []);
                } else {
                    model(Sales_snapshot::class)->takeSales([$rowId]);
                    $lineInputs = array_merge($inputs, ['sale_ids' => [$rowId], 'sale_type' => 'all', 'location_id' => 'all', 'include_sale_filters' => false]);
                    $report->create($lineInputs);
                    if ($report->getSummaryRows($lineInputs) === []) {
                        return $this->pagedReportJson(['details' => [], 'rewards' => [], 'changed' => true]);
                    }
                    if ($report instanceof Detailed_sales) {
                        $definitions = $this->attribute->get_definitions_by_flags(Attribute::SHOW_IN_SALES);
                        $lines       = $report->getSaleLines($rowId, array_keys($definitions));
                        $formatted   = $lineFormatter($lines, $report->getSaleRewards($rowId));
                    } else {
                        $lines     = $report instanceof Paged_sales_report ? $report->getUngroupedSaleLines($rowId) : [];
                        $formatted = $lineFormatter($lines, $report instanceof Paged_sales_report ? $report->getSaleRewards($rowId) : []);
                    }
                }

                return $this->pagedReportJson([
                    'details' => esc($formatted['details'] ?? []),
                    'rewards' => esc($formatted['rewards'] ?? []),
                ]);
            }

            if ($part === 'ids') {
                return $this->pagedReportJson(['ids' => $report->getKeys($inputs)]);
            }

            $field = null;
            if ($part === 'values') {
                $field = $this->request->getGet('field');
                if (! is_string($field) || ! $report->isSortableSummaryField($field)) {
                    return $this->pagedReportJson(['error' => 'Invalid sort field.'], 400);
                }
            }

            if ($report instanceof Paged_sales_report) {
                model(Sales_snapshot::class)->take(
                    (string) $inputs['start_date'],
                    (string) $inputs['end_date'],
                    null,
                    $report->getSnapshotCondition($inputs),
                );
            }
            $report->create($inputs);

            if ($part === 'totals') {
                return $this->pagedReportJson(['html' => $this->formatReportTotals($report->getSummaryData($inputs))] + $report->getRowCheck($inputs));
            }

            $search = $this->request->getGet('search');
            $search = is_string($search) ? $search : '';
            $ids    = [];
            $values = [];
            foreach ($report->eachSummaryRow($inputs) as $summaryRow) {
                $row = $rowFormatter($summaryRow, false);
                $key = (string) $report->rowKey($summaryRow);
                if ($part === 'values') {
                    $values[$key] = $row[$field];
                } elseif ($report->matchesSearch($row, $search)) {
                    $ids[] = $report->rowKey($summaryRow);
                }
            }

            return $this->pagedReportJson($part === 'values' ? ['values' => (object) $values] : ['ids' => $ids]);
        } catch (Throwable $exception) {
            log_message('error', 'Paged report part failed: ' . $exception->getMessage());

            return $this->pagedReportJson(['error' => $failedText ?? lang('Reports.detailed_sales_load_failed')], 500);
        }
    }

    /**
     * Renders a paged detailed report with its own columns, loading texts, and row key field.
     */
    private function pagedReportPage(
        Paged_report $report,
        array $inputs,
        string $title,
        string $subtitle,
        bool $detailView,
        bool $hasEdit,
        bool $showRewards,
        ?array $headers = null,
        ?string $editable = 'sales',
        ?string $loadingText = null,
        ?string $failedText = null,
        ?string $linesLoadingText = null,
        ?string $exportNote = null,
        string $rowKeyField = 'id',
    ): ResponseInterface {
        $headers ??= $report->getDataColumns();
        if (! isset($headers['summary'])) {
            $headers = ['summary' => $headers, 'details' => []];
        }
        $isReceiving = $report instanceof Detailed_receivings;
        $data = [
            'title'                  => $title,
            'subtitle'               => $subtitle,
            'headers'                => $headers,
            'detailView'             => $detailView,
            'hasEdit'                => $hasEdit,
            'showRewards'            => $showRewards,
            'editable'               => $editable,
            'rowKeyField'            => $rowKeyField,
            'loadingText'            => $loadingText ?? ($isReceiving ? lang('Reports.detailed_receivings_loading') : lang('Reports.detailed_sales_loading')),
            'failedText'             => $failedText ?? ($isReceiving ? lang('Reports.detailed_receivings_load_failed') : lang('Reports.detailed_sales_load_failed')),
            'linesLoadingText'       => $linesLoadingText ?? ($isReceiving ? lang('Reports.detailed_receivings_lines_loading') : lang('Reports.detailed_sales_lines_loading')),
            'exportNote'             => $exportNote ?? lang('Reports.report_export_note'),
            'exportingText'          => lang('Reports.detailed_sales_exporting'),
            'exportCountText'        => lang('Reports.detailed_sales_export_count'),
            'totalsLoadingText'      => lang('Reports.detailed_sales_totals_loading'),
            'retryText'              => lang('Receivings.try_again'),
            'customerRewardEnable'   => (bool) $this->config['customer_reward_enable'],
        ];

        return $this->response->setBody(view('reports/paged_details', $data));
    }

    /**
     * Formats shared sales summary values, preserving the requested report's exact visible columns.
     *
     * @return array<string, int|string>
     */
    private function formatSaleSummaryRow(array $row, array $fields, bool $withEdit = true): array
    {
        $values = [
            'id'            => (int) $row['sale_id'],
            'type_code'     => $row['type_code'],
            'sale_time'     => to_datetime(strtotime($row['sale_time'])),
            'quantity'      => to_quantity_decimals($row['items_purchased']),
            'employee_name' => html_entity_decode((string) ($row['employee_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'customer_name' => $row['customer_name'] ?? '',
            'subtotal'      => to_currency($row['subtotal']),
            'tax'           => to_currency_tax($row['tax']),
            'total'         => to_currency($row['total']),
            'lbp_total'     => ($row['lbp_total'] ?? null) === null ? '' : format_lbp($row['lbp_total']),
            'cost'          => to_currency($row['cost']),
            'profit'        => to_currency($row['profit']),
            'payment_type'  => $row['payment_type'] ?? '',
            'comment'       => $row['comment'] ?? '',
            'edit'          => '',
        ];
        if ($withEdit && in_array('edit', $fields, true)) {
            $values['edit'] = anchor(
                'sales/edit/' . $row['sale_id'],
                '<span class="glyphicon glyphicon-edit"></span>',
                [
                    'class' => 'modal-dlg print_hide',
                    ...($row['sale_status'] == CANCELED ? [] : ['data-btn-delete' => lang('Common.delete')]),
                    'data-btn-submit' => lang('Common.submit'),
                    'title'           => lang('Sales.update'),
                ],
            );
        }

        $formatted = [];
        foreach ($fields as $field) {
            $formatted[$field] = $values[$field];
        }

        return $formatted;
    }

    /**
     * Formats one merchant sale-item summary row and gives it an opaque pair key.
     *
     * @return array<string, int|string>
     */
    private function formatMerchantSummaryRow(array $row): array
    {
        return [
            'key'         => (int) $row['sale_id'] . '_' . (int) $row['item_id'],
            'id'          => (int) $row['sale_id'],
            'type_code'   => $row['type_code'],
            'sale_time'   => to_datetime(strtotime($row['sale_time'])),
            'name'        => $row['name'],
            'category'    => $row['category'],
            'item_number' => $row['item_number'],
            'quantity'    => to_quantity_decimals($row['items_purchased']),
            'subtotal'    => to_currency($row['subtotal']),
            'tax'         => to_currency_tax($row['tax']),
            'total'       => to_currency($row['total']),
            'cost'        => to_currency($row['cost']),
            'profit'      => to_currency($row['profit']),
            'discount'    => ($row['discount_type'] == PERCENT) ? $row['discount'] . '%' : to_currency($row['discount']),
        ];
    }

    /**
     * Formats one receiving summary row, including its saved pound total and optional receipt link.
     *
     * @return array<string, int|string>
     */
    private function formatReceivingSummaryRow(array $row, bool $canViewReceipt): array
    {
        $formatted = [
            'id'             => (string) $row['receiving_id'],
            'receiving_time' => to_datetime(strtotime($row['receiving_time'])),
            'quantity'       => to_quantity_decimals($row['items_purchased']),
            'employee_name'  => html_entity_decode((string) $row['employee_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'supplier_name'  => html_entity_decode((string) ($row['supplier_name'] ?? ''), ENT_QUOTES | ENT_HTML5),
            'currency'       => $row['currency'] ?? '',
            'total'          => to_currency($row['total']),
            'vat'            => to_currency($row['vat'] ?? '0'),
            'lbp_total'      => $row['lbp_total'] === null ? '' : format_lbp($row['lbp_total']),
            'payment_type'   => $row['payment_type'],
            'reference'      => $row['reference'],
            'comment'        => $row['comment'],
        ];
        if ($canViewReceipt) {
            $formatted['receipt'] = $this->receivingReceiptButton((string) $row['receiving_id']);
        }
        $formatted['edit'] = anchor(
            'receivings/edit/' . $row['receiving_id'],
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg print_hide',
                'data-btn-delete' => lang('Common.delete'),
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang('Receivings.update'),
            ],
        );

        return $formatted;
    }

    /**
     * Formats sale detail rows and reward rows for an expandable report row.
     *
     * @return array{details: list<array<int, mixed>>, rewards: list<array<int, mixed>>}
     */
    private function formatSaleLines(array $lines, array $rewards, array $definitionNames = [], bool $showLocations = false): array
    {
        $details = [];
        foreach ($lines as $row) {
            $quantity = $row['display_quantity'] ?? to_quantity_decimals($row['quantity_purchased']);
            if ($showLocations && $this->stock_location->multiple_locations()) {
                $quantity .= ' [' . $this->stock_location->get_location_name($row['item_location']) . ']';
            }
            $details[] = array_merge([
                $row['name'],
                $row['category'],
                $row['item_number'],
                $row['description'],
                $quantity,
                to_currency($row['subtotal']),
                to_currency_tax($row['tax']),
                to_currency($row['total']),
                to_currency($row['cost']),
                to_currency($row['profit']),
                ($row['discount_type'] == PERCENT) ? $row['discount'] . '%' : to_currency($row['discount']),
            ], $definitionNames === [] ? [] : expand_attribute_values($definitionNames, $row));
        }

        return [
            'details' => $details,
            'rewards' => array_map(static fn (array $row): array => [$row['used'], $row['earned']], $rewards),
        ];
    }

    /**
     * Formats one receiving's grouped item lines with pack, location, free quantity, and attributes.
     *
     * @return array{details: list<array<int, mixed>>, rewards: list<array<int, mixed>>}
     */
    private function formatReceivingLines(array $lines, array $definitionNames): array
    {
        $details = [];
        foreach ($lines as $row) {
            $quantity = $row['receiving_quantity'] > 1
                ? to_quantity_decimals($row['quantity_purchased']) . ' x ' . to_quantity_decimals($row['receiving_quantity'])
                : to_quantity_decimals($row['quantity_purchased']);
            if ($this->stock_location->multiple_locations()) {
                $quantity .= ' [' . $this->stock_location->get_location_name($row['item_location']) . ']';
            }
            $details[] = array_merge([
                $row['item_number'],
                $row['name'],
                $row['category'],
                $quantity,
                to_quantity_decimals((string) abs((float) ($row['free_quantity'] ?? 0))),
                to_currency($row['total']),
                to_currency($row['vat_amount'] ?? '0'),
                ($row['discount_type'] == PERCENT) ? $row['discount'] . '%' : to_currency($row['discount']),
            ], expand_attribute_values($definitionNames, $row));
        }

        return ['details' => $details, 'rewards' => []];
    }

    /**
     * Builds the same totals HTML and display order used by the paged report footers.
     */
    private function formatReportTotals(array $summary): string
    {
        $html = '';
        foreach ($summary as $name => $value) {
            if ($name == 'lbp_total') {
                $html .= '<div class="summary_row">' . lang("Reports.{$name}") . ': <span dir="ltr">' . ($value === null ? '' : esc(format_lbp($value))) . '</span></div>';
            } else {
                $html .= '<div class="summary_row">' . lang("Reports.{$name}") . ': ' . to_currency($value) . '</div>';
            }
        }

        return $html;
    }

    /**
     * Parses a nonnegative whole-number query value, rejecting values outside the platform integer range.
     */
    private function parseWholeNumber(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^\\d+$/D', $value) !== 1) {
            return null;
        }
        $trimmed = ltrim($value, '0');
        $trimmed = $trimmed === '' ? '0' : $trimmed;
        $max     = (string) PHP_INT_MAX;
        if (strlen($trimmed) > strlen($max) || (strlen($trimmed) === strlen($max) && strcmp($trimmed, $max) > 0)) {
            return null;
        }

        return (int) $trimmed;
    }

    /**
     * Returns a JSON response with no browser or intermediary cache.
     */
    private function pagedReportJson(array $data, int $status = 200): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')->setJSON($data);
    }

    /**
     * Returns one receiving's current summary row for the legacy lookup address.
     */
    public function getGet_detailed_receivings_row(string $receiving_id): void
    {
        if (! model(Receiving::class)->can_open_saved((int) $receiving_id)) {
            echo json_encode(['success' => false, 'message' => lang('Receivings.location_not_allowed')]);

            return;
        }

        $inputs = ['receiving_id' => $receiving_id];

        $this->detailed_receivings->create($inputs);

        $report_data      = $this->detailed_receivings->getDataByReceivingId($receiving_id);
        $can_view_receipt = $this->employee->has_module_grant('receivings', (int) session('person_id'));

        $summary_data = [
            'receiving_id'   => $report_data['receiving_id'],
            'receiving_time' => to_datetime(strtotime($report_data['receiving_time'])),
            'quantity'       => to_quantity_decimals($report_data['items_purchased']),
            'employee_name'  => html_entity_decode((string) $report_data['employee_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'supplier_name'  => html_entity_decode((string) ($report_data['supplier_name'] ?? ''), ENT_QUOTES | ENT_HTML5),
            'currency'       => $report_data['currency'] ?? '',
            'total'          => to_currency($report_data['total']),
            'vat'            => to_currency($report_data['vat'] ?? '0'),
            'lbp_total'      => $report_data['lbp_total'] === null ? '' : format_lbp($report_data['lbp_total']),
            'payment_type'   => $report_data['payment_type'],
            'reference'      => $report_data['reference'],
            'comment'        => $report_data['comment'],
        ];

        if ($can_view_receipt) {
            $summary_data['receipt'] = $this->receivingReceiptButton($report_data['receiving_id']);
        }

        $summary_data['edit'] = anchor(
            'receivings/edit/' . $report_data['receiving_id'],
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg print_hide',
                'data-btn-submit' => lang('Common.submit'),
                'data-btn-delete' => lang('Common.delete'),
                'title'           => lang('Receivings.update'),
            ],
        );

        service('response')->setContentType('application/json');
        echo json_encode([$receiving_id => $summary_data]);
    }

    /**
     * Returns the paged receiving report or the requested JSON part, with receipt links when permitted.
     */
    public function detailed_receivings(string $start_date, string $end_date, string $receiving_type, string $location_id = 'all', string $supplier_id = 'all'): ResponseInterface
    {
        $this->clearCache();

        $supplier_id      = preg_match('/^[0-9]+$/D', $supplier_id) && (int) $supplier_id > 0 ? (string) (int) $supplier_id : 'all';
        $definition_names = $this->attribute->get_definitions_by_flags(Attribute::SHOW_IN_RECEIVINGS);
        $inputs = ['start_date' => $start_date, 'end_date' => $end_date, 'receiving_type' => $receiving_type, 'location_id' => $location_id, 'supplier_id' => $supplier_id, 'definition_ids' => array_keys($definition_names)];
        if ($this->request->getGet('order') === 'newest') {
            $inputs['order'] = 'newest';
        }

        $columns            = $this->detailed_receivings->getDataColumns();
        $columns['details'] = array_merge($columns['details'], $definition_names);
        $can_view_receipt = $this->employee->has_module_grant('receivings', (int) session('person_id'));
        if ($can_view_receipt) {
            // Next to the number, because a wide table hides its last columns on a small screen.
            array_splice($columns['summary'], 1, 0, [['receipt' => '', 'sortable' => false, 'escape' => false, 'forceHide' => true]]);
        }
        if ($this->request->getGet('part') !== null) {
            return $this->reportPart(
                $this->detailed_receivings,
                $inputs,
                fn (array $row): array => $this->formatReceivingSummaryRow($row, $can_view_receipt),
                fn (array $lines, array $rewards): array => $this->formatReceivingLines($lines, $definition_names),
                lang('Reports.detailed_receivings_load_failed'),
            );
        }

        $subtitle = $this->_get_subtitle_report($inputs)
            . ($supplier_id === 'all'
                ? ''
                : ' · ' . lang('Reports.supplier') . ': ' . html_entity_decode((string) ($this->supplier->get_info((int) $supplier_id)->company_name ?? ''), ENT_QUOTES | ENT_HTML5));

        return $this->pagedReportPage(
            $this->detailed_receivings,
            $inputs,
            lang('Reports.detailed_receivings_report'),
            $subtitle,
            true,
            true,
            false,
            $columns,
            'receivings',
            lang('Reports.detailed_receivings_loading'),
            lang('Reports.detailed_receivings_load_failed'),
            lang('Reports.detailed_receivings_lines_loading'),
            lang('Reports.report_export_note'),
        );
    }

    /**
     * Returns the small print-hidden link to a receiving's receipt page.
     */
    private function receivingReceiptButton(string $receiving_id): string
    {
        return anchor(
            "receivings/receipt/{$receiving_id}",
            esc(lang('Reports.receipt')),
            ['class' => 'btn btn-default btn-xs print_hide', 'title' => lang('Sales.show_receipt')],
        );
    }

    public function inventory_low(): void
    {
        $this->clearCache();

        $inputs = [];

        $inventory_low = model(Inventory_low::class);

        $report_data = $inventory_low->getData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'item_name'     => $row['name'],
                'item_number'   => $row['item_number'],
                'quantity'      => to_quantity_decimals($row['quantity']),
                'reorder_level' => to_quantity_decimals($row['reorder_level']),
                'location_name' => $row['location_name'],
            ];
        }

        $data = [
            'title'        => lang('Reports.inventory_low_report'),
            'subtitle'     => '',
            'headers'      => $inventory_low->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $inventory_low->getSummaryData($inputs),
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Gets the inventory summary input view. Used in app/Config/Routes.php
     *
     * @noinspection PhpUnused
     */
    public function inventory_summary_input(): void
    {
        $this->clearCache();

        $data               = [];
        $data['item_count'] = $this->inventory_summary->getItemCountDropdownArray();

        $stock_locations         = $this->stock_location->get_allowed_locations();
        $stock_locations['all']  = lang('Reports.all');
        $data['stock_locations'] = array_reverse($stock_locations, true);

        echo view('reports/inventory_summary_input', $data);
    }

    public function inventory_summary(string $location_id = 'all', string $item_count = 'all'): void
    {
        $this->clearCache();

        $inputs = ['location_id' => $location_id, 'item_count' => $item_count];

        $report_data = $this->inventory_summary->getData($inputs);

        $tabular_data = [];

        foreach ($report_data as $row) {
            $tabular_data[] = [
                'item_name'         => $row['name'],
                'item_number'       => $row['item_number'],
                'category'          => $row['category'],
                'quantity'          => to_quantity_decimals($row['quantity']),
                'low_sell_quantity' => to_quantity_decimals($row['low_sell_quantity']),
                'reorder_level'     => to_quantity_decimals($row['reorder_level']),
                'location_name'     => $row['location_name'],
                'cost_price'        => to_currency($row['cost_price']),
                'unit_price'        => to_currency($row['unit_price']),
                'subtotal'          => to_currency($row['sub_total_value']),
            ];
        }

        $data = [
            'title'        => lang('Reports.inventory_summary_report'),
            'subtitle'     => '',
            'headers'      => $this->inventory_summary->getDataColumns(),
            'data'         => $tabular_data,
            'summary_data' => $this->inventory_summary->getSummaryData($report_data),
        ];

        echo view('reports/tabular', $data);
    }

    /**
     * Returns subtitle for the reports
     */
    private function _get_subtitle_report(array $inputs): string    // TODO: Hungarian Notation
    {
        $subtitle = '';

        if (empty($this->config['date_or_time_format'])) {
            $subtitle .= date($this->config['dateformat'], strtotime($inputs['start_date'])) . ' - ' . date($this->config['dateformat'], strtotime($inputs['end_date']));
        } else {
            $subtitle .= date($this->config['dateformat'] . ' ' . $this->config['timeformat'], strtotime(rawurldecode($inputs['start_date']))) . ' - ' . date($this->config['dateformat'] . ' ' . $this->config['timeformat'], strtotime(rawurldecode($inputs['end_date'])));
        }

        return $subtitle;
    }

    /**
     * Returns all merchants for the receiving report filter, marking deleted rows.
     */
    private function supplierReportOptions(): array
    {
        $options = ['all' => esc(lang('Reports.all_merchants'))];

        foreach ($this->supplier->get_all_merchants(true)->getResult() as $supplier) {
            $name = html_entity_decode((string) $supplier->company_name, ENT_QUOTES | ENT_HTML5);
            if ((int) $supplier->deleted !== 0) {
                $name .= ' (' . lang('Reports.deleted') . ')';
            }
            $options[(int) $supplier->person_id] = esc($name);
        }

        return $options;
    }

    /**
     * Returns all merchants for the detailed supplier report, with no merchant first.
     */
    private function specificSupplierOptions(): array
    {
        $options = ['none' => esc(lang('Receivings.no_merchant'))];

        foreach ($this->supplier->get_all_merchants(true)->getResult() as $supplier) {
            $name = html_entity_decode($supplier->company_name . ' (' . $supplier->first_name . ' ' . $supplier->last_name . ')', ENT_QUOTES | ENT_HTML5);
            if ((int) $supplier->deleted !== 0) {
                $name .= ' (' . lang('Reports.deleted') . ')';
            }
            $options[(int) $supplier->person_id] = esc($name);
        }

        return $options;
    }

    private function clearCache(): void
    {
        // Make sure the report is not cached by the browser
        $this->response->setHeader('Pragma', 'no-cache')
            ->appendHeader('Last-Modified', gmdate('D, d M Y H:i:s') . ' GMT')
            ->appendHeader('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->appendHeader('Cache-Control', 'post-check=0, pre-check=0');
    }
}
