/**
 * MBA live mining-progress poller (Jobs admin page).
 *
 * Enqueued by Admin\JobsPage only on the Jobs screen, and only while a
 * job is in flight. Polls the admin-ajax mbawoo_job_progress endpoint every
 * couple of seconds and updates the progress bar + processed/total
 * readout in place, then reloads the page once the job reaches a
 * terminal state (done/failed) so the freshly-completed run shows in the
 * list table. Mirrors the BigCommerce Jobs-page useFetcher poll +
 * ProgressPanel behavior.
 *
 * No build step (the plugin ships source verbatim, WP.org requires no
 * minified vendor code in the free tier). Vanilla DOM + fetch only, no
 * jQuery dependency.
 */
(function () {
    'use strict';

    var cfg = window.mbawooJobProgress;
    if (!cfg || !cfg.ajaxUrl || !cfg.jobId) {
        return;
    }

    var panel = document.getElementById('mbawoo-job-progress');
    if (!panel) {
        return;
    }

    var bar = panel.querySelector('.mbawoo-job-progress-bar');
    var readout = panel.querySelector('.mbawoo-job-progress-readout');
    var interval = parseInt(cfg.interval, 10) || 2000;
    var i18n = cfg.i18n || {};
    var stopped = false;

    function fmt(template, parts) {
        // Tiny printf for the %1$s / %2$s / %3$s style strings WP hands
        // us through wp_localize_script. Falls back to a bare join when
        // the template is missing.
        if (!template) {
            return parts.join(' / ');
        }
        return template.replace(/%(\d+)\$s/g, function (match, idx) {
            var i = parseInt(idx, 10) - 1;
            return typeof parts[i] !== 'undefined' ? String(parts[i]) : match;
        });
    }

    function num(value) {
        var n = parseInt(value, 10) || 0;
        return n.toLocaleString ? n.toLocaleString() : String(n);
    }

    function renderProgress(processed, total) {
        if (total > 0) {
            var pct = Math.min(100, Math.round((processed / total) * 100));
            if (bar) {
                bar.style.width = pct + '%';
            }
            if (readout) {
                readout.textContent = fmt(i18n.progress, [num(processed), num(total), String(pct)]);
            }
        } else {
            // Total unknown: indeterminate. Show a striped fill + the raw
            // processed count, matching the BC indeterminate bar.
            if (bar) {
                bar.style.width = '100%';
                bar.style.backgroundImage =
                    'repeating-linear-gradient(45deg, #2271b1 0, #2271b1 10px, #5b8bff 10px, #5b8bff 20px)';
            }
            if (readout) {
                readout.textContent = fmt(i18n.processed, [num(processed)]);
            }
        }
    }

    function poll() {
        if (stopped) {
            return;
        }
        var url =
            cfg.ajaxUrl +
            '?action=' + encodeURIComponent(cfg.action) +
            '&nonce=' + encodeURIComponent(cfg.nonce) +
            '&job_id=' + encodeURIComponent(cfg.jobId);

        fetch(url, { credentials: 'same-origin' })
            .then(function (resp) { return resp.json(); })
            .then(function (payload) {
                if (stopped || !payload || !payload.success || !payload.data) {
                    return;
                }
                var data = payload.data;
                renderProgress(parseInt(data.processed, 10) || 0, parseInt(data.total, 10) || 0);

                if (!data.running) {
                    // Terminal state: stop polling and reload so the list
                    // table + result notice reflect the finished run.
                    stopped = true;
                    if (readout) {
                        readout.textContent =
                            data.status === 'failed'
                                ? (i18n.failed || readout.textContent)
                                : (i18n.done || readout.textContent);
                    }
                    window.setTimeout(function () {
                        window.location.reload();
                    }, 600);
                    return;
                }
                window.setTimeout(poll, interval);
            })
            .catch(function () {
                // Network blip: keep trying on the same cadence rather
                // than giving up. A genuinely stuck job still terminates
                // via the server-side status flip.
                if (!stopped) {
                    window.setTimeout(poll, interval);
                }
            });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', poll);
    } else {
        poll();
    }
})();
