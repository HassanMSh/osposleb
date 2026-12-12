<?php
/**
 * Restaurant discount cell. Employees with discount access enter a percent discount with − and + steps of 5%; there is no switch to an LL amount.
 * A line that already carries a fixed discount (for example from a customer's discount settings) keeps it and shows it in LL without steps.
 *
 * @var array      $config
 * @var array      $item
 * @var int|string $line
 * @var int        $tabindex
 * @var bool       $give_discount
 */
$discount_type  = (int) ($item['discount_type'] ?? 0);
$discount       = (float) ($item['discount'] ?? 0);
$discount_lbp   = round_lbp_to_thousand((float) ($item['discount'] ?? 0) * (float) ($config['lbp_exchange_rate'] ?? 0));
$discount_minus = max(0, $discount - 5);
$discount_plus  = min(100, $discount + 5);
$discount_value = $discount_type ? format_lbp_input($discount_lbp) : to_decimals($item['discount']);
?>
<?php if (! $give_discount) { ?>
    <td>
        <span dir="ltr"><?= esc($discount_type ? format_lbp($discount_lbp) : to_decimals($discount) . '%') ?></span>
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
    <?php return; ?>
<?php } ?>
<td>
    <div class="input-group restaurant-discount-control" dir="ltr">
        <?php if ($discount_type === PERCENT) { ?>
            <button
                type="button"
                class="btn btn-default restaurant-line-step"
                data-step-target="discount"
                data-step-value="<?= esc(to_decimals((string) $discount_minus)) ?>"
                aria-label="<?= esc(lang('Sales.discount_decrease_step')) ?>"
                title="<?= esc(lang('Sales.discount_decrease_step')) ?>"<?= $discount <= 0 ? ' disabled' : '' ?>>−</button>
        <?php } ?>
        <?= form_input([
            'name'     => 'discount',
            'class'    => 'form-control input-sm',
            'value'    => $discount_value,
            'tabindex' => $tabindex,
            'onClick'  => 'this.select();',
            'form'     => "cart_{$line}",
        ]) ?>
        <?= form_input([
            'type'  => 'hidden',
            'name'  => 'discount_type',
            'value' => (string) $discount_type,
            'form'  => "cart_{$line}",
        ]) ?>
        <?php if ($discount_type === PERCENT) { ?>
            <button
                type="button"
                class="btn btn-default restaurant-line-step"
                data-step-target="discount"
                data-step-value="<?= esc(to_decimals((string) $discount_plus)) ?>"
                aria-label="<?= esc(lang('Sales.discount_increase_step')) ?>"
                title="<?= esc(lang('Sales.discount_increase_step')) ?>"<?= $discount >= 100 ? ' disabled' : '' ?>>+</button>
        <?php } ?>
    </div>
</td>
