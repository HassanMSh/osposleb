<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array  $filters
 * @var array  $selected_filters
 * @var array  $config
 * @var string $period_start
 * @var string $period_end
 * @var bool   $can_view_receivings
 * @var bool   $receiving_cost_includes_vat
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    $(document).ready(function() {
        var salesPeriodRequest = 0;
        var currentSalesPeriod = 'today';
        var salesTableInitialized = false;
        // Dates of the figures on screen. The date picker changes start_date and end_date before the new figures arrive.
        var shownStart = <?= json_encode($period_start) ?>;
        var shownEnd = <?= json_encode($period_end) ?>;

        // When any filter is clicked and the dropdown window is closed
        $('#filters').on('hidden.bs.select', function() {
            if (salesTableInitialized) {
                table_support.refresh();
            }
        });

        // Load the preset datarange picker
        <?= view('partial/daterangepicker') ?>

        start_date = <?= json_encode($period_start) ?>;
        end_date = <?= json_encode($period_end) ?>;
        $('#sales-print-button').prop('disabled', true);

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
         * Updates the period tiles and drawer from the permission-filtered report response.
         */
        function renderPeriodFigures(data) {
            $('#sales-period-sold').text(data.sold.store);
            $('#sales-period-sold-lbp').text(data.sold.lbp);
            <?php if ($can_view_receivings) { ?>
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
                $('#sales-period-bought').text(data.bought);
                $('#sales-period-expenses').text(data.expenses);
                $('#sales-period-net').text(data.net);
                renderDrawer(data.drawer);
            <?php } ?>
        }

        function initializeSalesTable() {
            <?= view('partial/bootstrap_tables_locale') ?>

            table_support.query_params = function() {
                return {
                    start_date: start_date,
                    end_date: end_date,
                    filters: $('#filters').val()
                };
            };

            table_support.init({
                resource: '<?= esc($controller_name) ?>',
                headers: <?= $table_headers ?>,
                pageSize: <?= (int) $config['lines_per_page'] ?>,
                uniqueId: 'sale_id',
                onLoadSuccess: function(response) {
                    $('#payment_summary').html(response.payment_summary || '');
                    if ($('#table tbody tr').length > 1) {
                        $('#table tbody tr:last td:first').text('');
                        $('#table tbody tr:last').css('font-weight', 'bold');
                    }
                },
                queryParams: function() {
                    return $.extend(arguments[0], table_support.query_params());
                },
                columns: {
                    invoice: {
                        align: 'center'
                    }
                }
            });
            salesTableInitialized = true;
        }

        function loadSalesPeriod(period, start, end, refreshList) {
            var requestNumber = ++salesPeriodRequest;
            var query = {period: period};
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
                    setPeriodButton(period);
                    updateDatePicker(start_date, end_date);
                    renderPeriodFigures(data);
                    $('#sales-period-error').text('');
                    if (!salesTableInitialized) {
                        initializeSalesTable();
                    } else if (refreshList !== false) {
                        // Print waits for the new list, so rows of the old period cannot be ticked and printed.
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
                // Deleting already reloads the list. A saved sale may have moved to another date, so its list reloads here.
                loadSalesPeriod(currentSalesPeriod, shownStart, shownEnd, /sales\/save/i.test(settings.url));
            }
        });

        loadSalesPeriod('today');
    });
</script>

<?= view('partial/print_receipt', ['print_after_sale' => false, 'selected_printer' => 'takings_printer']) ?>

<script>
    var dailySalesPrintWindow = null;

    function openDailySalesPrintWindow(url) {
        if (dailySalesPrintWindow && !dailySalesPrintWindow.closed) {
            dailySalesPrintWindow.focus();
            return;
        }

        dailySalesPrintWindow = window.open(url, '_blank');
    }

    function printSalesList() {
        if ($('#sales-print-button').prop('disabled')) {
            return;
        }

        var selectedIds = table_support.selected_ids();
        if (selectedIds.length > 0) {
            openDailySalesPrintWindow(<?= json_encode(site_url('sales/printReceipts')) ?> + '/' + selectedIds.join(':'));
            return;
        }

        var params = table_support.query_params();
        openDailySalesPrintWindow(<?= json_encode(site_url('sales/printSummary')) ?> + '?' + $.param(params));
    }
