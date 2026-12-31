<?php

namespace App\Models;

use App\Libraries\Return_settlement;
use App\Libraries\Sale_lib;
use App\Libraries\Sale_line;
use App\Libraries\Tax_lib;
use App\Libraries\Till_layout;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use ReflectionException;
use Throwable;

/**
 * Sale class
 */
class Sale extends Model
{
    public const HELD_SALE_ENDED       = -2;
    public const HELD_SALE_CHANGED     = -3;
    public const RETURN_LINK_INVALID   = -4;
    public const RETURN_AMOUNT_CHANGED = -5;

    private ?int $delete_blocked_sale_id = null;
    protected $table                     = 'sales';
    protected $primaryKey                = 'sale_id';
    protected $useAutoIncrement          = true;
    protected $useSoftDeletes            = false;
    protected $allowedFields             = [
        'sale_time',
        'customer_id',
        'employee_id',
        'comment',
        'quote_number',
        'sale_status',
        'invoice_number',
        'dinner_table_id',
        'work_order_number',
        'sale_type',
        'lbp_total',
        'lbp_exchange_rate',
    ];

    public function __construct()
    {
        parent::__construct();
        helper('text');
    }

    /**
     * Gets sale information, including its status and type.
     */
    public function get_info(int $sale_id): ResultInterface
    {
        $this->create_temp_table(['sale_id' => $sale_id]);

        $decimals        = totals_decimals();
        $sales_tax       = 'IFNULL(SUM(sales_items_taxes.sales_tax), 0)';
        $cash_adjustment = 'IFNULL(MAX(payments.sale_cash_adjustment), 0)';
        $sale_goods      = Sale_line::sql_goods_expression('sales_items', $decimals);

        $sale_total = "ROUND({$sale_goods}, {$decimals}) + {$sales_tax} + {$cash_adjustment}";

        $sql = 'sales.sale_id AS sale_id,
                MAX(DATE(sales.sale_time)) AS sale_date,
                MAX(sales.sale_time) AS sale_time,
                MAX(sales.comment) AS comment,
                MAX(sales.sale_status) AS sale_status,
                MAX(sales.sale_type) AS sale_type,
                MAX(sales.invoice_number) AS invoice_number,
                MAX(sales.quote_number) AS quote_number,
                MAX(sales.employee_id) AS employee_id,
                MAX(sales.customer_id) AS customer_id,
                MAX(CONCAT(customer_p.first_name, " ", customer_p.last_name)) AS customer_name,
                MAX(CONCAT(employee_p.first_name, " ", employee_p.last_name)) AS employee_name,
                MAX(customer_p.first_name) AS first_name,
                MAX(customer_p.last_name) AS last_name,
                MAX(customer_p.email) AS email,
                MAX(customer_p.comments) AS comments,
                MAX(IFnull(payments.sale_cash_adjustment, 0)) AS cash_adjustment,
                MAX(IFnull(payments.sale_cash_refund, 0)) AS cash_refund,
                ' . "
                {$sale_total} AS amount_due,
                MAX(IFnull(payments.sale_payment_amount, 0)) AS amount_tendered,
                (MAX(payments.sale_payment_amount)) - ({$sale_total}) AS change_due,
                " . '
                MAX(sales.lbp_total) AS lbp_total,
                MAX(sales.lbp_exchange_rate) AS lbp_exchange_rate,
                MAX(payments.payment_type) AS payment_type';

        $builder = $this->db->table('sales_items AS sales_items');
        $builder->select($sql);

        $builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
        $builder->join('people AS customer_p', 'sales.customer_id = customer_p.person_id', 'LEFT');
        $builder->join('people AS employee_p', 'sales.employee_id = employee_p.person_id', 'LEFT');
        $builder->join('customers AS customer', 'sales.customer_id = customer.person_id', 'LEFT');
        $builder->join('sales_payments_temp AS payments', 'sales.sale_id = payments.sale_id', 'LEFT OUTER');
        $builder->join(
            'sales_items_taxes_temp AS sales_items_taxes',
            'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line',
            'LEFT OUTER',
        );

        $builder->where('sales.sale_id', $sale_id);

        $builder->groupBy('sales.sale_id');
        $builder->orderBy('sales.sale_time', 'asc');

        return $builder->get();
    }

    /**
     * Get number of rows for the takings (sales/manage) view
     */
    public function get_found_rows(string $search, array $filters): int
    {
        return $this->search($search, $filters, 0, 0, 'sales.sale_time', 'desc', true);
    }

    /**
     * Get the sales data for the takings (sales/manage) view
     */
    public function search(string $search, array $filters, ?int $rows = 0, ?int $limit_from = 0, ?string $sort = 'sales.sale_time', ?string $order = 'desc', ?bool $count_only = false)
    {
        // Set default values
        if ($rows == null) {
            $rows = 0;
        }
        if ($limit_from == null) {
            $limit_from = 0;
        }
        if ($sort == null) {
            $sort = 'sales.sale_time';
        }
        if ($order == null) {
            $order = 'desc';
        }
        if ($count_only == null) {
            $count_only = false;
        }

        $config    = config(OSPOS::class)->settings;
        $db_prefix = $this->db->getPrefix();
        $decimals  = totals_decimals();

        // Only non-suspended records
        $where = 'sales.sale_status = 0 AND ';
        $where .= empty($config['date_or_time_format'])
            ? 'DATE(' . $db_prefix . 'sales.sale_time) BETWEEN ' . $this->db->escape($filters['start_date']) . ' AND ' . $this->db->escape($filters['end_date'])
            : 'sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($filters['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($filters['end_date']));

        $this->create_temp_table_sales_payments_data($where);

        $sale_goods = Sale_line::sql_goods_expression('sales_items', $decimals);

        $sale_cost = 'SUM(`sales_items`.`item_cost_price` * `sales_items`.`quantity_purchased`)';

        $tax             = 'IFNULL(SUM(`sales_items_taxes`.`tax`), 0)';
        $sales_tax       = 'IFNULL(SUM(`sales_items_taxes`.`sales_tax`), 0)';
        $internal_tax    = 'IFNULL(SUM(`sales_items_taxes`.`internal_tax`), 0)';
        $cash_adjustment = 'IFNULL(MAX(`payments`.`sale_cash_adjustment`), 0)';

        $sale_subtotal = "ROUND({$sale_goods}, {$decimals}) - {$internal_tax}";
        $sale_total    = "ROUND({$sale_goods}, {$decimals}) + {$sales_tax} + {$cash_adjustment}";

        $this->create_temp_table_sales_items_taxes_data($where);

        $builder = $this->db->table('sales_items AS sales_items');

        // get_found_rows case
        if ($count_only) {
            $builder->select('COUNT(DISTINCT `' . $db_prefix . 'sales`.`sale_id`) AS count');
        } else {
            $builder->select([
                '`' . $db_prefix . 'sales`.`sale_id` AS sale_id',
                'MAX(DATE(`' . $db_prefix . 'sales`.`sale_time`)) AS sale_date',
                'MAX(`' . $db_prefix . 'sales`.`sale_time`) AS sale_time',
                'MAX(`' . $db_prefix . 'sales`.`invoice_number`) AS invoice_number',
                'MAX(`' . $db_prefix . 'sales`.`quote_number`) AS quote_number',
                'SUM(`sales_items`.`quantity_purchased`) AS items_purchased',
                'MAX(CONCAT(`customer_p`.`first_name`, " ", `customer_p`.`last_name`)) AS customer_name',
                'MAX(CONCAT(`employee_p`.`first_name`, " ", `employee_p`.`last_name`)) AS employee_name',
                'MAX(`customer`.`company_name`) AS company_name',
                $sale_subtotal . ' AS subtotal',
                $tax . ' AS tax',
                $sale_total . ' AS total',
                $sale_cost . ' AS cost',
                '(' . $sale_total . ' - ' . $sale_cost . ') AS profit',
                $sale_total . ' AS amount_due',
                'MAX(`payments`.`sale_payment_amount`) AS amount_tendered',
                '(MAX(`payments`.`sale_payment_amount`)) - (' . $sale_total . ') AS change_due',
                'MAX(`payments`.`payment_type`) AS payment_type',
            ], false);
        }

        $builder->join('sales', '`sales_items`.`sale_id` = `' . $db_prefix . 'sales`.`sale_id`', 'inner');
        $builder->join('people AS customer_p', '`' . $db_prefix . 'sales`.`customer_id` = `customer_p`.`person_id`', 'LEFT');
        $builder->join('people AS employee_p', '`' . $db_prefix . 'sales`.`employee_id` = `employee_p`.`person_id`', 'LEFT');
        $builder->join('customers AS customer', '`' . $db_prefix . 'sales`.`customer_id` = `customer`.`person_id`', 'LEFT');
        $builder->join('sales_payments_temp AS payments', '`' . $db_prefix . 'sales`.`sale_id` = `payments`.`sale_id`', 'LEFT OUTER');
        $builder->join(
            'sales_items_taxes_temp AS sales_items_taxes',
            'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line',
            'LEFT OUTER',
        );

        $builder->where($where);

        $this->add_filters_to_query($search, $filters, $builder);

        // get_found_rows
        if ($count_only) {
            return $builder->get()->getRow()->count;
        }

        $builder->groupBy('sales.sale_id');

        // Order by sale time by default
        $builder->orderBy($sort, $order);

        if ($rows > 0) {
            $builder->limit($rows, $limit_from);
        }

