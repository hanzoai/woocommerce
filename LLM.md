# hanzo/woocommerce

WordPress plugin `hanzo` (slug and text domain), GPL-2.0-or-later, PHP 8.1+,
WP 6.5+ (`Requires Plugins: woocommerce`), WooCommerce 8.9+, HPOS and
cart/checkout blocks compatibility declared in `hanzo.php`. No Composer runtime
dependencies. Server side: `source/woocommerce` in hanzoai/commerce (its LLM.md
section "WooCommerce source" is the wire spec).

## Layout

| File | Class | Job |
|---|---|---|
| `hanzo.php` | — | headers, requires, HPOS declaration, deactivation hook |
| `includes/class-plugin.php` | `Plugin` | boot on `plugins_loaded` when WooCommerce is present |
| `includes/class-settings.php` | `Settings` | every option name and accessor |
| `includes/class-vault.php` | `Vault` | sodium secretbox under BLAKE2b(`wp_salt('auth')`) |
| `includes/class-client.php` | `Client` | `hanzo_base` origin rule, `sign`, `connect`, `send` |
| `includes/class-shape.php` | `Shape` | pure: CRUD objects to REST v3 arrays |
| `includes/class-sync.php` | `Sync` | hooks, Action Scheduler jobs, cursors, lock |
| `includes/class-consent.php` | `Consent` | checkout opt-in (blocks field `hanzo/marketing` + classic box) |
| `includes/class-privacy.php` | `Privacy` | exporter, eraser (prepended), policy text |
| `includes/class-pixel.php` | `Pixel` | enqueue `assets/pixel.js`, page context, cart events in WC session |
| `includes/class-schema.php` | `Schema` | Product JSON-LD when nothing else prints it |
| `includes/class-admin.php` | `Admin` | WooCommerce > Hanzo; admin-post actions, cap + nonce each |

## Rules the code keeps

- No external call before `hanzo_optin` is set by a store manager.
- Every admin-post action: `current_user_can('manage_woocommerce')` then
  `check_admin_referer('hanzo_<action>')`. Notices print fixed text by code.
- The API key is never echoed; `HANZO_API_KEY` in wp-config.php overrides the
  option. 401/403/409 are recorded as `denied` and not retried.
- Sync is cursor-based on modified time (customers: the plugin's
  `hanzo_changed` user meta, full walk by id when the cursor is zero). The
  nightly reconcile is the convergence guarantee. Delivery id = sha256(topic,
  body), so retries dedupe and changed content never does.
- Consent mapping: meta `_wc_other/hanzo/marketing` "1"/"0" plus
  `hanzo_consent_at`; guests are `guest:<order id>`, which is also the erase key.
- Pixel: page view for everyone with no id and no storage; the other eight
  events only when `wp_consent_type` is declared and
  `wp_has_consent('statistics')`; GPC drops marketing/ads; v7 ids in cookie
  `iam-anon-id`.

## Tests

`tests/*Test.php` (PHPUnit 11, pure classes with `tests/fakes.php`),
`tests/pixel.test.mjs` (node:test, fake browser). `tests/golden/*.json` must
match commerce `source/woocommerce/testdata/plugin/*.json`.
