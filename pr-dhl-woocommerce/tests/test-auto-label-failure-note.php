<?php
/**
 * Standalone tests for the automatic label on order status change.
 *
 * Covers PR_DHL_WC_Order_Paket::create_label_on_status_changed() without a WordPress
 * bootstrap: the parent order class is replaced by a stub that returns preset label
 * creation messages, so only the failure note and log handling is exercised.
 *
 * Run: php tests/test-auto-label-failure-note.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = null ) {
			return $text;
		}
	}
	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( $text ) {
			return trim( strip_tags( $text ) );
		}
	}
	if ( ! function_exists( 'wc_get_order' ) ) {
		function wc_get_order( $order_id ) {
			return null;
		}
	}

	if ( ! class_exists( 'WC_Order' ) ) {
		/**
		 * Order stand-in that records its notes.
		 */
		class WC_Order {
			/** @var array Notes added to the order. */
			public $notes = array();

			/**
			 * Returns the order number.
			 *
			 * @return string
			 */
			public function get_order_number() {
				return '1042';
			}

			/**
			 * Records an order note.
			 *
			 * @param string $note Note text.
			 * @param int    $is_customer_note Whether the note is for the customer.
			 */
			public function add_order_note( $note, $is_customer_note = 0 ) {
				$this->notes[] = array( $note, $is_customer_note );
			}
		}
	}

	/**
	 * Plugin stand-in that records log lines.
	 */
	class PR_DHL_Test_Plugin {
		/** @var array Logged messages. */
		public $log = array();

		/**
		 * Records a log message.
		 *
		 * @param string $msg Message.
		 */
		public function log_msg( $msg ) {
			$this->log[] = $msg;
		}
	}

	$pr_dhl_test_plugin = new PR_DHL_Test_Plugin();

	if ( ! function_exists( 'PR_DHL' ) ) {
		function PR_DHL() {
			global $pr_dhl_test_plugin;
			return $pr_dhl_test_plugin;
		}
	}

	/**
	 * Parent order class stand-in: label creation returns preset messages.
	 */
	abstract class PR_DHL_WC_Order {
		/** @var array Plugin settings. */
		protected $shipping_dhl_settings = array();

		/** @var array Messages process_bulk_actions() returns. */
		public $test_messages = array();

		/** @var array Tracking data get_dhl_label_tracking() returns. */
		public $test_tracking = array();

		/** @var int How often label creation ran. */
		public $test_calls = 0;

		public function process_bulk_actions( $action, $order_ids, $dhl_force_product = false, $is_force_product_dom = false ) {
			++$this->test_calls;
			return $this->test_messages;
		}

		public function get_dhl_label_tracking( $order_id ) {
			return $this->test_tracking;
		}
	}

	require __DIR__ . '/../includes/class-pr-dhl-wc-order-paket.php';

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

	/**
	 * Run the status change hook against preset label creation results.
	 *
	 * @param array  $messages  Messages label creation returns.
	 * @param array  $tracking  Tracking data after label creation.
	 * @param string $status_to The new order status.
	 * @return array The order, the handler and the log lines.
	 */
	function pr_dhl_run_status_change( array $messages, array $tracking, $status_to = 'processing' ) {
		global $pr_dhl_test_plugin;

		$pr_dhl_test_plugin->log = array();

		$ref     = new \ReflectionClass( PR_DHL_WC_Order_Paket::class );
		$handler = $ref->newInstanceWithoutConstructor();

		$settings = $ref->getProperty( 'shipping_dhl_settings' );
		$settings->setAccessible( true );
		$settings->setValue( $handler, array( 'dhl_create_label_on_status' => 'wc-processing' ) );

		$handler->test_messages = $messages;
		$handler->test_tracking = $tracking;

		$order = new WC_Order();
		$handler->create_label_on_status_changed( 1042, 'pending', $status_to, $order );

		return array( $order, $handler, $pr_dhl_test_plugin->log );
	}

	$bulk_file_error = array(
		'message' => 'There are no files to merge.',
		'type'    => 'error',
	);

	// Label created: no note, nothing logged.
	list( $order, $handler, $log ) = pr_dhl_run_status_change(
		array(
			array(
				'message' => 'Order #1042: DHL Label created.',
				'type'    => 'success',
			),
		),
		array( 'tracking_number' => '00340434161094042557' )
	);
	pr_dhl_assert( 'Label created: label creation runs once', $handler->test_calls, 1 );
	pr_dhl_assert( 'Label created: no order note', $order->notes, array() );
	pr_dhl_assert( 'Label created: nothing logged', $log, array() );

	// Other status: label creation does not run.
	list( $order, $handler, $log ) = pr_dhl_run_status_change( array(), array(), 'completed' );
	pr_dhl_assert( 'Other status: label creation does not run', $handler->test_calls, 0 );
	pr_dhl_assert( 'Other status: no order note', $order->notes, array() );

	// DHL rejects the label: a private note carries DHL's reason, without the order prefix.
	list( $order, $handler, $log ) = pr_dhl_run_status_change(
		array(
			array(
				'message' => 'Order #1042: The address could not be validated. Please check the house number.',
				'type'    => 'error',
			),
			$bulk_file_error,
		),
		array()
	);
	pr_dhl_assert(
		'DHL rejects the label: private order note with DHL\'s reason',
		$order->notes,
		array( array( 'DHL label could not be created automatically: The address could not be validated. Please check the house number.', 0 ) )
	);
	pr_dhl_assert(
		'DHL rejects the label: reason written to the log',
		$log,
		array( 'Automatic DHL label for order #1042 could not be created: The address could not be validated. Please check the house number.' )
	);

	// Several errors for the order are joined; another order's error is ignored.
	list( $order ) = pr_dhl_run_status_change(
		array(
			array(
				'message' => 'Order #1042: Error one.',
				'type'    => 'error',
			),
			array(
				'message' => 'Order #999: Not this order.',
				'type'    => 'error',
			),
			array(
				'message' => 'Order #1042: Error two.',
				'type'    => 'error',
			),
		),
		array()
	);
	pr_dhl_assert(
		'Several errors: joined, other orders ignored',
		$order->notes[0][0] ?? null,
		'DHL label could not be created automatically: Error one. Error two.'
	);

	// DHL's HTML error list becomes one line of plain text.
	list( $order ) = pr_dhl_run_status_change(
		array(
			array(
				'message' => 'Order #1042: Error creating label: <br><strong class="wc_dhl_error">Error : </strong><ul class="wc_dhl_error"><li>( consignee ) : The address is not codeable.</li></ul>',
				'type'    => 'error',
			),
		),
		array()
	);
	pr_dhl_assert(
		'HTML error: flattened to plain text',
		$order->notes[0][0] ?? null,
		'DHL label could not be created automatically: Error creating label: Error : ( consignee ) : The address is not codeable.'
	);

	// No order-specific reason: a generic reason, not the bulk file error.
	list( $order ) = pr_dhl_run_status_change( array( $bulk_file_error ), array() );
	pr_dhl_assert(
		'No reason returned: generic reason in the note',
		$order->notes[0][0] ?? null,
		'DHL label could not be created automatically: DHL did not return a reason. Check the DHL log for details.'
	);

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
