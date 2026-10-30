/**
 * MBA slide-out cart drawer (WC port of the Shopify cart-drawer theme
 * app embed + the BigCommerce Scripts-API storefront script).
 *
 * Enqueued by Storefront\CartDrawerRenderer on cart-bearing pages only.
 * Reads + updates the native cart through the WooCommerce Store API
 * (/wp-json/wc/store/v1/cart), refreshes the classic cart fragments so
 * the theme's own mini-cart count stays in sync, renders a
 * free-shipping / AOV progress bar toward the merchant threshold, and
 * recomputes 1..3 in-cart upsells (excluding items already in the cart)
 * every time the cart changes.
 *
 * Accessibility: the panel is role="dialog" aria-modal, opening traps
 * focus, Escape and the overlay close it, and focus returns to the
 * trigger. The drawer is position:fixed and rendered hidden, so there
 * is no layout shift and no flash before boot.
 *
 * Graceful degradation: the drawer is purely additive. If the Store API
 * is unreachable, the recommendations endpoint is down, or anything
 * throws, the native add-to-cart, cart page, and checkout button still
 * work. The checkout button is a plain link to the WooCommerce checkout
 * URL, so checkout is never routed through MBA and never broken.
 *
 * No build step (the plugin ships source verbatim; WP.org forbids
 * minified vendor code in the free tier). Vanilla DOM only, no jQuery
 * hard dependency (it opportunistically listens to the wc cart events
 * when jQuery is present, but never requires it).
 */
