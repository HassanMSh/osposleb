<?php
/**
 * @var string $transaction_time
 * @var string $sale_id
 * @var int    $sale_id_num
 * @var string $employee
 * @var array  $cart
 * @var float  $discount
 * @var float  $subtotal
 * @var array  $taxes
 * @var float  $total
 * @var int    $lbp_total
 * @var array  $payments
 * @var float  $amount_change
 * @var string $barcode
 * @var array  $config
 */
?>

<div id="receipt_wrapper" style="width: 100%;">
    <div id="receipt_header" style="text-align: center;">
        <?php if ($config['company_logo'] != '') { ?>
            <div id="company_name">
                <img id="image" src="data:image/png;base64,<?= base64_encode(file_get_contents('uploads/' . $config['company_logo'])) ?>" alt="company_logo">
            </div>
        <?php } ?>

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name" style="font-size: 150%; font-weight: bold;"><?= esc($config['company']) ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <br>
        <div id="sale_receipt"><?= lang('Sales.receipt') ?></div>
        <div id="sale_time"><?= esc($transaction_time) ?></div>
    </div>

    <br>

    <div id="receipt_general_info" style="text-align: left;">
        <?php if (isset($customer)) { ?>
            <div id="customer"><?= lang('Customers.customer') . esc(": {$customer}") ?></div>
        <?php } ?>

        <div id="sale_id"><?= lang('Sales.id') . esc(": {$sale_id_num}") ?></div>
        <div id="employee"><?= lang('Employees.employee') . esc(": {$employee}") ?></div>
    </div>

    <br>

    <table id="receipt_items" style="text-align: left; width: 100%;">
        <tr>
            <th style="width: 40%;"><?= lang('Sales.description_abbrv') ?></th>
            <th style="width: 20%;"><?= lang('Sales.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 20%; text-align: right;"><?= lang('Sales.total') ?></th>
        </tr>
        <?php
        foreach ($cart as $line => $item) {
            if ($item['print_option'] == PRINT_YES) {
                ?>
                <tr>
                    <td><?= esc(ucfirst($item['name'] . ' ' . $item['attribute_values'])) ?><?= ($item['offer_id'] ?? null) !== null ? view('sales/offer_summary', ['item' => $item, 'lbp_rate' => $lbp_rate]) : '' ?></td>
                    <td><?= ($item['offer_id'] ?? null) !== null ? '<span dir="ltr">' . sale_line_display_price($item) . '</span>' : sale_line_display_price($item) ?></td>
                    <td><?= ($item['box_kind'] ?? null) !== null ? '<bdi dir="auto">' . esc(sale_line_display_quantity($item)) . '</bdi>' : (($item['offer_id'] ?? null) !== null ? '<span dir="ltr">' . esc(sale_line_display_quantity($item)) . '</span>' : sale_line_display_quantity($item)) ?></td>
                    <td style="text-align: right;"><?= to_line_currency($item[($config['receipt_show_total_discount'] ? 'total' : 'discounted_total')]) ?></td>
                </tr>
                <tr>
                    <?php if ($config['receipt_show_description']) { ?>
                        <td colspan="2"><?= esc($item['description']) ?></td>
                    <?php } ?>

                    <?php if ($config['receipt_show_serialnumber']) { ?>
                        <td><?= esc($item['serialnumber']) ?></td>
                    <?php } ?>
                </tr>
                <?php if ($item['discount'] > 0) { ?>
                    <tr>
                        <?php if ($item['discount_type'] == FIXED) { ?>
                            <td colspan="3" class="discount"><?= to_currency($item['discount']) . ' ' . lang('Sales.discount') ?></td>
                        <?php } elseif ($item['discount_type'] == PERCENT) { ?>
                            <td colspan="3" class="discount"><?= to_decimals($item['discount']) . ' ' . lang('Sales.discount_included') ?></td>
                        <?php } ?>
                        <td class="total-value" style="text-align: right;"><?= to_line_currency($item['discounted_total']) ?></td>
                    </tr>
        <?php
                }
            }
        }
?>

        <?php if ($config['receipt_show_total_discount'] && $discount > 0) { ?>
            <tr>
                <td colspan="3" style="text-align: right; border-top: 2px solid #000000;"><?= lang('Sales.sub_total') ?></td>
                <td style="text-align: right; border-top: 2px solid #000000;"><?= to_currency($subtotal) ?></td>
            </tr>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.discount') ?>:</td>
                <td style="text-align: right;"><?= to_currency($discount * -1) ?></td>
            </tr>
        <?php } ?>

        <?= view('sales/whole_sale_discount_row', ['label_columns' => 3, 'label_class' => 'total-line', 'value_class' => 'total-value', 'sale_discount_value' => $sale_discount_value ?? null, 'sale_discount_type' => $sale_discount_type ?? null, 'sale_discount_dollar_total' => $sale_discount_dollar_total ?? '0.00', 'sale_discount_lbp_reduction' => $sale_discount_lbp_reduction ?? 0, 'sale_discount_before_total' => $sale_discount_before_total ?? '0.00', 'sale_discount_before_lbp_total' => ($lbp_total ?? 0) + ($sale_discount_lbp_reduction ?? 0)]) ?>

        <?php if ($config['receipt_show_taxes']) { ?>
            <tr>
                <td colspan="3" style="text-align: right; border-top: 2px solid #000000;"><?= lang('Sales.sub_total') ?></td>
                <td style="text-align: right; border-top: 2px solid #000000;"><?= to_currency($subtotal) ?></td>
            </tr>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <td colspan="3" style="text-align: right;"><?= (float) $tax['tax_rate'] . '% ' . $tax['tax_group'] ?>:</td>
                    <td style="text-align: right;"><?= to_currency_tax($tax['sale_tax_amount']) ?></td>
                </tr>
        <?php
            }
        }
?>

        <tr></tr>

        <?php $border = (! $config['receipt_show_taxes'] && ! ($config['receipt_show_total_discount'] && $discount > 0)) ?>
        <tr>
            <td colspan="3" style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= lang('Sales.total') ?></td>
            <td style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= to_currency($total) ?></td>
        </tr>
        <tr>
            <td colspan="3" style="text-align: right;"><?= lang('Sales.total_to_pay') ?></td>
            <td style="text-align: right;"><span dir="ltr"><?= esc(format_lbp($lbp_total)) ?></span></td>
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
                <td colspan="3" style="text-align: right;"><?= $splitpayment[0] ?> </td>
                <td style="text-align: right;"><?= to_currency($payment['payment_amount'] * -1) ?></td>
            </tr>
        <?php } ?>

        <?php if (isset($cur_giftcard_value) && $show_giftcard_remainder) { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.giftcard_balance') ?></td>
                <td style="text-align: right;"><?= to_currency($cur_giftcard_value) ?></td>
            </tr>
        <?php } ?>
        <tr>
            <td colspan="3" style="text-align: right;"> <?= lang($amount_change >= 0 ? ($only_sale_check ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due') ?> </td>
            <td style="text-align: right;"><?= to_currency($amount_change) ?></td>
        </tr>

        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>
    </table>

    <div id="terms">
        <div id="sale_return_policy" style="text-align: center;">
            <?= nl2br(esc($config['return_policy'])) ?>
        </div>

        <div id="barcode" style="text-align: center;">
            <img alt=<?= '$sale_id' ?> src="data:image/svg+xml;base64,<?= base64_encode($barcode) ?>"><br>
            <?= $sale_id ?>
        </div>
    </div>
</div>
