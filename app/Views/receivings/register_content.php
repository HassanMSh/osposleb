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
 * @var string     $reference
 * @var array      $payment_options
 * @var array      $config
 * @var array      $lbp_totals
 * @var int|null   $lbp_total
 * @var float|null $lbp_rate
 * @var string     $currency
 * @var bool       $print_after_sale
 * @var int|null   $supplier_id
 * @var float      $subtotal
 * @var float      $vat_total
 */
$op_status            = $op_status ?? (isset($error) ? 'error' : 'ok');
$message              = $error ?? '';
$pieces               = 0.0;
$shop_layout          = App\Libraries\Till_layout::get_layout($config) === 'shop';
$has_pack_line        = false;
$has_price_before_vat = false;

foreach ($cart as $cart_line) {
    if (! empty($cart_line['pack_unit'])) {
        $has_pack_line = true;
    }
    if ((float) ($cart_line['vat_rate'] ?? 0) > 0 && empty($cart_line['price_includes_vat'])) {
        $has_price_before_vat = true;
    }
}
$show_pack_columns  = $shop_layout && ($mode === 'receive' || ($mode === 'return' && $has_pack_line));
$show_cost_with_vat = ! empty($config['receiving_cost_includes_vat'] ?? false) && ! $has_price_before_vat;

foreach ($cart as $cart_line) {
    $pieces += abs((float) ($cart_line['quantity'] ?? 0)) * (float) ($cart_line['receiving_quantity'] ?? 1);
}
$client_config = [
    'urls' => [
        'add'            => site_url($controller_name . '/add'),
        'edit'           => site_url($controller_name . '/editItem/'),
        'delete'         => site_url($controller_name . '/deleteItem/'),
        'refresh'        => site_url($controller_name . '/refreshItem'),
        'currency'       => site_url($controller_name . '/changeCurrency'),
        'supplier'       => site_url($controller_name . '/setSupplier'),
        'reference'      => site_url($controller_name . '/setReference'),
        'paymentType'    => site_url($controller_name . '/setPaymentType'),
        'print'          => site_url($controller_name . '/setPrintAfterSale'),
        'mode'           => site_url($controller_name . '/changeMode'),
        'stockSearch'    => site_url($controller_name . '/stockItemSearch'),
        'missingSearch'  => site_url($controller_name . '/missingItemSearch'),
        'missingResolve' => site_url($controller_name . '/resolveMissingItem'),
        'assignedAdd'    => site_url($controller_name . '/addAssignedBarcode'),
        'itemForm'       => site_url('items/view'),
        'login'          => site_url('login'),
    ],
    'messages' => [
        'scan'                   => lang('Receivings.find_or_scan_item'),
        'added'                  => lang('Receivings.scan_added'),
        'quantityRaised'         => lang('Receivings.scan_quantity_raised'),
        'notFound'               => lang('Receivings.unable_to_add_item'),
        'itemMissingTitle'       => lang('Receivings.item_missing_title'),
        'itemMissingQuestion'    => lang('Receivings.item_missing_question'),
        'itemMissingUpdate'      => lang('Receivings.item_missing_update'),
        'itemMissingUpdateHint'  => lang('Receivings.item_missing_update_hint'),
        'itemMissingAdd'         => lang('Receivings.item_missing_add'),
        'itemMissingAddHint'     => lang('Receivings.item_missing_add_hint'),
        'itemMissingOld'         => lang('Receivings.item_missing_old'),
        'itemMissingOldNotFound' => lang('Receivings.item_missing_old_not_found'),
        'itemMissingOpen'        => lang('Receivings.item_missing_open'),
        'itemMissingCancel'      => lang('Receivings.item_missing_cancel'),
        'itemSearch'             => lang('Receivings.item_search_name_or_barcode'),
        'notSaved'               => lang('Receivings.not_saved'),
        'noAnswer'               => lang('Receivings.no_answer'),
        'tryAgain'               => lang('Receivings.try_again'),
        'remove'                 => lang('Common.remove'),
        'saving'                 => lang('Receivings.saving'),
        'lineNotSaved'           => lang('Receivings.line_not_saved'),
        'linesNotSaved'          => lang('Receivings.lines_not_saved'),
        'finishWaiting'          => lang('Receivings.finish_waiting'),
        'finishFailed'           => lang('Receivings.finish_failed'),
        'changedLine'            => lang('Receivings.changed_line_cancelled_action'),
        'currencyRetry'          => lang('Receivings.currency_changed_retry'),
        'failedPermission'       => lang('Receivings.error_editing_item'),
        'confirmCancel'          => lang('Receivings.confirm_cancel_receiving'),
        'finishScanPending'      => lang('Receivings.finish_scan_pending'),
        'recentMerchants'        => lang('Receivings.recent_merchants'),
        'noMerchant'             => lang('Receivings.no_merchant'),
        'reloaded'               => lang('Receivings.register_reloaded_scan_again'),
        'items'                  => lang('Receivings.items_count'),
        'pieces'                 => lang('Receivings.pieces_count'),
        'stock'                  => lang('Receivings.in_stock'),
        'cost'                   => lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : ($show_pack_columns ? 'Receivings.cost' : 'Receivings.cost_per_piece')),
        'qty'                    => lang('Receivings.quantity'),
        'free'                   => lang('Receivings.free'),
    ],
    'numberLocale'      => str_replace('_', '-', $config['number_locale'] ?? 'en-US'),
    'groupThousands'    => ! empty($config['thousands_separator']),
    'currency'          => $currency,
    'lbpRate'           => (float) ($lbp_rate ?? 0),
    'merchants'         => $merchants ?? [],
    'recentMerchantIds' => $recent_merchant_ids ?? [],
    'selectedMerchant'  => $selected_merchant ?? null,
    'discountTypes'     => ['percent' => PERCENT, 'fixed' => FIXED],
];
?>

