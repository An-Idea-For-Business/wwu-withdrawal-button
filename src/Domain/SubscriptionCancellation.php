<?php
/**
 * Match a statement to complete contracts before touching any subscription.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Never split a multi-line subscription or guess between equal products. */
final class SubscriptionCancellation {

	/**
	 * Resolve every contract before attempting the first cancellation.
	 *
	 * @param NormalizedOrder   $order     Original order.
	 * @param WithdrawalRequest $request   Normalized statement.
	 * @param array             $contracts Subscription ID to product ID/quantity pairs.
	 * @param bool              $within    Whether the statement is within the period.
	 * @param callable          $cancel    Cancel one ID, given whether its own period is still running, and return its result.
	 * @return array Subscription ID to result.
	 */
	public static function apply( NormalizedOrder $order, WithdrawalRequest $request, array $contracts, bool $within, callable $cancel ): array {
		$targets = array_keys( $contracts );
		if ( $request->products ) {
			$targets = self::match_contracts( $order, $request, $contracts );
			if ( null === $targets ) {
				return array_fill_keys( array_keys( $contracts ), 'manual' );
			}
		}
		$results = array();
		foreach ( $targets as $id ) {
			$in_time = self::within_period( $order, $contracts[ $id ] );
			if ( null === $in_time ) {
				$results[ $id ] = 'manual';
				continue;
			}
			try {
				$results[ $id ] = $cancel( $id, $within && $in_time );
			} catch ( \Throwable $error ) {
				$results[ $id ] = 'failed';
			}
		}
		return $results;
	}

	/**
	 * Whether the period of one contract is still running, judged on its own lines.
	 *
	 * Goods in the same order run from delivery, usually unknown; a service runs from the order.
	 *
	 * @param NormalizedOrder $order Original order.
	 * @param array           $items Product ID/quantity pairs of the contract.
	 * @return bool|null Null when the contract holds a product this order did not sell, e.g. after a switch.
	 */
	private static function within_period( NormalizedOrder $order, array $items ): ?bool {
		$ids = array_column( $items, 0 );
		if ( ! $ids || array_diff( $ids, array_map( 'intval', array_column( $order->items, 'product_id' ) ) ) ) {
			return null;
		}
		$lines = array();
		foreach ( $order->items as $item ) {
			if ( in_array( (int) $item['product_id'], $ids, true ) ) {
				$lines[] = $item;
			}
		}
		$own        = clone $order;
		$own->items = $lines;
		$window = new WindowCalculator();
		if ( ! $window->is_within_window( $own ) ) {
			return false;
		}
		$days = $window->days_remaining( $own );
		return null === $days || $days >= 0 || ! $window->last_is_estimate();
	}

	/**
	 * Match by product or variation ID, never by the subscription's display name.
	 *
	 * @param NormalizedOrder   $order     Original order.
	 * @param WithdrawalRequest $request   Normalized statement.
	 * @param array             $contracts Subscription lines.
	 * @return array|null IDs, or null if any match is uncertain.
	 */
	private static function match_contracts( NormalizedOrder $order, WithdrawalRequest $request, array $contracts ): ?array {
		$lines = array();
		$names = array();
		foreach ( $order->items as $item ) {
			$id   = (int) $item['product_id'];
			$name = WithdrawalRequest::product_name( (string) $item['name'] );
			if ( ! $id || isset( $lines[ $id ] ) || isset( $names[ $name ] ) ) {
				return null;
			}
			$lines[ $id ]   = $item;
			$names[ $name ] = true;
		}

		$seen    = array();
		$targets = array();
		foreach ( $contracts as $id => $items ) {
			if ( ! $items ) {
				return null;
			}
			$matched = 0;
			foreach ( $items as list( $product, $qty ) ) {
				if ( isset( $seen[ $product ] ) || ! isset( $lines[ $product ] ) || $qty !== $lines[ $product ]['qty'] ) {
					return null;
				}
				$seen[ $product ] = true;
				$name             = WithdrawalRequest::product_name( (string) $lines[ $product ]['name'] );
				if ( isset( $request->product_quantities[ $name ] ) ) {
					if ( $qty !== $request->product_quantities[ $name ] ) {
						return null;
					}
					++$matched;
				}
			}
			if ( $matched && count( $items ) !== $matched ) {
				return null;
			}
			if ( $matched ) {
				$targets[] = $id;
			}
		}
		return $targets;
	}
}
