<?php
/**
 * Resolves which statutory exemption reason (if any) applies to a line item.
 *
 * Reads the `webwakeupwdb_exclusions` option in its per-reason shape
 * `{ by_reason: { '<reason>': { products:[], categories:[] }, ... } }` and answers
 * "what reason, if any, tags this item?". Back-compat: the legacy flat
 * `excluded_product_ids` / `excluded_category_ids` lists (and the
 * `webwakeupwdb_excluded_product_ids` filter) are folded into the generic `manual`
 * reason at read time, so old installs keep working before/without migration.
 *
 * This only maps an item to a reason. Whether that reason actually REMOVES the
 * withdrawal right (unconditional vs consent-gated vs seal-based) is decided by
 * {@see ArticleFiftyNineEvaluator}, using {@see ExceptionTypes}.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-item exemption-reason resolver.
 */
final class ExemptionResolver {

	/**
	 * The exemption reason id tagging an item, or null when it is not exempt.
	 *
	 * @param array<string,mixed> $item  Normalized line item.
	 * @param NormalizedOrder     $order Order (for the back-compat filter context).
	 * @return string|null Reason id (a key of ExceptionTypes::all()) or null.
	 */
	public static function reason_for_item( array $item, NormalizedOrder $order ): ?string {
		$product_id   = (int) ( $item['product_id'] ?? 0 );
		$parent_id    = (int) ( $item['parent_id'] ?? 0 );
		$category_ids = array_map( 'intval', (array) ( $item['category_ids'] ?? array() ) );

		// Back-compat filter (legacy integrators) → treated as a 'manual' exclusion.
		// Only this order-aware path needs the order context; the rest of the lookup
		// is order-independent and shared with the checkout path via reason_for().
		$filtered = array_map( 'intval', (array) apply_filters( 'webwakeupwdb_excluded_product_ids', array(), $order ) );
		if ( ( $product_id > 0 && in_array( $product_id, $filtered, true ) ) || ( $parent_id > 0 && in_array( $parent_id, $filtered, true ) ) ) {
			return 'manual';
		}

		return self::reason_for( $product_id, $category_ids, $parent_id );
	}

	/**
	 * The exemption reason id tagging a product/category pair, or null when none.
	 *
	 * Order-independent counterpart of {@see reason_for_item()}: it consults only the
	 * merchant's per-reason map, so it can run at CHECKOUT (cart items, no order yet)
	 * as well as for a placed order. It deliberately does NOT apply the legacy
	 * `webwakeupwdb_excluded_product_ids` filter — that filter is scoped to a placed order.
	 *
	 * A product tagged by id also matches its variations: pass the variation's
	 * parent product id as `$parent_id` (0 when there is none). Precedence: the
	 * product or variation itself, then the parent, then categories. The caller keeps the
	 * variation id as `$product_id`, so consent entries already stored against it
	 * keep matching.
	 *
	 * @param int   $product_id   Product (or variation) id.
	 * @param int[] $category_ids Product category ids (a variation's come from its parent).
	 * @param int   $parent_id    Parent product id of a variation, else 0.
	 * @return string|null Reason id (a key of ExceptionTypes::all()) or null.
	 */
	public static function reason_for( int $product_id, array $category_ids, int $parent_id = 0 ): ?string {
		$category_ids = array_map( 'intval', $category_ids );

		// Precedence, independent of the order the reasons were saved in: the product (or
		// variation) itself, then its parent product, then categories. An explicit
		// assignment on a variation therefore always beats what it would inherit.
		$map = self::map();
		foreach ( array_filter( array( $product_id, $parent_id ) ) as $id ) {
			foreach ( $map as $reason => $sets ) {
				if ( in_array( (int) $id, array_map( 'intval', (array) ( $sets['products'] ?? array() ) ), true ) ) {
					return (string) $reason;
				}
			}
		}
		if ( ! empty( $category_ids ) ) {
			foreach ( $map as $reason => $sets ) {
				$categories = array_map( 'intval', (array) ( $sets['categories'] ?? array() ) );
				if ( ! empty( $categories ) && array_intersect( $category_ids, $categories ) ) {
					return (string) $reason;
				}
			}
		}

		return null;
	}

	/**
	 * The per-reason exclusion map, with legacy flat lists folded into 'manual'.
	 *
	 * @return array<string,array{products:int[],categories:int[]}>
	 */
	public static function map(): array {
		$opt = (array) \WebWakeUpWdb\WithdrawalButton\Core\Settings::get( 'webwakeupwdb_exclusions' );

		$by_reason = ( isset( $opt['by_reason'] ) && is_array( $opt['by_reason'] ) ) ? $opt['by_reason'] : array();

		// Fold legacy flat lists into the generic 'manual' reason (read-time, lossless).
		$flat_prods = array_map( 'intval', (array) ( $opt['excluded_product_ids'] ?? array() ) );
		$flat_cats  = array_map( 'intval', (array) ( $opt['excluded_category_ids'] ?? array() ) );
		if ( ! empty( $flat_prods ) || ! empty( $flat_cats ) ) {
			$manual               = isset( $by_reason['manual'] ) && is_array( $by_reason['manual'] ) ? $by_reason['manual'] : array();
			$manual['products']   = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $manual['products'] ?? array() ) ), $flat_prods ) ) );
			$manual['categories'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $manual['categories'] ?? array() ) ), $flat_cats ) ) );
			$by_reason['manual']  = $manual;
		}

		// Drop reasons that are no longer registered (e.g. a removed custom type).
		foreach ( array_keys( $by_reason ) as $reason ) {
			if ( ! ExceptionTypes::exists( (string) $reason ) ) {
				unset( $by_reason[ $reason ] );
			}
		}

		return $by_reason;
	}

	/**
	 * Whether the merchant has tagged ANY product/category with an exemption reason.
	 *
	 * @return bool
	 */
	public static function has_any(): bool {
		foreach ( self::map() as $sets ) {
			if ( ! empty( $sets['products'] ) || ! empty( $sets['categories'] ) ) {
				return true;
			}
		}
		return false;
	}
}
