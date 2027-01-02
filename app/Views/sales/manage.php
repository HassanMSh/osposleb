<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array  $config
 * @var string $period_start
 * @var string $period_end
 * @var string $period_title
 * @var bool   $can_view_receivings
 * @var bool   $receiving_cost_includes_vat
 */
?>

<?= view('partial/header') ?>

<script>
    $(document).ready(function() {
        var activeRequest = null;
        var requestRunning = false;
        var wanted = {
            period: 'today',
            start: <?= json_encode($period_start) ?>,
            end: <?= json_encode($period_end) ?>,
            user: 'all'
        };
        var shown = {start: wanted.start, end: wanted.end, user: wanted.user};
        var kept = null;
        var currentPreviewId = null;
        var previewRequest = 0;
        var printWindow = null;

        <?= view('partial/daterangepicker') ?>

        start_date = shown.start;
        end_date = shown.end;

        function signatureFor(search) {
            return JSON.stringify([wanted.period, wanted.start, wanted.end, wanted.user, search || '']);
        }

        function setPeriodButton(period) {
            $('.sales-period-button').each(function() {
                var active = $(this).data('period') === period;
                $(this)
                    .toggleClass('active', active)
                    .toggleClass('btn-primary', active)
                    .toggleClass('btn-default', !active)
                    .attr('aria-pressed', active ? 'true' : 'false');
            });
        }

        function updateDatePicker(start, end) {
            var picker = $('#daterangepicker').data('daterangepicker');
            if (!picker) {
                return;
            }

            var dateFormat = start.length > 10 ? 'YYYY-MM-DD HH:mm:ss' : 'YYYY-MM-DD';
            picker.setStartDate(moment(start, dateFormat));
            picker.setEndDate(moment(end, dateFormat));
        }

        function renderDrawer(drawer) {
            var body = $('#sales-period-drawer-body').empty();
            (drawer.accounts || []).forEach(function(account) {
                var displayName = account.name;
                if (account.username) {
                    displayName += ' (' + account.username + ')';
                }

                var row = $('<tr>');
                row.append($('<td>').append($('<bdi>').attr('dir', 'auto').text(displayName)));
                row.append($('<td>').append($('<bdi>').attr('dir', 'ltr').text(account.cash_in)));
                row.append($('<td>').append($('<bdi>').attr('dir', 'ltr').text(account.receivings)));
                row.append($('<td>').append($('<bdi>').attr('dir', 'ltr').text(account.expenses)));
                row.append($('<td>').append($('<bdi>').attr('dir', 'ltr').text(account.total)));
                body.append(row);
            });

            $('#sales-period-drawer-cash-in').text(drawer.cash_in);
            $('#sales-period-drawer-receivings').text(drawer.receivings);
            $('#sales-period-drawer-expenses').text(drawer.expenses);
            $('#sales-period-drawer-total').text(drawer.total);
        }

        /**
         * Updates report figures and hides all-user-only totals for one selected employee.
         */
        function renderPeriodFigures(data) {
            $('#show-sales-title').empty().append($('<bdi>').attr('dir', 'auto').text(data.title));
            $('#sales-period-sold').text(data.sold.store);
            $('#sales-period-sold-lbp').text(data.sold.lbp);
            $('.sales-all-users-only').prop('hidden', data.employee_id !== null);
            <?php if ($can_view_receivings) { ?>
                $('#sales-period-item-profit').prop('hidden', false);
                $('#sales-period-drawer').prop('hidden', false);
                $('#sales-period-sales-before-vat').text(data.item_profit.sales_before_tax);
                $('#sales-period-sales-with-vat').text(data.item_profit.sales_with_tax);
                <?php if ($receiving_cost_includes_vat) { ?>
                    $('#sales-period-item-cost-before-vat').text(data.item_profit.cost);
                    $('#sales-period-item-cost-with-vat').text(data.item_profit.cost_with_tax);
                <?php } else { ?>
                    $('#sales-period-item-cost').text(data.item_profit.cost);
                <?php } ?>
                $('#sales-period-profit-before-vat').text(data.item_profit.profit_before_tax);
                $('#sales-period-profit-with-vat').text(data.item_profit.profit_with_tax);
                $('#sales-period-bought').text(data.bought || '—');
                $('#sales-period-expenses').text(data.expenses || '—');
                $('#sales-period-net').text(data.net || '—');
                if (data.drawer) {
                    renderDrawer(data.drawer);
                }
            <?php } ?>
        }

        function renderUsers(data) {
            var select = $('#sales-user');
            var previousLabel = select.find('option:selected').text();
            var selected = data.employee_id === null ? 'all' : String(data.employee_id);
            select.empty().append($('<option>').val('all').text(data.users_all_label));
            var found = selected === 'all';

            (data.users || []).forEach(function(user) {
                select.append($('<option>').val(String(user.id)).text(user.label));
                if (String(user.id) === selected) {
                    found = true;
                }
            });

            if (!found) {
                select.append($('<option>').val(selected).text(data.user_label || previousLabel));
            }
            select.val(selected);
            wanted.user = selected;
            shown.user = selected;
        }

        function loadingTargets() {
            return $('#show-sales-title, #sales-period-figures, #table_holder .fixed-table-container, #table_holder .fixed-table-pagination, #payment_summary');
        }

        function setLoading(loading) {
            requestRunning = loading;
            loadingTargets()
                .toggleClass('show-sales-loading', loading)
                .attr('aria-busy', loading ? 'true' : null);
            $('#sales-print-button').prop('disabled', loading || !kept);
        }

        function hideLoading() {
            requestRunning = false;
            loadingTargets().removeAttr('aria-busy');
            $('#sales-print-button').prop('disabled', true);
        }

        function showLoadError(xhr) {
            var message = xhr.responseJSON && xhr.responseJSON.error
                ? xhr.responseJSON.error
                : <?= json_encode(lang('Sales.show_sales_load_error')) ?>;
            var retry = $('<button type="button">')
                .addClass('btn btn-default btn-xs sales-period-retry')
                .text(<?= json_encode(lang('Sales.daily_sales_retry')) ?>);
            $('#sales-period-error').empty().append($('<span>').text(message), ' ', retry);
        }

        function applyAnswer(response, tableSuccess, search) {
            if (response.figures && <?= $can_view_receivings ? 'true' : 'false' ?> && !Object.prototype.hasOwnProperty.call(response.figures, 'item_profit')) {
                window.location.reload();

                return;
            }

            if (response.stale) {
                kept = null;
                table_support.refresh();

                return;
            }

            var rows = response.rows || [];
            var hasSaleRow = rows.some(function(row) {
                return row.sale_id !== '-';
            });
            if (Number(response.total) > 0 && !hasSaleRow) {
                kept = null;
                $('#sales-print-button').prop('disabled', true);
                $('#table').bootstrapTable('refresh', {pageNumber: 1});

                return;
            }

            if (response.figures) {
                var figures = response.figures;
                wanted.start = figures.start_date;
                wanted.end = figures.end_date;
                shown = {
                    start: figures.start_date,
                    end: figures.end_date,
                    user: figures.employee_id === null ? 'all' : String(figures.employee_id)
                };
                start_date = shown.start;
                end_date = shown.end;
                setPeriodButton(wanted.period);
                updateDatePicker(shown.start, shown.end);
                renderUsers(figures);
                renderPeriodFigures(figures);

                var totalRow = null;
                response.rows = (response.rows || []).filter(function(row) {
                    if (row.sale_id === '-') {
                        totalRow = row;
                        return false;
                    }

                    return true;
                });
                if (totalRow) {
                    response.rows.push(totalRow);
                }
                kept = {
                    signature: signatureFor(search),
                    totalRow: totalRow,
                    paymentSummary: response.payment_summary || '',
                    revision: String(response.revision)
                };
                $('#sales-period-error').empty();
                response.payment_summary = kept.paymentSummary;
                tableSuccess(response);
                setLoading(false);

                return;
            }

            if (!kept || String(response.revision) !== kept.revision) {
                kept = null;
                $('#sales-print-button').prop('disabled', true);
                table_support.refresh();

                return;
            }

            if (kept.totalRow) {
                response.rows.push(kept.totalRow);
            }
            response.payment_summary = kept.paymentSummary;
            tableSuccess(response);
            setLoading(false);
        }

        function initializeSalesTable() {
            <?= view('partial/bootstrap_tables_locale') ?>

            table_support.query_params = function() {
                return {
                    start_date: shown.start,
                    end_date: shown.end,
                    employee_id: shown.user
                };
            };

            table_support.init({
                resource: '<?= esc($controller_name) ?>',
                headers: <?= $table_headers ?>,
                pageSize: <?= (int) $config['lines_per_page'] ?>,
                uniqueId: 'sale_id',
                // A tap on a row opens its receipt, so only the box itself ticks a sale.
                clickToSelect: false,
                rowStyle: function(row) {
                    return {classes: row.sale_id === '-' ? 'show-sales-total-row' : 'show-sales-sale-row'};
                },
                rowAttributes: function(row) {
                    if (!/^[1-9][0-9]*$/.test(String(row.sale_id))) {
                        return {};
                    }

                    return {
                        'data-sale-id': String(row.sale_id),
                        'tabindex': '0',
                        'role': 'button'
                    };
                },
                queryParams: function(params) {
                    var values = $.extend(params, {
                        period: wanted.period,
                        start_date: wanted.start,
                        end_date: wanted.end,
                        employee_id: wanted.user
                    });
                    values.totals = kept && kept.signature === signatureFor(values.search || '') ? '0' : '1';
                    return values;
                },
                ajax: function(params) {
                    var tableSuccess = params.success;
                    var search = params.data.search || '';
                    var request;
                    if (activeRequest) {
                        activeRequest.abort();
                    }
                    setLoading(true);
                    params.timeout = 300000;
                    params.success = function(response) {
                        if (request !== activeRequest) {
                            return;
                        }
                        activeRequest = null;
                        applyAnswer(response, tableSuccess, search);
                    };
                    params.error = function(xhr, status) {
                        if (status === 'abort' || xhr.statusText === 'abort') {
                            return;
                        }
                        if (request !== activeRequest) {
                            return;
                        }
                        activeRequest = null;
                        kept = null;
                        hideLoading();
                        $('#table').bootstrapTable('hideLoading');
                        showLoadError(xhr);
                    };
                    request = $.ajax(params);
                    activeRequest = request;
                },
                columns: {
                    invoice: {
                        align: 'center'
                    }
                }
            });
            $('#table').on('load-success.bs.table', function(event, response) {
                $('#table tbody tr.show-sales-preview-row').remove();
                currentPreviewId = null;
                previewRequest++;
                $('#payment_summary').html(response.payment_summary || '');
            });

            $('#table').on('click', 'tbody tr.show-sales-sale-row', function(event) {
                if (requestRunning || !kept) {
                    return;
                }
                if (event.target.closest('a, button, input, select, textarea')) {
                    return;
                }
                toggleReceiptPreview($(this));
            });
            $('#table').on('keydown', 'tbody tr.show-sales-sale-row', function(event) {
                if (requestRunning || !kept) {
                    return;
                }
                if ((event.key === 'Enter' || event.key === ' ') && !event.target.closest('a, button, input, select, textarea')) {
                    event.preventDefault();
                    toggleReceiptPreview($(this));
                }
            });
            $('#table').on('click', '.show-sales-preview-copy', function() {
                if (requestRunning || !kept) {
                    return;
                }
                openShowSalesPrintWindow(<?= json_encode(site_url('sales/printReceipts')) ?> + '/' + $(this).data('sale-id'));
            });
            $('#table').on('click', '.show-sales-preview-retry', function() {
                if (requestRunning || !kept) {
                    return;
                }
                loadReceiptPreview(String($(this).closest('tr').data('sale-id')));
            });
        }

        function toggleReceiptPreview(row) {
            var saleId = String(row.data('sale-id'));
            var existing = $('#table tbody tr.show-sales-preview-row');
            if (existing.length > 0 && currentPreviewId === saleId) {
                existing.remove();
                currentPreviewId = null;
                previewRequest++;
                return;
            }

            existing.remove();
            currentPreviewId = saleId;
            var columns = $('#table thead th:visible').length || 1;
            var previewRow = $('<tr>').addClass('show-sales-preview-row print_hide').attr('data-sale-id', saleId);
            var cell = $('<td>').attr('colspan', columns);
            var panel = $('<div>').addClass('show-sales-preview-panel').attr('role', 'region').attr('aria-label', <?= json_encode(lang('Sales.show_sales_receipt_preview')) ?>);
            var copy = $('<button type="button">').addClass('btn btn-info show-sales-preview-copy').attr('data-sale-id', saleId).append($('<span>').addClass('glyphicon glyphicon-print').attr('aria-hidden', 'true'), ' ' + <?= json_encode(lang('Sales.daily_sales_print_copy')) ?>);
            var content = $('<div>').addClass('show-sales-preview-content').attr('role', 'status').text(<?= json_encode(lang('Sales.daily_sales_loading')) ?>);
            panel.append(copy, content);
            cell.append(panel);
            previewRow.append(cell);
            row.after(previewRow);
            loadReceiptPreview(saleId);
        }

        function loadReceiptPreview(saleId) {
            var requestNumber = ++previewRequest;
            var previewRow = $('#table tbody tr.show-sales-preview-row[data-sale-id="' + saleId + '"]');
            var content = previewRow.find('.show-sales-preview-content').empty().text(<?= json_encode(lang('Sales.daily_sales_loading')) ?>);
            $.ajax({
                url: <?= json_encode(site_url('sales/receiptPreview')) ?> + '/' + saleId,
                method: 'GET',
                dataType: 'html'
            }).done(function(html) {
                if (requestNumber === previewRequest && currentPreviewId === saleId) {
                    content.attr('role', '').html(html);
                }
            }).fail(function() {
                if (requestNumber !== previewRequest || currentPreviewId !== saleId) {
                    return;
                }

                content.empty().attr('role', 'alert').text(<?= json_encode(lang('Sales.show_sales_receipt_error')) ?>);
                var retry = $('<button type="button">').addClass('btn btn-default show-sales-preview-retry').text(<?= json_encode(lang('Sales.daily_sales_retry')) ?>);
                content.append(' ', retry);
            });
        }

        function openShowSalesPrintWindow(url) {
            if (printWindow && !printWindow.closed) {
                printWindow.focus();
                return;
            }
            printWindow = window.open(url, '_blank');
        }
        window.openShowSalesPrintWindow = openShowSalesPrintWindow;

        function reload(resetPage) {
            kept = null;
            $('#sales-print-button').prop('disabled', true);
            $('#table').bootstrapTable('uncheckAll');
            if (resetPage) {
                $('#table').bootstrapTable('refresh', {pageNumber: 1});
            } else {
                table_support.refresh();
            }
        }

        $('#sales-user').on('change', function() {
            wanted.user = $(this).val() || 'all';
            reload(true);
        });

        $('#daterangepicker').on('apply.daterangepicker', function(event, picker) {
            var dateFormat = <?= json_encode(empty($config['date_or_time_format']) ? 'YYYY-MM-DD' : 'YYYY-MM-DD HH:mm:ss') ?>;
            wanted.period = 'range';
            wanted.start = picker.startDate.format(dateFormat);
            wanted.end = picker.endDate.format(dateFormat);
            setPeriodButton(wanted.period);
            reload(true);
        });
        $('#daterangepicker').on('cancel.daterangepicker', function() {
            setPeriodButton(wanted.period);
        });

        $('#sales-period-error').on('click', '.sales-period-retry', function() {
            reload(false);
        });

        $('.sales-period-button').on('click', function() {
            var period = $(this).data('period');
            if (period === 'range') {
                setPeriodButton('range');
                $('#daterangepicker').data('daterangepicker').show();
                return;
            }

            wanted.period = period;
            setPeriodButton(wanted.period);
            reload(true);
        });

        $(document).on('ajaxSuccess', function(event, xhr, settings, response) {
            if ((settings.type || 'GET').toUpperCase() !== 'POST' || !/(?:^|\/)sales\/(?:save|delete)(?:\/|$)/i.test(settings.url || '')) {
                return;
            }

            if (response && response.success) {
                reload(false);
            }
        });

        setPeriodButton(wanted.period);
        initializeSalesTable();
    });
