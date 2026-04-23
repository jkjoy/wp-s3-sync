(function ($) {
    'use strict';

    /* ---- Test Connection (Settings page) ---- */
    $(document).on('click', '#wp-s3-sync-test', function () {
        var $btn = $(this);
        var $result = $('#wp-s3-sync-test-result');

        $btn.prop('disabled', true);
        $result.text(wpS3Sync.i18n.testing).removeClass('success error');

        $.post(wpS3Sync.ajaxUrl, {
            action: 'wp_s3_sync_test_connection',
            nonce: wpS3Sync.nonce
        }, function (res) {
            $btn.prop('disabled', false);
            if (res.success) {
                $result.text(wpS3Sync.i18n.success).addClass('success');
            } else {
                $result.text(wpS3Sync.i18n.fail + res.data).addClass('error');
            }
        }).fail(function () {
            $btn.prop('disabled', false);
            $result.text(wpS3Sync.i18n.fail + 'Network error').addClass('error');
        });
    });

    /* ---- CORS Setup (Settings page) ---- */
    $(document).on('click', '#wp-s3-sync-cors', function () {
        var $btn = $(this);
        var $result = $('#wp-s3-sync-cors-result');

        $btn.prop('disabled', true);
        $result.text(wpS3Sync.i18n.testing).removeClass('success error');

        $.post(wpS3Sync.ajaxUrl, {
            action: 'wp_s3_sync_setup_cors',
            nonce: wpS3Sync.nonce
        }, function (res) {
            $btn.prop('disabled', false);
            if (res.success) {
                $result.text(res.data).addClass('success');
            } else {
                $result.text(wpS3Sync.i18n.fail + res.data).addClass('error');
            }
        }).fail(function () {
            $btn.prop('disabled', false);
            $result.text(wpS3Sync.i18n.fail + 'Network error').addClass('error');
        });
    });

    /* ---- Bulk Migration ---- */
    var stopped = false;
    var totalPending = 0;
    var processed = 0;

    function loadStats() {
        $.post(wpS3Sync.ajaxUrl, {
            action: 'wp_s3_sync_bulk_count',
            nonce: wpS3Sync.nonce
        }, function (res) {
            if (!res.success) return;
            $('#wp-s3-sync-total').text(res.data.total);
            $('#wp-s3-sync-uploaded').text(res.data.uploaded);
            $('#wp-s3-sync-pending').text(res.data.pending);
            totalPending = res.data.pending;
        });
    }

    function escHtml(str) {
        return $('<span>').text(String(str)).html();
    }

    function appendLog(item) {
        var cls = item.status === 'ok' ? 'log-ok' : (item.status === 'error' ? 'log-error' : 'log-skipped');
        var label = escHtml(wpS3Sync.i18n[item.status] || item.status);
        var line = '<div class="wp-s3-sync-log-line ' + cls + '">'
            + '[' + label + '] #' + escHtml(item.id) + ' ' + escHtml(item.file)
            + (item.msg ? ' — ' + escHtml(item.msg) : '')
            + '</div>';
        $('#wp-s3-sync-log').append(line);
        var log = document.getElementById('wp-s3-sync-log');
        log.scrollTop = log.scrollHeight;
    }

    function updateProgress() {
        if (totalPending < 1) return;
        var pct = Math.min(100, Math.round((processed / totalPending) * 100));
        $('#wp-s3-sync-fill').css('width', pct + '%');
        $('#wp-s3-sync-progress-text').text(pct + '% (' + processed + '/' + totalPending + ')');
    }

    function processBatch() {
        if (stopped) {
            $('#wp-s3-sync-progress-text').text(wpS3Sync.i18n.stopped);
            resetButtons();
            return;
        }

        $.post(wpS3Sync.ajaxUrl, {
            action: 'wp_s3_sync_bulk_upload',
            nonce: wpS3Sync.nonce,
            batch_size: 1
        }, function (res) {
            if (!res.success) {
                appendLog({ id: 0, file: '', status: 'error', msg: res.data });
                resetButtons();
                return;
            }

            var data = res.data;
            for (var i = 0; i < data.results.length; i++) {
                appendLog(data.results[i]);
                processed++;
            }

            updateProgress();
            loadStats();

            if (data.has_more && !stopped) {
                processBatch();
            } else {
                $('#wp-s3-sync-progress-text').text(wpS3Sync.i18n.complete);
                resetButtons();
            }
        }).fail(function () {
            appendLog({ id: 0, file: '', status: 'error', msg: 'Network error' });
            resetButtons();
        });
    }

    function resetButtons() {
        $('#wp-s3-sync-start').prop('disabled', false);
        $('#wp-s3-sync-stop').hide();
    }

    $(document).on('click', '#wp-s3-sync-start', function () {
        stopped = false;
        processed = 0;
        $('#wp-s3-sync-log').empty().show();
        $('.wp-s3-sync-progress').show();
        $(this).prop('disabled', true);
        $('#wp-s3-sync-stop').show();
        updateProgress();
        processBatch();
    });

    $(document).on('click', '#wp-s3-sync-stop', function () {
        stopped = true;
        $(this).hide();
    });

    /* ---- Init: load stats on bulk page ---- */
    if ($('#wp-s3-sync-total').length) {
        loadStats();
    }

})(jQuery);
