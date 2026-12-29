<?php
/**
 * Renders the consumer-facing "why exempt" transparency note.
 *
 * When the withdrawal button is absent because an order is exempt under Art. 59
 * (reason = 'no_withdrawal_right'), this helper builds a short, accurate note
 * naming the matched statutory exception(s) and the legal reference, so the
 * consumer understands why the right does not apply — instead of seeing silence.
 *
 * Gate: only called when `$decision->show === false` AND
 *       `$decision->reason === 'no_withdrawal_right'` — callers are responsible for
 *       enforcing both conditions before delegating here.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Frontend;

use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Domain\ExceptionTypes;
use WebWakeUpWdb\WithdrawalButton\Domain\ExemptionResolver;
use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the exemption transparency note shown to consumers.
 */
final class ExemptionNoteRenderer {

	/**
	 * Build the HTML note for an exempt order.
	 *
	 * Re-resolves per-item reasons on the order to collect the distinct Art. 59
	 * reason ids; seal-based reasons (59_e, 59_i) are skipped because they never
	 * legitimately hide the button. If the resulting set is empty the method
	 * returns an empty string (fail-safe: render nothing rather than a misleading
	 * generic message).
	 *
	 * @param NormalizedOrder $order The order to explain.
	 * @return string HTML or empty string.
	 */
	public static function render( NormalizedOrder $order ): string {
		/*
		 * Collect distinct, non-seal-based reason ids from all line items.
		 * ExemptionResolver::reason_for_item() returns null when no exemption is
		 * mapped for the item, and a reason id string when one is found. We dedupe
		 * via array keys so a reason appearing on multiple items is only listed once.
		 */
		$reason_ids = array();
		$adapter    = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( $order->platform );
		$evaluator  = new \WebWakeUpWdb\WithdrawalButton\Domain\ArticleFiftyNineEvaluator();
		// Explain what is left of the order: a product already withdrawn is not an exempt one.
		$items = $adapter ? ( new \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope( $adapter, $order ) )->items : $order->items;
		foreach ( $items as $item ) {
			$id = ExemptionResolver::reason_for_item( (array) $item, $order );
			if ( null === $id || $evaluator->item_is_withdrawable( (array) $item, $order ) ) {
				continue;
			}
			$def = ExceptionTypes::get( $id );
			/*
			 * Skip seal-based reasons (59_e and 59_i): they require the physical seal
			 * to have been broken after delivery, which cannot be verified at checkout,
			 * and they never legitimately suppress the button at the time of ordering.
			 */
			if ( null === $def || ! empty( $def['seal_based'] ) ) {
				continue;
			}
			$reason_ids[ $id ] = true;
		}

		if ( empty( $reason_ids ) ) {
			/* Fail-safe: no confirmed Art. 59 reason → render nothing. */
			return '';
		}

		$reason_ids = array_keys( $reason_ids );

		/*
		 * Merchant-supplied override wins. Saved via wp_kses_post, so it is already
		 * sanitized; we pass it through wp_kses_post() once more on output for
		 * defense-in-depth (the setting may have been imported or modified directly).
		 */
		$settings             = Settings::main();
		$custom_note          = isset( $settings['custom_exemption_note'] ) ? (string) $settings['custom_exemption_note'] : '';
		if ( '' !== $custom_note ) {
			$html = '<div class="webwakeupwdb-exempt-note">' . wp_kses_post( $custom_note ) . '</div>';
			/**
			 * Filters the exemption transparency note HTML.
			 *
			 * @param string          $html       The rendered note HTML.
			 * @param string[]        $reason_ids Matched Art. 59 reason ids.
			 * @param NormalizedOrder $order      The exempt order.
			 */
			return (string) apply_filters( 'webwakeupwdb_exemption_note_text', $html, $reason_ids, $order );
		}

		/*
		 * Default i18n note. Say only what is true of the reasons involved: a statutory
		 * exception that needs no agreement is not described as agreed at checkout; a
		 * consent-based one is (the order is only exempt when that consent was stored);
		 * a seller's own exclusion is not presented as a statutory exception.
		 */
		$groups = array(
			'statutory'   => array(),
			'conditional' => array(),
			'manual'      => array(),
		);
		foreach ( $reason_ids as $id ) {
			$def = ExceptionTypes::get( $id );
			if ( null === $def ) {
				continue;
			}
			/* Labels are already translated inside ExceptionTypes via __(). */
			$label = (string) ( $def['label'] ?? $id );
			$ref   = (string) ( $def['legal_ref'] ?? '' );
			$text  = '' !== $ref ? $label . ' — ' . $ref : $label;
			if ( 'manual' === $id ) {
				$groups['manual'][] = $text;
			} elseif ( ! empty( $def['conditional'] ) ) {
				$groups['conditional'][] = $text;
			} else {
				$groups['statutory'][] = $text;
			}
		}

		$parts = array();
		if ( ! empty( $groups['statutory'] ) ) {
			/* translators: %s: exception label(s) with their legal references. */
			$parts[] = sprintf( esc_html__( 'a statutory exception (%s)', 'wwu-withdrawal-button' ), esc_html( implode( '; ', $groups['statutory'] ) ) );
		}
		if ( ! empty( $groups['conditional'] ) ) {
			/* translators: %s: exception label(s) with their legal references. */
			$parts[] = sprintf( esc_html__( 'a statutory exception that applies because you expressly agreed to it at checkout (%s)', 'wwu-withdrawal-button' ), esc_html( implode( '; ', $groups['conditional'] ) ) );
		}
		if ( ! empty( $groups['manual'] ) ) {
			/* translators: %s: label of the seller's own exclusion. */
			$parts[] = sprintf( esc_html__( 'an exclusion set by the seller (%s)', 'wwu-withdrawal-button' ), esc_html( implode( '; ', $groups['manual'] ) ) );
		}

		if ( empty( $parts ) ) {
			/* Every matched id was unknown — remain fail-safe. */
			return '';
		}

		$whole = array_sum( array_column( $items, 'qty' ) ) >= array_sum( array_column( $order->items, 'qty' ) );
		$inner = sprintf(
			$whole
				/* translators: %s: the reasons, e.g. "a statutory exception (…); a statutory exception that applies because you expressly agreed to it at checkout (…)". */
				? esc_html__( 'The right of withdrawal does not apply to this order: every item falls under %s.', 'wwu-withdrawal-button' )
				/* translators: %s: the reasons, as in the sentence for a whole order. Shown once the other products were withdrawn or refunded. */
				: esc_html__( 'Nothing else in this order can be withdrawn: every remaining item falls under %s.', 'wwu-withdrawal-button' ),
			implode( '; ', $parts )
		);

		$html = '<div class="webwakeupwdb-exempt-note"><p>' . $inner . '</p></div>';

		/** This filter is documented above in the custom-note branch. */
		return (string) apply_filters( 'webwakeupwdb_exemption_note_text', $html, $reason_ids, $order );
	}
}