</script>

<style>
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

    .sales-period-date {
        max-width: 100%;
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

    .sales-period-drawer {
        margin: 16px 0;
    }

    .sales-period-drawer-scroll {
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

    #sales-period-error:empty {
        display: none;
    }
</style>

<div id="title_bar" class="print_hide btn-toolbar">
    <button type="button" id="sales-print-button" onclick="javascript:printSalesList()" class="btn btn-info btn-sm pull-right" disabled>
        <span class="glyphicon glyphicon-print">&nbsp;</span><?= esc(lang('Common.print')) ?>
    </button>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . esc(lang('Sales.register')), ['class' => 'btn btn-info btn-sm pull-right', 'id' => 'show_sales_button']) ?>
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
</section>

<div id="sales-period-error" class="text-danger" role="status" aria-live="polite"></div>

<?php if ($can_view_receivings) { ?>
    <h4 id="sales-period-item-profit-title"><?= esc(lang('Reports.item_profit')) ?></h4>
    <section class="sales-period-totals" aria-labelledby="sales-period-item-profit-title">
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
    </section>
    <h4 id="sales-period-totals-title"><?= esc(lang('Reports.sales_period_totals')) ?></h4>
<?php } ?>

<section class="sales-period-totals" <?php if ($can_view_receivings) { ?>aria-labelledby="sales-period-totals-title"<?php } else { ?>aria-label="<?= esc(lang('Reports.sales_period_totals')) ?>"<?php } ?>>
    <div class="sales-period-tile">
        <span><?= esc(lang('Reports.sold')) ?></span>
        <strong><bdi dir="ltr" id="sales-period-sold">—</bdi></strong>
        <small><bdi dir="ltr" id="sales-period-sold-lbp">—</bdi></small>
    </div>
    <?php if ($can_view_receivings) { ?>
        <div class="sales-period-tile">
            <span><?= esc(lang('Reports.bought')) ?></span>
            <strong><bdi dir="ltr" id="sales-period-bought">—</bdi></strong>
        </div>
        <div class="sales-period-tile">
            <span><?= esc(lang('Reports.expenses')) ?></span>
            <strong><bdi dir="ltr" id="sales-period-expenses">—</bdi></strong>
        </div>
        <div class="sales-period-tile">
            <span><?= esc(lang('Reports.net')) ?></span>
            <strong><bdi dir="ltr" id="sales-period-net">—</bdi></strong>
        </div>
    <?php } ?>
</section>

<?php if ($can_view_receivings) { ?>
    <section class="sales-period-drawer" aria-labelledby="sales-period-drawer-title">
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

<div id="toolbar">
    <div class="pull-left form-inline" role="toolbar">
        <?php if (can_edit_completed_sales()) { ?>
            <button id="delete" class="btn btn-default btn-sm print_hide">
                <span class="glyphicon glyphicon-trash">&nbsp;</span><?= esc(lang('Common.delete')) ?>
            </button>
        <?php } ?>

        <?= form_multiselect('filters[]', $filters, $selected_filters, [
            'id'                        => 'filters',
            'data-none-selected-text'   => lang('Common.none_selected_text'),
            'class'                     => 'selectpicker show-menu-arrow',
            'data-selected-text-format' => 'count > 1',
            'data-style'                => 'btn-default btn-sm',
            'data-width'                => 'fit',
        ]) ?>
    </div>
</div>

<div id="table_holder">
    <table id="table"></table>
</div>

<div id="payment_summary"></div>

<?= view('partial/footer') ?>
