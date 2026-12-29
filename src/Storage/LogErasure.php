<?php
/**
 * Erasure of the personal data in log rows that passed the retention horizon.
 *
 * The statement inside a row (name, email, reason, user agent) is part of that row's hash, so the
 * row cannot simply be edited. Instead a chained `retention_erased` event first records, for each
 * row it names, a keyed digest of everything that stays in the row; only after that event is
 * stored are the payload, the customer email and the full IP blanked and the row marked erased
 * (`erased_by` = the event id, `erased_at`). LogRepository::verify_chain() accepts an erased row
 * only when its hash link holds and such an event names it with a matching digest, so blanking a
 * row by hand, changing what stays, or removing the event is still reported.
 *
 * Safe to interrupt: if the event is stored but the rows are not blanked (or only some are), the
 * rows still verify in full and the next run finishes the job.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Debug\Debug;
use WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retention erasure of the evidence log's personal data.
 */
final class LogErasure {

	/**
	 * Rows erased per run.
	 *
	 * @var int
	 */
	public const BATCH = 100;

	/** Outstanding order cleanups contain references only. */
	private const COPY_PREFIX = 'webwakeupwdb_erase_copy_';

	/**
	 * Events whose payload carries no personal data and stays: the consent wording and its hash.
	 *
	 * @var string[]
	 */
	private const KEEP_PAYLOAD = array( 'exemption_consent', LogRepository::EVENT_ERASED );

	/**
	 * Erase one batch of expired rows, then the plugin's other copies of the same data.
	 *
	 * @param int $cutoff Unix timestamp; rows created before it are expired.
	 * @param int $batch  Rows per run.
	 * @return int Rows erased.
	 */
	public function run( int $cutoff, int $batch = self::BATCH ): int {
		if ( $batch < 1 || ! LogTable::ready_for_erasure() ) {
			return 0;
		}
		OptionBatch::scan(
			self::COPY_PREFIX,
			'webwakeupwdb_erase_cursor',
			$batch,
			function ( string $name ): void {
				$reference = get_option( $name );
				if ( is_array( $reference ) && $this->clear_order_copies( $reference ) ) {
					delete_option( $name );
				}
			}
		);
		$this->purge_queued_rows( $cutoff );

		$repo = new LogRepository();
		$rows = $this->candidates( $repo, gmdate( 'Y-m-d H:i:s', $cutoff ), $batch );
		if ( empty( $rows ) ) {
			return 0;
		}

		$digests = array();
		foreach ( $rows as $row ) {
			$digests[] = array(
				'id'     => (int) $row['id'],
				'digest' => LogRepository::row_digest( $row ),
			);
		}

		// 1. The chained record comes first. No personal data in it: ids and digests only.
		$event_id = $repo->append_once(
			array(
				'request_uid' => wp_generate_uuid4(),
				'platform'    => '',
				'order_ref'   => '',
				'event'       => LogRepository::EVENT_ERASED,
				'payload'     => array(
					'rows'   => $digests,
					'cutoff' => gmdate( 'Y-m-d\TH:i:s\Z', $cutoff ),
				),
			)
		);
		if ( $event_id <= 0 ) {
			Debug::error( 'retention', 'log.erase_event_failed', array( 'rows' => count( $rows ) ) );
			return 0;
		}

		// 2. The plugin's own copies in the shop's order data (repeatable, so before the rows go).
		foreach ( $rows as $row ) {
			if ( ! $this->clear_or_defer( $row ) ) {
				return 0;
			}
		}

		// 3. Only now blank the rows. One statement, so a row is either untouched or erased.
		global $wpdb;
		$table = LogTable::name();
		$ids   = array_map( static fn( $row ) => (int) $row['id'], $rows );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders -- table name is constant-derived; ids are integers, other values bound.
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET payload_json = '', customer_email = '', ip_full = '', erased_at = %s, erased_by = %d WHERE erased_by = 0 AND id IN ( " . implode( ',', $ids ) . ' )',
				gmdate( 'Y-m-d H:i:s' ),
				$event_id
			)
		);
		if ( false === $done ) {
			Debug::error( 'retention', 'log.erase_update_failed', array( 'event_id' => $event_id ) );
			return 0;
		}

		delete_transient( 'webwakeupwdb_chain_status' );
		Debug::log( 'retention', 'log.erased', array( 'count' => (int) $done, 'event_id' => $event_id ) );

