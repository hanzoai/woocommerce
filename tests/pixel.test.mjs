// Runs assets/pixel.js against a fake browser and reads what it would send.
// node --test tests/pixel.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../assets/pixel.js', import.meta.url), 'utf8');

function browser({ page, consent, type, gpc, queued, key } = {}) {
	const sent = [];
	const listeners = {};
	const cookies = {};
	const storage = new Map();
	const document = {
		referrer: 'https://chatgpt.com/',
		visibilityState: 'visible',
		get cookie() {
			return Object.entries(cookies).map(([k, v]) => k + '=' + v).join('; ');
		},
		set cookie(v) {
			const [pair, ...attrs] = v.split(';');
			const [k, val] = pair.split('=');
			if (attrs.some((a) => a.trim() === 'Max-Age=0')) delete cookies[k.trim()];
			else cookies[k.trim()] = val;
		},
		addEventListener(name, fn) {
			(listeners[name] ||= []).push(fn);
		},
		body: { addEventListener(name, fn) { (listeners[name] ||= []).push(fn); } }
	};
	const window = {
		hanzoPixel: {
			endpoint: 'https://api.hanzo.ai/v1/event',
			key: key === undefined ? 'pk-live-test1234' : key,
			currency: 'USD',
			version: '0.1.0',
			page: page || { type: 'page' },
			queued: queued || []
		},
		crypto: { getRandomValues: (b) => { for (let i = 0; i < b.length; i++) b[i] = i * 7; return b; } },
		sessionStorage: {
			getItem: (k) => (storage.has(k) ? storage.get(k) : null),
			setItem: (k, v) => storage.set(k, String(v)),
			removeItem: (k) => storage.delete(k)
		},
		addEventListener(name, fn) { (listeners[name] ||= []).push(fn); }
	};
	if (consent) {
		window.wp_has_consent = (c) => !!consent[c];
	}
	if (type !== undefined) window.wp_consent_type = type;
	const navigator = {
		globalPrivacyControl: !!gpc,
		sendBeacon: (url, blob) => { sent.push({ url, body: blob }); return true; }
	};
	class Blob {
		constructor(parts) { this.text = parts.join(''); }
	}
	const ctx = {
		window, document, navigator, Blob, URL, URLSearchParams, JSON, Date, Math,
		location: { href: 'https://shop.example.com/product/mug/?utm_source=news', pathname: '/product/mug/', search: '?utm_source=news', protocol: 'https:' },
		setTimeout: () => 1, clearTimeout: () => {},
		fetch: () => Promise.resolve()
	};
	vm.createContext(ctx);
	vm.runInContext(source, ctx);
	return {
		flush() {
			(listeners.pagehide || []).forEach((fn) => fn());
			return sent.flatMap((s) => JSON.parse(s.body.text).batch.map((e) => ({ ...e, url: s.url })));
		},
		emit(name) { (listeners[name] || []).forEach((fn) => fn({ detail: {} })); },
		window, cookies
	};
}

const product = { type: 'product', id: '42', sku: 'MUG', price: '12.00' };

test('no consent plugin: one anonymous page view and nothing stored', () => {
	const b = browser({ page: product, queued: [{ event: 'cart_add', id: '42', quantity: 1 }] });
	const events = b.flush();
	assert.equal(events.length, 1);
	assert.equal(events[0].type, 'pageview');
	assert.equal(events[0].anonymousId, undefined);
	assert.equal(events[0].sessionId, undefined);
	assert.equal(events[0].properties.consent, '');
	assert.deepEqual(Object.keys(b.cookies), []);
	assert.ok(events[0].url.endsWith('/v1/event?ingest_key=pk-live-test1234'));
});

test('consent API present but no consent type declared: no consent', () => {
	const b = browser({ page: product, consent: { statistics: true } });
	assert.equal(b.flush().length, 1);
});

test('consent API with an empty consent type: no consent', () => {
	assert.equal(browser({ page: product, consent: { statistics: true }, type: '' }).flush().length, 1);
});

test('consent denied: only the anonymous page view', () => {
	const b = browser({ page: product, consent: { statistics: false }, type: 'optin' });
	const events = b.flush();
	assert.equal(events.length, 1);
	assert.equal(events[0].anonymousId, undefined);
});

test('analytics consent: the page event, queued cart events and a v7 id', () => {
	const b = browser({ page: product, consent: { statistics: true }, type: 'optin', queued: [{ event: 'cart_add', id: '42', quantity: 2 }] });
	const events = b.flush();
	assert.deepEqual(events.map((e) => e.event || e.type), ['pageview', 'product_view', 'cart_add']);
	const view = events[1];
	assert.equal(view.productId, '42');
	assert.equal(view.revenue, 12);
	assert.equal(view.properties.consent, 'analytics');
	assert.equal(view.properties.ai, 'chatgpt');
	assert.equal(view.utm.source, 'news');
	assert.match(view.anonymousId, /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
	assert.equal(events[2].quantity, 2);
	assert.ok(b.cookies['iam-anon-id']);
});

test('consent given later sends the page event then; withdrawing forgets the id', () => {
	const consent = { statistics: false };
	const b = browser({ page: { type: 'search', query: 'mug' }, consent, type: 'optin' });
	consent.statistics = true;
	b.emit('wp_listen_for_consent_change');
	const events = b.flush();
	assert.deepEqual(events.map((e) => e.event || e.type), ['pageview', 'search']);
	assert.equal(events[1].properties.query, 'mug');
	consent.statistics = false;
	b.emit('wp_listen_for_consent_change');
	assert.deepEqual(Object.keys(b.cookies), []);
});

test('global privacy control withholds marketing and ads, not analytics', () => {
	const b = browser({ page: product, consent: { statistics: true, marketing: true }, type: 'optin', gpc: true });
	const events = b.flush();
	assert.equal(events[1].properties.consent, 'analytics');
});

test('purchase carries the order and its value', () => {
	const page = { type: 'purchase', id: '1027', value: '29.35', currency: 'USD', items: 3 };
	const b = browser({ page, consent: { statistics: true }, type: 'optin' });
	const events = b.flush();
	const buy = events.find((e) => e.event === 'purchase');
	assert.equal(buy.revenue, 29.35);
	assert.equal(buy.properties.order, '1027');
});

test('anything but a publishable key sends nothing', () => {
	for (const key of ['sk-live-x', 'hk-123', '']) {
		assert.deepEqual(browser({ key, page: product, consent: { statistics: true }, type: 'optin' }).flush(), []);
	}
});
