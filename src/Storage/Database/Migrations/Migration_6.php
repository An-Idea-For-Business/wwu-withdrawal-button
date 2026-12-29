<?php
/**
 * Migration 6 — index for the evidence listings (event, id).
 *
 * The Requests dashboard and the evidence views filter the log by `event` and page by id;
 * without an index that is a full scan of the table on every view. Repair only plugin-owned index
 * definitions and leave existing rows and unrelated keys untouched.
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
 * Add the (event, id) index to the log table.
 */
final class Migration_6 {

	/**
	 * Apply the migration.
	 *
	 * @return bool False when the schema was not created, so the version is not advanced.
	 */
	public static function up(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		LogTable::upgrade();
		return LogTable::has_schema( array( 'idx_event' ), array() );
	}
}
