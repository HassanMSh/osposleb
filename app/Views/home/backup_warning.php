<?php
/**
 * Stale-backup warning for admin on the home page (#381).
 *
 * @var array  $config
 * @var object $user_info
 */

use App\Libraries\Backup_warning;

$backup_warning = Backup_warning::message($config, $user_info->username ?? null, time());
?>
<?php if ($backup_warning !== null) { ?>
    <div id="backup_warning" class="alert alert-danger text-center" role="alert"><?= esc($backup_warning) ?></div>
<?php } ?>
