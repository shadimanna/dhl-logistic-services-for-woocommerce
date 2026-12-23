<?php
/**
 * Standalone tests for the customs split of multi-package international labels.
 *
 * Exercises Client::split_items_across_packages() without a WordPress bootstrap: the client and the
 * item info are instantiated without their constructors and the protected method is invoked via reflection.
 *
 * Run: php tests/test-parcel-de-customs-split.php
 */

namespace PR\DHL\REST_API {
	if ( ! class_exists( API_Client::class ) ) {
		/**
		 * Minimal stand-in for the base API client.
		 */
		class API_Client {
		}
	}
}

namespace {
	if ( ! function_exists( 'esc_html__' ) ) {
		/**
		 * Stub of the WordPress translation function.
		 *
		 * @param string $text   Text.
		 * @param string $domain Text domain.
		 * @return string
		 */
		function esc_html__( $text, $domain = null ) {
			return $text;
		}
	}

	require __DIR__ . '/../includes/REST_API/Parcel_DE/Item_Info.php';
	require __DIR__ . '/../includes/REST_API/Parcel_DE/Client.php';

	use PR\DHL\REST_API\Parcel_DE\Client;
	use PR\DHL\REST_API\Parcel_DE\Item_Info;

	/**
	 * Splits items (name => array( unit weight, quantity, optional unit value )) across packages of the given weights.
	 *
	 * @param array $items   Items keyed by name.
	 * @param array $weights Package weights.
	 * @return array|string Per package "qty x name" lists, or the exception message.
	 */
	function pr_dhl_split( array $items, array $weights ) {
		$info = ( new \ReflectionClass( Item_Info::class ) )->newInstanceWithoutConstructor();

		$info->items = array();
		foreach ( $items as $name => $item ) {
			$info->items[] = array(
				'itemDescription'  => $name,
				'packagedQuantity' => $item[1],
				'itemValue'        => array(
					'currency' => 'EUR',
					'amount'   => $item[2] ?? '0.00',
				),
				'itemWeight'       => array(
					'uom'   => 'kg',
					'value' => $item[0],
				),
			);
		}
		$info->args = array( 'order_details' => array( 'packages_weight' => $weights ) );

		$GLOBALS['pr_dhl_last_info'] = $info;

		$client = ( new \ReflectionClass( Client::class ) )->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod( Client::class, 'split_items_across_packages' );
		$method->setAccessible( true );

		try {
			$packages = $method->invoke( $client, $info, count( $weights ) );

			$GLOBALS['pr_dhl_last_packages'] = $packages;
		} catch ( \Exception $e ) {
			return $e->getMessage();
		}

		$out = array();
		foreach ( $packages as $package ) {
			$lines = array();
			foreach ( $package as $item ) {
				$lines[] = $item['packagedQuantity'] . 'x ' . $item['itemDescription'];
			}
			$out[] = implode( ', ', $lines );
		}

		return $out;
	}

	$failures = 0;

	/**
	 * Assert equality and report the outcome.
	 *
	 * @param string $label Human readable test name.
	 * @param mixed  $got   Actual value.
	 * @param mixed  $want  Expected value.
	 */
	function pr_dhl_assert( $label, $got, $want ) {
		global $failures;
		if ( $got === $want ) {
			echo "PASS  {$label}\n";
			return;
		}
		++$failures;
		echo "FAIL  {$label}\n      got:  " . var_export( $got, true ) . "\n      want: " . var_export( $want, true ) . "\n";
	}

	/**
	 * Whether the result is an exception message containing $needle.
	 *
	 * @param mixed  $got    Split result.
	 * @param string $needle Expected text.
	 * @return bool
	 */
	function pr_dhl_is_error( $got, $needle ) {
		return is_string( $got ) && false !== strpos( $got, $needle );
	}

	$mixed_order = array(
		'kettle' => array( 1.2, 2 ),
		'book'   => array( 0.4, 3 ),
		'lamp'   => array( 2.5, 1 ),
	);

