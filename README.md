# Hanzo for WooCommerce

WordPress plugin `hanzo`: syncs a WooCommerce store's catalog, customers and
orders to the merchant's Hanzo org, and adds an optional checkout opt-in,
storefront pixel and Product JSON-LD. The server side is `source/woocommerce`
in [hanzoai/commerce](https://github.com/hanzoai/commerce); this plugin has no
server of its own. `readme.txt` is the WordPress.org listing and the
external-services disclosure.

## How it works

1. A store manager opens WooCommerce > Hanzo and agrees. Nothing is sent before.
2. They paste an org API key from the Hanzo console (or define `HANZO_API_KEY`
   in `wp-config.php`) and click Connect: `POST /v1/source/woocommerce/connect`
   binds the shop id (a UUID the plugin mints) to the key's org and returns a
   per-connection secret.
3. Product, variation, order and customer hooks enqueue one Action Scheduler
   job, `hanzo_push`. It walks each kind by modified time from a stored cursor
   through `wc_get_products`, `wc_get_orders` and `WP_User_Query` +
   `WC_Customer`, and posts pages of 50 REST v3 objects to
   `POST /v1/source/woocommerce/ingest`, signed:

   ```
   Authorization: Bearer <API key>
   X-Hanzo-Shop: <shop id>
   X-Hanzo-Topic: product.updated | customer.updated | order.updated | *.deleted | customer.erased | shop.removed
   X-Hanzo-Delivery: sha256(topic "\n" body)
   X-Hanzo-Signature: t=<unix>,v1=hex(HMAC-SHA256(secret, t "\n" shop "\n" topic "\n" delivery "\n" body))
   ```

4. `hanzo_reconcile` runs nightly and walks everything again. Deletes
   (`hanzo_gone`) and erasures (`hanzo_erase`) are their own jobs carrying an id.
   Deactivation and Disconnect send `shop.removed`.
5. The pixel (`assets/pixel.js`, no dependencies) posts to `/v1/event` with the
   publishable key. Page views go for everyone without an id; the other eight
   events need analytics consent from the WP Consent API.

WooCommerce webhooks are not used.

## Settings

| Option | Holds |
|---|---|
| `hanzo_optin` | who agreed and when |
| `hanzo_key`, `hanzo_secret` | API key and connection secret, sealed with libsodium secretbox under a key derived from `wp_salt('auth')` |
| `hanzo_shop` | shop id |
| `hanzo_pk` | publishable key (public by design) |
| `hanzo_pixel`, `hanzo_ask`, `hanzo_schema` | storefront toggles, off by default |
| `hanzo_cursor`, `hanzo_status`, `hanzo_lock` | sync state |

Filter `hanzo_base` changes the API origin; anything but a bare `https://host[:port]`
falls back to `https://api.hanzo.ai`, and requests go through
`wp_safe_remote_post` with redirects off. Filter `hanzo_schema` forces the
JSON-LD decision.

## Registration

KMS: none. WooCommerce has no platform app, client id or webhook secret; the
only secret is the per-shop one Hanzo seals at connect.

- **WordPress.org**: create the `hanzoai` account named in `Contributors`,
  submit the zip at https://wordpress.org/plugins/developers/add/, then commit
  `trunk/` and `tags/<version>/` to the SVN repository WordPress.org assigns.
  `Stable tag` in `readme.txt` must name the tag.
- **Woo Marketplace** (optional): a plugin for an externally billed service
  cannot use the standard paid Marketplace license; list it free under a
  partnership agreement, or bill through Woo's Billing API.

## Tests

```
php -l <file>                      # every PHP file
phpcs                              # WPCS 3, reads phpcs.xml.dist
phpunit --bootstrap tests/bootstrap.php tests
node --test tests/pixel.test.mjs   # Node 20+
```

`tests/golden/*.json` is the shaped output; commerce's
`source/woocommerce/testdata/plugin` holds the same files and normalizes them.
Regenerate both together when the shape changes.
