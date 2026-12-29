<?php
/**
 * Bounded scans of outstanding work stored in per-request options.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Advance by ID even when a marker cannot be cleared yet. */
final class OptionBatch {

	/**
	 * Visit one page and wrap to the beginning after the final page.
	 *
	 * @param string   $prefix Option name prefix.
	 * @param string   $cursor Separate cursor option.
	 * @param int      $limit  Maximum records per call.
	 * @param callable $visit  Called with each option name.
	 * @return bool Whether more records follow this page.
	 */
	public static function scan( string $prefix, string $cursor, int $limit, callable $visit ): bool {
		global $wpdb;
		$after = (int) get_option( $cursor, 0 );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT %d",
				$wpdb->esc_like( $prefix ) . '%',
				$after,
				$limit + 1
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $wpdb->last_error ) {
			return false;
		}
		$more = count( $rows ) > $limit;
		if ( $more ) {
			array_pop( $rows );
		}
		foreach ( $rows as $row ) {
			$visit( $row['option_name'] );
			$after = (int) $row['option_id'];
		}
		if ( $more ) {
			update_option( $cursor, $after, false );
		} elseif ( $after ) {
			delete_option( $cursor );
		}
		return $more;
	}
}
