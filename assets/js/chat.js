/**
 * MBA AI assistant composer (AI assistant admin page).
 *
 * Enqueued by Admin\ChatPage on that screen only. Drives one chat turn
 * without leaving the page: submitting the composer POSTs the mbawoo_chat_send
 * admin-ajax action, appends the user bubble immediately, then renders the
 * assistant reply from the JSON response. The conversation id returned by
 * the first turn is threaded back into every later turn so the server
 * keeps the thread together. Mirrors the Magento admin chat send flow,
 * expressed in WP-admin idioms (admin-ajax + vanilla DOM).
 *
 * Graceful degradation: when no BYO LLM key is configured the server
 * replies with { needs_key: true } and a friendly "connect your AI key"
 * message, which renders as a normal assistant bubble. The composer never
 * throws in that state.
 *
 * No build step (the plugin ships source verbatim; WP.org requires no
 * minified vendor code in the free tier). Vanilla DOM + fetch only, no jQuery.
 */
(function () {
    'use strict';

    var cfg = window.mbawooChat;
    if (!cfg || !cfg.ajaxUrl) {
        return;
    }

    var i18n = cfg.i18n || {};

    var root = document.querySelector('.mbawoo-chat');
    var list = document.getElementById('mbawoo-chat-messages');
    var form = document.getElementById('mbawoo-chat-form');
    var input = document.getElementById('mbawoo-chat-input');
    if (!root || !list || !form || !input) {
        return;
    }
    var sendBtn = form.querySelector('.mbawoo-chat-send');

    function formBody(fields) {
        var pairs = [];
        for (var key in fields) {
            if (Object.prototype.hasOwnProperty.call(fields, key)) {
                pairs.push(encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]));
            }
        }
        return pairs.join('&');
    }

    // Append a message bubble. textContent (never innerHTML) so an LLM /
    // tool string can never inject markup into the admin.
    function appendMessage(role, text) {
        var wrap = document.createElement('div');
        wrap.className = 'mbawoo-chat-msg mbawoo-chat-msg-' + (role === 'user' ? 'user' : 'assistant');

        var roleEl = document.createElement('div');
        roleEl.className = 'mbawoo-chat-role';
        roleEl.textContent = role === 'user'
            ? (i18n.you || 'You')
            : (i18n.assistant || 'Assistant');

        var textEl = document.createElement('div');
        textEl.className = 'mbawoo-chat-text';
        textEl.textContent = text;

        wrap.appendChild(roleEl);
        wrap.appendChild(textEl);
        list.appendChild(wrap);
        list.scrollTop = list.scrollHeight;
        return wrap;
    }

    function setSending(sending) {
        input.disabled = sending;
        if (sendBtn) {
            sendBtn.disabled = sending;
            sendBtn.textContent = sending ? (i18n.sending || 'Thinking...') : (i18n.send || 'Send');
        }
    }

    function send(message) {
        appendMessage('user', message);
        input.value = '';
        setSending(true);

        var conversationId = root.getAttribute('data-conversation-id') || '0';

        fetch(cfg.ajaxUrl + '?action=' + encodeURIComponent(cfg.action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: formBody({
                nonce: cfg.nonce,
                conversation_id: conversationId,
                message: message
            })
        })
            .then(function (resp) { return resp.json(); })
            .then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    var msg = payload && payload.data && payload.data.message
                        ? payload.data.message
                        : (i18n.failed || 'Could not reach the assistant. Try again.');
                    appendMessage('assistant', msg);
                    setSending(false);
                    return;
                }
                var data = payload.data;
                if (data.conversation_id) {
                    root.setAttribute('data-conversation-id', String(data.conversation_id));
                }
                var messages = Array.isArray(data.messages) ? data.messages : [];
                if (messages.length === 0) {
                    appendMessage('assistant', i18n.failed || 'Could not reach the assistant. Try again.');
                } else {
                    for (var i = 0; i < messages.length; i++) {
                        var m = messages[i];
                        if (m && typeof m.text === 'string' && m.text !== '') {
                            appendMessage('assistant', m.text);
                        }
                    }
                }
                setSending(false);
                input.focus();
            })
            .catch(function () {
                appendMessage('assistant', i18n.failed || 'Could not reach the assistant. Try again.');
                setSending(false);
            });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var message = (input.value || '').trim();
        if (message === '' || input.disabled) {
            return;
        }
        send(message);
    });

    // Enter sends, Shift+Enter inserts a newline (chat-composer convention).
    input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.dispatchEvent(new Event('submit', { cancelable: true }));
            }
        }
    });

    // Suggested-prompt chips: fill the composer and focus it. The merchant
    // reviews / edits before sending.
    var chips = document.querySelectorAll('.mbawoo-chat-suggestion');
    for (var c = 0; c < chips.length; c++) {
        chips[c].addEventListener('click', function (event) {
            event.preventDefault();
            var prompt = this.getAttribute('data-prompt') || '';
            input.value = prompt;
            input.focus();
        });
    }
})();
