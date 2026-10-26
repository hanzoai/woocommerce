<?php
/**
 * Schema: Product JSON-LD where nothing else emits it.
 *
 * @package Hanzo
 */

namespace Hanzo;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce prints Product structured data on single product pages, and SEO
 * plugins replace it with their own. A page carrying two Product entities
 * confuses search engines, so this emits one only when the merchant turned it
 * on, WooCommerce's generator is unhooked and no known SEO plugin with a
 * Product graph is active. The `hanzo_schema` filter overrides the decision.
 * The offer uses the same price and availability the catalog sync sends.
 */
final class Schema {

	/**
	 * Registers the footer output.
	 */
	public static function hooks(): void {
		add_action( 'wp_footer', array( self::class, 'emit' ), 20 );
	}

	/**
	 * Whether another component already emits Product JSON-LD here.
	 */
	public static function taken(): bool {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( $wc && isset( $wc->structured_data ) && false !== has_action( 'woocommerce_single_product_summary', array( $wc->structured_data, 'generate_product_data' ) ) ) {
			return true;
		}
		foreach ( array( 'WPSEO_WOO_VERSION', 'RANK_MATH_VERSION', 'AIOSEO_VERSION', 'SEOPRESS_VERSION', 'BSF_AIOSRS_PRO_VER' ) as $c ) {
			if ( defined( $c ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prints the JSON-LD on a single product page.
	 */
	public static function emit(): void {
		if ( ! Settings::opted() || ! Settings::on( Settings::SCHEMA ) || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		if ( ! apply_filters( 'hanzo_schema', ! self::taken() ) ) {
			return;
		}
		$p = wc_get_product( get_queried_object_id() );
		if ( ! $p ) {
			return;
		}
		$image = wp_get_attachment_image_url( (int) $p->get_image_id(), 'full' );
		$data  = self::product(
			$p,
			get_woocommerce_currency(),
			$image ? $image : '',
			wp_strip_all_tags( (string) ( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ) )
		);
		wp_print_inline_script_tag(
			(string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			array( 'type' => 'application/ld+json' )
		);
	}

	/**
	 * The schema.org Product for one product. Pure.
	 *
	 * @param object $p           WC_Product.
	 * @param string $currency    Store currency.
	 * @param string $image       Main image URL or ''.
	 * @param string $description Plain-text description.
	 * @return array<string,mixed>
	 */
	public static function product( object $p, string $currency, string $image, string $description ): array {
		$stock = array(
			'instock'     => 'https://schema.org/InStock',
			'outofstock'  => 'https://schema.org/OutOfStock',
			'onbackorder' => 'https://schema.org/BackOrder',
		);
		$url   = (string) $p->get_permalink();
		$out   = array(
			'@context' => 'https://schema.org/',
			'@type'    => 'Product',
			'@id'      => $url . '#product',
			'name'     => (string) $p->get_name(),
			'url'      => $url,
		);
		if ( '' !== (string) $p->get_sku() ) {
			$out['sku'] = (string) $p->get_sku();
		}
		if ( method_exists( $p, 'get_global_unique_id' ) && '' !== (string) $p->get_global_unique_id() ) {
			$out['gtin'] = (string) $p->get_global_unique_id();
		}
		if ( '' !== $image ) {
			$out['image'] = $image;
		}
		if ( '' !== $description ) {
			$out['description'] = mb_substr( $description, 0, 5000 );
		}
		$availability = $stock[ (string) $p->get_stock_status() ] ?? 'https://schema.org/InStock';
		if ( $p->is_type( 'variable' ) ) {
			$low  = (string) $p->get_variation_price( 'min' );
			$high = (string) $p->get_variation_price( 'max' );
			if ( '' !== $low ) {
				$out['offers'] = array(
					'@type'         => 'AggregateOffer',
					'lowPrice'      => $low,
					'highPrice'     => '' !== $high ? $high : $low,
					'offerCount'    => count( (array) $p->get_children() ),
					'priceCurrency' => $currency,
					'availability'  => $availability,
				);
			}
		} elseif ( '' !== (string) $p->get_price() ) {
			$out['offers'] = array(
				'@type'         => 'Offer',
				'price'         => (string) $p->get_price(),
				'priceCurrency' => $currency,
				'availability'  => $availability,
				'url'           => $url,
			);
		}
		return $out;
	}
}
