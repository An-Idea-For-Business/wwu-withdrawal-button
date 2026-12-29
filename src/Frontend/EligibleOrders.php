<?php
/**
 * Builds the list of a logged-in customer's orders that are relevant to the
 * withdrawal function: those eligible to start a withdrawal now, plus those that
 * already have a withdrawal request (shown with their status).
 *
 * Shared by the WooCommerce My Account "Right of withdrawal" tab (WooMyAccount),
 * the FluentCart customer-portal endpoint (FluentCartPortal) and the public
 * [webwakeupwdb_form] page when opened without a specific order, so every surface
 * presents the customer with something actionable instead of an empty page.
 * Platform-agnostic: it merges the customer's WooCommerce and FluentCart orders,
 * each source guarded so an inactive platform simply contributes nothing.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Eligible-orders list builder.
 */
final class EligibleOrders {

	/**
	 * Orders read per query while filling the list.
	 *
	 * @var int
	 */
	private const BATCH = 20;

	/**
	 * Rows shown at most, per platform.
	 *
	 * @var int
	 */
	private const PAGE_SIZE = 20;

	/**
	 * Orders read at most, per platform, so the page stays fast for customers with a long history.
	 *
	 * @var int
	 */
	private const SCAN_CAP = 200;

	/**
	 * Whether the last list left orders unread (page full or scan cap reached).
	 *
	 * @var bool
	 */
	private static bool $truncated = false;

	/**
	 * Localized status label for an order that already has a withdrawal request.
	 *
	 * Single source of truth for the per-order surfaces (account order detail,
	 * FluentCart portal) so a request never shows the raw internal status (e.g.
	 * "pending"). A label can coexist with an eligible action.
	 *
	 * @param OrderDataSource      $adapter   Platform adapter.
	 * @param string               $order_ref Order reference.
	 * @param NormalizedOrder|null $order     Optional loaded order for legacy status detection.
	 * @return string Translated label, or '' if there is no request.
	 */
	public static function request_status_label( OrderDataSource $adapter, string $order_ref, ?NormalizedOrder $order = null ): string {
		// Refund wins: once the money is back, that is the most meaningful state.
		if ( $adapter->is_refunded( $order_ref ) ) {
			return __( 'Refunded', 'wwu-withdrawal-button' );
		}
		$labels = array();
		if ( method_exists( $adapter, 'is_partially_refunded' ) && $adapter->is_partially_refunded( $order_ref ) ) {
			$labels[] = __( 'Partially refunded', 'wwu-withdrawal-button' );
		}
		if ( $adapter->get_meta( $order_ref, 'processed_at' ) ) {
			$labels[] = __( 'Withdrawal handled', 'wwu-withdrawal-button' );
		} elseif ( ( $order && 'wb-requested' === $order->status ) || $adapter->get_meta( $order_ref, 'status' ) || $adapter->get_meta( $order_ref, 'confirmed_uid' ) ) {
			$labels[] = __( 'Withdrawal requested', 'wwu-withdrawal-button' );
		}
		return implode( ' — ', $labels );
	}

	/**
	 * Render the customer's withdrawal-relevant orders (or guidance when none).
	 *
	 * @param int $user_id Current user id.
	 * @return string
	 */
	public static function render_for_user( int $user_id ): string {
		// Merge orders from every active platform so a customer sees their
		// WooCommerce AND FluentCart orders in one chooser.
		self::$truncated = false;
		$rows            = array_merge( self::collect_woocommerce( $user_id ), self::collect_fluentcart( $user_id ), self::collect_edd( $user_id ) );

		$html = Template::render(
			'myaccount/withdrawal-list.php',
			array(
				'rows'       => $rows,
				'logged_in'  => $user_id > 0,
				'orders_url' => function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'orders' ) : '',
				'truncated'  => self::$truncated,
			)
		);

