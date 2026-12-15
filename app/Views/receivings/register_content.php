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
$op_status = $op_status ?? (isset($error) ? 'error' : 'ok');
$message   = $error ?? '';
$pieces    = 0.0;

foreach ($cart as $cart_line) {
    $pieces += abs((float) ($cart_line['quantity'] ?? 0)) * (float) ($cart_line['receiving_quantity'] ?? 1);
}
$client_config = [
    'urls' => [
        'add'         => site_url($controller_name . '/add'),
        'edit'        => site_url($controller_name . '/editItem/'),
        'delete'      => site_url($controller_name . '/deleteItem/'),
        'refresh'     => site_url($controller_name . '/refreshItem'),
        'currency'    => site_url($controller_name . '/changeCurrency'),
        'supplier'    => site_url($controller_name . '/setSupplier'),
        'comment'     => site_url($controller_name . '/setComment'),
        'reference'   => site_url($controller_name . '/setReference'),
        'print'       => site_url($controller_name . '/setPrintAfterSale'),
        'mode'        => site_url($controller_name . '/changeMode'),
        'stockSearch' => site_url($controller_name . '/stockItemSearch'),
        'login'       => site_url('login'),
    ],
    'messages' => [
        'scan'              => lang('Receivings.find_or_scan_item'),
        'added'             => lang('Receivings.scan_added'),
        'quantityRaised'    => lang('Receivings.scan_quantity_raised'),
        'notFound'          => lang('Receivings.unable_to_add_item'),
        'notSaved'          => lang('Receivings.not_saved'),
        'noAnswer'          => lang('Receivings.no_answer'),
        'tryAgain'          => lang('Receivings.try_again'),
        'remove'            => lang('Common.remove'),
        'saving'            => lang('Receivings.saving'),
        'lineNotSaved'      => lang('Receivings.line_not_saved'),
        'linesNotSaved'     => lang('Receivings.lines_not_saved'),
        'finishWaiting'     => lang('Receivings.finish_waiting'),
        'finishFailed'      => lang('Receivings.finish_failed'),
        'changedLine'       => lang('Receivings.changed_line_cancelled_action'),
        'currencyRetry'     => lang('Receivings.currency_changed_retry'),
        'failedPermission'  => lang('Receivings.error_editing_item'),
        'confirmCancel'     => lang('Receivings.confirm_cancel_receiving'),
        'finishScanPending' => lang('Receivings.finish_scan_pending'),
        'more'              => lang('Receivings.more'),
        'less'              => lang('Receivings.less'),
        'reloaded'          => lang('Receivings.register_reloaded_scan_again'),
        'items'             => lang('Receivings.items_count'),
        'pieces'            => lang('Receivings.pieces_count'),
        'stock'             => lang('Receivings.in_stock'),
        'cost'              => lang('Receivings.cost_per_piece'),
        'qty'               => lang('Receivings.quantity'),
        'free'              => lang('Receivings.free'),
    ],
    'numberLocale' => str_replace('_', '-', $config['number_locale'] ?? 'en-US'),
    'currency'     => $currency,
];
?>

<div
    class="receivings-page"
    data-op-status="<?= esc($op_status) ?>"
    data-message="<?= esc($message) ?>"
    data-last-op="<?= esc((string) ($last_op ?? 0)) ?>"
    data-mode="<?= esc($mode) ?>"
    data-currency="<?= esc($currency) ?>"
    data-config="<?= esc(json_encode($client_config, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP), 'attr') ?>"
