/**
 * MBA in-hub mining run + live-progress poller (onboarding hub).
 *
 * Enqueued by Admin\OnboardingHub on the hub screen only. Lets the merchant
 * start a mining job from the metrics-first opener and watch a live progress
 * bar + activity feed in place, WITHOUT leaving the hub. WooCommerce analog of
 * the BigCommerce RunAnalysisStep opener + MiningProgress (status heading +
 * subtext + order count + progress bar; a fixed-height scrolling LIVE ACTIVITY
 * card + a WHILE YOU WAIT carousel).
 *
 * Flow, per `.mbawoo-onboarding-run` block (only the active step renders one):
 *   1. Click "Run": POST the run AJAX action; it creates a queued job and
 *      dispatches it to the SAME background runner the Jobs page uses. The
 *      response carries the new job id.
 *   2. Reveal the live status + activity panels and poll the status AJAX action
 *      every 2s, filling the bar, phase label, order-count readout, and the
 *      live-activity feed from the job status.
 *   3. On the terminal DONE tick the status STAYS visible and turns green
 *      ("Analysis complete"), the strongest-pairs reveal fills in, and the hub's
 *      forward button ("Show product bundles") is revealed. There is NO
 *      auto-advance: the merchant clicks through once results are ready.
 *
 * The poll's dual trigger mirrors the BigCommerce contract: the first status
 * tick fires the instant the run POST is sent, and the status endpoint resolves
 * the latest job when called with no id, so the bar picks up the freshly created
 * running row even before the run POST response lands.
 *
 * Onboarding-v2:
 *   - AUTOSTART (data-autostart="1" on the block): the zero-decision install
 *     enqueued a run before this page rendered, so the block skips the click and
 *     begins polling immediately (button hidden, panels visible).
 *   - ENGINE OVERRIDE (data-engine on the button): the run POST carries an
 *     explicit engine (the low-order fork's AI choice sends ai_catalog),
 *     whitelisted server-side.
 *
 * No build step (the plugin ships source verbatim; WP.org requires no minified
 * vendor code in the free tier). Vanilla DOM + fetch only, no jQuery.
 */
