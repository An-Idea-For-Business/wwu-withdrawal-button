<?php
/**
 * WooCommerce BLOCK Checkout (Store API) capture of the exemption consent.
 *
 * The classic-checkout path lives in {@see WooCheckoutConsent} (it uses the
 * shortcode-checkout hooks, which do NOT fire on the block checkout). This class
 * is the block-checkout counterpart, built on the official, verified
 * **Additional Checkout Fields API** (pure PHP, no JS build — WooCommerce 9.9.0+):
 *
 *  - register a required `checkbox` field (location `order`) per CONDITIONAL reason,
 *    gated by a JSON-Schema `required`/`hidden` on `cart.items` so it only appears,
 *    and is only required, when the cart contains a product tagged under that reason
 *    (product-ID gating — the document object exposes product IDs, not categories);
 *  - WooCommerce validates the required field SERVER-SIDE on the Store API request
 *    (a tampered client cannot bypass it) and persists it to order meta
 *    `_wc_other/webwakeupwdb/<name>` automatically;
 *  - on `woocommerce_store_api_checkout_order_processed` we read those values, build
 *    the canonical `_webwakeupwdb_consent` entries (re-deriving the order's conditional
 *    items via the verified order path, which DOES resolve categories), send the
 *    durable-medium confirmation and append the PII-free immutable-log event —
 *    reusing {@see WooCheckoutConsent::build_consent_entries} + {@see ExemptionConfirmation}.
 *
 * Classic and block checkouts are mutually exclusive per order, and both paths share
 * the `_webwakeupwdb_consent`/`consent_logged` order meta + the idempotency guard, so there
 * is never a double capture. If the API is unavailable (WC < 9.9 or shortcode
 * checkout) this class no-ops and the classic path / fail-safe applies.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 *
 * @see docs/analysis/webwakeupwdb-fluentcart-hooks-ANALYSIS.md (cross-platform capture notes)
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Domain\ConsentText;
use WebWakeUpWdb\WithdrawalButton\Domain\ExceptionTypes;
use WebWakeUpWdb\WithdrawalButton\Domain\ExemptionResolver;
use WebWakeUpWdb\WithdrawalButton\Mail\ExemptionConfirmation;
use WebWakeUpWdb\WithdrawalButton\Security\ClientInfo;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block-checkout consent capture (WooCommerce Additional Checkout Fields API).
 */
final class WooBlockCheckoutConsent {

	/**
	 * Field-id namespace (Additional Checkout Fields require `namespace/name`).
	 *
	 * @var string
	 */
	private const NS = 'webwakeupwdb';

	/**
	 * Transient caching the conditional reason → product-id map (bounded query).
	 *
	 * @var string
	 */
	private const CACHE = 'webwakeupwdb_conditional_product_ids_v2';

	/**
	 * Store API cart extension namespace.
	 *
	 * @var string
	 */
	private const EXT_NS = 'webwakeupwdb';

	/**
	 * Max product ids enumerated into a field's JSON Schema (DoS / payload guard).
	 *
	 * @var int
	 */
	private const MAX_IDS = 1000;

