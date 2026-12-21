<?php
/**
 * Restaurant discount cell. Employees with discount access enter a percent discount with − and + steps of 5%.
 *
 * @var array       $config
 * @var array       $item
 * @var int|string  $line
 * @var int         $tabindex
 * @var bool        $give_discount
 * @var bool        $locked
 * @var string|null $discount_limit
 * @var bool        $discount_limit_exempt
 */
$discount_limit ??= null;
$discount_limit_exempt ??= false;
$discount_type  = (int) ($item['discount_type'] ?? 0);
$discount_raw   = (string) ($item['discount'] ?? '0');
$discount       = (float) $discount_raw;
$discount_lbp   = round_lbp_to_thousand((float) ($item['discount'] ?? 0) * (float) ($config['lbp_exchange_rate'] ?? 0));
$discount_minus = max(0, $discount - 5);
$discount_plus  = bcadd($discount_raw, '5', 8);
if ($discount_limit !== null && ! $discount_limit_exempt && bccomp($discount_plus, $discount_limit, 8) > 0) {
    $discount_plus = $discount_limit;
} elseif (bccomp($discount_plus, '100', 8) > 0) {
    $discount_plus = '100';
}
$discount_plus_disabled = bccomp($discount_raw, '100', 8) >= 0
    || ($discount_limit !== null && ! $discount_limit_exempt && bccomp($discount_raw, $discount_limit, 8) >= 0);
$discount_percent_value = to_decimals($discount_raw);
if (str_contains($discount_percent_value, '.')) {
    $discount_percent_value = rtrim(rtrim($discount_percent_value, '0'), '.');
}
$discount_value = $discount_type ? format_lbp_input($discount_lbp) : $discount_percent_value;
?>
<?php if (! $give_discount || ! empty($locked)) { ?>
    <?= view('sales/discount_readonly_cell', [
        'line'           => $line,
        'discount_value' => $discount_value,
        'discount_type'  => $discount_type,
        'discount_label' => $discount_type ? format_lbp($discount_lbp) : $discount_percent_value . '%',
    ]) ?>
    <?php return; ?>
<?php } ?>
<td>
    <div class="input-group restaurant-discount-control" dir="ltr">
        <button
            type="button"
            class="btn btn-default restaurant-line-step"
            data-step-target="discount"
            data-step-value="<?= esc(to_decimals((string) $discount_minus)) ?>"
            aria-label="<?= esc(lang('Sales.discount_decrease_step')) ?>"
            title="<?= esc(lang('Sales.discount_decrease_step')) ?>"<?= $discount <= 0 ? ' disabled' : '' ?>>−</button>
        <?= form_input([
            'name'     => 'discount',
            'class'    => 'form-control input-sm',
            'value'    => $discount_percent_value,
            'tabindex' => $tabindex,
            'onClick'  => 'this.select();',
            'form'     => "cart_{$line}",
        ]) ?>
        <?= form_input([
            'type'  => 'hidden',
            'name'  => 'discount_type',
            'value' => (string) PERCENT,
            'form'  => "cart_{$line}",
        ]) ?>
        <button
            type="button"
            class="btn btn-default restaurant-line-step"
            data-step-target="discount"
            data-step-value="<?= esc(to_decimals((string) $discount_plus)) ?>"
            aria-label="<?= esc(lang('Sales.discount_increase_step')) ?>"
            title="<?= esc(lang('Sales.discount_increase_step')) ?>"<?= $discount_plus_disabled ? ' disabled' : '' ?>>+</button>
    </div>
</td>
