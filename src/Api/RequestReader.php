<?php
/**
 * Lean, PII-scoped reader over the immutable log for the public read API + webhook.
 *
 * This is the single place that decides WHAT a withdrawal request looks like when
 * it leaves the plugin boundary (REST response or outbound webhook). The crux is
 * privacy: the evidence log stores the raw consumer IP and the hash-chain
 * internals, and NONE of that is ever exposed here. The list omits the email
 * entirely; the detail + webhook expose the email (already in the merchant's
 * order) but never the IP, the prev_hash, or the user agent. The row_hash is
 * surfaced so an external system can verify integrity without seeing the IP that
 * went into it.
 *
 * Refunds apply to the order, while processing belongs to a single request.
 * Use cumulative refund evidence and consult the adapter for legacy events
 * without a scope and platforms without a WooCommerce refund hook.
 *
 * @see \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository
 * @see \WebWakeUpWdb\WithdrawalButton\Admin\RequestsDashboard
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Api;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read model for the automations API.
 */
final class RequestReader {

	/**
	 * Hard cap on page size (mirrors the SPEC; protects the read endpoints).
	 *
	 * @var int
	 */
	public const MAX_PER_PAGE = 100;

	/**
	 * Valid status filter values (also the derived status vocabulary).
	 *
	 * @var string[]
	 */
	public const STATUSES = array( 'open', 'processed', 'partially_refunded', 'refunded' );

