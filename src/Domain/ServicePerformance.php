<?php
/**
 * A consented service (Art. 59(1)(a)) loses withdrawal eligibility only after
 * full performance. Payment or completion of a virtual order is insufficient.
 * Each native order item has its own timestamp or an explicit integration signal.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service-performance signal for Art. 59(1)(a) exemptions.
 */
final class ServicePerformance {

	/** Order meta suffix followed by the native order-item ID. */
	public const PREFIX = 'service_performed_';

	/**
	 * Lines the merchant can mark, keyed by native order-item ID.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return array
	 */
	public static function lines( NormalizedOrder $order ): array {
		$lines = array();
		$ev    = new ArticleFiftyNineEvaluator();
		foreach ( $order->items as $item ) {
			$id = (int) ( $item['line_id'] ?? 0 );
			if ( $id > 0 && '59_a' === ExemptionResolver::reason_for_item( $item, $order ) && $ev->consent_captured( $order, $item, '59_a' ) ) {
				$lines[ $id ] = $item;
			}
		}
		return $lines;
	}

	/**
	 * Read one independent mark, optionally replacing it before reading back.
	 *
	 * @param NormalizedOrder $order Order.
	 * @param int             $id    Native line ID.
	 * @param string|null     $date  ISO timestamp, empty to clear, null to read only.
	 * @return mixed Raw stored value, null on failure.
	 */
	private static function value( NormalizedOrder $order, int $id, ?string $date = null ) {
		$ref = $order->order_ref;
		$key = self::PREFIX . $id;
		if ( 'woocommerce' === $order->platform && function_exists( 'wc_get_order' ) ) {
			// The adapter caches the order it writes. Force a data-store read even with HPOS.
			$native = wc_get_order( (int) $ref );
			if ( ! $native ) {
				return null;
			}
			$key = WEBWAKEUPWDB_META_PREFIX . $key;
			if ( null !== $date ) {
				if ( '' === $date ) {
					$native->delete_meta_data( $key );
				} else {
					$native->update_meta_data( $key, $date );
				}
				$native->save_meta_data();
				$native->read_meta_data( true );
			}
			return $native->get_meta( $key, true, 'edit' );
		}
		if ( 'fluentcart' === $order->platform ) {
			// The adapter packs its fields in one option. Keep independent writers on separate rows.
			$key = 'webwakeupwdb_fc_' . $ref . '_' . $key;
			if ( null !== $date ) {
				if ( '' === $date ) {
					delete_option( $key );
				} else {
					update_option( $key, $date, false );
				}
				wp_cache_delete( $key, 'options' );
			}
			return get_option( $key, '' );
		}
		$adapter = Services::instance()->platforms->get( $order->platform );
		if ( ! $adapter ) {
			return null;
		}
		if ( null !== $date ) {
			$adapter->set_meta( $ref, $key, $date );
		}
		return $adapter->get_meta( $ref, $key );
	}

	/**
	 * Check the calendar date as well as the ISO format. PHP normalises impossible dates.
	 *
	 * @param NormalizedOrder $order Order.
	 * @param int             $id    Native line ID.
	 * @return bool
	 */
	public static function marked( NormalizedOrder $order, int $id ): bool {
		$date = $id > 0 ? self::value( $order, $id ) : null;
		return is_string( $date )
			&& preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d))?$/D', $date, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Whether the stored date or an integration confirms performance.
	 *
	 * @param NormalizedOrder $order Order.
	 * @param array           $item  Normalized line.
	 * @return bool
	 */
	public static function is_performed( NormalizedOrder $order, array $item ): bool {
		return (bool) apply_filters( 'webwakeupwdb_service_performed', self::marked( $order, (int) ( $item['line_id'] ?? 0 ) ), $order, $item );
	}

	/**
	 * Mark or clear one consented service, or each such line when no ID is supplied.
	 *
	 * @param string          $platform  Platform key.
	 * @param string          $order_ref Order reference.
	 * @param bool            $performed True to mark, false to clear.
	 * @param int|string|null $line      Native order-item ID.
	 * @return bool Whether every requested change was confirmed in storage.
	 */
	public static function mark( string $platform, string $order_ref, bool $performed = true, $line = null ): bool {
		if ( null !== $line && ! is_int( $line ) && ! is_string( $line ) ) {
			return false;
		}
		$adapter = Services::instance()->platforms->get( $platform );
		$order   = $adapter ? $adapter->get_order( $order_ref ) : null;
		$lines   = $order ? self::lines( $order ) : array();
		if ( ! $lines || ( null !== $line && ! isset( $lines[ $line ] ) ) ) {
			return false;
		}
		$ok = true;
		foreach ( null === $line ? array_keys( $lines ) : array( (int) $line ) as $id ) {
			$date = $performed ? gmdate( 'c' ) : '';
			if ( self::value( $order, $id, $date ) !== $date ) {
				$ok = false;
				continue;
			}
			$note = $performed
				/* translators: %d: order item ID. */
				? __( 'Withdrawal Button: service on line #%d marked as fully performed (Art. 59(1)(a)).', 'wwu-withdrawal-button' )
				/* translators: %d: order item ID. */
				: __( 'Withdrawal Button: "service fully performed" mark removed from line #%d.', 'wwu-withdrawal-button' );
			$adapter->add_note( $order_ref, sprintf( $note, $id ) );
			do_action( 'webwakeupwdb_service_performed_marked', $platform, $order_ref, $performed, (string) $id );
		}
		return $ok;
	}
}
