<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

use PR\DHL\REST_API\Parcel_DE\Item_Info;
use PR\DHL\Utils\API_Utils;
use PR\DHL\REST_API\Parcel_DE_MyAccount;

class PR_DHL_API_Paket extends PR_DHL_API {

	const DHL_PAKET_DISPLAY_DAYS = 5;
	const DHL_PAKET_REMOVE_DAYS  = 2;

	protected $dhl_my_account = null;


	public function __construct( $country_code ) {
		$this->country_code = $country_code;

		$this->dhl_label      = new PR_DHL_API_REST_Parcel_DE( $country_code );
		$this->dhl_finder     = new PR_DHL_API_REST_Finder();
		$this->dhl_my_account = new PR_DHL_API_REST_Parcel_DE_MyAccount();
	}

	public function is_dhl_paket() {
		return true;
	}

	protected function maybe_sandbox( $args ) {

		if ( isset( $args['sandbox'] ) && ( $args['sandbox'] == 'yes' ) ) {
			$sandbox_info        = $this->sandbox_info();
			$args['api_user']    = $sandbox_info['username'];
			$args['api_pwd']     = $sandbox_info['pass'];
			$args['account_num'] = $sandbox_info['rest_api_account_no'];
		}

		return $args;
	}

	public function get_dhl_label( $args ) {
		$args['dhl_settings'] = $this->maybe_sandbox( $args['dhl_settings'] );
		return parent::get_dhl_label( $args );
	}

	/**
	 * Create multiple labels, batched into as few API calls as the endpoint allows.
	 *
	 * The DHL Parcel DE order endpoint accepts only a limited number of shipments
	 * per request, so a large bulk selection is chunked and each chunk is created
	 * in its own request. A chunk that fails as a whole fails only its own orders,
	 * never the entire selection.
	 *
	 * @param array[] $multiple_orders_args Set of orders args.
	 *
	 * @return array
	 * @throws Exception
	 */
	public function get_dhl_labels( $multiple_orders_args ) {
		$labels = array(
			'labels' => array(),
			'errors' => array(),
		);
		$uom    = get_option( 'woocommerce_weight_unit' );

		/**
		 * Maximum number of shipments sent to the DHL Parcel DE order endpoint per
		 * request. Keep this at or below DHL's documented per-request cap.
		 *
		 * @param int $batch_size Shipments per request.
		 */
		$batch_size = (int) apply_filters( 'pr_shipping_dhl_paket_label_batch_size', 30 );
		$batches    = array_chunk( $multiple_orders_args, max( 1, $batch_size ) );

		foreach ( $batches as $batch ) {
			$items_info      = array();
			$info_by_order   = array();
			$paperless_queue = array();

			foreach ( $batch as $args ) {
				$args['dhl_settings'] = $this->maybe_sandbox( $args['dhl_settings'] );
				try {
					$this->dhl_label->set_arguments( $args );
					$item_info         = new Item_Info( $args, $uom );
					$items_info[]      = $item_info;
					$paperless_queue[] = array(
						'item_info' => $item_info,
						'args'      => $args,
					);

					$info_by_order[ (int) $args['order_details']['order_id'] ] = $item_info;
				} catch ( Exception $e ) {
					$labels['errors'][] = array(
						'order_id' => $args['order_details']['order_id'],
						'message'  => $e->getMessage(),
					);
				}
			}

			if ( empty( $items_info ) ) {
				continue;
			}

			$this->dhl_label->apply_paperless_customs_bulk( $paperless_queue );

			$items = $this->create_chunk_items( $items_info, $labels );
			if ( null === $items ) {
				continue;
			}

			// A multi-package order returns several shipments under the same order reference.
			$items_by_order = array();
			foreach ( $items['items'] ?? array() as $item ) {
				$order_id                      = (int) str_replace( apply_filters( 'pr_shipping_dhl_paket_label_ref_no_prefix', 'order_' ), '', $item->shipmentRefNo );
				$items_by_order[ $order_id ][] = $item;
			}

			// Reuse the single-label save routines so return labels and customs documents are handled identically.
			foreach ( $items_by_order as $order_id => $order_items ) {
				try {
					if ( count( $order_items ) > 1 ) {
						$label_tracking_info = $this->dhl_label->save_multiple_shipments( 'label', $order_id, $order_items );
					} else {
						$label_tracking_info = $this->dhl_label->save_export_files( 'label', $order_id, $order_items[0] );
					}

					if ( isset( $info_by_order[ $order_id ] ) ) {
						$this->dhl_label->record_paperless_customs_result( $order_id, $info_by_order[ $order_id ] );
					}

					$label_tracking_info['order_id']        = $order_id;
					$label_tracking_info['tracking_status'] = '';

					$labels['labels'][] = $label_tracking_info;
				} catch ( Exception $e ) {
					$labels['errors'][] = array(
						'order_id' => $order_id,
						'message'  => $e->getMessage(),
					);
				}
			}

			if ( ! empty( $items['errors'] ) ) {
				foreach ( $items['errors'] as $error ) {
					$labels['errors'][] = array(
						'order_id' => $error['order_id'],
						'message'  => $error['message'],
					);
				}
			}
		}

		return $labels;
	}

