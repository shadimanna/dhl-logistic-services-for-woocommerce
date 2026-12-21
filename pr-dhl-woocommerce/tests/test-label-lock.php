<?php
/**
 * Standalone tests for the per-order lock around "Generate Label" in the order meta box.
 *
 * Drives PR_DHL_WC_Order::save_meta_box_ajax() for DHL Paket (base class) and Deutsche Post without a
 * WordPress bootstrap: WordPress functions, $wpdb and the DHL API are stubbed, and the order data is held
 * in memory by small test subclasses.
 *
 * Run: php tests/test-label-lock.php
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	/**
	 * Thrown by the wp_send_json() stub to end the handler, as wp_die() does.
	 */
	class PR_DHL_Test_Json_Sent extends Exception {
		/**
		 * The JSON response.
		 *
		 * @var array
		 */
		public $response;

		/**
		 * Constructor.
		 *
		 * @param array $response The JSON response.
		 */
		public function __construct( $response ) {
			parent::__construct( 'json sent' );
			$this->response = $response;
		}
	}

	/**
	 * Stand-in for $wpdb: answers GET_LOCK with a scripted value and records lock queries.
	 */
	class PR_DHL_Test_Wpdb {
		/**
		 * Table prefix.
		 *
		 * @var string
		 */
		public $prefix = 'wp_';

		/**
		 * Last database error.
		 *
		 * @var string
		 */
		public $last_error = '';

		/**
		 * Value GET_LOCK returns: '1', '0' or null.
		 *
		 * @var string|null
		 */
		public $lock_result = '1';

		/**
		 * Lock queries run, in order.
		 *
		 * @var array
		 */
		public $queries = array();

		/**
		 * Formats a query like $wpdb->prepare() for the string placeholders used here.
		 *
		 * @param string $query Query with %s placeholders.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
		}

		/**
		 * Records the query and returns the scripted lock result.
		 *
		 * @param string $query Query.
		 * @return string|null
		 */
		public function get_var( $query ) {
			$this->queries[] = $query;
			return 0 === strpos( $query, 'SELECT GET_LOCK' ) ? $this->lock_result : '1';
		}

		/**
		 * Toggles error output; returns the previous state.
		 *
		 * @param bool $suppress Whether to suppress.
		 * @return bool
		 */
		public function suppress_errors( $suppress = true ) {
			return false;
		}
	}

	/**
	 * Stand-in for the DHL API object: counts label requests and can fail them.
	 */
	class PR_DHL_Test_Api {
		/**
		 * Number of get_dhl_label() calls.
		 *
		 * @var int
		 */
		public $calls = 0;

		/**
		 * Throwable to raise from get_dhl_label(), or null.
		 *
		 * @var Throwable|null
		 */
		public $fail = null;

		/**
		 * Fake label request.
		 *
		 * @param array $args Label args.
		 * @return array
		 */
		public function get_dhl_label( $args ) {
			++$this->calls;
			if ( $this->fail ) {
				throw $this->fail;
			}
			return array( 'tracking_number' => 'T' . $this->calls );
		}
	}

	/**
	 * Stand-in for the plugin's main object.
	 */
	class PR_DHL_Test_Plugin {
		/**
		 * The DHL API stand-in.
		 *
		 * @var PR_DHL_Test_Api
		 */
		public $api;

		/**
		 * Logged messages.
		 *
		 * @var array
		 */
		public $log = array();

		/**
		 * Returns the API stand-in.
		 *
		 * @return PR_DHL_Test_Api
		 */
		public function get_dhl_factory() {
			return $this->api;
		}

		/**
		 * Records a log message.
		 *
		 * @param string $msg Message.
		 */
		public function log_msg( $msg ) {
			$this->log[] = $msg;
		}
	}

	$GLOBALS['wpdb']            = new PR_DHL_Test_Wpdb();
	$GLOBALS['pr_dhl_test_dhl'] = new PR_DHL_Test_Plugin();

	/**
	 * Returns the plugin stand-in.
	 *
	 * @return PR_DHL_Test_Plugin
	 */
	function PR_DHL() {
		return $GLOBALS['pr_dhl_test_dhl'];
	}

	/**
	 * Stub: the nonce is valid.
	 *
	 * @param string $action Action.
	 * @param string $field  Field.
	 * @return int
	 */
	function check_ajax_referer( $action, $field ) {
		return 1;
	}

	/**
	 * Stub: the current user can manage orders.
	 *
	 * @param string $capability Capability.
	 * @return bool
	 */
	function current_user_can( $capability ) {
		return true;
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
	 * Stub of absint().
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	function absint( $value ) {
		return abs( (int) $value );
	}

	/**
	 * Stub of esc_html__().
	 *
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function esc_html__( $text, $domain = null ) {
		return $text;
	}

	/**
	 * Stub of __().
	 *
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function __( $text, $domain = null ) {
		return $text;
	}

	/**
	 * Stub of apply_filters(): returns the value unchanged.
	 *
	 * @param string $hook  Hook.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	function apply_filters( $hook, $value ) {
		return $value;
	}

	/**
	 * Stub of do_action().
	 *
	 * @param string $hook Hook.
	 */
	function do_action( $hook ) {
	}

	/**
	 * Stub of wp_send_json(): ends the handler like wp_die().
	 *
	 * @param array $response Response.
	 * @throws PR_DHL_Test_Json_Sent Always.
	 */
	function wp_send_json( $response ) {
		throw new PR_DHL_Test_Json_Sent( $response );
	}

	require __DIR__ . '/../includes/abstract-pr-dhl-wc-order.php';
	require __DIR__ . '/../includes/class-pr-dhl-wc-order-deutsche-post.php';

	/**
	 * In-memory order data shared by the test subclasses.
	 */
	trait PR_DHL_Test_Order_Data {
		/**
		 * Saved tracking per order ID.
		 *
		 * @var array
		 */
		public $tracking = array();

		/**
		 * Number of save_meta_box() calls.
		 *
		 * @var int
		 */
		public $form_saves = 0;

		/**
		 * Returns the saved tracking.
		 *
		 * @param int $order_id Order ID.
		 * @return array
		 */
		public function get_dhl_label_tracking( $order_id ) {
			return isset( $this->tracking[ $order_id ] ) ? $this->tracking[ $order_id ] : array();
		}

		/**
		 * Saves the tracking.
		 *
		 * @param int   $order_id Order ID.
		 * @param array $tracking Tracking.
		 */
		public function save_dhl_label_tracking( $order_id, $tracking ) {
			$this->tracking[ $order_id ] = $tracking;
		}

		/**
		 * Counts form saves.
		 *
		 * @param int   $post_id Order ID.
		 * @param mixed $post    Unused.
		 */
		public function save_meta_box( $post_id, $post = null ) {
			++$this->form_saves;
		}

		/**
		 * Minimal label args.
		 *
		 * @param int $order_id Order ID.
		 * @return array
		 */
		protected function get_label_args( $order_id ) {
			return array( 'order_details' => array( 'order_id' => $order_id ) );
		}

		/**
		 * Fake download URL.
		 *
		 * @param int $order_id Order ID.
		 * @return string
		 */
		protected function get_download_label_url( $order_id ) {
			return 'label-' . $order_id;
		}

		/**
		 * No separate return label.
		 *
		 * @param int $order_id Order ID.
		 * @return string
		 */
		protected function get_download_return_label_url( $order_id ) {
			return '';
		}

		/**
		 * Fake tracking note.
		 *
		 * @param int $order_id Order ID.
		 * @return string
		 */
		protected function get_tracking_note( $order_id ) {
			return 'note';
		}

		/**
		 * Note type.
		 *
		 * @return string
		 */
		protected function get_tracking_note_type() {
			return 'customer';
		}
	}

	/**
	 * DHL Paket path: the base class handler.
	 */
	class PR_DHL_Test_Paket_Order extends PR_DHL_WC_Order {
		use PR_DHL_Test_Order_Data;

		/**
		 * Unused.
		 *
		 * @param int    $order_id        Order ID.
		 * @param string $is_disabled     Disabled flag.
		 * @param array  $dhl_label_items Items.
		 * @param object $dhl_obj         API.
		 */
		public function additional_meta_box_fields( $order_id, $is_disabled, $dhl_label_items, $dhl_obj ) {
		}

		/**
		 * Unused.
		 *
		 * @return array
		 */
		public function get_additional_meta_ids() {
			return array();
		}

		/**
		 * Unused.
		 *
		 * @return string
		 */
		protected function get_tracking_url() {
			return '';
		}

		/**
		 * Unused.
		 *
		 * @param int   $order_id        Order ID.
		 * @param array $dhl_label_items Items.
		 * @return array
		 */
		protected function get_label_args_settings( $order_id, $dhl_label_items ) {
			return array();
		}

		/**
		 * Unused.
		 *
		 * @return array
		 */
		public function get_bulk_actions() {
			return array();
		}
	}

	/**
	 * Deutsche Post path: its own create_label_response() behind the base class handler.
	 */
	class PR_DHL_Test_DP_Order extends PR_DHL_WC_Order_Deutsche_Post {
		use PR_DHL_Test_Order_Data;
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
	 * Clicks "Generate Label" once.
	 *
	 * @param PR_DHL_WC_Order $handler   Order handler.
	 * @param string|null     $lock      What GET_LOCK returns.
	 * @param Throwable|null  $dhl_fails What the DHL request throws.
	 * @return array Response (or the uncaught Throwable's class), DHL calls, and whether the lock was released.
	 */
	function pr_dhl_click( $handler, $lock = '1', $dhl_fails = null ) {
		global $wpdb;
		$wpdb->lock_result = $lock;
		$wpdb->queries     = array();
		$api               = new PR_DHL_Test_Api();
		$api->fail         = $dhl_fails;
		PR_DHL()->api      = $api;
		$_POST             = array( 'order_id' => '42' );

		try {
			$handler->save_meta_box_ajax();
			$response = 'no response';
		} catch ( PR_DHL_Test_Json_Sent $sent ) {
			$response = $sent->response;
		} catch ( Throwable $e ) {
			$response = get_class( $e );
		}

		$released = (bool) preg_grep( '/^SELECT RELEASE_LOCK/', $wpdb->queries );

		return array( $response, $api->calls, $released );
	}

	$carriers = array(
		'Paket'         => 'PR_DHL_Test_Paket_Order',
		'Deutsche Post' => 'PR_DHL_Test_DP_Order',
	);

	foreach ( $carriers as $carrier => $class ) {
		$handler = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();

		list( $response, $calls, $released ) = pr_dhl_click( $handler, '0' );
		pr_dhl_assert( "{$carrier}: lock held elsewhere, DHL is not called", $calls, 0 );
		pr_dhl_assert( "{$carrier}: lock held elsewhere, the click gets an error", isset( $response['error'] ) && false !== strpos( $response['error'], 'already being created' ), true );
		pr_dhl_assert( "{$carrier}: lock held elsewhere, nothing is released", $released, false );

		list( $response, $calls, $released ) = pr_dhl_click( $handler, '1', new Exception( 'DHL said no' ) );
		pr_dhl_assert( "{$carrier}: DHL error is returned", $response, array( 'error' => 'DHL said no' ) );
		pr_dhl_assert( "{$carrier}: DHL error releases the lock", $released, true );
		pr_dhl_assert( "{$carrier}: DHL error saves no label", $handler->tracking, array() );

		list( $response, $calls, $released ) = pr_dhl_click( $handler, '1', new Error( 'fatal' ) );
		pr_dhl_assert( "{$carrier}: PHP error still releases the lock", array( $response, $released ), array( 'Error', true ) );

		list( $response, $calls, $released ) = pr_dhl_click( $handler );
		pr_dhl_assert( "{$carrier}: first label is created once and the lock released", array( $calls, $released, $handler->tracking[42]['tracking_number'] ), array( 1, true, 'T1' ) );
		pr_dhl_assert( "{$carrier}: first label response carries the tracking note", isset( $response['tracking_note'] ), true );

		$saves = $handler->form_saves;
		list( $response, $calls, $released ) = pr_dhl_click( $handler );
		pr_dhl_assert( "{$carrier}: second click returns the existing label without calling DHL", array( $calls, $released, $response['label_url'] ), array( 0, true, 'label-42' ) );
		pr_dhl_assert( "{$carrier}: second click adds no tracking note and keeps the tracking number", array( isset( $response['tracking_note'] ), $handler->tracking[42]['tracking_number'] ), array( false, 'T1' ) );
		pr_dhl_assert( "{$carrier}: second click does not save the form over the labelled order", $handler->form_saves, $saves );
	}

	$handler      = ( new ReflectionClass( 'PR_DHL_Test_Paket_Order' ) )->newInstanceWithoutConstructor();
	PR_DHL()->log = array();
	list( $response, $calls ) = pr_dhl_click( $handler, null );
	pr_dhl_assert( 'locking unavailable: the label is still created and the failure is logged', array( $calls, count( PR_DHL()->log ) ), array( 1, 1 ) );

	$GLOBALS['wpdb']->prefix = str_repeat( 'x', 60 );

	$method = new ReflectionMethod( 'PR_DHL_WC_Order', 'order_label_lock_name' );
	$method->setAccessible( true );
	pr_dhl_assert( 'long table prefix: lock name stays within 64 characters', strlen( $method->invoke( $handler, 42 ) ) <= 64, true );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
