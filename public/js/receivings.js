(function($) {
    $(function() {
        var root = document.querySelector('.receivings-page');
        if (!root) {
            return;
        }
        var config;
        var queue = [];
        var inFlight = false;
        var requestCompleting = false;
        var stopped = false;
        var currentJob = null;
        var lastOp = 0;
        var finishRequested = false;
        var finishSubmitting = false;
        var cancelRequested = false;
        var modeSubmitRequested = false;
        var allowUnload = false;
        var moreOpen = root.getAttribute('data-mode') !== 'receive';
        var lineMoreOpen = {};
        var failedLines = {};
        var failedScans = {};
        var failedSmall = {};
        var lineGoneReason = '';
        var debounceTimers = {};
        var pendingDialogAction = { type: 'add' };
        var scanKeyState = null;
        var smallServerValues = {};
        var lastModeValues = {};
        var receivingRecoveryNoticeKey = 'ospos_receivings_recovery_notice';
        var $item = $('#item');

        try {
            config = JSON.parse(root.getAttribute('data-config') || '{}');
        } catch (error) {
            config = {};
        }

        config.urls = config.urls || {};
        config.messages = config.messages || {};

        var message = function(key) {
            return config.messages[key] || '';
        };

        var lineKey = function(line, itemId) {
            return String(line) + ':' + String(itemId);
        };

        var getCurrentRoot = function() {
            return document.querySelector('.receivings-page');
        };

        var getLineRow = function(line, itemId) {
            return $('.receiving-line').filter(function() {
                return this.getAttribute('data-line') === String(line)
                    && this.getAttribute('data-item-id') === String(itemId);
            }).first();
        };

        var getLineForm = function(line) {
            return document.getElementById('cart_' + line);
        };

        var getControl = function(form, name) {
            if (!form) {
                return null;
            }
            var rootNode = form;
            while (rootNode && rootNode.nodeType === 1
                && !(rootNode.classList && rootNode.classList.contains('receivings-page'))) {
                rootNode = rootNode.parentNode;
            }
            if (rootNode && rootNode !== getCurrentRoot() && form.id) {
                var associated = rootNode.querySelectorAll('[form="' + form.id + '"]');
                for (var a = 0; a < associated.length; a++) {
                    if (associated[a].name === name) {
                        return associated[a];
                    }
                }
            }
            if (!form.elements) {
                return null;
            }
            for (var i = 0; i < form.elements.length; i++) {
                if (form.elements[i].name === name) {
                    return form.elements[i];
                }
            }
            return null;
        };

        var controlValue = function(control) {
            if (!control) {
                return '';
            }
            if (control.type === 'checkbox' || control.type === 'radio') {
                return control.defaultChecked ? control.value : '';
            }
            if (control.tagName.toLowerCase() === 'select') {
                for (var i = 0; i < control.options.length; i++) {
                    if (control.options[i].defaultSelected) {
                        return control.options[i].value;
                    }
                }
                return control.options.length ? control.options[0].value : '';
            }
            return control.defaultValue;
        };

        var setControlServerValue = function(control, serverControl, preserveValue) {
            if (!control || !serverControl) {
                return;
            }
            if (control.tagName.toLowerCase() === 'select' && serverControl.tagName.toLowerCase() === 'select') {
                if (control.name === 'receiving_quantity') {
                    control.innerHTML = serverControl.innerHTML;
                }
                for (var i = 0; i < control.options.length; i++) {
                    var selected = false;
                    for (var j = 0; j < serverControl.options.length; j++) {
                        if (control.options[i].value === serverControl.options[j].value && serverControl.options[j].defaultSelected) {
                            selected = true;
                        }
                    }
                    control.options[i].defaultSelected = selected;
                    if (!preserveValue) {
                        control.options[i].selected = selected;
                    }
                }
                if (!preserveValue && $(control).hasClass('selectpicker')) {
                    $(control).selectpicker('refresh');
                }
                return;
            }
            if (control.type === 'checkbox' || control.type === 'radio') {
                control.defaultChecked = serverControl.defaultChecked;
                if (!preserveValue) {
                    control.checked = serverControl.defaultChecked;
                }
                return;
            }
            control.defaultValue = serverControl.defaultValue;
            if (!preserveValue) {
                control.value = serverControl.value;
            }
        };

        var hasPendingLineField = function(key, fieldName, exceptJob) {
            var state = failedLines[key];
            if (state && Object.prototype.hasOwnProperty.call(state.changes, fieldName)) {
                return true;
            }
            for (var i = 0; i < queue.length; i++) {
                var job = queue[i];
                if (job === exceptJob || job.type !== 'edit' || lineKey(job.line, job.itemId) !== key) {
                    continue;
                }
                if (Object.prototype.hasOwnProperty.call(job.changes, fieldName)) {
                    return true;
                }
            }
            return false;
        };

        var serverValuesForForm = function(form) {
            var result = {};
            if (!form || !form.elements) {
                return result;
            }
            for (var i = 0; i < form.elements.length; i++) {
                var element = form.elements[i];
                if (!element.name || element.disabled) {
                    continue;
                }
                result[element.name] = controlValue(element);
            }
            return result;
        };

        var buildEditPayload = function(job) {
            var key = lineKey(job.line, job.itemId);
            var form = getLineForm(job.line);
            var values = serverValuesForForm(form);
            var failed = failedLines[key];
            if (failed) {
                $.extend(values, failed.changes);
            }
            $.extend(values, job.changes);
            values.item_id = job.itemId;
            values.op = job.op;
            return values;
        };

        var readServerOp = function(element) {
            lastOp = Math.max(lastOp, parseInt(element.getAttribute('data-last-op'), 10) || 0);
        };

        var assignOp = function(job) {
            if (job.op) {
                return;
            }
            job.op = Math.max(new Date().getTime(), lastOp + 1);
            lastOp = job.op;
        };

        var readModeValues = function() {
            var form = document.getElementById('mode_form');
            var values = {};
            if (!form) {
                return values;
            }
            for (var i = 0; i < form.elements.length; i++) {
                var element = form.elements[i];
                if (['mode', 'stock_source', 'stock_destination'].indexOf(element.name) !== -1 && !element.disabled) {
                    values[element.name] = $(element).val();
                }
            }
            return values;
        };

        var setModeValues = function(values) {
            $.each(values, function(name, value) {
                var element = $('#mode_form [name="' + name + '"]')[0];
                if (element) {
                    $(element).val(value);
                    if ($(element).hasClass('selectpicker')) {
                        $(element).selectpicker('refresh');
                    }
                }
            });
        };

        // True while a newer choice for this field is waiting to be saved or has failed.
        var hasPendingSmall = function(field) {
            return !!failedSmall[field] || queue.some(function(job) {
                return job.type === 'small' && job.field === field;
            });
        };

        var syncFinishSupplier = function(value) {
            $('#finish_supplier_id').val(value || '');
        };

        var addRetryButton = function($target, action) {
            var $button = $('<button type="button" class="btn btn-link btn-xs receiving-retry" data-retry="1"></button>');
            $button.text(message('tryAgain'));
            if (action) {
                $button.attr('data-retry-kind', action.kind || 'queue');
                if (action.key) {
                    $button.attr('data-retry-key', action.key);
                }
            }
            $target.append(document.createTextNode(' ')).append($button);
        };

        var setLineStatus = function(line, itemId, text, kind, retry) {
            var $row = getLineRow(line, itemId);
            if (!$row.length) {
                return;
            }
            var $status = $row.find('[data-line-status]').first();
            $status.attr('role', kind === 'error' ? 'alert' : 'status')
                .attr('aria-live', kind === 'error' ? 'assertive' : 'polite');
            $status.empty().removeClass('receiving-error');
            $row.removeClass('receiving-line-unsaved');
            $row.find('[aria-invalid="true"]').removeAttr('aria-invalid');
            $('.receiving-line-more[data-line="' + line + '"][data-item-id="' + itemId + '"]').find('[aria-invalid="true"]').removeAttr('aria-invalid');
            if (text) {
                $status.text(text);
                if (kind === 'error') {
                    $status.addClass('receiving-error');
                    $row.addClass('receiving-line-unsaved');
                }
                if (retry) {
                    addRetryButton($status, retry);
                }
            }
        };

        var lineFields = function(key) {
            var split = key.split(':');
            var form = getLineForm(split[0]);
            var fields = {};
            if (!form || !form.elements) {
                return fields;
            }
            var names = ['price', 'quantity', 'receiving_quantity', 'discount', 'discount_type', 'free_quantity', 'description', 'serialnumber'];
            for (var i = 0; i < names.length; i++) {
                var control = getControl(form, names[i]);
                if (control) {
                    fields[names[i]] = control;
                }
            }
            return fields;
        };

        var syncQueueWarnings = function() {
            var lineKeys = {};
            $.each(failedLines, function(key) { lineKeys[key] = true; });
            $.each(failedSmall, function(key) { lineKeys['small:' + key] = true; });
            if (stopped && queue.length) {
                for (var i = 0; i < queue.length; i++) {
                    if (queue[i].type === 'edit') {
                        lineKeys[lineKey(queue[i].line, queue[i].itemId)] = true;
                    }
                }
            }

            var count = 0;
            $.each(lineKeys, function(key) {
                if (key.indexOf('small:') !== 0) {
                    count++;
                }
            });
            var $warning = $('.receiving-queue-warning');
            if (!$warning.length) {
                $warning = $('<div class="receiving-queue-warning" role="alert" aria-live="polite"></div>');
                $('.receiving-count').after($warning);
            }
            if (count > 0) {
                $warning.text(count === 1 ? '1 ' + message('lineNotSaved') : message('linesNotSaved').replace('{0}', count));
                if (stopped && queue.length && queue[0].type !== 'edit') {
                    addRetryButton($warning, { kind: 'queue' });
                }
                $warning.show();
            } else if (Object.keys(failedSmall).length > 0 || Object.keys(failedScans).length > 0) {
                $warning.text(message(stopped ? 'noAnswer' : 'notSaved'));
                if (stopped) {
                    addRetryButton($warning, { kind: 'queue' });
                } else if (Object.keys(failedSmall).length > 0) {
                    addRetryButton($warning, { kind: 'small', key: Object.keys(failedSmall)[0] });
                } else {
                    addRetryButton($warning, { kind: 'scan', key: Object.keys(failedScans)[0] });
                }
                $warning.show();
            } else if (stopped && queue.length) {
                $warning.text(message('noAnswer'));
                addRetryButton($warning, { kind: 'queue' });
                $warning.show();
            } else {
                $warning.empty().hide();
            }
        };

        var renderLineFailures = function() {
            if (stopped && queue.length && queue[0].type === 'add') {
                failedScans[queue[0].item] = { job: queue[0], noAnswer: true };
            }
            $.each(failedLines, function(key, failure) {
                var pieces = key.split(':');
                var fields = lineFields(key);
                var noAnswer = stopped && queue.some(function(job) {
                    return job.type === 'edit' && lineKey(job.line, job.itemId) === key;
                });
                var text = noAnswer ? message('noAnswer') : message('notSaved') + ': ' + failure.reason;
                setLineStatus(pieces[0], pieces[1], text, 'error', { kind: 'line', key: key });
                $.each(failure.changes, function(name) {
                    if (fields[name]) {
                        $(fields[name]).attr('aria-invalid', 'true');
                    }
                });
            });
            if (stopped) {
                for (var i = 0; i < queue.length; i++) {
                    var job = queue[i];
                    if (job.type !== 'edit') {
                        continue;
                    }
                    var key = lineKey(job.line, job.itemId);
                    var pieces = key.split(':');
                    var fields = lineFields(key);
                    setLineStatus(pieces[0], pieces[1], message('noAnswer'), 'error', { kind: 'queue' });
                    $.each(job.changes, function(name) {
                        if (fields[name]) {
                            $(fields[name]).attr('aria-invalid', 'true');
                        }
                    });
                }
            }

            var $scanNotice = $('.receiving-scan-notice');
            $scanNotice.empty();
            if (lineGoneReason) {
                $scanNotice.append($('<div class="receiving-error"></div>').text(lineGoneReason));
            }
            $.each(failedScans, function(code, failure) {
                var text = failure.noAnswer ? message('noAnswer') : message('notSaved') + ': ' + (failure.reason || message('notFound'));
                var $failure = $('<div class="receiving-error"></div>').text(text + ' ' + code);
                addRetryButton($failure, { kind: 'scan', key: code });
                // A scan without an answer may have been saved, so only a refused one can be removed.
                if (!failure.noAnswer) {
                    $('<button type="button" class="btn btn-link btn-xs receiving-scan-remove"></button>')
                        .text(message('remove'))
                        .attr({ 'data-scan': code, 'aria-label': message('remove') + ' ' + code })
                        .appendTo($failure);
                }
                $scanNotice.append($failure);
            });

            var $finishError = $('.receiving-finish-error');
            if (Object.keys(failedSmall).length > 0 && !$finishError.text()) {
                $finishError.text(message('notSaved'));
            } else if (!hasFailures() && ($finishError.text() === message('finishFailed') || $finishError.text() === message('notSaved'))) {
                $finishError.empty();
            }
            syncQueueWarnings();
        };

        // The server no longer has the line, so its change is forgotten and the reason shows until the next action.
        var forgetGoneLine = function(key, reason) {
            delete failedLines[key];
            lineGoneReason = reason;
            finishRequested = false;
            if (modeSubmitRequested) {
                modeSubmitRequested = false;
                setModeValues(lastModeValues);
            }
            if (!hasFailures()) {
                $('.receiving-finish-error').empty();
            }
        };

        var hideLineSaving = function(line, itemId) {
            var $row = getLineRow(line, itemId);
            var key = lineKey(line, itemId);
            if ($row.length && !failedLines[key] && !stopped) {
                $row.find('[data-line-status]').empty();
            }
        };

        var showLineSaving = function(job) {
            if (job.type !== 'edit') {
                return null;
            }
            return window.setTimeout(function() {
                var $row = getLineRow(job.line, job.itemId);
                if ($row.length && !failedLines[lineKey(job.line, job.itemId)]) {
                    $row.find('[data-line-status]').text(message('saving'));
                }
            }, 300);
        };

        var getPartial = function(response) {
            var parsed = $.parseHTML(response, document, false);
            if (!parsed) {
                return null;
            }
            var $response = $('<div>').append(parsed);
            var $partial = $response.find('.receivings-page').first();
            if ($partial.length !== 1 || !$partial.find('#register_wrapper').length || !$partial.find('#overall_sale').length) {
                return null;
            }
            return $partial;
        };

        var preservePageState = function() {
            var active = document.activeElement;
            var state = {
                activeId: active && active.id ? active.id : '',
                active: active,
                activeName: active && active.name ? active.name : '',
                activeForm: active && active.getAttribute ? active.getAttribute('form') : null,
                selectionStart: null,
                selectionEnd: null,
                scrollX: window.pageXOffset || document.documentElement.scrollLeft || 0,
                scrollY: window.pageYOffset || document.documentElement.scrollTop || 0,
                itemValue: $('#item').val() || '',
                paymentType: $('#payment_types').val(),
                amountTendered: $('#amount_tendered').val(),
                moreOpen: moreOpen,
                lineMore: $.extend({}, lineMoreOpen),
            };
            if (active && typeof active.selectionStart === 'number') {
                state.selectionStart = active.selectionStart;
                state.selectionEnd = active.selectionEnd;
            }
            return state;
        };

        var restoreFocusAndPage = function(state) {
            var target = state.active && state.active !== document.body && document.body.contains(state.active) ? state.active : null;
            if (!target && state.activeId) {
                target = document.getElementById(state.activeId);
            }
            if (!target && state.activeName) {
                target = document.querySelector('[name="' + state.activeName + '"]'
                    + (state.activeForm ? '[form="' + state.activeForm + '"]' : ''));
            }
            if (target && document.activeElement === target) {
                return;
            }
            if (target && document.activeElement !== target && typeof target.focus === 'function') {
                target.focus({ preventScroll: true });
            }
            if (target && state.selectionStart !== null && typeof target.setSelectionRange === 'function') {
                try {
                    target.setSelectionRange(state.selectionStart, state.selectionEnd);
                } catch (error) {
                    // Select controls do not support a text selection.
                }
            }
            window.scrollTo(state.scrollX, state.scrollY);
        };

        var syncLiveMarkup = function(current, server) {
            var currentNodes = current.querySelectorAll('[data-live]');
            for (var i = 0; i < currentNodes.length; i++) {
                var key = currentNodes[i].getAttribute('data-live');
                var candidates = server.querySelectorAll('[data-live="' + key + '"]');
                if (candidates.length) {
                    currentNodes[i].innerHTML = candidates[0].innerHTML;
                }
            }
        };

        var syncLine = function(serverRow, serverMore, job, $partial) {
            var line = serverRow.getAttribute('data-line');
            var itemId = serverRow.getAttribute('data-item-id');
            var key = lineKey(line, itemId);
            var $current = getLineRow(line, itemId);
            var currentRow = $current[0];
            var currentMore = document.getElementById('line_more_' + line);
            var serverForm = document.getElementById('cart_' + line);
            var otherForm = $partial.find('#cart_' + line)[0];
            var hadMoreOpen = !!(currentMore && !currentMore.hidden);

            if (!currentRow || !currentMore) {
                var newRow = serverRow.cloneNode(true);
                var newMore = serverMore.cloneNode(true);
                newMore.hidden = true;
                $('#cart_contents').append(newRow).append(newMore);
                currentRow = newRow;
                currentMore = newMore;
                if (!serverForm && otherForm) {
                    $('.receiving-line-forms').append(otherForm.cloneNode(true));
                    serverForm = document.getElementById('cart_' + line);
                }
            } else {
                syncLiveMarkup(currentRow, serverRow);
                syncLiveMarkup(currentMore, serverMore);
            }

            if (otherForm && serverForm) {
                var names = ['price', 'quantity', 'receiving_quantity', 'discount', 'discount_type', 'free_quantity', 'description', 'serialnumber', 'currency', 'location'];
                for (var i = 0; i < names.length; i++) {
                    var name = names[i];
                    var currentControl = getControl(serverForm, name);
                    var serverControl = getControl(otherForm, name);
                    if (!currentControl || !serverControl) {
                        continue;
                    }
                    var active = currentControl === document.activeElement;
                    var currentValue = currentControl.tagName.toLowerCase() === 'select' ? currentControl.value : currentControl.value;
                    var typing = active && currentValue !== controlValue(currentControl);
                    var preserve = hasPendingLineField(key, name, job) || typing;
                    var jobValue = job && job.type === 'edit' && lineKey(job.line, job.itemId) === key && Object.prototype.hasOwnProperty.call(job.changes, name)
                        ? String(job.changes[name])
                        : null;
                    var wasSentValue = jobValue !== null && String(currentValue) === jobValue;
                    var selectionStart = active && typeof currentControl.selectionStart === 'number' ? currentControl.selectionStart : null;
                    var selectionEnd = active && typeof currentControl.selectionEnd === 'number' ? currentControl.selectionEnd : null;
                    if (wasSentValue && !hasPendingLineField(key, name, job)) {
                        preserve = false;
                    }
                    setControlServerValue(currentControl, serverControl, preserve);
                    if (active && wasSentValue && !preserve && selectionStart !== null && typeof currentControl.setSelectionRange === 'function') {
                        var fullSelection = selectionStart === 0 && selectionEnd === jobValue.length;
                        try {
                            currentControl.setSelectionRange(fullSelection ? 0 : Math.min(selectionStart, currentControl.value.length), fullSelection ? currentControl.value.length : Math.min(selectionEnd, currentControl.value.length));
                        } catch (error) {
                            // The input type may not support selection.
                        }
                    }
                }
            }

            currentRow.setAttribute('data-line', line);
            currentRow.setAttribute('data-item-id', itemId);
            currentMore.setAttribute('data-item-id', itemId);
            if (serverMore) {
                currentMore.id = serverMore.id;
                currentMore.setAttribute('colspan', serverMore.getAttribute('colspan') || '');
            }
            var serverActions = serverRow.querySelectorAll('.receiving-icon-button');
            var currentActions = currentRow.querySelectorAll('.receiving-icon-button');
            for (var a = 0; a < Math.min(serverActions.length, currentActions.length); a++) {
                currentActions[a].setAttribute('aria-label', serverActions[a].getAttribute('aria-label') || '');
                currentActions[a].setAttribute('title', serverActions[a].getAttribute('title') || '');
                if (serverActions[a].href) {
                    currentActions[a].setAttribute('href', serverActions[a].getAttribute('href'));
                }
                if (serverActions[a].hasAttribute('data-item-id')) {
                    currentActions[a].setAttribute('data-item-id', itemId);
                }
            }
            currentMore.hidden = hadMoreOpen || lineMoreOpen[line] !== false ? false : true;
            if (lineMoreOpen[line] === undefined) {
                currentMore.hidden = true;
            }
            var toggle = currentRow.querySelector('.receiving-line-more-toggle');
            if (toggle) {
                toggle.setAttribute('aria-expanded', currentMore.hidden ? 'false' : 'true');
            }
        };

        var updateGlobalDisplays = function($partial) {
            var side = document.getElementById('overall_sale');
            var serverSide = $partial.find('#overall_sale')[0];
            if (side && serverSide) {
                var names = ['cart-count', 'subtotal-main', 'subtotal-other', 'vat-main', 'vat-other', 'total-due-main', 'total-due-other'];
                for (var i = 0; i < names.length; i++) {
                    var current = side.querySelector('[data-live="' + names[i] + '"]');
                    var updated = serverSide.querySelector('[data-live="' + names[i] + '"]');
                    if (current && updated) {
                        current.innerHTML = updated.innerHTML;
                    }
                }
                var change = side.querySelector('#receiving_change_due');
                var serverChange = serverSide.querySelector('#receiving_change_due');
                if (change && serverChange) {
                    change.setAttribute('data-currency', serverChange.getAttribute('data-currency'));
                    change.setAttribute('data-total-usd', serverChange.getAttribute('data-total-usd'));
                    change.setAttribute('data-total-lbp', serverChange.getAttribute('data-total-lbp'));
                    change.setAttribute('data-locale', serverChange.getAttribute('data-locale'));
                }
                var currentFinish = side.querySelector('.receiving-finish-form');
                var serverFinishForm = serverSide.querySelector('.receiving-finish-form');
                if (serverFinishForm && !currentFinish) {
                    side.appendChild(serverFinishForm.cloneNode(true));
                } else if (!serverFinishForm && currentFinish) {
                    currentFinish.parentNode.removeChild(currentFinish);
                }
            }
            var serverRoot = $partial[0];
            var currentRoot = getCurrentRoot();
            if (currentRoot && serverRoot) {
                currentRoot.setAttribute('data-mode', serverRoot.getAttribute('data-mode') || 'receive');
                currentRoot.setAttribute('data-currency', serverRoot.getAttribute('data-currency') || 'USD');
                currentRoot.setAttribute('data-op-status', serverRoot.getAttribute('data-op-status') || 'ok');
                currentRoot.setAttribute('data-message', serverRoot.getAttribute('data-message') || '');
                var configValue = serverRoot.getAttribute('data-config');
                if (configValue) {
                    currentRoot.setAttribute('data-config', configValue);
                    try {
                        config = JSON.parse(configValue);
                    } catch (error) {
                        // Keep the current messages and URLs if the response is malformed.
                    }
                }
            }
            var serverHeader = $partial.find('#register thead')[0];
            var currentHeader = document.querySelector('#register thead');
            if (serverHeader && currentHeader) {
                currentHeader.innerHTML = serverHeader.innerHTML;
            }
            var supplier = $partial.find('#receiving_supplier_id');
            if (supplier.length && !hasPendingSmall('supplier') && $('#receiving_supplier_id').length && document.activeElement !== document.getElementById('receiving_supplier_id')) {
                $('#receiving_supplier_id').val(supplier.val()).selectpicker('refresh');
                syncFinishSupplier(supplier.val());
                smallServerValues.supplier = supplier.val();
            }
            var currency = $partial.find('#receiving_currency');
            if (currency.length && $('#receiving_currency').length && document.activeElement !== document.getElementById('receiving_currency')) {
                $('#receiving_currency').val(currency.val());
            }
            var serverFinish = $partial.find('#finish_receiving_form');
            $.each(['comment', 'recv_reference', 'recv_print_after_sale'], function(index, fieldName) {
                var serverField = serverFinish.find('[name="' + fieldName + '"]')[0]
                    || $partial.find('[form="finish_receiving_form"][name="' + fieldName + '"]')[0];
                var currentField = document.querySelector('[name="' + fieldName + '"]');
                if (!serverField || !currentField || currentField === document.activeElement) {
                    return;
                }
                var fieldKey = fieldName === 'recv_reference' ? 'reference' : (fieldName === 'recv_print_after_sale' ? 'print' : 'comment');
                if (queue.some(function(job) { return job.type === 'small' && job.field === fieldKey; }) || failedSmall[fieldKey]) {
                    return;
                }
                if (fieldName === 'recv_print_after_sale') {
                    currentField.checked = serverField.defaultChecked;
                    smallServerValues.print = currentField.checked;
                } else {
                    currentField.value = serverField.value;
                    currentField.defaultValue = serverField.defaultValue;
                    smallServerValues[fieldKey] = serverField.value;
                }
            });
            if (serverRoot) {
                var serverMode = serverRoot.getAttribute('data-mode') || 'receive';
                if (lastModeValues.mode !== undefined) {
                    lastModeValues.mode = serverMode;
                }
                if (serverRoot.getAttribute('data-currency') && lastModeValues.currency !== undefined) {
                    lastModeValues.currency = serverRoot.getAttribute('data-currency');
                }
                var serverSource = $partial.find('#receiving_stock_source').val();
                var serverDestination = $partial.find('#receiving_stock_destination').val();
                if (serverSource !== undefined) {
                    lastModeValues.stock_source = serverSource;
                }
                if (serverDestination !== undefined) {
                    lastModeValues.stock_destination = serverDestination;
                }
            }
        };

        var reconcilePartial = function($partial, job, preservePayment) {
            var state = preservePageState();
            var pageRoot = getCurrentRoot();
            var $serverRows = $partial.find('#cart_contents > .receiving-line');
            var $tbody = $('#cart_contents');
            var currentKeys = {};
            $serverRows.each(function() {
                currentKeys[lineKey(this.getAttribute('data-line'), this.getAttribute('data-item-id'))] = true;
            });

            $.each(Object.keys(failedLines), function(index, key) {
                if (!currentKeys[key]) {
                    forgetGoneLine(key, message('changedLine'));
                }
            });

            $tbody.find('.receiving-line').each(function() {
                var key = lineKey(this.getAttribute('data-line'), this.getAttribute('data-item-id'));
                if (!currentKeys[key]) {
                    var line = this.getAttribute('data-line');
                    var more = document.getElementById('line_more_' + line);
                    this.parentNode.removeChild(this);
                    if (more && more.parentNode) {
                        more.parentNode.removeChild(more);
                    }
                    var form = document.getElementById('cart_' + line);
                    if (form && form.parentNode) {
                        form.parentNode.removeChild(form);
                    }
                }
            });

            var nextPlace = $tbody.children('.receiving-line')[0] || null;
            $serverRows.each(function() {
                var line = this.getAttribute('data-line');
                var more = $partial.find('#line_more_' + line)[0];
                if (more) {
                    syncLine(this, more, job, $partial);
                    var currentRow = getLineRow(line, this.getAttribute('data-item-id'))[0];
                    var currentMore = document.getElementById('line_more_' + line);
                    if (currentRow && currentMore) {
                        if (currentRow === nextPlace) {
                            nextPlace = currentMore.nextElementSibling;
                        } else {
                            $tbody[0].insertBefore(currentRow, nextPlace);
                            $tbody[0].insertBefore(currentMore, nextPlace);
                        }
                    }
                }
            });

            $tbody.find('.receiving-empty-row').remove();
            if (!$serverRows.length) {
                var empty = $partial.find('#cart_contents > .receiving-empty-row').clone();
                if (empty.length) {
                    $tbody.append(empty);
                }
            }

            updateGlobalDisplays($partial);
            var serverRegister = $partial.find('#register_wrapper')[0];
            var currentRegister = document.getElementById('register_wrapper');
            if (serverRegister && currentRegister) {
                var serverBanner = $partial.find('.receiving-return-banner')[0];
                var currentBanner = document.querySelector('.receivings-page > .receiving-return-banner');
                if (serverBanner && currentBanner) {
                    currentBanner.innerHTML = serverBanner.innerHTML;
                } else if (serverBanner && !currentBanner) {
                    pageRoot.insertBefore(serverBanner.cloneNode(true), currentRegister);
                } else if (!serverBanner && currentBanner) {
                    currentBanner.parentNode.removeChild(currentBanner);
                }
                var serverModeForm = serverRegister.querySelector('#mode_form');
                var modeForm = currentRegister.querySelector('#mode_form');
                if (serverModeForm && modeForm && !modeSubmitRequested) {
                    ['mode', 'stock_source', 'stock_destination'].forEach(function(name) {
                        var source = serverModeForm.querySelector('[name="' + name + '"]');
                        var target = modeForm.querySelector('[name="' + name + '"]');
                        if (source && target && target !== document.activeElement) {
                            $(target).val($(source).val());
                        }
                    });
                }
            }

            $('#receiving_more').prop('hidden', !moreOpen);
            $('.receiving-more-toggle').attr('aria-expanded', moreOpen ? 'true' : 'false');
            $('.receiving-more-label').text(message(moreOpen ? 'less' : 'more'));
            if (preservePayment) {
                if (state.paymentType !== undefined && $('#payment_types').length) {
                    $('#payment_types').val(state.paymentType);
                    if ($('#payment_types').hasClass('selectpicker')) {
                        $('#payment_types').selectpicker('refresh');
                    }
                }
                if (state.amountTendered !== undefined && $('#amount_tendered').length) {
                    $('#amount_tendered').val(state.amountTendered);
                }
            }
            if ($('#item').length) {
                $('#item').val(state.itemValue);
            }
            updateReceivingChangeDue();
            restoreFocusAndPage(state);
            bindSelectPickers();
            bindReceivingHandlers();
            renderLineFailures();
        };

        var recoverReceiving = function() {
            try {
                window.sessionStorage.setItem(receivingRecoveryNoticeKey, message('reloaded'));
            } catch (error) {
                // The page can still be recovered when session storage is disabled.
            }
            allowUnload = true;
            window.location.reload();
        };

        var showRecoveryNotice = function() {
            try {
                var notice = window.sessionStorage.getItem(receivingRecoveryNoticeKey);
                if (notice) {
                    window.sessionStorage.removeItem(receivingRecoveryNoticeKey);
                    $('.receiving-scan-notice').text(notice);
                }
            } catch (error) {
                // Ignore browsers with storage disabled.
            }
        };

        var isExpectedLogin = function(xhr) {
            if (xhr && xhr.getResponseHeader && xhr.getResponseHeader('X-OSPOS-Login-Required') === '1') {
                allowUnload = true;
                return true;
            }
            return !!window.loginRedirectStarted;
        };

        var editFailure = function(job, reason) {
            var key = lineKey(job.line, job.itemId);
            var failed = failedLines[key] || { changes: {}, reason: reason || '' };
            $.extend(failed.changes, job.changes);
            failed.reason = reason || failed.reason;
            failedLines[key] = failed;
            setLineStatus(job.line, job.itemId, message('notSaved') + ': ' + failed.reason, 'error', { kind: 'line', key: key });
            var fields = lineFields(key);
            $.each(failed.changes, function(name) {
                if (fields[name]) {
                    $(fields[name]).attr('aria-invalid', 'true');
                }
            });
            finishRequested = false;
            $('.receiving-finish-error').text(message('finishFailed'));
        };

        var clearFailedLine = function(job) {
            var key = lineKey(job.line, job.itemId);
            delete failedLines[key];
            hideLineSaving(job.line, job.itemId);
            setLineStatus(job.line, job.itemId, '', '', null);
        };

        var showScanResult = function(job, $partial) {
            if (!job.before) {
                return;
            }
            var $rows = $partial.find('#cart_contents > .receiving-line');
            var result = null;
            $rows.each(function() {
                var key = lineKey(this.getAttribute('data-line'), this.getAttribute('data-item-id'));
                var previous = job.before[key];
                if (!previous) {
                    result = { label: message('added'), name: $(this).find('.receiving-item-name').text() };
                    return false;
                }
                var serverForm = $partial.find('#cart_' + this.getAttribute('data-line'))[0];
                var serverQty = getControl(serverForm, 'quantity');
                if (serverQty && Math.abs(parseFloat(serverQty.value)) > Math.abs(parseFloat(previous.quantity))) {
                    result = { label: message('quantityRaised'), name: $(this).find('.receiving-item-name').text() };
                    return false;
                }
            });
            if (result) {
                // Scans that failed stay listed below the result.
                $('.receiving-scan-notice').prepend($('<div></div>').text(result.label + ': ' + result.name));
            }
        };

        var snapshotCart = function() {
            var snapshot = {};
            $('.receiving-line').each(function() {
                var line = this.getAttribute('data-line');
                var itemId = this.getAttribute('data-item-id');
                var quantity = getControl(document.getElementById('cart_' + line), 'quantity');
                snapshot[lineKey(line, itemId)] = { quantity: quantity ? quantity.value : '0' };
            });
            return snapshot;
        };

        var syncSmallField = function(job, $partial) {
            delete failedSmall[job.field];
            if (job.field === 'supplier') {
                if (hasPendingSmall('supplier')) {
                    return;
                }
                var serverSupplier = $partial.find('#receiving_supplier_id');
                if (serverSupplier.length && $('#receiving_supplier_id').length) {
                    $('#receiving_supplier_id').val(serverSupplier.val());
                    if ($('#receiving_supplier_id').hasClass('selectpicker')) {
                        $('#receiving_supplier_id').selectpicker('refresh');
                    }
                    syncFinishSupplier(serverSupplier.val());
                }
            } else if (job.field === 'comment' || job.field === 'reference') {
                smallServerValues[job.field] = job.value;
            } else if (job.field === 'print') {
                smallServerValues.print = !!job.value;
            }
        };

        var rebuildForCurrency = function($partial, job) {
            var state = preservePageState();
            var requestedMode = modeSubmitRequested ? readModeValues() : null;
            var typed = {
                comment: $('#comment').val(),
                reference: $('#recv_reference').val(),
                supplier: $('#receiving_supplier_id').val(),
                print: $('#recv_print_after_sale').is(':checked'),
            };
            var nextRegister = $partial.find('#register_wrapper').first();
            var nextSale = $partial.find('#overall_sale').first();
            if (!nextRegister.length || !nextSale.length) {
                recoverReceiving();
                return;
            }
            $('#register_wrapper').replaceWith(nextRegister);
            $('#overall_sale').replaceWith(nextSale);
            root = getCurrentRoot();
            if (root) {
                root.setAttribute('data-mode', $partial.attr('data-mode') || 'receive');
                root.setAttribute('data-currency', $partial.attr('data-currency') || job.currency);
                root.setAttribute('data-message', $partial.attr('data-message') || '');
                root.setAttribute('data-op-status', $partial.attr('data-op-status') || 'ok');
                root.setAttribute('data-config', $partial.attr('data-config') || '{}');
                try {
                    config = JSON.parse(root.getAttribute('data-config'));
                } catch (error) {
                    // Use the prior URL and message table if parsing fails.
                }
            }
            if (state.paymentType !== undefined && $('#payment_types').length) {
                $('#payment_types').val(state.paymentType);
                if ($('#payment_types').hasClass('selectpicker')) {
                    $('#payment_types').selectpicker('refresh');
                }
            }
            if (state.itemValue !== undefined) {
                $('#item').val(state.itemValue);
            }
            lineMoreOpen = state.lineMore;
            moreOpen = state.moreOpen;
            $('#receiving_more').prop('hidden', !moreOpen);
            $('.receiving-more-toggle').attr('aria-expanded', moreOpen ? 'true' : 'false');
            $('.receiving-more-label').text(message(moreOpen ? 'less' : 'more'));
            $('.receiving-line-more').each(function() {
                var line = this.getAttribute('data-line');
                this.hidden = lineMoreOpen[line] !== true;
                var toggle = document.querySelector('.receiving-line-more-toggle[data-line="' + line + '"]');
                if (toggle) {
                    toggle.setAttribute('aria-expanded', this.hidden ? 'false' : 'true');
                }
            });
            bindSelectPickers();
            bindReceivingHandlers();
            lastModeValues = readModeValues();
            if (requestedMode) {
                setModeValues(requestedMode);
            }
            // Text typed or choices made while the currency was changing stay on the page and are saved next.
            if (typed.comment !== undefined) {
                $('#comment').val(typed.comment);
            }
            if (typed.reference !== undefined) {
                $('#recv_reference').val(typed.reference);
            }
            if (typed.supplier !== undefined && hasPendingSmall('supplier')) {
                $('#receiving_supplier_id').val(typed.supplier).selectpicker('refresh');
                syncFinishSupplier(typed.supplier);
            }
            if (hasPendingSmall('print')) {
                $('#recv_print_after_sale').prop('checked', typed.print);
            }
            updateReceivingChangeDue();
            restoreFocusAndPage(state);
            $('.receiving-table-scroll, #register').removeAttr('inert');
            $(document.getElementById('register')).prop('inert', false);
            if (job.paymentChangedAfterSend && $('#amount_tendered').length) {
                $('#amount_tendered').val(job.latestTendered);
            }
        };

        var handleSuccess = function(job, response) {
            var $partial = getPartial(response);
            if (!$partial) {
                recoverReceiving();
                return;
            }

            readServerOp($partial[0]);
            var status = $partial.attr('data-op-status') || 'ok';
            var reason = $partial.attr('data-message') || message('failedPermission');
            if (status === 'stale' && job.type === 'edit') {
                job.staleRetries = (job.staleRetries || 0) + 1;
                if (job.staleRetries <= 3) {
                    job.op = null;
                    assignOp(job);
                    inFlight = false;
                    currentJob = null;
                    runQueue();
                    return;
                }
                if (queue[0] === job) {
                    queue.shift();
                }
                editFailure(job, message('currencyRetry'));
                inFlight = false;
                currentJob = null;
                stopped = false;
                renderLineFailures();
                if (queue.length) {
                    runQueue();
                }
                return;
            }

            if (status === 'error') {
                // The server answered, so "Try again" must count as a new operation.
                job.op = null;
                var lineGone = (job.type === 'edit' || job.type === 'delete')
                    && !$partial.find('#cart_contents > .receiving-line').filter(function() {
                        return lineKey(this.getAttribute('data-line'), this.getAttribute('data-item-id')) === lineKey(job.line, job.itemId);
                    }).length;
                if (lineGone) {
                    if (queue[0] === job) {
                        queue.shift();
                    }
                    forgetGoneLine(lineKey(job.line, job.itemId), reason);
                } else if (job.type === 'edit') {
                    if (queue[0] === job) {
                        queue.shift();
                    }
                    editFailure(job, reason);
                } else if (job.type === 'add') {
                    if (queue[0] === job) {
                        queue.shift();
                    }
                    failedScans[job.item] = { job: job, reason: reason, noAnswer: false };
                    finishRequested = false;
                    $('.receiving-finish-error').text(message('finishFailed'));
                } else if (job.type === 'small') {
                    if (queue[0] === job) {
                        queue.shift();
                    }
                    failedSmall[job.field] = { job: job, reason: reason };
                    finishRequested = false;
                    $('.receiving-finish-error').text(message('finishFailed'));
                } else {
                    if (queue[0] === job) {
                        queue.shift();
                    }
                    failedSmall[job.type] = { job: job, reason: reason };
                    finishRequested = false;
                    $('.receiving-finish-error').text(message('finishFailed'));
                }
                if (job.type === 'currency') {
                    $('#register').prop('inert', false).removeAttr('inert');
                    $('#receiving_currency').val(root.getAttribute('data-currency') || 'USD');
                }
                reconcilePartial($partial, null, false);
                inFlight = false;
                currentJob = null;
                stopped = false;
                renderLineFailures();
                if (queue.length) {
                    runQueue();
                } else {
                    maybeFinish();
                }
                return;
            }

            if (queue[0] === job) {
                queue.shift();
            }
            inFlight = false;
            currentJob = null;
            stopped = false;
            if (job.type === 'edit') {
                clearFailedLine(job);
            } else if (job.type === 'delete') {
                var deletedKey = lineKey(job.line, job.itemId);
                delete failedLines[deletedKey];
                delete lineMoreOpen[job.line];
            } else if (job.type === 'small') {
                syncSmallField(job, $partial);
            } else if (job.type === 'currency') {
                rebuildForCurrency($partial, job);
            }

            if (job.type === 'add') {
                delete failedScans[job.item];
            }
            if (job.type !== 'currency') {
                reconcilePartial($partial, job.type === 'edit' ? job : null, false);
            }
            renderLineFailures();
            if (job.type === 'add') {
                showScanResult(job, $partial);
            }
            if (job.type === 'currency') {
                $('#register').prop('inert', false).removeAttr('inert');
            }
            if (queue.length) {
                runQueue();
            } else {
                maybeFinish();
            }
        };

        var markNoAnswer = function(job, xhr) {
            if (isExpectedLogin(xhr)) {
                allowUnload = true;
                stopped = true;
                inFlight = false;
                currentJob = null;
                return;
            }
            if (cancelRequested) {
                inFlight = false;
                currentJob = null;
                return;
            }
            inFlight = false;
            currentJob = null;
            stopped = true;
            finishRequested = false;
            $('.receiving-finish-error').text(message('finishFailed'));
            renderLineFailures();
        };

        var requestForJob = function(job) {
            var method = 'POST';
            var url = '';
            var data = {};
            if (job.type === 'add') {
                assignOp(job);
                if (!job.before) {
                    job.before = snapshotCart();
                }
                url = config.urls.add;
                data = { item: job.item, supplier_id: $('#receiving_supplier_id').val() || '', op: job.op };
            } else if (job.type === 'edit') {
                assignOp(job);
                url = config.urls.edit + encodeURIComponent(job.line);
                data = buildEditPayload(job);
            } else if (job.type === 'delete') {
                assignOp(job);
                method = 'GET';
                url = config.urls.delete + encodeURIComponent(job.line) + '?op=' + encodeURIComponent(job.op) + '&item_id=' + encodeURIComponent(job.itemId);
            } else if (job.type === 'refresh') {
                assignOp(job);
                url = config.urls.refresh;
                data = {
                    item_id: job.itemId,
                    supplier_id: $('#receiving_supplier_id').val() || '',
                    comment: $('#comment').val() || '',
                    recv_reference: $('#recv_reference').val() || '',
                    op: job.op,
                };
            } else if (job.type === 'currency') {
                assignOp(job);
                url = config.urls.currency;
                job.latestTendered = $('#amount_tendered').val() || '';
                job.paymentChangedAfterSend = false;
                data = {
                    currency: job.currency,
                    supplier_id: $('#receiving_supplier_id').val() || '',
                    amount_tendered: job.latestTendered,
                    comment: $('#comment').val() || '',
                    recv_reference: $('#recv_reference').val() || '',
                    op: job.op,
                };
            } else if (job.type === 'small') {
                url = config.urls[job.field];
                if (job.field === 'supplier') {
                    data = { supplier_id: job.value };
                } else if (job.field === 'comment') {
                    data = { comment: job.value };
                } else if (job.field === 'reference') {
                    data = { recv_reference: job.value };
                } else if (job.field === 'print') {
                    data = job.value ? { recv_print_after_sale: 1 } : {};
                }
            }
            return { url: url, method: method, data: data };
        };

        // A value that failed was typed in the current currency, so the currency must stay.
        var refuseCurrency = function() {
            $('#register').prop('inert', false).removeAttr('inert');
            $('#receiving_currency').val(getCurrentRoot().getAttribute('data-currency') || 'USD');
            finishRequested = false;
            $('.receiving-finish-error').text(message('finishFailed'));
            focusFirstFailure();
        };

        var runQueue = function() {
            if (inFlight || requestCompleting || stopped || !queue.length || cancelRequested) {
                if (!inFlight && !queue.length) {
                    maybeFinish();
                }
                return;
            }
            var job = queue[0];
            if (job.type === 'currency' && Object.keys(failedLines).length > 0) {
                queue.shift();
                refuseCurrency();
                runQueue();
                return;
            }
            var request = requestForJob(job);
            inFlight = true;
            requestCompleting = true;
            currentJob = job;
            job.inFlight = true;
            var savingTimer = showLineSaving(job);
            $.ajax({
                url: request.url,
                type: request.method,
                data: request.data,
                dataType: 'html',
                timeout: 10000,
                success: function(response) {
                    window.clearTimeout(savingTimer);
                    handleSuccess(job, response);
                },
                error: function(xhr) {
                    window.clearTimeout(savingTimer);
                    markNoAnswer(job, xhr);
                },
                complete: function() {
                    job.inFlight = false;
                    hideLineSaving(job.line, job.itemId);
                    requestCompleting = false;
                    if (cancelRequested) {
                        inFlight = false;
                        currentJob = null;
                        submitCancel();
                    } else if (!stopped && !inFlight) {
                        if (modeSubmitRequested && queue.length === 0) {
                            if (hasFailures()) {
                                modeSubmitRequested = false;
                                $('.receiving-finish-error').text(message('finishFailed'));
                                setModeValues(lastModeValues);
                            } else {
                                submitModeChange();
                            }
                        } else if (queue.length) {
                            runQueue();
                        } else {
                            maybeFinish();
                        }
                    }
                },
            });
        };

        var enqueueEdit = function(line, itemId, fieldName, value) {
            var key = lineKey(line, itemId);
            var fieldValues = lineFields(key);
            var control = fieldValues[fieldName];
            if (!control || !getLineForm(line)) {
                return;
            }
            var stringValue = String(value);
            var pendingValue;
            for (var i = queue.length - 1; i >= 0; i--) {
                var job = queue[i];
                if (job.type === 'edit' && lineKey(job.line, job.itemId) === key
                    && Object.prototype.hasOwnProperty.call(job.changes, fieldName)) {
                    pendingValue = String(job.changes[fieldName]);
                    break;
                }
            }
            if (pendingValue === stringValue) {
                return;
            }
            if (stringValue === String(controlValue(control)) && !hasPendingLineField(key, fieldName, null)) {
                return;
            }
            lineGoneReason = '';
            var last = queue.length ? queue[queue.length - 1] : null;
            if (last && !last.inFlight && last.type === 'edit' && lineKey(last.line, last.itemId) === key) {
                last.changes[fieldName] = stringValue;
                last.op = null;
            } else {
                var changes = {};
                changes[fieldName] = stringValue;
                queue.push({ type: 'edit', line: String(line), itemId: String(itemId), changes: changes, staleRetries: 0 });
            }
            runQueue();
        };

        var enqueueSmall = function(field, value) {
            lineGoneReason = '';
            var lastIndex = queue.length - 1;
            for (var i = lastIndex; i >= (inFlight ? 1 : 0); i--) {
                if (queue[i].type === 'small' && queue[i].field === field) {
                    queue[i].value = value;
                    runQueue();
                    return;
                }
            }
            queue.push({ type: 'small', field: field, value: value });
            runQueue();
        };

        var flushSmallField = function(field) {
            if (debounceTimers[field]) {
                window.clearTimeout(debounceTimers[field]);
                delete debounceTimers[field];
            }
            var value;
            if (field === 'comment') {
                value = $('#comment').val() || '';
            } else if (field === 'reference') {
                value = $('#recv_reference').val() || '';
            } else if (field === 'supplier') {
                value = $('#receiving_supplier_id').val() || '';
            } else if (field === 'print') {
                value = $('#recv_print_after_sale').is(':checked');
            } else {
                return;
            }
            if (String(value) === String(smallServerValues[field])) {
                return;
            }
            enqueueSmall(field, value);
        };

        var flushSmallFields = function(includePrint) {
            flushSmallField('comment');
            flushSmallField('reference');
            flushSmallField('supplier');
            if (includePrint) {
                flushSmallField('print');
            }
        };

        var enqueueScan = function(item) {
            var code = String(item || '').trim();
            if (!code) {
                return;
            }
            lineGoneReason = '';
            queue.push({ type: 'add', item: code, op: null, before: null });
            delete failedScans[code];
            $('#item').val('');
            if ($('#item').data('ui-autocomplete')) {
                $('#item').autocomplete('close');
            }
            runQueue();
        };

        var enqueueRefresh = function(itemId) {
            if (!itemId) {
                return;
            }
            lineGoneReason = '';
            queue.push({ type: 'refresh', itemId: String(itemId) });
            runQueue();
        };

        var enqueueDelete = function(line, itemId) {
            var key = lineKey(line, itemId);
            var stoppedHeadDropped = stopped && queue.length && queue[0].type === 'edit'
                && lineKey(queue[0].line, queue[0].itemId) === key;
            var next = [];
            for (var i = 0; i < queue.length; i++) {
                var job = queue[i];
                var active = inFlight && job === currentJob;
                if (!active && job.type === 'edit' && lineKey(job.line, job.itemId) === key) {
                    continue;
                }
                next.push(job);
            }
            queue = next;
            delete failedLines[key];
            lineGoneReason = '';
            $('.receiving-line[data-line="' + line + '"][data-item-id="' + itemId + '"]').removeClass('receiving-line-unsaved').find('[aria-invalid="true"]').removeAttr('aria-invalid');
            setLineStatus(line, itemId, '', '', null);
            queue.push({ type: 'delete', line: String(line), itemId: String(itemId) });
            if (stoppedHeadDropped) {
                stopped = false;
                inFlight = false;
                currentJob = null;
            }
            runQueue();
        };

        var enqueueCurrency = function(currency) {
            if (hasFailures()) {
                refuseCurrency();
                return;
            }
            lineGoneReason = '';
            flushSmallFields(false);
            $('#register').prop('inert', true).attr('inert', '');
            queue.push({ type: 'currency', currency: currency });
            runQueue();
        };

        var hasFailures = function() {
            return Object.keys(failedLines).length > 0 || Object.keys(failedScans).length > 0
                || Object.keys(failedSmall).length > 0 || stopped;
        };

        var focusFirstFailure = function() {
            var key = Object.keys(failedLines)[0];
            if (key) {
                var fields = lineFields(key);
                var control = null;
                $.each(failedLines[key].changes, function(name) {
                    if (!control && fields[name]) {
                        control = fields[name];
                    }
                });
                if (control) {
                    control.focus();
                    if (control.select) {
                        control.select();
                    }
                    return;
                }
            }
            if (stopped && queue.length && queue[0].type === 'edit') {
                var failedControl = getControl(getLineForm(queue[0].line), 'quantity');
                if (failedControl) {
                    failedControl.focus();
                    return;
                }
            }
            if (Object.keys(failedScans).length) {
                $('#item').focus();
            }
        };

        var submitFinish = function() {
            var form = document.getElementById('finish_receiving_form');
            if (!form || finishSubmitting) {
                return;
            }
            finishSubmitting = true;
            finishRequested = false;
            allowUnload = true;
            if (form.requestSubmit) {
                form.requestSubmit();
            } else {
                HTMLFormElement.prototype.submit.call(form);
            }
        };

        var maybeFinish = function() {
            if (!finishRequested || inFlight || queue.length || stopped) {
                return;
            }
            if (hasFailures()) {
                finishRequested = false;
                $('.receiving-finish-error').text(message('finishFailed'));
                focusFirstFailure();
                return;
            }
            if (String($('#item').val() || '').trim() !== '') {
                $('.receiving-finish-error').text(message('finishScanPending'));
                return;
            }
            $('.receiving-finish-error').empty();
            submitFinish();
        };

        var requestFinish = function() {
            if (finishSubmitting || finishRequested) {
                return;
            }
            finishRequested = true;
            $('.receiving-finish-error').text(message('finishWaiting'));
            flushSmallFields(true);
            if (hasFailures()) {
                finishRequested = false;
                $('.receiving-finish-error').text(message('finishFailed'));
                focusFirstFailure();
                return;
            }
            runQueue();
            maybeFinish();
        };

        var submitCancel = function() {
            if (!cancelRequested) {
                return;
            }
            var form = document.getElementById('finish_receiving_form');
            if (!form) {
                return;
            }
            cancelRequested = false;
            finishSubmitting = true;
            allowUnload = true;
            form.setAttribute('action', config.urls.mode.replace(/changeMode$/, 'cancelReceiving'));
            if (form.requestSubmit) {
                form.requestSubmit();
            } else {
                HTMLFormElement.prototype.submit.call(form);
            }
        };

        var requestCancel = function() {
            if (!window.confirm(message('confirmCancel'))) {
                return;
            }
            finishRequested = false;
            modeSubmitRequested = false;
            failedLines = {};
            failedScans = {};
            failedSmall = {};
            debounceTimers = {};
            if (inFlight && currentJob) {
                queue = [currentJob];
                cancelRequested = true;
                return;
            }
            queue = [];
            stopped = false;
            cancelRequested = true;
            submitCancel();
        };

        var submitModeChange = function() {
            var form = document.getElementById('mode_form');
            if (!form || hasFailures() || queue.length || inFlight) {
                return;
            }
            modeSubmitRequested = false;
            allowUnload = true;
            HTMLFormElement.prototype.submit.call(form);
        };

        var requestModeChange = function() {
            if (hasFailures()) {
                $('.receiving-finish-error').text(message('finishFailed'));
                setModeValues(lastModeValues);
                focusFirstFailure();
                return;
            }
            modeSubmitRequested = true;
            flushSmallFields(false);
            runQueue();
            if (!inFlight && queue.length === 0) {
                if (hasFailures()) {
                    modeSubmitRequested = false;
                    $('.receiving-finish-error').text(message('finishFailed'));
                    setModeValues(lastModeValues);
                    return;
                }
                submitModeChange();
            }
        };

        var updateReceivingChangeDue = function() {
            var change = document.getElementById('receiving_change_due');
            if (!change) {
                return;
            }
            var tender = String($('#amount_tendered').val() || '').replace(/[٠-٩]/g, function(digit) {
                return String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit));
            }).replace(/[۰-۹]/g, function(digit) {
                return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit));
            }).replace(/[٬,\s\u00a0\u202f]/g, '').replace(/[٫]/g, '.').replace(/[^0-9.+-]/g, '');
            var tendered = parseFloat(tender);
            if (!isFinite(tendered)) {
                change.textContent = '';
                return;
            }
            var currency = change.getAttribute('data-currency') || 'USD';
            var total = parseFloat(currency === 'LBP' ? change.getAttribute('data-total-lbp') : change.getAttribute('data-total-usd')) || 0;
            var amount = tendered - total;
            try {
                change.textContent = currency === 'LBP'
                    ? new Intl.NumberFormat(config.numberLocale || 'en-US', { maximumFractionDigits: 0 }).format(Math.round(amount)) + ' LL'
                    : new Intl.NumberFormat(config.numberLocale || 'en-US', { style: 'currency', currency: 'USD' }).format(amount);
            } catch (error) {
                change.textContent = currency === 'LBP' ? Math.round(amount) + ' LL' : '$' + amount.toFixed(2);
            }
        };

        var bindSelectPickers = function() {
            $('.receivings-page .selectpicker').each(function() {
                if (!$(this).data('selectpicker')) {
                    $(this).selectpicker();
                }
            });
        };

        var bindReceivingHandlers = function() {
            bindSelectPickers();
            $('#receiving_more').prop('hidden', !moreOpen);
            $('.receiving-more-toggle').attr('aria-expanded', moreOpen ? 'true' : 'false');

            if ($('#item').length && !$('#item').data('ui-autocomplete')) {
                $('#item').autocomplete({
                    source: config.urls.stockSearch || 'receivings/stockItemSearch',
                    minLength: 1,
                    delay: 10,
                    autoFocus: false,
                    select: function(event, ui) {
                        enqueueScan(ui.item.value);
                        return false;
                    },
                });
            }

            dialog_support.init('a.modal-dlg, button.modal-dlg');
            $('#new_item_button').off('click.receivingdialog').on('click.receivingdialog', function() {
                pendingDialogAction = { type: 'add' };
            });
            $('.receiving-item-edit').off('click.receivingdialog').on('click.receivingdialog', function() {
                pendingDialogAction = { type: 'refresh', itemId: this.getAttribute('data-item-id') || '' };
            });

            $('#mode_form').off('submit.receiving').on('submit.receiving', function(event) {
                if (allowUnload) {
                    return true;
                }
                event.preventDefault();
                requestModeChange();
                return false;
            });
            $('#receiving_mode, #receiving_stock_source, #receiving_stock_destination').off('change.receiving').on('change.receiving', function() {
                $('#mode_form').trigger('submit');
            });
            $('#receiving_currency').off('change.receiving').on('change.receiving', function() {
                var currency = String($(this).val() || 'USD');
                enqueueCurrency(currency);
            });
            $('#receiving_supplier_id').off('change.receiving').on('change.receiving', function() {
                syncFinishSupplier($(this).val());
                enqueueSmall('supplier', String($(this).val() || ''));
            });

            $('#add_item_form').off('submit.receiving').on('submit.receiving', function(event) {
                event.preventDefault();
                enqueueScan($('#item').val());
                return false;
            });
            $('#item').off('keydown.receiving').on('keydown.receiving', function(event) {
                if (event.which === 13 || event.key === 'Enter') {
                    event.preventDefault();
                    if (scanKeyState && scanKeyState.count >= 6 && scanKeyState.valid) {
                        var code = scanKeyState.text;
                        scanKeyState = null;
                        $(this).val('');
                        enqueueScan(code);
                    } else {
                        enqueueScan($(this).val());
                    }
                }
            }).off('input.receiving').on('input.receiving', function() {
                if (finishRequested && String($(this).val() || '').trim() === '') {
                    maybeFinish();
                }
            }).off('dblclick.receiving').on('dblclick.receiving', function() {
                $(this).autocomplete('option', 'minLength', 0);
                $(this).autocomplete('search');
                $(this).autocomplete('option', 'minLength', 1);
            });

            $('.receiving-more-toggle').off('click.receiving').on('click.receiving', function() {
                moreOpen = !moreOpen;
                $('#receiving_more').prop('hidden', !moreOpen);
                $(this).attr('aria-expanded', moreOpen ? 'true' : 'false');
                $('.receiving-more-label').text(message(moreOpen ? 'less' : 'more'));
                $(this).find('.glyphicon').toggleClass('glyphicon-chevron-down', !moreOpen).toggleClass('glyphicon-chevron-up', moreOpen);
            });

            $('.receiving-line-more-toggle').off('click.receiving').on('click.receiving', function() {
                var line = String(this.getAttribute('data-line'));
                var more = document.getElementById('line_more_' + line);
                if (!more) {
                    return;
                }
                more.hidden = !more.hidden;
                lineMoreOpen[line] = !more.hidden;
                this.setAttribute('aria-expanded', more.hidden ? 'false' : 'true');
            });

            $('.receiving-delete').off('click.receiving').on('click.receiving', function(event) {
                event.preventDefault();
                enqueueDelete(this.getAttribute('data-line'), this.getAttribute('data-item-id'));
                return false;
            });

            $('#register').off('change.receiving', 'input,select,textarea').on('change.receiving', 'input,select,textarea', function() {
                var form = this.form;
                if (!form || !form.id || form.id.indexOf('cart_') !== 0 || !this.name) {
                    return;
                }
                enqueueEdit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), this.name, $(this).val());
            });
            $('#register').off('keydown.receivingline', 'input,select,textarea').on('keydown.receivingline', 'input,select,textarea', function(event) {
                if (event.which === 13 || event.key === 'Enter') {
                    event.preventDefault();
                    if (scanKeyState && scanKeyState.target === this && scanKeyState.count >= 6 && scanKeyState.valid) {
                        var code = scanKeyState.text;
                        this.value = scanKeyState.before;
                        scanKeyState = null;
                        enqueueScan(code);
                        $('#item').focus();
                        return false;
                    }
                    var form = this.form;
                    if (form && form.id.indexOf('cart_') === 0) {
                        enqueueEdit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), this.name, $(this).val());
                        $('#item').focus();
                    }
                }
            });
            $('#register').off('focus.receivingselect', 'input,textarea').on('focus.receivingselect', 'input,textarea', function() {
                if (this.select) {
                    this.select();
                }
            });

            $('#comment, #recv_reference').off('input.receiving blur.receiving').on('input.receiving', function() {
                var field = this.id === 'comment' ? 'comment' : 'reference';
                if (debounceTimers[field]) {
                    window.clearTimeout(debounceTimers[field]);
                }
                debounceTimers[field] = window.setTimeout(function() {
                    flushSmallField(field);
                }, 350);
            }).on('blur.receiving', function() {
                flushSmallField(this.id === 'comment' ? 'comment' : 'reference');
            }).on('focus.receiving', function() {
                if (this.select) {
                    this.select();
                }
            });
            $('#recv_print_after_sale').off('change.receiving').on('change.receiving', function() {
                enqueueSmall('print', $(this).is(':checked'));
            });
            $('#amount_tendered').off('input.receiving change.receiving').on('input.receiving change.receiving', function() {
                if (inFlight && currentJob && currentJob.type === 'currency') {
                    currentJob.paymentChangedAfterSend = true;
                    currentJob.latestTendered = $(this).val();
                }
                updateReceivingChangeDue();
            }).off('focus.receiving').on('focus.receiving', function() {
                this.select();
            });
            $('#finish_receiving_form').off('submit.receiving').on('submit.receiving', function(event) {
                if (allowUnload) {
                    return true;
                }
                event.preventDefault();
                requestFinish();
                return false;
            });
            $('#finish_receiving_button').off('click.receiving').on('click.receiving', requestFinish);
            $('#cancel_receiving_button').off('click.receiving').on('click.receiving', requestCancel);
        };

        $(document).off('input.receivingScanBurst keydown.receivingScanBurst').on('input.receivingScanBurst', '.receiving-line input, .receiving-line textarea, .receiving-line-more input, .receiving-line-more textarea, #amount_tendered, #recv_reference', function(event) {
            if (!scanKeyState || scanKeyState.target !== this) {
                return;
            }
            var elapsed = new Date().getTime() - scanKeyState.lastTime;
            scanKeyState.valid = scanKeyState.valid && elapsed < 50;
            scanKeyState.lastTime = new Date().getTime();
        }).on('keydown.receivingScanBurst', '.receiving-line input, .receiving-line textarea, .receiving-line-more input, .receiving-line-more textarea, #amount_tendered, #recv_reference', function(event) {
            if (event.which === 13 || event.key === 'Enter') {
                if (scanKeyState && scanKeyState.target === this && scanKeyState.count >= 6 && scanKeyState.valid) {
                    event.preventDefault();
                    var code = scanKeyState.text;
                    this.value = scanKeyState.before;
                    scanKeyState = null;
                    enqueueScan(code);
                    $('#item').focus();
                    return false;
                }
                return;
            }
            if (event.ctrlKey || event.altKey || event.metaKey || !event.key || event.key.length !== 1) {
                scanKeyState = null;
                return;
            }
            if (event.originalEvent && event.originalEvent.repeat) {
                scanKeyState = null;
                return;
            }
            var now = new Date().getTime();
            if (!scanKeyState || scanKeyState.target !== this || now - scanKeyState.lastTime >= 50) {
                scanKeyState = {
                    target: this,
                    before: this.value,
                    text: event.key,
                    count: 1,
                    lastTime: now,
                    valid: true,
                };
            } else {
                scanKeyState.text += event.key;
                scanKeyState.count++;
                scanKeyState.lastTime = now;
            }
        });

        $(document).off('keydown.receivingFinishEnter').on('keydown.receivingFinishEnter', '#finish_receiving_form input:not([type="hidden"]), #finish_receiving_form select, #recv_reference', function(event) {
            if ((event.which === 13 || event.key === 'Enter') && !event.isDefaultPrevented()) {
                event.preventDefault();
                requestFinish();
            }
        });

        $(document).off('click.receivingretry').on('click.receivingretry', '.receiving-retry', function() {
            lineGoneReason = '';
            var kind = this.getAttribute('data-retry-kind');
            var key = this.getAttribute('data-retry-key');
            if (stopped) {
                if (queue.length && queue[0].type === 'edit') {
                    queue[0].op = null;
                } else if (queue.length && queue[0].type === 'add') {
                    // It is being sent again. A second press must not add it twice.
                    delete failedScans[queue[0].item];
                    $('#item').focus();
                }
                stopped = false;
                // A refused scan picked here is sent too, after the saves that were waiting.
                if (kind !== 'scan' || !failedScans[key]) {
                    renderLineFailures();
                    runQueue();
                    return;
                }
            }
            if (kind === 'line' && failedLines[key]) {
                var pieces = key.split(':');
                var changes = $.extend({}, failedLines[key].changes);
                // Values typed after the failure are already waiting or on their way, and they win.
                queue.forEach(function(job) {
                    if (job.type === 'edit' && lineKey(job.line, job.itemId) === key) {
                        $.extend(changes, job.changes);
                    }
                });
                delete failedLines[key];
                queue.push({ type: 'edit', line: pieces[0], itemId: pieces[1], changes: changes, staleRetries: 0 });
            } else if (kind === 'scan' && failedScans[key]) {
                var failed = failedScans[key];
                delete failedScans[key];
                failed.job.op = null;
                failed.job.before = null;
                queue.push(failed.job);
            } else if (kind === 'small' && key && failedSmall[key]) {
                var failedSmallJob = failedSmall[key].job;
                delete failedSmall[key];
                queue.push(failedSmallJob);
            }
            renderLineFailures();
            runQueue();
            if (kind === 'scan') {
                $('#item').focus();
            }
        });

        $(document).off('click.receivingscanremove').on('click.receivingscanremove', '.receiving-scan-remove', function() {
            var code = this.getAttribute('data-scan');
            if (failedScans[code] && !failedScans[code].noAnswer) {
                delete failedScans[code];
                renderLineFailures();
            }
            $('#item').focus();
        });

        var onFocusSelect = function() {
            if (this.select) {
                this.select();
            }
        };
        $(document).off('focusin.receivingSelect').on('focusin.receivingSelect', '#item, .receivings-page input:not([type="hidden"]), .receivings-page textarea', onFocusSelect);

        $(document).off('submit.receivingFinish').on('submit.receivingFinish', '#finish_receiving_form', function(event) {
            if (!allowUnload) {
                event.preventDefault();
                requestFinish();
            }
        });

        $(window).off('beforeunload.receiving').on('beforeunload.receiving', function(event) {
            if (allowUnload || finishSubmitting || window.loginRedirectStarted) {
                return undefined;
            }
            var pending = inFlight || queue.length > 0 || stopped || hasFailures()
                || Object.keys(debounceTimers).length > 0;
            if (pending) {
                event.preventDefault();
                event.originalEvent.returnValue = '';
                return '';
            }
            return undefined;
        });

        window.table_support = window.table_support || {};
        table_support.handle_submit = function(resource, response, stay_open) {
            if (!response || !response.success) {
                return;
            }
            var action = pendingDialogAction;
            pendingDialogAction = { type: 'add' };
            if (action.type === 'refresh') {
                enqueueRefresh(action.itemId);
            } else {
                enqueueScan(response.id);
            }
        };

        var bootstrapComment = $('#comment').val() || '';
        var bootstrapReference = $('#recv_reference').val() || '';
        smallServerValues.comment = bootstrapComment;
        smallServerValues.reference = bootstrapReference;
        smallServerValues.supplier = $('#receiving_supplier_id').val() || '';
        smallServerValues.print = $('#recv_print_after_sale').is(':checked');
        readServerOp(root);
        lastModeValues = readModeValues();
        showRecoveryNotice();
        bindReceivingHandlers();
        updateReceivingChangeDue();
        $('#item').focus();
    });
}(jQuery));
