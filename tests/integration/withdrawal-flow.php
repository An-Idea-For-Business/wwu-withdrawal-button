<?php
/**
 * Run with wp eval-file on a disposable WooCommerce installation.
 * Creates orders, products, refunds, receipts and permanent evidence rows.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

use WebWakeUpWdb\WithdrawalButton\Api\RequestReader;
use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalScope;
use WebWakeUpWdb\WithdrawalButton\DurableMedium\ConfirmationDispatcher;
use WebWakeUpWdb\WithdrawalButton\DurableMedium\ReceiptStore;
use WebWakeUpWdb\WithdrawalButton\Frontend\EligibleOrders;
use WebWakeUpWdb\WithdrawalButton\Frontend\Template;
use WebWakeUpWdb\WithdrawalButton\Platform\EddAdapter;
use WebWakeUpWdb\WithdrawalButton\Platform\FluentCartAdapter;
use WebWakeUpWdb\WithdrawalButton\REST\Routes\WithdrawalRoute;
use WebWakeUpWdb\WithdrawalButton\Storage\Database\LogTable;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( ! function_exists( 'wc_create_order' ) || ! class_exists( Services::class ) || function_exists( 'wcs_get_subscriptions_for_order' ) ) {
	echo "FAIL Activate WooCommerce and WWU on a disposable site without WooCommerce Subscriptions. This test supplies a WCS double.\n";
	exit( 1 );
}

if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
	/**
	 * Supply only the test order's subscriptions.
	 *
	 * @param WC_Order $order Native order.
	 * @return array
	 */
	function wcs_get_subscriptions_for_order( $order ) {
		return $GLOBALS['webwakeupwdb_test_subs'][ $order->get_id() ] ?? array();
	}
}

/** WCS test double with a prepaid term. */
final class WebWakeUpWdb_Test_Subscription {
	/**
	 * Contract lines.
	 *
	 * @var array
	 */
	private $items;
	/**
	 * Current WCS status.
	 *
	 * @var string
	 */
	private $status = 'active';

	/**
	 * Create a contract.
	 *
	 * @param array $items Contract lines.
	 */
	public function __construct( $items ) {
		$this->items = $items;
	}

	/** Return contract lines. */
	public function get_items() {
		return $this->items;
	}

	/** Return contract status. */
	public function get_status() {
		return $this->status;
	}

	/** Allow changes to active contracts. */
	public function can_be_updated_to() {
		return 'active' === $this->status;
	}

	/** Give the contract a future paid term. */
	public function calculate_date() {
		return gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
	}

	/**
	 * Record a status change.
	 *
	 * @param string $status Target status.
	 */
	public function update_status( $status ) {
		$this->status = $status;
		return true;
	}
}