</script>

<?= view('partial/print_receipt', ['print_after_sale' => false, 'selected_printer' => 'takings_printer']) ?>

<script>
    function printSalesList() {
        if ($('#sales-print-button').prop('disabled')) {
            return;
        }

        var selectedIds = table_support.selected_ids();
        if (selectedIds.length > 0) {
            openShowSalesPrintWindow(<?= json_encode(site_url('sales/printReceipts')) ?> + '/' + selectedIds.join(':'));
            return;
        }

        var params = table_support.query_params();
        openShowSalesPrintWindow(<?= json_encode(site_url('sales/printSummary')) ?> + '?' + $.param($.extend(params, {period: 'range'})));
    }
</script>

<style>
    .show-sales-title {
        font-size: 22px;
        margin: 12px 0;
        overflow-wrap: anywhere;
    }

    .sales-period-controls {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin: 12px 0;
    }

    .sales-period-buttons {
        display: flex;
        flex-wrap: wrap;
        gap: 5px;
    }

    .sales-period-date,
    .sales-user-control {
        max-width: 100%;
    }

    .sales-user-control select {
        min-height: 34px;
        min-width: 170px;
    }

    .sales-period-totals {
        display: grid;
        gap: 10px;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr));
        margin: 12px 0;
    }

    .sales-period-tile {
        background-color: var(--ospos-surface-raised, #f5f5f5);
        border: 1px solid var(--ospos-border, #dddddd);
        border-radius: 4px;
        color: var(--ospos-text, #333333);
        min-width: 0;
        padding: 10px;
    }

    .sales-period-tile > span,
    .sales-period-tile > strong,
    .sales-period-tile > small {
        display: block;
        overflow-wrap: anywhere;
    }

    .sales-period-tile > strong {
        font-size: 1.3em;
        margin-top: 4px;
    }

    .sales-all-users-only[hidden] {
        display: none;
    }

    .sales-period-drawer {
        margin: 16px 0;
    }

    .sales-period-drawer-scroll,
    .show-sales-table-scroll {
        max-width: 100%;
        overflow-x: auto;
    }

    .sales-period-drawer table {
        margin-bottom: 0;
        min-width: 570px;
        table-layout: fixed;
    }

    .sales-period-drawer th,
    .sales-period-drawer td {
        overflow-wrap: anywhere;
        vertical-align: middle;
    }

    .sales-period-drawer bdi[dir="ltr"] {
        white-space: nowrap;
    }

    .show-sales-sale-row {
        cursor: pointer;
    }

    .show-sales-sale-row:focus-visible,
    .sales-user-control select:focus-visible,
    .sales-period-button:focus-visible,
    #sales-print-button:focus-visible {
        outline: 3px solid var(--ospos-focus, #1f6fb2);
        outline-offset: 2px;
    }

    /* The list can be wider than a phone; the receipt stays inside the screen. */
    .show-sales-preview-panel {
        box-sizing: border-box;
        inset-inline-start: 0;
        max-width: calc(100vw - 30px);
        position: sticky;
        background: var(--ospos-surface-raised, #f5f5f5);
        border: 1px solid var(--ospos-border, #dddddd);
        color: var(--ospos-text, #333333);
        padding: 10px;
    }

    .show-sales-preview-copy {
        min-height: 44px;
        width: 100%;
    }

    .show-sales-preview-content {
        margin-top: 10px;
    }

    .show-sales-preview-content .daily-sales-preview {
        background: #ffffff;
        border: 1px solid #cccccc;
        color: #222222;
        overflow-wrap: anywhere;
        padding: 10px;
    }

    .show-sales-preview-content .daily-sales-preview #receipt_wrapper,
    .show-sales-preview-content .daily-sales-preview #page-wrap {
        background: #ffffff;
        color: #222222;
    }

    .show-sales-preview-content table {
        table-layout: fixed;
        width: 100%;
    }

    .show-sales-preview-content th,
    .show-sales-preview-content td {
        overflow-wrap: anywhere;
    }

    /* The list table sets its Arabic cells left to right; the receipt inside it keeps its own direction. */
    html[dir="rtl"] .show-sales-preview-content .daily-sales-preview td {
        direction: inherit;
        text-align: start;
    }

    html[dir="rtl"] .show-sales-preview-content .daily-sales-preview td:not(:first-child) {
        unicode-bidi: normal;
    }

    html[dir="rtl"] .show-sales-preview-content .daily-sales-preview td.total-value {
        text-align: left;
    }

    .show-sales-total-row {
        font-weight: bold;
    }

    .show-sales-loading {
        opacity: .45;
        pointer-events: none;
        transition: opacity .2s ease .3s;
    }

    #sales-period-error:empty {
        display: none;
    }

    @media print {
        .show-sales-preview-row {
            display: none !important;
        }
    }

    @media (max-width: 480px) {
        #title_bar {
            margin-bottom: 8px;
            overflow: hidden;
        }

        .show-sales-title {
            font-size: 19px;
        }

        .sales-period-controls {
            align-items: stretch;
        }

        .sales-user-control,
        .sales-user-control select,
        .sales-period-date {
            width: 100%;
        }
    }
</style>

<h2 id="show-sales-title" class="show-sales-title"><bdi dir="auto"><?= esc($period_title) ?></bdi></h2>

<div id="title_bar" class="print_hide btn-toolbar">
    <button type="button" id="sales-print-button" onclick="javascript:printSalesList()" class="btn btn-info btn-sm pull-right" disabled>
        <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?= esc(lang('Common.print')) ?>
    </button>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart" aria-hidden="true"></span> ' . esc(lang('Sales.register')), ['class' => 'btn btn-info btn-sm pull-right', 'id' => 'show_sales_button']) ?>
</div>

<section class="sales-period-controls print_hide" aria-label="<?= esc(lang('Reports.sales_period')) ?>">
    <div class="sales-period-buttons" role="group" aria-label="<?= esc(lang('Reports.sales_period')) ?>">
        <?php foreach (['today', 'week', 'month', 'year', 'range'] as $period) { ?>
            <button type="button" class="btn btn-default sales-period-button" data-period="<?= esc($period) ?>" aria-pressed="false">
                <?= esc(lang('Reports.sales_period_' . $period)) ?>
            </button>
        <?php } ?>
    </div>
    <div class="sales-period-date">
        <?= form_label(lang('Sales.date_range'), 'daterangepicker', ['class' => 'sr-only']) ?>
        <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker']) ?>
    </div>
    <div class="sales-user-control">
        <?= form_label(lang('Sales.show_sales_user'), 'sales-user', ['class' => 'sr-only']) ?>
        <select id="sales-user" class="form-control input-sm" aria-label="<?= esc(lang('Sales.show_sales_user'), 'attr') ?>">
            <option value="all"><?= esc(lang('Sales.show_sales_all_users')) ?></option>
        </select>
    </div>
</section>

<div id="sales-period-error" class="text-danger" role="status" aria-live="polite"></div>

<div id="sales-period-figures">
<?php if ($can_view_receivings) { ?>
    <section id="sales-period-item-profit" aria-labelledby="sales-period-item-profit-title">
        <h4 id="sales-period-item-profit-title"><?= esc(lang('Reports.item_profit')) ?></h4>
        <div class="sales-period-totals">
            <div class="sales-period-tile">
                <span><?= esc(lang('Reports.sales_before_vat')) ?></span>
                <strong><bdi dir="ltr" id="sales-period-sales-before-vat">—</bdi></strong>
            </div>
            <div class="sales-period-tile">
                <span><?= esc(lang('Reports.sales_with_vat')) ?></span>
                <strong><bdi dir="ltr" id="sales-period-sales-with-vat">—</bdi></strong>
            </div>
            <?php if ($receiving_cost_includes_vat) { ?>
                <div class="sales-period-tile">
                    <span><?= esc(lang('Reports.cost_before_vat')) ?></span>
                    <strong><bdi dir="ltr" id="sales-period-item-cost-before-vat">—</bdi></strong>
                </div>
                <div class="sales-period-tile">
                    <span><?= esc(lang('Reports.cost_with_vat')) ?></span>
                    <strong><bdi dir="ltr" id="sales-period-item-cost-with-vat">—</bdi></strong>
                </div>
            <?php } else { ?>
                <div class="sales-period-tile">
                    <span><?= esc(lang('Reports.cost_of_items_sold')) ?></span>
                    <strong><bdi dir="ltr" id="sales-period-item-cost">—</bdi></strong>
                </div>
            <?php } ?>
            <div class="sales-period-tile">
                <span><?= esc(lang('Reports.profit_before_vat')) ?></span>
                <strong><bdi dir="ltr" id="sales-period-profit-before-vat">—</bdi></strong>
            </div>
            <div class="sales-period-tile">
                <span><?= esc(lang('Reports.profit_with_vat')) ?></span>
                <strong><bdi dir="ltr" id="sales-period-profit-with-vat">—</bdi></strong>
            </div>
        </div>
    </section>
<?php } ?>

<?php if ($can_view_receivings) { ?>
    <h4 id="sales-period-totals-title"><?= esc(lang('Reports.sales_period_totals')) ?></h4>
<?php } ?>

<section class="sales-period-totals" aria-label="<?= esc(lang('Reports.sales_period_totals')) ?>">
    <div class="sales-period-tile">
        <span><?= esc(lang('Reports.sold')) ?></span>
        <strong><bdi dir="ltr" id="sales-period-sold">—</bdi></strong>
        <small><bdi dir="ltr" id="sales-period-sold-lbp">—</bdi></small>
    </div>
    <?php if ($can_view_receivings) { ?>
        <div class="sales-period-tile sales-all-users-only" hidden>
            <span><?= esc(lang('Reports.bought')) ?></span>
            <strong><bdi dir="ltr" id="sales-period-bought">—</bdi></strong>
        </div>
        <div class="sales-period-tile sales-all-users-only" hidden>
            <span><?= esc(lang('Reports.expenses')) ?></span>
            <strong><bdi dir="ltr" id="sales-period-expenses">—</bdi></strong>
        </div>
        <div class="sales-period-tile sales-all-users-only" hidden>
            <span><?= esc(lang('Reports.net')) ?></span>
            <strong><bdi dir="ltr" id="sales-period-net">—</bdi></strong>
        </div>
    <?php } ?>
</section>

<?php if ($can_view_receivings) { ?>
    <section id="sales-period-drawer" class="sales-period-drawer" aria-labelledby="sales-period-drawer-title">
        <h3 id="sales-period-drawer-title"><?= esc(lang('Reports.drawer_cash_by_user')) ?></h3>
        <div class="sales-period-drawer-scroll">
            <table class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th><?= esc(lang('Reports.user')) ?></th>
                        <th><?= esc(lang('Reports.overview_cash_in')) ?></th>
                        <th><?= esc(lang('Reports.overview_cash_paid_receivings')) ?></th>
                        <th><?= esc(lang('Reports.overview_cash_paid_expenses')) ?></th>
                        <th><?= esc(lang('Reports.overview_drawer_cash')) ?></th>
                    </tr>
                </thead>
                <tbody id="sales-period-drawer-body"></tbody>
                <tfoot>
                    <tr>
                        <th><?= esc(lang('Sales.total')) ?></th>
                        <td><bdi dir="ltr" id="sales-period-drawer-cash-in">—</bdi></td>
                        <td><bdi dir="ltr" id="sales-period-drawer-receivings">—</bdi></td>
                        <td><bdi dir="ltr" id="sales-period-drawer-expenses">—</bdi></td>
                        <td><bdi dir="ltr" id="sales-period-drawer-total">—</bdi></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
<?php } ?>

</div>

<div id="toolbar" class="print_hide">
    <div class="pull-left form-inline" role="toolbar">
        <?php if (can_edit_completed_sales()) { ?>
            <button id="delete" class="btn btn-default btn-sm print_hide">
                <span class="glyphicon glyphicon-trash" aria-hidden="true"></span> <?= esc(lang('Common.delete')) ?>
            </button>
        <?php } ?>
    </div>
</div>

<div id="table_holder" class="show-sales-table-scroll">
    <table id="table"></table>
</div>

<div id="payment_summary"></div>

<?= view('partial/footer') ?>
