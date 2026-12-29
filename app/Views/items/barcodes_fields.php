<?php
/** @var array<int, string> $extra_barcodes Saved barcodes by barcode ID. */
/** @var bool $show_extra_barcodes */
/** @var string $receiving_scanned_barcode */
/** @var string $receiving_box_full_code */
/** @var bool $receiving_scan_requires_choice */
/** @var object $item_info */
if (! $show_extra_barcodes) {
    return;
}
$extra_barcode_count = count($extra_barcodes);
$newest_barcode_ids  = array_slice(array_keys($extra_barcodes), 0, 3);
?>
<div class="form-group form-group-sm item-barcodes">
    <div class="col-xs-3">&nbsp;</div>
    <div class="col-xs-8">
        <label class="checkbox-inline">
            <input type="checkbox" id="extra_barcodes_enabled"<?= $extra_barcode_count > 0 ? ' checked' : '' ?>>
            <?= esc(lang('Items.extra_barcodes_enabled')) ?>
        </label>
        <div id="extra_barcodes_panel" class="well well-sm item-barcodes-panel"<?= $extra_barcode_count > 0 ? '' : ' hidden' ?>>
            <div class="item-barcodes-add">
                <input type="text" class="form-control input-sm" id="extra_barcode_input" dir="ltr" placeholder="<?= esc(lang('Items.extra_barcode_scan'), 'attr') ?>" aria-label="<?= esc(lang('Items.extra_barcode_scan'), 'attr') ?>" autocomplete="off" data-extra-barcode-input>
                <button type="button" class="btn btn-default btn-sm" id="add_extra_barcode"><?= esc(lang('Items.extra_barcode_add')) ?></button>
            </div>
            <div id="extra_barcode_alert" class="text-danger item-barcodes-alert" role="alert" aria-live="assertive" hidden></div>
            <div class="item-barcodes-count" id="extra_barcode_count" aria-live="polite"<?= $extra_barcode_count === 0 ? ' hidden' : '' ?>><?= esc(lang('Items.extra_barcode_count', [$extra_barcode_count])) ?></div>
            <ul class="item-barcodes-list" id="extra_barcode_list"<?= $extra_barcode_count === 0 ? ' hidden' : '' ?>>
                <?php foreach ($extra_barcodes as $barcode_id => $barcode) { ?>
                    <li data-extra-barcode-row data-original="1" data-barcode="<?= esc($barcode, 'attr') ?>"<?= in_array($barcode_id, $newest_barcode_ids, true) ? '' : ' hidden' ?>>
                        <bdi dir="ltr"><?= esc($barcode) ?></bdi>
                        <span class="item-extra-barcode-actions">
                            <a class="btn btn-default btn-xs" target="_blank" rel="noopener" href="<?= esc(site_url('items/printExtraBarcodeLabel/' . $barcode_id), 'attr') ?>" data-print-offer-label><?= esc(lang('Items.offer_label')) ?></a>
                            <button type="button" class="btn btn-default btn-xs" data-remove-extra-barcode aria-label="<?= esc(lang('Items.extra_barcode_remove_accessible', [$barcode]), 'attr') ?>"><?= esc(lang('Items.extra_barcode_remove')) ?></button>
                        </span>
                    </li>
                <?php } ?>
            </ul>
            <?php if ($extra_barcode_count > 3) { ?>
                <button type="button" class="btn btn-default btn-block item-barcodes-more" id="extra_barcode_more" aria-expanded="false">
                    <span class="glyphicon glyphicon-chevron-down" aria-hidden="true"></span> <?= esc(lang('Items.extra_barcode_show_all', [$extra_barcode_count])) ?>
                </button>
            <?php } else { ?>
                <button type="button" class="btn btn-default btn-block item-barcodes-more" id="extra_barcode_more" aria-expanded="false" hidden></button>
            <?php } ?>
        </div>
        <div class="help-block item-barcodes-hint" id="extra_barcode_hint"<?= $extra_barcode_count > 0 ? '' : ' hidden' ?>><?= esc(lang('Items.extra_barcode_hint')) ?></div>
        <div class="text-danger item-barcodes-alert" id="extra_barcode_remove_first" role="alert" hidden><?= esc(lang('Items.extra_barcode_remove_first')) ?></div>
    </div>
