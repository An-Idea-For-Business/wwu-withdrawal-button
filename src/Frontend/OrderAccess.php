<?php
/**
 * Resolve which platform's order a request is about, and whether the caller may act on it.
 *
 * Order IDs are only unique inside one platform, so the same ID can exist on
 * WooCommerce, Easy Digital Downloads and FluentCart. Links already sent by email carry no
 * platform; those keep working because every platform that has the ID is checked against
 * the caller's proof (owner, order key, access token) and the one that passes is used.
 * When more than one passes, the request is ambiguous and the caller is asked for the
 * platform-specific link: the plugin never guesses.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderEmailLookup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order identity + access.
 */
final class OrderAccess {

	/**
	 * Orders read per platform when matching a displayed order number.
	 *
	 * @var int
	 */
	public const LOOKUP_LIMIT = 50;

	/**
	 * Pick the credentials out of a request (REST params, $_POST or $_GET), already unslashed.
	 *
	 * @param array $src Raw values.
	 * @return array{platform:string,key:string,access_token:string}
	 */
	public static function credentials( array $src ): array {
		$src = array_filter( $src, 'is_scalar' );
		return array(
			'platform'     => sanitize_key( (string) ( $src['platform'] ?? '' ) ),
			'key'          => sanitize_text_field( (string) ( $src['key'] ?? '' ) ),
			'access_token' => sanitize_text_field( (string) ( $src['access_token'] ?? '' ) ),
		);
	}

	/**
	 * Name the platform in a withdrawal link, so an ID shared by two platforms is never ambiguous.
	 *
	 * @param string $url      Link built by WithdrawalUrl.
	 * @param string $platform Adapter key.
	 * @return string
	 */
	public static function with_platform( string $url, string $platform ): string {
		return '' === $url || '' === $platform ? $url : add_query_arg( 'webwakeupwdb_platform', rawurlencode( $platform ), $url );
	}

	/**
	 * Whether the caller proved they may act on this order.
	 *
	 * The access token is bound to the ORDER's email (the address typed at lookup), never to
	 * the confirmation address, which may legitimately differ.
	 *
	 * @param OrderDataSource $adapter Adapter.
	 * @param NormalizedOrder $order   Order.
	 * @param array           $cred    Credentials from credentials().
	 * @return bool
	 */
	public static function has_access( OrderDataSource $adapter, NormalizedOrder $order, array $cred ): bool {
		$user_id = get_current_user_id();
		return ( $user_id > 0 && $adapter->verify_owner( $order->order_ref, $user_id ) ) || self::has_order_proof( $adapter, $order, $cred );
	}

