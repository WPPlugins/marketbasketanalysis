/**
 * MBA bundle-proposal in-page AI copy drafting (Bundle Proposals page).
 *
 * Enqueued by Admin\BundleProposalsPage on that screen only. Lets the
 * merchant draft editable marketing copy for a still-open proposal WITHOUT
 * leaving the page: clicking "Draft AI copy" POSTs the propose-copy AJAX
 * action and fills the matching card's name + description inputs from the
 * JSON response, so the merchant can edit, regenerate, then Save the name
 * (which persists through the normal admin-post rename form). Mirrors the
 * BigCommerce EditableBundleCopy component's draft / regenerate / fill flow.
 *
 * Read-only on the server side: the AJAX action returns copy, it does not
 * mutate the proposal. The name is persisted only when the merchant submits
 * the surrounding rename form. So a draft never changes anything until Save.
 *
 * No build step (the plugin ships source verbatim; WP.org requires no
 * minified vendor code in the free tier). Vanilla DOM + fetch only, no jQuery.
 */
(function () {
    'use strict';

    var cfg = window.mbawooBundleProposalCopy;
    if (!cfg || !cfg.ajaxUrl) {
        return;
    }

    var i18n = cfg.i18n || {};

    function formBody(fields) {
        var pairs = [];
        for (var key in fields) {
            if (Object.prototype.hasOwnProperty.call(fields, key)) {
                pairs.push(encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]));
            }
        }
        return pairs.join('&');
    }

    function bind(block) {
        var proposalId = block.getAttribute('data-proposal-id');
        var draftBtn = block.querySelector('.mbawoo-bundle-copy-draft');
        var nameInput = block.querySelector('.mbawoo-bundle-copy-name');
        var descWrap = block.querySelector('.mbawoo-bundle-copy-desc-wrap');
        var descBox = block.querySelector('.mbawoo-bundle-copy-desc');
        var note = block.querySelector('.mbawoo-bundle-copy-note');
        if (!draftBtn || !nameInput || !proposalId) {
            return;
        }

        var drafted = false;

        function setNote(text) {
            if (note) {
                note.textContent = text || '';
            }
        }

        function restoreButton() {
            draftBtn.disabled = false;
            draftBtn.textContent = drafted
                ? (draftBtn.getAttribute('data-regenerate-label') || i18n.regenerate || 'Regenerate copy')
                : (draftBtn.getAttribute('data-draft-label') || i18n.draft || 'Draft AI copy');
        }

        function draft() {
            draftBtn.disabled = true;
            draftBtn.textContent = i18n.drafting || 'Drafting...';
            setNote('');

            fetch(cfg.ajaxUrl + '?action=' + encodeURIComponent(cfg.action), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formBody({ nonce: cfg.nonce, proposal_id: proposalId })
            })
                .then(function (resp) { return resp.json(); })
                .then(function (payload) {
                    if (!payload || !payload.success || !payload.data) {
                        var msg = payload && payload.data && payload.data.message
                            ? payload.data.message
                            : (i18n.failed || 'Could not draft copy. Try again.');
                        setNote(msg);
                        restoreButton();
                        return;
                    }
                    var data = payload.data;
                    if (typeof data.name === 'string' && data.name !== '') {
                        nameInput.value = data.name;
                    }
                    if (descBox && typeof data.description === 'string') {
                        descBox.value = data.description;
                        if (descWrap) {
                            descWrap.hidden = false;
                        }
                    }
                    drafted = true;
                    setNote(data.source === 'template' ? (i18n.templated || '') : '');
                    restoreButton();
                })
                .catch(function () {
                    setNote(i18n.failed || 'Could not draft copy. Try again.');
                    restoreButton();
                });
        }

        draftBtn.addEventListener('click', function (event) {
            event.preventDefault();
            if (!draftBtn.disabled) {
                draft();
            }
        });
    }

    function init() {
        var blocks = document.querySelectorAll('.mbawoo-bundle-copy');
        for (var i = 0; i < blocks.length; i++) {
            bind(blocks[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