		// Opt-in admin diagnostic (?webwakeupwdb_diag=1): explains, per FluentCart order,
		// what was found and why it is shown/hidden. Admin-only, read-only, never
		// rendered for customers. Use it on the standalone public form page.
		if ( isset( $_GET['webwakeupwdb_diag'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin diagnostic, no state change.
			$html .= self::render_diagnostic( $user_id );
		}

		return $html;
	}

	/**
	 * Admin diagnostic block: why FluentCart orders are shown/hidden for a user.
	 *
	 * Re-runs the FluentCart customer/order lookup and reports, per order, the
	 * normalized status, country, item count and the applicability decision +
	 * reason — the exact information needed to tell which gate hides an order.
	 *
	 * @param int $user_id User id.
	 * @return string Escaped HTML block.
	 */
	private static function render_diagnostic( int $user_id ): string {
		$lines   = array();
		$wp_user = get_userdata( $user_id );
		$lines[] = 'WP user: #' . $user_id . ' <' . ( $wp_user ? $wp_user->user_email : '?' ) . '>';
		$lines[] = 'WooCommerce rows shown: ' . count( self::collect_woocommerce( $user_id ) );

		$adapter = Services::instance()->platforms->get( 'fluentcart' );
		if ( ! $adapter ) {
			$lines[] = 'FluentCart: adapter NOT active for this request.';
		} else {
			$customer_model = '\\FluentCart\\App\\Models\\Customer';
			$order_model    = '\\FluentCart\\App\\Models\\Order';
			if ( ! class_exists( $customer_model ) || ! class_exists( $order_model ) ) {
				$lines[] = 'FluentCart: models NOT found.';
			} else {
				try {
					$customer = $customer_model::where( 'user_id', $user_id )->first();
					$matched  = $customer ? 'by user_id' : '';
					if ( ! $customer && $wp_user ) {
						$customer = $customer_model::where( 'email', (string) $wp_user->user_email )->first();
						$matched  = $customer ? 'by email' : '';
					}
					if ( ! $customer || ! isset( $customer->id ) ) {
						$lines[] = 'FluentCart: NO customer row for this user (neither user_id nor email). Orders cannot be matched.';
					} else {
						$lines[]  = 'FluentCart customer: #' . (int) $customer->id . ' (matched ' . $matched . ')';
						$orders   = $order_model::where( 'customer_id', $customer->id )->orderBy( 'created_at', 'desc' )->take( self::BATCH )->get();
						$count    = is_countable( $orders ) ? count( $orders ) : 0;
						$lines[]  = 'FluentCart orders for customer: ' . $count;
						$orders   = \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter::unwrap_collection( $orders );
						$services = Services::instance();
						foreach ( $orders as $fc ) {
							$ref = isset( $fc->id ) ? (string) $fc->id : '';
							$no  = '' !== $ref ? $adapter->get_order( $ref ) : null;
							if ( ! $no ) {
								$lines[] = '  - order ' . $ref . ': get_order() returned null';
								continue;
							}
							$d       = $services->applicability->decide( $no );
							$lines[] = sprintf(
								'  - #%s: status="%s" country="%s" items=%d enabled=%s -> show=%s reason=%s',
								$no->number,
								$no->status,
								$no->country,
								count( (array) $no->items ),
								Settings::enabled() ? 'yes' : 'NO',
								$d->show ? 'YES' : 'no',
								$d->reason
							);
						}
					}
				} catch ( \Throwable $e ) {
					$lines[] = 'FluentCart probe threw: ' . $e->getMessage();
				}
			}
		}

		$body = esc_html( implode( "\n", $lines ) );
		return '<pre class="webwakeupwdb-diag" style="margin-top:24px;padding:12px;border:1px solid #ccd0d4;background:#fff;color:#1d2327;font:12px/1.5 monospace;white-space:pre-wrap;overflow:auto;">'
			. "WWU Withdrawal — diagnostic (admin only)\n" . $body . '</pre>';
	}

	/**
	 * Fill a list by reading the customer's orders in batches, newest first.
	 *
	 * Stops when the page is full, the orders end, or the scan cap is reached; in the first and
	 * last case the list is flagged as truncated so the customer is told.
	 *
	 * @param callable $fetch Returns the order references of one batch: fn( int $offset, int $limit ): string[].
	 * @param callable $row   Returns the list row of an order reference, or null to skip it.
	 * @return array<int,array<string,mixed>>
	 */
	private static function scan( callable $fetch, callable $row ): array {
		$rows    = array();
		$offset  = 0;
		$scanned = 0;
		while ( count( $rows ) < self::PAGE_SIZE && $scanned < self::SCAN_CAP ) {
			$refs = (array) $fetch( $offset, self::BATCH );
			if ( empty( $refs ) ) {
				return $rows; // The orders ended.
			}
			foreach ( $refs as $ref ) {
				++$scanned;
				$one = $row( (string) $ref );
				if ( null !== $one ) {
					$rows[] = $one;
					if ( count( $rows ) >= self::PAGE_SIZE ) {
						// Orders left unread in this batch (or after it): the customer is told.
						self::$truncated = self::$truncated || $scanned < $offset + count( $refs ) || count( $refs ) >= self::BATCH;
						return $rows;
					}
				}
			}
			$offset += count( $refs );
			if ( count( $refs ) < self::BATCH ) {
				return $rows; // A short batch is the last one.
			}
		}
		self::$truncated = true;
		return $rows;
	}

	/**
	 * Build the list row of one order, or null when it is neither actionable nor already requested.
	 *
	 * @param OrderDataSource $adapter Adapter.
	 * @param string          $ref     Order reference.
	 * @param string          $url     Link to the withdrawal form.
	 * @return array<string,mixed>|null
	 */
	private static function row_for( OrderDataSource $adapter, string $ref, string $url ): ?array {
		$order = $adapter->get_order( $ref );
		if ( ! $order ) {
			return null;
		}
		$services     = Services::instance();
		$status_label = self::request_status_label( $adapter, $order->order_ref, $order );
		$eligible     = Settings::enabled() && $services->applicability->decide( $order )->show;
		// Hide orders that are neither actionable nor already requested.
		if ( '' === $status_label && ! $eligible ) {
			return null;
		}
		$locale = '' !== $order->locale ? $order->locale : determine_locale();
		return array(
			'number'   => (string) $order->number,
			'date'     => $order->created ? wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $order->created->getTimestamp() ) : '',
			'status'   => $status_label,
			'eligible' => $eligible,
			'url'      => $url,
			'label'    => $services->labels->withdraw_label( $order->country, $locale ),
		);
	}

