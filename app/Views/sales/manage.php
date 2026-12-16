<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array  $filters
 * @var array  $selected_filters
 * @var array  $config
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    $(document).ready(function() {
        // When any filter is clicked and the dropdown window is closed
        $('#filters').on('hidden.bs.select', function(e) {
            table_support.refresh();
        });

        // Load the preset datarange picker
        <?= view('partial/daterangepicker') ?>

        $("#daterangepicker").on('apply.daterangepicker', function(ev, picker) {
            table_support.refresh();
        });

        <?= view('partial/bootstrap_tables_locale') ?>

        table_support.query_params = function() {
            return {
                "start_date": start_date,
                "end_date": end_date,
                "filters": $("#filters").val()
            }
        };

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: <?= $table_headers ?>,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'sale_id',
            onLoadSuccess: function(response) {
                if ($("#table tbody tr").length > 1) {
                    $("#payment_summary").html(response.payment_summary);
                    $("#table tbody tr:last td:first").html("");
                    $("#table tbody tr:last").css('font-weight', 'bold');
                }
            },
            queryParams: function() {
                return $.extend(arguments[0], table_support.query_params());
            },
            columns: {
                'invoice': {
                    align: 'center'
                }
            }
        });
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
        if (!(window.posApp && typeof window.posApp.print === 'function')) {
            printdoc();
            return;
        }

        var table = $('#table');
        // Select all also ticks the totals row, which selected_ids leaves out.
        var selectedIds = table_support.selected_ids();

        if (selectedIds.length > 0) {
            openDailySalesPrintWindow(<?= json_encode(site_url('sales/printReceipts')) ?> + '/' + selectedIds.join(':'));
            return;
        }

        var options = table.bootstrapTable('getOptions');
        var params = $.extend({}, table_support.query_params(), {
            search: options.searchText || '',
            sort: options.sortName || 'sale_id',
            order: options.sortOrder || 'desc'
        });
        openDailySalesPrintWindow(<?= json_encode(site_url('sales/printDaily')) ?> + '?' + $.param(params));
    }
</script>

<div id="title_bar" class="print_hide btn-toolbar">
    <button onclick="javascript:printSalesList()" class="btn btn-info btn-sm pull-right">
        <span class="glyphicon glyphicon-print">&nbsp;</span><?= lang('Common.print') ?>
    </button>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . lang('Sales.register'), ['class' => 'btn btn-info btn-sm pull-right', 'id' => 'show_sales_button']) ?>
</div>

<div id="toolbar">
    <div class="pull-left form-inline" role="toolbar">
        <?php if (can_edit_completed_sales()) { ?>
            <button id="delete" class="btn btn-default btn-sm print_hide">
                <span class="glyphicon glyphicon-trash">&nbsp;</span><?= lang('Common.delete') ?>
            </button>
        <?php } ?>

        <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker']) ?>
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

<div id="payment_summary">
</div>

<?= view('partial/footer') ?>
