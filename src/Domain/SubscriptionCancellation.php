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
	 * @param callable          $cancel    Cancel one ID and return its result.
	 * @return array Subscription ID to result.
	 */
	public static function apply( NormalizedOrder $order, WithdrawalRequest $request, array $contracts, callable $cancel ): array {
		$targets = array_keys( $contracts );
		if ( $request->products ) {
			$targets = self::match_contracts( $order, $request, $contracts );
			if ( null === $targets ) {
				return array_fill_keys( array_keys( $contracts ), 'manual' );
			}
		}
		$results = array();
		foreach ( $targets as $id ) {
			try {
				$results[ $id ] = $cancel( $id );
			} catch ( \Throwable $error ) {
				$results[ $id ] = 'failed';
			}
		}
		return $results;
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
