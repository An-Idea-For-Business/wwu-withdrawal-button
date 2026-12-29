<?php
/**
 * Facts about what the store sells, used to drop wording that does not apply to it.
 *
 * Whether the store sells shippable goods, services / digital content, or both. A store that sells only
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
	private const CACHE = 'webwakeupwdb_store_regime';

	/**
	 * What the store sells, as a regime: 'goods', 'services' or 'mixed'.
	 *
	 * A line is a good when it needs shipping (WooCommerce: not virtual; a downloadable
	 * flag on a physical product does not make it digital), a service or digital content
	 * otherwise. Fail-safe: 'mixed' (both texts) whenever it cannot be told: empty
	 * catalogue, FluentCart (product types not inspected), failed lookups. Cached for six
	 * hours and dropped when products change.
	 *
	 * @return string 'goods' | 'services' | 'mixed'
	 */
	public static function regime(): string {
		$cached = get_transient( self::CACHE );
		if ( in_array( $cached, array( 'goods', 'services', 'mixed' ), true ) ) {
			$regime = (string) $cached;
		} else {
			$regime = self::detect();
			set_transient( self::CACHE, $regime, 6 * HOUR_IN_SECONDS );
		}

		// Preserve mixed when the legacy filter leaves the goods flag unchanged.
		// A changed flag selects the legacy binary wording. The regime filter has final say.
		$goods    = 'services' !== $regime;
		$override = (bool) apply_filters( 'webwakeupwdb_store_sells_goods', $goods );
		if ( $override !== $goods ) {
			$regime = $override ? 'goods' : 'services';
		}

		/**
		 * The store regime ('goods', 'services' or 'mixed'): selects which consumer
		 * guidance is shown (return of goods; proportionate payment for services).
		 *
		 * @param string $regime Detected regime.
		 */
		$filtered = (string) apply_filters( 'webwakeupwdb_store_regime', $regime );
		return in_array( $filtered, array( 'goods', 'services', 'mixed' ), true ) ? $filtered : $regime;
	}

	/**
	 * Whether goods-specific guidance applies (goods or mixed store).
	 *
	 * @return bool
	 */
	public static function sells_goods(): bool {
		return 'services' !== self::regime();
	}

	/**
	 * Whether service/digital guidance applies (services or mixed store).
	 *
	 * @return bool
	 */
	public static function sells_services(): bool {
		return 'goods' !== self::regime();
	}

	/**
	 * The regime of ONE order, from its own lines, when it has items.
	 *
	 * Order-specific guidance should follow the actual contract, not the whole store.
	 * A line needs shipping unless it is flagged virtual.
	 *
	 * @param \WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder $order Order.
	 * @return string 'goods' | 'services' | 'mixed' (the store regime when the order has no items).
	 */
	public static function regime_for_order( $order ): string {
		$goods    = false;
		$services = false;
		foreach ( (array) ( $order->items ?? array() ) as $item ) {
			if ( ! empty( ( (array) $item )['virtual'] ) ) {
				$services = true;
			} else {
				$goods = true;
			}
		}
		if ( $goods && $services ) {
			return 'mixed';
		}
		if ( $goods ) {
			return 'goods';
		}
		return $services ? 'services' : self::regime();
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
		foreach ( array( 'save_post_product', 'save_post_product_variation', 'woocommerce_update_product', 'woocommerce_update_product_variation', 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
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
	 * @return string 'goods' | 'services' | 'mixed'
	 */
	private static function detect(): string {
		$platforms = Services::instance()->platforms;
		if ( null !== $platforms->get( 'fluentcart' ) ) {
			return 'mixed'; // Its product types are not inspected: show both.
		}
		if ( null !== $platforms->get( 'woocommerce' ) ) {
			$goods    = self::woocommerce_has_unit( false );
			$services = self::woocommerce_has_unit( true );
			if ( $goods && $services ) {
				return 'mixed';
			}
			if ( $goods ) {
				return 'goods';
			}
			return $services ? 'services' : 'mixed';
		}
		return null === $platforms->get( 'edd' ) ? 'mixed' : 'services'; // EDD sells digital downloads only.
	}

	/**
	 * Whether any sellable WooCommerce unit is virtual (true) or needs shipping (false).
	 *
	 * The sellable units are the products that are not parents (simple, subscription,
	 * bundles...) and the variations: a variable or grouped PARENT is never virtual
	 * itself even when everything under it is, and an external product is sold
	 * elsewhere, so none of those three is asked. The shipping requirement decides, not
	 * the downloadable flag (a physical product can ship with a download). Stop at the first hit.
	 *
	 * @param bool $virtual True to look for virtual units, false for shippable ones.
	 * @return bool
	 */
	private static function woocommerce_has_unit( bool $virtual ): bool {
		$meta = $virtual
			? array(
				array(
					'key'   => '_virtual',
					'value' => 'yes',
				),
			)
			: array(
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
			);
		$base = array(
			'post_status'            => 'publish',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => true,
			'meta_query'             => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded, cached for hours.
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

		// An empty price hides a variation. Zero is a valid price.
		$base['meta_query']     = array(
			$meta,
			array(
				'key'     => '_price',
				'value'   => '',
				'compare' => '!=',
			),
		);
		$base['post_type']      = 'product_variation';
		$base['posts_per_page'] = 200;
		$base['orderby']        = 'ID';
		$base['paged']          = 1;
		do {
			$variations = get_posts( $base );
			foreach ( $variations as $variation_id ) {
				$parent = wp_get_post_parent_id( (int) $variation_id );
				if ( $parent && 'publish' === get_post_status( $parent ) ) {
					return true;
				}
			}
			++$base['paged'];
			$more = count( $variations ) === $base['posts_per_page'];
		} while ( $more );
		return false;
	}
}
