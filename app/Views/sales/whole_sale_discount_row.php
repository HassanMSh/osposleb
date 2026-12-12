<?php
/**
 * @var int         $label_columns
 * @var string      $label_class
 * @var string      $value_class
 * @var string|null $sale_discount_value
 * @var int|null    $sale_discount_type
 * @var string      $sale_discount_share_total
 */
$share_total = $sale_discount_share_total ?? '0.00';
if (bccomp((string) $share_total, '0', 2) !== 0) {
    $label = lang('Sales.sale_discount');
    if ($sale_discount_type === PERCENT && $sale_discount_value !== null) {
        $label .= ' (' . to_decimals($sale_discount_value) . '%)';
    }
    ?>
    <tr class="whole-sale-discount-row">
        <td colspan="<?= $label_columns ?>" class="<?= esc($label_class, 'attr') ?>"><?= esc($label) ?></td>
        <td class="<?= esc($value_class, 'attr') ?>"><span dir="ltr"><?= to_currency(bcmul((string) $share_total, '-1', 2)) ?></span></td>
    </tr>
<?php } ?>
