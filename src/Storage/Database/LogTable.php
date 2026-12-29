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
	 * @return string
	 */
	public static function create_sql(): string {
		global $wpdb;
		$table   = self::name();
		$charset = $wpdb->get_charset_collate();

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
			KEY idx_created (created_at),
			KEY idx_event (event, id),
			KEY idx_erase (erased_by, created_at)
		) {$charset};";
	}

	/**
	 * Whether the table has all the named indexes and columns, read from the database itself.
	 *
	 * Migrations use this to confirm their result instead of trusting dbDelta().
	 *
	 * @param string[] $indexes Index names.
	 * @param string[] $columns Column names.
	 * @return bool
	 */
	public static function has_schema( array $indexes, array $columns = array() ): bool {
		global $wpdb;
		$table = self::name();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is a constant-derived identifier.
		$have_indexes = (array) $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is a constant-derived identifier.
		$have_columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		return ! array_diff( $indexes, $have_indexes ) && ! array_diff( $columns, $have_columns );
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