>
    <?php if (isset($error)) { ?>
        <div class="alert alert-danger receiving-message" role="alert"><?= esc($error) ?></div>
    <?php } ?>
    <?php if (! empty($warning)) { ?>
        <div class="alert alert-warning receiving-message" role="alert"><?= esc($warning) ?></div>
    <?php } ?>
    <?php if (isset($success)) { ?>
        <div class="alert alert-success receiving-message" role="status"><?= esc($success) ?></div>
    <?php } ?>

    <?php if ($mode === 'return') { ?>
        <div class="receiving-return-banner" role="status"><?= esc(lang('Receivings.return_banner')) ?></div>
    <?php } ?>

    <div id="register_wrapper">
        <?= form_open(site_url($controller_name . '/changeMode'), ['id' => 'mode_form', 'class' => 'receiving-panel']) ?>
            <div class="receiving-fields">
                <?php if ($mode !== 'requisition') { ?>
                    <div class="receiving-field receiving-merchant">
                        <label for="receiving_supplier_id"><?= lang('Receivings.merchant') ?></label>
                        <?= form_dropdown('supplier_id', $supplier_options, $supplier_id ?? '', [
                            'id'               => 'receiving_supplier_id', 'class' => 'form-control input-sm selectpicker',
                            'data-live-search' => 'true', 'aria-label' => lang('Receivings.merchant'),
                        ]) ?>
                    </div>
                    <div class="receiving-field receiving-currency">
                        <label for="receiving_currency"><?= lang('Receivings.currency') ?></label>
                        <?= form_dropdown('currency', ['USD' => 'USD', 'LBP' => 'LBP'], $currency, [
                            'id'         => 'receiving_currency', 'class' => 'form-control input-sm',
                            'aria-label' => lang('Receivings.currency'),
                        ]) ?>
                    </div>
                    <?php if ($mode === 'receive') { ?>
                        <div class="receiving-field receiving-reference">
                            <label for="recv_reference"><?= lang('Receivings.reference') ?></label>
                            <?= form_input([
                                'name'  => 'recv_reference', 'id' => 'recv_reference', 'class' => 'form-control input-sm',
                                'value' => $reference, 'dir' => 'auto', 'form' => 'finish_receiving_form',
                            ]) ?>
                        </div>
                    <?php } ?>
                <?php } ?>
                <button type="button" class="btn btn-default btn-sm receiving-more-toggle" aria-expanded="<?= $mode === 'receive' ? 'false' : 'true' ?>" aria-controls="receiving_more">
                    <span class="receiving-more-label"><?= lang($mode === 'receive' ? 'Receivings.more' : 'Receivings.less') ?></span>
                    <span class="glyphicon glyphicon-chevron-<?= $mode === 'receive' ? 'down' : 'up' ?>" aria-hidden="true"></span>
                </button>
            </div>
            <div id="receiving_more" class="receiving-more-fields" <?= $mode === 'receive' ? 'hidden' : '' ?>>
                <div class="receiving-fields receiving-fields-more">
                    <div class="receiving-field">
                        <label for="receiving_mode"><?= lang('Receivings.mode') ?></label>
                        <?= form_dropdown('mode', $modes, $mode, ['id' => 'receiving_mode', 'class' => 'form-control input-sm']) ?>
                    </div>
                    <div class="receiving-field receiving-comment">
                        <label for="comment"><?= lang('Common.comments') ?></label>
                        <?= form_textarea([
                            'name'  => 'comment', 'id' => 'comment', 'class' => 'form-control input-sm',
                            'value' => $comment, 'rows' => 2, 'dir' => 'auto', 'form' => 'finish_receiving_form',
                        ]) ?>
                    </div>
                    <?php if ($mode !== 'requisition') { ?>
                        <label class="receiving-check" for="recv_print_after_sale">
                            <?= form_checkbox([
                                'name'    => 'recv_print_after_sale', 'id' => 'recv_print_after_sale', 'value' => 1,
                                'checked' => $print_after_sale, 'form' => 'finish_receiving_form',
                            ]) ?>
                            <?= lang('Receivings.print_after_sale') ?>
                        </label>
                    <?php } ?>
                    <?php if ($show_stock_locations) { ?>
                        <div class="receiving-field">
                            <label for="receiving_stock_source"><?= lang('Receivings.stock_source') ?></label>
                            <?= form_dropdown('stock_source', $stock_locations, $stock_source, ['id' => 'receiving_stock_source', 'class' => 'form-control input-sm']) ?>
                        </div>
                        <?php if ($mode === 'requisition') { ?>
                            <div class="receiving-field">
                                <label for="receiving_stock_destination"><?= lang('Receivings.stock_destination') ?></label>
                                <?= form_dropdown('stock_destination', $stock_locations, $stock_destination, ['id' => 'receiving_stock_destination', 'class' => 'form-control input-sm']) ?>
                            </div>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        <?= form_close() ?>

        <?= form_open(site_url($controller_name . '/add'), ['id' => 'add_item_form', 'class' => 'receiving-panel receiving-scan-form']) ?>
            <label for="item"><?= lang('Receivings.find_or_scan_item' . ($mode === 'receive' || $mode === 'requisition' ? '' : '_or_receipt')) ?></label>
            <?= form_input([
                'name'         => 'item', 'id' => 'item', 'class' => 'form-control receiving-scan-input',
                'placeholder'  => lang('Receivings.find_or_scan_item' . ($mode === 'receive' || $mode === 'requisition' ? '' : '_or_receipt')),
                'autocomplete' => 'off', 'aria-label' => lang('Receivings.find_or_scan_item'),
            ]) ?>
            <button id="new_item_button" type="button" class="btn btn-info btn-sm modal-dlg" data-btn-submit="<?= esc(lang('Common.submit')) ?>" data-btn-new="<?= esc(lang('Common.new')) ?>" data-href="items/view" title="<?= esc(lang('Sales.new_item')) ?>" aria-label="<?= esc(lang('Sales.new_item')) ?>">
                <span class="glyphicon glyphicon-tag" aria-hidden="true"></span> <?= lang('Sales.new_item') ?>
            </button>
            <div class="receiving-scan-notice" role="status" aria-live="polite"></div>
        <?= form_close() ?>

        <div class="receiving-line-forms" hidden>
            <?php foreach ($cart as $line => $item) { ?>
                <?= form_open(site_url($controller_name . '/editItem/' . $line), [
                    'class'     => 'receiving-line-form', 'id' => 'cart_' . $line,
                    'data-line' => (string) $line, 'data-item-id' => (string) $item['item_id'],
                ]) ?><?= form_close() ?>
            <?php } ?>
        </div>

        <div class="receiving-table-scroll">
            <table class="sales_table_100" id="register">
                <thead>
                    <tr>
                        <th><?= lang('Receivings.item_name') ?></th>
                        <th><?= lang('Receivings.quantity') ?></th>
                        <th><?= lang('Receivings.cost_per_piece') ?><?= $currency === 'LBP' ? ' (LL)' : '' ?></th>
                        <?php if ($mode !== 'requisition') { ?><th><?= lang('Receivings.free') ?></th><?php } ?>
                        <th class="receiving-total-heading"><?= lang('Receivings.total') ?></th>
                        <th><span class="sr-only"><?= lang('Receivings.actions') ?></span></th>
                    </tr>
                </thead>
                <tbody id="cart_contents">
                    <?php if ($cart === []) { ?>
                        <tr class="receiving-empty-row">
                            <td colspan="<?= $mode === 'requisition' ? 5 : 6 ?>"><div class="alert alert-info"><?= lang('Sales.no_items_in_cart') ?></div></td>
                        </tr>
                    <?php } else { ?>
                        <?php foreach (array_reverse($cart, true) as $line => $item) {
                            $lbp_line        = $lbp_totals['lines'][$line] ?? ['price_lbp' => 0, 'discount_lbp' => 0, 'subtotal_lbp' => 0, 'vat_lbp' => 0, 'total_lbp' => 0];
                            $line_name       = trim($item['name'] . ' ' . $item['attribute_values'] . ' ' . $item['attribute_dtvalues']);
                            $pack_size       = (float) ($item['receiving_quantity'] ?? 1);
                            $is_editable     = $items_module_allowed && $mode !== 'requisition';
                            $discount_amount = $item['discount_type'] == FIXED
                                ? ($currency === 'LBP' ? format_lbp(abs($lbp_line['discount_lbp'])) : to_currency(abs((float) $item['discount'])))
                                : to_decimals((string) $item['discount']) . '%';
                            $selected_price = $currency === 'LBP' ? format_lbp($lbp_line['price_lbp']) : to_currency((string) $item['price']);
                            $pack_price     = $currency === 'LBP' ? format_lbp((float) $lbp_line['price_lbp'] * $pack_size) : to_currency(number_format((float) $item['price'] * $pack_size, 2, '.', ''));
                            $unit_price     = $currency === 'LBP' ? format_lbp($lbp_line['price_lbp']) : to_currency((string) $item['price']);
                            $main_total     = $currency === 'LBP' ? format_lbp($lbp_line['total_lbp']) : to_currency((string) $item['total']);
                            $other_total    = $currency === 'LBP' ? to_currency((string) $item['total']) : format_lbp($lbp_line['total_lbp']);
                            $vat_amount     = $currency === 'LBP' ? format_lbp($lbp_line['vat_lbp']) : to_currency((string) ($item['vat'] ?? 0));
                            ?>
                            <tr class="receiving-line" data-line="<?= esc((string) $line) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>">
                                <td class="receiving-item-cell">
                                    <strong class="receiving-item-name" data-live="item-name"><bdi><?= esc($line_name) ?></bdi></strong>
                                    <?= form_input(['type' => 'hidden', 'name' => 'location', 'value' => (string) $item['item_location'], 'form' => 'cart_' . $line]) ?>
                                    <small class="receiving-stock-line" data-live="stock-line">
                                        <bdi dir="ltr" class="receiving-number"><?= esc($item['item_number']) ?></bdi> · <bdi dir="ltr" class="receiving-number"><?= esc(to_quantity_decimals($item['in_stock'])) ?></bdi> <?= lang('Receivings.in_stock') ?><?php if ($show_stock_locations) { ?> · <?= esc($item['stock_name']) ?><?php } ?>
                                    </small>
                                    <div class="receiving-chips" data-live="chips">
                                        <?php if ((float) $item['discount'] != 0) { ?><span class="receiving-chip receiving-chip-discount"><?= lang('Receivings.discount_label') ?> <bdi dir="ltr" class="receiving-number"><?= esc($discount_amount) ?></bdi></span><?php } ?>
                                        <?php if ((string) ($item['description'] ?? '') !== '') { ?><span class="receiving-chip"><bdi><?= esc($item['description']) ?></bdi></span><?php } ?>
                                    </div>
                                </td>
                                <td class="receiving-qty-cell">
                                    <span class="receiving-mobile-label"><?= lang('Receivings.quantity') ?></span>
                                    <?= form_input([
                                        'name'       => 'quantity', 'class' => 'form-control input-sm receiving-number-input',
                                        'value'      => to_quantity_decimals($item['quantity']), 'dir' => 'ltr', 'inputmode' => 'decimal',
                                        'aria-label' => lang('Receivings.quantity') . ' - ' . $line_name, 'form' => 'cart_' . $line,
                                    ]) ?>
                                    <small class="receiving-secondary" data-live="qty-pack">
                                        <?php if ($pack_size != 1) { ?><bdi dir="ltr" class="receiving-number">×<?= esc(to_quantity_decimals($pack_size)) ?> = <?= esc(to_quantity_decimals(abs((float) $item['quantity']) * $pack_size)) ?></bdi> <?= lang('Receivings.pieces') ?><?php } ?>
                                    </small>
                                </td>
                                <td class="receiving-cost-cell">
                                    <span class="receiving-mobile-label"><?= lang('Receivings.cost_per_piece') ?></span>
                                    <?php if ($is_editable) { ?>
                                        <?= form_input([
                                            'name'  => 'price', 'class' => 'form-control input-sm receiving-number-input',
                                            'value' => $currency === 'LBP' ? format_lbp_input($lbp_line['price_lbp']) : to_currency_no_money((string) $item['price']),
                                            'dir'   => 'ltr', 'inputmode' => 'decimal', 'aria-label' => lang('Receivings.cost_per_piece') . ' - ' . $line_name,
                                            'form'  => 'cart_' . $line,
                                        ]) ?>
                                    <?php } else { ?>
                                        <bdi dir="ltr" class="receiving-number" data-live="cost-main"><?= esc($unit_price) ?></bdi>
                                        <?= form_input(['type' => 'hidden', 'name' => 'price', 'value' => $currency === 'LBP' ? format_lbp_input($lbp_line['price_lbp']) : to_currency_no_money((string) $item['price']), 'form' => 'cart_' . $line]) ?>
                                    <?php } ?>
                                    <small class="receiving-secondary" data-live="cost-secondary">
                                        <bdi dir="ltr" class="receiving-number"><?= $currency === 'LBP' ? esc(to_currency((string) $item['price'])) : esc(format_lbp($lbp_line['price_lbp'])) ?></bdi>
                                    </small>
                                    <small class="receiving-secondary receiving-pack-cost" data-live="cost-pack">
                                        <?php if ($pack_size != 1) { ?><?= lang('Receivings.pack_cost_hint', [esc(to_quantity_decimals($pack_size)), '<bdi dir="ltr" class="receiving-number">' . esc($pack_price) . '</bdi>']) ?><?php } ?>
                                    </small>
                                </td>
                                <?php if ($mode !== 'requisition') { ?>
                                    <td class="receiving-free-cell">
                                        <span class="receiving-mobile-label"><?= lang('Receivings.free') ?></span>
                                        <?= form_input([
                                            'name'       => 'free_quantity', 'class' => 'form-control input-sm receiving-number-input',
                                            'value'      => to_quantity_decimals(abs((float) ($item['free_quantity'] ?? 0))), 'dir' => 'ltr', 'inputmode' => 'decimal',
                                            'aria-label' => lang('Receivings.free') . ' - ' . $line_name, 'form' => 'cart_' . $line,
                                        ]) ?>
                                    </td>
                                <?php } ?>
                                <td class="receiving-total-cell">
                                    <strong class="receiving-main-money"><bdi dir="ltr" class="receiving-number" data-live="total-main"><?= esc($main_total) ?></bdi></strong>
                                    <small class="receiving-secondary"><bdi dir="ltr" class="receiving-number" data-live="total-secondary"><?= esc($other_total) ?></bdi></small>
                                    <?php if ($mode !== 'requisition' && (float) ($item['vat_rate'] ?? 0) != 0) { ?>
                                        <small class="receiving-vat-line" data-live="vat-line"><?= lang('Receivings.vat_short') ?> <bdi dir="ltr" class="receiving-number"><?= esc(to_decimals((string) $item['vat_rate'])) ?>%</bdi> · <bdi dir="ltr" class="receiving-number"><?= esc($vat_amount) ?></bdi></small>
                                    <?php } else { ?><small class="receiving-vat-line" data-live="vat-line"></small><?php } ?>
                                    <div class="receiving-line-status" data-line-status="<?= esc((string) $line) ?>" role="status" aria-live="polite"></div>
                                </td>
                                <td class="receiving-actions-cell">
                                    <?php if ($items_module_allowed && $mode !== 'requisition') { ?>
                                        <a class="receiving-icon-button modal-dlg receiving-item-edit" href="<?= esc(site_url('items/view/' . $item['item_id'])) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>" data-btn-submit="<?= esc(lang('Common.submit')) ?>" title="<?= esc(lang('Receivings.edit_item')) ?>" aria-label="<?= esc(lang('Receivings.edit_item') . ' - ' . $line_name) ?>"><span class="glyphicon glyphicon-edit" aria-hidden="true"></span></a>
                                    <?php } ?>
                                    <button type="button" class="receiving-icon-button receiving-line-more-toggle" data-line="<?= esc((string) $line) ?>" aria-expanded="false" aria-controls="line_more_<?= esc((string) $line) ?>" aria-label="<?= esc(lang('Receivings.more_for_item') . ' - ' . $line_name) ?>" title="<?= esc(lang('Receivings.more_for_item')) ?>"><span class="glyphicon glyphicon-option-horizontal" aria-hidden="true"></span></button>
                                    <a class="receiving-icon-button receiving-delete" href="<?= esc(site_url($controller_name . '/deleteItem/' . $line)) ?>" data-line="<?= esc((string) $line) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>" aria-label="<?= esc(lang('Receivings.delete_item') . ' - ' . $line_name) ?>" title="<?= esc(lang('Receivings.delete_item')) ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></a>
                                </td>
                            </tr>
                            <tr class="receiving-line-more" id="line_more_<?= esc((string) $line) ?>" data-line="<?= esc((string) $line) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>" hidden>
                                <td colspan="<?= $mode === 'requisition' ? 5 : 6 ?>">
                                    <div class="receiving-more-row">
                                        <div class="receiving-field receiving-pack-field">
                                            <label for="pack_<?= esc((string) $line) ?>"><?= lang('Receivings.ship_pack') ?></label>
                                            <?= form_dropdown('receiving_quantity', $item['receiving_quantity_choices'], $item['receiving_quantity'], [
                                                'id'         => 'pack_' . $line, 'class' => 'form-control input-sm', 'form' => 'cart_' . $line,
                                                'aria-label' => lang('Receivings.ship_pack') . ' - ' . $line_name,
                                            ]) ?>
                                        </div>
                                        <?php if ($is_editable) { ?>
                                            <div class="receiving-field receiving-discount-field">
                                                <label for="discount_<?= esc((string) $line) ?>"><?= lang('Receivings.discount_label') ?></label>
                                                <?= form_input([
                                                    'name'  => 'discount', 'id' => 'discount_' . $line, 'class' => 'form-control input-sm receiving-number-input',
                                                    'value' => $item['discount_type'] == FIXED
                                                        ? ($currency === 'LBP' ? format_lbp_input(abs($lbp_line['discount_lbp'])) : to_currency_no_money((string) abs((float) $item['discount'])))
                                                        : to_decimals((string) $item['discount']),
                                                    'dir'  => 'ltr', 'inputmode' => 'decimal', 'aria-label' => lang('Receivings.discount_label') . ' - ' . $line_name,
                                                    'form' => 'cart_' . $line,
                                                ]) ?>
                                                <?= form_dropdown('discount_type', [PERCENT => '%', FIXED => $currency === 'LBP' ? 'LL' : '$'], $item['discount_type'], [
                                                    'class'      => 'form-control input-sm receiving-discount-type', 'form' => 'cart_' . $line,
                                                    'aria-label' => lang('Receivings.discount_type') . ' - ' . $line_name,
                                                ]) ?>
                                            </div>
                                        <?php } else { ?>
                                            <div class="receiving-field receiving-discount-field">
                                                <label><?= lang('Receivings.discount_label') ?></label>
                                                <bdi dir="ltr" class="receiving-number" data-live="discount-readonly"><?= esc($discount_amount) ?></bdi>
                                                <?= form_input(['type' => 'hidden', 'name' => 'discount', 'value' => $item['discount_type'] == FIXED
                                                    ? ($currency === 'LBP' ? format_lbp_input(abs($lbp_line['discount_lbp'])) : to_currency_no_money((string) abs((float) $item['discount'])))
                                                    : (string) $item['discount'], 'form' => 'cart_' . $line]) ?>
                                                <?= form_input(['type' => 'hidden', 'name' => 'discount_type', 'value' => (string) $item['discount_type'], 'form' => 'cart_' . $line]) ?>
                                            </div>
                                        <?php } ?>
                                        <div class="receiving-field receiving-description-field<?= $item['allow_alt_description'] != 1 && (string) $item['description'] === '' ? ' receiving-description-empty' : '' ?>">
                                            <label for="description_<?= esc((string) $line) ?>"><?= lang('Sales.description_abbrv') ?></label>
                                            <?php if ($item['allow_alt_description'] == 1) { ?>
                                                <?= form_input([
                                                    'name'       => 'description', 'id' => 'description_' . $line, 'class' => 'form-control input-sm',
                                                    'value'      => $item['description'], 'dir' => 'auto', 'form' => 'cart_' . $line,
                                                    'aria-label' => lang('Sales.description_abbrv') . ' - ' . $line_name,
                                                ]) ?>
                                            <?php } else { ?>
                                                <?php if ((string) $item['description'] !== '') { ?><span data-live="description-readonly"><bdi><?= esc($item['description']) ?></bdi></span><?php } ?>
                                                <?= form_input(['type' => 'hidden', 'name' => 'description', 'value' => $item['description'], 'form' => 'cart_' . $line]) ?>
                                            <?php } ?>
                                            <?= form_input(['type' => 'hidden', 'name' => 'serialnumber', 'value' => $item['serialnumber'], 'form' => 'cart_' . $line]) ?>
                                            <?= form_input(['type' => 'hidden', 'name' => 'currency', 'value' => $currency, 'form' => 'cart_' . $line]) ?>
                                        </div>
                                        <div class="receiving-line-save-status" data-save-status="<?= esc((string) $line) ?>" role="status" aria-live="polite"></div>
                                    </div>
                                </td>
                            </tr>
                        <?php } ?>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>

    <aside id="overall_sale" class="receiving-side-panel">
        <div class="receiving-count" data-live="cart-count">
            <?= lang('Receivings.items_count') ?>: <bdi dir="ltr" class="receiving-number"><?= count($cart) ?></bdi> ·
            <?= lang('Receivings.pieces_count') ?>: <bdi dir="ltr" class="receiving-number"><?= esc(to_quantity_decimals($pieces)) ?></bdi>
        </div>
        <?php if ($mode !== 'requisition') { ?>
            <table class="receiving-totals" id="sale_totals">
                <tr><th><?= lang('Receivings.subtotal') ?></th><td><bdi dir="ltr" class="receiving-number" data-live="subtotal-main"><?= $currency === 'LBP' ? esc(format_lbp($lbp_totals['subtotal'])) : to_currency((string) $subtotal) ?></bdi><small data-live="subtotal-other"><bdi dir="ltr" class="receiving-number"><?= $currency === 'LBP' ? to_currency((string) $subtotal) : esc(format_lbp($lbp_totals['subtotal'])) ?></bdi></small></td></tr>
                <tr><th><?= lang('Receivings.vat_total') ?></th><td><bdi dir="ltr" class="receiving-number" data-live="vat-main"><?= $currency === 'LBP' ? esc(format_lbp($lbp_totals['vat'])) : to_currency((string) $vat_total) ?></bdi><small data-live="vat-other"><bdi dir="ltr" class="receiving-number"><?= $currency === 'LBP' ? to_currency((string) $vat_total) : esc(format_lbp($lbp_totals['vat'])) ?></bdi></small></td></tr>
                <tr class="receiving-pay-total"><th><?= lang('Receivings.total_to_pay') ?></th><td><bdi dir="ltr" class="receiving-number" data-live="total-due-main"><?= $currency === 'LBP' ? esc(format_lbp($lbp_totals['total'])) : to_currency((string) $total) ?></bdi><small data-live="total-due-other"><bdi dir="ltr" class="receiving-number"><?= $currency === 'LBP' ? to_currency((string) $total) : esc(format_lbp($lbp_totals['total'])) ?></bdi></small></td></tr>
            </table>
            <?php if (count($cart) > 0) { ?>
                <?= form_open(site_url($controller_name . '/complete'), ['id' => 'finish_receiving_form', 'class' => 'receiving-finish-form']) ?>
                    <?= form_input(['type' => 'hidden', 'name' => 'supplier_id', 'id' => 'finish_supplier_id', 'value' => $supplier_id ?? '']) ?>
                    <label for="payment_types"><?= lang('Receivings.payment_type') ?></label>
                    <?= form_dropdown('payment_type', $payment_options, [], ['id' => 'payment_types', 'class' => 'form-control input-sm selectpicker', 'data-width' => '100%']) ?>
                    <label for="amount_tendered"><?= lang('Sales.amount_tendered') ?></label>
                    <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'value' => $amount_tendered_input ?? '', 'class' => 'form-control input-sm', 'dir' => 'ltr', 'inputmode' => 'decimal']) ?>
                    <div class="receiving-change-row"><span><?= lang('Receivings.change_due') ?></span><bdi id="receiving_change_due" dir="ltr" class="receiving-number" data-currency="<?= esc($currency) ?>" data-total-usd="<?= esc((string) $total) ?>" data-total-lbp="<?= esc((string) $lbp_totals['total']) ?>" data-locale="<?= esc(str_replace('_', '-', $config['number_locale'] ?? 'en-US')) ?>"></bdi></div>
                    <div class="receiving-finish-error" role="alert" aria-live="polite"></div>
                    <button type="button" id="finish_receiving_button" class="btn btn-success receiving-finish-button"><span class="glyphicon glyphicon-ok" aria-hidden="true"></span> <?= lang('Receivings.complete_receiving') ?></button>
                    <button type="button" id="cancel_receiving_button" class="btn btn-danger receiving-cancel-button"><span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?= lang('Receivings.cancel_receiving') ?></button>
                <?= form_close() ?>
            <?php } ?>
        <?php } else { ?>
            <?php if (count($cart) > 0) { ?>
                <?= form_open(site_url($controller_name . '/requisitionComplete'), ['id' => 'finish_receiving_form', 'class' => 'receiving-finish-form']) ?>
                    <?= form_input(['type' => 'hidden', 'name' => 'supplier_id', 'id' => 'finish_supplier_id', 'value' => $supplier_id ?? '']) ?>
                    <div class="receiving-finish-error" role="alert" aria-live="polite"></div>
                    <button type="button" id="finish_receiving_button" class="btn btn-success receiving-finish-button"><span class="glyphicon glyphicon-ok" aria-hidden="true"></span> <?= lang('Receivings.complete_receiving') ?></button>
                    <button type="button" id="cancel_receiving_button" class="btn btn-danger receiving-cancel-button"><span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?= lang('Receivings.cancel_receiving') ?></button>
                <?= form_close() ?>
            <?php } ?>
        <?php } ?>
    </aside>
</div>
