<?php
/**
 * @var string $module_name
 * @var string $back_url
 * @var string $back_label
 * @var array  $allowed_modules
 * @var object $user_info
 * @var array  $config
 */
?>

<?= view('partial/header', [
    'allowed_modules' => $allowed_modules,
    'user_info'       => $user_info,
    'controller_name' => 'no_access',
    'config'          => $config,
]) ?>

<div class="col-xs-12">
    <div class="panel panel-default" role="alert">
        <div class="panel-body">
            <p><?= esc(lang('Error.no_permission_module')) . ' ' . esc($module_name) ?></p>
            <?= anchor($back_url, esc($back_label), ['class' => 'btn btn-default']) ?>
        </div>
    </div>
</div>

<?= view('partial/footer') ?>
