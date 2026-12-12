<?php
/**
 * @var string     $controller_name
 * @var array      $modes
 * @var string     $mode
 * @var bool       $show_stock_locations
 * @var array      $stock_locations
 * @var int        $stock_source
 * @var string     $stock_destination
 * @var array      $cart
 * @var bool       $items_module_allowed
 * @var float      $total
 * @var string     $comment
 * @var bool       $print_after_sale
 * @var string     $reference
 * @var array      $payment_options
 * @var array      $config
 * @var array      $lbp_totals
 * @var int|null   $lbp_total
 * @var float|null $lbp_rate
 * @var string     $currency
 * @var array      $supplier_options
 * @var int|null   $supplier_id
 * @var float      $subtotal
 * @var float      $vat_total
 */
?>

<?= view('partial/header') ?>

<?php
if (isset($error)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
}

if (! empty($warning)) {
    echo '<div class="alert alert-dismissible alert-warning">' . esc($warning) . '</div>';
}

if (isset($success)) {
    echo '<div class="alert alert-dismissible alert-success">' . esc($success) . '</div>';
}
?>

<div id="register_wrapper">

    <!-- Top register controls -->

    <?= form_open("{$controller_name}/changeMode", ['id' => 'mode_form', 'class' => 'form-horizontal panel panel-default']) ?>

    <div class="panel-body form-group">
        <ul>
            <li class="pull-left first_li">
                <label class="control-label"><?= lang(ucfirst($controller_name) . '.mode') ?></label>
            </li>
            <li class="pull-left">
                <?= form_dropdown('mode', $modes, $mode, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
            </li>

            <?php if ($mode != 'requisition') { ?>
                <li class="pull-left">
                    <label for="receiving_currency" class="control-label"><?= lang('Receivings.currency') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('currency', ['USD' => 'USD', 'LBP' => 'LBP'], $currency, ['id' => 'receiving_currency', 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                </li>
                <li class="pull-left">
                    <label for="receiving_supplier_id" class="control-label"><?= lang('Receivings.merchant') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('supplier_id', $supplier_options, $supplier_id ?? '', ['id' => 'receiving_supplier_id', 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit', 'data-live-search' => 'true']) ?>
                </li>
            <?php } ?>

            <?php if ($show_stock_locations) { ?>
                <li class="pull-left">
                    <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_source') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('stock_source', $stock_locations, $stock_source, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                </li>

                <?php if ($mode == 'requisition') { ?>
                    <li class="pull-left">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_destination') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('stock_destination', $stock_locations, $stock_destination, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
            <?php
                }
            }
?>
        </ul>
    </div>

    <?= form_close() ?>

    <?= form_open("{$controller_name}/add", ['id' => 'add_item_form', 'class' => 'form-horizontal panel panel-default']) ?>

    <div class="panel-body form-group">
        <ul>
            <li class="pull-left first_li">
                <label for="item" class="control-label">
                    <?php if ($mode == 'receive' || $mode == 'requisition') { ?>
                        <?= lang(ucfirst($controller_name) . '.find_or_scan_item') ?>
                    <?php } else { ?>
                        <?= lang(ucfirst($controller_name) . '.find_or_scan_item_or_receipt') ?>
                    <?php } ?>
                </label>
            </li>

            <li class="pull-left">
                <?= form_input([
                    'name'        => 'item',
                    'id'          => 'item',
                    'class'       => 'form-control input-sm',
                    'size'        => '50',
                    'tabindex'    => '1',
                    'placeholder' => lang(ucfirst($controller_name) . '.' . ($mode == 'receive' || $mode == 'requisition'
                        ? 'find_or_scan_item'
                        : 'find_or_scan_item_or_receipt')),
                ]) ?>
            </li>

            <li class="pull-right">
                <button id="new_item_button" class="btn btn-info btn-sm pull-right modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-btn-new="<?= lang('Common.new') ?>" data-href="<?= 'items/view' ?>" title="<?= lang('Sales.new_item') ?>">
                    <span class="glyphicon glyphicon-tag">&nbsp;</span><?= lang('Sales.new_item') ?>
                </button>
            </li>
        </ul>
    </div>

    <?= form_close() ?>

    <!-- Receiving Items List -->

    <?php $column_count = $mode == 'requisition' ? 9 : 10; ?>
    <table class="sales_table_100" id="register">
        <thead>
            <tr>
                <th style="width: 5%;"><?= lang('Common.delete') ?></th>
                <th style="width: 11%;"><?= lang('Sales.item_number') ?></th>
                <th style="width: 19%;"><?= lang(ucfirst($controller_name) . '.item_name') ?></th>
                <th style="width: 10%;"><?= lang($currency == 'LBP' ? 'Receivings.cost_lbp' : 'Receivings.cost') ?></th>
                <th style="width: 8%;"><?= lang(ucfirst($controller_name) . '.quantity') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.ship_pack') ?></th>
                <th style="width: 14%;"><?= lang(ucfirst($controller_name) . '.discount') ?></th>
                <?php if ($mode != 'requisition') { ?><th style="width: 8%;"><?= lang('Receivings.free') ?></th><?php } ?>
                <th style="width: 14%;"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th style="width: 5%;"><?= lang(ucfirst($controller_name) . '.update') ?></th>
            </tr>
        </thead>

        <tbody id="cart_contents">
            <?php if (count($cart) == 0) { ?>
                <tr>
                    <td colspan="<?= $column_count ?>">
                        <div class="alert alert-dismissible alert-info"><?= lang('Sales.no_items_in_cart') ?></div>
                    </td>
                </tr>
                <?php
            } else {
                foreach (array_reverse($cart, true) as $line => $item) {
                    $lbp_line = $lbp_totals['lines'][$line] ?? ['price_lbp' => 0, 'discount_lbp' => 0, 'subtotal_lbp' => 0, 'vat_lbp' => 0, 'total_lbp' => 0];
                    ?>

                    <?= form_open("{$controller_name}/editItem/{$line}", [
                        'class'        => 'form-horizontal',
                        'id'           => "cart_{$line}",
                        'data-line'    => (string) $line,
                        'data-item-id' => (string) $item['item_id'],
                    ]) ?>
                    <?= form_input(['type' => 'hidden', 'name' => 'currency', 'value' => $currency, 'form' => "cart_{$line}"]) ?>

                    <tr>
                        <td><?= anchor("{$controller_name}/deleteItem/{$line}", '<span class="glyphicon glyphicon-trash"></span>') ?></td>
                        <td><?= esc($item['item_number']) ?></td>
                        <td style="text-align: center;">
                            <?= esc($item['name'] . ' ' . implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']])) ?><br>
                            <?= '[' . esc(lang('Receivings.stock_in_location', [to_quantity_decimals($item['in_stock']), $item['stock_name']])) . ']' ?>
                            <?= form_input(['type' => 'hidden', 'name' => 'location', 'value' => (string) $item['item_location'], 'form' => "cart_{$line}"]) ?>
                        </td>

                        <?php if ($items_module_allowed && $mode != 'requisition') { ?>
                            <td>
                                <?= form_input([
                                    'name'    => 'price',
                                    'class'   => 'form-control input-sm',
                                    'value'   => $currency == 'LBP' ? format_lbp_input($lbp_line['price_lbp']) : to_currency_no_money((string) $item['price']),
                                    'dir'     => 'ltr',
                                    'onClick' => 'this.select();',
                                    'form'    => "cart_{$line}",
                                ]) ?>
                                <small class="text-muted" dir="ltr"><?= $currency == 'LBP' ? to_currency((string) $item['price']) : esc(format_lbp($lbp_line['price_lbp'])) ?></small>
                            </td>
                        <?php } else { ?>
                            <td>
                                <?php if ($currency == 'LBP') { ?><div dir="ltr"><?= esc(format_lbp($lbp_line['price_lbp'])) ?></div><small class="text-muted" dir="ltr"><?= to_currency((string) $item['price']) ?></small>
                                <?php } else { ?><div dir="ltr"><?= to_currency((string) $item['price']) ?></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_line['price_lbp'])) ?></small><?php } ?>
                                <?= form_input(['type' => 'hidden', 'name' => 'price', 'value' => $currency == 'LBP' ? format_lbp_input($lbp_line['price_lbp']) : to_currency_no_money((string) $item['price']), 'form' => "cart_{$line}"]) ?>
                            </td>
                        <?php } ?>

                        <td>
                            <?= form_input(['name' => 'quantity', 'class' => 'form-control input-sm', 'value' => to_quantity_decimals($item['quantity']), 'onClick' => 'this.select();', 'form' => "cart_{$line}"]) ?>
                        </td>
                        <td>
                            <?= form_dropdown(
                                'receiving_quantity',
                                $item['receiving_quantity_choices'],
                                $item['receiving_quantity'],
                                ['class' => 'form-control input-sm', 'form' => "cart_{$line}"],
                            ) ?>
                        </td>

                        <?php if ($items_module_allowed && $mode != 'requisition') { ?>
                            <td>
                                <div class="input-group">
                                    <?= form_input([
                                        'name'  => 'discount',
                                        'class' => 'form-control input-sm',
                                        'value' => $item['discount_type'] == FIXED
                                            ? ($currency == 'LBP' ? format_lbp_input(abs($lbp_line['discount_lbp'])) : to_currency_no_money((string) abs((float) $item['discount'])))
                                            : to_decimals($item['discount']),
                                        'dir'     => 'ltr',
                                        'onClick' => 'this.select();',
                                        'form'    => "cart_{$line}",
                                    ]) ?>
                                    <span class="input-group-btn">
                                        <?= form_checkbox([
                                            'id'           => 'discount_toggle',
                                            'name'         => 'discount_toggle',
                                            'value'        => 1,
                                            'data-toggle'  => 'toggle',
                                            'data-size'    => 'small',
                                            'data-onstyle' => 'success',
                                            'data-on'      => '<b>' . ($currency == 'LBP' ? 'LL' : '$') . '</b>',
                                            'data-off'     => '<b>%</b>',
                                            'data-line'    => $line,
                                            'checked'      => $item['discount_type'] == 1,
                                            'form'         => "cart_{$line}",
                                        ]) ?>
                                    </span>
                                </div>
                                <?php if ($item['discount_type'] == FIXED) { ?><small class="text-muted" dir="ltr"><?= $currency == 'LBP' ? to_currency((string) abs((float) $item['discount'])) : esc(format_lbp(abs($lbp_line['discount_lbp']))) ?></small><?php } ?>
                            </td>
                        <?php } else { ?>
                            <td>
                                <div dir="ltr"><?= $item['discount_type'] == FIXED
                                    ? ($currency == 'LBP' ? esc(format_lbp(abs($lbp_line['discount_lbp']))) : esc(to_currency_no_money((string) abs((float) $item['discount']))))
                                    : esc(to_decimals($item['discount'])) ?></div>
                                <?php if ($item['discount_type'] == FIXED) { ?><small class="text-muted" dir="ltr"><?= $currency == 'LBP' ? to_currency((string) abs((float) $item['discount'])) : esc(format_lbp(abs($lbp_line['discount_lbp']))) ?></small><?php } ?>
                            </td>
                            <?= form_input([
                                'type'  => 'hidden',
                                'name'  => 'discount',
                                'value' => $item['discount_type'] == FIXED
                                    ? ($currency == 'LBP' ? format_lbp_input(abs($lbp_line['discount_lbp'])) : to_currency_no_money((string) abs((float) $item['discount'])))
                                    : (string) $item['discount'],
                                'form' => "cart_{$line}",
                            ]) ?>
                        <?php } ?>
                        <?php if ($mode != 'requisition') { ?>
                            <td><?= form_input(['name' => 'free_quantity', 'class' => 'form-control input-sm', 'value' => to_quantity_decimals((string) abs($item['free_quantity'] ?? 0)), 'onClick' => 'this.select();', 'form' => "cart_{$line}"]) ?></td>
                        <?php } ?>
                        <td>
                            <?php if ($currency == 'LBP') { ?><div dir="ltr"><?= esc(format_lbp($lbp_line['total_lbp'])) ?></div><small class="text-muted" dir="ltr"><?= to_currency((string) $item['total']) ?></small>
                            <?php } else { ?><div dir="ltr"><?= to_currency((string) $item['total']) ?></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_line['total_lbp'])) ?></small><?php } ?>
                            <?php if ($mode != 'requisition' && (float) ($item['vat_rate'] ?? 0) != 0) { ?><br><small title="<?= esc(lang('Receivings.vat')) ?>"><span dir="ltr"><?= lang('Receivings.vat_short') ?> <?= (float) $item['vat_rate'] ?>%</span><br><span dir="ltr"><?= $currency == 'LBP' ? esc(format_lbp($lbp_line['vat_lbp'])) : to_currency((string) ($item['vat'] ?? 0)) ?></span></small><?php } ?>
                        </td>
                        <td>
                            <a href="javascript:$('#<?= esc("cart_{$line}", 'js') ?>').submit();" title=<?= lang(ucfirst($controller_name) . '.update') ?>>
                                <span class="glyphicon glyphicon-refresh"></span>
                            </a>
                            <?php if ($items_module_allowed && $mode != 'requisition') { ?>
                                <a class="modal-dlg receiving-item-edit" href="<?= esc(site_url('items/view/' . $item['item_id'])) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>" data-btn-submit="<?= esc(lang('Common.submit')) ?>" title="<?= esc(lang('Receivings.edit_item')) ?>" aria-label="<?= esc(lang('Receivings.edit_item')) ?>"><span class="glyphicon glyphicon-edit" aria-hidden="true"></span></a>
                            <?php } ?>
                        </td>
                    </tr>
                    <tr>
                        <?php if ($item['allow_alt_description'] == 1) {    // TODO: ===?
                            ?>
                            <td><?= lang('Sales.description_abbrv') . ':' ?></td>
                        <?php } ?>
                        <td colspan="<?= $item['allow_alt_description'] == 1 ? $column_count - 1 : $column_count ?>" style="text-align: left;">
                            <?php
                                if ($item['allow_alt_description'] == 1) {    // TODO: ===?
                                    echo form_input([
                                        'name'  => 'description',
                                        'class' => 'form-control input-sm',
                                        'value' => $item['description'],
                                        'form'  => "cart_{$line}",
                                    ]);
                                } else {
                                    if ($item['description'] != '') {    // TODO: !==?
                                        echo esc($item['description']);
                                        echo form_input(['type' => 'hidden', 'name' => 'description', 'value' => $item['description'], 'form' => "cart_{$line}"]);
                                    } else {
                                        echo '<i>' . lang('Sales.no_description') . '</i>';
                                        echo form_input(['type' => 'hidden', 'name' => 'description', 'value' => '', 'form' => "cart_{$line}"]);
                                    }
                                }
                    ?>
                            <?= form_input(['type' => 'hidden', 'name' => 'serialnumber', 'value' => $item['serialnumber'], 'form' => "cart_{$line}"]) ?>
                        </td>
                    </tr>

                    <?= form_close() ?>

            <?php
                }
            }
?>
        </tbody>
    </table>
</div>

<!-- Overall Receiving -->

<div id="overall_sale" class="panel panel-default">
    <div class="panel-body">
        <table class="sales_table_100" id="sale_totals">
            <tr>
                <?php if ($mode != 'requisition') { ?>
                    <th><?= lang('Receivings.subtotal') ?></th>
                    <th style="text-align: right;">
                        <?php if ($currency == 'LBP') { ?><div dir="ltr"><?= esc(format_lbp($lbp_totals['subtotal'])) ?></div><small class="text-muted" dir="ltr"><?= to_currency((string) $subtotal) ?></small>
                        <?php } else { ?><div dir="ltr"><?= to_currency((string) $subtotal) ?></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['subtotal'])) ?></small><?php } ?>
                    </th>
                <?php } else { ?>
                    <th style="width: 55%;"></th>
                    <th style="width: 45%; text-align: right;"></th>
                <?php } ?>
            </tr>
            <?php if ($mode != 'requisition') { ?>
                <tr>
                    <th><?= lang('Receivings.vat') ?></th>
                    <th style="text-align: right;">
                        <?php if ($currency == 'LBP') { ?><div dir="ltr"><?= esc(format_lbp($lbp_totals['vat'])) ?></div><small class="text-muted" dir="ltr"><?= to_currency((string) $vat_total) ?></small>
                        <?php } else { ?><div dir="ltr"><?= to_currency((string) $vat_total) ?></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['vat'])) ?></small><?php } ?>
                    </th>
                </tr>
                <tr>
                    <th><?= lang('Receivings.total_to_pay') ?></th>
                    <th style="text-align: right;">
                        <?php if ($currency == 'LBP') { ?><div dir="ltr"><?= esc(format_lbp($lbp_totals['total'])) ?></div><small class="text-muted" dir="ltr"><?= to_currency((string) $total) ?></small>
                        <?php } else { ?><div dir="ltr"><?= to_currency((string) $total) ?></div><small class="text-muted" dir="ltr"><?= esc(format_lbp($lbp_totals['total'])) ?></small><?php } ?>
                    </th>
                </tr>
            <?php } ?>
        </table>

        <?php if (count($cart) > 0) { ?>
            <div id="finish_sale">
                <?php if ($mode == 'requisition') { ?>

                    <?= form_open("{$controller_name}/requisitionComplete", ['id' => 'finish_receiving_form', 'class' => 'form-horizontal']) ?>
                    <?= form_input(['type' => 'hidden', 'name' => 'supplier_id', 'id' => 'finish_supplier_id', 'value' => $supplier_id ?? '']) ?>

                    <div class="form-group form-group-sm">
                        <label id="comment_label" for="comment"><?= lang('Common.comments') ?></label>
                        <?= form_textarea([
                            'name'  => 'comment',
                            'id'    => 'comment',
                            'class' => 'form-control input-sm',
                            'value' => $comment,
                            'rows'  => '4',
                        ]) ?>

                        <div class="btn btn-sm btn-danger pull-left" id="cancel_receiving_button">
                            <span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_receiving') ?>
                        </div>
                        <div class="btn btn-sm btn-success pull-right" id="finish_receiving_button">
                            <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_receiving') ?>
                        </div>
                    </div>

                    <?= form_close() ?>

                <?php } else { ?>

                    <?= form_open("{$controller_name}/complete", ['id' => 'finish_receiving_form', 'class' => 'form-horizontal']) ?>
                    <?= form_input(['type' => 'hidden', 'name' => 'supplier_id', 'id' => 'finish_supplier_id', 'value' => $supplier_id ?? '']) ?>

                    <div class="form-group form-group-sm">
                        <label id="comment_label" for="comment"><?= lang('Common.comments') ?></label>
                        <?= form_textarea([
                            'name'  => 'comment',
                            'id'    => 'comment',
                            'class' => 'form-control input-sm',
                            'value' => $comment,
                            'rows'  => '4',
                        ]) ?>
                        <div id="payment_details">
                            <table class="sales_table_100">
                                <tr>
                                    <td><?= lang(ucfirst($controller_name) . '.print_after_sale') ?></td>
                                    <td>
                                        <?= form_checkbox([
                                            'name'    => 'recv_print_after_sale',
                                            'id'      => 'recv_print_after_sale',
                                            'class'   => 'checkbox',
                                            'value'   => 1,
                                            'checked' => $print_after_sale == 1,
                                        ]) ?>
                                    </td>
                                </tr>
                                <?php if ($mode == 'receive') { ?>
                                    <tr>
                                        <td><?= lang(ucfirst($controller_name) . '.reference') ?></td>
                                        <td>
                                            <?= form_input([
                                                'name'  => 'recv_reference',
                                                'id'    => 'recv_reference',
                                                'class' => 'form-control input-sm',
                                                'value' => $reference,
                                                'size'  => 5,
                                            ]) ?>
                                        </td>
                                    </tr>
                                <?php } ?>
                                <tr>
                                    <td><?= lang('Sales.payment') ?></td>
                                    <td>
                                        <?= form_dropdown(
                                            'payment_type',
                                            $payment_options,
                                            [],
                                            [
                                                'id'         => 'payment_types',
                                                'class'      => 'selectpicker show-menu-arrow',
                                                'data-style' => 'btn-default btn-sm',
                                                'data-width' => 'auto',
                                            ],
                                        ) ?>
                                    </td>
                                </tr>
                                <tr>
                                    <td><?= lang('Sales.amount_tendered') ?></td>
                                    <td>
                                        <?= form_input([
                                            'name'  => 'amount_tendered',
                                            'value' => $amount_tendered_input ?? '',
                                            'class' => 'form-control input-sm',
                                            'size'  => '5',
                                        ]) ?>
                                    </td>
                                </tr>
                                <tr>
                                    <td><?= lang('Sales.change_due') ?></td>
                                    <td>
                                        <span
                                            id="receiving_change_due"
                                            data-currency="<?= esc($currency) ?>"
                                            data-total-usd="<?= esc((string) $total) ?>"
                                            data-total-lbp="<?= esc((string) $lbp_totals['total']) ?>"
                                            data-locale="<?= esc(str_replace('_', '-', $config['number_locale'] ?? 'en-US')) ?>"
                                        ></span>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <div class="btn btn-sm btn-danger pull-left" id="cancel_receiving_button">
                            <span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_receiving') ?>
                        </div>
                        <div class="btn btn-sm btn-success pull-right" id="finish_receiving_button">
                            <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_receiving') ?>
                        </div>
                    </div>

                    <?= form_close() ?>

                <?php } ?>
            </div>
        <?php } ?>
    </div>
