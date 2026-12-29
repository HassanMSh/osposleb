<?php
/** @var array $offer_rows */
/** @var string $controller_name */
$offer_input_row = static function (array $offer, int|string $index, float $rate, bool $saved = false): string {
    $offer_id = (int) ($offer['offer_id'] ?? 0);
    // Offers hold whole pieces, so "3.000" is shown as "3"; the form's step check refuses the decimals.
    $quantity = isset($offer['quantity']) ? (string) (int) $offer['quantity'] : '';
    $price    = isset($offer['price']) ? format_lbp_input(round_lbp_to_thousand((float) $offer['price'] * $rate)) : '';
    $barcode  = (string) ($offer['offer_number'] ?? '');
    $name     = 'offers[' . $index . ']';

    $fields = '<div class="well well-sm" data-offer-row>'
        . '<input type="hidden" name="' . $name . '[offer_id]" value="' . $offer_id . '">'
        . '<div class="row">'
        . '<div class="col-xs-4"><label for="offer_quantity_' . $index . '">' . esc(lang('Items.offer_quantity')) . '</label>'
        . '<input class="form-control input-sm" type="number" min="2" step="1" dir="ltr" id="offer_quantity_' . $index . '" name="' . $name . '[quantity]" value="' . esc($quantity) . '"></div>'
        . '<div class="col-xs-8"><label for="offer_price_' . $index . '">' . esc(lang('Items.offer_price')) . '</label>'
        . '<input class="form-control input-sm" type="text" inputmode="numeric" dir="ltr" id="offer_price_' . $index . '" name="' . $name . '[price_lbp]" value="' . esc($price) . '"></div>'
        . '</div>'
        . '<label for="offer_barcode_' . $index . '">' . esc(lang('Items.offer_barcode')) . '</label>'
        . '<input class="form-control input-sm" type="text" dir="ltr" id="offer_barcode_' . $index . '" name="' . $name . '[offer_number]" value="' . esc($barcode) . '" placeholder="' . esc(lang('Items.offer_barcode_blank')) . '" data-offer-barcode>'
        . '<div class="item-offer-actions">'
        . '<label class="checkbox-inline"><input type="checkbox" name="' . $name . '[show_in_quick]" value="1"' . (! empty($offer['show_in_quick']) ? ' checked' : '') . '> ' . esc(lang('Items.show_in_quick_window')) . '</label>'
        . '<div class="btn-toolbar">';

    if ($saved && $offer_id > 0) {
        $fields .= '<a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="' . esc(site_url('items/printOfferLabel/' . $offer_id)) . '" data-print-offer-label>' . esc(lang('Items.offer_label')) . '</a>';
    }

    return $fields . '<button type="button" class="btn btn-default btn-sm" data-remove-offer>' . esc(lang('Items.offer_remove')) . '</button></div></div></div>';
};
?>

<div class="form-group form-group-sm">
    <?= form_label(lang('Items.offer_title'), 'offer_rows', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <div id="offer_rows">
            <?php foreach ($offer_rows as $index => $offer) { ?>
                <?= $offer_input_row($offer, (int) $index, $lbp_rate, ! empty($offer['offer_id'])) ?>
            <?php } ?>
        </div>
        <button type="button" class="btn btn-default btn-sm" id="add_offer_row"><span class="glyphicon glyphicon-plus"></span> <?= lang('Items.offer_add') ?></button>
    </div>
</div>

<script type="text/javascript">
    var itemOfferRowHtml = <?= json_encode($offer_input_row(['offer_id' => 0], '__INDEX__', $lbp_rate), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    var nextOfferIndex = <?= count($offer_rows) ?>;

    function addItemOfferRow() {
        $('#offer_rows').append(itemOfferRowHtml.split('__INDEX__').join(String(nextOfferIndex++)));
    }

    function resetItemOfferRows() {
        $('#offer_rows').empty();
        nextOfferIndex = 0;
    }

    $('#add_offer_row').on('click', addItemOfferRow);
    $('#offer_rows').on('click', '[data-remove-offer]', function() {
        $(this).closest('[data-offer-row]').remove();
    });

    // The label buttons of offers, boxes, and extra barcodes all open this copies dialog.
    $('#item_form').on('click', '[data-print-offer-label]', function(event) {
        event.preventDefault();
        var $label_button = $(this);
        var label_url = $label_button.attr('href');
        var $content = $('<div>');
        var $form_group = $('<div>').addClass('form-group');
        var $copies = $('<input>').attr({type: 'number', min: 1, max: 500, step: 1, value: 1, id: 'offer_label_copies', dir: 'ltr'})
            .addClass('form-control input-sm');
        $('<label>').attr('for', 'offer_label_copies')
            .text(<?= json_encode(lang('Items.offer_copies'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)
            .appendTo($form_group);
        $copies.appendTo($form_group);
        $form_group.appendTo($content);
        var $error = $('<div>').addClass('alert alert-danger').attr('role', 'alert').hide().appendTo($content);

        var printOfferLabel = function(dialog) {
            var value = String($copies.val());
            var count = Number(value);
            var valid = /^\d+$/.test(value) && Number.isInteger(count) && count >= 1 && count <= 500;
            $form_group.toggleClass('has-error', !valid);
            $error.empty().hide();
            if (!valid) {
                $error.text(<?= json_encode(lang('Items.offer_copies_invalid'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>).show();

                return false;
            }

            window.open(label_url + '?copies=' + value, '_blank');
            dialog.close();
        };

        $copies.on('keydown', function(event) {
            if (event.which === 13) {
                event.preventDefault();
                event.stopPropagation();
                printOfferLabel(offer_label_dialog);
            }
        });

        var offer_label_dialog = BootstrapDialog.show({
            title: <?= json_encode(lang('Items.barcode_copies_title'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            message: $content,
            buttons: [{
                label: <?= json_encode(lang('Common.print'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                cssClass: 'btn-primary',
                action: printOfferLabel
            }, {
                label: <?= json_encode(lang('Items.barcode_cancel'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                action: function(dialog) { dialog.close(); }
            }],
            onshown: function() {
                $copies.focus();
                $copies.select();
            },
            onhidden: function() {
                // The item form stays open, so it keeps its scrolling and keyboard focus.
                var $item_dialog = $label_button.closest('.bootstrap-dialog');
                if ($item_dialog.is(':visible')) {
                    $('body').addClass('modal-open');
                    $item_dialog.data('bs.modal').enforceFocus();
                }
            }
        });

        // This Enter may close the window before it is released, and its release would then save the item form.
        var stopEnterRelease = function(event) {
            if (event.type === 'keydown' ? event.repeat : event.key !== 'Enter') {
                return;
            }
            document.removeEventListener('keyup', stopEnterRelease, true);
            document.removeEventListener('keydown', stopEnterRelease, true);
            if (event.type === 'keyup') {
                event.stopPropagation();
            }
        };
        offer_label_dialog.getModal().get(0).addEventListener('keydown', function(event) {
            if (event.key === 'Enter') {
                document.addEventListener('keyup', stopEnterRelease, true);
                document.addEventListener('keydown', stopEnterRelease, true);
            }
        }, true);
    });

    // Enter on the label button opens the copies dialog and does not save the item.
    $('#item_form').on('keyup', '[data-print-offer-label]', function(event) {
        if (event.which === 13) {
            event.stopPropagation();
        }
    });

    // Scanner Enter must not submit the incomplete form.
    $('#offer_rows').on('keydown', '[data-offer-barcode]', function(event) {
        if (event.which === 13) {
            event.preventDefault();
        }
    });
</script>
