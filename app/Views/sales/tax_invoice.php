<?php
/**
 * @var int    $sale_id_num
 * @var bool   $print_after_sale
 * @var string $customer_info
 * @var string $company_info
 * @var string $invoice_number
 * @var string $transaction_date
 * @var float  $total
 * @var bool   $include_hsn
 * @var string $discount
 * @var array  $cart
 * @var float  $subtotal
 * @var array  $taxes
 * @var array  $payments
 * @var string $amount_change
 * @var string $barcode
 * @var int    $sale_id
 * @var array  $config
 */
?>

<?php if (empty($daily_sales_embedded)) { ?>
    <?= view('partial/header') ?>
<?php } ?>

<?php
$can_show_sales = empty($daily_sales_copy) && ! empty($reprint_time) && model(\App\Models\Employee::class)->has_grant('reports_sales', session('person_id'));
?>

<?php
if (isset($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . $error_message . '</div>';

    exit;
}
?>

<?php if (! empty($customer_email)): ?>
    <script type="text/javascript">
        $(document).ready(function() {
            var send_email = function() {
                $.get('<?= esc("/sales/sendPdf/{$sale_id_num}") ?>',
                    function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        })
                    }, 'json'
                );
            };

            $("#show_email_button").click(send_email);

            <?php if (! empty($email_receipt)): ?>
                send_email();
            <?php endif; ?>
        });
    </script>
<?php endif; ?>

<?= view('partial/print_receipt', ['print_after_sale' => $print_after_sale, 'selected_printer' => 'invoice_printer']) ?>

<?php if (empty($daily_sales_embedded)) { ?>
<div class="print_hide" id="control_buttons" style="text-align: right;">
    <a href="javascript:printdoc();">
        <div class="btn btn-info btn-sm" id="show_print_button"><?= '<span class="glyphicon glyphicon-print">&nbsp;</span>' . lang('Common.print') ?></div>
    </a>
    <?php
    /* This line will allow to print and go back to sales automatically.
     * echo anchor('sales', '<span class="glyphicon glyphicon-print">&nbsp;</span>' . lang('Common.print'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_print_button', 'onclick' => 'window.print();'));
     */
?>
    <?php if (isset($customer_email) && ! empty($customer_email)): ?>
        <a href="javascript:void(0);">
            <div class="btn btn-info btn-sm" id="show_email_button"><?= '<span class="glyphicon glyphicon-envelope">&nbsp;</span>' . lang('Sales.send_invoice') ?></div>
        </a>
    <?php endif; ?>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . lang('Sales.register'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_sales_button']) ?>
    <?= anchor($can_show_sales ? 'sales/manage' : 'sales/daily', '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang($can_show_sales ? 'Reports.period_show_sales' : 'Sales.takings'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_takings_button']) ?>
</div>
<?php } ?>

<div id="page-wrap">
    <div id="header"><?= lang('Sales.tax_invoice') ?></div>
    <?= view('sales/receipt_reprint_mark', ['reprint_time' => $reprint_time ?? null]) ?>
    <div id="block1">
        <div id="customer-title">
            <?php if (isset($customer)) { ?>
                <div id="customer"><?= nl2br(esc($customer_info)) ?></div>
            <?php } ?>
        </div>

        <div id="logo">
            <?php if ($config['company_logo'] != '') { ?>
                <img id="image" src="<?= esc(base_url('uploads/' . $config['company_logo']), 'url') ?>" alt="company_logo">
            <?php } ?>
            <div>&nbsp;</div>
            <?php if ($config['receipt_show_company_name']) { ?>
                <div id="company_name"><?= esc($config['company']) ?></div>
            <?php } ?>
        </div>
    </div>

    <div id="block2">
        <div id="company-title"><?= nl2br(esc($company_info)) ?></div>
        <table id="meta">
            <tr>
                <td class="meta-head"><?= lang('Sales.invoice_number') ?> </td>
                <td><?= esc($invoice_number) ?></td>
            </tr>
            <tr>
                <td class="meta-head"><?= lang('Common.date') ?></td>
                <td><?= esc($transaction_date) ?></td>
            </tr>
            <tr>
                <td class="meta-head"><?= lang('Sales.amount_due') ?></td>
                <td><?= to_currency($total) ?></td>
            </tr>
        </table>
    </div>

    <table id="items">
        <tr>
            <th><?= lang('Sales.item_number') ?></th>
            <?php
        $invoice_columns = 6;