</div>

<script type="text/javascript">
    $(document).ready(function() {
        let addItemInFlight = false;
        const pendingItemScans = [];
        const maxPendingItemScans = 20;
        const receivingRecoveryNoticeKey = 'ospos_receivings_recovery_notice';
        let receivingRecoveryInProgress = false;
        let focusItemAfterAdd = true;
        let deferredReceivingAction = null;
        let runningDeferredReceivingAction = false;
        let lastModeFormValues = {};
        // True while the answer to a scan may bring the merchant of a returned receiving.
        let acceptServerSupplier = false;
        let lastSelectedSupplierId = <?= json_encode((string) ($supplier_id ?? '')) ?>;
        let pendingItemDialogAction = { type: 'add' };
        const itemAddFailureMessage = <?= json_encode(lang(ucfirst($controller_name) . '.unable_to_add_item')) ?>;
        const receivingReloadedMessage = <?= json_encode(lang(ucfirst($controller_name) . '.register_reloaded_scan_again')) ?>;
        const queuedScansMessageTemplate = <?= json_encode(lang(ucfirst($controller_name) . '.queued_scans_not_submitted')) ?>;
        const pendingScansActionMessage = <?= json_encode(lang(ucfirst($controller_name) . '.pending_scans_action_wait')) ?>;
        const pendingReceivingActionMessage = <?= json_encode(lang(ucfirst($controller_name) . '.pending_receiving_action')) ?>;
        const pendingActionWaitForItemMessage = <?= json_encode(lang(ucfirst($controller_name) . '.pending_action_wait_for_item')) ?>;
        const failedAddCancelledActionMessage = <?= json_encode(lang(ucfirst($controller_name) . '.failed_add_cancelled_action')) ?>;
        const changedLineCancelledActionMessage = <?= json_encode(lang(ucfirst($controller_name) . '.changed_line_cancelled_action')) ?>;

        /**
         * Restores the latest merchant choice after the receiving register fragment is replaced.
         */
        const applySelectedSupplier = function() {
            const $picker = $('#receiving_supplier_id');
            if ($picker.length) {
                $picker.val(lastSelectedSupplierId);
                if ($picker.val() === null) {
                    $picker.val('');
                }
                if ($picker.hasClass('selectpicker')) {
                    $picker.selectpicker('refresh');
                }
                lastSelectedSupplierId = String($picker.val() || '');
            }

            $('#finish_supplier_id').val(lastSelectedSupplierId);
        };

        /**
         * Parses an amount using the configured decimal and grouping marks and Arabic digits.
         */
        const parseReceivingAmount = function(value, locale) {
            const digitMap = '٠١٢٣٤٥٦٧٨٩';
            const persianDigitMap = '۰۱۲۳۴۵۶۷۸۹';
            let decimalMark = '.';
            let groupMarks = [',', '٬', ' ', '\u00a0', '\u202f'];

            try {
                const parts = new Intl.NumberFormat(locale).formatToParts(12345.6);
                decimalMark = parts.find(function(part) { return part.type === 'decimal'; }).value;
                groupMarks = parts.filter(function(part) { return part.type === 'group'; }).map(function(part) { return part.value; });
            } catch (error) {
                // The simple separators below still parse ordinary English and Arabic input.
            }

            let normalized = String(value || '')
                .replace(/[٠-٩]/g, function(digit) { return String(digitMap.indexOf(digit)); })
                .replace(/[۰-۹]/g, function(digit) { return String(persianDigitMap.indexOf(digit)); })
                .replace(/[٫]/g, '.');

            if (decimalMark !== '.') {
                normalized = normalized.split(decimalMark).join('.');
            }
            groupMarks.forEach(function(mark) {
                if (mark !== decimalMark) {
                    normalized = normalized.split(mark).join('');
                }
            });
            normalized = normalized.replace(/[٬\s\u00a0\u202f]/g, '').replace(/[^0-9.+-]/g, '');

            const amount = Number.parseFloat(normalized);

            return Number.isFinite(amount) ? amount : null;
        };

        /**
         * Shows the change due in the selected receiving currency.
         */
        const updateReceivingChangeDue = function() {
            const $change = $('#receiving_change_due');
            const tendered = parseReceivingAmount($('[name="amount_tendered"]').val(), $change.data('locale') || 'en-US');
            if (!$change.length || tendered === null) {
                $change.text('');

                return;
            }

            const currency = String($change.data('currency') || 'USD');
            const total = Number.parseFloat(currency === 'LBP' ? $change.data('total-lbp') : $change.data('total-usd')) || 0;
            const change = tendered - total;
            const locale = String($change.data('locale') || 'en-US');
            const formatted = currency === 'LBP'
                ? new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(Math.round(change)) + ' LL'
                : new Intl.NumberFormat(locale, { style: 'currency', currency: 'USD' }).format(change);

            $change.text(formatted);
        };

        /**
         * Returns true while an add or queued scan can still change the server cart.
         */
        const receivingHasPendingScans = function() {
            return addItemInFlight || pendingItemScans.length > 0;
        };

        /**
         * Saves operator values with the server values and cart item identity they started from.
         */
        const captureInputState = function($inputs, onlyChanged = false) {
            const seenNames = {};
            const inputState = [];

            $inputs.each(function() {
                const name = this.name || '';
                const formId = this.form ? this.form.id : '';
                const stateKey = formId + ':' + name;
                const nameIndex = seenNames[stateKey] || 0;
                seenNames[stateKey] = nameIndex + 1;
                const isChoice = this.type === 'checkbox' || this.type === 'radio';
                const isSelect = this.tagName.toLowerCase() === 'select';
                const hasChanged = isChoice
                    ? this.checked !== this.defaultChecked
                    : isSelect
                        ? Array.from(this.options).some(function(option) {
                            return option.selected !== option.defaultSelected;
                        })
                        : this.value !== this.defaultValue;

                if (onlyChanged && !hasChanged) {
                    return;
                }

                inputState.push({
                    id: this.id || '',
                    name: name,
                    formId: formId,
                    nameIndex: nameIndex,
                    type: this.type || this.tagName.toLowerCase(),
                    value: $(this).val(),
                    checked: this.checked,
                    serverValue: this.type === 'checkbox' || this.type === 'radio'
                        ? this.defaultChecked
                        : this.tagName.toLowerCase() === 'select'
                            ? Array.from(this.options).filter(function(option) {
                                return option.defaultSelected;
                            }).map(function(option) {
                                return option.value;
                            })
                            : this.defaultValue,
                    itemId: this.form ? this.form.getAttribute('data-item-id') || '' : '',
                });
            });

            return inputState;
        };

        /**
         * Returns the value the server last sent for a field.
         */
        const fieldServerValue = function(field) {
            if (field.type === 'checkbox' || field.type === 'radio') {
                return field.defaultChecked;
            }

            if (field.tagName.toLowerCase() === 'select') {
                return Array.from(field.options).filter(function(option) {
                    return option.defaultSelected;
                }).map(function(option) {
                    return option.value;
                });
            }

            return field.defaultValue;
        };

        /**
         * Checks whether the server changed a field the operator also changed in a delayed line edit.
         */
        const lineEditConflictsWithServer = function(form, inputState) {
            return inputState.some(function(state) {
                const operatorChanged = state.type === 'checkbox' || state.type === 'radio'
                    ? state.checked !== state.serverValue
                    : JSON.stringify(state.value) !== JSON.stringify(state.serverValue);
                if (!operatorChanged || state.name === '') {
                    return false;
                }

                const field = Array.from(form.elements).filter(function(element) {
                    return element.name === state.name;
                })[state.nameIndex];

                return field !== undefined && JSON.stringify(fieldServerValue(field)) !== JSON.stringify(state.serverValue);
            });
        };

        /**
         * Restores saved values to matching fields, optionally only while the server value is unchanged.
         */
        const restoreInputState = function($container, inputState, onlyIfServerValueMatches = false) {
            const $inputs = $container.filter(':input').add($container.find(':input'));

            inputState.forEach(function(state) {
                let $matches = $();

                if (state.formId !== '' && state.name !== '') {
                    $matches = $inputs.filter(function() {
                        return this.name === state.name && (this.form ? this.form.id : '') === state.formId;
                    });
                } else if (state.id !== '') {
                    $matches = $inputs.filter(function() {
                        return this.id === state.id;
                    });
                } else if (state.name !== '') {
                    $matches = $inputs.filter(function() {
                        return this.name === state.name && (this.form ? this.form.id : '') === state.formId;
                    });
                }

                const $field = $matches.eq(state.nameIndex);
                if (!$field.length) {
                    return;
                }

                const field = $field[0];
                if (state.itemId !== '' && (!field.form || field.form.getAttribute('data-item-id') !== state.itemId)) {
                    return;
                }

                if (onlyIfServerValueMatches && JSON.stringify(fieldServerValue(field)) !== JSON.stringify(state.serverValue)) {
                    return;
                }

                if (state.type === 'checkbox' || state.type === 'radio') {
                    if ($field.attr('data-toggle') === 'toggle') {
                        $field.bootstrapToggle('destroy');
                        $field.prop('checked', state.checked);
                        $field.bootstrapToggle();
                    } else {
                        $field.prop('checked', state.checked);
                    }
                } else {
                    $field.val(state.value);
                }

                if ($field.hasClass('selectpicker')) {
                    $field.selectpicker('refresh');
                }

            });
        };

        /**
         * Records the focused input and cursor so a fragment swap can restore them.
         */
        const captureReceivingFocus = function() {
            const activeElement = document.activeElement;
            const $activeElement = $(activeElement);
            const root = $activeElement.closest('#register_wrapper, #overall_sale');

            if (!root.length || !activeElement.name && !activeElement.id) {
                return null;
            }

            let selectionStart = null;
            let selectionEnd = null;
            let selectionDirection = null;
            try {
                selectionStart = activeElement.selectionStart;
                selectionEnd = activeElement.selectionEnd;
                selectionDirection = activeElement.selectionDirection;
            } catch (error) {
                // Some controls do not expose a text selection.
            }

            return {
                rootId: root.attr('id'),
                id: activeElement.id || '',
                name: activeElement.name || '',
                formId: activeElement.form ? activeElement.form.id : '',
                selectionStart: selectionStart,
                selectionEnd: selectionEnd,
                selectionDirection: selectionDirection,
            };
        };

        /**
         * Restores focus and text selection to the matching control after a fragment swap.
         */
        const restoreReceivingFocus = function(focusState) {
            if (!focusState) {
                $('#item').focus();

                return;
            }

            const $root = $('#' + focusState.rootId);
            let $field = $();

            if (focusState.formId !== '' && focusState.name !== '') {
                $field = $root.find(':input').filter(function() {
                    return this.name === focusState.name && (this.form ? this.form.id : '') === focusState.formId;
                }).first();
            }

            if (!$field.length && focusState.id !== '') {
                $field = $root.find(':input').filter(function() {
                    return this.id === focusState.id;
                }).first();
            }

            if (!$field.length && focusState.name !== '') {
                $field = $root.find(':input').filter(function() {
                    return this.name === focusState.name && (this.form ? this.form.id : '') === focusState.formId;
                }).first();
            }

            if (!$field.length) {
                $('#item').focus();

                return;
            }

            $field.trigger('focus');
            const field = $field[0];
            if (typeof field.setSelectionRange === 'function' && focusState.selectionStart !== null && focusState.selectionEnd !== null) {
                try {
                    field.setSelectionRange(focusState.selectionStart, focusState.selectionEnd, focusState.selectionDirection || 'none');
                } catch (error) {
                    // The saved control may no longer allow a text selection.
                }
            }
        };

        /**
         * Reads mode and location values before a form submit is delayed behind scans.
         */
        const readModeFormValues = function() {
            const values = {};
            $('#mode_form').serializeArray().forEach(function(field) {
                values[field.name] = field.value;
            });
            // The merchant is kept in lastSelectedSupplierId, so a delayed action cannot restore an older one.
            delete values.supplier_id;

            return values;
        };

        /**
         * Restores the last server-confirmed mode and location selections.
         */
        const restoreModeFormValues = function(values) {
            Object.keys(values).forEach(function(name) {
                const $field = $('#mode_form').find(':input').filter(function() {
                    return this.name === name;
                });
                $field.val(values[name]);
                if ($field.hasClass('selectpicker')) {
                    $field.selectpicker('refresh');
                }
            });
        };

        /**
         * Queues one form or navigation action until all item adds have finished.
         */
        const deferReceivingAction = function(action) {
            if (runningDeferredReceivingAction) {
                return false;
            }

            if (!receivingHasPendingScans() && deferredReceivingAction === null && !receivingRecoveryInProgress) {
                return false;
            }

            if (deferredReceivingAction !== null) {
                $.notify({ message: pendingReceivingActionMessage }, { type: 'warning' });

                return true;
            }

            deferredReceivingAction = action;
            $.notify({ message: pendingScansActionMessage }, { type: 'info' });

            return true;
        };

        /**
         * Reloads Receivings when its cart may be out of sync and records any dropped scans.
         */
        const recoverReceiving = function(additionalDiscardedScans = 0) {
            if (receivingRecoveryInProgress) {
                return;
            }

            receivingRecoveryInProgress = true;
            const discardedScanCount = pendingItemScans.length + additionalDiscardedScans;
            pendingItemScans.length = 0;
            deferredReceivingAction = null;
            const queuedScanMessage = discardedScanCount > 0
                ? ' ' + queuedScansMessageTemplate.replace('{0}', discardedScanCount)
                : '';
            const recoveryMessage = [itemAddFailureMessage, receivingReloadedMessage + queuedScanMessage].join(' ');

            try {
                sessionStorage.setItem(receivingRecoveryNoticeKey, recoveryMessage);
            } catch (error) {
                // The visible notification below still warns the user if storage is unavailable.
            }

            $.notify({ message: recoveryMessage }, { type: 'danger' });
            window.location.replace("<?= site_url('receivings') ?>");
        };

        /**
         * Shows the warning saved before the last authoritative Receivings reload.
         */
        const showReceivingRecoveryNotice = function() {
            let recoveryMessage = null;

            try {
                recoveryMessage = sessionStorage.getItem(receivingRecoveryNoticeKey);
                sessionStorage.removeItem(receivingRecoveryNoticeKey);
            } catch (error) {
                return;
            }

            if (recoveryMessage) {
                $.notify({ message: recoveryMessage }, { type: 'danger' });
            }
        };

        /**
         * Runs a saved action after scans settle and drops line actions if their item moved.
         */
        const runDeferredReceivingAction = function() {
            if (deferredReceivingAction === null || receivingHasPendingScans() || receivingRecoveryInProgress) {
                return;
            }

            if (String($('#item').val() || '').trim() !== '') {
                if (!deferredReceivingAction.waitingForItem) {
                    deferredReceivingAction.waitingForItem = true;
                    $.notify({ message: pendingActionWaitForItemMessage }, { type: 'warning' });
                }

                return;
            }

            if ($('.modal:visible').length > 0) {
                return;
            }

            const action = deferredReceivingAction;
            deferredReceivingAction = null;

            if ((action.type === 'edit' || action.type === 'delete') && !isReceivingLineStillCurrent(action)) {
                $.notify({ message: changedLineCancelledActionMessage }, { type: 'warning' });

                return;
            }

            runningDeferredReceivingAction = true;

            if (action.type === 'mode') {
                restoreModeFormValues(action.values);
                $('#mode_form').trigger('submit');
            } else if (action.type === 'currency') {
                restoreModeFormValues(action.values);
                submitCurrencyChange(action.values, action.previousCurrency);
            } else if (action.type === 'finish') {
                $('#finish_receiving_form').trigger('submit');
            } else if (action.type === 'cancel') {
                if (confirm('<?= lang(ucfirst($controller_name) . '.confirm_cancel_receiving') ?>')) {
                    $('#finish_receiving_form').attr('action', '<?= esc("{$controller_name}/cancelReceiving") ?>').trigger('submit');
                }
            } else if (action.type === 'edit') {
                const form = document.getElementById(action.formId);
                if (form && lineEditConflictsWithServer(form, action.values)) {
                    $.notify({ message: changedLineCancelledActionMessage }, { type: 'warning' });
                } else if (form) {
                    // The discount toggle adds discount_type on the fly; the swapped-in form no longer has it.
                    action.values.forEach(function(state) {
                        if (state.name === 'discount_type' && form.elements.namedItem('discount_type') === null) {
                            $(form).append($('<input>').attr('type', 'hidden').attr('name', 'discount_type').val(state.value));
                        }
                    });
                    // Keep values a queued scan changed on the server, such as a merged quantity.
                    restoreInputState($(form.elements), action.values, true);
                    $(form).trigger('submit');
                }
            } else if (action.type === 'delete') {
                window.location.href = action.href;
            } else if (action.type === 'refresh') {
                submitItemRefresh(action.itemId);
            }

            runningDeferredReceivingAction = false;
        };

        /**
         * Checks the add response, replaces cart fragments, and keeps only still-valid operator values.
         */
        const renderAddItemResponse = function(response, preserveUnsaved = false) {
            if (typeof response !== 'string') {
                recoverReceiving();

                return false;
            }

            const scanBuffer = $('#item').val();
            const focusState = captureReceivingFocus();
            focusItemAfterAdd = !focusState || focusState.id === 'item';
            const cartInputState = captureInputState($('#cart_contents :input'), true);
            const overallSaleInputState = captureInputState($('#overall_sale :input'), true);
            const responseDocument = document.implementation.createHTMLDocument('receiving-response');
            responseDocument.documentElement.innerHTML = response;
            const $response = $(responseDocument);
            const $register = $response.find('#register_wrapper');
            const $sale = $response.find('#overall_sale');
            const $item = $response.find('#add_item_form #item');
            const $message = $response.find('.alert-danger, .alert-warning, .alert-success').first();
            const addHasErrorOrWarning = $response.find('.alert-danger, .alert-warning').length > 0;

            if ($register.length !== 1 || $sale.length !== 1 || $item.length !== 1 || !$('#register_wrapper').length || !$('#overall_sale').length) {
                recoverReceiving();

                return false;
            }

            $('#register_wrapper').prevAll('.alert').remove();
            if ($message.length) {
                $('#register_wrapper').before($message.clone());
            }
            $('#register_wrapper').replaceWith($register);
            $('#overall_sale').replaceWith($sale);

            bindReceivingHandlers();
            restoreInputState($('#register_wrapper'), cartInputState, !preserveUnsaved);
            restoreInputState($('#overall_sale'), overallSaleInputState, !preserveUnsaved);
            if (acceptServerSupplier && $('#receiving_supplier_id').length) {
                lastSelectedSupplierId = String($('#receiving_supplier_id').val() || '');
            }
            applySelectedSupplier();
            updateReceivingChangeDue();
            lastModeFormValues = readModeFormValues();
            $('#item').val(scanBuffer);
            restoreReceivingFocus(focusState);

            if (addHasErrorOrWarning && deferredReceivingAction !== null) {
                deferredReceivingAction = null;
                $.notify({ message: failedAddCancelledActionMessage }, { type: 'warning' });
            }

            return !addHasErrorOrWarning;
        };

        /**
         * Checks that a delayed line action still points to the same cart line and item.
         */
        const isReceivingLineStillCurrent = function(action) {
            const form = document.getElementById('cart_' + action.line);

            return action.line !== '' && action.itemId !== '' && form !== null
                && form.getAttribute('data-line') === action.line
                && form.getAttribute('data-item-id') === action.itemId;
        };

        /**
         * Sends one item through the background add path and queues scans that arrive while it runs.
         */
        const submitItemScan = function(item, scanBuffer = '') {
            const itemValue = String(item).trim();
            if (itemValue === '' || receivingRecoveryInProgress) {
                return;
            }

            if (addItemInFlight) {
                if (pendingItemScans.length >= maxPendingItemScans) {
                    recoverReceiving(1);

                    return;
                }

                pendingItemScans.push(itemValue);
                if (String($('#item').val() || '').trim() === itemValue) {
                    $('#item').val('');
                }

                return;
            }

            addItemInFlight = true;
            acceptServerSupplier = true;
            const $form = $('#add_item_form');
            const $input = $('#item');
            $input.val(itemValue);
            $form.ajaxSubmit({
                dataType: 'html',
                data: {
                    supplier_id: lastSelectedSupplierId,
                },
                timeout: 10000,
                beforeSubmit: function() {
                    $input.val(scanBuffer);
                },
                success: function(response) {
                    renderAddItemResponse(response);
                },
                error: function() {
                    recoverReceiving();
                },
                complete: function() {
                    if (receivingRecoveryInProgress) {
                        return;
                    }

                    addItemInFlight = false;
                    if (pendingItemScans.length > 0) {
                        const nextScan = pendingItemScans.shift();
                        submitItemScan(nextScan, $('#item').val());
                    } else {
                        if (deferredReceivingAction !== null) {
                            runDeferredReceivingAction();
                        } else if (focusItemAfterAdd) {
                            $('#item').focus();
                        }
                    }
                }
            });
        };

        /**
         * Refreshes saved item details in existing receiving lines through the scan queue.
         */
        const submitItemRefresh = function(itemId) {
            if (itemId === '' || receivingRecoveryInProgress) {
                return;
            }
            if (receivingHasPendingScans()) {
                deferReceivingAction({ type: 'refresh', itemId: String(itemId) });

                return;
            }

            addItemInFlight = true;
            acceptServerSupplier = false;
            $.ajax({
                url: '<?= esc("{$controller_name}/refreshItem") ?>',
                method: 'POST',
                dataType: 'html',
                timeout: 10000,
                data: {
                    item_id: itemId,
                    comment: $('#comment').val() || '',
                    recv_reference: $('#recv_reference').val() || '',
                    supplier_id: lastSelectedSupplierId,
                },
                success: function(response) {
                    if (!renderAddItemResponse(response, true)) {
                        $.notify({ message: failedAddCancelledActionMessage }, { type: 'warning' });
                    }
                },
                error: function() {
                    recoverReceiving();
                },
                complete: function() {
                    if (receivingRecoveryInProgress) {
                        return;
                    }
                    addItemInFlight = false;
                    if (pendingItemScans.length > 0) {
                        submitItemScan(pendingItemScans.shift(), $('#item').val());
                    } else if (deferredReceivingAction !== null) {
                        runDeferredReceivingAction();
                    }
                }
            });
        };

        /**
         * Saves changed lines in their current currency, then changes currency and re-renders the cart.
         */
        const submitCurrencyChange = function(values, previousCurrency) {
            const changedLineIds = [];
            $('#cart_contents form[id^="cart_"]').each(function() {
                if (captureInputState($(this.elements), true).length > 0) {
                    changedLineIds.push(this.getAttribute('data-line'));
                }
            });

            addItemInFlight = true;
            acceptServerSupplier = false;
            const changeCurrency = function() {
                const currentCurrency = values.currency || $('#receiving_currency').val() || 'USD';
                const requestData = Object.assign({}, values, {
                    currency: currentCurrency,
                    previous_currency: previousCurrency,
                    supplier_id: lastSelectedSupplierId,
                    amount_tendered: $('[name="amount_tendered"]').val() || '',
                    comment: $('#comment').val() || '',
                    recv_reference: $('#recv_reference').val() || '',
                });
                $.ajax({
                    url: '<?= esc("{$controller_name}/changeCurrency") ?>',
                    method: 'POST',
                    dataType: 'html',
                    timeout: 10000,
                    data: requestData,
                    success: function(response) {
                        if (!renderAddItemResponse(response)) {
                            $.notify({ message: failedAddCancelledActionMessage }, { type: 'warning' });
                        }
                    },
                    error: function() {
                        recoverReceiving();
                    },
                    complete: finishCurrencyChange,
                });
            };

            const saveLine = function(index) {
                if (index >= changedLineIds.length) {
                    changeCurrency();

                    return;
                }

                const form = document.getElementById('cart_' + changedLineIds[index]);
                if (!form) {
                    saveLine(index + 1);

                    return;
                }
                const discountToggle = form.elements.namedItem('discount_toggle');
                if (discountToggle && form.elements.namedItem('discount_type') === null) {
                    $(form).append($('<input>').attr('type', 'hidden').attr('name', 'discount_type').val(discountToggle.checked ? 1 : 0));
                }

                $.ajax({
                    url: form.action,
                    method: 'POST',
                    dataType: 'html',
                    timeout: 10000,
                    data: $(form).serialize(),
                    success: function(response) {
                        if (renderAddItemResponse(response)) {
                            saveLine(index + 1);
                        } else {
                            finishCurrencyChange();
                        }
                    },
                    error: function() {
                        recoverReceiving();
                    },
                });
            };

            const finishCurrencyChange = function() {
                if (receivingRecoveryInProgress) {
                    return;
                }
                addItemInFlight = false;
                if (pendingItemScans.length > 0) {
                    submitItemScan(pendingItemScans.shift(), $('#item').val());
                } else if (deferredReceivingAction !== null) {
                    runDeferredReceivingAction();
                }
            };

            saveLine(0);
        };

        /**
         * Binds Receivings controls again after the returned cart fragments replace the old ones.
         */
        const bindReceivingHandlers = function() {
            $('#mode_form').off('submit.receiving').on('submit.receiving', function(event) {
                if (runningDeferredReceivingAction) {
                    return true;
                }

                const requestedValues = readModeFormValues();
                const isCurrencyChange = this.action.indexOf('/changeCurrency') !== -1;
                const action = isCurrencyChange
                    ? { type: 'currency', values: requestedValues, previousCurrency: lastModeFormValues.currency || 'USD' }
                    : { type: 'mode', values: requestedValues };
                if (deferReceivingAction(action)) {
                    event.preventDefault();
                    restoreModeFormValues(lastModeFormValues);

                    return false;
                }

                return true;
            });

            $('#receiving_currency').off('change.receiving').on('change.receiving', function(event) {
                event.preventDefault();
                const requestedValues = readModeFormValues();
                const previousCurrency = lastModeFormValues.currency || 'USD';
                if (deferReceivingAction({ type: 'currency', values: requestedValues, previousCurrency: previousCurrency })) {
                    restoreModeFormValues(lastModeFormValues);

                    return false;
                }
                submitCurrencyChange(requestedValues, previousCurrency);

                return false;
            });

            $('#receiving_supplier_id').off('change.receiving').on('change.receiving', function() {
                lastSelectedSupplierId = String($(this).val() || '');
                acceptServerSupplier = false;
                $('#finish_supplier_id').val(lastSelectedSupplierId);
                $.post('<?= esc("{$controller_name}/setSupplier") ?>', {
                    supplier_id: lastSelectedSupplierId
                });
            });

            $('#finish_receiving_form').off('submit.receivingMerchant').on('submit.receivingMerchant', function() {
                const $picker = $('#receiving_supplier_id');
                if ($picker.length) {
                    lastSelectedSupplierId = String($picker.val() || '');
                }
                $('#finish_supplier_id').val(lastSelectedSupplierId);
            });

            $('#register_wrapper').off('submit.receiving', 'form[id^="cart_"]').on('submit.receiving', 'form[id^="cart_"]', function(event) {
                if (runningDeferredReceivingAction) {
                    return true;
                }

                const action = {
                    type: 'edit',
                    formId: this.id,
                    line: this.getAttribute('data-line') || '',
                    itemId: this.getAttribute('data-item-id') || '',
                    values: captureInputState($(this.elements)),
                };
                if (deferReceivingAction(action)) {
                    event.preventDefault();

                    return false;
                }

                return true;
            });

            $('#register_wrapper a[href*="deleteItem"]').off('click.receiving').on('click.receiving', function(event) {
                const match = this.href.match(/\/deleteItem\/([^/?#]+)/);
                const line = match ? match[1] : '';
                const form = line === '' ? null : document.getElementById('cart_' + line);
                const action = {
                    type: 'delete',
                    href: this.href,
                    line: form ? form.getAttribute('data-line') || '' : '',
                    itemId: form ? form.getAttribute('data-item-id') || '' : '',
                };
                if (deferReceivingAction(action)) {
                    event.preventDefault();

                    return false;
                }

                return true;
            });

            $('#finish_receiving_form').off('submit.receiving').on('submit.receiving', function(event) {
                if (runningDeferredReceivingAction) {
                    return true;
                }

                const isCancel = this.action.indexOf('/cancelReceiving') !== -1;
                const action = { type: isCancel ? 'cancel' : 'finish' };
                if (deferReceivingAction(action)) {
                    event.preventDefault();

                    return false;
                }

                return true;
            });

            $('#add_item_form').off('submit.receiving').on('submit.receiving', function(event) {
                event.preventDefault();
                submitItemScan($('#item').val());

                return false;
            });

            $('#item').autocomplete({
                source: '<?= esc("{$controller_name}/stockItemSearch") ?>',
                minLength: 0,
                delay: 10,
                autoFocus: false,
                select: function(event, ui) {
                    $(this).val(ui.item.value);
                    submitItemScan(ui.item.value);

                    return false;
                }
            });

            $('#item').off('keypress.receiving').on('keypress.receiving', function(event) {
                if (event.which == 13) {
                    submitItemScan($(this).val());

                    return false;
                }
            });

            $('#item').off('input.receiving').on('input.receiving', function() {
                if (deferredReceivingAction !== null) {
                    runDeferredReceivingAction();
                }
            });

            $('#item').off('dblclick.receiving').on('dblclick.receiving', function() {
                $(this).autocomplete('search');
            });

            $('#comment').off('keyup.receiving').on('keyup.receiving', function() {
                $.post('<?= esc("{$controller_name}/setComment") ?>', {
                    comment: $('#comment').val()
                });
            });

            $('#recv_reference').off('keyup.receiving').on('keyup.receiving', function() {
                $.post('<?= esc("{$controller_name}/setReference") ?>', {
                    recv_reference: $('#recv_reference').val()
                });
            });

            $('#recv_print_after_sale').off('change.receiving').on('change.receiving', function() {
                $.post('<?= esc("{$controller_name}/setPrintAfterSale") ?>', {
                    recv_print_after_sale: $(this).is(':checked')
                });
            });

            $('#finish_receiving_button').off('click.receiving').on('click.receiving', function() {
                if (deferReceivingAction({ type: 'finish' })) {
                    return false;
                }

                $('#finish_receiving_form').trigger('submit');
            });

            $('#cancel_receiving_button').off('click.receiving').on('click.receiving', function() {
                if (deferReceivingAction({ type: 'cancel' })) {
                    return false;
                }

                if (confirm('<?= lang(ucfirst($controller_name) . '.confirm_cancel_receiving') ?>')) {
                    $('#finish_receiving_form').attr('action', '<?= esc("{$controller_name}/cancelReceiving") ?>');
                    $('#finish_receiving_form').trigger('submit');
                }
            });

            $('#cart_contents input').off('keypress.receiving').on('keypress.receiving', function(event) {
                if (event.which == 13) {
                    $(this).parents('tr').prevAll('form:first').submit();
                }
            });

            $('[name="price"],[name="quantity"],[name="receiving_quantity"],[name="discount"],[name="free_quantity"],[name="description"],[name="serialnumber"]')
                .off('change.receiving')
                .on('change.receiving', function() {
                    $(this).parents('tr').prevAll('form:first').submit();
                });

            $('[name="amount_tendered"]').off('input.receiving change.receiving').on('input.receiving change.receiving', updateReceivingChangeDue);

            $('[name="discount_toggle"]').off('change.receiving').on('change.receiving', function() {
                const input = $('<input>').attr('type', 'hidden').attr('name', 'discount_type').val($(this).prop('checked') ? 1 : 0);
                $('#cart_' + $(this).attr('data-line')).append(input);
                $('#cart_' + $(this).attr('data-line')).submit();
            });

            $('.selectpicker').selectpicker();
            // Only the checkboxes: the plugin wrapper div also carries data-toggle="toggle", and setting it
            // up again on a page load nests a second switch with the default On/Off labels (issue #212).
            $('input[type=checkbox][data-toggle="toggle"]').bootstrapToggle();
            dialog_support.init('a.modal-dlg, button.modal-dlg');
            // Bound on the buttons themselves and after init(), which removes their click handlers and stops bubbling.
            $('#new_item_button').on('click.receivingdialog', function() {
                pendingItemDialogAction = { type: 'add' };
            });
            $('.receiving-item-edit').on('click.receivingdialog', function() {
                pendingItemDialogAction = { type: 'refresh', itemId: this.getAttribute('data-item-id') || '' };
            });
            $(document).off('hidden.bs.modal.receiving').on('hidden.bs.modal.receiving', function() {
                if (deferredReceivingAction !== null) {
                    runDeferredReceivingAction();
                }
            });
            updateReceivingChangeDue();
        };

        /**
         * Adds a newly created item through the same queued path as a barcode scan.
         */
        table_support.handle_submit = function(resource, response, stay_open) {
            if (response.success) {
                const action = pendingItemDialogAction;
                pendingItemDialogAction = { type: 'add' };
                if (action.type === 'refresh') {
                    submitItemRefresh(action.itemId);
                } else {
                    submitItemScan(response.id, $('#item').val());
                }
            }
        };

        showReceivingRecoveryNotice();
        bindReceivingHandlers();
        applySelectedSupplier();
        lastModeFormValues = readModeFormValues();
        $('#item').focus();
    });
</script>

<?= view('partial/footer') ?>
