<?php
/**
 * Complianz document injection — appends the right-of-withdrawal clauses to the
 * merchant's Complianz Privacy Policy and (when the companion add-on is active)
 * Terms & Conditions documents, via the `cmplz_document_elements` filter.
 *
 * Opt-in only (two Settings toggles, default off), **EU regional documents only**
 * (the region-less Terms & Conditions document is the one exception), and clearly
 * labelled. The text is the merchant's clause override when present, else the
 * built-in default WITHOUT the per-clause sample disclaimer (the admin UI carries
 * the lawyer-review disclaimer; the published document stays clean). This never
 * writes into Complianz's document store directly — Complianz re-runs the filter
 * on every regeneration, and turning a toggle off removes the elements next time.
 *
 * Verified contract (docs/analysis/…-complianz-i18n-law-recon-2026-06-19):
 *  - filter `cmplz_document_elements( array $elements, string $region, string $type, array $fields )`, priority 20.
 *  - `$type` slugs: the privacy document is `privacy-statement` in Complianz 7.x
 *    (verified in config/documents/documents.php of the free plugin; `privacy-policy`
 *    is kept as an alias for older builds), `terms-conditions` only exists when the
 *    `complianz-terms-conditions` companion is active.
 *  - `$region`: the privacy document is regional (`eu`, `uk`, `us`, …); the Terms &
 *    Conditions document is region-less and arrives as `all` (observed with the
 *    companion 1.4.1; `eu` is still accepted).
 *  - the elements are rebuilt on every Complianz load (the filter runs inside
 *    `load_documents()`), so there is no stored document to regenerate.
 *  - element keys must be plugin-prefixed; `content` is filtered through Complianz KSES.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Compat;

use WebWakeUpWdb\WithdrawalButton\Legal\ClauseLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Complianz Privacy / Terms document injector.
 */
final class ComplianzDocuments {

	/**
	 * Main settings option (carries the two opt-in toggles).
	 *
	 * @var string
	 */
	private const OPTION = 'webwakeupwdb_settings';

	/**
	 * Wire the document filter. No-op unless Complianz is active (the filter
	 * simply never fires), so it is safe to register unconditionally.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'cmplz_document_elements', array( $this, 'inject' ), 20, 4 );
	}

	/**
	 * Append our clauses to the relevant Complianz document, gated by region,
	 * document type, and the merchant's opt-in toggle.
	 *
	 * @param mixed  $elements Complianz elements (associative key => definition array).
	 * @param string $region   Complianz region ('eu'|'uk'|'us'|…).
	 * @param string $type     Document slug ('privacy-policy'|'terms-conditions'|…).
	 * @param mixed  $fields   Wizard field values (unused).
	 * @return mixed The input untouched when nothing is added (Complianz uses '' as
	 *               "no elements" for some documents), else the element array.
	 */
	public function inject( $elements, $region, $type, $fields ) {
		unset( $fields );
		$original = $elements;
		$elements = is_array( $elements ) ? $elements : array();

		$kind = self::document_kind( (string) $type );
		if ( '' === $kind ) {
			return $original;
		}

		/**
		 * Regions where the EU withdrawal clauses are appropriate. Default: EU only —
		 * adding them to US/CA/AU documents would be legally incorrect. A merchant who
		 * also wants UK (Consumer Contracts Regulations 2013) can extend this.
		 *
		 * @param string[] $regions Complianz region slugs.
		 */
		$regions = (array) apply_filters( 'webwakeupwdb_complianz_regions', array( 'eu' ) );

		// The Terms & Conditions document has no region of its own: Complianz passes
		// 'all'. Regional documents (privacy) stay limited to the allowed regions.
		if ( empty( $regions ) ) {
			return $original; // An integration that empties the allowed regions switches the injection off.
		}
		$region_ok = in_array( (string) $region, $regions, true ) || ( 'terms' === $kind && 'all' === (string) $region );
		if ( ! $region_ok ) {
			return $original;
		}

		$settings = (array) get_option( self::OPTION, array() );
		$lang     = strtolower( substr( determine_locale(), 0, 2 ) );

		$added = false;
		if ( 'privacy' === $kind && ! empty( $settings['complianz_inject_privacy'] ) ) {
			$elements = $this->append_privacy( $elements, $lang );
			$added    = true;
		}
		if ( 'terms' === $kind && ! empty( $settings['complianz_inject_terms'] ) && ! self::terms_withdrawal_state()['article'] ) {
			$elements = $this->append_terms( $elements, $lang );
			$added    = true;
		}
		if ( ! $added ) {
			return $original;
		}

		/**
		 * Last-chance edit of the elements we add (developer extension).
		 *
		 * @param array  $elements The full element list after our additions.
		 * @param string $type     Document slug.
		 * @param string $lang     Two-letter language.
		 */
		return (array) apply_filters( 'webwakeupwdb_complianz_elements', $elements, $type, $lang );
	}

