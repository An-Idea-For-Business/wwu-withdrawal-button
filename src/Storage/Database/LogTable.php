<?php
/**
 * Schema definition for the immutable, append-only, hash-chained withdrawal log.
 *
 * This table holds the legally-required evidence of every withdrawal event
 * (Italian "log immodificabile": date, time, IP, contract data). It is:
 *   - APPEND-ONLY: there is no updated_at/deleted_at column and no code path
 *     that updates or deletes a row — with ONE deliberate exception: the GDPR
 *     retention purge (ConsentRetention, LogErasure) blanks personal data once the
 *     retention horizon passes: the NON-HASHED columns (ip_full, customer_email) and
 *     the payload, the latter only after a chained `retention_erased` event has
 *     recorded a digest of what stays (`erased_by` / `erased_at` mark such a row).
 *   - HASH-CHAINED: each row stores prev_hash + row_hash forming a global chain;
 *     altering or removing any row breaks verification from that point onward.
 *     From schema v3 (plugin 1.1.0) the hash is keyed (HMAC, see LogChain). Each
 *     row records its `chain_version` so legacy v1 rows still verify.
 *
 * Columns of note (v3):
 *   - ip_address    the ANONYMISED IP (e.g. last octet zeroed) — part of the hash.
 *   - ip_full       the full IP — NOT hashed, retained for the legal window then
 *                   blanked by the retention purge (GDPR storage limitation).
 *   - chain_version the LogChain format the row was written under (1 = legacy).
 *   - DATETIME (never TIMESTAMP): TIMESTAMP can auto-update on row change in some
 *     MySQL configurations, which would silently destroy tamper-evidence.
 *
 * @see \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository
 * @see \WebWakeUpWdb\WithdrawalButton\Storage\LogChain
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable withdrawal log table.
 */
final class LogTable {

	/**
	 * Unprefixed table suffix.
	 *
	 * @var string
	 */
	public const SUFFIX = 'webwakeupwdb_log';

	/**
	 * Fully-qualified table name including the site table prefix.
	 *
	 * @return string
	 */
	public static function name(): string {
		global $wpdb;
		return $wpdb->prefix . self::SUFFIX;
	}

	/**
	 * dbDelta-compatible CREATE TABLE statement.
	 *
	 * dbDelta quirks honoured here:
	 *   - two spaces after "PRIMARY KEY";
	 *   - table name NOT wrapped in backticks;
	 *   - KEY (not INDEX) for secondary indexes;
	 *   - $wpdb->get_charset_collate() for charset.
	 *
	 * @param string[] $skip Indexes being replaced separately.
	 * @return string
	 */
	public static function create_sql( array $skip = array() ): string {
		global $wpdb;
		$table   = self::name();
		$charset = $wpdb->get_charset_collate();
		$keys    = '';
		foreach ( self::INDEXES as $name => $columns ) {
			if ( ! in_array( $name, $skip, true ) ) {
				$keys .= ",\n\t\t\tKEY {$name} (" . implode( ', ', $columns ) . ')';
			}
		}

		return "CREATE TABLE {$table} (
			id             bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			request_uid    char(36) NOT NULL,
			platform       varchar(20) NOT NULL DEFAULT 'woocommerce',
			order_ref      varchar(64) NOT NULL DEFAULT '',
			customer_email varchar(255) NOT NULL DEFAULT '',
			event          varchar(40) NOT NULL DEFAULT '',
			payload_json   longtext NOT NULL,
			ip_address     varchar(45) NOT NULL DEFAULT '',
			ip_full        varchar(45) NOT NULL DEFAULT '',
			prev_hash      char(64) NOT NULL DEFAULT '',
			row_hash       char(64) NOT NULL DEFAULT '',
			chain_version  tinyint(3) unsigned NOT NULL DEFAULT 1,
			ots_proof_id   bigint(20) unsigned DEFAULT NULL,
			erased_at      datetime DEFAULT NULL,
			erased_by      bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at     datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_request (request_uid),
			KEY idx_order (platform, order_ref),
			KEY idx_email (customer_email(60)),
			KEY idx_created (created_at){$keys}
		) {$charset};";
	}

	/** Only these two plugin indexes may be replaced during an upgrade. */
	private const INDEXES = array(
		'idx_event' => array( 'event', 'id' ),
		'idx_erase' => array( 'erased_by', 'created_at' ),
	);

	/**
	 * Read the ordered key parts. A prefix index cannot stand in for the full column.
	 *
	 * @return array Index name to ordered column names.
	 */
	private static function indexes(): array {
		global $wpdb;
		$indexes = array();
		$rows    = $wpdb->get_results( 'SHOW INDEX FROM ' . self::name(), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$name = strtolower( (string) $row['Key_name'] );
			$indexes[ $name ][ (int) $row['Seq_in_index'] ] = ! isset( $row['Sub_part'] ) ? $row['Column_name'] : '';
		}
		foreach ( $indexes as $name => $parts ) {
			ksort( $parts );
			$indexes[ $name ] = array_values( $parts );
		}
		return $indexes;
	}

	/**
	 * Let dbDelta add missing columns and indexes. Repair conflicting names in one ALTER
	 * so a denied replacement leaves the old index intact.
	 *
	 * @return void
	 */
	public static function upgrade(): void {
		global $wpdb;
		$table    = self::name();
		$existing = self::indexes();
		$repairs  = array();
		foreach ( self::INDEXES as $name => $columns ) {
			if ( isset( $existing[ $name ] ) && $existing[ $name ] !== $columns ) {
				$parts            = implode( ', ', $columns );
				$repairs[ $name ] = "DROP INDEX {$name}, ADD INDEX {$name} ({$parts})";
			}
		}
		dbDelta( self::create_sql( array_keys( $repairs ) ) );
		if ( $repairs ) {
			$wpdb->query( "ALTER TABLE {$table} " . implode( ', ', $repairs ) );
		}
	}

	/**
	 * Check the actual index definitions and columns after a migration.
	 *
	 * @param string[] $indexes Required index names.
	 * @param string[] $columns Required column names.
	 * @return bool
	 */
	public static function has_schema( array $indexes, array $columns = array() ): bool {
		$actual = self::indexes();
		foreach ( $indexes as $name ) {
			if ( ! isset( $actual[ $name ] ) || ( isset( self::INDEXES[ $name ] ) && self::INDEXES[ $name ] !== $actual[ $name ] ) ) {
				return false;
			}
		}
		return ! $columns || ! array_diff( $columns, self::columns() );
	}

	/** @return string[] Columns available even during a partial upgrade. */
	public static function columns(): array {
		global $wpdb;
		return (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . self::name() );
	}

	/** @return bool Whether both the migration and the live table allow erasure. */
	public static function ready_for_erasure(): bool {
		return (int) get_option( \WebWakeUpWdb\WithdrawalButton\Core\Migrator::OPTION_DB_VERSION ) >= 7
			&& self::has_schema( array_keys( self::INDEXES ), array( 'erased_at', 'erased_by' ) );
	}

	/**
	 * Drop the table. Called only from uninstall (never on deactivation).
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;
		$table = self::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is a constant-derived identifier.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}