if ($include_hsn) {
    $invoice_columns++;    // TODO: $invoice_columns++; ?
    ?>
                <th><?= lang('Sales.hsn') ?></th>
            <?php } ?>
            <th><?= lang('Sales.item_name') ?></th>
            <th><?= lang('Sales.quantity') ?></th>
            <th><?= lang('Sales.price') ?></th>
            <th><?= lang('Sales.discount') ?></th>
            <?php
    if ($discount > 0) {
        $invoice_columns++;    // TODO: $invoice_columns++; ?
        ?>
                <th><?= lang('Sales.customer_discount') ?></th>
            <?php } ?>
            <th><?= lang('Sales.total') ?></th>
        </tr>

        <?php
        foreach ($cart as $line => $item) {
            if ($item['print_option'] == PRINT_YES) {    // TODO: === ?
                ?>
                <tr class="item-row">
                    <td><?= $item['item_number'] ?></td>
                    <?php if ($include_hsn): ?>
                        <td style="text-align: center;"><?= esc($item['hsn_code']) ?></td>
                    <?php endif; ?>
                    <td class="item-name"><?= esc($item['name']) ?><?= ($item['offer_id'] ?? null) !== null ? view('sales/offer_summary', ['item' => $item, 'lbp_rate' => $lbp_rate]) : '' ?></td>
                    <td style="text-align: center;"><?= ($item['box_kind'] ?? null) !== null ? '<bdi dir="auto">' . esc(sale_line_display_quantity($item)) . '</bdi>' : (($item['offer_id'] ?? null) !== null ? '<span dir="ltr">' . esc(sale_line_display_quantity($item)) . '</span>' : sale_line_display_quantity($item)) ?></td>
                    <td><?= ($item['offer_id'] ?? null) !== null ? '<span dir="ltr">' . sale_line_display_price($item) . '</span>' : sale_line_display_price($item) ?></td>
                    <td style="text-align: center;"><?= ($item['discount_type'] == FIXED) ? to_currency($item['discount']) : to_decimals($item['discount']) . '%' ?></td>
                    <?php if ($discount > 0): ?>
                        <td style="text-align: center;"><?= to_currency($item['discounted_total'] / (($item['offer_id'] ?? null) !== null ? (float) $item['quantity'] / (float) $item['offer_quantity'] : $item['quantity'])) ?></td>
                    <?php endif; ?>
                    <td style="border-right: solid 1px; text-align: right;"><?= to_line_currency($item['discounted_total']) ?></td>
                </tr>
                <?php if ($item['is_serialized'] || $item['allow_alt_description'] && ! empty($item['description'])) { ?>
                    <tr class="item-row">
                        <td><?= esc($item['hsn_code']) ?></td>
                        <td class="item-description" colspan="<?= $invoice_columns - 2 ?>">
                            <?= esc($item['description']) ?>
                        </td>
                        <td style="text-align: center;"><?= esc($item['serialnumber'])    // TODO: serialnumber does not meet naming conventions for this project?></td>
                    </tr>
        <?php
                }
            }
        }
