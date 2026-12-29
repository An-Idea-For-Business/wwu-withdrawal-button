<?php
/**
 * Retention / purge routine for the stored exemption-consent records.
 *
 * GDPR storage limitation (Art. 5(1)(e) + recital 39) requires a defined erasure
 * horizon — an "immutable forever" record is itself a defect. The defensible
 * period is tied to the limitation/prescription window for a contractual claim
 * (Italy: ordinary 10 years, art. 2946 c.c.), so the merchant-configurable
 * `webwakeupwdb_settings['retention_years']` (default 10) drives it.
 *
 * What is purged once the horizon passes:
 *   - Consent records (`consent` meta of the order, on WooCommerce, Easy Digital Downloads and
 *     FluentCart): the stored IP is erased. The verbatim wording + its SHA-256 hash are KEPT
 *     (they let the trader reconstruct what was agreed and are not, alone, identifying).
 *   - Immutable log: the NON-HASHED PII columns, the full IP (`ip_full`) and
 *     `customer_email`, are blanked on rows past the horizon. The hashed evidence commits only
 *     to the ANONYMISED IP, so the chain is never rewritten and stays verifiable.
 *   - Stored PDF receipts older than the horizon are deleted.
 *
 * The withdrawal statement inside each log row (name, email, reason, user agent) is hashed
 * evidence. At the horizon it is erased through a chained `retention_erased` event that keeps the
 * chain verifiable (see Storage\LogErasure); the consent wording and its hash stay.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 *
 * @see docs/legal/webwakeupwdb-exemption-consent-evidence-NOTE.md
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Core;

use WebWakeUpWdb\WithdrawalButton\Debug\Debug;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily consent-retention purge.
 */
final class ConsentRetention {

	/**
	 * Cron hook name.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'webwakeupwdb_consent_retention_purge';

	/**
	 * Orders processed per run (bounded; re-queues if more remain).
	 *
	 * @var int
	 */
	private const BATCH = 100;

	/**
	 * Register the cron callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'purge' ) );
	}

	/**
	 * Schedule the daily sweep (idempotent). Called on activation.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Clear the schedule. Called on deactivation.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Anonymise the IP on consent records older than the retention horizon.
	 *
	 * @return void
	 */
	public function purge(): void {
		// Record that the sweep ran (for the exemptions status panel).
		update_option( 'webwakeupwdb_consent_last_purge', gmdate( 'c' ), false );
		\WebWakeUpWdb\WithdrawalButton\Storage\LogRepository::requeue();

		$years  = (int) ( Settings::main()['retention_years'] ?? 10 );
		$years  = max( 1, min( 30, $years ) );
		$cutoff = time() - ( $years * YEAR_IN_SECONDS );

		// Immutable log: erase the non-hashed PII columns (full IP + customer email)
		// on rows past the horizon. Platform-agnostic, so it runs even when
		// WooCommerce is absent (the log can hold FluentCart / EDD rows too).
		$this->purge_log( $cutoff );
		( new \WebWakeUpWdb\WithdrawalButton\Storage\LogErasure() )->run( $cutoff, self::BATCH );

		$this->purge_receipts( $cutoff );
		$this->purge_woocommerce_consents( $cutoff, $years );
		$this->purge_option_or_meta_consents( $cutoff, 'edd', $this->edd_order_refs() );
		$this->purge_option_or_meta_consents( $cutoff, 'fluentcart', $this->fluentcart_order_refs() );
	}

	/**
	 * Delete stored PDF receipts older than the horizon (they carry the consumer's name and email).
	 *
	 * @param int $cutoff Unix timestamp.
	 * @return void
	 */
	private function purge_receipts( int $cutoff ): void {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'webwakeupwdb/receipts';
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$deleted = 0;
		foreach ( (array) glob( $dir . '/*.pdf' ) as $file ) {
			$mtime = filemtime( $file );
			if ( false !== $mtime && $mtime < $cutoff && wp_delete_file_from_directory( $file, $dir ) ) {
				++$deleted;
			}
		}
		if ( $deleted > 0 ) {
			Debug::log( 'retention', 'receipts.purged', array( 'count' => $deleted ) );
		}
	}

	/**
	 * Erase the IP from the consent records of expired WooCommerce orders.
	 *
	 * @param int $cutoff Unix timestamp.
	 * @param int $years  Retention years (for the debug line).
	 * @return void
	 */
	private function purge_woocommerce_consents( int $cutoff, int $years ): void {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$order_ids = wc_get_orders(
			array(
				'limit'        => self::BATCH,
				'return'       => 'ids',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'date_created' => '<' . $cutoff,
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded daily cron, not a hot path.
					array(
						'key'     => WEBWAKEUPWDB_META_PREFIX . 'consent',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => WEBWAKEUPWDB_META_PREFIX . 'consent_purged',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		if ( empty( $order_ids ) || ! is_array( $order_ids ) ) {
			return;
		}

		$purged = 0;
		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$entries = $order->get_meta( WEBWAKEUPWDB_META_PREFIX . 'consent' );
			if ( is_array( $entries ) && ! empty( $entries ) ) {
				list( $entries, $changed ) = self::erase_ips( $entries );
				if ( $changed ) {
					$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent', $entries );
				}
			}

			$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent_purged', gmdate( 'c' ) );
			$order->save();
			++$purged;
		}

		Debug::log(
			'retention',
			'consent.purged',
			array(
				'platform'   => 'woocommerce',
				'count'      => $purged,
				'years'      => $years,
				'cutoff_gmt' => gmdate( 'Y-m-d H:i:s', $cutoff ),
			)
		);

		// If the batch was full there may be more — run again shortly.
		if ( count( $order_ids ) >= self::BATCH ) {
			wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), self::CRON_HOOK );
		}
	}

