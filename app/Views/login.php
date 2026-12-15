<?php
/**
 * @var bool        $has_errors
 * @var bool        $is_latest
 * @var string      $latest_version
 * @var bool        $gcaptcha_enabled
 * @var array       $config
 * @var array|null  $pending_login
 * @var bool        $signed_out
 * @var int|null    $signed_out_idle
 * @var string|null $login_error
 * @var $validation
 */
?>

<!doctype html>
<html lang="<?= current_language_code() ?>" dir="<?= text_direction() ?>">

<head>
    <meta charset="utf-8">
    <base href="<?= base_url() ?>">
    <title><?= $config['company'] . '&nbsp;|&nbsp;' . lang('Common.software_short') . '&nbsp;|&nbsp;' . lang('Login.login') ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="shortcut icon" type="image/x-icon" href="images/favicon.ico">
    <?php
    $theme = (empty($config['theme'])
        || 'paper' === $config['theme']
        || 'readable' === $config['theme']
        ? 'flatly'
        : $config['theme']);
?>
    <link rel="stylesheet" href="resources/bootswatch5/<?= "{$theme}" ?>/bootstrap.min.css">
    <link rel="stylesheet" href="css/login.css">
    <meta name="theme-color" content="#2c3e50">
</head>

<body class="bg-secondary-subtle d-flex flex-column">
    <?= view('partial/assets_not_built_notice') ?>
    <main class="d-flex justify-content-around align-items-center flex-grow-1">
        <div class="container-login container-fluid d-flex flex-column flex-md-row bg-body shadow rounded m-3 p-4 p-md-0">
            <div class="box-logo d-flex flex-column justify-content-center align-items-center border-end border-secondary-subtle px-4 pb-3 p-md-4">
                <?php if (isset($config['company_logo']) && ! empty($config['company_logo'])): ?>
                    <img class="logo w-100" src="<?= base_url('uploads/' . $config['company_logo']) ?>" alt="<?= lang('Common.logo') . '&nbsp;' . $config['company'] ?>">
                <?php else: ?>
                    <svg class="logo text-primary" role="img" viewBox="0 0 308.57998 308.57997" xmlns="http://www.w3.org/2000/svg">
                        <title><?= lang('Common.software_title') . '&nbsp;' . lang('Common.logo') ?></title>
                        <circle cx="154.28999" cy="154.28999" r="154.28999" fill="currentColor" />
                        <path fill="#fff" d="M154.88998 145.66999c-.03-1.26-.03-3.29.19-4.29 4.6-11.1 15.57-18.82 28.3-18.82h.41v58.3c0 .12-.03.78-.04.9-.54 16.46-14.01 29.7-30.59 29.7v27.08c21 0 39.17-11.27 49.29-28.07l.07-.11c2.9.45 5.86.75 8.9.75 31.95 0 57.81-26 57.81-57.81 0-30.87-24.37-56.46-55.1-57.81h-30.74c-17.18 0-32.61 7.64-43.22 19.63-10.59-11.92-25.86-19.59-43.02-19.59-31.86 0-57.77 25.91-57.77 57.77 0 31.86 25.91 57.77 57.77 57.77 31.86 0 57.77-25.91 57.77-57.77v-3.68c-.01.01-.02-3.31-.03-3.95zm-57.75 38.33c-16.92 0-30.69-13.77-30.69-30.69s13.77-30.69 30.69-30.69 30.69 13.77 30.69 30.69-13.77 30.69-30.69 30.69zm142.96-19.87c-4.33 11.64-15.57 19.9-28.7 19.9h-.54v-61.47h.54c13.13 0 24.37 8.26 28.7 19.9 1.35 3.25 2.03 6.91 2.03 10.83s-.67 7.59-2.03 10.84z" />
                    </svg>
                <?php endif; ?>
            </div>
            <section class="box-login d-flex flex-column justify-content-center align-items-center p-md-4">
                <h3 class="text-center m-0"><?= lang('Login.welcome', [lang('Common.software_short')]) ?></h3>
                <?php if ($signed_out): ?>
                    <div class="alert bg-warning-subtle text-warning-emphasis border border-warning-subtle mt-3" role="status">
                        <?= lang('Login.signed_out_elsewhere') ?>
                    </div>
                <?php endif; ?>
                <?php if ($signed_out_idle !== null): ?>
                    <div class="alert bg-warning-subtle text-warning-emphasis border border-warning-subtle mt-3" role="status">
                        <?= lang('Login.signed_out_idle', [$signed_out_idle]) ?>
                    </div>
                <?php endif; ?>
                <?php if ($login_error !== null): ?>
                    <div class="alert alert-danger mt-3" role="alert">
                        <?= $login_error ?>
                    </div>
                <?php endif; ?>
                <?php if ($pending_login !== null): ?>
                    <div class="alert bg-info-subtle text-info-emphasis border border-info-subtle mt-3" role="status">
                        <?= lang('Login.active_on_another_pc') ?>
                    </div>
                    <?= form_open('login') ?>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-primary" name="login_action" value="continue" type="submit"><?= lang('Login.continue_here') ?></button>
                        <button class="btn btn-secondary" name="login_action" value="cancel" type="submit"><?= lang('Login.cancel') ?></button>
                    </div>
                    <?= form_close() ?>
                <?php else: ?>
                <?= form_open('login') ?>
                <?php if ($has_errors): ?>
                    <?php foreach ($validation->getErrors() as $error): ?>
                        <div class="alert alert-danger mt-3">
                            <?= $error ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (! $is_latest): ?>
                    <div class="alert alert-info mt-3">
                        <?= lang('Login.migration_needed', [$latest_version]) ?>
                    </div>
                <?php endif; ?>
                <?php if (empty($config['login_form']) || 'floating_labels' === ($config['login_form'])): ?>
                    <div class="form-floating mt-3">
                        <input class="form-control" id="input-username" name="username" type="text" placeholder="<?= lang('Login.username') ?>" <?php if (ENVIRONMENT === 'testing') {
                            echo 'value="admin"';
                        } ?>>
                        <label for="input-username"><?= lang('Login.username') ?></label>
                    </div>
                    <div class="form-floating mb-3">
                        <input class="form-control" id="input-password" name="password" type="password" placeholder="<?= lang('Login.password') ?>" <?php if (ENVIRONMENT === 'testing') {
                            echo 'value="pointofsale"';
                        } ?>>
                        <label for="input-password"><?= lang('Login.password') ?></label>
                    </div>
                <?php elseif ('input_groups' === ($config['login_form'])): ?>
                    <div class="input-group mt-3">
                        <span class="input-group-text" id="input-username">
                            <svg class="bi bi-person-fill" fill="currentColor" viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg">
                                <title><?= lang('Common.icon') . '&nbsp;' . lang('Login.username') ?></title>
                                <path d="M3 14s-1 0-1-1 1-4 6-4 6 3 6 4-1 1-1 1zm5-6a3 3 0 1 0 0-6 3 3 0 0 0 0 6" />
                            </svg>
                        </span>
                        <input class="form-control" name="username" type="text" placeholder="<?= lang('Login.username'); ?>" aria-label="<?= lang('Login.username') ?>" aria-describedby="input-username" <?php if (ENVIRONMENT === 'testing') {
                            echo 'value="admin"';
                        } ?>>
                    </div>
                    <div class="input-group mb-3">
                        <span class="input-group-text" id="input-password">
                            <svg class="bi bi-key-fill" fill="currentColor" viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg">
                                <title><?= lang('Common.icon') . '&nbsp;' . lang('Login.password') ?></title>
                                <path d="M3.5 11.5a3.5 3.5 0 1 1 3.163-5H14L15.5 8 14 9.5l-1-1-1 1-1-1-1 1-1-1-1 1H6.663a3.5 3.5 0 0 1-3.163 2M2.5 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2" />
                            </svg>
                        </span>
                        <input class="form-control" name="password" type="password" placeholder="<?= lang('Login.password') ?>" aria-label="<?= lang('Login.password') ?>" aria-describedby="input-password" <?php if (ENVIRONMENT === 'testing') {
                            echo 'value="pointofsale"';
                        } ?>>
                    </div>
                <?php endif; ?>
                <?php
                if ($gcaptcha_enabled) {
                    echo '<script src="https://www.google.com/recaptcha/api.js"></script>';
                    echo '<div class="g-recaptcha mb-3" style="text-align: center;" data-sitekey="' . $config['gcaptcha_site_key'] . '"></div>';
                }
