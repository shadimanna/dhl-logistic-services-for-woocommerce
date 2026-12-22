<?php
/**
 * Standalone tests for the automatic label on order status change.
 *
 * Covers PR_DHL_WC_Order_Paket::create_label_on_status_changed() without a WordPress
 * bootstrap: the parent order class is replaced by a stub that returns label creation
 * messages built the way process_bulk_actions() builds them, so only the failure note
 * and log handling is exercised.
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
	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = null ) {
			return esc_html( $text );
		}
	}
	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $text ) {
			// Like wp_kses_post(), normalise a bare ampersand to an entity and keep the markup.
			return preg_replace( '/&(?![a-zA-Z]+;|#[0-9]+;)/', '&amp;', (string) $text );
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
			/** @var string The order number. */
			public $number = '1042';

			/** @var array Notes added to the order. */
			public $notes = array();

			/**
			 * Returns the order number.
			 *
			 * @return string
			 */
			public function get_order_number() {
				return $this->number;
			}

			/**
			 * Records an order note.
			 *
			 * @param string $note             Note text.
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
	 * Parent order class stand-in: label creation returns preset messages or throws.
	 */
	abstract class PR_DHL_WC_Order {
		/** @var array Plugin settings. */
		protected $shipping_dhl_settings = array();

		/** @var array Messages process_bulk_actions() returns. */
		public $test_messages = array();

		/** @var array Tracking data get_dhl_label_tracking() returns. */
		public $test_tracking = array();

		/** @var Exception|null Exception process_bulk_actions() throws. */
		public $test_exception = null;

		/** @var int How often label creation ran. */
		public $test_calls = 0;

		public function process_bulk_actions( $action, $order_ids, $dhl_force_product = false, $is_force_product_dom = false ) {
			++$this->test_calls;

			if ( $this->test_exception ) {
				throw $this->test_exception;
			}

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
	 * An error as process_bulk_actions() reports an exception for a single label.
	 *
	 * @param string $order_number The order number.
	 * @param string $error        The error message.
	 * @return array
	 */
	function pr_dhl_single_error( $order_number, $error ) {
		return array(
			'message' => sprintf( esc_html__( 'Order #%1$s: %2$s', 'dhl-for-woocommerce' ), esc_html( $order_number ), $error ),
			'type'    => 'error',
		);
	}

	/**
	 * An error as process_bulk_actions() reports it from a batch request.
	 *
	 * @param string $order_number The order number.
	 * @param string $error        The error message.
	 * @return array
	 */
	function pr_dhl_batch_error( $order_number, $error ) {
		return array(
			'message' => wp_kses_post( sprintf( __( 'Order #%1$s: %2$s', 'dhl-for-woocommerce' ), $order_number, $error ) ),
			'type'    => 'error',
		);
	}

	/**
	 * Run the status change hook against preset label creation results.
	 *
	 * @param array          $messages     Messages label creation returns.
	 * @param array          $tracking     Tracking data after label creation.
	 * @param string         $status_to    The new order status.
	 * @param string         $order_number The order number.
	 * @param Exception|null $exception    Exception label creation throws.
	 * @return array The order, the handler and the log lines.
	 */
	function pr_dhl_run_status_change( array $messages, array $tracking, $status_to = 'processing', $order_number = '1042', $exception = null ) {
		global $pr_dhl_test_plugin;

		$pr_dhl_test_plugin->log = array();

		$ref     = new \ReflectionClass( PR_DHL_WC_Order_Paket::class );
		$handler = $ref->newInstanceWithoutConstructor();

		$settings = $ref->getProperty( 'shipping_dhl_settings' );
		$settings->setAccessible( true );
		$settings->setValue( $handler, array( 'dhl_create_label_on_status' => 'wc-processing' ) );

		$handler->test_messages  = $messages;
		$handler->test_tracking  = $tracking;
		$handler->test_exception = $exception;

		$order         = new WC_Order();
		$order->number = $order_number;
		$handler->create_label_on_status_changed( 1042, 'pending', $status_to, $order );

		return array( $order, $handler, $pr_dhl_test_plugin->log );
	}

	$note_prefix     = 'DHL label could not be created automatically: ';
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

	// The order already had a label: label creation skips it and no note is added.
	list( $order ) = pr_dhl_run_status_change( array( $bulk_file_error ), array( 'tracking_number' => '00340434161094042557' ) );
	pr_dhl_assert( 'Label already existed: no order note', $order->notes, array() );

	// Other status: label creation does not run.
	list( $order, $handler ) = pr_dhl_run_status_change( array(), array(), 'completed' );
	pr_dhl_assert( 'Other status: label creation does not run', $handler->test_calls, 0 );
	pr_dhl_assert( 'Other status: no order note', $order->notes, array() );

	// DHL rejects the label in a batch: a private note carries DHL's reason, without the order prefix.
	list( $order, $handler, $log ) = pr_dhl_run_status_change(
		array(
			pr_dhl_batch_error( '1042', 'Error creating label: <br><strong class="wc_dhl_error">Error : </strong><ul class="wc_dhl_error"><li>( consignee ) : The street entered could not be found.</li></ul>' ),
			$bulk_file_error,
		),
		array()
	);
	pr_dhl_assert(
		'Batch error: private order note with DHL\'s reason as plain text',
		$order->notes,
		array( array( $note_prefix . 'Error creating label: Error : ( consignee ) : The street entered could not be found.', 0 ) )
	);
	pr_dhl_assert(
		'Batch error: reason written to the log',
		$log,
		array( 'Automatic DHL label for order #1042 could not be created: Error creating label: Error : ( consignee ) : The street entered could not be found.' )
	);

	// A single label error, as caught from the API exception.
	list( $order ) = pr_dhl_run_status_change( array( pr_dhl_single_error( '1042', 'Shipping street number is missing!' ), $bulk_file_error ), array() );
	pr_dhl_assert( 'Single error: reason in the note', $order->notes[0][0] ?? null, $note_prefix . 'Shipping street number is missing!' );

	// An order number with characters that escaping changes still finds its reason, decoded.
	$odd_number = "A&B-1'2";
	list( $order ) = pr_dhl_run_status_change( array( pr_dhl_single_error( $odd_number, "Street can't be found" ) ), array(), 'processing', $odd_number );
	pr_dhl_assert( 'Escaped order number (single): reason found', $order->notes[0][0] ?? null, $note_prefix . "Street can't be found" );

	list( $order ) = pr_dhl_run_status_change( array( pr_dhl_batch_error( $odd_number, 'Müller & Söhne: street not found' ) ), array(), 'processing', $odd_number );
	pr_dhl_assert( 'Escaped order number (batch): reason found and decoded', $order->notes[0][0] ?? null, $note_prefix . 'Müller & Söhne: street not found' );

	// Several errors for the order are joined; another order's error is ignored.
	list( $order ) = pr_dhl_run_status_change(
		array(
			pr_dhl_batch_error( '1042', 'Error one.' ),
			pr_dhl_batch_error( '999', 'Not this order.' ),
			pr_dhl_batch_error( '1042', 'Error two.' ),
		),
		array()
	);
	pr_dhl_assert( 'Several errors: joined, other orders ignored', $order->notes[0][0] ?? null, $note_prefix . 'Error one. Error two.' );

	// No order-specific reason: a generic reason, not the bulk file error or the "not reported" message.
	$generic = $note_prefix . 'DHL did not return a reason. Create the label from the order to see the error.';

	list( $order ) = pr_dhl_run_status_change( array( $bulk_file_error ), array() );
	pr_dhl_assert( 'No reason returned: generic reason in the note', $order->notes[0][0] ?? null, $generic );

	list( $order ) = pr_dhl_run_status_change(
		array(
			array(
				'message' => sprintf( esc_html__( 'Order #%s: DHL label could not be created.', 'dhl-for-woocommerce' ), esc_html( '1042' ) ),
				'type'    => 'error',
			),
		),
		array()
	);
	pr_dhl_assert( 'Order not reported by DHL: generic reason, not a repeat', $order->notes[0][0] ?? null, $generic );

	// Label creation throws before reaching DHL: the exception becomes the reason instead of escaping.
	list( $order, $handler, $log ) = pr_dhl_run_status_change( array(), array(), 'processing', '1042', new Exception( 'The DHL API could not be loaded.' ) );
	pr_dhl_assert( 'Exception: reason in the note', $order->notes[0][0] ?? null, $note_prefix . 'The DHL API could not be loaded.' );
	pr_dhl_assert( 'Exception: reason logged', $log, array( 'Automatic DHL label for order #1042 could not be created: The DHL API could not be loaded.' ) );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
