<?php
/**
 * Server-rendered no-JavaScript fallback for the two-step withdrawal flow.
 *
 * The JS controller is a progressive enhancement (it preventDefaults the form);
 * with JS disabled the form POSTs to admin-post.php and this handler renders a
 * server-side Step-2 confirmation page, then confirms. This keeps the statutory
 * withdrawal function "easily accessible" (Art. 11a(1)) even without scripting.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No-JS withdrawal flow.
 */
final class NoScriptFlow {

	/**
	 * Nonce action.
	 *
	 * @var string
	 */
	private const NONCE = 'webwakeupwdb_noscript';

	/**
	 * Wire admin-post handlers (logged-in + guest).
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( array( 'statement', 'confirm' ) as $step ) {
			add_action( 'admin_post_webwakeupwdb_noscript_' . $step, array( $this, 'handle_' . $step ) );
			add_action( 'admin_post_nopriv_webwakeupwdb_noscript_' . $step, array( $this, 'handle_' . $step ) );
		}
	}

	/**
	 * Step 1 (no-JS): record the statement and render the confirmation page.
	 *
	 * @return void
	 */
	public function handle_statement(): void {
		$this->enforce_rate_limit();
		$this->verify_nonce();
		list( $adapter, $order ) = $this->resolve();

		$req = $this->statement( $adapter, $order, wp_unslash( $_POST ) );
		if ( ! $req->is_valid() ) {
			$this->render_page(
				__( 'Withdrawal', 'wwu-withdrawal-button' ),
				'<p>' . esc_html__( 'Please provide your name and a valid email address.', 'wwu-withdrawal-button' ) . '</p>'
			);
			return;
		}

		$result = Services::instance()->withdrawal->submit_statement( $adapter, $order, $req );
		if ( is_wp_error( $result ) ) {
			$this->render_page(
				__( 'Withdrawal', 'wwu-withdrawal-button' ),
				'<p>' . esc_html( $result->get_error_message() ) . '</p>'
			);
			return;
		}

		$locale  = '' !== $order->locale ? $order->locale : determine_locale();
		$confirm = Services::instance()->labels->confirm_label( $order->country, $locale );

		$key   = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$token = isset( $_POST['access_token'] ) ? sanitize_text_field( wp_unslash( $_POST['access_token'] ) ) : '';

		$body  = '<p>' . esc_html__( 'Please confirm your withdrawal. This is the final step.', 'wwu-withdrawal-button' ) . '</p>';
		$body .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$body .= '<input type="hidden" name="action" value="webwakeupwdb_noscript_confirm" />';
		$body .= '<input type="hidden" name="order_ref" value="' . esc_attr( $order->order_ref ) . '" />';
		$body .= '<input type="hidden" name="request_uid" value="' . esc_attr( $result['request_uid'] ) . '" />';
		$body .= '<input type="hidden" name="confirm_token" value="' . esc_attr( $result['confirm_token'] ) . '" />';
		$body .= '<input type="hidden" name="name" value="' . esc_attr( $req->name ) . '" />';
		$body .= '<input type="hidden" name="email" value="' . esc_attr( $req->email ) . '" />';
		$body .= '<input type="hidden" name="reason" value="' . esc_attr( $req->reason ) . '" />';
		foreach ( $req->products as $product_name ) {
			$body .= '<input type="hidden" name="products[]" value="' . esc_attr( $product_name ) . '" />';
		}
		foreach ( $req->product_quantities as $product_name => $product_qty ) {
			$body .= '<input type="hidden" name="product_qty_hex[' . esc_attr( bin2hex( (string) $product_name ) ) . ']" value="' . esc_attr( (string) $product_qty ) . '" />';
		}
		$body .= '<input type="hidden" name="platform" value="' . esc_attr( $order->platform ) . '" />';
		$body .= '<input type="hidden" name="key" value="' . esc_attr( $key ) . '" />';
		$body .= '<input type="hidden" name="access_token" value="' . esc_attr( $token ) . '" />';
		$body .= wp_nonce_field( self::NONCE, '_wpnonce', true, false );
		$body .= '<button type="submit" class="webwakeupwdb-button" data-no-translation>' . esc_html( $confirm ) . '</button>';
		$body .= '</form>';

		$this->render_page( $confirm, $body );
	}

