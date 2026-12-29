<?php
/**
 * Orchestrates the two-step withdrawal flow (Art. 11a(2)–(5)).
 *
 * Step 1 (submit_statement): records the statement, issues a single-use
 * confirmation token. Step 2 (confirm): validates the token, writes the
 * immutable "confirmed" log row (the authoritative timestamp of timely exercise),
 * transitions the order, and fires webwakeupwdb_withdrawal_confirmed — the hook the
 * durable-medium (email/PDF) and timestamping layers listen on.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;
use WebWakeUpWdb\WithdrawalButton\Security\ClientInfo;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;
use WebWakeUpWdb\WithdrawalButton\Debug\Debug;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Withdrawal flow service.
 */
final class WithdrawalService {

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private $log;

	/**
	 * Window calculator.
	 *
	 * @var WindowCalculator
	 */
	private $window;

	/**
	 * Requests being confirmed by this process.
	 *
	 * @var array<string,bool>
	 */
	private static $confirming = array();

	/**
	 * Constructor.
	 *
	 * @param LogRepository|null    $log    Log repository.
	 * @param WindowCalculator|null $window Window calculator.
	 */
	public function __construct( ?LogRepository $log = null, ?WindowCalculator $window = null ) {
		$this->log    = $log ?? new LogRepository();
		$this->window = $window ?? new WindowCalculator();
	}

	/**
	 * Step 1 — record the statement and issue a confirmation token.
	 *
	 * Enforces applicability server-side: the flow may only be started for an order the
	 * resolver would actually show the function for (concluded/paid contract, in scope,
	 * not a suppressed renewal, not Art. 59-exempt). This mirrors the UI gate so a
	 * crafted or stale POST cannot record a withdrawal for an order that is not eligible
	 * (e.g. an unpaid bank-transfer order still awaiting payment).
	 *
	 * @param OrderDataSource   $adapter Platform adapter.
	 * @param NormalizedOrder   $order   Order.
	 * @param WithdrawalRequest $req     Statement.
	 * @return array{request_uid:string,confirm_token:string}|\WP_Error
	 */
	public function submit_statement( OrderDataSource $adapter, NormalizedOrder $order, WithdrawalRequest $req ) {
		// Server-side applicability gate (defense-in-depth; the UI hides the button for
		// the same orders). Filter-aware — honours webwakeupwdb_applicability_decision.
		if ( ! \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->applicability->decide( $order )->show ) {
			Debug::log( 'withdrawal', 'statement.blocked_not_eligible', array( 'order_ref' => $order->order_ref, 'status' => $order->status ) );
			return new \WP_Error(
				'webwakeupwdb_not_withdrawable',
				__( 'This order is not eligible for the right of withdrawal.', 'wwu-withdrawal-button' ),
				array( 'status' => 403 )
			);
		}

		// The merchant can hand FluentCart's withdrawals to its own add-on while a form is open.
		if ( $adapter instanceof \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter && ! $adapter::should_render() ) {
			return new \WP_Error(
				'webwakeupwdb_not_withdrawable',
				__( 'This order is not eligible for the right of withdrawal.', 'wwu-withdrawal-button' ),
				array( 'status' => 403 )
			);
		}

		$scope = new WithdrawalScope( $adapter, $order );
		if ( $adapter->is_refunded( $order->order_ref ) || $req->order_ref !== $order->order_ref || ! $scope->normalize( $req ) ) {
			return $this->invalid_selection();
		}
		$request_uid = wp_generate_uuid4();
		$token       = wp_generate_password( 24, false );

		$adapter->set_meta(
			$order->order_ref,
			'pending',
			array(
				'request_uid' => $request_uid,
				'statement'   => $req->to_array(),
				'lines'       => $scope->fingerprint( $req ),
				'token_hash'  => wp_hash( $token ),
				'expires'     => time() + ( 48 * HOUR_IN_SECONDS ),
			)
		);

		$this->log->append(
			array(
				'request_uid'    => $request_uid,
				'platform'       => $order->platform,
				'order_ref'      => $order->order_ref,
				'customer_email' => $req->email,
				'event'          => 'statement_submitted',
				'payload'        => array(
					'submitted_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'statement'    => $req->to_array(),
					'locale'       => $order->locale,
					'user_agent'   => ClientInfo::user_agent(),
				),
				'ip_address'     => ClientInfo::ip(),
			)
		);

		Debug::log( 'withdrawal', 'statement.submitted', array( 'request_uid' => $request_uid, 'order_ref' => $order->order_ref ) );

		return array(
			'request_uid'   => $request_uid,
			'confirm_token' => $token,
		);
	}

