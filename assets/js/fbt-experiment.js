/**
 * MBA Frequently Bought Together experiment impression beacon.
 *
 * Enqueued by Frontend\FbtShortcode only on product pages where an
 * fbt_recs experiment is running (treatment OR control arm). Reads the
 * localized MbawooFbtExperiment config and POSTs one impression to the MBA
 * REST endpoint. The server reads the shopper session from its httpOnly
 * cookie (this script never sees or sends a session id), checks that
 * the nonce is bound to that session, recomputes the arm from
 * (experiment, session), and dedups within 24h, so a refresh never
 * double-counts and the browser can never fake an arm or a session.
 *
 * No build step (the plugin ships source verbatim; WP.org forbids
 * minified vendor code in the free tier). Vanilla DOM only, no jQuery.
 */
(function () {
    'use strict';

    var cfg = window.MbawooFbtExperiment;
    if (!cfg || typeof cfg !== 'object') {
        return;
    }
    if (!cfg.restUrl || !cfg.nonce || !cfg.triggerProductId) {
        return;
    }
    // Guard against a double enqueue firing two beacons for one render.
    if (window.MbawooFbtExperimentSent) {
        return;
    }
    window.MbawooFbtExperimentSent = true;

    function send() {
        var recommended = [];
        if (cfg.recommendedIds && cfg.recommendedIds.length) {
            for (var i = 0; i < cfg.recommendedIds.length; i++) {
                var id = parseInt(cfg.recommendedIds[i], 10);
                if (id > 0) {
                    recommended.push(id);
                }
            }
        }
        try {
            fetch(cfg.restUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    // Session-bound nonce, verified by the route.
                    'X-MBAWOO-Nonce': cfg.nonce,
                    // Standard REST nonce so WordPress keeps a logged-in
                    // shopper's identity for this request.
                    'X-WP-Nonce': cfg.restNonce || ''
                },
                // Sends the httpOnly session cookie the server reads.
                credentials: 'same-origin',
                keepalive: true,
                body: JSON.stringify({
                    trigger_product_id: parseInt(cfg.triggerProductId, 10) || 0,
                    recommended_ids: recommended
                })
            }).catch(function () {
                // Tracking is best effort; a failed beacon must never
                // surface to the shopper.
            });
        } catch (e) {
            // Older browsers without fetch: silently skip the impression.
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', send);
    } else {
        send();
    }
})();
