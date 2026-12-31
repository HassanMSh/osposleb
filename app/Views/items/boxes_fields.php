<?php
/** @var array $box_rows */
/** @var float $lbp_rate */
/** @var bool $show_boxes */
/** @var bool $is_new_item */
/** @var string $receiving_scanned_barcode */
/** @var string $receiving_box_full_code */

/**
 * Renders one box row, adding label controls only when the caller passes saved data.
 */
$box_input_row = static function (array $box, int|string $index, float $rate, bool $saved = false): string {
    $offer_id = (int) ($box['offer_id'] ?? 0);
    $kind     = (string) ($box['box_kind'] ?? '');
    $quantity = isset($box['quantity']) ? (string) (int) $box['quantity'] : '';
    $cost     = isset($box['box_cost']) && $box['box_cost'] !== null
        ? format_lbp_input(round_lbp_to_thousand((float) $box['box_cost'] * $rate))
        : '';
    $price = isset($box['price']) && $box['price'] !== null
        ? format_lbp_input(round_lbp_to_thousand((float) $box['price'] * $rate))
        : '';
    $barcode = (string) ($box['offer_number'] ?? '');
    $name    = 'boxes[' . $index . ']';

    return '<div class="well well-sm" data-item-box-row>'
        . '<input type="hidden" name="' . $name . '[offer_id]" value="' . $offer_id . '">'
        . '<label for="box_kind_' . $index . '">' . esc(lang('Items.box_name')) . '</label>'
        . '<select class="form-control input-sm" id="box_kind_' . $index . '" name="' . $name . '[box_kind]" data-box-kind>'
        . '<option value="">' . esc(lang('Items.box_choose')) . '</option>'
        . '<option value="olba"' . ($kind === 'olba' ? ' selected' : '') . '>' . esc(lang('Items.box_kind_olba')) . '</option>'
        . '<option value="box"' . ($kind === 'box' ? ' selected' : '') . '>' . esc(lang('Items.box_kind_box')) . '</option>'
        . '</select>'
        . '<label for="box_barcode_' . $index . '">' . esc(lang('Items.box_barcode')) . '</label>'
        . '<input class="form-control input-sm" type="text" dir="ltr" id="box_barcode_' . $index . '" name="' . $name . '[offer_number]" value="' . esc($barcode, 'attr') . '" data-box-barcode>'
        . '<div class="row">'
        . '<div class="col-xs-4"><label for="box_quantity_' . $index . '">' . esc(lang('Items.box_pieces')) . '</label>'
        . '<input class="form-control input-sm" type="number" min="2" step="1" dir="ltr" id="box_quantity_' . $index . '" name="' . $name . '[quantity]" value="' . esc($quantity, 'attr') . '"></div>'
        . '<div class="col-xs-8"><label for="box_cost_' . $index . '">' . esc(lang('Items.box_cost')) . '</label>'
        . '<input class="form-control input-sm" type="text" inputmode="numeric" dir="ltr" id="box_cost_' . $index . '" name="' . $name . '[cost_lbp]" value="' . esc($cost, 'attr') . '"></div>'
        . '</div>'
        . '<label for="box_price_' . $index . '">' . esc(lang('Items.box_selling_price')) . '</label>'
        . '<input class="form-control input-sm" type="text" inputmode="numeric" dir="ltr" id="box_price_' . $index . '" name="' . $name . '[price_lbp]" value="' . esc($price, 'attr') . '">'
        . '<div class="help-block" data-box-price-hint>' . esc(lang('Items.box_selling_price_hint')) . '</div>'
        . '<div class="item-offer-actions">'
        . '<label class="checkbox-inline"><input type="checkbox" name="' . $name . '[show_in_quick]" value="1"' . (! empty($box['show_in_quick']) ? ' checked' : '') . '> ' . esc(lang('Items.show_in_quick_categories')) . '</label>'
        . '<div class="btn-toolbar">'
        . ($saved && $offer_id > 0 ? '<a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="' . esc(site_url('items/printBoxLabel/' . $offer_id), 'attr') . '" data-print-offer-label>' . esc(lang('Items.offer_label')) . '</a>' : '')
        . '<button type="button" class="btn btn-default btn-sm" data-remove-item-box' . ($offer_id > 0 || $barcode !== '' ? '' : ' style="display:none"') . '>' . esc(lang('Items.offer_remove')) . '</button></div></div>'
        . '</div>';
};
?>

