<?php

if (! config('App')->https_on) :
    $shutdown_language = str_starts_with(current_language_code(), 'ar') ? 'ar' : 'en';
    ?>
    <button id="shop-power-button" type="button" hidden aria-haspopup="dialog">
        <span class="glyphicon glyphicon-off" aria-hidden="true"></span>
        <span><?= esc(lang('Common.shop_power_title')) ?></span>
    </button>
    <script>
        (function($) {
            var button = document.getElementById('shop-power-button');
            var language = <?= json_encode($shutdown_language) ?>;
            var translations = {
                title: <?= json_encode(lang('Common.shop_power_title'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                message: <?= json_encode(lang('Common.shop_power_message'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                warningOne: <?= json_encode(lang('Common.shop_power_warning_one'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                warningMany: <?= json_encode(lang('Common.shop_power_warning_many'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                othersUnavailable: <?= json_encode(lang('Common.shop_power_others_unavailable'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                savedSales: <?= json_encode(lang('Common.shop_power_saved_sales'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                confirm: <?= json_encode(lang('Common.shop_power_confirm'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                cancel: <?= json_encode(lang('Common.shop_power_cancel'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                error: <?= json_encode(lang('Common.shop_power_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                otherNow: <?= json_encode(lang('Common.shop_power_other_now'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                otherOne: <?= json_encode(lang('Common.shop_power_other_one'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                otherTwo: <?= json_encode(lang('Common.shop_power_other_two'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                otherFew: <?= json_encode(lang('Common.shop_power_other_few'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                otherMany: <?= json_encode(lang('Common.shop_power_other_many'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
            };
            var othersUrl = <?= json_encode(site_url('shop_power/others'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            var shutdownUrl = <?= json_encode(site_url('shop_power/shutdown'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            var csrfName = <?= json_encode(config('Security')->tokenName, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

            // Reads who else is signed in, with the security token the shutdown request needs.
            var readOthers = function() {
                return fetch(othersUrl, {
                    credentials: 'same-origin',
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}
                }).then(function(response) {
                    if (!response.ok) throw new Error('Request failed.');
                    return response.json();
                });
            };

            // Formats one employee with the approved Arabic minute forms or English wording.
            var otherLine = function(employee) {
                var minutes = Math.max(0, Math.floor(Number(employee.minutes) || 0));
                var template = translations.otherMany;
                if (minutes === 0) {
                    template = translations.otherNow;
                } else if (minutes === 1) {
                    template = translations.otherOne;
                } else if (minutes === 2 && language === 'ar') {
                    template = translations.otherTwo;
                } else if (minutes >= 3 && minutes <= 10) {
                    template = translations.otherFew;
                } else if (language === 'ar') {
                    template = translations.otherMany;
                }

                var parts = template.split('{0}');
                var suffix = (parts[1] || '').replace('{1}', String(minutes));
                return $('<p>')
                    .append(document.createTextNode(parts[0] || ''))
                    .append($('<bdi>').attr('dir', 'auto').text(employee.name || ''))
                    .append(document.createTextNode(suffix));
            };

            // Opens a cancellable warning dialog and waits for the separate confirmation click.
            var showDialog = function() {
                var $content = $('<div>').addClass('shop-power-dialog');
                $('<p>').html(translations.message).appendTo($content);
                var $warning = $('<div>').addClass('alert alert-warning shop-power-warning').attr('role', 'status').hide().appendTo($content);
                var $warningTitle = $('<p>').addClass('shop-power-warning-title').appendTo($warning);
                var $warningNames = $('<div>').addClass('shop-power-warning-names').appendTo($warning);
                $('<p>').text(translations.savedSales).appendTo($content);
                var $error = $('<div>').addClass('alert alert-danger').attr({role: 'alert', hidden: true}).appendTo($content);
                var dialog = BootstrapDialog.show({
                    title: translations.title,
                    message: $content,
                    closable: true,
                    buttons: [{
                        id: 'shop-power-confirm',
                        label: translations.confirm,
                        cssClass: 'btn-primary',
                        action: function(currentDialog) {
                            var $confirm = currentDialog.getModal().find('#shop-power-confirm');
                            if ($confirm.prop('disabled')) return;
                            currentDialog.setClosable(false);
                            currentDialog.enableButtons(false);
                            $error.prop('hidden', true).text('');

                            readOthers().then(function(result) {
                                return fetch(shutdownUrl, {
                                    method: 'POST',
                                    credentials: 'same-origin',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-Requested-With': 'XMLHttpRequest'
                                    },
                                    body: new URLSearchParams([[csrfName, result.token]])
                                });
                            }).then(function(response) {
                                if (!response.ok) throw new Error('Request failed.');
                                return response.json();
                            }).then(function(result) {
                                if (!result.success || !window.posApp || typeof window.posApp.shutDownShop !== 'function') {
                                    throw new Error('Request failed.');
                                }
                                return window.posApp.shutDownShop(language);
                            }).then(function(started) {
                                if (!started) throw new Error('Request failed.');
                                currentDialog.close();
                            }).catch(function() {
                                $error.text(translations.error).prop('hidden', false);
                                currentDialog.enableButtons(true);
                                currentDialog.setClosable(true);
                            });
                        }
                    }, {
                        label: translations.cancel,
                        action: function(currentDialog) { currentDialog.close(); }
                    }],
                    onshown: function(currentDialog) {
                        readOthers().then(function(result) {
                            var others = Array.isArray(result.others) ? result.others : [];
                            if (others.length > 0) {
                                $warningTitle.text(others.length === 1 ? translations.warningOne : translations.warningMany);
                                others.forEach(function(employee) {
                                    otherLine(employee).appendTo($warningNames);
                                });
                                $warning.show();
                            }
                        }).catch(function() {
                            $warningTitle.text(translations.othersUnavailable);
                            $warning.show();
                        }).finally(function() {
                            if (currentDialog.getModal().is(':visible')) {
                                currentDialog.getModal().find('#shop-power-confirm').prop('disabled', false);
                            }
                        });
                    }
                });
                dialog.getModal().find('#shop-power-confirm').prop('disabled', true);
                dialog.getModal().attr('aria-label', translations.title);
            };

            button.addEventListener('click', function(event) {
                event.preventDefault();
                showDialog();
            });

            if (window.posApp && typeof window.posApp.canShutDownShop === 'function') {
                window.posApp.canShutDownShop().then(function(available) {
                    if (available) {
                        button.hidden = false;
                        document.querySelector('.topbar').classList.add('shop-power-enabled');
                    }
                }).catch(function() {});
            }
        })(jQuery);
    </script>
<?php endif; ?>