(function () {
    'use strict';

    var cfg = window.mbawooOnboardingRun;
    if (!cfg || !cfg.ajaxUrl) {
        return;
    }

    var i18n = cfg.i18n || {};
    var interval = parseInt(cfg.interval, 10) || 2000;

    function fmt(template, parts) {
        // Tiny printf for the %1$s / %2$s / %3$s style strings WP hands us
        // through wp_localize_script. Falls back to a bare join.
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

    // Build a form-encoded body so the POST arrives as $_POST for the nonce
    // check + admin-ajax routing.
    function formBody(fields) {
        var pairs = [];
        for (var key in fields) {
            if (Object.prototype.hasOwnProperty.call(fields, key)) {
                pairs.push(encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]));
            }
        }
        return pairs.join('&');
    }

    function ajaxData(payload) {
        // wp_send_json_success wraps the body in { success: true, data: {...} }.
        if (!payload || !payload.success || !payload.data) {
            return null;
        }
        return payload.data;
    }

    function el(tag, text) {
        var node = document.createElement(tag);
        if (typeof text !== 'undefined') {
            node.textContent = text;
        }
        return node;
    }

    // Reveal the hub's forward control (the metrics-first opener hides it until
    // the run completes). No auto-advance: the merchant clicks it themselves.
    function revealForward() {
        var footer = document.querySelector('.mbawoo-onboarding-footer');
        if (footer) {
            footer.hidden = false;
        }
        var forward = document.querySelector('.mbawoo-onboarding-forward');
        if (forward) {
            forward.hidden = false;
        }
    }

    function bind(block) {
        var button = block.querySelector('.mbawoo-run-button');
        var statusPanel = block.querySelector('.mbawoo-run-status');
        var activityPanel = block.querySelector('.mbawoo-run-activity');
        var activityList = block.querySelector('.mbawoo-run-activity-list');
        var bar = block.querySelector('.mbawoo-run-bar');
        var readout = block.querySelector('.mbawoo-run-readout');
        var phaseNode = block.querySelector('.mbawoo-run-phase');
        var statusHead = block.querySelector('.mbawoo-run-status-head');
        var statusSub = block.querySelector('.mbawoo-run-status-sub');
        var doneLine = block.querySelector('.mbawoo-run-done');
        var pairsWrap = block.querySelector('.mbawoo-run-pairs');
        var pairsList = block.querySelector('.mbawoo-run-pairs-list');
        var pairsEmpty = block.querySelector('.mbawoo-run-pairs-empty');
        if (!button || !statusPanel) {
            return;
        }

        var jobId = 0;
        var stopped = false;

        function setPhase(text) {
            if (phaseNode && text) {
                phaseNode.textContent = text;
            }
        }

        function showPanels() {
            statusPanel.hidden = false;
            if (activityPanel) {
                activityPanel.hidden = false;
            }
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
                // Total unknown: indeterminate striped fill + raw processed
                // count, matching the BC indeterminate bar.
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

        // LIVE ACTIVITY feed: the running job's diagnostic events (newest first)
        // from the status poll's `activity` payload, each a small phase chip + a
        // human message, streamed into the fixed-height scrolling card.
        function renderActivity(events) {
            if (!activityList) {
                return;
            }
            while (activityList.firstChild) {
                activityList.removeChild(activityList.firstChild);
            }
            if (!events || !events.length) {
                var empty = el('li', i18n.activityEmpty || '');
                empty.className = 'mbawoo-run-activity-empty';
                empty.style.color = '#646970';
                empty.style.fontSize = '13px';
                activityList.appendChild(empty);
                return;
            }
            for (var i = 0; i < events.length; i++) {
                var ev = events[i] || {};
                var li = el('li');
                li.style.borderBottom = '1px solid #f0f0f1';
                li.style.padding = '0.3em 0';
                li.style.fontSize = '0.8rem';
                if (ev.phase) {
                    var chip = el('span', String(ev.phase));
                    chip.style.background = '#eaf0ff';
                    chip.style.color = '#0a4b78';
                    chip.style.borderRadius = '4px';
                    chip.style.padding = '0.05em 0.35em';
                    chip.style.fontSize = '0.64rem';
                    chip.style.fontWeight = '700';
                    chip.style.textTransform = 'uppercase';
                    chip.style.marginRight = '0.4em';
                    li.appendChild(chip);
                }
                li.appendChild(document.createTextNode(String(ev.message || '')));
                activityList.appendChild(li);
            }
        }

        // STRONGEST-PAIRS REVEAL: render the top mined pairs from the done tick's
        // `pairs` payload. textContent everywhere (no innerHTML), so product
        // titles are inert. An empty payload shows the "no pairs" empty-state.
        function renderPairs(pairs) {
            if (!pairsWrap || !pairsList) {
                return;
            }
            pairsWrap.hidden = false;
            while (pairsList.firstChild) {
                pairsList.removeChild(pairsList.firstChild);
            }
            if (!pairs || !pairs.length) {
                if (pairsEmpty) {
                    pairsEmpty.hidden = false;
                }
                return;
            }
            if (pairsEmpty) {
                pairsEmpty.hidden = true;
            }
            var andWord = i18n.pairAnd || 'and';
            for (var i = 0; i < pairs.length; i++) {
                var pair = pairs[i] || {};
                var li = el('li');
                li.style.padding = '0.2em 0';
                li.appendChild(el('strong', String(pair.antecedent || '')));
                li.appendChild(document.createTextNode(' ' + andWord + ' '));
                li.appendChild(el('strong', String(pair.consequent || '')));
                var conf = parseInt(pair.confidence, 10) || 0;
                if (conf > 0 && i18n.pairConf) {
                    var span = el('span', ' (' + fmt(i18n.pairConf, [String(conf)]) + ')');
                    span.style.color = '#646970';
                    span.style.fontSize = '0.85em';
                    li.appendChild(span);
                }
                pairsList.appendChild(li);
            }
        }

        // The status turns green and reads "Analysis complete" in place; it does
        // NOT disappear, mirroring the BC MiningProgress completed state.
        function markComplete() {
            setPhase(i18n.complete || '');
            if (statusHead) {
                statusHead.style.color = '#0a6c2c';
                var spinner = statusHead.querySelector('.spinner');
                if (spinner) {
                    spinner.parentNode.removeChild(spinner);
                }
            }
            if (statusSub && i18n.completeSub) {
                statusSub.textContent = i18n.completeSub;
            }
            if (bar) {
                bar.style.width = '100%';
                bar.style.backgroundImage = 'none';
                bar.style.background = '#0a6c2c';
            }
            // The live activity + carousel are for the waiting state; drop them
            // once the run is done so the completed panel reads clean.
            if (activityPanel) {
                activityPanel.hidden = true;
            }
        }

        function finish(status, data) {
            stopped = true;

            if (status === 'failed') {
                if (statusPanel) {
                    statusPanel.hidden = true;
                }
                if (activityPanel) {
                    activityPanel.hidden = true;
                }
                if (button) {
                    button.hidden = false;
                    button.disabled = false;
                    button.textContent = button.getAttribute('data-run-label') || button.textContent;
                }
                // Surface the failure hint inline (reuse the done line node,
                // restyled) so the step is not a silent dead end. A spent
                // provider rate-limit budget gets its own calmer message +
                // amber styling, since it clears on its own with a retry.
                if (doneLine) {
                    var rateLimited = data && data.failureKind === 'rate_limited';
                    doneLine.hidden = false;
                    doneLine.style.background = rateLimited ? '#fcf9e8' : '#fcf0f1';
                    doneLine.style.color = rateLimited ? '#8a6d1a' : '#a31515';
                    doneLine.textContent = (rateLimited ? i18n.rateLimited : i18n.failed) || '';
                }
                return;
            }

            // Done: complete the status in place, reveal the success line + the
            // strongest-pairs reveal, and reveal the hub's forward button. The
            // step graduates to "done" from real signals on the next hub load.
            markComplete();
            if (doneLine) {
                doneLine.hidden = false;
            }
            renderPairs(data && data.pairs);
            // No product has a cost: say so once, with the link to where
            // costs are entered (the line is server-rendered, hidden).
            if (data && data.noCost) {
                var noCost = block.querySelector('.mbawoo-run-nocost');
                if (noCost) {
                    noCost.hidden = false;
                }
            }
            revealForward();
        }

        function poll() {
            if (stopped) {
                return;
            }
            var url =
                cfg.ajaxUrl +
                '?action=' + encodeURIComponent(cfg.statusAction) +
                '&nonce=' + encodeURIComponent(cfg.statusNonce) +
                '&job_id=' + encodeURIComponent(jobId);

            fetch(url, { credentials: 'same-origin' })
                .then(function (resp) { return resp.json(); })
                .then(function (payload) {
                    if (stopped) {
                        return;
                    }
                    var data = ajaxData(payload);
                    if (!data) {
                        window.setTimeout(poll, interval);
                        return;
                    }
                    // Adopt the resolved job id from the dual-path lookup so
                    // subsequent polls target the running row directly.
                    if (data.jobId) {
                        jobId = parseInt(data.jobId, 10) || jobId;
                    }
                    setPhase(data.phase);
                    renderProgress(parseInt(data.processed, 10) || 0, parseInt(data.total, 10) || 0);
                    renderActivity(data.activity);

                    if (!data.running) {
                        if (!data.status) {
                            // No job resolved yet (an autostart tick can race the
                            // enqueue): keep polling instead of treating "no job"
                            // as a terminal success.
                            window.setTimeout(poll, interval);
                            return;
                        }
                        finish(data.status, data);
                        return;
                    }
                    window.setTimeout(poll, interval);
                })
                .catch(function () {
                    // Network blip: keep trying on the same cadence. A genuinely
                    // stuck job still terminates via the server-side flip.
                    if (!stopped) {
                        window.setTimeout(poll, interval);
                    }
                });
        }

        function startRun() {
            button.disabled = true;
            button.textContent = button.getAttribute('data-running-label') || button.textContent;
            setPhase(i18n.starting);

            // ENGINE OVERRIDE: a button can carry data-engine (the low-order
            // fork's AI choice sends ai_catalog); the server whitelists it.
            var runFields = { nonce: cfg.runNonce };
            var engine = button.getAttribute('data-engine');
            if (engine) {
                runFields.engine = engine;
            }

            fetch(cfg.ajaxUrl + '?action=' + encodeURIComponent(cfg.runAction), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formBody(runFields)
            })
                .then(function (resp) { return resp.json(); })
                .then(function (payload) {
                    var data = ajaxData(payload);
                    if (!data || !data.jobId) {
                        // Could not start: restore the button so the merchant can
                        // retry, and surface the failure hint.
                        button.disabled = false;
                        button.textContent = button.getAttribute('data-run-label') || button.textContent;
                        finish('failed');
                        return;
                    }
                    jobId = parseInt(data.jobId, 10) || 0;
                    button.hidden = true;
                    showPanels();
                    setPhase(data.phase || i18n.running);
                    // Kick the poll immediately, then on the interval, so the bar
                    // shows within a tick instead of after the first delay.
                    poll();
                })
                .catch(function () {
                    button.disabled = false;
                    button.textContent = button.getAttribute('data-run-label') || button.textContent;
                    finish('failed');
                });
        }

        button.addEventListener('click', function (event) {
            event.preventDefault();
            if (button.disabled) {
                return;
            }
            startRun();
        });

        // AUTOSTART: the zero-decision install enqueued a run before this page
        // rendered (the block ships with the button hidden and the panels
        // visible), so skip the click and poll the in-flight job immediately.
        // jobId stays 0; the no-id status poll resolves the latest job.
        if (block.getAttribute('data-autostart') === '1') {
            showPanels();
            button.hidden = true;
            poll();
        }
    }

    // WHILE YOU WAIT carousel: rotate the visible feature slide on a gentle
    // interval, pausing while the merchant is reading (hover / focus).
    var ROTATE_MS = 5500;
    function bindCarousel(wait) {
        var slides = wait.querySelectorAll('.mbawoo-run-wait-slide');
        if (slides.length <= 1) {
            return;
        }
        var index = 0;
        var paused = false;
        var timer = null;

        function show(i) {
            for (var s = 0; s < slides.length; s++) {
                slides[s].hidden = (s !== i);
            }
        }
        function tick() {
            if (paused) {
                return;
            }
            index = (index + 1) % slides.length;
            show(index);
        }
        wait.addEventListener('mouseenter', function () { paused = true; });
        wait.addEventListener('mouseleave', function () { paused = false; });
        wait.addEventListener('focusin', function () { paused = true; });
        wait.addEventListener('focusout', function () { paused = false; });
        timer = window.setInterval(tick, ROTATE_MS);
        // Guard against leaks if the node is ever detached.
        wait.setAttribute('data-mbawoo-carousel', '1');
        void timer;
    }

    function init() {
        var blocks = document.querySelectorAll('.mbawoo-onboarding-run');
        for (var i = 0; i < blocks.length; i++) {
            bind(blocks[i]);
        }
        var waits = document.querySelectorAll('.mbawoo-run-wait');
        for (var w = 0; w < waits.length; w++) {
            bindCarousel(waits[w]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