?>
                <div class="d-grid">
                    <button class="btn btn-lg btn-primary" name="login-button" type="submit"><?= lang('Login.go') ?></button>
                </div>
                <?= form_close() ?>
                <?php endif; ?>
            </section>
        </div>
    </main>

    <footer class="d-flex justify-content-center flex-shrink-0 text-center">
        <div class="footer container-fluid bg-body rounded shadow p-3 mb-md-4 mx-md-3">
            <span class="text-primary">
                <svg height="1.25em" role="img" viewBox="0 0 308.57998 308.57997" xmlns="http://www.w3.org/2000/svg">
                    <title><?= lang('Common.software_title') . '&nbsp;' . lang('Common.logo') ?></title>
                    <circle cx="154.28999" cy="154.28999" r="154.28999" fill="currentColor" />
                    <path fill="#fff" d="M154.88998 145.66999c-.03-1.26-.03-3.29.19-4.29 4.6-11.1 15.57-18.82 28.3-18.82h.41v58.3c0 .12-.03.78-.04.9-.54 16.46-14.01 29.7-30.59 29.7v27.08c21 0 39.17-11.27 49.29-28.07l.07-.11c2.9.45 5.86.75 8.9.75 31.95 0 57.81-26 57.81-57.81 0-30.87-24.37-56.46-55.1-57.81h-30.74c-17.18 0-32.61 7.64-43.22 19.63-10.59-11.92-25.86-19.59-43.02-19.59-31.86 0-57.77 25.91-57.77 57.77 0 31.86 25.91 57.77 57.77 57.77 31.86 0 57.77-25.91 57.77-57.77v-3.68c-.01.01-.02-3.31-.03-3.95zm-57.75 38.33c-16.92 0-30.69-13.77-30.69-30.69s13.77-30.69 30.69-30.69 30.69 13.77 30.69 30.69-13.77 30.69-30.69 30.69zm142.96-19.87c-4.33 11.64-15.57 19.9-28.7 19.9h-.54v-61.47h.54c13.13 0 24.37 8.26 28.7 19.9 1.35 3.25 2.03 6.91 2.03 10.83s-.67 7.59-2.03 10.84z" />
                </svg>
            </span>
            <span><?= lang('Common.software_title') ?></span>
            <?= view('partial/support_line') ?>
        </div>
    </footer>
    <script>
        // Tells the other OSPOS windows of this browser that the login ended, so they leave their pages too.
        try {
            window.localStorage.setItem('ospos_signed_out', String(Date.now()));
        } catch (error) {
            // Storage can be disabled; the other windows then reach this page at their next action.
        }
    </script>
</body>

</html>
