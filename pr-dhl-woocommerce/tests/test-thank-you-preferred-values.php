<?php
/**
 * Standalone tests for the DHL preferred service rows on the order received page and in emails.
 *
 * Exercises PR_DHL_Front_End_Paket::display_dhl_preferred_free_services_values() with the
 * values the block and the classic checkout save, without a WordPress bootstrap. WC(),
 * PR_DHL() and the few WordPress functions the class touches are stubbed below.
 *
 * Run: php tests/test-thank-you-preferred-values.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = null ) {
			return $text;
		}
	}
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
	}

	$pr_dhl_test_date_format = 'F j, Y';

	if ( ! function_exists( 'wc_date_format' ) ) {
		function wc_date_format() {
			global $pr_dhl_test_date_format;
			return $pr_dhl_test_date_format;
		}
	}
	if ( ! function_exists( 'wp_date' ) ) {
		/**
		 * Like WordPress' wp_date() without translated month and day names.
		 */
		function wp_date( $format, $timestamp = null, $timezone = null ) {
			$date = new DateTime( '@' . $timestamp );
			$date->setTimezone( $timezone ? $timezone : new DateTimeZone( 'UTC' ) );
			return $date->format( $format );
		}
	}

	$pr_dhl_test_label_items = array();

	class PR_DHL_Test_Order {
		public function get_id() {
			return 101;
		}
	}

	class PR_DHL_Test_WC_Order {
		public function get_dhl_label_items( $order_id ) {
			global $pr_dhl_test_label_items;
			return $pr_dhl_test_label_items;
		}
	}

	class PR_DHL_Test_Plugin {
		public function get_shipping_dhl_settings() {
			return array(
				'dhl_preferred_day'       => 'yes',
				'dhl_preferred_location'  => 'yes',
				'dhl_preferred_neighbour' => 'yes',
			);
		}

		public function get_pr_dhl_wc_order() {
			return new PR_DHL_Test_WC_Order();
		}
	}

	class PR_DHL_Test_Session {
		public function get( $key ) {
			return null;
		}
	}

	class PR_DHL_Test_WC {
		public $session;
	}

	if ( ! function_exists( 'PR_DHL' ) ) {
		function PR_DHL() {
			return new PR_DHL_Test_Plugin();
		}
	}
	if ( ! function_exists( 'WC' ) ) {
		function WC() {
			$wc          = new PR_DHL_Test_WC();
			$wc->session = new PR_DHL_Test_Session();
			return $wc;
		}
	}

	require __DIR__ . '/../includes/front-end/class-pr-dhl-front-end-paket.php';
	require __DIR__ . '/../includes/abstract-pr-dhl-wc-order.php';
	require __DIR__ . '/../includes/class-pr-dhl-wc-order-paket.php';

	$failures = 0;

	function pr_dhl_assert( $label, $got, $want ) {
		global $failures;
		if ( $got === $want ) {
			echo "PASS: {$label}\n";
			return;
		}
		++$failures;
		echo "FAIL: {$label}\n";
		echo '      want: ' . var_export( $want, true ) . "\n";
		echo '      got:  ' . var_export( $got, true ) . "\n";
	}

	/**
	 * The DHL rows added to the order totals for the given saved label items, as label => value.
	 *
	 * @param array $label_items The items saved on the order.
	 *
	 * @return array
	 */
	function pr_dhl_rows( array $label_items ) {
		global $pr_dhl_test_label_items;
		$pr_dhl_test_label_items = $label_items;

		$totals = array(
			'cart_subtotal'  => array( 'label' => 'Subtotal:', 'value' => '10' ),
			'payment_method' => array( 'label' => 'Payment method:', 'value' => 'Bank' ),
			'order_total'    => array( 'label' => 'Total:', 'value' => '10' ),
		);
		$rows   = ( new PR_DHL_Front_End_Paket() )->display_dhl_preferred_free_services_values( $totals, new PR_DHL_Test_Order() );

		$dhl = array();
		foreach ( array_diff_key( $rows, $totals ) as $row ) {
			$dhl[ $row['label'] ] = $row['value'];
		}
		return $dhl;
	}

	pr_dhl_assert(
		'Block checkout drop-off location shows the checkout label',
		pr_dhl_rows( array( 'pr_dhl_preferred_location_neighbor' => 'location', 'pr_dhl_preferred_location' => 'Garage' ) ),
		array( 'Preferred Location or Neighbor:' => 'Location', 'Preferred Location Address:' => 'Garage' )
	);
	pr_dhl_assert(
		'Block checkout neighbour shows the checkout label',
		pr_dhl_rows( array( 'pr_dhl_preferred_location_neighbor' => 'neighbor', 'pr_dhl_preferred_neighbour_name' => 'Erika Muster', 'pr_dhl_preferred_neighbour_address' => 'Teststrasse 3' ) ),
		array( 'Preferred Location or Neighbor:' => 'Neighbor', 'Preferred Neighbor Name:' => 'Erika Muster', 'Preferred Neighbor Address:' => 'Teststrasse 3' )
	);
	pr_dhl_assert(
		'Classic checkout drop-off location shows the checkout label',
		pr_dhl_rows( array( 'pr_dhl_preferred_location_neighbor' => 'preferred_location', 'pr_dhl_preferred_location' => 'Garage' ) ),
		array( 'Preferred Location or Neighbor:' => 'Location', 'Preferred Location Address:' => 'Garage' )
	);
	pr_dhl_assert(
		'Classic checkout neighbour shows the checkout label',
		pr_dhl_rows( array( 'pr_dhl_preferred_location_neighbor' => 'preferred_neighbor' ) ),
		array( 'Preferred Location or Neighbor:' => 'Neighbor' )
	);
	pr_dhl_assert(
		'A drop-off location typed as "location" stays as typed',
		pr_dhl_rows( array( 'pr_dhl_preferred_location' => 'location' ) ),
		array( 'Preferred Location Address:' => 'location' )
	);
	pr_dhl_assert(
		'Delivery day uses the shop date format',
		pr_dhl_rows( array( 'pr_dhl_preferred_day' => '2026-12-24' ) ),
		array( 'Delivery Day:' => 'December 24, 2026' )
	);

	$pr_dhl_test_date_format = 'd.m.Y';
	pr_dhl_assert( 'Delivery day follows a German date format', pr_dhl_rows( array( 'pr_dhl_preferred_day' => '2026-12-24' ) ), array( 'Delivery Day:' => '24.12.2026' ) );

	date_default_timezone_set( 'Pacific/Kiritimati' );
	pr_dhl_assert( 'Delivery day is parsed as the same calendar day in any PHP time zone (wp_date is stubbed)', PR_DHL_Front_End_Paket::format_preferred_day( '2026-12-24' ), '24.12.2026' );
	date_default_timezone_set( 'UTC' );

	pr_dhl_assert( 'A day that is not a Y-m-d date is shown as saved', PR_DHL_Front_End_Paket::format_preferred_day( '2026-02-30' ), '2026-02-30' );
	pr_dhl_assert( 'Free text is shown as saved', PR_DHL_Front_End_Paket::format_preferred_day( 'Thu' ), 'Thu' );
	pr_dhl_assert( 'A value that is not a string is returned as saved', PR_DHL_Front_End_Paket::format_preferred_day( array( '2026-12-24' ) ), array( '2026-12-24' ) );

	// The DHL day lookup returns the days keyed by Y-m-d, with "none" unshifted to key 0.
	$day_options = new \ReflectionMethod( \PR_DHL_WC_Order_Paket::class, 'get_preferred_day_options' );
	$day_options->setAccessible( true );
	$order_paket = ( new \ReflectionClass( \PR_DHL_WC_Order_Paket::class ) )->newInstanceWithoutConstructor();
	pr_dhl_assert(
		'Order screen Delivery Day options keep the Y-m-d values and show the shop date format',
		$day_options->invoke( $order_paket, array( 0 => 'none', '2026-12-24' => 'Thu', '2026-12-28' => 'Mon' ) ),
		array( 0 => 0, '2026-12-24' => '24.12.2026', '2026-12-28' => '28.12.2026' )
	);
	pr_dhl_assert( 'Order screen Delivery Day options are empty without days', $day_options->invoke( $order_paket, array() ), array() );

	$rows = ( new PR_DHL_Front_End_Paket() )->display_dhl_preferred_free_services_values(
		array(
			'cart_subtotal'  => array( 'label' => 'Subtotal:', 'value' => '10' ),
			'payment_method' => array( 'label' => 'Payment method:', 'value' => 'Bank' ),
		),
		new PR_DHL_Test_Order()
	);
	pr_dhl_assert( 'DHL rows are placed before the payment method', array_keys( $rows ), array( 'cart_subtotal', 'pr_dhl_preferred_day', 'payment_method' ) );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
