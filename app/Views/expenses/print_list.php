<?php
/**
 * @var array  $config
 * @var array  $rows
 * @var array  $payment_totals
 * @var string $expense_total
 * @var array  $date_range
 * @var string $printed_at
 * @var string $printed_by
 */
?>

<?= view('partial/header') ?>
<?= view('partial/receipt_slip_styles') ?>
<?= view('partial/print_receipt', ['print_after_sale' => false, 'selected_printer' => 'receipt_printer']) ?>

<div id="print_controls" class="print_hide" hidden style="text-align: right;">
    <a href="javascript:printSlipThenClose();" class="btn btn-info btn-sm"><span class="glyphicon glyphicon-print">&nbsp;</span><?= esc(lang('Common.print')) ?></a>
</div>

<div id="receipt_wrapper" style="font-size: <?= esc($config['receipt_font_size']) ?>px;">
    <div id="receipt_header">
        <div id="company_name"><?= esc($config['company']) ?></div>
        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="sale_receipt"><?= esc(lang('Module.expenses')) ?></div>
        <div id="sale_time"><span dir="ltr"><?= esc($printed_at) ?></span></div>
    </div>

    <div id="receipt_general_info">
        <div><?= esc(lang('Sales.date_range')) ?>: <span dir="ltr"><?= esc($date_range['start']) ?> – <?= esc($date_range['end']) ?></span></div>
        <div><?= esc(lang('Reports.overview_printed_by')) ?>: <?= esc($printed_by) ?></div>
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
                <th><?= esc(lang('Expenses.date')) ?></th>
                <th><?= esc(lang('Expenses.payment')) ?></th>
                <th class="total-value"><?= esc(lang('Expenses.amount')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if ($rows === []) { ?>
                <tr><td colspan="4"><?= esc(lang('Expenses.no_expenses_to_display')) ?></td></tr>
            <?php } ?>
            <?php foreach ($rows as $expense) { ?>
                <?php $expenseTimestamp = strtotime($expense->date); ?>
                <?php $category         = trim((string) ($expense->category_name ?? '')); ?>
                <?php $description      = trim((string) ($expense->description ?? '')); ?>
                <?php $expenseName      = $category !== '' && $description !== '' ? $category . ': ' . $description : ($category !== '' ? $category : $description); ?>
                <tr>
                    <td class="receipt-slip-id"><span dir="ltr"><?= esc((string) $expense->expense_id) ?></span></td>
                    <td><span dir="ltr"><?= esc(date($config['dateformat'], $expenseTimestamp)) ?></span></td>
                    <td><bdi dir="auto"><?= esc(localize_payment_type((string) ($expense->payment_type ?: 'Cash'), FIXED_EXPENSE_PAYMENT_TYPES)) ?></bdi></td>
                    <td class="total-value receipt-slip-amount"><span dir="ltr"><?= esc(to_currency($expense->amount)) ?></span></td>
                </tr>
                <?php if ($expenseName !== '') { ?>
                    <tr>
                        <td></td>
                        <td colspan="3"><bdi dir="auto"><?= esc($expenseName) ?></bdi></td>
                    </tr>
                <?php } ?>
            <?php } ?>
            <?php foreach ($payment_totals as $paymentType => $amount) { ?>
                <tr>
                    <td colspan="2"><bdi dir="auto"><?= esc(localize_payment_type((string) $paymentType, FIXED_EXPENSE_PAYMENT_TYPES)) ?></bdi></td>
                    <td colspan="2" class="total-value receipt-slip-amount"><span dir="ltr"><?= esc(to_currency($amount)) ?></span></td>
                </tr>
            <?php } ?>
            <tr class="receipt-slip-total">
                <td colspan="2"><?= esc(lang('Sales.total')) ?></td>
                <td colspan="2" class="total-value receipt-slip-amount"><span dir="ltr"><?= esc(to_currency($expense_total)) ?></span></td>
            </tr>
        </tbody>
    </table>
</div>

<?= view('partial/print_slip_then_close') ?>

<?= view('partial/footer') ?>
