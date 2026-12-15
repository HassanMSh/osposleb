<?php
/**
 * @var array $config
 */
?>

<script type="text/javascript">
    // Live clock
    var clock_tick = function clock_tick() {
        setInterval('update_clock();', 1000);
    }

    // Start the clock immediately
    clock_tick();

    var update_clock = function update_clock() {
        document.getElementById('liveclock').innerHTML = moment().format("<?= dateformat_momentjs($config['dateformat'] . ' ' . $config['timeformat']) ?>");
    }

    $.notifyDefaults({
        placement: {
            align: "<?= esc($config['notify_horizontal_position'], 'js') ?>",
            from: "<?= esc($config['notify_vertical_position'], 'js') ?>"
        }
    });

    var cookie_name = "<?= esc(config('Cookie')->prefix, 'js') . esc(config('Security')->cookieName, 'js') ?>";

    var csrf_token = function() {
        return Cookies.get(cookie_name);
    };

    var csrf_form_base = function() {
        return {
            <?= esc(config('Security')->tokenName, 'js') ?>: function() {
                return csrf_token()
            }
        }
    };

    var setup_csrf_token = function() {
        $('input[name="<?= esc(config('Security')->tokenName, 'js') ?>"]').val(csrf_token());
    };

    var loginRedirectStarted = false;
    var redirectForLoginRequired = function(xhr) {
        if (!xhr || xhr.getResponseHeader('X-OSPOS-Login-Required') !== '1') {
            return false;
        }

        if (!loginRedirectStarted) {
            loginRedirectStarted = true;
            window.loginRedirectStarted = true;
            window.location.assign('<?= site_url('login') ?>');
        }

        return true;
    };

    $.ajaxPrefilter(function(options) {
        var error = options.error;
        options.error = function(xhr) {
            if (redirectForLoginRequired(xhr)) {
                return;
            }

            if (typeof error === 'function') {
                return error.apply(this, arguments);
            }
        };

        if (typeof options.complete === 'function') {
            var complete = options.complete;
            options.complete = function(xhr) {
                if (redirectForLoginRequired(xhr)) {
                    return;
                }

                return complete.apply(this, arguments);
            };
        }

        if (options.statusCode && typeof options.statusCode[401] === 'function') {
            var unauthorized = options.statusCode[401];
            options.statusCode[401] = function(xhr) {
                if (redirectForLoginRequired(xhr)) {
                    return;
                }

                return unauthorized.apply(this, arguments);
            };
        }
    });

    var ajax = $.ajax;

    $.ajax = function() {
        var args = arguments[0];
        if (args['type'] && args['type'].toLowerCase() == 'post' && csrf_token()) {
            if (typeof args['data'] === 'string') {
                args['data'] += '&' + $.param(csrf_form_base());
            } else {
                args['data'] = $.extend(args['data'], csrf_form_base());
            }
        }

        return ajax.apply(this, arguments);
    };

    $(document).ajaxComplete(setup_csrf_token);
    $(document).ready(function() {
        $("#logout").click(function(event) {
            event.preventDefault();
            $.ajax({
                url: "<?= site_url('home/logout'); ?>",
                data: {
                    "<?= esc(config('Security')->tokenName, 'js'); ?>": csrf_token()
                },
                success: function() {
                    window.location.href = '<?= site_url(); ?>';
                },
                method: "POST"
            });
        });
    });

    var submit = $.fn.submit;

    $.fn.submit = function() {
        setup_csrf_token();
        submit.apply(this, arguments);
    };
</script>
