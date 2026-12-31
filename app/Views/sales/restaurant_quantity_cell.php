<?php
/**
 * @var array      $item
 * @var int|string $line
 * @var int        $tabindex
 */
$quantity          = (float) $item['quantity'];
$quantity_minus    = max(1, $quantity - 1);
$quantity_plus     = $quantity + 1;
$linked_return     = ! empty($item['return_sale_id']);
$decrease_value    = to_quantity_decimals((string) $quantity_minus);
$increase_value    = to_quantity_decimals((string) $quantity_plus);
$decrease_disabled = $quantity <= 1;
$increase_disabled = false;
if ($linked_return) {
    // A linked return moves one piece at a time, between what is left on the receipt and zero.
    $current = (string) $item['quantity'];
    $lowest  = bcsub('0', (string) ($item['return_quantity_limit'] ?? ltrim($current, '-')), 8);
    $lower   = bcsub($current, '1', 8);

    $decrease_value    = to_quantity_decimals(bccomp($lower, $lowest, 8) < 0 ? $lowest : $lower);
    $increase_value    = to_quantity_decimals(bcadd($current, '1', 8));
    $decrease_disabled = bccomp($current, $lowest, 8) <= 0;
    $increase_disabled = bccomp($current, '-1', 8) >= 0;
}
?>
<div class="input-group restaurant-line-stepper" dir="ltr">
    <button
        type="button"
        class="btn btn-default restaurant-line-step"
        data-step-target="quantity"
        data-step-value="<?= esc($decrease_value) ?>"
        aria-label="<?= esc(lang('Sales.quantity_decrease_step')) ?>"
        title="<?= esc(lang('Sales.quantity_decrease_step')) ?>"<?= $decrease_disabled ? ' disabled' : '' ?>>−</button>
    <?= form_input([
        'name'     => 'quantity',
        'class'    => 'form-control input-sm',
        'value'    => to_quantity_decimals($item['quantity']),
        'tabindex' => $tabindex,
        'onClick'  => 'this.select();',
        'form'     => "cart_{$line}",
    ]) ?>
    <button
        type="button"
        class="btn btn-default restaurant-line-step"
        data-step-target="quantity"
        data-step-value="<?= esc($increase_value) ?>"
        aria-label="<?= esc(lang('Sales.quantity_increase_step')) ?>"
        title="<?= esc(lang('Sales.quantity_increase_step')) ?>"<?= $increase_disabled ? ' disabled' : '' ?>>+</button>
</div>
