<?php
/**
 * Whether a service sold under the "service fully performed" exception (Art. 59(1)(a)
 * Codice del Consumo / Art. 16(1)(a) Dir. 2011/83/EU) has actually been performed in full.
 *
 * The consumer loses the right of withdrawal under that exception only when BOTH hold:
 * the consumer gave prior express consent and acknowledged the loss of the right (captured
 * at checkout), AND the service has been fully performed. The consent alone is not
 * enough — until the performance is complete the withdrawal period keeps running and the
 * trader may only charge a proportionate amount (Art. 14(3) CRD). Order status is not proof
 * of performance (WooCommerce completes virtual orders on payment), so the plugin never
 * guesses: performance is an explicit signal.
 *
 * Two ways to give that signal:
 *  - the merchant marks the order (WooCommerce: order action "Mark service as fully
 *    performed"; any platform: {@see self::mark()}), stored as order meta;
 *  - an integration answers the `webwakeupwdb_service_performed` filter (e.g. a booking
 *    or subscription plugin that knows the service has ended).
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

	/**
	 * Order meta key (written through the platform adapter, which adds the plugin prefix).
	 *
	 * The value is a JSON object mapping a line's product id (the variation id for a
	 * variation) to the ISO date it was marked, e.g. {"123":"2026-12-29T10:00:00+00:00"};
	 * the key "*" marks every line of the order. A plain non-JSON value (an ISO date
	 * written by hand or by an integration) is read as "*".
	 *
	 * @var string
	 */
	public const META = 'service_performed';

	/**
	 * Key meaning "every service line of the order".
	 *
	 * @var string
	 */
	public const ALL = '*';

	/**
	 * Read the stored marks of an order.
	 *
	 * @param string $platform  Platform key.
	 * @param string $order_ref Order reference.
	 * @return array<string,string> Line key => ISO date.
	 */
	public static function marks( string $platform, string $order_ref ): array {
		$adapter = Services::instance()->platforms->get( $platform );
		if ( null === $adapter ) {
			return array();
		}
		$raw = trim( (string) $adapter->get_meta( $order_ref, self::META ) );
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			$marks = array();
			foreach ( $decoded as $key => $date ) {
				if ( is_scalar( $date ) && '' !== (string) $date ) {
					$marks[ (string) $key ] = (string) $date;
				}
			}
			return $marks;
		}
		return array( self::ALL => $raw );
	}

	/**
	 * Whether the service of this order line has been fully performed.
	 *
	 * Defaults to false (fail-safe toward the consumer's right): the item stays
	 * withdrawable until the merchant or an integration says otherwise.
	 *
	 * @param NormalizedOrder     $order Order.
	 * @param array<string,mixed> $item  Line item being evaluated.
	 * @return bool
	 */
	public static function is_performed( NormalizedOrder $order, array $item ): bool {
		$marks     = self::marks( $order->platform, $order->order_ref );
		$performed = isset( $marks[ self::ALL ] )
			|| ( isset( $item['product_id'] ) && isset( $marks[ (string) $item['product_id'] ] ) )
			|| ( ! empty( $item['parent_id'] ) && isset( $marks[ (string) $item['parent_id'] ] ) );

		/**
		 * Whether the service of an order line has been fully performed.
		 *
		 * Return true to let a consented Art. 59(1)(a) exemption take effect (the
		 * withdrawal function is hidden for that line); return false to keep it. To keep
		 * the pre-1.5.0 behaviour (hide as soon as consent exists) return true always.
		 *
		 * @param bool            $performed Stored mark (order meta), false when none.
		 * @param NormalizedOrder $order     Order.
		 * @param array           $item      Normalized line item.
		 */
		return (bool) apply_filters( 'webwakeupwdb_service_performed', $performed, $order, $item );
	}

	/**
	 * Record that a service line (or every service line) of an order has been fully
	 * performed, or clear the mark.
	 *
	 * @param string $platform   Platform key ('woocommerce', 'fluentcart', 'edd').
	 * @param string $order_ref  Platform order reference.
	 * @param bool   $performed  True to mark, false to clear the mark.
	 * @param string $line       Line product id (variation id for a variation), or
	 *                           {@see self::ALL} for every line. Clearing ALL wipes every mark.
	 * @return bool Whether the change was persisted (false for an unknown order or a failed write).
	 */
	public static function mark( string $platform, string $order_ref, bool $performed = true, string $line = self::ALL ): bool {
		$adapter = Services::instance()->platforms->get( $platform );
		if ( null === $adapter ) {
			return false;
		}
		if ( null === $adapter->get_order( $order_ref ) ) {
			return false; // Unknown or deleted order: nothing is written, nothing is announced.
		}
		$marks = self::marks( $platform, $order_ref );
		if ( $performed ) {
			$marks[ $line ] = gmdate( 'c' );
		} elseif ( self::ALL === $line ) {
			$marks = array();
		} else {
			unset( $marks[ $line ] );
		}
		$adapter->set_meta( $order_ref, self::META, empty( $marks ) ? '' : (string) wp_json_encode( $marks ) );
		// Read back: the adapters' setters return nothing, so persistence is confirmed here.
		$stored = self::marks( $platform, $order_ref );
		if ( $performed ? ! isset( $stored[ $line ] ) : ( self::ALL === $line ? ! empty( $stored ) : isset( $stored[ $line ] ) ) ) {
			return false;
		}
		$adapter->add_note(
			$order_ref,
			self::ALL === $line
				? ( $performed
					? __( 'Withdrawal Button: services marked as fully performed (Art. 59(1)(a)).', 'wwu-withdrawal-button' )
					: __( 'Withdrawal Button: "services fully performed" marks removed.', 'wwu-withdrawal-button' ) )
				: sprintf(
					/* translators: 1: product id, 2: marked / mark removed. */
					$performed
						? __( 'Withdrawal Button: service of product #%s marked as fully performed (Art. 59(1)(a)).', 'wwu-withdrawal-button' )
						: __( 'Withdrawal Button: "service fully performed" mark of product #%s removed.', 'wwu-withdrawal-button' ),
					$line
				)
		);

		/**
		 * Fires after a "service fully performed" mark of an order changed.
		 *
		 * @param string $platform  Platform key.
		 * @param string $order_ref Platform order reference.
		 * @param bool   $performed Whether the line (or the order) is now marked as performed.
		 * @param string $line      Line product id, or "*" for the whole order.
		 */
		do_action( 'webwakeupwdb_service_performed_marked', $platform, $order_ref, $performed, $line );
		return true;
	}
}
