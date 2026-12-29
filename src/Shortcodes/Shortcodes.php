<?php
/**
 * Shortcodes for placing and customising the withdrawal surfaces.
 *
 *   [webwakeupwdb_button order_id="" label="" style=""]
 *   [webwakeupwdb_form order_id="" ]            (reads ?webwakeupwdb_order + ?key for guests)
 *   [webwakeupwdb_status order_id=""]
 *   [webwakeupwdb_model_form lang=""]           (Annex I-B model form)
 *   [webwakeupwdb_info type="precontractual|terms|privacy" lang=""]
 *
 * Order-scoped shortcodes pass through an ownership/token access check and never
 * leak another customer's order; failures render nothing.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Shortcodes;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Frontend\ExemptionNoteRenderer;
use WebWakeUpWdb\WithdrawalButton\Frontend\OrderAccess;
use WebWakeUpWdb\WithdrawalButton\Frontend\Template;
use WebWakeUpWdb\WithdrawalButton\Frontend\WithdrawalUrl;
use WebWakeUpWdb\WithdrawalButton\Legal\ClauseLibrary;
use WebWakeUpWdb\WithdrawalButton\Legal\ModelForm;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode registrar.
 */
final class Shortcodes {

	/**
	 * Whether the last order resolution found the reference on more than one of the caller's platforms.
	 *
	 * @var bool
	 */
	private bool $ambiguous = false;

