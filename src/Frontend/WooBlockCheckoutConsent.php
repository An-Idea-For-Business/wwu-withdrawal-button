<?php
/**
 * WooCommerce BLOCK Checkout (Store API) capture of the exemption consent.
 *
 * The classic-checkout path lives in {@see WooCheckoutConsent} (it uses the
 * shortcode-checkout hooks, which do NOT fire on the block checkout). This class
 * is the block-checkout counterpart, built on the official, verified
 * **Additional Checkout Fields API** (pure PHP, no JS build — WooCommerce 9.9.0+):
 *
 *  - register a required `checkbox` field (location `order`) per CONDITIONAL reason
 *    that has any tagged product or category, gated by a JSON-Schema `required`/`hidden`
 *    on the Store API cart extension `webwakeupwdb.reasons`, which the server computes
 *    from the REAL cart (effective reason per line: variation, parent, category, renewal
 *    excluded). No product-id enumeration, no catalogue-size cap, no cache;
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
 * is never a double capture. The final Store API request is validated independently
 * of the conditional field registration and extension data.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 *
 * @see docs/analysis/webwakeupwdb-fluentcart-hooks-ANALYSIS.md (cross-platform capture notes)
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WebWakeUpWdb\WithdrawalButton\Debug\Debug;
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
	 * Store API cart extension namespace.
	 *
	 * @var string
	 */
	private const EXT_NS = 'webwakeupwdb';

	/**
	 * Only require and capture acknowledgements where the cart can display them.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '9.9.0', '<' ) ) {
			return; // Conditional (hidden/required) JSON Schema needs WC 9.9.0+.
		}
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture' ), 20, 1 );
		add_action( 'woocommerce_init', array( $this, 'register_cart_extension' ), 5 );
		add_action( 'woocommerce_init', array( $this, 'register_fields' ) );
	}

	/**
	 * Clear the old product list for integrations that still invalidate it.
	 *
	 * @deprecated 1.5.0 Checkout rules now use the live cart.
	 * @return void
	 */
	public static function flush_cache(): void {
		delete_transient( 'webwakeupwdb_conditional_product_ids' );
	}

	/**
	 * Expose the exemption reasons that apply to the real cart to the checkout-field rules.
	 *
	 * The conditional-field JSON Schema only sees the cart document (product ids), not
	 * categories, parents or renewals; the Store API cart `extensions` carry what the
	 * server resolved from the actual cart. A renewal is not a new contract, so it
	 * yields no reason.
	 *
	 * @return void
	 */
	public function register_cart_extension(): void {
		// The Store API may load after plugins_loaded, so check it at woocommerce_init.
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			$this->disable_fields();
			return;
		}
		try {
			$result = woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => 'cart',
					'namespace'       => self::EXT_NS,
					'data_callback'   => array( self::class, 'cart_extension_data' ),
					'schema_callback' => static function (): array {
						return array(
							'reasons' => array(
								'description' => __( 'Exemption reasons whose acknowledgement this cart needs.', 'wwu-withdrawal-button' ),
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'context'     => array( 'view', 'edit' ),
								'readonly'    => true,
							),
						);
					},
					'schema_type'     => ARRAY_A,
				)
			);
			if ( ! is_wp_error( $result ) && false !== $result ) {
				return;
			}
			if ( is_wp_error( $result ) ) {
				Debug::warn( 'checkout', 'cart_extension_failed', array( 'code' => $result->get_error_code() ) );
			}
		} catch ( \Throwable $e ) {
			Debug::warn( 'checkout', 'cart_extension_failed', array( 'exception' => get_class( $e ) ) );
		}
		$this->disable_fields();
	}

	/**
	 * Without the cart schema the fields would stay hidden on every order.
	 *
	 * @return void
	 */
	private function disable_fields(): void {
		remove_action( 'woocommerce_init', array( $this, 'register_fields' ) );
		remove_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate' ) );
		remove_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture' ), 20 );
	}

	/**
	 * Store API cart extension data: the conditional reasons of the current cart.
	 *
	 * @return array{reasons:string[]}
	 */
	public static function cart_extension_data(): array {
		return array( 'reasons' => array_values( WooCheckoutConsent::cart_conditional_reasons() ) );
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

		foreach ( ExemptionResolver::map() as $reason => $sets ) {
			if ( ! ExceptionTypes::is_conditional( (string) $reason ) || ( empty( $sets['products'] ) && empty( $sets['categories'] ) ) ) {
				continue;
			}
			$text = ConsentText::for_reason( (string) $reason );
			if ( '' === $text ) {
				continue;
			}

			woocommerce_register_additional_checkout_field(
				array(
					'id'            => self::NS . '/' . $this->field_name( (string) $reason ),
					'label'         => $text,
					'location'      => 'order',
					'type'          => 'checkbox',
					'required'      => $this->cart_reason_schema( (string) $reason, false ), // required when this cart needs the reason.
					'hidden'        => $this->cart_reason_schema( (string) $reason, true ),  // hidden otherwise.
					'error_message' => __( 'Please confirm the required acknowledgement to proceed.', 'wwu-withdrawal-button' ),
				)
			);
		}
	}

	/**
	 * Validate the current submission even if the cart extension hid a required field.
	 * Draft updates share this hook. Only the final POST requires acknowledgement.
	 *
	 * @param \WC_Order        $order   Checkout order.
	 * @param \WP_REST_Request $request Store API request.
	 * @throws RouteException When an acknowledgement is missing.
	 */
	public function validate( $order, $request ): void {
		if ( 'POST' !== $request->get_method() ) {
			return;
		}
		// Paying an existing order (/checkout/<id>) fires the same hook, but the cart is not what is being bought.
		if ( isset( $request->get_url_params()['id'] ) ) {
			return;
		}
		$fields = (array) $request->get_param( 'additional_fields' );
		$keys   = array();
		foreach ( WooCheckoutConsent::cart_conditional_reasons() as $reason ) {
			$key = self::NS . '/' . $this->field_name( $reason );
			if ( ! in_array( $fields[ $key ] ?? null, array( true, 1, '1', 'true' ), true ) ) {
				throw new RouteException(
					'webwakeupwdb_missing_acknowledgement',
					esc_html__( 'Please tick the required withdrawal acknowledgement to place your order. If you cannot see the checkbox, refresh the page or contact the store.', 'wwu-withdrawal-button' ),
					400
				);
			}
			$keys[] = $key;
		}
		// A hidden field can be omitted from WooCommerce's contextual persistence.
		foreach ( $keys as $key ) {
			$order->update_meta_data( '_wc_other/' . $key, '1' );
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
		if ( null === $normalized || ( $normalized->is_renewal && empty( \WebWakeUpWdb\WithdrawalButton\Core\Settings::main()['treat_renewals_as_withdrawable'] ) ) ) {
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
	 * JSON-Schema fragment on the cart extension: does `cart.extensions.webwakeupwdb.reasons`
	 * contain the reason?
	 *
	 * With `$inverse` false it matches when the cart needs the reason; with true it
	 * matches when it does not (including when the extension is missing, so a field is
	 * never required without evidence).
	 *
	 * @param string $reason  Reason id.
	 * @param bool   $inverse Build the "does NOT need it" schema.
	 * @return array<string,mixed>
	 */
	private function cart_reason_schema( string $reason, bool $inverse ): array {
		$has = array(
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
										'reasons' => array(
											'type'     => 'array',
											'contains' => array( 'const' => $reason ),
										),
									),
									'required'   => array( 'reasons' ),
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
		return $inverse ? array( 'not' => $has ) : $has;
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
