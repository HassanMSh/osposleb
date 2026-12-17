<?php
/**
 * @var object $item_info
 * @var array  $config
 */
$date_value = static function (mixed $value) use ($config): string {
    if (! is_string($value) || $value === '') {
        return '';
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return $date === false ? '' : $date->format($config['dateformat']);
};
?>

<?php foreach (['creation_date', 'expiry_date', 'reminder_date'] as $date_field) { ?>
    <div class="form-group form-group-sm">
        <?= form_label(lang('Items.' . $date_field), $date_field, ['class' => 'control-label col-xs-3']) ?>
        <div class="col-xs-8">
            <?= form_input([
                'name'         => $date_field,
                'id'           => $date_field,
                'class'        => 'form-control input-sm shop-item-date',
                'value'        => $date_value($item_info->{$date_field} ?? null),
                'autocomplete' => 'off',
            ]) ?>
        </div>
    </div>
<?php } ?>

<div class="form-group form-group-sm">
    <div class="col-xs-8 col-xs-offset-3">
        <label class="checkbox-inline">
            <?= form_checkbox([
                'name'    => 'show_in_quick_categories',
                'id'      => 'show_in_quick_categories',
                'value'   => 1,
                'checked' => ! empty($item_info->show_in_quick_categories),
            ]) ?> <?= lang('Items.show_in_quick_categories') ?>
        </label>
    </div>
</div>

<script type="text/javascript">
    <?= view('partial/datepicker_locale') ?>

    $('.shop-item-date').datetimepicker({
        format: "<?= esc(dateformat_bootstrap($config['dateformat']), 'js') ?>",
        minView: 2,
        maxView: 4,
        startView: 2,
        autoclose: true,
        todayBtn: false,
        forceParse: false,
        bootcssVer: 3,
        language: "<?= esc(current_language_code(), 'js') ?>",
        pickerPosition: <?= json_encode(is_right_to_left() ? 'bottom-left' : 'bottom-right') ?>,
        container: 'body',
        zIndex: 1060
    });
</script>
