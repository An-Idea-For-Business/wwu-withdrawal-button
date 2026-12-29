<?php
/**
 * Facts about what the store sells, used to drop wording that does not apply to it.
 *
 * Today one fact: whether the store sells shippable goods. A store that sells only
 * services or digital content must not tell its customers to "send the goods back" or
 * that the period runs from "receiving the goods".
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Core\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Store profile (what is sold).
 */
final class StoreProfile {

	/**
	 * Transient caching the answer.
	 *
	 * @var string
	 */
	private const CACHE = 'webwakeupwdb_sells_goods';

	/**
	 * Whether the store sells shippable goods.
	 *
	 * Fail-safe: true (the fuller wording) whenever it cannot be told. WooCommerce is
	 * checked for any published product that is neither virtual nor downloadable;
	 * Easy Digital Downloads alone sells digital downloads only; FluentCart is
	 * treated as selling goods (its product types are not inspected here). Cached
	 * for six hours; filterable.
	 *
	 * @return bool
	 */
	public static function sells_goods(): bool {
		$cached = get_transient( self::CACHE );
		if ( '1' === $cached || '0' === $cached ) {
			$goods = '1' === $cached;
		} else {
			$goods = self::detect();
			set_transient( self::CACHE, $goods ? '1' : '0', 6 * HOUR_IN_SECONDS );
		}

		/**
		 * Whether the store sells shippable goods (controls goods-only wording shown
		 * to customers: return of goods, "received the goods", delivery costs).
		 *
		 * @param bool $goods Detected value.
		 */
		return (bool) apply_filters( 'webwakeupwdb_store_sells_goods', $goods );
	}

	/**
	 * Drop the cached answer (tests, catalogue changes).
	 *
	 * @return void
	 */
	public static function flush(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Detect from the active platforms.
	 *
	 * @return bool
	 */
	private static function detect(): bool {
		$platforms = Services::instance()->platforms;
		$woo       = null !== $platforms->get( 'woocommerce' ) && function_exists( 'wc_get_products' );
		$edd       = null !== $platforms->get( 'edd' );
		$fluent    = null !== $platforms->get( 'fluentcart' );

		if ( $fluent ) {
			return true;
		}
		if ( $woo ) {
			$ids = wc_get_products(
				array(
					'limit'        => 1,
					'return'       => 'ids',
					'status'       => 'publish',
					'virtual'      => false,
					'downloadable' => false,
				)
			);
			return ! empty( $ids );
		}
		return ! $edd;
	}
}
