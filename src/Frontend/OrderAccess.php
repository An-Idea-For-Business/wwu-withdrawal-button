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
		if ( $user_id > 0 && $adapter->verify_owner( $order->order_ref, $user_id ) ) {
			return true;
		}
		$key = (string) ( $cred['key'] ?? '' );
		if ( '' !== $key && $adapter->verify_guest_key( $order->order_ref, $key ) ) {
			return true;
		}
		$token = (string) ( $cred['access_token'] ?? '' );
		return '' !== $token && GuestAccess::verify( $order->order_ref, $order->email, $token, $adapter->key() );
	}

	/**
	 * Resolve the order a request is about.
	 *
	 * @param string $order_ref Internal order reference.
	 * @param array  $cred      Credentials from credentials(); `platform` narrows the search.
	 * @return array{state:string,adapter:?OrderDataSource,order:?NormalizedOrder} state is `ok`, `none` or `ambiguous`.
	 */
	public static function resolve( string $order_ref, array $cred ): array {
		$none = array( 'state' => 'none', 'adapter' => null, 'order' => null );
		if ( '' === $order_ref ) {
			return $none;
		}
		$platform = (string) ( $cred['platform'] ?? '' );
		$hits     = array();
		foreach ( Services::instance()->platforms->active() as $adapter ) {
			if ( '' !== $platform && $adapter->key() !== $platform ) {
				continue;
			}
			$order = $adapter->get_order( $order_ref );
			if ( $order && self::has_access( $adapter, $order, $cred ) ) {
				$hits[] = array( $adapter, $order );
			}
		}
		if ( 1 === count( $hits ) ) {
			return array( 'state' => 'ok', 'adapter' => $hits[0][0], 'order' => $hits[0][1] );
		}
		return count( $hits ) > 1 ? array( 'state' => 'ambiguous', 'adapter' => null, 'order' => null ) : $none;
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
	 * Guest lookup: orders whose internal ID is the typed value and whose own email matches.
	 *
	 * @param string $typed    Order ID typed by the guest.
	 * @param string $email    Email typed by the guest.
	 * @param string $platform Optional adapter key.
	 * @return array{0:OrderDataSource,1:NormalizedOrder}[] Matching orders (usually one).
	 */
	public static function lookup( string $typed, string $email, string $platform = '' ): array {
		$typed = trim( ltrim( trim( $typed ), '#' ) );
		if ( '' === $typed || ! is_email( $email ) ) {
			return array();
		}
		$hits = array();
		foreach ( Services::instance()->platforms->active() as $adapter ) {
			if ( '' !== $platform && $adapter->key() !== $platform ) {
				continue;
			}
			$order = $adapter->get_order( $typed );
			if ( $order && 0 === strcasecmp( $order->email, $email ) ) {
				$hits[] = array( $adapter, $order );
			}
		}
		return $hits;
	}
}