	/**
	 * Map a Complianz document slug to our two kinds.
	 *
	 * @param string $type Complianz document slug.
	 * @return string 'privacy' | 'terms' | '' (any other document).
	 */
	private static function document_kind( string $type ): string {
		if ( 'privacy-statement' === $type || 'privacy-policy' === $type ) {
			return 'privacy';
		}
		return 'terms-conditions' === $type ? 'terms' : '';
	}

	/**
	 * What the merchant's Complianz Terms & Conditions already say about withdrawal.
	 *
	 * Read from the companion's saved options (`complianz_tc_options_terms-conditions`),
	 * whose meaning was checked in the companion's source (1.4.1):
	 * - `if_returns = yes`: the generated terms carry a COMPLETE withdrawal article,
	 *   whichever way the withdrawal is offered, so our article would print twice.
	 * - `if_returns_custom = yes` (with `if_returns_custom_link`): that article links to
	 *   the merchant's own withdrawal function; `no`: it uses the Complianz withdrawal form.
	 * - `if_returns = no`: no withdrawal article at all, only there is ours needed.
	 *
	 * @return array{article:bool,mode:string,link:string} `mode` is 'own' (link to the
	 *         merchant's function), 'complianz' (Complianz form) or '' (no article).
	 */
	public static function terms_withdrawal_state(): array {
		$opts    = (array) get_option( 'complianz_tc_options_terms-conditions', array() );
		$yes     = static function ( $value ): bool {
			return in_array( strtolower( trim( (string) $value ) ), array( 'yes', '1', 'true', 'on' ), true );
		};
		$article = $yes( $opts['if_returns'] ?? '' );
		$mode    = '';
		$link    = '';
		if ( $article ) {
			$own  = $yes( $opts['if_returns_custom'] ?? '' );
			$mode = $own ? 'own' : 'complianz';
			$link = $own ? trim( (string) ( $opts['if_returns_custom_link'] ?? '' ) ) : '';
		}

		/**
		 * Whether the Complianz Terms & Conditions already contain a withdrawal article
		 * (then ours is not added, to avoid printing it twice).
		 *
		 * @param bool                $article Detected state.
		 * @param array<string,mixed> $opts    The companion's saved terms options.
		 */
		$article = (bool) apply_filters( 'webwakeupwdb_complianz_terms_native_withdrawal', $article, $opts );
		// The article-specific override has final say.
		$article = (bool) apply_filters( 'webwakeupwdb_complianz_terms_have_withdrawal_article', $article, $opts );

		return array(
			'article' => $article,
			'mode'    => $article ? $mode : '',
			'link'    => $link,
		);
	}

	/**
	 * Whether the native article already handles withdrawal.
	 *
	 * @deprecated Use terms_withdrawal_state() to distinguish both native modes.
	 * @return bool
	 */
	public static function terms_have_native_withdrawal_link(): bool {
		return self::terms_withdrawal_state()['article'];
	}

