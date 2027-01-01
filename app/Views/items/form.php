<?php
/**
 * @var object       $item_info
 * @var array        $categories
 * @var int          $selected_category
 * @var bool         $standard_item_locked
 * @var bool         $item_kit_disabled
 * @var int          $allow_temp_item
 * @var array        $suppliers
 * @var int          $selected_supplier
 * @var bool         $use_destination_based_tax
 * @var float|string $default_tax_1_rate
 * @var string       $default_tax_1_name
 * @var float        $default_tax_2_rate
 * @var string       $tax_mode
 * @var string       $tax_exemption_reason
 * @var string       $tax_category
 * @var int          $tax_category_id
 * @var bool         $include_hsn
 * @var string       $hsn_code
 * @var array        $stock_locations
 * @var bool         $logo_exists
 * @var bool         $can_view_item_history
 * @var string       $new_item_url
 * @var string       $image_path
 * @var string       $selected_low_sell_item
 * @var int          $selected_low_sell_item_id
 * @var string       $controller_name
 * @var array        $config
 */
?>

<?php
$tax_mode_inherit_label = $default_tax_1_rate !== ''
    ? lang('Items.tax_mode_inherit_rate', [
        $default_tax_1_name !== '' ? $default_tax_1_name : lang('Items.sales_tax_1'),
        (string) $default_tax_1_rate,
    ])
    : lang('Items.tax_mode_inherit_none');
$is_new_item    = $item_info->item_id === NEW_ENTRY;
$lbp_rate       = (float) ($config['lbp_exchange_rate'] ?? 0);
$cost_price_lbp = round_lbp_to_thousand((float) $item_info->cost_price * $lbp_rate);
$unit_price_lbp = round_lbp_to_thousand((float) $item_info->unit_price * $lbp_rate);
// One VAT rate box; an item that already has a second tax keeps both rows and both names.
$has_second_tax   = isset($item_tax_info[1]);
$tax_name_1_value = $item_tax_info[0]['name'] ?? ((string) $config['default_tax_1_name'] !== '' ? $config['default_tax_1_name'] : lang('Items.sales_tax_1'));
?>

<div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
<ul id="error_message_box" class="error_message_box"></ul>
<?php if ($can_view_item_history) { ?>
    <p class="text-muted text-right"><a href="<?= esc(site_url('audit_logs') . '?' . http_build_query(['item_id' => (int) $item_info->item_id]), 'attr') ?>" target="_blank" rel="noopener"><?= esc(lang('Audit_logs.history_link')) ?></a></p>
<?php } ?>

