<?php
/** @var array|object $item */
/** @var float|int|string $lbp_rate */
$offer_values = is_array($item) ? $item : get_object_vars($item);
if (($offer_values['offer_id'] ?? null) !== null && (float) ($offer_values['offer_quantity'] ?? 0) > 0) {
    $offer_price_lbp = round_lbp_to_thousand((float) ($offer_values['offer_price'] ?? 0) * (float) $lbp_rate);
    $offer_text      = lang('Items.offer_line', [to_quantity_decimals($offer_values['offer_quantity']), '@@price@@']);
    $offer_parts     = explode('@@price@@', $offer_text, 2);
    ?>
    <div class="small offer-summary" dir="auto"><?= esc($offer_parts[0]) ?><span dir="ltr"><?= esc(format_lbp($offer_price_lbp)) ?></span><?= isset($offer_parts[1]) ? esc($offer_parts[1]) : '' ?></div>
<?php } ?>
