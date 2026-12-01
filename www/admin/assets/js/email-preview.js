/**
 * email-preview.js — an email's preview (Settings → Email → an email) as
 * tall as the email in it, so the page scrolls and the frame does not.
 *
 * The frame holds the email's own HTML (`srcdoc`), sandboxed without scripts;
 * `allow-same-origin` lets this page read its height and nothing more.
 * Without this file the frame keeps its own height and scrolls.
 */
(function () {
    'use strict';

    document.querySelectorAll('[data-email-preview-frame]').forEach(function (frame) {
        function fit() {
            try {
                var body = frame.contentDocument && frame.contentDocument.body;
                if (body) {
                    frame.style.height = Math.ceil(body.scrollHeight) + 'px';
                }
            } catch (e) {
                // Not readable: it keeps its own height.
            }
        }
        frame.addEventListener('load', fit);
        if (frame.contentDocument && frame.contentDocument.readyState === 'complete') {
            fit();
        }
        window.addEventListener('resize', fit);
    });
})();