<?php
// Unused fields are hidden, not removed, so their saved values are posted back unchanged (#367).
$item_form_class = 'form-horizontal item-form-short' . (in_array($config['item_form_alt_description'] ?? '0', [true, 1, '1'], true) ? ' item-form-show-alt-description' : '');
?>
<?php if ($show_extra_barcodes && $receiving_scan_requires_choice) { ?>
    <div class="well well-sm scanned-choice" id="receiving_barcode_choice">
        <?= esc(lang('Items.extra_barcode_receiving_title')) ?><bdi dir="ltr"><?= esc($receiving_scanned_barcode) ?></bdi>
        <div id="receiving_barcode_question"><strong><?= esc(lang('Items.extra_barcode_receiving_question')) ?></strong></div>
        <button type="button" class="btn btn-info btn-sm" id="receiving_barcode_piece"><?= esc(lang('Items.extra_barcode_receiving_piece')) ?></button>
        <button type="button" class="btn btn-info btn-sm" id="receiving_barcode_box"<?= $receiving_box_full_code !== '' ? ' disabled' : '' ?>><?= esc(lang('Items.extra_barcode_receiving_box')) ?></button>
        <div class="text-danger" id="receiving_barcode_status" role="alert" aria-live="assertive" hidden></div>
    </div>
<?php } ?>
<?= form_open("items/save/{$item_info->item_id}", ['id' => 'item_form', 'enctype' => 'multipart/form-data', 'class' => $item_form_class]) ?>
    <?= form_hidden('original_cost_price', (string) ($is_new_item ? 0 : $cost_price_lbp)) ?>
    <?php if ($show_extra_barcodes && $receiving_scan_requires_choice) { ?>
        <?= form_hidden('receiving_scanned_barcode', $receiving_scanned_barcode) ?>
    <?php } ?>
    <?= form_input(['type' => 'hidden', 'name' => 'box_cost_piece_cost_touched', 'id' => 'box_cost_piece_cost_touched', 'value' => '0']) ?>
    <?= form_input(['type' => 'hidden', 'name' => 'boxes_version', 'value' => $boxes_version]) ?>
    <fieldset id="item_basic_info">

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.item_number'), 'item_number', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="input-group">
                    <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-barcode"></span></span>
                    <?= form_input([
                        'name'  => 'item_number',
                        'id'    => 'item_number',
                        'class' => 'form-control input-sm',
                        'dir'   => 'ltr',
                        'value' => $item_info->item_number,
                    ]) ?>
                </div>
                <?php if ($show_boxes) { ?>
                    <div class="help-block" id="item_barcode_help"<?= empty($item_info->item_number) ? '' : ' style="display:none"' ?>><?= esc(lang(($config['barcode_generate_if_empty'] ?? '0') == '1' ? 'Items.item_barcode_needed_auto' : 'Items.item_barcode_needed_manual')) ?></div>
                <?php } ?>
            </div>
        </div>

        <?php if ($show_extra_barcodes) { ?>
            <?= view('items/barcodes_fields', [
                'extra_barcodes'                 => $extra_barcodes,
                'show_extra_barcodes'            => $show_extra_barcodes,
                'receiving_scanned_barcode'      => $receiving_scanned_barcode,
                'receiving_box_full_code'        => $receiving_box_full_code,
                'receiving_scan_requires_choice' => $receiving_scan_requires_choice,
                'item_info'                      => $item_info,
            ]) ?>
        <?php } ?>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.name'), 'name', ['class' => 'required control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_input([
                    'name'  => 'name',
                    'id'    => 'name',
                    'class' => 'form-control input-sm',
                    'value' => $item_info->name,
                ]) ?>
                <p class="help-block"><?= lang('Items.name_length_limit') ?></p>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.category'), 'category', ['class' => 'required control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="input-group">
                    <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-tag"></span></span>
                    <?php
                    if ($config['category_dropdown']) {
                        echo form_dropdown('category', $categories, $selected_category, ['class' => 'form-control']);
                    } else {
                        echo form_input([
                            'name'  => 'category',
                            'id'    => 'category',
                            'class' => 'form-control input-sm',
                            'value' => $item_info->category,
                        ]);
                    }
