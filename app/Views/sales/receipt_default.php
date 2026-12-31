<?php
/**
 * @var string          $transaction_time
 * @var string          $sale_id
 * @var int             $sale_id_num
 * @var string          $invoice_number
 * @var string          $employee
 * @var array           $cart
 * @var float           $discount
 * @var float           $prediscount_subtotal
 * @var float           $subtotal
 * @var array           $taxes
 * @var float           $total
 * @var int             $lbp_total
 * @var float           $lbp_rate  Exchange rate used for the pound figures.
 * @var array           $payments
 * @var float           $amount_change
 * @var string          $barcode
 * @var array           $config
 * @var int|string|null $sale_type Saved sale type; a return prints its own title.
 */

use App\Libraries\Till_layout;

?>

<div id="receipt_wrapper" style="font-size: <?= $config['receipt_font_size'] ?>px;">
    <div id="receipt_header">
        <?php if ((string) $config['company_logo'] !== '') { ?>
            <div id="company_name">
                <img id="image" src="<?= base_url('uploads/' . esc($config['company_logo'], 'url')) ?>" alt="company_logo">
            </div>
        <?php } ?>

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= $config['company'] ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <div id="sale_receipt"><?= lang((int) ($sale_type ?? SALE_TYPE_POS) === SALE_TYPE_RETURN ? 'Sales.return_receipt' : 'Sales.receipt') ?></div>
        <div id="sale_time"><?= esc($transaction_time) ?></div>
        <?= view('sales/receipt_reprint_mark', ['reprint_time' => $reprint_time ?? null]) ?>
    </div>

    <div id="receipt_general_info">
        <?php if (isset($customer)) { ?>
            <div id="customer"><?= lang('Customers.customer') . esc(": {$customer}") ?></div>
        <?php } ?>

        <div id="sale_id"><?= lang('Sales.id') . esc(": {$sale_id_num}") ?></div>

        <?php if (! empty($invoice_number)) { ?>
            <div id="invoice_number"><?= lang('Sales.invoice_number') . esc(": {$invoice_number}") ?></div>
        <?php } ?>

        <div id="employee"><?= lang('Employees.employee') . esc(": {$employee}") ?></div>
    </div>

    <table id="receipt_items">
        <tr>
            <th style="width: 40%;"><?= lang('Sales.description_abbrv') ?></th>
            <th style="width: 20%;"><?= lang('Sales.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 20%;" class="total-value"><?= lang('Sales.total') ?></th>
        </tr>
        <?php
        foreach ($cart as $line => $item) {
            if ((int) $item['print_option'] === PRINT_YES) {
                $is_addon   = Till_layout::is_addon_category($item['category'] ?? null, $config);
                $tax_marker = format_receipt_tax_marker($item['taxed_flag'] ?? null);
                ?>
                <tr<?= $is_addon ? ' class="restaurant-addon-line"' : '' ?>>
                    <td><?= $is_addon ? '<bdi dir="auto">+ ' . esc(ucfirst($item['name'] . ' ' . $item['attribute_values'])) . '</bdi>' : esc(ucfirst($item['name'] . ' ' . $item['attribute_values'])) ?><?= ($item['offer_id'] ?? null) !== null ? view('sales/offer_summary', ['item' => $item, 'lbp_rate' => $lbp_rate]) : '' ?></td>
                    <td><?= ($item['offer_id'] ?? null) !== null ? '<span dir="ltr">' . sale_line_display_price($item) . '</span>' : sale_line_display_price($item) ?></td>
                    <td><?= ($item['box_kind'] ?? null) !== null ? '<bdi dir="auto">' . esc(sale_line_display_quantity($item)) . '</bdi>' : (($item['offer_id'] ?? null) !== null ? '<span dir="ltr">' . esc(sale_line_display_quantity($item)) . '</span>' : sale_line_display_quantity($item)) ?></td>
                    <td class="total-value"><span dir="ltr"><?= to_line_currency($item[($config['receipt_show_total_discount'] ? 'total' : 'discounted_total')]) ?></span><?= $tax_marker ?></td>
                </tr>
                <?php if (($config['receipt_show_description'] && ! empty($item['description'])) || ($config['receipt_show_serialnumber'] && ! empty($item['serialnumber']))) { ?>
                    <tr>
                        <?php if ($config['receipt_show_description'] && ! empty($item['description'])) { ?>
                            <td colspan="2"><?= esc($item['description']) ?></td>
                        <?php } ?>

                        <?php if ($config['receipt_show_serialnumber'] && ! empty($item['serialnumber'])) { ?>
                            <td><?= esc($item['serialnumber']) ?></td>
                        <?php } ?>
                    </tr>
                <?php } ?>
                <?php if ($item['discount'] > 0) { ?>
                    <tr>
                        <?php if ((int) $item['discount_type'] === FIXED) { ?>
                            <td colspan="3" class="discount"><?= to_currency($item['discount']) . ' ' . lang('Sales.discount') ?></td>
                        <?php } elseif ((int) $item['discount_type'] === PERCENT) { ?>
                            <td colspan="3" class="discount"><?= to_decimals($item['discount']) . ' ' . lang('Sales.discount_included') ?></td>
                        <?php } ?>
                        <td class="total-value"><?= to_line_currency($item['discounted_total']) ?></td>
                    </tr>
        <?php
                }
            }
        }
?>

        <?php if ($config['receipt_show_total_discount'] && $discount > 0) { ?>
            <tr>
                <td colspan="3" class="receipt-label receipt-border-top"><?= lang('Sales.sub_total') ?></td>
                <td class="total-value receipt-border-top"><span dir="ltr"><?= to_currency($prediscount_subtotal) ?></span></td>
            </tr>
            <tr>
                <td colspan="3" class="receipt-label"><?= lang('Sales.customer_discount') ?>:</td>
                <td class="total-value"><span dir="ltr"><?= to_currency($discount * -1) ?></span></td>
            </tr>
        <?php } ?>

        <?= view('sales/whole_sale_discount_row', ['label_columns' => 3, 'label_class' => 'receipt-label receipt-border-top', 'value_class' => 'total-value receipt-border-top', 'sale_discount_value' => $sale_discount_value ?? null, 'sale_discount_type' => $sale_discount_type ?? null, 'sale_discount_dollar_total' => $sale_discount_dollar_total ?? '0.00', 'sale_discount_lbp_reduction' => $sale_discount_lbp_reduction ?? 0, 'sale_discount_before_total' => $sale_discount_before_total ?? '0.00', 'sale_discount_before_lbp_total' => ($lbp_total ?? 0) + ($sale_discount_lbp_reduction ?? 0)]) ?>

        <?php if ($config['receipt_show_taxes']) { ?>
            <tr>
                <td colspan="3" class="receipt-label receipt-border-top"><?= lang('Sales.sub_total') ?></td>
                <td class="total-value receipt-border-top"><span dir="ltr"><?= to_currency($subtotal) ?></span></td>
            </tr>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <?php $tax_label = format_tax_group_label($tax['tax_group']); ?>
                    <td colspan="3" class="total-value"><?= (float) $tax['tax_rate'] . '% ' . esc($tax_label) ?>:</td>
                    <td class="total-value"><span dir="ltr"><?= to_currency_tax($tax['sale_tax_amount']) ?></span></td>
                </tr>
        <?php
            }
        }