(function () {
	'use strict';

	if (window.MbawooCartDrawerBooted) {
		return;
	}
	window.MbawooCartDrawerBooted = true;

	var cfg = window.MbawooCartDrawer || {};
	var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])';

	var root = null;
	var panel = null;
	var overlay = null;
	var lastFocus = null;
	var isOpen = false;

	function $(sel, ctx) {
		return (ctx || document).querySelector(sel);
	}

	/* ----------------------------- money ------------------------------ */

	function formatMoney(amount) {
		var fmt = cfg.currencyFormat || {};
		var decimals = typeof fmt.decimals === 'number' ? fmt.decimals : 2;
		var dec = fmt.decimalSep || '.';
		var tho = fmt.thousandSep || ',';
		var sym = fmt.symbol || '$';
		var n = Number(amount) || 0;
		var fixed = n.toFixed(decimals);
		var parts = fixed.split('.');
		parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, tho);
		var joined = parts.join(dec);
		switch (fmt.position) {
			case 'right': return joined + sym;
			case 'left_space': return sym + ' ' + joined;
			case 'right_space': return joined + ' ' + sym;
			default: return sym + joined;
		}
	}

	/*
	 * The Store API returns monetary values as minor units (integer
	 * string) with a currency_minor_unit. Normalize to a major-unit
	 * float so the progress math + display use one scale.
	 */
	function minorToMajor(value, minorUnit) {
		var v = parseInt(value, 10);
		if (isNaN(v)) { return 0; }
		var unit = typeof minorUnit === 'number' ? minorUnit : 2;
		return v / Math.pow(10, unit);
	}

	/* --------------------------- Store API ---------------------------- */

	function storeApi(path, options) {
		var base = cfg.storeApiBase || '';
		if (!base) { return Promise.reject(new Error('no store api')); }
		var opts = options || {};
		opts.credentials = 'same-origin';
		opts.headers = opts.headers || {};
		opts.headers['X-WP-Nonce'] = cfg.nonce || '';
		if (opts.body) {
			opts.headers['Content-Type'] = 'application/json';
		}
		return fetch(base + path, opts).then(function (res) {
			if (!res.ok) { throw new Error('store api ' + res.status); }
			// The Store API hands back a fresh Cart-Token / Nonce on
			// mutating calls; capture the nonce so follow-up writes in the
			// same session stay authenticated.
			var freshNonce = res.headers.get('Nonce') || res.headers.get('X-WC-Store-API-Nonce');
			if (freshNonce) { cfg.nonce = freshNonce; }
			return res.json();
		});
	}

	function getCart() {
		return storeApi('/cart', { method: 'GET' });
	}

	function updateItem(key, quantity) {
		return storeApi('/cart/update-item', {
			method: 'POST',
			body: JSON.stringify({ key: key, quantity: quantity })
		});
	}

	function removeItem(key) {
		return storeApi('/cart/remove-item', {
			method: 'POST',
			body: JSON.stringify({ key: key })
		});
	}

	function addItem(productId, quantity) {
		return storeApi('/cart/add-item', {
			method: 'POST',
			body: JSON.stringify({ id: productId, quantity: quantity || 1 })
		});
	}

	/* --------------------------- rendering ----------------------------- */

	function render(cart) {
		if (!root) { return; }
		var items = (cart && cart.items) || [];
		var minorUnit = cart && typeof cart.totals === 'object' ? cart.totals.currency_minor_unit : 2;

		renderItems(items, minorUnit);
		renderEmpty(items.length === 0);
		renderSubtotal(cart, minorUnit);
		renderProgress(cart, minorUnit);
		refreshRecs(items);
	}

	function renderItems(items, minorUnit) {
		var list = $('[data-mbawoo-cart-items]', root);
		if (!list) { return; }
		list.innerHTML = '';
		for (var i = 0; i < items.length; i++) {
			list.appendChild(itemRow(items[i], minorUnit));
		}
	}

	function itemRow(item, minorUnit) {
		var li = document.createElement('li');
		li.className = 'mbawoo-cart-drawer__item';

		var thumb = (item.images && item.images[0] && item.images[0].thumbnail) || '';
		if (thumb) {
			var img = document.createElement('img');
			img.className = 'mbawoo-cart-drawer__item-image';
			img.src = thumb;
			img.alt = '';
			li.appendChild(img);
		}

		var body = document.createElement('div');
		body.className = 'mbawoo-cart-drawer__item-body';

		var name = document.createElement('span');
		name.className = 'mbawoo-cart-drawer__item-name';
		name.textContent = item.name || '';
		body.appendChild(name);

		var price = document.createElement('span');
		price.className = 'mbawoo-cart-drawer__item-price';
		var line = item.totals ? minorToMajor(item.totals.line_total, minorUnit) : 0;
		price.textContent = formatMoney(line);
		body.appendChild(price);

		var controls = document.createElement('div');
		controls.className = 'mbawoo-cart-drawer__item-controls';

		controls.appendChild(qtyButton('-', item, Math.max(0, (item.quantity || 1) - 1), minorUnit));
		var qty = document.createElement('span');
		qty.className = 'mbawoo-cart-drawer__item-qty';
		qty.textContent = String(item.quantity || 1);
		controls.appendChild(qty);
		controls.appendChild(qtyButton('+', item, (item.quantity || 1) + 1, minorUnit));

		var remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'mbawoo-cart-drawer__item-remove';
		remove.setAttribute('aria-label', tr('remove'));
		remove.textContent = tr('remove');
		remove.addEventListener('click', function () {
			busy(true);
			removeItem(item.key).then(render).catch(noop).then(function () { busy(false); });
		});
		controls.appendChild(remove);

		body.appendChild(controls);
		li.appendChild(body);
		return li;
	}

	function qtyButton(label, item, nextQty, minorUnit) {
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'mbawoo-cart-drawer__item-qty-btn';
		btn.textContent = label;
		btn.setAttribute('aria-label', label === '+' ? 'Increase quantity' : 'Decrease quantity');
		btn.addEventListener('click', function () {
			busy(true);
			var op = nextQty <= 0 ? removeItem(item.key) : updateItem(item.key, nextQty);
			op.then(render).catch(noop).then(function () { busy(false); });
		});
		return btn;
	}

	function renderEmpty(empty) {
		var el = $('[data-mbawoo-cart-empty]', root);
		if (el) { el.hidden = !empty; }
	}

	function renderSubtotal(cart, minorUnit) {
		var el = $('[data-mbawoo-cart-subtotal]', root);
		if (!el || !cart || !cart.totals) { return; }
		el.textContent = formatMoney(minorToMajor(cart.totals.total_items, minorUnit));
	}

	function renderProgress(cart, minorUnit) {
		var wrap = $('[data-mbawoo-cart-progress]', root);
		if (!wrap) { return; }
		var threshold = Number(cfg.threshold) || 0;
		if (threshold <= 0 || !cart || !cart.totals) {
			wrap.hidden = true;
			return;
		}
		var subtotal = minorToMajor(cart.totals.total_items, minorUnit);
		var pct = Math.max(0, Math.min(100, (subtotal / threshold) * 100));
		var remaining = Math.max(0, threshold - subtotal);

		var copyEl = $('[data-mbawoo-cart-progress-copy]', root);
		var fillEl = $('[data-mbawoo-cart-progress-fill]', root);
		var barEl = $('[data-mbawoo-cart-progress-bar]', root);

		if (copyEl) {
			if (remaining <= 0) {
				copyEl.textContent = tr('successCopy');
			} else {
				var template = tr('progressCopy');
				copyEl.textContent = template.replace('{remaining}', formatMoney(remaining));
			}
		}
		if (fillEl) { fillEl.style.width = pct + '%'; }
		if (barEl) { barEl.setAttribute('aria-valuenow', String(Math.round(pct))); }
		wrap.hidden = false;
	}

	/* ------------------------ recommendations ------------------------- */

	function refreshRecs(items) {
		var section = $('[data-mbawoo-cart-recs]', root);
		var list = $('[data-mbawoo-cart-recs-items]', root);
		if (!section || !list || !cfg.recsUrl) {
			if (section) { section.hidden = true; }
			return;
		}
		var ids = [];
		for (var i = 0; i < items.length; i++) {
			var pid = items[i].id;
			if (pid) { ids.push(pid); }
		}
		if (ids.length === 0) {
			section.hidden = true;
			list.innerHTML = '';
			return;
		}

		fetch(cfg.recsUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce || ''
			},
			body: JSON.stringify({ product_ids: ids })
		}).then(function (res) {
			if (!res.ok) { return null; }
			return res.json();
		}).then(function (data) {
			var recs = (data && data.recommendations) || [];
			renderRecs(section, list, recs);
		}).catch(function () {
			// Upsell strip stays empty; the rest of the drawer is fine.
			section.hidden = true;
		});
	}

	function renderRecs(section, list, recs) {
		list.innerHTML = '';
		if (!recs.length) {
			section.hidden = true;
			return;
		}
		for (var i = 0; i < recs.length; i++) {
			list.appendChild(recCard(recs[i]));
		}
		section.hidden = false;
	}

	function recCard(rec) {
		var li = document.createElement('li');
		li.className = 'mbawoo-cart-drawer__rec';

		var link = document.createElement('a');
		link.className = 'mbawoo-cart-drawer__rec-media';
		link.href = rec.permalink || '#';
		if (rec.image) {
			var img = document.createElement('img');
			img.src = rec.image;
			img.alt = '';
			link.appendChild(img);
		}
		li.appendChild(link);

		var body = document.createElement('div');
		body.className = 'mbawoo-cart-drawer__rec-body';

		var title = document.createElement('a');
		title.className = 'mbawoo-cart-drawer__rec-title';
		title.href = rec.permalink || '#';
		title.textContent = rec.title || '';
		body.appendChild(title);

		var price = document.createElement('span');
		price.className = 'mbawoo-cart-drawer__rec-price';
		price.innerHTML = rec.priceHtml || '';
		body.appendChild(price);

		var add = document.createElement('button');
		add.type = 'button';
		add.className = 'mbawoo-cart-drawer__rec-add button';
		add.textContent = tr('addToCart');
		add.setAttribute('aria-label', tr('addToCart') + ': ' + (rec.title || ''));
		add.addEventListener('click', function () {
			busy(true);
			add.disabled = true;
			addItem(rec.id, 1).then(function () {
				return getCart();
			}).then(render).catch(noop).then(function () {
				busy(false);
				add.disabled = false;
				notifyThemeFragments();
			});
		});
		body.appendChild(add);

		li.appendChild(body);
		return li;
	}

	/* ----------------------- open / close / a11y ----------------------- */

	function open(trigger) {
		if (!root || isOpen) { return; }
		lastFocus = trigger || document.activeElement;
		root.hidden = false;
		// Force reflow so the CSS transition runs from the hidden state.
		void root.offsetWidth;
		root.classList.add('is-open');
		document.documentElement.classList.add('mbawoo-cart-drawer-open');
		isOpen = true;
		document.addEventListener('keydown', onKeydown, true);
		busy(true);
		getCart().then(render).catch(noop).then(function () { busy(false); });
		// Move focus into the panel (close button first).
		var first = $('[data-mbawoo-cart-close]', root) || panel;
		if (first && first.focus) { first.focus(); }
	}

	function close() {
		if (!root || !isOpen) { return; }
		root.classList.remove('is-open');
		document.documentElement.classList.remove('mbawoo-cart-drawer-open');
		isOpen = false;
		document.removeEventListener('keydown', onKeydown, true);
		// Wait for the slide-out transition before re-hiding so screen
		// readers don't see the dialog vanish mid-animation.
		window.setTimeout(function () {
			if (!isOpen) { root.hidden = true; }
		}, 260);
		if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
	}

	function onKeydown(e) {
		if (e.key === 'Escape' || e.keyCode === 27) {
			e.preventDefault();
			close();
			return;
		}
		if (e.key === 'Tab' || e.keyCode === 9) {
			trapFocus(e);
		}
	}

	function trapFocus(e) {
		if (!panel) { return; }
		var nodes = Array.prototype.slice.call(panel.querySelectorAll(FOCUSABLE))
			.filter(function (n) { return n.offsetParent !== null || n === document.activeElement; });
		if (!nodes.length) {
			e.preventDefault();
			if (panel.focus) { panel.focus(); }
			return;
		}
		var first = nodes[0];
		var last = nodes[nodes.length - 1];
		if (e.shiftKey && document.activeElement === first) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && document.activeElement === last) {
			e.preventDefault();
			first.focus();
		}
	}

	/* ----------------------------- glue ------------------------------- */

	function busy(state) {
		if (!root) { return; }
		root.setAttribute('aria-busy', state ? 'true' : 'false');
	}

	function tr(key) {
		return (cfg.i18n && cfg.i18n[key]) || '';
	}

	function noop() { /* swallow: the native cart still works */ }

	/*
	 * Refresh the classic WooCommerce cart fragments so the theme's own
	 * cart count / mini-cart updates in lockstep with the drawer. We
	 * trigger the standard wc event when jQuery + the fragments script
	 * are present; absence is fine (no hard dependency).
	 */
	function notifyThemeFragments() {
		try {
			if (window.jQuery && typeof window.jQuery === 'function') {
				window.jQuery(document.body).trigger('wc_fragment_refresh');
			}
		} catch (e) { /* ignore */ }
	}

	/*
	 * Auto-open on add to cart, across every add mechanism. The jQuery
	 * added_to_cart event (bound in bindTriggers) only fires for classic
	 * AJAX add-to-cart buttons; Block themes and the Store API adds our
	 * own widgets make never fire it, which is why the drawer stayed shut
	 * on Block themes. So we also observe the Store API cart mutations
	 * directly by patching fetch + XMLHttpRequest: when an add-item POST
	 * succeeds, we open the drawer. We only read the response, never alter
	 * it, so the native add flow is untouched.
	 */

	// True for a POST that adds an item to the cart (Store API single-item
	// add, or a Block batch that carries an add). The update / remove calls
	// the open drawer makes are excluded, so they never re-pop it.
	function isCartAddRequest(url, method) {
		if (!url || String(method).toUpperCase() !== 'POST') { return false; }
		if (url.indexOf('/wc/store/') === -1) { return false; }
		return url.indexOf('/cart/add-item') !== -1 || url.indexOf('/batch') !== -1;
	}

	var lastAddOpen = 0;
	// Open in response to a detected add. Debounced so the jQuery event and
	// the fetch / XHR signals for one add do not double-open. Never pops on
	// the checkout page.
	function openFromAdd() {
		if (document.body && document.body.classList.contains('woocommerce-checkout')) { return; }
		var now = Date.now();
		if (now - lastAddOpen < 1500) { return; }
		lastAddOpen = now;
		window.setTimeout(function () { open(document.activeElement); }, 60);
	}

	/*
	 * Patch fetch + XMLHttpRequest to detect a successful Store API add,
	 * then open the drawer. Idempotent (guarded flags), transparent (the
	 * original promise / response is returned untouched), and it swallows
	 * its own errors so a theme's add flow is never affected.
	 */
	function bindStoreApiAdds() {
		if (window.fetch && !window.fetch.__mbawooCartPatched) {
			var origFetch = window.fetch;
			var patchedFetch = function (input, opts) {
				var reqUrl = typeof input === 'string' ? input : (input && input.url);
				var method = (opts && opts.method) || (input && input.method) || 'GET';
				var isAdd = isCartAddRequest(reqUrl, method);
				var p = origFetch.apply(this, arguments);
				if (isAdd) {
					p.then(function (res) {
						if (res && res.ok) { openFromAdd(); }
					}).catch(noop);
				}
				return p;
			};
			patchedFetch.__mbawooCartPatched = true;
			window.fetch = patchedFetch;
		}

		try {
			var XHR = window.XMLHttpRequest;
			if (XHR && XHR.prototype && !XHR.prototype.__mbawooCartPatched) {
				var origOpen = XHR.prototype.open;
				var origSend = XHR.prototype.send;
				XHR.prototype.open = function (method, url) {
					this.__mbawooMethod = method;
					this.__mbawooUrl = url;
					return origOpen.apply(this, arguments);
				};
				XHR.prototype.send = function () {
					try {
						if (isCartAddRequest(this.__mbawooUrl, this.__mbawooMethod)) {
							this.addEventListener('load', function () {
								if (this.status >= 200 && this.status < 300) { openFromAdd(); }
							});
						}
					} catch (e) { /* ignore */ }
					return origSend.apply(this, arguments);
				};
				XHR.prototype.__mbawooCartPatched = true;
			}
		} catch (e) { /* ignore */ }
	}

	/*
	 * Bind the drawer to the theme's existing cart affordances without
	 * hijacking checkout. Any element marked data-mbawoo-cart-toggle opens
	 * it; we also opportunistically wire common header-cart selectors so
	 * the drawer works on stock themes with no template edits. The
	 * WooCommerce "added_to_cart" event (fired by AJAX add-to-cart
	 * buttons) opens the drawer so a shopper sees their cart fill up.
	 */
	function bindTriggers() {
		document.addEventListener('click', function (e) {
			var t = e.target.closest ? e.target.closest('[data-mbawoo-cart-toggle]') : null;
			if (t) {
				e.preventDefault();
				open(t);
			}
		});

		// Opt-in theme integration: jQuery added_to_cart event opens the
		// drawer. Guarded so themes without it are unaffected.
		try {
			if (window.jQuery && typeof window.jQuery === 'function') {
				window.jQuery(document.body).on('added_to_cart', function () {
					openFromAdd();
				});
			}
		} catch (e) { /* ignore */ }
	}

	function init() {
		root = $('[data-mbawoo-cart-drawer]');
		if (!root) { return; }
		panel = $('[data-mbawoo-cart-panel]', root);
		overlay = $('[data-mbawoo-cart-overlay]', root);

		var closeBtn = $('[data-mbawoo-cart-close]', root);
		if (closeBtn) { closeBtn.addEventListener('click', close); }
		if (overlay) { overlay.addEventListener('click', close); }

		bindTriggers();
		bindStoreApiAdds();

		// Public open() so a theme can wire its own trigger.
		window.MbawooCartDrawer = window.MbawooCartDrawer || {};
		window.MbawooCartDrawer.open = function () { open(document.activeElement); };
		window.MbawooCartDrawer.close = close;
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
}());
