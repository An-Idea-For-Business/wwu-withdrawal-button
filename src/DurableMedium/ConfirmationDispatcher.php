<?php
/**
 * Sends the durable-medium acknowledgement of receipt on withdrawal confirmation.
 *
 * Listens on webwakeupwdb_withdrawal_confirmed and, "without undue delay" (synchronously
 * on the request), renders the receipt (email HTML + PDF), stores the PDF, mints
 * the verifiable link, emails the consumer and notifies the merchant, then logs
 * the receipt_sent event. All rendering is locale-switched to the consumer's
 * language so the receipt is in the language they bought in.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\DurableMedium;

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest;
use WebWakeUpWdb\WithdrawalButton\Frontend\Template;
use WebWakeUpWdb\WithdrawalButton\Mail\Mailer;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;
use WebWakeUpWdb\WithdrawalButton\Debug\Debug;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Durable-medium dispatcher.
 */
final class ConfirmationDispatcher {

	/**
	 * Delivery retry hook.
	 *
	 * @var string
	 */
	public const RETRY_HOOK = 'webwakeupwdb_retry_receipt';

	/**
	 * Maximum automatic attempts after the initial send.
	 *
	 * @var int
	 */
	private const MAX_RETRIES = 3;

	/**
	 * Option prefix of the marker for an acknowledgement still waiting for delivery.
	 *
	 * @var string
	 */
	private const MARKER_PREFIX = 'webwakeupwdb_receipt_wait_';

