<?php

use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Item_taxes;
use App\Models\Tax_category;
use CodeIgniter\Database\ResultInterface;
use Config\OSPOS;

/**
 * Tabular views helper
 */

/**
 * Basic tabular headers function
 */
function transform_headers_readonly(array $headers): string
{
    $result = [];

    foreach ($headers as $key => $value) {
        $result[] = ['field' => $key, 'title' => $value, 'sortable' => $value != '', 'switchable' => ! preg_match('(^$|&nbsp)', $value)];
    }

    return json_encode($result);
}

/**
 * Returns the table columns as JSON. Names and phone numbers are shown as typed; links, pictures and icons stay HTML.
 * A column with `forceHide` stays on screen but is left out of exports.
 */
function transform_headers(array $headers, bool $readonly = false, bool $editable = true): string    // TODO: $array needs to be refactored to a new name.  Perhaps $headers?
{
    $result = [];

    if (! $readonly) {
        $headers = array_merge([['checkbox' => 'select', 'sortable' => false]], $headers);
    }

    if ($editable) {
        $headers[] = ['edit' => ''];
    }

    foreach ($headers as $element) {    // TODO: This might be clearer to refactor this to `foreach($headers as $header)`
        reset($element);
        $result[] = [
            'field'      => key($element),
            'title'      => current($element),
            'switchable' => $element['switchable'] ?? ! preg_match('(^$|&nbsp)', current($element)),
            'escape'     => ! preg_match('/(edit|email|messages|item_pic|note)/', key($element)) && ! (isset($element['escape']) && ! $element['escape']),
            'sortable'   => $element['sortable'] ?? current($element) != '',
            'checkbox'   => $element['checkbox'] ?? false,
            'class'      => isset($element['checkbox']) || preg_match('(^$|&nbsp)', current($element)) ? 'print_hide' : '',
            'sorter'     => $element['sorter'] ?? '',
        ] + (isset($element['forceHide']) ? ['forceHide' => $element['forceHide']] : []);
    }

    return json_encode($result);
}

function sales_headers(): array
{
    return [
        ['sale_id' => lang('Common.id')],
        ['sale_time'       => lang('Sales.sale_time')],
        ['employee_name'   => lang('Reports.user')],
        ['amount_due'      => lang('Sales.amount_due')],
        ['amount_tendered' => lang('Sales.amount_tendered')],
        ['change_due'      => lang('Sales.change_due')],
        ['payment_type'    => lang('Sales.payment_type')],
    ];
}

/**
 * Get the header for the sales tabular view
 */
function get_sales_manage_table_headers(): string
{
    $headers = sales_headers();
    $config  = config(OSPOS::class)->settings;

    if ($config['invoice_enable']) {
        $headers[] = ['invoice_number' => lang('Sales.invoice_number')];
        $headers[] = ['invoice' => '', 'sortable' => false, 'escape' => false];
    }

    $headers[] = ['receipt' => '', 'sortable' => false, 'escape' => false];

    return transform_headers($headers, false, can_edit_completed_sales());
}

/**
 * Tells whether the logged-in employee may change a completed sale: `sales_delete`, the grant the server checks (#387).
 */
function can_edit_completed_sales(): bool
{
    return model(Employee::class)->has_grant('sales_delete', session('person_id'));
}

/**
 * Gets a sales row with the employee name shown as typed.
 */
