<?php

use PR\DHL\Utils\API_Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce order metabox for Deutsche Post INTERNETMARKE labels.
 *
 * Separate from the DHL Paket metabox — both can appear on the same order page.
 * Does NOT extend PR_DHL_WC_Order to avoid AJAX action conflicts with Paket.
 */
if ( ! class_exists( 'PR_DHL_WC_Order_Internetmarke' ) ) :

	class PR_DHL_WC_Order_Internetmarke {

		const METABOX_ID        = 'woocommerce-shipment-internetmarke-label';
		const LABEL_ITEMS_META  = '_pr_dhl_im_label_items';
		const LABEL_TRACKING_META = '_pr_dhl_im_label_tracking';
		// Records a completed purchase (shopOrderId + document link) the instant the
		// wallet is charged, before the PDF is downloaded. A retry reads this to recover
		// the document instead of buying a second stamp — the duplicate-charge guard.
		const LABEL_VOUCHER_META = '_pr_dhl_im_label_voucher';
		const NONCE_ACTION      = 'create-internetmarke-label';
		const NONCE_FIELD       = 'pr_dhl_im_label_nonce';

		public function __construct() {
			$this->init_hooks();
		}

		public function init_hooks() {
			// Register the metabox after the Paket metabox (priority 20); it is then
			// force-pinned to the top of the side column via force_metabox_to_top().
			add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 21, 2 );

			// Save on standard order save.
			add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_meta_box' ), 0, 2 );

			// AJAX handlers — separate actions from Paket to avoid double-firing.
			add_action( 'wp_ajax_wc_shipment_internetmarke_gen_label', array( $this, 'generate_label_ajax' ) );
			add_action( 'wp_ajax_wc_shipment_internetmarke_delete_label', array( $this, 'delete_label_ajax' ) );
			add_action( 'wp_ajax_wc_shipment_internetmarke_download_label', array( $this, 'download_label_ajax' ) );

			// Clean up local label PDF and order meta when an order is deleted.
			add_action( 'woocommerce_before_delete_order', array( $this, 'cleanup_on_order_delete' ) );
			add_action( 'before_delete_post', array( $this, 'cleanup_on_post_delete' ) );
		}
        
		/**
		 * Base products per Deutsche Post price list (ppl_v590_PARTNER, 20261116_PARTNER_PPL61), approved scope only.
		 *
		 * @since 4.1.3
		 *
		 * @param string|null $price_list One of the PR_DHL_API_Internetmarke::PRICE_LIST_* constants, the active price list by default.
		 * @return array Product key => array( name, group, services, variants ).
		 */
		private static function get_product_table( $price_list = null ) {
			$domestic_services = array( 'einschreiben_einwurf', 'einschreiben', 'rueckschein' );

			$v590 = array(
				'1'     => array(
					'name'     => 'Standardbrief',
					'group'    => 'domestic',
					'services' => $domestic_services,
					'variants' => array(
						'none'         => 1,
						'einwurf'      => 1002,
						'einschreiben' => 1007,
						'rueckschein'  => 1008,
					),
				),
				'11'    => array(
					'name'     => 'Kompaktbrief',
					'group'    => 'domestic',
					'services' => $domestic_services,
					'variants' => array(
						'none'         => 11,
						'einwurf'      => 1012,
						'einschreiben' => 1017,
						'rueckschein'  => 1018,
					),
				),
				'21'    => array(
					'name'     => 'Großbrief',
					'group'    => 'domestic',
					'services' => $domestic_services,
					'variants' => array(
						'none'         => 21,
						'einwurf'      => 1022,
						'einschreiben' => 1027,
						'rueckschein'  => 1028,
					),
				),
				'31'    => array(
					'name'     => 'Maxibrief',
					'group'    => 'domestic',
					'services' => $domestic_services,
					'variants' => array(
						'none'         => 31,
						'einwurf'      => 1032,
						'einschreiben' => 1037,
						'rueckschein'  => 1038,
					),
				),
				'41'    => array(
					'name'     => 'Maxibrief bis 2000 g + Zusatzentgelt MBf',
					'group'    => 'domestic',
					'services' => $domestic_services,
					'variants' => array(
						'none'         => 41,
						'einwurf'      => 1042,
						'einschreiben' => 1047,
						'rueckschein'  => 1048,
					),
				),
				'290'   => array(
					'name'     => 'Warensendung',
					'group'    => 'domestic',
					'services' => array(),
					'variants' => array(
						'none' => 290,
					),
				),
				'331'   => array(
					'name'     => 'Warensendung 2.000 + Gewichtszuschlag',
					'group'    => 'domestic',
					'services' => array(),
					'variants' => array(
						'none' => 331,
					),
				),
				'10001' => array(
					'name'     => 'Standardbrief Intern. GK',
					'group'    => 'international',
					'services' => array( 'einschreiben' ),
					'variants' => array(
						'none'         => 10001,
						'einschreiben' => 11006,
					),
				),
				'10011' => array(
					'name'     => 'Kompaktbrief Intern. GK',
					'group'    => 'international',
					'services' => array( 'einschreiben' ),
					'variants' => array(
						'none'         => 10011,
						'einschreiben' => 11016,
					),
				),
				'10051' => array(
					'name'     => 'Großbrief Intern. GK',
					'group'    => 'international',
					'services' => array( 'einschreiben' ),
					'variants' => array(
						'none'         => 10051,
						'einschreiben' => 11056,
					),
				),
				'10071' => array(
					'name'     => 'Maxibrief Intern. bis 1.000g GK',
					'group'    => 'international',
					'services' => array( 'einschreiben' ),
					'variants' => array(
						'none'         => 10071,
						'einschreiben' => 11076,
					),
				),
				'10091' => array(
					'name'     => 'Maxibrief Intern. bis 2.000g GK',
					'group'    => 'international',
					'services' => array( 'einschreiben' ),
					'variants' => array(
						'none'         => 10091,
						'einschreiben' => 11096,
					),
				),
			);

			$ppl61 = $v590;
			unset( $ppl61['41'], $ppl61['10091'] );
			$ppl61['10051']['name'] = 'Midibrief Intern. GK';
			$ppl61['10071']['name'] = 'Großbrief Intern. bis 1.000g GK';

			$tables = array(
				PR_DHL_API_Internetmarke::PRICE_LIST_V590  => $v590,
				PR_DHL_API_Internetmarke::PRICE_LIST_PPL61 => $ppl61,
			);

			$price_list = $price_list ?? PR_DHL_API_Internetmarke::get_active_price_list();

			return $tables[ $price_list ] ?? array();
		}

		/**
		 * Find a base product in any price list, the active one first.
		 *
		 * @since 4.1.3
		 *
		 * @param string $product_key Base product key.
		 * @return array|null The product entry, or null if no price list has it.
		 */
		private static function find_product_in_any_price_list( $product_key ) {
			$price_lists = array_unique(
				array(
					PR_DHL_API_Internetmarke::get_active_price_list(),
					PR_DHL_API_Internetmarke::PRICE_LIST_PPL61,
					PR_DHL_API_Internetmarke::PRICE_LIST_V590,
				)
			);

			foreach ( $price_lists as $price_list ) {
				$table = self::get_product_table( $price_list );

				if ( isset( $table[ $product_key ] ) ) {
					return $table[ $product_key ];
				}
			}

			return null;
		}

		/**
		 * Get the product that replaces a product no longer in the active price list.
		 *
		 * PPL 61 Maxibrief (31) covers up to 2000 g, so it replaces "Maxibrief bis 2000 g" (41).
		 * Products without a replacement in the same group return an empty string.
		 *
		 * @since 4.1.3
		 *
		 * @param string $product_key Base product key that left the active price list.
		 * @return string Replacement product key, or '' when the merchant has to choose.
		 */
		private static function get_replacement_product( $product_key ) {
			$replacements = array( '41' => '31' );
			$table        = self::get_product_table();
			$replacement  = $replacements[ $product_key ] ?? '';

			return isset( $table[ $replacement ] ) ? $replacement : '';
		}

		/**
		 * Base products shown in the dropdown for the active price list.
		 *
		 * @return array Product key => display name.
		 */
		public static function get_base_products() {
			return wp_list_pluck( self::get_product_table(), 'name' );
		}

		/**
		 * Services available per base product in the active price list (drives checkbox visibility).
		 * Service keys are internal identifiers; display labels use original Deutsche Post naming.
		 *
		 * @return array  product-key => string[] service keys
		 */
		public static function get_product_services_map() {
			return wp_list_pluck( self::get_product_table(), 'services' );
		}

		/**
		 * Service display labels — original Deutsche Post naming, no English translation.
		 *
		 * @return array  service-key => display label
		 */
		public static function get_service_labels() {
			return array(
				'einschreiben_einwurf' => 'EINSCHREIBEN EINWURF',
				'einschreiben'         => 'EINSCHREIBEN',
				'rueckschein'          => 'RÜCKSCHEIN',
			);
		}

		/**
		 * Resolve a product key + selected services to the actual INTERNETMARKE product ID.
		 *
		 * Rules (from approved spreadsheet):
		 * - EINSCHREIBEN EINWURF is mutually exclusive with EINSCHREIBEN.
		 * - RÜCKSCHEIN is only valid together with EINSCHREIBEN (not with EINWURF).
		 *
		 * @param  string      $product_key Key from get_base_products().
		 * @param  string[]    $services    Selected service keys.
		 * @param  string|null $price_list  Price list to resolve in, the active price list by default.
		 * @return int|null                 INTERNETMARKE product ID, or null if the product is not in the price list or the combination is invalid.
		 */
		public static function resolve_product_id( $product_key, array $services, $price_list = null ) {
			$table = self::get_product_table( $price_list );

			if ( ! isset( $table[ $product_key ] ) ) {
				return null;
			}

			// Only honor services allowed for this product; client-side visibility is
			// not authoritative, so a crafted request cannot force an invalid combination.
			$services = array_values( array_intersect( $services, $table[ $product_key ]['services'] ) );

			$variants         = $table[ $product_key ]['variants'];
			$has_einwurf      = in_array( 'einschreiben_einwurf', $services, true );
			$has_einschreiben = in_array( 'einschreiben', $services, true );
			$has_rueckschein  = in_array( 'rueckschein', $services, true );

			if ( $has_einwurf ) {
				return isset( $variants['einwurf'] ) ? $variants['einwurf'] : null;
			}

			if ( $has_einschreiben && $has_rueckschein ) {
				return isset( $variants['rueckschein'] ) ? $variants['rueckschein'] : null;
			}

			if ( $has_einschreiben ) {
				return isset( $variants['einschreiben'] ) ? $variants['einschreiben'] : null;
			}

			return isset( $variants['none'] ) ? $variants['none'] : null;
		}


		/**
		 * Register the INTERNETMARKE metabox on the order page.
		 *
		 * @param string           $post_type
		 * @param WP_Post|WC_Order $post_or_order_object
		 */
		public function add_meta_box( $post_type, $post_or_order_object ) {
			// Internetmarke is only available for German stores.
			if ( 'DE' !== WC()->countries->get_base_country() ) {
				return;
			}

			// Hide metabox until credentials are saved.
			$settings = get_option( 'woocommerce_pr_dhl_paket_settings', array() );
			if ( empty( $settings['internetmarke_api_user'] ) || empty( $settings['internetmarke_api_password'] ) ) {
				return;
			}

			$order = $this->init_order_object( $post_or_order_object );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$screen = API_Utils::is_HPOS() ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

			add_meta_box(
				self::METABOX_ID,
				esc_html__( 'INTERNETMARKE Label', 'dhl-for-woocommerce' ),
				array( $this, 'meta_box' ),
				$screen,
				'side',
				'high'
			);

			// Pin the metabox to the very top of the side column, overriding any
			// per-user drag order WordPress may have saved for this screen.
			add_filter( 'get_user_option_meta-box-order_' . $screen, array( $this, 'force_metabox_to_top' ) );
		}

		/**
		 * Force the INTERNETMARKE metabox to the top of the "side" column.
		 *
		 * WordPress stores each user's drag-and-drop metabox order and renders
		 * boxes in that saved order regardless of the priority passed to
		 * add_meta_box(). Filtering the saved order here keeps our metabox pinned
		 * first in the side context on every load.
		 *
		 * @param  array|false $order Saved metabox order keyed by context.
		 * @return array
		 */
		public function force_metabox_to_top( $order ) {
			if ( ! is_array( $order ) ) {
				$order = array();
			}

			// Make sure our box isn't lingering in another context.
			foreach ( array( 'normal', 'advanced' ) as $context ) {
				if ( ! empty( $order[ $context ] ) ) {
					$ids             = array_diff( array_filter( explode( ',', $order[ $context ] ) ), array( self::METABOX_ID ) );
					$order[ $context ] = implode( ',', $ids );
				}
			}

			$side = isset( $order['side'] ) ? array_filter( explode( ',', $order['side'] ) ) : array();
			$side = array_values( array_diff( $side, array( self::METABOX_ID ) ) );
			array_unshift( $side, self::METABOX_ID );
			$order['side'] = implode( ',', $side );

			return $order;
		}

		/**
		 * Normalise the metabox callback parameter to a WC_Order (supports HPOS and legacy).
		 *
		 * @param  WP_Post|WC_Order $metabox_object
		 * @return WC_Order|false
		 */
		protected function init_order_object( $metabox_object ) {
			if ( is_a( $metabox_object, 'WP_Post' ) ) {
				return wc_get_order( $metabox_object->ID );
			}

			if ( is_a( $metabox_object, 'WC_Order' ) ) {
				return $metabox_object;
			}

			return false;
		}

		// -------------------------------------------------------------------------
		// Metabox render
		// -------------------------------------------------------------------------

		/**
		 * Render the INTERNETMARKE metabox content.
		 *
		 * Follows the same structural pattern as the Paket metabox:
		 * - button HTML is built in PHP and passed via wp_localize_script
		 * - JS uses those strings in the AJAX success handler
		 *
		 * @param WP_Post|WC_Order $post_or_order_object
		 */
		public function meta_box( $post_or_order_object ) {
			$order = $this->init_order_object( $post_or_order_object );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$order_id = $order->get_id();

			$label_items    = $this->get_label_items( $order_id );
			$label_tracking = $this->get_label_tracking( $order_id );

			$selected_product = ! empty( $label_items['pr_dhl_im_product'] )
				? $label_items['pr_dhl_im_product']
				: '11'; // default to Kompaktbrief

			$saved_services = ! empty( $label_items['pr_dhl_im_services'] ) && is_array( $label_items['pr_dhl_im_services'] )
				? $label_items['pr_dhl_im_services']
				: array();

			$has_label = ! empty( $label_tracking );

			// A stamp was already bought but its document was never downloaded (a failure
			// after the charge). The main button then recovers the document instead of
			// buying again, and its label reflects that so the merchant isn't afraid of a
			// double charge.
			$voucher     = $this->get_label_voucher( $order_id );
			$is_pending  = ! $has_label && ! empty( $voucher['shop_order_id'] );
			// Lock the selection once a stamp exists (bought or pending) — changing it can't
			// alter what has already been paid for; deleting the label unlocks it again.
			$is_disabled = ( $has_label || $is_pending ) ? 'disabled' : '';

			$product_table   = self::get_product_table();
			$retired_product = '';

			// A product that left the price list stays visible on orders that already have a
			// stamp for it; orders without a stamp move to its replacement or ask for a choice.
			if ( ! isset( $product_table[ $selected_product ] ) ) {
				$saved_product = self::find_product_in_any_price_list( $selected_product );

				if ( $is_disabled ) {
					$product_table[ $selected_product ] = $saved_product ?? array(
						'name'     => $selected_product,
						'group'    => 'domestic',
						'services' => $saved_services,
						'variants' => array(),
					);
				} else {
					$retired_product  = $saved_product['name'] ?? $selected_product;
					$selected_product = self::get_replacement_product( $selected_product );
				}
			}

			$base_products  = wp_list_pluck( $product_table, 'name' );
			$services_map   = wp_list_pluck( $product_table, 'services' );
			$service_labels = self::get_service_labels();

			$domestic_products = array_keys( wp_list_filter( $product_table, array( 'group' => 'domestic' ) ) );
			$intl_products     = array_keys( wp_list_filter( $product_table, array( 'group' => 'international' ) ) );

			// Build button HTML in PHP — same pattern as Paket metabox — so the JS
			// success handler can inject pre-translated strings without string literals in JS.
			$main_button_label = $is_pending
				? esc_html__( 'Retrieve document', 'dhl-for-woocommerce' )
				: esc_html__( 'Generate label', 'dhl-for-woocommerce' );
			$main_button = '<button id="im-label-button" class="button button-primary">'
				. $main_button_label
				. '</button>';

			$label_url    = $has_label ? esc_url( $this->get_download_label_url( $order_id ) ) : '#';
			$print_button = '<a href="' . $label_url . '" id="im-label-print" class="button button-primary" download target="_blank">'
				. esc_html__( 'Download label', 'dhl-for-woocommerce' )
				. '</a>';

			$delete_label = '<span class="wc_dhl_delete"><a href="#" id="im-delete-label">'
				. esc_html__( 'Delete label', 'dhl-for-woocommerce' )
				. '</a></span>';

			// Data passed to JS — mirrors the pattern in pr-dhl.js / dhl_label_data.
			$im_order_data = array(
				'ajax_url'     => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::NONCE_ACTION ),
				'order_id'     => $order_id,
				'services_map' => $services_map,
				'has_label'    => $has_label,
				'ajax_error'   => esc_html__( 'The label request failed or timed out. Please check the order and try again.', 'dhl-for-woocommerce' ),
			);

			$im_label_data = array(
				'main_button'  => $main_button,
				'print_button' => $print_button,
				'delete_label' => $delete_label,
			);

			?>
			<div id="shipment-im-label-form">

				<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>

				<div class="shipment-dhl-row-container shipment-im-row-product">
					<div class="shipment-dhl-icon-container">
						<span class="shipment-dhl-icon shipment-dhl-icon-service"></span>
						<?php esc_html_e( 'Product', 'dhl-for-woocommerce' ); ?>
					</div>

					<p class="form-field">
						<label for="pr_dhl_im_product"><?php esc_html_e( 'Product selected:', 'dhl-for-woocommerce' ); ?></label>
						<select id="pr_dhl_im_product" name="pr_dhl_im_product" <?php echo esc_attr( $is_disabled ); ?>>
							<?php if ( '' === $selected_product ) : ?>
								<option value="" selected><?php esc_html_e( 'Choose a product', 'dhl-for-woocommerce' ); ?></option>
							<?php endif; ?>
							<optgroup label="<?php esc_attr_e( 'Domestic', 'dhl-for-woocommerce' ); ?>">
								<?php foreach ( $domestic_products as $key ) : ?>
									<?php if ( isset( $base_products[ $key ] ) ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected_product, $key ); ?>>
											<?php echo esc_html( $base_products[ $key ] ); ?>
										</option>
									<?php endif; ?>
								<?php endforeach; ?>
							</optgroup>
							<optgroup label="<?php esc_attr_e( 'International', 'dhl-for-woocommerce' ); ?>">
								<?php foreach ( $intl_products as $key ) : ?>
									<?php if ( isset( $base_products[ $key ] ) ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected_product, $key ); ?>>
											<?php echo esc_html( $base_products[ $key ] ); ?>
										</option>
									<?php endif; ?>
								<?php endforeach; ?>
							</optgroup>
						</select>
					</p>
					<?php if ( '' !== $retired_product ) : ?>
						<p class="im-retired-product-notice">
							<?php
							/* translators: %s: Deutsche Post product name saved on the order. */
							echo esc_html( sprintf( __( '"%s" is no longer in the Deutsche Post price list. Please check the product before you generate the label.', 'dhl-for-woocommerce' ), $retired_product ) );
							?>
						</p>
					<?php endif; ?>
				</div>

				<div class="shipment-dhl-row-container shipment-im-row-services" id="im-services-container">
					<div class="shipment-dhl-icon-container">
						<span class="shipment-dhl-icon shipment-dhl-icon-additional-services"></span>
						<?php esc_html_e( 'Additional services', 'dhl-for-woocommerce' ); ?>
					</div>

					<?php foreach ( $service_labels as $service_key => $service_label ) : ?>
						<?php
						$available_for_default = in_array( $service_key, $services_map[ $selected_product ] ?? array(), true );
						$checked               = in_array( $service_key, $saved_services, true );
						$row_style             = $available_for_default ? '' : 'display:none;';

						// RÜCKSCHEIN is further hidden if EINSCHREIBEN is not checked; JS manages this on interaction.
						if ( 'rueckschein' === $service_key && $available_for_default && ! in_array( 'einschreiben', $saved_services, true ) ) {
							$row_style = 'display:none;';
						}
						?>
						<p class="form-field im-service-row im-service-row-<?php echo esc_attr( $service_key ); ?>"
						   data-service="<?php echo esc_attr( $service_key ); ?>"
						   style="<?php echo esc_attr( $row_style ); ?>">
							<label>
								<input
									type="checkbox"
									id="pr_dhl_im_service_<?php echo esc_attr( $service_key ); ?>"
									name="pr_dhl_im_services[]"
									value="<?php echo esc_attr( $service_key ); ?>"
									<?php checked( $checked ); ?>
									<?php echo esc_attr( $is_disabled ); ?>
								/>
								<?php echo esc_html( $service_label ); // Original Deutsche Post name — no English translation. ?>
							</label>
						</p>
					<?php endforeach; ?>
				</div>

				<?php if ( $has_label ) : ?>

					<?php
					echo $print_button; // phpcs:ignore WordPress.Security.EscapeOutput
					echo ' ';
					echo $delete_label; // phpcs:ignore WordPress.Security.EscapeOutput
					?>

					<?php if ( ! empty( $label_tracking['tracking_number'] ) ) : ?>
						<p class="im-tracking-number">
							<?php
							echo esc_html__( 'Tracking number:', 'dhl-for-woocommerce' ) . ' ';
							echo esc_html( $label_tracking['tracking_number'] );
							?>
						</p>
					<?php endif; ?>

				<?php else : ?>

					<?php if ( $is_pending ) : ?>
						<p class="im-pending-notice">
							<?php esc_html_e( 'A stamp was already purchased for this order but its document was not saved. Retrieving it will not charge you again.', 'dhl-for-woocommerce' ); ?>
						</p>
					<?php endif; ?>

					<?php echo $main_button; // phpcs:ignore WordPress.Security.EscapeOutput ?>

					<?php if ( $is_pending ) : ?>
						<?php echo ' ' . $delete_label; // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php endif; ?>

				<?php endif; ?>

			</div>
			<?php

			wp_enqueue_script(
				'wc-shipment-im-order-js',
				PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-internetmarke-order.js',
				array( 'jquery' ),
				PR_DHL_VERSION,
				true
			);
			wp_localize_script( 'wc-shipment-im-order-js', 'dhl_im_order_data', $im_order_data );
			wp_localize_script( 'wc-shipment-im-order-js', 'dhl_im_label_data', $im_label_data );
		}


		/**
		 * Persist selected product and services when the order is saved via the standard form.
		 *
		 * Orders with a bought stamp keep their saved selection: the locked fields are not
		 * posted, and the selection is the only record of what was bought.
		 *
		 * @param int          $post_id Order ID.
		 * @param WP_Post|null $post    Post object, unused.
		 */
		public function save_meta_box( $post_id, $post = null ) {
			if ( empty( $_POST[ self::NONCE_FIELD ] ) ) {
				return;
			}

			$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );
			if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
				return;
			}

			if ( ! current_user_can( 'edit_shop_orders' ) ) {
				return;
			}

			$voucher = $this->get_label_voucher( $post_id );
			if ( ! empty( $this->get_label_tracking( $post_id ) ) || ! empty( $voucher['shop_order_id'] ) ) {
				return;
			}

			$args = array();

			if ( isset( $_POST['pr_dhl_im_product'] ) ) {
				$args['pr_dhl_im_product'] = sanitize_text_field( wp_unslash( $_POST['pr_dhl_im_product'] ) );
			}

			// Services come as a checkbox array or may be absent when none are checked.
			$args['pr_dhl_im_services'] = array();
			if ( isset( $_POST['pr_dhl_im_services'] ) && is_array( $_POST['pr_dhl_im_services'] ) ) {
				$args['pr_dhl_im_services'] = array_map( 'sanitize_text_field', wp_unslash( $_POST['pr_dhl_im_services'] ) );
			}

			if ( ! empty( $args ) ) {
				$this->save_label_items( $post_id, $args );
			}
		}

		// -------------------------------------------------------------------------
		// AJAX: Generate label
		// -------------------------------------------------------------------------

		/**
		 * AJAX handler: save selections and attempt label generation via the Internetmarke API.
		 * Follows the same error-handling pattern as PR_DHL_WC_Order::save_meta_box_ajax().
		 * The price list is picked once per request, so the product and its price always come from the same list.
		 *
		 * @return void
		 */
		public function generate_label_ajax() {
			$this->begin_output_capture();

			check_ajax_referer( self::NONCE_ACTION, self::NONCE_FIELD );

			if ( ! current_user_can( 'edit_shop_orders' ) ) {
				$this->send_json_response( array( 'error' => esc_html__( 'You do not have permission to generate labels.', 'dhl-for-woocommerce' ) ) );
				wp_die();
			}

			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( ! $order_id ) {
				$this->send_json_response( array( 'error' => esc_html__( 'Invalid order ID.', 'dhl-for-woocommerce' ) ) );
				wp_die();
			}

			// Save form inputs first — same order as Paket's save_meta_box_ajax().
			$this->save_meta_box( $order_id );

			$label_items = $this->get_label_items( $order_id );
			$product_key = isset( $label_items['pr_dhl_im_product'] ) ? $label_items['pr_dhl_im_product'] : '';
			$services    = isset( $label_items['pr_dhl_im_services'] ) && is_array( $label_items['pr_dhl_im_services'] )
				? $label_items['pr_dhl_im_services']
				: array();

			$voucher    = $this->get_label_voucher( $order_id );
			$price_list = PR_DHL_API_Internetmarke::get_active_price_list();
			$product_id = null;

			// Recovering a bought stamp needs no product, so it also works after the product left the price list.
			if ( empty( $voucher['shop_order_id'] ) ) {
				$product_id = self::resolve_product_id( $product_key, $services, $price_list );

				if ( null === $product_id ) {
					$error = null === self::find_product_in_any_price_list( $product_key )
						? __( 'Invalid product / service combination. Please check your selection.', 'dhl-for-woocommerce' )
						: __( 'This product is no longer in the Deutsche Post price list. Please reload the order and choose another product.', 'dhl-for-woocommerce' );

					$this->send_json_response( array( 'error' => esc_html( $error ) ) );
					wp_die();
				}
			}

			try {
				$im_api = new PR_DHL_API_Internetmarke();

				if ( empty( $voucher['shop_order_id'] ) ) {
					// First attempt: buy the stamp (this debits the Portokasse wallet) and
					// persist the voucher immediately, before downloading, so a later
					// download failure can never trigger a second charge.
					$voucher = $im_api->purchase_label( $order_id, $product_id, $price_list );
					$this->save_label_voucher( $order_id, $voucher );
				} else {
					// A charge is already recorded for this order. Never purchase again —
					// recover the (possibly expired) document via the documented read-only
					// GET endpoint, which returns a fresh link without charging.
					$voucher = $this->retrieve_label_voucher( $im_api, $order_id, $voucher['shop_order_id'] );
					$this->save_label_voucher( $order_id, $voucher );
				}

				if ( empty( $voucher['remote_link'] ) ) {
					throw new Exception( esc_html__( 'The stamp was purchased but INTERNETMARKE returned no document. Click "Retrieve document" to try again — you will not be charged twice.', 'dhl-for-woocommerce' ) );
				}

				// Download is retry-safe: the purchase is already persisted above.
				$im_api->download_voucher( $voucher['remote_link'], $order_id );

				$this->save_label_tracking(
					$order_id,
					array(
						'label_url'       => $this->get_download_label_url( $order_id ),
						'tracking_number' => isset( $voucher['tracking_number'] ) ? $voucher['tracking_number'] : '',
					)
				);

				$this->send_json_response(
					array(
						'label_url'       => esc_url_raw( $this->get_download_label_url( $order_id ) ),
						'tracking_number' => isset( $voucher['tracking_number'] ) ? esc_html( $voucher['tracking_number'] ) : '',
						'download_msg'    => esc_html__( 'Your INTERNETMARKE label is ready. Click "Download label" to save it.', 'dhl-for-woocommerce' ),
					)
				);

			} catch ( Exception $e ) {
				// Domain errors carry safe, translated, user-facing messages.
				$this->send_json_response( array( 'error' => $e->getMessage() ) );
			} catch ( \Throwable $e ) {
				// Native PHP errors (TypeError, etc.) can leak internal detail — log the
				// raw message and return a generic one.
				PR_DHL()->log_msg( '[INTERNETMARKE] Unexpected error generating label for order ' . $order_id . ': ' . $e->getMessage() );
				$this->send_json_response( array( 'error' => esc_html__( 'The label could not be generated because of an unexpected error. Please check the DHL logs and try again.', 'dhl-for-woocommerce' ) ) );
			}

			wp_die();
		}

		/**
		 * AJAX handler: remove the stored INTERNETMARKE label tracking data.
		 * Follows the same response pattern as PR_DHL_WC_Order::delete_label_ajax().
		 */
		public function delete_label_ajax() {
			$this->begin_output_capture();

			check_ajax_referer( self::NONCE_ACTION, self::NONCE_FIELD );

			if ( ! current_user_can( 'edit_shop_orders' ) ) {
				$this->send_json_response( array( 'error' => esc_html__( 'You do not have permission to delete labels.', 'dhl-for-woocommerce' ) ) );
				wp_die();
			}

			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			if ( ! $order_id ) {
				$this->send_json_response( array( 'error' => esc_html__( 'Invalid order ID.', 'dhl-for-woocommerce' ) ) );
				wp_die();
			}

			$this->delete_label_tracking( $order_id );
			$this->delete_label_voucher( $order_id );
			$this->delete_label_file( $order_id );

			$this->send_json_response(
				array(
					'button_txt' => esc_html__( 'Generate label', 'dhl-for-woocommerce' ),
				)
			);
			wp_die();
		}

		/**
		 * Send a JSON AJAX response, discarding any stray output first.
		 *
		 * PHP notices/warnings, or wpdb database-error prints emitted when a site
		 * runs with WP_DEBUG_DISPLAY enabled, would otherwise be written to the
		 * response body before the JSON — breaking JSON parsing on the client and
		 * making the label request appear to fail even though it succeeded. The
		 * matching ob_start() at the top of each handler captures that output; here
		 * we drop it so the body is always valid JSON, whatever the site's debug config.
		 *
		 * @param mixed $data Response payload passed straight to wp_send_json().
		 */
		protected function send_json_response( $data ) {
			$this->discard_captured_output();

			wp_send_json( $data );
		}

		/**
		 * Nested output-buffer level present when the current AJAX handler started.
		 *
		 * @var int
		 */
		protected $entry_ob_level = 0;

		/**
		 * Start capturing stray output, remembering the pre-existing buffer level so we
		 * only ever discard our own buffers, never those owned by core or other plugins.
		 */
		protected function begin_output_capture() {
			$this->entry_ob_level = ob_get_level();
			ob_start();
		}

		/**
		 * Discard only the buffers opened by this handler, leaving any buffer that existed
		 * beforehand intact so we don't swallow output (or errors) captured elsewhere.
		 */
		protected function discard_captured_output() {
			while ( ob_get_level() > $this->entry_ob_level ) {
				ob_end_clean();
			}
		}

		// -------------------------------------------------------------------------
		// Order meta helpers
		// -------------------------------------------------------------------------

		/**
		 * Merge and save label field values to order meta.
		 *
		 * @param int   $order_id
		 * @param array $items
		 */
		protected function save_label_items( $order_id, array $items ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$existing = $order->get_meta( self::LABEL_ITEMS_META );
			if ( is_array( $existing ) ) {
				$items = array_merge( $existing, $items );
			}

			$order->update_meta_data( self::LABEL_ITEMS_META, $items );
			$order->save();
		}

		/**
		 * Retrieve saved label field values from order meta.
		 *
		 * @param  int   $order_id
		 * @return array
		 */
		public function get_label_items( $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return array();
			}

			$items = $order->get_meta( self::LABEL_ITEMS_META );

			return is_array( $items ) ? $items : array();
		}

		/**
		 * Save label tracking data (tracking number, label URL, etc.) to order meta.
		 *
		 * @param int   $order_id
		 * @param array $tracking_info
		 */
		public function save_label_tracking( $order_id, array $tracking_info ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$order->update_meta_data( self::LABEL_TRACKING_META, $tracking_info );
			$order->save_meta_data();
		}

		/**
		 * Retrieve stored label tracking data.
		 *
		 * @param  int   $order_id
		 * @return array
		 */
		public function get_label_tracking( $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return array();
			}

			$tracking = $order->get_meta( self::LABEL_TRACKING_META );

			return is_array( $tracking ) ? $tracking : array();
		}

		/**
		 * Remove label tracking data so the metabox reverts to its initial state.
		 *
		 * @param int $order_id
		 */
		public function delete_label_tracking( $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$order->delete_meta_data( self::LABEL_TRACKING_META );
			$order->save();
		}

		/**
		 * Retrieve the recorded purchase voucher (shopOrderId, document link, tracking).
		 *
		 * Present as soon as the wallet is charged, before the PDF is downloaded, so a
		 * retry can recover the document instead of buying a second stamp.
		 *
		 * @param  int   $order_id
		 * @return array { shop_order_id: string, remote_link: string, tracking_number: string }
		 */
		public function get_label_voucher( $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return array();
			}

			$voucher = $order->get_meta( self::LABEL_VOUCHER_META );

			return is_array( $voucher ) ? $voucher : array();
		}

		/**
		 * Record the purchase voucher the moment the stamp is bought.
		 *
		 * @param int   $order_id
		 * @param array $voucher { shop_order_id, remote_link, tracking_number }
		 */
		public function save_label_voucher( $order_id, array $voucher ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$order->update_meta_data( self::LABEL_VOUCHER_META, $voucher );
			$order->save_meta_data();
		}

		/**
		 * Remove the recorded purchase voucher (on delete, so a fresh purchase can start).
		 *
		 * @param int $order_id
		 */
		public function delete_label_voucher( $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! is_a( $order, 'WC_Order' ) ) {
				return;
			}

			$order->delete_meta_data( self::LABEL_VOUCHER_META );
			$order->save();
		}

		/**
		 * Re-fetch a bought stamp from Deutsche Post without charging again.
		 *
		 * Stamps bought with earlier versions were saved under the WooCommerce order ID
		 * instead of Deutsche Post's shopOrderId. When Deutsche Post does not know that ID,
		 * the merchant is told where to get the stamp instead.
		 *
		 * @param PR_DHL_API_Internetmarke $im_api        Internetmarke API.
		 * @param int                      $order_id      WooCommerce order ID.
		 * @param string                   $shop_order_id Saved shopOrderId.
		 * @return array { shop_order_id: string, remote_link: string, tracking_number: string }
		 * @throws Exception When Deutsche Post cannot return the stamp.
		 */
		protected function retrieve_label_voucher( $im_api, $order_id, $shop_order_id ) {
			try {
				return $im_api->retrieve_label( $shop_order_id );
			} catch ( Exception $e ) {
				// Client::extract_error_message() starts the message with the API error title.
				if ( (string) $order_id !== (string) $shop_order_id || 0 !== strpos( $e->getMessage(), 'unknownShopOrderId' ) ) {
					throw $e;
				}

				PR_DHL()->log_msg( '[INTERNETMARKE] Deutsche Post does not know the stamp saved under the WooCommerce order ID for order ' . $order_id . ': ' . $e->getMessage() );

				throw new Exception( esc_html__( 'Deutsche Post could not find this stamp because it was saved under the WooCommerce order number by an earlier plugin version. It is paid: download it from your purchases in the Deutsche Post Portokasse. You were not charged again.', 'dhl-for-woocommerce' ) );
			}
		}

		/**
		 * Delete the local label PDF when a HPOS order is deleted. The order meta is
		 * removed together with the order, so only the file needs cleaning up here.
		 *
		 * @param int $order_id
		 */
		public function cleanup_on_order_delete( $order_id ) {
			$this->delete_label_file( $order_id );
		}

		/**
		 * Delete the local label PDF when a legacy post-based order is deleted. The order
		 * meta is removed together with the post, so only the file needs cleaning up here.
		 *
		 * @param int $post_id
		 */
		public function cleanup_on_post_delete( $post_id ) {
			if ( 'shop_order' !== get_post_type( $post_id ) ) {
				return;
			}
			$this->delete_label_file( $post_id );
		}

		/**
		 * Remove the locally-stored label PDF for an order (if it exists).
		 *
		 * @param int $order_id
		 */
		protected function delete_label_file( $order_id ) {
			$file_path = $this->get_label_file_path( $order_id );

			if ( file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}
		}

		/**
		 * Absolute path to the locally-stored label PDF for an order.
		 *
		 * @param int $order_id
		 * @return string
		 */
		protected function get_label_file_path( $order_id ) {
			$dir = PR_DHL()->get_dhl_label_folder_dir();

			return '' === $dir ? '' : $dir . 'dhl-im-label-' . (int) $order_id . '.pdf';
		}

		/**
		 * Build a protected admin-ajax URL that streams the label PDF.
		 *
		 * The label folder is protected by `deny from all`, so the raw uploads URL
		 * returns 403. Serving the file via readfile() through this endpoint bypasses
		 * that — the same approach as the Paket download endpoint.
		 *
		 * @param int $order_id
		 * @return string
		 */
		protected function get_download_label_url( $order_id ) {
			return add_query_arg(
				array(
					'action'   => 'wc_shipment_internetmarke_download_label',
					'order_id' => (int) $order_id,
					'nonce'    => wp_create_nonce( 'download-internetmarke-label-' . (int) $order_id ),
				),
				admin_url( 'admin-ajax.php' )
			);
		}

		/**
		 * AJAX handler: stream the stored label PDF to an authorised user.
		 *
		 * Bypasses the label folder's `deny from all` protection by reading the file
		 * server-side after verifying the nonce and capability.
		 */
		public function download_label_ajax() {
			// Capture stray output so it cannot corrupt the PDF binary or send
			// premature headers; discarded before the file is streamed below.
			$this->begin_output_capture();

			$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
			$nonce    = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

			if ( ! $order_id || ! wp_verify_nonce( $nonce, 'download-internetmarke-label-' . $order_id ) ) {
				wp_die( esc_html__( 'Invalid or expired label download link.', 'dhl-for-woocommerce' ), '', array( 'response' => 403 ) );
			}

			if ( ! current_user_can( 'edit_shop_orders' ) ) {
				wp_die( esc_html__( 'You do not have permission to download labels.', 'dhl-for-woocommerce' ), '', array( 'response' => 403 ) );
			}

			$file_path = $this->get_label_file_path( $order_id );

			if ( ! file_exists( $file_path ) ) {
				wp_die( esc_html__( 'Label file not found.', 'dhl-for-woocommerce' ), '', array( 'response' => 404 ) );
			}

			$this->discard_captured_output();

			nocache_headers();
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: inline; filename="dhl-im-label-' . $order_id . '.pdf"' );
			header( 'Content-Length: ' . filesize( $file_path ) );
			readfile( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit;
		}
	}

endif;
