<?php
/**
 * Standalone tests for the Delivery Day dates built from the DHL day lookup.
 *
 * Exercises PR_DHL_API_Paket::get_dhl_preferred_day(), get_dhl_preferred_day_time(),
 * get_preferred_day_start_date(), is_bookable_preferred_day() and get_de_public_holidays(),
 * and PR_DHL_WC_Order_Paket::get_bookable_preferred_day() (the label request guard) without a WordPress bootstrap: classes are instantiated
 * without their constructors and protected methods are invoked via reflection. Runs
 * in UTC, like WordPress, so a parse that depends on the server timezone fails here.
 *
 * Run: php tests/test-preferred-day-dates.php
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

	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = null ) {
			return $text;
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default = false ) {
			return $default;
		}
	}

	if ( ! class_exists( 'PR_DHL_API' ) ) {
		abstract class PR_DHL_API {}
	}

	/**
	 * Stand-in for the DHL day lookup client: records the request and returns the response set in $pr_dhl_test_lookup.
	 */
	if ( ! class_exists( 'PR_DHL_API_REST_Parcel' ) ) {
		class PR_DHL_API_REST_Parcel {
			public function get_dhl_parcel_services( $args ) {
				global $pr_dhl_test_lookup, $pr_dhl_test_lookup_args;
				$pr_dhl_test_lookup_args = $args;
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
	class PR_DHL_Test_Dates_Order {
		public $notes = array();

		public function get_id() {
			return 7;
		}

		public function add_order_note( $note ) {
			$this->notes[] = $note;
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
	 * @return array The delivery day options.
	 */
	function pr_dhl_preferred_days( $response ) {
		$ref    = new \ReflectionClass( PR_DHL_API_Paket::class );
		$api    = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod( 'get_dhl_preferred_day' );
		$method->setAccessible( true );

		return $method->invoke( $api, $response );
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
		'Every day keeps the date DHL returned (not the day before); Sunday and the Christmas holidays are dropped',
		pr_dhl_preferred_days( $winter ),
		array(
			0            => 'none',
			'2026-12-24' => 'Thu',
			'2026-12-28' => 'Mon',
			'2026-12-29' => 'Tue',
		)
	);

	// The days the DHL sandbox returned for startDate 2026-12-28: 1 Jan (holiday) and Sun 3 Jan are listed, nothing marks them.
	pr_dhl_assert(
		'New Year\'s Day and Sunday are dropped, the days around them stay',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-12-30T00:00:00.000+01:00', '2026-12-31T00:00:00.000+01:00', '2027-01-01T00:00:00.000+01:00', '2027-01-02T00:00:00.000+01:00', '2027-01-03T00:00:00.000+01:00', '2027-01-04T00:00:00.000+01:00' ) ) ),
		array(
			0            => 'none',
			'2026-12-30' => 'Wed',
			'2026-12-31' => 'Thu',
			'2027-01-02' => 'Sat',
			'2027-01-04' => 'Mon',
		)
	);

	// Summer time offset and a UTC (Z) start must also keep their calendar day.
	pr_dhl_assert(
		'Summer +02:00 start keeps its date',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-07-03T00:00:00.000+02:00' ) ) ),
		array(
			0            => 'none',
			'2026-07-03' => 'Fri',
		)
	);
	pr_dhl_assert(
		'UTC start keeps its date',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-07-03T00:00:00.000Z' ) ) ),
		array(
			0            => 'none',
			'2026-07-03' => 'Fri',
		)
	);

	pr_dhl_assert(
		'Only a Sunday returned: no options at all, not a lone "none"',
		pr_dhl_preferred_days( pr_dhl_lookup_response( array( '2026-12-27T00:00:00.000+01:00' ) ) ),
		array()
	);

	$unavailable = json_decode( '{"preferredDay":{"available":false,"validDays":[]}}' );
	pr_dhl_assert( 'Service unavailable: no options', pr_dhl_preferred_days( $unavailable ), array() );

	pr_dhl_assert(
		'A lookup day without a start is skipped, not read as today',
		pr_dhl_preferred_days( json_decode( '{"preferredDay":{"available":true,"validDays":[{"end":"2026-12-24T23:59:59.999+01:00"},{"start":"","end":""},{"start":"2026-12-24T00:00:00.000+01:00"}]}}' ) ),
		array(
			0            => 'none',
			'2026-12-24' => 'Thu',
		)
	);

	// Excluded transfer days only move the start date sent to DHL; they never remove a delivery day DHL returned.
	$pr_dhl_test_lookup = pr_dhl_lookup_response( array( '2027-01-07T00:00:00.000+01:00', '2027-01-08T00:00:00.000+01:00', '2027-01-09T00:00:00.000+01:00', '2027-01-10T00:00:00.000+01:00', '2027-01-11T00:00:00.000+01:00' ) );
	$lookup_api         = ( new \ReflectionClass( PR_DHL_API_Paket::class ) )->newInstanceWithoutConstructor();
	$lookup             = $lookup_api->get_dhl_preferred_day_time( '10115', '2222222222', '12:00', array( 'Fri' => 'fri' ) );
	pr_dhl_assert( 'Friday excluded as a transfer day: DHL\'s Friday is still offered, Sunday is not', array_keys( $lookup['preferred_day'] ), array( 0, '2027-01-07', '2027-01-08', '2027-01-09', '2027-01-11' ) );
	pr_dhl_assert( 'Friday excluded as a transfer day: the start date sent to DHL is not a Friday or a Sunday', in_array( gmdate( 'D', strtotime( $pr_dhl_test_lookup_args['start_date'] ) ), array( 'Fri', 'Sun' ), true ), false );

	/**
	 * The startDate sent to DHL at a given Berlin time, via the protected get_preferred_day_start_date().
	 *
	 * @param string $berlin_time Local time in Berlin, e.g. 2026-12-24 15:00.
	 * @param array  $exclude     Excluded transfer days keyed by English short name.
	 * @return string Y-m-d.
	 */
	function pr_dhl_start_date( $berlin_time, array $exclude = array() ) {
		$ref    = new \ReflectionClass( PR_DHL_API_Paket::class );
		$method = $ref->getMethod( 'get_preferred_day_start_date' );
		$method->setAccessible( true );

		return $method->invoke( $ref->newInstanceWithoutConstructor(), '12:00', $exclude, new \DateTime( $berlin_time, new \DateTimeZone( 'Europe/Berlin' ) ) );
	}

	// Start date sent to DHL: cut-off 12:00, then past Sundays, excluded transfer days and public holidays (any year).
	pr_dhl_assert( 'Start date: Thu 24 Dec before the cut-off is that day', pr_dhl_start_date( '2026-12-24 09:00' ), '2026-12-24' );
	pr_dhl_assert( 'Start date: Thu 24 Dec after the cut-off skips 25, 26 Dec and Sunday', pr_dhl_start_date( '2026-12-24 15:00' ), '2026-12-28' );
	pr_dhl_assert( 'Start date: Thu 31 Dec after the cut-off skips 1 Jan', pr_dhl_start_date( '2026-12-31 15:00' ), '2027-01-02' );
	pr_dhl_assert( 'Start date: 31 Dec after the cut-off, Saturday excluded, skips 1 Jan, Sat and Sun', pr_dhl_start_date( '2026-12-31 15:00', array( 'Sat' => 'sat' ) ), '2027-01-04' );
	pr_dhl_assert( 'Start date: on New Year\'s Day itself it is the next work day', pr_dhl_start_date( '2027-01-01 09:00' ), '2027-01-02' );
	pr_dhl_assert( 'Start date: Thu 25 Mar 2027 after the cut-off skips Good Friday', pr_dhl_start_date( '2027-03-25 15:00' ), '2027-03-27' );
	pr_dhl_assert( 'Start date: Good Friday 2027, Saturday excluded, skips Easter Sunday and Monday', pr_dhl_start_date( '2027-03-26 09:00', array( 'Sat' => 'sat' ) ), '2027-03-30' );
	pr_dhl_assert( 'Start date: an excluded transfer day is skipped as on master', pr_dhl_start_date( '2027-01-07 15:00', array( 'Fri' => 'fri' ) ), '2027-01-09' );
	pr_dhl_assert( 'Start date: a plain weekday after the cut-off is the next day', pr_dhl_start_date( '2027-01-12 15:00' ), '2027-01-13' );

	// The check used before a day is saved at checkout or sent in the label request.
	pr_dhl_assert( 'Sunday is never bookable', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-27' ), false );
	pr_dhl_assert( 'Friday is bookable', PR_DHL_API_Paket::is_bookable_preferred_day( '2027-01-08' ), true );
	pr_dhl_assert( 'Saturday is bookable', PR_DHL_API_Paket::is_bookable_preferred_day( '2027-01-02' ), true );
	pr_dhl_assert( 'Christmas Day is never bookable', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-25' ), false );
	pr_dhl_assert( 'Boxing Day on a Saturday is never bookable', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-26' ), false );
	pr_dhl_assert( 'Christmas Eve and New Year\'s Eve are bookable (not public holidays)', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-24' ) && PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-31' ), true );
	pr_dhl_assert( 'A regional holiday (Epiphany, 6 Jan) is bookable', PR_DHL_API_Paket::is_bookable_preferred_day( '2027-01-06' ), true );

	// Nationwide holidays, computed per year: New Year, Good Friday, Easter Monday, Labour Day, Ascension, Whit Monday, Unity Day, Christmas.
	pr_dhl_assert(
		'German public holidays 2026',
		PR_DHL_API_Paket::get_de_public_holidays( 2026 ),
		array( '2026-01-01', '2026-05-01', '2026-10-03', '2026-12-25', '2026-12-26', '2026-04-03', '2026-04-06', '2026-05-14', '2026-05-25' )
	);
	pr_dhl_assert(
		'German public holidays 2027 (Easter in March)',
		PR_DHL_API_Paket::get_de_public_holidays( 2027 ),
		array( '2027-01-01', '2027-05-01', '2027-10-03', '2027-12-25', '2027-12-26', '2027-03-26', '2027-03-29', '2027-05-06', '2027-05-17' )
	);
	// Good Friday is Easter Sunday - 2: checks the Easter computation on known years, including the earliest and latest possible dates.
	foreach ( array( 2024 => '2024-03-29', 2025 => '2025-04-18', 2038 => '2038-04-23', 2285 => '2285-03-20', 1943 => '1943-04-23', 2100 => '2100-03-26' ) as $year => $good_friday ) {
		pr_dhl_assert( "Good Friday {$year}", PR_DHL_API_Paket::get_de_public_holidays( $year )[5], $good_friday );
	}
	pr_dhl_assert( 'Invalid date is never booked', PR_DHL_API_Paket::is_bookable_preferred_day( 'not-a-date' ), false );
	pr_dhl_assert( 'Relative date "tomorrow" is never booked', PR_DHL_API_Paket::is_bookable_preferred_day( 'tomorrow' ), false );
	pr_dhl_assert( 'Overflowing date 2026-02-31 is never booked', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-02-31' ), false );
	pr_dhl_assert( 'Date with a time is never booked', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-24T00:00:00.000+01:00' ), false );
	pr_dhl_assert( 'Month 13 is never booked', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-13-01' ), false );
	pr_dhl_assert( 'Day 32 is never booked', PR_DHL_API_Paket::is_bookable_preferred_day( '2026-12-32' ), false );
	pr_dhl_assert( 'A NUL byte is refused, not a fatal error', PR_DHL_API_Paket::is_bookable_preferred_day( "2026-12-24\0" ), false );
	pr_dhl_assert( 'An array is refused without a warning', false === @PR_DHL_API_Paket::is_bookable_preferred_day( array( '2026-12-24' ) ) && null === error_get_last(), true );

	/**
	 * Invoke the protected label request guard via reflection.
	 *
	 * @param PR_DHL_Test_Dates_Order $order The order.
	 * @param string                  $day   The saved delivery day.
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

	$order = new PR_DHL_Test_Dates_Order();
	pr_dhl_assert( 'Label request drops a saved Sunday, clears it on the order and adds one note', pr_dhl_bookable_day( $order, '2026-12-27' ), array( '', array( 7 => array( 'pr_dhl_preferred_day' => '' ) ), 1 ) );
	pr_dhl_assert( 'The note names the dropped day', false !== strpos( $order->notes[0], '2026-12-27' ), true );
	pr_dhl_assert( 'Label request drops a saved New Year\'s Day with one note', pr_dhl_bookable_day( new PR_DHL_Test_Dates_Order(), '2027-01-01' ), array( '', array( 7 => array( 'pr_dhl_preferred_day' => '' ) ), 1 ) );
	pr_dhl_assert( 'Label request keeps a Friday, saves nothing and adds no note', pr_dhl_bookable_day( new PR_DHL_Test_Dates_Order(), '2027-01-08' ), array( '2027-01-08', array(), 0 ) );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
