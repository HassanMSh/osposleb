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
        var salesPeriodRequest = 0;
        var tableRequest = 0;
        var currentSalesPeriod = 'today';
        var salesTableInitialized = false;
        var latestSignature = '';
        var totalsSignature = '';
        var totalsInFlightSignature = '';
        var totalsGeneration = 0;
        var cachedTotalRow = null;
        var cachedPaymentSummary = '';
        var cachedTotalCount = null;
        var currentUserId = 'all';
        var shownStart = <?= json_encode($period_start) ?>;
        var shownEnd = <?= json_encode($period_end) ?>;
        var currentPreviewId = null;
        var previewRequest = 0;
        var printWindow = null;

        <?= view('partial/daterangepicker') ?>

        start_date = <?= json_encode($period_start) ?>;
        end_date = <?= json_encode($period_end) ?>;

        function periodSignature(start, end, userId, search) {
            return JSON.stringify([start, end, userId, search || '', totalsGeneration]);
        }

        function selectedUserId() {
            return $('#sales-user').val() || currentUserId || 'all';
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
            currentUserId = selected;
        }

        function initializeSalesTable() {
            <?= view('partial/bootstrap_tables_locale') ?>

            table_support.query_params = function() {
                return {
                    start_date: start_date,
                    end_date: end_date,
                    employee_id: selectedUserId()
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
                    var values = $.extend(params, table_support.query_params());
                    var signature = periodSignature(values.start_date, values.end_date, values.employee_id, values.search || '');
                    var sendTotals = signature !== totalsSignature && signature !== totalsInFlightSignature;
                    values.client_signature = signature;
                    values.totals = sendTotals ? '1' : '0';
                    latestSignature = signature;
                    if (sendTotals) {
                        totalsInFlightSignature = signature;
                    }

                    return values;
                },
                ajax: function(params) {
                    var requestNumber = ++tableRequest;
                    var signature = params.data.client_signature;
                    var requestedTotals = params.data.totals === '1';
                    var tableSuccess = params.success;
                    var tableError = params.error;
                    delete params.data.client_signature;
                    params.success = function(response) {
                        var refreshCurrentTable = false;
                        if (response.totals_included && totalsInFlightSignature === signature) {
                            totalsInFlightSignature = '';
                        }
                        if (response.totals_included && signature === latestSignature) {
                            cachedTotalRow = null;
                            (response.rows || []).forEach(function(row) {
                                if (row.sale_id === '-') {
                                    cachedTotalRow = row;
                                }
                            });
                            cachedPaymentSummary = response.payment_summary || '';
                            cachedTotalCount = response.total;
                            totalsSignature = signature;
                            refreshCurrentTable = requestNumber !== tableRequest;
                        }
                        if (requestNumber !== tableRequest) {
                            if (refreshCurrentTable && salesTableInitialized) {
                                table_support.refresh();
                            }
                            return;
                        }
                        if (!response.totals_included && signature === latestSignature) {
                            if (totalsSignature === signature && Number(response.total) !== Number(cachedTotalCount)) {
                                totalsSignature = '';
                                totalsInFlightSignature = '';
                                totalsGeneration++;
                                response.payment_summary = '';
                                tableSuccess(response);
                                // The figures above the list changed too, so both are loaded again.
                                loadSalesPeriod(currentSalesPeriod, shownStart, shownEnd);
                                return;
                            }
                            if (totalsSignature === signature) {
                                if (cachedTotalRow) {
                                    response.rows.push(cachedTotalRow);
                                }
                                response.payment_summary = cachedPaymentSummary;
                            } else {
                                response.payment_summary = '';
                            }
                        }
                        tableSuccess(response);
                    };
                    params.error = function(xhr) {
                        if (totalsInFlightSignature === signature) {
                            totalsInFlightSignature = '';
                        }
                        if (requestNumber === tableRequest) {
                            tableError(xhr);
                        } else if (requestedTotals && signature === latestSignature) {
                            table_support.refresh();
                        }
                    };
                    $.ajax(params);
                },
                columns: {
                    invoice: {
                        align: 'center'
                    }
                }
            });
            salesTableInitialized = true;

            $('#table').on('load-success.bs.table', function(event, response) {
                $('#table tbody tr.show-sales-preview-row').remove();
                currentPreviewId = null;
                previewRequest++;
                $('#payment_summary').html(response.payment_summary || '');
            });

            $('#table').on('click', 'tbody tr.show-sales-sale-row', function(event) {
                if (event.target.closest('a, button, input, select, textarea')) {
                    return;
                }
                toggleReceiptPreview($(this));
            });
            $('#table').on('keydown', 'tbody tr.show-sales-sale-row', function(event) {
                if ((event.key === 'Enter' || event.key === ' ') && !event.target.closest('a, button, input, select, textarea')) {
                    event.preventDefault();
                    toggleReceiptPreview($(this));
                }
            });
            $('#table').on('click', '.show-sales-preview-copy', function() {
                openShowSalesPrintWindow(<?= json_encode(site_url('sales/printReceipts')) ?> + '/' + $(this).data('sale-id'));
            });
            $('#table').on('click', '.show-sales-preview-retry', function() {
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

        function loadSalesPeriod(period, start, end, refreshList) {
            var requestNumber = ++salesPeriodRequest;
            latestSignature = '';
            tableRequest++;
            var query = {period: period, employee_id: selectedUserId()};
            if (period === 'range') {
                query.start_date = start;
                query.end_date = end;
            }

            if (salesTableInitialized) {
                $('#table').bootstrapTable('uncheckAll');
            }
            $('#sales-print-button').prop('disabled', true);
            setPeriodButton(period);
            $.getJSON(<?= json_encode(site_url('sales/periodFigures')) ?>, query)
                .done(function(data) {
                    if (requestNumber !== salesPeriodRequest) {
                        return;
                    }

                    start_date = data.start_date;
                    end_date = data.end_date;
                    shownStart = start_date;
                    shownEnd = end_date;
                    currentSalesPeriod = period;
                    currentUserId = data.employee_id === null ? 'all' : String(data.employee_id);
                    setPeriodButton(period);
                    updateDatePicker(start_date, end_date);
                    renderUsers(data);
                    renderPeriodFigures(data);
                    $('#sales-period-error').text('');
                    if (!salesTableInitialized) {
                        initializeSalesTable();
                    } else if (refreshList !== false) {
                        $('#table').one('load-success.bs.table load-error.bs.table', function() {
                            if (requestNumber === salesPeriodRequest) {
                                $('#sales-print-button').prop('disabled', false);
                            }
                        });
                        table_support.refresh();
                        return;
                    }
                    $('#sales-print-button').prop('disabled', false);
                })
                .fail(function(response) {
                    if (requestNumber !== salesPeriodRequest) {
                        return;
                    }

                    setPeriodButton(currentSalesPeriod);
                    start_date = shownStart;
                    end_date = shownEnd;
                    updateDatePicker(start_date, end_date);
                    var message = response.responseJSON && response.responseJSON.error
                        ? response.responseJSON.error
                        : <?= json_encode(lang('Sales.invalid_date_range')) ?>;
                    $('#sales-period-error').text(message);
                    if (!salesTableInitialized) {
                        initializeSalesTable();
                    }
                    $('#sales-print-button').prop('disabled', false);
                });
        }

        $('#sales-user').on('change', function() {
            currentUserId = selectedUserId();
            totalsSignature = '';
            totalsInFlightSignature = '';
            totalsGeneration++;
            loadSalesPeriod(currentSalesPeriod, shownStart, shownEnd);
        });

        $('#daterangepicker').on('apply.daterangepicker', function(event, picker) {
            var dateFormat = <?= json_encode(empty($config['date_or_time_format']) ? 'YYYY-MM-DD' : 'YYYY-MM-DD HH:mm:ss') ?>;
            loadSalesPeriod('range', picker.startDate.format(dateFormat), picker.endDate.format(dateFormat));
        });
        $('#daterangepicker').on('cancel.daterangepicker', function() {
            setPeriodButton(currentSalesPeriod);
        });

        $('.sales-period-button').on('click', function() {
            var period = $(this).data('period');
            if (period === 'range') {
                setPeriodButton('range');
                $('#daterangepicker').data('daterangepicker').show();
                return;
            }

            loadSalesPeriod(period);
        });

        $(document).on('ajaxSuccess', function(event, xhr, settings, response) {
            if ((settings.type || 'GET').toUpperCase() !== 'POST' || !/(?:^|\/)sales\/(?:save|delete)(?:\/|$)/i.test(settings.url || '')) {
                return;
            }

            if (response && response.success) {
                totalsSignature = '';
                totalsInFlightSignature = '';
                totalsGeneration++;
                loadSalesPeriod(currentSalesPeriod, shownStart, shownEnd, /sales\/save/i.test(settings.url));
            }
        });

        loadSalesPeriod('today');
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