	/**
	 * Register all shortcodes.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'webwakeupwdb_button', array( $this, 'button' ) );
		add_shortcode( 'webwakeupwdb_form', array( $this, 'form' ) );
		add_shortcode( 'webwakeupwdb_status', array( $this, 'status' ) );
		add_shortcode( 'webwakeupwdb_model_form', array( $this, 'model_form' ) );
		add_shortcode( 'webwakeupwdb_info', array( $this, 'info' ) );
		add_shortcode( 'webwakeupwdb_policy', array( $this, 'policy' ) );
	}

	/**
	 * [webwakeupwdb_policy] — render the consolidated "Right of withdrawal — information
	 * notice", assembled live from the merchant's settings + selected Art. 59
	 * exemptions. Consumer-facing: no merchant disclaimer. Optional atts: lang (override), sections (csv allow-list).
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function policy( $atts ): string {
		$atts = shortcode_atts( array( 'lang' => '', 'sections' => '' ), (array) $atts, 'webwakeupwdb_policy' );
		$opts = array();
		if ( '' !== (string) $atts['sections'] ) {
			$opts['sections'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $atts['sections'] ) ) ) );
		}
		$doc = \WebWakeUpWdb\WithdrawalButton\Legal\PolicyBuilder::build( sanitize_text_field( (string) $atts['lang'] ), $opts );

		return '<div class="webwakeupwdb-policy-wrap">' . $doc->to_html() . '</div>';
	}

	/**
	 * [webwakeupwdb_button] — render the withdrawal button for an order.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function button( $atts ): string {
		$atts = shortcode_atts( array( 'order_id' => '' ), (array) $atts, 'webwakeupwdb_button' );
		$ctx  = $this->resolve_order_access( sanitize_text_field( (string) $atts['order_id'] ) );
		if ( ! $ctx ) {
			return '';
		}
		list( $adapter, $order, $cred ) = $ctx;
		if ( ! Services::instance()->applicability->decide( $order )->show ) {
			return '';
		}
		$services = Services::instance();
		$locale   = $this->locale( $order );
		return Template::render(
			'button/withdrawal-button.php',
			array(
				'url'            => $this->form_url( $adapter, $order, $cred ),
				'label'          => $services->labels->withdraw_label( $order->country, $locale ),
				'days_remaining' => $services->window->days_remaining( $order ),
			)
		);
	}

	/**
	 * [webwakeupwdb_form] — render the two-step withdrawal form.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function form( $atts ): string {
		$atts      = shortcode_atts( array( 'order_id' => '' ), (array) $atts, 'webwakeupwdb_form' );
		$order_ref = sanitize_text_field( (string) $atts['order_id'] );
		if ( '' === $order_ref && isset( $_GET['webwakeupwdb_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$order_ref = sanitize_text_field( wp_unslash( $_GET['webwakeupwdb_order'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		// No specific order in context: instead of an unhelpful error, show the
		// logged-in customer their withdrawal-relevant orders to choose from (and
		// guide guests to the email link). A failed access for a *given* order ref
		// still returns the not-found notice below.
		if ( '' === $order_ref ) {
			return \WebWakeUpWdb\WithdrawalButton\Frontend\EligibleOrders::render_for_user( get_current_user_id() );
		}

		$this->ambiguous = false;
		$ctx             = $this->resolve_order_access( $order_ref );
		if ( ! $ctx ) {
			return '<p class="webwakeupwdb-notice">' . esc_html( $this->ambiguous ? OrderAccess::ambiguous_message() : __( 'Order not found or access could not be verified.', 'wwu-withdrawal-button' ) ) . '</p>';
		}
		list( $adapter, $order ) = $ctx;

		// FluentCart handling switched off (or deferred to FluentCart's own add-on): no new
		// withdrawal is started from our public form either.
		if ( 'fluentcart' === $order->platform && ! \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter::should_render() ) {
			return '<p class="webwakeupwdb-notice">' . esc_html__( 'The right of withdrawal is not available for this order.', 'wwu-withdrawal-button' ) . '</p>';
		}

		// Close the direct-shortcode path: a renewal order (or any order the
		// applicability engine excludes) must not render the two-step form even when
		// reached via [webwakeupwdb_form order_id=…]. The button surfaces already gate on
		// applicability; this matches them.
		$decision = Services::instance()->applicability->decide( $order );
		if ( ! $decision->show ) {
			/*
			 * When the reason is a confirmed Art. 59 exemption, show the transparency
			 * note naming the applicable exception(s) — more informative than a generic
			 * "not available" message. For any other reason (out-of-scope country, B2B
			 * order, ineligible status …) keep the generic notice.
			 */
			if ( 'no_withdrawal_right' === $decision->reason ) {
				$note = ExemptionNoteRenderer::render( $order );
				if ( '' !== $note ) {
					return $note;
				}
			}
			return '<p class="webwakeupwdb-notice">' . esc_html__( 'The right of withdrawal is not available for this order.', 'wwu-withdrawal-button' ) . '</p>';
		}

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
	 * [webwakeupwdb_status] — show the status of an order's withdrawal request.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function status( $atts ): string {
		$atts = shortcode_atts( array( 'order_id' => '' ), (array) $atts, 'webwakeupwdb_status' );
		$ctx  = $this->resolve_order_access( sanitize_text_field( (string) $atts['order_id'] ) );
		if ( ! $ctx ) {
			return '';
		}
		list( $adapter, $order ) = $ctx;
		$status                  = \WebWakeUpWdb\WithdrawalButton\Frontend\EligibleOrders::request_status_label( $adapter, $order->order_ref, $order );
		if ( '' === $status ) {
			return '<p class="webwakeupwdb-notice">' . esc_html__( 'No withdrawal request for this order.', 'wwu-withdrawal-button' ) . '</p>';
		}
		return '<p class="webwakeupwdb-status-notice">' . esc_html(
			sprintf(
				/* translators: %s: status. */
				__( 'Withdrawal request status: %s', 'wwu-withdrawal-button' ),
				$status
			)
		) . '</p>';
	}

	/**
	 * [webwakeupwdb_model_form] — render the Annex I-B model withdrawal form.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function model_form( $atts ): string {
		$atts = shortcode_atts( array( 'lang' => '' ), (array) $atts, 'webwakeupwdb_model_form' );
		$lang = '' !== $atts['lang'] ? sanitize_key( (string) $atts['lang'] ) : determine_locale();
		return Template::render( 'legal/model-form.php', array( 'form' => ModelForm::for_language( $lang, self::seller_details() ) ) );
	}

	/**
	 * Resolve the seller identity for the Annex I(B) model form.
	 *
	 * Reads the configured seller name / address / e-mail (Settings -> Seller
	 * details) and falls back to the site name and admin e-mail so the recipient
	 * line is never left with the raw "[the trader inserts here …]" placeholder
	 * once at least a name/e-mail is known. The geographical address has no
	 * fallback: it must be entered by the merchant, so an unset address simply
	 * stays out of the recipient line.
	 *
	 * @return array{name:string,address:string,email:string}
	 */
	private static function seller_details(): array {
		$main    = Settings::main();
		$name    = trim( (string) ( $main['seller_name'] ?? '' ) );
		$address = trim( (string) ( $main['seller_address'] ?? '' ) );
		$email   = trim( (string) ( $main['seller_email'] ?? '' ) );
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}
		if ( '' === $email ) {
			$email = (string) get_option( 'admin_email' );
		}
		return array(
			'name'    => $name,
			'address' => $address,
			'email'   => $email,
		);
	}

	/**
	 * [webwakeupwdb_info] — render a pre-contractual / terms / privacy clause.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function info( $atts ): string {
		$atts = shortcode_atts( array( 'type' => 'precontractual', 'lang' => '' ), (array) $atts, 'webwakeupwdb_info' );
		$type = sanitize_key( (string) $atts['type'] );
		$lang = '' !== $atts['lang'] ? sanitize_key( (string) $atts['lang'] ) : determine_locale();
		$text = ClauseLibrary::get( $type, $lang );
		if ( '' === $text ) {
			return '';
		}
		return '<div class="webwakeupwdb-info">' . wpautop( esc_html( $text ) ) . '</div>';
	}

	/**
	 * Resolve an order + verify the caller may access it.
	 *
	 * @param string $order_ref Order reference.
	 * @return array{0:OrderDataSource,1:NormalizedOrder,2:array}|null
	 */
	private function resolve_order_access( string $order_ref ): ?array {
		$cred  = OrderAccess::credentials(
			array(
				'platform'     => isset( $_GET['webwakeupwdb_platform'] ) ? wp_unslash( $_GET['webwakeupwdb_platform'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'key'          => isset( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'access_token' => isset( $_GET['access_token'] ) ? wp_unslash( $_GET['access_token'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			)
		);
		$found = OrderAccess::resolve( $order_ref, $cred );
		if ( 'ambiguous' === $found['state'] ) {
			$this->ambiguous = true;
		}
		return 'ok' === $found['state'] ? array( $found['adapter'], $found['order'], $cred ) : null;
	}

	/**
	 * Build the withdrawal-form URL for an order, viewer-aware.
	 *
	 * Owners need no credential. Otherwise resolution established that either
	 * the key or the token belongs to this order. Never forward both.
	 *
	 * @param OrderDataSource $adapter Adapter that proved access.
	 * @param NormalizedOrder $order   Order.
	 * @param array           $cred    Sanitized credentials.
	 * @return string
	 */
	private function form_url( OrderDataSource $adapter, NormalizedOrder $order, array $cred ): string {
		$key   = '';
		$token = '';
		if ( ! OrderAccess::has_access( $adapter, $order, array() ) ) {
			if ( '' !== $cred['key'] && $adapter->verify_guest_key( $order->order_ref, $cred['key'] ) ) {
				$key = $cred['key'];
			} else {
				$token = $cred['access_token'];
			}
		}
		return OrderAccess::with_platform( WithdrawalUrl::resolve( $order->order_ref, $key, $order->platform, $token ), $order->platform );
	}

	/**
	 * Display locale for an order.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return string
	 */
	private function locale( NormalizedOrder $order ): string {
		return '' !== $order->locale ? $order->locale : determine_locale();
	}
}
