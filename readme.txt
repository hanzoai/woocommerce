=== Hanzo ===
Contributors: hanzoai
Tags: woocommerce, marketing, analytics, seo, structured data
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Marketing, analytics, insights, SEO and AEO for WooCommerce, run by Hanzo from a synced copy of your store.

== Description ==

Hanzo keeps a copy of your catalog, customers and orders in your Hanzo org and runs marketing, analytics, insights, SEO and AEO on it. Your store stays on WooCommerce; nothing in it is changed except the optional checkout opt-in box and product structured data you turn on yourself.

* **Sync.** Product, customer and order changes are sent to Hanzo in signed batches by an Action Scheduler job. A nightly job sends everything again so the copy always converges. Deletes and privacy erase requests are forwarded.
* **Marketing consent.** An optional unchecked "Email me news and offers" box at checkout (block and classic checkout). Hanzo sends marketing only to customers who ticked it.
* **Storefront analytics.** An optional pixel, shipped inside this plugin, records anonymous page views for every visitor, and product views, collection views, searches, cart adds and removes, cart views, checkout starts and purchases only from visitors who gave analytics consent through a consent plugin that supports the WP Consent API. Visits from AI answer engines (ChatGPT, Perplexity, Gemini, Copilot, Claude) are labelled.
* **Structured data.** Optional Product JSON-LD on product pages, printed only when neither WooCommerce nor your SEO plugin prints it already.

The plugin makes no external call until a store manager agrees on the WooCommerce > Hanzo screen.

== External services ==

This plugin connects to the Hanzo API at https://api.hanzo.ai, operated by Hanzo AI. A Hanzo account is required.

* **When you click Connect:** your store's shop id (a random UUID the plugin creates), domain, currency, locale and time zone are sent to `https://api.hanzo.ai/v1/source/woocommerce/connect` with your Hanzo API key, so Hanzo can link the store to your org.
* **While connected:** products and variations (id, name, type, status, link, SKU, GTIN, prices, stock, image URLs, dates), customers (id, email address, account dates, marketing consent and when it was given) and orders (id, number, status, currency, totals, line items, coupon codes, refunds, dates, and the billing email of guest orders) are sent to `https://api.hanzo.ai/v1/source/woocommerce/ingest` whenever they change and once a night. Names, addresses and phone numbers are not sent. When a record is deleted, or an erase request is confirmed under Tools > Erase Personal Data, its id is sent so Hanzo removes or redacts it. When the plugin is deactivated or you click Disconnect, Hanzo is told to stop.
* **If you turn on storefront analytics:** visitors' browsers send events to `https://api.hanzo.ai/v1/event` with your publishable key. Every visitor: the page URL, referrer and UTM tags of each page view, with no identifier. Visitors who gave analytics consent: also product, collection, search, cart, checkout and purchase events, with a random first-party id kept in the `iam-anon-id` cookie and a session id kept in session storage.

Terms of Service: https://hanzo.ai/terms
Privacy Policy: https://hanzo.ai/privacy

== Installation ==

1. Install and activate WooCommerce 8.9 or later, then this plugin.
2. Go to WooCommerce > Hanzo, read what will be sent, and click "I agree".
3. In the Hanzo console (https://hanzo.ai), create an API key for your org and paste it. To keep it out of the database, define `HANZO_API_KEY` in `wp-config.php` instead.
4. Click Connect. The first full sync is scheduled immediately.
5. Optional: paste a publishable key (`pk-…`) from the console and turn on storefront analytics, the checkout opt-in box, or product structured data.

== Frequently Asked Questions ==

= Does the plugin call Hanzo before I agree? =

No. Until a store manager clicks "I agree" on the WooCommerce > Hanzo screen, no request leaves your site.

= How is my API key stored? =

Encrypted with libsodium under a key derived from the authentication salts in your `wp-config.php`, so a database dump or backup alone does not reveal it. Defining `HANZO_API_KEY` in `wp-config.php` keeps it out of the database entirely. The key is never shown again after you save it.

= Does storefront analytics need a cookie banner? =

Without a consent plugin that supports the WP Consent API, the pixel sends only anonymous page views, sets no cookie and stores nothing. With one, it follows the visitor's analytics choice.

= Is it compatible with High-Performance Order Storage? =

Yes. The plugin reads orders only through WooCommerce's CRUD and query APIs and declares HPOS compatibility.

= Which WooCommerce webhooks does it use? =

None. Changes are picked up from WooCommerce's own hooks and the nightly job, so a failed delivery never disables anything.

== Privacy ==

The plugin adds a suggested section to Settings > Privacy and registers a personal data exporter and eraser. Uninstalling removes every setting the plugin stored; checkout opt-in answers stay on their orders and customers as part of your records.

== Changelog ==

= 0.1.0 =
* First release: opt-in, connect, signed sync, checkout opt-in, storefront analytics, Product JSON-LD, privacy exporter and eraser.