?>
                </div>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.cost_price'), 'cost_price', ['class' => 'required control-label col-xs-3']) ?>
            <div class="col-xs-4">
                <div class="input-group input-group-sm">
                    <?php if (! is_right_side_currency_symbol()): ?>
                        <span class="input-group-addon input-sm"><b dir="ltr">LL</b></span>
                    <?php endif; ?>
                    <?= form_input([
                        'name'    => 'cost_price',
                        'id'      => 'cost_price',
                        'class'   => 'form-control input-sm',
                        'dir'     => 'ltr',
                        'onClick' => 'this.select();',
                        'value'   => $is_new_item ? '' : format_lbp_input($cost_price_lbp),
                    ]) ?>
                    <?php if (is_right_side_currency_symbol()): ?>
                        <span class="input-group-addon input-sm"><b dir="ltr">LL</b></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.unit_price'), 'unit_price', ['class' => 'required control-label col-xs-3']) ?>
            <div class="col-xs-4">
                <div class="input-group input-group-sm">
                    <?php if (! is_right_side_currency_symbol()): ?>
                        <span class="input-group-addon input-sm"><b dir="ltr">LL</b></span>
                    <?php endif; ?>
                    <?= form_input([
                        'name'    => 'unit_price',
                        'id'      => 'unit_price',
                        'class'   => 'form-control input-sm',
                        'dir'     => 'ltr',
                        'onClick' => 'this.select();',
                        'value'   => $is_new_item ? '' : format_lbp_input($unit_price_lbp),
                    ]) ?>
                    <?php if (is_right_side_currency_symbol()): ?>
                        <span class="input-group-addon input-sm"><b dir="ltr">LL</b></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (! $use_destination_based_tax) { ?>
            <div class="form-group form-group-sm">
                <?= form_label(lang('Items.tax_mode'), 'tax_mode', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-8">
                    <?= form_dropdown('tax_mode', [
                        'inherit' => esc($tax_mode_inherit_label),
                        'own'     => esc(lang('Items.tax_mode_own')),
                        'none'    => esc(lang('Items.tax_mode_none')),
                    ], $tax_mode, ['id' => 'tax_mode', 'class' => 'form-control input-sm']) ?>
                    <div class="help-block"><?= esc(lang('Items.tax_mode_help')) ?></div>
                </div>
            </div>

            <div id="tax_own_rate_fields">
                <div class="form-group form-group-sm">
                    <?= form_label(esc(lang($has_second_tax ? 'Items.tax_1' : 'Items.tax_own_rate')), 'tax_percent_1', ['class' => 'control-label col-xs-3']) ?>
                    <?php if ($has_second_tax) { ?>
                        <div class="col-xs-4">
                            <?= form_input(['name' => 'tax_names[]', 'id' => 'tax_name_1', 'class' => 'form-control input-sm', 'value' => $tax_name_1_value]) ?>
                        </div>
                    <?php } else { ?>
                        <?= form_input(['type' => 'hidden', 'name' => 'tax_names[]', 'id' => 'tax_name_1', 'value' => $tax_name_1_value]) ?>
                    <?php } ?>
                    <div class="col-xs-4">
                        <div class="input-group input-group-sm">
                            <?= form_input([
                                'name'  => 'tax_percents[]',
                                'id'    => 'tax_percent_name_1',
                                'class' => 'form-control input-sm',
                                'value' => isset($item_tax_info[0]['percent']) ? to_tax_decimals($item_tax_info[0]['percent']) : '',
                            ]) ?>
                            <span class="input-group-addon input-sm"><b>%</b></span>
                        </div>
                    </div>
                </div>

                <?php if ($has_second_tax) { ?>
                    <div class="form-group form-group-sm">
                        <?= form_label(lang('Items.tax_2'), 'tax_percent_2', ['class' => 'control-label col-xs-3']) ?>
                        <div class="col-xs-4">
                            <?= form_input([
                                'name'  => 'tax_names[]',
                                'id'    => 'tax_name_2',
                                'class' => 'form-control input-sm',
                                'value' => $item_tax_info[1]['name'] ?? $config['default_tax_2_name'],
                            ]) ?>
                        </div>
                        <div class="col-xs-4">
                            <div class="input-group input-group-sm">
                                <?= form_input([
                                    'name'  => 'tax_percents[]',
                                    'class' => 'form-control input-sm',
                                    'id'    => 'tax_percent_name_2',
                                    'value' => isset($item_tax_info[1]['percent']) ? to_tax_decimals($item_tax_info[1]['percent']) : '',
                                ]) ?>
                                <span class="input-group-addon input-sm"><b>%</b></span>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>

            <div id="tax_exemption_reason_fields" class="form-group form-group-sm">
                <?= form_label(lang('Items.tax_exemption_reason'), 'tax_exemption_reason', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-4">
                    <?= form_dropdown('tax_exemption_reason', [
                        'exempt'     => lang('Items.tax_reason_exempt'),
                        'zero-rated' => lang('Items.tax_reason_zero_rated'),
                    ], esc($tax_exemption_reason), ['class' => 'form-control input-sm']) ?>
                </div>
            </div>
        <?php } ?>

        <?php if ($use_destination_based_tax): ?>
            <div class="form-group form-group-sm">
                <?= form_label(lang('Taxes.tax_category'), 'tax_category', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-8">
                    <div class="input-group input-group-sm">
                        <?= form_input([
                            'name'  => 'tax_category',
                            'id'    => 'tax_category',
                            'class' => 'form-control input-sm',
                            'size'  => '50',
                            'value' => $tax_category,
                        ]) ?>
                        <?= form_hidden('tax_category_id', $tax_category_id) ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($include_hsn): ?>
            <div class="form-group form-group-sm">
                <?= form_label(lang('Items.hsn_code'), 'category', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-8">
                    <div class="input-group">
                        <?= form_input([
                            'name'  => 'hsn_code',
                            'id'    => 'hsn_code',
                            'class' => 'form-control input-sm',
                            'value' => $hsn_code,
                        ]) ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($show_boxes) { ?>
            <?= view('items/boxes_fields', ['box_rows' => $box_rows, 'lbp_rate' => $lbp_rate, 'show_boxes' => $show_boxes, 'is_new_item' => $is_new_item, 'receiving_scanned_barcode' => $receiving_scanned_barcode, 'receiving_box_full_code' => $receiving_box_full_code, 'receiving_scan_requires_choice' => $receiving_scan_requires_choice]) ?>
        <?php } ?>

        <?php if ($show_offers) { ?>
            <?= view('items/offers_fields', ['offer_rows' => $offer_rows, 'lbp_rate' => $lbp_rate]) ?>
        <?php } ?>

        <div class="form-group form-group-sm">
            <?= form_label(esc(lang('Items.form_stock_type')), 'stock_type', ! empty($basic_version) ? ['class' => 'required control-label col-xs-3'] : ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <label class="radio-inline">
                    <?= form_radio([
                        'name'    => 'stock_type',
                        'type'    => 'radio',
                        'id'      => 'stock_type',
                        'value'   => 0,
                        'checked' => (int) $item_info->stock_type === HAS_STOCK,
                    ]) ?> <?= esc(lang('Items.form_stock_yes')) ?>
                </label>
                <label class="radio-inline">
                    <?= form_radio([
                        'name'    => 'stock_type',
                        'type'    => 'radio',
                        'id'      => 'stock_type',
                        'value'   => 1,
                        'checked' => (int) $item_info->stock_type === HAS_NO_STOCK,
                    ]) ?> <?= esc(lang('Items.form_stock_no')) ?>
                </label>
                <div class="help-block"><?= esc(lang('Items.form_stock_help')) ?></div>
            </div>
        </div>

        <?php foreach ($stock_locations as $key => $location_detail) { ?>
            <div class="form-group form-group-sm">
                <?= form_label(lang('Items.quantity') . ' ' . $location_detail['location_name'], "quantity_{$key}", ['class' => 'required control-label col-xs-3']) ?>
                <div class="col-xs-4">
                    <?= form_input([
                        'name'    => "quantity_{$key}",
                        'id'      => "quantity_{$key}",
                        'class'   => 'required quantity form-control',
                        'onClick' => 'this.select();',
                        'value'   => isset($item_info->item_id) ? to_quantity_decimals($location_detail['quantity']) : to_quantity_decimals(0),
                    ]) ?>
                </div>
            </div>
            <?= form_hidden("original_quantity_{$key}", $is_new_item ? to_quantity_decimals('0') : to_quantity_decimals((string) $location_detail['quantity'])) ?>
        <?php } ?>

        <div class="form-group form-group-sm">
            <?= form_label(esc(lang('Items.form_reorder_level')), 'reorder_level', ['class' => 'required control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="row">
                    <div class="col-xs-6">
                        <?= form_input([
                            'name'             => 'reorder_level',
                            'id'               => 'reorder_level',
                            'class'            => 'form-control input-sm',
                            'onClick'          => 'this.select();',
                            'aria-describedby' => 'form_reorder_level_help',
                            'value'            => isset($item_info->item_id) ? to_quantity_decimals($item_info->reorder_level) : to_quantity_decimals(0),
                        ]) ?>
                    </div>
                </div>
                <div class="help-block" id="form_reorder_level_help"><?= esc(lang('Items.form_reorder_level_help')) ?></div>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.receiving_quantity'), 'receiving_quantity', ['class' => 'required control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="row">
                    <div class="col-xs-6">
                        <?= form_input([
                            'name'             => 'receiving_quantity',
                            'id'               => 'receiving_quantity',
                            'class'            => 'required form-control input-sm',
                            'onClick'          => 'this.select();',
                            'aria-describedby' => 'receiving_quantity_help',
                            'value'            => isset($item_info->item_id) ? to_quantity_decimals($item_info->receiving_quantity) : to_quantity_decimals(0),
                        ]) ?>
                    </div>
                </div>
                <div class="help-block" id="receiving_quantity_help"><?= esc(lang('Items.receiving_quantity_help')) ?></div>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.supplier'), 'supplier', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_dropdown('supplier_id', $suppliers, $selected_supplier, ['class' => 'form-control']) ?>
            </div>
        </div>

        <?= App\Libraries\Till_layout::get_layout($config) !== 'restaurant' ? view('items/shop_fields', ['item_info' => $item_info, 'config' => $config]) : '' ?>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.type'), 'item_type', ! empty($basic_version) ? ['class' => 'required control-label col-xs-3'] : ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <label class="radio-inline">
                    <?php
$radio_button = [
    'name'    => 'item_type',
    'type'    => 'radio',
    'id'      => 'item_type',
    'value'   => 0,
    'checked' => (int) $item_info->item_type === ITEM,
];

if ($standard_item_locked) {
    $radio_button['disabled'] = true;
}
echo form_radio($radio_button) ?> <?= esc(lang('Items.form_item_type_standard')) ?>
                </label>
                <label class="radio-inline">
                    <?php
$radio_button = [
    'name'    => 'item_type',
    'type'    => 'radio',
    'id'      => 'item_type',
    'value'   => 1,
    'checked' => (int) $item_info->item_type === ITEM_KIT,
];

if ($item_kit_disabled) {
    $radio_button['disabled'] = true;
}
echo form_radio($radio_button) ?> <?= esc(lang('Items.form_item_type_kit')) ?>
                </label>
                <?php if ($config['derive_sale_quantity'] === '1') { ?>
                    <label class="radio-inline">
                        <?= form_radio([
                            'name'    => 'item_type',
                            'type'    => 'radio',
                            'id'      => 'item_type',
                            'value'   => 2,
                            'checked' => (int) $item_info->item_type === ITEM_AMOUNT_ENTRY,
                        ]) ?><?= lang('Items.amount_entry') ?>
                    </label>
                <?php } ?>
                <?php if ($allow_temp_item === 1) { ?>
                    <label class="radio-inline">
                        <?= form_radio([
                            'name'    => 'item_type',
                            'type'    => 'radio',
                            'id'      => 'item_type',
                            'value'   => 3,
                            'checked' => (int) $item_info->item_type === ITEM_TEMP,
                        ]) ?> <?= esc(lang('Items.form_item_type_temp')) ?>
                    </label>
                <?php } ?>
                <div class="help-block"><?= esc(lang('Items.form_item_type_help')) ?></div>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.description'), 'description', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_textarea([
                    'name'  => 'description',
                    'id'    => 'description',
                    'class' => 'form-control input-sm',
                    'value' => $item_info->description,
                ]) ?>
            </div>
        </div>

        <div id="attributes">
            <script type="text/javascript">
                $('#attributes').load('<?= "items/attributes/{$item_info->item_id}" ?>');
            </script>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.image'), 'items_image', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="fileinput <?= $logo_exists ? 'fileinput-exists' : 'fileinput-new' ?>" data-provides="fileinput">
                    <div class="fileinput-new thumbnail" style="width: 100px; height: 100px;"></div>
                    <div class="fileinput-preview fileinput-exists thumbnail" style="max-width: 100px; max-height: 100px;">
                        <img data-src="holder.js/100%x100%" alt="<?= lang('Items.image') ?>"
                            src="<?= $image_path ?>"
                            style="max-height: 100%; max-width: 100%;">
                    </div>
                    <div>
                        <span class="btn btn-default btn-sm btn-file">
                            <span class="fileinput-new"><?= lang('Items.select_image') ?></span>
                            <span class="fileinput-exists"><?= lang('Items.change_image') ?></span>
                            <input type="file" name="items_image" accept="image/*">
                        </span>
                        <a href="#" class="btn btn-default btn-sm fileinput-exists" data-dismiss="fileinput"><?= lang('Items.remove_image') ?></a>
                    </div>
                </div>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.allow_alt_description'), 'allow_alt_description', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-1">
                        <?= form_checkbox([
                            'name'    => 'allow_alt_description',
                            'id'      => 'allow_alt_description',
                            'value'   => 1,
                            'checked' => (int) $item_info->allow_alt_description === 1,
                        ]) ?>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.is_serialized'), 'is_serialized', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-1">
                <?= form_checkbox([
                    'name'    => 'is_serialized',
                    'id'      => 'is_serialized',
                    'value'   => 1,
                    'checked' => (int) $item_info->is_serialized === 1,
                ]) ?>
            </div>
        </div>

        <?php if ($config['multi_pack_enabled'] === '1') { ?>
            <div class="form-group form-group-sm">
                <?= form_label(lang('Items.qty_per_pack'), 'qty_per_pack', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-4">
                    <?= form_input([
                        'name'  => 'qty_per_pack',
                        'id'    => 'qty_per_pack',
                        'class' => 'form-control input-sm',
                        'value' => isset($item_info->item_id) ? to_quantity_decimals($item_info->qty_per_pack) : to_quantity_decimals(0),
                    ]) ?>
                </div>
            </div>
            <div class="form-group form-group-sm">
                <?= form_label(lang('Items.pack_name'), 'name', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-8">
                    <?= form_input([
                        'name'  => 'pack_name',
                        'id'    => 'pack_name',
                        'class' => 'form-control input-sm',
                        'value' => $item_info->pack_name,
                    ]) ?>
                </div>
            </div>
            <div class="form-group  form-group-sm">
                <?= form_label(lang('Items.low_sell_item'), 'low_sell_item_name', ['class' => 'control-label col-xs-3']) ?>
                <div class="col-xs-8">
                    <div class="input-group input-group-sm">
                        <?= form_input([
                            'name'  => 'low_sell_item_name',
                            'id'    => 'low_sell_item_name',
                            'class' => 'form-control input-sm',
                            'value' => $selected_low_sell_item,
                        ]) ?>
                        <?= form_hidden('low_sell_item_id', $selected_low_sell_item_id) ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Items.is_deleted'), 'is_deleted', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-1">
                <?= form_checkbox([
                    'name'    => 'is_deleted',
                    'id'      => 'is_deleted',
                    'value'   => 1,
                    'checked' => (int) $item_info->deleted === 1,
                ]) ?>
            </div>
        </div>

    </fieldset>
<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        $('#new').off('click.itemForm').on('click.itemForm', function() {
            $('#item_form').submit();
        });

        $("input[name='tax_category']").change(function() {
            !$(this).val() && $(this).val('');
        });

        var update_tax_mode_fields = function() {
            var tax_mode = $('#tax_mode').val();
            $('#tax_own_rate_fields').toggle(tax_mode === 'own');
            $('#tax_exemption_reason_fields').toggle(tax_mode === 'none');
        };

        $('#tax_mode').change(update_tax_mode_fields);
        update_tax_mode_fields();

        var fill_tax_category_value = function(event, ui) {
            event.preventDefault();
            $("input[name='tax_category_id']").val(ui.item.value);
            $("input[name='tax_category']").val(ui.item.label);
        };

        $('#tax_category').autocomplete({
            source: "<?= 'taxes/suggestTaxCategories' ?>",
            minChars: 0,
            delay: 15,
            cacheLength: 1,
            appendTo: '.modal-content',
            select: fill_tax_category_value,
            focus: fill_tax_category_value
        });

        var fill_low_sell_value = function(event, ui) {
            event.preventDefault();
            $("input[name='low_sell_item_id']").val(ui.item.value);
            $("input[name='low_sell_item_name']").val(ui.item.label);
        };

        $('#low_sell_item_name').autocomplete({
            source: "<?= 'items/suggestLowSell' ?>",
            minChars: 0,
            delay: 15,
            cacheLength: 1,
            appendTo: '.modal-content',
            select: fill_low_sell_value,
            focus: fill_low_sell_value
        });

        $('#category').autocomplete({
            source: "<?= 'items/suggestCategory' ?>",
            delay: 10,
            appendTo: '.modal-content'
        });

        $('a.fileinput-exists').click(function() {
            $.ajax({
                type: 'GET',
                url: '<?= "{$controller_name}/removeLogo/{$item_info->item_id}" ?>',
                dataType: 'json'
            })
        });

        $.validator.addMethod('valid_chars', function(value, element) {
            return value.match(/(\||_)/g) == null;
        }, "<?= lang('Attributes.attribute_value_invalid_chars') ?>");

        // Count Unicode code points so Arabic letters use the same limit as mb_strlen on the server.
        $.validator.addMethod('maxItemNameLength', function(value, element) {
            return Array.from(value).length <= 255;
        }, "<?= esc(lang('Items.name_max_length'), 'js') ?>");

        // Reject negative prices while allowing grouped prices and negative zero.
        $.validator.addMethod('nonNegativePrice', function(value, element) {
            var trimmed_value = value.trim();

            if (trimmed_value === '') {
                return true;
            }

            var locale_minus_sign = new Intl.NumberFormat().formatToParts(-1).find(function(part) {
                return part.type === 'minusSign';
            }).value;
            var minus_signs = ['-', '−', locale_minus_sign];
            var matched_minus_sign = minus_signs.find(function(sign) {
                return trimmed_value.startsWith(sign);
            });

            if (matched_minus_sign === undefined) {
                return true;
            }

            var price_digits = trimmed_value.slice(matched_minus_sign.length).replace(/[.,\s\u00a0\u202f]/g, '');

            if (!/^\d+$/.test(price_digits)) {
                return true;
            }

            return !/[1-9]/.test(price_digits);
        }, "<?= esc(lang('Items.unit_price_non_negative'), 'js') ?>");

        var item_number_duplicate_message = "<?= esc(lang('Items.item_number_duplicate'), 'js') ?>";

        // Scanner Enter should move to the name instead of submitting the incomplete form.
        $('#item_number').on('keydown', function(event) {
            if (event.which === 13) {
                event.preventDefault();
                $('#name').trigger('focus');
            }
        });

        // Taken while this window opens, so its answer never uses the delivery line of a window opened later.
        const scan_again = typeof table_support.scan_again_after_no_answer === 'function' && table_support.scan_again_after_no_answer(<?= (int) $item_info->item_id ?>);
        const handle_submit = typeof table_support.item_save_handler === 'function'
            ? table_support.item_save_handler(<?= (int) $item_info->item_id ?>)
            : function(resource, response) {
                table_support.handle_submit('items', response);
            };

        var init_validation = function() {
            $('#item_form').validate($.extend({
                submitHandler: function(form, event) { // Event is not used as a parameter here
                    // Keep this form blocked unless the response clearly means the save was refused.
                    if ($(form).data('saving')) {
                        return;
                    }
                    $(form).data('saving', true);
                    var $form = $(form);
                    var $form_dialog = $form.closest('.bootstrap-dialog');
                    const stay_open = dialog_support.clicked_id() != 'submit';
                    // Finish in Receivings waits until this save has an answer.
                    const end_wait = typeof table_support.item_save_waiting === 'function' ? table_support.item_save_waiting() : function() { return false; };
                    // The item may be saved already, so Save stays blocked. A closed window needs a message only when it stopped a waiting Finish.
                    var show_no_answer_notice = function() {
                        const finish_stopped = end_wait(false);
                        var message = scan_again ? "<?= esc(lang('Items.no_answer_scan_again'), 'js') ?>" : "<?= esc(lang('Items.no_answer_check_item'), 'js') ?>";
                        if (! document.contains(form)) {
                            if (finish_stopped && $('.receiving-finish-error').length) {
                                $('.receiving-finish-error').text(message);
                            } else if (finish_stopped) {
                                $.notify(message, {type: 'danger', delay: 0, z_index: 2000});
                            }

                            return;
                        }
                        var notice = $.notify(message, {type: 'danger', delay: 0, z_index: 2000});
                        $form_dialog.find('#submit').prop('disabled', true).css('opacity', 0.5);
                        $form_dialog.one('hidden.bs.modal', function() {
                            notice.close();
                        });
                    };
                    $(form).ajaxSubmit({
                        timeout: 30000,
                        success: function(response) {
                            if (! response || typeof response.success !== 'boolean') {
                                show_no_answer_notice();

                                return;
                            }
                            if (! response.success) {
                                end_wait(false);
                                $.notify($('<div>').text((response && response.message) || "<?= esc(lang('Items.error_adding_updating'), 'js') ?>").html(), {type: 'danger', z_index: 2000});
                                $form.removeData('saving');
                                if (document.contains(form)) {
                                    $form_dialog.find('#submit').prop('disabled', false).css('opacity', '');
                                }

                                return;
                            }
                            if (response.success && response.barcode_notice) {
                                var notice_html = '<bdi dir="auto">' + $('<div>').text(response.barcode_notice).html().replace(/\d[\d.,]*/g, '<bdi dir="ltr">$&</bdi>') + '</bdi>';
                                $.notify(notice_html, {type: 'warning', delay: 10000, z_index: 2000});
                            }
                            handle_submit('items', response);
                            end_wait(true);
                            if (! document.contains(form)) {
                                return;
                            }
                            if (stay_open) {
                                var $form_container = $form.closest('.bootstrap-dialog-message');
                                if ($form_container.length === 0) {
                                    $.notify("<?= esc(lang('Items.new_form_reload_failed'), 'js') ?>", {type: 'danger'});
                                    $form_dialog.modal('hide');
                                    return;
                                }
                                $form_container.load('<?= esc($new_item_url, 'js') ?>', function(_response, status) {
                                    if (! document.contains($form_dialog[0])) {
                                        return;
                                    }
                                    if (status !== 'success') {
                                        $.notify("<?= esc(lang('Items.new_form_reload_failed'), 'js') ?>", {type: 'danger'});
                                        $form_dialog.modal('hide');
                                        return;
                                    }
                                    $form_dialog.find('#submit').prop('disabled', false).css('opacity', '');
                                    $form_container.find('#item_number').trigger('focus');
                                });
                            } else {
                                $form_dialog.modal('hide');
                            }
                        },
                        error: function(xhr) {
                            // Missing, invalid, or server-error answers may follow a saved item; only HTTP 4xx is a refusal.
                            if (xhr.status < 400 || xhr.status >= 500) {
                                show_no_answer_notice();

                                return;
                            }
                            end_wait(false);
                            $.notify("<?= esc(lang('Items.error_adding_updating'), 'js') ?>", {type: 'danger', z_index: 2000});
                            $form.removeData('saving');
                            if (document.contains(form)) {
                                $form_dialog.find('#submit').prop('disabled', false).css('opacity', '');
                            }
                        },
                        dataType: 'json'
                    });
                },

                errorLabelContainer: '#error_message_box',

                rules: {
                    name: {
                        required: true,
                        maxItemNameLength: true
                    },
                    category: 'required',
                    item_number: {
                        required: false,
                        remote: {
                            url: "<?= esc("{$controller_name}/checkItemNumber") ?>",
                            type: 'POST',
                            data: {
                                'item_id': "<?= $item_info->item_id ?>",
                                'extra_barcodes_removed': function() {
                                    return $('#item_form input[name="extra_barcodes_removed[]"]').map(function() { return this.value; }).get().join(',');
                                }
                                // item_number should be passed into the function by default
                            },
                            dataFilter: function(data) {
                                var response = JSON.parse(data);

                                if (response === true) {
                                    return 'true';
                                }

                                item_number_duplicate_message = $('<div>').text(response).html();

                                return 'false';
                            }
                        }
                    },
                    cost_price: {
                        required: true,
                        nonNegativePrice: true,
                        remote: "<?= esc("{$controller_name}/checkNumeric") ?>"
                    },
                    unit_price: {
                        required: true,
                        nonNegativePrice: true,
                        remote: "<?= esc("{$controller_name}/checkNumeric") ?>"
                    },
                    <?php foreach ($stock_locations as $key => $location_detail) { ?>
                        <?= 'quantity_' . $key ?>: {
                            required: true,
                            remote: "<?= esc("{$controller_name}/checkNumeric") ?>"
                        },
                    <?php } ?>
                    receiving_quantity: {
                        required: true,
                        remote: "<?= esc("{$controller_name}/checkNumeric") ?>"
                    },
                    reorder_level: {
                        required: true,
                        remote: "<?= esc("{$controller_name}/checkNumeric") ?>"
                    },
                    tax_percent: {
                        required: false,
                        remote: "<?= esc("{$controller_name}/checkNumeric") ?>"
                    }
                },

                messages: {
                    name: {
                        required: "<?= lang('Items.name_required') ?>",
                        maxItemNameLength: "<?= esc(lang('Items.name_max_length'), 'js') ?>"
                    },
                    item_number: {
                        remote: function() {
                            return item_number_duplicate_message;
                        }
                    },
                    category: "<?= lang('Items.category_required') ?>",
                    cost_price: {
                        required: "<?= lang('Items.cost_price_required') ?>",
                        number: "<?= lang('Items.cost_price_number') ?>",
                        nonNegativePrice: "<?= esc(lang('Items.cost_price_non_negative'), 'js') ?>"
                    },
                    unit_price: {
                        required: "<?= lang('Items.unit_price_required') ?>",
                        number: "<?= lang('Items.unit_price_number') ?>",
                        nonNegativePrice: "<?= esc(lang('Items.unit_price_non_negative'), 'js') ?>"
                    },
                    <?php foreach ($stock_locations as $key => $location_detail) { ?>
                        <?= esc("quantity_{$key}", 'js') ?>: {
                            required: "<?= lang('Items.quantity_required') ?>",
                            number: "<?= lang('Items.quantity_number') ?>"
                        },
                    <?php } ?>
                    receiving_quantity: {
                        required: "<?= lang('Items.quantity_required') ?>",
                        number: "<?= lang('Items.quantity_number') ?>"
                    },
                    reorder_level: {
                        required: "<?= lang('Items.reorder_level_required') ?>",
                        number: "<?= lang('Items.reorder_level_number') ?>"
                    },
                    tax_percent: {
                        number: "<?= lang('Items.tax_percent_number') ?>"
                    }
                }
            }, form_support.error))
        };

        init_validation();
    });
</script>