	/**
	 * Wire the listener.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::RETRY_HOOK, array( $this, 'retry' ), 10, 4 );
		add_action( 'webwakeupwdb_withdrawal_confirmed', array( $this, 'dispatch' ), 10, 5 );
	}

	/**
	 * Build + send the acknowledgement.
	 *
	 * @param string            $request_uid Request UUID.
	 * @param NormalizedOrder   $order       Order.
	 * @param WithdrawalRequest $req         Statement.
	 * @param int               $log_id      Confirmed log row id.
	 * @param OrderDataSource   $adapter     Adapter.
	 * @param int               $attempt     Zero on confirmation, positive on retry, negative on manual resend.
	 * @return bool True if the consumer acknowledgement was handed to the mailer.
	 */
	public function dispatch( string $request_uid, NormalizedOrder $order, WithdrawalRequest $req, int $log_id, OrderDataSource $adapter, int $attempt = 0 ): bool {
		$settings = (array) get_option( 'webwakeupwdb_settings', array() );

		$log_repo = new LogRepository();
		$log_row  = $log_id ? $log_repo->find( $request_uid, 'confirmed' ) : null;
		if ( ! $log_row ) {
			$backup  = $adapter->get_meta( $order->order_ref, 'recovery_' . $request_uid );
			$log_row = array( 'payload_json' => wp_json_encode( $backup ) );
		}
		$payload      = isset( $log_row['payload_json'] ) ? (array) json_decode( (string) $log_row['payload_json'], true ) : array();
		$submitted_at = (string) ( $payload['submitted_at'] ?? gmdate( 'Y-m-d\TH:i:s\Z' ) );

		$locale   = $payload['locale'] ?? $order->locale;
		$locale   = '' !== $locale ? $locale : determine_locale();
		$switched = switch_to_locale( $locale );

		$data = ( new ReceiptBuilder() )->data( $request_uid, $order, $req, $log_row, $submitted_at );

		// A retained PDF is immutable, even after order edits or settings changes.
		$store    = new ReceiptStore();
		$pdf_path = $store->exists( $request_uid ) ? $store->path_for( $request_uid ) : '';
		if ( 0 === $attempt && '' === $pdf_path && ! empty( $settings['send_pdf'] ) && PdfBuilder::is_available() ) {
			try {
				$pdf_html  = Template::render( 'pdf/receipt-pdf.php', $data );
				$pdf_bytes = ( new PdfBuilder() )->render( $pdf_html );
				$pdf_path  = $store->save( $request_uid, $pdf_bytes );
			} catch ( \Throwable $e ) {
				// The PDF is an OPTIONAL extra copy; a renderer / filesystem error (e.g.
				// Dompdf raising on PHP 8 or hitting the memory limit) must never block
				// the legally-required acknowledgement email. Skip the attachment.
				Debug::warn( 'durable_medium', 'receipt.pdf_failed', array( 'request_uid' => $request_uid, 'error' => $e->getMessage() ) );
				$pdf_path = '';
			}
		}

		if ( '' !== $pdf_path && $store->exists( $request_uid ) ) {
			$data['download_url'] = VerifiableLink::download_url( $request_uid );
		} else {
			$pdf_path = '';
		}

		// Consumer email.
		$consumer_html = Template::render( 'emails/withdrawal-confirmation.php', $data );
		$subject       = sprintf(
			/* translators: %s: order number. */
			__( 'Acknowledgement of your withdrawal — order %s', 'wwu-withdrawal-button' ),
			$data['order_number']
		);
		$attachments = ( '' !== $pdf_path ) ? array( $pdf_path ) : array();

		/**
		 * Filter the consumer acknowledgement email before sending.
		 *
		 * @param array $email { to, subject, html, attachments }.
		 * @param array $data  Receipt data.
		 */
		$email = (array) apply_filters(
			'webwakeupwdb_email_content',
			array(
				'to'          => $req->email,
				'subject'     => $subject,
				'html'        => $consumer_html,
				'attachments' => $attachments,
			),
			$data
		);

		// Delivery routing.
		//
		// On WooCommerce, prefer the integrated WC_Email (branded header/footer +
		// customisable subject/heading + theme override) when the merchant has it
		// enabled under WooCommerce → Emails. If WooCommerce is absent (FluentCart),
		// the WC email is missing, or the merchant disabled it, we fall back to the
		// plain standalone mailer so the legally-required acknowledgement always
		// goes out — the WC toggle controls styling, never whether it is sent.
		$sent        = false;
		$fail_reason = '';
		if ( 'woocommerce' === $order->platform && function_exists( 'WC' ) && WC() && method_exists( WC(), 'mailer' ) ) {
			try {
				$wc_emails = WC()->mailer()->get_emails();
				$key       = \WebWakeUpWdb\WithdrawalButton\Mail\WooAckEmail::CLASS_KEY;
				if ( isset( $wc_emails[ $key ] ) && method_exists( $wc_emails[ $key ], 'trigger' ) ) {
					$sent = (bool) $wc_emails[ $key ]->trigger( $data, (string) $email['to'], (array) $email['attachments'] );
				}
			} catch ( \Throwable $e ) {
				// A WC_Email (or an SMTP plugin raising inside wp_mail) that throws must
				// not crash the confirmation; capture the reason, log it and fall through
				// to the standalone mailer below, which is itself exception-safe.
				$fail_reason = $e->getMessage();
				Debug::warn( 'durable_medium', 'receipt.wc_email_threw', array( 'request_uid' => $request_uid, 'error' => $fail_reason ) );
				$sent = false;
			}
		}

		$mailer = new Mailer();
		if ( ! $sent ) {
			$sent = $mailer->send_html( (string) $email['to'], (string) $email['subject'], (string) $email['html'], (array) $email['attachments'] );
			// The standalone mailer's reason (SMTP message / exception) is the most
			// relevant when it was the actual send that failed.
			if ( ! $sent && '' !== $mailer->last_error() ) {
				$fail_reason = $mailer->last_error();
			}
		}

		if ( ! $sent ) {
			// The acknowledgement MUST reach the consumer (Art. 11a(4)). Record the
			// failure in the immutable log + flag a DETAILED admin notice for follow-up:
			// the captured SMTP/transport reason, not a generic "email failed".
			$reason = '' !== $fail_reason ? $fail_reason : 'The mail transport reported no specific error (check the SMTP plugin + PHP error log).';
			Debug::error( 'durable_medium', 'receipt.email_failed', array( 'request_uid' => $request_uid, 'reason' => $reason ) );
			set_transient( 'webwakeupwdb_mail_failed', array( 'uid' => $request_uid, 'reason' => $reason ), WEEK_IN_SECONDS );
			$log_repo->append(
				array(
					'request_uid'    => $request_uid,
					'platform'       => $order->platform,
					'order_ref'      => $order->order_ref,
					'customer_email' => $req->email,
					'event'          => 'receipt_failed',
					'payload'        => array( 'reason' => $reason ),
				)
			);
		}

		// Merchant notification.
		$merchant = (string) ( $settings['merchant_email'] ?? get_option( 'admin_email' ) );
		if ( 0 === $attempt && '' !== $merchant ) {
			$admin_html = Template::render( 'emails/admin-notification.php', $data );
			$mailer->send_html(
				$merchant,
				sprintf(
					/* translators: %s: order number. */
					__( 'New withdrawal request — order %s', 'wwu-withdrawal-button' ),
					$data['order_number']
				),
				$admin_html
			);
		}

		if ( $switched ) {
			restore_previous_locale();
		}

		if ( ! $sent ) {
			if ( $attempt >= 0 ) {
				$this->schedule_retry( $request_uid, $order, $adapter, $attempt + 1 );
			}
			return false;
		}
		$adapter->set_meta( $order->order_ref, 'receipt_sent_' . $request_uid, 1 );
		delete_option( self::MARKER_PREFIX . $request_uid );
		$failed = get_transient( 'webwakeupwdb_mail_failed' );
		if ( ( $failed['uid'] ?? '' ) === $request_uid ) {
			delete_transient( 'webwakeupwdb_mail_failed' );
		}

		// Record the acknowledgement in the immutable log.
		$log_repo->append(
			array(
				'request_uid'    => $request_uid,
				'platform'       => $order->platform,
				'order_ref'      => $order->order_ref,
				'customer_email' => $req->email,
				'event'          => 'receipt_sent',
				'payload'        => array(
					'channel'   => '' !== $pdf_path ? 'email+pdf' : 'email',
					'pdf_stored'=> '' !== $pdf_path,
				),
			)
		);

		Debug::info( 'durable_medium', 'receipt.sent', array( 'request_uid' => $request_uid, 'pdf' => '' !== $pdf_path ) );

		/**
		 * Fires after the durable-medium acknowledgement has been dispatched.
		 *
		 * @param string $request_uid Request UUID.
		 * @param string $channel     'email' or 'email+pdf'.
		 * @param array  $data        Receipt data.
		 */
		do_action( 'webwakeupwdb_receipt_sent', $request_uid, '' !== $pdf_path ? 'email+pdf' : 'email', $data );

		return $sent;
	}

