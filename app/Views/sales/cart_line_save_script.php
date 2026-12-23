<?php
/** @var bool $restaurant_till */
?>
        const restaurantTill = <?= $restaurant_till ? 'true' : 'false' ?>;
        const cartLineUpdatedMessage = <?= json_encode(lang('Sales.cart_line_updated')) ?>;
        const wholeSaleDiscountNotAppliedMessage = <?= json_encode(lang('Sales.whole_sale_discount_not_applied')) ?>;
        const cartLineSaveErrorMessage = <?= json_encode(lang('Sales.error_editing_item')) ?>;
        const cartLineSuccessNoticeKey = 'ospos_cart_line_success_notice';
        const cartLineFieldNames = ['price', 'quantity', 'description', 'serialnumber', 'discounted_total'];
        const cartActionSelector = 'a, button, .btn, input[type="submit"], input[type="button"], input[type="reset"]';
        let saving = false, savingNotify = false, waitingSave = null, cartFormBeingSent = null, sentLine = null;
        let pointerActionPending = false, lastFinishingNoticeAt = 0;

        const cartForms = () => Array.from(document.querySelectorAll('form[id^="cart_"]'));
        /** Finds a field of a cart line. The browser moves these forms out of the table, so their fields are linked by the form attribute only. */
        const formField = (form, name) => form ? Array.from(form.elements).find((field) => field.name === name) || null : null;
        const discountIsUnsaved = (form) => {
            const amount = formField(form, 'discount');
            return Boolean(amount && amount.value !== amount.defaultValue);
        };
        const formIsUnsaved = (form) => Array.from(form.elements).some((field) => field.type !== 'hidden'
            && cartLineFieldNames.includes(field.name) && field.value !== field.defaultValue) || discountIsUnsaved(form);
        const unsavedForm = () => cartForms().find(formIsUnsaved) || null;
        const showTillNotice = (message, type) => {
            if (restaurantTill) {
                $.notify({ message }, { type });
            } else {
                const notice = document.getElementById('till_notice');
                if (notice) {
                    const alert = document.createElement('div');
                    alert.className = `alert alert-${type}`;
                    alert.setAttribute('role', 'status');
                    alert.textContent = message;
                    notice.replaceChildren(alert);
                }
            }
            lastFinishingNoticeAt = Date.now();
        };
        const stopEvent = (event) => { event.preventDefault(); event.stopImmediatePropagation(); };
        const requestPendingLineSave = (form) => {
            if (form) saveLine(form, true);
            else if (saving) savingNotify = true;
            else if (waitingSave) waitingSave.notify = true;
        };
        const wholeSaleDiscountIsPending = () => {
            if (restaurantTill) return false;
            const amount = document.getElementById('sale_discount_input');
            if (!amount) return false;
            return amount.value !== amount.defaultValue || amount.validity.badInput;
        };
        const showWholeSaleDiscountWarning = () => {
            showTillNotice(wholeSaleDiscountNotAppliedMessage, 'warning');
            document.getElementById('sale_discount_input')?.focus();
        };
        const isFinishingAction = (action) => action.matches(
            '#finish_sale_button, #complete_sale_button, #add_payment_button, #finish_invoice_button, #suspend_sale_button'
        );
        const showCartLineSuccessNotice = () => {
            try {
                const message = sessionStorage.getItem(cartLineSuccessNoticeKey);
                sessionStorage.removeItem(cartLineSuccessNoticeKey);
                if (message && !document.querySelector('.alert-danger')) showTillNotice(message, 'success');
            } catch (error) { return; }
        };

        /** Remembers typed values that are not saved yet, so replacing the register does not lose them. On the line just saved, only what changed after it was sent is kept. */
        const capturePendingRegisterValues = () => {
            const fields = [];
            for (const form of cartForms()) {
                const changedSinceSent = (field) => sentLine?.formId !== form.id || sentLine.values.get(field) !== field.value;
                Array.from(form.elements).forEach((field) => {
                    if (cartLineFieldNames.includes(field.name) && field.type !== 'hidden' && field.value !== field.defaultValue && changedSinceSent(field)) {
                        fields.push({ formId: form.id, name: field.name, value: field.value });
                    }
                });
                const amount = formField(form, 'discount');
                if (discountIsUnsaved(form) && changedSinceSent(amount)) {
                    fields.push({ formId: form.id, name: 'discount', value: amount.value, amountTyped: amount.dataset.amountTyped === 'true' });
                }
            }
            const amount = document.getElementById('sale_discount_input');
            const wholeSale = wholeSaleDiscountIsPending() && amount
                ? { amount: amount.value, hadFocus: amount === document.activeElement } : null;
            return { fields, wholeSale };
        };
        const restorePendingRegisterValues = (saved) => {
            for (const entry of saved.fields) {
                const field = formField(document.getElementById(entry.formId), entry.name);
                if (!field) continue;
                field.value = entry.value;
                if (entry.name === 'discount' && entry.amountTyped) field.dataset.amountTyped = 'true';
            }
            if (!saved.wholeSale) return;
            const amount = document.getElementById('sale_discount_input');
            if (amount) amount.value = saved.wholeSale.amount;
            if (saved.wholeSale.hadFocus) amount?.focus();
        };

        /** Saves one cart line once. The shop till keeps the page, so a scan made meanwhile is queued; the restaurant till loads a new page. */
        const saveLine = (form, notify, force = false) => {
            if (!form?.id.startsWith('cart_') || registerRecoveryInProgress) return;
            if (saving) {
                savingNotify = savingNotify || Boolean(notify);
                waitingSave = { notify: savingNotify };
                return;
            }
            if (addItemInFlight) { waitingSave = { notify: Boolean(waitingSave?.notify || notify) }; return; }
            if (!force && !formIsUnsaved(form)) return;
            savingNotify = Boolean(notify);
            if (restaurantTill) {
                if (notify) {
                    try {
                        sessionStorage.setItem(cartLineSuccessNoticeKey, cartLineUpdatedMessage);
                    } catch (error) { /* The line still saves when storage is unavailable. */ }
                }
                form.requestSubmit();
                return;
            }
            saving = true;
            addItemInFlight = true;
            cartFormBeingSent = form;
            sentLine = { formId: form.id, values: new Map(Array.from(form.elements).map((field) => [field, field.value])) };
            $(form).ajaxSubmit({
                dataType: 'html', timeout: 10000,
                success: function(response) {
                    const responseDocument = document.implementation.createHTMLDocument('line-save-response');
                    responseDocument.documentElement.innerHTML = typeof response === 'string' ? response : '';
                    const refused = Boolean(responseDocument.querySelector('.alert-danger'));
                    if (renderAddItemResponse(response) && !refused && savingNotify) showTillNotice(cartLineUpdatedMessage, 'success');
                },
                error: function() { recoverRegister(cartLineSaveErrorMessage); },
                complete: function() {
                    if (registerRecoveryInProgress) return;
                    saving = false; addItemInFlight = false; savingNotify = false; sentLine = null;
                    continueAfterRegisterRequest();
                },
            });
            cartFormBeingSent = null;
        };
        /** Runs what waited for the last request: first a typed line change, then the next scan. */
        const continueAfterRegisterRequest = () => {
            if (registerRecoveryInProgress) return;
            addItemInFlight = false;
            if (waitingSave) {
                const notify = waitingSave.notify;
                waitingSave = null;
                const form = unsavedForm();
                if (form) { saveLine(form, notify); return; }
            }
            const form = pendingItemScans.length ? unsavedForm() : null;
            if (form) { saveLine(form, false); return; }
            if (pendingItemScans.length) {
                submitItemScan(pendingItemScans.shift(), $('#item').val());
                return;
            }
            $('#item').focus();
        };

        document.addEventListener('submit', function(event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.id.startsWith('cart_')) return;
            if (restaurantTill) {
                if (saving) { stopEvent(event); } else saving = true;
                return;
            }
            if (cartFormBeingSent === form) return;
            stopEvent(event);
            saveLine(form, false, true);
        }, true);
        document.addEventListener('input', function(event) {
            const field = event.target;
            if (field.name === 'discount' && field.form?.id.startsWith('cart_') && field.type !== 'hidden') field.dataset.amountTyped = 'true';
        });
        document.addEventListener('change', function(event) {
            const field = event.target;
            if (field.name === 'discount' && field.type !== 'hidden') {
                event.stopImmediatePropagation();
                return;
            }
            if (cartLineFieldNames.includes(field.name) && field.value !== field.defaultValue) {
                saveLine(field.form, pointerActionPending);
            }
        }, true);
        document.addEventListener('focusout', function(event) {
            const field = event.target, control = field.closest('.shop-discount-control, .restaurant-discount-control');
            if (control) {
                if ((event.relatedTarget && control.contains(event.relatedTarget)) || document.activeElement === field) return;
                if (field.form && discountIsUnsaved(field.form)) saveLine(field.form, pointerActionPending);
            } else if (cartLineFieldNames.includes(field.name) && field.value !== field.defaultValue) {
                saveLine(field.form, pointerActionPending);
            }
        });
        document.addEventListener('keydown', function(event) {
            if (event.key !== 'Enter' || !event.target.form?.id.startsWith('cart_')) return;
            stopEvent(event);
            saveLine(event.target.form, false, true);
        }, true);
        // The click can arrive after the save has replaced the button, so remember where the press started.
        document.addEventListener('pointerdown', function(event) {
            const action = event.target.closest?.(cartActionSelector);
            if (!action || action.matches('.cart-line-refresh, .restaurant-line-step, #cancel_sale_button, .quick-category-item')
                || action.closest('.quick-category-item')) {
                pointerActionPending = false;
                return;
            }
            pointerActionPending = Boolean(unsavedForm());
        }, true);
        // A press on any button while a line change is unsaved saves the change and stops; the cashier presses again.
        document.addEventListener('click', function(event) {
            const action = event.target.closest?.(cartActionSelector);
            if (!action || action.id === 'cancel_sale_button' || action.closest('.quick-category-item')) return;
            if (action.matches('.cart-line-refresh')) {
                stopEvent(event);
                saveLine(document.getElementById(action.dataset.cartForm), false, true);
                return;
            }
            const dirtyForm = unsavedForm();
            // + and − save their own line. A change typed on another line is saved first.
            if (action.matches('.restaurant-line-step') && (!dirtyForm || dirtyForm === action.closest('td')?.querySelector('input')?.form)) return;
            if (pointerActionPending || dirtyForm || saving || waitingSave) {
                pointerActionPending = false;
                stopEvent(event);
                requestPendingLineSave(dirtyForm);
                return;
            }
            if (isFinishingAction(action) && Date.now() - lastFinishingNoticeAt < 500) {
                stopEvent(event);
                return;
            }
            if (isFinishingAction(action) && wholeSaleDiscountIsPending()) {
                stopEvent(event);
                showWholeSaleDiscountWarning();
            }
        }, true);

        /** F12 stops Chrome DevTools opening and completes the sale. With an unsaved line change it saves that first, and the next F12 completes. */
        const handleF12Shortcut = function(event) {
            if (event.key !== 'F12' && event.keyCode !== 123) return;
            event.preventDefault();
            if (event.repeat || $('.modal:visible').length) return;
            const activeField = document.activeElement;
            if (activeField.matches('input[name="item_number"], input[name="name"], input[name="item_description"]')) {
                activeField.blur();
                return;
            }
            if (!f12ShortcutEnabled || registerRecoveryInProgress) return;
            const dirtyForm = unsavedForm();
            if (dirtyForm || saving || addItemInFlight || pendingItemScans.length) {
                requestPendingLineSave(dirtyForm);
                return;
            }
            if (wholeSaleDiscountIsPending()) {
                showWholeSaleDiscountWarning();
                return;
            }
            if (activeField.matches('#sale_discount_input')
                || Date.now() - lastFinishingNoticeAt < 500 || String($('#item').val() || '').trim() !== '') return;
            (document.getElementById('finish_sale_button') || document.getElementById('complete_sale_button'))?.click();
        };
        document.addEventListener('keydown', handleF12Shortcut);