	/**
	 * Create one chunk of shipments in a single request, retrying once without Paperless Customs
	 * for the items DHL rejected because of it.
	 *
	 * @param Item_Info[] $items_info The chunk's items.
	 * @param array       $labels     Result set; per-order errors are appended.
	 *
	 * @return array|null The create_items() response, or null when the whole chunk failed.
	 */
	protected function create_chunk_items( array $items_info, array &$labels ) {
		$has_paperless = false;
		foreach ( $items_info as $item_info ) {
			if ( ! empty( $item_info->services['paperlessCustoms'] ) ) {
				$has_paperless = true;
				break;
			}
		}

		try {
			$items = $this->dhl_label->api_client->create_items( $items_info );
		} catch ( Exception $e ) {
			if ( $has_paperless && $this->dhl_label->is_paperless_error( $e->getMessage() ) ) {
				PR_DHL()->log_msg( 'Paperless Customs chunk rejected, retrying without it: ' . $e->getMessage() );
				foreach ( $items_info as $item_info ) {
					if ( ! empty( $item_info->services['paperlessCustoms'] ) ) {
						$this->dhl_label->strip_paperless_customs( $item_info );
					}
				}
				try {
					return $this->dhl_label->api_client->create_items( $items_info );
				} catch ( Exception $retry_e ) {
					$e = $retry_e;
				}
			}

			// A whole-chunk failure applies only to this chunk's orders, so the
			// remaining chunks are still attempted.
			foreach ( $items_info as $item_info ) {
				$labels['errors'][] = array(
					'order_id' => $item_info->args['order_details']['order_id'],
					'message'  => $e->getMessage(),
				);
			}
			return null;
		}

		if ( ! $has_paperless || empty( $items['errors'] ) ) {
			return $items;
		}

		// Partial (207) failure: retry only the orders whose error mentions Paperless Customs.
		$retry_ids = array();
		$kept      = array();
		foreach ( $items['errors'] as $error ) {
			if ( $this->dhl_label->is_paperless_error( $error['message'] ?? '' ) ) {
				$retry_ids[ (int) $error['order_id'] ] = true;
			} else {
				$kept[] = $error;
			}
		}

		$retry_items = array();
		foreach ( $items_info as $item_info ) {
			$order_id = (int) ( $item_info->args['order_details']['order_id'] ?? 0 );
			if ( ! isset( $retry_ids[ $order_id ] ) ) {
				continue;
			}
			if ( ! empty( $item_info->services['paperlessCustoms'] ) ) {
				$this->dhl_label->strip_paperless_customs( $item_info );
				$retry_items[] = $item_info;
			} else {
				// Paperless-looking error but no paperless service on this item: report it unchanged.
				foreach ( $items['errors'] as $error ) {
					if ( (int) $error['order_id'] === $order_id ) {
						$kept[] = $error;
					}
				}
			}
		}

		$items['errors'] = $kept;
		if ( empty( $retry_items ) ) {
			return $items;
		}

		try {
			$retry = $this->dhl_label->api_client->create_items( $retry_items );
		} catch ( Exception $e ) {
			foreach ( $retry_items as $item_info ) {
				$items['errors'][] = array(
					'order_id' => $item_info->args['order_details']['order_id'],
					'message'  => $e->getMessage(),
				);
			}
			return $items;
		}

		$items['items']  = array_merge( $items['items'] ?? array(), $retry['items'] ?? array() );
		$items['errors'] = array_merge( $items['errors'], $retry['errors'] ?? array() );
		if ( ! empty( $retry['warnings'] ) ) {
			$items['warnings'] = array_merge( $items['warnings'] ?? array(), $retry['warnings'] );
		}

		return $items;
	}

