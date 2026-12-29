<?php
/**
 * Migration 7 — columns and index for the erasure of expired personal data.
 *
 * Adds the erasure columns and index, verifies both required indexes and reconciles
 * legacy FluentCart options while their original evidence is still available.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage\Database\Migrations;

use WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable;
use WebWakeUpWdb\WithdrawalButton\Storage\LegacyWithdrawals;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add the erasure columns and index to the log table.
 */
final class Migration_7 {

	/**
	 * Apply the migration.
	 *
	 * @return bool False when the schema was not created, so the version is not advanced.
	 */
	public static function up(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		LogTable::upgrade();
		return LogTable::has_schema( array( 'idx_event', 'idx_erase' ), array( 'erased_at', 'erased_by' ) )
			&& self::reconcile_aliases();
	}

	/**
	 * Retire padded FluentCart option names without changing any logged order reference.
	 *
	 * @return bool False leaves this migration pending for retry.
	 */
	private static function reconcile_aliases(): bool {
		global $wpdb;
		$prefix = 'webwakeupwdb_fc_';
		$after  = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT 100",
					$wpdb->esc_like( $prefix . '0' ) . '%',
					$after
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['option_id'];
				$ref   = substr( $row['option_name'], strlen( $prefix ) );
				$id    = ltrim( $ref, '0' );
				if ( ! ctype_digit( $ref ) || '' === $id || (string) (int) $id !== $id ) {
					continue;
				}
				$alias   = get_option( $row['option_name'] );
				$current = get_option( $prefix . $id, array() );
				if ( $wpdb->last_error ) {
					return false;
				}
				if ( ! is_array( $alias ) || ! is_array( $current ) ) {
					continue; // Not an order record: it must not hold back the upgrade.
				}

				// A retry after a failed delete must not count the same partial withdrawal twice.
				if ( empty( $current['merged_refs'][ $ref ] ) ) {
					$merged = self::merge_state( $current, $alias, $id, $ref );
					if ( null === $merged ) {
						return false;
					}
					$merged['merged_refs'][ $ref ] = true;
					update_option( $prefix . $id, $merged, false );
					if ( get_option( $prefix . $id ) !== $merged ) {
						return false;
					}
				}
				if ( ! delete_option( $row['option_name'] ) && false !== get_option( $row['option_name'] ) ) {
					return false;
				}
			}
		} while ( count( $rows ) === 100 );
		return true;
	}

	/**
	 * Prefer canonical metadata, retaining the confirmation state from either reference.
	 *
	 * @param array  $current Canonical option.
	 * @param array  $alias   Padded option.
	 * @param string $id      Native ID.
	 * @param string $ref     Padded ID.
	 * @return array|null Merged state, or null when the evidence cannot be read now.
	 */
	private static function merge_state( array $current, array $alias, string $id, string $ref ): ?array {
		$merged = $current + $alias;
		$uid    = (string) ( $current['confirmed_uid'] ?? '' );
		$other  = (string) ( $alias['confirmed_uid'] ?? '' );
		if ( '' === $uid && '' !== $other ) {
			$merged['confirmed_uid'] = $other;
			foreach ( array( 'status', 'request_uid', 'requested_at', 'processed_at', 'late' ) as $key ) {
				if ( isset( $alias[ $key ] ) ) {
					$merged[ $key ] = $alias[ $key ];
				}
			}
		} elseif ( '' !== $other && $uid !== $other ) {
			$merged['legacy_confirmed_uids'][ $other ] = true;
		}

		$totals = null;
		foreach ( array( $id => $current, $ref => $alias ) as $original => $state ) {
			$part = $state['withdrawn'] ?? null;
			if ( ! is_array( $part ) ) {
				if ( empty( $state['confirmed_uid'] ) && empty( $state['status'] ) ) {
					continue;
				}
				$history = LegacyWithdrawals::state( 'fluentcart', (string) $original, (string) ( $state['confirmed_uid'] ?? '' ) );
				if ( null === $history ) {
					return null;
				}
				if ( ! isset( $history['withdrawn'] ) ) {
					continue;
				}
				$part = $history['withdrawn'];
			}
			if ( null === $totals ) {
				$totals = $part;
			} elseif ( ! $totals || ! $part ) {
				$totals = array(); // A whole-order withdrawal takes precedence.
			} else {
				$duplicate = '' !== $other && ( $uid === $other || isset( $current['legacy_confirmed_uids'][ $other ] ) );
				foreach ( $part as $name => $qty ) {
					$prior           = $totals[ $name ] ?? 0;
					$totals[ $name ] = $duplicate ? max( $prior, $qty ) : min( PHP_INT_MAX - $qty, $prior ) + $qty;
				}
			}
		}
		if ( null !== $totals ) {
			$merged['withdrawn'] = $totals;
		}
		return $merged;
	}
}