?>

        <?= view('sales/whole_sale_discount_row', ['label_columns' => $invoice_columns - 1, 'label_class' => 'total-line', 'value_class' => 'total-value', 'sale_discount_value' => $sale_discount_value ?? null, 'sale_discount_type' => $sale_discount_type ?? null, 'sale_discount_dollar_total' => $sale_discount_dollar_total ?? '0.00', 'sale_discount_lbp_reduction' => $sale_discount_lbp_reduction ?? 0, 'sale_discount_before_total' => $sale_discount_before_total ?? '0.00', 'sale_discount_before_lbp_total' => ($lbp_total ?? 0) + ($sale_discount_lbp_reduction ?? 0)]) ?>

        <tr>
            <td class="blank" colspan="<?= $invoice_columns ?>" style="text-align: center;"><?= '&nbsp;' ?></td>
        </tr>

        <tr>
            <td colspan="<?= $invoice_columns - 3 ?>" class="blank-bottom"> </td>
            <td colspan="2" class="total-line"><?= lang('Sales.sub_total') ?></td>
            <td class="total-value" id="subtotal"><?= to_currency($subtotal) ?></td>
        </tr>

        <?php foreach ($taxes as $tax_group_index => $tax) { ?>
            <tr>
                <td colspan="<?= $invoice_columns - 3 ?>" class="blank"> </td>
                <td colspan="2" class="total-line"><?= (float) $tax['tax_rate'] . '% ' . $tax['tax_group'] ?></td>
                <td class="total-value" id="taxes"><?= to_currency_tax($tax['sale_tax_amount']) ?></td>
            </tr>
        <?php } ?>

        <tr>
            <td colspan="<?= $invoice_columns - 3 ?>" class="blank"> </td>
            <td colspan="2" class="total-line"><?= lang('Sales.total') ?></td>
            <td class="total-value" id="total"><?= to_currency($total) ?></td>
        </tr>

        <?php
$only_sale_check         = false;
$show_giftcard_remainder = false;

foreach ($payments as $payment_id => $payment) {
    $only_sale_check |= $payment['payment_type'] == lang('Sales.check');
    $splitpayment = explode(':', $payment['payment_type']);
    $show_giftcard_remainder |= $splitpayment[0] == lang('Sales.giftcard');
    ?>
            <tr>
                <td colspan="<?= $invoice_columns - 3 ?>" class="blank"> </td>
                <td colspan="2" class="total-line"><?= $splitpayment[0] ?></td>
                <td class="total-value" id="paid"><?= to_currency($payment['payment_amount'] * -1) ?></td>
            </tr>
        <?php } ?>

        <?php if (isset($cur_giftcard_value) && $show_giftcard_remainder) { ?>
            <tr>
                <td colspan="<?= $invoice_columns - 3 ?>" class="blank"> </td>
                <td colspan="2" class="total-line"><?= lang('Sales.giftcard_balance') ?>/td>
                <td class="total-value" id="giftcard"><?= to_currency($cur_giftcard_value) ?></td>
            </tr>
        <?php } ?>

        <?php if (! empty($payments)) { ?>
            <tr>
                <td colspan="<?= $invoice_columns - 3 ?>"><?= lang('Sales.authorized_signature') ?>:</td>
                <td colspan="2" class="total-line"><?= lang($amount_change >= 0 ? ($only_sale_check ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due') ?></td>
                <td class="total-value" id="change"><?= to_currency($amount_change) ?></td>
            </tr>
        <?php } ?>
    </table>

    <div id="terms">
        <div id="sale_return_policy">
            <h5>
                <span><?= nl2br($config['payment_message']) ?></span>
                <span style="padding: 4%;"><?= empty($comments) ? '' : lang('Sales.comments') . esc(": {$comments}") ?></span>
                <span style="padding: 4%;"><?= esc($config['invoice_default_comments']) ?></span>
            </h5>
            <div style="padding: 2%;"><?= nl2br(esc($config['return_policy'])) ?></div>
        </div>
        <div id="barcode">
            <img style="padding-top: 4%;" alt="<?= esc($barcode) ?>" src="data:image/png;base64,<?= esc($barcode) ?>"><br>
            <?= $sale_id ?>
        </div>
    </div>
</div>

<script type="text/javascript">
    $(window).on("load", function() {
        // Install firefox addon in order to use this plugin
        if (window.jsPrintSetup) {
            <?php if (! $config['print_header']) { ?>
                // Set page header
                jsPrintSetup.setOption('headerStrLeft', '');
                jsPrintSetup.setOption('headerStrCenter', '');
                jsPrintSetup.setOption('headerStrRight', '');
            <?php } ?>

            <?php if (! $config['print_footer']) { ?>
                // Set empty page footer
                jsPrintSetup.setOption('footerStrLeft', '');
                jsPrintSetup.setOption('footerStrCenter', '');
                jsPrintSetup.setOption('footerStrRight', '');
            <?php } ?>
        }
    });
</script>

<?php if (empty($daily_sales_embedded)) { ?>
    <?= view('partial/footer') ?>
<?php } ?>