        return $builder->get();
    }

    /**
     * Get the payment summary for the takings (sales/manage) view
     */
    public function get_payments_summary(string $search, array $filters): array
    {
        $config = config(OSPOS::class)->settings;

        // Get payment summary
        $builder = $this->db->table('sales AS sales');
        $builder->select('payment_type, COUNT(payment_amount) AS count, SUM(payment_amount - cash_refund) AS payment_amount');
        $builder->join('sales_payments', 'sales_payments.sale_id = sales.sale_id');
        $builder->join('people AS customer_p', 'sales.customer_id = customer_p.person_id', 'LEFT');
        $builder->join('customers AS customer', 'sales.customer_id = customer.person_id', 'LEFT');

        // TODO: This needs to be replaced with Ternary notation
        if (empty($config['date_or_time_format'])) {    // TODO: duplicated code.  We should think about refactoring out a method.
            $builder->where('DATE(sales.sale_time) BETWEEN ' . $this->db->escape($filters['start_date']) . ' AND ' . $this->db->escape($filters['end_date']));
        } else {
            $builder->where('sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($filters['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($filters['end_date'])));
        }

        if (! empty($search)) {    // TODO: duplicated code.  We should think about refactoring out a method.
            if ($filters['is_valid_receipt']) {
                $pieces = explode(' ', $search);
                $builder->where('sales.sale_id', $pieces[1]);
            } else {
                $builder->groupStart();
                $builder->like('customer_p.last_name', $search);    // Customer last name
                $builder->orLike('customer_p.first_name', $search);    // Customer first name
                $builder->orLike('CONCAT(customer_p.first_name, " ", customer_p.last_name)', $search);    // Customer first and last name
                $builder->orLike('customer.company_name', $search);    // Customer company name
                $builder->groupEnd();
            }
        }

        // TODO: This needs to be converted to a switch statement
        if ($filters['sale_type'] == 'sales') {    // TODO: we need to think about refactoring this block to a switch statement.
            $builder->where('sales.sale_status = ' . COMPLETED . ' AND payment_amount > 0');
        } elseif ($filters['sale_type'] == 'quotes') {
            $builder->where('sales.sale_status = ' . SUSPENDED . ' AND sales.quote_number IS NOT NULL');
        } elseif ($filters['sale_type'] == 'returns') {
            $builder->where('sales.sale_status = ' . COMPLETED . ' AND payment_amount < 0');
        } elseif ($filters['sale_type'] == 'all') {
            $builder->where('sales.sale_status = ' . COMPLETED);
        }

        // TODO: Avoid the double negatives
        if ($filters['only_invoices']) {
            $builder->where('invoice_number IS NOT NULL');
        }

        if ($filters['only_cash']) {
            $this->likePaymentType($builder, 'payment_type', 'Sales.cash');
        }

        if ($filters['only_due']) {
            $this->likePaymentType($builder, 'payment_type', 'Sales.due');
        }

        if ($filters['only_check']) {
            $this->likePaymentType($builder, 'payment_type', 'Sales.check');
        }

        if ($filters['only_creditcard']) {
            $this->likePaymentType($builder, 'payment_type', 'Sales.credit');
        }

        $builder->groupBy('payment_type');

        $payments = $this->mergePaymentTypeLanguages($builder->get()->getResultArray());

        // Consider Gift Card as only one type of payment and do not show "Gift Card: 1, Gift Card: 2, etc." in the total
        $gift_card_count  = 0;
        $gift_card_amount = 0;

        foreach ($payments as $key => $payment) {
            if (strstr($payment['payment_type'], lang('Sales.giftcard'))) {
                $gift_card_count += $payment['count'];
                $gift_card_amount += $payment['payment_amount'];

                // Remove the "Gift Card: 1", "Gift Card: 2", etc. payment string
                unset($payments[$key]);
            }
        }

        if ($gift_card_count > 0) {
            $payments[] = ['payment_type' => lang('Sales.giftcard'), 'count' => $gift_card_count, 'payment_amount' => $gift_card_amount];
        }

        return $payments;
    }

    /**
     * Gets total of rows
     */
    public function get_total_rows(): int
    {
        $builder = $this->db->table('sales');

        return $builder->countAllResults();
    }

    /**
     * Gets search suggestions
     */
    public function get_search_suggestions(string $search, int $limit = 25): array    // TODO: $limit is never used.
    {
        $suggestions = [];

        if (! $this->is_valid_receipt($search)) {
            $builder = $this->db->table('sales');
            $builder->distinct()->select('first_name, last_name');
            $builder->join('people', 'people.person_id = sales.customer_id');
            $builder->like('last_name', $search);
            $builder->orLike('first_name', $search);
            $builder->orLike('CONCAT(first_name, " ", last_name)', $search);
            $builder->orLike('company_name', $search);
            $builder->orderBy('last_name', 'asc');

            foreach ($builder->get()->getResultArray() as $result) {
                $suggestions[] = ['label' => $result['first_name'] . ' ' . $result['last_name']];
            }
        } else {
            $suggestions[] = ['label' => $search];
        }

        return $suggestions;
    }

    /**
     * Gets total of invoice rows
     */
    public function get_invoice_count(): int
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number IS NOT NULL');

        return $builder->countAllResults();
    }

    /**
     * Gets sale by invoice number
     */
    public function get_sale_by_invoice_number(string $invoice_number): ResultInterface
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number', $invoice_number);

        return $builder->get();
    }

    public function get_invoice_number_for_year(string $year = '', int $start_from = 0): int
    {
        return $this->get_number_for_year('invoice_number', $year, $start_from);
    }

    public function get_quote_number_for_year(string $year = '', int $start_from = 0): int
    {
        return $this->get_number_for_year('quote_number', $year, $start_from);
    }

    /**
     * Gets invoice number by year
     */
    private function get_number_for_year(string $field, string $year = '', int $start_from = 0): int
    {
        $year = $year == '' ? date('Y') : $year;

        $builder = $this->db->table('sales');
        $builder->select('COUNT( 1 ) AS number_year');
        $builder->where('DATE_FORMAT(sale_time, "%Y" ) = ', $year);
        $builder->where("{$field} IS NOT NULL");
        $result = $builder->get()->getRowArray();

        return $start_from + $result['number_year'];
    }

    /**
     * Checks if valid receipt
     */
    public function is_valid_receipt(string &$receipt_sale_id): bool    // TODO: like the others, maybe this should be an array rather than a delimited string... either that or the parameter name needs to be changed. $receipt_sale_id implies that it's an int.
    {
        $config = config(OSPOS::class)->settings;

        if (! empty($receipt_sale_id)) {
            // POS #
            $pieces = explode(' ', $receipt_sale_id);

            if (count($pieces) == 2 && preg_match('/(POS)/i', $pieces[0])) {
                return $this->exists($pieces[1]);
            }
            if ($config['invoice_enable']) {
                $sale_info = $this->get_sale_by_invoice_number($receipt_sale_id);

                if ($sale_info->getNumRows() > 0) {
                    $receipt_sale_id = 'POS ' . $sale_info->getRow()->sale_id;

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns positive receipt lines still available for return, including shop boxes when requested, and identifies skipped offers.
     *
     * @param int|null $exclude_return_sale_id Saved return being reopened, which must not reduce its own available quantity or discount share.
     *
     * @return array{reason: ?string, sale: ?object, items: array<int, object>, has_offer_line?: bool, has_box_line?: bool}
     */
    public function get_returnable_sale_data(int $sale_id, bool $include_boxes = false, ?int $exclude_return_sale_id = null): array
    {
        $include_boxes = $include_boxes && Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';
        $sale          = $this->db->table('sales')
            ->select('sale_id, sale_status, sale_type, sale_time')
            ->where('sale_id', $sale_id)
            ->get()
            ->getRow();

        if ($sale === null || (int) $sale->sale_status !== COMPLETED || in_array((int) $sale->sale_type, [SALE_TYPE_RETURN, SALE_TYPE_WORK_ORDER, SALE_TYPE_QUOTE], true)) {
            return ['reason' => 'unavailable', 'sale' => $sale, 'items' => []];
        }

        if ($this->sale_is_before_return_link_update($sale_id, (string) $sale->sale_time)) {
            return ['reason' => 'old', 'sale' => $sale, 'items' => []];
        }

        $returned_sql = 'SELECT `sales_items`.`return_line`, SUM(-`sales_items`.`quantity_purchased`) AS `returned_quantity`, SUM(-`sales_items`.`sale_discount_share`) AS `returned_sale_discount_share`
             FROM `' . $this->db->prefixTable('sales_items') . '` AS `sales_items`
             INNER JOIN `' . $this->db->prefixTable('sales') . '` AS `sales` ON `sales`.`sale_id` = `sales_items`.`sale_id`
             WHERE `sales_items`.`return_sale_id` = ? AND `sales`.`sale_status` = ? AND `sales_items`.`quantity_purchased` < 0
             ';
        $returned_bindings = [$sale_id, COMPLETED];
        if ($exclude_return_sale_id !== null && $exclude_return_sale_id !== NEW_ENTRY) {
            $returned_sql .= 'AND `sales_items`.`sale_id` != ? ';
            $returned_bindings[] = $exclude_return_sale_id;
        }
        $returned_rows    = $this->db->query($returned_sql . 'GROUP BY `sales_items`.`return_line`', $returned_bindings)->getResultArray();
        $returned_by_line = [];

        foreach ($returned_rows as $row) {
            $returned_by_line[(int) $row['return_line']] = [
                'quantity' => (string) $row['returned_quantity'],
                'share'    => (string) $row['returned_sale_discount_share'],
            ];
        }

        $items                   = [];
        $has_offer_line          = false;
        $has_box_line            = false;
        $has_other_positive_line = false;

        foreach ($this->get_sale_items_ordered($sale_id)->getResult() as $row) {
            if (bccomp((string) $row->quantity_purchased, '0', 8) <= 0) {
                continue;
            }

            $box_line = ($row->box_kind ?? null) !== null;
            if (($row->offer_id ?? null) !== null && (! $include_boxes || ! $box_line)) {
                if ($box_line) {
                    $has_box_line = true;
                } else {
                    $has_offer_line = true;
                }

                continue;
            }

            $returned  = $returned_by_line[(int) $row->line] ?? ['quantity' => '0', 'share' => '0'];
            $remaining = bcsub((string) $row->quantity_purchased, $returned['quantity'], 8);
            if (bccomp($remaining, '0', 8) <= 0) {
                continue;
            }
            $has_other_positive_line = true;

            $row->remaining_quantity = $remaining;
            if ($box_line) {
                $row->remaining_sale_discount_share = bcsub((string) ($row->sale_discount_share ?? '0.00'), $returned['share'], 2);
            }
            $items[] = $row;
        }

        $reason = $items !== [] ? null : match (true) {
            $has_box_line && $has_offer_line && ! $has_other_positive_line => 'box_offer_only',
            $has_box_line && ! $has_other_positive_line                    => 'box_only',
            $has_offer_line && ! $has_other_positive_line                  => 'offer_only',
            default                                                        => 'empty',
        };

        return ['reason' => $reason, 'sale' => $sale, 'items' => $items, 'has_offer_line' => $has_offer_line, 'has_box_line' => $has_box_line];
    }

    /**
     * Returns the quantity still available for one original line, excluding an optional saved return being replaced.
     */
    public function get_returnable_line_quantity(int $sale_id, int $line, ?int $exclude_return_sale_id = null): ?string
    {
        $original = $this->db->table('sales_items')
            ->select('quantity_purchased')
            ->where('sale_id', $sale_id)
            ->where('line', $line)
            ->get()
            ->getRow();
        if ($original === null || bccomp((string) $original->quantity_purchased, '0', 8) <= 0) {
            return null;
        }

        $sql = 'SELECT SUM(-`sales_items`.`quantity_purchased`) AS `returned_quantity`
            FROM `' . $this->db->prefixTable('sales_items') . '` AS `sales_items`
            INNER JOIN `' . $this->db->prefixTable('sales') . '` AS `sales` ON `sales`.`sale_id` = `sales_items`.`sale_id`
            WHERE `sales_items`.`return_sale_id` = ? AND `sales_items`.`return_line` = ?
                AND `sales`.`sale_status` = ? AND `sales_items`.`quantity_purchased` < 0';
        $bindings = [$sale_id, $line, COMPLETED];
        if ($exclude_return_sale_id !== null && $exclude_return_sale_id !== NEW_ENTRY) {
            $sql .= ' AND `sales_items`.`sale_id` != ?';
            $bindings[] = $exclude_return_sale_id;
        }

        $returned = (string) ($this->db->query($sql, $bindings)->getRow()->returned_quantity ?? '0');

        return bcsub((string) $original->quantity_purchased, $returned, 8);
    }

    /**
     * Returns the amount paid above or below the goods and excluded tax worth when the difference is one cent.
     * A document paid under the earlier rounded-discount rule is compared with that worth, so the $4.19 basket in the
     * legacy settlement case returns $4.19 rather than the new $4.20 worth. Older sales with half a cent saved their
     * change rounded up but showed it rounded to the even cent. Example: $1.515 paid with $2.00 saved $0.49 change but
     * showed $0.48, so $1.52 was paid.
     */
    public function get_paid_difference(int $sale_id): string
    {
        $decimals = totals_decimals();
        $row      = $this->get_sale_paid_data($sale_id);

        if ($row === null || (int) $row['sale_status'] !== COMPLETED || (int) $row['payment_count'] === 0 || (int) $row['has_cash_adjustment'] !== 0) {
            return '0.00';
        }

        $sale_worth = $this->uses_legacy_sale_line_amounts($row, $decimals)
            ? (string) $row['legacy_sale_worth']
            : (string) $row['sale_worth'];
        $difference = bcsub((string) $row['net_paid'], $sale_worth, $decimals);
        $one_unit   = bcdiv('1', (string) (10 ** $decimals), $decimals);

        $change_given_cents = (int) bcmul((string) $row['change_given'], (string) (10 ** $decimals), 0);
        if (bccomp($difference, '-' . $one_unit, $decimals) === 0 && $change_given_cents % 2 !== 0) {
            return '0.00';
        }

        return bccomp($difference, $one_unit, $decimals) === 0 || bccomp($difference, '-' . $one_unit, $decimals) === 0
            ? bcadd($difference, '0', $decimals)
            : '0.00';
    }

    /**
     * Reads the saved payment and both rounded goods totals for one document, including excluded tax.
     *
     * @return array<string, mixed>|null Null when the document does not exist.
     */
    private function get_sale_paid_data(int $sale_id): ?array
    {
        $decimals       = totals_decimals();
        $sales_table    = $this->db->prefixTable('sales');
        $items_table    = $this->db->prefixTable('sales_items');
        $payments_table = $this->db->prefixTable('sales_payments');
        $taxes_table    = $this->db->prefixTable('sales_taxes');
        $sale_worth     = static fn (bool $exact_free): string => 'COALESCE((SELECT ROUND(' . Sale_line::sql_goods_expression('sale_lines', $decimals, $exact_free) . ', ' . $decimals . ')
                    FROM ' . $items_table . ' AS sale_lines WHERE sale_lines.sale_id = sales.sale_id), 0)
                    + COALESCE((SELECT SUM(sale_tax_amount) FROM ' . $taxes_table . ' WHERE sale_id = sales.sale_id AND tax_type = ' . Tax_lib::TAX_TYPE_EXCLUDED . '), 0)';
        $query = 'SELECT sales.sale_status,
                COUNT(payments.sale_id) AS payment_count,
                COALESCE(SUM(payments.payment_amount - payments.cash_refund), 0) AS net_paid,
                ' . $sale_worth(true) . ' AS sale_worth,
                ' . $sale_worth(false) . ' AS legacy_sale_worth,
                COALESCE(SUM(payments.cash_refund), 0) AS change_given,
                MAX(COALESCE(payments.cash_adjustment, 0)) AS has_cash_adjustment
            FROM ' . $sales_table . ' AS sales
            LEFT JOIN ' . $payments_table . ' AS payments ON payments.sale_id = sales.sale_id
            WHERE sales.sale_id = ?
            GROUP BY sales.sale_id, sales.sale_status';

        return $this->db->query($query, [$sale_id])->getRowArray();
    }

    /**
     * Returns whether the saved payment identifies the earlier rounded-discount rule for a completed document.
     *
     * @param array<string, mixed>|null $row The document totals and payment data.
     */
    private function uses_legacy_sale_line_amounts(?array $row, int $decimals): bool
    {
        if ($row === null || (int) $row['sale_status'] !== COMPLETED || (int) $row['payment_count'] === 0 || (int) $row['has_cash_adjustment'] !== 0) {
            return false;
        }

        if (bccomp((string) $row['sale_worth'], (string) $row['legacy_sale_worth'], $decimals) === 0
            || bccomp((string) $row['net_paid'], (string) $row['sale_worth'], $decimals) === 0) {
            return false;
        }

        $legacy_difference = bcsub((string) $row['net_paid'], (string) $row['legacy_sale_worth'], $decimals);
        $one_unit          = bcdiv('1', (string) (10 ** $decimals), $decimals);

        return bccomp($legacy_difference, '-' . $one_unit, $decimals) >= 0 && bccomp($legacy_difference, $one_unit, $decimals) <= 0;
    }

    /**
     * Reads a receipt and its completed returns once, using the rounded-discount rule identified by each saved payment.
     *
     * The returns are read first, so a return saved while this runs makes the fingerprint old and the save is refused.
     *
     * @return array<string, mixed> Source lines by line number, return rows, VAT, what is left, and the fingerprint.
     */
    public function get_return_settlement_state(int $sale_id): array
    {
        $decimals = totals_decimals();
        $columns  = 'sales_items.*, sales.sale_discount, sales.sale_discount_type, sales.lbp_total, sales.lbp_exchange_rate, '
            . Sale_line::sql_total_expression('sales_items', $decimals) . ' AS line_amount, '
            . Sale_line::sql_total_expression('sales_items', $decimals, false) . ' AS legacy_line_amount';
        $returns = $this->db->table('sales_items AS sales_items')
            ->select($columns, false)
            ->join('sales AS sales', 'sales.sale_id = sales_items.sale_id')
            ->where('sales_items.return_sale_id', $sale_id)
            ->where('sales.sale_status', COMPLETED)
            ->orderBy('sales_items.sale_id', 'asc')
            ->orderBy('sales_items.line', 'asc')
            ->get()
            ->getResultArray();
        $legacy_rules = [];

        foreach (array_unique(array_map('intval', array_column($returns, 'sale_id'))) as $return_sale_id) {
            $legacy_rules[$return_sale_id] = $this->uses_legacy_sale_line_amounts($this->get_sale_paid_data($return_sale_id), $decimals);
        }
        $returns = array_map(function (array $row) use ($legacy_rules): array {
            $row['line_amount'] = $legacy_rules[(int) $row['sale_id']] ? $row['legacy_line_amount'] : $row['line_amount'];
            unset($row['legacy_line_amount']);

            return $this->with_till_discount($row);
        }, $returns);
        $taxes       = [];
        $line_counts = [];

        foreach (array_unique(array_map('intval', array_column($returns, 'sale_id'))) as $return_sale_id) {
            $taxes[$return_sale_id]       = $this->get_saved_tax_allocations($return_sale_id);
            $line_counts[$return_sale_id] = (int) $this->db->table('sales_items')->where('sale_id', $return_sale_id)->countAllResults();
        }
        $fingerprint     = Return_settlement::fingerprint([['rows' => $returns, 'taxes' => $taxes]]);
        $taxes[$sale_id] = $this->get_saved_tax_allocations($sale_id);
        $lines           = $this->db->table('sales_items AS sales_items')
            ->select($columns, false)
            ->join('sales AS sales', 'sales.sale_id = sales_items.sale_id')
            ->where('sales_items.sale_id', $sale_id)
            ->where('sales_items.quantity_purchased >', 0)
            ->get()
            ->getResultArray();
        $use_legacy_lines = $this->uses_legacy_sale_line_amounts($this->get_sale_paid_data($sale_id), $decimals);
        $lines            = array_map(static function (array $row) use ($use_legacy_lines): array {
            if ($use_legacy_lines) {
                $row['line_amount'] = $row['legacy_line_amount'];
            }
            unset($row['legacy_line_amount']);

            return $row;
        }, $lines);
        $lines = array_map($this->with_till_discount(...), $lines);

        $shop_layout        = Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';
        $returnable_lines   = [];
        $remaining_quantity = '0';
        $remaining_net      = '0';

        foreach ($lines as $row) {
            if ($row['offer_id'] === null || ($shop_layout && $row['box_kind'] !== null)) {
                $returnable_lines[(int) $row['line']] = true;
                $remaining_quantity                   = bcadd($remaining_quantity, (string) $row['quantity_purchased'], 8);
                $remaining_net                        = bcadd($remaining_net, (string) $row['line_amount'], 8);
            }
        }
        $remaining_net = bcadd(Return_settlement::round($remaining_net, 2), $this->get_paid_difference($sale_id), 2);
        $return_nets   = [];

        foreach ($returns as $row) {
            $return_nets[$row['sale_id']] = bcadd($return_nets[$row['sale_id']] ?? '0', (string) $row['line_amount'], 8);
            if (isset($returnable_lines[(int) $row['return_line']])) {
                $remaining_quantity = bcadd($remaining_quantity, (string) $row['quantity_purchased'], 8);
            }
        }

        foreach ($return_nets as $return_net) {
            $remaining_net = bcadd($remaining_net, Return_settlement::round($return_net, 2), 2);
        }

        $remaining_taxes = [];

        foreach ([[$lines, 'line'], [$returns, 'return_line']] as [$rows, $source_line]) {
            foreach ($rows as $row) {
                if (! isset($returnable_lines[(int) $row[$source_line]])) {
                    continue;
                }

                foreach ($taxes[(int) $row['sale_id']] as $tax) {
                    if ((int) $tax['line'] !== (int) $row['line']) {
                        continue;
                    }
                    $tax_key                   = $tax['name'] . '|' . $tax['percent'] . '|' . $tax['tax_type'];
                    $left                      = $remaining_taxes[$tax_key] ?? ['tax_amount' => '0', 'quantity' => '0'];
                    $remaining_taxes[$tax_key] = [
                        'name'       => (string) $tax['name'],
                        'percent'    => (string) $tax['percent'],
                        'tax_type'   => (string) $tax['tax_type'],
                        'tax_amount' => bcadd($left['tax_amount'], (string) $tax['tax_amount'], 2),
                        'quantity'   => bcadd($left['quantity'], (string) $row['quantity_purchased'], 8),
                    ];
                }
            }
        }

        foreach ($remaining_taxes as $tax_key => $left) {
            if (bccomp($left['tax_amount'], '0', 2) < 0) {
                $remaining_taxes[$tax_key]['tax_amount'] = '0.00';
            }
        }

        return [
            'remaining_taxes'            => array_values($remaining_taxes),
            'lines'                      => array_column($lines, null, 'line'),
            'receipt_returns'            => $returns,
            'taxes'                      => $taxes,
            'return_sale_line_counts'    => $line_counts,
            'receipt_remaining_net'      => bccomp($remaining_net, '0', 2) < 0 ? '0.00' : $remaining_net,
            'receipt_remaining_quantity' => $remaining_quantity,
            'fingerprint'                => $fingerprint,
        ];
    }

    /**
     * Works out what is left of one receipt line from the state read by get_return_settlement_state().
     *
     * Saved amounts are used, so older returns count exactly as they were recorded.
     *
     * @return array<string, mixed>|null The state with the line's saved row, earlier returns, and remaining amounts.
     */
    public function get_return_settlement_snapshot(array $state, int $line): ?array
    {
        $original = $state['lines'][$line] ?? null;
        if ($original === null) {
            return null;
        }

        $previous_returns   = [];
        $remaining_quantity = (string) $original['quantity_purchased'];
        $remaining_net      = Return_settlement::round((string) $original['line_amount'], 2);

        foreach ($state['receipt_returns'] as $return_row) {
            if ((int) $return_row['return_line'] !== $line || bccomp((string) $return_row['quantity_purchased'], '0', 8) >= 0) {
                continue;
            }
            $previous_returns[] = $return_row;
            $remaining_quantity = bcadd($remaining_quantity, (string) $return_row['quantity_purchased'], 8);
            $remaining_net      = bcadd($remaining_net, Return_settlement::round((string) $return_row['line_amount'], 2), 2);
        }

        return $state + [
            'original'           => $original,
            'previous_returns'   => $previous_returns,
            'remaining_quantity' => bccomp($remaining_quantity, '0', 8) < 0 ? '0' : $remaining_quantity,
            'remaining_net'      => bccomp($remaining_net, '0', 2) < 0 ? '0.00' : $remaining_net,
        ];
    }

    /**
     * Rounds an old fixed line discount to cents in a saved row's amount, as the till did when it was paid.
     */
    private function with_till_discount(array $row): array
    {
        if ($row['offer_id'] === null && (int) $row['discount_type'] === FIXED) {
            $discount           = bcmul((string) $row['quantity_purchased'], (string) $row['discount'], 8);
            $row['line_amount'] = bcadd((string) $row['line_amount'], bcsub($discount, Return_settlement::round($discount, 2), 8), 8);
        }

        return $row;
    }

    /**
     * Checks linked cart lines against their original sales and refuses incomplete shop box counts. The locking form is used inside save_value().
     */
    public function check_return_links(array $items, int $sale_id = NEW_ENTRY): bool
    {
        return $this->validate_return_links($items, $sale_id, false);
    }

    /**
     * Returns whether every linked line fits what remains on its source receipt and every shop box return is a whole number of boxes.
     */
    private function validate_return_links(array $items, int $sale_id, bool $lock_sales): bool
    {
        if (! $this->validate_whole_box_lines($items)) {
            return false;
        }

        $shop_layout = Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';
        $linked      = [];

        foreach ($items as $item) {
            $return_sale_id = $item['return_sale_id'] ?? null;
            $return_line    = $item['return_line'] ?? null;
            if ($return_sale_id === null && $return_line === null) {
                continue;
            }
            if (! is_numeric($return_sale_id) || ! is_numeric($return_line)) {
                return false;
            }
            $linked[(int) $return_sale_id][(int) $return_line][] = $item;
        }

        if ($linked === []) {
            return true;
        }

        $sale_ids = array_keys($linked);
        rsort($sale_ids, SORT_NUMERIC);

        foreach ($sale_ids as $original_sale_id) {
            $sql           = 'SELECT `sale_id`, `sale_status`, `sale_type`, `sale_time` FROM `' . $this->db->prefixTable('sales') . '` WHERE `sale_id` = ?' . ($lock_sales ? ' FOR UPDATE' : '');
            $original_sale = $this->db->query($sql, [$original_sale_id])->getRow();
            if ($original_sale === null || (int) $original_sale->sale_status !== COMPLETED || in_array((int) $original_sale->sale_type, [SALE_TYPE_RETURN, SALE_TYPE_WORK_ORDER, SALE_TYPE_QUOTE], true)) {
                return false;
            }
            if ($this->sale_is_before_return_link_update($original_sale_id, (string) $original_sale->sale_time)) {
                return false;
            }
        }

        foreach ($linked as $original_sale_id => $lines) {
            foreach ($lines as $original_line => $cart_lines) {
                $original = $this->db->table('sales_items')
                    ->select('item_id, quantity_purchased, offer_id, offer_quantity, box_kind')
                    ->where('sale_id', $original_sale_id)
                    ->where('line', $original_line)
                    ->get()
                    ->getRow();
                $box_return = $shop_layout
                    && $original !== null
                    && $original->offer_id !== null
                    && $original->box_kind !== null;
                if ($original === null
                    || ($original->offer_id !== null && ! $box_return)
                    || bccomp((string) $original->quantity_purchased, '0', 8) <= 0) {
                    return false;
                }

                $proposed = '0';

                foreach ($cart_lines as $cart_line) {
                    if ((int) $cart_line['item_id'] !== (int) $original->item_id || bccomp((string) ($cart_line['quantity'] ?? '0'), '0', 8) >= 0) {
                        return false;
                    }
                    if ($box_return && (
                        ($cart_line['box_kind'] ?? null) !== $original->box_kind
                        || (int) ($cart_line['offer_id'] ?? 0) !== (int) $original->offer_id
                        || bccomp((string) ($cart_line['offer_quantity'] ?? '0'), (string) $original->offer_quantity, 8) !== 0
                    )) {
                        return false;
                    }
                    $proposed = bcadd($proposed, bcsub('0', (string) $cart_line['quantity'], 8), 8);
                }

                if ($box_return && (
                    bccomp((string) $original->offer_quantity, '0', 8) <= 0
                    || bccomp(bcmul(bcdiv($proposed, (string) $original->offer_quantity, 0), (string) $original->offer_quantity, 8), $proposed, 8) !== 0
                )) {
                    return false;
                }

                $remaining = $this->get_returnable_line_quantity($original_sale_id, $original_line, $sale_id);
                if ($remaining === null || bccomp($proposed, $remaining, 8) > 0) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Checks linked return amount fingerprints while the source sales remain locked for completion.
     */
    private function validate_return_amounts(array $items): bool
    {
        $fingerprints = [];

        foreach ($items as $item) {
            $settlement = $item['return_settlement'] ?? null;
            $source_id  = $item['return_sale_id'] ?? null;
            if (! is_array($settlement) || $source_id === null) {
                continue;
            }

            $fingerprints[$source_id] ??= $this->get_return_settlement_state((int) $source_id)['fingerprint'];
            if (! hash_equals($fingerprints[$source_id], (string) ($settlement['fingerprint'] ?? ''))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Refuses shop box lines whose piece count is zero or not an exact whole number of saved boxes, and any box return in the restaurant version.
     */
    private function validate_whole_box_lines(array $items): bool
    {
        $shop_layout = Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';

        foreach ($items as $item) {
            if (($item['box_kind'] ?? null) === null) {
                continue;
            }
            if (! $shop_layout) {
                if (bccomp((string) ($item['quantity'] ?? '0'), '0', 8) < 0) {
                    return false;
                }

                continue;
            }

            $offer_quantity = (string) ($item['offer_quantity'] ?? '0');
            $quantity       = (string) ($item['quantity'] ?? '0');
            $pieces         = bccomp($quantity, '0', 8) < 0 ? bcsub('0', $quantity, 8) : $quantity;
            if (bccomp($pieces, '0', 8) <= 0
                || bccomp($offer_quantity, '0', 8) <= 0
                || bccomp(bcmul(bcdiv($pieces, $offer_quantity, 0), $offer_quantity, 8), $pieces, 8) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns whether a completed sale was saved before returns were linked to their sale.
     */
    private function sale_is_before_return_link_update(int $sale_id, string $sale_time): bool
    {
        $markers = $this->db->table('app_config')
            ->whereIn('key', ['return_link_sale_id_at_update', 'return_link_sale_time_at_update'])
            ->get()
            ->getResultArray();
        $values      = array_column($markers, 'value', 'key');
        $marker_id   = (int) ($values['return_link_sale_id_at_update'] ?? 0);
        $marker_time = (string) ($values['return_link_sale_time_at_update'] ?? '');

        return $marker_id > 0 && $marker_time !== '' && $sale_id <= $marker_id && $sale_time <= $marker_time;
    }

    /**
     * Checks if sale exists
     */
    public function exists(int $sale_id): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    /**
     * Updates a sale and its payment rows after allowing only cash payments.
     *
     * @param int|string|null           $sale_id   Sale identifier to update.
     * @param array<string, mixed>|null $sale_data Sale and payment data.
     */
    public function update($sale_id = null, $sale_data = null): bool
    {
        if (! $this->hasOnlyCashPayments($sale_data['payments'] ?? null)) {
            return false;
        }

        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);
        $update_data = $sale_data;
        unset($update_data['payments']);
        $success = $builder->update($update_data);

        // Touch payment only if update sale is successful and there is a payments object otherwise the result would be to delete all the payments associated to the sale
        if ($success && ! empty($sale_data['payments'])) {
            // Run these queries as a transaction, we want to make sure we do all or nothing
            $this->db->transStart();

            $builder = $this->db->table('sales_payments');

            // Add new payments
            foreach ($sale_data['payments'] as $payment) {
                $payment_id      = $payment['payment_id'];
                $payment_type    = $payment['payment_type'];
                $payment_amount  = $payment['payment_amount'];
                $cash_refund     = $payment['cash_refund'];
                $cash_adjustment = $payment['cash_adjustment'];
                $employee_id     = $payment['employee_id'];
                $stored_type     = (int) $cash_adjustment === CASH_ADJUSTMENT_TRUE
                    ? stored_payment_type(lang('Sales.cash_adjustment'))
                    : stored_payment_type((string) $payment_type);

                if ($payment_id == NEW_ENTRY && $payment_amount != 0) {
                    // Add a new payment transaction
                    $sales_payments_data = [
                        'sale_id'         => $sale_id,
                        'payment_type'    => $stored_type,
                        'payment_amount'  => $payment_amount,
                        'cash_refund'     => $cash_refund,
                        'cash_adjustment' => $cash_adjustment,
                        'employee_id'     => $employee_id,
                    ];
                    $success = $builder->insert($sales_payments_data);
                } elseif ($payment_id != NEW_ENTRY) {
                    if ($payment_amount != 0) {
                        $existing_payment = $this->db->table('sales_payments')
                            ->where('payment_id', $payment_id)
                            ->get()
                            ->getRowArray();
                        $existing_type = $existing_payment === null
                            ? null
                            : stored_payment_type((string) $existing_payment['payment_type']);
                        // The edit form represents internal cash adjustment rows with its only allowed option, Cash.
                        $same_type = $existing_type === $stored_type
                            || ((int) $cash_adjustment === CASH_ADJUSTMENT_TRUE
                                && $existing_type === stored_payment_type(lang('Sales.cash_adjustment'))
                                && stored_payment_type((string) $payment_type) === stored_payment_type(lang('Sales.cash')));
                        $unchanged = $existing_payment !== null
                            && $same_type
                            // The columns keep two decimals, so compare what would be saved.
                            && round((float) $existing_payment['payment_amount'], 2) === round((float) $payment_amount, 2)
                            && round((float) $existing_payment['cash_refund'], 2) === round((float) $cash_refund, 2)
                            && (int) $existing_payment['cash_adjustment'] === (int) $cash_adjustment;

                        if (! $unchanged) {
                            $sales_payments_data = [
                                'payment_type'    => $stored_type,
                                'payment_amount'  => $payment_amount,
                                'cash_refund'     => $cash_refund,
                                'cash_adjustment' => $cash_adjustment,
                            ];

                            $builder->where('payment_id', $payment_id);
                            $success = $builder->update($sales_payments_data);
                        }
                    } else {
                        // Remove existing payment transactions with a payment amount of zero
                        $success = $builder->delete(['payment_id' => $payment_id]);
                    }
                }
            }

            $this->db->transComplete();
            $success &= $this->db->transStatus();
        }

        return $success;
    }

    /**
     * Changes a completed sale from the edit form and writes the audit line in the same transaction (#389).
     * The stock lines of the sale move to the new date too. Writes no audit line when nothing changed.
     *
     * @param array<string, mixed> $sale_data Sale fields and payments, as update() takes them.
     */
    public function update_with_audit(int $sale_id, array $sale_data, int $editor_id): bool
    {
        $this->db->transStart();

        try {
            $old_values = $this->audit_snapshot($sale_id, false);
            if ($old_values === null) {
                $this->db->transRollback();

                return false;
            }

            model(Inventory::class)->update('POS ' . $sale_id, ['trans_date' => $sale_data['sale_time']]);
            $updated    = $this->update($sale_id, $sale_data);
            $new_values = $this->audit_snapshot($sale_id, false);

            if (! $updated || $new_values === null || ($old_values !== $new_values && ! $this->write_sale_audit('edit', $sale_id, $editor_id, $old_values, $new_values))) {
                $this->db->transRollback();

                return false;
            }

            $this->db->transComplete();

            return $this->db->transStatus();
        } catch (Throwable $exception) {
            log_message('error', 'Sale edit failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return false;
        }
    }

    /**
     * Reads what an audit line keeps about a saved sale: its header, its payments and, unless left out, its lines.
     *
     * @return array<string, mixed>|null Null when the sale does not exist.
     */
    public function audit_snapshot(int $sale_id, bool $with_items = true): ?array
    {
        $sale = $this->db->table('sales')
            ->select('sale_time, sale_status, sale_type, employee_id, customer_id, comment, invoice_number')
            ->where('sale_id', $sale_id)
            ->get()
            ->getRowArray();
        if ($sale === null) {
            return null;
        }

        $snapshot = [
            'sale_time'   => $sale['sale_time'],
            'sale_status' => (int) $sale['sale_status'],
            'sale_type'   => (int) $sale['sale_type'],
            'employee_id' => $sale['employee_id'] === null ? null : (int) $sale['employee_id'],
            'customer_id' => $sale['customer_id'] === null ? null : (int) $sale['customer_id'],
            // Comments are saved HTML-encoded; the log keeps them as typed, like item names.
            'comment'        => html_entity_decode((string) $sale['comment'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'invoice_number' => $sale['invoice_number'],
        ];

        if ($with_items) {
            $snapshot['items'] = array_map(static fn (array $row): array => [
                'line'          => (int) $row['line'],
                'item_id'       => (int) $row['item_id'],
                'name'          => html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'quantity'      => $row['quantity_purchased'],
                'price'         => $row['item_unit_price'],
                'discount'      => $row['discount'],
                'discount_type' => (int) $row['discount_type'],
            ], $this->db->table('sales_items AS sales_items')
                ->select('sales_items.line, sales_items.item_id, items.name, sales_items.quantity_purchased, sales_items.item_unit_price, sales_items.discount, sales_items.discount_type')
                ->join('items AS items', 'items.item_id = sales_items.item_id', 'left')
                ->where('sales_items.sale_id', $sale_id)
                ->orderBy('sales_items.line', 'asc')
                ->get()
                ->getResultArray());
        }

        $snapshot['payments'] = array_map(static fn (array $row): array => [
            'payment_id'     => (int) $row['payment_id'],
            'payment_type'   => stored_payment_type((string) $row['payment_type']),
            'payment_amount' => $row['payment_amount'],
            'cash_refund'    => $row['cash_refund'],
        ], $this->db->table('sales_payments')
            ->select('payment_id, payment_type, payment_amount, cash_refund')
            ->where('sale_id', $sale_id)
            ->orderBy('payment_id', 'asc')
            ->get()
            ->getResultArray());

        return $snapshot;
    }

    /**
     * Writes one sale audit line inside the open transaction.
     */
    private function write_sale_audit(string $action, int $sale_id, int $employee_id, ?array $old_values, ?array $new_values): bool
    {
        return (new Audit_log($this->db))->insert([
            'employee_id' => $employee_id,
            'action'      => $action,
            'record_type' => 'sale',
            'record_id'   => $sale_id,
            'old_values'  => $old_values,
            'new_values'  => $new_values,
        ]);
    }

    /**
     * Save the sale information after the sales is complete but before the final document is printed
     * The sales_taxes variable needs to be initialized to an empty array before calling
     *
     * The rounded Lebanese pound total and the exchange rate are written to the sale row on every save.
     * Pass them only for completed sales; null clears them, for example when a sale is suspended.
     * Shop box return quantities are refused unless each negative piece quantity is an exact number of saved boxes.
     * Completed linked returns verify quantity and amount fingerprints while the source sale is locked.
     * A changed amount returns RETURN_AMOUNT_CHANGED before any sale rows are written.
     *
     * @param int|null    $lbp_total         Rounded pound total the till showed, negative for returns.
     * @param float|null  $lbp_exchange_rate Pounds per dollar used for that total.
     * @param string|null $held_version      Version captured when a held sale was opened.
     *
     * @return int Sale ID on success, -1 on failure, HELD_SALE_ENDED if it ended, or HELD_SALE_CHANGED if it changed.
     *
     * @throws ReflectionException
     */
    public function save_value(
        int $sale_id,
        string &$sale_status,
        array &$items,
        int $customer_id,
        int $employee_id,
        string $comment,
        ?string $invoice_number,
        ?string $work_order_number,
        ?string $quote_number,
        int $sale_type,
        ?array $payments,
        ?int $dinner_table_id,
        ?array &$sales_taxes,
        ?int $lbp_total = null,
        ?float $lbp_exchange_rate = null,
        ?string $sale_discount = null,
        ?int $sale_discount_type = null,
        ?string $held_version = null,
    ): int {    // TODO: this method returns the sale_id but the override is expecting it to return a bool. The signature needs to be reworked.  Generally when there are more than 3 maybe 4 parameters, there's a good chance that an object needs to be passed rather than so many params.
        if (! $this->hasOnlyCashPayments($payments)) {
            return -1;
        }

        $config    = config(OSPOS::class)->settings;
        $attribute = model(Attribute::class);
        $customer  = model(Customer::class);
        $giftcard  = model(Giftcard::class);
        $inventory = model('Inventory');
        $item      = model(Item::class);

        $item_quantity = model(Item_quantity::class);

        if (count($items) == 0) {    // TODO: ===
            return -1;    // TODO: Replace -1 with a constant
        }

        $sales_data = [
            'sale_time'          => date('Y-m-d H:i:s'),
            'customer_id'        => $customer->exists($customer_id) ? $customer_id : null,
            'employee_id'        => $employee_id,
            'comment'            => $comment,
            'sale_status'        => $sale_status,
            'invoice_number'     => $invoice_number,
            'quote_number'       => $quote_number,
            'work_order_number'  => $work_order_number,
            'dinner_table_id'    => $dinner_table_id,
            'sale_type'          => $sale_type,
            'lbp_total'          => $lbp_total,
            'lbp_exchange_rate'  => $lbp_exchange_rate,
            'sale_discount'      => $sale_discount,
            'sale_discount_type' => $sale_discount_type,
        ];

        try {
            // Run these queries as a transaction, we want to make sure we do all or nothing
            $item_quantity->begin_stock_transaction();

            if ($sale_id != NEW_ENTRY) {
                $held_check = $this->check_held_sale($sale_id, $held_version, true);
                if ($held_check != 0) {
                    $this->db->transRollback();

                    return $held_check;
                }
            }

            if (! $this->validate_whole_box_lines($items)) {
                $this->db->transRollback();

                return self::RETURN_LINK_INVALID;
            }

            if ((int) $sale_status === COMPLETED && ! $this->validate_return_links($items, $sale_id, true)) {
                $this->db->transRollback();

                return self::RETURN_LINK_INVALID;
            }

            if ((int) $sale_status === COMPLETED && ! $this->validate_return_amounts($items)) {
                $this->db->transRollback();

                return self::RETURN_AMOUNT_CHANGED;
            }

            // Lock every item before the sales_items foreign keys acquire shared locks.
            $locked_items = $item->lock_items(array_column($items, 'item_id'));
            if ($locked_items === false || count($locked_items) !== count(array_unique(array_column($items, 'item_id')))) {
                $this->db->transRollback();

                return -1;
            }

            if (
                ! empty($config['customer_reward_enable'])
                && $sales_data['customer_id'] !== null
                && ! $customer->lock_customer($customer_id)
            ) {
                $this->db->transRollback();

                return -1;
            }

            if ($sale_id != NEW_ENTRY) {
                $this->clear_suspended_sale_detail($sale_id);
            }

            if ($sale_id == NEW_ENTRY) {
                $builder = $this->db->table('sales');
                $builder->insert($sales_data);
                $sale_id = $this->db->insertID();
            } else {
                $builder = $this->db->table('sales');
                $builder->where('sale_id', $sale_id);
                $builder->update($sales_data);
            }

            $total_amount      = 0;
            $total_amount_used = 0;

            foreach ($payments as $payment_id => $payment) {
                if (! empty(strstr($payment['payment_type'], lang('Sales.giftcard')))) {
                    // We have a gift card, and we have to deduct the used value from the total value of the card.
                    $splitpayment       = explode(':', $payment['payment_type']);    // TODO: this variable doesn't follow our naming conventions.  Probably should be refactored to split_payment.
                    $cur_giftcard_value = $giftcard->get_giftcard_value($splitpayment[1]);    // TODO: this should be refactored to $current_giftcard_value
                    $giftcard->update_giftcard_value($splitpayment[1], $cur_giftcard_value - $payment['payment_amount']);
                } elseif (! empty(strstr($payment['payment_type'], lang('Sales.rewards')))) {
                    $cur_rewards_value = $customer->get_info($customer_id)->points;
                    $customer->update_reward_points_value($customer_id, $cur_rewards_value - $payment['payment_amount']);
                    $total_amount_used = (float) $total_amount_used + (float) ($payment['payment_amount']);
                }

                $sales_payments_data = [
                    'sale_id'         => $sale_id,
                    'payment_type'    => stored_payment_type((string) $payment['payment_type']),
                    'payment_amount'  => $payment['payment_amount'],
                    'cash_refund'     => $payment['cash_refund'],
                    'cash_adjustment' => $payment['cash_adjustment'],
                    'employee_id'     => $employee_id,
                ];

                $builder = $this->db->table('sales_payments');
                $builder->insert($sales_payments_data);

                $total_amount = (float) $total_amount + (float) ($payment['payment_amount']) - (float) ($payment['cash_refund']);
            }

            $this->save_customer_rewards($customer_id, $sale_id, $total_amount, $total_amount_used);

            $customer = $customer->get_info($customer_id);

            foreach ($items as $line => $item_data) {
                $cur_item_info = $locked_items[(int) $item_data['item_id']];

                $discount_price = ($item_data['offer_id'] ?? null) !== null ? ($item_data['offer_price'] ?? 0) : $item_data['price'];
                if ($discount_price == 0.00) {
                    $item_data['discount'] = 0.00;
                }

                $sales_items_data = [
                    'sale_id'             => $sale_id,
                    'item_id'             => $item_data['item_id'],
                    'line'                => $item_data['line'],
                    'description'         => character_limiter($item_data['description'], 255),
                    'serialnumber'        => character_limiter($item_data['serialnumber'], 30),
                    'quantity_purchased'  => $item_data['quantity'],
                    'discount'            => $item_data['discount'],
                    'discount_type'       => $item_data['discount_type'],
                    'sale_discount_share' => $item_data['sale_discount_share'] ?? '0.00',
                    'item_cost_price'     => $item_data['cost_price'],
                    'item_unit_price'     => $item_data['price'],
                    'item_location'       => $item_data['item_location'],
                    'print_option'        => $item_data['print_option'],
                    'return_sale_id'      => $item_data['return_sale_id'] ?? null,
                    'return_line'         => $item_data['return_line'] ?? null,
                    'offer_id'            => $item_data['offer_id'] ?? null,
                    'offer_quantity'      => $item_data['offer_quantity'] ?? null,
                    'offer_discount'      => $item_data['offer_discount'] ?? '0.00',
                    'box_kind'            => $item_data['box_kind'] ?? null,
                ];

                $builder = $this->db->table('sales_items');
                $builder->insert($sales_items_data);

                if ($cur_item_info->stock_type == HAS_STOCK && $sale_status == COMPLETED) {    // TODO: === ?
                    // Update stock quantity if item type is a standard stock item and the sale is a standard sale
                    if (! $item_quantity->change_quantity($item_data['item_id'], $item_data['item_location'], -$item_data['quantity'])) {
                        $this->db->transRollback();

                        return -1;
                    }

                    // If an items was deleted but later returned it's restored with this rule
                    if ($cur_item_info->deleted && $item_data['quantity'] < 0) {
                        $item->undelete($item_data['item_id']);
                    }

                    // Inventory Count Details
                    $sale_remarks = 'POS ' . $sale_id;    // TODO: Use string interpolation here.
                    $inv_data     = [
                        'trans_date'      => date('Y-m-d H:i:s'),
                        'trans_items'     => $item_data['item_id'],
                        'trans_user'      => $employee_id,
                        'trans_location'  => $item_data['item_location'],
                        'trans_comment'   => $sale_remarks,
                        'trans_inventory' => -$item_data['quantity'],
                    ];

                    $inventory->insert($inv_data, false);
                }

                $attribute->copy_attribute_links($item_data['item_id'], 'sale_id', $sale_id);
            }

            if ($customer_id == NEW_ENTRY || $customer->taxable) {
                $this->save_sales_tax($sale_id, $sales_taxes[0]);
                $this->save_sales_items_taxes($sale_id, $sales_taxes[1]);
            }

            if ($config['dinner_table_enable']) {
                $dinner_table = model(Dinner_table::class);
                if ($sale_status == COMPLETED) {    // TODO: === ?
                    $dinner_table->release($dinner_table_id);
                } else {
                    $dinner_table->occupy($dinner_table_id);
                }
            }

            $this->db->transComplete();

            return $this->db->transStatus() ? $sale_id : -1;
        } catch (Throwable $exception) {
            log_message('error', 'Sale save failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return -1;
        }
    }

    /**
     * Adds a "contains" filter for a payment type, matching its label in every installed language.
     */
    private function likePaymentType(BaseBuilder $builder, string $column, string $line): void
    {
        $builder->groupStart();

        foreach (get_translated_payment_labels($line) as $label) {
            $builder->orLike($column, $label);
        }

        $builder->groupEnd();
    }

    /**
     * Merges payment summary rows whose types are the same payment saved in different languages.
     *
     * @param list<array<string, mixed>> $payments Rows with payment_type, count and payment_amount.
     *
     * @return list<array<string, mixed>> One row per payment type, labelled in the current language.
     */
    private function mergePaymentTypeLanguages(array $payments): array
    {
        $merged = [];

        foreach ($payments as $payment) {
            $type = localize_payment_type((string) $payment['payment_type']);

            if (! isset($merged[$type])) {
                $merged[$type] = ['payment_type' => $type] + $payment;

                continue;
            }

            $merged[$type]['count'] += $payment['count'];
            $merged[$type]['payment_amount'] += $payment['payment_amount'];
        }

        return array_values($merged);
    }

    /**
     * Checks that sale payment data contains only cash or an internal cash adjustment.
     *
     * @param array<int|string, array<string, mixed>>|null $payments Payment rows to validate.
     */
    private function hasOnlyCashPayments(?array $payments): bool
    {
        foreach ($payments ?? [] as $payment) {
            $payment_type = $payment['payment_type'] ?? null;
            $is_cash      = is_string($payment_type)
                && in_array($payment_type, get_translated_payment_labels('Sales.cash'), true);
            $is_adjustment = is_string($payment_type)
                && in_array($payment_type, get_translated_payment_labels('Sales.cash_adjustment'), true)
                && (int) ($payment['cash_adjustment'] ?? CASH_ADJUSTMENT_FALSE) === CASH_ADJUSTMENT_TRUE;

            if (! $is_cash && ! $is_adjustment) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns a stable hash of the saved content of a held sale.
     */
    public function get_held_sale_version(int $sale_id): ?string
    {
        $sales_table    = $this->db->prefixTable('sales');
        $items_table    = $this->db->prefixTable('sales_items');
        $payments_table = $this->db->prefixTable('sales_payments');
        $rows           = $this->db->query(
            'SELECT 0 AS `record_type`, 0 AS `record_order`, `sale_status`, CAST(`customer_id` AS CHAR) AS `value1`, CAST(`comment` AS CHAR) AS `value2`, CAST(`dinner_table_id` AS CHAR) AS `value3`, CAST(`sale_type` AS CHAR) AS `value4`, CAST(`sale_discount` AS CHAR) AS `value5`, CAST(`sale_discount_type` AS CHAR) AS `value6`, CAST(`invoice_number` AS CHAR) AS `value7`, CAST(`quote_number` AS CHAR) AS `value8`, CAST(`work_order_number` AS CHAR) AS `value9`, NULL AS `value10`, NULL AS `value11`, NULL AS `value12`, NULL AS `value13` FROM `' . $sales_table . '` WHERE `sale_id` = ?'
            . ' UNION ALL SELECT 1, `line`, NULL, CAST(`item_id` AS CHAR), CAST(`line` AS CHAR), CAST(`description` AS CHAR), CAST(`serialnumber` AS CHAR), CAST(`quantity_purchased` AS CHAR), CAST(`discount` AS CHAR), CAST(`discount_type` AS CHAR), CAST(`item_unit_price` AS CHAR), CAST(`item_location` AS CHAR), CAST(`offer_id` AS CHAR), CAST(`offer_quantity` AS CHAR), CAST(`offer_discount` AS CHAR), CAST(`box_kind` AS CHAR) FROM `' . $items_table . '` WHERE `sale_id` = ?'
            . ' UNION ALL SELECT 2, `payment_id`, NULL, CAST(`payment_type` AS CHAR), CAST(`payment_amount` AS CHAR), CAST(`cash_refund` AS CHAR), CAST(`cash_adjustment` AS CHAR), NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL FROM `' . $payments_table . '` WHERE `sale_id` = ?'
            . ' ORDER BY `record_type` ASC, `record_order` ASC',
            [$sale_id, $sale_id, $sale_id],
        )->getResultArray();

        if ($rows === [] || (int) $rows[0]['sale_status'] !== SUSPENDED) {
            return null;
        }

        $content = [[], [], []];

        foreach ($rows as $row) {
            if ((int) $row['record_type'] === 0) {
                foreach (['value1', 'value2', 'value3', 'value4', 'value5', 'value6', 'value7', 'value8', 'value9'] as $field) {
                    $content[0][] = (string) $row[$field];
                }
            } elseif ((int) $row['record_type'] === 1) {
                $line = [];

                foreach (['value1', 'value2', 'value3', 'value4', 'value5', 'value6', 'value7', 'value8', 'value9'] as $field) {
                    $line[] = (string) $row[$field];
                }
                if ($row['value10'] !== null) {
                    foreach (['value10', 'value11', 'value12'] as $field) {
                        $line[] = (string) $row[$field];
                    }
                    if ($row['value13'] !== null) {
                        $line[] = (string) $row['value13'];
                    }
                }
                $content[1][] = $line;
            } elseif ((int) $row['record_type'] === 2) {
                $payment = [];

                foreach (['value1', 'value2', 'value3', 'value4'] as $field) {
                    $payment[] = (string) $row[$field];
                }
                $content[2][] = $payment;
            }
        }

        return hash('sha256', serialize($content));
    }

    /**
     * Checks whether a sale is still held and still matches the version opened by this register.
     */
    public function check_held_sale(int $sale_id, ?string $held_version = null, bool $lock = false): int
    {
        $sales_table = $this->db->prefixTable('sales');
        $sql         = 'SELECT `sale_status` FROM `' . $sales_table . '` WHERE `sale_id` = ?';
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }
        $sale = $this->db->query($sql, [$sale_id]);

        if ($sale === false || $sale->getNumRows() === 0 || (int) $sale->getRow()->sale_status !== SUSPENDED) {
            return self::HELD_SALE_ENDED;
        }

        if ($held_version === null) {
            return 0;
        }

        return hash_equals($held_version, $this->get_held_sale_version($sale_id) ?? '') ? 0 : self::HELD_SALE_CHANGED;
    }

    /**
     * Saves sale tax
     */
    public function save_sales_tax(int $sale_id, array $sales_taxes): void    // TODO: should we return the result of the insert here as a bool?
    {
        $builder = $this->db->table('sales_taxes');

        foreach ($sales_taxes as $line => $sales_tax) {
            $sales_tax['sale_id'] = $sale_id;
            $builder->insert($sales_tax);
        }
    }

    /**
     * Apply customer sales tax if the customer sales tax is enabled
     * The original tax is still supported if the user configures it,
     * but it won't make sense unless it's used exclusively for the purpose
     * of VAT tax which becomes a price component.  VAT taxes must still be reported
     * as a separate tax entry on the invoice.
     */
    public function save_sales_items_taxes(int $sale_id, array $sales_item_taxes): void
    {
        $builder = $this->db->table('sales_items_taxes');

        foreach ($sales_item_taxes as $line => $tax_item) {
            $sales_items_taxes = [
                'sale_id'           => $sale_id,
                'item_id'           => $tax_item['item_id'],
                'line'              => $tax_item['line'],
                'name'              => $tax_item['name'],
                'percent'           => $tax_item['percent'],
                'tax_type'          => $tax_item['tax_type'],
                'rounding_code'     => $tax_item['rounding_code'],
                'cascade_sequence'  => $tax_item['cascade_sequence'],
                'item_tax_amount'   => $tax_item['item_tax_amount'],
                'sales_tax_code_id' => $tax_item['sales_tax_code_id'],
                'tax_category_id'   => $tax_item['tax_category_id'],
                'jurisdiction_id'   => $tax_item['jurisdiction_id'],
            ];

            $builder->insert($sales_items_taxes);
        }
    }

    /**
     * Return the taxes that were charged
     */
    public function get_sales_taxes(int $sale_id): array
    {
        $builder = $this->db->table('sales_taxes');
        $builder->where('sale_id', $sale_id);
        $builder->orderBy('print_sequence', 'asc');

        $query = $builder->get();

        return $query->getResultArray();
    }

    /**
     * Return the taxes applied to a sale for a particular item
     */
    public function get_sales_item_taxes(int $sale_id, int $item_id, ?int $line = null): array
    {
        $builder = $this->db->table('sales_items_taxes');
        $builder->select('item_id, name, percent, tax_type');
        $builder->where('sale_id', $sale_id);
        $builder->where('item_id', $item_id);
        if ($line !== null) {
            $builder->where('line', $line);
        }

        // Return an array of taxes for an item
        return $builder->get()->getResultArray();
    }

    /**
     * Returns the saved, unrounded tax rows of every line in one sale.
     *
     * @return list<array<string, mixed>>
     */
    public function get_saved_item_taxes(int $sale_id): array
    {
        return $this->db->table('sales_items_taxes')->where('sale_id', $sale_id)->get()->getResultArray();
    }

    /**
     * Returns receipt-rounded saved tax allocations for every line in one sale.
     *
     * @return array<int, array<string, mixed>> Saved allocation rows keyed by their result order.
     */
    public function get_saved_tax_allocations(int $sale_id): array
    {
        $sql = Sale_line::sql_saved_tax_allocation(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $this->db->prefixTable('sales_items_taxes'),
            $this->db->prefixTable('sales_taxes'),
            'sales.sale_id = ' . $sale_id,
            totals_decimals(),
        );

        return $this->db->query($sql)->getResultArray();
    }

    /**
     * Deletes list of sales
     *
     * @throws ReflectionException
     */
    public function delete_list(array $sale_ids, int $employee_id, bool $update_inventory = true): bool
    {
        $this->delete_blocked_sale_id = null;
        $sale_ids                     = array_values(array_unique(array_map('intval', $sale_ids)));
        sort($sale_ids, SORT_NUMERIC);
        $ordered_ids = $sale_ids;

        if ($sale_ids !== []) {
            $placeholders       = implode(',', array_fill(0, count($sale_ids), '?'));
            $linked_return_rows = $this->db->query(
                'SELECT DISTINCT `sales_items`.`sale_id` FROM `' . $this->db->prefixTable('sales_items') . '` AS `sales_items`
                 INNER JOIN `' . $this->db->prefixTable('sales') . '` AS `sales` ON `sales`.`sale_id` = `sales_items`.`sale_id`
                 WHERE `sales_items`.`sale_id` IN (' . $placeholders . ') AND `sales_items`.`return_sale_id` IN (' . $placeholders . ')
                   AND `sales`.`sale_status` = ?',
                array_merge($sale_ids, $sale_ids, [COMPLETED]),
            )->getResultArray();
            $return_ids = array_map('intval', array_column($linked_return_rows, 'sale_id'));
            sort($return_ids, SORT_NUMERIC);
            $ordered_ids = array_values(array_unique(array_merge($return_ids, array_diff($sale_ids, $return_ids))));
        }

        $item_quantity = model(Item_quantity::class);
        if (! $item_quantity->begin_stock_transaction()) {
            return false;
        }

        // One transaction deletes the whole list, so take all of its locks up front: sales first, newest first like a return and its receipt, then items.
        if ($ordered_ids !== []) {
            $locked_ids = array_map('intval', $ordered_ids);
            $locked     = $this->db->query('SELECT `sale_id` FROM `' . $this->db->prefixTable('sales') . '` WHERE `sale_id` IN ? ORDER BY `sale_id` DESC FOR UPDATE', [$locked_ids]);
            $lines      = $this->db->table('sales_items')->select('item_id')->whereIn('sale_id', $locked_ids)->get()->getResultArray();
            if ($locked === false || model(Item::class)->lock_items(array_column($lines, 'item_id')) === false) {
                $this->db->transRollback();

                return false;
            }
        }

        foreach ($ordered_ids as $sale_id) {
            if (! $this->delete($sale_id, false, $update_inventory, $employee_id)) {
                $this->db->transRollback();

                return false;
            }
        }

        $this->db->transComplete();

        return $this->db->transStatus();
    }

    public function get_delete_blocked_sale_id(): ?int
    {
        return $this->delete_blocked_sale_id;
    }

    /**
     * Restores list of sales
     */
    public function restore_list(array $sale_ids, int $employee_id, bool $update_inventory = true): bool    // TODO: $update_inventory is never used in the function.
    {
        // Each restore is logged in the same transaction; nothing is restored if a line cannot be written (#389).
        $this->db->transStart();

        foreach ($sale_ids as $sale_id) {
            $snapshot = $this->audit_snapshot((int) $sale_id, false);
            if ($snapshot === null || $snapshot['sale_status'] !== CANCELED) {
                continue;
            }
            $this->update_sale_status($sale_id, SUSPENDED);
            if (! $this->write_sale_audit('restore', (int) $sale_id, $employee_id, ['sale_status' => CANCELED], ['sale_status' => SUSPENDED])) {
                $this->db->transRollback();

                return false;
            }
        }

        $this->db->transComplete();

        return $this->db->transStatus();
    }

    /**
     * Delete sale.  Hard deletes are not supported for sales transactions.
     * When a sale is "deleted" it is simply changed to a status of canceled.
     * However, if applicable the inventory still needs to be updated
     *
     * @param mixed|null $sale_id
     * @param mixed|null $employee_id
     *
     * @throws ReflectionException
     */
    public function delete($sale_id = null, bool $purge = false, bool $update_inventory = true, $employee_id = null): bool
    {
        try {
            // Start a transaction to assure data integrity
            $item_quantity = model(Item_quantity::class);
            $item_quantity->begin_stock_transaction();

            // Lock the sale first so a concurrent delete cannot restore its stock twice.
            $sales_table = $this->db->prefixTable('sales');
            $sale        = $this->db->query('SELECT `sale_status` FROM `' . $sales_table . '` WHERE `sale_id` = ? FOR UPDATE', [$sale_id]);

            if ($sale === false || $sale->getNumRows() === 0) {
                $this->db->transRollback();

                return false;
            }

            $sale_status = (int) $sale->getRow()->sale_status;

            // A sale already cancelled has nothing left to delete, so no audit line is written for it (#389).
            if ($sale_status === CANCELED) {
                $this->db->transComplete();

                return true;
            }

            $linked_return = $this->db->table('sales_items AS sales_items')
                ->select('sales_items.sale_id')
                ->join('sales AS sales', 'sales.sale_id = sales_items.sale_id')
                ->where('sales_items.return_sale_id', $sale_id)
                ->where('sales.sale_status', COMPLETED)
                ->limit(1)
                ->get()
                ->getRow();
            if ($sale_status === COMPLETED && $linked_return !== null) {
                $this->delete_blocked_sale_id = (int) $sale_id;
                $this->db->transRollback();

                return false;
            }

            $sales_items_table = $this->db->prefixTable('sales_items');
            $items_result      = $this->db->query('SELECT * FROM `' . $sales_items_table . '` WHERE `sale_id` = ? ORDER BY `item_id` ASC, `item_location` ASC, `line` ASC', [$sale_id]);

            if ($items_result === false) {
                $this->db->transRollback();

                return false;
            }

            $items = $items_result->getResultArray();
            $item  = model(Item::class);

            if ($update_inventory && $sale_status == COMPLETED) {
                $locked_items = $item->lock_items(array_column($items, 'item_id'));

                if ($locked_items === false || count($locked_items) !== count(array_unique(array_column($items, 'item_id')))) {
                    $this->db->transRollback();

                    return false;
                }

                // Defect, not all item deletions will be undone?
                // Get array with all the items involved in the sale to update the inventory tracking
                $inventory = model('Inventory');

                foreach ($items as $item_data) {
                    $cur_item_info = $locked_items[(int) $item_data['item_id']];

                    if ($cur_item_info->stock_type == HAS_STOCK) {
                        // Create query to update inventory tracking
                        $inv_data = [
                            'trans_date'      => date('Y-m-d H:i:s'),
                            'trans_items'     => $item_data['item_id'],
                            'trans_user'      => $employee_id,
                            'trans_comment'   => 'Deleting sale ' . $sale_id,
                            'trans_location'  => $item_data['item_location'],
                            'trans_inventory' => $item_data['quantity_purchased'],
                        ];
                        // Update inventory
                        $inventory->insert($inv_data, false);

                        // Update quantities
                        if (! $item_quantity->change_quantity($item_data['item_id'], $item_data['item_location'], $item_data['quantity_purchased'])) {
                            $this->db->transRollback();

                            return false;
                        }
                    }
                }
            }

            // The audit line keeps what was deleted, who deleted it and from which PC (#389).
            $snapshot = $this->audit_snapshot((int) $sale_id);
            $this->update_sale_status($sale_id, CANCELED);

            $auditor = (int) ($employee_id ?? session('person_id'));
            if ($snapshot === null || ! $this->write_sale_audit('delete', (int) $sale_id, $auditor, $snapshot, ['sale_status' => CANCELED])) {
                $this->db->transRollback();

                return false;
            }

            // Execute transaction
            $this->db->transComplete();

            return $this->db->transStatus();
        } catch (Throwable $exception) {
            log_message('error', 'Sale delete failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return false;
        }
    }

    /**
     * Gets sale item
     */
    public function get_sale_items(int $sale_id): ResultInterface
    {
        $builder = $this->db->table('sales_items');
        $builder->where('sale_id', $sale_id);

        return $builder->get();
    }

    /**
     * Gets saved kitchen ticket lines, including item category, in their original sale order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_kitchen_ticket_lines(int $sale_id): array
    {
        $item    = model(Item::class);
        $builder = $this->db->table('sales_items AS sales_items');
        $builder->select('sales_items.line, sales_items.quantity_purchased, sales_items.description, items.category, ' . $item->get_item_name('name'));
        $builder->join('items AS items', 'sales_items.item_id = items.item_id');
        $builder->where('sales_items.sale_id', $sale_id);
        $builder->orderBy('sales_items.line', 'asc');

        return $builder->get()->getResultArray();
    }

    /**
     * Returns ordered sale lines, including their saved offer and box terms, for receipts and invoices.
     */
    public function get_sale_items_ordered(int $sale_id): ResultInterface
    {
        $config = config(OSPOS::class)->settings;
        $item   = model(Item::class);

        $builder = $this->db->table('sales_items AS sales_items');
        $builder->select('
            sales_items.sale_id,
            sales_items.item_id,
            sales_items.description,
            serialnumber,
            line,
            quantity_purchased,
            item_cost_price,
            item_unit_price,
            discount,
            discount_type,
            sale_discount_share,
            offer_id,
            offer_quantity,
            offer_discount,
            box_kind,
            item_location,
            print_option,
            return_sale_id,
            return_line,
            ' . $item->get_item_name('name') . ',
            category,
            item_type,
            stock_type');
        $builder->join('items AS items', 'sales_items.item_id = items.item_id');
        $builder->where('sales_items.sale_id', $sale_id);

        // Entry sequence (this will render kits in the expected sequence)
        if ($config['line_sequence'] == '0') {    // TODO: Replace these with constants and this should be converted to a switch.
            $builder->orderBy('line', 'asc');
        }
        // Group by Stock Type (nonstock first - type 1, stock next - type 0)
        elseif ($config['line_sequence'] == '1') {
            $builder->orderBy('stock_type', 'desc');
            $builder->orderBy('sales_items.description', 'asc');
            $builder->orderBy('items.name', 'asc');
            $builder->orderBy('items.qty_per_pack', 'asc');
        }
        // Group by Item Category
        elseif ($config['line_sequence'] == '2') {
            $builder->orderBy('category', 'asc');
            $builder->orderBy('sales_items.description', 'asc');
            $builder->orderBy('items.name', 'asc');
            $builder->orderBy('items.qty_per_pack', 'asc');
        }
        // Group by entry sequence in descending sequence (the Standard)
        else {
            $builder->orderBy('line', 'desc');
        }

        return $builder->get();
    }

    /**
     * Gets one original sale line used by a linked return.
     */
    public function get_return_original_line(int $sale_id, int $line): ?object
    {
        return $this->db->table('sales_items')
            ->where('sale_id', $sale_id)
            ->where('line', $line)
            ->get()
            ->getRow();
    }

    /**
     * Returns the saved whole-sale discount entry with the saved pound rate and total.
     */
    public function get_sale_discount_data(int $sale_id): array
    {
        $builder = $this->db->table('sales');
        $builder->select('sale_discount, sale_discount_type, lbp_exchange_rate, lbp_total');
        $builder->where('sale_id', $sale_id);

        return $builder->get()->getRowArray() ?? ['sale_discount' => null, 'sale_discount_type' => null, 'lbp_exchange_rate' => null, 'lbp_total' => null];
    }

    /**
     * Gets sale payments
     */
    public function get_sale_payments(int $sale_id): ResultInterface
    {
        $builder = $this->db->table('sales_payments');
        $builder->where('sale_id', $sale_id);

        return $builder->get();
    }

    /**
     * Gets sale payment options
     */
    public function get_payment_options(bool $giftcard = true, bool $reward_points = true): array
    {
        $payments = get_payment_options();

        if ($giftcard) {
            $payments[lang('Sales.giftcard')] = lang('Sales.giftcard');
        }

        if ($reward_points) {
            $payments[lang('Sales.rewards')] = lang('Sales.rewards');
        }
        $sale_lib = new Sale_lib();
        if ($sale_lib->get_mode() == 'sale_work_order') {
            $payments[lang('Sales.cash_deposit')]   = lang('Sales.cash_deposit');
            $payments[lang('Sales.credit_deposit')] = lang('Sales.credit_deposit');
        }

        return $payments;
    }

    /**
     * Gets sale customer name
     */
    public function get_customer(int $sale_id): object
    {
        $customer = model(Customer::class);

        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        return $customer->get_info($builder->get()->getRow()->customer_id);
    }

    /**
     * Gets sale employee name
     */
    public function get_employee(int $sale_id): object
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        $employee = model(Employee::class);

        return $employee->get_info($builder->get()->getRow()->employee_id);
    }

    /**
     * Checks if quote number exists
     */
    public function check_quote_number_exists(string $quote_number, string $sale_id = ''): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('quote_number', $quote_number);

        if (! empty($sale_id)) {
            $builder->where('sale_id !=', $sale_id);
        }

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    /**
     * Checks if invoice number exists
     */
    public function check_invoice_number_exists(string $invoice_number, string $sale_id = ''): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number', $invoice_number);

        if (! empty($sale_id)) {
            $builder->where('sale_id !=', $sale_id);
        }

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    /**
     * Checks if work order number exists
     */
    public function check_work_order_number_exists(string $work_order_number, string $sale_id = ''): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number', $work_order_number);
        if (! empty($sale_id)) {
            $builder->where('sale_id !=', $sale_id);
        }

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    /**
     * Gets Giftcard value
     */
    public function get_giftcard_value(string $giftcardNumber): float
    {
        $giftcard = model(Giftcard::class);

        if (! $giftcard->exists($giftcard->get_giftcard_id($giftcardNumber))) {    // TODO: camelCase is used here for the variable name but we are using _ everywhere else. CI4 moved to camelCase... we should pick one and do that.
            return 0;
        }

        $builder = $this->db->table('giftcards');
        $builder->where('giftcard_number', $giftcardNumber);

        return $builder->get()->getRow()->value;
    }

    /**
     * Creates sales report rows with item, offer, tax, paid-cent total, cost, profit, and saved box pack values.
     */
    public function create_temp_table(array $inputs): void
    {
        $config = config(OSPOS::class)->settings;

        if (empty($inputs['sale_id'])) {
            if (empty($config['date_or_time_format'])) {    // TODO: This needs to be replaced with Ternary notation
                $where = 'DATE(sales.sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']);
            } else {
                $where = 'sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
            }
        } else {
            $where = 'sales.sale_id = ' . $this->db->escape($inputs['sale_id']);
        }

        $decimals = totals_decimals();

        $paid_lines = Sale_line::sql_paid_lines(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $where,
            $decimals,
        );

        $sale_price = 'paid_lines.paid';

        $sale_cost = Sale_line::sql_cost_expression(! empty($config['receiving_cost_includes_vat'] ?? false));

        $tax             = 'IFNULL(SUM(sales_items_taxes.tax), 0)';
        $sales_tax       = 'IFNULL(SUM(sales_items_taxes.sales_tax), 0)';
        $internal_tax    = 'IFNULL(SUM(sales_items_taxes.internal_tax), 0)';
        $adjustment_line = 'COALESCE(payments.sale_cash_adjustment, 0) <> 0 AND sales_items.line = (SELECT MIN(adjustment_line.line) FROM ' . $this->db->prefixTable('sales_items') . ' AS adjustment_line WHERE adjustment_line.sale_id = sales.sale_id)';
        $cash_adjustment = 'IFNULL(SUM(CASE WHEN ' . $adjustment_line . ' THEN payments.sale_cash_adjustment ELSE 0 END), 0)';

        $sale_subtotal = "ROUND(SUM({$sale_price}), {$decimals}) - {$internal_tax} + {$cash_adjustment}";
        $sale_total    = "ROUND(SUM({$sale_price}), {$decimals}) + {$sales_tax} + {$cash_adjustment}";

        $tax_allocation = Sale_line::sql_saved_tax_allocation(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $this->db->prefixTable('sales_items_taxes'),
            $this->db->prefixTable('sales_taxes'),
            $where,
            $decimals,
        );

        // Create a temporary table to contain the receipt-rounded tax allocated to each sale item.
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_items_taxes_temp') .
            ' (INDEX(sale_id), INDEX(item_id)) ENGINE=MEMORY
            (
                SELECT allocated.sale_id AS sale_id,
                    allocated.item_id AS item_id,
                    allocated.line AS line,
                    SUM(allocated.tax_amount) AS tax,
                    SUM(allocated.percent) AS percent,
                    SUM(CASE WHEN allocated.tax_type = 0 THEN allocated.tax_amount ELSE 0 END) AS internal_tax,
                    SUM(CASE WHEN allocated.tax_type = 1 THEN allocated.tax_amount ELSE 0 END) AS sales_tax
                FROM (' . $tax_allocation . ') AS allocated
                GROUP BY allocated.sale_id, allocated.item_id, allocated.line
            )';

        $this->db->query($sql);

        // Create a temporary table to contain all the payment types and amount
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_payments_temp') .
            ' (PRIMARY KEY(sale_id), INDEX(sale_id))
            (
                SELECT payments.sale_id AS sale_id,
                    SUM(CASE WHEN payments.cash_adjustment = 0 THEN payments.payment_amount ELSE 0 END) AS sale_payment_amount,
                    SUM(CASE WHEN payments.cash_adjustment = 1 THEN payments.payment_amount ELSE 0 END) AS sale_cash_adjustment,
                    SUM(payments.cash_refund) AS sale_cash_refund,
                    GROUP_CONCAT(CONCAT(payments.payment_type, " ", (payments.payment_amount - payments.cash_refund)) SEPARATOR ", ") AS payment_type
                FROM ' . $this->db->prefixTable('sales_payments') . ' AS payments
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales
                    ON sales.sale_id = payments.sale_id
                WHERE ' . $where . '
                GROUP BY payments.sale_id
            )';

        $this->db->query($sql);
        $item = model(Item::class);
        $sql  = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_items_temp') .
            ' (INDEX(sale_date), INDEX(sale_time), INDEX(sale_id))
            (
                SELECT
                    MAX(DATE(sales.sale_time)) AS sale_date,
                    MAX(sales.sale_time) AS sale_time,
                    sales.sale_id AS sale_id,
                    MAX(sales.sale_status) AS sale_status,
                    MAX(sales.sale_type) AS sale_type,
                    MAX(sales.lbp_total) AS lbp_total,
                    MAX(sales.comment) AS comment,
                    MAX(sales.invoice_number) AS invoice_number,
                    MAX(sales.quote_number) AS quote_number,
                    MAX(sales.customer_id) AS customer_id,
                    MAX(CONCAT(customer_p.first_name, " ", customer_p.last_name)) AS customer_name,
                    MAX(customer_p.first_name) AS customer_first_name,
                    MAX(customer_p.last_name) AS customer_last_name,
                    MAX(customer_p.email) AS customer_email,
                    MAX(customer_p.comments) AS customer_comments,
                    MAX(customer.company_name) AS customer_company_name,
                    MAX(sales.employee_id) AS employee_id,
                    MAX(CONCAT(employee.first_name, " ", employee.last_name)) AS employee_name,
                    items.item_id AS item_id,
                    MAX(' . $item->get_item_name() . ") AS name,
                    MAX(items.item_number) AS item_number,
                    MAX(items.category) AS category,
                    MAX(items.supplier_id) AS supplier_id,
                    MAX(sales_items.quantity_purchased) AS quantity_purchased,
                    MAX(sales_items.item_cost_price) AS item_cost_price,
                    MAX(sales_items.item_unit_price) AS item_unit_price,
                    MAX(sales_items.discount) AS discount,
                    MAX(sales_items.offer_id) AS offer_id,
                    MAX(sales_items.offer_quantity) AS offer_quantity,
                    MAX(sales_items.box_kind) AS box_kind,
                    sales_items.discount_type AS discount_type,
                    sales_items.line AS line,
                    MAX(sales_items.serialnumber) AS serialnumber,
                    MAX(sales_items.item_location) AS item_location,
                    MAX(sales_items.description) AS description,
                    MAX(payments.payment_type) AS payment_type,
                    MAX(payments.sale_payment_amount) AS sale_payment_amount,

                    {$sale_subtotal} AS subtotal,
                    {$tax} AS tax,
                    {$sale_total} AS total,
                    {$sale_cost} AS cost,
                    ({$sale_subtotal} - {$sale_cost}) AS profit
                    " . '
                FROM ' . $this->db->prefixTable('sales_items') . ' AS sales_items
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales
                    ON sales_items.sale_id = sales.sale_id
                INNER JOIN (' . $paid_lines . ') AS paid_lines
                    ON sales_items.sale_id = paid_lines.sale_id AND sales_items.item_id = paid_lines.item_id AND sales_items.line = paid_lines.line
                INNER JOIN ' . $this->db->prefixTable('items') . ' AS items
                    ON sales_items.item_id = items.item_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('sales_payments_temp') . ' AS payments
                    ON sales_items.sale_id = payments.sale_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('suppliers') . ' AS supplier
                    ON items.supplier_id = supplier.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('people') . ' AS customer_p
                    ON sales.customer_id = customer_p.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('customers') . ' AS customer
                    ON sales.customer_id = customer.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('people') . ' AS employee
                    ON sales.employee_id = employee.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('sales_items_taxes_temp') . ' AS sales_items_taxes
                    ON sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line
                WHERE ' . $where . '
                GROUP BY sale_id, item_id, line
            )';

        $this->db->query($sql);
    }

    /**
     * Retrieves all sales that are in a suspended state
     */
    public function get_all_suspended(?int $customer_id = null): array
    {
        if ($customer_id == NEW_ENTRY) {
            $query = $this->db->query("SELECT sale_id, case when sale_type = '" . SALE_TYPE_QUOTE . "' THEN quote_number WHEN sale_type = '" . SALE_TYPE_WORK_ORDER . "' THEN work_order_number else sale_id end as doc_id, sale_id as suspended_sale_id, sale_status, sale_time, dinner_table_id, customer_id, employee_id, comment FROM "
                . $this->db->prefixTable('sales') . ' where sale_status = ' . SUSPENDED);
        } else {
            $query = $this->db->query("SELECT sale_id, case when sale_type = '" . SALE_TYPE_QUOTE . "' THEN quote_number WHEN sale_type = '" . SALE_TYPE_WORK_ORDER . "' THEN work_order_number else sale_id end as doc_id, sale_status, sale_time, dinner_table_id, customer_id, employee_id, comment FROM "
                . $this->db->prefixTable('sales') . ' where sale_status = ' . SUSPENDED . ' AND customer_id = ' . $customer_id);
        }

        return $query->getResultArray() ?: [];
    }

    /**
     * Gets the dinner table for the selected sale
     */
    public function get_dinner_table(int $sale_id)    // TODO: this is returning null or the table_id.  We can keep it this way but multiple return types can't be declared until PHP 8.x
    {
        if ($sale_id == NEW_ENTRY) {
            return null;
        }

        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        return $builder->get()->getRow()->dinner_table_id;
    }

    /**
     * Gets the sale type for the selected sale
     */
    public function get_sale_type(int $sale_id)
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        return $builder->get()->getRow()->sale_type;
    }

    /**
     * Gets the sale status for the selected sale
     */
    public function get_sale_status(int $sale_id): int
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        return $builder->get()->getRow()->sale_status;
    }

    public function update_sale_status(int $sale_id, int $sale_status): void
    {
        $builder = $this->db->table('sales');

        $builder->where('sale_id', $sale_id);
        $builder->update(['sale_status' => $sale_status]);
    }

    /**
     * Gets the quote_number for the selected sale
     */
    public function get_quote_number(int $sale_id): ?string
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        $row = $builder->get()->getRow();

        if ($row != null) {
            return $row->quote_number;
        }

        return null;
    }

    /**
     * Gets the work order number for the selected sale
     */
    public function get_work_order_number(int $sale_id): ?string
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        $row = $builder->get()->getRow();

        if ($row != null) {    // TODO: === ?
            return $row->work_order_number;
        }

        return null;
    }

    /**
     * Gets the quote_number for the selected sale
     */
    public function get_comment(int $sale_id): ?string
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);

        $row = $builder->get()->getRow();

        if ($row != null) {    // TODO: === ?
            return $row->comment;
        }

        return null;
    }

    /**
     * Gets total of suspended invoices rows
     */
    public function get_suspended_invoice_count(): int
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number IS NOT NULL');
        $builder->where('sale_status', SUSPENDED);

        return $builder->countAllResults();
    }

    /**
     * Cancels a held sale. With an employee, an audit line keeps the cancelled sale, in the same transaction (#389).
     */
    public function delete_suspended_sale(int $sale_id, ?string $held_version = null, ?int $dinner_table_id = null, ?int $employee_id = null): int
    {
        try {
            $item_quantity = model(Item_quantity::class);
            if (! $item_quantity->begin_stock_transaction()) {
                return -1;
            }

            $held_check = $this->check_held_sale($sale_id, $held_version, true);
            if ($held_check != 0) {
                $this->db->transRollback();

                return $held_check;
            }

            $config = config(OSPOS::class)->settings;
            if ($config['dinner_table_enable']) {
                $dinner_table_id ??= $this->get_dinner_table($sale_id);
                if ($dinner_table_id !== null && ! model(Dinner_table::class)->release($dinner_table_id)) {
                    $this->db->transRollback();

                    return -1;
                }
            }

            $snapshot = $employee_id === null ? null : $this->audit_snapshot($sale_id);
            $this->update_sale_status($sale_id, CANCELED);

            if ($employee_id !== null && ($snapshot === null || ! $this->write_sale_audit('cancel_held', $sale_id, $employee_id, $snapshot, ['sale_status' => CANCELED]))) {
                $this->db->transRollback();

                return -1;
            }

            $this->db->transComplete();

            return $this->db->transStatus() ? 0 : -1;
        } catch (Throwable $exception) {
            log_message('error', 'Suspended sale delete failed: ' . $exception->getMessage());
            $this->db->transRollback();

            return -1;
        }
    }

    /**
     * This clears the sales detail for a given sale_id before the detail is re-saved.
     * This allows us to reuse the same sale_id
     */
    public function clear_suspended_sale_detail(int $sale_id): bool
    {
        $this->db->transStart();
        $config = config(OSPOS::class)->settings;

        if ($config['dinner_table_enable']) {
            $dinner_table    = model(Dinner_table::class);
            $dinner_table_id = $this->get_dinner_table($sale_id);
            $dinner_table->release($dinner_table_id);
        }

        $builder = $this->db->table('sales_payments');
        $builder->delete(['sale_id' => $sale_id]);

        $builder = $this->db->table('sales_items_taxes');
        $builder->delete(['sale_id' => $sale_id]);

        $builder = $this->db->table('sales_items');
        $builder->delete(['sale_id' => $sale_id]);

        $builder = $this->db->table('sales_taxes');
        $builder->delete(['sale_id' => $sale_id]);

        $this->db->transComplete();

        return $this->db->transStatus();
    }

    /**
     * Gets suspended sale info
     */
    public function get_suspended_sale_info(int $sale_id): ResultInterface
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $sale_id);
        $builder->join('people', 'people.person_id = sales.customer_id', 'LEFT');
        $builder->where('sale_status', SUSPENDED);

        return $builder->get();
    }

    private function save_customer_rewards(int $customer_id, int $sale_id, float $total_amount, float $total_amount_used): void
    {
        $config = config(OSPOS::class)->settings;

        if (! empty($customer_id) && $config['customer_reward_enable']) {
            $customer         = model(Customer::class);
            $customer_rewards = model(Customer_rewards::class);
            $rewards          = model(Rewards::class);

            $package_id = $customer->get_info($customer_id)->package_id;

            if (! empty($package_id)) {
                $points_percent      = $customer_rewards->get_points_percent($package_id);
                $points              = $customer->get_info($customer_id)->points;
                $points              = ($points == null ? 0 : $points);
                $points_percent      = ($points_percent == null ? 0 : $points_percent);
                $total_amount_earned = ($total_amount * $points_percent / 100);
                $points += $total_amount_earned;

                $customer->update_reward_points_value($customer_id, $points);

                $rewards_data = ['sale_id' => $sale_id, 'earned' => $total_amount_earned, 'used' => $total_amount_used];

                $rewards->save_value($rewards_data);
            }
        }
    }

    /**
     * Creates a temporary table to store the sales_payments data
     *
     * @return array
     */
    private function create_temp_table_sales_payments_data(string $where): void
    {
        $builder = $this->db->table('sales_payments AS payments');
        $builder->select([
            'payments.sale_id',
            'SUM(CASE WHEN `payments`.`cash_adjustment` = 0 THEN `payments`.`payment_amount` ELSE 0 END) AS sale_payment_amount',
            'SUM(CASE WHEN `payments`.`cash_adjustment` = 1 THEN `payments`.`payment_amount` ELSE 0 END) AS sale_cash_adjustment',
            'GROUP_CONCAT(CONCAT(`payments`.`payment_type`, " ", (`payments`.`payment_amount` - `payments`.`cash_refund`)) SEPARATOR ", ") AS payment_type',
        ]);
        $builder->join('sales', 'sales.sale_id = payments.sale_id', 'inner');
        $builder->where($where);
        $builder->groupBy('payments.sale_id');

        $sub_query = $builder->getCompiledSelect();
        log_message('error', $sub_query);

        $this->db->query('CREATE TEMPORARY TABLE IF NOT EXISTS '
            . $this->db->prefixTable('sales_payments_temp')
            . ' (PRIMARY KEY(`sale_id`), INDEX(`sale_id`)) AS (' . $sub_query . ')');
    }

    /**
     * Temporary table to store the sales_items_taxes data
     *
     * @return BaseBuilder
     */
    private function create_temp_table_sales_items_taxes_data(string $where): void
    {
        $decimals  = totals_decimals();
        $where     = str_replace($this->db->getPrefix() . 'sales.', 'sales.', $where);
        $sub_query = Sale_line::sql_saved_tax_allocation(
            $this->db->prefixTable('sales'),
            $this->db->prefixTable('sales_items'),
            $this->db->prefixTable('sales_items_taxes'),
            $this->db->prefixTable('sales_taxes'),
            $where,
            $decimals,
        );

        $this->db->query('CREATE TEMPORARY TABLE IF NOT EXISTS '
            . $this->db->prefixTable('sales_items_taxes_temp')
            . ' (INDEX(sale_id), INDEX(item_id)) ENGINE=MEMORY AS (
                SELECT allocated.sale_id, allocated.item_id, allocated.line,
                    SUM(allocated.tax_amount) AS tax,
                    SUM(allocated.percent) AS percent,
                    SUM(CASE WHEN allocated.tax_type = 0 THEN allocated.tax_amount ELSE 0 END) AS internal_tax,
                    SUM(CASE WHEN allocated.tax_type = 1 THEN allocated.tax_amount ELSE 0 END) AS sales_tax
                FROM (' . $sub_query . ') AS allocated
                GROUP BY allocated.sale_id, allocated.item_id, allocated.line
            )', );
    }

    private function add_filters_to_query(string $search, array $filters, BaseBuilder $builder): void
    {
        if (! empty($search)) {    // TODO: this is duplicated code.  We should think about refactoring out a method
            if ($filters['is_valid_receipt']) {
                $pieces = explode(' ', $search);
                $builder->where('sales.sale_id', $pieces[1]);
            } else {
                $builder->groupStart();
                // Customer last name
                $builder->like('customer_p.last_name', $search);
                // Customer first name
                $builder->orLike('customer_p.first_name', $search);
                // Customer first and last name
                $builder->orLike('CONCAT(customer_p.first_name, " ", customer_p.last_name)', $search);
                // Customer company name
                $builder->orLike('customer.company_name', $search);
                $builder->groupEnd();
            }
        }

        if ($filters['location_id'] != 'all') {
            $builder->where('sales_items.item_location', $filters['location_id']);
        }

        if ($filters['selected_customer'] != false) {
            $sale_lib = new Sale_lib();
            $builder->where('sales.customer_id', $sale_lib->get_customer());
        }

        if ($filters['only_invoices']) {
            $builder->where('sales.invoice_number IS NOT NULL');
        }

        if ($filters['only_cash']) {
            $builder->groupStart();
            $this->likePaymentType($builder, 'payments.payment_type', 'Sales.cash');
            $builder->orWhere('payments.payment_type IS NULL');
            $builder->groupEnd();
        }

        if ($filters['only_creditcard']) {
            $this->likePaymentType($builder, 'payments.payment_type', 'Sales.credit');
        }

        if ($filters['only_due']) {
            $this->likePaymentType($builder, 'payments.payment_type', 'Sales.due');
        }

        if ($filters['only_check']) {
            $this->likePaymentType($builder, 'payments.payment_type', 'Sales.check');
        }
    }
}
