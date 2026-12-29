<?php
/**
 * WooCommerce order actions: mark an order's services as fully performed.
 *
 * Shown in the "Order actions" box only for orders that carry an Art. 59(1)(a)
 * ("service fully performed") line with the consumer's consent, because that is the
 * only case where the mark matters. Uses WooCommerce's own order-action flow, so the
 * `edit_shop_orders` capability and nonce checks are WooCommerce's, on both the legacy
 * and the HPOS order screens.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Platform\WooCommerce;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Domain\ExceptionTypes;
use WebWakeUpWdb\WithdrawalButton\Domain\ExemptionResolver;
use WebWakeUpWdb\WithdrawalButton\Domain\ServicePerformance;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Mark service as fully performed" order actions.
 */
final class ServicePerformedAction {

	/**
	 * Order-action slug: mark as performed.
	 *
	 * @var string
	 */
	public const ACTION_MARK = 'webwakeupwdb_mark_service_performed';

	/**
	 * Order-action slug: clear the mark.
	 *
	 * @var string
	 */
	public const ACTION_CLEAR = 'webwakeupwdb_clear_service_performed';

	/**
	 * Wire the order-action hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_order_actions', array( $this, 'add_actions' ), 20, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION_MARK, array( $this, 'mark' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION_CLEAR, array( $this, 'clear' ) );
	}

	/**
	 * Offer the action on orders with an Art. 59(1)(a) line.
	 *
	 * @param mixed $actions Existing order actions (slug => label).
	 * @param mixed $order   The order being edited (null on very old WooCommerce).
	 * @return array
	 */
	public function add_actions( $actions, $order = null ): array {
		$actions = is_array( $actions ) ? $actions : array();
		if ( ! $order instanceof \WC_Order || ! $this->has_service_line( $order ) ) {
			return $actions;
		}
		if ( '' !== trim( (string) $order->get_meta( WEBWAKEUPWDB_META_PREFIX . ServicePerformance::META ) ) ) {
			$actions[ self::ACTION_CLEAR ] = __( 'Withdrawal: clear "services fully performed"', 'wwu-withdrawal-button' );
		} else {
			$actions[ self::ACTION_MARK ] = __( 'Withdrawal: mark services as fully performed', 'wwu-withdrawal-button' );
		}
		return $actions;
	}

	/**
	 * Mark the order's services as fully performed.
	 *
	 * @param mixed $order Order passed by WooCommerce.
	 * @return void
	 */
	public function mark( $order ): void {
		if ( $order instanceof \WC_Order ) {
			ServicePerformance::mark( 'woocommerce', (string) $order->get_id(), true );
		}
	}

	/**
	 * Clear the mark.
	 *
	 * @param mixed $order Order passed by WooCommerce.
	 * @return void
	 */
	public function clear( $order ): void {
		if ( $order instanceof \WC_Order ) {
			ServicePerformance::mark( 'woocommerce', (string) $order->get_id(), false );
		}
	}

	/**
	 * Whether the order has a line tagged with a service-performed reason.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function has_service_line( \WC_Order $order ): bool {
		$adapter = Services::instance()->platforms->get( 'woocommerce' );
		$norm    = null !== $adapter ? $adapter->get_order( (string) $order->get_id() ) : null;
		if ( null === $norm ) {
			return false;
		}
		foreach ( $norm->items as $item ) {
			$reason = ExemptionResolver::reason_for_item( (array) $item, $norm );
			$def    = null !== $reason ? ExceptionTypes::get( $reason ) : null;
			if ( null !== $def && ExceptionTypes::CONSENT_SERVICE_PERFORMED === ( $def['consent_kind'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}
}
