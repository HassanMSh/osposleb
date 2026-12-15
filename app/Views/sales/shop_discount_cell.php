<?php
/**
 * @var array      $config
 * @var array      $item
 * @var int|string $line
 * @var int        $tabindex
 * @var bool       $give_discount
 * @var bool       $locked
 * @var string     $unit_hint
 */
$discount_type  = (int) ($item['discount_type'] ?? PERCENT);
$discount       = (string) ($item['discount'] ?? '0');
$discount_lbp   = round_lbp_to_thousand(bcmul($discount, (string) ($config['lbp_exchange_rate'] ?? 0), 4));
$discount_value = $discount_type === FIXED ? format_lbp_input($discount_lbp) : to_decimals($discount);
$discount_label = $discount_type === FIXED ? format_lbp($discount_lbp) : to_decimals($discount) . '%';
?>
<?php if (! $give_discount || ! empty($locked)) { ?>
    <?= view('sales/discount_readonly_cell', ['line' => $line, 'discount_value' => $discount_value, 'discount_type' => $discount_type, 'discount_label' => $discount_label, 'after' => $unit_hint ?? '']) ?>
<?php return; ?>
<?php } ?>
<td>
    <div class="input-group input-group-sm shop-discount-control" dir="ltr">
        <?= form_input([
            'name'      => 'discount',
            'class'     => 'form-control',
            'inputmode' => 'decimal',
            'value'     => $discount_value,
            'tabindex'  => $tabindex,
            'onClick'   => 'this.select();',
            'form'      => "cart_{$line}",
        ]) ?>
        <?= form_dropdown('discount_type', [PERCENT => '%', FIXED => 'LL'], $discount_type, [
            'class'      => 'form-control',
            'aria-label' => lang('Sales.discount'),
            'form'       => "cart_{$line}",
        ]) ?>
    </div>
    <?= $unit_hint ?? '' ?>
</td>
