<?php
/**
 * @var string $title
 * @var string $subtitle
 * @var array  $headers
 * @var bool   $customer_reward_enable
 * @var array  $config
 */
$message_direction = str_starts_with(current_language_code(), 'ar') ? 'rtl' : 'ltr';
?>

<?= view('partial/header') ?>

<div id="page_title"><?= esc($title) ?></div>

<div id="page_subtitle"><?= esc($subtitle) ?></div>

<div id="table_holder" class="reports-detailed-sales" data-sales-loaded="false">
    <table id="table"></table>
</div>

<div id="report-loading-export" class="report-loading-export print_hide" role="status" dir="<?= esc($message_direction) ?>" hidden>
    <span class="report-loading-spinner" aria-hidden="true"></span>
    <span class="report-loading-text"><?= esc(lang('Reports.detailed_sales_exporting')) ?></span>
    <bdi dir="ltr" class="report-loading-count"></bdi>
    <button type="button" class="btn btn-default btn-sm report-loading-cancel"><?= esc(lang('Login.cancel')) ?></button>
    <div class="report-loading-bar" aria-hidden="true"><span></span></div>
    <p class="report-loading-note"><?= esc(lang('Reports.detailed_sales_export_note')) ?></p>
    <span class="report-loading-failure"><?= esc(lang('Reports.detailed_sales_load_failed')) ?></span>
    <button type="button" class="btn btn-primary btn-sm report-loading-retry"><?= esc(lang('Receivings.try_again')) ?></button>
</div>

<div id="report_summary" class="reports-detailed-sales-summary">
    <div class="report-loading-total print_hide" role="status" dir="<?= esc($message_direction) ?>">
        <span class="report-loading-spinner" aria-hidden="true"></span>
        <span><?= esc(lang('Reports.detailed_sales_totals_loading')) ?></span>
    </div>