	public function delete_dhl_label( $args ) {
		return parent::delete_dhl_label( $this->maybe_sandbox( $args ) );
	}

	public function get_parcel_location( $args ) {
		$args['dhl_settings'] = $this->maybe_sandbox( $args['dhl_settings'] );
		return parent::get_parcel_location( $args );
	}

	/**
	 * Retrieves all of the Deutsche Post settings.
	 *
	 * @since [*next-version*]
	 *
	 * @return array An associative array of the settings keys mapping to their values.
	 */
	public function get_settings() {
		return get_option( 'woocommerce_pr_dhl_paket_settings', array() );
	}

	public function set_dhl_myaccount_info( $value ) {
		update_option( 'woocommerce_pr_dhl_paket_settings', $value );
	}

	public function get_dhl_myaccount_pwd_expiration() {
		return get_option( 'wc_dhl_myaccount_pwd_expiration', '' );
	}

	public function set_dhl_myaccount_pwd_expiration( $value ) {
		update_option( 'wc_dhl_myaccount_pwd_expiration', $value );
	}

	public function get_dhl_booking_text() {
		return get_option( 'wc_dhl_booking_text', '' );
	}

	public function set_dhl_booking_text( $value ) {
		update_option( 'wc_dhl_booking_text', $value );
	}

	public function get_dhl_products_international() {
		$country_code = $this->country_code;

		$germany_int = array(
			'V55PAK'  => esc_html__( 'DHL Paket Connect', 'dhl-for-woocommerce' ),
			'V54EPAK' => esc_html__( 'DHL Europaket (B2B)', 'dhl-for-woocommerce' ),
			'V53WPAK' => esc_html__( 'DHL Paket International', 'dhl-for-woocommerce' ),
			'V66WPI'  => esc_html__( 'DHL Warenpost International', 'dhl-for-woocommerce' ),
		);

		$dhl_prod_int = array();

		switch ( $country_code ) {
			case 'DE':
				$dhl_prod_int = $germany_int;
				break;
			default:
				break;
		}

		return apply_filters( 'pr_shipping_dhl_paket_products_international', $dhl_prod_int );
	}

	public function get_dhl_products_domestic() {
		$country_code = $this->country_code;

		$germany_dom = array(
			'V01PAK'  => esc_html__( 'DHL Paket', 'dhl-for-woocommerce' ),
			'V01PRIO' => esc_html__( 'DHL Paket PRIO', 'dhl-for-woocommerce' ),
			'V62KP'   => esc_html__( 'DHL Kleinpaket', 'dhl-for-woocommerce' ),
		);

		$dhl_prod_dom = array();

		switch ( $country_code ) {
			case 'DE':
				$dhl_prod_dom = $germany_dom;
				break;
			default:
				break;
		}

		return apply_filters( 'pr_shipping_dhl_paket_products_domestic', $dhl_prod_dom );
	}

