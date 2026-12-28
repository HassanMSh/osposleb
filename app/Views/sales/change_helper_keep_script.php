

        // The trash button and the whole-sale discount load a new page. Only these two hand the typed cash over to it.
        const changeHelperKeepKey = 'ospos_change_helper_values';

        /** Saves the change helper's amount and currency for the next register page. */
        const keepChangeHelperValues = function() {
            try {
                sessionStorage.setItem(changeHelperKeepKey, JSON.stringify({
                    amount: $('#change_helper_amount').val(),
                    currency: $('#change_helper_currency').val(),
                }));
            } catch (error) { /* The action still runs when storage is unavailable; the helper is then empty. */ }
        };

        /** Puts saved values back once. They are deleted even when the cart is empty, so they never reach another sale. */
        const restoreChangeHelperValues = function() {
            try {
                const stored = sessionStorage.getItem(changeHelperKeepKey);
                sessionStorage.removeItem(changeHelperKeepKey);
                const saved = JSON.parse(stored);
                if (saved) {
                    $('#change_helper_amount').val(saved.amount);
                    $('#change_helper_currency').val(saved.currency);
                }
            } catch (error) { return; }
        };

        restoreChangeHelperValues();
        $(document).on('submit', '#sale_discount_form', keepChangeHelperValues);