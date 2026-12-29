<?php
/**
 * No-JavaScript fallback for the guest order lookup (order number + email).
 *
 * The lookup form is enhanced by the frontend script, which calls the REST endpoint. Without
 * JavaScript the form posts to admin-post.php and this handler asks the same REST route, then
 * redirects back to the page with the order and access token (or with a generic failure flag),
 * so the guest can continue with the server-rendered form.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guest lookup without JavaScript.
 */
final class GuestLookupFallback {

	/**
	 * admin-post action name.
	 *
	 * @var string
	 */
	public const ACTION = 'webwakeupwdb_lookup';

	/**
	 * Wire the admin-post handlers (guests and logged-in users).
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handle the form post: look the order up through the REST route and redirect back.
	 *
	 * No nonce: the lookup reveals nothing a guest cannot already obtain from the REST route,
	 * is rate limited there, and a nonce would break on cached pages.
	 *
	 * @return void
	 */
	public function handle(): void {
		$back = isset( $_POST['webwakeupwdb_return'] ) ? esc_url_raw( wp_unslash( $_POST['webwakeupwdb_return'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see docblock.
		$back = wp_validate_redirect( $back, home_url( '/' ) );
		$back = remove_query_arg( array( 'webwakeupwdb_order', 'webwakeupwdb_platform', 'access_token', 'webwakeupwdb_lookup_failed' ), $back );

		$request = new \WP_REST_Request( 'POST', '/' . WEBWAKEUPWDB_REST_NAMESPACE . '/withdrawal/lookup' );
		$request->set_param( 'order_ref', isset( $_POST['order_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ref'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$request->set_param( 'email', isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$payload = ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) ? $data['data'] : ( is_array( $data ) ? $data : array() );
		if ( ! $response->is_error() && ! empty( $payload['order_ref'] ) && ! empty( $payload['access_token'] ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'webwakeupwdb_order'    => rawurlencode( (string) $payload['order_ref'] ),
						'webwakeupwdb_platform' => rawurlencode( (string) ( $payload['platform'] ?? '' ) ),
						'access_token'          => rawurlencode( (string) $payload['access_token'] ),
					),
					$back
				)
			);
			exit;
		}

		// Only the two outcomes the customer can act on are told apart; the rest stays generic.
		$reasons = array(
			409 => 'ambiguous',
			429 => 'limited',
		);
		wp_safe_redirect( add_query_arg( 'webwakeupwdb_lookup_failed', $reasons[ $response->get_status() ] ?? '1', $back ) );
		exit;
	}
}
