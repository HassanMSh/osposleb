<?php
/**
 * @var array                                                                        $config
 * @var array                                                                        $period_data
 * @var array                                                                        $date_range
 * @var string                                                                       $printed_by
 * @var string                                                                       $printed_at
 * @var bool                                                                         $include_receiving_lines
 * @var bool                                                                         $include_period_totals
 * @var string                                                                       $period_user_name
 * @var bool                                                                         $receiving_cost_includes_vat
 * @var array{cash_in: float, receivings: float, expenses: float, total: float}|null $employee_drawer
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
        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= esc($config['company']) ?></div>
        <?php } ?>
        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="sale_receipt"><?= esc(lang('Reports.sales_period_slip_title')) ?></div>
    </div>

    <div id="receipt_general_info">
        <div><?= esc(lang('Reports.date_range')) ?>: <span dir="ltr"><?= esc($date_range['start']) ?> – <?= esc($date_range['end']) ?></span></div>
        <?php if (! empty($period_user_name)) { ?>
            <div><?= esc(lang('Reports.user')) ?>: <bdi dir="auto"><?= esc($period_user_name) ?></bdi></div>
        <?php } ?>
        <div><?= esc(lang('Reports.overview_printed_by')) ?>: <bdi dir="auto"><?= esc($printed_by) ?></bdi></div>
        <div><?= esc(lang('Reports.printed_at')) ?>: <span dir="ltr"><?= esc($printed_at) ?></span></div>
        <div><?= esc(lang('Reports.overview_sales_count')) ?>: <span dir="ltr"><?= esc((string) $period_data['sales_count']) ?></span></div>
        <div><?= esc(lang('Reports.overview_returns_count')) ?>: <span dir="ltr"><?= esc((string) $period_data['returns_count']) ?></span></div>
    </div>

    <table id="receipt_items" class="receipt-slip">
        <tbody>
            <?php if ($include_receiving_lines) { ?>
                <tr class="reports-overview-section-row">
                    <td colspan="2"><strong><?= esc(lang('Reports.item_profit')) ?></strong></td>
                </tr>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.sales_before_vat')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['sales_before_tax'])) ?></span></td>
                </tr>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.sales_with_vat')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['sales_with_tax'])) ?></span></td>
                </tr>
                <?php if ($receiving_cost_includes_vat) { ?>
                    <tr>
                        <td><bdi dir="auto"><?= esc(lang('Reports.cost_before_vat')) ?></bdi></td>
                        <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['cost'])) ?></span></td>
                    </tr>
                    <tr>
                        <td><bdi dir="auto"><?= esc(lang('Reports.cost_with_vat')) ?></bdi></td>
                        <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['cost_with_tax'])) ?></span></td>
                    </tr>
                <?php } else { ?>
                    <tr>
                        <td><bdi dir="auto"><?= esc(lang('Reports.cost_of_items_sold')) ?></bdi></td>
                        <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['cost'])) ?></span></td>
                    </tr>
                <?php } ?>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.profit_before_vat')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['profit_before_tax'])) ?></span></td>
                </tr>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.profit_with_vat')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['item_profit']['profit_with_tax'])) ?></span></td>
                </tr>
                <tr class="reports-overview-section-row">
                    <td colspan="2"><strong><?= esc(lang('Reports.sales_period_totals')) ?></strong></td>
                </tr>
            <?php } ?>
            <tr>
                <td><bdi dir="auto"><?= esc(lang('Reports.sold')) ?></bdi></td>
                <td class="total-value">
                    <span dir="ltr"><?= esc(to_currency($period_data['sales_total']['total'])) ?></span><br>
                    <span dir="ltr"><?= $period_data['sales_total']['lbp_total'] === null ? esc(lang('Reports.overview_lbp_unavailable')) : esc(format_lbp($period_data['sales_total']['lbp_total'])) ?></span>
                </td>
            </tr>
            <?php if ($include_receiving_lines && ! empty($include_period_totals)) { ?>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.bought')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['bought_total'])) ?></span></td>
                </tr>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.expenses')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['expenses_total'])) ?></span></td>
                </tr>
                <tr class="receipt-slip-total">
                    <td><bdi dir="auto"><?= esc(lang('Reports.net')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['net_total'])) ?></span></td>
                </tr>
            <?php } ?>
            <tr class="reports-overview-section-row">
                <td colspan="2"><strong><?= esc(lang('Reports.payment_types')) ?></strong></td>
            </tr>
            <?php foreach ($period_data['payments'] as $payment_type => $payment) { ?>
                <tr>
                    <td><bdi dir="auto"><?= esc(localize_payment_type((string) $payment_type)) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($payment['total'])) ?></span></td>
                </tr>
            <?php } ?>
            <?php if (! empty($employee_drawer)) { ?>
                <tr class="reports-overview-section-row">
                    <td colspan="2"><strong><?= esc(lang('Reports.overview_drawer_cash')) ?></strong></td>
                </tr>
                <tr>
                    <td><bdi dir="auto"><?= esc(lang('Reports.overview_cash_in')) ?></bdi></td>
                    <td class="total-value"><bdi dir="ltr"><?= esc(to_currency($employee_drawer['cash_in'])) ?></bdi></td>
                </tr>
                <?php if ((float) $employee_drawer['receivings'] !== 0.0) { ?>
                    <tr>
                        <td><bdi dir="auto"><?= esc(lang('Reports.overview_cash_paid_receivings')) ?></bdi></td>
                        <td class="total-value"><bdi dir="ltr"><?= esc(to_currency($employee_drawer['receivings'])) ?></bdi></td>
                    </tr>
                <?php } ?>
                <?php if ((float) $employee_drawer['expenses'] !== 0.0) { ?>
                    <tr>
                        <td><bdi dir="auto"><?= esc(lang('Reports.overview_cash_paid_expenses')) ?></bdi></td>
                        <td class="total-value"><bdi dir="ltr"><?= esc(to_currency($employee_drawer['expenses'])) ?></bdi></td>
                    </tr>
                <?php } ?>
                <tr class="receipt-slip-total">
                    <td><bdi dir="auto"><?= esc(lang('Reports.overview_drawer_cash')) ?></bdi></td>
                    <td class="total-value"><bdi dir="ltr"><?= esc(to_currency($employee_drawer['total'])) ?></bdi></td>
                </tr>
            <?php } ?>
            <?php if ($include_receiving_lines) { ?>
                <tr class="reports-overview-section-row">
                    <td colspan="2"><strong><?= esc(lang('Reports.drawer_cash_by_user')) ?></strong></td>
                </tr>
                <?php foreach ($period_data['cash_accounts'] as $account) { ?>
                    <tr>
                        <td><bdi dir="auto"><?= esc($account['name']) ?><?= ! empty($account['username']) ? ' (' . esc($account['username']) . ')' : '' ?></bdi></td>
                        <td class="total-value"><span dir="ltr"><?= esc($account['total']) ?></span></td>
                    </tr>
                <?php } ?>
                <tr class="receipt-slip-total">
                    <td><bdi dir="auto"><?= esc(lang('Reports.overview_drawer_cash')) ?></bdi></td>
                    <td class="total-value"><span dir="ltr"><?= esc(to_currency($period_data['drawer_cash']['total'])) ?></span></td>
                </tr>
            <?php } ?>
        </tbody>
    </table>
</div>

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
