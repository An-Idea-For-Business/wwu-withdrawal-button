<?php
/**
 * WooCommerce My Account surfaces for the withdrawal function.
 *
 * Adds: a button on the Orders list, a button/notice on the single order view,
 * and a dedicated account endpoint tab that renders the two-step form for a
 * chosen order (and lists the customer's prior requests). The button is rendered
 * only when the applicability engine says so, with the statutory label resolved
 * per consumer country/locale.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Frontend\ExemptionNoteRenderer;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * My Account integration.
 */
final class WooMyAccount {

	/**
	 * Endpoint slug (configurable).
	 *
	 * @var string
	 */
	private $endpoint;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$settings       = (array) get_option( 'webwakeupwdb_settings', array() );
		$this->endpoint = sanitize_title( (string) ( $settings['endpoint_slug'] ?? 'wwu-withdrawal' ) );
	}

	/**
	 * Wire hooks (frontend only, WooCommerce active).
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ), 0 );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		add_action( 'woocommerce_account_' . $this->endpoint . '_endpoint', array( $this, 'render_endpoint' ) );

		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'orders_list_action' ), 50, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_detail_button' ) );
	}

	/**
	 * Register the rewrite endpoint.
	 *
	 * @return void
	 */
	public function add_endpoint(): void {
		add_rewrite_endpoint( $this->endpoint, EP_ROOT | EP_PAGES );
	}

	/**
	 * Map the endpoint to a query var.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function add_query_var( array $vars ): array {
		$vars[ $this->endpoint ] = $this->endpoint;
		return $vars;
	}

	/**
	 * Add the account-menu item (before Logout).
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public function add_menu_item( array $items ): array {
		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		if ( null !== $logout ) {
			unset( $items['customer-logout'] );
		}
		$items[ $this->endpoint ] = __( 'Right of withdrawal', 'wwu-withdrawal-button' );
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	/**
	 * Render the endpoint tab: the form for a chosen order, else the request list.
	 *
	 * @return void
	 */
	public function render_endpoint(): void {
		$adapter = $this->adapter();
		if ( ! $adapter ) {
			return;
		}

		// Older chooser links and shops without a public form page use this endpoint too.
		$query     = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing, ownership checked below.
		$order_ref = sanitize_text_field( $query['webwakeupwdb_order'] ?? '' );
		$platform  = sanitize_key( $query['webwakeupwdb_platform'] ?? 'woocommerce' );
		$user_id   = get_current_user_id();
		if ( '' !== $order_ref && 'woocommerce' !== $platform ) {
			$adapter = Services::instance()->platforms->get( $platform );
			if ( ! $adapter || ( 'fluentcart' === $platform && ! \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter::should_render() ) ) {
				return;
			}
		}

		if ( '' !== $order_ref && $adapter->verify_owner( $order_ref, $user_id ) ) {
			$order = $adapter->get_order( $order_ref );
			if ( $order && $this->should_show( $order ) ) {
				echo $this->render_form( $order, $adapter ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
				return;
			}
		}

		echo $this->render_request_list( $user_id, $adapter ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
	}

	/**
	 * Add the withdrawal action to the Orders list row.
	 *
	 * @param array     $actions Row actions.
	 * @param \WC_Order $wc_order The order.
	 * @return array
	 */
	public function orders_list_action( array $actions, $wc_order ): array {
		$adapter = $this->adapter();
		if ( ! $adapter || ! $wc_order instanceof \WC_Order ) {
			return $actions;
		}
		$order = $adapter->get_order( (string) $wc_order->get_id() );
		if ( ! $order || ! $this->should_show( $order ) ) {
			return $actions;
		}
		$actions['wwu_wb'] = array(
			'url'  => OrderAccess::with_platform( WithdrawalUrl::resolve( $order->order_ref, (string) $wc_order->get_order_key() ), 'woocommerce' ),
			'name' => Services::instance()->labels->withdraw_label( $order->country, $this->locale( $order ) ),
		);
		return $actions;
	}

	/**
	 * Inject the button on the single order view.
	 *
	 * @param mixed $wc_order The order (WC_Order on the account view).
	 * @return void
	 */
	public function order_detail_button( $wc_order ): void {
		$adapter = $this->adapter();
		if ( ! $adapter || ! $wc_order instanceof \WC_Order ) {
			return;
		}
		$order = $adapter->get_order( (string) $wc_order->get_id() );
		if ( ! $order ) {
			return;
		}

		$status_label = EligibleOrders::request_status_label( $adapter, $order->order_ref, $order );
		if ( '' !== $status_label ) {
			echo '<p class="webwakeupwdb-status-notice">' . esc_html( $status_label ) . '</p>';
		}

		/*
		 * Call decide() directly here (not should_show()) so we can inspect ->reason
		 * and emit the exemption transparency note when the right is removed by Art. 59.
		 */
		if ( ! \WebWakeUpWdb\WithdrawalButton\Core\Settings::enabled() ) {
			return;
		}
		$decision = Services::instance()->applicability->decide( $order );
		if ( ! $decision->show ) {
			if ( 'no_withdrawal_right' === $decision->reason ) {
				$note = ExemptionNoteRenderer::render( $order );
				if ( '' !== $note ) {
					echo $note; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ExemptionNoteRenderer builds safe HTML.
				}
			}
			return;
		}
		echo $this->render_button( $order, $adapter, $wc_order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
	}

	/**
	 * Render the withdrawal button (template).
	 *
	 * @param NormalizedOrder $order    Order.
	 * @param OrderDataSource $adapter  Adapter.
	 * @param mixed           $wc_order WC_Order when available (carries the order key for the guest link).
	 * @return string
	 */
	public function render_button( NormalizedOrder $order, OrderDataSource $adapter, $wc_order = null ): string {
		$services = Services::instance();
		$locale   = $this->locale( $order );
		return Template::render(
			'button/withdrawal-button.php',
			array(
				'url'           => $this->resolve_form_url( $order, $wc_order ),
				'label'         => $services->labels->withdraw_label( $order->country, $locale ),
				'days_remaining'=> $services->window->days_remaining( $order ),
			)
		);
	}

	/**
	 * Render the two-step form (template).
	 *
	 * @param NormalizedOrder $order   Order.
	 * @param OrderDataSource $adapter Adapter.
	 * @return string
	 */
	public function render_form( NormalizedOrder $order, OrderDataSource $adapter ): string {
		$services = Services::instance();
		$locale   = $this->locale( $order );
		$user     = wp_get_current_user();
		$scope    = new \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope( $adapter, $order );
		return Template::render(
			'form/withdrawal-form.php',
			array(
				'order_ref'      => $order->order_ref,
				'platform'       => $order->platform,
				'order_number'   => $order->number,
				'name'           => $user->exists() ? $user->display_name : '',
				'email'          => $order->email,
				'withdraw_label' => $services->labels->withdraw_label( $order->country, $locale ),
				'confirm_label'  => $services->labels->confirm_label( $order->country, $locale ),
				'days_remaining' => $services->window->days_remaining( $order ),
				'items'          => array_values( $scope->choices() ),
				'exempt_items'   => $scope->exempt,
				'guidance_order' => $order,
			)
		);
	}

	/**
	 * Render the customer's withdrawal-relevant orders (eligible + already
	 * requested). Delegates to the shared EligibleOrders builder so the account
	 * tab and the public form page show the same list.
	 *
	 * @param int             $user_id User ID.
	 * @param OrderDataSource $adapter Adapter.
	 * @return string
	 */
	private function render_request_list( int $user_id, OrderDataSource $adapter ): string {
		return EligibleOrders::render_for_user( $user_id );
	}

	/**
	 * Whether the button should be shown for this order.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return bool
	 */
	private function should_show( NormalizedOrder $order ): bool {
		if ( ! \WebWakeUpWdb\WithdrawalButton\Core\Settings::enabled() ) {
			return false;
		}
		// The status-eligibility gate (no button on failed/cancelled/refunded
		// orders) is applied centrally inside ApplicabilityResolver::decide().
		return Services::instance()->applicability->decide( $order )->show;
	}

	/**
	 * Resolve the withdrawal-form URL for the current viewer.
	 *
	 * Delegates to the shared WithdrawalUrl helper (single source of truth):
	 * logged-in customers get the owner-verified My Account endpoint, guests get
	 * the public form page (no login) carrying the order reference + order key.
	 * See WithdrawalUrl::resolve().
	 *
	 * @param NormalizedOrder $order    Order.
	 * @param mixed           $wc_order WC_Order when available (carries the key).
	 * @return string
	 */
	private function resolve_form_url( NormalizedOrder $order, $wc_order = null ): string {
		$key = $wc_order instanceof \WC_Order ? (string) $wc_order->get_order_key() : null;
		return OrderAccess::with_platform( WithdrawalUrl::resolve( $order->order_ref, $key ), 'woocommerce' );
	}

	/**
	 * Resolve the active WooCommerce adapter.
	 *
	 * @return OrderDataSource|null
	 */
	private function adapter(): ?OrderDataSource {
		return Services::instance()->platforms->get( 'woocommerce' );
	}

	/**
	 * Determine the display locale for an order (order locale → site locale).
	 *
	 * @param NormalizedOrder $order Order.
	 * @return string
	 */
	private function locale( NormalizedOrder $order ): string {
		return '' !== $order->locale ? $order->locale : determine_locale();
	}
}
