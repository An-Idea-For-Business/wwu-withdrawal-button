<?php
/**
 * Uninstall cleanup for WWU Withdrawal Button.
 *
 * IMPORTANT — legal-hold default: the immutable withdrawal log and its timestamp
 * proofs are EVIDENCE. By default this uninstaller KEEPS those two tables and the
 * per-site secret, and removes only configuration options, transients and cron.
 * Set webwakeupwdb_settings['erase_on_uninstall'] = true to also drop the evidence
 * tables (irreversible — only do this once you are certain no dispute is pending).
 *
 * Self-contained: no plugin classes are loaded here.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean a single site (current blog context).
 *
 * @return void
 */
function webwakeupwdb_uninstall_cleanup_site(): void {
	global $wpdb;

	$settings  = get_option( 'webwakeupwdb_settings', array() );
	$erase_all = is_array( $settings ) && ! empty( $settings['erase_on_uninstall'] );

	// Configuration options (always removed).
	$options = array(
		'webwakeupwdb_settings',
		'webwakeupwdb_applicability',
		'webwakeupwdb_labels',
		'webwakeupwdb_exclusions',
		'webwakeupwdb_timestamp',
		'webwakeupwdb_compliance',
		'webwakeupwdb_debug',
		'webwakeupwdb_webhook',
		'webwakeupwdb_db_version',
		'webwakeupwdb_flush_pending',
		'webwakeupwdb_clauses',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Any other configuration option of the plugin (everything except the signing secret, the
	// FluentCart per-order records and the work still waiting: evidence to write, receipts to send,
	// order copies to erase. They follow the erase choice below).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'webwakeupwdb\\_%' AND option_name NOT LIKE 'webwakeupwdb\\_fc\\_%' AND option_name NOT LIKE 'webwakeupwdb\\_evidence\\_%' AND option_name NOT LIKE 'webwakeupwdb\\_receipt\\_wait\\_%' AND option_name NOT LIKE 'webwakeupwdb\\_erase\\_copy\\_%' AND option_name <> 'webwakeupwdb_secret'" );

	// Cached values (they would expire on their own, but nothing would read them again).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_webwakeupwdb\\_%' OR option_name LIKE '\\_transient\\_timeout\\_webwakeupwdb\\_%'" );

	// Scheduled events: clear every instance whatever its arguments (webhook retries and the
	// network provisioning batches carry arguments, which wp_clear_scheduled_hook() would not match).
	foreach ( array( 'webwakeupwdb_complete_network_activation', 'webwakeupwdb_timestamp_upgrade', 'webwakeupwdb_consent_retention_purge', 'webwakeupwdb_deliver_webhook', 'webwakeupwdb_retry_evidence', 'webwakeupwdb_retry_receipt' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	if ( $erase_all ) {
		// Irreversible, only on explicit opt-in: ALL stored evidence goes. Evidence tables, the
		// per-order records of every platform (consents, withdrawal state), the stored PDF
		// receipts and the signing secret. Without the opt-in all of this is preserved.
		$log_table = $wpdb->prefix . 'webwakeupwdb_log';
		$ts_table  = $wpdb->prefix . 'webwakeupwdb_timestamps';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE IF EXISTS {$log_table}" );
		$wpdb->query( "DROP TABLE IF EXISTS {$ts_table}" );

		// FluentCart per-order records and the waiting work (options).
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'webwakeupwdb\\_fc\\_%' OR option_name LIKE 'webwakeupwdb\\_evidence\\_%' OR option_name LIKE 'webwakeupwdb\\_receipt\\_wait\\_%' OR option_name LIKE 'webwakeupwdb\\_erase\\_copy\\_%'" );
		// Order meta: WooCommerce (posts storage and HPOS, with the block checkout's own fields) and
		// Easy Digital Downloads. Only keys that start with the plugin's prefix on that platform.
		$woo_keys = "meta_key LIKE '\\_webwakeupwdb\\_%' OR meta_key LIKE '\\_wc\\_other/webwakeupwdb/%'";
		$stores   = array(
			$wpdb->postmeta                  => $woo_keys,
			$wpdb->prefix . 'wc_orders_meta' => $woo_keys,
			$wpdb->prefix . 'edd_ordermeta'  => "meta_key LIKE 'webwakeupwdb\\_%'",
		);
		foreach ( $stores as $meta_table => $keys ) {
			if ( $meta_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meta_table ) ) ) ) {
				$wpdb->query( "DELETE FROM {$meta_table} WHERE {$keys}" );
			}
		}
		// phpcs:enable

		// Stored PDF receipts.
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'webwakeupwdb/receipts';
		if ( is_dir( $dir ) ) {
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}

		delete_option( 'webwakeupwdb_secret' );
	}
}

if ( is_multisite() ) {
	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		webwakeupwdb_uninstall_cleanup_site();
		restore_current_blog();
	}
} else {
	webwakeupwdb_uninstall_cleanup_site();
}
