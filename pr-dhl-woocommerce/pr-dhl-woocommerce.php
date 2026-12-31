<?php
/**
 * Plugin Name: DHL Shipping Germany for WooCommerce
 * Plugin URI: https://github.com/shadimanna/dhl-logistic-services-for-woocommerce
 * Description: WooCommerce integration for DHL Paket and Deutsche Post International
 * Author: DHL
 * Author URI: http://dhl.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dhl-for-woocommerce
 * Domain Path: /lang
 * Version: 4.1.3
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 * Requires at least: 6.8
 * Tested up to: 7.1
 * WC requires at least: 10.7
 * WC tested up to: 11.4
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

use PR\DHL\Utils\API_Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'PR_DHL_WC' ) ) :

	class PR_DHL_WC {

		/**
		 * Plugin version.
		 *
		 * @var string
		 */
		private $version = '4.1.3';

		/**
		 * Instance to call certain functions globally within the plugin
		 *
		 * @var PR_DHL_WC
		 */
		protected static $_instance = null;

		/**
		 * DHL Shipping Order for label and tracking.
		 *
		 * @var PR_DHL_WC_Order
		 */
		public $shipping_dhl_order = null;

		/**
		 * DHL Shipping Front-end for DHL Paket
		 *
		 * @var PR_DHL_Paket_Front_End
		 */
		protected $shipping_dhl_frontend = null;

		/**
		 * DHL Shipping Order for label and tracking.
		 *
		 * @var PR_DHL_WC_Product
		 */
		protected $shipping_dhl_product = null;

		/**
		 * Product Editor instance.
		 *
		 * @var PR_DHL_WC_Product_Editor
		 */
		public $product_editor = null;

		/**
		 * INTERNETMARKE order metabox handler.
		 *
		 * @var PR_DHL_WC_Order_Internetmarke
		 */
		protected $shipping_internetmarke_order = null;

		/**
		 * DHL Shipping DHL Parcel (Legacy) notice
		 *
		 * @var PR_DHL_WC_Notice
		 */
		protected $shipping_dhl_legacy_parcel_notice = null;

		/**
		 * DHL Shipping Order for label and tracking.
		 *
		 * @var PR_DHL_Logger
		 */
		protected $logger = null;

		protected $base_country_code = '';

		// 'LI', 'CH', 'NO'
		protected $eu_iso2 = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SI', 'SK', 'ES', 'SE' );

		// Exceptions for EU that STILL require customs
		protected $eu_exceptions = array(
			'DK' => array( '100-999', '39' ),
			'DE' => array( '27498', '78266', 'CH-8238' ),
			'FI' => array( '22' ),
			'FR' => array( '987', '988', '973', '971', '972', '976', '974' ),
			'GR' => array( '63086' ),
			'IT' => array( '23041', '22061' ),
			'ES' => array( '51', '52', '35', '38' ),
		);


		/**
		 * Construct the plugin.
		 */
		public function __construct() {
			// add_action( 'init', array( $this, 'init' ) );
			// add_action( 'plugins_loaded', array( $this, 'init' ) );
			add_action( 'init', array( $this, 'load_plugin' ), 0 );
			add_action( 'before_woocommerce_init', array( $this, 'declare_wc_hpos_compatibility' ), 10 );
			add_action( 'before_woocommerce_init', array( $this, 'declare_product_editor_compatibility' ), 10 );
		}

		/**
		 * Main WooCommerce Shipping DHL Instance.
		 *
		 * Ensures only one instance is loaded or can be loaded.
		 *
		 * @static
		 * @return self Main instance.
		 * @see PR_DHL()
		 */
		public static function instance() {
			if ( is_null( self::$_instance ) ) {
				self::$_instance = new self();
			}

			return self::$_instance;
		}

		/**
		 * Define WC Constants.
		 */
		private function define_constants() {
			$upload_dir = wp_upload_dir();

			// Path related defines
			$this->define( 'PR_DHL_PLUGIN_FILE', __FILE__ );
			$this->define( 'PR_DHL_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
			$this->define( 'PR_DHL_PLUGIN_DIR_PATH', untrailingslashit( plugin_dir_path( __FILE__ ) ) );
			$this->define( 'PR_DHL_PLUGIN_DIR_URL', untrailingslashit( plugins_url( '/', __FILE__ ) ) );

			$this->define( 'PR_DHL_VERSION', $this->version );

			$this->define( 'PR_DHL_LOG_DIR', $upload_dir['basedir'] . '/wc-logs/' );

			// DHL specific URLs
			$this->define( 'PR_DHL_BUTTON_TEST_CONNECTION', esc_html__( 'Test Connection', 'dhl-for-woocommerce' ) );
			$this->define( 'PR_DHL_BUTTON_MY_ACCOUNT', esc_html__( 'Get Account Settings', 'dhl-for-woocommerce' ) );

			// DHL Paket
			$this->define( 'PR_DHL_CIG_USR', 'dhl_woocommerce_plugin_2_2' );
			$this->define( 'PR_DHL_CIG_PWD', 'egOcb8buCPuqxFDf9fyOdWz6z7pKAQ' );
			$this->define( 'PR_DHL_CIG_AUTH', 'https://cig.dhl.de/services/production/rest' );

			// DHL Global api.dhl.com
			$this->define( 'PR_DHL_GLOBAL_URL', 'https://api.dhl.com' );
			$this->define( 'PR_DHL_GLOBAL_API', 'l7do9bl8gS6y9aHys0u3NR5uqAufPARS' );
			$this->define( 'PR_DHL_GLOBAL_SECRET', '3128XM6J5XHt6knH' );

			// To use Sandbox, define 'PR_DHL_SANDBOX' to be 'true' and set 'PR_DHL_CIG_USR_QA' and 'PR_DHL_CIG_PWD_QA' outside this plugin
			$this->define( 'PR_DHL_CIG_AUTH_QA', 'https://cig.dhl.de/services/sandbox/rest' );

			$this->define( 'PR_DHL_PAKET_TRACKING_URL', 'https://www.dhl.de/de/privatkunden/dhl-sendungsverfolgung.html?piececode=' );
			$this->define( 'PR_DHL_PAKET_TRACKING_URL_EN', 'https://www.dhl.de/en/privatkunden/dhl-sendungsverfolgung.html?piececode=' );
			$this->define( 'PR_DHL_PAKET_BUSSINESS_PORTAL', 'https://geschaeftskunden.dhl.de' );
			$this->define( 'PR_DHL_PAKET_BUSSINESS_PORTAL_LOGIN', 'https://sso.geschaeftskunden.dhl.de/auth/realms/GkpExternal/protocol/openid-connect/auth?client_id=gui&redirect_uri=https%3A%2F%2Fgeschaeftskunden.dhl.de%2F&state=97ef9c27-1357-4a2c-a51f-31d1bf3e5c1e&response_mode=fragment&response_type=code&scope=openid&nonce=a7c6f3df-93d9-43a7-8872-7382734c852c&ui_locales=de-DE&code_challenge=FVs5Fp-_nBdTIe_XXAW8J3Tb8iaQyZeTaJvAx02EX78&code_challenge_method=S256' );
			$this->define( 'PR_DHL_PAKET_DEVELOPER_PORTAL', 'https://entwickler.dhl.de/' );
			$this->define( 'PR_DHL_PAKET_NOTIFICATION_EMAIL', 'https://www.dhl.de/de/geschaeftskunden/paket/versandsoftware/dhl-paketankuendigung/formular.html' );
			$this->define( 'PR_DHL_PAKET_PARCEL_DE_SHIPPING_API_USER_GUIDE', 'https://developer.dhl.com/api-reference/parcel-de-shipping-post-parcel-germany-v2#get-started-section/user-guide' );

			$this->define( 'PR_DHL_PACKSTATION', esc_html__( 'Packstation ', 'dhl-for-woocommerce' ) );
			$this->define( 'PR_DHL_PARCELSHOP', esc_html__( 'Postfiliale ', 'dhl-for-woocommerce' ) );
			$this->define( 'PR_DHL_POST_OFFICE', esc_html__( 'Postfiliale ', 'dhl-for-woocommerce' ) );

			$this->define( 'DHL_ENGLISH_REGISTRATION_LINK', 'https://www.dhl.de/en/privatkunden/kundenkonto/registrierung.html' );
			$this->define( 'DHL_GERMAN_REGISTRATION_LINK', 'https://www.dhl.de/de/privatkunden/kundenkonto/registrierung.html' );
			$this->define( 'PR_DHL_PAKET_BUSINESS_REGISTRATION_LINK_EN', 'https://www.dhl.de/en/geschaeftskunden/paket/kunde-werden/angebot-dhl-geschaeftskunden-online/onlinevertrag.html?source=woocommerce' );
			$this->define( 'PR_DHL_PAKET_BUSINESS_REGISTRATION_LINK_DE', 'https://www.dhl.de/de/geschaeftskunden/paket/kunde-werden/angebot-dhl-geschaeftskunden-online/onlinevertrag.html?source=woocommerce' );

		}

		/**
		 * Include required core files used in admin and on the frontend.
		 */
		public function includes() {
			// Auto loader class
			include_once PR_DHL_PLUGIN_DIR_PATH . '/includes/class-pr-dhl-autoloader.php';
			// Load abstract classes
			include_once PR_DHL_PLUGIN_DIR_PATH . '/includes/abstract-pr-dhl-wc-order.php';
			include_once PR_DHL_PLUGIN_DIR_PATH . '/includes/abstract-pr-dhl-wc-product.php';
			include_once PR_DHL_PLUGIN_DIR_PATH . '/includes/abstract-pr-dhl-wc-product-editor.php';

			// Composer autoloader
			include_once PR_DHL_PLUGIN_DIR_PATH . '/vendor/autoload.php';
		}

		/**
		 * Determine which plugin to load.
		 */
		public function load_plugin() {
			if ( ! class_exists( 'WooCommerce' ) ) {
				add_action( 'admin_notices', array( $this, 'notice_wc_required' ) );

				return;
			}

			$this->base_country_code = $this->get_base_country();

			$this->define_constants();
			$this->includes();
			$this->init_hooks();
			if ( 'DE' == $this->get_base_country() ) {
				$this->checkout_block();
			}

		}

		/**
		 * Initialize the plugin.
		 */
		public function init() {
			add_action( 'admin_notices', array( $this, 'environment_check' ), 1 );

			$this->get_pr_dhl_wc_product();
			$this->get_pr_dhl_wc_order();
			$this->get_pr_dhl_wc_order_internetmarke();
		}

		public function init_hooks() {
			add_action( 'init', array( $this, 'init' ), 1 );
			add_action( 'init', array( $this, 'load_textdomain' ) );

			PR_DHL_Preferred_Day_Fee::init();

			add_action( 'admin_enqueue_scripts', array( $this, 'dhl_enqueue_scripts' ) );

			add_action( 'woocommerce_shipping_init', array( $this, 'includes' ) );
			add_filter( 'woocommerce_shipping_methods', array( $this, 'add_shipping_method' ) );
			// Test connection
			add_action( 'wp_ajax_test_dhl_connection', array( $this, 'test_dhl_connection_callback' ) );
			add_action( 'wp_ajax_dhl_get_myaccount', array( $this, 'dhl_get_myaccount_callback' ) );
			add_action( 'wp_ajax_test_dhl_internetmarke_connection', array( $this, 'test_dhl_internetmarke_connection_callback' ) );

			add_filter( 'admin_body_class', array( $this, 'add_admin_body_class' ) );

			add_action( 'dhl_myaccount_pwd_expiration_month', array( $this, 'dhl_myaccount_pwd_expiration_month_callback' ) );
			add_action( 'dhl_myaccount_pwd_expiration_week', array( $this, 'dhl_myaccount_pwd_expiration_week_callback' ) );
			add_action( 'admin_notices', array( $this, 'password_expiration_notice_callback' ) );
			add_action( 'block_categories_all',array($this, 'register_pr_dhl_block_category'), 10, 2 );

			// One-time migration notice after the SOAP API removal.
			PR_DHL_WC_Notice_SOAP_Removed::init();
		}

		public function get_pr_dhl_wc_order() {
			if ( ! isset( $this->shipping_dhl_order ) ) {
				try {
					$dhl_obj = $this->get_dhl_factory();

					if ( $dhl_obj->is_dhl_paket() ) {
						$this->shipping_dhl_order    = new PR_DHL_WC_Order_Paket();
						$this->shipping_dhl_frontend = new PR_DHL_Front_End_Paket();
					} elseif ( $dhl_obj->is_dhl_deutsche_post() ) {
						$this->shipping_dhl_order = new PR_DHL_WC_Order_Deutsche_Post();
					}

					// Enable legacy Parcel notice
					$this->shipping_dhl_legacy_parcel_notice = new PR_DHL_WC_Notice_Legacy_Parcel();

					// Ensure DHL Labels folder exists
					$this->dhl_label_folder_check();
				} catch ( Exception $e ) {
					return null;
				}
			}

			return $this->shipping_dhl_order;
		}

		/**
		 * Initialize the INTERNETMARKE order metabox handler.
		 *
		 * Runs independently of which DHL shipping method is active —
		 * the INTERNETMARKE metabox is always available on order pages.
		 *
		 * @return PR_DHL_WC_Order_Internetmarke|null
		 */
		public function get_pr_dhl_wc_order_internetmarke() {
			if ( ! isset( $this->shipping_internetmarke_order ) ) {
				$this->shipping_internetmarke_order = new PR_DHL_WC_Order_Internetmarke();
			}

			return $this->shipping_internetmarke_order;
		}

		public function get_pr_dhl_wc_product() {
			if ( ! isset( $this->shipping_dhl_product ) ) {
				try {
					$dhl_obj = $this->get_dhl_factory();

					if ( $dhl_obj->is_dhl_paket() ) {
						$this->shipping_dhl_product = new PR_DHL_WC_Product_Paket();
						$this->product_editor       = new PR_DHL_WC_Product_Editor_Paket();
					} elseif ( $dhl_obj->is_dhl_deutsche_post() ) {
						$this->shipping_dhl_product = new PR_DHL_WC_Product_Deutsche_Post();
						$this->product_editor       = new PR_DHL_WC_Product_Editor_Deutsche_Post();
					}
				} catch ( Exception $e ) {
					return null;
				}
			}

			return $this->shipping_dhl_product;
		}

		/**
		 * Declare WooCommerce HPOS feature compatibility.
		 *
		 * @return void
		 */
		public function declare_wc_hpos_compatibility() {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}

		/**
		 * Declare Product Editor compatibility.
		 *
		 * @return void
		 */
		public function declare_product_editor_compatibility() {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', __FILE__, true );
			}
		}

		/**
		 * Localisation
		 */
		public function load_textdomain() {
			load_plugin_textdomain( 'dhl-for-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/lang/' );
		}

		public function dhl_enqueue_scripts() {
			// Enqueue Styles
			wp_enqueue_style( 'wc-shipment-dhl-label-css', PR_DHL_PLUGIN_DIR_URL . '/assets/css/pr-dhl-admin.css', array(), PR_DHL_VERSION );

			// Enqueue Scripts
			$screen    = get_current_screen();
			$screen_id = $screen ? $screen->id : '';

			if ( 'woocommerce_page_wc-settings' === $screen_id ) {
				$test_con_data = array(
					'ajax_url'       => admin_url( 'admin-ajax.php' ),
					'loader_image'   => admin_url( 'images/loading.gif' ),
					'test_con_nonce' => wp_create_nonce( 'pr-dhl-test-con' ),
				);

				if ( isset( $_GET['section'] ) && $_GET['section'] == 'pr_dhl_paket' ) {
					// Media library for the Paperless Customs signature / logo pickers.
					wp_enqueue_media();

					wp_enqueue_script(
						'wc-shipment-dhl-paket-settings-js',
						PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-paket-settings.js',
						array( 'jquery' ),
						PR_DHL_VERSION
					);

					if ( API_Utils::is_new_merchant() ) {
						$this->wizard_enqueue_scripts();
					}

					$this->myaccount_enqueue_scripts();

					wp_enqueue_script(
						'wc-shipment-dhl-im-testcon-js',
						PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-internetmarke-test-connection.js',
						array( 'jquery' ),
						PR_DHL_VERSION,
						true
					);
					wp_localize_script(
						'wc-shipment-dhl-im-testcon-js',
						'dhl_im_test_con_obj',
						array(
							'ajax_url'     => admin_url( 'admin-ajax.php' ),
							'loader_image' => admin_url( 'images/loading.gif' ),
							'nonce'        => wp_create_nonce( 'pr-dhl-im-test-con' ),
							'testing_txt'  => esc_html__( 'Testing connection…', 'dhl-for-woocommerce' ),
							'button_txt'   => esc_html__( 'Test account connection', 'dhl-for-woocommerce' ),
							'error_txt'    => esc_html__( 'The connection test failed or timed out. Please try again.', 'dhl-for-woocommerce' ),
						)
					);
				}

				wp_enqueue_script(
					'wc-shipment-dhl-testcon-js',
					PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-test-connection.js',
					array( 'jquery' ),
					PR_DHL_VERSION
				);
				wp_localize_script( 'wc-shipment-dhl-testcon-js', 'dhl_test_con_obj', $test_con_data );
			}
		}

		public function wizard_enqueue_scripts() {
			wp_enqueue_style( 'wc-shipment-lib-wizard-css', PR_DHL_PLUGIN_DIR_URL . '/assets/css/wizard.library.css' );
			wp_enqueue_style( 'wc-shipment-dhl-wizard-css', PR_DHL_PLUGIN_DIR_URL . '/assets/css/pr-dhl-wizard.css' );
			wp_enqueue_script(
				'wc-shipment-lib-wizard-js',
				PR_DHL_PLUGIN_DIR_URL . '/assets/js/wizard.library.js',
				array(),
				PR_DHL_VERSION
			);
			wp_enqueue_script(
				'wc-shipment-dhl-wizard-js',
				PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-wizard.js',
				array(),
				PR_DHL_VERSION,
				true
			);
		}

		public function myaccount_enqueue_scripts() {
			$myaccount_data = array(
				'ajax_url'        => admin_url( 'admin-ajax.php' ),
				'loader_image'    => admin_url( 'images/loading.gif' ),
				'myaccount_nonce' => wp_create_nonce( 'pr-dhl-myaccount' ),
			);

			wp_enqueue_script(
				'wc-shipment-dhl-myaccount-js',
				PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-my-account.js',
				array( 'jquery' ),
				PR_DHL_VERSION,
			);

			wp_localize_script( 'wc-shipment-dhl-myaccount-js', 'dhl_myaccount_obj', $myaccount_data );
		}

		/**
		 * Add class in admin body tag.
		 *
		 * @param $classes string Registered classes.
		 *
		 * @return $classes
		 */
		public function add_admin_body_class( $classes ) {
			$screen    = get_current_screen();
			$screen_id = $screen ? $screen->id : '';

			if ( 'woocommerce_page_wc-settings' === $screen_id ) {
				if ( isset( $_GET['section'] ) && $_GET['section'] == 'pr_dhl_paket' ) {
					$classes .= ' pr_dhl_paket';
				}
			}

			return $classes;
		}

		/**
		 * Define constant if not already set.
		 *
		 * @param string $name
		 * @param string|bool $value
		 */
		public function define( $name, $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}

		/**
		 * Add a new integration to WooCommerce.
		 */
		public function add_shipping_method( $shipping_method ) {
			// Check country somehow
			try {
				$dhl_obj = $this->get_dhl_factory();

				if ( $dhl_obj->is_dhl_paket() ) {
					$pr_dhl_ship_meth                = 'PR_DHL_WC_Method_Paket';
					$shipping_method['pr_dhl_paket'] = $pr_dhl_ship_meth;
				} elseif ( $dhl_obj->is_dhl_deutsche_post() ) {
					$pr_dhl_ship_meth             = 'PR_DHL_WC_Method_Deutsche_Post';
					$shipping_method['pr_dhl_dp'] = $pr_dhl_ship_meth;
				}
			} catch ( Exception $e ) {
				// do nothing
			}

			return $shipping_method;
		}

		/**
		 * Admin error notifying user that WC is required
		 */
		public function notice_wc_required() {
			?>
          <div class="error">
            <p><?php echo esc_html__( 'WooCommerce DHL Integration requires WooCommerce to be installed and activated!', 'dhl-for-woocommerce' ); ?></p>
          </div>
			<?php
		}

		/**
		 * environment_check function.
		 */
		public function environment_check() {
			// Try to get the DHL object...if exception if thrown display to user, mainly to check country support.
			try {
				$this->get_dhl_factory();
			} catch ( Exception $e ) {
				echo '<div class="error"><p>' . esc_html( $e->getMessage() ) . '</p></div>';
			}
		}

		public function get_base_country() {
			$country_code = wc_get_base_location();

			return apply_filters( 'pr_shipping_dhl_base_country', $country_code['country'] );
		}

		/**
		 * Get the DHL business customer registration link in the current user's language.
		 *
		 * @return string The German link for German user locales, the English link otherwise.
		 *
		 * @since 4.1.3
		 */
		public function get_business_registration_link() {
			if ( 0 === strpos( get_user_locale(), 'de' ) ) {
				return PR_DHL_PAKET_BUSINESS_REGISTRATION_LINK_DE;
			}

			return PR_DHL_PAKET_BUSINESS_REGISTRATION_LINK_EN;
		}

		public function get_currency_symbol() {
			return apply_filters( 'pr_shipping_dhl_currency_symbol', get_woocommerce_currency_symbol() );
		}

		public function get_base_postcode() {
			return apply_filters( 'pr_shipping_dhl_base_postcode', WC()->countries->get_base_postcode() );
		}

		/**
		 * Create a DHL object from the factory based on country.
		 */
		public function get_dhl_factory() {
			$base_country_code = $this->get_base_country();
			try {
				$dhl_obj = PR_DHL_API_Factory::make_dhl( $base_country_code );
			} catch ( Exception $e ) {
				throw $e;
			}

			return $dhl_obj;
		}

		public function get_api_url() {
			try {
				$dhl_obj = $this->get_dhl_factory();

				if ( $dhl_obj->is_dhl_paket() ) {
					$shipping_dhl_settings = $this->get_shipping_dhl_settings();
					$dhl_sandbox           = isset( $shipping_dhl_settings['dhl_sandbox'] ) ? $shipping_dhl_settings['dhl_sandbox'] : '';
					if ( $dhl_sandbox == 'yes' || ( defined( 'PR_DHL_SANDBOX' ) && PR_DHL_SANDBOX ) ) {
						$user = defined( 'PR_DHL_CIG_USR_QA' ) ? PR_DHL_CIG_USR_QA : '';
						$pass = defined( 'PR_DHL_CIG_PWD_QA' ) ? PR_DHL_CIG_PWD_QA : '';

						$api_cred['user']     = $user;
						$api_cred['password'] = $pass;
						$api_cred['auth_url'] = PR_DHL_CIG_AUTH_QA;
					} else {
						$api_cred['user']     = PR_DHL_CIG_USR;
						$api_cred['password'] = PR_DHL_CIG_PWD;
						$api_cred['auth_url'] = PR_DHL_CIG_AUTH;
					}

					return $api_cred;
				} elseif ( $dhl_obj->is_dhl_deutsche_post() ) {
					return $dhl_obj->get_api_url();
				}
			} catch ( Exception $e ) {
				throw new Exception( 'Cannot get DHL api credentials!' );
			}
		}

		public function get_shipping_dhl_settings() {
			$dhl_settings = array();

			try {
				$dhl_obj = $this->get_dhl_factory();

				if ( $dhl_obj->is_dhl_paket() ) {
					$dhl_settings = $dhl_obj->get_settings();
				} elseif ( $dhl_obj->is_dhl_deutsche_post() ) {
					$dhl_settings = $dhl_obj->get_settings();
				}
			} catch ( Exception $e ) {
				throw $e;
			}

			return $dhl_settings;
		}

		/**
		 * End the AJAX request with a 403 error when the current user cannot manage WooCommerce settings.
		 *
		 * @return void
		 */
		protected function verify_settings_permission() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_send_json_error(
					array( 'message' => esc_html__( 'You do not have permission to manage the DHL settings.', 'dhl-for-woocommerce' ) ),
					403
				);
			}
		}

		/**
		 * AJAX handler that tests the connection to the DHL API with the saved credentials.
		 *
		 * @return void
		 */
		public function test_dhl_connection_callback() {
			check_ajax_referer( 'pr-dhl-test-con', 'test_con_nonce' );
			$this->verify_settings_permission();
			try {
				$shipping_dhl_settings = $this->get_shipping_dhl_settings();

				$dhl_obj = $this->get_dhl_factory();

				if ( $dhl_obj->is_dhl_paket() ) {
					$api_user = $shipping_dhl_settings['dhl_api_user'];
					$api_pwd  = $shipping_dhl_settings['dhl_api_pwd'];
				} elseif ( $dhl_obj->is_dhl_deutsche_post() ) {
					list( $api_user, $api_pwd ) = $dhl_obj->get_api_creds();
				} else {
					throw new Exception( esc_html__( 'Country not supported', 'dhl-for-woocommerce' ) );
				}

				$connection = $dhl_obj->dhl_test_connection( $api_user, $api_pwd );

				$connection_msg = esc_html__( 'Connection Successful!', 'dhl-for-woocommerce' );
				$this->log_msg( $connection_msg );

				wp_send_json(
					array(
						'connection_success' => $connection_msg,
						'button_txt'         => PR_DHL_BUTTON_TEST_CONNECTION,
					)
				);
			} catch ( Exception $e ) {
				$this->log_msg( $e->getMessage() );

				wp_send_json(
					array(
						/* translators: %s is the error message returned when the connection fails */
						'connection_error' => sprintf( esc_html__( 'Connection Failed: %s Make sure to save the settings before testing the connection. ', 'dhl-for-woocommerce' ), $e->getMessage() ),
						'button_txt'       => PR_DHL_BUTTON_TEST_CONNECTION,
					)
				);
			}

			wp_die();
		}

		/**
		 * Save the Internetmarke credentials and test the connection in one action.
		 *
		 * @return void
		 */
		public function test_dhl_internetmarke_connection_callback() {
			check_ajax_referer( 'pr-dhl-im-test-con', 'im_test_con_nonce' );

			$button_txt = esc_html__( 'Test account connection', 'dhl-for-woocommerce' );

			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_send_json(
					array(
						'connection_error' => esc_html__( 'You are not allowed to test the Internetmarke connection.', 'dhl-for-woocommerce' ),
						'button_txt'       => $button_txt,
					)
				);
				wp_die();
			}

			$username      = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
			// Password is stored/transmitted as-is — sanitize_text_field would strip valid special characters. phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$password      = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';
			$portokasse_id = isset( $_POST['portokasse_id'] ) ? sanitize_text_field( wp_unslash( $_POST['portokasse_id'] ) ) : '';

			// Persist into the Paket settings array — the same store the fields use on a normal save.
			$settings = get_option( 'woocommerce_pr_dhl_paket_settings', array() );
			if ( ! is_array( $settings ) ) {
				$settings = array();
			}
			$settings['internetmarke_api_user']      = $username;
			$settings['internetmarke_api_password']  = $password;
			$settings['internetmarke_portokasse_id'] = $portokasse_id;
			update_option( 'woocommerce_pr_dhl_paket_settings', $settings );

			try {
				$im_api = new PR_DHL_API_Internetmarke();
				$im_api->test_connection();

				$connection_msg = esc_html__( 'Internetmarke connection successful! Credentials saved.', 'dhl-for-woocommerce' );
				$this->log_msg( '[INTERNETMARKE] ' . $connection_msg );

				wp_send_json(
					array(
						'connection_success' => $connection_msg,
						'button_txt'         => $button_txt,
					)
				);
			} catch ( Exception $e ) {
				$this->log_msg( '[INTERNETMARKE] ' . $e->getMessage() );

				wp_send_json(
					array(
						/* translators: %s is the error message returned when the connection fails */
						'connection_error' => sprintf( esc_html__( 'Connection failed: %s', 'dhl-for-woocommerce' ), sanitize_text_field( $e->getMessage() ) ),
						'button_txt'       => $button_txt,
					)
				);
			}

			wp_die();
		}

		/**
		 * AJAX handler that loads the DHL account details and saves them to the settings.
		 *
		 * @return void
		 */
		public function dhl_get_myaccount_callback() {
			check_ajax_referer( 'pr-dhl-myaccount', 'myaccount_nonce' );
			$this->verify_settings_permission();

			try {
				$dhl_obj = $this->get_dhl_factory();

				$account_details = $dhl_obj->get_my_account();

				$this->set_account_details( $account_details, $dhl_obj );

				$connection_msg = esc_html__( 'Account Connected', 'dhl-for-woocommerce' );
				$this->log_msg( $connection_msg );

				wp_send_json(
					array(
						'connection_success' => $connection_msg,
						'button_txt'         => PR_DHL_BUTTON_MY_ACCOUNT,
					)
				);
			} catch ( Exception $e ) {
				$this->log_msg( $e->getMessage() );

				wp_send_json(
					array(
						/* translators: %s is the error message returned when the connection fails */
						'connection_error' => sprintf( esc_html__( 'Account Connection Failed: %s . Make sure to save the settings before testing the connection. ', 'dhl-for-woocommerce' ), $e->getMessage() ),
						'button_txt'       => PR_DHL_BUTTON_MY_ACCOUNT,
					)
				);
			}

			wp_die();
		}

		public function log_msg( $msg ) {
			try {
				$shipping_dhl_settings = $this->get_shipping_dhl_settings();
				$dhl_debug             = isset( $shipping_dhl_settings['dhl_debug'] ) ? $shipping_dhl_settings['dhl_debug'] : 'yes';

				if ( ! $this->logger ) {
					$this->logger = new PR_DHL_Logger( $dhl_debug );
				}

				$this->logger->write( $msg );
			} catch ( Exception $e ) {
				// do nothing
			}
		}

		public function get_log_url() {
			try {
				$shipping_dhl_settings = $this->get_shipping_dhl_settings();
				$dhl_debug             = isset( $shipping_dhl_settings['dhl_debug'] ) ? $shipping_dhl_settings['dhl_debug'] : 'yes';

				if ( ! $this->logger ) {
					$this->logger = new PR_DHL_Logger( $dhl_debug );
				}

				return $this->logger->get_log_url();
			} catch ( Exception $e ) {
				throw $e;
			}
		}

		/**
		 * Deprecated barcode helper; the barcode script and its bundled font were removed.
		 *
		 * @deprecated 4.1.2
		 *
		 * @param string $text Text to encode in the barcode.
		 * @param int    $size Barcode height in pixels.
		 *
		 * @return string Always an empty string.
		 */
		public function generate_barcode( $text, $size = 60 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Signature kept for backward compatibility.
			_deprecated_function( __METHOD__, '4.1.2' );

			return '';
		}

		public function get_dhl_preferred_day_time( $postcode ) {
			try {
				$shipping_dhl_settings = $this->get_shipping_dhl_settings();
				$dhl_obj               = $this->get_dhl_factory();
			} catch ( Exception $e ) {
				return;
			}

			if ( ! $dhl_obj->is_dhl_paket() ) {
				return;
			}

			if ( ! isset( $shipping_dhl_settings['dhl_account_num'] ) ) {
				return;
			}

			$exclusion_work_day = array();
			$work_days          = array(
				'Mon' => 'mon',
				'Tue' => 'tue',
				'Wed' => 'wed',
				'Thu' => 'thu',
				'Fri' => 'fri',
				'Sat' => 'sat',
			);

			foreach ( $work_days as $key => $value ) {
				$exclusion_day = 'dhl_preferred_exclusion_' . $value;

				if ( isset( $shipping_dhl_settings[ $exclusion_day ] ) && $shipping_dhl_settings[ $exclusion_day ] == 'yes' ) {
					$exclusion_work_day[ $key ] = $value;
				}
			}

			$cutoff_time = '12';
			if ( ! empty( $shipping_dhl_settings['dhl_preferred_day_cutoff'] ) ) {
				$cutoff_time = $shipping_dhl_settings['dhl_preferred_day_cutoff'];
			}

			return $dhl_obj->get_dhl_preferred_day_time( $postcode, $shipping_dhl_settings['dhl_account_num'], $cutoff_time, $exclusion_work_day );
		}

		/**
		 * Function return whether the sender and receiver country is the same territory
		 */
		public function is_shipping_domestic( $country_receiver ) {
			$is_domestic = false;

			// If base is US territory
			if ( API_Utils::is_us_territory( $this->base_country_code ) ) {
				// ...and destination is US territory, then it is "domestic"
				if ( API_Utils::is_us_territory( $country_receiver ) ) {
					$is_domestic = true;
				} else {
					$is_domestic = false;
				}
			} elseif ( $country_receiver == $this->base_country_code ) {
				$is_domestic = true;
			} else {
				$is_domestic = false;
			}

			return apply_filters( 'pr_dhl_is_domestic_shipment', (bool) $is_domestic, $country_receiver );
		}

		/**
		 * Function return whether the sender and receiver country is "crossborder" i.e. needs CUSTOMS declarations (outside EU)
		 */
		public function is_crossborder_shipment( $shipping_address ) {
			$is_crossborder = true;

			if ( $this->is_shipping_domestic( $shipping_address['country'] ) ) {
				$is_crossborder = false;
			}

			$base_address = array(
				'country'  => $this->base_country_code,
				'postcode' => $this->get_base_postcode(),
			);
			// Is sender country in EU...
			if ( in_array( $this->base_country_code, $this->eu_iso2 ) && ! $this->is_eu_exception( $base_address ) ) {
				// ... and receiver country is in EU means NOT crossborder!
				if ( in_array( $shipping_address['country'], $this->eu_iso2 ) && ! $this->is_eu_exception( $shipping_address ) ) {
					$is_crossborder = false;
				}
			}

			return apply_filters( 'pr_dhl_is_crossborder_shipment', (bool) $is_crossborder, $shipping_address['country'] );
		}

		public function is_eu_exception( $shipping_address ) {
			$is_eu_exception   = false;
			$shipping_postcode = trim( $shipping_address['postcode'] );

			if ( isset( $this->eu_exceptions[ $shipping_address['country'] ] ) ) {
				// check country postcodes
				foreach ( $this->eu_exceptions[ $shipping_address['country'] ] as $postcode ) {
					// Postcode rage
					$postcode_range = explode( '-', $postcode );
					if ( count( $postcode_range ) > 1 ) {
						if ( $shipping_postcode >= $postcode_range[0] && $shipping_postcode <= $postcode_range[1] ) {
							$is_eu_exception = true;
						}
					}

					if ( 0 === strpos( $shipping_postcode, $postcode ) ) {
						$is_eu_exception = true;
					}
				}
			}

			return apply_filters( 'pr_dhl_eu_exception', $is_eu_exception, $shipping_address, $this->eu_exceptions );
		}

		public function get_eu_iso2() {
			return $this->eu_iso2;
		}

		public function is_packstation( $string ) {
			$pos_ps = stripos( $string, PR_DHL_PACKSTATION );

			if ( $pos_ps !== false ) {
				return true;
			} else {
				return false;
			}
		}

		public function is_parcelshop( $string ) {
			$pos_ps = stripos( $string, PR_DHL_PARCELSHOP );

			if ( $pos_ps !== false ) {
				return true;
			} else {
				return false;
			}
		}

		public function is_post_office( $string ) {
			$pos_ps = stripos( $string, PR_DHL_POST_OFFICE );

			if ( $pos_ps !== false ) {
				return true;
			} else {
				return false;
			}
		}

		/**
		 * The checkout address type values that denote a DHL droppoint
		 * (Packstation / Postfiliale). Single source of truth, shared with the
		 * block checkout via prDhlGlobals.
		 *
		 * @return string[]
		 */
		public function get_droppoint_address_types() {
			return array( 'dhl_packstation', 'dhl_branch' );
		}

		/**
		 * Whether the selected checkout address type denotes a DHL droppoint
		 * (Packstation or Postfiliale/Branch) — the only types a Post Number applies to.
		 *
		 * @param string $address_type Selected shipping address type value.
		 * @return bool
		 */
		public function is_droppoint_address_type( $address_type ) {
			return in_array( $address_type, $this->get_droppoint_address_types(), true );
		}

		/**
		 * Whether a shipping address denotes a DHL droppoint
		 * (Packstation, Parcelshop, or Postfiliale).
		 *
		 * @param string $address Shipping address line to inspect.
		 * @return bool
		 */
		public function is_droppoint_address( $address ) {
			return $this->is_packstation( $address )
				|| $this->is_parcelshop( $address )
				|| $this->is_post_office( $address );
		}

		/**
		 * Whether a delivery is a DHL droppoint by either its selected address type
		 * or its shipping address — the only case a Post Number applies to.
		 *
		 * @param string $address_type Selected shipping address type value.
		 * @param string $address      Shipping address line to inspect.
		 * @return bool
		 */
		public function is_droppoint( $address_type, $address ) {
			return $this->is_droppoint_address_type( $address_type )
				|| $this->is_droppoint_address( $address );
		}

		/**
		 * Installation functions
		 *
		 * Create the folder where DHL labels are stored. Labels are kept in an unguessable,
		 * per-site subfolder and further protected with an Apache `.htaccess` deny rule, so
		 * they cannot be reached directly on web servers that ignore `.htaccess` (e.g. Nginx).
		 */
		public function create_dhl_label_folder() {
			// Install files and folders for uploading files and prevent hotlinking
			$upload_dir = wp_upload_dir();
			$base       = $upload_dir['basedir'] . '/woocommerce_dhl_label';
			$secret     = $base . '/' . $this->get_dhl_label_folder_key();

			$files = array(
				array(
					'base'    => $base,
					'file'    => '.htaccess',
					'content' => 'deny from all',
				),
				array(
					'base'    => $base,
					'file'    => 'index.html',
					'content' => '',
				),
				array(
					'base'    => $secret,
					'file'    => '.htaccess',
					'content' => 'deny from all',
				),
				array(
					'base'    => $secret,
					'file'    => 'index.html',
					'content' => '',
				),
			);

			foreach ( $files as $file ) {
				if ( wp_mkdir_p( $file['base'] ) && ! file_exists( trailingslashit( $file['base'] ) . $file['file'] ) ) {
					if ( $file_handle = @fopen( trailingslashit( $file['base'] ) . $file['file'], 'w' ) ) {
						fwrite( $file_handle, $file['content'] );
						fclose( $file_handle );
					}
				}
			}
		}

		/**
		 * Returns the unguessable, per-site subfolder name used to store DHL labels.
		 *
		 * Generated once and stored in the options table so label URLs cannot be enumerated
		 * from predictable order IDs.
		 *
		 * @return string
		 */
		private function get_dhl_label_folder_key() {
			$key = get_option( 'pr_dhl_label_folder_key' );

			if ( ! is_string( $key ) || '' === $key ) {
				$key = wp_generate_password( 20, false );
				update_option( 'pr_dhl_label_folder_key', $key, false );
			}

			return $key;
		}

		public function dhl_label_folder_check() {
			$upload_dir = wp_upload_dir();
			$base       = $upload_dir['basedir'] . '/woocommerce_dhl_label';
			$secret     = $base . '/' . $this->get_dhl_label_folder_key();

			if ( ! file_exists( $base . '/.htaccess' ) || ! file_exists( $secret . '/.htaccess' ) ) {
				$this->create_dhl_label_folder();
			}

			$this->maybe_migrate_dhl_labels();
		}

		/**
		 * Moves any previously stored label files out of the public folder root into the
		 * unguessable subfolder, so labels generated before this protection was added are no
		 * longer reachable at a predictable uploads URL. Runs once per site.
		 *
		 * @return void
		 */
		private function maybe_migrate_dhl_labels() {
			if ( get_option( 'pr_dhl_label_folder_migrated' ) ) {
				return;
			}

			$upload_dir = wp_upload_dir();
			$root       = trailingslashit( $upload_dir['basedir'] . '/woocommerce_dhl_label' );
			$secret     = $this->get_dhl_label_folder_dir();

			// Only migrate once the protected subfolder actually exists, so a file is never
			// left behind at the public path while the one-shot flag is already set.
			if ( '' === $secret || ! is_dir( $secret ) || ! is_dir( $root ) ) {
				return;
			}

			$entries  = @scandir( $root );
			$migrated = is_array( $entries );

			if ( is_array( $entries ) ) {
				foreach ( $entries as $entry ) {
					if ( in_array( $entry, array( '.', '..', '.htaccess', 'index.html' ), true ) ) {
						continue;
					}

					$source = $root . $entry;

					// Only move label files; leave the protected subfolder itself in place.
					if ( ! is_file( $source ) ) {
						continue;
					}

					$destination = $secret . $entry;

					// A protected copy already exists: drop the now-redundant public copy so it
					// is not left exposed at the predictable path.
					if ( file_exists( $destination ) ) {
						wp_delete_file( $source );

						if ( file_exists( $source ) ) {
							$migrated = false;
						}

						continue;
					}

					if ( ! @rename( $source, $destination ) ) {
						$migrated = false;
					}
				}
			}

			// Only mark migration complete when every file moved, so a transient failure
			// retries on a later request instead of leaving labels exposed at the public path.
			if ( $migrated ) {
				update_option( 'pr_dhl_label_folder_migrated', 1 );
			}
		}

		public function get_dhl_label_folder_dir() {
			$upload_dir = wp_upload_dir();
			$secret     = '/woocommerce_dhl_label/' . $this->get_dhl_label_folder_key();
			if ( file_exists( $upload_dir['basedir'] . $secret . '/.htaccess' ) ) {
				return $upload_dir['basedir'] . $secret . '/';
			}

			return '';
		}

		public function get_dhl_label_folder_url() {
			$upload_dir = wp_upload_dir();
			$secret     = '/woocommerce_dhl_label/' . $this->get_dhl_label_folder_key();
			if ( file_exists( $upload_dir['basedir'] . $secret . '/.htaccess' ) ) {
				return $upload_dir['baseurl'] . $secret . '/';
			}

			return '';
		}

		/**
		 * Resolves a stored label file path, falling back to the same file name inside the
		 * current (protected) label folder when the stored path no longer exists, for example
		 * after previously stored labels were migrated into the protected subfolder.
		 *
		 * Only the base file name is used for the fallback, so it cannot escape the label folder.
		 *
		 * @param string $file_path
		 *
		 * @return string
		 */
		public function resolve_label_file_path( $file_path ) {
			if ( empty( $file_path ) || ! is_string( $file_path ) || file_exists( $file_path ) ) {
				return $file_path;
			}

			$dir = $this->get_dhl_label_folder_dir();

			if ( '' === $dir ) {
				return $file_path;
			}

			$fallback = $dir . basename( $file_path );

			return ( $fallback !== $file_path && file_exists( $fallback ) ) ? $fallback : $file_path;
		}

		public function set_account_details( $account_details, $dhl_obj ) {
			$dhl_settings = $this->get_shipping_dhl_settings();

			// Always clear the stored expiration flag and any previously scheduled events first.
			// They are recomputed below from the current passwordValidUntil, so refreshing the
			// account never leaves a stale/false warning behind - including when the response
			// does not contain a passwordValidUntil value.
			wp_clear_scheduled_hook( 'dhl_myaccount_pwd_expiration_month' );
			wp_clear_scheduled_hook( 'dhl_myaccount_pwd_expiration_week' );

			$dhl_obj->set_dhl_myaccount_pwd_expiration( '' );

			if ( isset( $account_details->user->passwordValidUntil ) ) {
				$pwd_valid_until = strtotime( $account_details->user->passwordValidUntil );

				// Bail out on an unparseable date instead of treating it as epoch 0,
				// which would otherwise fall through to the "less than 7 days" branch
				// and raise a false expiration warning.
				if ( false !== $pwd_valid_until ) {
					$dhl_settings['dhl_pwd_valid_until'] = $pwd_valid_until;
					$dhl_obj->set_dhl_myaccount_info( $dhl_settings );

					// Compare against UTC time() to match strtotime() above and the
					// timestamp expected by wp_schedule_single_event(); current_time(
					// 'timestamp' ) returns local time and would show the warning early.
					$state = self::get_pwd_expiration_state( $pwd_valid_until, time() );

					if ( '' !== $state['flag'] ) {
						$dhl_obj->set_dhl_myaccount_pwd_expiration( $state['flag'] );
					}

					if ( false !== $state['schedule_month'] ) {
						wp_schedule_single_event( $state['schedule_month'], 'dhl_myaccount_pwd_expiration_month' );
					}

					if ( false !== $state['schedule_week'] ) {
						wp_schedule_single_event( $state['schedule_week'], 'dhl_myaccount_pwd_expiration_week' );
					}
				}
			}

			if ( isset( $account_details->shippingRights->details ) ) {
				foreach ( $account_details->shippingRights->details as $product_details ) {
					if ( ! empty( $product_details->billingNumber ) ) {
						$ekp           = substr( $product_details->billingNumber, 0, 10 );
						$product       = substr( $product_details->billingNumber, 10, 2 );
						$participation = substr( $product_details->billingNumber, 12, 2 );

						$dhl_settings['dhl_account_num'] = $ekp;

						$product_key = $product_details->product->key;
						if ( $product_key == 'dhlRetoure' ) {
							$dhl_settings['dhl_participation_return'] = $participation;
						} else {
							$dhl_settings[ 'dhl_participation_' . $product_key ] = $participation;
						}

						$booking_text                       = $product_details->bookingText;
						$booking_text_array[ $product_key ] = $booking_text;
					}
				}

				$dhl_obj->set_dhl_booking_text( $booking_text_array );
				$dhl_obj->set_dhl_myaccount_info( $dhl_settings );
			}
		}

		/**
		 * Determines the password-expiration warning state for a given validity timestamp.
		 *
		 * Pure helper (no side effects) so the notice/scheduling boundaries can be unit tested.
		 *
		 * @param int|false $valid_until Unix timestamp (UTC) until which the password is valid, or false if unknown.
		 * @param int       $now         Current Unix timestamp (UTC) to compare against.
		 * @return array {
		 *     @type string    $flag           Flag to store now: '' (none), '30days' or '7days'.
		 *     @type int|false $schedule_month Timestamp to schedule the 30-day notice at, or false for none.
		 *     @type int|false $schedule_week  Timestamp to schedule the 7-day notice at, or false for none.
		 * }
		 */
		public static function get_pwd_expiration_state( $valid_until, $now ) {
			$state = array(
				'flag'           => '',
				'schedule_month' => false,
				'schedule_week'  => false,
			);

			if ( false === $valid_until ) {
				return $state;
			}

			$timestamp_month = $valid_until - 30 * DAY_IN_SECONDS;
			$timestamp_week  = $valid_until - 7 * DAY_IN_SECONDS;

			if ( $timestamp_month > $now ) {
				// More than 30 days left: schedule both future notices.
				$state['schedule_month'] = $timestamp_month;
				$state['schedule_week']  = $timestamp_week;
			} elseif ( $timestamp_week > $now ) {
				// Between 7 and 30 days left: show the 30-day notice now, schedule the 7-day notice.
				$state['flag']          = '30days';
				$state['schedule_week'] = $timestamp_week;
			} else {
				// Less than 7 days left.
				$state['flag'] = '7days';
			}

			return $state;
		}

		public function dhl_myaccount_pwd_expiration_month_callback() {
			try {
				$dhl_obj = $this->get_dhl_factory();
			} catch ( Exception $e ) {
				return;
			}

			$dhl_obj->set_dhl_myaccount_pwd_expiration( '30days' );
		}

		public function dhl_myaccount_pwd_expiration_week_callback() {
			try {
				$dhl_obj = $this->get_dhl_factory();
			} catch ( Exception $e ) {
				return;
			}

			$dhl_obj->set_dhl_myaccount_pwd_expiration( '7days' );
		}

		public function password_expiration_notice_callback() {
			try {
				$dhl_obj = $this->get_dhl_factory();
			} catch ( Exception $e ) {
				return;
			}

			$notice_message = '';

			if ( ! $dhl_obj->is_dhl_paket() ) {
				return;
			}

			$pwd_expiration = $dhl_obj->get_dhl_myaccount_pwd_expiration();

			if ( '30days' == $pwd_expiration ) {
				$notice_message = esc_html__( 'Your DHL account password will expire in less than 30 days, please head to DHL business portal and reset your password.', 'dhl-for-woocommerce' );
			} elseif ( '7days' == $pwd_expiration ) {
				$notice_message = esc_html__( 'Your DHL account password will expire in less than 7 days, please head to DHL business portal and reset your password.', 'dhl-for-woocommerce' );
			}

			if ( ! empty( $notice_message ) ) {
				/* translators: %s is the warning message */
				echo '<div class="notice notice-warning is-dismissible"><p>' . sprintf( esc_html__( 'Warning: %s', 'dhl-for-woocommerce' ), esc_html( $notice_message ) ) . '</p></div>';
			}
		}

		public function checkout_block() {
			$extend_store = new PR_DHL_Extend_Store_Endpoint();
			new PR_DHL_Extend_Block_core();

			// Initialize endpoints and core functionality.
			$extend_store->init();

			// WooCommerce 11.1+ skips block integration setup on AJAX requests, so the block's AJAX actions are registered here.
			if ( wp_doing_ajax() && class_exists( 'PR_DHL_Blocks_Integration' ) ) {
				( new PR_DHL_Blocks_Integration() )->register_ajax_actions();
			}

			// Register the blocks integration with WooCommerce blocks.
			add_action( 'woocommerce_blocks_checkout_block_registration', function ( $integration_registry ) {
				if ( class_exists( 'PR_DHL_Blocks_Integration' ) ) {
					$integration_registry->register( new PR_DHL_Blocks_Integration() );
				}
			} );
		}

		public function register_pr_dhl_block_category( $categories ) {
			return array_merge(
				$categories,
				[
					[
						'slug'  => 'pr-dhl',
						'title' => __( 'DHL checkout Blocks', 'dhl-for-woocommerce' ),
					],
				]
			);
		}

	}

endif;

if ( ! function_exists( 'PR_DHL' ) ) {
	/**
	 * Activation hook.
	 */
	function pr_dhl_activate() {
		// Flag for permalink flushed
		update_option( 'dhl_permalinks_flushed', 0 );
	}

	register_activation_hook( __FILE__, 'pr_dhl_activate' );

	function PR_DHL() {
		return PR_DHL_WC::instance();
	}

	$PR_DHL_WC = PR_DHL();
}