	pr_dhl_assert( 'two packages: each declares only its own units', pr_dhl_split( $mixed_order, array( 3.5, 3.0 ) ), array( '2x book, 1x lamp', '2x kettle, 1x book' ) );
	pr_dhl_assert( 'two packages: the units per package are kept for the order note', $GLOBALS['pr_dhl_last_info']->package_quantities, array( array( 1 => 2, 2 => 1 ), array( 0 => 2, 1 => 1 ) ) );
	pr_dhl_assert( 'three packages: each declares only its own units', pr_dhl_split( $mixed_order, array( 2.9, 2.2, 1.8 ) ), array( '1x lamp', '1x kettle, 2x book', '1x kettle, 1x book' ) );
	$greedy_miss = array(
		'A' => array( 3, 2 ),
		'B' => array( 2, 3 ),
	);
	pr_dhl_assert( 'quick placement fails, the search finds 2x A | 3x B', pr_dhl_split( $greedy_miss, array( 6, 6 ) ), array( '2x A', '3x B' ) );
	$greedy_miss = array(
		'A' => array( 4, 1 ),
		'B' => array( 3, 2 ),
	);
	pr_dhl_assert( 'quick placement fails, the search finds 2x B | 1x A', pr_dhl_split( $greedy_miss, array( 6, 4 ) ), array( '2x B', '1x A' ) );
	pr_dhl_assert( 'every package gets a unit even when one package could take them all', pr_dhl_split( array( 'A' => array( 1, 3 ) ), array( 10, 1, 1 ) ), array( '1x A', '1x A', '1x A' ) );
	pr_dhl_assert( 'package weights too low: clear error', pr_dhl_is_error( pr_dhl_split( $mixed_order, array( 2.0, 2.0 ) ), 'could not be split across the packages' ), true );
	pr_dhl_assert( 'one bulky item in two boxes: both declare it', pr_dhl_split( array( 'sofa' => array( 20, 1 ) ), array( 25, 22 ) ), array( '1x sofa', '1x sofa' ) );
	pr_dhl_assert( 'one bulky item in two boxes: nothing to note, as nothing was split', $GLOBALS['pr_dhl_last_info']->package_quantities, array() );
	/**
	 * Declared value per package, as "qty x name @ unit value" lines, and the total over all packages.
	 *
	 * @return array
	 */
	function pr_dhl_declared_values() {
		$out   = array();
		$total = 0;
		foreach ( $GLOBALS['pr_dhl_last_packages'] as $package ) {
			$lines = array();
			foreach ( $package as $item ) {
				$lines[] = $item['packagedQuantity'] . 'x ' . $item['itemDescription'] . ' @ ' . $item['itemValue']['amount'];
				$total  += round( $item['itemValue']['amount'] * 100 ) * $item['packagedQuantity'];
			}
			$out[] = implode( ', ', $lines );
		}
		$out[] = 'total ' . number_format( $total / 100, 2, '.', '' );

		return $out;
	}

	pr_dhl_split( array( 'sofa' => array( 20, 1, '999.99' ) ), array( 25, 22 ) );
	pr_dhl_assert( 'one bulky item in two boxes: its value is split, declared once in total', pr_dhl_declared_values(), array( '1x sofa @ 500.00', '1x sofa @ 499.99', 'total 999.99' ) );

	pr_dhl_split( array( 'sofa' => array( 20, 1, '100.00' ), 'cushion' => array( 0.5, 1, '10.01' ) ), array( 21, 21, 21 ) );
	pr_dhl_assert(
		'two items in three boxes: each item value is split, declared once in total',
		pr_dhl_declared_values(),
		array( '1x sofa @ 33.34, 1x cushion @ 3.34', '1x sofa @ 33.33, 1x cushion @ 3.34', '1x sofa @ 33.33, 1x cushion @ 3.33', 'total 110.01' )
	);

	pr_dhl_split( array( 'lamp' => array( 2.5, 1, '19.99' ) ), array( 3.0, 2.8 ) );
	pr_dhl_assert( 'one bulky item in two boxes: a value with float noise still adds up', pr_dhl_declared_values(), array( '1x lamp @ 10.00', '1x lamp @ 9.99', 'total 19.99' ) );

	pr_dhl_split( array( 'kettle' => array( 1.2, 2, '30.00' ), 'book' => array( 0.4, 3, '12.50' ) ), array( 2.0, 2.0 ) );
	pr_dhl_assert( 'split units keep their full unit value', pr_dhl_declared_values()[2], 'total 97.50' );

	pr_dhl_assert( 'one bulky item, a box lighter than the item: clear error', pr_dhl_is_error( pr_dhl_split( array( 'sofa' => array( 20, 1 ) ), array( 25, 5 ) ), 'fewer items than packages' ), true );

	$units = pr_dhl_split( array( 'screw' => array( 0.01, 20000 ) ), array( 120, 100 ) );
	pr_dhl_assert( 'large quantity splits into two lines', $units, array( '11000x screw', '9000x screw' ) );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
