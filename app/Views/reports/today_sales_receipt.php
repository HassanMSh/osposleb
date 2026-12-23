<?php
/**
 * @var array  $config
 * @var array  $receipt_data
 * @var string $printed_by
 * @var string $printed_at
 * @var bool   $include_receiving_lines
 */
?>

<?= view('partial/header') ?>

<style media="print">
    @page {
        margin: 0;
    }

    #receipt_wrapper {
        padding: 3mm;
        box-sizing: border-box;
    }
</style>

<style>
    #receipt_items .reports-overview-account-row td {
        font-size: 90%;
        padding-bottom: 1px;
        padding-top: 1px;
    }

    #receipt_items .reports-overview-account-name-cell {
        overflow-wrap: anywhere;
        white-space: normal;
    }

    #receipt_items .reports-overview-account-value-cell {
        white-space: nowrap;
    }
</style>

<?= view('partial/print_receipt', ['print_after_sale' => false, 'selected_printer' => 'receipt_printer']) ?>

<?php
/** Renders one sales summary row with its store amount and saved pound amount, or the unavailable note. */
$renderTotalRow = static function (string $label, array $amount): void { ?>
    <tr>
        <td><?= $label ?></td>
        <td class="total-value">
            <span dir="ltr"><?= esc(to_currency($amount['total'])) ?></span><br>
            <span dir="ltr"><?= $amount['lbp_total'] === null ? esc(lang('Reports.overview_lbp_unavailable')) : esc(format_lbp($amount['lbp_total'])) ?></span>
        </td>
    </tr>
<?php };

/** Renders one payment or drawer row with its store currency amount only. */
$renderDollarRow = static function (string $label, float|int $amount): void { ?>
    <tr>
        <td><bdi dir="auto"><?= esc($label) ?></bdi></td>
        <td class="total-value"><span dir="ltr"><?= esc(to_currency($amount)) ?></span></td>
    </tr>
<?php };
?>

<div class="print_hide" style="text-align: right;">
    <a href="javascript:printdoc();" class="btn btn-info btn-sm" id="show_print_button"><span class="glyphicon glyphicon-print">&nbsp;</span><?= lang('Common.print') ?></a>
    <?= anchor('reports', '<span class="glyphicon glyphicon-chevron-left">&nbsp;</span>' . lang('Reports.overview_back_to_reports'), ['class' => 'btn btn-info btn-sm']) ?>
</div>

<div id="receipt_wrapper" style="font-size: <?= esc($config['receipt_font_size']) ?>px;">
    <div id="receipt_header">
        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= esc($config['company']) ?></div>
        <?php } ?>
        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="sale_receipt"><?= lang('Reports.overview_today_sales_title') ?></div>
        <div id="sale_time"><?= esc($printed_at) ?></div>
    </div>

    <div id="receipt_general_info">
        <div><?= lang('Reports.overview_printed_by') ?>: <?= esc($printed_by) ?></div>
        <div><?= lang('Reports.overview_sales_count') ?>: <?= esc((string) $receipt_data['sales_count']) ?></div>
        <div><?= lang('Reports.overview_returns_count') ?>: <?= esc((string) $receipt_data['returns_count']) ?></div>
    </div>

    <table id="receipt_items">
        <tbody>
            <?php $renderTotalRow(lang('Reports.overview_total_sales'), $receipt_data['sales_total']); ?>
            <?php foreach ($receipt_data['payments'] as $payment_type => $payment) { ?>
                <?php $renderDollarRow(localize_payment_type((string) $payment_type), $payment['total']); ?>
            <?php } ?>
            <?php if ($include_receiving_lines) { ?>
                <?php $renderDollarRow(lang('Reports.overview_cash_paid_receivings'), $receipt_data['cash_receivings']['total']); ?>
                <?php $renderDollarRow(lang('Reports.overview_cash_paid_expenses'), $receipt_data['cash_expenses']['total']); ?>
                <?php $renderDollarRow(lang('Reports.overview_drawer_cash'), $receipt_data['drawer_cash']['total']); ?>
                <?php if (! empty($receipt_data['cash_accounts'])) { ?>
                <tr class="reports-overview-account-row">
                    <td colspan="2"><strong><?= esc(lang('Reports.overview_cash_per_account')) ?></strong></td>
                </tr>
                <?php } ?>
                <?php foreach ($receipt_data['cash_accounts'] ?? [] as $account) { ?>
                    <tr class="reports-overview-account-row">
                        <td class="reports-overview-account-name-cell"><bdi dir="auto"><?= esc($account['name']) ?><?= ! empty($account['username']) ? ' (' . esc($account['username']) . ')' : '' ?></bdi></td>
                        <td class="total-value reports-overview-account-value-cell"><span dir="ltr"><?= esc($account['total']) ?></span></td>
                    </tr>
                <?php } ?>
            <?php } ?>
        </tbody>
    </table>
</div>

<script>
    $(window).on('load', function() {
        printdocThenReturn(<?= json_encode(site_url('reports')) ?>, <?= (int) $config['print_delay_autoreturn'] * 1000 ?>);
    });
</script>

<?= view('partial/footer') ?>
