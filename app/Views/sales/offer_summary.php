<?php
/** @var array|object $item */
$offer_values = is_array($item) ? $item : get_object_vars($item);
if (($offer_values['offer_id'] ?? null) !== null && (float) ($offer_values['offer_quantity'] ?? 0) > 0) {
    ?>
    <span class="shop-offer-tag"><?= lang('Sales.offer_tag') ?></span>
<?php } ?>
