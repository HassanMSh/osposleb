<?php
/**
 * @var int         $label_columns
 * @var string      $label_class
 * @var string      $value_class
 * @var string|null $sale_discount_value
 * @var int|null    $sale_discount_type
 * @var string      $sale_discount_dollar_total
 * @var int         $sale_discount_lbp_reduction
 * @var string      $sale_discount_before_total
 * @var int         $sale_discount_before_lbp_total
 */
$discount_total = $sale_discount_dollar_total ?? '0.00';
$discount_lbp   = $sale_discount_lbp_reduction ?? 0;
if (
    (($sale_discount_value ?? null) !== null && ($sale_discount_type ?? null) !== null)
    && (bccomp((string) $discount_total, '0', 2) !== 0 || $discount_lbp !== 0)
) {
    $label       = lang('Sales.sale_discount');
    $label_value = '';
    if ($sale_discount_type === PERCENT && $sale_discount_value !== null) {
        $label_value = '(' . to_decimals($sale_discount_value) . '%)';
    } elseif ($sale_discount_type === FIXED && $sale_discount_value !== null) {
        $label_value = '(' . format_lbp($sale_discount_value) . ')';
    }
    ?>
    <tr class="whole-sale-discount-before-row">
        <td colspan="<?= $label_columns ?>" class="<?= esc($label_class, 'attr') ?>"><?= lang('Sales.total_before_sale_discount') ?></td>
        <td class="<?= esc($value_class, 'attr') ?>">
            <span dir="ltr"><?= to_currency($sale_discount_before_total ?? '0.00') ?></span>
            <small dir="ltr"><?= esc(format_lbp($sale_discount_before_lbp_total ?? 0)) ?></small>
        </td>
    </tr>
    <tr class="whole-sale-discount-row">
        <td colspan="<?= $label_columns ?>" class="<?= esc($label_class, 'attr') ?>"><?= esc($label) ?> <bdi dir="ltr" style="white-space: nowrap;"><?= esc($label_value) ?></bdi></td>
        <td class="<?= esc($value_class, 'attr') ?>">
            <span dir="ltr"><?= to_currency(bcmul((string) $discount_total, '-1', 2)) ?></span>
            <small dir="ltr"><?= esc(format_lbp(-($sale_discount_lbp_reduction ?? 0))) ?></small>
        </td>
    </tr>
<?php } ?>