?>

        <?php $border = (! $config['receipt_show_taxes'] && ! ($config['receipt_show_total_discount'] && $discount > 0)); ?>
        <tr>
            <td colspan="3" class="receipt-label<?= $border ? ' receipt-border-top' : '' ?>"><?= lang('Sales.total_to_pay') ?></td>
            <td class="total-value<?= $border ? ' receipt-border-top' : '' ?>"><span dir="ltr"><?= to_currency($total) ?></span></td>
        </tr>
        <tr>
            <td colspan="3"></td>
            <td class="total-value"><span dir="ltr"><?= esc(format_lbp($lbp_total)) ?></span></td>
        </tr>

        <?php foreach ($taxes as $tax) { ?>
            <?php if ((float) $tax['tax_rate'] > 0 && (float) $tax['sale_tax_amount'] !== 0.0) { ?>
                <tr>
                    <?php
                    $vat_label_parts = explode('{0}', lang('Sales.vat_included'), 2);
                ?>
                    <td colspan="3" class="total-value">
                        <?= esc($vat_label_parts[0]) ?><span dir="ltr"><?= (float) $tax['tax_rate'] ?>%</span><?= esc($vat_label_parts[1] ?? '') ?>
                    </td>
                    <td class="total-value"><span dir="ltr"><?= to_currency($tax['sale_tax_amount']) ?></span></td>
                </tr>
            <?php } ?>
        <?php } ?>

        <?php
$only_sale_check         = false;
$show_giftcard_remainder = false;
$show_payment_rows       = count($payments) !== 1 || $amount_change < 0;

foreach ($payments as $payment) {
    $only_sale_check |= $payment['payment_type'] === lang('Sales.check');
    $splitpayment = explode(':', $payment['payment_type']);    // TODO: The variable splitpayment does not follow naming conventions for this project
    $show_giftcard_remainder |= $splitpayment[0] === lang('Sales.giftcard');

    if ($show_payment_rows) {
        ?>
            <tr>
                <td colspan="3" class="receipt-label"><?= $splitpayment[0] ?> </td>
                <td class="total-value"><span dir="ltr"><?= to_currency($payment['payment_amount'] * -1) ?></span></td>
            </tr>
        <?php
    }
}
?>

        <?php if (isset($cur_giftcard_value) && $show_giftcard_remainder) { ?>
            <tr>
                <td colspan="3" class="receipt-label"><?= lang('Sales.giftcard_balance') ?></td>
                <td class="total-value"><span dir="ltr"><?= to_currency($cur_giftcard_value) ?></span></td>
            </tr>
        <?php } ?>
        <?php if ($amount_change > 0) { ?>
            <tr>
                <td colspan="3" class="receipt-label"><?= esc(lang($only_sale_check ? 'Sales.check_balance' : 'Sales.change_due')) ?></td>
                <td class="total-value"><span dir="ltr"><?= to_currency($amount_change) ?></span></td>
            </tr>
        <?php } elseif ($amount_change < 0) { ?>
            <tr>
                <td colspan="3" class="receipt-label"><?= lang('Sales.amount_due') ?></td>
                <td class="total-value"><span dir="ltr"><?= to_currency($amount_change) ?></span></td>
            </tr>
        <?php } ?>
        <tr>
            <td colspan="4" class="receipt-label"><?= esc(lang('Sales.lbp_rate')) ?> <span dir="ltr"><?= esc(format_lbp($lbp_rate ?? $config['lbp_exchange_rate'])) ?></span></td>
        </tr>
    </table>

    <?php $return_policy = trim(strip_tags((string) $config['return_policy'])); ?>
    <?php if (preg_match('/[\p{L}\p{N}]/u', $return_policy)) { ?>
        <div id="sale_return_policy">
            <?= nl2br(esc($config['return_policy'])) ?>
        </div>
    <?php } ?>

    <div id="barcode">
        <?= $barcode ?><br>
        <?= $sale_id ?>
    </div>
</div>