	/**
	 * Whether the caller holds a key or token issued for this very order.
	 *
	 * @param OrderDataSource $adapter Adapter.
	 * @param NormalizedOrder $order   Order.
	 * @param array           $cred    Credentials from credentials().
	 * @return bool
	 */
	private static function has_order_proof( OrderDataSource $adapter, NormalizedOrder $order, array $cred ): bool {
		$key = (string) ( $cred['key'] ?? '' );
		if ( '' !== $key && $adapter->verify_guest_key( $order->order_ref, $key ) ) {
			return true;
		}
		$token = (string) ( $cred['access_token'] ?? '' );
		if ( '' === $token ) {
			return false;
		}
		if ( GuestAccess::verify( $order->order_ref, $order->email, $token, $adapter->key() ) ) {
			return true;
		}
		if ( ! GuestAccess::verify( $order->order_ref, $order->email, $token ) ) {
			return false;
		}
		// A platform supplied by the caller cannot disambiguate an unscoped proof.
		foreach ( Services::instance()->platforms->active() as $other ) {
			if ( $other->key() === $adapter->key() ) {
				continue;
			}
			$candidate = $other->get_order( $order->order_ref );
			if ( $candidate && GuestAccess::verify( $candidate->order_ref, $candidate->email, $token ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resolve the order a request is about.
	 *
	 * A key or token names one order, so it wins over ownership: a logged-in customer who owns
	 * orders with the same ID on two platforms still gets the order of the emailed link.
	 *
	 * @param string $order_ref Internal order reference.
	 * @param array  $cred      Credentials from credentials(); `platform` narrows the search.
	 * @return array{state:string,adapter:?OrderDataSource,order:?NormalizedOrder} state is `ok`, `none` or `ambiguous`.
	 */
	public static function resolve( string $order_ref, array $cred ): array {
		$none = array(
			'state'   => 'none',
			'adapter' => null,
			'order'   => null,
		);
		if ( '' === $order_ref ) {
			return $none;
		}
		$platform = (string) ( $cred['platform'] ?? '' );
		$hits     = array();
		$proven   = array();
		foreach ( Services::instance()->platforms->active() as $adapter ) {
			if ( '' !== $platform && $adapter->key() !== $platform ) {
				continue;
			}
			$order = $adapter->get_order( $order_ref );
			if ( $order && self::has_order_proof( $adapter, $order, $cred ) ) {
				$proven[] = array( $adapter, $order );
			} elseif ( $order && self::has_access( $adapter, $order, array() ) ) {
				$hits[] = array( $adapter, $order );
			}
		}
		$hits = $proven ? $proven : $hits;
		if ( 1 === count( $hits ) ) {
			return array(
				'state'   => 'ok',
				'adapter' => $hits[0][0],
				'order'   => $hits[0][1],
			);
		}
		return count( $hits ) > 1 ? array(
			'state'   => 'ambiguous',
			'adapter' => null,
			'order'   => null,
		) : $none;
	}

	/**
	 * Resolve the order for step two from the single-use confirmation token alone.
	 *
	 * The token was issued with the statement, is stored hashed with the request UID on the one
	 * order it belongs to and is cleared when used. It therefore proves the caller started this
	 * request, so a statement already submitted is not lost when the short-lived access token
	 * has expired meanwhile. Expiry of the confirmation itself is still enforced by the service.
	 *
	 * @param string $order_ref   Internal order reference.
	 * @param string $platform    Optional adapter key.
	 * @param string $request_uid Request UID from step one.
	 * @param string $token       Confirmation token from step one.
	 * @return array{state:string,adapter:?OrderDataSource,order:?NormalizedOrder}
	 */
	public static function resolve_by_confirm_token( string $order_ref, string $platform, string $request_uid, string $token ): array {
		$none = array(
			'state'   => 'none',
			'adapter' => null,
			'order'   => null,
		);
		if ( '' === $order_ref || '' === $request_uid || '' === $token ) {
			return $none;
		}
		foreach ( Services::instance()->platforms->active() as $adapter ) {
			if ( '' !== $platform && $adapter->key() !== $platform ) {
				continue;
			}
			$pending = $adapter->get_meta( $order_ref, 'pending' );
			if ( ! is_array( $pending ) || empty( $pending['token_hash'] ) ) {
				continue;
			}
			if ( hash_equals( (string) ( $pending['request_uid'] ?? '' ), $request_uid ) && hash_equals( (string) $pending['token_hash'], wp_hash( $token ) ) ) {
				$order = $adapter->get_order( $order_ref );
				if ( $order ) {
					return array(
						'state'   => 'ok',
						'adapter' => $adapter,
						'order'   => $order,
					);
				}
			}
		}
		return $none;
	}

	/**
	 * Message shown when the same reference belongs to more than one of the caller's orders.
	 *
	 * @return string
	 */
	public static function ambiguous_message(): string {
		return __( 'More than one order has this number. Please use the withdrawal link from the confirmation email of the order you mean.', 'wwu-withdrawal-button' );
	}

	/**
	 * Guest lookup: find the order a guest means from what they typed.
	 *
	 * The typed value is compared with the number the platform prints on the order, among
	 * the orders placed with the typed email (so any sequential-number plugin works without
	 * knowing its meta), then with the internal ID. The email must always match the order's
	 * own email. The scan is bounded and the caller applies the same generic error and rate
	 * limit as any other failure, so nothing can be enumerated.
	 *
	 * @param string $typed    Order number or ID typed by the guest.
	 * @param string $email    Email typed by the guest.
	 * @param string $platform Optional adapter key.
	 * @return array{0:OrderDataSource,1:NormalizedOrder}[] Matching orders (usually one).
	 */
	public static function lookup( string $typed, string $email, string $platform = '' ): array {
		$typed = trim( ltrim( trim( $typed ), '#' ) );
		if ( '' === $typed || ! is_email( $email ) ) {
			return array();
		}

		$by_number = array();
		$by_id     = array();
		$truncated = false;
		foreach ( Services::instance()->platforms->active() as $adapter ) {
			if ( '' !== $platform && $adapter->key() !== $platform ) {
				continue;
			}
			$refs = array();
			if ( $adapter instanceof OrderEmailLookup ) {
				$refs      = array_map( 'strval', $adapter->find_order_refs_by_email( $email, self::LOOKUP_LIMIT + 1 ) );
				$truncated = $truncated || count( $refs ) > self::LOOKUP_LIMIT;
				$refs      = array_slice( $refs, 0, self::LOOKUP_LIMIT );
			}
			/**
			 * Orders of an email address to compare the typed order number with.
			 *
			 * Return the internal order references the guest could mean for this platform, for
			 * example when an order-number plugin keeps the number outside the order. Every
			 * reference is still checked: the order's own email must equal the typed email.
			 * Keep the list short (the default is at most 50 per platform).
			 *
			 * @param string[] $refs     Internal order references (newest first).
			 * @param string   $email    Email typed by the guest.
			 * @param string   $typed    Order number typed by the guest.
			 * @param string   $platform Adapter key.
			 */
			$refs      = (array) apply_filters( 'webwakeupwdb_lookup_order_refs', $refs, $email, $typed, $adapter->key() );
			$refs      = array_unique( array_map( 'strval', $refs ) );
			$truncated = $truncated || count( $refs ) > self::LOOKUP_LIMIT;
			foreach ( array_slice( $refs, 0, self::LOOKUP_LIMIT ) as $ref ) {
				$order = $adapter->get_order( $ref );
				if ( $order && 0 === strcasecmp( $order->email, $email ) && 0 === strcasecmp( ltrim( (string) $order->number, '#' ), $typed ) ) {
					$by_number[] = array( $adapter, $order );
				}
			}
			if ( ctype_digit( $typed ) ) {
				$order = $adapter->get_order( $typed );
				if ( $order && 0 === strcasecmp( $order->email, $email ) ) {
					$by_id[] = array( $adapter, $order );
				}
			}
		}
		// An unread printed number can equal another order's internal ID.
		return $by_number || $truncated ? $by_number : $by_id;
	}
}