		if ( count( $rows ) >= $batch ) {
			wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention::CRON_HOOK );
		}
		return (int) $done;
	}

	/**
	 * Expired rows still holding their content whose own hash verifies, oldest first.
	 *
	 * A row that does not verify (altered, or blanked by hand) is never erased: erasing it would
	 * give the damage an erasure event and hide it from verify_chain(). Such rows are skipped and
	 * stay reported as broken.
	 *
	 * @param LogRepository $repo       Repository (for the per-row verification).
	 * @param string        $cutoff_gmt Cutoff as a GMT datetime.
	 * @param int           $batch      Rows wanted.
	 * @return array<int,array<string,mixed>>
	 */
	private function candidates( LogRepository $repo, string $cutoff_gmt, int $batch ): array {
		global $wpdb;
		$table  = LogTable::name();
		$keep   = implode( ',', array_fill( 0, count( self::KEEP_PAYLOAD ), '%s' ) );
		$found  = array();
		$cursor = 'webwakeupwdb_erase_scan';
		$last   = (int) get_option( $cursor, 0 );
		for ( $page = 0; $page < 10 && count( $found ) < $batch; $page++ ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders -- table name is constant-derived; generated placeholders, bound values.
			$chunk = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE erased_by = 0 AND created_at < %s AND id > %d AND event NOT IN ( {$keep} ) ORDER BY id ASC LIMIT %d",
					...array_merge( array( $cutoff_gmt, $last ), self::KEEP_PAYLOAD, array( $batch ) )
				),
				ARRAY_A
			);
			if ( empty( $chunk ) || ! is_array( $chunk ) ) {
				delete_option( $cursor );
				break;
			}
			foreach ( $chunk as $row ) {
				$last = (int) $row['id'];
				if ( $repo->verify_row( $row ) ) {
					if ( 'confirmed' === $row['event'] && ! $this->preserve_totals( $row ) ) {
						continue;
					}
					$found[] = $row;
					if ( count( $found ) >= $batch ) {
						break;
					}
				} else {
					Debug::warn( 'retention', 'log.erase_skipped_unverified', array( 'id' => $last ) );
				}
			}
		}
		// Long runs of deferred orders must not starve the rest of the log.
		if ( 10 === $page && count( $found ) < $batch ) {
			update_option( $cursor, $last, false );
		}
		return $found;
	}

	/**
	 * Preserve the legacy quantity source before erasing any confirmed row. Only a failing database defers the erasure.
	 *
	 * @param array $row Verified confirmation.
	 * @return bool Whether the evidence can be erased safely.
	 */
	private function preserve_totals( array $row ): bool {
		$platform = (string) $row['platform'];
		$ref      = (string) $row['order_ref'];
		$adapter  = Services::instance()->platforms->get( $platform );
		$order    = $adapter ? $adapter->get_order( $ref ) : null;
		if ( ! $order ) {
			// A deleted order or a removed platform must not keep personal data for ever. Should the
			// platform come back, an order without totals counts as withdrawn (WithdrawalScope).
			return '' === $GLOBALS['wpdb']->last_error;
		}
		if ( is_array( $adapter->get_meta( $ref, 'withdrawn' ) ) ) {
			return true;
		}
		$uid = (string) $adapter->get_meta( $ref, 'confirmed_uid' );
		if ( '' === $uid && ! $adapter->get_meta( $ref, 'status' ) && 'wb-requested' !== $order->status ) {
			return true;
		}
		$history = LegacyWithdrawals::state( $platform, $ref, $uid );
		if ( null === $history ) {
			return false;
		}
		$totals = $history['withdrawn'] ?? array();
		$adapter->set_meta( $ref, 'withdrawn', $totals );
		if ( method_exists( $adapter, 'refresh' ) ) {
			$adapter->refresh( $ref );
		}
		return $adapter->get_meta( $ref, 'withdrawn' ) === $totals;
	}

	/**
	 * A disabled adapter must not strand a copy when the source row disappears.
	 *
	 * @param array $row Log event or queued evidence.
	 * @return bool Whether cleanup succeeded or a durable retry exists.
	 */
	private function clear_or_defer( array $row ): bool {
		if ( ! in_array( $row['event'] ?? '', array( 'statement_submitted', 'confirmed' ), true ) ) {
			return true;
		}
		$reference = array(
			'platform'    => (string) $row['platform'],
			'order_ref'   => (string) $row['order_ref'],
			'request_uid' => (string) $row['request_uid'],
		);
		if ( $this->clear_order_copies( $reference ) ) {
			return true;
		}
		$name = self::COPY_PREFIX . md5( implode( '|', $reference ) );
		update_option( $name, $reference, false );
		return get_option( $name ) === $reference;
	}

	/**
	 * Clear only this UID and verify the write before retiring the retry marker.
	 *
	 * @param array $reference Platform, order reference and request UID.
	 * @return bool Whether the matching copies have gone.
	 */
	private function clear_order_copies( array $reference ): bool {
		$adapter = Services::instance()->platforms->get( (string) $reference['platform'] );
		$ref     = (string) $reference['order_ref'];
		$uid     = (string) $reference['request_uid'];
		if ( ! $adapter ) {
			return false;
		}
		// A deleted order may leave its copies behind (FluentCart keeps them in an option): look anyway.
		if ( ! $adapter->get_order( $ref ) && '' !== $GLOBALS['wpdb']->last_error ) {
			return false;
		}
		$recovery = 'recovery_' . $uid;
		$pending  = $adapter->get_meta( $ref, 'pending' );
		$clear    = array();
		if ( ! empty( $adapter->get_meta( $ref, $recovery ) ) ) {
			$clear[ $recovery ] = array();
		}
		if ( ( $pending['request_uid'] ?? null ) === $uid ) {
			$clear['pending'] = array();
		}
		if ( ! $clear ) {
			return true;
		}
		$adapter->batch_meta( $ref, $clear );
		if ( method_exists( $adapter, 'refresh' ) ) {
			$adapter->refresh( $ref );
		}
		$pending = $adapter->get_meta( $ref, 'pending' );
		return empty( $adapter->get_meta( $ref, $recovery ) ) && ( $pending['request_uid'] ?? null ) !== $uid;
	}

	/**
	 * Delete queued evidence writes (the retry copies of rows that could not be saved) past the horizon.
	 *
	 * Such an option holds the whole statement. It is normally gone within minutes; one that is
	 * still there after the retention period is data the shop no longer needs to keep.
	 *
	 * @param int $cutoff Unix timestamp.
	 * @return void
	 */
	private function purge_queued_rows( int $cutoff ): void {
		OptionBatch::scan(
			'webwakeupwdb_evidence_',
			'webwakeupwdb_erase_queue_cursor',
			200,
			function ( string $name ) use ( $cutoff ): void {
				$row = get_option( $name );
				$at  = is_array( $row ) ? strtotime( (string) ( $row['payload']['submitted_at'] ?? '' ) ) : false;
				if ( false !== $at && $at < $cutoff && $this->clear_or_defer( $row ) ) {
					delete_option( $name );
				}
			}
		);
	}
}