</div>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/bootstrap_tables_locale') ?>

        var reportUrl = window.location.pathname;
        var messageDirection = <?= json_encode($message_direction) ?>;
        var columns = <?= transform_headers(esc($headers['summary']), true) ?>;
        var detailColumns = <?= transform_headers_readonly(esc($headers['details'])) ?>;
        var rewardColumns = <?= transform_headers_readonly(esc($headers['details_rewards'])) ?>;
        var customerRewardEnable = <?= $customer_reward_enable ? 'true' : 'false' ?>;
        var pageSize = <?= (int) $config['lines_per_page'] ?>;
        var language = {
            loading: <?= json_encode(lang('Reports.detailed_sales_loading')) ?>,
            failed: <?= json_encode(lang('Reports.detailed_sales_load_failed')) ?>,
            retry: <?= json_encode(lang('Receivings.try_again')) ?>,
            totalsLoading: <?= json_encode(lang('Reports.detailed_sales_totals_loading')) ?>,
            linesLoading: <?= json_encode(lang('Reports.detailed_sales_lines_loading')) ?>,
            exportCount: <?= json_encode(lang('Reports.detailed_sales_export_count')) ?>
        };
        var $table = $('#table');
        var allIds = null;
        var lastSaleId = 0;
        var idsPromise = null;
        var shownIds = [];
        var activeSearch = null;
        var activeSort = '';
        var activeOrder = '';
        var valuesByField = {};
        var newestRequest = 0;
        var queuedWish = null;
        var periodRequestRunning = false;
        var totalsStarted = false;
        var totalsRetry = null;
        var pageRetry = null;
        var exportSequence = 0;
        var exportState = null;
        var exportTable = null;

        /** Adds a turning indicator to a status message. */
        function spinnerMarkup(small) {
            return '<span class="report-loading-spinner' + (small ? ' report-loading-spinner-small' : '') + '" aria-hidden="true"></span>';
        }

        /** Sends one no-store JSON request to this report address. */
        function fetchPart(data) {
            return $.ajax({
                url: reportUrl,
                method: 'GET',
                data: data,
                dataType: 'json',
                cache: false
            });
        }

        /** Places the table loading message over dimmed rows. */
        function showPageLoading(failed) {
            var $container = $table.closest('.fixed-table-container');
            if (!$container.children('.report-loading-page').length) {
                $container.append('<div class="report-loading-page print_hide" hidden><div class="report-loading-box print_hide" role="status"></div></div>');
            }
            var $overlay = $container.children('.report-loading-page');
            var $box = $overlay.find('.report-loading-box').attr('dir', messageDirection);
            if (failed) {
                $box.html('<span class="report-loading-failure">' + language.failed + '</span> <button type="button" class="btn btn-primary btn-sm report-loading-page-retry">' + language.retry + '</button>');
            } else {
                $box.html(spinnerMarkup(false) + '<span class="report-loading-text">' + language.loading + '</span>');
            }
            $overlay.prop('hidden', false);
            $container.addClass('report-loading-busy').toggleClass('report-loading-failed', failed);
        }

        /** Removes the table loading message after its current rows arrive. */
        function hidePageLoading() {
            var $container = $table.closest('.fixed-table-container');
            $container.children('.report-loading-page').prop('hidden', true);
            $container.removeClass('report-loading-busy report-loading-failed');
        }

        /** Returns the captured id list once and starts the separate totals request. */
        function ensureIds() {
            if (allIds !== null) {
                return $.Deferred().resolve(allIds).promise();
            }
            if (idsPromise) {
                return idsPromise;
            }
            idsPromise = fetchPart({ part: 'ids' }).then(function(data) {
                if (!data || !Array.isArray(data.ids) || data.ids.some(function(id) { return !Number.isInteger(id); })) {
                    idsPromise = null;
                    return $.Deferred().reject().promise();
                }
                allIds = data.ids;
                lastSaleId = allIds.reduce(function(maximum, id) { return Math.max(maximum, id); }, 0);
                return allIds;
            }, function(error) {
                idsPromise = null;
                return $.Deferred().reject(error).promise();
            });
            return idsPromise;
        }

        /** Loads the full-period totals independently from table paging. */
        function loadTotals() {
            if (totalsStarted) {
                return;
            }
            totalsStarted = true;
            $('#report_summary').html('<div class="report-loading-total print_hide" role="status" dir="' + messageDirection + '">' + spinnerMarkup(false) + '<span>' + language.totalsLoading + '</span></div>');
            fetchPart({ part: 'totals', last: lastSaleId }).done(function(data) {
                if (data && typeof data.html === 'string') {
                    $('#report_summary').html(data.html);
                    totalsRetry = null;
                } else {
                    showTotalsFailure();
                }
            }).fail(showTotalsFailure);
        }

        /** Shows the totals failure message with a retry button in the summary area. */
        function showTotalsFailure() {
            $('#report_summary').html('<div class="report-loading-total report-loading-error print_hide" role="status" dir="' + messageDirection + '"><span class="report-loading-failure">' + language.failed + '</span> <button type="button" class="btn btn-primary btn-sm report-loading-totals-retry">' + language.retry + '</button></div>');
            totalsRetry = function() {
                totalsStarted = false;
                loadTotals();
            };
        }

        /** Runs full-period searches and value reads one at a time, keeping only the newest pending table request. */
        function queuePageWish(wish) {
            queuedWish = wish;
            if (!periodRequestRunning) {
                runQueuedPageWish();
            }
        }

        /** Processes the newest queued search, sort values, and page rows. */
        function runQueuedPageWish() {
            if (!queuedWish) {
                return;
            }
            var wish = queuedWish;
            queuedWish = null;
            periodRequestRunning = true;
            ensureIds().then(function() {
                if (wish.token !== newestRequest) {
                    return null;
                }
                loadTotals();
                return prepareShownIds(wish);
            }).then(function(ids) {
                if (ids === null || wish.token !== newestRequest) {
                    return;
                }
                var parameters = wish.request.data || wish.request;
                var offset = Math.max(0, Number(parameters.offset) || 0);
                var limit = Math.max(1, Number(parameters.limit) || pageSize);
                var pageIds = ids.slice(offset, offset + limit);
                if (pageIds.length === 0) {
                    wish.request.success({ total: ids.length, rows: [] });
                    hidePageLoading();
                    $('#table_holder').attr('data-sales-loaded', 'true');
                    return;
                }
                fetchPart({ part: 'rows', ids: pageIds.join('-') }).done(function(data) {
                    if (wish.token !== newestRequest) {
                        return;
                    }
                    if (!data || !Array.isArray(data.rows) || data.rows.length !== pageIds.length) {
                        failPageWish(wish);
                        return;
                    }
                    wish.request.success({ total: ids.length, rows: data.rows });
                    hidePageLoading();
                    pageRetry = null;
                    $('#table_holder').attr('data-sales-loaded', 'true');
                }).fail(function() {
                    if (wish.token === newestRequest) {
                        failPageWish(wish);
                    }
                });
            }).fail(function() {
                if (wish.token === newestRequest) {
                    failPageWish(wish);
                }
            }).always(function() {
                periodRequestRunning = false;
                if (queuedWish) {
                    runQueuedPageWish();
                }
            });
        }

        /** Chooses default or searched ids, then applies the active sort to the whole matching list. */
        function prepareShownIds(wish) {
            var searchChanged = activeSearch !== wish.search;
            var sortChanged = activeSort !== wish.sort || activeOrder !== wish.order;
            var baseIds = searchChanged ? allIds.slice() : shownIds.slice();
            var searchPromise = $.Deferred().resolve(baseIds).promise();
            if (searchChanged && wish.search !== '') {
                searchPromise = fetchPart({ part: 'search', search: wish.search, last: lastSaleId }).then(function(data) {
                    if (!data || !Array.isArray(data.ids) || data.ids.some(function(id) { return !Number.isInteger(id); })) {
                        return $.Deferred().reject().promise();
                    }
                    return data.ids;
                });
            }
            return searchPromise.then(function(matchingIds) {
                if (!wish.sort || (!searchChanged && !sortChanged)) {
                    activeSearch = wish.search;
                    activeSort = wish.sort;
                    activeOrder = wish.order;
                    shownIds = matchingIds.slice();
                    return shownIds;
                }
                if (wish.sort === 'id') {
                    matchingIds = matchingIds.slice();
                    sortIds(matchingIds, 'id', wish.order, null);
                    activeSearch = wish.search;
                    activeSort = wish.sort;
                    activeOrder = wish.order;
                    shownIds = matchingIds;
                    return shownIds;
                }
                return ensureFieldValues(wish.sort).then(function(values) {
                    matchingIds = matchingIds.slice();
                    sortIds(matchingIds, wish.sort, wish.order, values);
                    activeSearch = wish.search;
                    activeSort = wish.sort;
                    activeOrder = wish.order;
                    shownIds = matchingIds;
                    return shownIds;
                });
            });
        }

        /** Fetches and caches formatted values used by one table sort column. */
        function ensureFieldValues(field) {
            if (valuesByField[field]) {
                return $.Deferred().resolve(valuesByField[field]).promise();
            }
            return fetchPart({ part: 'values', field: field, last: lastSaleId }).then(function(data) {
                if (!data || !data.values || typeof data.values !== 'object' || Array.isArray(data.values)) {
                    return $.Deferred().reject().promise();
                }
                valuesByField[field] = data.values;
                return data.values;
            });
        }

        /** Sorts sale ids by bootstrap-table's header sorter or its standard utility comparator. */
        function sortIds(ids, field, orderName, values) {
            var order = orderName === 'desc' ? -1 : 1;
            var tableOptions = $table.bootstrapTable('getOptions');
            var column = [].concat.apply([], tableOptions.columns || []).filter(function(item) { return item.field === field; })[0] || {};
            var utils = $.fn.bootstrapTable.utils;
            ids.sort(function(leftId, rightId) {
                // A sale that was deleted after the report was opened has no value any more, and stays in the list.
                var left = field === 'id' ? leftId : (values[leftId] === undefined ? '' : values[leftId]);
                var right = field === 'id' ? rightId : (values[rightId] === undefined ? '' : values[rightId]);
                if (tableOptions.escape) {
                    left = utils.escapeHTML(left);
                    right = utils.escapeHTML(right);
                }
                if (column.sorter) {
                    var sorter = typeof column.sorter === 'function' ? column.sorter : window[column.sorter];
                    if (typeof sorter === 'function') {
                        return order * sorter(left, right);
                    }
                }
                return utils.sort(left, right, order, tableOptions, 0, 0);
            });
        }

        /** Hides the rows of the page before after a failed page request, and keeps a retry for that exact wish. */
        function failPageWish(wish) {
            pageRetry = function() {
                var retry = $.extend({}, wish, { token: ++newestRequest });
                showPageLoading(false);
                queuePageWish(retry);
            };
            showPageLoading(true);
            if (!totalsStarted) {
                $('#report_summary').empty();
            }
        }

        /** Requests one table page and marks every older response stale. */
        function tableAjax(request) {
            var parameters = request.data || request;
            var wish = {
                token: ++newestRequest,
                request: request,
                search: parameters.search || '',
                sort: parameters.sort || '',
                order: parameters.order || 'asc'
            };
            pageRetry = null;
            showPageLoading(false);
            queuePageWish(wish);
        }

        /** Fetches the selected sale's nested line rows, with a retry inside its own detail area. */
        function loadSaleLines(index, row, $detail) {
            var saleId = Number(row.id);
            $detail.attr('dir', messageDirection).html('<div class="report-loading-line print_hide" role="status" dir="' + messageDirection + '">' + spinnerMarkup(true) + '<span>' + language.linesLoading + '</span></div>');
            fetchPart({ part: 'lines', sale_id: saleId }).done(function(data) {
                if (!$detail.closest('html').length) {
                    return;
                }
                if (!data || !Array.isArray(data.details) || !Array.isArray(data.rewards)) {
                    showLineFailure(saleId, $detail);
                    return;
                }
                $detail.removeAttr('dir').html('<table></table>');
                $detail.find('table').bootstrapTable({ columns: detailColumns, data: data.details });
                if (customerRewardEnable && data.rewards.length > 0) {
                    $detail.append('<table></table>');
                    $detail.find('table').last().bootstrapTable({ columns: rewardColumns, data: data.rewards });
                }
            }).fail(function() {
                showLineFailure(saleId, $detail);
            });
        }

        /** Shows a sale-line failure and retries the same line request. */
        function showLineFailure(saleId, $detail) {
            if (!$detail.closest('html').length) {
                return;
            }
            $detail.html('<div class="report-loading-line report-loading-error print_hide" role="status" dir="' + messageDirection + '"><span class="report-loading-failure">' + language.failed + '</span> <button type="button" class="btn btn-primary btn-sm report-loading-line-retry">' + language.retry + '</button></div>');
            $detail.find('.report-loading-line-retry').one('click', function() {
                loadSaleLines(0, { id: saleId }, $detail);
            });
        }

        /** Updates the export strip with its downloaded and total sale counts. */
        function updateExportProgress() {
            var state = exportState;
            if (!state) {
                return;
            }
            var formatNumber = function(value) { return new Intl.NumberFormat('en-US').format(value); };
            var countText = language.exportCount.replace('{0}', formatNumber(state.rows.length)).replace('{1}', formatNumber(state.ids.length));
            $('.report-loading-count').text(countText);
            $('.report-loading-bar span').css('width', (state.ids.length ? state.rows.length / state.ids.length * 100 : 100) + '%');
        }

        /** Starts a complete export, cancelling any earlier in-progress export. */
        function startExport(type) {
            cancelExport();
            var state = { sequence: ++exportSequence, type: type, ids: shownIds.slice(), offset: 0, rows: [] };
            exportState = state;
            $('#report-loading-export').prop('hidden', false).removeClass('report-loading-error');
            // The note says that the file has all sales of the period, which is not so for a search.
            $('#report-loading-export .report-loading-note').prop('hidden', activeSearch !== '');
            updateExportProgress();
            runExportBatch(state);
        }

        /** Fetches the next 500 export rows and pauses before continuing. */
        function runExportBatch(state) {
            if (!exportState || exportState.sequence !== state.sequence) {
                return;
            }
            if (state.offset >= state.ids.length) {
                buildExportTable(state);
                return;
            }
            var batch = state.ids.slice(state.offset, state.offset + 500);
            fetchPart({ part: 'rows', ids: batch.join('-') }).done(function(data) {
                if (!exportState || exportState.sequence !== state.sequence) {
                    return;
                }
                if (!data || !Array.isArray(data.rows) || data.rows.length !== batch.length) {
                    showExportFailure(state);
                    return;
                }
                state.rows = state.rows.concat(data.rows);
                state.offset += batch.length;
                updateExportProgress();
                window.setTimeout(function() { runExportBatch(state); }, state.offset < state.ids.length ? 250 : 0);
            }).fail(function() {
                if (exportState && exportState.sequence === state.sequence) {
                    showExportFailure(state);
                }
            });
        }

        /** Shows export failure controls that resume at the failed batch. */
        function showExportFailure(state) {
            $('#report-loading-export').addClass('report-loading-error');
            $('.report-loading-retry').off('click').one('click', function() {
                $('#report-loading-export').removeClass('report-loading-error');
                runExportBatch(state);
            });
        }

        /** Builds a visible off-screen client table and delegates file creation to bootstrap-table export. */
        function buildExportTable(state) {
            var exportColumns = $table.bootstrapTable('getVisibleColumns');
            var $offscreen = $('<div class="report-loading-offscreen" aria-hidden="true"><table class="table table-striped table-bordered"></table></div>').appendTo('body');
            exportTable = $offscreen.find('table');
            exportTable.bootstrapTable({
                columns: exportColumns,
                data: state.rows,
                stickyHeader: false,
                pagination: false,
                sortable: true,
                showColumns: false,
                showExport: false,
                exportDataType: 'basic',
                exportTypes: ['json', 'xml', 'csv', 'txt', 'sql', 'excel', 'pdf'],
                detailView: true,
                escape: true,
                search: false,
                exportOptions: {
                    onAfterSaveToFile: function() {
                        if (exportState && exportState.sequence === state.sequence) {
                            cancelExport();
                        } else {
                            $offscreen.remove();
                        }
                    }
                }
            });
            exportTable.data('bootstrap.table').exportTable({ type: state.type });
        }

        /** Stops the active export and hides its progress strip. */
        function cancelExport() {
            exportSequence++;
            exportState = null;
            if (exportTable) {
                exportTable.closest('.report-loading-offscreen').remove();
                exportTable = null;
            }
            $('#report-loading-export').prop('hidden', true).removeClass('report-loading-error');
        }

        /** Keeps changed or deleted sales from reusing stale values for future sorts. */
        function clearSortValues() {
            valuesByField = {};
        }

        /** Initializes dialog handlers after the visible page changes. */
        function initDialog() {
            table_support.submit_handler(<?= json_encode(site_url('reports/get_detailed_sales_row')) ?>);
            var originalSubmitHandler = table_support.handle_submit;
            table_support.handle_submit = function(resource, response) {
                if (response && response.success) {
                    clearSortValues();
                }
                return originalSubmitHandler.call(this, resource, response);
            };
            dialog_support.init('a.modal-dlg');
        }

        $table
            .addClass('table-striped')
            .addClass('table-bordered')
            .bootstrapTable({
                columns: columns,
                stickyHeader: true,
                pageSize: pageSize,
                pagination: true,
                sortable: true,
                showColumns: true,
                uniqueId: 'id',
                showExport: true,
                exportDataType: 'all',
                exportTypes: ['json', 'xml', 'csv', 'txt', 'sql', 'excel', 'pdf'],
                sidePagination: 'server',
                iconSize: 'sm',
                paginationVAlign: 'bottom',
                detailView: true,
                escape: true,
                search: true,
                ajax: tableAjax,
                customSort: function() {},
                onPageChange: initDialog,
                onPostBody: function() {
                    dialog_support.init('a.modal-dlg');
                    if ($table.closest('.fixed-table-container').children('.report-loading-page').length === 0 && $('#table_holder').attr('data-sales-loaded') !== 'true') {
                        showPageLoading(false);
                    }
                },
                onExpandRow: loadSaleLines
            });

        /** Overrides this instance's export method so export pages are complete before a file is created. */
        $table.data('bootstrap.table').exportTable = function(options) {
            startExport(options.type);
        };

        $('#report-loading-export').insertAfter($table.closest('.bootstrap-table').children('.fixed-table-toolbar'));
        initDialog();

        $(document).on('click', '.report-loading-page-retry', function() {
            if (pageRetry) {
                pageRetry();
            }
        });
        $(document).on('click', '.report-loading-totals-retry', function() {
            if (totalsRetry) {
                totalsRetry();
            }
        });
        $('.report-loading-cancel').on('click', function() { cancelExport(); });
    });
</script>

<?= view('partial/footer') ?>
