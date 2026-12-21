<?php
/**
 * Standalone tests for the Delivery Day options built from the DHL day lookup.
 *
 * Exercises PR_DHL_API_Paket::get_dhl_preferred_day(), get_dhl_preferred_day_time()
 * and is_excluded_preferred_day(), and PR_DHL_WC_Order_Paket::get_bookable_preferred_day()
 * (the label request guard) without a WordPress bootstrap: classes are instantiated
 * without their constructors and protected methods are invoked via reflection. Runs
 * in UTC, like WordPress, so a parse that depends on the server timezone fails here.
 *
 * Run: php tests/test-preferred-day-exclusions.php
 */

namespace {
	date_default_timezone_set( 'UTC' );

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return $text;
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default = false ) {
			return $default;
		}
	}

	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = null ) {
			return $text;
		}
	}

	if ( ! class_exists( 'PR_DHL_API' ) ) {
		abstract class PR_DHL_API {}
	}

	/**
	 * Stand-in for the DHL day lookup client: returns the response set in $pr_dhl_test_lookup.
	 */
	if ( ! class_exists( 'PR_DHL_API_REST_Parcel' ) ) {
		class PR_DHL_API_REST_Parcel {
			public function get_dhl_parcel_services( $args ) {
				global $pr_dhl_test_lookup;
				return $pr_dhl_test_lookup;
			}
		}
	}

	/**
	 * Stand-in for the order base class: records the label items saved on the order.
	 */
	if ( ! class_exists( 'PR_DHL_WC_Order' ) ) {
		abstract class PR_DHL_WC_Order {
			public $saved_label_items = array();

			public function save_dhl_label_items( $order_id, $items ) {
				$this->saved_label_items[ $order_id ] = $items;
			}
		}
	}

	/**
	 * Stand-in order that records its notes.
	 */
	class PR_DHL_Test_Excl_Order {
		public $notes = array();

		public function get_id() {
			return 7;
		}

		public function add_order_note( $note ) {
			$this->notes[] = $note;
		}
	}

	/**
	 * Stand-in for the PR_DHL() plugin instance with the shop's excluded weekdays in $pr_dhl_test_exclusions.
	 */
	class PR_DHL_Test_Excl_Plugin {
		public function is_dhl_preferred_day_excluded( $date ) {
			global $pr_dhl_test_exclusions;
			return PR_DHL_API_Paket::is_excluded_preferred_day( $date, (array) $pr_dhl_test_exclusions );
		}
	}

	if ( ! function_exists( 'PR_DHL' ) ) {
		function PR_DHL() {
			return new PR_DHL_Test_Excl_Plugin();
		}
	}
}

namespace {
	require __DIR__ . '/../includes/pr-dhl-api/class-pr-dhl-api-paket.php';
	require __DIR__ . '/../includes/class-pr-dhl-wc-order-paket.php';

	/**
	 * Build a DHL availableServices response with the given day starts.
	 *
	 * @param array $starts The validDays start values.
	 * @return object The decoded response.
	 */
	function pr_dhl_lookup_response( array $starts ) {
		$days = array();
		foreach ( $starts as $start ) {
			$days[] = array(
				'start' => $start,
				'end'   => substr( $start, 0, 10 ) . 'T23:59:59.999' . substr( $start, 23 ),
			);
		}

		return json_decode(
			json_encode(
				array(
					'preferredDay' => array(
						'available' => true,
						'validDays' => $days,
					),
				)
			)
		);
	}

	/**
	 * Invoke the protected get_dhl_preferred_day() in isolation via reflection.
	 *
	 * @param object $response The DHL response.
	 * @param array  $exclude  Excluded weekdays keyed by English short name.
	 * @return array The delivery day options.
	 */
	function pr_dhl_preferred_days( $response, array $exclude ) {
		$ref    = new \ReflectionClass( PR_DHL_API_Paket::class );
		$api    = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod( 'get_dhl_preferred_day' );
		$method->setAccessible( true );

		return $method->invoke( $api, $response, $exclude );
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
			printf( "[PASS] %s\n", $label );
			return;
		}

