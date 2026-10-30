/* MarketBasketAnalysis admin: confirm prompts for destructive actions.
 *
 * Forms and buttons that need a confirm step carry the translated prompt
 * in a data-mbawoo-confirm attribute (the admin markup has no inline on*
 * handlers). A submit of such a form, or a click on such a button or link,
 * asks window.confirm() first and cancels the action when the merchant
 * declines.
 */
(function(){
	function ask(el, e){
		var message = el.getAttribute('data-mbawoo-confirm');
		if (message && !window.confirm(message)) {
			e.preventDefault();
			e.stopImmediatePropagation();
			return false;
		}
		return true;
	}
	document.addEventListener('submit', function(e){
		var form = e.target;
		if (form && form.hasAttribute && form.hasAttribute('data-mbawoo-confirm')) {
			ask(form, e);
		}
	}, true);
	document.addEventListener('click', function(e){
		var el = e.target && e.target.closest ? e.target.closest('[data-mbawoo-confirm]') : null;
		if (el && el.tagName !== 'FORM') {
			ask(el, e);
		}
	}, true);
})();
