<?php
/**
 * Withdrawal-window calculator (INFORMATIONAL ONLY).
 *
 * Computes the 14-day deadline to (a) show the consumer the remaining days and
 * (b) flag late submissions to the admin. It is deliberately NOT used to hide or
 * disable the button: hiding the function during a still-valid period (e.g. due
 * to an unknown delivery date) would itself be a dark-pattern/compliance risk.
 * The merchant decides final validity of any late request.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Computes (informational) withdrawal deadlines.
 */
final class WindowCalculator {

	/**
	 * Configured window length in days.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return int
	 */
	public function window_days( NormalizedOrder $order ): int {
		$settings = \WebWakeUpWdb\WithdrawalButton\Core\Settings::main();
		$days     = isset( $settings['withdrawal_window_days'] ) ? (int) $settings['withdrawal_window_days'] : 14;
		/**
		 * Filter the withdrawal-window length (days) for an order.
		 *
		 * @param int             $days  Window length.
		 * @param NormalizedOrder $order The order.
		 */
		$days = (int) apply_filters( 'webwakeupwdb_withdrawal_window_days', $days, $order );
		return max( 1, min( 365, $days ) );
	}

	/**
	 * Whether the deadline computed by the last deadline()/days_remaining() call rests on an
	 * estimated start (goods without a delivery date) rather than on evidence. Templates use it
	 * to word the countdown as approximate.
	 *
	 * @var bool
	 */
	private bool $last_is_estimate = false;

	/**
	 * Whether the last computed deadline is an estimate.
	 *
	 * @return bool
	 */
	public function last_is_estimate(): bool {
		return $this->last_is_estimate;
	}

	/**
	 * The date the withdrawal period starts from, with whether it is evidence or an estimate.
	 *
	 * Art. 9(2) CRD: for services and for digital content not on a tangible medium the period
	 * runs from the conclusion of the contract (the order); for goods from physical possession.
	 * The platforms record no delivery date, so for goods the completed date is only an
	 * estimate (a proxy that is usually earlier than delivery) unless an integration supplies
	 * the real date through the `webwakeupwdb_delivery_date` filter.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return array{0:?\DateTimeImmutable,1:bool} Start and whether it is an estimate.
	 */
	public function start( NormalizedOrder $order ): array {
		if ( $order->is_all_digital() ) {
			// The payment date when there is one: an order prepared by the merchant and paid later
			// through a payment link must not start the consumer's period before they agreed to it.
			return array( $order->window_start(), false );
		}

		/**
		 * The date the consumer (or a person they named) took physical possession of the goods.
		 * Return a DateTimeImmutable, a Unix timestamp or a date string; null when unknown. For
		 * orders delivered in several shipments return the LAST delivery (the period runs from
		 * the last item); for regular deliveries of goods over a period, the FIRST.
		 *
		 * @param mixed           $delivered Null by default.
		 * @param NormalizedOrder $order     The order.
		 */
		$delivered = apply_filters( 'webwakeupwdb_delivery_date', null, $order );
		if ( is_int( $delivered ) ) {
			$delivered = ( new \DateTimeImmutable( '@' . $delivered ) );
		} elseif ( is_string( $delivered ) && '' !== $delivered ) {
			try {
				$delivered = new \DateTimeImmutable( $delivered, wp_timezone() );
			} catch ( \Exception $e ) {
				$delivered = null;
			}
		}
		if ( $delivered instanceof \DateTimeImmutable ) {
			return array( $delivered, false );
		}
		return array( $order->window_start(), true );
	}

	/**
	 * Compute the deadline, or null if the start date is unknown.
	 *
	 * The period does not count the day of the starting event and ends with the last hour of
	 * the last day in the SITE's timezone (Reg. 1182/71 art. 3(1)-(2)); a period ending on a
	 * Saturday, a Sunday or a public holiday ends with the next working day (art. 3(4)), which
	 * Directive 2011/83/EU recital 41 applies to its periods. Public holidays come from the
	 * `webwakeupwdb_is_public_holiday` filter; no calendar is bundled.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return \DateTimeImmutable|null
	 */
	public function deadline( NormalizedOrder $order ): ?\DateTimeImmutable {
		list( $start, $estimate ) = $this->start( $order );
		$this->last_is_estimate   = $estimate;
		if ( ! $start ) {
			return null;
		}
		$days = $this->window_days( $order );
		$tz   = wp_timezone();
		$end  = $start->setTimezone( $tz )->setTime( 0, 0, 0 )->modify( '+' . $days . ' days' );
		for ( $i = 0; $i < 14 && $this->is_non_working_day( $end, $order ); $i++ ) {
			$end = $end->modify( '+1 day' );
		}
		$computed = $end->setTime( 23, 59, 59 );
		/**
		 * Filter the computed deadline (e.g. to use a real delivery date). A different value
		 * is taken as known, not as an estimate.
		 *
		 * @param \DateTimeImmutable $deadline Deadline.
		 * @param NormalizedOrder    $order    Order.
		 * @param int                $days     Window length.
		 */
		$deadline = apply_filters( 'webwakeupwdb_compute_deadline', $computed, $order, $days );
		if ( $deadline != $computed ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- compares the instants, not the objects.
			$this->last_is_estimate = false;
		}
		return $deadline;
	}

	/**
	 * Whether a day is a Saturday, a Sunday or a public holiday.
	 *
	 * @param \DateTimeImmutable $day   Day (site timezone).
	 * @param NormalizedOrder    $order Order (its country can decide the calendar).
	 * @return bool
	 */
	private function is_non_working_day( \DateTimeImmutable $day, NormalizedOrder $order ): bool {
		if ( (int) $day->format( 'N' ) >= 6 ) {
			return true;
		}
		/**
		 * Whether a day is a public holiday for the consumer's country. No holiday calendar is
		 * bundled: return true for the days your jurisdiction treats as public holidays.
		 *
		 * @param bool               $holiday Default false.
		 * @param \DateTimeImmutable $day     The day, in the site's timezone.
		 * @param NormalizedOrder    $order   The order (`$order->country`).
		 */
		return (bool) apply_filters( 'webwakeupwdb_is_public_holiday', false, $day, $order );
	}

	/**
	 * Calendar days remaining until the deadline day (0 on the last day, negative once past).
	 * Null if unknown.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return int|null
	 */
	public function days_remaining( NormalizedOrder $order ): ?int {
		$deadline = $this->deadline( $order );
		if ( ! $deadline ) {
			return null;
		}
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0, 0 );
		$last  = $deadline->setTimezone( $tz )->setTime( 0, 0, 0 );
		return (int) $today->diff( $last )->format( '%r%a' );
	}

	/**
	 * Whether a submission "now" is within the window. Unknown start = treated as within
	 * (never block on missing data). When the start is only an estimate (goods without a
	 * delivery date) the submission is never reported as late: the real period starts at
	 * delivery, which is later than the estimate.
	 *
	 * @param NormalizedOrder $order Order.
	 * @return bool
	 */
	public function is_within_window( NormalizedOrder $order ): bool {
		$deadline = $this->deadline( $order );
		if ( ! $deadline || $this->last_is_estimate ) {
			return true;
		}
		return ( new \DateTimeImmutable( 'now' ) )->getTimestamp() <= $deadline->getTimestamp();
	}
}
