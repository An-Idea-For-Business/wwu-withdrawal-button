<?php
/**
 * Value object for a consumer's withdrawal statement (Art. 11a(2) data).
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable withdrawal statement.
 */
final class WithdrawalRequest {

	/** @var string Consumer name (Art. 11a(2)(a)). */
	public $name;

	/** @var string Identified contract (Art. 11a(2)(b)). */
	public $order_ref;

	/** @var string Electronic means for the acknowledgement (Art. 11a(2)(c)). */
	public $email;

	/** @var string Optional reason (never required by law). */
	public $reason;

	/** @var array Optional list of product names the consumer is withdrawing from (never required; empty = whole order). */
	public array $products = array();

	/**
	 * Optional per-line quantity the consumer is withdrawing from (map: product name => int).
	 * Normalized at submission. In legacy records a missing entry means the
	 * whole line. Additive — `products` keeps its flat-string shape (frozen log + REST contract).
	 *
	 * @var array<string,int>
	 */
	public array $product_quantities = array();

	/**
	 * Invalid selections must never become implicit whole-order requests.
	 *
	 * @var bool
	 */
	public $valid_selection = true;

	/**
	 * Constructor.
	 *
	 * @param string $name      Consumer name (Art. 11a(2)(a)).
	 * @param string $order_ref Identified contract (Art. 11a(2)(b)).
	 * @param string $email     Electronic means for the acknowledgement (Art. 11a(2)(c)).
	 * @param string $reason    Optional reason (never required by law).
	 */
	public function __construct( string $name, string $order_ref, string $email, string $reason = '' ) {
		$this->name      = $name;
		$this->order_ref = $order_ref;
		$this->email     = $email;
		$this->reason    = $reason;
	}

	/**
	 * Build + sanitise from raw request data.
	 *
	 * @param array $data Raw input.
	 * @return WithdrawalRequest
	 */
	public static function from_input( array $data ): WithdrawalRequest {
		// Length caps applied AFTER sanitising: defence against bloating the
		// append-only immutable log (a permanent, non-deletable LONGTEXT row) and
		// against heavy outbound e-mail / PDF renders from an oversized field. A
		// legitimate statement is far below these limits.
		$instance = new self(
			self::cap( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 200 ),
			self::cap( sanitize_text_field( (string) ( $data['order_ref'] ?? '' ) ), 100 ),
			self::cap( sanitize_email( (string) ( $data['email'] ?? '' ) ), 254 ),
			self::cap( sanitize_textarea_field( (string) ( $data['reason'] ?? '' ) ), 2000 )
		);

		$products = $data['products'] ?? array();
		$raw_qty  = $data['product_qty'] ?? array();
		if ( ! is_array( $products ) || ! is_array( $raw_qty ) || count( $products ) > 50 ) {
			$instance->valid_selection = false;
			$raw_qty                   = (array) $raw_qty;
		}
		foreach ( array_slice( (array) $products, 0, 50 ) as $item ) {
			$name = is_string( $item ) || is_int( $item ) ? self::product_name( (string) $item ) : '';
			if ( '' === $name ) {
				$instance->valid_selection = false;
				continue;
			}
			$instance->products[] = $name;
			$key                  = array_key_exists( $item, $raw_qty ) ? $item : $name;
			$qty                  = array_key_exists( $key, $raw_qty ) ? $raw_qty[ $key ] : '';
			if ( '' === $qty ) {
				continue;
			}
			if ( ( ! is_int( $qty ) && ! is_string( $qty ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $qty ) ) {
				$instance->valid_selection = false;
				continue;
			}
			$instance->product_quantities[ $name ] = (int) $qty;
		}
		$instance->products = array_values( array_unique( $instance->products ) );

		return $instance;
	}

	/**
	 * Restore an already sanitized statement without applying input limits again.
	 *
	 * @param array $data Stored statement.
	 * @return self
	 */
	public static function from_stored( array $data ): self {
		$request                     = new self(
			(string) ( $data['name'] ?? '' ),
			(string) ( $data['order_ref'] ?? '' ),
			(string) ( $data['email'] ?? '' ),
			(string) ( $data['reason'] ?? '' )
		);
		$request->products           = (array) ( $data['products'] ?? array() );
		$request->product_quantities = (array) ( $data['product_quantities'] ?? $data['product_qty'] ?? array() );
		return $request;
	}

	/**
	 * Apply the same comparison key to order lines and submitted names.
	 *
	 * @param string $name Product name.
	 * @return string
	 */
	public static function product_name( string $name ): string {
		return self::cap( sanitize_text_field( $name ), 200 );
	}

	/**
	 * Cap a string to a maximum character length (multibyte-safe).
	 *
	 * @param string $value Value.
	 * @param int    $max   Maximum length.
	 * @return string
	 */
	private static function cap( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Whether the mandatory statement fields are present.
	 *
	 * @return bool
	 */
	public function is_valid(): bool {
		return '' !== $this->name && '' !== $this->order_ref && is_email( $this->email );
	}

	/**
	 * Export as an array for the evidence payload.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'name'      => $this->name,
			'order_ref' => $this->order_ref,
			'email'     => $this->email,
			'reason'    => $this->reason,
			'products'  => $this->products,
			'product_quantities' => $this->product_quantities,
		);
	}
}
