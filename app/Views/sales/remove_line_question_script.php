

        // The shop asks before the trash button removes a line. Only the cashier's answer closes the question: a scan is ignored.
        const $removeQuestion = $('#remove_line_question');
        const removeQuestionParts = <?= json_encode(lang('Sales.remove_line_question', ['{ITEM}'])) ?>.split('{ITEM}');
        // A scanner sends its keys a few milliseconds apart, so a pause this long means the scan is over.
        const scanPauseMs = 100;
        const swallowedKeys = new Set();
        let removeUrl = null, removalStarted = false, ignoreKeysUntil = 0;

        const closeRemoveQuestion = function() {
            if (!removalStarted) {
                $removeQuestion.modal('hide');
            }
        };

        /** Opens the same address as before, which records the removed line in the audit log, and keeps the change helper's values. The question stays until the new page loads. */
        const removeAskedLine = function() {
            if (removalStarted) {
                return;
            }

            removalStarted = true;
            $removeQuestion.find('button').prop('disabled', true);
            keepChangeHelperValues();
            window.location.href = removeUrl;
        };

        $(document).on('click', '.cart-delete-button', function() {
            // A scan still being saved can replace the cart, so the line asked about could change. The cashier presses again.
            if (addItemInFlight || pendingItemScans.length || registerRecoveryInProgress) {
                return;
            }

            const typedName = $(this).closest('tr').find('input[name="name"]').val();
            removeUrl = this.dataset.removeUrl;
            $('#remove_line_question_before').text(removeQuestionParts[0]);
            $('#remove_line_question_item_name').text(typedName || this.dataset.itemName);
            $('#remove_line_question_after').text(removeQuestionParts[1]);
            $removeQuestion.modal('show');
        });
        $('#remove_line_confirm').on('click', removeAskedLine);
        $('#remove_line_cancel').on('click', closeRemoveQuestion);
        $removeQuestion.on('hidden.bs.modal', function() {
            $('#item').trigger('focus');
        });

        /**
         * Ignores every key while the question is open, except Escape (Cancel) and Delete (Remove), which a scanner does not send.
         * After the answer it still ignores the rest of a running scan and the release of the answering key, because releasing Escape cancels the sale.
         */
        const guardRemoveQuestionKeys = function(event) {
            const isOpen = $removeQuestion.hasClass('in');
            const isRelease = event.type === 'keyup' && swallowedKeys.delete(event.code);
            if (!isOpen && !isRelease && !swallowedKeys.has(event.code) && event.timeStamp >= ignoreKeysUntil) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            if (event.type !== 'keydown') {
                return;
            }

            swallowedKeys.add(event.code);
            if (event.key !== 'Escape') {
                ignoreKeysUntil = event.timeStamp + scanPauseMs;
            }
            if (!isOpen || event.repeat) {
                return;
            }

            if (event.key === 'Escape') {
                closeRemoveQuestion();
            } else if (event.key === 'Delete' && event.code === 'Delete') {
                removeAskedLine();
            }
        };
        ['keydown', 'keypress', 'keyup'].forEach((type) => window.addEventListener(type, guardRemoveQuestionKeys, true));