<div
    class="receivings-page"
    data-op-status="<?= esc($op_status) ?>"
    data-unknown-barcode="<?= esc((string) ($unknown_barcode ?? ''), 'attr') ?>"
    data-message="<?= esc($message) ?>"
    data-last-op="<?= esc((string) ($last_op ?? 0)) ?>"
    data-mode="<?= esc($mode) ?>"
    data-currency="<?= esc($currency) ?>"
    <?php if (isset($refused_scan_owners)) { ?>
    data-refused-scan-owners="<?= esc(json_encode($refused_scan_owners, JSON_INVALID_UTF8_SUBSTITUTE), 'attr') ?>"
    <?php } ?>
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
        <?= form_open(site_url($controller_name . '/changeMode'), ['id' => 'mode_form', 'class' => 'form-horizontal panel panel-default']) ?>
            <div class="panel-body form-group">
                <ul>
                    <li class="pull-left first_li"><label class="control-label" for="receiving_mode"><?= lang('Receivings.mode') ?></label></li>
                    <li class="pull-left">
                        <?= form_dropdown('mode', $modes, $mode, [
                            'id'         => 'receiving_mode', 'class' => 'selectpicker show-menu-arrow',
                            'data-style' => 'btn-default btn-sm', 'data-width' => 'fit',
                        ]) ?>
                    </li>
                    <?php if ($show_stock_locations) { ?>
                        <li class="pull-left first_li"><label class="control-label" for="receiving_stock_source"><?= lang('Receivings.stock_source') ?></label></li>
                        <li class="pull-left">
                            <?= form_dropdown('stock_source', $stock_locations, $stock_source, [
                                'id'         => 'receiving_stock_source', 'class' => 'selectpicker show-menu-arrow',
                                'data-style' => 'btn-default btn-sm', 'data-width' => 'fit',
                            ]) ?>
                        </li>
                        <?php if ($mode === 'requisition') { ?>
                            <li class="pull-left first_li"><label class="control-label" for="receiving_stock_destination"><?= lang('Receivings.stock_destination') ?></label></li>
                            <li class="pull-left">
                                <?= form_dropdown('stock_destination', $stock_locations, $stock_destination, [
                                    'id'         => 'receiving_stock_destination', 'class' => 'selectpicker show-menu-arrow',
                                    'data-style' => 'btn-default btn-sm', 'data-width' => 'fit',
                                ]) ?>
                            </li>
                        <?php } ?>
                    <?php } ?>
                </ul>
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
            <table class="sales_table_100<?= $show_pack_columns ? ' receiving-pack-register' : '' ?>" id="register">
                <colgroup>
                    <col class="receiving-col-item">
                    <col class="receiving-col-qty">
                    <?php if ($show_pack_columns) { ?>
                        <col class="receiving-col-unit">
                        <col class="receiving-col-pieces">
                    <?php } ?>
                    <col class="receiving-col-cost">
                    <?php if ($mode !== 'requisition') { ?>
                        <col class="receiving-col-free">
                        <col class="receiving-col-discount">
                        <col class="receiving-col-vat">
                    <?php } ?>
                    <col class="receiving-col-total">
                    <col class="receiving-col-actions">
                </colgroup>
                <thead>
                    <tr>
                        <th><?= lang('Receivings.item_name') ?></th>
                        <th><?= lang('Receivings.quantity') ?></th>
                        <?php if ($show_pack_columns) { ?>
                            <th><?= lang('Receivings.unit') ?></th>
                            <th><?= lang('Receivings.pieces_heading') ?></th>
                            <th><?= lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : 'Receivings.cost') ?><?= $currency === 'LBP' ? ' (LL)' : '' ?></th>
                        <?php } else { ?>
                            <th><?= lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : 'Receivings.cost_per_piece') ?><?= $currency === 'LBP' ? ' (LL)' : '' ?></th>
                        <?php } ?>
                        <?php if ($mode !== 'requisition') { ?>
                            <th><?= lang('Receivings.free') ?></th>
                            <th><?= lang('Receivings.discount_label') ?></th>
                            <th class="receiving-vat-heading"><?= lang('Receivings.vat_column') ?></th>
                        <?php } ?>
                        <th class="receiving-total-heading"><?= lang('Receivings.total') ?></th>
                        <th><span class="sr-only"><?= lang('Receivings.actions') ?></span></th>
                    </tr>
                </thead>
                <tbody id="cart_contents">
                    <?php if ($cart === []) { ?>
                        <tr class="receiving-empty-row">
                            <td colspan="<?= $show_pack_columns ? 10 : ($mode === 'requisition' ? 5 : 8) ?>"><div class="alert alert-info"><?= lang('Sales.no_items_in_cart') ?></div></td>
                        </tr>
                    <?php } else { ?>
                        <?php foreach (array_reverse($cart, true) as $line => $item) {
                            $lbp_line    = $lbp_totals['lines'][$line] ?? ['price_lbp' => 0, 'discount_lbp' => 0, 'subtotal_lbp' => 0, 'vat_lbp' => 0, 'total_lbp' => 0];
                            $line_name   = trim($item['name'] . ' ' . $item['attribute_values'] . ' ' . $item['attribute_dtvalues']);
                            $pack_size   = (float) ($item['receiving_quantity'] ?? 1);
                            $line_pieces = is_finite($pack_size) && $pack_size > 1 && floor($pack_size) === $pack_size ? sprintf('%.0f', $pack_size) : '';
                            $pack_unit   = $show_pack_columns ? ($item['pack_unit'] ?? null) : null;
                            $box_choices = $item['receiving_boxes'] ?? [];
                            if ($pack_unit !== null && ! in_array($pack_unit, array_column($box_choices, 'box_kind'), true)) {
                                $box_choices[] = [
                                    'box_kind'     => $pack_unit,
                                    'quantity'     => $item['receiving_quantity'] ?? 1,
                                    'box_cost'     => $item['pack_price'] ?? null,
                                    'offer_number' => $item['unit_barcode'] ?? $item['item_number'],
                                ];
                            }
                            $unit_barcode     = (string) ($item['unit_barcode'] ?? $item['item_number'] ?? '');
                            $box_choices_json = json_encode($box_choices, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
                            $is_pack_line     = $pack_unit !== null;
                            $display_price    = $is_pack_line ? (isset($item['pack_price']) ? (float) $item['pack_price'] : (float) $item['price'] * $pack_size) : (float) $item['price'];
                            $is_editable      = $items_module_allowed && $mode !== 'requisition';
                            $discount_amount  = $item['discount_type'] == FIXED
                                ? ($currency === 'LBP' ? format_lbp(abs($lbp_line['discount_lbp'])) : to_currency(abs((float) $item['discount'])))
                                : to_decimals((string) $item['discount']) . '%';
                            $unit_price         = $display_price === null ? '' : ($currency === 'LBP' ? format_lbp(round_lbp_to_thousand($display_price * (float) $lbp_rate)) : to_currency((string) $display_price));
                            $pack_piece_price   = $is_pack_line && $pack_size > 1 ? $display_price / $pack_size : null;
                            $price_input        = $display_price === null ? '' : ($currency === 'LBP' ? format_lbp_input(round_lbp_to_thousand($display_price * (float) $lbp_rate), $show_pack_columns) : to_currency_no_money((string) $display_price));
                            $pack_piece_display = $pack_piece_price === null ? '' : ($currency === 'LBP'
                                ? format_lbp(round_lbp_to_whole_pound($pack_piece_price * (float) $lbp_rate))
                                : to_currency((string) $pack_piece_price));
                            $main_total    = $currency === 'LBP' ? format_lbp($lbp_line['total_lbp']) : to_currency((string) $item['total']);
                            $other_total   = $currency === 'LBP' ? to_currency((string) $item['total']) : format_lbp($lbp_line['total_lbp']);
                            $vat_main      = $currency === 'LBP' ? format_lbp($lbp_line['vat_lbp']) : to_currency((string) ($item['vat'] ?? 0));
                            $vat_other     = $currency === 'LBP' ? to_currency((string) ($item['vat'] ?? 0)) : format_lbp($lbp_line['vat_lbp']);
                            $stock_summary = to_quantity_decimals($item['in_stock']) . ' ' . lang('Receivings.in_stock');
                            if ($show_stock_locations) {
                                $stock_summary .= ' · ' . $item['stock_name'];
                            }
                            $discount_input = $item['discount_type'] == FIXED
                                ? ($currency === 'LBP' ? format_lbp_input(abs($lbp_line['discount_lbp'])) : to_currency_no_money((string) abs((float) $item['discount'])))
                                : to_decimals((string) $item['discount']);
                            ?>
                            <tr class="receiving-line" data-line="<?= esc((string) $line) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>"<?= $show_pack_columns ? ' data-pack-unit="' . esc((string) ($pack_unit ?? ''), 'attr') . '" data-box-pieces="' . esc($line_pieces, 'attr') . '" data-box-choices="' . esc((string) $box_choices_json, 'attr') . '" data-unit-barcode="' . esc($unit_barcode, 'attr') . '" data-piece-price="' . esc((string) $item['price'], 'attr') . '"' : '' ?>>
                                <td class="receiving-item-cell">
                                    <strong class="receiving-item-name" data-live="item-name" title="<?= esc($line_name, 'attr') ?>"><bdi><?= esc($line_name) ?></bdi></strong>
                                    <?= form_input(['type' => 'hidden', 'name' => 'location', 'value' => (string) $item['item_location'], 'form' => 'cart_' . $line]) ?>
                                    <small class="receiving-stock-line" data-live="stock-line" title="<?= esc($stock_summary, 'attr') ?>"><?= esc($stock_summary) ?></small>
                                    <?php if ($show_pack_columns) { ?><small class="receiving-stock-line receiving-item-barcode" data-live="unit-barcode"><bdi dir="ltr"><?= esc($unit_barcode) ?></bdi></small><?php } ?>
                                </td>
                                <td class="receiving-qty-cell">
                                    <span class="receiving-mobile-label"><?= lang('Receivings.quantity') ?></span>
                                    <?= form_input([
                                        'name'       => 'quantity', 'class' => 'form-control input-sm receiving-number-input',
                                        'value'      => to_quantity_decimals($item['quantity']), 'dir' => 'ltr', 'inputmode' => 'decimal',
                                        'aria-label' => lang('Receivings.quantity') . ' - ' . $line_name, 'form' => 'cart_' . $line,
                                    ]) ?>
                                    <?php if (! $show_pack_columns) { ?><?= form_input(['type' => 'hidden', 'name' => 'receiving_quantity', 'value' => (string) $pack_size, 'form' => 'cart_' . $line]) ?><?php } ?>
                                    <?php if (! $show_pack_columns) { ?><small class="receiving-secondary" data-live="qty-pack"><?php if ($pack_size != 1) { ?>×<?= esc(to_quantity_decimals($pack_size)) ?><?php } ?></small><?php } ?>
                                </td>
                                <?php if ($show_pack_columns) { ?>
                                    <td class="receiving-unit-cell">
                                        <span class="receiving-mobile-label"><?= lang('Receivings.unit') ?></span>
                                        <?php if ($mode === 'receive') { ?>
                                            <span class="receiving-pack-unit-wrap">
                                                <?php $unit_options = ['' => lang('Receivings.unit_piece')];

                                            foreach ($box_choices as $box_choice) {
                                                $unit_options[$box_choice['box_kind']] = lang('Receivings.unit_' . $box_choice['box_kind']);
                                            } ?>
                                                <?= form_dropdown('pack_unit', $unit_options, $pack_unit ?? '', [
                                                    'class'      => 'form-control receiving-pack-unit', 'form' => 'cart_' . $line,
                                                    'aria-label' => lang('Receivings.unit') . ' - ' . $line_name,
                                                ]) ?>
                                            </span>
                                        <?php } elseif ($is_pack_line) { ?>
                                            <span class="receiving-pack-unit-readonly"><?= esc(lang('Receivings.unit_' . $pack_unit)) ?></span>
                                            <?= form_input(['type' => 'hidden', 'name' => 'pack_unit', 'value' => $pack_unit, 'form' => 'cart_' . $line]) ?>
                                        <?php } else { ?><span class="receiving-pack-none">—</span><?php } ?>
                                    </td>
                                    <td class="receiving-pieces-cell">
                                        <span class="receiving-mobile-label"><?= lang('Receivings.pieces_heading') ?></span>
                                        <?php if ($mode === 'receive') { ?>
                                            <span class="receiving-pack-none">—</span>
                                            <?= form_input([
                                                'name'         => 'receiving_quantity', 'class' => 'form-control input-sm receiving-number-input receiving-pieces-input',
                                                'value'        => $is_pack_line ? $line_pieces : '1', 'dir' => 'ltr', 'inputmode' => 'numeric',
                                                'aria-label'   => lang('Receivings.pieces_heading') . ' - ' . $line_name,
                                                'aria-invalid' => ! empty($invalid_pack_line) && (string) $invalid_pack_line === (string) $line ? 'true' : null,
                                                'form'         => 'cart_' . $line,
                                            ]) ?>
                                        <?php } elseif ($is_pack_line) { ?>
                                            <span class="receiving-number"><?= esc($line_pieces) ?></span>
                                            <?= form_input(['type' => 'hidden', 'name' => 'receiving_quantity', 'value' => (string) $pack_size, 'form' => 'cart_' . $line]) ?>
                                        <?php } else { ?><span class="receiving-pack-none">—</span><?= form_input(['type' => 'hidden', 'name' => 'receiving_quantity', 'value' => (string) $pack_size, 'form' => 'cart_' . $line]) ?><?php } ?>
                                    </td>
                                <?php } ?>
                                <?php if ($show_pack_columns) { ?>
                                    <td class="receiving-cost-cell">
                                        <?php $box_price_label = $pack_unit === 'olba' ? 'Receivings.price_per_olba' : 'Receivings.price_per_big_box'; ?>
                                        <span class="receiving-mobile-label" data-live="cost-label"><?= esc($is_pack_line ? lang($box_price_label) : lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : 'Receivings.cost')) ?></span>
                                        <?php if ($is_editable && ! ($mode === 'return' && $is_pack_line && ! empty($item['saved_receiving']))) { ?>
                                            <?= form_input([
                                                'name'  => 'price', 'class' => 'form-control input-sm receiving-number-input',
                                                'value' => $price_input,
                                                'dir'   => 'ltr', 'inputmode' => 'decimal', 'aria-label' => ($is_pack_line ? lang($box_price_label) : lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : 'Receivings.cost')) . ' - ' . $line_name,
                                                'form'  => 'cart_' . $line,
                                            ]) ?>
                                        <?php } else { ?>
                                            <bdi dir="ltr" class="receiving-number" data-live="cost-main"><?= esc($unit_price) ?></bdi>
                                            <?= form_input(['type' => 'hidden', 'name' => 'price', 'value' => $price_input, 'form' => 'cart_' . $line]) ?>
                                        <?php } ?>
                                        <small class="receiving-secondary receiving-cost-line" data-live="cost-secondary"><?php if ($display_price !== null) { ?><bdi dir="ltr" class="receiving-number"><?= $currency === 'LBP' ? esc(to_currency((string) $display_price)) : esc(format_lbp(round_lbp_to_thousand($display_price * (float) $lbp_rate))) ?></bdi><?php if ($pack_piece_display !== '') { ?> · <?= esc(lang('Receivings.piece')) ?> <bdi dir="ltr" class="receiving-number"><?= esc($pack_piece_display) ?></bdi><?php } ?><?php } ?></small>
                                        <?= form_input(['type' => 'hidden', 'name' => 'price_unit', 'value' => '', 'form' => 'cart_' . $line]) ?>
                                    </td>
                                <?php } else { ?>
                                    <td class="receiving-cost-cell">
                                        <span class="receiving-mobile-label"><?= lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : 'Receivings.cost_per_piece') ?></span>
                                        <?php if ($is_editable) { ?>
                                            <?= form_input([
                                                'name'  => 'price', 'class' => 'form-control input-sm receiving-number-input',
                                                'value' => $currency === 'LBP' ? format_lbp_input($lbp_line['price_lbp']) : to_currency_no_money((string) $item['price']),
                                                'dir'   => 'ltr', 'inputmode' => 'decimal', 'aria-label' => lang($show_cost_with_vat ? 'Receivings.cost_with_vat' : 'Receivings.cost_per_piece') . ' - ' . $line_name,
                                                'form'  => 'cart_' . $line,
                                            ]) ?>
                                        <?php } else { ?>
                                            <bdi dir="ltr" class="receiving-number" data-live="cost-main"><?= esc($unit_price) ?></bdi>
                                            <?= form_input(['type' => 'hidden', 'name' => 'price', 'value' => $currency === 'LBP' ? format_lbp_input($lbp_line['price_lbp']) : to_currency_no_money((string) $item['price']), 'form' => 'cart_' . $line]) ?>
                                        <?php } ?>
                                        <small class="receiving-secondary" data-live="cost-secondary">
                                            <bdi dir="ltr" class="receiving-number"><?= $currency === 'LBP' ? esc(to_currency((string) $item['price'])) : esc(format_lbp($lbp_line['price_lbp'])) ?></bdi>
                                        </small>
                                    </td>
                                <?php } ?>
                                <?php if ($mode !== 'requisition') { ?>
                                    <td class="receiving-free-cell">
                                        <span class="receiving-mobile-label"><?= lang('Receivings.free') ?></span>
                                        <?= form_input([
                                            'name'       => 'free_quantity', 'class' => 'form-control input-sm receiving-number-input',
                                            'value'      => to_quantity_decimals(abs((float) ($item['free_quantity'] ?? 0))), 'dir' => 'ltr', 'inputmode' => 'decimal',
                                            'aria-label' => lang('Receivings.free') . ' - ' . $line_name, 'form' => 'cart_' . $line,
                                        ]) ?>
                                    </td>
                                    <td class="receiving-discount-cell">
                                        <span class="receiving-mobile-label"><?= lang('Receivings.discount_label') ?></span>
                                        <?php if ($is_editable) { ?>
                                            <div class="receiving-discount-group">
                                                <?= form_input([
                                                    'name'       => 'discount', 'id' => 'discount_' . $line, 'class' => 'form-control input-sm receiving-number-input',
                                                    'value'      => $discount_input, 'dir' => 'ltr', 'inputmode' => 'decimal',
                                                    'aria-label' => lang('Receivings.discount_label') . ' - ' . $line_name, 'form' => 'cart_' . $line,
                                                ]) ?>
                                                <?= form_input(['type' => 'hidden', 'name' => 'discount_type', 'value' => (string) $item['discount_type'], 'form' => 'cart_' . $line]) ?>
                                                <button type="button" class="btn btn-default receiving-discount-type" form="cart_<?= esc((string) $line, 'attr') ?>" data-next-type="<?= $item['discount_type'] == PERCENT ? FIXED : PERCENT ?>" title="<?= esc(lang('Receivings.discount_type'), 'attr') ?>" aria-label="<?= esc(lang('Receivings.discount_type') . ' - ' . $line_name, 'attr') ?>"><?= $item['discount_type'] == PERCENT ? '%' : ($currency === 'LBP' ? 'LL' : '$') ?></button>
                                            </div>
                                        <?php } else { ?>
                                            <span class="receiving-discount-readonly" data-live="discount-readonly"><bdi dir="ltr" class="receiving-number"><?= esc($discount_amount) ?></bdi></span>
                                            <?= form_input(['type' => 'hidden', 'name' => 'discount', 'value' => $discount_input, 'form' => 'cart_' . $line]) ?>
                                            <?= form_input(['type' => 'hidden', 'name' => 'discount_type', 'value' => (string) $item['discount_type'], 'form' => 'cart_' . $line]) ?>
                                        <?php } ?>
                                    </td>
                                    <td class="receiving-vat-cell">
                                        <span class="receiving-mobile-label"><?= lang('Receivings.vat_column') ?></span>
                                        <div data-live="vat-cell">
                                            <?php if ((float) ($item['vat_rate'] ?? 0) != 0) { ?>
                                                <strong class="receiving-vat-amount"><bdi dir="ltr" class="receiving-number"><?= esc($vat_main) ?></bdi></strong>
                                                <small class="receiving-secondary"><bdi dir="ltr" class="receiving-number"><?= esc($vat_other) ?></bdi></small>
                                            <?php } else { ?><span class="receiving-vat-none">—</span><?php } ?>
                                        </div>
                                    </td>
                                <?php } ?>
                                <td class="receiving-total-cell">
                                    <span class="receiving-mobile-label"><?= lang('Receivings.total') ?></span>
                                    <strong class="receiving-main-money"><bdi dir="ltr" class="receiving-number" data-live="total-main"><?= esc($main_total) ?></bdi></strong>
                                    <small class="receiving-secondary"><bdi dir="ltr" class="receiving-number" data-live="total-secondary"><?= esc($other_total) ?></bdi></small>
                                    <div class="receiving-line-status" data-line-status="<?= esc((string) $line) ?>" role="status" aria-live="polite"></div>
                                    <div class="receiving-line-save-status" data-save-status="<?= esc((string) $line) ?>" role="status" aria-live="polite"></div>
                                </td>
                                <td class="receiving-actions-cell">
                                    <?php if ($items_module_allowed && $mode !== 'requisition') { ?>
                                        <a class="receiving-icon-button modal-dlg receiving-item-edit" href="<?= esc(site_url('items/view/' . $item['item_id'])) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>" data-btn-submit="<?= esc(lang('Common.submit')) ?>" title="<?= esc(lang('Receivings.edit_item')) ?>" aria-label="<?= esc(lang('Receivings.edit_item') . ' - ' . $line_name) ?>"><span class="glyphicon glyphicon-edit" aria-hidden="true"></span></a>
                                    <?php } ?>
                                    <a class="receiving-icon-button receiving-delete" href="<?= esc(site_url($controller_name . '/deleteItem/' . $line)) ?>" data-line="<?= esc((string) $line) ?>" data-item-id="<?= esc((string) $item['item_id']) ?>" aria-label="<?= esc(lang('Receivings.delete_item') . ' - ' . $line_name) ?>" title="<?= esc(lang('Receivings.delete_item')) ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></a>
                                    <?= form_input(['type' => 'hidden', 'name' => 'description', 'value' => (string) ($item['description'] ?? ''), 'form' => 'cart_' . $line]) ?>
                                    <?= form_input(['type' => 'hidden', 'name' => 'serialnumber', 'value' => (string) ($item['serialnumber'] ?? ''), 'form' => 'cart_' . $line]) ?>
                                    <?= form_input(['type' => 'hidden', 'name' => 'currency', 'value' => $currency, 'form' => 'cart_' . $line]) ?>
                                    <?php if ($mode === 'requisition') { ?>
                                        <?= form_input(['type' => 'hidden', 'name' => 'discount', 'value' => $discount_input, 'form' => 'cart_' . $line]) ?>
                                        <?= form_input(['type' => 'hidden', 'name' => 'discount_type', 'value' => (string) $item['discount_type'], 'form' => 'cart_' . $line]) ?>
                                        <?= form_input(['type' => 'hidden', 'name' => 'free_quantity', 'value' => '0', 'form' => 'cart_' . $line]) ?>
                                    <?php } ?>
                                </td>
                            </tr>
                        <?php } ?>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>

    <aside id="overall_sale" class="receiving-side-panel">
        <?php if ($mode !== 'requisition') { ?>
            <section class="receiving-panel receiving-merchant-panel" aria-label="<?= esc(lang('Receivings.merchant')) ?>">
                <?= form_input(['type' => 'hidden', 'name' => 'supplier_id', 'id' => 'receiving_supplier_id', 'value' => $supplier_id ?? '']) ?>
                <div class="receiving-field receiving-merchant">
                    <label for="receiving_supplier_name"><?= lang('Receivings.merchant') ?></label>
                    <div class="receiving-merchant-combo">
                        <?= form_input([
                            'name'          => 'supplier_name', 'id' => 'receiving_supplier_name', 'class' => 'form-control input-sm',
                            'value'         => $selected_merchant['name'] ?? '', 'autocomplete' => 'off', 'dir' => 'auto',
                            'role'          => 'combobox', 'aria-autocomplete' => 'list', 'aria-haspopup' => 'listbox',
                            'aria-expanded' => 'false', 'aria-controls' => 'receiving_merchant_list',
                            'placeholder'   => lang('Receivings.start_typing_supplier_name'),
                        ]) ?>
                        <button type="button" class="receiving-merchant-caret" aria-label="<?= esc(lang('Receivings.select_supplier'), 'attr') ?>" aria-controls="receiving_merchant_list" aria-expanded="false"><span class="caret" aria-hidden="true"></span></button>
                        <div id="receiving_merchant_list" class="receiving-merchant-list" role="listbox" hidden></div>
                    </div>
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
            </section>
        <?php } ?>
        <div class="receiving-summary-panel">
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
                    <?= form_dropdown('payment_type', $payment_options, $payment_type ?? [], ['id' => 'payment_types', 'class' => 'form-control input-sm selectpicker', 'data-width' => '100%']) ?>
                    <label for="amount_tendered"><?= lang('Sales.amount_tendered') ?></label>
                    <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'value' => $amount_tendered_input ?? '', 'class' => 'form-control input-sm', 'dir' => 'ltr', 'inputmode' => 'decimal']) ?>
                    <div class="receiving-change-row"><span><?= lang('Receivings.change_due') ?></span><bdi id="receiving_change_due" dir="ltr" class="receiving-number" data-currency="<?= esc($currency) ?>" data-total-usd="<?= esc((string) $total) ?>" data-total-lbp="<?= esc((string) $lbp_totals['total']) ?>" data-locale="<?= esc(str_replace('_', '-', $config['number_locale'] ?? 'en-US')) ?>"></bdi></div>
                    <label class="receiving-check" for="recv_print_after_sale">
                        <?= form_checkbox(['name' => 'recv_print_after_sale', 'id' => 'recv_print_after_sale', 'value' => 1, 'checked' => $print_after_sale, 'form' => 'finish_receiving_form']) ?>
                        <?= lang('Receivings.print_after_sale') ?>
                    </label>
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
        </div>
    </aside>
</div>
