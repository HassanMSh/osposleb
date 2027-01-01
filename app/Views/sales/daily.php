<?php
/**
 * @var array  $config
 * @var string $daily_url
 * @var string $date
 * @var string $employee_name
 */
?>

<?= view('partial/header') ?>

<style>
    .daily-sales-shell {
        color: var(--ospos-text, #333333);
        margin: 0 auto;
        max-width: 760px;
        min-width: 0;
        padding: 0 0 24px;
    }

    .daily-sales-heading {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        justify-content: space-between;
        margin: 14px 0;
    }

    .daily-sales-heading h2 {
        font-size: 22px;
        margin: 0;
        overflow-wrap: anywhere;
    }

    .daily-sales-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }

    .daily-sales-actions .btn {
        min-height: 44px;
    }

    .daily-sales-tiles {
        display: grid;
        gap: 10px;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        margin-bottom: 12px;
    }

    .daily-sales-tile {
        background: var(--ospos-surface-raised, #f5f5f5);
        border: 1px solid var(--ospos-border, #dddddd);
        border-radius: 4px;
        color: var(--ospos-text, #333333);
        min-width: 0;
        padding: 12px;
    }

    .daily-sales-tile > span,
    .daily-sales-tile > strong,
    .daily-sales-tile > small {
        display: block;
        overflow-wrap: anywhere;
    }

    .daily-sales-tile > strong {
        font-size: 1.35em;
        margin-top: 4px;
    }

    .daily-sales-tile > small {
        margin-top: 3px;
    }

    .daily-sales-note {
        font-size: 12px;
        font-weight: normal;
    }

    .daily-sales-search {
        height: 44px;
        margin-bottom: 10px;
        max-width: 100%;
    }

    .daily-sales-search:focus-visible,
    .daily-sales-row:focus-visible,
    .daily-sales-page:focus-visible,
    .daily-sales-copy:focus-visible,
    .daily-sales-receipt-retry:focus-visible {
        outline: 3px solid var(--ospos-focus, #1269b0);
        outline-offset: 2px;
    }

    .daily-sales-list {
        min-width: 0;
    }

    .daily-sales-entry {
        min-width: 0;
    }

    .daily-sales-row {
        align-items: center;
        background: transparent;
        border: 1px solid var(--ospos-border, #dddddd);
        color: var(--ospos-text, #333333);
        display: grid;
        gap: 8px;
        grid-template-columns: minmax(58px, max-content) minmax(0, 1fr) minmax(96px, auto);
        min-height: 60px;
        padding: 8px 10px;
        text-align: start;
        width: 100%;
    }

    .daily-sales-entry + .daily-sales-entry .daily-sales-row {
        border-top: 0;
    }

    .daily-sales-row[aria-expanded="true"] {
        background: var(--ospos-surface-raised, #f5f5f5);
    }

    .daily-sales-row small,
    .daily-sales-row strong {
        display: block;
        overflow-wrap: anywhere;
    }

    .daily-sales-row strong {
        font-size: 15px;
    }

    .daily-sales-row small {
        font-size: 12px;
        margin-top: 2px;
    }

    .daily-sales-money {
        min-width: 0;
        text-align: end;
    }

    .daily-sales-tag {
        border: 1px solid currentColor;
        border-radius: 3px;
        display: inline-block;
        margin-inline-start: 4px;
        padding: 0 5px;
    }

    .daily-sales-receipt {
        border: 1px solid var(--ospos-border, #dddddd);
        border-top: 0;
        padding: 10px;
    }

    .daily-sales-copy {
        min-height: 44px;
        width: 100%;
    }

    .daily-sales-receipt-paper {
        background: #ffffff;
        border: 1px solid #cccccc;
        color: #222222;
        margin-top: 10px;
        overflow-wrap: anywhere;
        padding: 10px;
    }

    .daily-sales-receipt-paper table {
        table-layout: fixed;
        width: 100%;
    }

    .daily-sales-receipt-paper td,
    .daily-sales-receipt-paper th {
        overflow-wrap: anywhere;
    }

    .daily-sales-receipt-paper #receipt_wrapper,
    .daily-sales-receipt-paper #page-wrap {
        background: #ffffff;
        color: #222222;
    }

    .daily-sales-pages {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 5px;
        justify-content: center;
        margin: 12px 0;
    }

    .daily-sales-page {
        min-height: 44px;
        min-width: 44px;
    }

    :dir(rtl) .daily-sales-arrow {
        display: inline-block;
        transform: rotate(180deg);
    }

    .daily-sales-empty {
        margin: 16px 0;
    }

    .daily-sales-error {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .daily-sales-error[hidden] {
        display: none;
    }

    .daily-sales-error .btn {
        min-height: 44px;
    }

    .daily-sales-time {
        white-space: nowrap;
    }

    @media (max-width: 480px) {
        .daily-sales-shell {
            padding: 0 8px 24px;
        }

        .daily-sales-heading h2 {
            font-size: 19px;
        }

        .daily-sales-row {
            gap: 6px;
            grid-template-columns: minmax(44px, max-content) minmax(0, 1fr) minmax(82px, auto);
            padding: 8px 6px;
        }

        .daily-sales-receipt {
            padding: 7px;
        }
    }
</style>

<main id="daily-sales" class="daily-sales-shell" data-list-url="<?= esc($daily_url, 'attr') ?>" data-summary-url="<?= esc(site_url('sales/dailySummary'), 'attr') ?>" data-date="<?= esc($date, 'attr') ?>">
    <header class="daily-sales-heading print_hide">
        <h2><bdi><?= esc(lang('Sales.takings')) ?></bdi> — <bdi dir="auto"><?= esc($employee_name) ?></bdi> — <?= esc(lang('Reports.sales_period_today')) ?> <bdi dir="ltr" id="daily-sales-date"><?= esc($date) ?></bdi></h2>
        <div class="daily-sales-actions">
            <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart" aria-hidden="true"></span> ' . esc(lang('Sales.register')), ['class' => 'btn btn-info', 'id' => 'daily-sales-register']) ?>
            <button type="button" class="btn btn-info" id="daily-sales-summary"><span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?= esc(lang('Sales.daily_sales_day_summary')) ?></button>
        </div>
    </header>

    <section class="daily-sales-tiles" aria-label="<?= esc(lang('Sales.takings')) ?>">
        <div class="daily-sales-tile">
            <span><?= esc(lang('Reports.sold')) ?></span>
            <strong><bdi dir="ltr" id="daily-sales-sold">—</bdi></strong>
            <small><bdi dir="ltr" id="daily-sales-sold-lbp">—</bdi></small>
        </div>
        <div class="daily-sales-tile">
            <span><?= esc(lang('Reports.overview_drawer_cash')) ?></span>
            <strong><bdi dir="ltr" id="daily-sales-drawer">—</bdi></strong>
            <small class="daily-sales-note" id="daily-sales-drawer-note" hidden></small>
        </div>
    </section>

    <section class="print_hide" aria-label="<?= esc(lang('Sales.takings')) ?>">
        <label class="sr-only" for="daily-sales-search"><?= esc(lang('Sales.daily_sales_search')) ?></label>
        <input type="search" class="form-control daily-sales-search" id="daily-sales-search" placeholder="<?= esc(lang('Sales.daily_sales_search'), 'attr') ?>">
        <p id="daily-sales-status" role="status" aria-live="polite"><?= esc(lang('Sales.daily_sales_loading')) ?></p>
        <div id="daily-sales-error" class="alert alert-danger daily-sales-error" role="alert" hidden>
            <span><?= esc(lang('Sales.daily_sales_load_error')) ?></span>
            <button type="button" class="btn btn-default" id="daily-sales-retry"><?= esc(lang('Sales.daily_sales_retry')) ?></button>
        </div>
        <div id="daily-sales-list" class="daily-sales-list"></div>
    </section>
</main>

<script>
    (function() {
        var root = document.getElementById('daily-sales');
        var search = document.getElementById('daily-sales-search');
        var list = document.getElementById('daily-sales-list');
        var status = document.getElementById('daily-sales-status');
        var error = document.getElementById('daily-sales-error');
        var titleDate = document.getElementById('daily-sales-date');
        var listRequest = 0;
        var receiptRequest = 0;
        var currentPage = 1;
        // Stays true until totals arrive, so a search during a slow first load asks for them again.
        var figuresNeeded = true;
        var shownDate = root.dataset.date;
        var debounce = null;
        var printWindow = null;

        function setFigures(figures) {
            if (!figures) {
                return;
            }

            document.getElementById('daily-sales-sold').textContent = figures.sold;
            document.getElementById('daily-sales-sold-lbp').textContent = figures.sold_lbp;
            document.getElementById('daily-sales-drawer').textContent = figures.drawer;
            var note = document.getElementById('daily-sales-drawer-note');
            note.replaceChildren();
            (figures.drawer_note || []).forEach(function(part) {
                var amount = document.createElement('bdi');
                amount.dir = 'ltr';
                amount.textContent = part.amount;
                note.append(part.sign ? ' ' + part.sign + ' ' : '', amount, ' ' + part.label);
            });
            note.hidden = !figures.drawer_note;
        }

        function printCopy(url) {
            if (printWindow && !printWindow.closed) {
                printWindow.focus();
                return;
            }

            printWindow = window.open(url, '_blank');
        }

        async function loadList(page, withFigures) {
            var request = ++listRequest;
            receiptRequest++;
            currentPage = page;
            status.textContent = <?= json_encode(lang('Sales.daily_sales_loading')) ?>;
            error.hidden = true;
            var url = new URL(root.dataset.listUrl, window.location.href);
            url.searchParams.set('search', search.value.trim());
            url.searchParams.set('page', String(page));
            figuresNeeded = figuresNeeded || withFigures;
            if (figuresNeeded) {
                url.searchParams.set('figures', '1');
            }

            try {
                var response = await fetch(url.toString(), {headers: {'Accept': 'application/json'}});
                if (!response.ok) {
                    throw new Error('Daily Sales request failed');
                }
                var data = await response.json();
                if (request !== listRequest) {
                    return;
                }

                list.innerHTML = data.html;
                currentPage = data.page;
                titleDate.textContent = data.date;
                var dateChanged = data.date !== shownDate;
                shownDate = data.date;
                if (data.figures) {
                    figuresNeeded = false;
                    setFigures(data.figures);
                }
                status.textContent = '';
                if (dateChanged && !data.figures) {
                    loadList(currentPage, true);
                }
            } catch (failure) {
                if (request === listRequest) {
                    status.textContent = '';
                    error.hidden = false;
                }
            }
        }

        document.getElementById('daily-sales-summary').addEventListener('click', function() {
            printCopy(root.dataset.summaryUrl);
        });
        document.getElementById('daily-sales-retry').addEventListener('click', function() {
            loadList(currentPage, true);
        });
        search.addEventListener('input', function() {
            window.clearTimeout(debounce);
            debounce = window.setTimeout(function() {
                loadList(1, false);
            }, 250);
        });
        list.addEventListener('click', async function(event) {
            var copy = event.target.closest('.daily-sales-copy');
            if (copy) {
                printCopy(copy.dataset.printUrl);
                return;
            }

            var pageButton = event.target.closest('.daily-sales-page');
            if (pageButton) {
                loadList(Number(pageButton.dataset.page), false);
                return;
            }

            var row = event.target.closest('.daily-sales-row');
            if (!row) {
                return;
            }
            if (row.getAttribute('aria-expanded') === 'true') {
                row.setAttribute('aria-expanded', 'false');
                row.nextElementSibling.remove();
                receiptRequest++;
                return;
            }

            list.querySelectorAll('.daily-sales-row[aria-expanded="true"]').forEach(function(openRow) {
                openRow.setAttribute('aria-expanded', 'false');
                if (openRow.nextElementSibling) {
                    openRow.nextElementSibling.remove();
                }
            });
            row.setAttribute('aria-expanded', 'true');
            var slot = document.createElement('div');
            slot.className = 'daily-sales-receipt';
            slot.id = row.getAttribute('aria-controls');
            slot.setAttribute('role', 'region');
            slot.setAttribute('aria-live', 'polite');
            slot.textContent = <?= json_encode(lang('Sales.daily_sales_loading')) ?>;
            row.after(slot);
            var currentReceiptRequest = ++receiptRequest;
            var currentListRequest = listRequest;

            try {
                var response = await fetch(row.dataset.receiptUrl, {headers: {'Accept': 'text/html'}});
                if (!response.ok) {
                    throw new Error('Daily receipt request failed');
                }
                var receipt = await response.text();
                if (currentReceiptRequest !== receiptRequest || currentListRequest !== listRequest || !row.isConnected || row.getAttribute('aria-expanded') !== 'true') {
                    return;
                }
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-info daily-sales-copy';
                button.dataset.printUrl = row.dataset.printUrl;
                var icon = document.createElement('span');
                icon.className = 'glyphicon glyphicon-print';
                icon.setAttribute('aria-hidden', 'true');
                button.append(icon, ' ' + <?= json_encode(lang('Sales.daily_sales_print_copy')) ?>);
                var paper = document.createElement('div');
                paper.className = 'daily-sales-receipt-paper';
                paper.innerHTML = receipt;
                slot.replaceChildren(button, paper);
            } catch (failure) {
                if (currentReceiptRequest === receiptRequest && currentListRequest === listRequest && row.isConnected) {
                    var message = document.createElement('span');
                    message.textContent = <?= json_encode(lang('Sales.daily_sales_load_error')) ?>;
                    var retry = document.createElement('button');
                    retry.type = 'button';
                    retry.className = 'btn btn-default daily-sales-receipt-retry';
                    retry.textContent = <?= json_encode(lang('Sales.daily_sales_retry')) ?>;
                    retry.addEventListener('click', function() {
                        // After midnight the sale is no longer one of today, so the whole list is loaded again.
                        loadList(currentPage, true);
                    });
                    slot.replaceChildren(message, retry);
                }
            }
        });

        loadList(1, true);
    }());
</script>

<?= view('partial/footer') ?>
