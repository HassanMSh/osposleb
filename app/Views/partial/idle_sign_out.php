<?php

use App\Models\Employee;

$idle_limit_seconds = Employee::idle_sign_out_minutes() * 60;
$idle_check_url     = site_url('home/idleCheck');
$login_url          = site_url('login');
?>
<script type="text/javascript">
    (function() {
        var idleLimitMs = <?= esc((string) $idle_limit_seconds, 'js') ?> * 1000;
        var idleCheckUrl = "<?= esc($idle_check_url, 'js') ?>";
        var loginUrl = "<?= esc($login_url, 'js') ?>";
        var lastUseKey = 'ospos_last_use';
        var signedOutKey = 'ospos_signed_out';
        // Input is reported to the server at least this often while someone uses the page,
        // so a long form is not refused on save. The server never counts a request as use by itself.
        var reportEveryMs = 30000;
        // An idle page asks the server after this long, so a lower limit set in Settings also applies here.
        var firstCheckAfterMs = Math.min(idleLimitMs, 60000);
        var lastInputAt = Date.now();
        var lastReportAt = Date.now();
        var nextServerCheckAt = 0;
        var checking = false;

        var storageGet = function(key) {
            try {
                return window.localStorage.getItem(key);
            } catch (error) {
                return null;
            }
        };

        var storageSet = function(key, value) {
            try {
                window.localStorage.setItem(key, value);
            } catch (error) {
                // Idle tracking still works in this window when storage is unavailable.
            }
        };

        var goToLogin = function() {
            if (!window.loginRedirectStarted) {
                window.loginRedirectStarted = true;
                window.location.assign(loginUrl);
            }
        };

        var takeSharedUse = function(value) {
            var sharedUse = Number(value);
            if (Number.isFinite(sharedUse) && sharedUse > 0) {
                lastInputAt = Math.max(lastInputAt, Math.min(sharedUse, Date.now()));
            }
        };

        var sendIdleCheck = function() {
            if (checking || window.loginRedirectStarted) {
                return;
            }

            checking = true;
            $.ajax({
                url: idleCheckUrl,
                method: 'GET',
                dataType: 'json',
                success: function(response) {
                    var remaining = Number(response.remaining);
                    nextServerCheckAt = Date.now() + Math.max(5, Number.isFinite(remaining) ? remaining : 0) * 1000;
                },
                complete: function() {
                    checking = false;
                }
            });
        };

        var recordInput = function() {
            lastInputAt = Date.now();
            nextServerCheckAt = 0;
            storageSet(lastUseKey, String(lastInputAt));

            if (lastInputAt - lastReportAt >= reportEveryMs) {
                sendIdleCheck();
            }
        };

        takeSharedUse(storageGet(lastUseKey));
        lastInputAt = Date.now();
        storageSet(lastUseKey, String(lastInputAt));

        window.addEventListener('pointerdown', recordInput, true);
        window.addEventListener('keydown', recordInput, true);
        window.addEventListener('touchstart', recordInput, true);
        window.addEventListener('storage', function(event) {
            if (event.key === lastUseKey && event.newValue !== null) {
                takeSharedUse(event.newValue);
            } else if (event.key === signedOutKey && event.newValue !== null) {
                // Another window of this browser reached the login page, so this page is no longer signed in.
                goToLogin();
            }
        });

        $.ajaxPrefilter(function(options) {
            var originalBeforeSend = options.beforeSend;
            options.beforeSend = function(xhr) {
                var idleSeconds = Math.max(0, Math.floor((Date.now() - lastInputAt) / 1000));
                xhr.setRequestHeader('X-OSPOS-Idle', String(idleSeconds));
                lastReportAt = Date.now();

                if (typeof originalBeforeSend === 'function') {
                    return originalBeforeSend.apply(this, arguments);
                }
            };
        });

        window.setInterval(function() {
            var now = Date.now();
            if (now - lastInputAt >= firstCheckAfterMs && now >= nextServerCheckAt) {
                sendIdleCheck();
            }
        }, 5000);
    })();
</script>