<div class="form-group form-group-sm item-boxes-group">
    <?= form_label(lang('Items.box_title'), 'item_box_rows', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <div class="help-block"><?= esc(lang('Items.box_optional_note')) ?></div>
        <?php if (! empty($receiving_scan_requires_choice)) { ?>
            <div class="text-danger" role="alert" id="receiving_box_full_message"<?= $receiving_box_full_code === '' ? ' hidden' : '' ?>><?= esc(lang('Receivings.item_missing_boxes_full')) ?> <bdi dir="ltr"><?= esc($receiving_scanned_barcode) ?></bdi></div>
        <?php } ?>
        <?php if (! empty($receiving_scanned_barcode) && $is_new_item) { ?>
            <button type="button" class="btn btn-info btn-sm" id="use_scanned_box_barcode" data-scanned-barcode="<?= esc($receiving_scanned_barcode, 'attr') ?>">
                <span class="glyphicon glyphicon-barcode" aria-hidden="true"></span> <?= esc(lang('Items.box_scanned_barcode')) ?>
            </button>
        <?php } ?>
        <div id="item_box_rows">
            <?php foreach ($box_rows as $index => $box) { ?>
                <?= $box_input_row($box, (int) $index, $lbp_rate, (int) ($box['offer_id'] ?? 0) > 0) ?>
            <?php } ?>
        </div>
        <button type="button" class="btn btn-default btn-sm" id="add_item_box_row"><span class="glyphicon glyphicon-plus" aria-hidden="true"></span> <?= esc(lang('Items.box_add')) ?></button>
    </div>
</div>

<script type="text/javascript">
    var itemBoxRowHtml = <?= json_encode($box_input_row([], '__INDEX__', $lbp_rate), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    var nextItemBoxIndex = <?= count($box_rows) ?>;
    /** Reads a displayed LL amount, including Arabic digits and grouping marks. */
    var parseItemBoxAmount = function(value) {
        var normalized = String(value || '').replace(/[٠-٩]/g, function(digit) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)); })
            .replace(/[۰-۹]/g, function(digit) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)); })
            .replace(/[٬,\s\u00a0\u202f]/g, '').replace(/[٫]/g, '.').replace(/[^0-9.+-]/g, '');
        var amount = parseFloat(normalized);
        return isFinite(amount) ? amount : 0;
    };
    /** Adds a box row and optionally preloads a scanned barcode. */
    var addItemBoxRow = function(box, removable) {
        var index = nextItemBoxIndex++;
        $('#item_box_rows').append(itemBoxRowHtml.split('__INDEX__').join(String(index)));
        var rows = $('#item_box_rows [data-item-box-row]');
        rows.last().find('[data-remove-item-box]').toggle(removable !== false);
        var current = rows.last().find('[data-box-kind]');
        if (rows.length > 1 && !box) {
            var used = rows.not(':last').find('[data-box-kind]').map(function() { return this.value; }).get();
            current.val(used.indexOf('olba') === -1 ? 'olba' : 'box');
        } else if (box && box.kind) {
            current.val(box.kind);
        }
        if (box && box.barcode) {
            rows.last().find('[data-box-barcode]').val(box.barcode);
        }
        syncItemBoxRows();
        return rows.last();
    };
    /** Updates box names, row removal, price hints, and the add-row button. */
    var syncItemBoxRows = function() {
        var rows = $('#item_box_rows [data-item-box-row]');
        rows.each(function() {
            var row = $(this);
            var kind = row.find('[data-box-kind]');
            var otherUsed = rows.not(this).find('[data-box-kind]').map(function() { return this.value; }).get();
            kind.find('option').each(function() {
                this.disabled = this.value !== '' && this.value !== kind.val() && otherUsed.indexOf(this.value) !== -1;
            });
            var hasValues = !!(kind.val() || row.find('[data-box-barcode]').val() || row.find('[name$="[quantity]"]').val()
                || row.find('[name$="[cost_lbp]"]').val() || row.find('[name$="[price_lbp]"]').val());
            var saved = parseInt(row.find('input[type="hidden"]').val(), 10) > 0;
            row.find('[data-remove-item-box]').toggle(!(rows.length < 2 && !saved && !hasValues));
            var pieces = parseFloat(row.find('[name$="[quantity]"]').val()) || 0;
            var retail = parseItemBoxAmount($('#unit_price').val());
            var hint = row.find('[data-box-price-hint]');
            hint.empty().append(document.createTextNode(<?= json_encode(lang('Items.box_selling_price_hint'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>));
            if (pieces > 1 && retail > 0) {
                hint.append(document.createTextNode(': '));
                $('<bdi dir="ltr"></bdi>').text(new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(Math.round(retail * pieces / 1000) * 1000) + ' LL').appendTo(hint);
            }
        });
        $('#add_item_box_row').toggle(!(rows.length >= 2));
    };
    $('#unit_price').on('input', syncItemBoxRows);
    $('#add_item_box_row').on('click', function() { addItemBoxRow(); });
    $('#item_box_rows').on('change input', '[data-box-kind], [data-box-barcode], [name$="[quantity]"], [name$="[cost_lbp]"], [name$="[price_lbp]"]', syncItemBoxRows);
    $('#item_box_rows').on('click', '[data-remove-item-box]', function() {
        $(this).closest('[data-item-box-row]').remove();
        if (!$('#item_box_rows [data-item-box-row]').length) addItemBoxRow(null, false);
        syncItemBoxRows();
    });
    // The window saves when Enter is released, so a scanner's Enter in a barcode field must be stopped there too.
    var barcodeEnterPressed = false;
    $('#item_form').on('keydown', '#item_number, [data-box-barcode], [data-offer-barcode], [data-extra-barcode-input]', function(event) {
        if (event.which === 13) {
            event.preventDefault();
            barcodeEnterPressed = true;
        }
    }).on('keyup', function(event) {
        if (event.which === 13 && barcodeEnterPressed) {
            barcodeEnterPressed = false;
            event.stopPropagation();
        }
    });
    $('#item_box_rows').on('input', '[name$="[cost_lbp]"], [name$="[quantity]"]', function() {
        var original = parseItemBoxAmount($('[name="original_cost_price"]').val());
        var row = $(this).closest('[data-item-box-row]');
        var cost = parseItemBoxAmount(row.find('[name$="[cost_lbp]"]').val());
        var pieces = parseFloat(row.find('[name$="[quantity]"]').val()) || 0;
        if (original === 0 && pieces > 1 && cost > 0 && !$('#cost_price').data('boxCostTouched')) {
            $('#cost_price').val(String(Math.round(cost / pieces)));
        }
    });
    $('#cost_price').on('input', function() {
        $(this).data('boxCostTouched', true);
        $('#box_cost_piece_cost_touched').val('1');
    });
    $('#use_scanned_box_barcode').on('click', function() {
        $('#item_number').val('').trigger('input');
        var rows = $('#item_box_rows [data-item-box-row]');
        var row = rows.length ? rows.first() : addItemBoxRow();
        row.find('[data-box-barcode]').val(this.getAttribute('data-scanned-barcode'));
        row.find('[data-box-kind]').focus();
        syncItemBoxRows();
    });
    if (!$('#item_box_rows [data-item-box-row]').length) addItemBoxRow(null, false);
    syncItemBoxRows();
    $('#item_number').on('input', function() { $('#item_barcode_help').toggle(!(!!String(this.value || '').trim())); });
</script>
