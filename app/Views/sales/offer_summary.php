<?php
/** @var array|object $item */
$offer_values = is_array($item) ? $item : get_object_vars($item);
if (($offer_values['offer_id'] ?? null) !== null && (float) ($offer_values['offer_quantity'] ?? 0) > 0) {
    $label = in_array($offer_values['box_kind'] ?? null, ['olba', 'box'], true)
        ? lang('Receivings.unit_' . $offer_values['box_kind'])
        : lang('Sales.offer_tag');
    ?>
    <?php if (($offer_values['box_kind'] ?? null) !== null) { ?>
        <span class="shop-offer-tag"><bdi dir="auto"><?= esc($label) ?></bdi></span>
    <?php } else { ?>
        <span class="shop-offer-tag"><?= lang('Sales.offer_tag') ?></span>
    <?php } ?>
<?php } ?>
