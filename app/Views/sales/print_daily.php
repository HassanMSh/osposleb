<?php
/**
 * @var array  $config
 * @var array  $rows
 * @var array  $print_data
 * @var array  $date_range
 * @var bool   $show_sale_date
 * @var string $printed_at
 * @var string $printed_by
 */
?>

<?= view('partial/header') ?>
<?= view('partial/receipt_slip_styles') ?>
<?= view('partial/print_receipt', ['print_after_sale' => false, 'selected_printer' => 'receipt_printer']) ?>

<div id="print_controls" class="print_hide" hidden style="text-align: right;">
    <a id="show_print_button" href="javascript:printSlipThenClose();" class="btn btn-info btn-sm"><span class="glyphicon glyphicon-print">&nbsp;</span><?= esc(lang('Common.print')) ?></a>
</div>

<div id="receipt_wrapper" style="font-size: <?= esc($config['receipt_font_size']) ?>px;">
    <div id="receipt_header">
        <div id="company_name"><?= esc($config['company']) ?></div>
        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="sale_receipt"><?= esc(lang('Sales.takings')) ?></div>
        <div id="sale_time"><span dir="ltr"><?= esc($printed_at) ?></span></div>
    </div>

    <div id="receipt_general_info">
        <div><?= esc(lang('Sales.date_range')) ?>: <span dir="ltr"><?= esc($date_range['start']) ?> – <?= esc($date_range['end']) ?></span></div>
        <div><?= esc(lang('Reports.overview_printed_by')) ?>: <?= esc($printed_by) ?></div>
        <div><?= esc(lang('Reports.overview_sales_count')) ?>: <span dir="ltr"><?= esc((string) $print_data['sales_count']) ?></span></div>
        <div><?= esc(lang('Reports.overview_returns_count')) ?>: <span dir="ltr"><?= esc((string) $print_data['returns_count']) ?></span></div>
    </div>

    <table id="receipt_items" class="receipt-slip">
        <colgroup>
            <col style="width: 15%;">
            <col style="width: 27%;">
            <col style="width: 26%;">
            <col style="width: 32%;">
        </colgroup>
        <thead>
            <tr>
                <th><?= esc(lang('Common.id')) ?></th>
                <th><?= esc(lang('Sales.sale_time')) ?></th>
                <th><?= esc(lang('Sales.payment')) ?></th>
                <th class="total-value"><?= esc(lang('Sales.total')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if ($rows === []) { ?>
                <tr><td colspan="4"><?= esc(lang('Sales.no_sales_to_display')) ?></td></tr>
            <?php } ?>
            <?php foreach ($rows as $sale) { ?>
                <?php $saleTimestamp = strtotime($sale->sale_time); ?>
                <tr>
                    <td class="receipt-slip-id"><span dir="ltr"><?= esc((string) $sale->sale_id) ?></span></td>
                    <td>
                        <?php if ($show_sale_date) { ?><span dir="ltr"><?= esc(date($config['dateformat'], $saleTimestamp)) ?></span><br><?php } ?>
                        <span dir="ltr"><?= esc(date($config['timeformat'], $saleTimestamp)) ?></span>
                    </td>
                    <td>
                        <?php foreach ($print_data['payments_by_sale'][(int) $sale->sale_id] ?? [] as $index => $payment) { ?>
                            <?php if ($index > 0) { ?>, <?php } ?>
                            <bdi dir="auto"><?= esc($payment['type']) ?></bdi><?php if (count($print_data['payments_by_sale'][(int) $sale->sale_id]) > 1) { ?> <span dir="ltr"><?= esc(to_currency($payment['amount'])) ?></span><?php } ?>
                        <?php } ?>
                    </td>
                    <td class="total-value receipt-slip-amount"><span dir="ltr"><?= esc(to_currency($sale->total)) ?></span></td>
                </tr>
            <?php } ?>
            <?php foreach ($print_data['payments'] as $payment) { ?>
                <tr>
                    <td colspan="2"><bdi dir="auto"><?= esc($payment['payment_type']) ?></bdi></td>
                    <td colspan="2" class="total-value receipt-slip-amount"><span dir="ltr"><?= esc(to_currency($payment['payment_amount'])) ?></span></td>
                </tr>
            <?php } ?>
            <tr class="receipt-slip-total">
                <td colspan="2"><?= esc(lang('Reports.overview_total_sales')) ?></td>
                <td colspan="2" class="total-value receipt-slip-amount">
                    <span dir="ltr"><?= esc(to_currency($print_data['sales_total'])) ?></span><br>
                    <span dir="ltr"><?= $print_data['lbp_total'] === null ? esc(lang('Reports.overview_lbp_unavailable')) : esc(format_lbp($print_data['lbp_total'])) ?></span>
                </td>
            </tr>
        </tbody>
    </table>
</div>

<?= view('partial/print_slip_then_close') ?>

<?= view('partial/footer') ?>
