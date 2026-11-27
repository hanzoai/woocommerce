<?php
/**
 * Plugin Name:          Hanzo
 * Plugin URI:           https://hanzo.ai/
 * Description:          Marketing, analytics, insights, SEO and AEO for WooCommerce stores. Syncs the catalog, customers and orders to your Hanzo org after you opt in.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Hanzo AI
 * Author URI:           https://hanzo.ai/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          hanzo
 * Domain Path:          /languages
 * WC requires at least: 8.9
 * WC tested up to:      11.3
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-vault.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-client.php';
require_once __DIR__ . '/includes/class-shape.php';
require_once __DIR__ . '/includes/class-apply.php';
require_once __DIR__ . '/includes/class-sync.php';
require_once __DIR__ . '/includes/class-consent.php';
require_once __DIR__ . '/includes/class-privacy.php';
require_once __DIR__ . '/includes/class-pixel.php';
require_once __DIR__ . '/includes/class-schema.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-plugin.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', FILE, true );
		}
	}
);

register_deactivation_hook( FILE, array( Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