	/**
	 * Paginated list of confirmed withdrawal requests (lean rows, no email/IP).
	 *
	 * @param array $filters {
	 *     @type string $platform Platform key (exact match).
	 *     @type string $status   One of open|processed|partially_refunded|refunded.
	 *     @type string $after    ISO date (Y-m-d) lower bound on created_at (UTC).
	 *     @type string $before   ISO date (Y-m-d) upper bound on created_at (UTC).
	 * }
	 * @param int $page     1-based page.
	 * @param int $per_page Page size (clamped to 1..MAX_PER_PAGE).
	 * @return array{rows:array<int,array<string,mixed>>,total:int,pages:int,page:int,per_page:int}
	 */
	public function list( array $filters, int $page, int $per_page ): array {
		global $wpdb;
		$table = LogTable::name();

		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;

		list( $where_sql, $args ) = $this->build_where( $filters );

		$status = (string) ( $filters['status'] ?? '' );
		if ( in_array( $status, self::STATUSES, true ) ) {
			// Only keep the requested page in memory. Count using the same status
			// resolver as detail(), including native refunds and legacy events.
			$matches = array();
			$total   = 0;
			$cursor  = PHP_INT_MAX;
			do {
				$bounds = array_merge( $args, array( $cursor, self::MAX_PER_PAGE ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$batch  = $wpdb->get_results(
					$wpdb->prepare( "SELECT t.id, t.request_uid FROM {$table} t WHERE {$where_sql} AND t.id < %d ORDER BY t.id DESC LIMIT %d", ...$bounds ),
					ARRAY_A
				);
				$batch  = (array) $batch;
				$states = $this->statuses_for_uids( array_column( $batch, 'request_uid' ) );
				foreach ( $batch as $entry ) {
					$cursor = (int) $entry['id'];
					if ( $status === $states[ $entry['request_uid'] ] ) {
						if ( $total >= $offset && count( $matches ) < $per_page ) {
							$matches[] = $cursor;
						}
						++$total;
					}
				}
			} while ( isset( $batch[ self::MAX_PER_PAGE - 1 ] ) );

			$where_sql = $matches ? 't.id IN (' . implode( ',', array_fill( 0, count( $matches ), '%d' ) ) . ')' : '1 = 0';
			$args      = $matches;
			$offset    = 0;
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} t WHERE {$where_sql}", ...$args ) );
		}

		// A failed upgrade may have added just one of the two columns.
		$columns   = LogTable::columns();
		$erasure   = in_array( 'erased_by', $columns, true ) ? ', t.erased_by' : '';
		$erasure  .= in_array( 'erased_at', $columns, true ) ? ', t.erased_at' : '';
		$page_args = array_merge( $args, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
		$db_rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT t.id, t.request_uid, t.platform, t.order_ref, t.payload_json, t.created_at{$erasure} FROM {$table} t WHERE {$where_sql} ORDER BY t.id DESC LIMIT %d OFFSET %d", ...$page_args ),
			ARRAY_A
		);
		$db_rows = is_array( $db_rows ) ? $db_rows : array();

		$uids     = array_values( array_filter( array_map( static fn( $r ) => (string) ( $r['request_uid'] ?? '' ), $db_rows ) ) );
		$statuses = $this->statuses_for_uids( $uids );

		$rows = array();
		foreach ( $db_rows as $r ) {
			$uid    = (string) ( $r['request_uid'] ?? '' );
			$rows[] = $this->lean_row( $r, $statuses[ $uid ] ?? 'open' );
		}

		return array(
			'rows'     => $rows,
			'total'    => $total,
			'pages'    => (int) ceil( $total / $per_page ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * One confirmed request, with the email + product selection (no IP, no chain
	 * internals beyond the row_hash). Null when the uid is unknown.
	 *
	 * @param string $request_uid Request UID.
	 * @return array<string,mixed>|null
	 */
	public function detail( string $request_uid ): ?array {
		$row = $this->confirmed_row( $request_uid );
		if ( null === $row ) {
			return null;
		}
		$payload = $this->payload( $row );
		$status  = $this->statuses_for_uids( array( $request_uid ) )[ $request_uid ] ?? 'open';

		$products = ( isset( $payload['statement']['products'] ) && is_array( $payload['statement']['products'] ) )
			? array_values( array_map( 'strval', $payload['statement']['products'] ) )
			: array();
		$product_quantities = ( isset( $payload['statement']['product_quantities'] ) && is_array( $payload['statement']['product_quantities'] ) )
			? array_map( 'intval', $payload['statement']['product_quantities'] )
			: array();

		return array_merge(
			$this->lean_row( $row, $status ),
			array(
				'consumer_email' => (string) ( $row['customer_email'] ?? '' ),
				'products'       => $products,
				'product_quantities' => $product_quantities,
				'submitted_at'   => (string) ( $payload['submitted_at'] ?? $row['created_at'] ?? '' ),
				'days_left'      => isset( $payload['days_left'] ) ? (int) $payload['days_left'] : null,
				'row_hash'       => (string) ( $row['row_hash'] ?? '' ),
			)
		);
	}

	/**
	 * Per-order withdrawal status for an order-management integration.
	 *
	 * @param string $platform  Platform key.
	 * @param string $order_ref Order reference.
	 * @return array{withdrawn:bool,status:string,request_uid?:string,created_at?:string}|null
	 *         Null when the platform/order is unknown to the plugin (→ 404); a
	 *         `{ withdrawn:false }` shape when the order is known but has no request.
	 */
	public function order_status( string $platform, string $order_ref ): ?array {
		global $wpdb;
		$table = LogTable::name();

		// Any log row for this order means the order is "known" to the plugin.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$known = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE platform = %s AND order_ref = %s", $platform, $order_ref )
		);
		if ( 0 === $known ) {
			return null; // Unknown order → 404 at the route.
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$confirmed = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT request_uid, created_at FROM {$table} WHERE platform = %s AND order_ref = %s AND event = %s ORDER BY id DESC LIMIT 1",
				$platform,
				$order_ref,
				'confirmed'
			),
			ARRAY_A
		);

		if ( ! is_array( $confirmed ) || empty( $confirmed['request_uid'] ) ) {
			return array( 'withdrawn' => false, 'status' => 'none' );
		}

		$uid    = (string) $confirmed['request_uid'];
		$status = $this->statuses_for_uids( array( $uid ) )[ $uid ] ?? 'open';

		return array(
			'withdrawn'   => true,
			'status'      => $status,
			'request_uid' => $uid,
			'created_at'  => $this->iso( (string) $confirmed['created_at'] ),
		);
	}

	/**
	 * Build the outbound-webhook payload for a confirmed request, or null if the
	 * uid is unknown. Same privacy rules as detail() (email yes, IP never).
	 *
	 * @param string $request_uid Request UID.
	 * @return array<string,mixed>|null
	 */
	public function webhook_payload( string $request_uid ): ?array {
		$row = $this->confirmed_row( $request_uid );
		if ( null === $row ) {
			return null;
		}
		$payload = $this->payload( $row );
		$status  = $this->statuses_for_uids( array( $request_uid ) )[ $request_uid ] ?? 'open';

		return array(
			'event'          => 'withdrawal.confirmed',
			'request_uid'    => (string) ( $row['request_uid'] ?? '' ),
			'platform'       => (string) ( $row['platform'] ?? '' ),
			'order_ref'      => (string) ( $row['order_ref'] ?? '' ),
			'order_number'   => (string) ( $payload['order_number'] ?? $row['order_ref'] ?? '' ),
			'consumer_email' => (string) ( $row['customer_email'] ?? '' ),
			'status'         => $status,
			'country'        => (string) ( $payload['country'] ?? '' ),
			'within_window'  => LogRepository::is_erased( $row ) ? null : (bool) ( $payload['within_window'] ?? true ),
			'created_at'     => $this->iso( (string) ( $row['created_at'] ?? '' ) ),
			'row_hash'       => (string) ( $row['row_hash'] ?? '' ),
		);
	}

	/* --------------------------------------------------------------------- *
	 * Internals
	 * --------------------------------------------------------------------- */

	/**
	 * Shape a lean list row (NO email, NO IP, NO chain internals).
	 *
	 * @param array  $row    DB row (associative).
	 * @param string $status Derived status.
	 * @return array<string,mixed>
	 */
	private function lean_row( array $row, string $status ): array {
		$payload = $this->payload( $row );
		return array(
			'request_uid'   => (string) ( $row['request_uid'] ?? '' ),
			'platform'      => (string) ( $row['platform'] ?? '' ),
			'order_ref'     => (string) ( $row['order_ref'] ?? '' ),
			'order_number'  => (string) ( $payload['order_number'] ?? $row['order_ref'] ?? '' ),
			'status'        => $status,
			'country'       => (string) ( $payload['country'] ?? '' ),
			// Null once the statement is erased at the end of the retention period.
			'within_window' => LogRepository::is_erased( $row ) ? null : (bool) ( $payload['within_window'] ?? true ),
			'erased_at'     => LogRepository::is_erased( $row ) && ! empty( $row['erased_at'] ) ? $this->iso( (string) $row['erased_at'] ) : null,
			'created_at'    => $this->iso( (string) ( $row['created_at'] ?? '' ) ),
		);
	}

	/**
	 * Decode a row's payload_json safely.
	 *
	 * @param array $row DB row.
	 * @return array<string,mixed>
	 */
	private function payload( array $row ): array {
		$decoded = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Fetch the confirmed row for a uid (full row, internal use only).
	 *
	 * @param string $request_uid Request UID.
	 * @return array<string,mixed>|null
	 */
	private function confirmed_row( string $request_uid ): ?array {
		global $wpdb;
		$table = LogTable::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE request_uid = %s AND event = %s LIMIT 1", $request_uid, 'confirmed' ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Derive status for a set of uids in a single query.
	 *
	 * @param string[] $uids Request UIDs.
	 * @return array<string,string> uid → open|processed|partially_refunded|refunded.
	 */
	private function statuses_for_uids( array $uids ): array {
		$uids = array_values( array_unique( array_filter( array_map( 'strval', $uids ) ) ) );
		if ( empty( $uids ) ) {
			return array();
		}

		global $wpdb;
		$table = LogTable::name();

		$placeholders = implode( ',', array_fill( 0, count( $uids ), '%s' ) );
		$args         = array_merge( array( '"partial_refund":true', 'refund_issued', 'request_processed', 'confirmed' ), $uids );
		// Read indexed order and UID histories. Only table names and generated placeholders are interpolated.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.request_uid, t.platform, t.order_ref, r.payload_json, p.id AS processed,
				LOCATE( %s, t.payload_json ) AS partial_at_confirmation
				FROM {$table} t
				LEFT JOIN {$table} r ON r.platform = t.platform AND r.order_ref = t.order_ref AND r.event = %s
				LEFT JOIN {$table} p ON p.request_uid = t.request_uid AND p.event = %s
				WHERE t.event = %s AND t.request_uid IN ( {$placeholders} )",
				...$args
			),
			ARRAY_A
		);
		$map  = array_fill_keys( $uids, 'open' );
		foreach ( (array) $rows as $row ) {
			$uid = $row['request_uid'];
			if ( 'refunded' === $map[ $uid ] ) {
				continue;
			}
			$partial = $this->payload( $row )['partial'] ?? null;
			// Old WooCommerce events omitted scope. Other stores have no refund recorder.
			if ( null === $partial && ( null !== $row['payload_json'] || 'woocommerce' !== $row['platform'] ) ) {
				$adapter = Services::instance()->platforms->get( $row['platform'] );
				$ref     = $row['order_ref'];
				if ( $adapter && $adapter->is_refunded( $ref ) ) {
					$partial = false;
				} elseif ( null !== $row['payload_json'] || ( $adapter && method_exists( $adapter, 'is_partially_refunded' ) && $adapter->is_partially_refunded( $ref ) ) ) {
					$partial = true;
				}
			}
			if ( false === $partial ) {
				$map[ $uid ] = 'refunded';
			} elseif ( $partial || $row['partial_at_confirmation'] ) {
				$map[ $uid ] = 'partially_refunded';
			} elseif ( $row['processed'] && 'open' === $map[ $uid ] ) {
				$map[ $uid ] = 'processed';
			}
		}
		return $map;
	}

	/**
	 * Build the WHERE clause + bound args for the list/count queries.
	 *
	 * @param array $filters Raw filters.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function build_where( array $filters ): array {
		$where = array( 't.event = %s' );
		$args  = array( 'confirmed' );

		$platform = isset( $filters['platform'] ) ? (string) $filters['platform'] : '';
		if ( '' !== $platform ) {
			$where[] = 't.platform = %s';
			$args[]  = $platform;
		}

		$after = $this->date_bound( $filters['after'] ?? '', true );
		if ( '' !== $after ) {
			$where[] = 't.created_at >= %s';
			$args[]  = $after;
		}

		$before = $this->date_bound( $filters['before'] ?? '', false );
		if ( '' !== $before ) {
			$where[] = 't.created_at <= %s';
			$args[]  = $before;
		}

		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Validate an ISO date (Y-m-d) and turn it into a UTC datetime bound.
	 *
	 * @param mixed $value Raw input.
	 * @param bool  $start True for the day's start (00:00:00), false for end (23:59:59).
	 * @return string Empty string when the input is not a valid Y-m-d date.
	 */
	private function date_bound( $value, bool $start ): string {
		$value = trim( (string) $value );
		if ( '' === $value || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		$dt = \DateTime::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $value ) {
			return '';
		}
		return $value . ( $start ? ' 00:00:00' : ' 23:59:59' );
	}

	/**
	 * Normalise a stored UTC datetime ("Y-m-d H:i:s") to ISO-8601 Z.
	 *
	 * @param string $value Stored datetime.
	 * @return string
	 */
	private function iso( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		// Re-emit a canonical UTC "Z" string from the two shapes we actually store:
		// ISO-8601 (submitted_at, gmdate Y-m-d\TH:i:s\Z) and the log's "Y-m-d H:i:s".
		// Never echo an unparseable value straight back out (audit INFO-2).
		$utc = new \DateTimeZone( 'UTC' );
		foreach ( array( 'Y-m-d\TH:i:s\Z', 'Y-m-d H:i:s' ) as $fmt ) {
			$dt = \DateTimeImmutable::createFromFormat( $fmt, $value, $utc );
			if ( $dt instanceof \DateTimeImmutable ) {
				return $dt->format( 'Y-m-d\TH:i:s\Z' );
			}
		}
		// Last resort: a permissive parse; fall back to '' rather than echo garbage.
		try {
			return ( new \DateTimeImmutable( $value, $utc ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( \Exception $e ) {
			return '';
		}
	}
}
