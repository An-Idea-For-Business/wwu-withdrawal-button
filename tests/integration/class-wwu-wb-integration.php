<?php
/**
 * Integration tests that WRITE to the store (options, products, orders, coupons, the cart).
 *
 * They are NOT part of the plugin shipped to stores (the `/tests` folder is excluded from the
 * release ZIP, see .distignore) and are not reachable from the Inspector: a production store
 * must never run code that replaces its settings or empties a customer's cart. Run them in a
 * disposable WordPress (Docker), with WooCommerce active, with WP-CLI:
 *
 *   wp eval-file wp-content/plugins/wwu-withdrawal-button/tests/integration/run.php [suite] [--locale=it_IT]
 *
 * The runner refuses to start unless the constant WWU_WB_INTEGRATION_ALLOW is true or the
 * environment variable WWU_WB_INTEGRATION=1 is set, so it cannot be fired by mistake.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Debug\SmokeTests;
use WebWakeUpWdb\WithdrawalButton\Domain\StoreProfile;
use WebWakeUpWdb\WithdrawalButton\Frontend\Template;
use WebWakeUpWdb\WithdrawalButton\Frontend\WithdrawalUrl;
use WebWakeUpWdb\WithdrawalButton\Legal\PolicyBuilder;
use WebWakeUpWdb\WithdrawalButton\REST\Routes\DebugTestsRoute;

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Write-capable integration suites.
 */
final class WWU_WB_Integration {

	/**
	 * Suite name => method.
	 *
	 * @var array<string,string>
	 */
	public const SUITES = array(
		'review_three'         => 'suite_review_three',
		'policy'               => 'suite_policy',
		'complianz_docs'       => 'suite_complianz_docs',
		'exemption_variations' => 'suite_exemption_variations',
		'service_performed'    => 'suite_service_performed',
		'service_checkout'     => 'suite_service_checkout',
		'review_fixes'         => 'suite_review_fixes',
		'platforms_retention'  => 'suite_platforms_retention',
		'order_identity'       => 'suite_order_identity',
		'confirmation_address' => 'suite_confirmation_address',
		'chooser'              => 'suite_chooser',
		'log_verification'     => 'suite_log_verification',
		'fluentcart_cancel'    => 'suite_fluentcart_cancel',
		'fresh_orders'         => 'suite_fresh_orders',
		'mixed_exempt'         => 'suite_mixed_exempt',
		'log_erasure'          => 'suite_log_erasure',
		'migration_failure'    => 'suite_migration_failure',
		'receipt_retry'        => 'suite_receipt_retry',
		'retention_sweep'      => 'suite_retention_sweep',
		'timestamp_legacy'     => 'suite_timestamp_legacy',
		'checkout_compat'      => 'suite_checkout_compat',
		'fluentcart_lines'     => 'suite_fluentcart_lines',
		'platform_compat'      => 'suite_platform_compat',
		'capped_lookup'        => 'suite_capped_lookup',
		'css_parser'           => 'suite_css_parser',
		'alias_migration'      => 'suite_alias_migration',
		'retention_recovery'   => 'suite_retention_recovery',
		'receipt_backlog'      => 'suite_receipt_backlog',
		'partial_schema'       => 'suite_partial_schema',
	);

	/**
	 * Run suites and return the canonical report.
	 *
	 * @param string $suite Suite name or 'all'.
	 * @return array
	 */
	public function run( string $suite = 'all' ): array {
		if ( 'all' !== $suite && ! isset( self::SUITES[ $suite ] ) ) {
			throw new \InvalidArgumentException( 'Unknown integration suite.' );
		}
		$names   = 'all' === $suite ? array_keys( self::SUITES ) : array( $suite );
		$summary = array( 'pass' => 0, 'fail' => 0, 'skip' => 0, 'total' => 0 );
		$report  = array();
		foreach ( $names as $name ) {
			$tests = $this->{ self::SUITES[ $name ] }();
			foreach ( $tests as $test ) {
				++$summary['total'];
				$status = $test['status'] ?? 'fail';
				if ( isset( $summary[ $status ] ) ) {
					++$summary[ $status ];
				}
			}
			$report[] = array( 'name' => $name, 'tests' => $tests );
		}
		return array( 'summary' => $summary, 'suites' => $report );
	}

	/** R3-09, R3-12–14 and WWU-16. */
	private function suite_review_three(): array {
		$tests = array();
		// R3-01. Exercise the other adapters with native-shaped items without requiring those plugins.
		$native = (object) array( 'id' => 701, 'product_id' => 0, 'post_id' => 0, 'title' => 'Service' );
		$model  = (object) array( 'items' => array( $native ), 'order_items' => new ArrayIterator( array( $native ) ) );
		foreach ( array( new \WebWakeUpWdb\WithdrawalButton\Platform\EddAdapter(), new \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter() ) as $adapter ) {
			$map = new ReflectionMethod( $adapter, 'map_items' );
			$map->setAccessible( true );
			$tests[] = $this->assert( 'line_id.' . $adapter->key(), 701 === $map->invoke( $adapter, $model )[0]['line_id'], 'Keeps the native order-item ID.' );
		}

		$smoke = new SmokeTests();
		$route = new DebugTestsRoute();
		$writes = array();
		$monitor = static function ( $sql ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b/i', $sql, $match ) ) {
				$writes[] = $match[1];
			}
			return $sql;
		};
		$before = Settings::main();
		add_filter( 'query', $monitor );
		try {
			foreach ( array_merge( array_keys( self::SUITES ), array( 'typo', 'all!', '' ) ) as $name ) {
				$request = new WP_REST_Request( 'POST' );
				$request->set_param( 'suite', $name );
				$response = $route->handle( $request );
				$tests[] = $this->assert( "inspector.reject.$name", is_wp_error( $response ) && 400 === $response->get_error_data()['status'], 'Unknown or moved suite rejected.' );
			}
			foreach ( array( $smoke, $this ) as $runner ) {
				try {
					$runner->run( 'typo' );
					$rejected = false;
				} catch ( InvalidArgumentException $e ) {
					$rejected = true;
				}
				$tests[] = $this->assert( 'dispatch.' . get_class( $runner ), $rejected, 'Unknown suite never expands to all.' );
			}
			$single = $smoke->run( 'foundation' );
			$all = $smoke->run( 'all' );
			$tests[] = $this->assert( 'inspector.dispatch', array( 'foundation' ) === array_column( $single['suites'], 'name' ) && SmokeTests::suite_names() === array_column( $all['suites'], 'name' ), 'Explicit suite and all run exactly the requested suites.' );
			add_filter( 'pre_option_webwakeupwdb_secret', '__return_empty_string' );
			$smoke->run( 'log' );
			$smoke->run( 'durable_medium' );
		} finally {
			remove_filter( 'pre_option_webwakeupwdb_secret', '__return_empty_string' );
			remove_filter( 'query', $monitor );
		}
		$tests[] = $this->assert( 'inspector.read_only', ! $writes && $before === Settings::main(), 'No SQL writes, even transiently. Detected ' . implode( ', ', $writes ) );

