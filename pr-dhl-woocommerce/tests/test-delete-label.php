<?php
/**
 * Standalone tests for deleting DHL Paket labels.
 *
 * Covers the order of operations in PR_DHL_WC_Order::processing_delete_label() (DHL
 * first, local label record last), the shared multi-package label file, when an
 * unknown shipment counts as cancelled in PR_DHL_API_REST_Parcel_DE::delete_dhl_label(),
 * the Parcel DE error responses in Client, and the Deutsche Post local delete. Runs
 * without a WordPress bootstrap: PR_DHL(), get_option() and the few WordPress
 * functions the classes touch are stubbed below.
 *
 * Run: php tests/test-delete-label.php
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
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = null ) {
			return $text;
		}
	}
	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $text ) {
			return $text;
		}
	}
	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( $text ) {
			return strip_tags( $text );
		}
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) {
			return $value;
		}
	}
	if ( ! function_exists( 'wp_delete_file' ) ) {
		function wp_delete_file( $file ) {
			return @unlink( $file );
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default = false ) {
			return $GLOBALS['pr_dhl_test_options'][ $name ] ?? $default;
		}
	}

	spl_autoload_register(
		function ( $class ) {
			if ( 0 === strpos( $class, 'PR\\DHL\\' ) ) {
				$file = dirname( __DIR__ ) . '/includes/' . str_replace( '\\', '/', substr( $class, 7 ) ) . '.php';
				if ( file_exists( $file ) ) {
					require $file;
				}
			}
		}
	);

	/** Stand-in for the plugin's main object. */
	class PR_DHL_Test_Plugin {
		public $factory;
		public $log = array();

		public function get_dhl_factory() {
			return $this->factory;
		}

		public function log_msg( $msg ) {
			$this->log[] = $msg;
		}

		public function resolve_label_file_path( $path ) {
			return $path;
		}
	}

	function PR_DHL() {
		return $GLOBALS['pr_dhl_test_plugin'];
	}

	require_once dirname( __DIR__ ) . '/includes/pr-dhl-api/abstract-pr-dhl-api.php';
	require_once dirname( __DIR__ ) . '/includes/pr-dhl-api/class-pr-dhl-api-rest-paket.php';
	require_once dirname( __DIR__ ) . '/includes/pr-dhl-api/class-pr-dhl-api-rest-parcel-de.php';
	require_once dirname( __DIR__ ) . '/includes/pr-dhl-api/class-pr-dhl-api-deutsche-post.php';
	require_once dirname( __DIR__ ) . '/includes/abstract-pr-dhl-wc-order.php';

	/** Order class with the label record kept in memory instead of order meta. */
	class PR_DHL_Test_Order extends PR_DHL_WC_Order {
		public $tracking = array();
		public $cleared  = 0;

		public function get_dhl_label_tracking( $order_id ) {
			return $this->tracking;
		}

		public function delete_dhl_label_tracking( $order_id ) {
			$this->tracking = array();
			++$this->cleared;
		}

		public function additional_meta_box_fields( $order_id, $is_disabled, $dhl_label_items, $dhl_obj ) {}

		public function get_additional_meta_ids() {
			return array();
		}

		protected function get_tracking_url() {
			return '';
		}

		protected function get_label_args_settings( $order_id, $dhl_label_items ) {
			return array();
		}

		public function get_bulk_actions() {
			return array();
		}
	}

	/** DHL API stand-in: records each delete call and fails the numbers listed in $fail. */
	class PR_DHL_Test_API {
		public $calls = array();
		public $fail  = array();

		public function delete_dhl_label( $args ) {
			$this->calls[] = $args;
			if ( in_array( $args['tracking_number'], $this->fail, true ) ) {
				throw new Exception( 'Error deleting label: refused ' . $args['tracking_number'] );
			}
		}
	}

	/** Parcel DE API client stand-in for delete_dhl_label(). */
	class PR_DHL_Test_Client {
		public $throw;

		public function delete_item( $number ) {
			if ( $this->throw ) {
				throw $this->throw;
			}
		}
	}

	/** Parcel DE client that answers the DELETE request with a canned response. */
	class PR_DHL_Test_Parcel_Client extends PR\DHL\REST_API\Parcel_DE\Client {
		public $next;

		public function __construct() {}

		protected function delete( $route, $body = '', array $headers = array(), array $cookies = array() ) {
			return $this->next;
		}
	}

	$failures = 0;

	function pr_dhl_assert( $label, $got, $want ) {
		global $failures;
		if ( $got === $want ) {
			echo "PASS {$label}\n";
			return;
		}
		++$failures;
		echo "FAIL {$label}: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n";
	}

	function pr_dhl_new_order( array $tracking ) {
		$GLOBALS['pr_dhl_test_plugin']          = new PR_DHL_Test_Plugin();
		$GLOBALS['pr_dhl_test_plugin']->factory = new PR_DHL_Test_API();
		$order                                  = ( new ReflectionClass( 'PR_DHL_Test_Order' ) )->newInstanceWithoutConstructor();
		$order->tracking                        = $tracking;
		return $order;
	}

	function pr_dhl_delete( $order ) {
		try {
			return $order->processing_delete_label( 1 );
		} catch ( Exception $e ) {
			return $e;
		}
	}

	// Single package.
	$order = pr_dhl_new_order( array( 'tracking_number' => 'A', 'label_path' => '/l.pdf' ) );
	pr_dhl_assert( 'Single: returns the tracking number', pr_dhl_delete( $order ), 'A' );
	pr_dhl_assert( 'Single: label record cleared', $order->tracking, array() );

	$order = pr_dhl_new_order( array( 'tracking_number' => 'A', 'label_path' => '/l.pdf' ) );
	PR_DHL()->factory->fail = array( 'A' );
	$result = pr_dhl_delete( $order );
	pr_dhl_assert( 'Single, DHL refuses: error passed on unchanged', $result instanceof Exception ? $result->getMessage() : $result, 'Error deleting label: refused A' );
	pr_dhl_assert( 'Single, DHL refuses: label record kept', $order->cleared, 0 );

	$order = pr_dhl_new_order( array() );
	pr_dhl_assert( 'No label: nothing to delete', pr_dhl_delete( $order ), '' );
	pr_dhl_assert( 'No label: DHL not called', count( PR_DHL()->factory->calls ), 0 );

	// Multiple packages share one label file.
	$multi = array(
		'tracking_number'   => array( 'A', 'B', 'C' ),
		'label_path'        => '/multi.pdf',
		'return_label_path' => '/multi-return.pdf',
	);
	$order = pr_dhl_new_order( $multi );
	pr_dhl_assert( 'Multi: returns the first tracking number', pr_dhl_delete( $order ), 'A' );
	$calls = PR_DHL()->factory->calls;
	pr_dhl_assert( 'Multi: every package cancelled in order', array_column( $calls, 'tracking_number' ), array( 'A', 'B', 'C' ) );
	pr_dhl_assert( 'Multi: earlier packages get no label file', isset( $calls[0]['label_path'] ) || isset( $calls[1]['label_path'] ) || isset( $calls[1]['return_label_path'] ), false );
	pr_dhl_assert( 'Multi: last package removes the shared files', array( $calls[2]['label_path'], $calls[2]['return_label_path'] ), array( '/multi.pdf', '/multi-return.pdf' ) );
	pr_dhl_assert( 'Multi: label record cleared once', $order->cleared, 1 );

	$order = pr_dhl_new_order( $multi );
	PR_DHL()->factory->fail = array( 'C' );
	$result = pr_dhl_delete( $order );
	pr_dhl_assert( 'Multi, last package refused: label record kept', $order->cleared, 0 );
	pr_dhl_assert( 'Multi, last package refused: error names the packages already cancelled', $result instanceof Exception && false !== strpos( $result->getMessage(), 'Already cancelled at DHL: A, B.' ), true );

	$order = pr_dhl_new_order( $multi );
	PR_DHL()->factory->fail = array( 'A' );
	$result = pr_dhl_delete( $order );
	pr_dhl_assert( 'Multi, first package refused: stops before the others', count( PR_DHL()->factory->calls ), 1 );
	pr_dhl_assert( 'Multi, first package refused: error passed on unchanged', $result instanceof Exception ? $result->getMessage() : $result, 'Error deleting label: refused A' );

	// Parcel DE: when an unknown shipment counts as cancelled.
	function pr_dhl_parcel_delete( array $label_info, $sandbox, $throw ) {
		$GLOBALS['pr_dhl_test_plugin']                                         = new PR_DHL_Test_Plugin();
		$GLOBALS['pr_dhl_test_options']['woocommerce_pr_dhl_paket_settings'] = array( 'dhl_sandbox' => $sandbox );
		$api              = ( new ReflectionClass( 'PR_DHL_API_REST_Parcel_DE' ) )->newInstanceWithoutConstructor();
		$api->api_client  = new PR_DHL_Test_Client();
		$api->api_client->throw = $throw;
		try {
			$api->delete_dhl_label( $label_info );
			return 'deleted';
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
	}

	$unknown = new PR\DHL\REST_API\Parcel_DE\Unknown_Shipment_Exception( 'Error deleting label: Unknown shipment number.' );
	pr_dhl_assert( 'Unknown shipment, sandbox label in sandbox: cancelled', pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_sandbox' => 'yes' ), 'yes', $unknown ), 'deleted' );
	pr_dhl_assert( 'Unknown shipment, live label in live mode: cancelled', pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_sandbox' => 'no' ), 'no', $unknown ), 'deleted' );
	pr_dhl_assert( 'Unknown shipment, label from before 4.1.3: cancelled', pr_dhl_parcel_delete( array( 'tracking_number' => 'A' ), 'yes', $unknown ), 'deleted' );
	pr_dhl_assert(
		'Unknown shipment, live label in sandbox mode: refused',
		pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_sandbox' => 'no' ), 'yes', $unknown ),
		'This label was created with your live DHL account. Turn off sandbox mode in the DHL settings to delete it.'
	);
	pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_sandbox' => 'yes' ), 'yes', $unknown );
	pr_dhl_assert( 'Unknown shipment: logged', false !== strpos( implode( "\n", PR_DHL()->log ), 'DHL does not know shipment A' ), true );
	pr_dhl_assert( 'Other DHL error: passed on', pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_sandbox' => 'yes' ), 'yes', new Exception( 'Error deleting label: profile' ) ), 'Error deleting label: profile' );

	$file = tempnam( sys_get_temp_dir(), 'dhl' );
	pr_dhl_assert( 'Cancelled: label file removed', array( pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_path' => $file ), 'yes', null ), file_exists( $file ) ), array( 'deleted', false ) );
	pr_dhl_assert( 'Cancelled, label file missing: no error', pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_path' => $file, 'return_label_path' => $file . '-r' ), 'yes', null ), 'deleted' );
	$file = tempnam( sys_get_temp_dir(), 'dhl' );
	pr_dhl_assert( 'DHL error: label file kept', array( pr_dhl_parcel_delete( array( 'tracking_number' => 'A', 'label_path' => $file ), 'yes', new Exception( 'x' ) ), file_exists( $file ) ), array( 'x', true ) );
	@unlink( $file );

	// Parcel DE client: which responses mean "unknown shipment", and the error text.
	function pr_dhl_client_delete( $status, $body ) {
		$client       = new PR_DHL_Test_Parcel_Client();
		$client->next = new PR\DHL\REST_API\Response( new PR\DHL\REST_API\Request( 'DELETE', 'https://example.invalid/' ), $status, $body );
		try {
			$client->delete_item( 'A' );
			return 'ok';
		} catch ( PR\DHL\REST_API\Parcel_DE\Unknown_Shipment_Exception $e ) {
			return 'unknown';
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
	}

	$item = function ( $title ) {
		return (object) array( 'sstatus' => (object) array( 'title' => $title, 'statusCode' => 400 ) );
	};
	pr_dhl_assert( 'Client: 200 is success', pr_dhl_client_delete( 200, (object) array() ), 'ok' );
	pr_dhl_assert( 'Client: every item UNKNOWN_SHIPMENT_NUMBER is unknown', pr_dhl_client_delete( 400, (object) array( 'items' => array( $item( 'UNKNOWN_SHIPMENT_NUMBER' ), $item( 'UNKNOWN_SHIPMENT_NUMBER' ) ) ) ), 'unknown' );
	pr_dhl_assert( 'Client: one other item is a real error', 'unknown' !== pr_dhl_client_delete( 400, (object) array( 'items' => array( $item( 'UNKNOWN_SHIPMENT_NUMBER' ), $item( 'Weak validation error' ) ) ) ), true );
	pr_dhl_assert( 'Client: unknown on a non-400 status is a real error', 'unknown' !== pr_dhl_client_delete( 500, (object) array( 'items' => array( $item( 'UNKNOWN_SHIPMENT_NUMBER' ) ) ) ), true );

	set_error_handler(
		function ( $errno, $errstr ) {
			throw new ErrorException( $errstr, 0, $errno );
		}
	);
	pr_dhl_assert( 'Client: error without items uses detail', pr_dhl_client_delete( 400, (object) array( 'title' => 'Bad Request', 'detail' => 'Not permitted.' ) ), 'Error deleting label: Not permitted.' );
	pr_dhl_assert( 'Client: error without detail uses title', pr_dhl_client_delete( 400, (object) array( 'title' => 'Bad Request' ) ), 'Error deleting label: Bad Request' );
	pr_dhl_assert( 'Client: empty error body names the status', pr_dhl_client_delete( 502, (object) array() ), 'Error deleting label: HTTP error 502' );
	restore_error_handler();

	// Deutsche Post only removes the local file.
	$GLOBALS['pr_dhl_test_plugin'] = new PR_DHL_Test_Plugin();
	$dp                            = ( new ReflectionClass( 'PR_DHL_API_Deutsche_Post' ) )->newInstanceWithoutConstructor();
	$file                          = tempnam( sys_get_temp_dir(), 'dhl' );
	try {
		$dp->delete_dhl_label( array() );
		$dp->delete_dhl_label( array( 'label_path' => $file . '-missing' ) );
		$dp->delete_dhl_label( array( 'label_path' => $file ) );
		$dp_result = 'ok';
	} catch ( Exception $e ) {
		$dp_result = $e->getMessage();
	}
	pr_dhl_assert( 'Deutsche Post: no path or a missing file does not block the delete', $dp_result, 'ok' );
	pr_dhl_assert( 'Deutsche Post: label file removed', file_exists( $file ), false );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