	/**
	 * Retry only the acknowledgement. Cron receives identifiers, never personal data.
	 *
	 * @param string          $uid     Request UID.
	 * @param NormalizedOrder $order   Original order.
	 * @param OrderDataSource $adapter Platform adapter.
	 * @param int             $attempt Next delivery attempt.
	 * @return void
	 */
	private function schedule_retry( string $uid, NormalizedOrder $order, OrderDataSource $adapter, int $attempt ): void {
		$args = array( $uid, $order->platform, $order->order_ref, $attempt );
		if ( $attempt <= self::MAX_RETRIES && ( wp_next_scheduled( self::RETRY_HOOK, $args )
			|| wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS * $attempt ), self::RETRY_HOOK, $args ) ) ) {
			// Outstanding delivery, kept apart from the cron event: a temporary deactivation
			// clears the event, and activation schedules it again from this marker (ids only).
			update_option( self::MARKER_PREFIX . $uid, array( 'platform' => $order->platform, 'ref' => $order->order_ref, 'attempt' => $attempt ), false );
			return;
		}
		delete_option( self::MARKER_PREFIX . $uid );
		$adapter->add_note( $order->order_ref, __( 'Withdrawal email delivery failed. Please resend the acknowledgement manually.', 'wwu-withdrawal-button' ) . ' ' . $uid );
	}

	/**
	 * Restore missing receipt events on activation and during the daily sweep.
	 *
	 * @param bool $restart Restart the scan after deactivation cleared every event.
	 * @return void
	 */
	public static function requeue( bool $restart = false ): void {
		$cursor = 'webwakeupwdb_receipt_cursor';
		if ( $restart ) {
			delete_option( $cursor );
		}
		$more = \WebWakeUpWdb\WithdrawalButton\Storage\OptionBatch::scan(
			self::MARKER_PREFIX,
			$cursor,
			200,
			static function ( string $name ): void {
				$marker = get_option( $name );
				$uid    = substr( $name, strlen( self::MARKER_PREFIX ) );
				if ( ! is_array( $marker ) || '' === $uid ) {
					return;
				}
				$args = array( $uid, (string) ( $marker['platform'] ?? '' ), (string) ( $marker['ref'] ?? '' ), (int) ( $marker['attempt'] ?? 1 ) );
				if ( $args[3] >= 1 && $args[3] <= self::MAX_RETRIES && ! wp_next_scheduled( self::RETRY_HOOK, $args ) ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RETRY_HOOK, $args );
				}
			}
		);
		if ( $more ) {
			wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention::CRON_HOOK );
		}
	}

	/**
	 * Recover the original statement even during an evidence outage.
	 *
	 * @param string $uid      Request UID.
	 * @param string $platform Adapter key.
	 * @param string $ref      Order reference.
	 * @param int    $attempt  Retry number.
	 * @return void
	 */
	public function retry( string $uid, string $platform, string $ref, int $attempt ): void {
		$adapter = Services::instance()->platforms->get( $platform );
		if ( ! $adapter ) {
			return; // Keep the marker so the daily sweep can retry when the platform returns.
		}
		if ( $attempt < 1 || $attempt > self::MAX_RETRIES || $adapter->get_meta( $ref, 'receipt_sent_' . $uid ) ) {
			delete_option( self::MARKER_PREFIX . $uid );
			return;
		}
		$order   = $adapter->get_order( $ref );
		$row     = ( new LogRepository() )->find( $uid, 'confirmed' );
		$payload = $row ? json_decode( $row['payload_json'], true ) : $adapter->get_meta( $ref, 'recovery_' . $uid );
		if ( ! $order || empty( $payload['statement'] ) ) {
			if ( $order ) {
				$this->schedule_retry( $uid, $order, $adapter, $attempt + 1 );
			}
			return;
		}
		$this->dispatch( $uid, $order, WithdrawalRequest::from_stored( $payload['statement'] ), (int) ( $row['id'] ?? 0 ), $adapter, $attempt );
	}

	/**
	 * Resend the acknowledgement for an existing confirmed request.
	 *
	 * Reconstructs the statement + order from the immutable log (the confirmed row
	 * stores the full statement) and re-runs dispatch(). Used by the admin Requests
	 * page so a merchant can resend after fixing email/SMTP — the failure notice
	 * tells them to "resend from the Requests page".
	 *
	 * @param string $request_uid Request UUID.
	 * @return bool True if the email was handed to the mailer.
	 */
	public function resend( string $request_uid ): bool {
		$repo = new LogRepository();
		$row  = $repo->find( $request_uid, 'confirmed' );
		if ( ! $row ) {
			return false;
		}

		$payload   = (array) json_decode( (string) $row['payload_json'], true );
		$statement = (array) ( $payload['statement'] ?? array() );

		$platform = (string) $row['platform'];
		$order_ref = (string) $row['order_ref'];

		$adapter = Services::instance()->platforms->get( $platform );
		if ( ! $adapter && '' === $platform ) {
			$adapter = Services::instance()->platforms->resolve_for_order( $order_ref );
		}
		if ( ! $adapter ) {
			return false;
		}

		$order = $adapter->get_order( $order_ref );
		if ( ! $order ) {
			return false;
		}

		$req = WithdrawalRequest::from_stored( $statement );
		if ( ! $req->is_valid() ) {
			return false;
		}

		return $this->dispatch( $request_uid, $order, $req, (int) $row['id'], $adapter, -1 );
	}
}
