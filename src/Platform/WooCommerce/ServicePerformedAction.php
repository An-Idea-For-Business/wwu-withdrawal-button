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
	 * Per-line order-action slug prefixes (followed by the line's product id).
	 *
	 * @var string
	 */
	public const LINE_MARK_PREFIX  = 'webwakeupwdb_mark_service_line_';
	public const LINE_CLEAR_PREFIX = 'webwakeupwdb_clear_service_line_';

	/**
	 * Wire the order-action hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_order_actions', array( $this, 'add_actions' ), 20, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION_MARK, array( $this, 'mark' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION_CLEAR, array( $this, 'clear' ) );

		// Per-line actions have a dynamic slug (the product id), so the hook is added for
		// the one being submitted. WooCommerce itself verifies the nonce and the
		// capability before it fires `woocommerce_order_action_{slug}`.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only picks which hook to wire; WooCommerce verifies the nonce.
		$submitted = isset( $_POST['wc_order_action'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['wc_order_action'] ) ) : '';
		if ( 1 === preg_match( '/^(' . self::LINE_MARK_PREFIX . '|' . self::LINE_CLEAR_PREFIX . ')(\d+)$/', $submitted, $m ) ) {
			$performed = self::LINE_MARK_PREFIX === $m[1];
			$line      = $m[2];
			add_action(
				'woocommerce_order_action_' . $submitted,
				function ( $order ) use ( $performed, $line ): void {
					if ( $order instanceof \WC_Order ) {
						ServicePerformance::mark( 'woocommerce', (string) $order->get_id(), $performed, $line );
					}
				}
			);
		}
	}

	/**
	 * Offer the actions on orders with an Art. 59(1)(a) line: one pair for the whole
	 * order, and, when the order has several such lines, one per line (a mark on one
	 * line must not remove the right on the others).
	 *
	 * @param mixed $actions Existing order actions (slug => label).
	 * @param mixed $order   The order being edited (null on very old WooCommerce).
	 * @return array
	 */
	public function add_actions( $actions, $order = null ): array {
		$actions = is_array( $actions ) ? $actions : array();
		if ( ! $order instanceof \WC_Order ) {
			return $actions;
		}
		$lines = $this->service_lines( $order );
		if ( empty( $lines ) ) {
			return $actions;
		}
		$marks = ServicePerformance::marks( 'woocommerce', (string) $order->get_id() );

		if ( count( $lines ) > 1 ) {
			foreach ( $lines as $id => $name ) {
				if ( isset( $marks[ (string) $id ] ) ) {
					/* translators: %s: product name. */
					$actions[ self::LINE_CLEAR_PREFIX . $id ] = sprintf( __( 'Withdrawal: clear "fully performed" for %s', 'wwu-withdrawal-button' ), $name );
				} elseif ( ! isset( $marks[ ServicePerformance::ALL ] ) ) {
					/* translators: %s: product name. */
					$actions[ self::LINE_MARK_PREFIX . $id ] = sprintf( __( 'Withdrawal: mark %s as fully performed', 'wwu-withdrawal-button' ), $name );
				}
			}
		}
		if ( ! empty( $marks ) ) {
			$actions[ self::ACTION_CLEAR ] = __( 'Withdrawal: clear "services fully performed"', 'wwu-withdrawal-button' );
		}
		if ( ! isset( $marks[ ServicePerformance::ALL ] ) ) {
			$actions[ self::ACTION_MARK ] = __( 'Withdrawal: mark services as fully performed', 'wwu-withdrawal-button' );
		}
		return $actions;
	}

	/**
	 * Mark every service line of the order as fully performed.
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
	 * Clear every mark of the order.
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
	 * The order's lines tagged with a service-performed reason.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int,string> Product id (variation id for a variation) => name.
	 */
	private function service_lines( \WC_Order $order ): array {
		$adapter = Services::instance()->platforms->get( 'woocommerce' );
		$norm    = null !== $adapter ? $adapter->get_order( (string) $order->get_id() ) : null;
		$lines   = array();
		if ( null === $norm ) {
			return $lines;
		}
		foreach ( $norm->items as $item ) {
			$item   = (array) $item;
			$reason = ExemptionResolver::reason_for_item( $item, $norm );
			$def    = null !== $reason ? ExceptionTypes::get( $reason ) : null;
			if ( null !== $def && ExceptionTypes::CONSENT_SERVICE_PERFORMED === ( $def['consent_kind'] ?? '' ) ) {
				$id           = (int) ( $item['product_id'] ?? 0 );
				$lines[ $id ] = '' !== (string) ( $item['name'] ?? '' ) ? (string) $item['name'] : '#' . $id;
			}
		}
		return $lines;
	}
}
