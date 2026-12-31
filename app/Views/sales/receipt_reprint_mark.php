<?php
/**
 * Marks a receipt or invoice of a saved sale as a copy, in English and Arabic (#390).
 * The first print, right after the sale, has no reprint time and shows nothing.
 * The mark inherits the slip's dark text on white, so it prints the same in every theme.
 *
 * @var string|null $reprint_time  When the copy was printed.
 * @var string|null $language_code Language of the slip, when it differs from the employee's (kitchen ticket).
 */
?>
<?php if (! empty($reprint_time)) { ?>
    <div class="receipt-copy-mark" style="margin: 4px 0; padding: 2px 4px; border: 2px solid currentColor; font-weight: bold; text-align: center;">
        <div class="receipt-copy-word" style="font-size: 160%;"><bdi dir="ltr" style="letter-spacing: 0.1em;">COPY</bdi> / <bdi dir="rtl" lang="ar">نسخة</bdi></div>
        <div class="receipt-copy-time"><?= esc(lang('Sales.reprinted_at', [], $language_code ?? null)) ?>: <bdi dir="ltr"><?= esc($reprint_time) ?></bdi></div>
    </div>
<?php } ?>
