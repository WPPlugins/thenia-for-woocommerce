/* Thenia for WooCommerce — the «Φόρμα εγγραφής» popup. Everything it says and when is set in the Thenia app. Same look as the app's preview (SignupPopupPreview). */
(function () {
	'use strict';
	var cfg = window.theniaSignup;
	if (!cfg || !cfg.popup) return;
	var p = cfg.popup;
	var KEY = 'thenia_signup_at';
	var KNOWN = 'thenia_customer';
	var DAY = 86400000;

	// A consent plugin on the site (WP Consent API): the form's own cookies only with «preferences» consent.
	function allowed(category) {
		if (!cfg.consent) return true;
		return typeof window.wp_has_consent === 'function' && window.wp_has_consent(category);
	}

	function cookie(name) {
		var m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
		return m ? decodeURIComponent(m[1]) : null;
	}
	function store(get, value) {
		if (!get && !allowed('preferences')) return null;
		try {
			if (get) return window.localStorage.getItem(KEY) || cookie(KEY);
			window.localStorage.setItem(KEY, value);
		} catch (e) {}
		if (!get) document.cookie = KEY + '=' + value + '; path=/; max-age=' + 365 * 86400 + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
		return null;
	}

	// Only new visitors: never for logged-in customers, visitors who came from a Thenia email,
	// or a browser that ever ordered, logged in or signed up here (thenia_customer, set by the plugin).
	if (document.body && document.body.classList.contains('logged-in')) return;
	if (cookie('thenia_known') || cookie(KNOWN)) return;
	var last = Number(store(true));
	if (last && Date.now() - last < (Number(p.every_days) || 14) * DAY) return;

	var shown = false;

	function el(tag, style, text) {
		var e = document.createElement(tag);
		if (style) e.setAttribute('style', style);
		if (text != null) e.textContent = text;
		return e;
	}

	function show() {
		// Without «preferences» consent the form can't remember it was shown — so it isn't shown (never on every page).
		if (shown || !allowed('preferences')) return;
		shown = true;
		store(false, String(Date.now()));
		// 1.2.3: count the impression in Thenia (per day and device, nothing personal).
		try {
			if (cfg.shown && navigator.sendBeacon) {
				var mobile = window.matchMedia && window.matchMedia('(max-width: 767px)').matches;
				navigator.sendBeacon(cfg.shown, new Blob([JSON.stringify({ device: mobile ? 'mobile' : 'desktop' })], { type: 'application/json' }));
			}
		} catch (e) {}
		var c = p.colors || {};
		var overlay = el('div', 'position:fixed;inset:0;z-index:2147483000;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;padding:16px;box-sizing:border-box;');
		var card = el('div', 'position:relative;width:100%;max-width:400px;box-sizing:border-box;background:' + c.background + ';color:' + c.text + ';border-radius:16px;padding:28px 24px 22px;box-shadow:0 20px 50px rgba(0,0,0,.3);text-align:center;font-family:inherit;max-height:100%;overflow:auto;');
		card.setAttribute('role', 'dialog');
		card.setAttribute('aria-modal', 'true');
		card.setAttribute('aria-label', p.title);
		var close = el('button', 'position:absolute;top:8px;right:12px;font-size:24px;line-height:32px;opacity:.6;background:none;border:none;color:inherit;cursor:pointer;padding:0 4px;', '×');
		close.type = 'button';
		close.setAttribute('aria-label', cfg.labels.close);
		var title = el('h2', 'font-size:22px;font-weight:700;line-height:1.25;margin:0 0 8px;color:inherit;', p.title);
		var body = el('div');
		var text = el('p', 'font-size:15px;line-height:1.5;margin:0 0 16px;opacity:.85;', p.text);
		var form = el('form');
		form.noValidate = true;
		var input = 'display:block;width:100%;box-sizing:border-box;padding:12px;border:1px solid rgba(0,0,0,.2);border-radius:10px;font-size:16px;margin:0 0 10px;background:#fff;color:#111;';
		var name = null;
		if (p.ask_first_name) {
			name = el('input', input);
			name.type = 'text';
			name.placeholder = cfg.labels.name;
			name.autocomplete = 'given-name';
			form.appendChild(name);
		}
		var email = el('input', input);
		email.type = 'email';
		email.required = true;
		email.placeholder = cfg.labels.email;
		email.autocomplete = 'email';
		form.appendChild(email);
		// Honeypot: invisible to people, filled by bots.
		var trap = el('input', 'position:absolute;left:-9999px;width:1px;height:1px;opacity:0;');
		trap.tabIndex = -1;
		trap.name = 'website';
		trap.autocomplete = 'off';
		form.appendChild(trap);
		var consentLabel = el('label', 'display:flex;gap:8px;text-align:left;font-size:12px;line-height:1.4;margin:4px 0 14px;align-items:flex-start;cursor:pointer;');
		var consent = el('input', 'margin-top:2px;flex:none;');
		consent.type = 'checkbox';
		consent.required = true;
		consentLabel.appendChild(consent);
		consentLabel.appendChild(el('span', null, p.consent_text));
		form.appendChild(consentLabel);
		var button = el('button', 'display:block;width:100%;padding:13px;border:none;border-radius:10px;background:' + c.button + ';color:' + c.button_text + ';font-size:16px;font-weight:600;cursor:pointer;', p.button);
		button.type = 'submit';
		form.appendChild(button);
		var error = el('p', 'font-size:13px;margin:10px 0 0;color:#b91c1c;display:none;');
		form.appendChild(error);
		body.appendChild(text);
		body.appendChild(form);
		card.appendChild(close);
		card.appendChild(title);
		card.appendChild(body);
		overlay.appendChild(card);
		document.body.appendChild(overlay);
		(name || email).focus();

		function dismiss() {
			if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
			document.removeEventListener('keydown', onKey);
		}
		function onKey(e) {
			if (e.key === 'Escape') dismiss();
		}
		document.addEventListener('keydown', onKey);
		close.addEventListener('click', dismiss);
		overlay.addEventListener('click', function (e) {
			if (e.target === overlay) dismiss();
		});

		function answer(message) {
			body.innerHTML = '';
			body.appendChild(el('p', 'font-size:16px;line-height:1.5;margin:8px 0 4px;', message));
			// Signed up: never asked again on this browser (the plugin sets the same marker; this covers cached answers).
			store(false, String(Date.now() + 10 * 365 * DAY));
			if (allowed('preferences')) document.cookie = KNOWN + '=1; path=/; max-age=' + 2 * 365 * 86400 + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			error.style.display = 'none';
			var addr = (email.value || '').trim();
			if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(addr)) {
				email.focus();
				return;
			}
			if (!consent.checked) {
				consent.focus();
				consentLabel.style.outline = '2px solid ' + c.button;
				return;
			}
			button.disabled = true;
			button.style.opacity = '.6';
			fetch(cfg.endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ email: addr, first_name: name ? name.value : '', consent: true, website: trap.value, page: window.location.href })
			})
				.then(function (r) {
					return r.json().catch(function () {
						return {};
					});
				})
				.then(function (d) {
					var o = d && d.outcome;
					if (o === 'new') return answer(p.success_new);
					if (o === 'existing_customer') return answer(p.success_known);
					// A customer who had unsubscribed stays unsubscribed — just a thank-you.
					if (o === 'unsubscribed') return answer(cfg.labels.done);
					if (o === 'already_signed_up') return answer(p.success_already);
					if (o === 'pending') return answer(cfg.labels.thanks);
					throw new Error(o || 'error');
				})
				.catch(function () {
					button.disabled = false;
					button.style.opacity = '';
					error.textContent = cfg.labels.error;
					error.style.display = 'block';
				});
		});
	}

	setTimeout(show, (Number(p.delay_seconds) || 15) * 1000);
	// About to leave (desktop): the pointer leaves through the top of the window.
	document.addEventListener('mouseout', function (e) {
		if (!e.relatedTarget && e.clientY <= 0) show();
	});
})();
