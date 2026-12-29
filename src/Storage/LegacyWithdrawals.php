<?php
/**
 * Recover operational totals before an order reference or its evidence disappears.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The same whole-order and missing-quantity conventions as WithdrawalScope. */
final class LegacyWithdrawals {

	/**
	 * Read every confirmed statement, including those outside the current erasure batch.
	 *
	 * @param string $platform Platform key.
	 * @param string $ref      Original evidence reference, including any leading zeros.
	 * @param string $uid      Last confirmed UID, when known.
	 * @return array|null Withdrawn meta, no fields for missing evidence, null when the database fails.
	 */
	public static function state( string $platform, string $ref, string $uid ): ?array {
		global $wpdb;
		$repo = new LogRepository();
		$rows = $repo->for_order( $platform, $ref );
		if ( $wpdb->last_error ) {
			return null;
		}
		// Evidence that cannot be trusted closes the order, as WithdrawalScope does without evidence.
		$closed = array( 'withdrawn' => array() );
		$seen   = array();
		$used   = array();
		$whole  = false;
		foreach ( $rows as $row ) {
			if ( 'confirmed' !== $row['event'] ) {
				continue;
			}
			if ( LogRepository::is_erased( $row ) || ! $repo->verify_row( $row ) ) {
				return $closed;
			}
			$payload   = json_decode( (string) $row['payload_json'], true );
			$statement = $payload['statement'] ?? null;
			if ( ! is_array( $statement ) || ! is_array( $statement['products'] ?? null ) ) {
				return $closed;
			}
			$seen[ $row['request_uid'] ] = true;
			if ( ! $statement['products'] ) {
				$whole = true;
			}
			foreach ( $statement['products'] as $name ) {
				if ( ! is_string( $name ) && ! is_int( $name ) ) {
					return $closed;
				}
				$qty = $statement['product_quantities'][ $name ] ?? $statement['product_qty'][ $name ] ?? PHP_INT_MAX;
				if ( ! is_int( $qty ) || $qty < 1 ) {
					return $closed;
				}
				$used[ $name ] = min( PHP_INT_MAX - $qty, $used[ $name ] ?? 0 ) + $qty;
			}
		}
		// Absent evidence cannot override a known partial total on another reference.
		if ( ! $seen ) {
			return array();
		}
		if ( '' !== $uid && ! isset( $seen[ $uid ] ) ) {
			return $closed;
		}
		return array( 'withdrawn' => $whole ? array() : $used );
	}
}
