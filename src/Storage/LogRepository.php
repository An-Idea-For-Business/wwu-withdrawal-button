<?php
/**
 * Append-only repository for the immutable withdrawal log.
 *
 * The ONLY write path is append(): there is no update or delete. Inserts are
 * serialised with a named MySQL lock so the global hash chain is computed
 * against the true latest row even under concurrency (withdrawal write volume is
 * low, so the lock is cheap).
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable;
use WebWakeUpWdb\WithdrawalButton\Debug\Debug;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Append-only log repository.
 */
final class LogRepository {

	/**
	 * Retry hook for individual failed writes.
	 *
	 * @var string
	 */
	public const RETRY_HOOK = 'webwakeupwdb_retry_evidence';

	/**
	 * Append a row to the immutable log.
	 *
	 * @param array $row {
	 *     @type string $request_uid    UUID of the withdrawal request.
	 *     @type string $platform       Platform key.
	 *     @type string $order_ref      Order reference.
	 *     @type string $customer_email Customer email.
	 *     @type string $event          Event slug.
	 *     @type array  $payload        Full evidence payload (statement, ua, locale, …).
	 *     @type string $ip_address     Raw IP (legal evidence).
	 *     @type int    $ots_proof_id   Optional timestamp proof id.
	 * }
	 * @return int Inserted row id, 0 on failure, or the negative id of the row that already confirms this request.
	 */
	public function append( array $row ): int {
		$id = $this->insert( $row );
		if ( 0 !== $id ) {
			return $id;
		}

		// Keep personal data out of cron arguments. One job per failed write:
		// two subscriptions and multiple mail attempts can share a UID and event.
		$key                            = wp_generate_uuid4();
		$row['payload']['submitted_at'] = $row['payload']['submitted_at'] ?? gmdate( 'Y-m-d\TH:i:s\Z' );
		$queued                         = add_option( 'webwakeupwdb_evidence_' . $key, $row, '', false )
			&& wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RETRY_HOOK, array( $key ) );
		$this->alert( $row, $queued, $key );
		return 0;
	}

	/**
	 * Alert the merchant even when the evidence table itself is unavailable.
	 *
	 * @param array  $row    Failed event.
	 * @param bool   $queued Whether recovery was scheduled.
	 * @param string $key Recovery job ID.
	 * @return void
	 */
	private function alert( array $row, bool $queued, string $key ): void {
		$message  = $queued
			? __( 'Evidence could not be saved. An automatic retry is scheduled.', 'wwu-withdrawal-button' )
			: __( 'Evidence could not be saved or scheduled for retry. Please check the database and WP-Cron immediately.', 'wwu-withdrawal-button' );
		$message .= ' ' . $row['event'] . ' — ' . $row['request_uid'];
		set_transient( 'webwakeupwdb_evidence_failed', array( $key, $message ), WEEK_IN_SECONDS );
		$adapter = Services::instance()->platforms->get( $row['platform'] );
		if ( $adapter ) {
			$adapter->add_note( $row['order_ref'], $message );
		}
	}

	/**
	 * Replay only the failed insert, never the withdrawal or mail side effects.
	 *
	 * @param string $key Opaque job ID.
	 * @return void
	 */
	public function retry( string $key ): void {
		$option = 'webwakeupwdb_evidence_' . $key;
		$row    = get_option( $option );
		if ( ! is_array( $row ) ) {
			return;
		}
		$id = $this->insert( $row );
		if ( ! $id ) {
			if ( ! wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::RETRY_HOOK, array( $key ) ) ) {
				$this->alert( $row, false, $key );
			}
			return;
		}
		delete_option( $option );
		$notice = get_transient( 'webwakeupwdb_evidence_failed' );
		if ( ( $notice[0] ?? '' ) === $key ) {
			delete_transient( 'webwakeupwdb_evidence_failed' );
		}
		if ( $id > 0 && 'confirmed' === $row['event'] ) {
			$adapter = Services::instance()->platforms->get( $row['platform'] );
			if ( $adapter ) {
				$adapter->set_meta( $row['order_ref'], 'recovery_' . $row['request_uid'], array() );
			}
			do_action( 'webwakeupwdb_confirmation_recovered', $row['request_uid'] );
		}
	}

	/**
	 * Schedule again the waiting writes that lost their event, e.g. because the plugin was
	 * deactivated in the meantime. Runs with the daily retention sweep and on activation.
	 *
	 * @return void
	 */
	public static function requeue(): void {
		global $wpdb;
		$prefix = 'webwakeupwdb_evidence_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- this plugin's own options, normally none.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT 200", $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$args = array( substr( (string) $name, strlen( $prefix ) ) );
			if ( ! wp_next_scheduled( self::RETRY_HOOK, $args ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RETRY_HOOK, $args );
			}
		}
	}

	/**
	 * Name of the lock that serialises appends to this site's log.
	 *
	 * Lock names belong to the whole database server, so the name includes the
	 * database and the table prefix: two shops on one server never wait for each other.
	 *
	 * @return string
	 */
	public static function lock_name(): string {
		return 'webwakeupwdb_' . md5( DB_NAME . '|' . LogTable::name() );
	}

	/**
	 * Insert one event under the chain lock.
	 *
	 * @param array $row Evidence fields.
	 * @return int Inserted ID, zero on failure, or the negative ID of an earlier confirmation of the same request.
	 */
	private function insert( array $row ): int {
		global $wpdb;
		$table = LogTable::name();

		$created_at = gmdate( 'Y-m-d H:i:s' );
		$payload    = isset( $row['payload'] ) && is_array( $row['payload'] ) ? $row['payload'] : array();

		// Acquire the append lock so prev_hash reflects the real latest row.
		// If the lock cannot be acquired we MUST abort: appending without it could
		// compute prev_hash against a stale latest row and corrupt the chain.
		$got_lock = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), 5 ) );
		if ( 1 !== $got_lock ) {
			Debug::error( 'log', 'append_lock_failed', array( 'event' => (string) ( $row['event'] ?? '' ) ) );
			return 0;
		}

		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$prev_hash = (string) $wpdb->get_var( "SELECT row_hash FROM {$table} ORDER BY id DESC LIMIT 1" );
			if ( '' !== $wpdb->last_error ) {
				Debug::error( 'log', 'chain_head_unavailable', array( 'event' => $row['event'] ) );
				return 0;
			}
			if ( '' === $prev_hash ) {
				$prev_hash = LogChain::genesis();
			}
			// A request is confirmed once. The order lock is not enough on its own: before MySQL 5.7.5 and
			// MariaDB 10.0.2 taking this lock drops it, and a listener of the event below may confirm again.
			if ( 'confirmed' === ( $row['event'] ?? '' ) && '' !== (string) ( $row['request_uid'] ?? '' ) ) {
				$earlier = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE request_uid = %s AND event = 'confirmed' LIMIT 1", $row['request_uid'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( $earlier || '' !== $wpdb->last_error ) {
					return -$earlier;
				}
			}

			// IP handling (chain v2 / GDPR storage limitation): the hash commits to
			// the ANONYMISED IP (data-minimised, retained permanently), while the
			// FULL IP is stored separately in ip_full — kept for the legal window,
			// then blanked by the retention purge. ip_full is NOT part of the hashed
			// evidence, so erasing it later never breaks the chain.
			$raw_ip  = (string) ( $row['ip_address'] ?? '' );
			$anon_ip = \WebWakeUpWdb\WithdrawalButton\Security\ClientInfo::anonymize_ip( $raw_ip );

			$evidence = array(
				'request_uid' => (string) ( $row['request_uid'] ?? '' ),
				'platform'    => (string) ( $row['platform'] ?? '' ),
				'order_ref'   => (string) ( $row['order_ref'] ?? '' ),
				'event'       => (string) ( $row['event'] ?? '' ),
				'payload'     => $payload,
				'ip_address'  => $anon_ip,
				'created_at'  => $created_at,
			);
			$row_hash = LogChain::compute( $prev_hash, $evidence, LogChain::VERSION );

			$ok = $wpdb->insert(
				$table,
				array(
					'request_uid'    => $evidence['request_uid'],
					'platform'       => $evidence['platform'],
					'order_ref'      => $evidence['order_ref'],
					'customer_email' => (string) ( $row['customer_email'] ?? '' ),
					'event'          => $evidence['event'],
					'payload_json'   => (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
					'ip_address'     => $anon_ip,
					'ip_full'        => $raw_ip,
					'prev_hash'      => $prev_hash,
					'row_hash'       => $row_hash,
					'chain_version'  => LogChain::VERSION,
					'ots_proof_id'   => isset( $row['ots_proof_id'] ) ? (int) $row['ots_proof_id'] : null,
					'created_at'     => $created_at,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
			);

			$id = $ok ? (int) $wpdb->insert_id : 0;
		} finally {
			if ( 1 === $got_lock ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
			}
		}

		if ( $id > 0 ) {
			Debug::log( 'log', 'appended', array( 'id' => $id, 'event' => $evidence['event'], 'order_ref' => $evidence['order_ref'] ) );
			/**
			 * Fires after a row is written to the immutable log.
			 *
			 * @param int    $id    Log row id.
			 * @param string $event Event slug.
			 * @param array  $row   The submitted row.
			 */
			do_action( 'webwakeupwdb_log_written', $id, $evidence['event'], $row );
		} else {
			Debug::error( 'log', 'append_failed', array( 'db_error' => $wpdb->last_error ) );
		}

		return $id;
	}

	/**
	 * Fetch the log rows for an order, oldest first.
	 *
	 * @param string $platform  Platform key.
	 * @param string $order_ref Order reference.
	 * @return array<int,array<string,mixed>>
	 */
	public function for_order( string $platform, string $order_ref ): array {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE platform = %s AND order_ref = %s ORDER BY id ASC", $platform, $order_ref ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fetch a single row by request UID + event.
	 *
	 * @param string $request_uid Request UID.
	 * @param string $event       Event slug.
	 * @return array<string,mixed>|null
	 */
	public function find( string $request_uid, string $event ): ?array {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE request_uid = %s AND event = %s LIMIT 1", $request_uid, $event ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * List recent confirmed withdrawal requests (for the admin dashboard).
	 *
	 * @param int $limit  Max rows.
	 * @param int $offset Offset.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_confirmed( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event = %s ORDER BY id DESC LIMIT %d OFFSET %d",
				'confirmed',
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count confirmed withdrawal requests.
	 *
	 * @return int
	 */
	public function count_confirmed(): int {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE event = %s", 'confirmed' ) );
	}

	/**
	 * List recent log rows for a given event (READ-ONLY — admin evidence views).
	 *
	 * The evidence log is the cross-platform, tamper-evident source of record: every
	 * platform's checkout-consent capture appends an `exemption_consent` row here, so
	 * reading by event is how an admin screen sees WooCommerce, EDD and FluentCart
	 * uniformly. Pure SELECT — it never writes to or mutates the append-only chain.
	 *
	 * @param string $event  Event slug (e.g. 'exemption_consent').
	 * @param int    $limit  Max rows.
	 * @param int    $offset Offset.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_by_event( string $event, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event = %s ORDER BY id DESC LIMIT %d OFFSET %d",
				$event,
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count log rows for a given event (READ-ONLY).
	 *
	 * @param string $event Event slug.
	 * @return int
	 */
	public function count_by_event( string $event ): int {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE event = %s", $event ) );
	}

	/**
	 * Verify a single stored row's own hash (cheap O(1) integrity check).
	 *
	 * Recomputes row_hash from the row's evidence fields + its stored prev_hash.
	 * Used by the public verify endpoint instead of scanning the whole chain.
	 *
	 * @param array $row A stored log row (associative).
	 * @return bool
	 */
	public function verify_row( array $row ): bool {
		if ( self::is_erased( $row ) ) {
			$cache = array();
			return self::ERASED_OK === $this->check_erased( $row, $cache );
		}
		$evidence = array(
			'request_uid' => (string) ( $row['request_uid'] ?? '' ),
			'platform'    => (string) ( $row['platform'] ?? '' ),
			'order_ref'   => (string) ( $row['order_ref'] ?? '' ),
			'event'       => (string) ( $row['event'] ?? '' ),
			'payload'     => json_decode( (string) ( $row['payload_json'] ?? '' ), true ) ?: array(),
			'ip_address'  => (string) ( $row['ip_address'] ?? '' ),
			'created_at'  => (string) ( $row['created_at'] ?? '' ),
		);
		// Verify with the formula the row was written under (1 = legacy SHA-256,
		// 2+ = HMAC). Rows are fetched with SELECT *, so chain_version is present; a
		// row that predates the column defaults to 1.
		$version  = isset( $row['chain_version'] ) ? (int) $row['chain_version'] : 1;
		$computed = LogChain::compute( (string) ( $row['prev_hash'] ?? '' ), $evidence, $version );
		return hash_equals( $computed, (string) ( $row['row_hash'] ?? '' ) );
	}

	/**
	 * Event slug of the chained record that announces an erasure of expired personal data.
	 *
	 * @var string
	 */
	public const EVENT_ERASED = 'retention_erased';

	/**
	 * Outcomes of check_erased().
	 */
	private const ERASED_OK     = 'ok';
	private const ERASED_BROKEN = 'broken';
	private const ERASED_ERROR  = 'error';

	/**
	 * Append a system event once, without queueing a retry or alerting on failure.
	 *
	 * The retention job uses this: when the write fails it must change nothing and simply try
	 * again on its next run.
	 *
	 * @param array $row Evidence fields, as for append().
	 * @return int Inserted row id, 0 on failure.
	 */
	public function append_once( array $row ): int {
		return $this->insert( $row );
	}

	/**
	 * Whether a stored row has had its personal data erased at the end of the retention period.
	 *
	 * @param array $row Stored row.
	 * @return bool
	 */
	public static function is_erased( array $row ): bool {
		return (int) ( $row['erased_by'] ?? 0 ) > 0;
	}

	/**
	 * The sentence shown where the consumer's data used to be, for an erased row.
	 *
	 * @param array $row Stored erased row.
	 * @return string Plain text ("" when the row is not erased).
	 */
	public static function erased_label( array $row ): string {
		if ( ! self::is_erased( $row ) ) {
			return '';
		}
		$gmt  = (string) ( $row['erased_at'] ?? '' );
		$date = '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ? get_date_from_gmt( $gmt, (string) get_option( 'date_format', 'Y-m-d' ) ) : '';
		if ( '' === $date ) {
			return __( 'Personal data erased, end of the retention period', 'wwu-withdrawal-button' );
		}
		/* translators: %s: date on which the personal data was erased. */
		return sprintf( __( 'Personal data erased on %s, end of the retention period', 'wwu-withdrawal-button' ), $date );
	}

	/**
	 * Keyed digest of what stays in a row after its personal data is erased.
	 *
	 * The row hash of an erased row cannot be recomputed (the payload it committed to is gone), so
	 * the chained erasure event stores this digest of every field that remains. A later change to
	 * any of them, or a row blanked without the event, no longer verifies.
	 *
	 * @param array $row Stored row (before or after the erasure: these fields do not change).
	 * @return string 64-char hex digest.
	 */
	public static function row_digest( array $row ): string {
		$fields = array(
			(string) ( $row['request_uid'] ?? '' ),
			(string) ( $row['platform'] ?? '' ),
			(string) ( $row['order_ref'] ?? '' ),
			(string) ( $row['event'] ?? '' ),
			(string) ( $row['ip_address'] ?? '' ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['prev_hash'] ?? '' ),
			(string) ( $row['row_hash'] ?? '' ),
			(int) ( $row['chain_version'] ?? 1 ),
		);
		return hash_hmac( 'sha256', (string) wp_json_encode( $fields ), \WebWakeUpWdb\WithdrawalButton\Security\Secret::get() );
	}

	/**
	 * Check an erased row against the chained erasure event that names it.
	 *
	 * The row must hold no personal data any more, and the event it points to must be a genuine
	 * chained row (its own hash verifies), come later in the chain and list this row with the
	 * digest of what remains. The link to the neighbouring rows is checked by verify_chain().
	 *
	 * @param array $row   Stored erased row.
	 * @param array $cache Small cache of already read events, keyed by id (by reference).
	 * @return string One of the ERASED_* constants.
	 */
	private function check_erased( array $row, array &$cache ): string {
		global $wpdb;
		foreach ( array( 'payload_json', 'customer_email', 'ip_full' ) as $column ) {
			if ( '' !== (string) ( $row[ $column ] ?? '' ) ) {
				return self::ERASED_BROKEN;
			}
		}
		$event_id = (int) $row['erased_by'];
		if ( $event_id <= (int) ( $row['id'] ?? 0 ) ) {
			return self::ERASED_BROKEN;
		}

		if ( ! isset( $cache[ $event_id ] ) ) {
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from LogTable::name(); values are bound.
			$event = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LogTable::name() . ' WHERE id = %d AND event = %s', $event_id, self::EVENT_ERASED ), ARRAY_A );
			if ( '' !== (string) $wpdb->last_error ) {
				return self::ERASED_ERROR;
			}
			$digests = null;
			if ( is_array( $event ) && ! self::is_erased( $event ) && $this->verify_row( $event ) ) {
				$digests = array();
				$payload = json_decode( (string) $event['payload_json'], true );
				foreach ( (array) ( is_array( $payload ) ? ( $payload['rows'] ?? array() ) : array() ) as $entry ) {
					if ( is_array( $entry ) && isset( $entry['id'], $entry['digest'] ) ) {
						$digests[ (int) $entry['id'] ] = (string) $entry['digest'];
					}
				}
			}
			if ( count( $cache ) >= 4 ) {
				// Drop the oldest entry; keys are event ids, which array_shift() would renumber.
				unset( $cache[ array_key_first( $cache ) ] );
			}
			$cache[ $event_id ] = $digests;
		}

		$digests = $cache[ $event_id ];
		$id      = (int) ( $row['id'] ?? 0 );
		if ( ! is_array( $digests ) || ! isset( $digests[ $id ] ) ) {
			return self::ERASED_BROKEN;
		}
		return hash_equals( $digests[ $id ], self::row_digest( $row ) ) ? self::ERASED_OK : self::ERASED_BROKEN;
	}

	/**
	 * Result of verify_chain() when the log could not be read: neither intact nor broken.
	 *
	 * @var int
	 */
	public const COULD_NOT_VERIFY = -1;

	/**
	 * Rows read per query while verifying, so memory stays bounded however long the log is.
	 *
	 * @var int
	 */
	private const VERIFY_BATCH = 500;

	/**
	 * Cached whole-chain integrity status for the admin dashboard.
	 *
	 * Caches a definitive verify_chain() result (intact or the broken row) in a transient so the
	 * (potentially O(n)) scan runs at most once per cache window, never on a public request.
	 * A database error is never cached: the next view tries again.
	 *
	 * @param int $ttl Cache lifetime in seconds.
	 * @return int First broken row id, 0 if intact, or COULD_NOT_VERIFY.
	 */
	public function chain_status_cached( int $ttl = 900 ): int {
		$cached = get_transient( 'webwakeupwdb_chain_status' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$broken = $this->verify_chain();
		if ( self::COULD_NOT_VERIFY !== $broken ) {
			set_transient( 'webwakeupwdb_chain_status', $broken, $ttl );
		}
		return $broken;
	}

	/**
	 * Verify the global hash chain.
	 *
	 * Reads the log in batches by primary key (bounded memory). A database error is reported as
	 * COULD_NOT_VERIFY, never as "intact": callers must treat only an explicit 0 as intact.
	 *
	 * @param int $limit Max rows to scan (0 = all).
	 * @return int The id of the first broken row, 0 if the chain is intact, COULD_NOT_VERIFY if it could not be read.
	 */
	public function verify_chain( int $limit = 0 ): int {
		global $wpdb;
		$table         = LogTable::name();
		$expected_prev = LogChain::genesis();
		$last_id       = 0;
		$seen          = 0;
		$events        = array();

		while ( true ) {
			$batch = self::VERIFY_BATCH;
			if ( $limit > 0 ) {
				$batch = min( $batch, $limit - $seen );
				if ( $batch <= 0 ) {
					break;
				}
			}
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from LogTable::name(); values are bound.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, request_uid, platform, order_ref, customer_email, event, payload_json, ip_address, ip_full, prev_hash, row_hash, chain_version, erased_by, created_at FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d",
					$last_id,
					$batch
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				return self::COULD_NOT_VERIFY;
			}
			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				if ( ! hash_equals( $expected_prev, (string) $row['prev_hash'] ) ) {
					return (int) $row['id'];
				}
				if ( self::is_erased( $row ) ) {
					// Erased at the end of the retention period: the link above holds, the content
					// is gone, so the chained erasure event stands in for the row hash.
					$check = $this->check_erased( $row, $events );
					if ( self::ERASED_ERROR === $check ) {
						return self::COULD_NOT_VERIFY;
					}
					if ( self::ERASED_OK !== $check ) {
						return (int) $row['id'];
					}
					$expected_prev = (string) $row['row_hash'];
					$last_id       = (int) $row['id'];
					++$seen;
					continue;
				}
				$evidence = array(
					'request_uid' => (string) $row['request_uid'],
					'platform'    => (string) $row['platform'],
					'order_ref'   => (string) $row['order_ref'],
					'event'       => (string) $row['event'],
					'payload'     => json_decode( (string) $row['payload_json'], true ) ?: array(),
					'ip_address'  => (string) $row['ip_address'],
					'created_at'  => (string) $row['created_at'],
				);
				$computed = LogChain::compute( (string) $row['prev_hash'], $evidence, isset( $row['chain_version'] ) ? (int) $row['chain_version'] : 1 );
				if ( ! hash_equals( $computed, (string) $row['row_hash'] ) ) {
					return (int) $row['id'];
				}
				$expected_prev = (string) $row['row_hash'];
				$last_id       = (int) $row['id'];
				++$seen;
			}
			unset( $rows );
		}
		return 0;
	}
}
