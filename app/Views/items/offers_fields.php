<?php
/** @var array $offer_rows */
/** @var string $controller_name */
$offer_input_row = static function (array $offer, int|string $index, float $rate, bool $saved = false): string {
    $offer_id    = (int) ($offer['offer_id'] ?? 0);
    $quantity    = (string) ($offer['quantity'] ?? '');
    $price       = isset($offer['price']) ? round_lbp_to_thousand((float) $offer['price'] * $rate) : '';
    $barcode     = (string) ($offer['offer_number'] ?? '');
    $price_input = $price === '' ? '' : format_lbp_input($price);
    $fields      = '<div class="row item-offer-row form-group form-group-sm" data-offer-row>'
        . '<input type="hidden" name="offers[' . $index . '][offer_id]" value="' . $offer_id . '">'
        . '<div class="col-xs-2"><label class="sr-only" for="offer_quantity_' . $index . '">' . esc(lang('Items.offer_quantity')) . '</label><input class="form-control input-sm" type="number" min="2" step="1" id="offer_quantity_' . $index . '" name="offers[' . $index . '][quantity]" value="' . esc($quantity) . '" placeholder="' . esc(lang('Items.offer_quantity')) . '"></div>'
        . '<div class="col-xs-3"><label class="sr-only" for="offer_price_' . $index . '">' . esc(lang('Items.offer_price')) . '</label><div class="input-group input-group-sm"><input class="form-control" type="text" inputmode="numeric" dir="ltr" id="offer_price_' . $index . '" name="offers[' . $index . '][price_lbp]" value="' . esc($price_input) . '" placeholder="' . esc(lang('Items.offer_price')) . '"><span class="input-group-addon"><b dir="ltr">LL</b></span></div></div>'
        . '<div class="col-xs-5"><label class="sr-only" for="offer_barcode_' . $index . '">' . esc(lang('Items.offer_barcode')) . '</label><input class="form-control input-sm" type="text" dir="ltr" id="offer_barcode_' . $index . '" name="offers[' . $index . '][offer_number]" value="' . esc($barcode) . '" placeholder="' . esc(lang('Items.offer_barcode')) . '"></div>'
        . '<div class="col-xs-2">';

    if ($saved && $offer_id > 0) {
        $fields .= '<a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="' . esc(site_url('items/printOfferLabel/' . $offer_id)) . '">' . esc(lang('Items.offer_label')) . '</a> ';
    }
    $fields .= '<button type="button" class="btn btn-default btn-sm" data-remove-offer>' . esc(lang('Items.offer_remove')) . '</button></div></div>';

    return $fields;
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
        addItemOfferRow();
    }

    $('#add_offer_row').on('click', addItemOfferRow);
    $('#offer_rows').on('click', '[data-remove-offer]', function() {
        $(this).closest('[data-offer-row]').remove();
    });

    if (nextOfferIndex === 0) {
        addItemOfferRow();
    }
</script>
