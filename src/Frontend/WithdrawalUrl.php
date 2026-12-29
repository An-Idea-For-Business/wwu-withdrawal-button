<?php
/**
 * Viewer-aware withdrawal-form URL builder (single source of truth).
 *
 * Every surface that links to the withdrawal form — the My Account button, the
 * [webwakeupwdb_button] / [webwakeupwdb_form] shortcodes, the Gutenberg block, and the
 * eligible-orders list — must build the destination the same way:
 *
 *   - WooCommerce owners go to the owner-verified My Account endpoint.
 *   - Guests (no account) would be bounced to the login screen by
 *     wc_get_account_endpoint_url(), so they are routed to the PUBLIC form page
 *     carrying the order reference + verified key or access token — the same
 *     pre-authenticated link the order-confirmation email uses (OrderEmailLink),
 *     so they reach the form with no login.
 *
 * Centralising this here prevents the drift that left the shortcode/list still
 * pointing guests at the login screen after the My Account button was fixed.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the withdrawal-form URL for the current viewer.
 */
final class WithdrawalUrl {

	/**
	 * Resolve the withdrawal-form URL for the current viewer.
	 *
	 * @param string      $order_ref    Order reference.
	 * @param string|null $order_key    Verified key. Null permits the native WooCommerce lookup.
	 * @param string      $platform     Adapter that verified the order. Empty for legacy WooCommerce callers.
	 * @param string      $access_token Verified guest lookup token.
	 * @return string
	 */
	public static function resolve( string $order_ref, ?string $order_key = null, string $platform = '', string $access_token = '' ): string {
		$woo   = '' === $platform || 'woocommerce' === $platform;
		$proof = '' !== $access_token || ( '' !== $platform && '' !== (string) $order_key );
		if ( $woo && is_user_logged_in() && ! $proof ) {
			return self::account_url( $order_ref );
		}

		$page = self::public_page_url();
		if ( '' === $page ) {
			return self::account_url( $order_ref );
		}

		$args = array( 'webwakeupwdb_order' => rawurlencode( $order_ref ) );
		if ( '' !== $access_token ) {
			$args['access_token'] = rawurlencode( $access_token );
		} elseif ( null !== $order_key && '' !== $order_key ) {
			$args['key'] = rawurlencode( $order_key );
		} elseif ( $woo ) {
			$key = self::woocommerce_order_key( $order_ref );
			if ( '' !== $key ) {
				$args['key'] = rawurlencode( $key );
			}
		}

		return add_query_arg( $args, $page );
	}

	/**
	 * URL of the public withdrawal page (the "public form page" setting), or ''.
	 *
	 * @return string
	 */
	public static function public_page_url(): string {
		$page_id = (int) ( Settings::main()['public_form_page_id'] ?? 0 );
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			return '';
		}
		$url = get_permalink( $page_id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The owner-verified My Account endpoint URL for an order.
	 *
	 * @param string $order_ref Order reference.
	 * @return string
	 */
	private static function account_url( string $order_ref ): string {
		$slug = sanitize_title( (string) ( Settings::main()['endpoint_slug'] ?? 'wwu-withdrawal' ) );
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			return add_query_arg( 'webwakeupwdb_order', rawurlencode( $order_ref ), wc_get_account_endpoint_url( $slug ) );
		}
		return add_query_arg( 'webwakeupwdb_order', rawurlencode( $order_ref ) );
	}

	/**
	 * Look up the WooCommerce order key (guest pre-authentication token).
	 *
	 * @param string $order_ref Order reference (WooCommerce order ID).
	 * @return string Empty string when this is not a resolvable WooCommerce order.
	 */
	private static function woocommerce_order_key( string $order_ref ): string {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return '';
		}
		$order = wc_get_order( $order_ref );
		return $order instanceof \WC_Order ? (string) $order->get_order_key() : '';
	}
}
