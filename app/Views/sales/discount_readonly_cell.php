<?php
/** @var int|string $line */
/** @var string $discount_value */
/** @var int $discount_type */
/** @var string $discount_label */
?>
<td>
    <span dir="ltr"><?= esc($discount_label) ?></span>
    <?= form_input([
        'type'  => 'hidden',
        'name'  => 'discount',
        'value' => $discount_value,
        'form'  => "cart_{$line}",
    ]) ?>
    <?= form_input([
        'type'  => 'hidden',
        'name'  => 'discount_type',
        'value' => (string) $discount_type,
        'form'  => "cart_{$line}",
    ]) ?>
</td>
