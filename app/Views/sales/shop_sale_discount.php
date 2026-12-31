<?php
/**
 * @var array       $config
 * @var string|null $sale_discount_value
 * @var int|null    $sale_discount_type
 * @var string      $sale_discount_dollar_total
 * @var int         $sale_discount_lbp_reduction
 * @var string      $sale_discount_before_total
 * @var int         $lbp_total
 * @var bool        $give_discount
 * @var bool        $allow_edit
 * @var string|null $discount_limit
 * @var bool        $discount_limit_exempt
 * @var string      $controller_name
 */
$discount_limit ??= null;
$discount_limit_exempt ??= false;
$discount_is_active     = $sale_discount_value !== null && $sale_discount_type !== null;
$discount_summary_label = ! empty($give_discount) && ! empty($allow_edit) ? lang('Sales.discount') : lang('Sales.sale_discount');
$discount_input_value   = $discount_is_active ? to_decimals($sale_discount_value) : '';
if (str_contains($discount_input_value, '.')) {
    $discount_input_value = rtrim(rtrim($discount_input_value, '0'), '.');
}
$discount_label = '';
if ($discount_is_active) {
    $discount_label = $sale_discount_type === PERCENT
        ? $discount_input_value . '%'
        : format_lbp($sale_discount_value);
}
?>
<?php if ($give_discount && $allow_edit) { ?>
    <?= form_open("{$controller_name}/setSaleDiscount", ['id' => 'sale_discount_form', 'class' => 'form-inline sale-discount-form']) ?>
        <div class="form-group">
            <?= form_label(lang('Sales.sale_discount'), 'sale_discount_input', ['class' => 'control-label sale-discount-label']) ?>
            <div class="input-group input-group-sm sale-discount-percent" dir="ltr">
                <?= form_input([
                    'name'                           => 'sale_discount',
                    'id'                             => 'sale_discount_input',
                    'class'                          => 'form-control input-sm',
                    'type'                           => 'number',
                    'min'                            => '0',
                    'step'                           => 'any',
                    'inputmode'                      => 'decimal',
                    'value'                          => $discount_input_value,
                    'data-whole-sale-discount-field' => '1',
                ]) ?>
                <span class="input-group-addon">%</span>
            </div>
            <button type="submit" class="btn btn-default btn-sm" id="apply_sale_discount_button"><?= lang('Sales.sale_discount_apply') ?></button>
            <?php if ($discount_limit !== null && ! $discount_limit_exempt) { ?>
                <small class="text-muted sale-discount-limit"><?= lang('Sales.max_discount_short', [App\Libraries\Discount_limit::format($discount_limit)]) ?></small>
            <?php } ?>
            <?= form_input([
                'type'  => 'hidden',
                'name'  => 'sale_discount_type',
                'id'    => 'sale_discount_type',
                'value' => (string) PERCENT,
            ]) ?>
        </div>
    <?= form_close() ?>
<?php } ?>
<?php if ($discount_is_active) { ?>
    <table class="sales_table_100" id="whole_sale_discount_summary">
        <tr>
            <th style="width: 55%;"><?= lang('Sales.total_before_sale_discount') ?></th>
            <th style="width: 45%; text-align: right;">
                <span dir="ltr"><?= to_currency($sale_discount_before_total) ?></span>
                <small dir="ltr"><?= esc(format_lbp($lbp_total + $sale_discount_lbp_reduction)) ?></small>
            </th>
        </tr>
        <tr>
            <th style="width: 55%;"><?= $discount_summary_label ?> <bdi dir="ltr" style="white-space: nowrap;">(<?= esc($discount_label) ?>)</bdi></th>
            <th style="width: 45%; text-align: right;">
                <span dir="ltr"><?= to_currency(bcmul($sale_discount_dollar_total, '-1', 2)) ?></span>
                <small dir="ltr"><?= esc(format_lbp(-$sale_discount_lbp_reduction)) ?></small>
            </th>
        </tr>
    </table>
<?php } ?>
