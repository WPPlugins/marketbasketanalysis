/*
 * MarketBasketAnalysis admin menu: make the Help / Docs submenu link open in
 * a new tab and announce that to assistive tech. WP submenu entries carry no
 * target attribute, so the rendered anchor is upgraded here. Pure progressive
 * enhancement: with JS off the row is still a working link to the docs.
 *
 * Config (selector + translated "opens in a new tab" hint) is attached with
 * wp_add_inline_script() as window.mbawooAdminMenu.
 */
(function () {
	var cfg = window.mbawooAdminMenu || {};
	function enhance() {
		var a = document.querySelector(cfg.helpSelector || '#adminmenu .mbawoo-menu-help a');
		if (!a) {
			return;
		}
		a.target = '_blank';
		a.rel = 'noopener noreferrer';
		a.setAttribute('aria-label', (a.textContent || '').trim() + ' ' + (cfg.newTab || ''));
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', enhance);
	} else {
		enhance();
	}
})();
