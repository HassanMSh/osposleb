<!doctype html>
<html lang="<?= esc(current_language_code(), 'attr') ?>">
<head>
    <meta charset="utf-8">
    <title><?= esc(lang('Items.barcode_error_title')) ?></title>
</head>
<body>
    <main role="alert">
        <h1><?= esc(isset($message) ? lang('Items.generate_barcodes') : lang('Items.barcode_error_title')) ?></h1>
        <p><?= esc($message ?? lang('Items.barcode_copies_invalid')) ?></p>
    </main>
</body>
</html>