	/**
	 * Step 2 — confirm the withdrawal.
	 *
	 * @param OrderDataSource   $adapter Platform adapter.
	 * @param NormalizedOrder   $order   Order.
	 * @param WithdrawalRequest $req     Statement (re-validated server-side).
	 * @param string            $request_uid Request UID from step 1.
	 * @param string            $token       Confirmation token from step 1.
	 * @return array|\WP_Error Result payload, or WP_Error on failure.
	 */
	public function confirm( OrderDataSource $adapter, NormalizedOrder $order, WithdrawalRequest $req, string $request_uid, string $token ) {
		// One confirmation at a time per order: a double click sends two, and both would find the token unused.
		// The database lock does not stop a listener that confirms again from within this very call.
		if ( isset( self::$confirming[ $request_uid ] ) ) {
			return $this->busy();
		}
		$lock = $this->lock( $order );
		if ( null === $lock ) {
			return $this->busy();
		}
		self::$confirming[ $request_uid ] = true;
		try {
			// The order may have changed while waiting: judge it as it is now.
			if ( method_exists( $adapter, 'refresh' ) ) {
				$adapter->refresh( $order->order_ref );
				$order = $adapter->get_order( $order->order_ref );
				if ( ! $order ) {
					return $this->invalid_selection(); // Deleted in the meantime.
				}
			}
			$recorded = $this->record_confirmation( $adapter, $order, $req, $request_uid, $token );
		} finally {
			unset( self::$confirming[ $request_uid ] );
			$this->unlock( $lock );
		}
		if ( is_wp_error( $recorded ) || ! isset( $recorded['confirmed'] ) ) {
			return $recorded; // An error, or the result of the first confirmation.
		}
		list( $req, $log_id, $submitted_at, $within, $check_date ) = $recorded['confirmed'];

		$adapter->mark_withdrawal_requested( $order->order_ref );
		$adapter->add_note(
			$order->order_ref,
			$within
				? __( 'Right of withdrawal exercised by the consumer (within the period).', 'wwu-withdrawal-button' )
				: __( 'Right of withdrawal exercised by the consumer — flagged outside the computed period; please verify validity.', 'wwu-withdrawal-button' )
		);

		Debug::info( 'withdrawal', 'confirmed', array( 'request_uid' => $request_uid, 'order_ref' => $order->order_ref, 'within_window' => $within ) );

		// Subscription side-effects: stamp the subscription link + (opt-in) cancel.
		// When the period has probably ended, stop the renewals instead of ending access at once.
		$this->maybe_handle_subscription( $adapter, $order, $request_uid, $req, $within && ! $check_date );

		/**
		 * Fires when a withdrawal is confirmed. The durable-medium (email/PDF) and
		 * timestamping layers listen here to send the acknowledgement and anchor
		 * the log hash. Refer to the order via the adapter + order_ref.
		 *
		 * @param string            $request_uid Request UID.
		 * @param NormalizedOrder   $order       Order.
		 * @param WithdrawalRequest $req         Statement.
		 * @param int               $log_id      Immutable-log row id.
		 * @param OrderDataSource   $adapter     Platform adapter.
		 */
		do_action( 'webwakeupwdb_withdrawal_confirmed', $request_uid, $order, $req, $log_id, $adapter );

		return $this->result( $adapter, $order, $request_uid, $log_id, false, $submitted_at, $within );
	}