	/**
	 * Collect the customer's withdrawal-relevant FluentCart orders.
	 *
	 * @param int $user_id Current user id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function collect_fluentcart( int $user_id ): array {
		if ( $user_id <= 0 || ! \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter::should_render() ) {
			return array();
		}
		$adapter = Services::instance()->platforms->get( 'fluentcart' );
		if ( ! $adapter ) {
			return array();
		}
		$customer_model = '\\FluentCart\\App\\Models\\Customer';
		$order_model    = '\\FluentCart\\App\\Models\\Order';
		if ( ! class_exists( $customer_model ) || ! class_exists( $order_model ) ) {
			return array();
		}
		try {
			$customer = $customer_model::where( 'user_id', $user_id )->first();
			// Some FluentCart customers are not linked to a WP user id (guest / manual checkout): match by email.
			if ( ! $customer || ! isset( $customer->id ) ) {
				$wp_user = get_userdata( $user_id );
				$wp_mail = $wp_user ? (string) $wp_user->user_email : '';
				if ( '' !== $wp_mail ) {
					$customer = $customer_model::where( 'email', $wp_mail )->first();
				}
			}
			if ( ! $customer || ! isset( $customer->id ) ) {
				return array();
			}
			$customer_id = $customer->id;
		} catch ( \Throwable $e ) {
			return array();
		}

		return self::scan(
			static function ( int $offset, int $limit ) use ( $order_model, $customer_id ): array {
				try {
					// Unwrap the Eloquent collection: casting it with (array) reads its internals, not the ids.
					return array_map( 'strval', \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter::unwrap_collection( $order_model::where( 'customer_id', $customer_id )->orderBy( 'created_at', 'desc' )->skip( $offset )->take( $limit )->pluck( 'id' ) ) );
				} catch ( \Throwable $e ) {
					return array();
				}
			},
			static function ( string $ref ) use ( $adapter ): ?array {
				return self::row_for( $adapter, $ref, self::fluentcart_form_url( $ref ) );
			}
		);
	}

	/**
	 * Collect the customer's withdrawal-relevant Easy Digital Downloads orders.
	 *
	 * @param int $user_id Current user id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function collect_edd( int $user_id ): array {
		if ( $user_id <= 0 || ! function_exists( 'edd_get_orders' ) ) {
			return array();
		}
		$adapter = Services::instance()->platforms->get( 'edd' );
		if ( ! $adapter ) {
			return array();
		}
		return self::scan(
			static function ( int $offset, int $limit ) use ( $user_id ): array {
				return array_map(
					'strval',
					(array) edd_get_orders(
						array(
							'user_id' => $user_id,
							'type'    => 'sale',
							'number'  => $limit,
							'offset'  => $offset,
							'orderby' => 'date_created',
							'order'   => 'DESC',
							'fields'  => 'ids',
						)
					)
				);
			},
			static function ( string $ref ) use ( $adapter ): ?array {
				return self::row_for( $adapter, $ref, self::form_url( $ref, 'edd' ) );
			}
		);
	}

	/**
	 * Collect the customer's withdrawal-relevant WooCommerce orders.
	 *
	 * @param int $user_id Current user id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function collect_woocommerce( int $user_id ): array {
		if ( $user_id <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$adapter = Services::instance()->platforms->get( 'woocommerce' );
		if ( ! $adapter ) {
			return array();
		}
		return self::scan(
			static function ( int $offset, int $limit ) use ( $user_id ): array {
				return array_map(
					'strval',
					(array) wc_get_orders(
						array(
							'customer_id' => $user_id,
							'limit'       => $limit,
							'offset'      => $offset,
							'orderby'     => 'date',
							'order'       => 'DESC',
							'type'        => 'shop_order',
							'return'      => 'ids',
						)
					)
				);
			},
			static function ( string $ref ) use ( $adapter ): ?array {
				return self::row_for( $adapter, $ref, self::form_url( $ref ) );
			}
		);
	}

	/**
	 * URL of the withdrawal form for a FluentCart order.
	 *
	 * Prefers the standalone public form page (a normal WordPress page that always
	 * renders the two-step form with our CSS/JS enqueued) so the link works on
	 * FluentCart-only stores too — where the WooCommerce account endpoint that
	 * {@see self::form_url()} relies on does not exist. Falls back to form_url().
	 *
	 * @param string $order_ref Order reference.
	 * @return string
	 */
	private static function fluentcart_form_url( string $order_ref ): string {
		$settings = (array) get_option( 'webwakeupwdb_settings', array() );
		$page_id  = (int) ( $settings['public_form_page_id'] ?? 0 );
		if ( $page_id > 0 ) {
			$permalink = get_permalink( $page_id );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				return add_query_arg(
					array(
						'webwakeupwdb_order'    => rawurlencode( $order_ref ),
						'webwakeupwdb_platform' => 'fluentcart',
					),
					$permalink
				);
			}
		}
		return self::form_url( $order_ref, 'fluentcart' );
	}

	/**
	 * URL of the withdrawal form for an order, viewer-aware.
	 *
	 * Delegates to the shared WithdrawalUrl helper so guests are routed to the
	 * public form page instead of the login-gated account endpoint.
	 *
	 * @param string $order_ref Order reference.
	 * @param string $platform  Adapter key of the order.
	 * @return string
	 */
	private static function form_url( string $order_ref, string $platform = 'woocommerce' ): string {
		return OrderAccess::with_platform( WithdrawalUrl::resolve( $order_ref ), $platform );
	}
}
