/* MarketBasketAnalysis admin: settings screen behavior. */
(function () {
	// AI provider toggle. add_settings_field() applies mbawoo-ai-row-anthropic /
	// mbawoo-ai-row-openai to each provider's <tr>; show only the active
	// provider's rows. Vanilla JS, no jQuery dependency.
	function applyMbaAiProvider() {
		var sel = document.getElementById('mbawoo_ai_provider');
		if (!sel) {
			return;
		}
		var active = sel.value;
		document.querySelectorAll('tr.mbawoo-ai-row').forEach(function (row) {
			var matches = row.classList.contains('mbawoo-ai-row-' + active);
			row.style.display = matches ? '' : 'none';
		});
	}
	document.addEventListener('DOMContentLoaded', applyMbaAiProvider);
	document.addEventListener('change', function (e) {
		if (e.target && e.target.id === 'mbawoo_ai_provider') {
			applyMbaAiProvider();
		}
	});
	// Run immediately too: this script loads in the footer, after the
	// settings form is in the DOM.
	applyMbaAiProvider();
})();
