<?php
/**
 * @var array $config
 * @var array $receipts
 */
?>

<?= view('partial/header') ?>
<?= view('partial/receipt_slip_styles') ?>
<?= view('partial/print_receipt', ['print_after_sale' => false, 'selected_printer' => 'receipt_printer']) ?>

<div id="print_controls" class="print_hide" hidden style="text-align: right;">
    <a id="show_print_button" href="javascript:printSlipThenClose();" class="btn btn-info btn-sm"><span class="glyphicon glyphicon-print">&nbsp;</span><?= esc(lang('Common.print')) ?></a>
</div>

<?php foreach ($receipts as $receipt) { ?>
    <section class="receipt-batch-page"><?= $receipt ?></section>
<?php } ?>

<?= view('partial/print_slip_then_close') ?>
<script>
    $(window).on('load', function() {
        if (!(window.posApp && typeof window.posApp.print === 'function')) {
            window.addEventListener('afterprint', function() {
                window.close();
            }, {once: true});
            window.print();
        }
    });
</script>

<?= view('partial/footer') ?>