	/**
	 * Erase the IP from consent entries and report whether anything changed.
	 *
	 * @param array $entries Consent entries.
	 * @return array{0:array,1:bool} The entries and whether an IP was erased.
	 */
	private static function erase_ips( array $entries ): array {
		$changed = false;
		foreach ( $entries as $i => $entry ) {
			$entry = (array) $entry;
			if ( '' !== (string) ( $entry['ip'] ?? '' ) ) {
				$entry['ip']           = '';
				$entry['ip_purged_at'] = gmdate( 'c' );
				$entries[ $i ]         = $entry;
				$changed               = true;
			}
		}
		return array( $entries, $changed );
	}

	/**
	 * Erase the IP from the consent records of one platform's orders (Easy Digital Downloads,
	 * FluentCart) through its adapter. The age of a record is the consent timestamp. Refs
	 * come oldest first, so the sweep stops at the first order that is still inside the horizon.
	 *
	 * @param int      $cutoff   Unix timestamp.
	 * @param string   $platform Adapter key.
	 * @param string[] $refs     Order references holding a consent record, oldest first.
	 * @return void
	 */
	private function purge_option_or_meta_consents( int $cutoff, string $platform, array $refs ): void {
		if ( empty( $refs ) ) {
			return;
		}
		$adapter = Services::instance()->platforms->get( $platform );
		if ( null === $adapter ) {
			return;
		}

		$purged = 0;
		foreach ( $refs as $ref ) {
			if ( $purged >= self::BATCH ) {
				wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), self::CRON_HOOK );
				break;
			}
			if ( '' !== (string) $adapter->get_meta( $ref, 'consent_purged' ) ) {
				continue;
			}
			$entries = $adapter->get_meta( $ref, 'consent' );
			if ( ! is_array( $entries ) || empty( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				$at = strtotime( (string) ( ( (array) $entry )['consented_at'] ?? '' ) );
				if ( false === $at || $at >= $cutoff ) {
					break 2; // Newer than the horizon (oldest first): nothing more to do.
				}
			}
			list( $entries, $changed ) = self::erase_ips( $entries );
			if ( $changed ) {
				$adapter->set_meta( $ref, 'consent', $entries );
			}
			$adapter->set_meta( $ref, 'consent_purged', gmdate( 'c' ) );
			++$purged;
		}

		if ( $purged > 0 ) {
			Debug::log( 'retention', 'consent.purged', array( 'platform' => $platform, 'count' => $purged ) );
		}
	}

	/**
	 * Easy Digital Downloads order ids that hold a consent record, oldest first.
	 *
	 * @return string[]
	 */
	private function edd_order_refs(): array {
		if ( ! function_exists( 'edd_get_order_meta' ) ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'edd_ordermeta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core-prefixed table name, bound values, bounded cron.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.edd_order_id FROM {$table} c WHERE c.meta_key = %s AND NOT EXISTS ( SELECT 1 FROM {$table} p WHERE p.edd_order_id = c.edd_order_id AND p.meta_key = %s ) ORDER BY c.edd_order_id ASC LIMIT 2000",
				'webwakeupwdb_consent',
				'webwakeupwdb_consent_purged'
			)
		);
		return array_map( 'strval', (array) $ids );
	}

	/**
	 * FluentCart order ids that hold a consent record (kept in per-order options), oldest first.
	 *
	 * @return string[]
	 */
	private function fluentcart_order_refs(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bounded daily cron over this plugin's own options.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value NOT LIKE %s ORDER BY option_id ASC LIMIT 5000",
				$wpdb->esc_like( 'webwakeupwdb_fc_' ) . '%',
				'%' . $wpdb->esc_like( '"consent_purged"' ) . '%'
			)
		);
		$ids   = array();
		foreach ( (array) $names as $name ) {
			$id = substr( (string) $name, strlen( 'webwakeupwdb_fc_' ) );
			if ( '' !== $id && ctype_digit( $id ) ) {
				$ids[] = (int) $id;
			}
		}
		sort( $ids );
		return array_map( 'strval', $ids );
	}

	/**
	 * Erase the non-hashed PII columns on immutable-log rows past the retention
	 * horizon (GDPR Art. 5(1)(e) storage limitation).
	 *
	 * ONLY `ip_full` (the full IP, never part of the hash) and `customer_email`
	 * (also never hashed) are blanked. The hashed evidence — which commits to the
	 * ANONYMISED IP and the event/contract data — is never touched, so the chain
	 * stays verifiable. Bounded per run; re-queues if the batch was full.
	 *
	 * @param int $cutoff Unix timestamp; rows created before it are purged.
	 * @return void
	 */
	private function purge_log( int $cutoff ): void {
		global $wpdb;
		$table      = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$cutoff_gmt = gmdate( 'Y-m-d H:i:s', $cutoff );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is constant-derived; all values are bound.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE created_at < %s AND ( ip_full <> '' OR customer_email <> '' ) ORDER BY id ASC LIMIT %d",
				$cutoff_gmt,
				self::BATCH
			)
		);
		if ( empty( $ids ) || ! is_array( $ids ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			$wpdb->update(
				$table,
				array(
					'ip_full'        => '',
					'customer_email' => '',
				),
				array( 'id' => (int) $id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}

		Debug::log( 'retention', 'log.purged', array( 'count' => count( $ids ), 'cutoff_gmt' => $cutoff_gmt ) );

		// More may remain — nudge a follow-up run (the daily cron continues anyway).
		if ( count( $ids ) >= self::BATCH ) {
			wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), self::CRON_HOOK );
		}
	}
}
