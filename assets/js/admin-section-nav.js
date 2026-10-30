/* MarketBasketAnalysis admin: section jump nav (SectionNav). */
(function(){
	var prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	// Must match scroll-margin-top on the targets in admin.css so a jumped-to
	// section clears the fixed WP admin bar; the trailing space below
	// accounts for it too.
	var SCROLL_MARGIN = 48;
	function onClick(e){
		var a = e.target.closest ? e.target.closest('a[href^="#"]') : null;
		if (!a) { return; }
		var id = a.getAttribute('href').slice(1);
		if (!id) { return; }
		var target = document.getElementById(id);
		if (!target) { return; }
		e.preventDefault();
		try {
			target.scrollIntoView({ behavior: prefersReduced ? 'auto' : 'smooth', block: 'start' });
		} catch (err) {
			target.scrollIntoView();
		}
		if (!target.hasAttribute('tabindex')) { target.setAttribute('tabindex', '-1'); }
		target.focus({ preventScroll: true });
		if (history.replaceState) { history.replaceState(null, '', '#' + id); }
	}
	var navs = document.querySelectorAll('.mbawoo-section-nav');
	for (var i = 0; i < navs.length; i++) {
		navs[i].addEventListener('click', onClick);
	}

	// --- Trailing space so any section can scroll to the very top. ---
	//
	// A section near the bottom of the page cannot reach the top of the
	// viewport when there is not enough content below it to scroll past.
	// Ensure trailing space below the content equal to
	//   max(0, viewportHeight - lastSectionHeight + scrollMargin)
	// so even the LAST section (the one with the least room under it) can
	// scroll to the top. Because the last section is the worst case, every
	// earlier section is covered too. The space is sized to exactly what is
	// needed (0 when the last section is already taller than the viewport),
	// never a permanent oversized gap.
	//
	// In the WP admin the window/document is the scroll container (the inner
	// #wpbody-content is a normal-flow div), so the visible height is
	// window.innerHeight and the spacer grows the document height. In an
	// embedded BC/Shopify-style iframe the page main/body scrolls, not the
	// <html>, so we add the space to that scrolled content element rather
	// than to <html>.

	// Pick the element that actually scrolls / whose height grows the page.
	// Prefer the plugin content wrapper, then the WP content column, then
	// the document scrolling element, then <body>.
	function scrollContentEl(){
		return document.getElementById('wpbody-content')
			|| document.getElementById('wpbody')
			|| document.getElementById('wpcontent')
			|| document.scrollingElement
			|| document.body;
	}

	// Collect the section targets the nav links point at, in document order.
	function sectionTargets(){
		var seen = {};
		var out = [];
		for (var n = 0; n < navs.length; n++) {
			var links = navs[n].querySelectorAll('a[href^="#"]');
			for (var l = 0; l < links.length; l++) {
				var tid = links[l].getAttribute('href').slice(1);
				if (!tid || seen[tid]) { continue; }
				var el = document.getElementById(tid);
				if (el) { seen[tid] = true; out.push(el); }
			}
		}
		// Keep document order so "last" is the visually lowest section.
		out.sort(function(a, b){
			var ra = a.getBoundingClientRect().top;
			var rb = b.getBoundingClientRect().top;
			return ra - rb;
		});
		return out;
	}

	// Managed trailing spacer appended to the scrolled content. Using a
	// dedicated element (rather than mutating the container's own padding)
	// keeps the page's existing styling untouched and makes the space easy
	// to recompute and to remove on cleanup.
	var spacer = null;
	function ensureSpacer(host){
		if (spacer && spacer.parentNode === host) { return spacer; }
		if (spacer && spacer.parentNode) { spacer.parentNode.removeChild(spacer); }
		spacer = document.createElement('div');
		spacer.setAttribute('aria-hidden', 'true');
		spacer.className = 'mbawoo-section-nav__trailing-space';
		spacer.style.cssText = 'width:1px;flex:none;pointer-events:none;';
		host.appendChild(spacer);
		return spacer;
	}

	function lastSectionHeight(targets){
		// Height from the last section's top to the bottom of the scrolled
		// content (so trailing markup after it counts as "room below").
		var last = targets[targets.length - 1];
		var host = scrollContentEl();
		// Exclude the spacer itself from the content-bottom measurement.
		var prevDisplay = spacer ? spacer.style.display : null;
		if (spacer) { spacer.style.display = 'none'; }
		var lastRect = last.getBoundingClientRect();
		var hostRect = host.getBoundingClientRect();
		if (spacer) { spacer.style.display = prevDisplay; }
		var bottom = Math.max(hostRect.bottom, lastRect.bottom);
		return Math.max(0, bottom - lastRect.top);
	}

	function viewportHeight(){
		return window.innerHeight || document.documentElement.clientHeight || 0;
	}

	function recompute(){
		var targets = sectionTargets();
		if (!targets.length) { return; }
		var host = scrollContentEl();
		if (!host) { return; }
		var sp = ensureSpacer(host);
		// Measure with the spacer collapsed so it does not inflate the page.
		sp.style.height = '0px';
		var needed = Math.max(0, viewportHeight() - lastSectionHeight(targets) + SCROLL_MARGIN);
		sp.style.height = needed + 'px';
	}

	var rafPending = false;
	function scheduleRecompute(){
		if (rafPending) { return; }
		rafPending = true;
		(window.requestAnimationFrame || function(cb){ return setTimeout(cb, 16); })(function(){
			rafPending = false;
			recompute();
		});
	}

	var resizeTimer = null;
	function onResize(){
		if (resizeTimer) { clearTimeout(resizeTimer); }
		resizeTimer = setTimeout(scheduleRecompute, 150);
	}

	function cleanup(){
		window.removeEventListener('resize', onResize);
		window.removeEventListener('pageshow', scheduleRecompute);
		window.removeEventListener('beforeunload', cleanup);
		document.removeEventListener('readystatechange', onReady);
		if (resizeTimer) { clearTimeout(resizeTimer); resizeTimer = null; }
		if (spacer && spacer.parentNode) { spacer.parentNode.removeChild(spacer); }
		spacer = null;
	}

	function onReady(){
		if (document.readyState === 'complete' || document.readyState === 'interactive') {
			scheduleRecompute();
		}
	}

	if (navs.length) {
		window.addEventListener('resize', onResize);
		window.addEventListener('pageshow', scheduleRecompute);
		window.addEventListener('beforeunload', cleanup);
		document.addEventListener('readystatechange', onReady);
		// Recompute now, after layout, and once more after the window load
		// (web fonts / late images can change the last section's height).
		scheduleRecompute();
		if (document.readyState === 'complete') {
			scheduleRecompute();
		} else {
			window.addEventListener('load', scheduleRecompute);
		}
	}
})();
