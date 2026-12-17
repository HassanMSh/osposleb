    $(document).off('click.quickCategories', '.quick-category-item').on('click.quickCategories', '.quick-category-item', function(event) {
        event.preventDefault();
        // Queueing a tap empties the scan box, so put back a barcode that is still being typed.
        const typedScan = $('#item').val();
        submitItemScan($(this).val(), typedScan);
        $('#item').val(typedScan).focus();
    });
    $(document).off('mousedown.quickCategories', '.quick-category-item, #quick_categories_modal [data-dismiss="modal"]').on('mousedown.quickCategories', '.quick-category-item, #quick_categories_modal [data-dismiss="modal"]', function(event) {
        event.preventDefault();
    });

    $(document).off('focusin.quickCategories').on('focusin.quickCategories', function(event) {
        if ($('#quick_categories_modal').hasClass('in') && $(event.target).closest('#quick_categories_modal').length) {
            $('#item').focus();
        }
    });

    $('#quick_categories_modal').off('show.bs.modal.quickCategories').on('show.bs.modal.quickCategories', function() {
        const modal = $(this).data('bs.modal');
        if (modal) {
            modal.enforceFocus = function() {};
        }
        $('#quick_categories_notice').empty();
    }).off('shown.bs.modal.quickCategories').on('shown.bs.modal.quickCategories', function() {
        $('#item').focus();
    }).off('hidden.bs.modal.quickCategories').on('hidden.bs.modal.quickCategories', function() {
        $('#quick_categories_notice').empty();
        // Bootstrap gives focus back to the Categories button after this event, so take it once that is done.
        setTimeout(function() {
            $('#item').focus();
        }, 0);
    });

    $(document).off('register:add-item-message.quickCategories').on('register:add-item-message.quickCategories', function(event, message, $response) {
        const notice = $('#quick_categories_notice').empty();
        if (message && message.length) {
            notice.append(message.clone());
        }

        // Show items ticked or changed since the page loaded, but leave the buttons alone when nothing changed.
        const $window = $('#quick_categories_modal .modal-body');
        const $latest = $response.find('#quick_categories_modal .modal-body');
        if ($latest.length && $latest.html() !== $window.html()) {
            $window.html($latest.html());
        }
    });

    let suppressQuickCategoriesEscapeKeyup = false;
    document.addEventListener('keydown', function(event) {
        if ((event.key === 'Escape' || event.keyCode === 27) && $('#quick_categories_modal').hasClass('in')) {
            event.preventDefault();
            event.stopPropagation();
            event.stopImmediatePropagation();
            suppressQuickCategoriesEscapeKeyup = true;
            $('#quick_categories_modal').modal('hide');
        }
    }, true);
    document.addEventListener('keyup', function(event) {
        if ((event.key === 'Escape' || event.keyCode === 27) && suppressQuickCategoriesEscapeKeyup) {
            event.preventDefault();
            event.stopPropagation();
            event.stopImmediatePropagation();
            suppressQuickCategoriesEscapeKeyup = false;
        }
    }, true);
