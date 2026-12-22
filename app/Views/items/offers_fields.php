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
        $fields .= '<a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="' . esc(site_url('items/printOfferLabel/' . $offer_id)) . '">' . esc(lang('Items.offer_label')) . '</a>';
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

    // Scanner Enter must not submit the incomplete form.
    $('#offer_rows').on('keydown', '[data-offer-barcode]', function(event) {
        if (event.which === 13) {
            event.preventDefault();
        }
    });
</script>