	/**
	 * Terms & Conditions: the withdrawal article + the online/Annex I-B modality.
	 *
	 * @param array  $elements Existing elements.
	 * @param string $lang     Two-letter language.
	 * @return array
	 */
	private function append_terms( array $elements, string $lang ): array {
		$elements['webwakeupwdb_withdrawal_title'] = array(
			'title'     => __( 'Right of withdrawal', 'wwu-withdrawal-button' ),
			'numbering' => true,
		);
		$elements['webwakeupwdb_withdrawal_terms'] = array(
			'content' => $this->clause_text( 'terms', $lang ),
		);
		$elements['webwakeupwdb_withdrawal_modelform'] = array(
			'content' => __( 'You may withdraw using the model withdrawal form (Annex I-B) or directly online through the "withdraw from contract" function available in your order area throughout the withdrawal period.', 'wwu-withdrawal-button' ),
		);
		return $elements;
	}

	/**
	 * Privacy Policy: the withdrawal-log + exemption-consent record-keeping clauses.
	 *
	 * @param array  $elements Existing elements.
	 * @param string $lang     Two-letter language.
	 * @return array
	 */
	private function append_privacy( array $elements, string $lang ): array {
		$elements['webwakeupwdb_withdrawal_privacy_title'] = array(
			'title'     => __( 'Right-of-withdrawal records', 'wwu-withdrawal-button' ),
			'numbering' => true,
		);
		$elements['webwakeupwdb_withdrawal_privacy'] = array(
			'content' => $this->clause_text( 'privacy', $lang ),
		);
		$elements['webwakeupwdb_withdrawal_consent_privacy'] = array(
			'content' => $this->clause_text( 'consent_privacy', $lang ),
		);
		return $elements;
	}

	/**
	 * A clause as plain text: the merchant override verbatim when present, else the
	 * built-in default WITHOUT the per-clause sample disclaimer (so the published
	 * document is not cluttered — the admin UI carries the disclaimer).
	 *
	 * @param string $type Clause type.
	 * @param string $lang Two-letter language.
	 * @return string
	 */
	private function clause_text( string $type, string $lang ): string {
		return ClauseLibrary::has_override( $type, $lang )
			? ClauseLibrary::get( $type, $lang )
			: ClauseLibrary::default_text( $type, $lang );
	}

	/**
	 * Build the elements we would inject for a given type — used by the admin
	 * preview so the merchant sees exactly what will be added before enabling.
	 *
	 * @param string $type 'privacy-statement'|'privacy-policy'|'terms-conditions'.
	 * @param string $lang Two-letter language.
	 * @return array
	 */
	public function preview_elements( string $type, string $lang ): array {
		return ( 'terms-conditions' === $type )
			? $this->append_terms( array(), $lang )
			: $this->append_privacy( array(), $lang );
	}

	/**
	 * Whether Complianz is active (admin UI gate).
	 *
	 * @return bool
	 */
	public static function is_complianz_active(): bool {
		return defined( 'cmplz_version' ) || function_exists( 'cmplz_get_value' );
	}

	/**
	 * Whether the Terms & Conditions companion add-on is active (admin UI gate).
	 *
	 * @return bool
	 */
	public static function terms_companion_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = function_exists( 'is_plugin_active' )
			&& is_plugin_active( 'complianz-terms-conditions/complianz-terms-conditions.php' );

		/**
		 * Override the Terms-companion detection (e.g. a non-standard install path).
		 *
		 * @param bool $active Whether the companion is active.
		 */
		return (bool) apply_filters( 'webwakeupwdb_complianz_terms_companion_active', $active );
	}

	/**
	 * Ask Complianz to regenerate its documents, where it offers a way to.
	 *
	 * Complianz 7.x has no such function: it rebuilds the document elements (and so
	 * re-runs our filter) on every load, so a toggle change shows at once and this is
	 * a guarded no-op. Kept for builds that do expose `cmplz_flush_documents()`.
	 *
	 * @return void
	 */
	public static function flush(): void {
		if ( function_exists( 'cmplz_flush_documents' ) ) {
			cmplz_flush_documents();
		}
	}
}
