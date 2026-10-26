/**
 * Hanzo storefront pixel for WooCommerce.
 *
 * Sends the nine storefront events to Hanzo's first-party event endpoint with
 * the store's publishable key. A page view is sent for every visitor, without
 * an identifier and without storing anything. Every other event, and the
 * anonymous id that ties a visit together, needs analytics consent, which is
 * read from the WP Consent API once a consent plugin declares its consent
 * type. With no consent plugin there is no consent. Global Privacy Control
 * withholds marketing and ads.
 */
(function () {
	'use strict';

	var cfg = window.hanzoPixel;
	if (!cfg || typeof cfg.key !== 'string' || cfg.key.indexOf('pk-') !== 0 || !cfg.endpoint) {
		return;
	}
	var wire = cfg.endpoint + '?ingest_key=' + encodeURIComponent(cfg.key);
	var page = cfg.page || { type: 'page' };
	var ANON = 'iam-anon-id';
	var SESSION = 'hanzo-session';
	var ENGINES = [
		['chatgpt.com', 'chatgpt'],
		['chat.openai.com', 'chatgpt'],
		['perplexity.ai', 'perplexity'],
		['gemini.google.com', 'gemini'],
		['copilot.microsoft.com', 'copilot'],
		['claude.ai', 'claude']
	];

	// uuid7 mints a time-ordered UUIDv7 (RFC 9562), the id shape the event
	// plane's session rollups admit.
	function uuid7() {
		var b = new Uint8Array(16);
		var i;
		if (window.crypto && window.crypto.getRandomValues) {
			window.crypto.getRandomValues(b);
		} else {
			for (i = 0; i < 16; i++) b[i] = (Math.random() * 256) | 0;
		}
		var t = Date.now();
		for (i = 5; i >= 0; i--) {
			b[i] = t % 256;
			t = Math.floor(t / 256);
		}
		b[6] = 0x70 | (b[6] & 0x0f);
		b[8] = 0x80 | (b[8] & 0x3f);
		var h = '';
		for (i = 0; i < 16; i++) {
			h += (b[i] + 0x100).toString(16).slice(1);
			if (i === 3 || i === 5 || i === 7 || i === 9) h += '-';
		}
		return h;
	}

	// grants reads the consent plugin's answer. Without a declared consent
	// type no plugin is deciding, and the default is no consent.
	function grants() {
		var g = { analytics: false, marketing: false, ads: false };
		if (typeof window.wp_has_consent !== 'function' || typeof window.wp_consent_type !== 'string' || !window.wp_consent_type) {
			return g;
		}
		g.analytics = !!window.wp_has_consent('statistics');
		g.marketing = !!window.wp_has_consent('marketing');
		g.ads = g.marketing;
		if (navigator.globalPrivacyControl === true) {
			g.marketing = false;
			g.ads = false;
		}
		return g;
	}

	function spelled(g) {
		return ['analytics', 'marketing', 'ads'].filter(function (k) { return g[k]; }).join(',');
	}

	function cookie(name) {
		var parts = document.cookie ? document.cookie.split(';') : [];
		for (var i = 0; i < parts.length; i++) {
			var eq = parts[i].indexOf('=');
			if (eq > 0 && parts[i].slice(0, eq).trim() === name) {
				return decodeURIComponent(parts[i].slice(eq + 1).trim());
			}
		}
		return '';
	}

	function store(name, value, age) {
		var secure = location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = name + '=' + encodeURIComponent(value) + '; Path=/; Max-Age=' + age + '; SameSite=Lax' + secure;
	}

	// anon is the visitor's first-party id, kept only with analytics consent.
	function anon() {
		var id = cookie(ANON);
		if (!/^[0-9a-f-]{36}$/.test(id)) id = uuid7();
		store(ANON, id, 63072000);
		return id;
	}

	function session() {
		var now = Date.now();
		var s = null;
		try {
			s = JSON.parse(window.sessionStorage.getItem(SESSION) || 'null');
		} catch (e) {}
		if (!s || typeof s.id !== 'string' || now - s.at > 1800000) s = { id: uuid7(), at: now };
		s.at = now;
		try {
			window.sessionStorage.setItem(SESSION, JSON.stringify(s));
		} catch (e) {}
		return s.id;
	}

	function forget() {
		if (cookie(ANON)) store(ANON, '', 0);
		try {
			window.sessionStorage.removeItem(SESSION);
		} catch (e) {}
	}

	function utm() {
		var q = new URLSearchParams(location.search);
		var o = {};
		['source', 'medium', 'campaign', 'term', 'content'].forEach(function (k) {
			var v = q.get('utm_' + k);
			if (v) o[k] = v.slice(0, 200);
		});
		return o;
	}

	// engine names the AI answer engine a visit came from, by referrer host or
	// by the utm_source an engine appends.
	function engine(ref, source) {
		var host = '';
		try {
			host = ref ? new URL(ref).hostname.toLowerCase() : '';
		} catch (e) {}
		var src = (source || '').toLowerCase();
		for (var i = 0; i < ENGINES.length; i++) {
			var d = ENGINES[i][0];
			if (host === d || host.slice(-d.length - 1) === '.' + d || src === d) return ENGINES[i][1];
		}
		return '';
	}

	var queue = [];
	var timer = null;
	var marks = utm();
	var source = engine(document.referrer, marks.source);

	function flush(beacon) {
		if (timer) {
			clearTimeout(timer);
			timer = null;
		}
		if (!queue.length) return;
		var body = JSON.stringify({ batch: queue });
		queue = [];
		if (beacon && navigator.sendBeacon) {
			try {
				if (navigator.sendBeacon(wire, new Blob([body], { type: 'text/plain' }))) return;
			} catch (e) {}
		}
		try {
			fetch(wire, { method: 'POST', keepalive: true, credentials: 'omit', headers: { 'content-type': 'text/plain' }, body: body }).catch(function () {});
		} catch (e) {}
	}

	// push sends one event. Without analytics consent only a page view goes,
	// and it carries no id.
	function push(name, props, extra) {
		var g = grants();
		if (name !== 'page_view' && !g.analytics) return false;
		var ev = {
			type: name === 'page_view' ? 'pageview' : 'event',
			messageId: uuid7(),
			timestamp: new Date().toISOString(),
			url: location.href,
			path: location.pathname,
			referrer: document.referrer || '',
			utm: marks,
			library: '@hanzo/woocommerce',
			libraryVersion: String(cfg.version || ''),
			properties: props || {}
		};
		if (name !== 'page_view') ev.event = name;
		if (g.analytics) {
			ev.anonymousId = anon();
			ev.distinctId = ev.anonymousId;
			ev.sessionId = session();
		}
		ev.properties.consent = spelled(g);
		if (source) ev.properties.ai = source;
		for (var k in extra || {}) ev[k] = extra[k];
		queue.push(ev);
		if (queue.length >= 20) flush(false);
		else if (!timer) timer = setTimeout(function () { flush(false); }, 2000);
		return true;
	}

	function money(v) {
		var n = parseFloat(v);
		return isFinite(n) ? n : undefined;
	}

	var sent = false;

	// extras sends the event this page stands for, and the cart changes the
	// server remembered from the last full page load, once consent allows.
	function extras() {
		if (sent || !grants().analytics) return;
		sent = true;
		var cur = page.currency || cfg.currency;
		switch (page.type) {
			case 'product':
				push('product_view', { sku: page.sku || '' }, { productId: page.id, revenue: money(page.price), currency: cur });
				break;
			case 'collection':
				push('collection_view', { collection: page.id });
				break;
			case 'search':
				push('search', { query: page.query || '' });
				break;
			case 'cart':
				push('cart_view', {}, { revenue: money(page.value), currency: cur });
				break;
			case 'checkout':
				push('checkout_start', {}, { revenue: money(page.value), currency: cur });
				break;
			case 'purchase':
				var seen = 'hanzo-purchase-' + page.id;
				try {
					if (window.sessionStorage.getItem(seen)) break;
					window.sessionStorage.setItem(seen, '1');
				} catch (e) {}
				push('purchase', { order: page.id, items: page.items }, { revenue: money(page.value), currency: cur });
				break;
		}
		(cfg.queued || []).forEach(function (q) {
			if (q.event === 'cart_add' || q.event === 'cart_remove') {
				push(q.event, {}, { productId: q.id, quantity: q.quantity });
			}
		});
	}

	function cart(name, button) {
		var id = '';
		var qty = 1;
		if (button && button.attr) {
			id = String(button.attr('data-product_id') || '');
			qty = parseInt(button.attr('data-quantity'), 10) || 1;
		}
		push(name, {}, id ? { productId: id, quantity: qty } : {});
	}

	push('page_view', {});
	extras();

	document.addEventListener('wp_listen_for_consent_change', function () {
		if (grants().analytics) extras();
		else forget();
	});
	document.addEventListener('wp_consent_type_defined', extras);

	if (window.jQuery) {
		window.jQuery(document.body).on('added_to_cart', function (e, fragments, hash, button) { cart('cart_add', button); });
		window.jQuery(document.body).on('removed_from_cart', function (e, fragments, hash, button) { cart('cart_remove', button); });
	}
	document.body.addEventListener('wc-blocks_added_to_cart', function () { cart('cart_add'); });
	document.body.addEventListener('wc-blocks_removed_from_cart', function () { cart('cart_remove'); });

	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') flush(true);
	});
	window.addEventListener('pagehide', function () { flush(true); });
})();