		++$failures;
		printf( "[FAIL] %s\n       got=%s\n       want=%s\n", $label, var_export( $got, true ), var_export( $want, true ) );
	}

	// The days the DHL sandbox returned on Monday 21 Dec 2026: Thu 24 to Tue 29, Sunday included, at local midnight (+01:00).
	$winter = pr_dhl_lookup_response(
		array(
			'2026-12-24T00:00:00.000+01:00',
			'2026-12-25T00:00:00.000+01:00',
			'2026-12-26T00:00:00.000+01:00',
			'2026-12-27T00:00:00.000+01:00',
			'2026-12-28T00:00:00.000+01:00',
			'2026-12-29T00:00:00.000+01:00',
		)
	);

	pr_dhl_assert(
		'No exclusions: every day keeps its own date, Sunday is dropped',
		pr_dhl_preferred_days( $winter, array() ),
		array(
			0            => 'none',
			'2026-12-24' => 'Thu',
			'2026-12-25' => 'Fri',
			'2026-12-26' => 'Sat',
			'2026-12-28' => 'Mon',
			'2026-12-29' => 'Tue',
		)
	);

	pr_dhl_assert(
		'Friday excluded: no Friday and no Sunday',
		pr_dhl_preferred_days( $winter, array( 'Fri' => 'fri' ) ),
		array(
			0            => 'none',
			'2026-12-24' => 'Thu',
			'2026-12-26' => 'Sat',
			'2026-12-28' => 'Mon',
			'2026-12-29' => 'Tue',
		)
	);

	pr_dhl_assert(
		'Friday and Monday excluded',
		pr_dhl_preferred_days(
			$winter,
			array(
				'Mon' => 'mon',
				'Fri' => 'fri',
			)
		),
		array(
			0            => 'none',
			'2026-12-24' => 'Thu',
			'2026-12-26' => 'Sat',
			'2026-12-29' => 'Tue',
		)
	);

	// Summer time offset and a UTC (Z) start must also keep their calendar day.
	pr_dhl_assert(
		'Summer +02:00 start keeps its date',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-07-03T00:00:00.000+02:00' ) ), array() ),
		array(
			0            => 'none',
			'2026-07-03' => 'Fri',
		)
	);
	pr_dhl_assert(
		'UTC start keeps its date',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-07-03T00:00:00.000Z' ) ), array() ),
		array(
			0            => 'none',
			'2026-07-03' => 'Fri',
		)
	);

	pr_dhl_assert(
		'Every returned day excluded: no options at all, not a lone "none"',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-12-25T00:00:00.000+01:00', '2026-12-27T00:00:00.000+01:00' ) ), array( 'Fri' => 'fri' ) ),
		array()
	);

	$unavailable = json_decode( '{"preferredDay":{"available":false,"validDays":[]}}' );
	pr_dhl_assert( 'Service unavailable: no options', pr_dhl_preferred_days( $unavailable, array() ), array() );

	// The check used before a day is saved at checkout or sent in the label request.
	pr_dhl_assert( 'Sunday is always excluded', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-12-27', array() ), true );
	pr_dhl_assert( 'Excluded Friday', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-12-25', array( 'Fri' => 'fri' ) ), true );
	pr_dhl_assert( 'Friday allowed when not excluded', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-12-25', array( 'Sat' => 'sat' ) ), false );
	pr_dhl_assert( 'Saturday allowed with no exclusions', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-12-26', array() ), false );
	pr_dhl_assert( 'Invalid date is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( 'not-a-date', array() ), true );
	pr_dhl_assert( 'Relative date "tomorrow" is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( 'tomorrow', array() ), true );
	pr_dhl_assert( 'Weekday name "saturday" is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( 'saturday', array() ), true );
	pr_dhl_assert( 'Overflowing date 2026-02-31 is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-02-31', array() ), true );
	pr_dhl_assert( 'Date with a time is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-12-24T00:00:00.000+01:00', array() ), true );
	pr_dhl_assert( 'Month 13 is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-13-01', array() ), true );
	pr_dhl_assert( 'Day 32 is never booked', PR_DHL_API_Paket::is_excluded_preferred_day( '2026-12-32', array() ), true );
	pr_dhl_assert( 'A NUL byte is refused, not a fatal error', PR_DHL_API_Paket::is_excluded_preferred_day( "2026-12-24\0", array() ), true );
	pr_dhl_assert( 'An array is refused without a warning', @PR_DHL_API_Paket::is_excluded_preferred_day( array( '2026-12-24' ), array() ) && null === error_get_last(), true );

	pr_dhl_assert(
		'A lookup day without a start is skipped, not read as today',
		pr_dhl_preferred_days( json_decode( '{"preferredDay":{"available":true,"validDays":[{"end":"2026-12-24T23:59:59.999+01:00"},{"start":"","end":""},{"start":"2026-12-24T00:00:00.000+01:00"}]}}' ), array() ),
		array(
			0            => 'none',
			'2026-12-24' => 'Thu',
		)
	);

	// get_dhl_preferred_day_time() passes the shop's exclusions on to the day list.
	$pr_dhl_test_lookup = $winter;
	$lookup_api         = ( new \ReflectionClass( PR_DHL_API_Paket::class ) )->newInstanceWithoutConstructor();
	$lookup             = $lookup_api->get_dhl_preferred_day_time( '10115', '2222222222', '12:00', array( 'Fri' => 'fri' ) );
	pr_dhl_assert( 'Day lookup leaves out the excluded Friday and Sunday', array_keys( $lookup['preferred_day'] ), array( 0, '2026-12-24', '2026-12-26', '2026-12-28', '2026-12-29' ) );

	/**
	 * Invoke the protected label request guard via reflection.
	 *
	 * @param PR_DHL_Test_Excl_Order $order The order.
	 * @param string                 $day   The saved delivery day.
	 * @return array The day sent, the label items saved and the notes added.
	 */
	function pr_dhl_bookable_day( $order, $day ) {
		$ref    = new \ReflectionClass( PR_DHL_WC_Order_Paket::class );
		$paket  = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod( 'get_bookable_preferred_day' );
		$method->setAccessible( true );
		$sent = $method->invoke( $paket, $order, $day );

		return array( $sent, $paket->saved_label_items, count( $order->notes ) );
	}

	$pr_dhl_test_exclusions = array( 'Fri' => 'fri' );

	$order = new PR_DHL_Test_Excl_Order();
	pr_dhl_assert( 'Label request drops a saved excluded Friday, clears it on the order and adds one note', pr_dhl_bookable_day( $order, '2026-12-25' ), array( '', array( 7 => array( 'pr_dhl_preferred_day' => '' ) ), 1 ) );
	pr_dhl_assert( 'The note names the dropped day', false !== strpos( $order->notes[0], '2026-12-25' ), true );
	pr_dhl_assert( 'Label request drops a saved Sunday', pr_dhl_bookable_day( new PR_DHL_Test_Excl_Order(), '2026-12-27' ), array( '', array( 7 => array( 'pr_dhl_preferred_day' => '' ) ), 1 ) );
	pr_dhl_assert( 'Label request keeps an allowed day, saves nothing and adds no note', pr_dhl_bookable_day( new PR_DHL_Test_Excl_Order(), '2026-12-24' ), array( '2026-12-24', array(), 0 ) );

	$pr_dhl_test_exclusions = array();
	pr_dhl_assert( 'Label request keeps a Friday when no day is excluded', pr_dhl_bookable_day( new PR_DHL_Test_Excl_Order(), '2026-12-25' ), array( '2026-12-25', array(), 0 ) );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
