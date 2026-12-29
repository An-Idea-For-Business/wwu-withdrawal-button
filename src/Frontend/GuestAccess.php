<?php
/**
 * Guest access tokens + rate limiting for the public withdrawal flow.
 *
 * A guest proves order ownership either via the WooCommerce order key (carried
 * in the signed email link) or by passing the public lookup (order number +
 * email), which mints a short-lived HMAC access token bound to (order_ref,
 * email). All failures return identical generic errors (no enumeration), and
 * lookup attempts are rate-limited per IP.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guest access helper.
 */
final class GuestAccess {

	/**
	 * Token validity window in seconds (token bucket length).
	 *
	 * @var int
	 */
	private const BUCKET = 3600;

	/**
	 * Mint an access token bound to an order + email for the current time bucket.
	 *
	 * @param string $order_ref Order reference.
	 * @param string $email     Email of the order (never the confirmation address).
	 * @param string $platform  Adapter key, so the same ID on two platforms never shares a token.
	 * @return string
	 */
	public static function mint( string $order_ref, string $email, string $platform = '' ): string {
		return self::token( $order_ref, $email, self::bucket(), $platform );
	}

	/**
	 * Verify a token against the current and previous time bucket.
	 *
	 * @param string $order_ref Order reference.
	 * @param string $email     Email.
	 * @param string $token     Token to verify.
	 * @param string $platform  Adapter key the token was minted for.
	 * @return bool
	 */
	public static function verify( string $order_ref, string $email, string $token, string $platform = '' ): bool {
		if ( '' === $token ) {
			return false;
		}
		$now = self::bucket();
		foreach ( array( $now, $now - 1 ) as $bucket ) {
			if ( hash_equals( self::token( $order_ref, $email, $bucket, $platform ), $token ) ) {
				return true;
			}
			// 1.4.2 omitted the platform component entirely. Keep its original two buckets.
			if ( '' === $platform && hash_equals( self::token( $order_ref, $email, $bucket, null ), $token ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Enforce a per-IP rate limit on lookup attempts.
	 *
	 * @return bool True if within limit, false if exceeded.
	 */
	public static function check_rate_limit(): bool {
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key     = 'webwakeupwdb_rl_' . md5( $ip );
		$max     = (int) apply_filters( 'webwakeupwdb_rate_limit_max_attempts', 10 );
		$window  = (int) apply_filters( 'webwakeupwdb_rate_limit_window_seconds', 300 );
		$count   = (int) get_transient( $key );
		if ( $count >= $max ) {
			return false;
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}

	/**
	 * Compute the HMAC token for a bucket.
	 *
	 * @param string      $order_ref Order reference.
	 * @param string      $email     Email.
	 * @param int         $bucket    Time bucket.
	 * @param string|null $platform  Adapter key, null for the 1.4.2 format.
	 * @return string
	 */
	private static function token( string $order_ref, string $email, int $bucket, ?string $platform ): string {
		$secret = \WebWakeUpWdb\WithdrawalButton\Security\Secret::get();
		$prefix = null === $platform ? 'guest' : 'guest|' . $platform;
		$data   = implode( '|', array( $prefix, $order_ref, strtolower( $email ), (string) $bucket ) );
		return substr( hash_hmac( 'sha256', $data, $secret ), 0, 40 );
	}

	/**
	 * Current time bucket.
	 *
	 * @return int
	 */
	private static function bucket(): int {
		return (int) floor( time() / self::BUCKET );
	}
}
