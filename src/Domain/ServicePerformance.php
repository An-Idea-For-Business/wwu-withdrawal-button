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
	 * @var string
	 */
	public const META = 'service_performed';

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
		$performed = false;
		$adapter   = Services::instance()->platforms->get( $order->platform );
		if ( null !== $adapter ) {
			$performed = '' !== trim( (string) $adapter->get_meta( $order->order_ref, self::META ) );
		}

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
	 * Record that the services of an order have been fully performed (or clear the mark).
	 *
	 * Order-level: it applies to every Art. 59(1)(a) line of the order.
	 *
	 * @param string $platform  Platform key ('woocommerce', 'fluentcart', 'edd').
	 * @param string $order_ref Platform order reference.
	 * @param bool   $performed True to mark, false to clear the mark.
	 * @return bool Whether the mark was written.
	 */
	public static function mark( string $platform, string $order_ref, bool $performed = true ): bool {
		$adapter = Services::instance()->platforms->get( $platform );
		if ( null === $adapter ) {
			return false;
		}
		$adapter->set_meta( $order_ref, self::META, $performed ? gmdate( 'c' ) : '' );
		$adapter->add_note(
			$order_ref,
			$performed
				? __( 'Withdrawal Button: services marked as fully performed (Art. 59(1)(a)).', 'wwu-withdrawal-button' )
				: __( 'Withdrawal Button: "services fully performed" mark removed.', 'wwu-withdrawal-button' )
		);

		/**
		 * Fires after the "service fully performed" mark of an order changed.
		 *
		 * @param string $platform  Platform key.
		 * @param string $order_ref Platform order reference.
		 * @param bool   $performed Whether the order is now marked as performed.
		 */
		do_action( 'webwakeupwdb_service_performed_marked', $platform, $order_ref, $performed );
		return true;
	}
}
