<?php
/**
 * Entry point: wp eval-file tests/integration/run.php [suite]
 *
 * Disposable WordPress only (see class-wwu-wb-integration.php).
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! ( defined( 'WWU_WB_INTEGRATION_ALLOW' ) && WWU_WB_INTEGRATION_ALLOW ) && '1' !== getenv( 'WWU_WB_INTEGRATION' ) ) {
	echo "Refusing to run: these tests write to the store. Set WWU_WB_INTEGRATION=1 in a disposable WordPress.\n";
	exit( 2 );
}

require_once __DIR__ . '/class-wwu-wb-integration.php';

$suite  = isset( $args[0] ) ? (string) $args[0] : 'all';
if ( 'all' !== $suite && ! isset( WWU_WB_Integration::SUITES[ $suite ] ) ) {
	echo "Unknown integration suite.\n";
	exit( 2 );
}
$report = ( new WWU_WB_Integration() )->run( $suite );

echo 'summary: ' . wp_json_encode( $report['summary'] ) . "\n";
foreach ( $report['suites'] as $s ) {
	foreach ( $s['tests'] as $t ) {
		if ( 'pass' !== $t['status'] ) {
			echo $t['status'] . ' ' . $t['name'] . ' :: ' . $t['output'] . "\n";
		}
	}
}
if ( $report['summary']['fail'] > 0 ) {
	exit( 1 );
}
