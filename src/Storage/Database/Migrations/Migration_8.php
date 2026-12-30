<?php
/**
 * Migration 8 — remove the scheduled events left under the names used before 1.3.0.
 *
 * The 1.3.0 rename changed the cron hooks from `wwu_wb_*` to `webwakeupwdb_*` but left the
 * old events in place. Nothing listens to them any more, so they only repeat without effect.
 * The daily sweep under the current name is scheduled by ConsentRetention::register().
 *
 * Idempotent: on a site without those events it does nothing.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Storage\Database\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unschedule the pre-1.3.0 cron hooks.
 */
final class Migration_8 {

	/**
	 * Cron hooks of the versions before 1.3.0.
	 *
	 * @var string[]
	 */
	private const LEGACY_HOOKS = array(
		'wwu_wb_consent_retention_purge',
		'wwu_wb_timestamp_upgrade',
		'wwu_wb_deliver_webhook',
		'wwu_wb_complete_network_activation',
	);

	/**
	 * Apply the migration.
	 *
	 * @return void
	 */
	public static function up(): void {
		foreach ( self::LEGACY_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
}
