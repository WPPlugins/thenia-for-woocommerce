/* Thenia for WooCommerce — Εγκαταλελειμμένη περιήγηση: reports a product page a KNOWN visitor (logged in, or came from a Thenia email) looked at for a while. Anonymous visitors: nothing runs. */
(function () {
	'use strict';
	var cfg = window.theniaBrowse;
	if (!cfg || !cfg.product) return;
	var known = (document.body && document.body.classList.contains('logged-in')) || /(?:^|; )thenia_known=/.test(document.cookie);
	if (!known) return;
	// A consent plugin on the site (WP Consent API): product views only with «marketing» consent.
	function allowed() {
		return !cfg.consent || (typeof window.wp_has_consent === 'function' && window.wp_has_consent('marketing'));
	}

	var seconds = 0;
	var sent = false;
	var timer = setInterval(function () {
		if (document.visibilityState !== 'visible') return;
		seconds += 1;
		if (seconds >= cfg.minSeconds && !sent && allowed()) {
			sent = true;
			clearInterval(timer);
			var headers = { 'Content-Type': 'application/json' };
			if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce;
			try {
				fetch(cfg.endpoint, {
					method: 'POST',
					credentials: 'same-origin',
					headers: headers,
					body: JSON.stringify({ product: cfg.product, seconds: seconds }),
					keepalive: true
				}).catch(function () {});
			} catch (e) {}
		}
	}, 1000);
})();
