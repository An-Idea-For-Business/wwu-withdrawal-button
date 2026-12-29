<?php
/**
 * Real WooCommerce Subscriptions check: wp eval-file tests/integration/subscriptions.php
 *
 * Disposable WordPress with WooCommerce, WooCommerce Subscriptions and this plugin active.
 * Creates orders, subscriptions and permanent evidence rows. withdrawal-flow.php covers the
 * same rules with a double; this one proves them against the plugin stores really run.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

use WebWakeUpWdb\WithdrawalButton\Core\Services;
use WebWakeUpWdb\WithdrawalButton\Core\Settings;
use WebWakeUpWdb\WithdrawalButton\Domain\WithdrawalRequest;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( '1' !== getenv( 'WWU_WB_INTEGRATION' ) ) {
	echo "Refusing to run: these tests write to the store. Set WWU_WB_INTEGRATION=1 in a disposable WordPress.\n";
	exit( 2 );
}
if ( ! function_exists( 'wcs_create_subscription' ) || ! class_exists( Services::class ) ) {
	echo "FAIL Activate WooCommerce, WooCommerce Subscriptions and WWU.\n";
	exit( 1 );
}

( static function () {
	$failures = 0;
	$check    = static function ( $ok, $label, $detail = '' ) use ( &$failures ) {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . esc_html( $label . ( $ok || '' === $detail ? '' : ' :: ' . $detail ) ) . "\n";
		if ( ! $ok ) {
			++$failures;
		}
	};

	add_filter( 'pre_wp_mail', '__return_true', 999 );
	add_filter( 'pre_option_webwakeupwdb_timestamp', static fn() => array( 'provider' => 'none' ) );
	add_filter( 'pre_option_webwakeupwdb_webhook', '__return_empty_array' );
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

	$adapter = Services::instance()->platforms->get( 'woocommerce' );
	$flow    = Services::instance()->withdrawal;
	$log     = new LogRepository();
	$user    = username_exists( 'wwu-buyer' );
	$user    = $user ? $user : wp_create_user( 'wwu-buyer', wp_generate_password(), 'buyer@example.org' );

	$simple = static function ( $name, $class = 'WC_Product_Simple' ) {
		$product = new $class();
		$product->set_name( $name );
		$product->set_virtual( 'WC_Product_Simple' !== $class );
		$product->set_regular_price( '10' );
		$product->set_price( '10' );
		$product->update_meta_data( '_subscription_price', '10' );
		$product->update_meta_data( '_subscription_period', 'month' );
		$product->update_meta_data( '_subscription_period_interval', '1' );
		$product->save();
		return wc_get_product( $product->get_id() );
	};
	$book   = $simple( 'Book' );
	$club   = $simple( 'Club', 'WC_Product_Subscription' );
	$gym    = $simple( 'Gym', 'WC_Product_Subscription' );

	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Plan' );
	$attribute->set_options( array( 'Monthly', 'Yearly' ) );
	$attribute->set_variation( true );
	$parent = new WC_Product_Variable_Subscription();
	$parent->set_name( 'Studio' );
	$parent->set_attributes( array( $attribute ) );
	$parent->save();
	$plans = array();
	foreach ( array( 'Monthly', 'Yearly' ) as $plan ) {
		$variation = new WC_Product_Subscription_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'plan' => $plan ) );
		$variation->set_virtual( true );
		$variation->set_regular_price( '10' );
		$variation->set_price( '10' );
		$variation->save();
		$plans[ $plan ] = wc_get_product( $variation->get_id() );
	}

	/*
	 * One paid order with the given products and one subscription per group of
	 * subscription products. The next payment is one month away: that is the prepaid term.
	 */
	$create = static function ( array $products, array $groups ) use ( $user ) {
		$order = wc_create_order( array( 'customer_id' => $user ) );
		$order->set_billing_country( 'IT' );
		$order->set_billing_email( 'buyer@example.org' );
		foreach ( $products as $product ) {
			$order->add_product( $product, 1 );
		}
		$order->calculate_totals( false );
		$order->save();
		$subs = array();
		foreach ( $groups as $group ) {
			$sub = wcs_create_subscription(
				array(
					'order_id'         => $order->get_id(),
					'customer_id'      => $user,
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'status'           => 'pending',
				)
			);
			if ( is_wp_error( $sub ) ) {
				throw new RuntimeException( esc_html( $sub->get_error_message() ) );
			}
			foreach ( $group as $product ) {
				$sub->add_product( $product, 1 );
			}
			$sub->calculate_totals( false );
			$sub->set_requires_manual_renewal( true );
			$sub->save();
			$subs[] = $sub->get_id();
		}
		$order->payment_complete();
		foreach ( $subs as $id ) {
			$sub = wcs_get_subscription( $id );
			$sub->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + MONTH_IN_SECONDS ) ) );
			if ( ! $sub->has_status( 'active' ) ) {
				$sub->update_status( 'active' );
			}
		}
		return array( (string) $order->get_id(), $subs );
	};
	$withdraw = static function ( $ref, array $names = array() ) use ( $adapter, $flow ) {
		$order   = $adapter->get_order( $ref );
		$request = WithdrawalRequest::from_input(
			array(
				'name'      => 'Test Buyer',
				'email'     => 'buyer@example.org',
				'order_ref' => $ref,
				'products'  => $names,
			)
		);
		$token   = $flow->submit_statement( $adapter, $order, $request );
		$result  = is_wp_error( $token ) ? $token : $flow->confirm( $adapter, $order, $request, $token['request_uid'], $token['confirm_token'] );
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( esc_html( $result->get_error_message() ) );
		}
		return $result['request_uid'];
	};
	$status  = static fn( $id ) => wcs_get_subscription( $id )->get_status();
	$results = static function ( $ref ) use ( $log ) {
		$found = array();
		foreach ( $log->for_order( 'woocommerce', $ref ) as $row ) {
			if ( 'subscription_cancelled' === $row['event'] ) {
				$payload                               = json_decode( $row['payload_json'], true );
				$found[ $payload['subscription_ref'] ] = $payload['result'];
			}
		}
		return $found;
	};

	try {
		list( $ref, $subs ) = $create( array( $book, $club ), array( array( $club ) ) );
		$check( 'active' === $status( $subs[0] ), 'Fixture: the subscription is active', $status( $subs[0] ) );
		$withdraw( $ref, array( 'Book' ) );
		$check( 'active' === $status( $subs[0] ) && array() === $results( $ref ), 'Withdrawing a book leaves the subscription active', $status( $subs[0] ) . ' ' . wp_json_encode( $results( $ref ) ) );
		$withdraw( $ref, array( 'Club' ) );
		$check( 'cancelled' === $status( $subs[0] ) && array( $subs[0] => 'cancelled' ) === $results( $ref ), 'Withdrawing the subscription cancels it', $status( $subs[0] ) . ' ' . wp_json_encode( $results( $ref ) ) );
		$check( 0 === (int) wcs_get_subscription( $subs[0] )->get_time( 'next_payment' ), 'No renewal is left after the cancellation' );

		list( $ref, $subs ) = $create( array( $plans['Monthly'], $plans['Yearly'], $book ), array( array( $plans['Monthly'] ), array( $plans['Yearly'] ) ) );
		$names              = wp_list_pluck( $adapter->get_order( $ref )->items, 'name' );
		$withdraw( $ref, array( $names[1] ) );
		$check( 'active' === $status( $subs[0] ) && 'cancelled' === $status( $subs[1] ), 'Only the withdrawn variation is cancelled', $names[1] . ': ' . $status( $subs[0] ) . '/' . $status( $subs[1] ) );

		list( $ref, $subs ) = $create( array( $plans['Monthly'] ), array( array( $plans['Monthly'] ) ) );
		$withdraw( $ref );
		$check( 'cancelled' === $status( $subs[0] ), 'Whole order with a variation cancels its subscription', $status( $subs[0] ) );

		list( $ref, $subs ) = $create( array( $club, $gym ), array( array( $club, $gym ) ) );
		$withdraw( $ref, array( 'Club' ) );
		$check( 'active' === $status( $subs[0] ) && array( $subs[0] => 'manual' ) === $results( $ref ), 'Half of a grouped subscription is left to the merchant', $status( $subs[0] ) . ' ' . wp_json_encode( $results( $ref ) ) );

		list( $ref, $subs ) = $create( array( $club, $gym ), array( array( $club, $gym ) ) );
		$withdraw( $ref, array( 'Club', 'Gym' ) );
		$check( 'cancelled' === $status( $subs[0] ), 'A grouped subscription withdrawn in full is cancelled', $status( $subs[0] ) );

		$late = static fn() => new DateTimeImmutable( 'yesterday' );
		add_filter( 'webwakeupwdb_compute_deadline', $late );
		list( $ref, $subs ) = $create( array( $club ), array( array( $club ) ) );
		$paid_until         = wcs_get_subscription( $subs[0] )->get_time( 'next_payment' );
		$withdraw( $ref );
		remove_filter( 'webwakeupwdb_compute_deadline', $late );
		$sub = wcs_get_subscription( $subs[0] );
		$check( 'pending-cancel' === $sub->get_status() && array( $subs[0] => 'pending-cancel' ) === $results( $ref ), 'A late request stops the renewals', $sub->get_status() . ' ' . wp_json_encode( $results( $ref ) ) );
		$check( $paid_until === $sub->get_time( 'end' ) && 0 === (int) $sub->get_time( 'next_payment' ), 'A late request keeps access until the end of the paid period', $paid_until . ' / ' . $sub->get_time( 'end' ) );

		list( $ref, $subs ) = $create( array( $club ), array( array( $club ) ) );
		wcs_get_subscription( $subs[0] )->update_status( 'cancelled' );
		$withdraw( $ref );
		$check( 'cancelled' === $status( $subs[0] ), 'An already cancelled subscription raises no error', wp_json_encode( $results( $ref ) ) );

		$check( 0 === $log->verify_chain(), 'The evidence chain is intact' );
	} catch ( Throwable $error ) {
		$check( false, $error->getMessage() . ' at ' . basename( $error->getFile() ) . ':' . $error->getLine() );
	}
	exit( $failures ? 1 : 0 );
} )();