	/**
	 * Register hooks. No-op when the Additional Checkout Fields API (with the
	 * conditional JSON-Schema support, WC 9.9.0+) is unavailable.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9.0', '<' ) ) {
			return; // Conditional (hidden/required) JSON Schema needs WC 9.9.0+.
		}
		add_action( 'woocommerce_init', array( $this, 'register_cart_extension' ), 5 );
		add_action( 'woocommerce_init', array( $this, 'register_fields' ) );
		// The gated ids (including variations of tagged parents and category members) are
		// cached for an hour: drop the cache when the catalogue changes so a new variation
		// is asked for the acknowledgement at once.
		foreach ( array( 'save_post_product', 'save_post_product_variation', 'deleted_post', 'trashed_post', 'untrashed_post', 'set_object_terms' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush_cache' ) );
		}
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture' ), 20, 1 );
	}

	/**
	 * Expose whether the cart is a subscription renewal to the checkout-field rules.
	 *
	 * The conditional-field JSON Schema can only see the cart document, which does not
	 * carry the cart items' private data; the Store API cart `extensions` can. A renewal
	 * is not a new contract, so it must not ask for the acknowledgement.
	 *
	 * @return void
	 */
	public function register_cart_extension(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		try {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => 'cart',
					'namespace'       => self::EXT_NS,
					'data_callback'   => array( self::class, 'cart_extension_data' ),
					'schema_callback' => static function (): array {
						return array(
							'is_renewal' => array(
								'description' => __( 'Whether the cart is a subscription renewal.', 'wwu-withdrawal-button' ),
								'type'        => 'boolean',
								'context'     => array( 'view', 'edit' ),
								'readonly'    => true,
							),
						);
					},
					'schema_type'     => ARRAY_A,
				)
			);
		} catch ( \Throwable $e ) {
			unset( $e ); // Already registered or Store API unavailable: the field simply keeps its id-based gating.
		}
	}

	/**
	 * Store API cart extension data.
	 *
	 * @return array{is_renewal:bool}
	 */
	public static function cart_extension_data(): array {
		$renewal = false;
		if ( function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if ( is_array( $cart_item ) && isset( $cart_item['subscription_renewal'] ) ) {
					$renewal = true;
					break;
				}
			}
		}
		return array( 'is_renewal' => $renewal );
	}

	/**
	 * Register one conditional, required acknowledgement checkbox per conditional
	 * reason that has tagged products. The field is shown + required only when the
	 * cart contains one of those products (JSON Schema on `cart.items`).
	 *
	 * @return void
	 */
	public function register_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		foreach ( $this->conditional_reason_product_ids() as $reason => $pids ) {
			$pids = array_values( array_unique( array_map( 'intval', (array) $pids ) ) );
			if ( empty( $pids ) ) {
				continue;
			}
			$text = ConsentText::for_reason( (string) $reason );
			if ( '' === $text ) {
				continue;
			}

			$enum         = array_slice( $pids, 0, self::MAX_IDS );
			$contains     = $this->cart_items_contains_schema( $enum, false );
			$not_contains = $this->cart_items_contains_schema( $enum, true );
			// Required only when the cart holds a tagged product AND is not a renewal; hidden otherwise.
			$required = array( 'allOf' => array( $contains, $this->cart_renewal_schema( false ) ) );
			$hidden   = array( 'anyOf' => array( $not_contains, $this->cart_renewal_schema( true ) ) );

			woocommerce_register_additional_checkout_field(
				array(
					'id'            => self::NS . '/' . $this->field_name( (string) $reason ),
					'label'         => $text,
					'location'      => 'order',
					'type'          => 'checkbox',
					'required'      => $required, // required when the cart holds a tagged product and is not a renewal.
					'hidden'        => $hidden,   // hidden otherwise.
					'error_message' => __( 'Please confirm the required acknowledgement to proceed.', 'wwu-withdrawal-button' ),
				)
			);
		}
	}

	/**
	 * Capture the consent onto the order created via the Store API.
	 *
	 * @param mixed $order WC_Order created by the block checkout.
	 * @return void
	 */
	public function capture( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$order_id = (int) $order->get_id();
		if ( $order_id <= 0 ) {
			return;
		}
		// Shared idempotency guard with the classic path.
		if ( '' !== (string) $order->get_meta( WEBWAKEUPWDB_META_PREFIX . 'consent_logged' ) ) {
			return;
		}

		$adapter = Services::instance()->platforms->get( 'woocommerce' );
		if ( null === $adapter ) {
			return;
		}
		$normalized = $adapter->get_order( (string) $order_id );
		if ( null === $normalized || $normalized->is_renewal ) {
			return; // A renewal is not a new contract: no request / consent is recorded.
		}

		// Re-derive the order's conditional-exempt items (this path DOES resolve
		// categories, so it is authoritative even where the field gating was by id).
		$map = array();
		foreach ( (array) $normalized->items as $item ) {
			$item   = (array) $item;
			$pid    = (int) ( $item['product_id'] ?? 0 );
			$cats   = array_map( 'intval', (array) ( $item['category_ids'] ?? array() ) );
			$parent = (int) ( $item['parent_id'] ?? 0 );
			$reason = ExemptionResolver::reason_for( $pid, $cats, $parent );
			if ( null !== $reason && ExceptionTypes::is_conditional( $reason ) ) {
				$map[ $reason ][] = $pid;
			}
		}
		if ( empty( $map ) ) {
			return;
		}

		// Read the Additional Checkout Field values WooCommerce saved to order meta.
		$posted = array();
		foreach ( array_keys( $map ) as $reason ) {
			$val               = (string) $order->get_meta( '_wc_other/' . self::NS . '/' . $this->field_name( (string) $reason ) );
			$posted[ $reason ] = ( '1' === $val || 'true' === $val || 'yes' === $val );
		}

		$entries = WooCheckoutConsent::build_consent_entries( $map, $posted, $this->captured_ip() );
		if ( empty( $entries ) ) {
			return;
		}

		$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent', $entries );

		// PII-free immutable-log event (IP lives only on the purgeable order meta).
		$payload = array();
		foreach ( $entries as $entry ) {
			$entry     = (array) $entry;
			$payload[] = array(
				'product_id'   => (int) ( $entry['product_id'] ?? 0 ),
				'reason_id'    => (string) ( $entry['reason_id'] ?? '' ),
				'consent_kind' => (string) ( $entry['consent_kind'] ?? '' ),
				'text_hash'    => (string) ( $entry['text_hash'] ?? '' ),
				'consented_at' => (string) ( $entry['consented_at'] ?? '' ),
			);
		}
		( new LogRepository() )->append(
			array(
				'request_uid'    => 'consent-' . (string) $order_id,
				'platform'       => 'woocommerce',
				'order_ref'      => (string) $order_id,
				'customer_email' => (string) $order->get_billing_email(),
				'event'          => 'exemption_consent',
				'payload'        => array( 'entries' => $payload ),
				'ip_address'     => '',
			)
		);

		$confirmed = ExemptionConfirmation::send_for_order(
			'woocommerce',
			(string) $order_id,
			(string) $order->get_billing_email(),
			(string) $order->get_order_number(),
			$entries
		);

		$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent_logged', gmdate( 'c' ) );
		$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent_confirmation_sent', $confirmed ? gmdate( 'c' ) : '0' );
		$order->save();
	}

	/**
	 * Invalidate the cached conditional product-id map (call after settings save).
	 *
	 * @return void
	 */
	public static function flush_cache(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Conditional reason → product ids (direct tags + products resolved from tagged
	 * categories), cached in a transient so the category query is bounded.
	 *
	 * @return array<string,int[]>
	 */
	private function conditional_reason_product_ids(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$map = array();
		foreach ( ExemptionResolver::map() as $reason => $sets ) {
			if ( ! ExceptionTypes::is_conditional( (string) $reason ) ) {
				continue;
			}
			$products   = array_map( 'intval', (array) ( $sets['products'] ?? array() ) );
			$categories = array_map( 'intval', (array) ( $sets['categories'] ?? array() ) );

			if ( ! empty( $categories ) ) {
				$products = array_merge( $products, $this->product_ids_in_categories( $categories ) );
			}

			// The block checkout's `cart.items` carries the VARIATION id for a variable
			// product, so enumerate the variations of every tagged parent as well.
			$products = array_values( array_unique( array_filter( array_merge( $products, $this->variation_ids( $products ) ) ) ) );
			if ( ! empty( $products ) ) {
				$map[ (string) $reason ] = array_slice( $products, 0, self::MAX_IDS );
			}
		}

		set_transient( self::CACHE, $map, HOUR_IN_SECONDS );
		return $map;
	}

	/**
	 * Published product ids assigned to any of the given product categories (bounded).
	 *
	 * Read straight from the term tables: this runs on `woocommerce_init`, which fires
	 * BEFORE WooCommerce registers its taxonomies, so a taxonomy-aware query (WP_Query
	 * `tax_query`, `wc_get_products`) matches nothing at that point and category-tagged
	 * products would never be asked for the acknowledgement.
	 *
	 * @param int[] $term_ids Product category term ids.
	 * @return int[]
	 */
	private function product_ids_in_categories( array $term_ids ): array {
		global $wpdb;
		$term_ids = array_values( array_filter( array_map( 'intval', $term_ids ) ) );
		if ( empty( $term_ids ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$args         = array_merge( $term_ids, array( self::MAX_IDS ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated from the count of integer ids; result cached by the caller.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE p.post_type = 'product' AND p.post_status = 'publish'
				AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$placeholders})
				ORDER BY p.ID LIMIT %d",
				$args
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Variation ids of the given parent products (bounded).
	 *
	 * @param int[] $parent_ids Product ids (non-variable ids simply have no children).
	 * @return int[]
	 */
	private function variation_ids( array $parent_ids ): array {
		if ( empty( $parent_ids ) ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'        => 'product_variation',
				'post_status'      => 'publish',
				'post_parent__in'  => array_slice( $parent_ids, 0, self::MAX_IDS ),
				'fields'           => 'ids',
				'posts_per_page'   => self::MAX_IDS,
				'orderby'          => 'ID',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * JSON-Schema fragment: cart.items array contains (or, inverted, does not
	 * contain) one of the given product ids.
	 *
	 * @param int[] $enum    Product ids.
	 * @param bool  $inverse When true, build the "does NOT contain" schema.
	 * @return array<string,mixed>
	 */
	private function cart_items_contains_schema( array $enum, bool $inverse ): array {
		$items = $inverse
			? array(
				'type' => 'array',
				'not'  => array( 'contains' => array( 'enum' => array_values( $enum ) ) ),
			)
			: array(
				'type'     => 'array',
				'contains' => array( 'enum' => array_values( $enum ) ),
			);

		return array(
			'type'       => 'object',
			'properties' => array(
				'cart' => array(
					'type'       => 'object',
					'properties' => array(
						'items' => $items,
					),
				),
			),
		);
	}

	/**
	 * JSON-Schema fragment on the cart extension flag.
	 *
	 * With `$renewal` true it matches only when the flag is present and true (so a store
	 * where the extension is missing never hides the field by mistake); with false it
	 * matches unless the flag is present and true.
	 *
	 * @param bool $renewal Whether to match renewal carts.
	 * @return array<string,mixed>
	 */
	private function cart_renewal_schema( bool $renewal ): array {
		$flag = array(
			'type'       => 'object',
			'properties' => array(
				'cart' => array(
					'type'       => 'object',
					'properties' => array(
						'extensions' => array(
							'type'       => 'object',
							'properties' => array(
								self::EXT_NS => array(
									'type'       => 'object',
									'properties' => array(
										'is_renewal' => array( 'const' => true ),
									),
									'required'   => array( 'is_renewal' ),
								),
							),
							'required'   => array( self::EXT_NS ),
						),
					),
					'required'   => array( 'extensions' ),
				),
			),
			'required'   => array( 'cart' ),
		);
		return $renewal ? $flag : array( 'not' => $flag );
	}

	/**
	 * The field name (alphanumeric) for a reason id, e.g. '59_o' → 'c59o'.
	 *
	 * @param string $reason Reason id.
	 * @return string
	 */
	private function field_name( string $reason ): string {
		return 'c' . preg_replace( '/[^a-z0-9]/i', '', $reason );
	}

	/**
	 * The client IP to store, honouring the merchant's setting (default on).
	 *
	 * @return string
	 */
	private function captured_ip(): string {
		$main    = Settings::main();
		$capture = array_key_exists( 'consent_capture_ip', $main ) ? ! empty( $main['consent_capture_ip'] ) : true;
		return $capture ? ClientInfo::ip() : '';
	}
}