</div>

<script type="text/javascript">
    (function() {
        var originalBarcodes = new Set(<?= json_encode(array_map('strtolower', array_values($extra_barcodes)), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
        var receivingBarcode = <?= json_encode($receiving_scan_requires_choice ? $receiving_scanned_barcode : '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        var form = document.getElementById('item_form');
        var list = document.getElementById('extra_barcode_list');
        // The label button of each saved barcode, so a barcode that is removed and added again before saving gets it back.
        var labelButtons = new Map(Array.from(list.querySelectorAll('[data-print-offer-label]')).map(function(button) {
            return [button.closest('[data-extra-barcode-row]').getAttribute('data-barcode').toLowerCase(), button.cloneNode(true)];
        }));
        var input = document.getElementById('extra_barcode_input');
        var checkbox = document.getElementById('extra_barcodes_enabled');
        var panel = document.getElementById('extra_barcodes_panel');
        var alertBox = document.getElementById('extra_barcode_alert');
        var countLabel = document.getElementById('extra_barcode_count');
        var moreButton = document.getElementById('extra_barcode_more');
        var hint = document.getElementById('extra_barcode_hint');
        var removeFirst = document.getElementById('extra_barcode_remove_first');
        var receivingPanel = document.getElementById('receiving_barcode_choice');
        var receivingQuestion = document.getElementById('receiving_barcode_question');
        var receivingStatus = document.getElementById('receiving_barcode_status');
        var receivingPieceButton = document.getElementById('receiving_barcode_piece');
        var receivingBoxButton = document.getElementById('receiving_barcode_box');
        var originalMainBarcode = String(document.getElementById('item_number').value || '');
        var addedInputs = new Map();
        var removedInputs = new Map();
        var receivingChoice = 'ask';
        var receivingBoxRow = null;
        var receivingBoxCreated = false;
        var messages = <?= json_encode([
            'count'                => lang('Items.extra_barcode_count', ['{0}']),
            'duplicate'            => lang('Items.extra_barcode_duplicate', ['{0}']),
            'main'                 => lang('Items.extra_barcode_main', ['{0}']),
            'invalid'              => lang('Items.extra_barcode_invalid', ['{0}']),
            'form_conflict'        => lang('Items.extra_barcode_form_conflict', ['{0}']),
            'error'                => lang('Items.extra_barcode_error'),
            'remove'               => lang('Items.extra_barcode_remove_accessible', ['{0}']),
            'remove_button'        => lang('Items.extra_barcode_remove'),
            'show_all'             => lang('Items.extra_barcode_show_all', ['{0}']),
            'show_less'            => lang('Items.extra_barcode_show_less'),
            'receiving_title'      => lang('Items.extra_barcode_receiving_title'),
            'receiving_question'   => lang('Items.extra_barcode_receiving_question'),
            'receiving_piece'      => lang('Items.extra_barcode_receiving_piece'),
            'receiving_box'        => lang('Items.extra_barcode_receiving_box'),
            'receiving_choose'     => lang('Items.extra_barcode_receiving_choose'),
            'receiving_piece_done' => lang('Items.extra_barcode_receiving_piece_done'),
            'receiving_box_done'   => lang('Items.extra_barcode_receiving_box_done'),
            'receiving_change'     => lang('Items.extra_barcode_receiving_change'),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

        /** Returns the visible barcode rows in newest-first order. */
        function barcodeRows() {
            return Array.prototype.slice.call(list.querySelectorAll('[data-extra-barcode-row]'));
        }

        /** Shows a localized message as text and updates its accessibility state. */
        function showAlert(message) {
            alertBox.textContent = message || '';
            alertBox.hidden = !message;
        }

        /** Displays a barcode inside a left-to-right isolate while keeping the complete message as text. */
        function showBarcodeAlert(message, barcode) {
            var text = String(message || '');
            var code = String(barcode || '');
            var at = text.indexOf(code);
            if (!code || at < 0) {
                showAlert(text);
                return;
            }
            alertBox.replaceChildren(document.createTextNode(text.slice(0, at)));
            var isolate = document.createElement('bdi');
            isolate.dir = 'ltr';
            isolate.textContent = code;
            alertBox.appendChild(isolate);
            alertBox.appendChild(document.createTextNode(text.slice(at + code.length)));
            alertBox.hidden = false;
        }

        /** Displays an owner refusal with barcode and owner text isolated from surrounding Arabic text. */
        function showOwnerAlert(result) {
            var message = String(result.message || '');
            var barcode = String(result.barcode || '');
            var owner = String(result.owner || '');
            var barcodeAt = message.indexOf(barcode);
            var ownerAt = message.indexOf(owner, barcodeAt < 0 ? 0 : barcodeAt + barcode.length);
            alertBox.replaceChildren();
            if (barcodeAt < 0 || ownerAt < 0) {
                alertBox.textContent = message;
            } else {
                alertBox.appendChild(document.createTextNode(message.slice(0, barcodeAt)));
                var code = document.createElement('bdi');
                code.dir = 'ltr';
                code.textContent = barcode;
                alertBox.appendChild(code);
                alertBox.appendChild(document.createTextNode(message.slice(barcodeAt + barcode.length, ownerAt)));
                var name = document.createElement('bdi');
                name.dir = 'auto';
                name.textContent = owner;
                alertBox.appendChild(name);
                alertBox.appendChild(document.createTextNode(message.slice(ownerAt + owner.length)));
            }
            alertBox.hidden = !message;
        }

        /** Clears a handled scanner entry and leaves the barcode input ready for the next scan. */
        function readyScannerInput(focusInput) {
            if (focusInput) {
                input.value = '';
                input.focus();
            }
        }

        /** Updates the count and collapsed or expanded list state. */
        function updateList() {
            var rows = barcodeRows();
            var expanded = moreButton.getAttribute('aria-expanded') === 'true';
            countLabel.textContent = messages.count.replace('{0}', String(rows.length));
            countLabel.hidden = rows.length === 0;
            list.hidden = rows.length === 0;
            rows.forEach(function(row, index) { row.hidden = !expanded && index >= 3; });
            moreButton.hidden = rows.length <= 3;
            if (rows.length > 3) {
                var showLess = expanded;
                moreButton.setAttribute('aria-expanded', showLess ? 'true' : 'false');
                moreButton.replaceChildren();
                var icon = document.createElement('span');
                icon.className = 'glyphicon glyphicon-chevron-' + (showLess ? 'up' : 'down');
                icon.setAttribute('aria-hidden', 'true');
                moreButton.appendChild(icon);
                moreButton.appendChild(document.createTextNode(' ' + (showLess
                    ? messages.show_less
                    : messages.show_all.replace('{0}', String(rows.length)))));
            }
        }

        /** Adds one barcode row using text nodes and puts it at the top of the list. */
        function addRow(barcode, original) {
            var row = document.createElement('li');
            row.setAttribute('data-extra-barcode-row', '');
            row.setAttribute('data-original', original ? '1' : '0');
            row.setAttribute('data-barcode', barcode);
            var code = document.createElement('bdi');
            code.dir = 'ltr';
            code.textContent = barcode;
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-default btn-xs';
            remove.setAttribute('data-remove-extra-barcode', '');
            remove.setAttribute('aria-label', messages.remove.replace('{0}', barcode));
            remove.textContent = messages.remove_button;
            row.appendChild(code);
            var actions = document.createElement('span');
            actions.className = 'item-extra-barcode-actions';
            var labelButton = labelButtons.get(barcode.toLowerCase());
            if (labelButton) actions.appendChild(labelButton.cloneNode(true));
            actions.appendChild(remove);
            row.appendChild(actions);
            list.insertBefore(row, list.firstChild);
            updateList();
            return row;
        }

        /** Expands or collapses the full barcode list. */
        moreButton.addEventListener('click', function() {
            var expanded = moreButton.getAttribute('aria-expanded') === 'true';
            moreButton.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            updateList();
        });

        /** Adds or removes a hidden change field without replacing the saved barcode list. */
        function hiddenField(name, barcode) {
            var field = document.createElement('input');
            field.type = 'hidden';
            field.name = name;
            field.value = barcode;
            form.appendChild(field);
            return field;
        }

        /** Removes one pending hidden field from a diff map. */
        function removeHidden(map, key) {
            if (map.has(key)) {
                map.get(key).remove();
                map.delete(key);
            }
        }

        /** Finds a matching barcode in the main, box, or offer inputs. */
        function formConflict(barcode) {
            var needle = barcode.toLowerCase();
            var main = document.getElementById('item_number');
            if (main && String(main.value || '').trim().toLowerCase() === needle) {
                return 'main';
            }
            var fields = form.querySelectorAll('[data-box-barcode], [data-offer-barcode]');
            for (var index = 0; index < fields.length; index++) {
                if (String(fields[index].value || '').trim().toLowerCase() === needle) {
                    return 'other';
                }
            }
            return '';
        }

        /** Finds the current placement of a receiving barcode in the item form. */
        function receivingPlacement() {
            if (!receivingBarcode) return '';
            var code = receivingBarcode.toLowerCase();
            var main = document.getElementById('item_number');
            if (main && String(main.value || '').trim().toLowerCase() === code) return 'main';
            if (barcodeRows().some(function(row) { return row.getAttribute('data-barcode').toLowerCase() === code; })) return 'piece';
            var boxes = form.querySelectorAll('[data-box-barcode]');
            for (var index = 0; index < boxes.length; index++) {
                if (String(boxes[index].value || '').trim().toLowerCase() === code) return 'box';
            }
            return '';
        }

        /** Displays the pending receiving choice or the selected destination. */
        function updateBoxChoice() {
            if (!receivingPanel) return;
            var fullMessage = document.getElementById('receiving_box_full_message');
            var boxRows = Array.prototype.slice.call(form.querySelectorAll('[data-item-box-row]'));
            var hasEmptyBox = boxRows.some(function(row) {
                var field = row.querySelector('[data-box-barcode]');
                return field && String(field.value || '').trim() === '';
            });
            receivingBoxButton.disabled = !hasEmptyBox && boxRows.length >= 2;
            if (fullMessage) fullMessage.hidden = receivingChoice !== 'ask' || !receivingBoxButton.disabled;
        }

        /** Displays the pending receiving choice or the selected destination. */
        function updateReceivingChoice() {
            if (!receivingPanel) return;
            updateBoxChoice();
            var placement = receivingPlacement();
            if (placement) receivingChoice = placement === 'main' ? 'piece' : placement;
            else if (receivingChoice !== 'ask') receivingChoice = 'ask';
            receivingQuestion.hidden = receivingChoice !== 'ask';
            receivingPieceButton.hidden = receivingChoice !== 'ask';
            receivingBoxButton.hidden = receivingChoice !== 'ask';
            receivingStatus.replaceChildren();
            receivingStatus.hidden = receivingChoice === 'ask';
            if (receivingChoice !== 'ask') {
                var prefix = document.createTextNode(receivingChoice === 'piece' ? messages.receiving_piece_done : messages.receiving_box_done);
                var code = document.createElement('bdi');
                code.dir = 'ltr';
                code.textContent = receivingBarcode;
                var change = document.createElement('button');
                change.type = 'button';
                change.className = 'btn btn-default btn-sm';
                change.textContent = messages.receiving_change;
                change.addEventListener('click', changeReceivingChoice);
                receivingStatus.appendChild(prefix);
                receivingStatus.appendChild(code);
                receivingStatus.appendChild(document.createElement('br'));
                receivingStatus.appendChild(change);
            }
            if (receivingChoice !== 'ask') receivingStatus.classList.remove('text-danger');
        }

        /** Removes the receiving barcode from its current destination and restores the choice prompt. */
        function changeReceivingChoice() {
            var code = receivingBarcode.toLowerCase();
            var main = document.getElementById('item_number');
            if (main && String(main.value || '').trim().toLowerCase() === code) {
                main.value = originalMainBarcode;
                $(main).trigger('input');
            }
            barcodeRows().forEach(function(row) {
                if (row.getAttribute('data-barcode').toLowerCase() === code) {
                    row.querySelector('[data-remove-extra-barcode]').click();
                }
            });
            var createdField = receivingBoxCreated && receivingBoxRow ? receivingBoxRow.querySelector('[data-box-barcode]') : null;
            var removeCreatedRow = createdField !== null && String(createdField.value || '').trim().toLowerCase() === code;
            var boxes = form.querySelectorAll('[data-box-barcode]');
            for (var index = 0; index < boxes.length; index++) {
                if (String(boxes[index].value || '').trim().toLowerCase() === code) {
                    boxes[index].value = '';
                    $(boxes[index]).trigger('input');
                }
            }
            if (removeCreatedRow) {
                var remove = receivingBoxRow.querySelector('[data-remove-item-box]');
                if (remove) remove.click();
                receivingBoxCreated = false;
                receivingBoxRow = null;
            }
            receivingChoice = 'ask';
            updateReceivingChoice();
        }

        /** Places a typed or scanned barcode in the local list and asks the server to check ownership. */
        function addBarcode(rawBarcode, focusInput) {
            var barcode = String(rawBarcode || '').trim();
            if (!barcode) {
                readyScannerInput(focusInput);
                return null;
            }
            var key = barcode.toLowerCase();
            if (barcodeRows().some(function(row) { return row.getAttribute('data-barcode').toLowerCase() === key; })) {
                showBarcodeAlert(messages.duplicate.replace('{0}', barcode), barcode);
                readyScannerInput(focusInput);
                return null;
            }
            var conflict = formConflict(barcode);
            if (conflict === 'main') {
                showBarcodeAlert(messages.main.replace('{0}', barcode), barcode);
                readyScannerInput(focusInput);
                return null;
            }
            if (conflict === 'other') {
                showBarcodeAlert(messages.form_conflict.replace('{0}', barcode), barcode);
                readyScannerInput(focusInput);
                return null;
            }
            if (!/^[A-Za-z0-9._-]{1,255}$/.test(barcode) || (/^\d+$/.test(barcode) && barcode.length < 8)) {
                showBarcodeAlert(messages.invalid.replace('{0}', barcode), barcode);
                readyScannerInput(focusInput);
                return null;
            }

            var wasRemoved = removedInputs.has(key);
            if (wasRemoved) removeHidden(removedInputs, key);
            var isOriginal = originalBarcodes.has(key);
            if (!isOriginal && !wasRemoved) addedInputs.set(key, hiddenField('extra_barcodes_added[]', barcode));
            checkbox.checked = true;
            panel.hidden = false;
            hint.hidden = false;
            removeFirst.hidden = true;
            showAlert('');
            var row = addRow(barcode, isOriginal);
            input.value = '';
            if (focusInput) input.focus();
            updateReceivingChoice();

            $.post(<?= json_encode(site_url('items/checkExtraBarcode'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, {
                barcode: barcode,
                item_id: <?= json_encode((int) $item_info->item_id) ?>,
                main_barcode: String(document.getElementById('item_number').value || '')
            }).done(function(response) {
                var result = response;
                if (typeof result === 'string') {
                    try { result = JSON.parse(result); } catch (error) { /* The plain response is a localized error. */ }
                }
                if (result === true || result === 'true' || result === null || !row.parentNode) return;
                row.remove();
                removeHidden(addedInputs, key);
                if (wasRemoved && !removedInputs.has(key)) removedInputs.set(key, hiddenField('extra_barcodes_removed[]', barcode));
                updateList();
                if (result && typeof result === 'object' && result.message) showOwnerAlert(result);
                else if (typeof result === 'string') showBarcodeAlert(result, barcode);
                else showAlert(messages.error);
                updateReceivingChoice();
            }).fail(function() {
                if (!row.parentNode) return;
                row.remove();
                removeHidden(addedInputs, key);
                if (wasRemoved && !removedInputs.has(key)) removedInputs.set(key, hiddenField('extra_barcodes_removed[]', barcode));
                updateList();
                showAlert(messages.error);
                updateReceivingChoice();
            });
            return row;
        }

        /** Adds the unknown receiving barcode as a piece barcode and keeps the scanner input ready. */
        function chooseReceivingPiece() {
            receivingChoice = 'piece';
            checkbox.checked = true;
            panel.hidden = false;
            hint.hidden = false;
            var row = addBarcode(receivingBarcode, true);
            if (row) updateReceivingChoice();
        }

        /** Places the unknown receiving barcode in an empty or newly created box row. */
        function chooseReceivingBox() {
            if (receivingBoxButton.disabled) return;
            var rows = Array.prototype.slice.call(form.querySelectorAll('[data-item-box-row]'));
            var emptyRow = rows.find(function(row) {
                var field = row.querySelector('[data-box-barcode]');
                return field && String(field.value || '').trim() === '';
            });
            receivingBoxCreated = !emptyRow;
            receivingBoxRow = emptyRow || addItemBoxRow({ barcode: receivingBarcode }, true)[0];
            var field = receivingBoxRow.querySelector('[data-box-barcode]');
            field.value = receivingBarcode;
            $(field).trigger('input');
            receivingChoice = 'box';
            updateReceivingChoice();
            var kind = receivingBoxRow.querySelector('[data-box-kind]');
            kind.scrollIntoView({ block: 'center' });
            kind.focus({ preventScroll: true });
        }

        /** Removes a barcode row and records only the requested removal or addition cancellation. */
        list.addEventListener('click', function(event) {
            var button = event.target.closest('[data-remove-extra-barcode]');
            if (!button) return;
            var row = button.closest('[data-extra-barcode-row]');
            var barcode = row.getAttribute('data-barcode');
            var key = barcode.toLowerCase();
            if (row.getAttribute('data-original') === '1') {
                if (!removedInputs.has(key)) removedInputs.set(key, hiddenField('extra_barcodes_removed[]', barcode));
            } else {
                removeHidden(addedInputs, key);
            }
            row.remove();
            showAlert('');
            updateList();
            updateReceivingChoice();
        });

        /** Stops unchecking while saved or pending barcode rows remain. */
        checkbox.addEventListener('change', function() {
            if (!checkbox.checked && barcodeRows().length > 0) {
                checkbox.checked = true;
                removeFirst.hidden = false;
                return;
            }
            panel.hidden = !checkbox.checked;
            hint.hidden = !checkbox.checked;
            removeFirst.hidden = true;
        });

        document.getElementById('add_extra_barcode').addEventListener('click', function() { addBarcode(input.value, true); });
        input.addEventListener('keydown', function(event) {
            if (event.which === 13) {
                event.preventDefault();
                addBarcode(input.value, true);
            } else if (event.which === 9 && String(input.value || '').trim() !== '') {
                event.preventDefault();
                addBarcode(input.value, true);
            }
        });
        /** Refuses a save and leaves the window's Save button usable after the dialog has disabled it. */
        function refuseSave(event) {
            event.preventDefault();
            event.stopImmediatePropagation();
            setTimeout(function() { $('#submit').prop('disabled', false).css('opacity', ''); }, 0);
        }

        $(form).on('submit.itemBarcodes', function(event) {
            if (String(input.value || '').trim() !== '' && addBarcode(input.value, false) === null) {
                refuseSave(event);
                input.focus();
                return;
            }
            updateReceivingChoice();
            if (receivingBarcode && receivingPlacement() === '') {
                refuseSave(event);
                receivingStatus.textContent = messages.receiving_choose;
                receivingStatus.hidden = false;
                receivingStatus.classList.add('text-danger');
                receivingQuestion.hidden = false;
                receivingPieceButton.hidden = false;
                receivingBoxButton.hidden = false;
                return;
            }
            if (receivingStatus) receivingStatus.classList.remove('text-danger');
        });

        if (receivingPieceButton) receivingPieceButton.addEventListener('click', chooseReceivingPiece);
        if (receivingBoxButton) receivingBoxButton.addEventListener('click', chooseReceivingBox);
        form.addEventListener('input', function(event) {
            if (event.target.id === 'item_number' || event.target.matches('[data-box-barcode]')) updateReceivingChoice();
        });
        new MutationObserver(updateBoxChoice).observe(form, { childList: true, subtree: true });

        updateList();
        updateReceivingChoice();
    }());
</script>