( static function () {
	$failures = 0;
	$check    = static function ( $ok, $label ) use ( &$failures ) {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . esc_html( $label ) . "\n";
		if ( ! $ok ) {
			++$failures;
		}
	};

	$accept = true;
	$data   = array();
	$mail   = array();
	$sent   = array();
	$jobs   = array();
	add_filter( 'pre_option_webwakeupwdb_timestamp', static fn() => array( 'provider' => 'none' ) );
	add_filter( 'pre_option_webwakeupwdb_webhook', '__return_empty_array' );
	add_filter( 'webwakeupwdb_rate_limit_max_attempts', static fn() => 999 ); // The suite may run several times in a few minutes.
	add_filter(
		'pre_option_webwakeupwdb_settings',
		static fn() => array(
			'enabled'                           => true,
			'cancel_subscription_on_withdrawal' => true,
			'send_pdf'                          => false,
			'merchant_email'                    => 'merchant@example.org',
		)
	);
	Settings::flush();
	add_filter(
		'pre_wp_mail',
		static function ( $result, $args ) use ( &$mail, &$accept ) {
			$mail[] = $args;
			return $accept;
		},
		999,
		2
	);
	add_filter(
		'webwakeupwdb_email_content',
		static function ( $email, $receipt ) use ( &$data ) {
			$data = $receipt;
			return $email;
		},
		10,
		2
	);
	add_action(
		'webwakeupwdb_receipt_sent',
		static function ( $uid ) use ( &$sent ) {
			$sent[] = $uid;
		}
	);
	add_filter(
		'schedule_event',
		static function ( $event ) use ( &$jobs ) {
			if ( LogRepository::RETRY_HOOK === $event->hook ) {
				$jobs[] = $event->args;
			}
			return $event;
		}
	);

	$services = Services::instance();
	$adapter  = $services->platforms->get( 'woocommerce' );
	$flow     = $services->withdrawal;
	$log      = new LogRepository();
	$api      = new RequestReader();
	$store    = new ReceiptStore();
	$products = array();
	foreach ( array( 'Book', 'Plan A', 'Plan B' ) as $name ) {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( '10' );
		$product->set_price( '10' );
		$product->save();
		$products[] = $product;
	}
	$create   = static function () use ( $products ) {
		$order = wc_create_order();
		$order->set_billing_country( 'IT' );
		$order->set_billing_email( 'buyer@example.org' );
		foreach ( $products as $index => $product ) {
			$order->add_product( $product, 0 === $index ? 3 : 1 );
		}
		$order->calculate_totals( false );
		$order->set_status( 'processing' );
		$order->save();
		return (string) $order->get_id();
	};
	$request  = static function ( $ref, $names = array(), $quantities = array() ) {
		return WithdrawalRequest::from_input(
			array(
				'name'        => 'Test Buyer',
				'email'       => 'buyer@example.org',
				'order_ref'   => $ref,
				'products'    => $names,
				'product_qty' => $quantities,
			)
		);
	};
	$withdraw = static function ( $ref, $statement, $changed = null ) use ( $flow, $adapter ) {
		$order = $adapter->get_order( $ref );
		$token = $flow->submit_statement( $adapter, $order, $statement );
		if ( is_wp_error( $token ) ) {
			throw new RuntimeException( esc_html( $token->get_error_message() ) );
		}
		$result = $flow->confirm( $adapter, $order, $changed ?? $statement, $token['request_uid'], $token['confirm_token'] );
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( esc_html( $result->get_error_message() ) );
		}
		return $result;
	};

	// Make the adapter reload order edits made outside it, as a new page load would.
	$reload = static function () use ( $adapter ) {
		$cache = new ReflectionProperty( $adapter, 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$cache->setAccessible( true );
		}
		$cache->setValue( $adapter, array() );
	};

	try {
		$ref   = $create();
		$items = array_values( wc_get_order( $ref )->get_items() );
		$a     = new WebWakeUpWdb_Test_Subscription( array( $items[1] ) );
		$b     = new WebWakeUpWdb_Test_Subscription( array( $items[2] ) );
		$GLOBALS['webwakeupwdb_test_subs'][ $ref ] = array(
			101 => $a,
			102 => $b,
		);
		$order                                     = $adapter->get_order( $ref );
		foreach ( array( '0', '-1', '1.5', 'bogus', null, array( 1 ) ) as $index => $bad ) {
			$invalid = $request( $ref, array( 'Book' ), array( 'Book' => $bad ) );
			$check( is_wp_error( $flow->submit_statement( $adapter, $order, $invalid ) ), 'Reject malformed quantity ' . $index );
		}
		$check( is_wp_error( $flow->submit_statement( $adapter, $order, $request( $ref, array( 'Unknown' ) ) ) ), 'Reject unknown product' );
		$changed        = $request( $ref, array( 'Plan B' ) );
		$changed->email = 'changed@example.org';
		$result         = $withdraw( $ref, $request( $ref, array( 'Book' ), array( 'Book' => '1' ) ), $changed );
		$uid            = $result['request_uid'];
		$detail         = $api->detail( $uid );
		$check( array( 'Book' => 1 ) === $detail['product_quantities'] && 'buyer@example.org' === $detail['consumer_email'], 'Confirm frozen quantity and email' );
		$check( 'active' === $a->get_status() && 'active' === $b->get_status(), 'Book leaves both contracts active' );
		$check( $result['receipt_sent'] && empty( $data['download_url'] ) && ! empty( $data['verify_url'] ), 'PDF disabled, verification available' );
		$check( $data['items'] === $data['products_selected'] && false !== strpos( $data['items'], 'Book × 1' ), 'One receipt scope' );
		foreach ( array( 'emails/admin-notification.php', 'emails/withdrawal-confirmation.php', 'pdf/receipt-pdf.php', 'emails/plain/webwakeupwdb-withdrawal-ack.php', 'emails/webwakeupwdb-withdrawal-ack.php' ) as $file ) {
			$args = $data;
			if ( false !== strpos( $file, 'webwakeupwdb-withdrawal-ack' ) ) {
				$args = array(
					'data'               => $data,
					'email'              => WC()->mailer()->get_emails()[ \WebWakeUpWdb\WithdrawalButton\Mail\WooAckEmail::CLASS_KEY ],
					'email_heading'      => 'Receipt',
					'additional_content' => '',
				);
			}
			$html = Template::render( $file, $args );
			$check( false !== strpos( $html, 'Book × 1' ) && false === strpos( $html, 'Plan A' ) && false === strpos( $html, 'Plan B' ), 'Selected quantity only in ' . $file );
		}
		$again = $flow->confirm( $adapter, $order, $changed, $uid, 'unused' );
		$check( $again['already'] && 1 === count( $sent ), 'Confirmation replay sends once' );
		$order = $adapter->get_order( $ref );
		$check( $services->applicability->decide( $order )->show && EligibleOrders::request_status_label( $adapter, $ref ), 'Status and button coexist' );
		$check( 2 === ( new WithdrawalScope( $adapter, $order ) )->choices()['Book']['qty'], 'Two books remain' );
		$next = $withdraw( $ref, $request( $ref, array( 'Book' ), array( 'Book' => 999 ) ) );
		$check( 2 === $api->detail( $next['request_uid'] )['product_quantities']['Book'], 'Cap to remaining units' );
		$check( is_wp_error( $flow->submit_statement( $adapter, $order, $request( $ref, array( 'Book' ) ) ) ), 'Reject exhausted line' );
		$next = $withdraw( $ref, $request( $ref, array( 'Plan A' ) ) );
		$check( 'cancelled' === $a->get_status() && 'active' === $b->get_status(), 'Cancel only selected contract' );
		$late = static fn() => new DateTimeImmutable( 'yesterday' );
		add_filter( 'webwakeupwdb_compute_deadline', $late );
		$last = $withdraw( $ref, $request( $ref ) );
		remove_filter( 'webwakeupwdb_compute_deadline', $late );
		$event   = $log->find( $last['request_uid'], 'subscription_cancelled' );
		$outcome = json_decode( $event['payload_json'], true );
		$check( 'pending-cancel' === $b->get_status() && 'pending-cancel' === $outcome['result'] && '102' === $outcome['subscription_ref'], 'Late remaining contract stops at term end' );
		$check( ! $services->applicability->decide( $order )->show && is_wp_error( $flow->submit_statement( $adapter, $order, $request( $ref ) ) ), 'Exhausted order blocked' );

		// A line added between the two steps is not part of what the consumer withdrew from.
		$edited = $create();
		$order  = $adapter->get_order( $edited );
		$whole  = $request( $edited );
		$token  = $flow->submit_statement( $adapter, $order, $whole );
		$native = wc_get_order( $edited );
		$native->add_product( $products[1], 1 );
		$native->save();
		$adapter->flush();
		$check( is_wp_error( $flow->confirm( $adapter, $adapter->get_order( $edited ), $whole, $token['request_uid'], $token['confirm_token'] ) ) && ! $log->find( $token['request_uid'], 'confirmed' ), 'An order edited after the statement needs a new one' );

		// Another connection is confirming the same order: nothing is recorded twice.
		$token  = $flow->submit_statement( $adapter, $adapter->get_order( $edited ), $whole );
		$second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name   = 'webwakeupwdb_' . md5( DB_NAME . '|' . $GLOBALS['wpdb']->prefix . '|woocommerce|' . $edited );
		$second->get_var( $second->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		$busy = $flow->confirm( $adapter, $adapter->get_order( $edited ), $whole, $token['request_uid'], $token['confirm_token'] );
		$check( is_wp_error( $busy ) && 'webwakeupwdb_busy' === $busy->get_error_code() && ! $log->find( $token['request_uid'], 'confirmed' ), 'A confirmation waits for the one in progress' );
		$second->close();
		$done = $flow->confirm( $adapter, $adapter->get_order( $edited ), $whole, $token['request_uid'], $token['confirm_token'] );
		$check( ! is_wp_error( $done ) && ! $done['already'], 'The confirmation goes through once the order is free' );

		// A selected line replaced by another product with the same name is not what the consumer chose.
		$swap   = $create();
		$pick   = $request( $swap, array( 'Plan A' ) );
		$stale  = $adapter->get_order( $swap );
		$token  = $flow->submit_statement( $adapter, $stale, $pick );
		$native = wc_get_order( $swap );
		foreach ( $native->get_items() as $id => $line ) {
			if ( 'Plan A' === $line->get_name() ) {
				$native->remove_item( $id );
			}
		}
		$twin = new WC_Product_Simple();
		$twin->set_name( 'Plan A' );
		$twin->set_regular_price( '90' );
		$twin->save();
		$native->add_product( $twin, 1 );
		$native->save();
		// The caller read the order before the edit, as a request waiting for the lock does.
		$check( is_wp_error( $flow->confirm( $adapter, $stale, $pick, $token['request_uid'], $token['confirm_token'] ) ) && ! $log->find( $token['request_uid'], 'confirmed' ), 'A replaced line needs a new statement, even for a caller holding the old order' );

		// The merchant excludes everything between the two steps: the products listed to explain it cannot be confirmed.
		$shut  = $create();
		$pick  = $request( $shut, array( 'Plan A' ) );
		$token = $flow->submit_statement( $adapter, $adapter->get_order( $shut ), $pick );
		$rules = static fn() => array( 'by_reason' => array( '59_c' => array( 'products' => array_map( static fn( $product ) => $product->get_id(), $products ) ) ) );
		add_filter( 'pre_option_webwakeupwdb_exclusions', $rules );
		Settings::flush();
		$closed = $flow->confirm( $adapter, $adapter->get_order( $shut ), $pick, $token['request_uid'], $token['confirm_token'] );
		$check( ! $services->applicability->decide( $adapter->get_order( $shut ) )->show && is_wp_error( $closed ) && ! $log->find( $token['request_uid'], 'confirmed' ), 'An order that became exempt cannot be confirmed' );
		remove_filter( 'pre_option_webwakeupwdb_exclusions', $rules );
		Settings::flush();
		$check( ! is_wp_error( $flow->confirm( $adapter, $adapter->get_order( $shut ), $pick, $token['request_uid'], $token['confirm_token'] ) ), 'The same statement is confirmed once the products are covered again' );

		// A listener that confirms again while the first confirmation is being stored.
		$loop  = $create();
		$pick  = $request( $loop );
		$token = $flow->submit_statement( $adapter, $adapter->get_order( $loop ), $pick );
		$go    = static fn() => $flow->confirm( $adapter, $adapter->get_order( $loop ), $pick, $token['request_uid'], $token['confirm_token'] );
		$count = static fn( $ref ) => count( array_filter( $log->for_order( 'woocommerce', $ref ), static fn( $row ) => 'confirmed' === $row['event'] ) );
		$inner = null;
		$again = static function ( $id, $event ) use ( &$inner, $go ) {
			if ( 'confirmed' === $event && null === $inner ) {
				$inner = $go();
			}
		};
		add_action( 'webwakeupwdb_log_written', $again, 10, 2 );
		$outer = $go();
		remove_action( 'webwakeupwdb_log_written', $again, 10 );
		$check( is_wp_error( $inner ) && 'webwakeupwdb_busy' === $inner->get_error_code() && ! $outer['already'] && 1 === $count( $loop ) && 1 === array_count_values( $sent )[ $token['request_uid'] ], 'A confirmation started from within another one is refused' );

		// The server stops between the evidence row and the order state: a later attempt finishes the same withdrawal.
		$loop  = $create();
		$pick  = $request( $loop, array( 'Book' ), array( 'Book' => 1 ) );
		$token = $flow->submit_statement( $adapter, $adapter->get_order( $loop ), $pick );
		$stop  = static function ( $id, $event ) {
			if ( 'confirmed' === $event ) {
				throw new RuntimeException( 'stop' );
			}
		};
		add_action( 'webwakeupwdb_log_written', $stop, 10, 2 );
		$halted = false;
		try {
			$go = static fn() => $flow->confirm( $adapter, $adapter->get_order( $loop ), $pick, $token['request_uid'], $token['confirm_token'] );
			$go();
		} catch ( RuntimeException $error ) {
			$halted = 'stop' === $error->getMessage();
		}
		remove_action( 'webwakeupwdb_log_written', $stop, 10 );
		$early = $go();
		$check( $halted && is_wp_error( $early ) && 'webwakeupwdb_busy' === $early->get_error_code() && ! in_array( $token['request_uid'], $sent, true ), 'Right after the interruption the customer is asked to wait' );
		$row = $log->find( $token['request_uid'], 'confirmed' );
		$GLOBALS['wpdb']->update( LogTable::name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ), array( 'id' => $row['id'] ) );
		// Until the state is stored; the receipt writes its own evidence afterwards.
		$locks  = array();
		$stored = false;
		$watch  = static function ( $sql ) use ( &$locks, &$stored ) {
			$stored = $stored || false !== strpos( $sql, 'confirmed_uid' ) && 0 !== stripos( ltrim( $sql ), 'SELECT' );
			if ( ! $stored && false !== strpos( $sql, 'GET_LOCK' ) ) {
				$locks[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		$late = $go();
		remove_filter( 'query', $watch );
		$GLOBALS['wpdb']->update( LogTable::name(), array( 'created_at' => $row['created_at'] ), array( 'id' => $row['id'] ) );
		$left = new WithdrawalScope( $adapter, $adapter->get_order( $loop ) );
		$check( ! is_wp_error( $late ) && ! $late['already'] && (int) $row['id'] === $late['log_id'] && 1 === $count( $loop ) && 1 === array_count_values( $sent )[ $token['request_uid'] ] && 2 === $left->choices()['Book']['qty'], 'An interrupted confirmation is finished once, receipt included' );
		$check( $stored && 1 === count( $locks ), 'Finishing it takes the lock of the order only, which a second lock would drop on old databases' );

		// Interrupts a confirmation after its evidence, then finishes it two minutes later with another request.
		$resume = static function ( $ref, $first, $second, $legacy ) use ( $flow, $adapter, $log, $stop ) {
			$token = $flow->submit_statement( $adapter, $adapter->get_order( $ref ), $first );
			if ( $legacy ) {
				$pending = $adapter->get_meta( $ref, 'pending' );
				unset( $pending['statement'], $pending['lines'] );
				$adapter->set_meta( $ref, 'pending', $pending );
			}
			add_action( 'webwakeupwdb_log_written', $stop, 10, 2 );
			try {
				$flow->confirm( $adapter, $adapter->get_order( $ref ), $first, $token['request_uid'], $token['confirm_token'] );
			} catch ( RuntimeException $error ) {
				unset( $error );
			}
			remove_action( 'webwakeupwdb_log_written', $stop, 10 );
			$row = $log->find( $token['request_uid'], 'confirmed' );
			$GLOBALS['wpdb']->update( LogTable::name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ), array( 'id' => $row['id'] ) );
			$done = $flow->confirm( $adapter, $adapter->get_order( $ref ), $second, $token['request_uid'], $token['confirm_token'] );
			$GLOBALS['wpdb']->update( LogTable::name(), array( 'created_at' => $row['created_at'] ), array( 'id' => $row['id'] ) );
			return $done;
		};
		$books = static fn( $ref, $qty ) => $request( $ref, array( 'Book' ), array( 'Book' => $qty ) );

		// A statement of 1.4.2, whose pending record holds no snapshot, and another quantity at the second attempt.
		$loop = $create();
		$seen = null;
		$note = static function ( $uid, $order, $statement ) use ( &$seen ) {
			$seen = $statement->product_quantities;
		};
		add_action( 'webwakeupwdb_withdrawal_confirmed', $note, 1, 3 );
		$late = $resume( $loop, $books( $loop, 1 ), $books( $loop, 2 ), true );
		remove_action( 'webwakeupwdb_withdrawal_confirmed', $note, 1 );
		$check( ! is_wp_error( $late ) && array( 'Book' => 1 ) === $adapter->get_meta( $loop, 'withdrawn' ) && array( 'Book' => 1 ) === $seen, 'The recorded quantity counts, not the one of the second attempt' );

		// An order of 1.4.2 without stored totals: they are rebuilt from the log, which already holds the interrupted row.
		$loop = $create();
		$withdraw( $loop, $books( $loop, 1 ) );
		$adapter->set_meta( $loop, 'withdrawn', '' );
		$late = $resume( $loop, $books( $loop, 1 ), $books( $loop, 1 ), false );
		$left = new WithdrawalScope( $adapter, $adapter->get_order( $loop ) );
		$check( ! is_wp_error( $late ) && array( 'Book' => 2 ) === $adapter->get_meta( $loop, 'withdrawn' ) && 1 === $left->choices()['Book']['qty'], 'Rebuilt totals count the interrupted confirmation once' );

		// The order is deleted while a caller still holds it.
		$gone  = $create();
		$pick  = $request( $gone );
		$stale = $adapter->get_order( $gone );
		$token = $flow->submit_statement( $adapter, $stale, $pick );
		wc_get_order( $gone )->delete( true );
		$check( is_wp_error( $flow->confirm( $adapter, $stale, $pick, $token['request_uid'], $token['confirm_token'] ) ) && ! $log->find( $token['request_uid'], 'confirmed' ), 'A deleted order cannot be confirmed' );

		// After a switch the contract holds a product this order never sold: its period is unknown.
		$moved    = $create();
		$foreign  = new WC_Order_Item_Product();
		$foreign->set_product_id( $twin->get_id() );
		$foreign->set_quantity( 1 );
		$switched = new WebWakeUpWdb_Test_Subscription( array( $foreign ) );
		$GLOBALS['webwakeupwdb_test_subs'][ $moved ] = array( 401 => $switched );
		$done  = $withdraw( $moved, $request( $moved ) );
		$event = json_decode( $log->find( $done['request_uid'], 'subscription_cancelled' )['payload_json'], true );
		$check( 'active' === $switched->get_status() && 'manual' === $event['result'], 'A contract that cannot be matched is left to the merchant' );

		$other = $create();
		$one   = new WebWakeUpWdb_Test_Subscription( array( $items[1] ) );
		$two   = new WebWakeUpWdb_Test_Subscription( array( $items[1] ) );
		$GLOBALS['webwakeupwdb_test_subs'][ $other ] = array(
			201 => $one,
			202 => $two,
		);
		$withdraw( $other, $request( $other, array( 'Plan A' ) ) );
		$check( 'active' === $one->get_status() && 'active' === $two->get_status(), 'Ambiguous match changes nothing' );
		$whole                                       = $create();
		$GLOBALS['webwakeupwdb_test_subs'][ $whole ] = $GLOBALS['webwakeupwdb_test_subs'][ $other ];
		$withdraw( $whole, $request( $whole ) );
		$events = array_filter( $log->for_order( 'woocommerce', $whole ), static fn( $row ) => 'subscription_cancelled' === $row['event'] );
		$check( 'cancelled' === $one->get_status() && 'cancelled' === $two->get_status() && 2 === count( $events ), 'Whole order changes and logs both contracts' );

		// Goods completed long ago, no delivery date: never called late, but the merchant is told to check.
		$goods = $create();
		$box   = new WebWakeUpWdb_Test_Subscription( array( $items[1] ) );
		$GLOBALS['webwakeupwdb_test_subs'][ $goods ] = array( 301 => $box );
		$native                                      = wc_get_order( $goods );
		$native->set_status( 'completed' );
		$native->set_date_completed( time() - 40 * DAY_IN_SECONDS );
		$native->save();
		$reload();
		$checked = $withdraw( $goods, $request( $goods ) );
		$row     = json_decode( $log->find( $checked['request_uid'], 'confirmed' )['payload_json'], true );
		$check( true === $row['within_window'] && true === $row['check_delivery'], 'Old goods order asks for the delivery date instead of being called late' );
		$check( false !== strpos( Template::render( 'emails/admin-notification.php', $data ), 'Check the delivery date' ), 'Merchant email asks to check the delivery date' );
		$check( 'pending-cancel' === $box->get_status(), 'Period probably over: renewals stop, access is not cut' );

		$key = 'test-' . wp_generate_uuid4();
		add_option( 'webwakeupwdb_evidence_' . $key, array( 'event' => 'test' ), '', false );
		LogRepository::requeue();
		$check( (bool) wp_next_scheduled( LogRepository::RETRY_HOOK, array( $key ) ), 'A waiting evidence write without its event is scheduled again' );
		wp_clear_scheduled_hook( LogRepository::RETRY_HOOK, array( $key ) );
		delete_option( 'webwakeupwdb_evidence_' . $key );

		$old = $create();
		wc_get_order( $old )->update_status( 'wb-requested' );
		$reload();
		$check( ! $services->applicability->decide( $adapter->get_order( $old ) )->show, 'Legacy requested order with no lines is closed' );
		$old       = $create();
		$statement = $request( $old, array( 'Book' ) );
		$token     = $flow->submit_statement( $adapter, $adapter->get_order( $old ), $statement );
		$pending   = $adapter->get_meta( $old, 'pending' );
		unset( $pending['statement'], $pending['lines'] ); // As 1.4.2 stored it.
		$adapter->set_meta( $old, 'pending', $pending );
		$legacy = $flow->confirm( $adapter, $adapter->get_order( $old ), $request( $old, array( 'Plan A' ) ), $token['request_uid'], $token['confirm_token'] );
		$check( array( 'Plan A' ) === $api->detail( $legacy['request_uid'] )['products'], 'Old pending record accepts validated confirmation fields' );

		foreach ( array(
			'partially_refunded' => 5,
			'refunded'           => 45,
		) as $status => $amount ) {
			$refund = wc_create_refund(
				array(
					'order_id'       => (int) $old,
					'amount'         => $amount,
					'refund_payment' => false,
				)
			);
			$check( ! is_wp_error( $refund ) && $status === $api->detail( $legacy['request_uid'] )['status'], 'Cumulative refund API ' . $status );
			$list = $api->list( array( 'status' => $status ), 1, 100 );
			$check( in_array( $legacy['request_uid'], array_column( $list['rows'], 'request_uid' ), true ), 'Status filter ' . $status );
			$check( ( 'refunded' !== $status ) === $services->applicability->decide( $adapter->get_order( $old ) )->show, 'Button eligibility ' . $status );
		}

		$path = $store->save( $uid, "%PDF-1.4\nTest receipt\n%%EOF" );
		$check( '' !== $path && $store->exists( $uid ), 'Store PDF fixture' );
		$items[0]->set_name( 'Renamed' );
		$items[0]->save();
		$reload();
		$plain  = static fn() => 'https://example.org/?rest_route=/receipt';
		add_filter( 'rest_url', $plain );
		$resent = ( new ConfirmationDispatcher() )->resend( $uid );
		remove_filter( 'rest_url', $plain );
		$check( $resent && 'Book × 1' === $data['items'], 'Resend uses original quantity and product name' );
		$check( '' !== $path && md5( "%PDF-1.4\nTest receipt\n%%EOF" ) === md5_file( $path ) && in_array( $path, end( $mail )['attachments'], true ), 'Resend reuses original PDF bytes' );
		parse_str( wp_parse_url( $data['download_url'], PHP_URL_QUERY ), $query );
		$check( isset( $query['rest_route'], $query['t'] ), 'Plain REST permalink keeps route and token' );
		$pretty = static fn() => 'https://example.org/wp-json/receipt';
		add_filter( 'rest_url', $pretty );
		( new ConfirmationDispatcher() )->resend( $uid );
		remove_filter( 'rest_url', $pretty );
		$check( 0 === strpos( $data['download_url'], 'https://example.org/wp-json/receipt?t=' ), 'Pretty permalink gets a single token query' );

		// Legacy and non-WooCommerce states need no extra plugins for these adapter checks.
		foreach ( array( new EddAdapter(), new FluentCartAdapter() ) as $source ) {
			$cache = new ReflectionProperty( $source, 'cache' );
			if ( PHP_VERSION_ID < 80100 ) {
				$cache->setAccessible( true );
			}
			$field = 'edd' === $source->key() ? 'status' : 'payment_status';
			$cache->setValue(
				$source,
				array(
					'1' => (object) array( $field => 'partially_refunded' ),
					'2' => (object) array( $field => 'refunded' ),
				)
			);
			$check( $source->is_partially_refunded( '1' ) && ! $source->is_refunded( '1' ) && $source->is_refunded( '2' ), $source->key() . ' distinguishes partial and full refunds' );
		}
		$check( 'paid' === FluentCartAdapter::eligible_status( 'pending', 'partially_refunded' ), 'Partially refunded FluentCart payment remains eligible' );

		$rest_ref = $create();
		$route    = new WithdrawalRoute();
		$http     = new WP_REST_Request( 'POST' );
		$http->set_param( 'key', wc_get_order( $rest_ref )->get_order_key() );
		$http->set_param( 'order_ref', $rest_ref );
		$http->set_param( 'name', 'REST Buyer' );
		$http->set_param( 'products', array( 'Book' ) );
		$http->set_param( 'product_qty', array( 'Book' => '1' ) );
		$start = $route->statement( $http )->get_data()['data'];
		$http->set_param( 'request_uid', $start['request_uid'] );
		$http->set_param( 'confirm_token', $start['confirm_token'] );
		$http->set_param( 'product_qty', array( 'Book' => 3 ) );
		$http->set_param( 'name', '' );
		$finish = $route->confirm( $http )->get_data()['data'];
		$check( $finish['receipt_sent'] && 1 === $api->detail( $finish['request_uid'] )['product_quantities']['Book'], 'REST confirmation keeps the original quantity and accepts missing repeated fields' );
		$adapter->set_meta( $rest_ref, 'withdrawn', '' );
		$remaining = new WithdrawalScope( $adapter, $adapter->get_order( $rest_ref ) );
		$check( 2 === $remaining->choices()['Book']['qty'], 'Legacy partial evidence restores remaining units' );

		$failed_ref = $create();
		$accept     = false;
		$failed     = $withdraw( $failed_ref, $request( $failed_ref ) );
		$failed_uid = $failed['request_uid'];
		$check( ! $failed['receipt_sent'] && $log->find( $failed_uid, 'receipt_failed' ) && ! $log->find( $failed_uid, 'receipt_sent' ) && ! in_array( $failed_uid, $sent, true ), 'Rejected mail logs only failure and fires no success action' );
		$args = array( $failed_uid, 'woocommerce', $failed_ref, 1 );
		$check( (bool) wp_next_scheduled( ConfirmationDispatcher::RETRY_HOOK, $args ), 'Receipt retry queued' );
		wp_clear_scheduled_hook( ConfirmationDispatcher::RETRY_HOOK, $args );
		$accept = true;
		do_action( 'webwakeupwdb_retry_receipt', ...$args );
		do_action( 'webwakeupwdb_retry_receipt', ...$args );
		$check( $log->find( $failed_uid, 'receipt_sent' ) && 1 === array_count_values( $sent )[ $failed_uid ], 'Successful delivery retry is idempotent' );

		$accept  = false;
		$limited = $create();
		$failure = $withdraw( $limited, $request( $limited ) );
		for ( $attempt = 1; $attempt <= 4; ++$attempt ) {
			$args = array( $failure['request_uid'], 'woocommerce', $limited, $attempt );
			$check( ( $attempt <= 3 ) === (bool) wp_next_scheduled( ConfirmationDispatcher::RETRY_HOOK, $args ), 'Bounded retry schedule ' . $attempt );
			wp_clear_scheduled_hook( ConfirmationDispatcher::RETRY_HOOK, $args );
			if ( $attempt <= 3 ) {
				do_action( 'webwakeupwdb_retry_receipt', ...$args );
			}
		}
		$accept = true;

		foreach ( array( 'lock', 'insert' ) as $mode ) {
			$jobs  = array();
			$ref   = $create();
			$block = static function ( $sql ) use ( $mode ) {
				if ( 'lock' === $mode && false !== strpos( $sql, "GET_LOCK('" . \WebWakeUpWdb\WithdrawalButton\Storage\LogRepository::lock_name() . "'" ) ) {
					return 'SELECT 0';
				}
				if ( 'insert' === $mode && 0 === strpos( $sql, 'INSERT INTO `' . LogTable::name() . '`' ) ) {
					return ''; // wpdb returns false for an empty filtered query.
				}
				return $sql;
			};
			add_filter( 'query', $block );
			$result = $withdraw( $ref, $request( $ref, array( 'Book' ) ) );
			remove_filter( 'query', $block );
			$uid    = $result['request_uid'];
			$backup = $adapter->get_meta( $ref, 'recovery_' . $uid );
			$check( 0 === $result['log_id'] && ! empty( $backup['statement'] ) && $result['receipt_sent'], $mode . ' failure retains the accepted statement' );
			$check( empty( $data['row_hash'] ) && empty( $data['verify_url'] ) && get_transient( 'webwakeupwdb_evidence_failed' ), $mode . ' failure suppresses verification and alerts merchant' );
			$check( 3 === count( $jobs ), $mode . ' failure queues statement, confirmation and receipt' );
			$check( false === strpos( Template::render( 'pdf/receipt-pdf.php', $data ), 'Tamper-evidence' ) && false === strpos( Template::render( 'emails/admin-notification.php', $data ), 'immutable log' ), $mode . ' failure renders no evidence claims' );
			$count = count( $mail );
			foreach ( $jobs as $args ) {
				wp_clear_scheduled_hook( LogRepository::RETRY_HOOK, $args );
				do_action( 'webwakeupwdb_retry_evidence', ...$args );
				do_action( 'webwakeupwdb_retry_evidence', ...$args );
			}
			$rows = $log->for_order( 'woocommerce', $ref );
			$check( 3 === count( $rows ) && count( $mail ) === $count, $mode . ' recovery writes each row once without repeating mail' );
			$check( $result['submitted_at'] === $api->detail( $uid )['submitted_at'] && $log->verify_row( $log->find( $uid, 'confirmed' ) ), $mode . ' recovery preserves submission time and verifies' );
		}
	} catch ( Throwable $error ) {
		$check( false, $error->getMessage() . ' at line ' . $error->getLine() );
	}
	exit( $failures ? 1 : 0 );
} )();