		$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Withdrawal', 'post_status' => 'publish' ) );
		$settings = static fn() => array( 'public_form_page_id' => $page );
		add_filter( 'pre_option_webwakeupwdb_settings', $settings );
		Settings::flush();
		try {
			$tests[] = $this->assert( 'url.public', $page && get_permalink( $page ) === WithdrawalUrl::public_page_url(), 'Published page is recommended.' );
			foreach ( array( 'draft', 'private', 'publish' ) as $status ) {
				wp_update_post( array( 'ID' => $page, 'post_status' => $status, 'post_password' => 'publish' === $status ? 'locked' : '' ) );
				$tests[] = $this->assert( "url.hidden.$status", '' === WithdrawalUrl::public_page_url(), 'Draft, private and password-protected pages cannot be recommended.' );
			}
			wp_delete_post( $page, true );
			$tests[] = $this->assert( 'url.deleted', '' === WithdrawalUrl::public_page_url(), 'Deleted page cannot be recommended.' );

			$render = static fn() => array( PolicyBuilder::build( 'en' )->to_plain(), Template::render( 'partials/consumer-guidance.php' ) );
			$reference = array();
			foreach ( array( 'goods', 'mixed', 'services' ) as $regime ) {
				$force = static fn() => $regime;
				add_filter( 'webwakeupwdb_store_regime', $force );
				$reference[ $regime ] = $render();
				remove_filter( 'webwakeupwdb_store_regime', $force );
			}
			foreach ( array( 'goods', 'mixed', 'services' ) as $detected ) {
				$cache = static fn() => $detected;
				add_filter( 'pre_transient_webwakeupwdb_store_regime', $cache );
				try {
					foreach ( array( true, false ) as $goods ) {
						$legacy = static fn() => $goods;
						add_filter( 'webwakeupwdb_store_sells_goods', $legacy );
						try {
							$expected = $goods ? ( 'mixed' === $detected ? 'mixed' : 'goods' ) : 'services';
							$tests[] = $this->assert( "profile.legacy.$detected." . (int) $goods, $expected === StoreProfile::regime() && $reference[ $expected ] === $render(), 'Policy and guidance honour the legacy flag.' );
							$modern = static fn() => $goods ? 'services' : 'goods';
							add_filter( 'webwakeupwdb_store_regime', $modern );
							$tests[] = $this->assert( "profile.priority.$detected." . (int) $goods, $goods !== StoreProfile::sells_goods() && $goods === StoreProfile::sells_services() && $reference[ $modern() ] === $render(), 'New filter takes precedence.' );
						} finally {
							remove_filter( 'webwakeupwdb_store_sells_goods', $legacy );
							remove_filter( 'webwakeupwdb_store_regime', $modern );
						}
					}
				} finally {
					remove_filter( 'pre_transient_webwakeupwdb_store_regime', $cache );
				}
			}
			$services = static fn() => 'services';
			add_filter( 'webwakeupwdb_store_regime', $services );
			unload_textdomain( 'wwu-withdrawal-button' );
			try {
				$loaded = load_textdomain( 'wwu-withdrawal-button', dirname( __DIR__, 2 ) . '/languages/wwu-withdrawal-button-fr_FR.mo' );
				$cutoff = 'vous nous avez informés de votre rétractation';
				$tests[] = $this->assert( 'locale.fr_cutoff', $loaded && false !== strpos( Template::render( 'partials/consumer-guidance.php' ), $cutoff ) && false !== strpos( PolicyBuilder::build( 'fr' )->to_plain(), $cutoff ) && false !== strpos( \WebWakeUpWdb\WithdrawalButton\Domain\ConsentText::for_reason( '59_a' ), 'je vous informe de ma rétractation' ) && false !== strpos( \WebWakeUpWdb\WithdrawalButton\Mail\ExemptionConfirmation::preview_html( '59_a' ), $cutoff ), 'All French surfaces identify the notification of withdrawal.' );
			} finally {
				unload_textdomain( 'wwu-withdrawal-button', true );
				remove_filter( 'webwakeupwdb_store_regime', $services );
			}
		} finally {
			remove_filter( 'pre_option_webwakeupwdb_settings', $settings );
			Settings::flush();
		}
		return $tests;
	}

	/**
	 * Suite: the consolidated withdrawal policy (PolicyBuilder + PolicyDocument).
	 *
	 * @return array
	 */
	private function suite_policy(): array {
		$tests   = array();
		$builder = '\WebWakeUpWdb\WithdrawalButton\Legal\PolicyBuilder';
		$ids_of  = static function ( $doc ) {
			return array_map(
				static function ( $section ) {
					return isset( $section['id'] ) ? (string) $section['id'] : '';
				},
				$doc->sections()
			);
		};

		$doc = $builder::build( 'en' );
		$ids = $ids_of( $doc );

		$tests[] = $this->assert( 'policy.has_title', '' !== $doc->title(), 'Document has a title.' );
		foreach ( array( 'right', 'how', 'refund', 'privacy', 'trader' ) as $must ) {
			$tests[] = $this->assert( 'policy.section.' . $must, in_array( $must, $ids, true ), 'Section "' . $must . '" present (got: ' . wp_json_encode( $ids ) . ').' );
		}
		$tests[] = $this->assert( 'policy.html_wrapped', false !== strpos( $doc->to_html(), 'webwakeupwdb-policy' ), 'to_html() wraps content in .webwakeupwdb-policy.' );
		$tests[] = $this->assert( 'policy.plain_nonempty', '' !== trim( $doc->to_plain() ), 'to_plain() is non-empty.' );

		// Exceptions section: present iff at least one exemption reason has targets.
		// This mutates the real option, so the restore is in a finally — a thrown
		// assertion or build() can never leak the test value into the merchant's
		// settings. (Run smoke tests off peak; the window is a single request.)
		$saved = get_option( 'webwakeupwdb_exclusions' );
		try {
			// PolicyBuilder reads exclusions via Settings::get(), which caches per
			// request; update_option() alone does not bust that cache, so we flush
			// after each mutation or the second build() would read the first value.
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array() ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$tests[] = $this->assert( 'policy.exceptions.absent_when_none', ! in_array( 'exceptions', $ids_of( $builder::build( 'en' ) ), true ), 'Exceptions section omitted when no exemptions configured.' );

			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_c' => array( 'products' => array( 123 ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$tests[] = $this->assert( 'policy.exceptions.present_when_set', in_array( 'exceptions', $ids_of( $builder::build( 'en' ) ), true ), 'Exceptions section present when an exemption reason has targets.' );
		} finally {
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
		}

		// Consumer-facing output: no merchant disclaimer or merchant hints, seller
		// details in "Who we are", one paragraph per line.
		$saved_settings  = get_option( 'webwakeupwdb_settings' );
		$saved_exclusion = get_option( 'webwakeupwdb_exclusions' );
		try {
			update_option( 'webwakeupwdb_settings', array_merge( is_array( $saved_settings ) ? $saved_settings : array(), array( 'seller_name' => 'Acme Seller Srl', 'seller_address' => 'Via Roma 1, 20100 Milano', 'merchant_email' => 'recesso@example.com' ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_e' => array( 'products' => array( 123 ), 'categories' => array() ), 'manual' => array( 'products' => array( 124 ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );

			$public = do_shortcode( '[webwakeupwdb_policy lang="en"]' );
			$tests[] = $this->assert( 'policy.public.no_disclaimer', false === strpos( $public, 'webwakeupwdb-policy__disclaimer' ) && false === stripos( $public, 'legal counsel' ), 'The public shortcode carries no merchant disclaimer.' );
			$tests[] = $this->assert( 'policy.admin.disclaimer_helper_kept', false !== strpos( $builder::disclaimer_html(), 'webwakeupwdb-policy__disclaimer' ), 'disclaimer_html() still exists for the admin preview.' );

			$hint = (string) ( \WebWakeUpWdb\WithdrawalButton\Domain\ExceptionTypes::get( '59_e' )['hint'] ?? '' );
			$tests[] = $this->assert( 'policy.public.no_merchant_hint', '' !== $hint && false === strpos( $public, esc_html( $hint ) ) && false === stripos( $public, 'assess on return' ), 'Merchant guidance (registry hint) is not printed on the public page.' );
			$tests[] = $this->assert( 'policy.public.manual_label', false === stripos( $public, 'no specific reason' ) && false !== strpos( $public, 'Other products excluded by the seller' ), 'The generic manual exclusion has a consumer label.' );

			$trader = '';
			foreach ( $builder::build( 'en' )->sections() as $section ) {
				if ( 'trader' === ( $section['id'] ?? '' ) ) {
					$trader = (string) $section['body_html'];
				}
			}
			$tests[] = $this->assert( 'policy.trader.seller_details', false !== strpos( $trader, 'Acme Seller Srl' ) && false !== strpos( $trader, 'Via Roma 1, 20100 Milano' ) && false !== strpos( $trader, 'recesso@example.com' ), 'Who we are prints seller name, address and contact.' );
			$tests[] = $this->assert( 'policy.trader.separate_paragraphs', 3 === substr_count( $trader, '<p>' ), 'Name, address and contact are separate paragraphs (got ' . substr_count( $trader, '<p>' ) . ').' );
			$plain = $builder::build( 'en' )->to_plain();
			$tests[] = $this->assert( 'policy.plain.keeps_line_breaks', false !== strpos( $plain, "Acme Seller Srl\nVia Roma 1, 20100 Milano\n" ), 'to_plain() keeps the trader lines on separate lines.' );
		} finally {
			if ( false === $saved_settings ) {
				delete_option( 'webwakeupwdb_settings' );
			} else {
				update_option( 'webwakeupwdb_settings', $saved_settings );
			}
			if ( false === $saved_exclusion ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved_exclusion );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
		}

		// Section allow-list (shortcode sections="right").
		$only_ids = $ids_of( $builder::build( 'en', array( 'sections' => array( 'right' ) ) ) );
		$tests[] = $this->assert( 'policy.sections_allowlist', array( 'right' ) === $only_ids, 'sections allow-list keeps only the requested ids (got: ' . wp_json_encode( $only_ids ) . ').' );

		// PDF surface (skip when Dompdf is not bundled, e.g. a plain source install).
		if ( \WebWakeUpWdb\WithdrawalButton\DurableMedium\PdfBuilder::is_available() ) {
			$pdf_html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $builder::build( 'en' )->to_html() . '</body></html>';
			$pdf      = ( new \WebWakeUpWdb\WithdrawalButton\DurableMedium\PdfBuilder() )->render( $pdf_html );
			$tests[]  = $this->assert( 'policy.pdf.renders', is_string( $pdf ) && 0 === strpos( (string) $pdf, '%PDF' ), 'PolicyBuilder HTML renders to a %PDF document.' );
		} else {
			$tests[] = array(
				'name'   => 'policy.pdf.renders',
				'status' => 'skip',
				'output' => 'Dompdf not available (source install) — PDF render skipped.',
			);
		}

		return $tests;
	}

	/**
	 * Suite: Complianz document injection (ComplianzDocuments).
	 *
	 * @return array
	 */
	private function suite_complianz_docs(): array {
		$tests = array();
		$docs  = new \WebWakeUpWdb\WithdrawalButton\Compat\ComplianzDocuments();

		// preview_elements() — pure, no option dependency.
		$priv  = $docs->preview_elements( 'privacy-policy', 'en' );
		$terms = $docs->preview_elements( 'terms-conditions', 'en' );
		$tests[] = $this->assert( 'complianz.preview.privacy_nonempty', ! empty( $priv ), 'Privacy preview has elements.' );
		$tests[] = $this->assert( 'complianz.preview.terms_nonempty', ! empty( $terms ), 'Terms preview has elements.' );

		$all_prefixed = true;
		foreach ( array_merge( array_keys( $priv ), array_keys( $terms ) ) as $key ) {
			if ( 0 !== strpos( (string) $key, 'webwakeupwdb_' ) ) {
				$all_prefixed = false;
				break;
			}
		}
		$tests[] = $this->assert( 'complianz.keys.prefixed', $all_prefixed, 'All element keys are webwakeupwdb_-prefixed (no collision with Complianz keys).' );

		$has_body = false;
		foreach ( $priv as $el ) {
			if ( ! empty( $el['title'] ) || isset( $el['content'] ) ) {
				$has_body = true;
				break;
			}
		}
		$tests[] = $this->assert( 'complianz.preview.has_title_or_content', $has_body, 'Preview elements carry a title or content.' );

		// inject(): region gate — non-EU is untouched (regardless of toggles).
		$tests[] = $this->assert( 'complianz.inject.non_eu_noop', array() === $docs->inject( array(), 'us', 'privacy-policy', array() ), 'Non-EU region: nothing injected.' );

		// inject(): EU + type + toggle. Mutates the main settings option to flip the
		// two toggles, restored in finally (only the two keys change; rest preserved).
		$saved = get_option( 'webwakeupwdb_settings' );
		try {
			$base = is_array( $saved ) ? $saved : array();
			update_option( 'webwakeupwdb_settings', array_merge( $base, array( 'complianz_inject_privacy' => true, 'complianz_inject_terms' => false ) ) );
			$on = $docs->inject( array(), 'eu', 'privacy-policy', array() );
			$tests[] = $this->assert( 'complianz.inject.privacy_on', isset( $on['webwakeupwdb_withdrawal_privacy'] ), 'Privacy toggle on: clauses injected for EU privacy-policy.' );
			$tests[] = $this->assert( 'complianz.inject.terms_off', array() === $docs->inject( array(), 'eu', 'terms-conditions', array() ), 'Terms toggle off: nothing injected for EU terms-conditions.' );

			// Real Complianz 7.x slugs: privacy = 'privacy-statement' (region eu), terms = region 'all'.
			update_option( 'webwakeupwdb_settings', array_merge( $base, array( 'complianz_inject_privacy' => true, 'complianz_inject_terms' => true ) ) );
			$ps = $docs->inject( array(), 'eu', 'privacy-statement', array() );
			$tests[] = $this->assert( 'complianz.inject.privacy_statement_slug', isset( $ps['webwakeupwdb_withdrawal_privacy'] ), 'EU privacy-statement (the Complianz 7.x slug) receives the clauses.' );
			$tests[] = $this->assert( 'complianz.inject.privacy_statement_us_excluded', array() === $docs->inject( array(), 'us', 'privacy-statement', array() ) && array() === $docs->inject( array(), 'ca', 'privacy-statement', array() ) && array() === $docs->inject( array(), 'au', 'privacy-statement', array() ), 'US/CA/AU privacy statements stay untouched.' );
			$tests[] = $this->assert( 'complianz.inject.privacy_all_region_excluded', array() === $docs->inject( array(), 'all', 'privacy-statement', array() ), 'The privacy statement is regional: region "all" is not injected.' );
			$tt = $docs->inject( array(), 'all', 'terms-conditions', array() );
			$tests[] = $this->assert( 'complianz.inject.terms_all_region', isset( $tt['webwakeupwdb_withdrawal_terms'] ), 'Region-less terms-conditions (region "all") receives the withdrawal article.' );
			$tests[] = $this->assert( 'complianz.inject.terms_eu_still_works', isset( $docs->inject( array(), 'eu', 'terms-conditions', array() )['webwakeupwdb_withdrawal_terms'] ), 'Terms with region "eu" (old behaviour) still receive the article.' );
			$tests[] = $this->assert( 'complianz.inject.terms_us_excluded', array() === $docs->inject( array(), 'us', 'terms-conditions', array() ), 'Terms with a US region stay untouched.' );
			$tests[] = $this->assert( 'complianz.inject.unrelated_untouched', '' === $docs->inject( '', 'eu', 'cookie-statement', array() ), 'An unrelated document keeps its original (even empty-string) elements.' );
			$tests[] = $this->assert( 'complianz.inject.empty_string_kept_when_off', '' === $docs->inject( '', 'us', 'privacy-statement', array() ), 'A skipped document keeps its original empty-string elements.' );

			// Complianz Terms with their own complete withdrawal article (if_returns = yes) → no duplicate article.
			$saved_tc = get_option( 'complianz_tc_options_terms-conditions' );
			try {
				foreach ( array(
					'own link'       => array( 'if_returns' => 'yes', 'if_returns_custom' => 'yes', 'if_returns_custom_link' => 'https://example.com/withdraw/' ),
					'complianz form' => array( 'if_returns' => 'yes', 'if_returns_custom' => 'no' ),
					'own, no link'   => array( 'if_returns' => 'yes', 'if_returns_custom' => 'yes', 'if_returns_custom_link' => '' ),
				) as $label => $opts ) {
					update_option( 'complianz_tc_options_terms-conditions', $opts );
					$tests[] = $this->assert( 'complianz.terms.article_skips.' . str_replace( ' ', '_', $label ), array() === $docs->inject( array(), 'all', 'terms-conditions', array() ), 'Complianz terms already carry a withdrawal article (' . $label . '): ours is not added.' );
				}
				update_option( 'complianz_tc_options_terms-conditions', array( 'if_returns' => 'yes', 'if_returns_custom' => 'yes', 'if_returns_custom_link' => 'https://example.com/withdraw/' ) );
				$state = \WebWakeUpWdb\WithdrawalButton\Compat\ComplianzDocuments::terms_withdrawal_state();
				$tests[] = $this->assert( 'complianz.terms.state_own', 'own' === $state['mode'] && 'https://example.com/withdraw/' === $state['link'], 'State reports the own-function mode and its link.' );
				update_option( 'complianz_tc_options_terms-conditions', array( 'if_returns' => 'yes', 'if_returns_custom' => 'no' ) );
				$tests[] = $this->assert( 'complianz.terms.state_complianz', 'complianz' === \WebWakeUpWdb\WithdrawalButton\Compat\ComplianzDocuments::terms_withdrawal_state()['mode'], 'State reports the Complianz-form mode.' );
				$tests[] = $this->assert( 'complianz.terms.article_privacy_unaffected', isset( $docs->inject( array(), 'eu', 'privacy-statement', array() )['webwakeupwdb_withdrawal_privacy'] ), 'A withdrawal article in the terms does not affect the privacy clauses.' );
				// No withdrawal article (if_returns = no, or stale custom flag only): ours is needed.
				foreach ( array( array( 'if_returns' => 'no' ), array( 'if_returns' => 'no', 'if_returns_custom' => 'yes', 'if_returns_custom_link' => 'https://example.com/x/' ), array() ) as $i => $opts ) {
					update_option( 'complianz_tc_options_terms-conditions', $opts );
					$tests[] = $this->assert( 'complianz.terms.no_article_adds.' . $i, isset( $docs->inject( array(), 'all', 'terms-conditions', array() )['webwakeupwdb_withdrawal_terms'] ), 'Complianz terms without a withdrawal article (variant ' . $i . '): ours is added.' );
				}
				// R3-11. The old filter can suppress injection without a companion option.
				add_filter( 'webwakeupwdb_complianz_terms_native_withdrawal', '__return_true' );
				try {
					$tests[] = $this->assert( 'complianz.legacy', $docs::terms_have_native_withdrawal_link() && array() === $docs->inject( array(), 'all', 'terms-conditions', array() ), 'Legacy integrations suppress duplicate articles.' );
					add_filter( 'webwakeupwdb_complianz_terms_have_withdrawal_article', '__return_false' );
					$tests[] = $this->assert( 'complianz.precedence', ! $docs::terms_have_native_withdrawal_link() && ! empty( $docs->inject( array(), 'all', 'terms-conditions', array() ) ), 'The article filter wins.' );
				} finally {
					remove_filter( 'webwakeupwdb_complianz_terms_native_withdrawal', '__return_true' );
					remove_filter( 'webwakeupwdb_complianz_terms_have_withdrawal_article', '__return_false' );
				}
			} finally {
				if ( false === $saved_tc ) {
					delete_option( 'complianz_tc_options_terms-conditions' );
				} else {
					update_option( 'complianz_tc_options_terms-conditions', $saved_tc );
				}
			}
			$tests[] = $this->assert( 'complianz.flush.safe_without_function', null === \WebWakeUpWdb\WithdrawalButton\Compat\ComplianzDocuments::flush(), 'flush() is a safe no-op when Complianz has no cmplz_flush_documents().' );

			update_option( 'webwakeupwdb_settings', array_merge( $base, array( 'complianz_inject_privacy' => false ) ) );
			$tests[] = $this->assert( 'complianz.inject.privacy_off', array() === $docs->inject( array(), 'eu', 'privacy-policy', array() ), 'Privacy toggle off: nothing injected.' );
		} finally {
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_settings' );
			} else {
				update_option( 'webwakeupwdb_settings', $saved );
			}
		}

		return $tests;
	}

	/**
	 * Suite: exemptions on variable products (variations resolve through their parent).
	 *
	 * Resolver-level checks run everywhere; the WooCommerce checks build a real variable
	 * product + order and delete them in a finally. Skipped when WooCommerce is absent.
	 *
	 * @return array
	 */
	private function suite_exemption_variations(): array {
		$tests    = array();
		$resolver = '\WebWakeUpWdb\WithdrawalButton\Domain\ExemptionResolver';

		$saved = get_option( 'webwakeupwdb_exclusions' );
		try {
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_c' => array( 'products' => array( 500 ), 'categories' => array( 77 ) ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );

			$tests[] = $this->assert( 'exemption_variations.parent_id_matches', '59_c' === $resolver::reason_for( 501, array(), 500 ), 'A variation (501) of a product tagged by id (500) resolves to its reason.' );
			$tests[] = $this->assert( 'exemption_variations.no_parent_no_match', null === $resolver::reason_for( 501, array(), 0 ), 'Without the parent id the variation alone does not match (unchanged behaviour).' );
			$tests[] = $this->assert( 'exemption_variations.own_id_still_matches', '59_c' === $resolver::reason_for( 500, array(), 0 ), 'A product tagged by its own id still matches.' );
			$tests[] = $this->assert( 'exemption_variations.category_matches', '59_c' === $resolver::reason_for( 501, array( 77 ), 500 ), 'Category ids passed for the variation match a category tag.' );

			// Precedence (WWU-14): variation itself, then parent, then category - whatever order the reasons were saved in.
			foreach ( array( 'parent first', 'variation first' ) as $order_name ) {
				$by = array(
					'59_a' => array( 'products' => array( 500 ), 'categories' => array( 88 ) ),
					'59_o' => array( 'products' => array( 501 ), 'categories' => array() ),
					'59_c' => array( 'products' => array(), 'categories' => array( 77 ) ),
				);
				if ( 'variation first' === $order_name ) {
					$by = array_reverse( $by, true );
				}
				update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => $by ) );
				\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
				$slug = str_replace( ' ', '_', $order_name );
				$tests[] = $this->assert( 'exemption_variations.precedence_variation_beats_parent.' . $slug, '59_o' === $resolver::reason_for( 501, array(), 500 ), 'An explicit reason on the variation beats the parent\'s (' . $order_name . ').' );
				$tests[] = $this->assert( 'exemption_variations.precedence_sibling_inherits_parent.' . $slug, '59_a' === $resolver::reason_for( 502, array(), 500 ), 'A sibling variation inherits the parent\'s reason (' . $order_name . ').' );
				$tests[] = $this->assert( 'exemption_variations.precedence_parent_beats_category.' . $slug, '59_a' === $resolver::reason_for( 502, array( 77 ), 500 ), 'The parent\'s reason beats a category (' . $order_name . ').' );
				$tests[] = $this->assert( 'exemption_variations.precedence_category_last.' . $slug, '59_c' === $resolver::reason_for( 503, array( 77 ), 999 ), 'A category applies when neither the item nor its parent is tagged (' . $order_name . ').' );
			}
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_c' => array( 'products' => array( 500 ), 'categories' => array( 77 ) ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );

			$ev    = new \WebWakeUpWdb\WithdrawalButton\Domain\ArticleFiftyNineEvaluator();
			$item  = array( 'product_id' => 501, 'parent_id' => 500, 'name' => 'V', 'qty' => 1, 'virtual' => false, 'downloadable' => false, 'type' => 'variation', 'category_ids' => array() );
			$order = $this->fake_order( 'IT', 'completed', false, array( $item ) );
			$tests[] = $this->assert( 'exemption_variations.unconditional_item_exempt', ! $ev->has_withdrawable_item( $order ), 'A variation of a parent tagged with an unconditional reason is exempt.' );

			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_o' => array( 'products' => array( 500 ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			foreach ( array( 501, 500 ) as $stored_pid ) {
				$cf = static function ( $consent ) use ( $stored_pid ) {
					$consent[] = array( 'product_id' => $stored_pid, 'reason_id' => '59_o' );
					return $consent;
				};
				add_filter( 'webwakeupwdb_exemption_consent', $cf );
				$tests[] = $this->assert( 'exemption_variations.consent_entry_' . $stored_pid, ! $ev->has_withdrawable_item( $order ), 'A consent entry stored against product id ' . $stored_pid . ' matches the variation line.' );
				remove_filter( 'webwakeupwdb_exemption_consent', $cf );
			}
			$tests[] = $this->assert( 'exemption_variations.no_consent_keeps_button', $ev->has_withdrawable_item( $order ), 'A conditional reason without consent keeps the button on a variation.' );
		} finally {
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
		}

		if ( ! class_exists( '\WC_Product_Variable' ) || ! function_exists( 'wc_create_order' ) ) {
			$tests[] = array(
				'name'   => 'exemption_variations.woocommerce',
				'status' => 'skip',
				'output' => 'WooCommerce not active — real variable-product checks skipped.',
			);
			return $tests;
		}

		$cleanup = array();
		$saved   = get_option( 'webwakeupwdb_exclusions' );
		try {
			$term = wp_insert_term( 'WWU smoke category ' . wp_generate_password( 6, false ), 'product_cat' );
			if ( is_wp_error( $term ) ) {
				$tests[] = $this->assert( 'exemption_variations.setup', false, 'Could not create a product category: ' . $term->get_error_message() );
				return $tests;
			}
			$cat_id = (int) $term['term_id'];

			$attribute = new \WC_Product_Attribute();
			$attribute->set_name( 'Size' );
			$attribute->set_options( array( 'S', 'M' ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$parent = new \WC_Product_Variable();
			$parent->set_name( 'WWU smoke variable product' );
			$parent->set_attributes( array( $attribute ) );
			$parent->set_category_ids( array( $cat_id ) );
			$parent_id = $parent->save();
			$cleanup[] = $parent;

			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'size' => 'S' ) );
			$variation->set_regular_price( '10' );
			$variation_id = $variation->save();

			$tests[] = $this->assert( 'exemption_variations.wc_native_gap', array() === $variation->get_category_ids(), 'Precondition: WooCommerce itself returns no categories for the variation.' );
			$tests[] = $this->assert( 'exemption_variations.wc_category_ids', array( $cat_id ) === \WebWakeUpWdb\WithdrawalButton\Platform\WooCommerceAdapter::product_category_ids( wc_get_product( $variation_id ) ), 'The adapter resolves a variation\'s categories through its parent.' );

			$order = wc_create_order();
			$order->add_product( wc_get_product( $variation_id ), 1 );
			$order->set_billing_email( 'buyer@example.com' );
			$order->save();
			$cleanup[] = $order;

			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_c' => array( 'products' => array(), 'categories' => array( $cat_id ) ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$adapter = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'woocommerce' );
			$norm    = null !== $adapter ? $adapter->get_order( (string) $order->get_id() ) : null;
			$line    = ( null !== $norm && ! empty( $norm->items ) ) ? (array) $norm->items[0] : array();
			$tests[] = $this->assert( 'exemption_variations.wc_item_shape', (int) ( $line['product_id'] ?? 0 ) === $variation_id && (int) ( $line['parent_id'] ?? 0 ) === $parent_id, 'The normalized line keeps the variation id as product_id and exposes parent_id.' );
			$tests[] = $this->assert( 'exemption_variations.wc_category_tag_matches', null !== $norm && '59_c' === $resolver::reason_for_item( $line, $norm ), 'A category-tagged exemption matches the variation line of a real order.' );

			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_c' => array( 'products' => array( $parent_id ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$tests[] = $this->assert( 'exemption_variations.wc_parent_tag_matches', null !== $norm && '59_c' === $resolver::reason_for_item( $line, $norm ), 'A parent-id-tagged exemption matches the variation line of a real order.' );

			// Block checkout: the reasons are resolved from the REAL cart (variation id, parent, category),
			// so there is no id enumeration, cap or cache to go stale.
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_o' => array( 'products' => array(), 'categories' => array( $cat_id ) ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			wc_load_cart();
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $parent_id, 1, $variation_id, array( 'attribute_plan' => 'Monthly' ) );
			$ext = \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent::cart_extension_data();
			WC()->cart->empty_cart();
			$tests[] = $this->assert( 'exemption_variations.block_cart_reasons_from_real_cart', array( '59_o' ) === $ext['reasons'], 'The block checkout cart extension reports the reason of a category-tagged variation in the real cart (got ' . wp_json_encode( $ext ) . ').' );
			$tests[] = $this->assert( 'exemption_variations.block_cart_reasons_empty_cart', array() === \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent::cart_extension_data()['reasons'], 'An empty cart needs no acknowledgement.' );

			// Explicit variation tag beats its parent in the checkout too (same effective reason as the capture).
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array(
				'59_a' => array( 'products' => array( $parent_id ), 'categories' => array() ),
				'59_o' => array( 'products' => array( $variation_id ), 'categories' => array() ),
			) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			WC()->cart->add_to_cart( $parent_id, 1, $variation_id, array( 'attribute_plan' => 'Monthly' ) );
			$ext = \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent::cart_extension_data();
			WC()->cart->empty_cart();
			$tests[] = $this->assert( 'exemption_variations.block_cart_variation_beats_parent', array( '59_o' ) === $ext['reasons'], 'A variation tagged on its own and its tagged parent give ONE reason (the variation\'s), not both (got ' . wp_json_encode( $ext ) . ').' );

			$rules = new \ReflectionMethod( \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent::class, 'cart_reason_schema' );
			if ( PHP_VERSION_ID < 80100 ) {
				$rules->setAccessible( true );
			}
			$schema = wp_json_encode( $rules->invoke( new \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent(), '59_o', false ) );
			$tests[] = $this->assert( 'exemption_variations.block_schema_has_no_product_ids', 1 !== preg_match( '/\d{3,}/', (string) $schema ) && false !== strpos( (string) $schema, '"const":"59_o"' ), 'The field rules carry the reason, never a product-id list (no 1000-id cap).' );
		} catch ( \Throwable $e ) {
			$tests[] = $this->assert( 'exemption_variations.wc_exception', false, get_class( $e ) . ': ' . $e->getMessage() );
		} finally {
			foreach ( array_reverse( $cleanup ) as $obj ) {
				$obj->delete( true );
			}
			if ( isset( $cat_id ) ) {
				wp_delete_term( $cat_id, 'product_cat' );
			}
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
		}

		return $tests;
	}

	/**
	 * Suite: Art. 59(1)(a) "service fully performed" needs consent AND performance.
	 *
	 * @return array
	 */
	private function suite_service_performed(): array {
		$tests = array();
		$ev    = new \WebWakeUpWdb\WithdrawalButton\Domain\ArticleFiftyNineEvaluator();
		$item  = static function ( int $pid ): array {
			return array( 'product_id' => $pid, 'name' => 'S' . $pid, 'qty' => 1, 'virtual' => true, 'downloadable' => false, 'type' => 'simple', 'category_ids' => array() );
		};

		$saved = get_option( 'webwakeupwdb_exclusions' );
		$cf    = static function ( $consent ) {
			$consent[] = array( 'product_id' => 7001, 'reason_id' => '59_a' );
			$consent[] = array( 'product_id' => 7002, 'reason_id' => '59_o' );
			return $consent;
		};
		try {
			update_option(
				'webwakeupwdb_exclusions',
				array(
					'by_reason'           => array(
						'59_a' => array( 'products' => array( 7001 ), 'categories' => array() ),
						'59_o' => array( 'products' => array( 7002 ), 'categories' => array() ),
					),
					'auto_detect_virtual' => false,
				)
			);
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$svc     = $this->fake_order( 'IT', 'completed', false, array( $item( 7001 ) ) );
			$digital = $this->fake_order( 'IT', 'completed', false, array( $item( 7002 ) ) );

			$tests[] = $this->assert( 'service_performed.no_consent_keeps_button', $ev->has_withdrawable_item( $svc ), 'No consent: the button stays.' );

			add_filter( 'webwakeupwdb_exemption_consent', $cf );
			$tests[] = $this->assert( 'service_performed.consent_only_keeps_button', $ev->has_withdrawable_item( $svc ), 'Consent captured but service not performed (even on a "completed" order): the button stays.' );
			$tests[] = $this->assert( 'service_performed.digital_unchanged', ! $ev->has_withdrawable_item( $digital ), 'Digital content (59_o): consent alone still exempts (unchanged).' );

			$perf = static function () {
				return true;
			};
			add_filter( 'webwakeupwdb_service_performed', $perf );
			$tests[] = $this->assert( 'service_performed.filter_true_exempts', ! $ev->has_withdrawable_item( $svc ), 'Consent + the performed filter returning true: exempt (pre-1.5.0 behaviour is restorable).' );
			remove_filter( 'webwakeupwdb_service_performed', $perf );

			remove_filter( 'webwakeupwdb_exemption_consent', $cf );
			add_filter( 'webwakeupwdb_service_performed', $perf );
			$tests[] = $this->assert( 'service_performed.performed_without_consent_keeps_button', $ev->has_withdrawable_item( $svc ), 'Performed but no consent: the button stays (consent is still required).' );
			remove_filter( 'webwakeupwdb_service_performed', $perf );
		} finally {
			remove_filter( 'webwakeupwdb_exemption_consent', $cf );
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
		}

		if ( ! class_exists( '\WC_Product_Simple' ) || ! function_exists( 'wc_create_order' ) ) {
			$tests[] = array(
				'name'   => 'service_performed.woocommerce',
				'status' => 'skip',
				'output' => 'WooCommerce not active - stored-mark and order-action checks skipped.',
			);
			return $tests;
		}

		$cleanup = array();
		$saved   = get_option( 'webwakeupwdb_exclusions' );
		try {
			$product = new \WC_Product_Simple();
			$product->set_name( 'WWU smoke service' );
			$product->set_virtual( true );
			$product->set_regular_price( '20' );
			$pid       = $product->save();
			$cleanup[] = $product;

			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_a' => array( 'products' => array( $pid ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );

			$order = wc_create_order();
			$order->add_product( wc_get_product( $pid ), 1 );
			$order->set_billing_email( 'buyer@example.com' );
			$order->set_billing_country( 'IT' );
			$order->set_status( 'completed' );
			$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent', array( array( 'product_id' => $pid, 'reason_id' => '59_a', 'consent_kind' => 'service_performed' ) ) );
			$order->save();
			$cleanup[] = $order;

			$adapter = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'woocommerce' );
			$ref     = (string) $order->get_id();
			$state   = static function () use ( $adapter, $ref ) {
				return $adapter->get_order( $ref );
			};
			$perf = '\WebWakeUpWdb\WithdrawalButton\Domain\ServicePerformance';

			$tests[] = $this->assert( 'service_performed.wc_completed_with_consent_keeps_button', $ev->has_withdrawable_item( $state() ), 'Real "completed" virtual order with stored consent but no performance mark: the button stays.' );

			$actions = (array) apply_filters( 'woocommerce_order_actions', array(), wc_get_order( $order->get_id() ) );
			$tests[]  = $this->assert( 'service_performed.wc_action_offered', isset( $actions['webwakeupwdb_mark_service_performed'] ) && ! isset( $actions['webwakeupwdb_clear_service_performed'] ), 'The "mark services as fully performed" order action is offered.' );

			$perf::mark( 'woocommerce', $ref, true );
			$tests[] = $this->assert( 'service_performed.wc_mark_exempts', ! $ev->has_withdrawable_item( $state() ), 'After the merchant marks the order as performed, the consented 59_a line is exempt.' );
			$actions = (array) apply_filters( 'woocommerce_order_actions', array(), wc_get_order( $order->get_id() ) );
			$tests[]  = $this->assert( 'service_performed.wc_action_switches', isset( $actions['webwakeupwdb_clear_service_performed'] ) && ! isset( $actions['webwakeupwdb_mark_service_performed'] ), 'Once marked, the order action offers to clear the mark.' );

			$perf::mark( 'woocommerce', $ref, false );
			$tests[] = $this->assert( 'service_performed.wc_clear_restores', $ev->has_withdrawable_item( $state() ), 'Clearing the mark brings the button back.' );

			$resolver = new \WebWakeUpWdb\WithdrawalButton\Domain\ApplicabilityResolver();
			$tests[]  = $this->assert( 'service_performed.wc_applicability_shows', $resolver->decide( $state() )->show, 'ApplicabilityResolver shows the function for the consented-but-not-performed order.' );

			// Digital content (59_o): a recorded confirmation failure keeps the button; legacy auto-detect ON hides nothing.
			$digital_product = new \WC_Product_Simple();
			$digital_product->set_name( 'WWU smoke ebook' );
			$digital_product->set_virtual( true );
			$digital_product->set_downloadable( true );
			$digital_product->set_regular_price( '9' );
			$did       = $digital_product->save();
			$cleanup[] = $digital_product;
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_o' => array( 'products' => array( $did ), 'categories' => array() ) ), 'auto_detect_virtual' => true ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$dig = wc_create_order();
			$dig->add_product( wc_get_product( $did ), 1 );
			$dig->set_billing_email( 'buyer@example.com' );
			$dig->set_billing_country( 'IT' );
			$dig->set_status( 'completed' );
			$dig->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent', array( array( 'product_id' => $did, 'reason_id' => '59_o', 'consent_kind' => 'digital_immediate' ) ) );
			$dig->save();
			$cleanup[] = $dig;
			$dref   = (string) $dig->get_id();
			$dstate = static function () use ( $adapter, $dref ) {
				return $adapter->get_order( $dref );
			};
			$tests[] = $this->assert( 'digital.consent_without_confirmation_meta_exempts', ! $ev->has_withdrawable_item( $dstate() ), 'Consent and no confirmation meta (older order): exempt as before.' );
			$adapter->set_meta( $dref, 'consent_confirmation_sent', gmdate( 'c' ) );
			$tests[] = $this->assert( 'digital.consent_and_confirmation_exempts', ! $ev->has_withdrawable_item( $dstate() ), 'Consent and a sent confirmation: exempt.' );
			$adapter->set_meta( $dref, 'consent_confirmation_sent', '0' );
			$tests[] = $this->assert( 'digital.failed_confirmation_keeps_button', $ev->has_withdrawable_item( $dstate() ), 'A recorded confirmation failure keeps the button (Art. 16(m) needs the durable-medium confirmation).' );
			$adapter->set_meta( $dref, 'consent_confirmation_sent', gmdate( 'c' ) );
			$not_begun = static function () {
				return false;
			};
			add_filter( 'webwakeupwdb_digital_performance_begun', $not_begun );
			$tests[] = $this->assert( 'digital.performance_filter_keeps_button', $ev->has_withdrawable_item( $dstate() ), 'The documented filter can say performance has not begun: the button stays.' );
			remove_filter( 'webwakeupwdb_digital_performance_begun', $not_begun );
			// Legacy auto-detect ON with an UNTAGGED completed virtual order: still withdrawable.
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array(), 'auto_detect_virtual' => true ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			$tests[] = $this->assert( 'digital.legacy_auto_detect_ignored', $ev->has_withdrawable_item( $dstate() ), 'With the legacy auto-detect option ON, a completed untagged digital order keeps the right.' );
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_a' => array( 'products' => array( $pid ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );

			// R3-03. Neither an old aggregate nor a malformed date can establish performance.
			$line = (string) $state()->items[0]['line_id'];
			$key  = $perf::PREFIX . $line;
			$adapter->set_meta( $ref, 'service_performed', gmdate( 'c' ) );
			foreach ( array( '', '0', 'true', '{"1":"2026-01-01"', '{"1":"2026-01-01"}', '2026-02-29', '2026-02-30T12:00:00Z', '2026-01-01T25:00:00Z', array( 'x' ) ) as $i => $bad ) {
				$adapter->set_meta( $ref, $key, $bad );
				$tests[] = $this->assert( "performed.invalid.$i", $ev->has_withdrawable_item( $state() ), 'Invalid evidence keeps the line withdrawable.' );
			}
			$adapter->set_meta( $ref, $key, '2024-02-29T12:00:00Z' );
			$tests[] = $this->assert( 'performed.leap_day', ! $ev->has_withdrawable_item( $state() ), 'Valid ISO date accepted.' );

			// R3-01. Two separate appointments for the same product plus two sibling variations.
			$parent = new WC_Product_Variable();
			$parent->set_name( 'Appointments' );
			$parent_id = $parent->save();
			$cleanup[] = $parent;
			$two = wc_create_order();
			$cleanup[] = $two;
			$a = (string) $two->add_product( $product, 1 );
			$b = (string) $two->add_product( $product, 1 );
			$siblings = array();
			foreach ( array( 'Morning', 'Evening' ) as $slot ) {
				$v = new WC_Product_Variation();
				$v->set_parent_id( $parent_id );
				$v->set_attributes( array( 'slot' => $slot ) );
				$v->set_regular_price( '5' );
				$v->save();
				$cleanup[] = $v;
				$siblings[] = (string) $two->add_product( $v, 1 );
			}
			list( $c, $d ) = $siblings;
			$other = (string) $two->add_product( $digital_product, 1 );
			$unconsented = new WC_Product_Simple();
			$unconsented->set_name( 'No consent' );
			$uid = $unconsented->save();
			$cleanup[] = $unconsented;
			$no = (string) $two->add_product( $unconsented, 1 );
			$two->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent', array(
				array( 'product_id' => $pid, 'reason_id' => '59_a' ),
				array( 'product_id' => $parent_id, 'reason_id' => '59_a' ),
			) );
			$two->save();
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array(
				'59_a' => array( 'products' => array( $pid, $parent_id, $uid ) ),
				'59_o' => array( 'products' => array( $did ) ),
			) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$ref2 = (string) $two->get_id();
			$state2 = $adapter->get_order( $ref2 );
			$eligible = static function () use ( $ev, $state2 ) {
				$ids = array();
				foreach ( $state2->items as $item ) {
					$one = clone $state2;
					$one->items = array( $item );
					if ( $ev->has_withdrawable_item( $one ) ) {
						$ids[] = (string) $item['line_id'];
					}
				}
				return $ids;
			};
			$actions = apply_filters( 'woocommerce_order_actions', array(), $two );
			$prefix = 'webwakeupwdb_mark_service_line_';
			$tests[] = $this->assert( 'performed.actions', isset( $actions[ $prefix . $a ], $actions[ $prefix . $b ], $actions[ $prefix . $c ], $actions[ $prefix . $d ] ) && $actions[ $prefix . $a ] !== $actions[ $prefix . $b ] && ! isset( $actions[ $prefix . $no ] ), 'Separate, distinguishable actions for each consented service.' );
			$mark = static fn( $id, $on = true ) => $perf::mark( 'woocommerce', $ref2, $on, $id );
			$before = did_action( 'webwakeupwdb_service_performed_marked' );
			// Product IDs and native item IDs can numerically coincide in a real store.
			foreach ( array_diff( array( $line, (string) $parent_id, (string) $pid, $other, $no, '*', '0', '999999999' ), array( $a, $b, $c, $d ) ) as $invalid ) {
				$tests[] = $this->assert( 'performed.reject.' . $invalid, ! $mark( $invalid ), 'Only this order’s consented service lines can be marked.' );
			}
			$tests[] = $this->assert( 'performed.no_invalid_events', $before === did_action( 'webwakeupwdb_service_performed_marked' ), 'No event on invalid requests.' );
			$_POST['wc_order_action'] = $prefix . $a;
			( new \WebWakeUpWdb\WithdrawalButton\Platform\WooCommerce\ServicePerformedAction() )->register();
			do_action( 'woocommerce_order_action_' . $prefix . $a, $two );
			unset( $_POST['wc_order_action'] );
			$tests[] = $this->assert( 'performed.duplicate', array( $b, $c, $d, $other, $no ) === $eligible(), 'Only the chosen appointment loses eligibility.' );
			$tests[] = $this->assert( 'performed.siblings', $mark( $c ) && array( $b, $d, $other, $no ) === $eligible(), 'Sibling variation is still eligible.' );

			// R3-02. Bulk changes are individual dates, including after a previous individual mark.
			$events = array();
			$watch = static function ( $platform, $ref, $on, $id ) use ( &$events ) {
				$events[] = array( $on, $id );
			};
			add_action( 'webwakeupwdb_service_performed_marked', $watch, 10, 4 );
			try {
				$meta = static function ( $id ) use ( $ref2, $perf ) {
					$fresh = wc_get_order( $ref2 );
					$fresh->read_meta_data( true );
					return $fresh->get_meta( WEBWAKEUPWDB_META_PREFIX . $perf::PREFIX . $id );
				};
				$tests[] = $this->assert( 'performed.all', $mark( null ) && array( $other, $no ) === $eligible() && ! $meta( $other ) && ! $meta( $no ), 'Bulk operation only touches consented 59_a lines.' );
				$tests[] = $this->assert( 'performed.clear_one', $mark( $a, false ) && array( $a, $other, $no ) === $eligible() && ! $meta( $a ) && $meta( $b ) && array( false, $a ) === end( $events ), 'Clear after bulk restores just one line and emits its ID.' );
				$tests[] = $this->assert( 'performed.clear_all', $mark( null, false ) && 6 === count( $eligible() ), 'Bulk clear restores all services.' );

				// WWU-37. Remove the write behind the writer's back before its readback.
				$lost = static function ( $meta_id, $oid, $key ) use ( $ref2, $perf, $a ) {
					if ( (string) $oid === $ref2 && WEBWAKEUPWDB_META_PREFIX . $perf::PREFIX . $a === $key ) {
						$fresh = wc_get_order( $oid );
						$fresh->read_meta_data( true );
						$fresh->delete_meta_data( $key );
						$fresh->save_meta_data();
					}
				};
				$notes = static fn() => count( wc_get_order_notes( array( 'order_id' => $ref2, 'limit' => 0 ) ) );
				$before = array( $notes(), count( $events ) );
				add_action( 'added_order_meta', $lost, 10, 3 );
				try {
					$tests[] = $this->assert( 'performed.failed_save', ! $mark( $a ) && ! $meta( $a ) && $before === array( $notes(), count( $events ) ), 'A lost write reports failure without a note or event.' );
				} finally {
					remove_action( 'added_order_meta', $lost, 10 );
				}

				// R3-06. Interleave another line's change while the first writer still holds its snapshot.
				foreach ( array( true, false ) as $on ) {
					$mark( $b, false );
					$interleave = static function ( $meta_id, $oid, $key ) use ( $ref2, $perf, $a, $b, $mark, $on ) {
						if ( (string) $oid === $ref2 && WEBWAKEUPWDB_META_PREFIX . $perf::PREFIX . $b === $key ) {
							$mark( $a, $on );
						}
					};
					add_action( 'added_order_meta', $interleave, 10, 3 );
					try {
						$tests[] = $this->assert( 'performed.interleave.' . (int) $on, $mark( $b ) && $on === (bool) $meta( $a ) && $meta( $b ) && array( array( $on, $a ), array( true, $b ) ) === array_slice( $events, -2 ), 'Independent changes persist and match both events.' );
					} finally {
						remove_action( 'added_order_meta', $interleave, 10 );
					}
				}
			} finally {
				remove_action( 'webwakeupwdb_service_performed_marked', $watch, 10 );
			}

			$plain = new \WC_Order();
			$plain->save();
			$cleanup[] = $plain;
			$none      = (array) apply_filters( 'woocommerce_order_actions', array(), wc_get_order( $plain->get_id() ) );
			$tests[]   = $this->assert( 'service_performed.wc_action_hidden_elsewhere', ! isset( $none['webwakeupwdb_mark_service_performed'] ), 'The order action is not offered on orders without a 59_a line.' );
		} catch ( \Throwable $e ) {
			$tests[] = $this->assert( 'service_performed.wc_exception', false, get_class( $e ) . ': ' . $e->getMessage() );
		} finally {
			foreach ( array_reverse( $cleanup ) as $obj ) {
				$obj->delete( true );
			}
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
		}

		return $tests;
	}

	/**
	 * Suite: the services / subscriptions checkout request (59_a) and goods-only wording.
	 *
	 * @return array
	 */
	private function suite_service_checkout(): array {
		$tests = array();

		// Wording: the request + proportionate payment + right lost only when fully performed.
		$text = \WebWakeUpWdb\WithdrawalButton\Domain\ConsentText::for_reason( '59_a' );
		$tests[] = $this->assert( 'service_checkout.text_proportionate', false !== stripos( $text, 'proportionate amount' ), 'The service checkbox text mentions the proportionate payment.' );
		$tests[] = $this->assert( 'service_checkout.text_fully_performed', false !== stripos( $text, 'fully performed' ) && false === stripos( $text, 'immediate' ), 'It says the right is lost only once fully performed and does not claim loss on immediate access.' );
		$mail = \WebWakeUpWdb\WithdrawalButton\Mail\ExemptionConfirmation::preview_html( '59_a' );
		$tests[] = $this->assert( 'service_checkout.mail_service', false !== strpos( $mail, 'whole withdrawal period' ) && false === strpos( $mail, 'once performance has begun' ), 'The durable-medium confirmation for a service keeps the right during the period (not "once performance has begun").' );
		$mail_o = \WebWakeUpWdb\WithdrawalButton\Mail\ExemptionConfirmation::preview_html( '59_o' );
		$tests[] = $this->assert( 'service_checkout.mail_digital_unchanged', false !== strpos( $mail_o, 'once performance has begun' ), 'The digital-content confirmation keeps its wording.' );

		if ( ! class_exists( '\WC_Product_Variable' ) || ! function_exists( 'wc_load_cart' ) ) {
			$tests[] = array( 'name' => 'service_checkout.woocommerce', 'status' => 'skip', 'output' => 'WooCommerce not active - cart checks skipped.' );
			return $tests;
		}

		$cleanup = array();
		$saved   = get_option( 'webwakeupwdb_exclusions' );
		try {
			wc_load_cart();
			WC()->cart->empty_cart();

			$term = wp_insert_term( 'WWU smoke svc ' . wp_generate_password( 6, false ), 'product_cat' );
			$cat  = (int) $term['term_id'];

			$attribute = new \WC_Product_Attribute();
			$attribute->set_name( 'Plan' );
			$attribute->set_options( array( 'Monthly' ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$parent = new \WC_Product_Variable();
			$parent->set_name( 'WWU smoke subscription' );
			// The parent is NOT virtual (WooCommerce never makes a variable parent virtual): only its variations are.
			$parent->set_attributes( array( $attribute ) );
			$parent->set_category_ids( array( $cat ) );
			$parent_id = $parent->save();
			$cleanup[] = $parent;
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'plan' => 'Monthly' ) );
			$variation->set_virtual( true );
			$variation->set_regular_price( '19' );
			$variation_id = $variation->save();
			\WC_Product_Variable::sync( $parent_id );

			$coupon = new \WC_Coupon();
			$coupon->set_code( 'wwusmoke100' );
			$coupon->set_discount_type( 'percent' );
			$coupon->set_amount( 100 );
			$coupon->save();
			$cleanup[] = $coupon;

			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_a' => array( 'products' => array(), 'categories' => array( $cat ) ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );

			$classic = new \WebWakeUpWdb\WithdrawalButton\Frontend\WooCheckoutConsent();
			$render  = static function () use ( $classic ) {
				ob_start();
				$classic->render_fields();
				return (string) ob_get_clean();
			};

			WC()->cart->add_to_cart( $parent_id, 1, $variation_id, array( 'attribute_plan' => 'Monthly' ) );
			$html = $render();
			$tests[] = $this->assert( 'service_checkout.classic_field_variation_by_category', false !== strpos( $html, 'webwakeupwdb_consent[59_a]' ), 'Classic checkout shows the required checkbox for a variable product tagged by category.' );

			WC()->cart->apply_coupon( 'wwusmoke100' );
			WC()->cart->calculate_totals();
			$html = $render();
			$tests[] = $this->assert( 'service_checkout.classic_field_total_zero', 0.0 === (float) WC()->cart->get_total( 'edit' ) && false !== strpos( $html, 'webwakeupwdb_consent[59_a]' ), 'The checkbox is still shown when a coupon brings the order total to 0 (free first period).' );

			// Before WooCommerce 9.9 the block checkout cannot show the checkbox: it must not be required either.
			$has_fields = version_compare( WC_VERSION, '9.9.0', '>=' );

			// POST through the Store API with the empty data Woo returns after a callback failure.
			// Stop before payment even if validation regresses.
			$stop = static function () {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'unexpected_checkout', 'Missing acknowledgement accepted.', 400 );
			};
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', $stop, 999 );
			try {
				woocommerce_store_api_register_endpoint_data( array( 'endpoint' => 'cart', 'namespace' => 'webwakeupwdb', 'data_callback' => '__return_empty_array' ) );
				$post = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
				$post->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
				$post->set_param( 'billing_address', array(
					'first_name' => 'Test', 'last_name' => 'Buyer', 'email' => 'buyer@example.org',
					'country' => 'IT', 'address_1' => 'Via Test 1', 'city' => 'Roma', 'state' => 'RM', 'postcode' => '00100', 'phone' => '0612345678',
				) );
				$response = rest_do_request( $post );
				$tests[] = $this->assert( 'blocks.store_api', 400 === $response->get_status() && ( $has_fields ? 'webwakeupwdb_missing_acknowledgement' : 'unexpected_checkout' ) === ( $response->get_data()['code'] ?? '' ), 'Missing acknowledgement must reach the customer as a checkout error: ' . ( $response->get_data()['code'] ?? 'no error' ) );
			} finally {
				remove_action( 'woocommerce_store_api_checkout_update_order_from_request', $stop, 999 );
				( new \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent() )->register_cart_extension();
			}

			// R3-05. Exercise the registered Store API hook with a real cart and stale draft meta.
			$draft_order = new WC_Order();
			$field = 'webwakeupwdb/c59a';
			$draft_order->update_meta_data( '_wc_other/' . $field, '1' );
			$submit = static function ( $fields, $extensions = array(), $method = 'POST' ) use ( $draft_order ) {
				$request = new WP_REST_Request( $method, '/wc/store/v1/checkout' );
				$request->set_param( 'additional_fields', $fields );
				$request->set_param( 'extensions', $extensions );
				try {
					do_action( 'woocommerce_store_api_checkout_update_order_from_request', $draft_order, $request );
					return true;
				} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
					if ( 'webwakeupwdb_missing_acknowledgement' !== $e->getErrorCode() || 400 !== $e->getCode() || '' === $e->getMessage() ) {
						throw $e;
					}
					return false;
				}
			};
			$tests[] = ! $has_fields ? $this->skip( 'blocks.missing_extension', 'Needs WooCommerce 9.9.' ) : $this->assert( 'blocks.missing_extension', ! $submit( array() ) && ! $draft_order->get_meta( WEBWAKEUPWDB_META_PREFIX . 'consent' ), 'Missing extension and stale saved checkbox cannot bypass validation.' );
			$tests[] = ! $has_fields ? $this->skip( 'blocks.wrong_extension', 'Needs WooCommerce 9.9.' ) : $this->assert( 'blocks.wrong_extension', ! $submit( array( $field => 'false' ), array( 'webwakeupwdb' => array( 'reasons' => array() ) ) ), 'False and misleading extension data rejected.' );
			$tests[] = $this->assert( 'blocks.draft', $submit( array(), array(), 'PUT' ), 'Draft edits are allowed.' );
			$existing = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/123' );
			$existing->set_url_params( array( 'id' => '123' ) );
			$paid = true;
			try {
				do_action( 'woocommerce_store_api_checkout_update_order_from_request', $draft_order, $existing );
			} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
				$paid = false;
			}
			$tests[] = $this->assert( 'blocks.pay_existing_order', $paid, 'Paying an existing order is not blocked by a product left in the cart.' );
			$draft_order->delete_meta_data( '_wc_other/' . $field );
			$tests[] = ! $has_fields ? $this->skip( 'blocks.valid', 'Needs WooCommerce 9.9.' ) : $this->assert( 'blocks.valid', $submit( array( $field => true ) ) && '1' === $draft_order->get_meta( '_wc_other/' . $field ), 'Explicit acknowledgement is available for capture.' );

			$before = wc_notice_count( 'error' );
			$classic->validate_fields();
			$tests[] = $this->assert( 'service_checkout.classic_required', wc_notice_count( 'error' ) > $before, 'Checkout is refused while the checkbox is not ticked.' );
			wc_clear_notices();

			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $parent_id, 1, $variation_id, array( 'attribute_plan' => 'Monthly' ), array( 'subscription_renewal' => array( 'renewal_order_id' => 1 ) ) );
			$tests[] = $this->assert( 'service_checkout.renewal_no_field', '' === trim( $render() ), 'A renewal in the cart does not ask for the request.' );
			$tests[] = $this->assert( 'blocks.renewal', $submit( array() ), 'Default renewal exempt.' );
			$opt_in = static fn() => array( 'treat_renewals_as_withdrawable' => true );
			add_filter( 'pre_option_webwakeupwdb_settings', $opt_in );
			Settings::flush();
			try {
				$tests[] = ! $has_fields ? $this->skip( 'blocks.renewal_opt_in', 'Needs WooCommerce 9.9.' ) : $this->assert( 'blocks.renewal_opt_in', ! $submit( array() ), 'Opted-in renewal requires its own acknowledgement.' );
			} finally {
				remove_filter( 'pre_option_webwakeupwdb_settings', $opt_in );
				Settings::flush();
			}
			WC()->cart->empty_cart();

			$ordinary = new WC_Product_Simple();
			$ordinary->set_name( 'Ordinary' );
			$ordinary->set_regular_price( '5' );
			$cleanup[] = $ordinary;
			$tests[] = $this->assert( 'blocks.ordinary', WC()->cart->add_to_cart( $ordinary->save() ) && $submit( array() ), 'Untagged cart needs no acknowledgement.' );
			WC()->cart->empty_cart();

			// Renewal order: no button (existing gate) and no consent needed.
			$resolver = new \WebWakeUpWdb\WithdrawalButton\Domain\ApplicabilityResolver();
			$renewal  = $this->fake_order( 'IT', 'completed', false, array( array( 'product_id' => $variation_id, 'parent_id' => $parent_id, 'name' => 'R', 'qty' => 1, 'virtual' => true, 'downloadable' => false, 'type' => 'variation', 'category_ids' => array( $cat ) ) ), null, true, 'sub-1' );
			$tests[] = $this->assert( 'service_checkout.renewal_no_button', ! $resolver->decide( $renewal )->show, 'A renewal order does not offer the withdrawal button.' );

			// Goods vs services wording follows what the store sells. The catalogue is isolated first
			// (every other published product goes to draft and is restored afterwards) so the claim is
			// proven whatever the test store already contains.
			global $wpdb;
			$sp          = '\WebWakeUpWdb\WithdrawalButton\Domain\StoreProfile';
			$published   = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status = 'publish' AND ID NOT IN (" . (int) $parent_id . ',' . (int) $variation_id . ')' );
			$restore_ids = array_map( 'intval', $published );
			if ( ! empty( $restore_ids ) ) {
				$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'draft' WHERE ID IN (" . implode( ',', $restore_ids ) . ')' );
			}
			// FluentCart's product types are not inspected, so its presence makes the profile 'mixed' by design.
			$fc_present = null !== \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'fluentcart' );
			$cleanup_products = array();
			try {
				if ( $fc_present ) {
					$tests[] = $this->skip( 'store_profile.catalogue_cases', 'FluentCart is active: the store profile is mixed by design.' );
					throw new \RuntimeException( 'skip-profile' );
				}
				$make             = static function ( \WC_Product $p, string $name, bool $virtual, bool $downloadable, string $status = 'publish' ) use ( &$cleanup_products ): \WC_Product {
					$p->set_name( $name );
					$p->set_virtual( $virtual );
					$p->set_downloadable( $downloadable );
					$p->set_regular_price( '5' );
					$p->set_status( $status );
					$p->save();
					$cleanup_products[] = $p;
					return $p;
				};

				// The fixture variable PARENT is not virtual, its only variation is: services.
				$tests[] = $this->assert( 'store_profile.virtual_variations_only_is_services', 'services' === $sp::regime(), 'A non-virtual variable parent with only virtual variations is a services store (got ' . $sp::regime() . ').' );

				// R3-07/08/10. The real published physical variation is older than the draft candidates.
				$physical = new WC_Product_Variation();
				$physical->set_parent_id( $parent_id );
				$physical->set_regular_price( '' );
				$physical->save();
				$cleanup_products[] = $physical;
				$tests[] = $this->assert( 'profile.empty_price', 'services' === $sp::regime(), 'An unpriced variation is not an offering.' );
				$hidden = $make( new WC_Product_Variable(), 'Draft parent', false, false, 'draft' );
				for ( $i = 1; $i <= 26; $i++ ) {
					$v = new WC_Product_Variation();
					$v->set_parent_id( $hidden->get_id() );
					$make( $v, 'Hidden', false, false );
					if ( $i >= 24 ) {
						$tests[] = $this->assert( "profile.hidden.$i", 'services' === $sp::regime(), 'Draft parents never count.' );
					}
				}
				foreach ( array( '0', '7' ) as $price ) {
					$physical->set_regular_price( $price );
					$physical->save();
					$tests[] = $this->assert( "profile.price.$price", 'mixed' === $sp::regime(), 'A priced variation beyond the first page counts, including zero.' );
				}
				$physical->set_virtual( true );
				$physical->save();
				$tests[] = $this->assert( 'profile.variation_update', 'services' === $sp::regime(), 'Virtual-only variation save invalidates mixed.' );

				$child = $make( new \WC_Product_Simple(), 'WWU smoke child', true, false );
				$child->set_virtual( false );
				$child->save();
				$tests[] = $this->assert( 'profile.product_physical', 'mixed' === $sp::regime(), 'A physical product warms the mixed cache.' );
				$child->set_virtual( true );
				$child->save();
				$tests[] = $this->assert( 'profile.product_update', 'services' === $sp::regime(), 'Virtual-only product save invalidates mixed.' );
				$group = new \WC_Product_Grouped();
				$group->set_children( array( $child->get_id() ) );
				$make( $group, 'WWU smoke group', false, false );
				$make( new \WC_Product_External(), 'WWU smoke external', false, false );
				$tests[] = $this->assert( 'store_profile.grouped_and_external_ignored', 'services' === $sp::regime(), 'A grouped parent and an external product never make a services store a goods store (got ' . $sp::regime() . ').' );

				$draft = $make( new \WC_Product_Simple(), 'WWU smoke draft physical', false, false, 'draft' );
				$tests[] = $this->assert( 'store_profile.draft_ignored', 'services' === $sp::regime(), 'A draft physical product does not count.' );

				$draft->set_status( 'publish' );
				$draft->save(); // The save hook drops the cache: no manual flush.
				$tests[] = $this->assert( 'store_profile.publishing_flips_to_mixed', 'mixed' === $sp::regime(), 'Publishing a physical product turns a services store into a mixed one without a manual flush (got ' . $sp::regime() . ').' );
				$draft->set_status( 'draft' );
				$draft->save();
				$tests[] = $this->assert( 'store_profile.unpublishing_flips_back', 'services' === $sp::regime(), 'Unpublishing it flips back.' );

				// A shippable product that also offers a download is goods (WWU-18).
				foreach ( $cleanup_products as $p ) {
					$p->delete( true ); // Back to an isolated catalogue.
				}
				$cleanup_products = array();
				$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'draft' WHERE ID IN (" . (int) $parent_id . ',' . (int) $variation_id . ')' );
				$sp::flush();
				$tests[] = $this->assert( 'store_profile.empty_catalogue_is_mixed', 'mixed' === $sp::regime(), 'An empty catalogue cannot be told: both regimes are covered (got ' . $sp::regime() . ').' );
				$make( new \WC_Product_Simple(), 'WWU smoke manual', false, true );
				$tests[] = $this->assert( 'store_profile.physical_with_download_is_goods', 'goods' === $sp::regime(), 'A non-virtual product with a download is goods, not digital (got ' . $sp::regime() . ').' );
				$make( new \WC_Product_Simple(), 'WWU smoke ebook', true, true );
				$tests[] = $this->assert( 'store_profile.physical_plus_digital_is_mixed', 'mixed' === $sp::regime(), 'Physical and virtual products together: mixed (got ' . $sp::regime() . ').' );

				// Texts follow the regime (English; the Italian run is below).
				$render = function () {
					$refund = '';
					foreach ( \WebWakeUpWdb\WithdrawalButton\Legal\PolicyBuilder::build( 'en' )->sections() as $section ) {
						if ( 'refund' === $section['id'] ) {
							$refund = $section['body_html'];
						}
					}
					return array( $refund, \WebWakeUpWdb\WithdrawalButton\Frontend\Template::render( 'partials/consumer-guidance.php' ) );
				};
				add_filter( 'webwakeupwdb_store_regime', $f = static function () {
					return 'services';
				} );
				list( $refund, $guidance ) = $render();
				remove_filter( 'webwakeupwdb_store_regime', $f );
				$tests[] = $this->assert( 'store_profile.services_texts', false === stripos( $refund . $guidance, 'goods' ) && false !== stripos( $refund, 'proportionate' ) && false !== stripos( $guidance, 'proportionate' ), 'Services regime: no goods wording, proportionate-amount wording present in policy and in the guidance box.' );
				add_filter( 'webwakeupwdb_store_regime', $f = static function () {
					return 'goods';
				} );
				list( $refund, $guidance ) = $render();
				remove_filter( 'webwakeupwdb_store_regime', $f );
				$tests[] = $this->assert( 'store_profile.goods_texts', false !== stripos( $refund, 'goods back' ) && false !== stripos( $guidance, 'send them back' ) && false === stripos( $refund . $guidance, 'proportionate' ), 'Goods regime: return wording, no proportionate-amount wording.' );
				list( $refund, $guidance ) = $render(); // The real, mixed catalogue.
				$tests[] = $this->assert( 'store_profile.mixed_texts_cover_both', false !== stripos( $refund, 'goods back' ) && false !== stripos( $refund, 'proportionate' ) && false !== stripos( $guidance, 'send them back' ) && false !== stripos( $guidance, 'proportionate' ), 'Mixed regime: both the return of goods and the proportionate amount are explained.' );

				$order_services = $this->fake_order( 'IT', 'completed', false, array( array( 'product_id' => 1, 'virtual' => true ) ) );
				$order_goods    = $this->fake_order( 'IT', 'completed', false, array( array( 'product_id' => 2, 'virtual' => false ) ) );
				$order_both     = $this->fake_order( 'IT', 'completed', false, array( array( 'product_id' => 1, 'virtual' => true ), array( 'product_id' => 2, 'virtual' => false ) ) );
				$tests[] = $this->assert( 'store_profile.regime_for_order', 'services' === $sp::regime_for_order( $order_services ) && 'goods' === $sp::regime_for_order( $order_goods ) && 'mixed' === $sp::regime_for_order( $order_both ), 'The regime of an order follows its own lines, whatever the store sells.' );
			} catch ( \RuntimeException $skip ) {
				if ( 'skip-profile' !== $skip->getMessage() ) {
					throw $skip;
				}
			} finally {
				foreach ( array_reverse( $cleanup_products ) as $p ) {
					$p->delete( true );
				}
				if ( ! empty( $restore_ids ) ) {
					$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'publish' WHERE ID IN (" . implode( ',', $restore_ids ) . ')' );
				}
				$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'publish' WHERE ID IN (" . (int) $parent_id . ',' . (int) $variation_id . ')' );
				$sp::flush();
			}
		} catch ( \Throwable $e ) {
			$tests[] = $this->assert( 'service_checkout.exception', false, get_class( $e ) . ': ' . $e->getMessage() );
		} finally {
			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->empty_cart();
				WC()->cart->remove_coupons();
			}
			foreach ( array_reverse( $cleanup ) as $obj ) {
				$obj->delete( true );
			}
			if ( isset( $cat ) ) {
				wp_delete_term( $cat, 'product_cat' );
			}
			if ( false === $saved ) {
				delete_option( 'webwakeupwdb_exclusions' );
			} else {
				update_option( 'webwakeupwdb_exclusions', $saved );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush( 'webwakeupwdb_exclusions' );
			\WebWakeUpWdb\WithdrawalButton\Domain\StoreProfile::flush();
		}

		return $tests;
	}

	/**
	 * Build a synthetic normalized order for tests.
	 *
	 * @param string                  $country          Country code.
	 * @param string                  $status           Status.
	 * @param bool                    $vat              Whether a VAT number is present.
	 * @param array                   $items            Line items.
	 * @param \DateTimeImmutable|null $created          Created date.
	 * @param bool                    $is_renewal       Whether this is a subscription renewal order.
	 * @param string                  $subscription_ref Subscription id tied to the order, or ''.
	 * @return \WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder
	 */
	private function fake_order( string $country, string $status, bool $vat, array $items, ?\DateTimeImmutable $created = null, bool $is_renewal = false, string $subscription_ref = '', $paid = false ): \WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder {
		$created = $created ?? new \DateTimeImmutable( '-1 day' );
		// $paid sentinel: false = default to the created date (paid order); null =
		// explicitly unpaid (no payment recorded); a DateTimeImmutable = explicit paid date.
		$paid_date = ( false === $paid ) ? $created : $paid;
		return new \WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder(
			'woocommerce',
			'TEST-1',
			'TEST-1',
			'buyer@example.com',
			0,
			$country,
			$status,
			'en_US',
			$created,
			$paid_date,
			$status === 'completed' ? $created : null,
			$items,
			$vat,
			$is_renewal,
			$subscription_ref
		);
	}

	/**
	 * Suite: wording and persistence fixes from the independent review (WWU-21/34/35/36/37).
	 *
	 * @return array
	 */
	private function suite_review_fixes(): array {
		$tests = array();
		$notes = '\\WebWakeUpWdb\\WithdrawalButton\\Frontend\\ExemptionNoteRenderer';
		$clau  = '\\WebWakeUpWdb\\WithdrawalButton\\Legal\\ClauseLibrary';
		$perf  = '\\WebWakeUpWdb\\WithdrawalButton\\Domain\\ServicePerformance';

		$saved_excl = get_option( 'webwakeupwdb_exclusions' );
		$saved_main = get_option( 'webwakeupwdb_settings' );
		$saved_cl   = get_option( 'webwakeupwdb_clauses' );
		$item       = static function ( int $id ): array {
			return array( 'product_id' => $id, 'name' => 'P' . $id, 'qty' => 1, 'virtual' => false, 'downloadable' => false, 'type' => 'simple', 'category_ids' => array() );
		};
		try {
			// WWU-36: the note says only what is true of each reason.
			$main                          = (array) $saved_main;
			$main['custom_exemption_note'] = '';
			update_option( 'webwakeupwdb_settings', $main );
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_c' => array( 'products' => array( 301 ), 'categories' => array() ), '59_o' => array( 'products' => array( 302 ), 'categories' => array() ), 'manual' => array( 'products' => array( 303 ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$n_unc = wp_strip_all_tags( $notes::render( $this->fake_order( 'IT', 'completed', false, array( $item( 301 ) ) ) ) );
			$agreed = static function () {
				return array( array( 'product_id' => 302, 'reason_id' => '59_o' ) );
			};
			$n_none = $notes::render( $this->fake_order( 'IT', 'completed', false, array( $item( 302 ) ) ) );
			add_filter( 'webwakeupwdb_exemption_consent', $agreed, 99 );
			$n_con = wp_strip_all_tags( $notes::render( $this->fake_order( 'IT', 'completed', false, array( $item( 302 ) ) ) ) );
			remove_filter( 'webwakeupwdb_exemption_consent', $agreed, 99 );
			$tests[] = $this->assert( 'note.no_consent_no_claim', '' === $n_none, 'Without a recorded consent nothing is said about it: ' . wp_strip_all_tags( $n_none ) );
			$n_man = wp_strip_all_tags( $notes::render( $this->fake_order( 'IT', 'completed', false, array( $item( 303 ) ) ) ) );
			$tests[] = $this->assert( 'note.unconditional_no_agreement_claim', '' !== $n_unc && false === stripos( $n_unc, 'agreed' ), 'An unconditional exception is not described as agreed at checkout: ' . $n_unc );
			$tests[] = $this->assert( 'note.conditional_mentions_agreement', false !== stripos( $n_con, 'expressly agreed' ), 'A consent-based exception says the consumer agreed: ' . $n_con );
			$tests[] = $this->assert( 'note.manual_is_not_statutory', '' !== $n_man && false === stripos( $n_man, 'statutory' ) && false !== stripos( $n_man, 'seller' ), 'A seller exclusion is not presented as statutory: ' . $n_man );

			// WWU-34 / 35: complete localised clauses, no English placeholder, configured period.
			delete_option( 'webwakeupwdb_clauses' );
			$bad = array();
			foreach ( array( 'de', 'fr', 'es', 'sv', 'it', 'en' ) as $lang ) {
				foreach ( $clau::types() as $type ) {
					$text = $clau::get( $type, $lang );
					if ( false !== strpos( $text, '[EN' ) || false !== strpos( $text, '{days}' ) || '' === $text ) {
						$bad[] = $type . '/' . $lang;
					}
				}
			}
			$tests[] = $this->assert( 'clauses.all_languages_complete', empty( $bad ), 'No English placeholder or unfilled token in de/fr/es/sv/it/en: ' . implode( ', ', $bad ) );
			$main                           = (array) $saved_main;
			$main['withdrawal_window_days'] = 30;
			update_option( 'webwakeupwdb_settings', $main );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$tests[] = $this->assert( 'clauses.configured_period_used', false !== strpos( $clau::default_text( 'precontractual', 'de' ), '30 Tagen' ) && false !== strpos( $clau::default_text( 'precontractual', 'en' ), '30 days' ), 'A 30-day store offer is stated as 30 days in the pre-contractual clause.' );
			update_option( 'webwakeupwdb_settings', $saved_main );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();

			// WWU-21: no promise of a charge.
			$consent = \WebWakeUpWdb\WithdrawalButton\Domain\ConsentText::for_reason( '59_a' );
			$consent = is_array( $consent ) ? implode( ' ', $consent ) : (string) $consent;
			$tests[] = $this->assert( 'consent.service_amount_where_due', false !== stripos( $consent, 'where one is due' ) && false === stripos( $consent, 'I will pay a proportionate' ), 'The service consent does not promise a payment when none is due.' );

			// Italian locale: the services wording is translated (and the clause is Italian), not English fallback.
			add_filter( 'webwakeupwdb_store_regime', $f = static function () {
				return 'services';
			} );
			// The site has no it_IT language installed, so load the bundled catalogue directly.
			unload_textdomain( 'wwu-withdrawal-button' );
			$switched = load_textdomain( 'wwu-withdrawal-button', dirname( __DIR__, 2 ) . '/languages/wwu-withdrawal-button-it_IT.mo' );
			$it_text  = '';
			foreach ( \WebWakeUpWdb\WithdrawalButton\Legal\PolicyBuilder::build( 'it' )->sections() as $section ) {
				if ( 'refund' === $section['id'] ) {
					$it_text = wp_strip_all_tags( $section['body_html'] );
				}
			}
			unload_textdomain( 'wwu-withdrawal-button' );
			remove_filter( 'webwakeupwdb_store_regime', $f );
			$tests[] = $this->assert( 'locale.it_refund_translated', $switched && false !== stripos( $it_text, 'importo proporzionale' ) && false === stripos( $it_text, 'proportionate' ), 'Under it_IT the services refund text is Italian: ' . mb_substr( $it_text, 0, 160 ) );

			// WWU-37: persistence is confirmed before success is announced.
			$fired = did_action( 'webwakeupwdb_service_performed_marked' );
			$tests[] = $this->assert( 'performed.unknown_order_rejected', ! $perf::mark( 'woocommerce', '99999999' ) && $fired === did_action( 'webwakeupwdb_service_performed_marked' ), 'Unknown order emits no event.' );
		} finally {
			foreach ( array( 'webwakeupwdb_exclusions' => $saved_excl, 'webwakeupwdb_settings' => $saved_main, 'webwakeupwdb_clauses' => $saved_cl ) as $k => $v ) {
				false === $v ? delete_option( $k ) : update_option( $k, $v );
			}
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
		}
		return $tests;
	}

	/**
	 * Suite: capability default, FluentCart status mapping, retention scope, timestamp state,
	 * scheduled-event cleanup (WWU-10, 24, 31, 32, 39).
	 *
	 * @return array
	 */
	private function suite_platforms_retention(): array {
		$tests = array();
		$ns    = '\\WebWakeUpWdb\\WithdrawalButton\\';
		$auth  = $ns . 'REST\\Authentication';
		$fc    = $ns . 'Platform\\FluentCartAdapter';

		// WWU-10: the default capability follows the store platform; the filter still wins.
		$woo = class_exists( 'WooCommerce' ) || function_exists( 'WC' );
		$tests[] = $this->assert( 'capability.default', $auth::capability() === ( $woo ? 'manage_woocommerce' : 'manage_options' ), 'Default admin capability is ' . ( $woo ? 'manage_woocommerce' : 'manage_options' ) . ' for this site.' );
		add_filter( 'webwakeupwdb_admin_capability', $f = static function () {
			return 'edit_pages';
		} );
		$tests[] = $this->assert( 'capability.filter_wins', 'edit_pages' === $auth::capability(), 'The webwakeupwdb_admin_capability filter still overrides the default.' );
		remove_filter( 'webwakeupwdb_admin_capability', $f );

		// WWU-24: FluentCart statuses are normalised.
		$matrix = array(
			array( 'processing', 'paid', 'processing' ),
			array( 'completed', 'paid', 'completed' ),
			array( 'on-hold', 'paid', 'paid' ),
			array( 'on-hold', 'pending', 'on-hold' ),
			array( 'canceled', 'paid', 'canceled' ),
			array( 'cancelled', 'pending', 'canceled' ),
			array( 'failed', 'failed', 'canceled' ),
			array( 'processing', 'refunded', 'refunded' ),
			array( 'completed', 'partially_refunded', 'completed' ),
			array( 'on-hold', 'failed', 'failed' ),
		);
		$bad = array();
		foreach ( $matrix as $row ) {
			if ( $fc::eligible_status( $row[0], $row[1] ) !== $row[2] ) {
				$bad[] = $row[0] . '/' . $row[1] . '=>' . $fc::eligible_status( $row[0], $row[1] );
			}
		}
		$tests[] = $this->assert( 'fluentcart.status_matrix', empty( $bad ), 'FluentCart status matrix: ' . implode( ', ', $bad ) );

		// WWU-32: only a Bitcoin attestation counts as confirmed.
		$ots  = $ns . 'Timestamp\\OpenTimestampsProvider';
		$tag  = "\x05\x88\x96\x0d\x73\xd7\x19\x01";
		$good = "\x00junk" . $tag . "\x03" . "\xc0\xc4\x2b"; // payload len 3, height varint 0xc0 0xc4 0x2b.
		$tests[] = $this->assert( 'timestamps.bitcoin_height', 713280 === $ots::bitcoin_height( $good ), 'A Bitcoin attestation yields a block height.' );
		$tests[] = $this->assert( 'timestamps.pending_has_no_height', null === $ots::bitcoin_height( "\x00pending calendar reply, no attestation" ), 'A reply without a Bitcoin attestation stays pending.' );
		$tests[] = $this->assert( 'timestamps.truncated_rejected', null === $ots::bitcoin_height( $tag . "\x09\x01" ), 'A truncated attestation is not accepted.' );

		// WWU-39: scheduled events with arguments are cleared on deactivation.
		$install = $ns . 'Core\\Install';
		wp_schedule_single_event( time() + 3600, 'webwakeupwdb_deliver_webhook', array( 'uid-a', 1 ) );
		wp_schedule_single_event( time() + 3601, 'webwakeupwdb_deliver_webhook', array( 'uid-b', 3 ) );
		wp_schedule_single_event( time() + 3602, 'webwakeupwdb_complete_network_activation', array( array( 5, 6 ) ) );
		$install::deactivate( false );
		$tests[] = $this->assert(
			'cron.args_cleared',
			false === wp_next_scheduled( 'webwakeupwdb_deliver_webhook', array( 'uid-a', 1 ) ) && false === wp_next_scheduled( 'webwakeupwdb_deliver_webhook', array( 'uid-b', 3 ) ) && false === wp_next_scheduled( 'webwakeupwdb_complete_network_activation', array( array( 5, 6 ) ) ),
			'Events scheduled with arguments are removed on deactivation.'
		);

		// A site updated from before 1.3.0 has the daily event under the old name only, and an update never runs the activation hook.
		$sweep = \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention::class; // no leading backslash: hooks compare the name as text.
		$migr  = $ns . 'Core\\Migrator';
		wp_unschedule_hook( $sweep::CRON_HOOK );
		foreach ( array( 'wwu_wb_consent_retention_purge' => 'daily', 'wwu_wb_timestamp_upgrade' => 'hourly' ) as $old_hook => $every ) {
			wp_schedule_event( time() + 3600, $every, $old_hook );
		}
		wp_schedule_single_event( time() + 3600, 'wwu_wb_deliver_webhook', array( 'uid-c', 2 ) );
		$saved_version = get_option( $migr::OPTION_DB_VERSION );
		update_option( $migr::OPTION_DB_VERSION, '7' );
		$migr::maybe_upgrade();
		$tests[] = $this->assert( 'cron.legacy_removed', false === wp_next_scheduled( 'wwu_wb_consent_retention_purge' ) && false === wp_next_scheduled( 'wwu_wb_timestamp_upgrade' ) && false === wp_next_scheduled( 'wwu_wb_deliver_webhook', array( 'uid-c', 2 ) ) && (string) WEBWAKEUPWDB_SCHEMA_VERSION === (string) get_option( $migr::OPTION_DB_VERSION ), 'The upgrade removes the events of the versions before 1.3.0.' );
		update_option( $migr::OPTION_DB_VERSION, $saved_version );
		remove_action( 'init', array( $sweep, 'schedule' ) );
		$loader = new $sweep();
		$loader->register();
		$hooked = false !== has_action( 'init', array( $sweep, 'schedule' ) );
		$sweep::schedule();
		$first = wp_next_scheduled( $sweep::CRON_HOOK );
		$sweep::schedule();
		$events = array_filter( _get_cron_array(), static function ( $hooks ) use ( $sweep ) { return isset( $hooks[ $sweep::CRON_HOOK ] ); } );
		$tests[] = $this->assert( 'cron.daily_sweep_restored', $hooked && false !== $first && 'daily' === wp_get_schedule( $sweep::CRON_HOOK ) && 1 === count( $events ), 'Loading the plugin schedules the daily sweep once, without an activation.' );
		remove_action( $sweep::CRON_HOOK, array( $loader, 'purge' ) );

		// WWU-31: the retention sweep erases IPs on FluentCart consent records and old receipts.
		$saved_main = get_option( 'webwakeupwdb_settings' );
		$main       = (array) $saved_main;
		$main['retention_years'] = 1;
		update_option( 'webwakeupwdb_settings', $main );
		\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
		$old = gmdate( 'c', time() - ( 3 * YEAR_IN_SECONDS ) );
		$new = gmdate( 'c', time() - DAY_IN_SECONDS );
		update_option( 'webwakeupwdb_fc_990001', array( 'consent' => array( array( 'reason_id' => '59_a', 'ip' => '203.0.113.9', 'consented_at' => $old ) ) ), false );
		update_option( 'webwakeupwdb_fc_990002', array( 'consent' => array( array( 'reason_id' => '59_a', 'ip' => '203.0.113.10', 'consented_at' => $new ) ) ), false );
		$up   = wp_upload_dir( null, false );
		$dir  = trailingslashit( $up['basedir'] ) . 'webwakeupwdb/receipts';
		wp_mkdir_p( $dir );
		$oldf = $dir . '/wwu-test-old.pdf';
		$newf = $dir . '/wwu-test-new.pdf';
		file_put_contents( $oldf, '%PDF-1.4 old' ); // phpcs:ignore WordPress.WP_Filesystem
		file_put_contents( $newf, '%PDF-1.4 new' ); // phpcs:ignore WordPress.WP_Filesystem
		touch( $oldf, time() - ( 3 * YEAR_IN_SECONDS ) );
		( new \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention() )->purge();
		$o1 = get_option( 'webwakeupwdb_fc_990001' );
		$o2 = get_option( 'webwakeupwdb_fc_990002' );
		$fc_on   = null !== \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'fluentcart' );
		if ( ! $fc_on ) {
			$tests[] = $this->skip( 'retention.fluentcart', 'FluentCart is not active on this site.' );
		}
		$fc_on && $tests[] = $this->assert( 'retention.fluentcart_old_ip_erased', '' === (string) ( $o1['consent'][0]['ip'] ?? 'x' ), 'An old FluentCart consent record loses its IP.' );
		$fc_on && $tests[] = $this->assert( 'retention.fluentcart_recent_ip_kept', '203.0.113.10' === ( $o2['consent'][0]['ip'] ?? '' ), 'A recent FluentCart consent record keeps its IP.' );
		$tests[] = $this->assert( 'retention.old_receipt_deleted', ! file_exists( $oldf ) && file_exists( $newf ), 'Only the receipt past the horizon is deleted.' );
		delete_option( 'webwakeupwdb_fc_990001' );
		delete_option( 'webwakeupwdb_fc_990002' );
		wp_delete_file( $newf );
		false === $saved_main ? delete_option( 'webwakeupwdb_settings' ) : update_option( 'webwakeupwdb_settings', $saved_main );
		\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();

		return $tests;
	}

	/**
	 * Create a WooCommerce order and an Easy Digital Downloads and a FluentCart order with the SAME numeric ID.
	 *
	 * @param string $email Billing email of all three.
	 * @return array{id:int,wc:\WC_Order,fc_customer:int,keys:array<string,string>}|null Null when a platform is missing.
	 */
	private function make_same_id_orders( string $email, int $user_id = 0 ): ?array {
		if ( ! function_exists( 'wc_create_order' ) || ! function_exists( 'edd_add_order' ) || ! class_exists( '\\FluentCart\\App\\Models\\Order' ) ) {
			return null;
		}
		$wc = wc_create_order();
		$wc->set_billing_email( $email );
		$wc->set_billing_country( 'IT' );
		$wc->set_customer_id( $user_id );
		$wc->set_status( 'completed' );
		$wc->save();
		$id = (int) $wc->get_id();

		$edd_key = 'edd-key-' . $id;
		edd_add_order( array( 'id' => $id, 'status' => 'complete', 'email' => $email, 'type' => 'sale', 'currency' => 'EUR', 'total' => 10, 'payment_key' => $edd_key, 'user_id' => $user_id, 'date_created' => current_time( 'mysql', true ) ) );

		$customer = \FluentCart\App\Models\Customer::query()->create( array( 'email' => $email, 'first_name' => 'S', 'last_name' => 'T' ) );
		$fc_hash  = wp_generate_uuid4();
		$fc       = new \FluentCart\App\Models\Order();
		$fc->forceFill( array( 'id' => $id, 'customer_id' => $customer->id, 'status' => 'completed', 'payment_status' => 'paid', 'total_amount' => 1000, 'subtotal' => 1000, 'currency' => 'EUR', 'type' => 'payment', 'payment_method' => 'offline_payment', 'uuid' => $fc_hash, 'invoice_no' => 'INV-' . $id, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
		$fc->save();

		return array(
			'id'          => $id,
			'wc'          => $wc,
			'fc_customer' => (int) $customer->id,
			'keys'        => array( 'woocommerce' => (string) $wc->get_order_key(), 'edd' => $edd_key, 'fluentcart' => $fc_hash ),
		);
	}

	/**
	 * Suite: in an order with covered and exempt products, only the covered ones can be withdrawn.
	 *
	 * @return array
	 */
	private function suite_mixed_exempt(): array {
		$tests    = array();
		$services = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance();
		$adapter  = $services->platforms->get( 'woocommerce' );
		if ( ! $adapter ) {
			return array( $this->skip( 'mixed_exempt', 'Needs WooCommerce.' ) );
		}
		$saved    = get_option( 'webwakeupwdb_exclusions' );
		$products = array();
		$order    = wc_create_order( array( 'status' => 'pending' ) );
		foreach ( array( 'Mug', 'Course' ) as $name ) {
			$product = new WC_Product_Simple();
			$product->set_name( $name );
			$product->set_regular_price( '10' );
			$product->save();
			$products[ $name ] = $product;
			$order->add_product( $product, 2 );
		}
		try {
			$course = $products['Course']->get_id();
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_o' => array( 'products' => array( $course ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$order->set_billing_country( 'IT' );
			$order->set_billing_email( 'mixed@example.com' );
			$order->set_status( 'processing' );
			$order->save();
			$ref   = (string) $order->get_id();
			$scope = static function () use ( $adapter, $ref ) {
				$adapter->flush();
				return new \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope( $adapter, $adapter->get_order( $ref ) );
			};
			$tests[] = $this->assert( 'mixed_exempt.no_consent', array( 'Mug', 'Course' ) === array_keys( $scope()->choices() ) && array() === $scope()->exempt, 'Without the consent both products can be withdrawn.' );

			$order->update_meta_data( WEBWAKEUPWDB_META_PREFIX . 'consent', array( array( 'product_id' => $course, 'reason_id' => '59_o', 'consent_kind' => 'digital_immediate' ) ) );
			$order->save();
			$mixed   = $scope();
			$tests[] = $this->assert( 'mixed_exempt.choices', array( 'Mug' ) === array_keys( $mixed->choices() ) && array( 'Course' ) === $mixed->exempt, 'With the consent only the covered product is offered.' );

			$statement = static function ( array $names ) use ( $ref ) {
				return \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest::from_input( array( 'order_ref' => $ref, 'name' => 'Gina', 'email' => 'mixed@example.com', 'products' => $names ) );
			};
			$whole   = $statement( array() );
			$tests[] = $this->assert( 'mixed_exempt.whole_order', $mixed->normalize( $whole ) && array( 'Mug' ) === $whole->products && array( 'Mug' => 2 ) === $whole->product_quantities, 'A whole-order request names the covered products only.' );
			$tests[] = $this->assert( 'mixed_exempt.exempt_refused', ! $mixed->normalize( $statement( array( 'Course' ) ) ), 'A request for the exempt product alone is refused.' );

			$adapter->set_meta( $ref, 'withdrawn', $mixed->totals( $whole ) );
			$tests[] = $this->assert( 'mixed_exempt.nothing_left', ! $services->applicability->decide( $adapter->get_order( $ref ) )->show, 'Once the covered product is withdrawn, the function is gone.' );

			// Two lines with the same name: the withdrawn unit is the one the right still covers, in any order.
			$lines = array_keys( $order->get_items() );
			foreach ( $order->get_items() as $line ) {
				$line->set_name( 'Lesson' );
				$line->set_quantity( 1 );
				$line->save();
			}
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_a' => array( 'products' => array( $course, $products['Mug']->get_id() ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$adapter->flush();
			$adapter->batch_meta( $ref, array( 'withdrawn' => array( 'Lesson' => 1 ), 'consent' => array( array( 'product_id' => $course, 'reason_id' => '59_a' ), array( 'product_id' => $products['Mug']->get_id(), 'reason_id' => '59_a' ) ) ) );
			$shown = array();
			foreach ( $lines as $line_id ) {
				\WebWakeUpWdb\WithdrawalButton\Domain\ServicePerformance::mark( 'woocommerce', $ref, true, $line_id );
				$adapter->flush();
				$shown[] = $services->applicability->decide( $adapter->get_order( $ref ) )->show;
				\WebWakeUpWdb\WithdrawalButton\Domain\ServicePerformance::mark( 'woocommerce', $ref, false, $line_id );
			}
			$adapter->flush();
			$shown[] = $services->applicability->decide( $adapter->get_order( $ref ) )->show;
			$tests[] = $this->assert( 'mixed_exempt.same_name', array( false, false, true ) === $shown, 'One of two equal names withdrawn, the other performed: nothing left, whichever comes first (got ' . wp_json_encode( $shown ) . ').' );

			// The explanation is about what is left: a withdrawn service was not agreed away.
			foreach ( $order->get_items() as $line ) {
				$line->set_name( $course === $line->get_product_id() ? 'Course' : 'Mug' );
				$line->save();
			}
			update_option( 'webwakeupwdb_exclusions', array( 'by_reason' => array( '59_a' => array( 'products' => array( $course ), 'categories' => array() ), '59_c' => array( 'products' => array( $products['Mug']->get_id() ), 'categories' => array() ) ) ) );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$adapter->flush();
			$adapter->batch_meta( $ref, array( 'withdrawn' => array( 'Course' => 1 ), 'consent' => '' ) );
			$adapter->flush();
			$note    = wp_strip_all_tags( \WebWakeUpWdb\WithdrawalButton\Frontend\ExemptionNoteRenderer::render( $adapter->get_order( $ref ) ) );
			$tests[] = $this->assert( 'mixed_exempt.note_of_the_rest', false !== strpos( $note, 'every remaining item' ) && false === stripos( $note, 'agreed' ), 'The note explains only the products left: ' . $note );
		} finally {
			update_option( 'webwakeupwdb_exclusions', $saved );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
			$order->delete( true );
			foreach ( $products as $product ) {
				$product->delete( true );
			}
		}
		return $tests;
	}

	/**
	 * Suite: an order paid in the same request it was loaded in is read again, so the
	 * confirmation email sent at that moment carries the withdrawal link.
	 *
	 * @return array
	 */
	private function suite_fresh_orders(): array {
		$tests    = array();
		$registry = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms;
		$adapter  = $registry->get( 'woocommerce' );
		if ( $adapter ) {
			$order = wc_create_order( array( 'status' => 'pending' ) );
			$ref   = (string) $order->get_id();
			$seen  = '';
			$spy   = static function () use ( $adapter, $ref, &$seen ) {
				$seen = $adapter->get_order( $ref )->status;
			};
			add_action( 'woocommerce_order_status_pending_to_processing', $spy, 1 );
			try {
				$adapter->get_order( $ref );
				$order->update_status( 'processing' );
				$tests[] = $this->assert( 'fresh.woocommerce', 'processing' === $seen, 'The emails of a status change see the new status (got ' . $seen . ').' );
			} finally {
				remove_action( 'woocommerce_order_status_pending_to_processing', $spy, 1 );
				$order->delete( true );
			}
		}
		$trio = $this->make_same_id_orders( 'fresh@example.com' );
		if ( null === $trio ) {
			$tests[] = $this->skip( 'fresh.edd_fluentcart', 'Needs WooCommerce, Easy Digital Downloads and FluentCart active together.' );
			return $tests;
		}
		try {
			$ref = (string) $trio['id'];
			$edd = $registry->get( 'edd' );
			edd_update_order( $trio['id'], array( 'status' => 'pending' ) );
			$registry->flush();
			$before = $edd->get_order( $ref )->status;
			edd_update_order_status( $trio['id'], 'complete' );
			$tests[] = $this->assert( 'fresh.edd', 'completed' !== $before && 'completed' === $edd->get_order( $ref )->status, 'Easy Digital Downloads: a completed payment is seen at once.' );

			$fc = $registry->get( 'fluentcart' );
			\FluentCart\App\Models\Order::query()->where( 'id', $trio['id'] )->update( array( 'status' => 'on-hold', 'payment_status' => 'pending' ) );
			$registry->flush();
			$before = $fc->get_order( $ref )->status;
			\FluentCart\App\Models\Order::query()->where( 'id', $trio['id'] )->update( array( 'status' => 'completed', 'payment_status' => 'paid' ) );
			// The real event also sends FluentCart's own emails, which need a complete order.
			$hooked = 0 === has_action( 'fluent_cart/order_paid_done', array( $registry, 'flush' ) );
			$registry->flush();
			// Handling switched off while the form is open: no new statement, but a submitted one can be confirmed.
			$native = static function () use ( &$off ) {
				return $off;
			};
			$always = static function () {
				return new \WebWakeUpWdb\WithdrawalButton\Domain\ApplicabilityDecision( true, true, 'mandatory', 'IT' );
			};
			$off    = true;
			$flow   = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->withdrawal;
			$asked  = \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest::from_input( array( 'order_ref' => $ref, 'name' => 'S T', 'email' => 'fresh@example.com' ) );
			add_filter( 'webwakeupwdb_fluentcart_native_active', $native, 99 );
			add_filter( 'webwakeupwdb_applicability_decision', $always, 99 );
			add_filter( 'pre_wp_mail', '__return_true', 99 );
			$refused = $flow->submit_statement( $fc, $fc->get_order( $ref ), $asked );
			$off     = false;
			$taken   = $flow->submit_statement( $fc, $fc->get_order( $ref ), $asked );
			$off     = true;
			$closed  = is_wp_error( $taken ) ? $taken : $flow->confirm( $fc, $fc->get_order( $ref ), $asked, $taken['request_uid'], $taken['confirm_token'] );
			remove_filter( 'webwakeupwdb_fluentcart_native_active', $native, 99 );
			remove_filter( 'webwakeupwdb_applicability_decision', $always, 99 );
			remove_filter( 'pre_wp_mail', '__return_true', 99 );
			$tests[] = $this->assert( 'fresh.fluentcart_handed_over', is_wp_error( $refused ) && ! is_wp_error( $closed ), 'FluentCart handling switched off refuses new statements and keeps the submitted ones: ' . ( is_wp_error( $closed ) ? $closed->get_error_message() : 'ok' ) );
			$tests[] = $this->assert( 'fresh.fluentcart', $hooked && 'completed' !== $before && 'completed' === $fc->get_order( $ref )->status, 'FluentCart: a completed payment is seen at once.' );
		} finally {
			$this->drop_same_id_orders( $trio );
		}
		return $tests;
	}

	/**
	 * A logged-in owner of the same ID on two platforms: the emailed link names one order.
	 *
	 * @return array
	 */
	private function owner_identity_tests(): array {
		$oa    = '\\WebWakeUpWdb\\WithdrawalButton\\Frontend\\OrderAccess';
		$email = 'same-owner-' . wp_generate_password( 6, false ) . '@example.com';
		$user  = (int) wp_create_user( $email, wp_generate_password(), $email );
		$was   = get_current_user_id();
		$trio  = $this->make_same_id_orders( $email, $user );
		$id    = (string) $trio['id'];
		$tests = array();
		try {
			wp_set_current_user( $user );
			$r       = $oa::resolve( $id, $oa::credentials( array() ) );
			$tests[] = $this->assert( 'identity.owner_ambiguous', 'ambiguous' === $r['state'], 'An owner of the same ID on two platforms is asked for the link.' );
			foreach ( array( 'woocommerce', 'edd' ) as $platform ) {
				$r       = $oa::resolve( $id, $oa::credentials( array( 'key' => $trio['keys'][ $platform ] ) ) );
				$tests[] = $this->assert( 'identity.owner_link_' . $platform, 'ok' === $r['state'] && $platform === $r['adapter']->key(), 'The emailed link of that owner opens its own order (' . $platform . ').' );
			}
		} finally {
			wp_set_current_user( $was );
			$this->drop_same_id_orders( $trio );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user );
		}
		return $tests;
	}

	/**
	 * Remove the orders made by make_same_id_orders().
	 *
	 * @param array $trio Return of make_same_id_orders().
	 * @return void
	 */
	private function drop_same_id_orders( array $trio ): void {
		$trio['wc']->delete( true );
		if ( function_exists( 'edd_delete_order' ) ) {
			edd_delete_order( $trio['id'] );
		}
		\FluentCart\App\Models\Order::query()->where( 'id', $trio['id'] )->delete();
		\FluentCart\App\Models\Customer::query()->where( 'id', $trio['fc_customer'] )->delete();
	}

	/**
	 * Clear the per-IP lookup rate limit so a test can call the routes repeatedly.
	 *
	 * @return void
	 */
	private function reset_rate_limit(): void {
		delete_transient( 'webwakeupwdb_rl_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
	}

	/**
	 * Call the lookup route.
	 *
	 * @param array $params Request params.
	 * @return \WP_REST_Response
	 */
	private function call_lookup( array $params ): \WP_REST_Response {
		$this->reset_rate_limit();
		$req = new \WP_REST_Request( 'POST', '/' . WEBWAKEUPWDB_REST_NAMESPACE . '/withdrawal/lookup' );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return rest_do_request( $req );
	}

	/**
	 * Suite: order identity and lookup (WWU-12, 25, 26).
	 *
	 * @return array
	 */
	private function suite_order_identity(): array {
		$tests = array();
		$ns    = '\\WebWakeUpWdb\\WithdrawalButton\\';
		$oa    = $ns . 'Frontend\\OrderAccess';
		$ga    = $ns . 'Frontend\\GuestAccess';
		$email = 'same-id@example.com';
		$trio  = $this->make_same_id_orders( $email );
		if ( null === $trio ) {
			return array( $this->skip( 'order_identity', 'Needs WooCommerce, Easy Digital Downloads and FluentCart active together.' ) );
		}
		$id    = (string) $trio['id'];
		$tests = $this->owner_identity_tests();
		try {
			// WWU-12: the same ID exists on three platforms.
			foreach ( array( 'woocommerce', 'edd', 'fluentcart' ) as $platform ) {
				$r = $oa::resolve( $id, $oa::credentials( array( 'key' => $trio['keys'][ $platform ] ) ) );
				$tests[] = $this->assert( 'identity.key_picks_' . $platform, 'ok' === $r['state'] && $platform === $r['adapter']->key(), 'A link without a platform resolves to the platform whose key matches (' . $platform . ').' );
				$r = $oa::resolve( $id, $oa::credentials( array( 'key' => $trio['keys'][ $platform ], 'platform' => $platform ) ) );
				$tests[] = $this->assert( 'identity.platform_param_' . $platform, 'ok' === $r['state'] && $platform === $r['adapter']->key(), 'The platform parameter selects the same order (' . $platform . ').' );
			}
			$r = $oa::resolve( $id, $oa::credentials( array( 'key' => array( 'x' ), 'platform' => array( 'x' ) ) ) );
			$tests[] = $this->assert( 'identity.array_input_denied', 'none' === $r['state'], 'Array input is ignored, without a PHP notice.' );
			$r = $oa::resolve( $id, $oa::credentials( array( 'key' => $trio['keys']['edd'], 'platform' => 'woocommerce' ) ) );
			$tests[] = $this->assert( 'identity.wrong_platform_denied', 'none' === $r['state'], 'A key of one platform never opens the order of another.' );
			$r = $oa::resolve( $id, $oa::credentials( array() ) );
			$tests[] = $this->assert( 'identity.no_proof_denied', 'none' === $r['state'], 'The same ID with no proof of access resolves to nothing.' );

			$tok = $ga::mint( $id, $email, 'edd' );
			$r   = $oa::resolve( $id, $oa::credentials( array( 'access_token' => $tok ) ) );
			$tests[] = $this->assert( 'identity.token_bound_to_platform', 'ok' === $r['state'] && 'edd' === $r['adapter']->key(), 'A token minted for EDD opens only the EDD order, even without a platform.' );

			$matches = $oa::lookup( $id, $email );
			$tests[] = $this->assert( 'identity.lookup_ambiguous', count( $matches ) >= 2, 'The same number and email on several platforms yields several matches, never a guess (got ' . count( $matches ) . ').' );
			$resp = $this->call_lookup( array( 'order_ref' => $id, 'email' => $email ) );
			$tests[] = $this->assert( 'identity.rest_ambiguous', 409 === $resp->get_status() && false !== strpos( wp_json_encode( $resp->get_data() ), 'ambiguous' ), 'The lookup route asks for the platform-specific link (HTTP 409, got ' . $resp->get_status() . ').' );
			$resp = $this->call_lookup( array( 'order_ref' => $id, 'email' => $email, 'platform' => 'fluentcart' ) );
			$data = $resp->get_data();
			$data = isset( $data['data'] ) ? $data['data'] : $data;
			$tests[] = $this->assert( 'identity.rest_lookup_platform', 200 === $resp->get_status() && 'fluentcart' === ( $data['platform'] ?? '' ) && ! empty( $data['access_token'] ), 'With the platform the lookup returns that platform and a token.' );

			// WWU-25: the number the platform prints, among the orders of the typed email.
			add_filter( 'woocommerce_order_number', $num = static function ( $n, $order ) {
				return 'S-' . ( 1000 + (int) $order->get_id() );
			}, 10, 2 );
			$printed = 'S-' . ( 1000 + (int) $id );
			$m       = $oa::lookup( $printed, $email );
			$tests[] = $this->assert( 'number.sequential_plugin_number', 1 === count( $m ) && 'woocommerce' === $m[0][0]->key(), 'A number printed by a sequential-number plugin finds the order (got ' . count( $m ) . ').' );
			$m       = $oa::lookup( '#' . strtolower( $printed ), $email );
			$tests[] = $this->assert( 'number.hash_and_case_ignored', 1 === count( $m ), 'A leading # and letter case do not matter.' );
			$tests[] = $this->assert( 'number.other_email_denied', array() === $oa::lookup( $printed, 'someone-else@example.com' ), 'The number of another customer\'s order never matches.' );
			$fc_no   = (string) \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'fluentcart' )->get_order( $id )->number;
			$m       = $oa::lookup( $fc_no, $email );
			$tests[] = $this->assert( 'number.fluentcart_invoice_number', 1 === count( $m ) && 'fluentcart' === $m[0][0]->key(), 'A FluentCart invoice number finds the FluentCart order.' );
			$a = $this->call_lookup( array( 'order_ref' => $printed, 'email' => 'someone-else@example.com' ) );
			$b = $this->call_lookup( array( 'order_ref' => 'no-such-number', 'email' => $email ) );
			$tests[] = $this->assert( 'number.same_generic_error', 403 === $a->get_status() && 403 === $b->get_status() && wp_json_encode( $a->get_data() ) === wp_json_encode( $b->get_data() ), 'A wrong email and an unknown number give the same error.' );
			$ok = $this->call_lookup( array( 'order_ref' => $printed, 'email' => $email ) );
			$d  = $ok->get_data();
			$d  = isset( $d['data'] ) ? $d['data'] : $d;
			$tests[] = $this->assert( 'number.rest_returns_internal_ref', 200 === $ok->get_status() && $id === (string) ( $d['order_ref'] ?? '' ) && 'woocommerce' === ( $d['platform'] ?? '' ), 'The lookup answers with the internal reference and platform behind the printed number.' );
			$this->reset_rate_limit();
			$last = 0;
			for ( $i = 0; $i < 11; $i++ ) {
				$req = new \WP_REST_Request( 'POST', '/' . WEBWAKEUPWDB_REST_NAMESPACE . '/withdrawal/lookup' );
				$req->set_param( 'order_ref', 'x' . $i );
				$req->set_param( 'email', $email );
				$last = rest_do_request( $req )->get_status();
			}
			$tests[] = $this->assert( 'number.rate_limited', 429 === $last, 'The same rate limit applies to number lookups (got ' . $last . ').' );
			$this->reset_rate_limit();
			remove_filter( 'woocommerce_order_number', $num, 10 );

			add_filter( 'webwakeupwdb_lookup_order_refs', $none = static function () {
				return array();
			}, 10, 4 );
			$tests[] = $this->assert( 'number.id_fallback', 3 === count( $oa::lookup( $id, $email ) ), 'With no number match the internal ID still works.' );
			remove_filter( 'webwakeupwdb_lookup_order_refs', $none, 10 );
			add_filter( 'webwakeupwdb_lookup_order_refs', $flt = static function ( $refs, $e, $typed, $platform ) use ( $id ) {
				return 'woocommerce' === $platform ? array( $id ) : array();
			}, 10, 4 );
			add_filter( 'woocommerce_order_number', $num2 = static function () {
				return 'PLUGIN-ONLY';
			} );
			$tests[] = $this->assert( 'number.integration_filter', 1 === count( $oa::lookup( 'PLUGIN-ONLY', $email ) ), 'The webwakeupwdb_lookup_order_refs filter lets an integration supply the candidates.' );
			remove_filter( 'woocommerce_order_number', $num2 );
			remove_filter( 'webwakeupwdb_lookup_order_refs', $flt, 10 );
		} finally {
			$this->drop_same_id_orders( $trio );
			$this->reset_rate_limit();
		}
		return $tests;
	}

	/**
	 * Suite: the confirmation address may differ from the order's; a statement already
	 * submitted survives an expired access token (WWU-26).
	 *
	 * @return array
	 */
	private function suite_confirmation_address(): array {
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return array( $this->skip( 'confirmation_address', 'Needs WooCommerce.' ) );
		}
		$tests   = array();
		$route   = new \WebWakeUpWdb\WithdrawalButton\REST\Routes\WithdrawalRoute();
		$ga      = '\\WebWakeUpWdb\\WithdrawalButton\\Frontend\\GuestAccess';
		$product = new \WC_Product_Simple();
		$product->set_name( 'Address test book' );
		$product->set_regular_price( '10' );
		$product->save();
		$make    = static function () use ( $product ) {
			$order = wc_create_order();
			$order->set_billing_country( 'IT' );
			$order->set_billing_email( 'owner@example.com' );
			$order->add_product( $product, 1 );
			$order->calculate_totals( false );
			$order->set_status( 'processing' );
			$order->save();
			return $order;
		};
		$call    = function ( string $method, array $params ) use ( $route ) {
			$this->reset_rate_limit();
			$req = new \WP_REST_Request( 'POST' );
			foreach ( $params as $k => $v ) {
				$req->set_param( $k, $v );
			}
			return $route->$method( $req );
		};
		$orders  = array();
		try {
			// A guest token minted at lookup (bound to the order's email) with another confirmation address.
			$o1 = $make();
			$orders[] = $o1;
			$ref = (string) $o1->get_id();
			$tok = $ga::mint( $ref, 'owner@example.com', 'woocommerce' );
			$st  = $call( 'statement', array( 'order_ref' => $ref, 'platform' => 'woocommerce', 'access_token' => $tok, 'name' => 'Pat', 'email' => 'other-address@example.com' ) );
			$tests[] = $this->assert( 'address.statement_with_other_email', ! is_wp_error( $st ) && 200 === $st->get_status(), 'A statement with a confirmation address different from the order\'s is accepted with the lookup token.' . ( is_wp_error( $st ) ? ' ' . $st->get_error_code() : '' ) );
			$uid = $st->get_data()['data']['request_uid'] ?? '';
			$ct  = $st->get_data()['data']['confirm_token'] ?? '';

			// Step two with an access token that has expired (a token of another time bucket) and no key.
			$expired = hash_hmac( 'sha256', 'stale', 'x' );
			$fin = $call( 'confirm', array( 'order_ref' => $ref, 'platform' => 'woocommerce', 'access_token' => $expired, 'request_uid' => $uid, 'confirm_token' => $ct, 'email' => 'other-address@example.com' ) );
			$data = is_wp_error( $fin ) ? array() : $fin->get_data()['data'];
			$tests[] = $this->assert( 'address.confirm_survives_expired_token', ! is_wp_error( $fin ) && ! empty( $data['request_uid'] ) && $uid === $data['request_uid'], 'The single-use confirmation token is enough for step two when the access token has expired.' . ( is_wp_error( $fin ) ? ' ' . $fin->get_error_code() : '' ) );
			$row = ( new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository() )->find( $uid, 'confirmed' );
			$tests[] = $this->assert( 'address.destination_recorded', $row && 'other-address@example.com' === $row['customer_email'], 'The confirmation goes to the address the customer typed.' );
			$tests[] = $this->assert( 'address.order_email_unchanged', 'owner@example.com' === $o1->get_billing_email(), 'The order\'s own email is not changed by the confirmation address.' );

			// A wrong confirmation token, or one of another order, never confirms.
			$o2 = $make();
			$orders[] = $o2;
			$ref2 = (string) $o2->get_id();
			$st2  = $call( 'statement', array( 'order_ref' => $ref2, 'access_token' => $ga::mint( $ref2, 'owner@example.com', 'woocommerce' ), 'name' => 'Pat', 'email' => 'owner@example.com' ) );
			$uid2 = $st2->get_data()['data']['request_uid'];
			$ct2  = $st2->get_data()['data']['confirm_token'];
			$bad  = $call( 'confirm', array( 'order_ref' => $ref2, 'request_uid' => $uid2, 'confirm_token' => 'not-the-token', 'email' => 'owner@example.com' ) );
			$tests[] = $this->assert( 'address.wrong_confirm_token_denied', is_wp_error( $bad ), 'A wrong confirmation token with no other proof is refused.' );
			$cross = $call( 'confirm', array( 'order_ref' => $ref, 'request_uid' => $uid2, 'confirm_token' => $ct2, 'email' => 'owner@example.com' ) );
			$tests[] = $this->assert( 'address.token_not_transferable', is_wp_error( $cross ), 'The token of one request does not confirm another order.' );
			$none = $call( 'statement', array( 'order_ref' => $ref2, 'name' => 'Pat', 'email' => 'owner@example.com' ) );
			$tests[] = $this->assert( 'address.statement_needs_proof', is_wp_error( $none ), 'Without proof of access a statement is still refused.' );
			$wrong_mail = $call( 'statement', array( 'order_ref' => $ref2, 'access_token' => $ga::mint( $ref2, 'other-address@example.com', 'woocommerce' ), 'name' => 'Pat', 'email' => 'owner@example.com' ) );
			$tests[] = $this->assert( 'address.token_bound_to_order_email', is_wp_error( $wrong_mail ), 'A token minted for a different order email is refused.' );
		} finally {
			foreach ( $orders as $o ) {
				$o->delete( true );
			}
			$product->delete( true );
			$this->reset_rate_limit();
		}
		return $tests;
	}

	/**
	 * Suite: the order chooser reads past the first batch, includes Easy Digital Downloads and
	 * says when it stops (WWU-28).
	 *
	 * @return array
	 */
	private function suite_chooser(): array {
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return array( $this->skip( 'chooser', 'Needs WooCommerce.' ) );
		}
		$tests   = array();
		$eo      = '\\WebWakeUpWdb\\WithdrawalButton\\Frontend\\EligibleOrders';
		$user_id = wp_insert_user( array( 'user_login' => 'chooser' . wp_rand( 1000, 99999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'chooser' . wp_rand( 1000, 99999 ) . '@example.com' ) );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Chooser item' );
		$product->set_regular_price( '5' );
		$product->save();
		$orders = array();
		$make   = static function ( string $status, int $age_days ) use ( $user_id, $product, &$orders ) {
			$o = wc_create_order( array( 'customer_id' => $user_id ) );
			$o->set_billing_country( 'IT' );
			$o->set_billing_email( 'chooser@example.com' );
			$o->add_product( $product, 1 );
			$o->calculate_totals( false );
			$o->set_date_created( time() - ( $age_days * DAY_IN_SECONDS ) );
			$o->set_status( $status );
			$o->save();
			$orders[] = $o;
			return $o;
		};
		$edd_id      = 0;
		$saved_main  = get_option( 'webwakeupwdb_settings' );
		$main        = (array) $saved_main;
		$main['enabled'] = true;
		update_option( 'webwakeupwdb_settings', $main );
		\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
		try {
			// 25 newer orders that offer nothing to do (cancelled), then 3 older eligible ones: the old list of 20 showed none.
			for ( $i = 0; $i < 25; $i++ ) {
				$make( 'cancelled', 1 + $i );
			}
			$old = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$old[] = $make( 'processing', 40 + $i );
			}
			$html = $eo::render_for_user( $user_id );
			$all  = true;
			foreach ( $old as $o ) {
				$all = $all && false !== strpos( $html, 'webwakeupwdb_order=' . $o->get_id() );
			}
			$tests[] = $this->assert( 'chooser.reads_past_first_batch', $all, 'Eligible orders behind 25 ineligible newer ones are listed.' );
			$tests[] = $this->assert( 'chooser.not_truncated_when_orders_end', false === strpos( $html, 'Only your most recent orders are listed' ), 'No notice when every order was read.' );

			// 30 eligible orders: the page is full and the customer is told.
			for ( $i = 0; $i < 30; $i++ ) {
				$make( 'processing', 100 + $i );
			}
			$html = $eo::render_for_user( $user_id );
			$tests[] = $this->assert( 'chooser.page_limit_and_notice', 20 === preg_match_all( '/webwakeupwdb_order=\d+/', $html ) && false !== strpos( $html, 'Only your most recent orders are listed' ), 'A full page is capped at 20 rows and the customer is told older orders are not listed (rows: ' . preg_match_all( '/webwakeupwdb_order=\d+/', $html ) . ').' );

			// Easy Digital Downloads orders of the user are listed too.
			if ( function_exists( 'edd_add_order' ) && \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'edd' ) ) {
				foreach ( $orders as $o ) {
					$o->delete( true );
				}
				$orders = array();
				$edd_id = (int) edd_add_order( array( 'status' => 'complete', 'email' => 'chooser@example.com', 'type' => 'sale', 'currency' => 'EUR', 'total' => 10, 'payment_key' => 'chooser-edd', 'user_id' => $user_id, 'date_created' => current_time( 'mysql', true ) ) );
				edd_add_order_address( array( 'order_id' => $edd_id, 'type' => 'billing', 'country' => 'IT' ) );
				$html = $eo::render_for_user( $user_id );
				$tests[] = $this->assert( 'chooser.includes_edd', $edd_id > 0 && false !== strpos( $html, 'webwakeupwdb_order=' . $edd_id ) && false !== strpos( $html, 'webwakeupwdb_platform=edd' ), 'An Easy Digital Downloads order of the user is listed with its platform.' );
			} else {
				$tests[] = $this->skip( 'chooser.includes_edd', 'Easy Digital Downloads is not active.' );
			}
		} finally {
			foreach ( $orders as $o ) {
				$o->delete( true );
			}
			if ( $edd_id && function_exists( 'edd_delete_order' ) ) {
				edd_delete_order( $edd_id );
			}
			$product->delete( true );
			wp_delete_user( $user_id );
			false === $saved_main ? delete_option( 'webwakeupwdb_settings' ) : update_option( 'webwakeupwdb_settings', $saved_main );
			\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
		}
		return $tests;
	}

	/**
	 * Suite: log verification reads in batches, never calls a database error "intact", and the
	 * listing index arrives through the schema version on a table that already has rows (WWU-33).
	 *
	 * @return array
	 */
	private function suite_log_verification(): array {
		global $wpdb;
		$tests = array();
		$repo  = new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository();
		$table = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$base  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$uids  = array();
		for ( $i = 0; $i < 520; $i++ ) {
			$uids[] = $uid = wp_generate_uuid4();
			$repo->append( array( 'request_uid' => $uid, 'platform' => 'woocommerce', 'order_ref' => (string) ( 9000 + $i ), 'customer_email' => 'v@example.com', 'event' => 0 === $i % 2 ? 'confirmed' : 'statement_submitted', 'payload' => array( 'n' => $i ), 'ip_address' => '203.0.113.7' ) );
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tests[] = $this->assert( 'log.rows_written', $total === $base + 520, 'Wrote 520 rows, more than one verification batch (total ' . $total . ').' );
		$tests[] = $this->assert( 'log.intact_across_batches', 0 === $repo->verify_chain(), 'A chain longer than one batch verifies as intact.' );

		// A change in the second batch is found, with its row id.
		$victim = (int) $wpdb->get_var( "SELECT id FROM {$table} ORDER BY id ASC LIMIT 1 OFFSET " . ( $total - 5 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orig   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT payload_json FROM {$table} WHERE id = %d", $victim ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->update( $table, array( 'payload_json' => '{"n":"tampered"}' ), array( 'id' => $victim ) );
		$tests[] = $this->assert( 'log.tamper_found_in_later_batch', $victim === $repo->verify_chain(), 'A tampered row past the first batch is reported by id.' );
		$wpdb->update( $table, array( 'payload_json' => $orig ), array( 'id' => $victim ) );
		$tests[] = $this->assert( 'log.limit_respected', 0 === $repo->verify_chain( 10 ), 'verify_chain( limit ) still works.' );

		// Memory stays bounded: peak growth while verifying is far below loading every row at once.
		$before = memory_get_usage();
		$repo->verify_chain();
		$tests[] = $this->assert( 'log.memory_bounded', ( memory_get_peak_usage() - $before ) < 64 * MB_IN_BYTES, 'Verification does not load the whole log into memory.' );

		// A database error is "could not verify", never "intact", and is not cached.
		delete_transient( 'webwakeupwdb_chain_status' );
		$gone = $table . '_gone';
		$wpdb->suppress_errors( true );
		$wpdb->query( "RENAME TABLE {$table} TO {$gone}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$res    = $repo->verify_chain();
		$cached = $repo->chain_status_cached();
		$had    = get_transient( 'webwakeupwdb_chain_status' );
		$wpdb->query( "RENAME TABLE {$gone} TO {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( false );
		$tests[] = $this->assert( 'log.db_error_not_intact', \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository::COULD_NOT_VERIFY === $res && 0 !== $res, 'An unreadable log is reported as could-not-verify (got ' . $res . ').' );
		$tests[] = $this->assert( 'log.db_error_not_cached', \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository::COULD_NOT_VERIFY === $cached && false === $had, 'The dashboard status does not cache an error.' );
		$tests[] = $this->assert( 'log.recovers_after_error', 0 === $repo->chain_status_cached(), 'Once the table is readable again the status is intact.' );
		delete_transient( 'webwakeupwdb_chain_status' );

		// Index through the schema version, on a table that already has rows.
		$migr = '\\WebWakeUpWdb\\WithdrawalButton\\Core\\Migrator';
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_event" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has = static function () use ( $wpdb, $table ) {
			return (bool) $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Key_name = 'idx_event'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$tests[] = $this->assert( 'log.index_absent_before', ! $has(), 'Simulated pre-upgrade table has no idx_event.' );
		$saved = get_option( $migr::OPTION_DB_VERSION );
		update_option( $migr::OPTION_DB_VERSION, '5' );
		$migr::maybe_upgrade();
		$tests[] = $this->assert( 'log.index_added_by_upgrade', $has() && (string) WEBWAKEUPWDB_SCHEMA_VERSION === (string) get_option( $migr::OPTION_DB_VERSION ), 'The upgrade from schema 5 adds idx_event and records the current schema version.' );
		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tests[] = $this->assert( 'log.rows_kept_by_upgrade', $after === $total && 0 === $repo->verify_chain(), 'Existing rows are untouched and the chain still verifies after the upgrade.' );
		$plan = $wpdb->get_row( "EXPLAIN SELECT * FROM {$table} WHERE event = 'confirmed' ORDER BY id DESC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tests[] = $this->assert( 'log.listing_uses_index', 'idx_event' === ( $plan['key'] ?? '' ), 'The Requests listing query uses idx_event (key: ' . ( $plan['key'] ?? 'none' ) . ').' );
		false === $saved ? delete_option( $migr::OPTION_DB_VERSION ) : update_option( $migr::OPTION_DB_VERSION, $saved );

		// The rows written here are evidence in a disposable site; they are removed again.
		$wpdb->query( "DELETE FROM {$table} WHERE request_uid IN ('" . implode( "','", array_map( 'esc_sql', $uids ) ) . "')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $tests;
	}

	/**
	 * Suite: FluentCart subscription cancellation follows FluentCart's documented result (WWU-11).
	 *
	 * @return array
	 */
	private function suite_fluentcart_cancel(): array {
		if ( ! class_exists( '\\FluentCart\\App\\Models\\Subscription' ) ) {
			return array( $this->skip( 'fluentcart_cancel', 'Needs FluentCart.' ) );
		}
		$tests   = array();
		// A fresh adapter: the shared one keeps a per-request order cache that earlier suites have filled.
		$adapter = new \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter();
		$cust    = \FluentCart\App\Models\Customer::query()->create( array( 'email' => 'cancel@example.com', 'first_name' => 'C', 'last_name' => 'X' ) );
		$ids     = array();
		$make    = function ( array $sub ) use ( $cust, &$ids ) {
			$order = new \FluentCart\App\Models\Order();
			$order->forceFill( array( 'customer_id' => $cust->id, 'status' => 'completed', 'payment_status' => 'paid', 'total_amount' => 1000, 'subtotal' => 1000, 'currency' => 'EUR', 'type' => 'subscription', 'payment_method' => 'offline_payment', 'uuid' => wp_generate_uuid4(), 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
			$order->save();
			$row = new \FluentCart\App\Models\Subscription();
			$row->forceFill( array_merge( array( 'uuid' => wp_generate_uuid4(), 'customer_id' => $cust->id, 'parent_order_id' => $order->id, 'product_id' => 1, 'variation_id' => 1, 'item_name' => 'Plan', 'currency' => 'EUR', 'quantity' => 1, 'billing_interval' => 'month', 'recurring_amount' => 1000, 'recurring_total' => 1000, 'status' => 'active', 'collection_method' => 'manual', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ), $sub ) );
			$row->save();
			// The contract is for the product the order sold: without that line its period cannot be judged.
			$item = new \FluentCart\App\Models\OrderItem();
			$item->forceFill( array( 'order_id' => $order->id, 'post_id' => 1, 'object_id' => 1, 'title' => 'Plan', 'post_title' => 'Plan', 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000, 'line_total' => 1000, 'payment_type' => 'subscription', 'fulfillment_type' => 'digital' ) );
			$item->save();
			$ids[] = array( $order->id, $row->id );
			return array( (string) $order->id, (int) $row->id );
		};
		try {
			// Store-billed subscription: cancelled through FluentCart itself, status "canceled".
			list( $ref, $sid ) = $make( array() );
			$ok = $adapter->cancel_subscription( $ref );
			$st = (string) \FluentCart\App\Models\Subscription::query()->find( $sid )->status;
			$tests[] = $this->assert( 'fc_cancel.store_billed', true === $ok && 'canceled' === $st, 'A store-billed subscription is cancelled and FluentCart\'s own status is "canceled" (got ' . var_export( $ok, true ) . ', ' . $st . ').' );

			// Already cancelled: nothing left to cancel, reported as cancelled.
			$tests[] = $this->assert( 'fc_cancel.already_cancelled', true === $adapter->cancel_subscription( $ref ), 'An already cancelled subscription is reported as cancelled.' );

			// Gateway that cannot cancel the remote subscription: never a success.
			list( $ref2, $sid2 ) = $make( array( 'collection_method' => 'automatic', 'vendor_subscription_id' => 'sub_remote_1', 'current_payment_method' => 'offline_payment' ) );
			$ok2 = $adapter->cancel_subscription( $ref2 );
			$tests[] = $this->assert( 'fc_cancel.remote_not_cancelled_is_failure', false === $ok2, 'When the gateway cannot cancel the remote subscription the result is false, not a local-only success (got ' . var_export( $ok2, true ) . ').' );

			// Same behaviour through cancel_for_withdrawal().
			list( $ref3, $sid3 ) = $make( array() );
			$order = $adapter->get_order( $ref3 );
			$req   = \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest::from_input( array( 'name' => 'C', 'email' => 'cancel@example.com', 'order_ref' => $ref3 ) );
			$res   = $order ? $adapter->cancel_for_withdrawal( $order, $req, true ) : array();
			$tests[] = $this->assert( 'fc_cancel.for_withdrawal_cancelled', in_array( 'cancelled', $res, true ), 'cancel_for_withdrawal() reports a real cancellation (got ' . wp_json_encode( $res ) . ').' );
			list( $ref4, $sid4 ) = $make( array( 'collection_method' => 'automatic', 'vendor_subscription_id' => 'sub_remote_2', 'current_payment_method' => 'offline_payment' ) );
			$order = $adapter->get_order( $ref4 );
			$res   = $order ? $adapter->cancel_for_withdrawal( $order, $req, true ) : array();
			$tests[] = $this->assert( 'fc_cancel.for_withdrawal_failed', in_array( 'failed', $res, true ) && ! in_array( 'cancelled', $res, true ), 'cancel_for_withdrawal() agrees with cancel_subscription() when the gateway cannot cancel (got ' . wp_json_encode( $res ) . ').' );
			$res = $order ? $adapter->cancel_for_withdrawal( $order, $req, false ) : array();
			$tests[] = $this->assert( 'fc_cancel.late_is_manual', ! in_array( 'cancelled', $res, true ), 'A late withdrawal is left to the merchant, not cancelled.' );
			$tests[] = $this->assert( 'fc_cancel.unknown_order', false === $adapter->cancel_subscription( '99999999' ), 'An order with no subscription returns false.' );
		} finally {
			foreach ( $ids as $pair ) {
				\FluentCart\App\Models\OrderItem::query()->where( 'order_id', $pair[0] )->delete();
				\FluentCart\App\Models\Subscription::query()->where( 'id', $pair[1] )->delete();
				\FluentCart\App\Models\Order::query()->where( 'id', $pair[0] )->delete();
			}
			\FluentCart\App\Models\Customer::query()->where( 'id', $cust->id )->delete();
		}
		return $tests;
	}

	/**
	 * Insert a log row at the head of the chain under a chosen chain version and creation date.
	 *
	 * @param array $args uid, platform, ref, event, payload, created, version, email, ip.
	 * @return int Row id.
	 */
	private function raw_log_row( array $args ): int {
		global $wpdb;
		$table = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$prev  = (string) $wpdb->get_var( "SELECT row_hash FROM {$table} ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$prev  = '' === $prev ? \WebWakeUpWdb\WithdrawalButton\Storage\LogChain::genesis() : $prev;
		$ver   = (int) ( $args['version'] ?? 2 );
		$ev    = array(
			'request_uid' => $args['uid'],
			'platform'    => $args['platform'] ?? 'woocommerce',
			'order_ref'   => $args['ref'] ?? '1',
			'event'       => $args['event'],
			'payload'     => $args['payload'] ?? array(),
			'ip_address'  => '203.0.113.0',
			'created_at'  => $args['created'],
		);
		$wpdb->insert(
			$table,
			array(
				'request_uid'    => $ev['request_uid'],
				'platform'       => $ev['platform'],
				'order_ref'      => $ev['order_ref'],
				'customer_email' => $args['email'] ?? '',
				'event'          => $ev['event'],
				'payload_json'   => (string) wp_json_encode( $ev['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'ip_address'     => $ev['ip_address'],
				'ip_full'        => $args['ip'] ?? '',
				'prev_hash'      => $prev,
				'row_hash'       => \WebWakeUpWdb\WithdrawalButton\Storage\LogChain::compute( $prev, $ev, $ver ),
				'chain_version'  => $ver,
				'created_at'     => $ev['created_at'],
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Suite: expired personal data is erased through a chained event and the log stays verifiable (WWU-31).
	 *
	 * @return array
	 */
	private function suite_log_erasure(): array {
		global $wpdb;
		$tests = array();
		$repo  = new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository();
		$job   = new \WebWakeUpWdb\WithdrawalButton\Storage\LogErasure();
		$table = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$base  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tests[] = $this->assert( 'erase.chain_intact_before', 0 === $repo->verify_chain(), 'The chain is intact before the test writes anything.' );

		$cutoff = time() - ( 10 * YEAR_IN_SECONDS );
		$old    = gmdate( 'Y-m-d H:i:s', time() - ( 11 * YEAR_IN_SECONDS ) );
		$secret = array( 'name' => 'Greta Erasable', 'email' => 'greta.erasable@example.com', 'reason' => 'private reason text' );
		$stmt   = array_merge( $secret, array( 'order_ref' => '4242', 'products' => array( 'Book' ), 'product_quantities' => array( 'Book' => 1 ) ) );

		// A real WooCommerce order that holds the plugin's own copies of the statement.
		$order = wc_create_order();
		$order->set_billing_email( 'greta.erasable@example.com' );
		$order->save();
		$oref  = (string) $order->get_id();
		$adapter = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'woocommerce' );
		$uid_a = wp_generate_uuid4();
		$uid_b = wp_generate_uuid4();
		$adapter->set_meta( $oref, 'recovery_' . $uid_a, array( 'statement' => $stmt ) );
		$adapter->set_meta( $oref, 'pending', array( 'request_uid' => $uid_b, 'statement' => $stmt, 'token_hash' => 'x', 'expires' => 1 ) );
		$adapter->set_meta( $oref, 'requested_at', '2014-01-01T00:00:00Z' );

		// Old rows under chain v1 and v2, some already purged by 1.4.2 (email and IP empty, statement kept).
		$rows = array();
		$rows['v1_sub']  = $this->raw_log_row( array( 'uid' => $uid_b, 'ref' => $oref, 'event' => 'statement_submitted', 'payload' => array( 'statement' => $stmt, 'user_agent' => 'UA' ), 'created' => $old, 'version' => 1, 'email' => $secret['email'], 'ip' => '203.0.113.9' ) );
		$rows['v1_conf'] = $this->raw_log_row( array( 'uid' => $uid_a, 'ref' => $oref, 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt, 'within_window' => true, 'order_number' => 'N-1' ), 'created' => $old, 'version' => 1, 'email' => $secret['email'], 'ip' => '203.0.113.9' ) );
		$rows['v1_fail'] = $this->raw_log_row( array( 'uid' => $uid_a, 'ref' => $oref, 'event' => 'receipt_failed', 'payload' => array( 'reason' => 'rejected ' . $secret['email'] ), 'created' => $old, 'version' => 1, 'email' => $secret['email'] ) );
		$rows['v2_conf'] = $this->raw_log_row( array( 'uid' => wp_generate_uuid4(), 'ref' => $oref, 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt ), 'created' => $old, 'version' => 2, 'email' => '', 'ip' => '' ) );
		$rows['consent'] = $this->raw_log_row( array( 'uid' => 'consent-4244', 'ref' => '4244', 'event' => 'exemption_consent', 'payload' => array( 'entries' => array( array( 'text_hash' => 'abc' ) ) ), 'created' => $old, 'version' => 2, 'email' => $secret['email'] ) );
		$rows['recent']  = $repo->append( array( 'request_uid' => wp_generate_uuid4(), 'platform' => 'woocommerce', 'order_ref' => '4245', 'customer_email' => 'recent@example.com', 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt ), 'ip_address' => '203.0.113.9' ) );
		$rows['v2_last'] = $this->raw_log_row( array( 'uid' => wp_generate_uuid4(), 'ref' => $oref, 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt ), 'created' => $old, 'version' => 2, 'email' => $secret['email'], 'ip' => '203.0.113.9' ) );
		$expired = array( 'v1_sub', 'v1_conf', 'v1_fail', 'v2_conf', 'v2_last' );
		$tests[] = $this->assert( 'erase.rows_written', 0 === $repo->verify_chain(), 'Rows written under chain versions 1 and 2 and the current one verify in full before the job.' );

		// Upgrade from schema 5 and from 6 on a table that already has rows (none erased yet).
		$migr  = '\\WebWakeUpWdb\\WithdrawalButton\\Core\\Migrator';
		$saved = get_option( $migr::OPTION_DB_VERSION );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cols  = static function () use ( $wpdb, $table ) {
			return (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		foreach ( array( 5, 6 ) as $from ) {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_erase" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN erased_at, DROP COLUMN erased_by" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 5 === $from ) {
				$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_event" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			update_option( $migr::OPTION_DB_VERSION, (string) $from );
			$migr::maybe_upgrade();
			$idx = (array) $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$tests[] = $this->assert( 'erase.upgrade_from_' . $from, in_array( 'erased_by', $cols(), true ) && in_array( 'erased_at', $cols(), true ) && in_array( 'idx_erase', $idx, true ) && in_array( 'idx_event', $idx, true ) && (string) WEBWAKEUPWDB_SCHEMA_VERSION === (string) get_option( $migr::OPTION_DB_VERSION ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) === $count, 'Upgrade from schema ' . $from . ' adds the erasure columns and indexes and keeps all ' . $count . ' rows.' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$tests[] = $this->assert( 'erase.after_upgrade_from_' . $from, 0 === $repo->verify_chain(), 'The rows written before the upgrade still verify in full after it.' );
		}
		false === $saved ? delete_option( $migr::OPTION_DB_VERSION ) : update_option( $migr::OPTION_DB_VERSION, $saved );

		// Several batches (2 + 2 + 1), the chain verifies after each.
		$counts = array();
		$ok     = true;
		for ( $i = 0; $i < 4; $i++ ) {
			$counts[] = $job->run( $cutoff, 2 );
			$ok       = $ok && 0 === $repo->verify_chain();
		}
		$tests[] = $this->assert( 'erase.batches', array( 2, 2, 1, 0 ) === $counts, 'Erased in batches of 2, 2, 1, then nothing left (got ' . wp_json_encode( $counts ) . ').' );
		$tests[] = $this->assert( 'erase.chain_intact_each_batch', $ok && 0 === $repo->verify_chain(), 'The chain verifies as intact after every batch and at the end.' );

		$get = static function ( int $id ) use ( $wpdb, $table ) {
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$blank = true;
		foreach ( $expired as $key ) {
			$r     = $get( $rows[ $key ] );
			$blank = $blank && '' === $r['payload_json'] && '' === $r['customer_email'] && '' === $r['ip_full'] && (int) $r['erased_by'] > 0 && '' !== (string) $r['erased_at'];
		}
		$tests[] = $this->assert( 'erase.rows_blanked', $blank, 'Payload, email and full IP are blank and the row is marked erased, for v1, v2 and already-purged rows.' );
		$consent = $get( $rows['consent'] );
		$recent  = $get( $rows['recent'] );
		$tests[] = $this->assert( 'erase.consent_wording_kept', false !== strpos( $consent['payload_json'], 'abc' ) && 0 === (int) $consent['erased_by'], 'The consent wording hash stays: that row is not erased.' );
		$tests[] = $this->assert( 'erase.recent_untouched', false !== strpos( $recent['payload_json'], 'Greta' ) && 0 === (int) $recent['erased_by'] && 'recent@example.com' === $recent['customer_email'], 'A row inside the retention period is untouched.' );

		$events = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE event = %s AND id > %d", 'retention_erased', $base ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$leak   = false;
		foreach ( $events as $e ) {
			$leak = $leak || false !== stripos( $e['payload_json'] . $e['customer_email'], 'greta' ) || false !== stripos( $e['payload_json'], '@' ) || false !== stripos( $e['payload_json'], 'private' );
		}
		$tests[] = $this->assert( 'erase.event_has_no_personal_data', 3 === count( $events ) && ! $leak, 'Three chained erasure events (one per batch), none holding a name, email or reason.' );

		// The plugin's own copies on the shop's order.
		$tests[] = $this->assert( 'erase.order_copies_cleared', empty( $adapter->get_meta( $oref, 'recovery_' . $uid_a ) ) && empty( $adapter->get_meta( $oref, 'pending' ) ), 'The plugin\'s recovery copy and unconfirmed statement on the order are cleared.' );
		$tests[] = $this->assert( 'erase.order_itself_kept', '2014-01-01T00:00:00Z' === $adapter->get_meta( $oref, 'requested_at' ) && wc_get_order( (int) $oref ) instanceof \WC_Order, 'The order and the plugin\'s non-personal meta are left alone.' );

		// Public verification and readers cope with an erased row.
		$tests[] = $this->assert( 'erase.verify_row_ok', $repo->verify_row( $get( $rows['v1_conf'] ) ) && $repo->verify_row( $get( $rows['v2_last'] ) ), 'The per-row verification accepts an erased row named by its event.' );
		$route = new \WP_REST_Request( 'GET', '/' . WEBWAKEUPWDB_REST_NAMESPACE . '/verify/' . $uid_a );
		$route->set_param( 'uid', $uid_a );
		$route->set_param( 't', \WebWakeUpWdb\WithdrawalButton\DurableMedium\VerifiableLink::token( $uid_a ) );
		$route->set_param( 'format', 'json' );
		$this->reset_rate_limit();
		$res  = rest_do_request( $route );
		$data = $res->get_data();
		$data = $data['data'] ?? $data;
		$tests[] = $this->assert( 'erase.public_verification', 200 === $res->get_status() && ! empty( $data['record_intact'] ) && ! empty( $data['erased'] ) && null === $data['within_window'] && '' !== (string) $data['erased_at'], 'Public verification of an erased row says intact and erased, not tampered (status ' . $res->get_status() . ', ' . wp_json_encode( $data ) . ').' );
		$reader = new \WebWakeUpWdb\WithdrawalButton\Api\RequestReader();
		$detail = $reader->detail( $uid_a );
		$tests[] = $this->assert( 'erase.api_detail', is_array( $detail ) && '' === $detail['consumer_email'] && null === $detail['within_window'] && 'N-1' !== $detail['order_number'], 'The REST detail of an erased request has no email and no in-time claim.' );
		$list = $reader->list( array(), 1, 50 );
		$tests[] = $this->assert( 'erase.api_list', is_array( $list ) && ! empty( $list['rows'] ), 'The REST list still works with erased rows in it.' );
		wp_set_current_user( 1 );
		$_GET['paged'] = '1';
		ob_start();
		( new \WebWakeUpWdb\WithdrawalButton\Admin\RequestsDashboard() )->render();
		$html = (string) ob_get_clean();
		$tests[] = $this->assert( 'erase.dashboard', false !== strpos( $html, 'Personal data erased on' ) && false === strpos( $html, 'Greta' ) && false !== strpos( $html, 'chain intact' ), 'The dashboard shows "Personal data erased on <date>, end of the retention period" where the consumer was, and the chain badge stays intact.' );

		// Damage is still reported.
		$id  = $rows['v1_conf'];
		$ref = (string) $get( $id )['order_ref'];
		$wpdb->update( $table, array( 'order_ref' => '9999' ), array( 'id' => $id ) );
		$tests[] = $this->assert( 'erase.changed_order_ref', $id === $repo->verify_chain() && ! $repo->verify_row( $get( $id ) ), 'A changed order_ref on an erased row is reported (row ' . $id . ').' );
		$wpdb->update( $table, array( 'order_ref' => $ref ), array( 'id' => $id ) );
		$wpdb->update( $table, array( 'payload_json' => '{"statement":{"name":"pasted"}}' ), array( 'id' => $id ) );
		$tests[] = $this->assert( 'erase.content_pasted_into_erased_row', $id === $repo->verify_chain(), 'Content put back into an erased row is reported.' );
		$wpdb->update( $table, array( 'payload_json' => '' ), array( 'id' => $id ) );
		$tests[] = $this->assert( 'erase.restored_intact', 0 === $repo->verify_chain(), 'Restoring the row makes the chain intact again.' );

		$ev_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $get( $id )['erased_by'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->delete( $table, array( 'id' => (int) $ev_row['id'] ) );
		$broken = $repo->verify_chain();
		$tests[] = $this->assert( 'erase.removed_event', $broken > 0, 'Removing an erasure event is reported (first broken row ' . $broken . ').' );
		$wpdb->insert( $table, $ev_row );
		$tests[] = $this->assert( 'erase.event_restored', 0 === $repo->verify_chain(), 'Putting the event back restores verification.' );

		// A row blanked by hand, with no event, is broken and never "legitimised" by the job.
		$hand = $this->raw_log_row( array( 'uid' => wp_generate_uuid4(), 'ref' => '4250', 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt ), 'created' => $old, 'version' => 2, 'email' => $secret['email'], 'ip' => '203.0.113.9' ) );
		$wpdb->update( $table, array( 'payload_json' => '', 'customer_email' => '', 'ip_full' => '' ), array( 'id' => $hand ) );
		$tests[] = $this->assert( 'erase.hand_blanked_reported', $hand === $repo->verify_chain(), 'A row blanked by hand is reported as broken.' );
		$n = $job->run( $cutoff, 5 );
		$h = $get( $hand );
		$tests[] = $this->assert( 'erase.job_skips_unverified', 0 === $n && 0 === (int) $h['erased_by'] && $hand === $repo->verify_chain(), 'The job does not erase a row that no longer verifies, so the damage stays visible.' );
		// A row pointed at an event that does not name it.
		$wpdb->update( $table, array( 'erased_by' => (int) $ev_row['id'] ), array( 'id' => $hand ) );
		$tests[] = $this->assert( 'erase.not_named_by_event', $hand === $repo->verify_chain(), 'A row marked erased by an event that does not name it is reported.' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id >= %d", $hand ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tests[] = $this->assert( 'erase.chain_after_cleanup', 0 === $repo->verify_chain(), 'The chain verifies again after the cleanup.' );

		// Interruption points.
		$digest_event = function ( array $ids ) use ( $repo, $get, $cutoff ) {
			$list = array();
			foreach ( $ids as $rid ) {
				$list[] = array( 'id' => $rid, 'digest' => \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository::row_digest( $get( $rid ) ) );
			}
			return $repo->append_once( array( 'request_uid' => wp_generate_uuid4(), 'platform' => '', 'order_ref' => '', 'event' => 'retention_erased', 'payload' => array( 'rows' => $list, 'cutoff' => gmdate( 'Y-m-d\TH:i:s\Z', $cutoff ) ) ) );
		};
		$mk = function ( int $n ) use ( $old, $stmt, $secret, $oref ) {
			$out = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = $this->raw_log_row( array( 'uid' => wp_generate_uuid4(), 'ref' => $oref, 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt ), 'created' => $old, 'version' => 2, 'email' => $secret['email'], 'ip' => '203.0.113.9' ) );
			}
			return $out;
		};
		// (a) event stored, no row blanked.
		$ids = $mk( 3 );
		$digest_event( $ids );
		$tests[] = $this->assert( 'erase.interrupt_event_only', 0 === $repo->verify_chain(), 'Event stored but no row blanked: no false break.' );
		$done = $job->run( $cutoff, 10 );
		$tests[] = $this->assert( 'erase.interrupt_event_only_completed', 3 === $done && 0 === $repo->verify_chain(), 'The next run completes it (erased ' . $done . ').' );
		// (b) event stored, only some rows blanked.
		$ids = $mk( 3 );
		$eid = $digest_event( $ids );
		$wpdb->update( $table, array( 'payload_json' => '', 'customer_email' => '', 'ip_full' => '', 'erased_at' => gmdate( 'Y-m-d H:i:s' ), 'erased_by' => $eid ), array( 'id' => $ids[0] ) );
		$tests[] = $this->assert( 'erase.interrupt_partial', 0 === $repo->verify_chain(), 'Event stored and one of three rows blanked: no false break.' );
		$done = $job->run( $cutoff, 10 );
		$tests[] = $this->assert( 'erase.interrupt_partial_completed', 2 === $done && 0 === $repo->verify_chain(), 'The next run blanks the remaining two (erased ' . $done . ').' );
		// (c) the event cannot be written: another session holds the append lock.
		$ids  = $mk( 2 );
		$lock = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$lock->query( "SELECT GET_LOCK('" . $repo::lock_name() . "', 1)" );
		$done = $job->run( $cutoff, 10 );
		$lock->query( "SELECT RELEASE_LOCK('" . $repo::lock_name() . "')" );
		$lock->close();
		$still = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id IN ( %d, %d ) AND erased_by = 0 AND payload_json <> ''", $ids[0], $ids[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tests[] = $this->assert( 'erase.interrupt_event_fails', 0 === $done && 2 === $still && 0 === $repo->verify_chain(), 'When the event cannot be stored nothing is blanked and the chain is intact.' );
		$done = $job->run( $cutoff, 10 );
		$tests[] = $this->assert( 'erase.interrupt_event_fails_retried', 2 === $done && 0 === $repo->verify_chain(), 'The next run erases them.' );

		// Many erased rows over several events: verification stays correct and light.
		$bulk = $mk( 120 );
		$tests[] = $this->assert( 'erase.bulk_written', 120 === count( $bulk ), 'Wrote 120 expired rows.' );
		$total = 0;
		for ( $i = 0; $i < 6; $i++ ) {
			$total += $job->run( $cutoff, 25 );
		}
		$mem = memory_get_usage();
		$res = $repo->verify_chain();
		$tests[] = $this->assert( 'erase.bulk_verified', 120 === $total && 0 === $res && ( memory_get_peak_usage() - $mem ) < 64 * MB_IN_BYTES, 'Erased 120 rows over five events; the whole chain verifies (erased ' . $total . ', result ' . $res . ').' );

		// The daily job as WordPress runs it: erases, and still blanks the email and IP columns of the consent row.
		$last = $mk( 1 );
		( new \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention() )->purge();
		$consent = $get( $rows['consent'] );
		$lastrow = $get( $last[0] );
		$tests[] = $this->assert( 'erase.daily_job', (int) $lastrow['erased_by'] > 0 && '' === $consent['customer_email'] && 0 === (int) $consent['erased_by'] && 0 === $repo->verify_chain(), 'ConsentRetention::purge() erases an expired row, blanks the consent row\'s email, and the chain verifies.' );

		// The same order number on every active platform: each platform's own copies are cleared.
		$trio = $this->make_same_id_orders( 'trio-erase@example.com' );
		if ( null === $trio ) {
			$tests[] = $this->skip( 'erase.all_platforms', 'Needs WooCommerce, Easy Digital Downloads and FluentCart active together.' );
		} else {
			$all_ok = true;
			$what   = array();
			foreach ( array( 'woocommerce', 'edd', 'fluentcart' ) as $key ) {
				$ad  = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( $key );
				$uid = wp_generate_uuid4();
				$ad->set_meta( (string) $trio['id'], 'recovery_' . $uid, array( 'statement' => $stmt ) );
				$ad->set_meta( (string) $trio['id'], 'pending', array( 'request_uid' => $uid, 'statement' => $stmt ) );
				$set_ok = ( $set_ok ?? true ) && ! empty( $ad->get_meta( (string) $trio['id'], 'pending' ) ) && ! empty( $ad->get_meta( (string) $trio['id'], 'recovery_' . $uid ) );
				$this->raw_log_row( array( 'uid' => $uid, 'platform' => $key, 'ref' => (string) $trio['id'], 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt ), 'created' => $old, 'version' => 2, 'email' => $secret['email'], 'ip' => '203.0.113.9' ) );
				$what[ $key ] = array( $ad, $uid );
			}
			$job->run( $cutoff, 10 );
			foreach ( $what as $key => $pair ) {
				$cleared = empty( $pair[0]->get_meta( (string) $trio['id'], 'recovery_' . $pair[1] ) ) && empty( $pair[0]->get_meta( (string) $trio['id'], 'pending' ) );
				$all_ok  = $all_ok && $cleared;
				if ( ! $cleared ) {
					$what[ $key ] = 'NOT cleared';
				}
			}
			$tests[] = $this->assert( 'erase.all_platforms', ! empty( $set_ok ) && $all_ok && 0 === $repo->verify_chain(), 'Order copies are cleared on WooCommerce, EDD and FluentCart orders that share one numeric ID, and the chain verifies.' );
			$this->drop_same_id_orders( $trio );
		}

		// More erasure events than the verifier keeps in memory: still verified, and damage still found.
		$many = $mk( 14 );
		$n    = 0;
		for ( $i = 0; $i < 8; $i++ ) {
			$n += $job->run( $cutoff, 2 );
		}
		$tests[] = $this->assert( 'erase.more_events_than_cache', 14 === $n && 0 === $repo->verify_chain(), 'Seven erasure events for fourteen rows verify (erased ' . $n . ').' );
		$wpdb->update( $table, array( 'order_ref' => '777' ), array( 'id' => $many[1] ) );
		$tests[] = $this->assert( 'erase.damage_found_after_eviction', $many[1] === $repo->verify_chain(), 'A changed row among them is reported.' );
		$wpdb->update( $table, array( 'order_ref' => $oref ), array( 'id' => $many[1] ) );
		$tests[] = $this->assert( 'erase.more_events_restored', 0 === $repo->verify_chain(), 'Restoring it makes the chain intact.' );

		// A queued retry copy past the horizon is removed, a recent one stays.
		add_option( 'webwakeupwdb_evidence_old', array( 'payload' => array( 'submitted_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - ( 11 * YEAR_IN_SECONDS ) ), 'statement' => $stmt ) ), '', false );
		add_option( 'webwakeupwdb_evidence_new', array( 'payload' => array( 'submitted_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'statement' => $stmt ) ), '', false );
		$job->run( $cutoff, 5 );
		$gone = false === get_option( 'webwakeupwdb_evidence_old', false ) && false !== get_option( 'webwakeupwdb_evidence_new', false );
		delete_option( 'webwakeupwdb_evidence_new' );
		$tests[] = $this->assert( 'erase.queued_rows', $gone, 'A queued evidence copy older than the horizon is removed; a recent one stays.' );


		// Cleanup: rows written by this suite are the tail of the chain.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id > %d", $base ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_transient( 'webwakeupwdb_chain_status' );
		$order->delete( true );
		return $tests;
	}

	/**
	 * Suite: a schema step that did not take effect keeps the old version and is retried later (M13).
	 *
	 * @return array
	 */
	private function suite_migration_failure(): array {
		global $wpdb;
		$tests = array();
		$table = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$migr  = '\\WebWakeUpWdb\\WithdrawalButton\\Core\\Migrator';
		$saved = get_option( $migr::OPTION_DB_VERSION );
		// WordPress skips a query emptied by this filter and reports it as failed.
		$deny  = static function ( $sql ) use ( $table ) {
			return preg_match( '/^\s*(ALTER|CREATE)\s/i', $sql ) && false !== strpos( $sql, $table ) ? '' : $sql;
		};
		$has = static function ( string $index ) use ( $wpdb, $table ) {
			return in_array( $index, (array) $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( array( 5, 6 ) as $from ) {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_erase" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN erased_at, DROP COLUMN erased_by" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 5 === $from ) {
				$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_event" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			update_option( $migr::OPTION_DB_VERSION, (string) $from );
			delete_transient( $migr::RETRY_LOCK );

			// The database account may not alter tables.
			add_filter( 'query', $deny );
			$migr::maybe_upgrade();
			remove_filter( 'query', $deny );
			wp_cache_flush();
			$tests[] = $this->assert( 'migrate.fail_keeps_version_' . $from, (string) $from === (string) get_option( $migr::OPTION_DB_VERSION ) && is_array( get_option( $migr::OPTION_FAILED ) ), 'From schema ' . $from . ' with no ALTER right: the stored version stays ' . $from . ' and the failure is recorded.' );
			$tests[] = $this->assert( 'migrate.fail_backoff_' . $from, false !== get_transient( $migr::RETRY_LOCK ), 'A retry lock keeps it from running on every page load.' );
			$queries = $wpdb->num_queries;
			$migr::maybe_upgrade();
			$tests[] = $this->assert( 'migrate.no_repeat_work_' . $from, $wpdb->num_queries - $queries <= 3 && (string) $from === (string) get_option( $migr::OPTION_DB_VERSION ), 'While locked, a page load does no migration work (' . ( $wpdb->num_queries - $queries ) . ' queries).' );

			// The right is restored and the lock expires: the step succeeds.
			delete_transient( $migr::RETRY_LOCK );
			$migr::maybe_upgrade();
			$tests[] = $this->assert( 'migrate.retry_succeeds_' . $from, (string) WEBWAKEUPWDB_SCHEMA_VERSION === (string) get_option( $migr::OPTION_DB_VERSION ) && $has( 'idx_event' ) && $has( 'idx_erase' ) && false === get_option( $migr::OPTION_FAILED, false ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) === $rows, 'Once allowed, the next try creates the indexes and columns, records the version, clears the failure and keeps the ' . $rows . ' rows.' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		false === $saved ? delete_option( $migr::OPTION_DB_VERSION ) : update_option( $migr::OPTION_DB_VERSION, $saved );
		return $tests;
	}

	/**
	 * Suite: an acknowledgement that failed to send survives a temporary deactivation (M12).
	 *
	 * @return array
	 */
	private function suite_receipt_retry(): array {
		$tests   = array();
		$adapter = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'woocommerce' );
		$hook    = \WebWakeUpWdb\WithdrawalButton\DurableMedium\ConfirmationDispatcher::RETRY_HOOK;
		$order   = wc_create_order();
		$order->set_billing_email( 'ack@example.com' );
		$order->set_billing_country( 'IT' );
		$order->set_billing_first_name( 'Ack' );
		$order->save();
		$ref   = (string) $order->get_id();
		$uid   = wp_generate_uuid4();
		$stmt  = array( 'name' => 'Ack Test', 'order_ref' => $ref, 'email' => 'ack@example.com', 'reason' => '', 'products' => array(), 'product_quantities' => array() );
		$log   = new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository();
		$id    = $log->append( array( 'request_uid' => $uid, 'platform' => 'woocommerce', 'order_ref' => $ref, 'customer_email' => 'ack@example.com', 'event' => 'confirmed', 'payload' => array( 'statement' => $stmt, 'submitted_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ), 'ip_address' => '203.0.113.9' ) );
		$sent  = 0;
		$mode  = false;
		$count = static function ( $pre, $atts ) use ( &$sent, &$mode ) {
			if ( in_array( 'ack@example.com', (array) $atts['to'], true ) || 'ack@example.com' === $atts['to'] ) {
				$sent += $mode ? 1 : 0;
			}
			return $mode;
		};
		add_filter( 'pre_wp_mail', $count, PHP_INT_MAX, 2 );
		$d = new \WebWakeUpWdb\WithdrawalButton\DurableMedium\ConfirmationDispatcher();

		$mode = false;
		$ok   = $d->dispatch( $uid, $adapter->get_order( $ref ), \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest::from_stored( $stmt ), $id, $adapter, 0 );
		$args = array( $uid, 'woocommerce', $ref, 1 );
		$tests[] = $this->assert( 'receipt.failed_and_scheduled', false === $ok && false !== wp_next_scheduled( $hook, $args ) && 0 === $sent, 'The first mail fails and one retry is scheduled.' );

		// Temporary deactivation clears the event; activation puts it back.
		\WebWakeUpWdb\WithdrawalButton\Core\Install::deactivate( false );
		$tests[] = $this->assert( 'receipt.cleared_by_deactivation', false === wp_next_scheduled( $hook, $args ), 'Deactivation removes the cron event.' );
		\WebWakeUpWdb\WithdrawalButton\Core\Install::setup_site();
		$tests[] = $this->assert( 'receipt.rescheduled_on_activation', false !== wp_next_scheduled( $hook, $args ), 'Activation schedules the retry again.' );

		// Mail works again: the retry sends exactly one acknowledgement.
		$mode = true;
		$d->retry( $uid, 'woocommerce', $ref, 1 );
		$d->retry( $uid, 'woocommerce', $ref, 1 );
		$tests[] = $this->assert( 'receipt.exactly_one', 1 === $sent, 'After the shop is back, exactly one acknowledgement is delivered (' . $sent . ').' );
		\WebWakeUpWdb\WithdrawalButton\DurableMedium\ConfirmationDispatcher::requeue();
		$tests[] = $this->assert( 'receipt.marker_cleared', false === get_option( 'webwakeupwdb_receipt_wait_' . $uid, false ) && false === wp_next_scheduled( $hook, array( $uid, 'woocommerce', $ref, 2 ) ), 'The outstanding marker is gone once it is delivered, so activation does not schedule it again.' );

		remove_filter( 'pre_wp_mail', $count, PHP_INT_MAX );
		wp_unschedule_hook( $hook );
		$order->delete( true );
		return $tests;
	}

	/**
	 * Suite: the consent retention sweep reaches every expired record, whatever the order ids and dates (M2).
	 *
	 * @return array
	 */
	private function suite_retention_sweep(): array {
		global $wpdb;
		$tests   = array();
		$edd_on  = function_exists( 'edd_update_order_meta' );
		$fc_on   = null !== \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'fluentcart' );
		$saved   = get_option( 'webwakeupwdb_settings' );
		$main    = (array) $saved;
		$main['retention_years'] = 1;
		update_option( 'webwakeupwdb_settings', $main );
		\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
		$old    = gmdate( 'c', time() - ( 3 * YEAR_IN_SECONDS ) );
		$recent = gmdate( 'c', time() - DAY_IN_SECONDS );
		$entry  = static function ( string $at ) {
			return array( array( 'reason_id' => '59_a', 'ip' => '203.0.113.9', 'consented_at' => $at ) );
		};
		$job = new \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention();

		if ( $fc_on ) {
			// 5,100 operational options without consent come first, then a recent record, a malformed one, then expired ones.
			$prefix = $wpdb->options;
			$wpdb->query( "INSERT INTO {$prefix} (option_name, option_value, autoload) SELECT CONCAT('webwakeupwdb_fc_', 880000 + seq), 'a:1:{s:6:\"status\";s:4:\"paid\";}', 'no' FROM (SELECT a.n + b.n * 10 + c.n * 100 + d.n * 1000 + e.n * 10000 AS seq FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) d, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) e) t WHERE seq < 5100" ); // phpcs:ignore WordPress.DB
			update_option( 'webwakeupwdb_fc_990101', array( 'consent' => $entry( $recent ) ), false );
			update_option( 'webwakeupwdb_fc_990102', array( 'consent' => $entry( 'not a date' ) ), false );
			update_option( 'webwakeupwdb_fc_990103', array( 'consent' => $entry( $old ) ), false );
			update_option( 'webwakeupwdb_fc_990104', array( 'consent' => $entry( $old ) ), false );
			$job->purge();
			$ip = static function ( string $id ) {
				return (string) ( get_option( 'webwakeupwdb_fc_' . $id )['consent'][0]['ip'] ?? 'x' );
			};
			$tests[] = $this->assert( 'sweep.fc_past_recent_malformed_and_operational', '' === $ip( '990103' ) && '' === $ip( '990104' ), 'Expired FluentCart records after a recent one, a malformed one and 5,100 operational options are erased.' );
			$tests[] = $this->assert( 'sweep.fc_recent_and_malformed_kept', '203.0.113.9' === $ip( '990101' ) && '203.0.113.9' === $ip( '990102' ), 'The recent record and the one without a readable date keep their IP and are not marked purged.' );

			// More consent-bearing records than one window: the cursor continues on the next run.
			$wpdb->query( "DELETE FROM {$prefix} WHERE option_name LIKE 'webwakeupwdb\\_fc\\_%'" ); // phpcs:ignore WordPress.DB
			$val = $wpdb->esc_like( '' ) . serialize( array( 'consent' => $entry( $recent ) ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$prefix} (option_name, option_value, autoload) SELECT CONCAT('webwakeupwdb_fc_', 770000 + seq), %s, 'no' FROM (SELECT a.n + b.n * 10 + c.n * 100 + d.n * 1000 AS seq FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) d) t WHERE seq < 5200", $val ) ); // phpcs:ignore WordPress.DB
			update_option( 'webwakeupwdb_fc_990201', array( 'consent' => $entry( $old ) ), false );
			delete_option( 'webwakeupwdb_retention_cursor_fluentcart' );
			$job->purge();
			$first = '' === (string) ( get_option( 'webwakeupwdb_fc_990201' )['consent'][0]['ip'] ?? 'x' );
			$cur   = (int) get_option( 'webwakeupwdb_retention_cursor_fluentcart', 0 );
			$job->purge();
			$second = '' === (string) ( get_option( 'webwakeupwdb_fc_990201' )['consent'][0]['ip'] ?? 'x' );
			$tests[] = $this->assert( 'sweep.fc_cursor_continues', ! $first && $cur > 0 && $second && 0 === (int) get_option( 'webwakeupwdb_retention_cursor_fluentcart', 0 ), 'With more records than one window the first run stops with a cursor and the next run reaches the expired record, then starts over.' );
			$wpdb->query( "DELETE FROM {$prefix} WHERE option_name LIKE 'webwakeupwdb\\_fc\\_%'" ); // phpcs:ignore WordPress.DB
			delete_option( 'webwakeupwdb_retention_cursor_fluentcart' );
		} else {
			$tests[] = $this->skip( 'sweep.fc', 'FluentCart is not active on this site.' );
		}

		if ( $edd_on ) {
			$m = static function ( int $id, array $c ) {
				edd_update_order_meta( $id, 'webwakeupwdb_consent', $c );
			};
			$m( 991001, $entry( $recent ) );
			$m( 991002, $entry( 'garbage' ) );
			$m( 991003, $entry( $old ) );
			$job->purge();
			$e = static function ( int $id ) {
				return (string) ( edd_get_order_meta( $id, 'webwakeupwdb_consent', true )[0]['ip'] ?? 'x' );
			};
			$tests[] = $this->assert( 'sweep.edd_past_recent_and_malformed', '' === $e( 991003 ) && '203.0.113.9' === $e( 991001 ) && '203.0.113.9' === $e( 991002 ), 'An expired EDD record with a higher id than a recent one and a malformed one is erased; the others are not.' );
			foreach ( array( 991001, 991002, 991003 ) as $id ) {
				edd_delete_order_meta( $id, 'webwakeupwdb_consent' );
				edd_delete_order_meta( $id, 'webwakeupwdb_consent_purged' );
			}
			delete_option( 'webwakeupwdb_retention_cursor_edd' );
		} else {
			$tests[] = $this->skip( 'sweep.edd', 'Easy Digital Downloads is not active on this site.' );
		}

		if ( function_exists( 'wc_create_order' ) ) {
			// Both order storages: only the orders with a consent to erase are read, or the oldest hundred would hide the rest.
			$aged = static function ( array $consent ) {
				$order = wc_create_order();
				$order->set_date_created( time() - ( 3 * YEAR_IN_SECONDS ) );
				if ( $consent ) {
					$order->update_meta_data( '_webwakeupwdb_consent', $consent );
				}
				$order->save();
				return $order->get_id();
			};
			$with  = $aged( $entry( $old ) );
			$plain = $aged( array() );
			$job->purge();
			$kept    = wc_get_order( $plain )->get_meta( '_webwakeupwdb_consent_purged' );
			$erased  = wc_get_order( $with )->get_meta( '_webwakeupwdb_consent' );
			$tests[] = $this->assert( 'sweep.wc_only_orders_with_consent', '' === $kept && '' === ( $erased[0]['ip'] ?? 'x' ), 'The WooCommerce sweep erases the expired consent and does not touch an old order without one.' );
			wc_get_order( $with )->delete( true );
			wc_get_order( $plain )->delete( true );
		}

		false === $saved ? delete_option( 'webwakeupwdb_settings' ) : update_option( 'webwakeupwdb_settings', $saved );
		\WebWakeUpWdb\WithdrawalButton\Core\Settings::flush();
		return $tests;
	}

	/**
	 * Suite: OpenTimestamps proofs stored as confirmed by 1.4.2 are held to the Bitcoin-attestation test (M11).
	 *
	 * @return array
	 */
	private function suite_timestamp_legacy(): array {
		global $wpdb;
		$tests = array();
		$repo  = new \WebWakeUpWdb\WithdrawalButton\Timestamp\TimestampRepository();
		$svc   = new \WebWakeUpWdb\WithdrawalButton\Timestamp\TimestampService();
		$table = \WebWakeUpWdb\WithdrawalButton\Storage\Database\TimestampTable::name();
		$tag   = "\x05\x88\x96\x0d\x73\xd7\x19\x01";
		$good  = "\x00junk" . $tag . "\x03" . "\xc0\xc4\x2b";
		$pend  = "\x00pending calendar reply, no attestation";
		$calls = 0;
		$guard = static function ( $pre ) use ( &$calls ) {
			++$calls;
			return new \WP_Error( 'blocked', 'no network in this test' );
		};
		add_filter( 'pre_http_request', $guard );

		$mk = function ( string $provider, string $blob, ?int $block ) use ( $repo, $wpdb, $table ) {
			$id = $repo->insert( 999000 + wp_rand( 1, 99999 ), str_repeat( 'a', 64 ), str_repeat( 'b', 32 ), $provider, $blob );
			$repo->mark_confirmed( $id, $blob, $block );
			return $id;
		};
		$p1 = $mk( 'opentimestamps', $pend, null );
		$p2 = $mk( 'opentimestamps', $pend, null );
		$p3 = $mk( 'opentimestamps', $pend, null );
		$g1 = $mk( 'opentimestamps', $good, null );
		$ok = $mk( 'opentimestamps', $good, 713280 );
		$r1 = $mk( 'rfc3161', 'DER-token-bytes', null );
		$st = static function ( int $id ) use ( $wpdb, $table ) {
			return $wpdb->get_row( $wpdb->prepare( "SELECT status, bitcoin_block, proof_blob, confirmed_at FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};

		$n1 = $svc->reconcile_legacy_opentimestamps( $repo, 2 );
		$n2 = $svc->reconcile_legacy_opentimestamps( $repo, 2 );
		$n3 = $svc->reconcile_legacy_opentimestamps( $repo, 2 );
		$tests[] = $this->assert( 'legacy_ots.bounded_and_finishes', 3 === $n1 + $n2 + $n3 && 0 === $n3, 'Batches of two put the three pending-only proofs back to pending and then stop (' . $n1 . ', ' . $n2 . ', ' . $n3 . ').' );
		$a = $st( $p1 );
		$tests[] = $this->assert( 'legacy_ots.pending_back', 'pending' === $a['status'] && $pend === $a['proof_blob'] && null === $a['confirmed_at'], 'A pending-only proof returns to pending and keeps its stored bytes.' );
		$b = $st( $g1 );
		$tests[] = $this->assert( 'legacy_ots.genuine_kept', 'confirmed' === $b['status'] && 713280 === (int) $b['bitcoin_block'] && $good === $b['proof_blob'], 'A proof with a Bitcoin attestation stays confirmed and gets its block height.' );
		$c = $st( $r1 );
		$d = $st( $ok );
		$tests[] = $this->assert( 'legacy_ots.rfc3161_untouched', 'confirmed' === $c['status'] && null === $c['bitcoin_block'] && 'DER-token-bytes' === $c['proof_blob'] && 'confirmed' === $d['status'] && 713280 === (int) $d['bitcoin_block'], 'An RFC 3161 proof and an already-complete OpenTimestamps proof are left alone.' );
		$tests[] = $this->assert( 'legacy_ots.no_network', 0 === $calls, 'The reconciliation sends nothing to outside services.' );

		remove_filter( 'pre_http_request', $guard );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ( %d, %d, %d, %d, %d, %d )", $p1, $p2, $p3, $g1, $ok, $r1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $tests;
	}

	/**
	 * Assertion helper.
	 *
	 * @param string $name      Test name.
	 * @param bool   $condition Condition.
	 * @param string $output    What the test claims.
	 * @return array
	 */
	private function assert( string $name, bool $condition, string $output ): array {
		return array(
			'name'   => $name,
			'status' => $condition ? 'pass' : 'fail',
			'output' => $output,
		);
	}

	/**
	 * A skipped test (an unmet prerequisite is reported, never silently passed).
	 *
	 * @param string $name   Test name.
	 * @param string $reason Why.
	 * @return array
	 */
	private function skip( string $name, string $reason ): array {
		return array( 'name' => $name, 'status' => 'skip', 'output' => $reason );
	}

	/**
	 * Conditional checkout support and compatibility with pre-upgrade forms.
	 *
	 * @return array
	 */
	private function suite_checkout_compat(): array {
		$tests     = array();
		$block     = new \WebWakeUpWdb\WithdrawalButton\Frontend\WooBlockCheckoutConsent();
		$supported = defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9.0', '>=' )
			&& function_exists( 'woocommerce_register_additional_checkout_field' );
		$hooks     = array(
			array( 'woocommerce_init', 'register_cart_extension', 5 ),
			array( 'woocommerce_init', 'register_fields', 10 ),
			array( 'woocommerce_store_api_checkout_update_order_from_request', 'validate', 10 ),
			array( 'woocommerce_store_api_checkout_order_processed', 'capture', 20 ),
		);
		$block->register();
		if ( $supported && ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			$block->register_cart_extension();
		}
		foreach ( $hooks as list( $hook, $method, $priority ) ) {
			$registered = has_action( $hook, array( $block, $method ) );
			remove_action( $hook, array( $block, $method ), $priority );
			$expected = $supported && ( 'register_cart_extension' === $method || function_exists( 'woocommerce_store_api_register_endpoint_data' ) );
			$tests[] = $this->assert( 'block_compat.' . $method, ( $expected ? $priority : false ) === $registered, 'Unsupported checkouts neither require nor capture hidden acknowledgements.' );
		}
		$callable = is_callable( array( $block, 'flush_cache' ) );
		if ( $callable ) {
			$before = $block::cart_extension_data();
			$block::flush_cache();
			$callable = $before === $block::cart_extension_data();
		}
		$tests[] = $this->assert( 'block_compat.flush_cache', $callable, 'The public 1.4.2 cache invalidator leaves live cart rules intact.' );

		$rows = array(
			array( 'number' => '1', 'date' => '', 'status' => 'Partial', 'eligible' => true, 'label' => 'Resume', 'url' => home_url( '/resume/' ) ),
			array( 'number' => '2', 'date' => '', 'status' => 'Closed', 'eligible' => false, 'label' => 'Closed', 'url' => home_url( '/closed/' ) ),
		);
		$compat = new ReflectionMethod( Template::class, 'override_rows' );
		if ( PHP_VERSION_ID < 80100 ) {
			$compat->setAccessible( true );
		}
		$legacy = $compat->invoke( null, $rows );
		// The 1.4.2 template prints an action only for an empty status.
		$tests[] = $this->assert( 'list_compat.action', '' === $legacy[0]['status'] && 'Partial' === $legacy[0]['status_label'] && 'Closed' === $legacy[1]['status'], 'An old list still offers remaining units without reopening a closed order.' );
		$html = Template::render( 'myaccount/withdrawal-list.php', array( 'rows' => $rows, 'logged_in' => true ) );
		$tests[] = $this->assert( 'list_compat.bundled', false !== strpos( $html, 'Partial' ) && false !== strpos( $html, '/resume/' ) && false === strpos( $html, '/closed/' ), 'The bundled list retains the status alongside the remaining action.' );

		$adapter = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'woocommerce' );
		if ( ! $adapter ) {
			$tests[] = $this->skip( 'form_compat', 'Needs WooCommerce.' );
			return $tests;
		}
		$wc = wc_create_order();
		try {
			$order = $adapter->get_order( (string) $wc->get_id() );
			$order->email = 'form@example.org';
			$name = 'Plan [EU]';
			$order->items = array( array( 'name' => $name, 'qty' => 3, 'product_id' => 0, 'line_id' => 1 ) );
			$scope = new \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope( $adapter, $order );
			$flow = new \WebWakeUpWdb\WithdrawalButton\Frontend\NoScriptFlow();
			$read = new ReflectionMethod( $flow, 'statement' );
			if ( PHP_VERSION_ID < 80100 ) {
				$read->setAccessible( true );
			}
			$html = ( new \WebWakeUpWdb\WithdrawalButton\Frontend\WooMyAccount() )->render_form( $order, $adapter );
			$hex = bin2hex( $name );
			$tests[] = $this->assert( 'form_compat.fields', false !== strpos( $html, 'name="product_qty_hex[' . $hex . ']"' ) && false !== strpos( $html, 'data-qty-key="' . $hex . '"' ), 'The JS and no-script forms identify the same field.' );
			$cases = array(
				'legacy'    => array( 'product_qty', $name, '1', 1 ),
				'blank_old' => array( 'product_qty', $name, '', 3 ),
				'current'   => array( 'product_qty_hex', $hex, '1', 1 ),
				'blank'     => array( 'product_qty_hex', $hex, '', 3 ),
				'wrong'     => array( 'product_qty_hex', 'ff', '1', false ),
				'invalid'   => array( 'product_qty', $name, '0', false ),
			);
			foreach ( $cases as $label => list( $field, $key, $value, $expected ) ) {
				parse_str( http_build_query( array( 'name' => 'Test', 'products' => array( $name ), $field => array( $key => $value ) ) ), $post );
				$req = $read->invoke( $flow, $adapter, $order, $post );
				$actual = $scope->normalize( $req ) ? $req->product_quantities[ $name ] : false;
				$tests[] = $this->assert( 'form_compat.' . $label, $expected === $actual, 'A parsed form preserves explicit quantities and refuses malformed mappings.' );
			}
			$order->items[] = array( 'name' => 'Plan [EU] Plus', 'qty' => 3, 'product_id' => 0, 'line_id' => 2 );
			parse_str( http_build_query( array( 'products' => array( $name ), 'product_qty' => array( $name => 1, 'Plan [EU] Plus' => '' ) ) ), $post );
			$tests[] = $this->assert( 'form_compat.collision', ! $read->invoke( $flow, $adapter, $order, $post )->valid_selection, 'A legacy key shared by two lines cannot silently select all units.' );
		} finally {
			$wc->delete( true );
		}
		return $tests;
	}

	/**
	 * Compare guidance and start dates for services, goods and mixed FluentCart lines.
	 *
	 * @return array
	 */
	private function suite_fluentcart_lines(): array {
		$tests   = array();
		$adapter = new \WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter();
		$map     = new ReflectionMethod( $adapter, 'map_items' );
		if ( PHP_VERSION_ID < 80100 ) {
			$map->setAccessible( true );
		}
		$paid = new DateTimeImmutable( '-45 days' );
		$done = new DateTimeImmutable();
		$order = new \WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder( 'fluentcart', '1', '1', 'lines@example.org', 0, 'IT', 'completed', 'en_US', $paid, $paid, $done, array(), false );
		$service = (object) array( 'title' => 'Service', 'fulfillment_type' => 'service' );
		$goods = (object) array( 'title' => 'Goods', 'fulfillment_type' => 'physical' );
		$window = new \WebWakeUpWdb\WithdrawalButton\Domain\WindowCalculator();
		foreach ( array( 'services' => array( $service ), 'goods' => array( $goods ), 'mixed' => array( $service, $goods ) ) as $regime => $items ) {
			$order->items = $map->invoke( $adapter, (object) array( 'order_items' => new ArrayObject( $items ) ) );
			list( $start, $estimate ) = $window->start( $order );
			$ships = 'services' !== $regime;
			$tests[] = $this->assert( 'fc_lines.' . $regime, $regime === StoreProfile::regime_for_order( $order ) && ! $order->items[0]['downloadable'] && $estimate === $ships && ( $ships ? $done : $paid ) === $start, 'A service is virtual without being a download. Goods still use estimated delivery.' );
		}
		return $tests;
	}

	/**
	 * Same native ID on three platforms, with account and guest access.
	 *
	 * @return array
	 */
	private function suite_platform_compat(): array {
		$tests    = array();
		$services = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance();
		$registry = $services->platforms;
		$fc       = $registry->get( 'fluentcart' );
		$edd      = $registry->get( 'edd' );
		$woo      = $registry->get( 'woocommerce' );
		if ( ! $fc || ! $edd || ! $woo ) {
			return array( $this->skip( 'platform_compat', 'Needs WooCommerce, Easy Digital Downloads and FluentCart together.' ) );
		}
		$oa       = \WebWakeUpWdb\WithdrawalButton\Frontend\OrderAccess::class;
		$ga       = \WebWakeUpWdb\WithdrawalButton\Frontend\GuestAccess::class;
		$codes    = new \WebWakeUpWdb\WithdrawalButton\Shortcodes\Shortcodes();
		$account  = new \WebWakeUpWdb\WithdrawalButton\Frontend\WooMyAccount();
		$previous = get_current_user_id();
		$query    = $_GET;
		$email    = 'compat-' . wp_generate_password( 8, false ) . '@example.org';
		$user     = (int) wp_create_user( $email, wp_generate_password(), $email );
		$page     = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Withdrawal form', 'post_status' => 'publish' ) );
		$main     = array( 'enabled' => true, 'public_form_page_id' => $page, 'fluentcart_mode' => 'always' );
		$settings = static function () use ( &$main ) {
			return $main;
		};
		$always = static fn() => array( 'mode' => 'always' );
		add_filter( 'pre_option_webwakeupwdb_settings', $settings );
		add_filter( 'pre_option_webwakeupwdb_applicability', $always );
		add_filter( 'pre_wp_mail', '__return_true' );
		Settings::flush();
		$trio = null;
		try {
			$trio = $this->make_same_id_orders( $email, $user );
			$ref  = (string) $trio['id'];
			\FluentCart\App\Models\Customer::query()->where( 'id', $trio['fc_customer'] )->update( array( 'user_id' => 0 ) );
			$registry->flush();
			wp_set_current_user( $user );
			$_GET = array();
			$list = \WebWakeUpWdb\WithdrawalButton\Frontend\EligibleOrders::render_for_user( $user );
			$tests[] = $this->assert( 'chooser_compat.unlinked', ! $fc->verify_owner( $ref, $user ) && false === strpos( $list, 'webwakeupwdb_platform=fluentcart' ), 'Matching email alone does not offer an inaccessible account action.' );
			preg_match( '/href="([^"]*webwakeupwdb_platform=edd[^"]*)"/', $list, $match );
			$url = html_entity_decode( $match[1] ?? '', ENT_QUOTES, 'UTF-8' );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
			$tests[] = $this->assert( 'chooser_compat.edd', 0 === strpos( $url, get_permalink( $page ) ) && false !== strpos( $codes->form( array() ), 'data-platform="edd"' ), 'Following the chooser link opens EDD even for a WooCommerce owner with the same ID.' );
			ob_start();
			$account->render_endpoint();
			$tests[] = $this->assert( 'chooser_compat.old_url', false !== strpos( ob_get_clean(), 'data-platform="edd"' ), 'An older account URL also honours the EDD platform.' );
			$_GET = array();
			$html = $account->render_form( $woo->get_order( $ref ), $woo );
			foreach ( array( 'js' => '/data-platform="([^"]+)"/', 'post' => '/name="platform" value="([^"]+)"/' ) as $transport => $pattern ) {
				preg_match( $pattern, $html, $match );
				$result = $oa::resolve( $ref, array( 'platform' => $match[1] ?? '' ) );
				$tests[] = $this->assert( 'chooser_compat.woo_' . $transport, 'ok' === $result['state'] && 'woocommerce' === $result['adapter']->key(), 'The rendered form identifies WooCommerce on both transports.' );
			}

			wp_set_current_user( 0 );
			foreach ( $trio['keys'] as $platform => $key ) {
				foreach ( array( 'key' => $key, 'access_token' => $ga::mint( $ref, $email, $platform ) ) as $field => $proof ) {
					$_GET = array( 'webwakeupwdb_platform' => $platform, $field => $proof );
					if ( 'access_token' === $field && 'woocommerce' !== $platform ) {
						$_GET['key'] = $trio['keys']['woocommerce'];
					}
					$html = $codes->button( array( 'order_id' => $ref ) );
					preg_match( '/href="([^"]+)"/', $html, $match );
					$url = html_entity_decode( $match[1] ?? '', ENT_QUOTES, 'UTF-8' );
					parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
					$other = 'key' === $field ? 'access_token' : 'key';
					$tests[] = $this->assert( 'guest_compat.' . $platform . '.' . $field, $proof === ( $_GET[ $field ] ?? '' ) && ! isset( $_GET[ $other ] ) && $platform === ( $_GET['webwakeupwdb_platform'] ?? '' ) && false !== strpos( $codes->form( array() ), 'data-platform="' . $platform . '"' ), 'The guest link carries only its own verified proof and opens its own form.' );
				}
			}

			$legacy = static function ( string $address, int $bucket ) use ( $ref ): string {
				$data = implode( '|', array( 'guest', $ref, strtolower( $address ), (string) $bucket ) );
				return substr( hash_hmac( 'sha256', $data, \WebWakeUpWdb\WithdrawalButton\Security\Secret::get() ), 0, 40 );
			};
			$now = (int) floor( time() / 3600 );
			foreach ( array( 'tag' => $legacy( $email, $now ), 'api' => $ga::mint( $ref, $email ) ) as $source => $token ) {
				foreach ( array( '', 'edd' ) as $hint ) {
					$found = $oa::resolve( $ref, array( 'platform' => $hint, 'access_token' => $token ) );
					$tests[] = $this->assert( 'guest_compat.collision_' . $source . '_' . $hint, 'ok' !== $found['state'], 'A caller-supplied platform cannot remove an unscoped token collision.' );
				}
			}
			$unique = 'other-' . $email;
			$trio['wc']->set_billing_email( $unique );
			$trio['wc']->save();
			$registry->flush();
			foreach ( array( 'current' => $legacy( $unique, $now ), 'previous' => $legacy( $unique, $now - 1 ), 'expired' => $legacy( $unique, $now - 2 ), 'api' => $ga::mint( $ref, $unique ) ) as $age => $token ) {
				$found = $oa::resolve( $ref, array( 'access_token' => $token ) );
				$valid = 'ok' === $found['state'] && 'woocommerce' === $found['adapter']->key();
				$tests[] = $this->assert( 'guest_compat.' . $age, 'expired' === $age ? 'none' === $found['state'] : $valid, 'Unique unscoped tokens work only in their original time buckets.' );
			}

			$matrix = array(
				array( 'on-hold', 'pending', false ),
				array( 'processing', 'pending', false ),
				array( 'completed', 'authorized', false ),
				array( 'completed', 'payment_scheduled', false ),
				array( 'on-hold', 'paid', true ),
				array( 'completed', 'paid', true ),
			);
			foreach ( $matrix as list( $status, $payment, $eligible ) ) {
				\FluentCart\App\Models\Order::query()->where( 'id', $trio['id'] )->update( array( 'status' => $status, 'payment_status' => $payment ) );
				$fc->flush();
				$order = $fc->get_order( $ref );
				$tests[] = $this->assert( 'fc_gate.' . $status . '.' . $payment, $eligible === $services->applicability->decide( $order )->show && ( $eligible || null === $order->paid ), 'Fulfilment and creation date cannot substitute for payment.' );
			}
			edd_update_order( $trio['id'], array( 'status' => 'edd_subscription' ) );
			$edd->flush();
			$renewal = $edd->get_order( '00' . $ref );
			$tests[] = $this->assert( 'identity_compat.edd', $renewal && $ref === $renewal->order_ref, 'A padded EDD reference resolves to its native ID.' );
			foreach ( array( false, true ) as $enabled ) {
				$main['treat_renewals_as_withdrawable'] = $enabled;
				Settings::flush();
				$tests[] = $this->assert( 'edd_gate.renewal_' . (int) $enabled, $renewal && $renewal->is_renewal && $enabled === $services->applicability->decide( $renewal )->show, 'A paid EDD renewal follows the merchant opt-in.' );
			}
			$fc->set_meta( $ref, 'withdrawn', array() );
			$fc->batch_meta( '00' . $ref, array( 'locale' => 'it_IT' ) );
			$found = $oa::resolve( '00' . $ref, array( 'key' => $trio['keys']['fluentcart'] ) );
			$tests[] = $this->assert( 'identity_compat.fluentcart', 'ok' === $found['state'] && $ref === $found['order']->order_ref && 'it_IT' === $fc->get_meta( $ref, 'locale' ) && array() === $fc->get_meta( '00' . $ref, 'withdrawn' ) && ! $services->applicability->decide( $found['order'] )->show, 'A padded ID shares canonical metadata and cannot reopen an exhausted order.' );
		} finally {
			$_GET = $query;
			wp_set_current_user( $previous );
			if ( $trio ) {
				delete_option( 'webwakeupwdb_fc_' . $trio['id'] );
				delete_option( 'webwakeupwdb_fc_00' . $trio['id'] );
				$this->drop_same_id_orders( $trio );
			}
			wp_delete_post( $page, true );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user );
			remove_filter( 'pre_wp_mail', '__return_true' );
			remove_filter( 'pre_option_webwakeupwdb_settings', $settings );
			remove_filter( 'pre_option_webwakeupwdb_applicability', $always );
			Settings::flush();
			$registry->flush();
		}
		return $tests;
	}

	/**
	 * A numeric order number after the lookup cap may shadow a different internal ID.
	 *
	 * @return array
	 */
	private function suite_capped_lookup(): array {
		$adapter = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance()->platforms->get( 'woocommerce' );
		if ( ! $adapter ) {
			return array( $this->skip( 'capped_lookup', 'Needs WooCommerce.' ) );
		}
		$oa = \WebWakeUpWdb\WithdrawalButton\Frontend\OrderAccess::class;
		$email = 'cap-' . wp_generate_password( 6, false ) . '@example.org';
		$old = wc_create_order();
		$new = wc_create_order();
		$typed = (string) $new->get_id();
		$printed = static function ( $number, $order ) use ( $old, $typed ) {
			return $order->get_id() === $old->get_id() ? $typed : 'INV-' . $number;
		};
		$refs = array_merge( array( $typed ), range( 900001, 900000 + $oa::LOOKUP_LIMIT - 1 ), array( $old->get_id() ) );
		$filter = static function () use ( &$refs ) {
			return $refs;
		};
		try {
			foreach ( array( $old, $new ) as $wc ) {
				$wc->set_billing_email( $email );
				$wc->save();
			}
			add_filter( 'woocommerce_order_number', $printed, 10, 2 );
			add_filter( 'webwakeupwdb_lookup_order_refs', $filter );
			$tests[] = $this->assert( 'number_compat.capped', array() === $oa::lookup( $typed, $email, 'woocommerce' ), 'A truncated scan cannot fall back to the wrong internal ID.' );
			$refs = array( $typed, $old->get_id() );
			$found = $oa::lookup( $typed, $email, 'woocommerce' );
			$tests[] = $this->assert( 'number_compat.complete', 1 === count( $found ) && (string) $old->get_id() === $found[0][1]->order_ref, 'A visible printed number takes precedence over the internal ID.' );
		} finally {
			remove_filter( 'webwakeupwdb_lookup_order_refs', $filter );
			remove_filter( 'woocommerce_order_number', $printed, 10 );
			$old->delete( true );
			$new->delete( true );
			$adapter->flush();
		}
		return $tests;
	}

	/**
	 * WooCommerce up to 10.3 styles its emails with an unprefixed Sabberworm 8. When the
	 * plugin renders a PDF first, our copy is the one WooCommerce gets, so both must offer
	 * what its email styler relies on: rules that turn into text.
	 *
	 * @return array
	 */
	private function suite_css_parser(): array {
		if ( ! \WebWakeUpWdb\WithdrawalButton\DurableMedium\PdfBuilder::is_available() ) {
			return array( $this->skip( 'css_parser', 'The PDF library is not installed.' ) );
		}
		$text  = '';
		$error = '';
		try {
			$parser = new \Sabberworm\CSS\Parser( 'p{color:red}' );
			if ( 0 !== strpos( (string) ( new ReflectionClass( $parser ) )->getFileName(), realpath( WEBWAKEUPWDB_PATH ) ) ) {
				return array( $this->skip( 'css_parser', 'Another plugin loaded its own copy first.' ) );
			}
			$css = $parser->parse();
			foreach ( $css->getAllDeclarationBlocks() as $block ) {
				$text .= implode( ' ', $block->getRules() );
			}
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
		}
		return array( $this->assert( 'css_parser.rules_are_text', false !== strpos( $text, 'color: red' ), 'An order email sent after a receipt PDF can still be styled. ' . $error ) );
	}

	/** Padded FluentCart options and immutable evidence must resolve to one order (E). */
	private function suite_alias_migration(): array {
		global $wpdb;
		$tests  = array();
		$table  = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$base   = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$table}" );
		$prefix = 'webwakeupwdb_fc_';
		$id     = (string) wp_rand( 100000000, 999999999 );
		$alias  = '00' . $id;
		$uid    = wp_generate_uuid4();
		$second = wp_generate_uuid4();
		$migr   = \WebWakeUpWdb\WithdrawalButton\Storage\Database\Migrations\Migration_7::class;
		try {
			$this->raw_log_row( array(
				'uid' => $uid, 'platform' => 'fluentcart', 'ref' => $alias, 'event' => 'confirmed', 'created' => gmdate( 'Y-m-d H:i:s' ),
				'payload' => array( 'statement' => array( 'products' => array( 'Book' ), 'product_qty' => array( 'Book' => 1 ) ) ),
			) );
			update_option( $prefix . $alias, array( 'confirmed_uid' => $uid, 'status' => 'pending' ), false );
			$ok = $migr::up();
			$state = get_option( $prefix . $id );
			$tests[] = $this->assert( 'alias.moved', $ok && false === get_option( $prefix . $alias ) && $uid === $state['confirmed_uid'] && array( 'Book' => 1 ) === $state['withdrawn'], 'Legacy quantities come from the original padded evidence.' );
			update_option( $prefix . '0' . $id, array( 'confirmed_uid' => $second, 'withdrawn' => array( 'Book' => 2, 'Pen' => 1 ), 'locale' => 'it_IT' ), false );
			$ok = $migr::up() && $migr::up();
			$state = get_option( $prefix . $id );
			$tests[] = $this->assert( 'alias.merged_once', $ok && $uid === $state['confirmed_uid'] && isset( $state['legacy_confirmed_uids'][ $second ] ) && array( 'Book' => 3, 'Pen' => 1 ) === $state['withdrawn'] && 'it_IT' === $state['locale'], 'Both confirmations survive and rerunning migration does not add the quantities twice.' );
			update_option( $prefix . '0000' . $id, array( 'confirmed_uid' => $second ), false );
			$tests[] = $this->assert( 'alias.no_evidence', $migr::up() && $state['withdrawn'] === get_option( $prefix . $id )['withdrawn'], 'A duplicate UID without a log row cannot replace known partial totals with a whole-order withdrawal.' );
			update_option( $prefix . '000' . $id, array( 'confirmed_uid' => wp_generate_uuid4(), 'withdrawn' => array() ), false );
			$tests[] = $this->assert( 'alias.whole', $migr::up() && array() === get_option( $prefix . $id )['withdrawn'] && 0 === ( new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository() )->verify_chain(), 'A whole-order withdrawal stays closed without rewriting evidence.' );
		} finally {
			foreach ( array( '', '0', '00', '000', '0000' ) as $zeros ) {
				delete_option( $prefix . $zeros . $id );
			}
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id > %d", $base ) );
			delete_transient( 'webwakeupwdb_chain_status' );
		}
		return $tests;
	}

	/** Preserve legacy totals and recover copies after the platform comes back (F, I). */
	private function suite_retention_recovery(): array {
		global $wpdb;
		$tests    = array();
		$services = \WebWakeUpWdb\WithdrawalButton\Core\Services::instance();
		$registry = $services->platforms;
		$adapter  = $registry->get( 'woocommerce' );
		$job      = new \WebWakeUpWdb\WithdrawalButton\Storage\LogErasure();
		$repo     = new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository();
		$table    = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::name();
		$base     = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$table}" );
		$cutoff   = time() - 10 * YEAR_IN_SECONDS;
		$old      = gmdate( 'Y-m-d H:i:s', $cutoff - YEAR_IN_SECONDS );
		$order    = wc_create_order();
		$ref      = (string) $order->get_id();
		$uid      = wp_generate_uuid4();
		$pending  = wp_generate_uuid4();
		$payload  = array( 'statement' => array( 'name' => 'Example', 'products' => array( 'Book' ), 'product_quantities' => array( 'Book' => 1 ) ) );
		$marker   = '';
		try {
			// One of three units withdrawn by a version that kept no totals.
			$adapter->batch_meta( $ref, array( 'confirmed_uid' => $uid ) );
			$this->raw_log_row( array( 'uid' => $uid, 'ref' => $ref, 'event' => 'confirmed', 'payload' => $payload, 'created' => $old, 'version' => 1 ) );
			$job->run( $cutoff );
			$normalized        = $adapter->get_order( $ref );
			$normalized->items = array( array( 'product_id' => 0, 'name' => 'Book', 'qty' => 3 ) );
			$scope             = new \WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope( $adapter, $normalized );
			$tests[] = $this->assert( 'recovery.remaining', 2 === ( $scope->choices()['Book']['qty'] ?? 0 ) && array( 'Book' => 1 ) === $adapter->get_meta( $ref, 'withdrawn' ) && $repo::is_erased( $repo->find( $uid, 'confirmed' ) ) && 0 === $repo->verify_chain(), 'Two of three units remain available after erasure and the chain still verifies.' );

			// The platform is switched off when an abandoned statement expires.
			$adapter->batch_meta( $ref, array( 'pending' => array( 'request_uid' => $pending ) + $payload, 'recovery_' . $pending => $payload ) );
			$this->raw_log_row( array( 'uid' => $pending, 'ref' => $ref, 'event' => 'statement_submitted', 'payload' => $payload, 'created' => $old ) );
			$services->platforms = new \WebWakeUpWdb\WithdrawalButton\Platform\PlatformRegistry( array() );
			$job->run( $cutoff );
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'webwakeupwdb_erase_copy_' ) . '%' ) );
			foreach ( $names as $name ) {
				if ( $pending === ( get_option( $name )['request_uid'] ?? '' ) ) {
					$marker = $name;
					break;
				}
			}
			$tests[] = $this->assert( 'recovery.references_only', '' !== $marker && $repo::is_erased( $repo->find( $pending, 'statement_submitted' ) ) && array( 'platform' => 'woocommerce', 'order_ref' => $ref, 'request_uid' => $pending ) == get_option( $marker ), 'The row is erased and the retry holds three identifiers only.' );
			$services->platforms = $registry;
			$adapter->set_meta( $ref, 'pending', array( 'request_uid' => $uid ) );
			$job->run( $cutoff );
			$tests[] = $this->assert( 'recovery.cleared', '' !== $marker && false === get_option( $marker ) && empty( $adapter->get_meta( $ref, 'recovery_' . $pending ) ) && $uid === ( $adapter->get_meta( $ref, 'pending' )['request_uid'] ?? '' ), 'A later sweep clears the old recovery copy and preserves the newer pending UID.' );

			// One of two confirmations was altered: the sound one is erased all the same and the order is closed.
			$adapter->batch_meta( $ref, array( 'withdrawn' => '', 'pending' => array() ) );
			$sound = wp_generate_uuid4();
			$bad   = $this->raw_log_row( array( 'uid' => wp_generate_uuid4(), 'ref' => $ref, 'event' => 'confirmed', 'payload' => $payload, 'created' => $old ) );
			$this->raw_log_row( array( 'uid' => $sound, 'ref' => $ref, 'event' => 'confirmed', 'payload' => $payload, 'created' => $old ) );
			$wpdb->update( $table, array( 'payload_json' => '{}' ), array( 'id' => $bad ) );
			$job->run( $cutoff );
			$tests[] = $this->assert( 'recovery.altered_sibling', array() === $adapter->get_meta( $ref, 'withdrawn' ) && $repo::is_erased( $repo->find( $sound, 'confirmed' ) ), 'Altered evidence neither supplies totals nor blocks the erasure of the rest.' );

			// Personal data does not outlive its period because the shop deleted the order.
			$missing = wp_generate_uuid4();
			$this->raw_log_row( array( 'uid' => $missing, 'ref' => '999999999', 'event' => 'confirmed', 'payload' => $payload, 'created' => $old ) );
			$job->run( $cutoff );
			$tests[] = $this->assert( 'recovery.missing_order', $repo::is_erased( $repo->find( $missing, 'confirmed' ) ), 'A deleted order does not keep the statement for ever.' );

			// FluentCart keeps the plugin's copies in an option, which a deleted order leaves behind.
			$fluent = $registry->get( 'fluentcart' );
			if ( $fluent ) {
				$left = wp_generate_uuid4();
				$fluent->set_meta( '999999998', 'pending', array( 'request_uid' => $left ) + $payload );
				$this->raw_log_row( array( 'uid' => $left, 'platform' => 'fluentcart', 'ref' => '999999998', 'event' => 'statement_submitted', 'payload' => $payload, 'created' => $old ) );
				$job->run( $cutoff );
				$tests[] = $this->assert( 'recovery.deleted_fluentcart_copy', $repo::is_erased( $repo->find( $left, 'statement_submitted' ) ) && empty( $fluent->get_meta( '999999998', 'pending' ) ), 'The copy of a deleted FluentCart order goes with the row.' );
				delete_option( 'webwakeupwdb_fc_999999998' );
			}
		} finally {
			$services->platforms = $registry;
			if ( $marker ) {
				delete_option( $marker );
			}
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id > %d", $base ) );
			delete_transient( 'webwakeupwdb_chain_status' );
			$order->delete( true );
			$adapter->flush();
		}
		return $tests;
	}

	/** Receipt recovery advances past outstanding markers and wraps on the daily sweep (G). */
	private function suite_receipt_backlog(): array {
		$dispatcher = \WebWakeUpWdb\WithdrawalButton\DurableMedium\ConfirmationDispatcher::class;
		$hook       = $dispatcher::RETRY_HOOK;
		$prefix     = 'webwakeupwdb_receipt_wait_';
		$jobs       = array();
		$tests      = array();
		try {
			for ( $i = 0; $i <= 200; ++$i ) {
				$uid = wp_generate_uuid4();
				$jobs[] = array( $uid, 'woocommerce', '1', 1 );
				add_option( $prefix . $uid, array( 'platform' => 'woocommerce', 'ref' => '1', 'attempt' => 1 ), '', false );
			}
			$dispatcher::requeue( true );
			$tests[] = $this->assert( 'backlog.bounded', false !== wp_next_scheduled( $hook, $jobs[0] ) && false === wp_next_scheduled( $hook, $jobs[200] ), 'One pass processes at most 200 markers.' );
			$dispatcher::requeue();
			$tests[] = $this->assert( 'backlog.next_page', false !== wp_next_scheduled( $hook, $jobs[200] ), 'The next page schedules marker 201 even while earlier markers still exist.' );
			wp_clear_scheduled_hook( $hook, $jobs[0] );
			( new \WebWakeUpWdb\WithdrawalButton\Core\ConsentRetention() )->purge();
			$tests[] = $this->assert( 'backlog.daily', false !== wp_next_scheduled( $hook, $jobs[0] ), 'The daily sweep recovers a missing event after the cursor wraps.' );
		} finally {
			foreach ( $jobs as $args ) {
				wp_clear_scheduled_hook( $hook, $args );
				delete_option( $prefix . $args[0] );
			}
			delete_option( 'webwakeupwdb_receipt_cursor' );
		}
		return $tests;
	}

	/** Verify index definitions and interrupted upgrades on a disposable log table (H, J). */
	private function suite_partial_schema(): array {
		global $wpdb;
		$tests  = array();
		$schema = \WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable::class;
		$table  = $schema::name();
		$migr   = \WebWakeUpWdb\WithdrawalButton\Core\Migrator::class;
		$saved  = get_option( $migr::OPTION_DB_VERSION );
		$repo   = new \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository();
		$job    = new \WebWakeUpWdb\WithdrawalButton\Storage\LogErasure();
		$reader = new \WebWakeUpWdb\WithdrawalButton\Api\RequestReader();
		$copy   = $table . '_w8_test';
		$deny   = static function ( $sql ) use ( $copy ) {
			return preg_match( '/^\s*(ALTER|CREATE)\s/i', $sql ) && false !== strpos( $sql, $copy ) ? '' : $sql;
		};
		$redirect = static function ( $sql ) use ( $table, $copy ) {
			return str_replace( $table, $copy, $sql );
		};
		if ( false === $wpdb->query( "CREATE TABLE {$copy} LIKE {$table}" ) ) {
			return array( $this->assert( 'partial.fixture', false, 'Could not create the isolated test table.' ) );
		}
		add_filter( 'query', $redirect, 1 );
		try {
			$uid = wp_generate_uuid4();
			$this->raw_log_row( array( 'uid' => $uid, 'ref' => '42', 'event' => 'confirmed', 'created' => '2010-01-01 00:00:00', 'payload' => array( 'statement' => array( 'products' => array() ) ) ) );
			$this->raw_log_row( array( 'uid' => $uid, 'ref' => '42', 'event' => 'receipt_failed', 'created' => '2010-01-01 00:00:00' ) );
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_event, ADD INDEX idx_event (id, event), ADD INDEX shop_owned (order_ref)" );
			update_option( $migr::OPTION_DB_VERSION, '6' );
			add_filter( 'query', $deny );
			$migr::migrate( 6, 7 );
			$tests[] = $this->assert( 'partial.denied', '6' === (string) get_option( $migr::OPTION_DB_VERSION ) && ! $schema::has_schema( array( 'idx_event' ) ), 'A same-name index with reversed columns cannot pass the migration when ALTER is denied.' );
			remove_filter( 'query', $deny );
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN erased_at" );
			update_option( $migr::OPTION_DB_VERSION, '7' ); // Even a stale success marker cannot authorize erasure.
			add_filter( 'query', $deny );
			foreach ( array( 'one_column', 'no_columns' ) as $case ) {
				if ( 'no_columns' === $case ) {
					remove_filter( 'query', $deny );
					$wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_erase, DROP COLUMN erased_by" );
					add_filter( 'query', $deny );
				}
				$list = $reader->list( array(), 1, 10 );
				$tests[] = $this->assert( 'partial.read_' . $case, 1 === $list['total'] && $uid === ( $list['rows'][0]['request_uid'] ?? '' ) && 0 === $repo->verify_chain(), 'The API and verifier work with the old projection.' );
				$tests[] = $this->assert( 'partial.no_erase_' . $case, 0 === $job->run( time() ) && 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'No erasure event is appended on a partial schema.' );
			}
			remove_filter( 'query', $deny );
			update_option( $migr::OPTION_DB_VERSION, '6' );
			$migr::migrate( 6, 7 );
			$tests[] = $this->assert( 'partial.repaired', $schema::ready_for_erasure() && $schema::has_schema( array( 'shop_owned' ) ) && 0 === $repo->verify_chain(), 'Retry repairs the plugin index and columns, preserving the shop index and evidence.' );
		} finally {
			remove_filter( 'query', $deny );
			remove_filter( 'query', $redirect, 1 );
			$wpdb->query( "DROP TABLE IF EXISTS {$copy}" );
			update_option( $migr::OPTION_DB_VERSION, $saved );
			delete_option( $migr::OPTION_FAILED );
			delete_transient( $migr::RETRY_LOCK );
		}
		return $tests;
	}
}
