<?php
/**
 * Migration 7 — columns and index for the erasure of expired personal data.
 *
 * Adds `erased_at` / `erased_by` (set when a row's personal data is erased at the end of the
 * retention period) and `idx_erase`. dbDelta adds what is missing and leaves existing rows alone.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage\Database\Migrations;

use WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable;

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
		dbDelta( LogTable::create_sql() );
		return LogTable::has_schema( array( 'idx_erase' ), array( 'erased_at', 'erased_by' ) );
	}
}
