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
	 * Consent records read per window (Easy Digital Downloads, FluentCart).
	 *
	 * @var int
	 */
	private const LIST_LIMIT_EDD = 2000;

	/**
	 * Consent records read per window (FluentCart).
	 *
	 * @var int
	 */
	private const LIST_LIMIT_FLUENTCART = 5000;

	/**
	 * Register the cron callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'purge' ) );
		// WordPress does not run the activation hook when a plugin is updated, so a site that
		// came from a version with another hook name would never get the event. On `init`, because
		// scheduling reads the intervals of every plugin, whose names are translated from there on.
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/**
	 * Schedule the daily sweep (idempotent). Called on activation and on every load.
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
		\WebWakeUpWdb\WithdrawalButton\DurableMedium\ConfirmationDispatcher::requeue();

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
		$this->purge_option_or_meta_consents( $cutoff, 'edd', $this->edd_order_refs( $this->cursor( 'edd' ) ), self::LIST_LIMIT_EDD );
		$this->purge_option_or_meta_consents( $cutoff, 'fluentcart', $this->fluentcart_order_refs( $this->cursor( 'fluentcart' ) ), self::LIST_LIMIT_FLUENTCART );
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

		$due   = array(
			array(
				'key'     => WEBWAKEUPWDB_META_PREFIX . 'consent',
				'compare' => 'EXISTS',
			),
			array(
				'key'     => WEBWAKEUPWDB_META_PREFIX . 'consent_purged',
				'compare' => 'NOT EXISTS',
			),
		);
		$query = array(
			'limit'        => self::BATCH,
			'return'       => 'ids',
			'orderby'      => 'date',
			'order'        => 'ASC',
			'date_created' => '<' . $cutoff,
		);
		// WooCommerce ignores meta_query when orders are stored as posts: every run would get the same
		// oldest orders and never reach the others. There the condition goes in through its own filter.
		$as_posts = static function ( $args ) use ( $due ) {
			$args['meta_query'] = array_merge( (array) ( $args['meta_query'] ?? array() ), $due ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded daily cron, not a hot path.
			return $args;
		};
		$util     = '\\Automattic\\WooCommerce\\Utilities\\OrderUtil';
		if ( class_exists( $util ) && $util::custom_orders_table_usage_is_enabled() ) {
			$query['meta_query'] = $due; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- as above.
		}
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $as_posts );
		$order_ids = wc_get_orders( $query );
		remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $as_posts );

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
	 * FluentCart) through its adapter. The age of a record is the consent timestamp, which is
	 * independent of the order id: an order whose consent is recent or has no readable date is
	 * skipped, never a reason to stop. A cursor remembers how far the sweep got, so a long list
	 * is read window by window and every expired record is reached on a later run.
	 *
	 * @param int      $cutoff   Unix timestamp.
	 * @param string   $platform Adapter key.
	 * @param string[] $refs     Order references holding a consent record not yet purged, after the cursor, ascending.
	 * @param int      $limit    Size of the window the list was read with.
	 * @return void
	 */
	private function purge_option_or_meta_consents( int $cutoff, string $platform, array $refs, int $limit ): void {
		$adapter = empty( $refs ) ? null : Services::instance()->platforms->get( $platform );
		if ( null === $adapter ) {
			$this->set_cursor( $platform, 0 );
			return;
		}

		$purged = 0;
		$last   = 0;
		$more   = false;
		foreach ( $refs as $ref ) {
			if ( $purged >= self::BATCH ) {
				$more = true;
				break;
			}
			$last = (int) $ref;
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
					continue 2; // Not expired (or no readable date): leave this order, look at the next.
				}
			}
			list( $entries, $changed ) = self::erase_ips( $entries );
			if ( $changed ) {
				$adapter->set_meta( $ref, 'consent', $entries );
			}
			$adapter->set_meta( $ref, 'consent_purged', gmdate( 'c' ) );
			++$purged;
		}

		// A full window means more orders follow it: continue after the last one looked at.
		$window_full = count( $refs ) >= $limit;
		$this->set_cursor( $platform, $more || $window_full ? $last : 0 );
		if ( $more || $window_full ) {
			wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), self::CRON_HOOK );
		}

		if ( $purged > 0 ) {
			Debug::log( 'retention', 'consent.purged', array( 'platform' => $platform, 'count' => $purged ) );
		}
	}

	/**
	 * Where the last sweep of a platform's consent records stopped (an order id; 0 = from the start).
	 *
	 * @param string $platform Adapter key.
	 * @return int
	 */
	private function cursor( string $platform ): int {
		return (int) get_option( 'webwakeupwdb_retention_cursor_' . $platform, 0 );
	}

	/**
	 * Remember where the sweep stopped.
	 *
	 * @param string $platform Adapter key.
	 * @param int    $ref      Last order id looked at; 0 to start over.
	 * @return void
	 */
	private function set_cursor( string $platform, int $ref ): void {
		update_option( 'webwakeupwdb_retention_cursor_' . $platform, $ref, false );
	}

	/**
	 * Easy Digital Downloads order ids that hold a consent record, oldest first.
	 *
	 * @return string[]
	 */
	private function edd_order_refs( int $after = 0 ): array {
		if ( ! function_exists( 'edd_get_order_meta' ) ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'edd_ordermeta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core-prefixed table name, bound values, bounded cron.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.edd_order_id FROM {$table} c WHERE c.meta_key = %s AND c.edd_order_id > %d AND NOT EXISTS ( SELECT 1 FROM {$table} p WHERE p.edd_order_id = c.edd_order_id AND p.meta_key = %s ) ORDER BY c.edd_order_id ASC LIMIT %d",
				'webwakeupwdb_consent',
				$after,
				'webwakeupwdb_consent_purged',
				self::LIST_LIMIT_EDD
			)
		);
		return array_map( 'strval', (array) $ids );
	}

	/**
	 * FluentCart order ids that hold a consent record (kept in per-order options), oldest first.
	 *
	 * @return string[]
	 */
	private function fluentcart_order_refs( int $after = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bounded daily cron over this plugin's own options.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name, CAST( SUBSTRING( option_name, 17 ) AS UNSIGNED ) AS order_id FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s AND option_value NOT LIKE %s HAVING order_id > %d ORDER BY order_id ASC LIMIT %d",
				$wpdb->esc_like( 'webwakeupwdb_fc_' ) . '%',
				'%' . $wpdb->esc_like( '"consent"' ) . '%',
				'%' . $wpdb->esc_like( '"consent_purged"' ) . '%',
				$after,
				self::LIST_LIMIT_FLUENTCART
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
