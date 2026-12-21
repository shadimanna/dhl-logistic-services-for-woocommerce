<?php
/**
 * Standalone test: the block checkout integration must not enqueue its scripts on every request.
 *
 * WooCommerce calls PR_DHL_Blocks_Integration::initialize() on every request, not only when the checkout
 * block is rendered. The frontend scripts, and with them the WordPress packages they depend on, must
 * therefore only be registered there. WooCommerce enqueues them through get_script_handles() when the
 * checkout block is rendered.
 *
 * Run: php tests/test-block-scripts-not-enqueued.php
 */

namespace Automattic\WooCommerce\Blocks\Integrations {
	if ( ! interface_exists( __NAMESPACE__ . '\IntegrationInterface' ) ) {
		interface IntegrationInterface {}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	define( 'PR_DHL_PLUGIN_DIR_URL', 'https://shop.test/wp-content/plugins/dhl-for-woocommerce' );
	define( 'PR_DHL_PLUGIN_DIR_PATH', __DIR__ . '/no-such-plugin-dir' );
	define( 'PR_DHL_VERSION', '0.0.0-test' );
	define( 'DHL_ENGLISH_REGISTRATION_LINK', 'https://example.test/en' );
	define( 'DHL_GERMAN_REGISTRATION_LINK', 'https://example.test/de' );

	$pr_dhl_test_registered = array();
	$pr_dhl_test_enqueued   = array();

	function wp_register_script( $handle ) {
		global $pr_dhl_test_registered;
		$pr_dhl_test_registered[] = $handle;
		return true;
	}
	function wp_enqueue_script( $handle ) {
		global $pr_dhl_test_enqueued;
		$pr_dhl_test_enqueued[] = $handle;
	}
	function wp_enqueue_style() {}
	function wp_set_script_translations() {}
	function wp_localize_script() {
		return true;
	}
	function wp_create_nonce() {
		return 'nonce';
	}
	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . $path;
	}
	function get_locale() {
		return 'de_DE';
	}
	class PR_DHL_Test_Plugin {
		public function get_shipping_dhl_settings() {
			return array();
		}
		public function get_droppoint_address_types() {
			return array();
		}
	}
	function PR_DHL() {
		return new PR_DHL_Test_Plugin();
	}

	require __DIR__ . '/../includes/class-pr-dhl-blocks-integration.php';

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

	$integration = new \PR_DHL_Blocks_Integration();
	$integration->initialize();

	pr_dhl_assert( 'initialize() enqueues no script', $pr_dhl_test_enqueued, array() );

	foreach ( $integration->get_script_handles() as $handle ) {
		pr_dhl_assert( "{$handle} is registered, so WooCommerce can enqueue it", in_array( $handle, $pr_dhl_test_registered, true ), true );
	}

	exit( $failures ? 1 : 0 );
}
