    $(document).off('click.quickCategories', '.quick-category-item').on('click.quickCategories', '.quick-category-item', function(event) {
        event.preventDefault();
        // Queueing a tap empties the scan box, so put back a barcode that is still being typed.
        const typedScan = $('#item').val();
        const itemName = $(this).find('.restaurant-menu-item-name').text().trim();
        if (itemName) {
            const addedMessage = quickCategoryAddedMessage.replace('{0}', itemName);
            $('#quick_categories_notice').empty().text(addedMessage).data('added-message', addedMessage);
        }
        submitItemScan($(this).val(), typedScan);
        $('#item').val(typedScan).focus();
    });
    $(document).off('mousedown.quickCategories', '.quick-category-item, #quick_categories_modal [data-dismiss="modal"]').on('mousedown.quickCategories', '.quick-category-item, #quick_categories_modal [data-dismiss="modal"]', function(event) {
        event.preventDefault();
    });

    const normalizeQuickCategoryName = function(value) {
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
    const quickCategoryAddedMessage = <?= json_encode(lang('Sales.quick_category_added')) ?>;

    const filterQuickCategories = function() {
        const query = normalizeQuickCategoryName($('#quick_category_filter').val());
        let matches = 0;
        $('#quick_categories_modal .quick-category-section').each(function() {
            let sectionMatches = 0;
            $(this).find('.quick-category-item').each(function() {
                const matched = !query || normalizeQuickCategoryName($(this).data('search')).includes(query);
                this.hidden = !matched;
                if (matched) sectionMatches++;
            });
            this.hidden = sectionMatches === 0;
            matches += sectionMatches;
            $('#quick_categories_modal .quick-category-nav-link[data-section="' + this.id + '"]').prop('hidden', sectionMatches === 0);
        });
        $('#quick_categories_modal .quick-category-no-results').prop('hidden', matches !== 0);
    };

    $(document).off('input.quickCategories', '#quick_category_filter').on('input.quickCategories', '#quick_category_filter', filterQuickCategories);
    $(document).off('click.quickCategoriesNav', '.quick-category-nav-link').on('click.quickCategoriesNav', '.quick-category-nav-link', function() {
        const target = document.getElementById(this.dataset.section);
        const scroll = document.querySelector('#quick_categories_modal .quick-category-scroll');
        if (!target || !scroll || target.hidden) return;
        const targetTop = target.getBoundingClientRect().top - scroll.getBoundingClientRect().top;
        scroll.scrollTo({ top: scroll.scrollTop + targetTop, behavior: 'smooth' });
    });

    $('#quick_categories_modal').off('show.bs.modal.quickCategories').on('show.bs.modal.quickCategories', function() {
        const modal = $(this).data('bs.modal');
        if (modal) {
            modal.enforceFocus = function() {};
        }
        $('#quick_categories_notice').empty();
        $('#quick_category_filter').val('');
        filterQuickCategories();
    }).off('shown.bs.modal.quickCategories').on('shown.bs.modal.quickCategories', function() {
        $('#quick_category_filter').trigger('focus');
    }).off('hidden.bs.modal.quickCategories').on('hidden.bs.modal.quickCategories', function() {
        $('#quick_categories_notice').empty();
        // Bootstrap gives focus back to the Categories button after this event, so take it once that is done.
        setTimeout(function() {
            $('#item').focus();
        }, 0);
    });

    $(document).off('register:add-item-message.quickCategories').on('register:add-item-message.quickCategories', function(event, message, $response) {
        const notice = $('#quick_categories_notice').empty();
        const addedNoticeText = notice.data('added-message') || '';
        const filterValue = $('#quick_category_filter').val() || '';
        if (message && message.length) {
            notice.append(message.clone());
        } else if (addedNoticeText) {
            notice.text(addedNoticeText);
        }
        notice.removeData('added-message');

        // Refresh the quantities on tiles from the updated server-rendered cart.
        const $window = $('#quick_categories_modal .modal-body');
        const $latest = $response.find('#quick_categories_modal .modal-body');
        if ($latest.length && $latest.html() !== $window.html()) {
            $window.html($latest.html());
            $('#quick_category_filter').val(filterValue);
            if (message && message.length) {
                $('#quick_categories_notice').append(message.clone());
            } else if (addedNoticeText) {
                $('#quick_categories_notice').text(addedNoticeText);
            }
            $('#quick_category_filter').trigger('input');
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
