<?php
/**
 * Art. 59 Codice del Consumo / Art. 16 CRD exclusions evaluator.
 *
 * The withdrawal function modernises the PROCEDURE, not the substantive
 * exceptions. This evaluator decides, per order, whether at least one line item
 * still carries a right of withdrawal (mixed carts: show the function if ANY
 * item is withdrawable). Auto-detection is conservative; merchants override via
 * excluded products/categories and the webwakeupwdb_excluded_product_ids filter.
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
 * Per-order withdrawal-eligibility evaluator.
 */
final class ArticleFiftyNineEvaluator {

	/**
	 * Whether the order has at least one withdrawable item.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return bool
	 */
	public function has_withdrawable_item( NormalizedOrder $order ): bool {
		// The right of withdrawal is the DEFAULT; Art. 59 exceptions are the
		// exception. If we cannot read the order's line items (e.g. a platform whose
		// item relation did not load), we must NOT silently hide the function —
		// default to "withdrawable" and let merchants exempt specific products.
		if ( empty( $order->items ) ) {
			return true;
		}

		foreach ( $order->items as $item ) {
			if ( $this->item_is_withdrawable( $item, $order ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a single line item is withdrawable.
	 *
	 * An item loses the withdrawal right only when it is tagged with a statutory
	 * exception reason that ACTUALLY applies:
	 *  - unconditional, non-seal reason → exempt;
	 *  - conditional reason → exempt only when the consumer's consent + acknowledgement
	 *    was captured (until then the item stays withdrawable, fail-safe toward the
	 *    consumer's right); for "service fully performed" (59_a) the service must in
	 *    addition be fully performed, see {@see ServicePerformance};
	 *  - seal-based reason → never auto-hides at order time (depends on unsealing).
	 *
	 * @param array           $item  Normalized item.
	 * @param NormalizedOrder $order Order (for status + consent context).
	 * @return bool
	 */
	private function item_is_withdrawable( array $item, NormalizedOrder $order ): bool {
		$reason = ExemptionResolver::reason_for_item( $item, $order );
		if ( null !== $reason ) {
			$def = ExceptionTypes::get( $reason );
			if ( null !== $def ) {
				if ( ! empty( $def['seal_based'] ) ) {
					return true;
				}
				if ( ! empty( $def['conditional'] ) ) {
					if ( ! $this->consent_captured( $order, $item, (string) $reason ) ) {
						return true;
					}
					// "Service fully performed": consent alone does not remove the right —
					// the service must also be performed in full (Art. 16(1)(a) CRD).
					if ( ExceptionTypes::CONSENT_SERVICE_PERFORMED === ( $def['consent_kind'] ?? '' ) ) {
						return ! ServicePerformance::is_performed( $order, $item );
					}
					// Digital content (Art. 16(m)): the exemption needs the durable-medium
					// confirmation too. A recorded failure ('0') keeps the button; orders
					// without the meta (older ones, other flows) behave as before.
					if ( ExceptionTypes::CONSENT_DIGITAL_IMMEDIATE === ( $def['consent_kind'] ?? '' ) ) {
						return ! $this->digital_conditions_met( $order, $item );
					}
					return false;
				}
				return false;
			}
		}

		// The legacy `auto_detect_virtual` heuristic (a completed virtual/downloadable order is
		// exempt) no longer removes the right: a completed order is no proof of consent or of
		// performance (Art. 16(a)/(m)). The stored option is ignored; the settings page says so.

		return true;
	}

	/**
	 * Whether the extra conditions of a digital-content exemption (Art. 16(m)) hold.
	 *
	 * 1. The durable-medium confirmation was not recorded as failed
	 *    (`consent_confirmation_sent` = '0'); no meta at all means "unknown", kept as before.
	 * 2. The filter `webwakeupwdb_digital_performance_begun` (default true) lets an
	 *    integration that knows whether the download or stream really began say no.
	 *
	 * @param NormalizedOrder     $order Order.
	 * @param array<string,mixed> $item  Line item.
	 * @return bool True when the exemption applies.
	 */
	private function digital_conditions_met( NormalizedOrder $order, array $item ): bool {
		$adapter = Services::instance()->platforms->get( $order->platform );
		if ( null !== $adapter && '0' === (string) $adapter->get_meta( $order->order_ref, 'consent_confirmation_sent' ) ) {
			return false;
		}

		/**
		 * Whether performance of a digital-content line has begun (Art. 16(m)).
		 *
		 * The plugin does not track downloads or streaming; an integration that does can
		 * return false to keep the withdrawal function until access really started.
		 *
		 * @param bool            $begun Default true (the consented line is treated as begun).
		 * @param NormalizedOrder $order Order.
		 * @param array           $item  Normalized line item.
		 */
		return (bool) apply_filters( 'webwakeupwdb_digital_performance_begun', true, $order, $item );
	}

	/**
	 * Whether the consumer's express consent + acknowledgement was captured for a
	 * conditional exemption on this order (Art. 16(1)(a)/(m); Art. 59(1)(a)/(o)).
	 *
	 * The consent is provided through the `webwakeupwdb_exemption_consent` filter, which
	 * the checkout-consent layer (P2) hooks to return the order's stored consent
	 * entries. Until that layer ships, the filter returns nothing → consent is never
	 * present → conditional reasons keep the button.
	 *
	 * @param NormalizedOrder $order  Order.
	 * @param array           $item   Line item.
	 * @param string          $reason Reason id.
	 * @return bool
	 */
	private function consent_captured( NormalizedOrder $order, array $item, string $reason ): bool {
		/**
		 * Filter the captured exemption consent entries for an order.
		 *
		 * @param array           $consent List of { product_id, reason_id, ... } entries.
		 * @param NormalizedOrder $order   Order.
		 * @param array           $item    Line item being evaluated.
		 * @param string          $reason  Reason id.
		 */
		$consent = (array) apply_filters( 'webwakeupwdb_exemption_consent', array(), $order, $item, $reason );
		if ( empty( $consent ) ) {
			return false;
		}

		$item_product = (int) ( $item['product_id'] ?? 0 );
		$item_parent  = (int) ( $item['parent_id'] ?? 0 );
		foreach ( $consent as $entry ) {
			$entry         = (array) $entry;
			$entry_reason  = (string) ( $entry['reason_id'] ?? '' );
			$entry_product = (int) ( $entry['product_id'] ?? 0 );
			if ( $entry_reason === $reason && ( 0 === $entry_product || $entry_product === $item_product || ( $item_parent > 0 && $entry_product === $item_parent ) ) ) {
				return true;
			}
		}
		return false;
	}
}