	/**
	 * Step 2 (no-JS): confirm the withdrawal and render the result.
	 *
	 * @return void
	 */
	public function handle_confirm(): void {
		$this->enforce_rate_limit();
		$this->verify_nonce();
		list( $adapter, $order ) = $this->resolve( true );

		$req         = $this->statement( $adapter, $order, wp_unslash( $_POST ) );
		$request_uid = isset( $_POST['request_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['request_uid'] ) ) : '';
		$token       = isset( $_POST['confirm_token'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_token'] ) ) : '';

		$result = Services::instance()->withdrawal->confirm( $adapter, $order, $req, $request_uid, $token );

		if ( is_wp_error( $result ) ) {
			$this->render_page( __( 'Withdrawal', 'wwu-withdrawal-button' ), '<p>' . esc_html( $result->get_error_message() ) . '</p>' );
			return;
		}

		$this->render_page(
			__( 'Withdrawal registered', 'wwu-withdrawal-button' ),
			'<p>' . ( ! empty( $result['receipt_sent'] )
				? esc_html__( 'Your withdrawal has been registered. We have emailed you a confirmation on a durable medium.', 'wwu-withdrawal-button' )
				: esc_html__( 'Your withdrawal has been registered. Your confirmation email will follow.', 'wwu-withdrawal-button' ) ) . '</p>'
		);
	}

	/**
	 * Map form fields back to the server's choices before normalizing either step.
	 *
	 * PHP stops an array key at the first closing bracket. For 1.4.2 theme
	 * overrides recover a shortened key only when it identifies one line.
	 *
	 * @param OrderDataSource $adapter Order storage.
	 * @param NormalizedOrder $order   Verified order.
	 * @param array           $post    Unslashed form fields.
	 * @return WithdrawalRequest
	 */
	private function statement( OrderDataSource $adapter, NormalizedOrder $order, array $post ): WithdrawalRequest {
		$hex     = isset( $post['product_qty_hex'] );
		$fields  = $hex ? $post['product_qty_hex'] : ( $post['product_qty'] ?? array() );
		$valid   = is_array( $fields ) && ! ( $hex && isset( $post['product_qty'] ) );
		$choices = ( new WithdrawalScope( $adapter, $order ) )->choices();
		$keys    = array();
		foreach ( $choices as $name => $item ) {
			$raw            = (string) $item['name'];
			$key            = $hex ? bin2hex( $raw ) : explode( ']', $raw, 2 )[0];
			$keys[ $key ][] = (string) $name;
			// Confirmation carries the normalized name, including single units.
			if ( $hex && (string) $name !== $raw ) {
				$keys[ bin2hex( (string) $name ) ][] = (string) $name;
			}
		}

		$quantities = array();
		foreach ( (array) $fields as $key => $value ) {
			if ( ! isset( $keys[ $key ] ) || 1 !== count( $keys[ $key ] ) || ! is_string( $value ) ) {
				$valid = false;
				continue;
			}
			$name = $keys[ $key ][0];
			if ( isset( $quantities[ $name ] ) ) {
				$valid = false;
			}
			$quantities[ $name ] = $value;
		}
		$request = WithdrawalRequest::from_input(
			array(
				'name'        => $post['name'] ?? '',
				'order_ref'   => $order->order_ref,
				'email'       => $post['email'] ?? $order->email,
				'reason'      => $post['reason'] ?? '',
				'products'    => $post['products'] ?? array(),
				'product_qty' => $quantities,
			)
		);
		foreach ( $request->products as $name ) {
			if ( ( $choices[ $name ]['qty'] ?? 0 ) > 1 && ! isset( $quantities[ $name ] ) ) {
				$valid = false;
			}
		}
		// A non-empty quantity without its checkbox must not become a whole order.
		foreach ( $quantities as $name => $qty ) {
			if ( '' !== $qty && ! in_array( (string) $name, $request->products, true ) ) {
				$valid = false;
			}
		}
		$request->valid_selection = $request->valid_selection && $valid;
		return $request;
	}

	/**
	 * Throttle the public no-JS handlers per IP (shared bucket with the REST flow),
	 * rendering a generic notice + exiting when the limit is exceeded.
	 *
	 * @return void
	 */
	private function enforce_rate_limit(): void {
		if ( ! GuestAccess::check_rate_limit() ) {
			$this->render_page(
				__( 'Withdrawal', 'wwu-withdrawal-button' ),
				'<p>' . esc_html__( 'Too many attempts. Please try again in a few minutes.', 'wwu-withdrawal-button' ) . '</p>'
			);
		}
	}

	/**
	 * Verify the nonce or die.
	 *
	 * @return void
	 */
	private function verify_nonce(): void {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Security check failed. Please reload the form and try again.', 'wwu-withdrawal-button' ), 403 );
		}
	}

	/**
	 * Resolve adapter + order and verify access, or die.
	 *
	 * @param bool $confirming Step two: the single-use confirmation token also proves the caller.
	 * @return array{0:OrderDataSource,1:NormalizedOrder}
	 */
	private function resolve( bool $confirming = false ): array {
		if ( $confirming ) {
			$found = OrderAccess::resolve_by_confirm_token(
				isset( $_POST['order_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ref'] ) ) : '',
				isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '',
				isset( $_POST['request_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['request_uid'] ) ) : '',
				isset( $_POST['confirm_token'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_token'] ) ) : ''
			); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified by the caller.
			if ( 'ok' === $found['state'] ) {
				return array( $found['adapter'], $found['order'] );
			}
		}
		$found = OrderAccess::resolve(
			isset( $_POST['order_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ref'] ) ) : '',
			OrderAccess::credentials( wp_unslash( $_POST ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is verified by the caller; every value is sanitized inside credentials().
		);
		if ( 'ambiguous' === $found['state'] ) {
			wp_die( esc_html( OrderAccess::ambiguous_message() ), 409 );
		}
		if ( 'ok' !== $found['state'] ) {
			wp_die( esc_html__( 'Invalid request.', 'wwu-withdrawal-button' ), 403 );
		}
		return array( $found['adapter'], $found['order'] );
	}

	/**
	 * Render a minimal standalone HTML page (admin-post has no theme) and exit.
	 *
	 * @param string $title Page title.
	 * @param string $body  Body HTML (already escaped).
	 * @return void
	 */
	private function render_page( string $title, string $body ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		$css = '.webwakeupwdb-np{max-width:560px;margin:6vh auto;padding:0 20px;font-family:Arial,Helvetica,sans-serif;color:#222;}.webwakeupwdb-button{display:inline-block;padding:.7em 1.4em;background:#1a1f3a;color:#fff;border:0;border-radius:5px;font-size:1rem;cursor:pointer;text-decoration:none;}';
		// The no-JS pages use only the static layout CSS above (no user-supplied CSS).
		echo '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>' . $css . '</style></head><body><div class="webwakeupwdb-np"><h1>' . esc_html( $title ) . '</h1>' . $body . '<p style="margin-top:2em;"><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to the site', 'wwu-withdrawal-button' ) . '</a></p></div></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $body is pre-escaped; $css is a static literal.
		exit;
	}
}