function get_sale_data_row(object $sale): array
{
    $uri        = current_url(true);
    $controller = $uri->getSegment(1);

    $row = [
        'sale_id'         => $sale->sale_id,
        'sale_time'       => to_datetime(strtotime($sale->sale_time)),
        'employee_name'   => html_entity_decode((string) $sale->employee_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'amount_due'      => to_currency($sale->amount_due),
        'amount_tendered' => to_currency($sale->amount_tendered),
        'change_due'      => to_currency($sale->change_due),
        'payment_type'    => localize_payment_type_summary((string) $sale->payment_type),
    ];

    $config = config(OSPOS::class)->settings;

    if ($config['invoice_enable']) {
        $row['invoice_number'] = $sale->invoice_number;
        $row['invoice']        = empty($sale->invoice_number)
            ? '-'
            : anchor(
                "{$controller}/invoice/{$sale->sale_id}",
                '<span class="glyphicon glyphicon-list-alt"></span>',
                ['title' => lang('Sales.show_invoice')],
            );
    }

    $row['receipt'] = anchor(
        "{$controller}/receipt/{$sale->sale_id}",
        '<span class="glyphicon glyphicon-usd"></span>',
        ['title' => lang('Sales.show_receipt')],
    );
    $row['edit'] = ! can_edit_completed_sales() ? '' : anchor(
        "{$controller}/edit/{$sale->sale_id}",
        '<span class="glyphicon glyphicon-edit"></span>',
        [
            'class'           => 'modal-dlg print_hide',
            'data-btn-delete' => lang('Common.delete'),
            'data-btn-submit' => lang('Common.submit'),
            'title'           => lang(ucfirst($controller) . '.update'),
        ],
    );

    return $row;
}

/**
 * Get the html data last row for the sales
 */
function get_sale_data_last_row(ResultInterface $sales): array
{
    $decimals            = totals_decimals();
    $sum_amount_due      = '0';
    $sum_amount_tendered = '0';
    $sum_change_due      = '0';

    foreach ($sales->getResult() as $sale) {
        $sum_amount_due      = bcadd($sum_amount_due, (string) ($sale->amount_due ?? '0'), $decimals);
        $sum_amount_tendered = bcadd($sum_amount_tendered, (string) ($sale->amount_tendered ?? '0'), $decimals);
        $sum_change_due      = bcadd($sum_change_due, (string) ($sale->change_due ?? '0'), $decimals);
    }

    return [
        'sale_id'         => '-',
        'sale_time'       => lang('Sales.total'),
        'amount_due'      => to_currency($sum_amount_due),
        'amount_tendered' => to_currency($sum_amount_tendered),
        'change_due'      => to_currency($sum_change_due),
    ];
}

/**
 * Get the sales payments summary
 */
function get_sales_manage_payments_summary(array $payments): string
{
    $table = '<div id="report_summary">';
    $total = 0;

    foreach ($payments as $key => $payment) {
        $amount = $payment['payment_amount'];
        $total  = bcadd($total, $amount);
        $table .= '<div class="summary_row">' . $payment['payment_type'] . ': ' . to_currency($amount) . '</div>';
    }

    $table .= '<div class="summary_row">' . lang('Sales.total') . ': ' . to_currency($total) . '</div>';
    $table .= '</div>';

    return $table;
}

function person_headers(): array
{
    return [
        ['people.person_id' => lang('Common.id')],
        ['last_name'    => lang('Common.last_name')],
        ['first_name'   => lang('Common.first_name')],
        ['email'        => lang('Common.email')],
        ['phone_number' => lang('Common.phone_number')],
    ];
}

/**
 * Get the header for the people tabular view
 */
function get_people_manage_table_headers(): string
{
    $headers = person_headers();

    $employee = model(Employee::class);
    $session  = session();

    if ($employee->has_grant('messages', $session->get('person_id'))) {
        $headers[] = ['messages' => '', 'sortable' => false];
    }

    return transform_headers($headers);
}

/**
 * Get the employee row with names and phone numbers shown as typed.
 */
function get_person_data_row(object $person): array
{
    $controller = get_controller();

    return [
        'people.person_id' => $person->person_id,
        'last_name'        => html_entity_decode((string) $person->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'first_name'       => html_entity_decode((string) $person->first_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'email'            => empty($person->email) ? '' : mailto($person->email),
        'phone_number'     => html_entity_decode((string) $person->phone_number, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'messages'         => empty($person->phone_number)
            ? ''
            : anchor(
                "Messages/view/{$person->person_id}",
                '<span class="glyphicon glyphicon-phone"></span>',
                [
                    'class'           => 'modal-dlg',
                    'data-btn-submit' => lang('Common.submit'),
                    'title'           => lang('Messages.sms_send'),
                ],
            ),
        'edit' => anchor(
            "{$controller}/view/{$person->person_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),    // TODO: String interpolation
            ],
        ),
    ];
}

function customer_headers(): array
{
    return [
        ['people.person_id' => lang('Common.id')],
        ['last_name'    => lang('Common.last_name')],
        ['first_name'   => lang('Common.first_name')],
        ['email'        => lang('Common.email')],
        ['phone_number' => lang('Common.phone_number')],
        ['total'        => lang('Common.total_spent'), 'sortable' => false],
    ];
}

/**
 * Get the header for the customer tabular view
 */
function get_customer_manage_table_headers(): string
{
    $headers = customer_headers();

    $employee = model(Employee::class);
    $session  = session();

    if ($employee->has_grant('messages', $session->get('person_id'))) {
        $headers[] = ['messages' => '', 'sortable' => false];
    }

    return transform_headers($headers);
}

/**
 * Get the customer row with names and phone numbers shown as typed.
 */
function get_customer_data_row(object $person, object $stats): array
{
    $controller = get_controller();

    return [
        'people.person_id' => $person->person_id,
        'last_name'        => $person->last_name,
        'first_name'       => $person->first_name,
        'email'            => empty($person->email) ? '' : mailto($person->email),
        'phone_number'     => $person->phone_number,
        'total'            => to_currency($stats->total),
        'messages'         => empty($person->phone_number)
            ? ''
            : anchor(
                "Messages/view/{$person->person_id}",
                '<span class="glyphicon glyphicon-phone"></span>',
                [
                    'class'           => 'modal-dlg',
                    'data-btn-submit' => lang('Common.submit'),
                    'title'           => lang('Messages.sms_send'),
                ],
            ),
        'edit' => anchor(
            "{$controller}/view/{$person->person_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

function supplier_headers(): array
{
    return [
        ['people.person_id' => lang('Common.id')],
        ['company_name' => lang('Suppliers.company_name')],
        ['agency_name'  => lang('Suppliers.agency_name')],
        ['category'     => lang('Suppliers.category')],
        ['last_name'    => lang('Common.last_name')],
        ['first_name'   => lang('Common.first_name')],
        ['email'        => lang('Common.email')],
        ['phone_number' => lang('Common.phone_number')],
    ];
}

/**
 * Get the header for the suppliers tabular view
 */
function get_suppliers_manage_table_headers(): string
{
    $headers = supplier_headers();

    $employee = model(Employee::class);
    $session  = session();

    if ($employee->has_grant('messages', $session->get('person_id'))) {
        $headers[] = ['messages' => ''];
    }

    if (can_view_supplier_receivings()) {
        $headers[] = ['receivings' => '', 'escape' => false];
    }

    return transform_headers($headers);
}

/**
 * Whether the logged-in employee may open the Detailed Receivings report.
 */
function can_view_supplier_receivings(): bool
{
    static $allowed = [];

    $person_id = session()->get('person_id');
    $allowed[$person_id] ??= model(Employee::class)->has_grant('reports_receivings', $person_id);

    return $allowed[$person_id];
}

/**
 * Button that opens the Detailed Receivings report for one merchant, last 12 months, newest first.
 */
function supplier_receivings_link(int $supplier_id): string
{
    // Same date values as the report's own date picker, so today's receivings are included.
    if (empty(config(OSPOS::class)->settings['date_or_time_format'])) {
        $start_date = date('Y-m-d', strtotime('-1 year'));
        $end_date   = date('Y-m-d');
    } else {
        $start_date = rawurlencode(date('Y-m-d 00:00:00', strtotime('-1 year')));
        $end_date   = rawurlencode(date('Y-m-d 23:59:59'));
    }

    return anchor(
        "reports/detailed_receivings/{$start_date}/{$end_date}/all/all/{$supplier_id}?order=newest",
        '<span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span> ' . esc(lang('Suppliers.receivings')),
        [
            'class' => 'btn btn-default btn-xs supplier-receivings-link print_hide',
            'title' => lang('Suppliers.receivings_title'),
        ],
    );
}

/**
 * Get the supplier row with names and phone numbers shown as typed.
 */
function get_supplier_data_row(object $supplier): array
{
    $controller = get_controller();

    return [
        'people.person_id' => $supplier->person_id,
        'company_name'     => html_entity_decode($supplier->company_name),
        'agency_name'      => html_entity_decode((string) $supplier->agency_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'category'         => html_entity_decode((string) $supplier->category, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'last_name'        => html_entity_decode((string) $supplier->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'first_name'       => html_entity_decode((string) $supplier->first_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'email'            => empty($supplier->email) ? '' : mailto($supplier->email),
        'phone_number'     => html_entity_decode((string) $supplier->phone_number, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'messages'         => empty($supplier->phone_number)
            ? ''
            : anchor(
                "Messages/view/{$supplier->person_id}",
                '<span class="glyphicon glyphicon-phone"></span>',
                [
                    'class'           => 'modal-dlg',
                    'data-btn-submit' => lang('Common.submit'),
                    'title'           => lang('Messages.sms_send'),
                ],
            ),
        'receivings' => can_view_supplier_receivings() ? supplier_receivings_link((int) $supplier->person_id) : '',
        'edit'       => anchor(
            "{$controller}/view/{$supplier->person_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

/**
 * Returns item-list headers that allow direction markup in price cells.
 */
function item_headers(): array
{
    return [
        ['items.item_id' => lang('Common.id')],
        ['item_number'  => lang('Items.item_number')],
        ['name'         => lang('Items.name')],
        ['category'     => lang('Items.category')],
        ['company_name' => lang('Suppliers.company_name')],
        ['cost_price'   => lang('Items.cost_price'), 'escape' => false],
        ['unit_price'   => lang('Items.unit_price'), 'escape' => false],
        ['quantity'     => lang('Items.quantity')],
    ];
}

/**
 * Get the header for the items tabular view
 */
function get_items_manage_table_headers(): string
{
    $attribute        = model(Attribute::class);
    $config           = config(OSPOS::class)->settings;
    $definition_names = $attribute->get_definitions_by_flags($attribute::SHOW_IN_ITEMS);    // TODO: this should be made into a constant in constants.php

    $headers = item_headers();

    if ($config['use_destination_based_tax']) {
        $headers[] = ['tax_percents' => lang('Items.tax_category'), 'sortable' => false, 'escape' => false];
    } else {
        $headers[] = ['tax_percents' => lang('Items.tax_percents'), 'sortable' => false, 'escape' => false];
    }

    $headers[] = ['item_pic' => lang('Items.image'), 'sortable' => false];

    foreach ($definition_names as $definition_id => $definition_name) {
        $headers[] = [$definition_id => $definition_name, 'sortable' => false];
    }

    $headers[] = ['inventory' => '', 'escape' => false];
    $headers[] = ['stock' => '', 'escape' => false];

    return transform_headers($headers);
}

/**
 * Builds the item row with the company name shown as typed, left-to-right prices, and tax labels.
 */
function get_item_data_row(object $item): array
{
    $attribute    = model(Attribute::class);
    $item_taxes   = model(Item_taxes::class);
    $tax_category = model(Tax_category::class);
    $config       = config(OSPOS::class)->settings;
    $lbp_rate     = (float) ($config['lbp_exchange_rate'] ?? 0);
    $cost_price   = $lbp_rate > 0
        ? format_lbp(round_lbp_to_thousand((float) $item->cost_price * $lbp_rate))
        : to_currency($item->cost_price);
    $unit_price = $lbp_rate > 0
        ? format_lbp(round_lbp_to_thousand((float) $item->unit_price * $lbp_rate))
        : to_currency($item->unit_price);

    if ($config['use_destination_based_tax']) {
        if ($item->tax_category_id == null) {    // TODO: === ?
            $tax_percents = '-';
        } else {
            $tax_category_info = $tax_category->get_info($item->tax_category_id);
            $tax_percents      = esc($tax_category_info->tax_category);
        }
    } else {
        $item_tax_info = $item_taxes->get_info($item->item_id);
        $tax_percents  = '';

        // The database returns `percent` from DECIMAL(15,3), so it is always numeric text; keep escaping defensive.
        foreach ($item_tax_info as $tax_info) {
            $tax_percents .= esc(to_tax_decimals($tax_info['percent']) . '%, ');
        }

        // Remove ', ' from last item
        $tax_percents = substr($tax_percents, 0, -2);

        if (! $tax_percents) {
            if (($item->taxable ?? 1) == 1) {    // TODO: === ?
                $global_rate = $config['default_tax_1_rate'] ?? '';

                if ($global_rate !== '' && is_numeric($global_rate)) {
                    $global_name  = $config['default_tax_1_name'] ?? '';
                    $global_name  = $global_name !== '' ? $global_name : lang('Items.sales_tax_1');
                    $global_rate  = esc(to_tax_decimals($global_rate) . '%');
                    $rate_group   = '<span dir="ltr" class="text-nowrap">(' . esc($global_name) . ' ' . $global_rate . ')</span>';
                    $tax_percents = lang('Items.tax_mode_inherited', [$rate_group]);
                } else {
                    $tax_percents = lang('Items.tax_mode_inherit_none');
                }
            } else {
                $tax_percents = esc(format_tax_group_label($item->tax_exemption_reason ?? 'exempt'));
            }
        }
    }

    $controller = get_controller();

    $image = null;
    if (! empty($item->pic_filename)) {
        $ext = pathinfo($item->pic_filename, PATHINFO_EXTENSION);

        $images = $ext == ''
            ? glob("./uploads/item_pics/{$item->pic_filename}.*")
            : glob("./uploads/item_pics/{$item->pic_filename}");

        if (count($images) > 0) {
            $image .= '<a class="rollover" href="' . base_url($images[0]) . '"><img alt="Image thumbnail" src="' . site_url('items/PicThumb/' . pathinfo($images[0], PATHINFO_BASENAME)) . '"></a>';
        }
    }

    if ($config['multi_pack_enabled']) {
        $item->name .= NAME_SEPARATOR . $item->pack_name;
    }

    $definition_names = $attribute->get_definitions_by_flags($attribute::SHOW_IN_ITEMS);

    $columns = [
        'items.item_id' => $item->item_id,
        'item_number'   => $item->item_number,
        'name'          => $item->name,
        'category'      => $item->category,
        'company_name'  => html_entity_decode((string) $item->company_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),    // TODO: This isn't in the items table. Should this be here?
        'cost_price'    => '<span dir="ltr" class="text-nowrap">' . esc($cost_price) . '</span>',
        'unit_price'    => '<span dir="ltr" class="text-nowrap">' . esc($unit_price) . '</span>',
        'quantity'      => to_quantity_decimals($item->quantity),
        'tax_percents'  => ! $tax_percents ? '-' : $tax_percents,
        'item_pic'      => $image,
    ];

    $icons = [
        'inventory' => anchor(
            "{$controller}/inventory/{$item->item_id}",
            '<span class="glyphicon glyphicon-pushpin"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.count'),
            ],
        ),
        'stock' => anchor(
            "{$controller}/countDetails/{$item->item_id}",
            '<span class="glyphicon glyphicon-list-alt"></span>',
            [
                'class' => 'modal-dlg',
                'title' => lang(ucfirst($controller) . '.details_count'),
            ],
        ),
        'edit' => anchor(
            "{$controller}/view/{$item->item_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];

    return $columns + expand_attribute_values($definition_names, (array) $item) + $icons;
}

function giftcard_headers(): array
{
    return [
        ['giftcard_id' => lang('Common.id')],
        ['last_name'       => lang('Common.last_name')],
        ['first_name'      => lang('Common.first_name')],
        ['giftcard_number' => lang('Giftcards.giftcard_number')],
        ['value'           => lang('Giftcards.card_value')],
    ];
}

/**
 * Get the header for the giftcard tabular view
 */
function get_giftcards_manage_table_headers(): string
{
    return transform_headers(giftcard_headers());
}

/**
 * Get the html data row for the giftcard
 */
function get_giftcard_data_row(object $giftcard): array
{
    $controller = get_controller();

    return [
        'giftcard_id'     => $giftcard->giftcard_id,
        'last_name'       => $giftcard->last_name,
        'first_name'      => $giftcard->first_name,
        'giftcard_number' => $giftcard->giftcard_number,
        'value'           => to_currency($giftcard->value),
        'edit'            => anchor(
            "{$controller}/view/{$giftcard->giftcard_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

function item_kit_headers(): array
{
    return [
        ['item_kit_id' => lang('Item_kits.kit')],
        ['item_kit_number'  => lang('Item_kits.item_kit_number')],
        ['name'             => lang('Item_kits.name')],
        ['description'      => lang('Item_kits.description')],
        ['total_cost_price' => lang('Items.cost_price'), 'sortable' => false],
        ['total_unit_price' => lang('Items.unit_price'), 'sortable' => false],
    ];
}

/**
 * Get the header for the item kits tabular view
 */
function get_item_kits_manage_table_headers(): string
{
    return transform_headers(item_kit_headers());
}

/**
 * Get the html data row for the item kit
 */
function get_item_kit_data_row(object $item_kit): array
{
    $controller = get_controller();

    return [
        'item_kit_id'      => $item_kit->item_kit_id,
        'item_kit_number'  => $item_kit->item_kit_number,
        'name'             => $item_kit->name,
        'description'      => $item_kit->description,
        'total_cost_price' => to_currency($item_kit->total_cost_price),
        'total_unit_price' => to_currency($item_kit->total_unit_price),
        'edit'             => anchor(
            "{$controller}/view/{$item_kit->item_kit_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

function parse_attribute_values(array $columns, array $row): array
{
    $attribute_values = [];

    foreach ($columns as $column) {
        if (array_key_exists($column, $row)) {
            $attribute_value  = explode('|', $row[$column]);
            $attribute_values = array_merge($attribute_values, $attribute_value);
        }
    }

    return $attribute_values;
}

function expand_attribute_values(array $definition_names, array $row): array
{
    $values = parse_attribute_values(['attribute_values', 'attribute_dtvalues', 'attribute_dvalues'], $row);

    $indexed_values = [];

    foreach ($values as $attribute_value) {
        $exploded_value = explode('_', $attribute_value);
        if (count($exploded_value) > 1) {
            $indexed_values[$exploded_value[0]] = $exploded_value[1];
        }
    }

    $attribute_values = [];

    foreach ($definition_names as $definition_id => $definition_name) {
        if (isset($indexed_values[$definition_id])) {
            $attribute_value                      = $indexed_values[$definition_id];
            $attribute_values["{$definition_id}"] = $attribute_value;
        } else {
            $attribute_values["{$definition_id}"] = '';
        }
    }

    return $attribute_values;
}

function attribute_definition_headers(): array
{
    return [
        ['definition_id' => lang('Attributes.definition_id')],
        ['definition_name'  => lang('Attributes.definition_name')],
        ['definition_type'  => lang('Attributes.definition_type')],
        ['definition_flags' => lang('Attributes.definition_flags')],
        ['definition_group' => lang('Attributes.definition_group')],
    ];
}

function get_attribute_definition_manage_table_headers(): string
{
    return transform_headers(attribute_definition_headers());
}

function get_attribute_definition_data_row(object $attribute_row): array
{
    $attribute  = model(Attribute::class);
    $controller = get_controller();

    if (count($attribute->get_definition_flags()) == 0) {
        $definition_flags = lang('Common.none_selected_text');
    } elseif ($attribute->definition_type == GROUP) {
        $definition_flags = '-';
    } else {
        $definition_flags = implode(', ', $attribute_row->definition_flags);
    }

    return [
        'definition_id'    => $attribute_row->definition_id,
        'definition_name'  => $attribute_row->definition_name,
        'definition_type'  => $attribute_row->definition_type,
        'definition_group' => $attribute_row->definition_group,
        'definition_flags' => $definition_flags,
        'edit'             => anchor(
            "{$controller}/view/{$attribute_row->definition_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

function expense_category_headers(): array
{
    return [
        ['expense_category_id' => lang('Expenses_categories.category_id')],
        ['category_name'        => lang('Expenses_categories.name')],
        ['category_description' => lang('Expenses_categories.description')],
    ];
}

/**
 * Get the header for the expense categories tabular view
 */
function get_expense_category_manage_table_headers(): string
{
    return transform_headers(expense_category_headers());
}

/**
 * Gets the html data row for the expenses category
 */
function get_expense_category_data_row(object $expense_category): array
{
    $controller = get_controller();

    return [
        'expense_category_id'  => $expense_category->expense_category_id,
        'category_name'        => $expense_category->category_name,
        'category_description' => $expense_category->category_description,
        'edit'                 => anchor(
            "{$controller}/view/{$expense_category->expense_category_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

function expense_headers(): array
{
    return [
        ['expense_id' => lang('Expenses.expense_id')],
        ['date'              => lang('Expenses.date')],
        ['supplier_name'     => lang('Expenses.supplier_name')],
        ['supplier_tax_code' => lang('Expenses.supplier_tax_code')],
        ['amount'            => lang('Expenses.amount')],
        ['tax_amount'        => lang('Expenses.tax_amount')],
        ['payment_type'      => lang('Expenses.payment')],
        ['category_name'     => lang('Expenses_categories.name')],
        ['description'       => lang('Expenses.description')],
        ['created_by'        => lang('Expenses.employee')],
    ];
}

/**
 * Get the header for the expenses tabular view
 */
function get_expenses_manage_table_headers(): string
{
    return transform_headers(expense_headers());
}

/**
 * Gets an expense row with the supplier and employee names shown as typed.
 */
function get_expenses_data_row(object $expense): array
{
    $controller = get_controller();

    return [
        'expense_id'        => $expense->expense_id,
        'date'              => to_datetime(strtotime($expense->date)),
        'supplier_name'     => html_entity_decode((string) $expense->supplier_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'supplier_tax_code' => $expense->supplier_tax_code,
        'amount'            => to_currency($expense->amount),
        'tax_amount'        => to_currency($expense->tax_amount),
        'payment_type'      => localize_payment_type((string) ($expense->payment_type ?: 'Cash'), FIXED_EXPENSE_PAYMENT_TYPES),
        'category_name'     => $expense->category_name,
        'description'       => $expense->description,
        'created_by'        => html_entity_decode((string) $expense->first_name, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . html_entity_decode((string) $expense->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'edit'              => anchor(
            "{$controller}/view/{$expense->expense_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

/**
 * Get the html data last row for the expenses
 */
function get_expenses_data_last_row(object $expense): array
{
    $table_data_rows        = '';    // TODO: This variable is never used
    $sum_amount_expense     = 0;
    $sum_tax_amount_expense = 0;

    foreach ($expense->getResult() as $key => $expense) {
        $sum_amount_expense += $expense->amount;
        $sum_tax_amount_expense += $expense->tax_amount;
    }

    return [
        'expense_id' => '-',
        'date'       => lang('Sales.total'),
        'amount'     => to_currency($sum_amount_expense),
        'tax_amount' => to_currency($sum_tax_amount_expense),
    ];
}

/**
 * Groups print-list expense amounts by fixed payment type, treating NULL as cash.
 *
 * @param list<object> $expenses
 *
 * @return array<string, string> Amounts by fixed English payment type.
 */
function get_expenses_payment_totals(array $expenses): array
{
    $totals = [];

    foreach ($expenses as $expense) {
        $type          = stored_payment_type((string) ($expense->payment_type ?: 'Cash'), FIXED_EXPENSE_PAYMENT_TYPES);
        $totals[$type] = bcadd($totals[$type] ?? '0', (string) $expense->amount, totals_decimals());
    }

    ksort($totals, SORT_STRING);

    return $totals;
}

/**
 * Get the expenses payments summary
 */
function get_expenses_manage_payments_summary(array $payments, ResultInterface $expenses): string    // TODO: $expenses is passed but never used.
{
    $table  = '<div id="report_summary">';
    $merged = [];

    foreach ($payments as $payment) {
        $payment_type          = localize_payment_type((string) ($payment['payment_type'] ?: 'Cash'), FIXED_EXPENSE_PAYMENT_TYPES);
        $merged[$payment_type] = bcadd($merged[$payment_type] ?? '0', (string) $payment['amount'], totals_decimals());
    }

    ksort($merged, SORT_STRING);

    foreach ($merged as $payment_type => $amount) {
        $table .= '<div class="summary_row">' . esc($payment_type) . ': ' . to_currency($amount) . '</div>';
    }

    $table .= '</div>';

    return $table;
}

function cashup_headers(): array
{
    return [
        ['cashup_id' => lang('Cashups.id')],
        ['open_date'            => lang('Cashups.opened_date')],
        ['open_employee_id'     => lang('Cashups.open_employee')],
        ['open_amount_cash'     => lang('Cashups.open_amount_cash')],
        ['transfer_amount_cash' => lang('Cashups.transfer_amount_cash')],
        ['close_date'           => lang('Cashups.closed_date')],
        ['close_employee_id'    => lang('Cashups.close_employee')],
        ['closed_amount_cash'   => lang('Cashups.closed_amount_cash')],
        ['note'                 => lang('Cashups.note')],
        ['closed_amount_due'    => lang('Cashups.closed_amount_due')],
        ['closed_amount_card'   => lang('Cashups.closed_amount_card')],
        ['closed_amount_check'  => lang('Cashups.closed_amount_check')],
        ['closed_amount_total'  => lang('Cashups.closed_amount_total')],
    ];
}

/**
 * Get the header for the cashup tabular view
 */
function get_cashups_manage_table_headers(): string
{
    $headers = cashup_headers();

    return transform_headers($headers);
}

/**
 * Gets a cash-up row with the opening and closing employee names shown as typed.
 */
function get_cash_up_data_row(object $cash_up): array
{
    $controller = get_controller();

    return [
        'cashup_id'            => $cash_up->cashup_id,
        'open_date'            => to_datetime(strtotime($cash_up->open_date)),
        'open_employee_id'     => html_entity_decode((string) $cash_up->open_first_name, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . html_entity_decode((string) $cash_up->open_last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'open_amount_cash'     => to_currency($cash_up->open_amount_cash),
        'transfer_amount_cash' => to_currency($cash_up->transfer_amount_cash),
        'close_date'           => to_datetime(strtotime($cash_up->close_date)),
        'close_employee_id'    => html_entity_decode((string) $cash_up->close_first_name, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . html_entity_decode((string) $cash_up->close_last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'closed_amount_cash'   => to_currency($cash_up->closed_amount_cash),
        'note'                 => $cash_up->note ? '<span class="glyphicon glyphicon-ok"></span>' : '<span class="glyphicon glyphicon-remove"></span>',
        'closed_amount_due'    => to_currency($cash_up->closed_amount_due),
        'closed_amount_card'   => to_currency($cash_up->closed_amount_card),
        'closed_amount_check'  => to_currency($cash_up->closed_amount_check),
        'closed_amount_total'  => to_currency($cash_up->closed_amount_total),
        'edit'                 => anchor(
            "{$controller}/view/{$cash_up->cashup_id}",
            '<span class="glyphicon glyphicon-edit"></span>',
            [
                'class'           => 'modal-dlg',
                'data-btn-submit' => lang('Common.submit'),
                'title'           => lang(ucfirst($controller) . '.update'),
            ],
        ),
    ];
}

/**
 * Returns the right-most part of the controller name
 */
function get_controller(): string
{
    $router                = service('router');
    $controller_name       = strtolower($router->controllerName());
    $controller_name_parts = explode('\\', $controller_name);

    return end($controller_name_parts);
}
