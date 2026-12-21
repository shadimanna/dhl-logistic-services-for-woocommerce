<?php
/**
 * Standalone tests for the Delivery Day options built from the DHL day lookup.
 *
 * Exercises PR_DHL_API_Paket::get_dhl_preferred_day() and
 * PR_DHL_API_Paket::is_excluded_preferred_day() without a WordPress bootstrap:
 * the class is instantiated without its constructor and the protected method is
 * invoked via reflection.
 *
 * Run: php tests/test-preferred-day-exclusions.php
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

	if ( ! class_exists( 'PR_DHL_API' ) ) {
		abstract class PR_DHL_API {}
	}
}

namespace {
	require __DIR__ . '/../includes/pr-dhl-api/class-pr-dhl-api-paket.php';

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

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
