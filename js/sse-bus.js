/**
 * js/sse-bus.js
 * Shared Server-Sent Events connection to sse.php.
 *
 * Opens ONE EventSource per page and re-broadcasts server "update" events
 * as a window 'mm-notification' CustomEvent so any module (notification
 * bell, badges, live-refresh scripts) can react without duplicating the
 * connection. EventSource reconnects automatically on network errors.
 */
(function () {
    if (window.__mmSseBus) return;
    window.__mmSseBus = true;

    function dispatch(detail) {
        try {
            window.dispatchEvent(new CustomEvent('mm-notification', { detail: detail || {} }));
        } catch (e) {
            // CustomEvent unsupported (very old browsers) — ignore.
        }
    }

    function connect() {
        if (!window.EventSource) return;
        var es;
        try {
            es = new EventSource('sse.php');
        } catch (e) {
            return;
        }

        es.addEventListener('update', function (ev) {
            var detail = null;
            try { detail = JSON.parse(ev.data); } catch (e) { detail = {}; }
            dispatch(detail);
        });

        // 'ready'/'close' need no action; EventSource auto-reconnects on error.
        es.onerror = function () {
            // Connection lost — browser retries automatically.
        };
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', connect);
    } else {
        connect();
    }
})();
