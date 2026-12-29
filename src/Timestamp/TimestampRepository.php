<?php
/**
 * Repository for the trusted-timestamp proofs table.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Timestamp;

use WebWakeUpWdb\WithdrawalButton\Storage\Database\TimestampTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Timestamp proofs repository.
 */
final class TimestampRepository {

	/**
	 * Insert a pending stamp.
	 *
	 * @param int    $log_id     Linked log row id.
	 * @param string $sha256_hex The digest (log row_hash).
	 * @param string $nonce_hex  Privacy nonce.
	 * @param string $provider   Provider key.
	 * @param string $proof_blob Partial proof bytes.
	 * @return int Inserted id, or 0.
	 */
	public function insert( int $log_id, string $sha256_hex, string $nonce_hex, string $provider, string $proof_blob ): int {
		global $wpdb;
		$ok = $wpdb->insert(
			TimestampTable::name(),
			array(
				'log_id'       => $log_id,
				'sha256_hex'   => $sha256_hex,
				'nonce_hex'    => $nonce_hex,
				'provider'     => $provider,
				'proof_blob'   => $proof_blob,
				'status'       => 'pending',
				'submitted_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Pending stamps (oldest first), capped.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function pending( int $limit = 20 ): array {
		global $wpdb;
		$table = TimestampTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id ASC LIMIT %d", 'pending', max( 1, $limit ) ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Mark a stamp confirmed.
	 *
	 * @param int      $id         Stamp id.
	 * @param string   $proof_blob Full proof bytes.
	 * @param int|null $block      Bitcoin block height (nullable).
	 * @return void
	 */
	public function mark_confirmed( int $id, string $proof_blob, ?int $block ): void {
		global $wpdb;
		$wpdb->update(
			TimestampTable::name(),
			array(
				'proof_blob'    => $proof_blob,
				'bitcoin_block' => $block,
				'status'        => 'confirmed',
				'confirmed_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * OpenTimestamps proofs stored as confirmed without a Bitcoin block height (oldest first).
	 *
	 * Version 1.4.2 marked any calendar reply as confirmed and never read a height, so a reply
	 * that only promised a later attestation looks confirmed. Genuine confirmations written since
	 * always carry the height. Other providers (RFC 3161 is confirmed at once, with no height)
	 * are not selected.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function legacy_confirmed_without_height( int $limit = 50 ): array {
		global $wpdb;
		$table = TimestampTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, proof_blob FROM {$table} WHERE provider = %s AND status = %s AND bitcoin_block IS NULL ORDER BY id ASC LIMIT %d", 'opentimestamps', 'confirmed', max( 1, $limit ) ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Record the Bitcoin block height of a proof that is confirmed.
	 *
	 * @param int $id    Stamp id.
	 * @param int $block Bitcoin block height.
	 * @return void
	 */
	public function set_block( int $id, int $block ): void {
		global $wpdb;
		$wpdb->update( TimestampTable::name(), array( 'bitcoin_block' => $block ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Put a proof back to pending, keeping its stored bytes so the next upgrade can complete it.
	 *
	 * @param int $id Stamp id.
	 * @return void
	 */
	public function mark_pending( int $id ): void {
		global $wpdb;
		$table = TimestampTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is constant-derived; values bound.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, confirmed_at = NULL WHERE id = %d", 'pending', $id ) );
	}

	/**
	 * Whether any confirmed proof exists for a log row.
	 *
	 * @param int $log_id Log row id.
	 * @return bool
	 */
	public function has_confirmed_for_log( int $log_id ): bool {
		global $wpdb;
		$table = TimestampTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE log_id = %d AND status = %s LIMIT 1", $log_id, 'confirmed' ) );
	}
}