	/**
	 * Wait for the exclusive right to confirm a withdrawal on one order.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return string|null Lock name; an empty string when the database has no locks; null when another confirmation holds it.
	 */
	private function lock( NormalizedOrder $order ): ?string {
		global $wpdb;
		// Lock names belong to the whole database server.
		$name = 'webwakeupwdb_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $order->platform . '|' . $order->order_ref );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 10 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null === $got ) {
			return '';
		}
		return 1 === (int) $got ? $name : null;
	}

	/**
	 * Release the lock taken by lock().
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	private function unlock( string $name ): void {
		global $wpdb;
		if ( '' !== $name ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Validate the token and store the confirmation, while the order is locked.
	 *
	 * @param OrderDataSource   $adapter     Platform adapter.
	 * @param NormalizedOrder   $order       Order.
	 * @param WithdrawalRequest $req         Statement.
	 * @param string            $request_uid Request UID from step 1.
	 * @param string            $token       Confirmation token from step 1.
	 * @return array|\WP_Error The earlier result on a replay, or the new confirmation under the key "confirmed".
	 */
	private function record_confirmation( OrderDataSource $adapter, NormalizedOrder $order, WithdrawalRequest $req, string $request_uid, string $token ) {
		// Idempotency: if this request was already confirmed, return the prior result.
		$confirmed_uid = (string) $adapter->get_meta( $order->order_ref, 'confirmed_uid' );
		if ( '' !== $confirmed_uid && hash_equals( $confirmed_uid, $request_uid ) ) {
			$existing = $this->log->find( $request_uid, 'confirmed' );
			return $this->result( $adapter, $order, $request_uid, $existing ? (int) $existing['id'] : 0, true, (string) $adapter->get_meta( $order->order_ref, 'requested_at' ), ! $adapter->get_meta( $order->order_ref, 'late' ) );
		}

		// Validate the confirmation token against the pending record.
		$pending = $adapter->get_meta( $order->order_ref, 'pending' );
		if ( ! is_array( $pending ) || empty( $pending['token_hash'] ) ) {
			return new \WP_Error( 'webwakeupwdb_no_pending', __( 'No pending withdrawal to confirm. Please start again.', 'wwu-withdrawal-button' ), array( 'status' => 409 ) );
		}
		if ( (int) ( $pending['expires'] ?? 0 ) < time() ) {
			return new \WP_Error( 'webwakeupwdb_token_expired', __( 'This confirmation has expired. Please start the withdrawal again.', 'wwu-withdrawal-button' ), array( 'status' => 410 ) );
		}
		if ( ! hash_equals( (string) $pending['token_hash'], wp_hash( $token ) ) || ! hash_equals( (string) ( $pending['request_uid'] ?? '' ), $request_uid ) ) {
			return new \WP_Error( 'webwakeupwdb_token_invalid', __( 'Invalid confirmation. Please start the withdrawal again.', 'wwu-withdrawal-button' ), array( 'status' => 403 ) );
		}

		$scope = new WithdrawalScope( $adapter, $order, $request_uid );

		// The evidence is there but the order does not know yet. A recent row belongs to a call still at work, an
		// older one to a call interrupted halfway, which nobody else will finish: receipt included. What counts is
		// what was recorded, not what this attempt sends. Looking before appending keeps the order locked: before
		// MySQL 5.7.5 and MariaDB 10.0.2 the lock of the log would drop it, and two attempts could both finish.
		$first = $this->log->find( $request_uid, 'confirmed' );
		if ( $first ) {
			$payload = json_decode( (string) $first['payload_json'], true );
			if ( strtotime( $first['created_at'] . ' UTC' ) > time() - MINUTE_IN_SECONDS || ! is_array( $payload['statement'] ?? null ) ) {
				return $this->busy();
			}
			return $this->store_confirmation( $adapter, $order, WithdrawalRequest::from_stored( $payload['statement'] ), $scope, $request_uid, (int) $first['id'], $payload );
		}

		// Old pending tokens have no snapshot. Validate their submitted fields as in step one.
		if ( isset( $pending['statement'] ) ) {
			$req = WithdrawalRequest::from_stored( $pending['statement'] );
		}
		if ( $adapter->is_refunded( $order->order_ref ) || $req->order_ref !== $order->order_ref || ! $scope->normalize( $req )
			|| ( isset( $pending['statement'] ) && $pending['statement'] !== $req->to_array() )
			// The statement is about the lines the consumer saw: one added or replaced since then needs a new statement.
			|| ( isset( $pending['lines'] ) && $pending['lines'] !== $scope->fingerprint( $req ) )
			// Nothing left is covered any more, e.g. the merchant excluded it in the meantime.
			|| ( $scope->all_exempt && ! \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->applicability->decide( $order )->show ) ) {
			return $this->invalid_selection();
		}

		$submitted_at = gmdate( 'Y-m-d\TH:i:s\Z' );
		// The period of what is withdrawn: goods delivered today do not reopen a service bought weeks ago.
		$chosen       = $scope->chosen_order( $order, $req );
		$within       = $this->window->is_within_window( $chosen );
		$days_left    = $this->window->days_remaining( $chosen );
		// Goods without a delivery date: nobody is called late on an estimate, but the merchant is told to check.
		$check_date = $within && null !== $days_left && $days_left < 0 && $this->window->last_is_estimate();

		$payload = array(
			'statement'      => $req->to_array(),
			'order_number'   => $order->number,
			'country'        => $order->country,
			'locale'         => $order->locale,
			'submitted_at'   => $submitted_at,
			'within_window'  => $within,
			'days_left'      => $days_left,
			'check_delivery' => $check_date,
			'user_agent'     => ClientInfo::user_agent(),
			'partial_refund' => method_exists( $adapter, 'is_partially_refunded' ) && $adapter->is_partially_refunded( $order->order_ref ),
			'items_summary'  => $req->products ? '' : \WebWakeUpWdb\WithdrawalButton\DurableMedium\ReceiptBuilder::items_summary( $order ),
		);
		$log_id  = $this->log->append(
			array(
				'request_uid'    => $request_uid,
				'platform'       => $order->platform,
				'order_ref'      => $order->order_ref,
				'customer_email' => $req->email,
				'event'          => 'confirmed',
				'payload'        => $payload,
				'ip_address'     => ClientInfo::ip(),
			)
		);

		if ( $log_id < 0 ) {
			return $this->busy(); // Another call recorded it while this one was waiting for the log.
		}

		return $this->store_confirmation( $adapter, $order, $req, $scope, $request_uid, $log_id, $payload );
	}

	/**
	 * Store the order state of a recorded confirmation, while the order is locked.
	 *
	 * @param OrderDataSource   $adapter     Platform adapter.
	 * @param NormalizedOrder   $order       Order.
	 * @param WithdrawalRequest $req         Recorded statement.
	 * @param WithdrawalScope   $scope       What was withdrawn before.
	 * @param string            $request_uid Request UID.
	 * @param int               $log_id      Log row id, 0 when the evidence could not be written.
	 * @param array             $payload     Recorded evidence.
	 * @return array The new confirmation under the key "confirmed".
	 */
	private function store_confirmation( OrderDataSource $adapter, NormalizedOrder $order, WithdrawalRequest $req, WithdrawalScope $scope, string $request_uid, int $log_id, array $payload ): array {
		$submitted_at = (string) ( $payload['submitted_at'] ?? '' );
		$within       = ! empty( $payload['within_window'] );
		$check_date   = ! empty( $payload['check_delivery'] );

		// Persist the fallback and running totals together with the operational state.
		$meta = array(
			'status'        => 'pending',
			'pending'       => array(),
			'withdrawn'     => $scope->totals( $req ),
			'processed_at'  => '',
			'request_uid'   => $request_uid,
			'requested_at'  => $submitted_at,
			'locale'        => $order->locale,
			'country'       => $order->country,
			'confirmed_uid' => $request_uid,
			'late'          => $within ? 0 : 1,
		);
		if ( ! $log_id ) {
			$meta[ 'recovery_' . $request_uid ] = $payload;
		}

		// Preserve a legacy processing flag before starting another request.
		$previous_uid = (string) $adapter->get_meta( $order->order_ref, 'request_uid' );
		$processed    = $adapter->get_meta( $order->order_ref, 'processed_at' );
		if ( $previous_uid && $processed ) {
			$meta[ 'processed_' . $previous_uid ] = $processed;
		}
		$adapter->batch_meta( $order->order_ref, $meta );

		return array( 'confirmed' => array( $req, $log_id, $submitted_at, $within, $check_date ) );
	}

	/**
	 * Another call is registering the same withdrawal.
	 *
	 * @return \WP_Error
	 */
	private function busy(): \WP_Error {
		return new \WP_Error( 'webwakeupwdb_busy', __( 'Your withdrawal is already being registered. Please wait a few seconds and try again.', 'wwu-withdrawal-button' ), array( 'status' => 409 ) );
	}

	/**
	 * Reject stale selections without expanding them to the whole order.
	 *
	 * @return \WP_Error
	 */
	private function invalid_selection(): \WP_Error {
		return new \WP_Error( 'webwakeupwdb_invalid_selection', __( 'Please check the products and quantities and start again.', 'wwu-withdrawal-button' ), array( 'status' => 422 ) );
	}

	/**
	 * Subscription side-effects of a confirmed withdrawal.
	 *
	 * Stamps the link to the subscription on the order (so the dashboard can show the
	 * "Subscription" badge + the cancel/pro-rata reminder), and — only when the
	 * merchant opted in — cancels the subscription to stop future renewals. The refund
	 * and any pro-rata deduction always stay manual; the RequestsDashboard surfaces the
	 * reminder regardless of the auto-cancel toggle. No-op for non-subscription orders.
	 *
	 * @param OrderDataSource   $adapter     Platform adapter.
	 * @param NormalizedOrder   $order       Order.
	 * @param string            $request_uid Request UID (ties the evidence event to the flow).
	 * @param WithdrawalRequest $req         Confirmed statement.
	 * @param bool              $within      Within the computed period.
	 * @return void
	 */
	private function maybe_handle_subscription( OrderDataSource $adapter, NormalizedOrder $order, string $request_uid, WithdrawalRequest $req, bool $within ): void {
		$sub_ref = (string) $order->subscription_ref;
		if ( '' === $sub_ref ) {
			return; // Not a subscription order — nothing to do.
		}

		// Stamp the subscription link on the order for the dashboard reminder.
		$adapter->batch_meta(
			$order->order_ref,
			array(
				'is_subscription_initial' => $order->is_renewal ? 0 : 1,
				'subscription_ref'        => $sub_ref,
			)
		);

		$opted_in = ! empty( \WebWakeUpWdb\WithdrawalButton\Core\Settings::main()['cancel_subscription_on_withdrawal'] );
		if ( ! $opted_in || ! $adapter instanceof \WebWakeUpWdb\WithdrawalButton\Platform\SubscriptionAware ) {
			return;
		}
		// The setting covers the initial order only. What a renewal's withdrawal ends is the merchant's call.
		if ( $order->is_renewal ) {
			$adapter->add_note( $order->order_ref, '#' . $sub_ref . ' — ' . __( 'Check the withdrawn items and cancel the affected subscription manually. For a late request, stop renewals at the end of the paid period.', 'wwu-withdrawal-button' ) );
			return;
		}

		$results = array( $sub_ref => 'manual' );
		try {
			if ( method_exists( $adapter, 'cancel_for_withdrawal' ) ) {
				$results = $adapter->cancel_for_withdrawal( $order, $req, $within );
			} elseif ( $within && ! $req->products ) {
				$results[ $sub_ref ] = $adapter->cancel_subscription( $order->order_ref ) ? 'cancelled' : 'failed';
			}
		} catch ( \Throwable $error ) {
			Debug::warn( 'withdrawal', 'subscription.lookup_failed', array( 'order_ref' => $order->order_ref ) );
		}

		foreach ( $results as $id => $result ) {
			$sub_ref   = (string) $id;
			$cancelled = in_array( $result, array( 'cancelled', 'pending-cancel' ), true );
			// Evidence event (immutable log): record the attempt + outcome.
			$this->log->append(
				array(
					'request_uid'    => $request_uid,
					'platform'       => $order->platform,
					'order_ref'      => $order->order_ref,
					'customer_email' => $order->email,
					'event'          => 'subscription_cancelled',
					'payload'        => array(
						'subscription_ref' => $sub_ref,
						'result'           => $result,
						'auto'             => true,
					),
					'ip_address'     => ClientInfo::ip(),
				)
			);

			if ( 'pending-cancel' === $result ) {
				$note = __( 'Renewals stopped. The subscription will end after the prepaid period.', 'wwu-withdrawal-button' );
			} elseif ( $cancelled ) {
				$note = __( 'Subscription cancelled automatically following the withdrawal (future renewals stopped). Refund / any pro-rata: handle manually.', 'wwu-withdrawal-button' );
			} else {
				$note = __( 'Check the withdrawn items and cancel the affected subscription manually. For a late request, stop renewals at the end of the paid period.', 'wwu-withdrawal-button' );
			}
			$adapter->add_note( $order->order_ref, '#' . $sub_ref . ' — ' . $note );

			Debug::info(
				'withdrawal',
				'subscription.cancel',
				array(
					'order_ref'        => $order->order_ref,
					'subscription_ref' => $sub_ref,
					'result'           => $result,
				)
			);

			/**
			 * Fires after an attempt to auto-cancel a subscription on withdrawal.
			 *
			 * @param bool            $cancelled Whether the cancel succeeded.
			 * @param string          $sub_ref   Subscription reference.
			 * @param NormalizedOrder $order     Order.
			 * @param OrderDataSource $adapter   Adapter.
			 */
			do_action( 'webwakeupwdb_subscription_cancel_result', $cancelled, $sub_ref, $order, $adapter );
		}
	}

	/**
	 * Build the confirm result payload.
	 *
	 * @param OrderDataSource $adapter      Platform adapter.
	 * @param NormalizedOrder $order        Order.
	 * @param string          $request_uid  Request UID.
	 * @param int             $log_id       Log row id.
	 * @param bool            $already      Whether this was an idempotent replay.
	 * @param string          $submitted_at ISO submission time.
	 * @param bool            $within       Whether within the window.
	 * @return array
	 */
	private function result( OrderDataSource $adapter, NormalizedOrder $order, string $request_uid, int $log_id, bool $already, string $submitted_at = '', bool $within = true ): array {
		return array(
			'request_uid'   => $request_uid,
			'order_number'  => $order->number,
			'log_id'        => $log_id,
			'submitted_at'  => $submitted_at,
			'within_window' => $within,
			'already'       => $already,
			'receipt_sent'  => (bool) $adapter->get_meta( $order->order_ref, 'receipt_sent_' . $request_uid ),
		);
	}
}
