<?php
/**
 * @var bool        $print_after_sale
 * @var string      $transaction_time
 * @var int         $receiving_id
 * @var string      $employee
 * @var string|null $merchant_name
 * @var array       $cart
 * @var bool        $show_stock_locations
 * @var float       $total
 * @var string      $mode
 * @var string      $payment_type
 * @var float       $amount_tendered
 * @var float       $amount_change
 * @var string      $barcode
 * @var array       $config
 * @var array       $lbp_totals
 * @var int|null    $lbp_total
 * @var float|null  $lbp_rate
 * @var string|null $currency
 * @var float       $subtotal
 * @var float       $vat_total
 */
?>

<?= view('partial/header') ?>

<?php
if (isset($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error_message) . '</div>';

    exit;
}

echo view('partial/print_receipt', ['print_after_sale' => $print_after_sale, 'selected_printer' => 'receipt_printer', 'return_page' => 'receivings']) ?>

<div class="print_hide" id="control_buttons" style="text-align: right;">
    <a href="javascript:printdoc();">
        <div class="btn btn-info btn-sm" id="show_print_button"><?= '<span class="glyphicon glyphicon-print">&nbsp;</span>' . lang('Common.print') ?></div>
    </a>
    <?= anchor('receivings', '<span class="glyphicon glyphicon-save">&nbsp;</span>' . lang('Receivings.register'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_sales_button']) ?>
</div>

<div id="receipt_wrapper">
    <div id="receipt_header">
        <?php if ($config['company_logo'] != '') { ?>
            <div id="company_name">
                <img id="image" src="<?= base_url('uploads/' . esc($config['company_logo'], 'url')) ?>" alt="company_logo">
            </div>
        <?php } ?>

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= esc($config['company']) ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <div id="sale_receipt"><?= lang('Receivings.receipt') ?></div>
        <div id="sale_time"><?= esc($transaction_time) ?></div>
    </div>

    <div id="receipt_general_info">
        <div id="sale_id"><?= lang('Receivings.id') . ": {$receiving_id}" ?></div>
        <?php if (! empty($reference)) { ?>
            <div id="reference"><?= lang('Receivings.reference') . esc(": {$reference}") ?></div>
        <?php } ?>
        <?php if (! empty($merchant_name)) { ?>
            <div id="merchant"><?= lang('Receivings.merchant') ?>: <bdi><?= esc($merchant_name) ?></bdi></div>
        <?php } ?>
        <div id="employee"><?= lang('Employees.employee') . esc(": {$employee}") ?></div>
        <?php if ($currency !== null) { ?><div id="receiving_currency"><?= lang('Receivings.currency') . ': ' . esc($currency) ?></div><?php } ?>
    </div>

    <table id="receipt_items">
        <tr>
            <th style="width: 40%;"><?= lang('Items.item') ?></th>
            <th style="width: 20%;"><?= lang('Common.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 15%; text-align: right;"><?= lang('Sales.total') ?></th>
        </tr>

        <?php foreach (array_reverse($cart, true) as $line => $item) { ?>
            <?php $receipt_price = isset($item['pack_price']) ? (float) $item['pack_price'] : (float) $item['price']; ?>
            <tr>
                <td><?= esc($item['name'] . ' ' . $item['attribute_values']) ?></td>
                <td>
                    <?php if ($currency === null) { ?>
                        <?php if ($lbp_rate !== null) { ?><div><bdi dir="ltr"><?= esc(format_lbp($lbp_totals['lines'][$line]['price_lbp'] ?? 0)) ?></bdi></div><?php } ?>
                        <small class="text-muted" dir="ltr"><?= to_currency((string) $receipt_price) ?></small>
                    <?php } elseif ($currency == 'LBP') { ?>
                        <div><bdi dir="ltr"><?= esc(format_lbp($lbp_totals['lines'][$line]['price_lbp'] ?? 0)) ?></bdi></div>
                        <small class="text-muted" dir="ltr"><?= to_currency((string) $receipt_price) ?></small>
                    <?php } else { ?>
                        <div><bdi dir="ltr"><?= to_currency((string) $receipt_price) ?></bdi></div>
                        <small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['lines'][$line]['price_lbp'] ?? 0)) ?></small>
                    <?php } ?>
                </td>
                <td><?= to_quantity_decimals($item['quantity']) . ' ' . ($show_stock_locations ? ' [' . esc($item['stock_name']) . ']' : '') ?><?php if (! empty($item['pack_unit'])) { ?> <?= esc(lang('Receivings.unit_' . $item['pack_unit'])) ?> &nbsp;&nbsp;&nbsp;× <?= to_quantity_decimals($item['receiving_quantity']) ?><?php } elseif ((float) $item['receiving_quantity'] > 1) { ?>&nbsp;&nbsp;&nbsp;× <?= to_quantity_decimals($item['receiving_quantity']) ?><?php } ?>
                    <?php if ($currency !== null && (float) ($item['free_quantity'] ?? 0) != 0) { ?><br><small><?= lang('Receivings.free') ?>: <?= to_quantity_decimals((string) abs($item['free_quantity'])) ?></small><?php } ?>
                </td>
                <td>
                    <?php if ($currency === null) { ?>
                        <?php if ($lbp_rate !== null) { ?><div><bdi dir="ltr"><?= esc(format_lbp($lbp_totals['lines'][$line]['total_lbp'] ?? 0)) ?></bdi></div><?php } ?>
                        <small class="text-muted" dir="ltr"><?= to_currency((string) $item['total']) ?></small>
                    <?php } elseif ($currency == 'LBP') { ?>
                        <div><bdi dir="ltr"><?= esc(format_lbp($lbp_totals['lines'][$line]['total_lbp'] ?? 0)) ?></bdi></div>
                        <small class="text-muted" dir="ltr"><?= to_currency((string) $item['total']) ?></small>
                    <?php } else { ?>
                        <div><bdi dir="ltr"><?= to_currency((string) $item['total']) ?></bdi></div>
                        <small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['lines'][$line]['total_lbp'] ?? 0)) ?></small>
                    <?php } ?>
                    <?php if ($currency !== null && (float) ($item['vat_rate'] ?? 0) != 0) { ?><br><small title="<?= esc(lang('Receivings.vat')) ?>"><span dir="ltr"><?= lang('Receivings.vat_short') ?> <?= (float) $item['vat_rate'] ?>%</span><br><span dir="ltr"><?= $currency == 'LBP' ? esc(format_lbp($lbp_totals['lines'][$line]['vat_lbp'] ?? 0)) : to_currency((string) ($item['vat'] ?? 0)) ?></span></small><?php } ?>
                </td>
            </tr>
            <tr>
                <td><?= esc($item['serialnumber']) ?></td>
            </tr>
            <?php if (abs((float) $item['discount']) > 0) { ?>
                <tr>
                    <?php if ($item['discount_type'] == FIXED) { ?>
                        <td colspan="3" class="discount">
                            <?php if ($lbp_rate !== null) { ?><?= esc(format_lbp($lbp_totals['lines'][$line]['discount_lbp'] ?? round_lbp_to_thousand((float) $item['discount'] * (float) $lbp_rate))) . ' ' ?><?php } ?>
                            <?= lang('Sales.discount') ?>
                            <?php if ($lbp_rate !== null) { ?><small class="text-muted" dir="ltr"><?= to_currency((string) abs((float) $item['discount'])) ?></small><?php } ?>
                        </td>
                    <?php } elseif ($item['discount_type'] == PERCENT) { ?>
                        <td colspan="3" class="discount"><?= to_decimals($item['discount']) . ' ' . lang('Sales.discount_included') ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
        <?php } ?>
        <?php if ($currency !== null) { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Receivings.subtotal') ?></td>
                <td><?php if ($currency == 'LBP') { ?><div><bdi dir="ltr"><?= esc(format_lbp($lbp_totals['subtotal'])) ?></bdi></div><small class="text-muted" dir="ltr"><?= to_currency((string) $subtotal) ?></small><?php } else { ?><div><bdi dir="ltr"><?= to_currency((string) $subtotal) ?></bdi></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['subtotal'])) ?></small><?php } ?></td>
            </tr>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Receivings.vat') ?></td>
                <td><?php if ($currency == 'LBP') { ?><div><bdi dir="ltr"><?= esc(format_lbp($lbp_totals['vat'])) ?></bdi></div><small class="text-muted" dir="ltr"><?= to_currency((string) $vat_total) ?></small><?php } else { ?><div><bdi dir="ltr"><?= to_currency((string) $vat_total) ?></bdi></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['vat'])) ?></small><?php } ?></td>
            </tr>
        <?php } ?>
        <tr>
            <td colspan="3" style="text-align: right; border-top: 2px solid #000000;"><?= lang($currency === null ? 'Sales.total' : 'Receivings.total_to_pay') ?></td>
            <td style="border-top: 2px solid #000000;">
                <?php if ($currency === null) { ?>
                    <?php if ($lbp_total !== null) { ?><div><bdi dir="ltr"><?= esc(format_lbp($lbp_total)) ?></bdi></div><?php } ?>
                    <small class="text-muted" dir="ltr"><?= to_currency((string) $total) ?></small>
                <?php } elseif ($currency == 'LBP') { ?>
                    <div><bdi dir="ltr"><?= esc(format_lbp($lbp_total ?? $lbp_totals['total'])) ?></bdi></div>
                    <small class="text-muted" dir="ltr"><?= to_currency((string) $total) ?></small>
                <?php } else { ?>
                    <div><bdi dir="ltr"><?= to_currency((string) $total) ?></bdi></div>
                    <small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_total ?? $lbp_totals['total'])) ?></small>
                <?php } ?>
            </td>
        </tr>
        <?php if ($mode != 'requisition') { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.payment') ?></td>
                <td>
                    <div class="total-value"><?= esc($payment_type) ?></div>
                </td>
            </tr>

            <?php if (isset($amount_change)) { ?>
                <tr>
                    <td colspan="3" style="text-align: right;"><?= lang('Sales.amount_tendered') ?></td>
                    <td>
                        <div class="total-value"><?= $currency == 'LBP' ? esc(format_lbp($amount_tendered)) : to_currency((string) $amount_tendered) ?></div>
                    </td>
                </tr>

                <tr>
                    <td colspan="3" style="text-align: right;"><?= lang('Sales.change_due') ?></td>
                    <td>
                        <div class="total-value"><?= $amount_change ?></div>
                    </td>
                </tr>
            <?php } ?>
        <?php } ?>
    </table>

    <div id="sale_return_policy">
        <?= nl2br(esc($config['return_policy'])) ?>
    </div>

    <div id="barcode">
        <?= $barcode ?><br>
        <?= $receiving_id ?>
    </div>
</div>

<?= view('partial/footer') ?>
