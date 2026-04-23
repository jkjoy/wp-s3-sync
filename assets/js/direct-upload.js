(function ($) {
    'use strict';

    if (typeof wp === 'undefined' || !wp.Uploader) {
        return;
    }

    var origInit = wp.Uploader.prototype.init;

    wp.Uploader.prototype.init = function () {
        origInit.apply(this, arguments);

        this.uploader.setOption('url', wpS3SyncDirect.ajaxUrl);

        var params = this.uploader.getOption('multipart_params') || {};
        params.action = 'wp_s3_sync_direct_upload';
        params._ajax_nonce = wpS3SyncDirect.nonce;
        this.uploader.setOption('multipart_params', params);
    };

})(jQuery);
