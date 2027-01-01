(function($) {
    $(function() {
        var root = document.querySelector('.receivings-page');
        if (!root) {
            return;
        }
        var config;
        var queue = [];
        var itemSavesWaiting = 0;
        var itemSaveBarcodes = [];
        var finishDropped = false;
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
        var currencyFocusRequested = false;
        var merchantActiveIndex = -1;
        var merchantShown = [];
        var merchantSearching = false;
        var failedLines = {};
        var failedScans = {};
        var failedSmall = {};
        var lineGoneReason = '';
        var debounceTimers = {};
        var pendingDialogAction = { type: 'add' };
        var missingDialogOpen = false;
        var missingDialogCode = '';
        var missingScan = null;
        var missingNextStep = null;
        var launchMissingDialogAction = null;
        var missingDialogStage = '';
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

        /** Returns the newest queued save of a field, also while it is being sent. */
        var newestQueuedSmall = function(field) {
            return queue.filter(function(job) {
                return job.type === 'small' && job.field === field;
            }).pop();
        };

        var syncFinishSupplier = function(value) {
            $('#finish_supplier_id').val(value || '');
        };

        var normalizeMerchant = function(value) {
            return String(value || '')
                .normalize('NFC')
                .replace(/[\u064B-\u0652\u0670\u0640]/g, '')
                .replace(/[أإآٱ]/g, 'ا')
                .replace(/ى/g, 'ي')
                .replace(/ة/g, 'ه')
                .replace(/ؤ/g, 'و')
                .replace(/ئ/g, 'ي')
                .toLowerCase()
                .replace(/\s+/g, ' ')
                .trim();
        };

        var merchantById = function(id) {
            var selected = config.selectedMerchant;
            if (selected && String(selected.id) === String(id)) {
                return selected;
            }
            var merchants = config.merchants || [];
            for (var i = 0; i < merchants.length; i++) {
                if (String(merchants[i].id) === String(id)) {
                    return merchants[i];
                }
            }
            return null;
        };

        var updateNewItemSupplierUrl = function(id) {
            var button = document.getElementById('new_item_button');
            if (button) {
                button.setAttribute('data-href', 'items/view' + (id ? '?supplier_id=' + encodeURIComponent(id) : ''));
            }
        };

        var syncMerchantInput = function(id) {
            var hidden = document.getElementById('receiving_supplier_id');
            var input = document.getElementById('receiving_supplier_name');
            var value = id || '';
            if (hidden) {
                hidden.value = value;
            }
            var selected = value ? merchantById(value) : null;
            if (input) {
                input.value = selected ? selected.name : '';
            }
            updateNewItemSupplierUrl(value);
        };

        var closeMerchantList = function(restoreChosen) {
            var input = document.getElementById('receiving_supplier_name');
            var list = document.getElementById('receiving_merchant_list');
            if (!input || !list) {
                return;
            }
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            $('.receiving-merchant-caret').attr('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            if (restoreChosen) {
                syncMerchantInput($('#receiving_supplier_id').val() || '');
            }
        };

        var renderMerchantList = function(activeIndex) {
            var input = document.getElementById('receiving_supplier_name');
            var list = document.getElementById('receiving_merchant_list');
            if (!input || !list) {
                return [];
            }

            var query = normalizeMerchant(input.value);
            var chosen = merchantById($('#receiving_supplier_id').val() || '');
            var searching = query !== '' && !(chosen && normalizeMerchant(chosen.name) === query);
            var merchants = config.merchants || [];
            var shown = [];
            if (searching) {
                shown = merchants.filter(function(merchant) {
                    return normalizeMerchant(merchant.name).indexOf(query) !== -1
                        || normalizeMerchant(merchant.agency).indexOf(query) !== -1;
                }).slice(0, 50);
            } else {
                var recent = config.recentMerchantIds || [];
                for (var i = 0; i < recent.length && shown.length < 5; i++) {
                    var merchant = merchants.find(function(entry) { return String(entry.id) === String(recent[i]); });
                    if (merchant) {
                        shown.push(merchant);
                    }
                }
            }

            list.innerHTML = '';
            if (!searching) {
                var heading = document.createElement('div');
                heading.className = 'receiving-merchant-heading';
                heading.textContent = message('recentMerchants');
                list.appendChild(heading);
            }

            shown.forEach(function(merchant, index) {
                var option = document.createElement('div');
                option.className = 'receiving-merchant-option';
                option.id = 'receiving_merchant_option_' + merchant.id;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', index === activeIndex ? 'true' : 'false');
                option.setAttribute('data-merchant-id', String(merchant.id));
                var name = document.createElement('span');
                name.textContent = merchant.name;
                option.appendChild(name);
                if (merchant.agency && normalizeMerchant(merchant.agency) !== normalizeMerchant(merchant.name)) {
                    var agency = document.createElement('small');
                    agency.textContent = merchant.agency;
                    option.appendChild(agency);
                }
                list.appendChild(option);
            });

            if (!searching) {
                var none = document.createElement('div');
                none.className = 'receiving-merchant-option';
                none.id = 'receiving_merchant_option_none';
                none.setAttribute('role', 'option');
                none.setAttribute('aria-selected', activeIndex === shown.length ? 'true' : 'false');
                none.setAttribute('data-merchant-id', '');
                none.textContent = message('noMerchant');
                list.appendChild(none);
            } else if (!shown.length) {
                var empty = document.createElement('div');
                empty.className = 'receiving-merchant-empty';
                empty.textContent = message('noMerchant');
                list.appendChild(empty);
            }

            input.setAttribute('aria-expanded', 'true');
            $('.receiving-merchant-caret').attr('aria-expanded', 'true');
            var active = list.querySelector('[aria-selected="true"]');
            if (active) {
                input.setAttribute('aria-activedescendant', active.id);
                active.scrollIntoView({ block: 'nearest' });
            } else {
                input.removeAttribute('aria-activedescendant');
            }
            list.hidden = false;
            merchantShown = shown;
            merchantSearching = searching;
            return shown;
        };

        var chooseMerchant = function(id) {
            var value = id || '';
            var selected = value ? merchantById(value) : null;
            config.selectedMerchant = selected;
            $('#receiving_supplier_id').val(value);
            $('#receiving_supplier_name').val(selected ? selected.name : '');
            syncFinishSupplier(value);
            updateNewItemSupplierUrl(value);
            closeMerchantList(false);
            enqueueSmall('supplier', value);
            if (document.getElementById('receiving_currency')) {
                document.getElementById('receiving_currency').focus();
            }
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
            var names = ['price', 'price_unit', 'quantity', 'receiving_quantity', 'pack_unit', 'discount', 'discount_type', 'free_quantity', 'description', 'serialnumber'];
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

        /** Renders refused lines and scans with their retry, remove, and barcode-recovery controls. */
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
                if (failure.unknown) {
                    $('<button type="button" class="btn btn-link btn-xs receiving-missing-open"></button>')
                        .text(message('itemMissingOpen'))
                        .attr({ 'data-scan': code, 'aria-label': message('itemMissingOpen') + ' ' + code })
                        .appendTo($failure);
                }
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

        /** Fades item names and stock lines that do not fit their column. */
        var markReceivingFades = function(scope) {
            var elements = $(scope || document).find('.receiving-item-name, .receiving-stock-line').get();
            // Measure everything first: a change between two measurements makes the browser lay out the page again.
            var tooWide = elements.map(function(element) {
                return element.scrollWidth > element.clientWidth;
            });
            elements.forEach(function(element, index) {
                element.classList.toggle('mk-fade', tooWide[index]);
            });
        };

        /** Reconciles one receiving row with its saved unit, barcode, and price state. */
        var syncLine = function(serverRow, job, $partial) {
            var line = serverRow.getAttribute('data-line');
            var itemId = serverRow.getAttribute('data-item-id');
            var key = lineKey(line, itemId);
            var $current = getLineRow(line, itemId);
            var currentRow = $current[0];
            var serverForm = document.getElementById('cart_' + line);
            var otherForm = $partial.find('#cart_' + line)[0];

            if (currentRow && serverForm && otherForm) {
                var shapeChanged = currentRow.cells.length !== serverRow.cells.length || ['price', 'pack_unit', 'receiving_quantity'].some(function(name) {
                    var currentControl = getControl(serverForm, name);
                    var serverControl = getControl(otherForm, name);
                    return !!currentControl !== !!serverControl
                        || (currentControl && serverControl && (currentControl.tagName !== serverControl.tagName || currentControl.type !== serverControl.type));
                });
                if (shapeChanged) {
                    var replacement = serverRow.cloneNode(true);
                    currentRow.parentNode.replaceChild(replacement, currentRow);
                    currentRow = replacement;
                    var replacementForm = otherForm.cloneNode(true);
                    serverForm.parentNode.replaceChild(replacementForm, serverForm);
                    serverForm = replacementForm;
                }
            }

            if (!currentRow) {
                currentRow = serverRow.cloneNode(true);
                $('#cart_contents').append(currentRow);
                if (!serverForm && otherForm) {
                    $('.receiving-line-forms').append(otherForm.cloneNode(true));
                    serverForm = document.getElementById('cart_' + line);
                }
            } else {
                syncLiveMarkup(currentRow, serverRow);
            }

            if (otherForm && serverForm) {
                var names = ['price', 'price_unit', 'quantity', 'receiving_quantity', 'pack_unit', 'discount', 'discount_type', 'free_quantity', 'description', 'serialnumber', 'currency', 'location'];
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
            if (serverRow.hasAttribute('data-pack-unit')) {
                var currentPackUnit = getControl(serverForm, 'pack_unit');
                currentRow.setAttribute('data-pack-unit', hasPendingLineField(key, 'pack_unit', null) && currentPackUnit
                    ? currentPackUnit.value
                    : serverRow.getAttribute('data-pack-unit'));
                ['data-box-pieces', 'data-box-choices', 'data-unit-barcode', 'data-piece-price'].forEach(function(attribute) {
                    currentRow.setAttribute(attribute, serverRow.getAttribute(attribute) || '');
                });
            }
            ['.receiving-item-name', '.receiving-stock-line'].forEach(function(selector) {
                var current = currentRow.querySelector(selector);
                var updated = serverRow.querySelector(selector);
                if (current && updated && updated.hasAttribute('title')) {
                    current.setAttribute('title', updated.getAttribute('title'));
                }
            });
            var currentDiscountButton = currentRow.querySelector('.receiving-discount-type');
            var serverDiscountButton = serverRow.querySelector('.receiving-discount-type');
            if (currentDiscountButton && serverDiscountButton) {
                // Follow the hidden type, which keeps a newer unsaved click instead of the older server answer.
                var currentTypeInput = currentRow.querySelector('[name="discount_type"]');
                var percentValue = String((config.discountTypes || {}).percent);
                var fixedValue = String((config.discountTypes || {}).fixed);
                if (currentTypeInput) {
                    var shownType = String(currentTypeInput.value);
                    currentDiscountButton.setAttribute('data-next-type', shownType === percentValue ? fixedValue : percentValue);
                    currentDiscountButton.textContent = shownType === percentValue ? '%' : (root.getAttribute('data-currency') === 'LBP' ? 'LL' : '$');
                } else {
                    currentDiscountButton.setAttribute('data-next-type', serverDiscountButton.getAttribute('data-next-type') || '');
                    currentDiscountButton.textContent = serverDiscountButton.textContent;
                }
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
                    (side.querySelector('.receiving-summary-panel') || side).appendChild(serverFinishForm.cloneNode(true));
                } else if (!serverFinishForm && currentFinish) {
                    currentFinish.parentNode.removeChild(currentFinish);
                    // The list is empty, so a waiting Finish must be pressed again, unless a scan is already on its way.
                    if (finishRequested && !queue.some(function(job) { return job.type === 'add'; })) {
                        finishRequested = false;
                        finishDropped = itemSavesWaiting > 0;
                    }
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
            if (supplier.length && !hasPendingSmall('supplier') && $('#receiving_supplier_id').length && document.activeElement !== document.getElementById('receiving_supplier_name')) {
                syncMerchantInput(supplier.val());
                syncFinishSupplier(supplier.val());
                smallServerValues.supplier = supplier.val() || '';
            }
            var currency = $partial.find('#receiving_currency');
            if (currency.length && $('#receiving_currency').length && document.activeElement !== document.getElementById('receiving_currency')) {
                $('#receiving_currency').val(currency.val());
            }
            var serverReference = $partial.find('[form="finish_receiving_form"][name="recv_reference"]')[0];
            var currentReference = document.getElementById('recv_reference');
            if (serverReference && currentReference && currentReference !== document.activeElement && !hasPendingSmall('reference')) {
                currentReference.value = serverReference.value;
                currentReference.defaultValue = serverReference.defaultValue;
                smallServerValues.reference = serverReference.value;
            }
            var serverPrint = $partial.find('#recv_print_after_sale')[0];
            var currentPrint = document.getElementById('recv_print_after_sale');
            if (serverPrint && currentPrint && currentPrint !== document.activeElement && !hasPendingSmall('print') && !failedSmall.print) {
                currentPrint.checked = serverPrint.defaultChecked;
                smallServerValues.print = currentPrint.checked;
            }
            var serverPaymentType = $partial.find('#payment_types')[0];
            var currentPaymentType = document.getElementById('payment_types');
            if (serverPaymentType && currentPaymentType) {
                showPaymentType(serverPaymentType.value);
            }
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
                    this.parentNode.removeChild(this);
                    var line = this.getAttribute('data-line');
                    var form = document.getElementById('cart_' + line);
                    if (form && form.parentNode) {
                        form.parentNode.removeChild(form);
                    }
                }
            });

            var nextPlace = $tbody.children('.receiving-line')[0] || null;
            $serverRows.each(function() {
                var line = this.getAttribute('data-line');
                var previousRow = getLineRow(line, this.getAttribute('data-item-id'))[0];
                syncLine(this, job, $partial);
                var currentRow = getLineRow(line, this.getAttribute('data-item-id'))[0];
                if (previousRow && previousRow === nextPlace && currentRow !== previousRow) {
                    nextPlace = currentRow;
                }
                if (currentRow) {
                    if (currentRow === nextPlace) {
                        nextPlace = currentRow.nextElementSibling;
                    } else {
                        $tbody[0].insertBefore(currentRow, nextPlace);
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
                var serverTable = serverRegister.querySelector('#register');
                var currentTable = currentRegister.querySelector('#register');
                if (serverTable && currentTable) {
                    currentTable.className = serverTable.className;
                    ['colgroup', 'thead'].forEach(function(selector) {
                        var serverPart = serverTable.querySelector(selector);
                        var currentPart = currentTable.querySelector(selector);
                        if (serverPart && currentPart) {
                            currentPart.parentNode.replaceChild(serverPart.cloneNode(true), currentPart);
                        }
                    });
                }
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
            markReceivingFades(getCurrentRoot());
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

        /** Finds the lines this add created or raised since it was first sent: all of them when refused scans were asked about, otherwise only the first. */
        var changedReceivingItems = function(job, $partial) {
            var changed = [];
            if (!job.before) {
                return changed;
            }
            var needsAll = $partial.attr('data-refused-scan-owners') !== undefined;
            var $rows = $partial.find('#cart_contents > .receiving-line');
            $rows.each(function() {
                if (changed.length && !needsAll) {
                    return false;
                }
                var key = lineKey(this.getAttribute('data-line'), this.getAttribute('data-item-id'));
                var previous = job.before[key];
                if (!previous) {
                    changed.push({ itemId: this.getAttribute('data-item-id'), label: message('added'), name: $(this).find('.receiving-item-name').text() });
                } else {
                    var serverForm = $partial.find('#cart_' + this.getAttribute('data-line'))[0];
                    var serverQty = getControl(serverForm, 'quantity');
                    if (serverQty && Math.abs(parseFloat(serverQty.value)) > Math.abs(parseFloat(previous.quantity))) {
                        changed.push({ itemId: this.getAttribute('data-item-id'), label: message('quantityRaised'), name: $(this).find('.receiving-item-name').text() });
                    }
                }
            });
            return changed;
        };

        /** Clears visible refused scans only when their live owner line changed in this add. */
        var forgetResolvedFailedScans = function(changedItems, $partial) {
            var rawOwners = $partial.attr('data-refused-scan-owners');
            if (typeof rawOwners !== 'string') {
                return;
            }

            var owners;
            try {
                owners = JSON.parse(rawOwners);
            } catch (error) {
                return;
            }
            if (!Array.isArray(owners)) {
                return;
            }

            var changedItemIds = {};
            changedItems.forEach(function(item) {
                changedItemIds[String(item.itemId)] = true;
            });
            owners.forEach(function(owner) {
                if (!owner || typeof owner.code !== 'string' || !changedItemIds[String(owner.item_id)]) {
                    return;
                }
                var failure = failedScans[owner.code];
                if (failure && !failure.noAnswer) {
                    delete failedScans[owner.code];
                }
            });
        };

        /** Shows the first item line created or raised by this add. */
        var showScanResult = function(changedItems) {
            if (changedItems.length) {
                var result = changedItems[0];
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

        /** Shows the saved payment type, or a newer choice that is still being saved. */
        var showPaymentType = function(savedType) {
            var unsaved = newestQueuedSmall('paymentType') || (failedSmall.paymentType && failedSmall.paymentType.job);
            var shown = unsaved ? unsaved.value : savedType;
            smallServerValues.paymentType = savedType;
            if ($('#payment_types').val() !== shown) {
                $('#payment_types').val(shown).selectpicker('refresh');
            }
        };

        var syncSmallField = function(job, $partial) {
            delete failedSmall[job.field];
            if (job.field === 'supplier') {
                if (hasPendingSmall('supplier')) {
                    return;
                }
                var serverSupplier = $partial.find('#receiving_supplier_id');
                if (serverSupplier.length && $('#receiving_supplier_id').length) {
                    syncMerchantInput(serverSupplier.val());
                    syncFinishSupplier(serverSupplier.val());
                    smallServerValues.supplier = serverSupplier.val() || '';
                }
            } else if (job.field === 'reference') {
                smallServerValues[job.field] = job.value;
            } else if (job.field === 'print') {
                smallServerValues.print = !!job.value;
            } else if (job.field === 'paymentType') {
                smallServerValues.paymentType = job.value;
            }
        };

        var rebuildForCurrency = function($partial, job) {
            var state = preservePageState();
            var requestedMode = modeSubmitRequested ? readModeValues() : null;
            var typed = {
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
            if ($('#payment_types').length) {
                showPaymentType($('#payment_types').val());
            }
            if (state.itemValue !== undefined) {
                $('#item').val(state.itemValue);
            }
            bindSelectPickers();
            bindReceivingHandlers();
            lastModeValues = readModeValues();
            if (requestedMode) {
                setModeValues(requestedMode);
            }
            // Text typed or choices made while the currency was changing stay on the page and are saved next.
            if (typed.reference !== undefined) {
                $('#recv_reference').val(typed.reference);
            }
            if (typed.supplier !== undefined && hasPendingSmall('supplier')) {
                syncMerchantInput(typed.supplier);
                syncFinishSupplier(typed.supplier);
            }
            if (hasPendingSmall('print') && $('#recv_print_after_sale').length) {
                $('#recv_print_after_sale').prop('checked', typed.print);
            }
            updateReceivingChangeDue();
            restoreFocusAndPage(state);
            if (currencyFocusRequested) {
                currencyFocusRequested = false;
                $('#item').focus();
            }
            markReceivingFades(getCurrentRoot());
            $('.receiving-table-scroll, #register').removeAttr('inert');
            $(document.getElementById('register')).prop('inert', false);
            if (job.paymentChangedAfterSend && $('#amount_tendered').length) {
                $('#amount_tendered').val(job.latestTendered);
            }
        };

        /** Applies the server result for one queued operation and starts its next action. */
        var handleSuccess = function(job, response) {
            var $partial = getPartial(response);
            if (!$partial) {
                recoverReceiving();
                return;
            }

            readServerOp($partial[0]);
            var status = $partial.attr('data-op-status') || 'ok';
            var reason = $partial.attr('data-message') || message('failedPermission');
            if (status === 'stale' && (job.type === 'edit' || job.type === 'small')) {
                job.staleRetries = (job.staleRetries || 0) + 1;
                if (job.type === 'small' || job.staleRetries <= 3) {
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
                    var invalidPieces = $partial.find('.receiving-pieces-input[aria-invalid="true"]')[0];
                    if (invalidPieces) {
                        var invalidRow = invalidPieces.closest('.receiving-line');
                        var invalidKey = invalidRow ? lineKey(invalidRow.getAttribute('data-line'), invalidRow.getAttribute('data-item-id')) : '';
                        var currentPieces = invalidKey ? lineFields(invalidKey).receiving_quantity : null;
                        if (currentPieces) {
                            $(currentPieces).attr('aria-invalid', 'true');
                            currentPieces.focus();
                        }
                    }
                } else if (job.type === 'add') {
                    if (queue[0] === job) {
                        queue.shift();
                    }
                    var unknownBarcode = $partial.attr('data-unknown-barcode') || '';
                    var retryJob = { type: 'add', item: job.item, op: null, before: null };
                    failedScans[job.item] = { job: retryJob, reason: reason, noAnswer: false, unknown: unknownBarcode === job.item };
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
                if (job.type === 'add' && !job.assignedItemId && failedScans[job.item] && failedScans[job.item].unknown) {
                    openMissingBarcodeDialog(job.item);
                }
                if (queue.length) {
                    runQueue();
                } else {
                    maybeFinish();
                }
                return;
            }

            var changedItems = job.type === 'add' ? changedReceivingItems(job, $partial) : [];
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
            } else if (job.type === 'small') {
                syncSmallField(job, $partial);
            } else if (job.type === 'currency') {
                rebuildForCurrency($partial, job);
            }

            if (job.type === 'add') {
                delete failedScans[job.item];
                forgetResolvedFailedScans(changedItems, $partial);
            }
            if (job.type !== 'currency') {
                reconcilePartial($partial, job.type === 'edit' ? job : null, false);
            }
            renderLineFailures();
            if (job.type === 'add') {
                showScanResult(changedItems);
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

        /** Sends a save without an answer once more after a second, and stops the queue until Try again is pressed if that fails too. */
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
            if (!job.sentAgain) {
                job.sentAgain = true;
                job.retryPending = true;
                window.setTimeout(function() {
                    job.retryPending = false;
                    if (cancelRequested) {
                        job.inFlight = false;
                        inFlight = false;
                        currentJob = null;
                        submitCancel();
                        return;
                    }
                    runQueue(job);
                }, 1000);
                return;
            }
            inFlight = false;
            currentJob = null;
            stopped = true;
            finishRequested = false;
            $('.receiving-finish-error').text(message('finishFailed'));
            renderLineFailures();
        };

        /** Builds an operation request, including definite refused scans on adds when present. */
        var requestForJob = function(job) {
            var method = 'POST';
            var url = '';
            var data = {};
            if (job.type === 'add') {
                assignOp(job);
                if (!job.before) {
                    job.before = snapshotCart();
                }
                url = job.assignedItemId ? config.urls.assignedAdd : config.urls.add;
                data = { item: job.item, supplier_id: $('#receiving_supplier_id').val() || '', op: job.op };
                if (job.assignedItemId) {
                    data.item_id = job.assignedItemId;
                    data.new_item = job.assignedNew ? '1' : '0';
                }
                var refusedScanCodes = Object.keys(failedScans).filter(function(code) {
                    return !failedScans[code].noAnswer;
                }).slice(0, 50);
                if (refusedScanCodes.length) {
                    data.refused_scan_codes = refusedScanCodes;
                }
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
                    recv_reference: $('#recv_reference').val() || '',
                    op: job.op,
                };
            } else if (job.type === 'small') {
                assignOp(job);
                url = config.urls[job.field];
                if (job.field === 'supplier') {
                    data = { supplier_id: job.value };
                } else if (job.field === 'reference') {
                    data = { recv_reference: job.value };
                } else if (job.field === 'print') {
                    data = job.value ? { recv_print_after_sale: 1 } : {};
                } else if (job.field === 'paymentType') {
                    data = { payment_type: job.value };
                }
                data.op = job.op;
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

        var runQueue = function(retryJob) {
            var retry = retryJob !== undefined;
            if (finishSubmitting || (!retry && (inFlight || requestCompleting)) || stopped || !queue.length || cancelRequested) {
                if (!inFlight && !queue.length) {
                    maybeFinish();
                }
                return;
            }
            var job = retry ? retryJob : queue[0];
            if (!retry && job.type === 'currency' && Object.keys(failedLines).length > 0) {
                queue.shift();
                refuseCurrency();
                runQueue();
                return;
            }
            var request = retry ? job.request : requestForJob(job);
            if (!retry) {
                job.request = request;
                inFlight = true;
                currentJob = job;
                job.inFlight = true;
            }
            requestCompleting = true;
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
                    if (job.retryPending) {
                        requestCompleting = false;
                        return;
                    }
                    job.inFlight = false;
                    hideLineSaving(job.line, job.itemId);
                    requestCompleting = false;
                    if (cancelRequested) {
                        inFlight = false;
                        currentJob = null;
                        submitCancel();
                    } else if (!stopped && !inFlight) {
                        if (modeSubmitRequested && queue.length === 0) {
                            if (itemSavesWaiting === 0) {
                                if (hasFailures()) {
                                    modeSubmitRequested = false;
                                    $('.receiving-finish-error').text(message('finishFailed'));
                                    setModeValues(lastModeValues);
                                } else {
                                    submitModeChange();
                                }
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

        /** Queues a receiving line edit and associates typed prices with their selected unit. A box cost typed again is sent even when the amount is the same. */
        var enqueueEdit = function(line, itemId, fieldName, value, typedAgain) {
            var key = lineKey(line, itemId);
            var fieldValues = lineFields(key);
            var control = fieldValues[fieldName];
            if (!control || !getLineForm(line)) {
                return;
            }
            var stringValue = String(value);
            // Says which unit a typed price is for. The server ignores every price without it on box lines.
            var priceUnit = fieldName === 'price' && fieldValues.price_unit
                ? (fieldValues.pack_unit && fieldValues.pack_unit.value) || 'piece'
                : '';
            var pendingValue;
            for (var i = queue.length - 1; i >= 0; i--) {
                var job = queue[i];
                // A price from before a waiting unit change does not count, even when the amount is the same.
                if (priceUnit && job.type === 'edit' && lineKey(job.line, job.itemId) === key
                    && Object.prototype.hasOwnProperty.call(job.changes, 'pack_unit')
                    && !Object.prototype.hasOwnProperty.call(job.changes, 'price')) {
                    break;
                }
                if (job.type === 'edit' && lineKey(job.line, job.itemId) === key
                    && Object.prototype.hasOwnProperty.call(job.changes, fieldName)) {
                    // The same amount typed for another unit is a different price.
                    if (!priceUnit || job.changes.price_unit === priceUnit) {
                        pendingValue = String(job.changes[fieldName]);
                    }
                    break;
                }
            }
            if (pendingValue === stringValue) {
                return;
            }
            if (stringValue === String(controlValue(control)) && !hasPendingLineField(key, fieldName, null)
                && !(priceUnit && hasPendingLineField(key, 'pack_unit', null))
                && !(typedAgain && priceUnit && priceUnit !== 'piece')) {
                return;
            }
            lineGoneReason = '';
            var last = queue.length ? queue[queue.length - 1] : null;
            if (last && !last.inFlight && last.type === 'edit' && lineKey(last.line, last.itemId) === key
                && !(fieldName === 'receiving_quantity' && last.changes.pack_unit)) {
                last.changes[fieldName] = stringValue;
                if (priceUnit) {
                    last.changes.price_unit = priceUnit;
                }
                last.op = null;
                last.sentAgain = false;
            } else {
                var changes = {};
                changes[fieldName] = stringValue;
                if (priceUnit) {
                    changes.price_unit = priceUnit;
                }
                queue.push({ type: 'edit', line: String(line), itemId: String(itemId), changes: changes, staleRetries: 0 });
            }
            runQueue();
        };

        // The unit and its pieces travel together, so an earlier answer cannot put the old pieces back.
        var enqueueUnit = function(line, itemId, unit, pieces) {
            var key = lineKey(line, itemId);
            if (!lineFields(key).pack_unit) {
                return;
            }
            var values = { pack_unit: String(unit), receiving_quantity: String(pieces) };
            var last = queue.length ? queue[queue.length - 1] : null;
            // A waiting price belongs to the old unit, so it is saved first, on its own.
            if (last && !last.inFlight && last.type === 'edit' && lineKey(last.line, last.itemId) === key
                && !Object.prototype.hasOwnProperty.call(last.changes, 'price')) {
                $.extend(last.changes, values);
                last.op = null;
                last.sentAgain = false;
            } else {
                queue.push({ type: 'edit', line: String(line), itemId: String(itemId), changes: values, staleRetries: 0 });
            }
            lineGoneReason = '';
            runQueue();
        };

        var enqueueSmall = function(field, value) {
            lineGoneReason = '';
            var lastIndex = queue.length - 1;
            for (var i = lastIndex; i >= (inFlight ? 1 : 0); i--) {
                if (queue[i].type === 'small' && queue[i].field === field) {
                    queue[i].value = value;
                    queue[i].op = null;
                    queue[i].sentAgain = false;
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
            if (field === 'reference') {
                value = $('#recv_reference').val() || '';
            } else if (field === 'supplier') {
                value = $('#receiving_supplier_id').val() || '';
            } else if (field === 'print') {
                value = $('#recv_print_after_sale').is(':checked');
            } else if (field === 'paymentType' && $('#payment_types').length) {
                value = $('#payment_types').val();
            } else {
                return;
            }
            var queued = newestQueuedSmall(field);
            if (String(value) === String(queued ? queued.value : smallServerValues[field])) {
                return;
            }
            enqueueSmall(field, value);
        };

        var flushSmallFields = function() {
            flushSmallField('reference');
            flushSmallField('supplier');
            flushSmallField('print');
            flushSmallField('paymentType');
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
            flushSmallFields();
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
            if (!form) {
                // Nothing to finish. Finish must be pressed again, so the next scan never saves the delivery.
                finishRequested = false;
                return;
            }
            if (finishSubmitting) {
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

        /** Refuses Finish while text is in the scan box. Finish must then be pressed again, so emptying the box never saves the delivery. */
        var refuseFinishWithScanText = function() {
            if (String($('#item').val() || '').trim() === '') {
                return false;
            }
            finishRequested = false;
            $('.receiving-finish-error').text(message('finishScanPending'));
            return true;
        };

        var maybeFinish = function() {
            if (!finishRequested || inFlight || queue.length || itemSavesWaiting > 0 || stopped) {
                return;
            }
            if (hasFailures()) {
                finishRequested = false;
                $('.receiving-finish-error').text(message('finishFailed'));
                focusFirstFailure();
                return;
            }
            if (refuseFinishWithScanText()) {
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
            flushSmallFields();
            if (hasFailures()) {
                finishRequested = false;
                $('.receiving-finish-error').text(message('finishFailed'));
                focusFirstFailure();
                return;
            }
            runQueue();
            if (refuseFinishWithScanText()) {
                return;
            }
            maybeFinish();
        };

        var submitCancel = function() {
            if (!cancelRequested) {
                return;
            }
            var form = document.getElementById('finish_receiving_form') || document.getElementById('mode_form');
            if (!form) {
                return;
            }
            cancelRequested = false;
            queue = [];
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
            if (!form || hasFailures() || queue.length || inFlight || itemSavesWaiting > 0) {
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
            flushSmallFields();
            runQueue();
            if (!inFlight && queue.length === 0 && itemSavesWaiting === 0) {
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

        /** Ends the missing-barcode steps and returns the cursor to the scan field. */
        var endMissingDialog = function() {
            missingDialogOpen = false;
            missingDialogStage = '';
            missingScan = null;
            $('#item').trigger('focus');
        };

        /** Closes one shown missing-barcode window, or waits for its opening animation first. */
        var continueMissingDialog = function(dialogRef, nextStep) {
            if (missingNextStep !== null || (dialogRef._receivingIsShown && !dialogRef.isOpened())) {
                return;
            }
            missingDialogStage = 'transition';
            missingNextStep = nextStep || endMissingDialog;
            if (dialogRef._receivingIsShown) {
                dialogRef.close();
            } else {
                dialogRef._receivingCloseWhenShown = true;
            }
        };

        /** Closes a missing-barcode window when a click arrived during its opening animation. */
        var finishMissingDialogOpening = function(dialogRef) {
            dialogRef._receivingIsShown = true;
            if (!dialogRef._receivingCloseWhenShown) {
                return false;
            }
            dialogRef._receivingCloseWhenShown = false;
            dialogRef.close();

            return true;
        };

        /** Runs the waiting step after a missing-barcode window has closed, or ends the steps. */
        var missingDialogClosed = function() {
            var nextStep = missingNextStep;
            missingNextStep = null;
            window.setTimeout(nextStep || endMissingDialog, 0);
        };

        /**
         * Opens the saved-item form while keeping the scanned receiving barcode attached to its result.
         */
        var openMissingItemForm = function(itemId, barcode, isNew) {
            missingDialogStage = 'item';
            var query = '?receiving_scan=' + encodeURIComponent(barcode);
            var href = config.urls.itemForm + (itemId ? '/' + encodeURIComponent(itemId) : '') + query;
            launchMissingDialogAction = { type: isNew ? 'missingAdd' : 'missingUpdate', barcode: barcode, itemId: itemId || '' };
            var $button = $('#new_item_button');
            var usualHref = $button.data('href');
            var usualTitle = $button.attr('title');
            $button.data('href', href).attr('title', message(isNew ? 'itemMissingAdd' : 'itemMissingUpdate')).trigger('click');
            $button.data('href', usualHref).attr('title', usualTitle);
        };

        /**
         * Loads an item form after a piece, box, or offer barcode is resolved to its item.
         */
        var resolveMissingItemBarcode = function(barcode, dialogRef, $status) {
            $.ajax({
                url: config.urls.missingResolve,
                type: 'POST',
                dataType: 'json',
                data: { lookup: barcode },
                success: function(result) {
                    if (!result || !result.item_id) {
                        $status.text(message('itemMissingOldNotFound')).prop('hidden', false);
                        return;
                    }
                    continueMissingDialog(dialogRef, function() { openMissingItemForm(result.item_id, missingDialogCode, false); });
                },
                error: function() {
                    $status.text(message('itemMissingOldNotFound')).prop('hidden', false);
                },
            });
        };

        /**
         * Opens the name or old-barcode picker for a refused receiving scan.
         */
        var openMissingItemPicker = function(code) {
            missingDialogCode = code;
            missingDialogStage = 'picker';
            var $body = $('<div></div>');
            $('<p></p>').text(message('itemMissingOld')).appendTo($body);
            var $input = $('<input type="text" class="form-control" id="receiving_missing_item_lookup" autocomplete="off">')
                .attr('aria-label', message('itemSearch'))
                .appendTo($body);
            var $status = $('<p class="text-danger" role="alert" hidden></p>').appendTo($body);
            var dialogRef = BootstrapDialog.show({
                title: message('itemMissingUpdate'),
                onhidden: missingDialogClosed,
                onshown: function(dialog) {
                    if (!finishMissingDialogOpening(dialog)) {
                        $input.trigger('focus');
                    }
                },
                message: $body,
                closable: false,
                buttons: [{
                    label: message('itemMissingCancel'),
                    cssClass: 'btn-default',
                    action: function(dialog) { continueMissingDialog(dialog, endMissingDialog); },
                }],
            });
            $input.autocomplete({
                source: config.urls.missingSearch,
                minLength: 1,
                delay: 100,
                appendTo: dialogRef.getModalContent(),
                focus: function(event) {
                    // The box keeps the typed text, and only the arrow keys move the list.
                    event.preventDefault();
                    if (/^key/.test((event.originalEvent && event.originalEvent.originalEvent || event.originalEvent || {}).type || '')) {
                        $input.autocomplete('instance').menu.active[0].scrollIntoView({ block: 'nearest' });
                    }
                },
                select: function(event, ui) {
                    event.preventDefault();
                    if (ui.item.kind === 'item') {
                        continueMissingDialog(dialogRef, function() { openMissingItemForm(ui.item.value, code, false); });
                    } else {
                        resolveMissingItemBarcode(String(ui.item.value), dialogRef, $status);
                    }
                },
            });
            $input.on('keydown.receivingmissing', function(event) {
                if (event.key !== 'Enter' || $input.autocomplete('instance').menu.active) {
                    return;
                }
                event.preventDefault();
                $input.autocomplete('close');
                resolveMissingItemBarcode(String($input.val() || '').trim(), dialogRef, $status);
            });
        };

        /**
         * Shows one recovery dialog for an unknown barcode and leaves the refused scan in the list.
         */
        var openMissingBarcodeDialog = function(code) {
            if ($('.bootstrap-dialog:visible').length || (missingDialogOpen && missingDialogStage !== 'item')) {
                return;
            }
            missingDialogOpen = true;
            missingDialogCode = code;
            missingDialogStage = 'choice';
            var $body = $('<div></div>');
            $('<p></p>').append($('<strong dir="ltr"></strong>').text(code)).appendTo($body);
            $('<p></p>').text(message('itemMissingQuestion')).appendTo($body);
            var $update = $('<button type="button" class="btn btn-info btn-block btn-lg"></button>')
                .text(message('itemMissingUpdate')).appendTo($body);
            $('<p class="help-block"></p>').text(message('itemMissingUpdateHint')).appendTo($body);
            var $add = $('<button type="button" class="btn btn-success btn-block btn-lg"></button>')
                .text(message('itemMissingAdd')).appendTo($body);
            $('<p class="help-block"></p>').text(message('itemMissingAddHint')).appendTo($body);
            var dialogRef = BootstrapDialog.show({
                title: message('itemMissingTitle'),
                onhidden: missingDialogClosed,
                onshown: finishMissingDialogOpening,
                message: $body,
                closable: false,
                buttons: [{
                    label: message('itemMissingCancel'),
                    cssClass: 'btn-default',
                    action: function(dialog) { continueMissingDialog(dialog, endMissingDialog); },
                }],
            });
            $update.on('click', function() {
                continueMissingDialog(dialogRef, function() { openMissingItemPicker(code); });
            });
            $add.on('click', function() {
                continueMissingDialog(dialogRef, function() { openMissingItemForm('', code, true); });
            });
        };

        /**
         * Adds a saved-item barcode after the item form confirms it still belongs to that item.
         */
        var enqueueAssignedBarcode = function(barcode, itemId, isNew) {
            var code = String(barcode || '').trim();
            if (!code || !itemId) {
                return;
            }
            lineGoneReason = '';
            queue.push({ type: 'add', item: code, assignedItemId: String(itemId), assignedNew: !!isNew, op: null, before: null });
            delete failedScans[code];
            runQueue();
        };

        /** Binds receiving input, item dialogs, unit selection, and finish controls. */
        var bindReceivingHandlers = function() {
            bindSelectPickers();
            syncMerchantInput($('#receiving_supplier_id').val() || '');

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
                if (launchMissingDialogAction) {
                    pendingDialogAction = launchMissingDialogAction;
                    launchMissingDialogAction = null;
                } else {
                    pendingDialogAction = { type: 'add' };
                    missingDialogOpen = false;
                    missingDialogStage = '';
                }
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
                currencyFocusRequested = true;
                enqueueCurrency(currency);
            });
            $('#receiving_currency').off('keydown.receivingfocus').on('keydown.receivingfocus', function(event) {
                if (event.key === 'Enter' || event.key === 'Tab' || event.which === 13 || event.which === 9) {
                    event.preventDefault();
                    $('#item').focus();
                }
            });

            var merchantInput = document.getElementById('receiving_supplier_name');
            var merchantList = document.getElementById('receiving_merchant_list');
            if (merchantInput && merchantList) {
                $(merchantInput).off('focus.receiving click.receiving input.receiving keydown.receiving')
                    .on('focus.receiving', function() {
                        merchantActiveIndex = -1;
                        if (this.value && this.select) {
                            this.select();
                        }
                        renderMerchantList(merchantActiveIndex);
                    })
                    .on('click.receiving', function() {
                        if (merchantList.hidden) {
                            merchantActiveIndex = -1;
                            renderMerchantList(merchantActiveIndex);
                        }
                    })
                    .on('input.receiving', function() {
                        merchantActiveIndex = -1;
                        renderMerchantList(merchantActiveIndex);
                    })
                    .on('keydown.receiving', function(event) {
                        if (event.key === 'ArrowDown' || event.which === 40) {
                            event.preventDefault();
                            var count = merchantShown.length + (merchantSearching ? 0 : 1);
                            if (count > 0) {
                                merchantActiveIndex = Math.min(merchantActiveIndex + 1, count - 1);
                                renderMerchantList(merchantActiveIndex);
                            }
                        } else if (event.key === 'ArrowUp' || event.which === 38) {
                            event.preventDefault();
                            var countUp = merchantShown.length + (merchantSearching ? 0 : 1);
                            if (countUp > 0) {
                                merchantActiveIndex = merchantActiveIndex < 0 ? countUp - 1 : Math.max(merchantActiveIndex - 1, 0);
                                renderMerchantList(merchantActiveIndex);
                            }
                        } else if (event.key === 'Enter' || event.which === 13) {
                            if (!merchantList.hidden) {
                                event.preventDefault();
                                if (merchantActiveIndex < 0) {
                                    merchantActiveIndex = 0;
                                }
                                if (!merchantSearching && merchantActiveIndex === merchantShown.length) {
                                    chooseMerchant('');
                                } else if (merchantShown[merchantActiveIndex]) {
                                    chooseMerchant(String(merchantShown[merchantActiveIndex].id));
                                }
                            }
                        } else if (event.key === 'Escape' || event.which === 27) {
                            event.preventDefault();
                            closeMerchantList(true);
                        } else if (event.key === 'Tab' || event.which === 9) {
                            closeMerchantList(true);
                        }
                    });

                $(merchantList).off('mousedown.receiving click.receiving')
                    .on('mousedown.receiving', '.receiving-merchant-option', function(event) {
                        event.preventDefault();
                    })
                    .on('click.receiving', '.receiving-merchant-option', function() {
                        chooseMerchant(this.getAttribute('data-merchant-id') || '');
                    });

                $('.receiving-merchant-caret').off('mousedown.receiving click.receiving')
                    .on('mousedown.receiving', function(event) { event.preventDefault(); })
                    .on('click.receiving', function() {
                        if (!merchantList.hidden) {
                            closeMerchantList(true);
                        } else {
                            merchantInput.focus();
                            merchantActiveIndex = -1;
                            renderMerchantList(merchantActiveIndex);
                        }
                    });

                $(document).off('mousedown.receivingMerchant').on('mousedown.receivingMerchant', function(event) {
                    if (!event.target.closest('.receiving-merchant-combo')) {
                        closeMerchantList(true);
                    }
                });
            }

            $('#add_item_form').off('submit.receiving').on('submit.receiving', function(event) {
                event.preventDefault();
                enqueueScan($('#item').val());
                return false;
            });
            $('#item').off('keydown.receiving').on('keydown.receiving', function(event) {
                if (event.which === 13 || event.key === 'Enter') {
                    event.preventDefault();
                    scanKeyState = null;
                    enqueueScan($(this).val());
                }
            }).off('input.receiving').on('input.receiving', function() {
                // A result highlighted for the old text must not be taken by Enter.
                $(this).autocomplete('instance').menu.blur();
            }).off('dblclick.receiving').on('dblclick.receiving', function() {
                $(this).autocomplete('option', 'minLength', 0);
                $(this).autocomplete('search');
                $(this).autocomplete('option', 'minLength', 1);
            });

            $('#register').off('click.receivingdiscount', '.receiving-discount-type').on('click.receivingdiscount', '.receiving-discount-type', function() {
                var form = this.form;
                var type = getControl(form, 'discount_type');
                if (!form || !type) {
                    return;
                }
                var nextType = String(this.getAttribute('data-next-type') || '');
                var percentType = String((config.discountTypes || {}).percent);
                var fixedType = String((config.discountTypes || {}).fixed);
                // Queue first: writing a hidden input also rewrites its default value, which the queue compares against.
                enqueueEdit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), 'discount_type', nextType);
                type.value = nextType;
                this.setAttribute('data-next-type', nextType === percentType ? fixedType : percentType);
                this.textContent = nextType === percentType ? '%' : (root.getAttribute('data-currency') === 'LBP' ? 'LL' : '$');
            });

            $('#register').off('change.receivingpack', '.receiving-pack-unit').on('change.receivingpack', '.receiving-pack-unit', function() {
                var form = this.form;
                var row = this.closest('.receiving-line');
                if (!form || !row) {
                    return;
                }
                var unit = String(this.value || '');
                var pieces = row.querySelector('.receiving-pieces-input');
                var price = getControl(form, 'price');
                row.setAttribute('data-pack-unit', unit);
                if (pieces) {
                    if (unit === 'olba' || unit === 'box') {
                        var choices = [];
                        try { choices = JSON.parse(row.getAttribute('data-box-choices') || '[]'); } catch (error) { choices = []; }
                        var savedBox = choices.find(function(box) { return box.box_kind === unit; });
                        pieces.value = savedBox ? String(Math.round(Number(savedBox.quantity) || 0)) : '';
                        if (savedBox && price) {
                            var piecePrice = Number(row.getAttribute('data-piece-price')) || 0;
                            var boxPrice = savedBox.box_cost === null || savedBox.box_cost === undefined
                                ? piecePrice * Number(savedBox.quantity)
                                : Number(savedBox.box_cost);
                            var rate = Number(config.lbpRate) || 1;
                            price.value = root.getAttribute('data-currency') === 'LBP'
                                ? new Intl.NumberFormat(config.numberLocale || 'en-US', { maximumFractionDigits: 0, useGrouping: !!config.groupThousands }).format(Math.round(boxPrice * rate / 1000) * 1000)
                                : boxPrice.toFixed(2);
                        }
                    } else {
                        pieces.value = '1';
                    }
                    pieces.defaultValue = pieces.value;
                    pieces.removeAttribute('aria-invalid');
                }
                enqueueUnit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), unit, pieces ? pieces.value : '1');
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
                if (this.name === 'pack_unit') {
                    return;
                }
                enqueueEdit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), this.name, $(this).val());
                $(this).removeData('receivingTyped');
            });
            $('#register').off('.receivingtyped', '[name="price"]').on('input.receivingtyped', '[name="price"]', function() {
                $(this).data('receivingTyped', true);
            }).on('focusout.receivingtyped', '[name="price"]', function() {
                var form = this.form;
                if (form && $(this).data('receivingTyped')) {
                    $(this).removeData('receivingTyped');
                    enqueueEdit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), 'price', $(this).val(), true);
                }
            });
            $('#register').off('keydown.receivingline', 'input,select,textarea').on('keydown.receivingline', 'input,select,textarea', function(event) {
                if (event.which === 13 || event.key === 'Enter') {
                    event.preventDefault();
                    if (scanKeyState && scanKeyState.target === this && scanKeyState.count >= 6 && scanKeyState.valid) {
                        var code = scanKeyState.text;
                        this.value = scanKeyState.before;
                        $(this).removeData('receivingTyped');
                        scanKeyState = null;
                        enqueueScan(code);
                        $('#item').focus();
                        return false;
                    }
                    var form = this.form;
                    if (form && form.id.indexOf('cart_') === 0) {
                        enqueueEdit(form.getAttribute('data-line'), form.getAttribute('data-item-id'), this.name, $(this).val(), !!$(this).data('receivingTyped'));
                        $(this).removeData('receivingTyped');
                        $('#item').focus();
                    }
                }
            });
            $('#register').off('focus.receivingselect', 'input,textarea').on('focus.receivingselect', 'input,textarea', function() {
                if (this.select) {
                    this.select();
                }
            });

            $('#recv_reference').off('input.receiving blur.receiving').on('input.receiving', function() {
                var field = 'reference';
                if (debounceTimers[field]) {
                    window.clearTimeout(debounceTimers[field]);
                }
                debounceTimers[field] = window.setTimeout(function() {
                    flushSmallField(field);
                }, 350);
            }).on('blur.receiving', function() {
                flushSmallField('reference');
            }).on('focus.receiving', function() {
                if (this.select) {
                    this.select();
                }
            });
            $('#recv_print_after_sale').off('change.receiving').on('change.receiving', function() {
                enqueueSmall('print', $(this).is(':checked'));
            });
            $('#payment_types').off('change.receiving').on('change.receiving', function() {
                enqueueSmall('paymentType', $(this).val());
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

        $(document).off('input.receivingScanBurst keydown.receivingScanBurst').on('input.receivingScanBurst', '.receiving-line input, .receiving-line textarea, #amount_tendered, #recv_reference, #item_form input:not(#item_number, [name$="[offer_number]"], [data-extra-barcode-input]), #item_form textarea', function(event) {
            if (!scanKeyState || scanKeyState.target !== this) {
                return;
            }
            var elapsed = new Date().getTime() - scanKeyState.lastTime;
            scanKeyState.valid = scanKeyState.valid && elapsed < 50;
            scanKeyState.lastTime = new Date().getTime();
        }).on('keydown.receivingScanBurst', '.receiving-line input, .receiving-line textarea, #amount_tendered, #recv_reference, #item_form input:not(#item_number, [name$="[offer_number]"], [data-extra-barcode-input]), #item_form textarea', function(event) {
            if (event.which === 13 || event.key === 'Enter') {
                if (scanKeyState && scanKeyState.target === this && scanKeyState.count >= 6 && scanKeyState.valid) {
                    event.preventDefault();
                    var code = scanKeyState.text;
                    this.value = scanKeyState.before;
                    $(this).removeData('receivingTyped');
                    scanKeyState = null;
                    enqueueScan(code);
                    if ($(this).closest('.bootstrap-dialog').length) {
                        // The open window would save when this Enter is released.
                        document.addEventListener('keyup', function(released) { released.stopPropagation(); }, { capture: true, once: true });
                    } else {
                        $('#item').focus();
                    }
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

        $(document).off('click.receivingmissingopen').on('click.receivingmissingopen', '.receiving-missing-open', function() {
            var code = this.getAttribute('data-scan') || '';
            if (code && failedScans[code] && failedScans[code].unknown) {
                openMissingBarcodeDialog(code);
            }
        });

        $(document).off('keydown.receivingmissingcapture').on('keydown.receivingmissingcapture', function(event) {
            if (event.target instanceof Element && event.target.closest('[data-extra-barcode-input]')) {
                return;
            }
            // The time of the key press itself, so a busy page cannot split one scan in two.
            var now = event.timeStamp || Date.now();
            // A scan that began before the form appeared ends here, not in a form field.
            var scanRunning = missingScan && now - missingScan.last < 100;
            if (!scanRunning && missingDialogStage !== 'choice' && missingDialogStage !== 'transition'
                && !(missingDialogStage === 'item' && missingDialogOpen && !$('#item_form').length)) {
                return;
            }
            if (event.key && event.key.length === 1 && /^[A-Za-z0-9._-]$/.test(event.key) && !event.ctrlKey && !event.altKey && !event.metaKey) {
                if (missingScan && now - missingScan.last < 100) {
                    missingScan.value += event.key;
                    missingScan.last = now;
                } else {
                    missingScan = { value: event.key, last: now };
                }
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            if ((event.key === 'Enter' || event.key === 'Tab') && missingScan) {
                var code = missingScan.value;
                missingScan = null;
                // The item form saves when Enter is released, so that part of this scan is stopped too.
                document.addEventListener('keyup', function(upEvent) {
                    if (upEvent.key === event.key) {
                        upEvent.stopImmediatePropagation();
                    }
                }, { capture: true, once: true });
                event.preventDefault();
                event.stopImmediatePropagation();
                if (code.length >= 3) {
                    enqueueScan(code);
                }
            }
        });

        $(document).off('hidden.bs.modal.receivingmissing').on('hidden.bs.modal.receivingmissing', '.bootstrap-dialog', function() {
            if (missingDialogStage === 'item') {
                endMissingDialog();
            }
        });

        $(document).off('click.receivingretry').on('click.receivingretry', '.receiving-retry', function() {
            lineGoneReason = '';
            var kind = this.getAttribute('data-retry-kind');
            var key = this.getAttribute('data-retry-key');
            if (kind === 'scan' && itemSaveBarcodes.indexOf(key) !== -1 && !(failedScans[key] && failedScans[key].noAnswer)) {
                // The item of this refused scan is being saved, and its answer adds the piece.
                return;
            }
            if (stopped) {
                if (queue.length && queue[0].type === 'add') {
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
        /** Makes Finish, a mode change, and Try again on the scan of this barcode wait for an item save on its way. The returned function ends the wait: a save that failed or got no answer stops a waiting Finish or mode change. It returns true then, and also when Finish was dropped because the last line was removed meanwhile. */
        table_support.item_save_waiting = function(barcode) {
            itemSavesWaiting++;
            if (barcode) {
                itemSaveBarcodes.push(barcode);
            }
            var ended = false;

            return function(saved) {
                if (ended) {
                    return false;
                }
                ended = true;
                itemSavesWaiting--;
                if (barcode) {
                    itemSaveBarcodes.splice(itemSaveBarcodes.indexOf(barcode), 1);
                }
                var finishWasDropped = finishDropped;
                if (itemSavesWaiting === 0) {
                    finishDropped = false;
                }
                var modeChangeStopped = !saved && modeSubmitRequested;
                if (modeChangeStopped) {
                    modeSubmitRequested = false;
                    setModeValues(lastModeValues);
                }
                if (!saved && (finishRequested || finishWasDropped)) {
                    finishRequested = false;
                    $('.receiving-finish-error').empty();

                    return true;
                }
                if (modeChangeStopped) {
                    return true;
                }
                if (saved && modeSubmitRequested && queue.length === 0 && !inFlight) {
                    submitModeChange();

                    return false;
                }
                maybeFinish();

                return false;
            };
        };
        /** Returns the pending action when it belongs to this form's item, and the form's own action when another window was opened meanwhile. */
        var itemFormAction = function(itemId) {
            var formItem = Number(itemId) > 0 ? String(itemId) : '';
            if (String(pendingDialogAction.itemId || '') === formItem) {
                return pendingDialogAction;
            }
            return formItem ? { type: 'refresh', itemId: formItem } : { type: 'add' };
        };
        /** Allows a new scan after a lost item save, unless this form edits an existing receiving line. */
        table_support.scan_again_after_no_answer = function(itemId) {
            return itemFormAction(itemId).type !== 'refresh';
        };
        /** Captures the action for the form of one item, or of a new item (-1), so a later dialog cannot receive its answer. */
        table_support.item_save_handler = function(itemId) {
            var action = itemFormAction(itemId);
            var handler = function(resource, response) {
                if (pendingDialogAction === action) {
                    pendingDialogAction = { type: 'add' };
                }
                if (action.type === 'refresh') {
                    enqueueRefresh(action.itemId);
                } else if (action.type === 'missingUpdate') {
                    enqueueAssignedBarcode(action.barcode, response.id || action.itemId);
                } else if (action.type === 'missingAdd') {
                    enqueueAssignedBarcode(action.barcode, response.id, true);
                } else {
                    enqueueScan(response.id);
                }
            };
            handler.barcode = action.barcode;

            return handler;
        };
        /** Adds or refreshes a receiving line after an item form saves successfully. */
        table_support.handle_submit = function(resource, response) {
            table_support.item_save_handler(pendingDialogAction.itemId)(resource, response);
        };

        var bootstrapReference = $('#recv_reference').val() || '';
        smallServerValues.reference = bootstrapReference;
        smallServerValues.supplier = $('#receiving_supplier_id').val() || '';
        smallServerValues.print = $('#recv_print_after_sale').is(':checked');
        smallServerValues.paymentType = $('#payment_types').val() || '';
        readServerOp(root);
        lastModeValues = readModeValues();
        showRecoveryNotice();
        bindReceivingHandlers();
        updateReceivingChangeDue();
        markReceivingFades(getCurrentRoot());
        $(window).off('resize.receivingFades').on('resize.receivingFades', function() {
            markReceivingFades(getCurrentRoot());
        });
        if ($('#receiving_supplier_name').length && !$('#receiving_supplier_id').val() && !$('.receiving-line').length) {
            $('#receiving_supplier_name').focus();
        } else {
            $('#item').focus();
        }
    });
}(jQuery));
