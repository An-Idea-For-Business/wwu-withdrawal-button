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
	 * checked for any sellable unit (simple product or variation, not a variable or
	 * grouped parent, not external) that is neither virtual nor downloadable;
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
	 * Flush the cached answer whenever the catalogue changes (WooCommerce only).
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( 'save_post_product', 'save_post_product_variation', 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush' ) );
		}
		add_action( 'transition_post_status', array( self::class, 'on_status_change' ), 10, 3 );
	}

	/**
	 * Flush when a product or variation changes status (publish, draft, trash...).
	 *
	 * @param string   $new  New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post The post.
	 * @return void
	 */
	public static function on_status_change( $new, $old, $post ): void {
		if ( $new !== $old && $post instanceof \WP_Post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			self::flush();
		}
	}

	/**
	 * Detect from the active platforms.
	 *
	 * @return bool
	 */
	private static function detect(): bool {
		$platforms = Services::instance()->platforms;
		if ( null !== $platforms->get( 'fluentcart' ) ) {
			return true; // Its product types are not inspected: keep the fuller wording.
		}
		if ( null !== $platforms->get( 'woocommerce' ) ) {
			return self::woocommerce_sells_goods();
		}
		return null === $platforms->get( 'edd' ); // EDD sells digital downloads only.
	}

	/**
	 * Whether any sellable WooCommerce unit is a shippable good.
	 *
	 * The sellable units are the products that are not parents (simple, subscription,
	 * bundles...) and the variations: a variable or grouped PARENT is never virtual
	 * itself even when everything under it is, and an external product is sold
	 * elsewhere, so none of those three is asked. Bounded: stops at the first hit.
	 * Fail-safe: true when a lookup fails or the candidates cannot be settled.
	 *
	 * @return bool
	 */
	private static function woocommerce_sells_goods(): bool {
		$not_virtual = array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'     => '_virtual',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_virtual',
					'value'   => 'yes',
					'compare' => '!=',
				),
			),
			array(
				'relation' => 'OR',
				array(
					'key'     => '_downloadable',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_downloadable',
					'value'   => 'yes',
					'compare' => '!=',
				),
			),
		);
		$base        = array(
			'post_status'            => 'publish',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => true,
			'meta_query'             => $not_virtual, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded, cached for hours.
		);

		// Simple-like products: everything except parents and external products.
		$products = get_posts(
			array_merge(
				$base,
				array(
					'post_type'      => 'product',
					'posts_per_page' => 1,
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						array(
							'taxonomy' => 'product_type',
							'field'    => 'slug',
							'terms'    => array( 'variable', 'variable-subscription', 'grouped', 'external' ),
							'operator' => 'NOT IN',
						),
					),
				)
			)
		);
		if ( ! empty( $products ) ) {
			return true;
		}

		// Variations: the sellable units of variable products. A variation whose parent
		// is not published is not for sale; a handful of candidates are checked.
		$limit      = 25;
		$variations = get_posts(
			array_merge(
				$base,
				array(
					'post_type'      => 'product_variation',
					'posts_per_page' => $limit,
				)
			)
		);
		foreach ( $variations as $variation_id ) {
			if ( 'publish' === get_post_status( (int) wp_get_post_parent_id( (int) $variation_id ) ) ) {
				return true;
			}
		}
		return count( $variations ) >= $limit; // Could not settle on the first page: fail-safe.
	}
}