	/**
	 * The first transfer day sent to DHL as the day lookup's startDate: today, or the next day after
	 * the cut-off time, moved past Sundays, the excluded transfer days and German public holidays.
	 *
	 * @since 4.1.3 Moved out of get_dhl_preferred_day_time(); holidays come from get_de_public_holidays().
	 *
	 * @param string        $cutoff_time          Cut-off time, e.g. 12:00.
	 * @param array         $exclude_working_days Excluded transfer days keyed by English short name.
	 * @param DateTime|null $now                  Current time, for tests. Defaults to now.
	 *
	 * @return string Y-m-d.
	 */
	protected function get_preferred_day_start_date( $cutoff_time, $exclude_working_days, $now = null ) {
		// Always exclude Sunday
		$exclude_sun           = array( 'Sun' => esc_html__( 'sun', 'dhl-for-woocommerce' ) );
		$exclude_working_days += $exclude_sun;
		$day_counter           = 0;

		// Get existing timezone to reset afterwards
		// $current_timzone = date_default_timezone_get();

		// Always set and get DE timezone and check against it.
		// date_default_timezone_set('Europe/Berlin');
		// Get existing time locale
		// $current_locale = setlocale(LC_TIME, 0);
		// Set time locale based on WP locale setting (Settings->General)
		// $wp_locale = get_locale();
		// setlocale(LC_TIME, $wp_locale);
		// setlocale(LC_TIME, 'de_DE', 'deu_deu', 'de_DE.utf8', 'German', 'deu/ger', 'de_DE@euro', 'de', 'ge');

		$tz_obj             = new DateTimeZone( 'Europe/Berlin' );
		$today              = null === $now ? new DateTime( 'now', $tz_obj ) : ( clone $now )->setTimezone( $tz_obj );
		$today_de_timestamp = $today->getTimestamp();

		$week_day  = $today->format( 'D' );
		$week_date = $today->format( 'Y-m-d' );
		$week_time = $today->format( 'H:i' );

		// Compare week day with key since key includes capital letter in beginning and will work for English AND German!
		// Check if today is a working day...
		if ( ( ! array_key_exists( $week_day, $exclude_working_days ) ) && ( ! in_array( $week_date, self::get_de_public_holidays( (int) $today->format( 'Y' ) ), true ) ) ) {
			// ... and check if after cutoff time if today is a transfer day
			if ( $today_de_timestamp >= strtotime( $cutoff_time, $today_de_timestamp ) ) {
				// If the cut off time has been passed, then add a day
				$today->add( new DateInterval( 'P1D' ) ); // Add 1 day
				$week_day  = $today->format( 'D' );
				$week_date = $today->format( 'Y-m-d' );

				++$day_counter;

			}
		}

		// Make sure the next transfer days are working days
		while ( array_key_exists( $week_day, $exclude_working_days ) || in_array( $week_date, self::get_de_public_holidays( (int) $today->format( 'Y' ) ), true ) ) {
			$today->add( new DateInterval( 'P1D' ) ); // Add 1 day
			$week_day  = $today->format( 'D' );
			$week_date = $today->format( 'Y-m-d' );

			++$day_counter;
		}

		return $week_date;
	}

	public function get_dhl_preferred_day_time( $postcode, $account_num, $cutoff_time = '12:00', $exclude_working_days = array() ) {
		$args['postcode']   = $postcode;
		$args['start_date'] = $this->get_preferred_day_start_date( $cutoff_time, $exclude_working_days );
		$settings           = $this->get_settings();

		if ( isset( $settings['dhl_sandbox'] ) && ( $settings['dhl_sandbox'] == 'yes' ) ) {
			$sandbox_info        = $this->sandbox_info();
			$args['account_num'] = $sandbox_info['rest_api_account_no'];
		} else {
			$args['account_num'] = $account_num;
		}

		$dhl_parcel_services = new PR_DHL_API_REST_Parcel();
		$preferred_services  = $dhl_parcel_services->get_dhl_parcel_services( $args );

		$preferred_day_time                  = array();
		$preferred_day_time['preferred_day'] = $this->get_dhl_preferred_day( $preferred_services );

		// Reset time locael
		// setlocale(LC_TIME, $current_locale);
		// Reset timezone to not affect any other plugins
		// date_default_timezone_set($current_timzone);

		return $preferred_day_time;
	}

	/**
	 * Whether a delivery day can be offered and booked: a real Y-m-d date that is neither a Sunday
	 * nor a German nationwide public holiday. DHL lists both in its day lookup but refuses them on
	 * the label.
	 *
	 * @since 4.1.3
	 *
	 * @param mixed $date Date as Y-m-d.
	 *
	 * @return bool
	 */
	public static function is_bookable_preferred_day( $date ) {
		if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}

		$day = DateTime::createFromFormat( '!Y-m-d', $date );

