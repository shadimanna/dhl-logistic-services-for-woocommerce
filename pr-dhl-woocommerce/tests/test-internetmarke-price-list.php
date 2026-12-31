<?php
/**
 * Standalone tests for the Internetmarke price list switch (PPL v5.90 to PPL 61).
 *
 * Exercises PR_DHL_API_Internetmarke::get_active_price_list(), the price tables and the
 * product tables of PR_DHL_WC_Order_Internetmarke without a WordPress bootstrap. The few
 * WordPress functions the classes touch are stubbed below; private methods are invoked
 * via reflection.
 *
 * Run: php tests/test-internetmarke-price-list.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$pr_dhl_test_valid_from = null;

	if ( ! function_exists( 'apply_filters' ) ) {
		/**
		 * Returns the value set in $pr_dhl_test_valid_from, or the default when it is null.
		 *
		 * @param string $hook  Hook name.
		 * @param mixed  $value Default value.
		 * @return mixed
		 */
		function apply_filters( $hook, $value ) {
			global $pr_dhl_test_valid_from;
			return null === $pr_dhl_test_valid_from ? $value : $pr_dhl_test_valid_from;
		}
	}
	if ( ! function_exists( 'wp_list_pluck' ) ) {
		/**
		 * Minimal wp_list_pluck() that keeps the keys.
		 *
		 * @param array  $list  List of arrays.
		 * @param string $field Field to pluck.
		 * @return array
		 */
		function wp_list_pluck( $list, $field ) {
			return array_map(
				function ( $item ) use ( $field ) {
					return $item[ $field ];
				},
				$list
			);
		}
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = null ) {
			return $text;
		}
	}

	require __DIR__ . '/../includes/pr-dhl-api/class-pr-dhl-api-internetmarke.php';
	require __DIR__ . '/../includes/class-pr-dhl-wc-order-internetmarke.php';

	$failures = 0;

	/**
	 * Compare a value and print the result.
	 *
	 * @param string $label Test label.
	 * @param mixed  $got   Actual value.
	 * @param mixed  $want  Expected value.
	 */
	function pr_dhl_assert( $label, $got, $want ) {
		global $failures;

		if ( $got === $want ) {
			printf( "[PASS] %s\n", $label );
			return;
		}

		++$failures;
		printf( "[FAIL] %s\n       got=%s\n       want=%s\n", $label, var_export( $got, true ), var_export( $want, true ) );
	}

	/**
	 * Call a private static method.
	 *
	 * @param string $class  Class name.
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	function pr_dhl_call_private( $class, $method, array $args = array() ) {
		$ref = new ReflectionMethod( $class, $method );
		$ref->setAccessible( true );

		return $ref->invokeArgs( null, $args );
	}

	/**
	 * Active price list at a given time.
	 *
	 * @param string $time     Date string.
	 * @param string $timezone Time zone of the date string.
	 * @return string
	 */
	function pr_dhl_list_at( $time, $timezone = 'Europe/Berlin' ) {
		return PR_DHL_API_Internetmarke::get_active_price_list( new DateTimeImmutable( $time, new DateTimeZone( $timezone ) ) );
	}

	$v590  = PR_DHL_API_Internetmarke::PRICE_LIST_V590;
	$ppl61 = PR_DHL_API_Internetmarke::PRICE_LIST_PPL61;

	pr_dhl_assert( 'v5.90 on 2026-12-31 23:59:59 Berlin', pr_dhl_list_at( '2026-12-31 23:59:59' ), $v590 );
	pr_dhl_assert( 'PPL 61 on 2027-01-01 00:00:00 Berlin', pr_dhl_list_at( '2027-01-01 00:00:00' ), $ppl61 );
	pr_dhl_assert( 'PPL 61 on 2026-12-31 23:00:00 UTC (midnight in Berlin)', pr_dhl_list_at( '2026-12-31 23:00:00', 'UTC' ), $ppl61 );
	pr_dhl_assert( 'v5.90 on 2026-12-31 22:59:59 UTC', pr_dhl_list_at( '2026-12-31 22:59:59', 'UTC' ), $v590 );

	$pr_dhl_test_valid_from = '2026-06-01 00:00:00';
	pr_dhl_assert( 'Filter moves the switch earlier', pr_dhl_list_at( '2026-06-01 00:00:00' ), $ppl61 );
	$pr_dhl_test_valid_from = new DateTimeImmutable( '2026-06-01 00:00:00', new DateTimeZone( 'Europe/Berlin' ) );
	pr_dhl_assert( 'Filter accepts a DateTimeInterface', pr_dhl_list_at( '2026-06-01 00:00:00' ), $ppl61 );
	foreach ( array( '', '   ', 'not a date', 42, false ) as $invalid ) {
		$pr_dhl_test_valid_from = $invalid;
		pr_dhl_assert( 'Invalid filter value ' . var_export( $invalid, true ) . ' keeps 1 January 2027', pr_dhl_list_at( '2026-12-31 23:59:59' ), $v590 );
	}
	$pr_dhl_test_valid_from = null;

	$product_class = 'PR_DHL_WC_Order_Internetmarke';
	$api_class     = 'PR_DHL_API_Internetmarke';

	foreach ( array( $v590, $ppl61 ) as $list ) {
		$products = pr_dhl_call_private( $product_class, 'get_product_table', array( $list ) );
		$prices   = pr_dhl_call_private( $api_class, 'get_price_table', array( $list ) );
		$missing  = array();

		foreach ( $products as $product ) {
			foreach ( $product['variants'] as $product_id ) {
				if ( ! isset( $prices[ $product_id ] ) ) {
					$missing[] = $product_id;
				}
			}
		}

		pr_dhl_assert( "Every $list product ID has a $list price", $missing, array() );
	}

	$ppl61_products = pr_dhl_call_private( $product_class, 'get_product_table', array( $ppl61 ) );
	pr_dhl_assert( 'PPL 61 drops 41 and 10091', array( isset( $ppl61_products['41'] ), isset( $ppl61_products['10091'] ) ), array( false, false ) );
	pr_dhl_assert( 'PPL 61 renames 10051', $ppl61_products['10051']['name'], 'Midibrief Intern. GK' );
	pr_dhl_assert( 'PPL 61 renames 10071', $ppl61_products['10071']['name'], 'Großbrief Intern. bis 1.000g GK' );

	pr_dhl_assert( 'Resolve 41 + EINSCHREIBEN in v5.90', PR_DHL_WC_Order_Internetmarke::resolve_product_id( '41', array( 'einschreiben' ), $v590 ), 1047 );
	pr_dhl_assert( 'Resolve 41 in PPL 61 is refused', PR_DHL_WC_Order_Internetmarke::resolve_product_id( '41', array(), $ppl61 ), null );
	pr_dhl_assert( 'Resolve 31 + EINSCHREIBEN EINWURF in PPL 61', PR_DHL_WC_Order_Internetmarke::resolve_product_id( '31', array( 'einschreiben_einwurf' ), $ppl61 ), 1032 );
	pr_dhl_assert( 'Resolve 10091 + EINSCHREIBEN in v5.90', PR_DHL_WC_Order_Internetmarke::resolve_product_id( '10091', array( 'einschreiben' ), $v590 ), 11096 );

	$pr_dhl_test_valid_from = '2000-01-01 00:00:00';
	pr_dhl_assert( 'Under PPL 61, 41 is replaced by 31', pr_dhl_call_private( $product_class, 'get_replacement_product', array( '41' ) ), '31' );
	pr_dhl_assert( 'Under PPL 61, 10091 has no replacement', pr_dhl_call_private( $product_class, 'get_replacement_product', array( '10091' ) ), '' );
	pr_dhl_assert( 'A retired product is still found for orders that have a stamp', pr_dhl_call_private( $product_class, 'find_product_in_any_price_list', array( '10091' ) )['name'], 'Maxibrief Intern. bis 2.000g GK' );

	$standardbrief = array(
		$v590  => array( 1 => 95, 1002 => 330, 1007 => 360, 1008 => 580, 10001 => 125, 11006 => 495 ),
		$ppl61 => array( 1 => 115, 1002 => 350, 1007 => 380, 1008 => 600, 10001 => 145, 11006 => 540 ),
	);
	foreach ( $standardbrief as $list => $expected ) {
		$prices = pr_dhl_call_private( $api_class, 'get_price_table', array( $list ) );
		pr_dhl_assert( "Standardbrief prices in $list", array_intersect_key( $prices, $expected ), $expected );
		pr_dhl_assert(
			"Standardbrief variants resolve in $list",
			array(
				PR_DHL_WC_Order_Internetmarke::resolve_product_id( '1', array(), $list ),
				PR_DHL_WC_Order_Internetmarke::resolve_product_id( '1', array( 'einschreiben_einwurf' ), $list ),
				PR_DHL_WC_Order_Internetmarke::resolve_product_id( '1', array( 'einschreiben' ), $list ),
				PR_DHL_WC_Order_Internetmarke::resolve_product_id( '1', array( 'einschreiben', 'rueckschein' ), $list ),
				PR_DHL_WC_Order_Internetmarke::resolve_product_id( '10001', array(), $list ),
				PR_DHL_WC_Order_Internetmarke::resolve_product_id( '10001', array( 'einschreiben' ), $list ),
			),
			array( 1, 1002, 1007, 1008, 10001, 11006 )
		);
	}
	$pr_dhl_test_valid_from = null;

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
