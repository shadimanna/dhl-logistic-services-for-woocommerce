<?php
/**
 * Standalone tests for the "Send Customer Email" consent rule.
 *
 * Covers PR_DHL_WC_Order_Paket::can_send_customer_email() over every shop setting and saved order answer,
 * and what the classic checkout saves, without a WordPress bootstrap: the classes are instantiated without
 * their constructors and the protected parts are reached via reflection.
 *
 * Run: php tests/test-customer-email-consent.php
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	/**
	 * Stand-in for the plugin's main object.
	 */
	class PR_DHL_Test_Plugin {
		/**
		 * Label items saved through the order handler, per order ID.
		 *
		 * @var array
		 */
		public $saved = array();

		/**
		 * The shop is in Germany.
		 *
		 * @return string
		 */
		public function get_base_country() {
			return 'DE';
		}

		/**
		 * Returns itself as the order handler.
		 *
		 * @return PR_DHL_Test_Plugin
		 */
		public function get_pr_dhl_wc_order() {
			return $this;
		}

		/**
		 * Records saved label items.
		 *
		 * @param int   $order_id Order ID.
		 * @param array $items    Items.
		 */
		public function save_dhl_label_items( $order_id, $items ) {
			$this->saved[ $order_id ] = $items;
		}
	}

	/**
	 * Stand-in for the WooCommerce customer.
	 */
	class PR_DHL_Test_Customer {
		/**
		 * Shipping and billing country.
		 *
		 * @var string
		 */
		public $country = 'DE';

		/**
		 * Billing country.
		 *
		 * @return string
		 */
		public function get_billing_country() {
			return $this->country;
		}

		/**
		 * Shipping country.
		 *
		 * @return string
		 */
		public function get_shipping_country() {
			return $this->country;
		}
	}

	$GLOBALS['pr_dhl_test_plugin'] = new PR_DHL_Test_Plugin();
	$GLOBALS['pr_dhl_test_wc']     = (object) array( 'customer' => new PR_DHL_Test_Customer() );

	/**
	 * Returns the plugin stand-in.
	 *
	 * @return PR_DHL_Test_Plugin
	 */
	function PR_DHL() {
		return $GLOBALS['pr_dhl_test_plugin'];
	}

	/**
	 * Returns the WooCommerce stand-in.
	 *
	 * @return object
	 */
	function WC() {
		return $GLOBALS['pr_dhl_test_wc'];
	}

	/**
	 * Stub of wp_unslash().
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return $value;
	}

	/**
	 * Stub of wc_clean().
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	function wc_clean( $value ) {
		return is_array( $value ) ? array_map( 'wc_clean', $value ) : trim( (string) $value );
	}

	require __DIR__ . '/../includes/abstract-pr-dhl-wc-order.php';
	require __DIR__ . '/../includes/class-pr-dhl-wc-order-paket.php';
	require __DIR__ . '/../includes/front-end/class-pr-dhl-front-end-paket.php';
	require __DIR__ . '/../includes/REST_API/Parcel_DE/Item_Info.php';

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
	 * Whether a label for an order with these items may send the customer's email under the setting.
	 *
	 * @param string $setting Shop setting.
	 * @param array  $items   The order's saved label items.
	 * @return bool
	 */
	function pr_dhl_can_send( $setting, array $items ) {
		$order = ( new ReflectionClass( 'PR_DHL_WC_Order_Paket' ) )->newInstanceWithoutConstructor();

		$settings = new ReflectionProperty( 'PR_DHL_WC_Order', 'shipping_dhl_settings' );
		$settings->setAccessible( true );
		$settings->setValue( $order, array( 'dhl_email_notification' => $setting ) );

		$method = new ReflectionMethod( 'PR_DHL_WC_Order_Paket', 'can_send_customer_email' );
		$method->setAccessible( true );

		return $method->invoke( $order, $items );
	}

	$answers  = array(
		'yes'     => array( 'pr_dhl_email_notification' => 'yes' ),
		"'1'"     => array( 'pr_dhl_email_notification' => '1' ),
		'no'      => array( 'pr_dhl_email_notification' => 'no' ),
		'empty'   => array( 'pr_dhl_email_notification' => '' ),
		'missing' => array(),
	);
	$expected = array(
		'sendviatc' => array( true, true, false, true, true ),
		'yes'       => array( true, true, false, false, false ),
		'no'        => array( false, false, false, false, false ),
		''          => array( true, true, false, false, false ),
	);

	foreach ( $expected as $setting => $sends ) {
		$i = 0;
		foreach ( $answers as $answer => $items ) {
			pr_dhl_assert( sprintf( 'setting %s, order answer %s: %s', var_export( $setting, true ), $answer, $sends[ $i ] ? 'sent' : 'not sent' ), pr_dhl_can_send( $setting, $items ), $sends[ $i ] );
			++$i;
		}
	}

	/**
	 * Places a classic checkout order and returns what was saved for it.
	 *
	 * @param string      $country Customer country.
	 * @param string|null $posted  Posted checkbox value, or null when not posted.
	 * @return array|null
	 */
	function pr_dhl_classic_checkout( $country, $posted ) {
		static $order_id = 0;
		++$order_id;

		WC()->customer->country = $country;
		$_POST                  = null === $posted ? array() : array( 'pr_dhl_email_notification' => $posted );

		$front_end = ( new ReflectionClass( 'PR_DHL_Front_End_Paket' ) )->newInstanceWithoutConstructor();
		$front_end->process_email_notification_fields( $order_id, array() );

		return isset( PR_DHL()->saved[ $order_id ] ) ? PR_DHL()->saved[ $order_id ] : null;
	}

	pr_dhl_assert( 'classic checkout, ticked: saves yes', pr_dhl_classic_checkout( 'DE', '1' ), array( 'pr_dhl_email_notification' => 'yes' ) );
	pr_dhl_assert( 'classic checkout, unticked: saves no', pr_dhl_classic_checkout( 'DE', null ), array( 'pr_dhl_email_notification' => 'no' ) );
	pr_dhl_assert( 'classic checkout, unexpected value: saves no', pr_dhl_classic_checkout( 'DE', 'sendviatc' ), array( 'pr_dhl_email_notification' => 'no' ) );
	pr_dhl_assert( 'classic checkout, array value: saves no', pr_dhl_classic_checkout( 'DE', array( 'yes' ) ), array( 'pr_dhl_email_notification' => 'no' ) );
	pr_dhl_assert( 'classic checkout outside Germany (checkbox not shown): saves nothing', pr_dhl_classic_checkout( 'AT', null ), null );

	/**
	 * Consignee contact details left after Item_Info drops what the shop does not send.
	 *
	 * @param array  $settings Shop settings (email_notification, phone_notification).
	 * @param array  $services Parsed services.
	 * @param string $consent  The order's resolved email_notification (yes or no), or empty when not set.
	 * @return array
	 */
	function pr_dhl_contact( array $settings, array $services = array(), $consent = '' ) {
		$info = ( new ReflectionClass( 'PR\DHL\REST_API\Parcel_DE\Item_Info' ) )->newInstanceWithoutConstructor();

		$info->args           = array(
			'dhl_settings'  => $settings,
			'order_details' => '' === $consent ? array() : array( 'email_notification' => $consent ),
		);
		$info->services       = $services;
		$info->contactAddress = array(
			'name1' => 'Customer',
			'email' => 'customer@example.com',
			'phone' => '0301234',
		);

		$method = new ReflectionMethod( $info, 'remove_unsent_contact_details' );
		$method->setAccessible( true );
		$method->invoke( $info );

		return array_keys( $info->contactAddress );
	}

	$send_both = array(
		'email_notification' => 'sendviatc',
		'phone_notification' => 'sendviatc',
	);
	$send_none = array(
		'email_notification' => 'no',
		'phone_notification' => 'no',
	);

	pr_dhl_assert( 'consignee: sent settings keep email and phone', pr_dhl_contact( $send_both ), array( 'name1', 'email', 'phone' ) );
	$confirm = array( 'email_notification' => 'yes' );

	pr_dhl_assert( 'consignee: customer confirmation with consent keeps the email', pr_dhl_contact( $confirm, array(), 'yes' ), array( 'name1', 'email', 'phone' ) );
	pr_dhl_assert( 'consignee: customer confirmation without consent drops the email, keeps the phone', pr_dhl_contact( $confirm, array(), 'no' ), array( 'name1', 'phone' ) );
	pr_dhl_assert( 'consignee: customer confirmation without consent keeps the email for Closest Drop Point', pr_dhl_contact( $confirm, array( 'closestDropPoint' => 'yes' ), 'no' ), array( 'name1', 'email', 'phone' ) );
	pr_dhl_assert( 'consignee: customer confirmation without consent keeps the email for One-Time Code', pr_dhl_contact( $confirm, array( 'oneTimeCode' => 'yes' ), 'no' ), array( 'name1', 'email', 'phone' ) );
	pr_dhl_assert( 'consignee: T&C with the order set to no keeps the address email', pr_dhl_contact( $send_both, array(), 'no' ), array( 'name1', 'email', 'phone' ) );
	pr_dhl_assert( 'consignee: "Do not send" drops email and phone', pr_dhl_contact( $send_none ), array( 'name1' ) );
	pr_dhl_assert( 'consignee: "Do not send" keeps both for Closest Drop Point', pr_dhl_contact( $send_none, array( 'closestDropPoint' => 'yes' ) ), array( 'name1', 'email', 'phone' ) );
	pr_dhl_assert( 'consignee: "Do not send" keeps the email for One-Time Code', pr_dhl_contact( $send_none, array( 'oneTimeCode' => 'yes' ) ), array( 'name1', 'email' ) );
	pr_dhl_assert( 'consignee: unticked services do not count as booked', pr_dhl_contact( $send_none, array( 'closestDropPoint' => 'no', 'oneTimeCode' => '' ) ), array( 'name1' ) );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
