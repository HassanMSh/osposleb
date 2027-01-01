<?php
/**
 * @var list<array{sale_id: int, sale_time: string, total: float, lbp_total: int|null, payment_type: string, return_of: list<int>}> $sales
 * @var int                                                                                                                         $page
 * @var int                                                                                                                         $pages
 * @var int                                                                                                                         $total
 * @var string                                                                                                                      $time_format
 */
$pageNumbers = [];
if ($pages > 1) {
    for ($number = 1; $number <= $pages; $number++) {
        if ($number === 1 || $number === $pages || abs($number - $page) <= 2) {
            $pageNumbers[] = $number;
        }
    }
}
?>

<?php if ($sales === []) { ?>
    <p class="daily-sales-empty"><?= esc(lang('Sales.daily_sales_no_match')) ?></p>
<?php } else { ?>
    <?php foreach ($sales as $sale) { ?>
        <article class="daily-sales-entry">
            <button type="button" class="daily-sales-row" aria-expanded="false" aria-controls="daily-sales-receipt-<?= esc((string) $sale['sale_id'], 'attr') ?>" data-receipt-url="<?= esc(site_url('sales/dailyReceipt/' . $sale['sale_id']), 'attr') ?>" data-print-url="<?= esc(site_url('sales/dailyPrint/' . $sale['sale_id']), 'attr') ?>">
                <strong class="daily-sales-time"><bdi dir="ltr"><?= esc(date($time_format, strtotime($sale['sale_time']))) ?></bdi></strong>
                <span>
                    <strong><?= esc(lang('Sales.daily_sales_receipt_number')) ?> <bdi dir="ltr"><?= esc((string) $sale['sale_id']) ?></bdi></strong>
                    <small><?= esc($sale['payment_type']) ?><?php foreach ($sale['return_of'] as $receiptId) { ?> <span class="daily-sales-tag"><?= esc(lang('Sales.daily_sales_return_from_receipt')) ?> <bdi dir="ltr"><?= esc((string) $receiptId) ?></bdi></span><?php } ?></small>
                </span>
                <span class="daily-sales-money">
                    <strong><bdi dir="ltr"><?= esc(to_currency($sale['total'])) ?></bdi></strong>
                    <?php if ($sale['lbp_total'] !== null) { ?>
                        <small><bdi dir="ltr"><?= esc(format_lbp($sale['lbp_total'])) ?></bdi></small>
                    <?php } ?>
                </span>
            </button>
        </article>
    <?php } ?>

    <?php if ($pages > 1) { ?>
        <nav class="daily-sales-pages" aria-label="<?= esc(lang('Sales.daily_sales_pages')) ?>">
            <button type="button" class="btn btn-default daily-sales-page" data-page="<?= esc((string) max(1, $page - 1), 'attr') ?>" aria-label="<?= esc(lang('Sales.daily_sales_previous'), 'attr') ?>" <?= $page <= 1 ? 'disabled' : '' ?>><span class="daily-sales-arrow" aria-hidden="true">‹</span></button>
            <?php $previous = 0;

        foreach ($pageNumbers as $number) { ?>
                <?php if ($previous !== 0 && $number > $previous + 1) { ?>
                    <span aria-hidden="true">…</span>
                <?php } ?>
                <button type="button" class="btn <?= $number === $page ? 'btn-primary' : 'btn-default' ?> daily-sales-page" data-page="<?= esc((string) $number, 'attr') ?>" <?= $number === $page ? 'aria-current="page"' : '' ?>><?= esc((string) $number) ?></button>
                <?php $previous = $number; ?>
            <?php } ?>
            <button type="button" class="btn btn-default daily-sales-page" data-page="<?= esc((string) min($pages, $page + 1), 'attr') ?>" aria-label="<?= esc(lang('Sales.daily_sales_next'), 'attr') ?>" <?= $page >= $pages ? 'disabled' : '' ?>><span class="daily-sales-arrow" aria-hidden="true">›</span></button>
        </nav>
    <?php } ?>
<?php } ?>