		return $day && $day->format( 'Y-m-d' ) === $date && 'Sun' !== $day->format( 'D' ) && ! in_array( $date, self::get_de_public_holidays( (int) $day->format( 'Y' ) ), true );
	}

	/**
	 * The German nationwide public holidays of a year, as Y-m-d. Regional holidays are not included.
	 *
	 * @since 4.1.3
	 *
	 * @param int $year The year.
	 *
	 * @return string[]
	 */
	public static function get_de_public_holidays( $year ) {
		// Easter Sunday (Gregorian computus, so no calendar extension is needed).
		$a     = $year % 19;
		$b     = intdiv( $year, 100 );
		$c     = $year % 100;
		$h     = ( 19 * $a + $b - intdiv( $b, 4 ) - intdiv( 8 * $b + 13, 25 ) + 15 ) % 30;
		$l     = ( 32 + 2 * ( $b % 4 ) + 2 * intdiv( $c, 4 ) - $h - $c % 4 ) % 7;
		$m     = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$day   = ( $h + $l - 7 * $m + 114 ) % 31 + 1;

		$easter = new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $day ) );

		$holidays = array( "{$year}-01-01", "{$year}-05-01", "{$year}-10-03", "{$year}-12-25", "{$year}-12-26" );

		// Good Friday, Easter Monday, Ascension Day, Whit Monday.
		foreach ( array( -2, 1, 39, 50 ) as $offset ) {
			$holidays[] = $easter->modify( sprintf( '%+d days', $offset ) )->format( 'Y-m-d' );
		}

		return $holidays;
	}

	/**
	 * Builds the delivery day options from the DHL availableServices response, without Sundays
	 * and German nationwide public holidays.
	 *
	 * @param object $preferred_services DHL availableServices response.
	 *
	 * @return array Day name keyed by Y-m-d, with a leading 'none' option, or an empty array.
	 */
	protected function get_dhl_preferred_day( $preferred_services ) {
		$day_of_week_arr = array(
			'1' => esc_html__( 'Mon', 'dhl-for-woocommerce' ),
			'2' => esc_html__( 'Tue', 'dhl-for-woocommerce' ),
			'3' => esc_html__( 'Wed', 'dhl-for-woocommerce' ),
			'4' => esc_html__( 'Thu', 'dhl-for-woocommerce' ),
			'5' => esc_html__( 'Fri', 'dhl-for-woocommerce' ),
			'6' => esc_html__( 'Sat', 'dhl-for-woocommerce' ),
			'7' => esc_html__( 'Sun', 'dhl-for-woocommerce' ),
		);

		$preferred_days = array();
		if ( isset( $preferred_services->preferredDay->available ) && $preferred_services->preferredDay->available && isset( $preferred_services->preferredDay->validDays ) ) {

			foreach ( $preferred_services->preferredDay->validDays as $days_value ) {
				// Read in DHL's own offset (local midnight, e.g. +01:00): converting it to UTC would move it to the day before.
				$day = empty( $days_value->start ) ? false : date_create( $days_value->start );

				if ( ! $day || ! self::is_bookable_preferred_day( $day->format( 'Y-m-d' ) ) ) {
					continue;
				}

				$preferred_days[ $day->format( 'Y-m-d' ) ] = $day_of_week_arr[ $day->format( 'N' ) ];
			}

			if ( ! empty( $preferred_days ) ) {
				array_unshift( $preferred_days, esc_html__( 'none', 'dhl-for-woocommerce' ) );
			}
		}

		return $preferred_days;
	}

	public function get_dhl_duties() {
		$duties = parent::get_dhl_duties();

		$duties_paket = array(
			'DXV' => esc_html__( 'Delivery Duty Paid (excl. VAT )', 'dhl-for-woocommerce' ),
			'DDX' => esc_html__( 'Delivery Duty Paid (excl. Duties, taxes and VAT)', 'dhl-for-woocommerce' ),
		);
		$duties      += $duties_paket;

		return $duties;
	}

	public function get_dhl_visual_age() {
		$visual_age = array(
			'0'   => _x( 'none', 'age context', 'dhl-for-woocommerce' ),
			'A16' => esc_html__( 'Minimum age of 16', 'dhl-for-woocommerce' ),
			'A18' => esc_html__( 'Minimum age of 18', 'dhl-for-woocommerce' ),
		);
		return $visual_age;
	}

	public function sandbox_info() {
		return array(
			'username'            => '2222222222_01',
			'pass'                => 'pass',
			'account_no'          => '2222222222',
			'rest_api_account_no' => '3333333333',
		);
	}

	public function get_my_account() {
		return $this->dhl_my_account->get_dhl_my_account();
	}
}
