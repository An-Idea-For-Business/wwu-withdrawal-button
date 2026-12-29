<?php
/**
 * Withdrawal REST endpoints (the two-step flow + guest lookup).
 *
 *   POST /withdrawal/lookup    — guest order lookup (order_ref + email), rate-limited
 *   POST /withdrawal/statement — Step 1, returns a single-use confirmation token
 *   POST /withdrawal/confirm   — Step 2, fires the withdrawal
 *
 * Access is granted by: logged-in ownership, a WooCommerce order key, or a
 * lookup-minted guest token. Failures return identical generic errors so an
 * unauthenticated caller cannot enumerate orders.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\REST\Routes;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest;
use WebWakeUpWdb\WithdrawalButton\Frontend\GuestAccess;
use WebWakeUpWdb\WithdrawalButton\Frontend\OrderAccess;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Withdrawal flow routes.
 */
final class WithdrawalRoute extends AbstractRoute {

	/**
	 * Generic, enumeration-safe access error.
	 *
	 * @return \WP_Error
	 */
	private function access_denied(): \WP_Error {
		return $this->error( 'webwakeupwdb_access_denied', __( 'Invalid request.', 'wwu-withdrawal-button' ), 403 );
	}

	/**
	 * Register the routes. These are public endpoints (no capability) protected by
	 * per-request ownership/token checks; WP REST still validates the nonce for
	 * cookie-authenticated callers.
	 *
	 * @return void
	 */
	public function register(): void {
		// These endpoints are PUBLIC by design: a consumer (typically a guest, with no
		// account) must be able to look up their order and file a withdrawal. They are
		// protected inside each callback by a nonce + a per-IP rate limit (see
		// GuestAccess) and by order-reference + e-mail verification, not by login. The
		// permission_callback is declared explicitly on every route below.
		register_rest_route(
			WEBWAKEUPWDB_REST_NAMESPACE,
			'/withdrawal/lookup',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'lookup' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			WEBWAKEUPWDB_REST_NAMESPACE,
			'/withdrawal/statement',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'statement' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			WEBWAKEUPWDB_REST_NAMESPACE,
			'/withdrawal/confirm',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'confirm' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Resolve the adapter + order for a request and check the caller's proof of access.
	 *
	 * @param \WP_REST_Request $request    Request.
	 * @param bool             $confirming Step two: the single-use confirmation token also proves the caller.
	 * @return array{0:OrderDataSource,1:NormalizedOrder}|\WP_Error
	 */
	private function resolve( \WP_REST_Request $request, bool $confirming = false ) {
		if ( $confirming ) {
			$found = OrderAccess::resolve_by_confirm_token(
				sanitize_text_field( (string) $request->get_param( 'order_ref' ) ),
				sanitize_key( (string) $request->get_param( 'platform' ) ),
				sanitize_text_field( (string) $request->get_param( 'request_uid' ) ),
				sanitize_text_field( (string) $request->get_param( 'confirm_token' ) )
			);
			if ( 'ok' === $found['state'] ) {
				return array( $found['adapter'], $found['order'] );
			}
		}
		$found = OrderAccess::resolve(
			sanitize_text_field( (string) $request->get_param( 'order_ref' ) ),
			OrderAccess::credentials( array(
				'platform'     => $request->get_param( 'platform' ),
				'key'          => $request->get_param( 'key' ),
				'access_token' => $request->get_param( 'access_token' ),
			) )
		);
		if ( 'ambiguous' === $found['state'] ) {
			return $this->error( 'webwakeupwdb_ambiguous_order', OrderAccess::ambiguous_message(), 409 );
		}
		if ( 'ok' !== $found['state'] ) {
			return $this->access_denied();
		}
		return array( $found['adapter'], $found['order'] );
	}

	/**
	 * POST /withdrawal/lookup — guest order lookup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function lookup( \WP_REST_Request $request ) {
		if ( ! GuestAccess::check_rate_limit() ) {
			return $this->error( 'webwakeupwdb_rate_limited', __( 'Too many attempts. Please try again in a few minutes.', 'wwu-withdrawal-button' ), 429 );
		}

		$order_ref = sanitize_text_field( (string) $request->get_param( 'order_ref' ) );
		$email     = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( '' === $order_ref || ! is_email( $email ) ) {
			return $this->access_denied();
		}

		// Only succeed when the email matches the order; every other failure is the same generic error.
		$matches = OrderAccess::lookup( $order_ref, $email, sanitize_key( (string) $request->get_param( 'platform' ) ) );
		if ( count( $matches ) > 1 ) {
			return $this->error( 'webwakeupwdb_ambiguous_order', OrderAccess::ambiguous_message(), 409 );
		}
		if ( empty( $matches ) ) {
			return $this->access_denied();
		}

		list( $adapter, $order ) = $matches[0];
		return $this->success(
			array(
				'order_ref'    => $order->order_ref,
				'platform'     => $adapter->key(),
				'order_number' => $order->number,
				'name'         => '',
				'access_token' => GuestAccess::mint( $order->order_ref, $order->email, $adapter->key() ),
			)
		);
	}

	/**
	 * POST /withdrawal/statement — Step 1.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function statement( \WP_REST_Request $request ) {
		if ( ! GuestAccess::check_rate_limit() ) {
			return $this->error( 'webwakeupwdb_rate_limited', __( 'Too many attempts. Please try again in a few minutes.', 'wwu-withdrawal-button' ), 429 );
		}
		$resolved = $this->resolve( $request );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		list( $adapter, $order ) = $resolved;

		$req = WithdrawalRequest::from_input(
			array(
				'name'      => $request->get_param( 'name' ),
				'order_ref' => $order->order_ref,
				'email'     => $request->get_param( 'email' ) ?: $order->email,
				'reason'    => $request->get_param( 'reason' ),
				'products'  => $request->get_param( 'products' ),
				'product_qty' => $request->get_param( 'product_qty' ),
			)
		);
		if ( ! $req->is_valid() ) {
			return $this->error( 'webwakeupwdb_invalid_statement', __( 'Please provide your name and a valid email address.', 'wwu-withdrawal-button' ), 422 );
		}

		$result = Services::instance()->withdrawal->submit_statement( $adapter, $order, $req );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->success( $result );
	}

	/**
	 * POST /withdrawal/confirm — Step 2.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function confirm( \WP_REST_Request $request ) {
		if ( ! GuestAccess::check_rate_limit() ) {
			return $this->error( 'webwakeupwdb_rate_limited', __( 'Too many attempts. Please try again in a few minutes.', 'wwu-withdrawal-button' ), 429 );
		}
		$resolved = $this->resolve( $request, true );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		list( $adapter, $order ) = $resolved;

		$request_uid = sanitize_text_field( (string) $request->get_param( 'request_uid' ) );
		$token       = sanitize_text_field( (string) $request->get_param( 'confirm_token' ) );
		if ( '' === $request_uid || '' === $token ) {
			return $this->error( 'webwakeupwdb_missing_token', __( 'Missing confirmation token. Please start again.', 'wwu-withdrawal-button' ), 400 );
		}

		$req    = WithdrawalRequest::from_input(
			array(
				'name'      => $request->get_param( 'name' ),
				'order_ref' => $order->order_ref,
				'email'     => $request->get_param( 'email' ) ?: $order->email,
				'reason'    => $request->get_param( 'reason' ),
				'products'  => $request->get_param( 'products' ),
				'product_qty' => $request->get_param( 'product_qty' ),
			)
		);
		$result = Services::instance()->withdrawal->confirm( $adapter, $order, $req, $request_uid, $token );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->success( $result );
	}
}
