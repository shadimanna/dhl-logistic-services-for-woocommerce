<?php
/**
 * Standalone tests for the Internetmarke shopOrderId used by "Retrieve document".
 *
 * Exercises PR_DHL_API_Internetmarke::extract_voucher() and
 * PR_DHL_WC_Order_Internetmarke::retrieve_label_voucher() without a WordPress
 * bootstrap: the classes are instantiated without their constructors and the
 * protected methods are invoked via reflection.
 *
 * Run: php tests/test-internetmarke-shop-order-id.php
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

	$pr_dhl_test_log = array();

	if ( ! function_exists( 'PR_DHL' ) ) {
		/**
		 * Plugin instance stub that keeps the logged messages.
		 *
		 * @return object
		 */
		function PR_DHL() {
			return new class() {
				public function log_msg( $message ) {
					global $pr_dhl_test_log;
					$pr_dhl_test_log[] = $message;
				}
			};
		}
	}

	require __DIR__ . '/../includes/pr-dhl-api/class-pr-dhl-api-internetmarke.php';
	require __DIR__ . '/../includes/class-pr-dhl-wc-order-internetmarke.php';

	/**
	 * Internetmarke API stub: returns a voucher for the shopOrderId, or throws.
	 */
	class PR_DHL_Test_Internetmarke_API {
		public $requested = array();
		public $error     = '';

		public function retrieve_label( $shop_order_id ) {
			$this->requested[] = $shop_order_id;

			if ( '' !== $this->error ) {
				throw new Exception( $this->error );
			}

			return array(
				'shop_order_id'   => (string) $shop_order_id,
				'remote_link'     => 'https://example.com/voucher.pdf',
				'tracking_number' => '',
			);
		}
	}

	/**
	 * Run the protected extract_voucher() on a decoded API response.
	 *
	 * @param object|null $result        Decoded API response.
	 * @param string      $shop_order_id Fallback shopOrderId.
	 * @return array
	 */
	function pr_dhl_extract_voucher( $result, $shop_order_id ) {
		$ref    = new \ReflectionClass( PR_DHL_API_Internetmarke::class );
		$api    = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod( 'extract_voucher' );
		$method->setAccessible( true );

		return $method->invoke( $api, $result, $shop_order_id );
	}

	/**
	 * Run the protected retrieve_label_voucher() and return its result or exception message.
	 *
	 * @param PR_DHL_Test_Internetmarke_API $api           API stub.
	 * @param int                           $order_id      WooCommerce order ID.
	 * @param string                        $shop_order_id Saved shopOrderId.
	 * @return array|string
	 */
	function pr_dhl_retrieve( $api, $order_id, $shop_order_id ) {
		$ref    = new \ReflectionClass( PR_DHL_WC_Order_Internetmarke::class );
		$order  = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod( 'retrieve_label_voucher' );
		$method->setAccessible( true );

		try {
			return $method->invoke( $order, $api, $order_id, $shop_order_id );
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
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

	// Checkout response as Deutsche Post returns it: its own shopOrderId, not the WooCommerce order ID.
	$checkout = json_decode( '{"link":"https://example.com/voucher.pdf","shoppingCart":{"shopOrderId":"1255516153","voucherList":[{"voucherId":"A0011","trackId":"RR123456789DE"}]}}' );

	$voucher = pr_dhl_extract_voucher( $checkout, '632' );
	pr_dhl_assert( 'Checkout response: Deutsche Post shopOrderId is saved', $voucher['shop_order_id'], '1255516153' );
	pr_dhl_assert( 'Checkout response: document link is saved', $voucher['remote_link'], 'https://example.com/voucher.pdf' );
	pr_dhl_assert( 'Checkout response: tracking number is saved', $voucher['tracking_number'], 'RR123456789DE' );

	$numeric = json_decode( '{"link":"https://example.com/voucher.pdf","shoppingCart":{"shopOrderId":1255516153}}' );
	pr_dhl_assert( 'Numeric shopOrderId is saved as a string', pr_dhl_extract_voucher( $numeric, '632' )['shop_order_id'], '1255516153' );

	$no_cart = json_decode( '{"link":"https://example.com/voucher.pdf"}' );
	pr_dhl_assert( 'Response without shopOrderId falls back to the given ID', pr_dhl_extract_voucher( $no_cart, '632' )['shop_order_id'], '632' );
	pr_dhl_assert( 'Empty response falls back to the given ID', pr_dhl_extract_voucher( null, '632' )['shop_order_id'], '632' );

	// Stamp bought with this fix: Retrieve document asks for Deutsche Post's shopOrderId.
	$api    = new PR_DHL_Test_Internetmarke_API();
	$result = pr_dhl_retrieve( $api, 632, '1255516153' );
	pr_dhl_assert( 'New stamp: retrieved with the Deutsche Post shopOrderId', $api->requested, array( '1255516153' ) );
	pr_dhl_assert( 'New stamp: voucher is returned', is_array( $result ) ? $result['remote_link'] : $result, 'https://example.com/voucher.pdf' );

	$api->error = 'unknownShopOrderId';
	pr_dhl_assert( 'New stamp: other refusals keep the Deutsche Post message', pr_dhl_retrieve( $api, 632, '1255516153' ), 'unknownShopOrderId' );
	pr_dhl_assert( 'New stamp: nothing extra is logged', $pr_dhl_test_log, array() );

	// Stamp bought before the fix: the WooCommerce order ID is still tried first.
	$api    = new PR_DHL_Test_Internetmarke_API();
	$result = pr_dhl_retrieve( $api, 632, '632' );
	pr_dhl_assert( 'Old stamp: still retrieved with the saved WooCommerce order ID', $api->requested, array( '632' ) );
	pr_dhl_assert( 'Old stamp: voucher is returned when Deutsche Post knows it', is_array( $result ), true );

	$api->error = 'unknownShopOrderId';
	$message    = pr_dhl_retrieve( $api, 632, '632' );
	pr_dhl_assert( 'Old stamp refused: merchant is sent to the Portokasse', false !== strpos( $message, 'Deutsche Post Portokasse' ), true );
	pr_dhl_assert( 'Old stamp refused: merchant is told there was no second charge', false !== strpos( $message, 'not charged again' ), true );
	pr_dhl_assert( 'Old stamp refused: the Deutsche Post error is logged', 1 === count( $pr_dhl_test_log ) && false !== strpos( $pr_dhl_test_log[0], 'unknownShopOrderId' ), true );

	echo $failures ? "\n{$failures} failure(s)\n" : "\nAll tests passed\n";
	exit( $failures ? 1 : 0 );
}
