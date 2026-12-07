/* Thenia for WooCommerce — the checkout e-mail for abandoned carts (classic and block checkout). Loaded only while the store's automation is ON in Thenia. */
(function () {
	'use strict';
	var cfg = window.theniaCheckout;
	if (!cfg) return;
	var sent = '';
	// Classic checkout (#billing_email) and the block-based Checkout (its contact e-mail: input#email, autocomplete="email").
	var EMAIL = '#billing_email, input#email, input[type="email"][autocomplete="email"]';

	function firstName() {
		var f = document.querySelector('#billing_first_name') || document.querySelector('input#billing-first_name') || document.querySelector('input#shipping-first_name');
		return f ? f.value : '';
	}

	function send(input) {
		var email = (input.value || '').trim();
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || email === sent) return;
		sent = email;
		try {
			fetch(cfg.endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: cfg.restNonce ? { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.restNonce } : { 'Content-Type': 'application/json' },
				body: JSON.stringify({ email: email, first_name: firstName(), nonce: cfg.nonce }),
				keepalive: true
			}).catch(function () {});
		} catch (e) {}
	}

	// Only a field of the checkout itself (classic form.checkout, or the block Checkout) — never another e-mail field on
	// the page (e.g. a newsletter box in the footer).
	function isEmailField(el) {
		return !!(el && el.matches && el.matches(EMAIL) && el.closest && el.closest('form.checkout, .wc-block-checkout, .wp-block-woocommerce-checkout'));
	}

	// 1.5.0 One listener on the whole page (capture): the block Checkout re-renders its fields (React), so a listener on
	// one input could be lost — this one sees every e-mail field, whenever it appears.
	document.addEventListener('change', function (e) { if (isEmailField(e.target)) send(e.target); }, true);
	document.addEventListener('focusout', function (e) { if (isEmailField(e.target)) send(e.target); }, true);

	// Already filled in (a logged-in customer, or the browser's autofill): the block checkout renders after load.
	var tries = 0;
	var timer = setInterval(function () {
		var input = [].slice.call(document.querySelectorAll(EMAIL)).filter(isEmailField)[0];
		if (input && input.value) send(input);
		if ((input && input.value) || ++tries > 40) clearInterval(timer);
	}, 250);
})();
