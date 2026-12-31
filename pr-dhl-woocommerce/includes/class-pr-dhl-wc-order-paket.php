<?php
use PR\DHL\REST_API\Parcel_DE\Item_Info;
use PR\DHL\Utils\API_Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * WooCommerce DHL Shipping Order.
 *
 * @package  PR_DHL_WC_Order
 * @category Shipping
 * @author   Shadi Manna
 */

if ( ! class_exists( 'PR_DHL_WC_Order_Paket' ) ) :

	class PR_DHL_WC_Order_Paket extends PR_DHL_WC_Order {

		protected $carrier = 'DHL Paket';

		const DHL_PICKUP_PRODUCT = '08';

		/**
		 * Order label items.
		 *
		 * @var array
		 */
		protected array $dhl_label_items;

		public function init_hooks() {

			parent::init_hooks();

			// Add 'Label Created' orders page column header.
			add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_order_label_column_header' ), 30 );
			add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_order_label_column_header' ), 10 );

			// Add 'Label Created' orders page column content.
			add_action( 'manage_shop_order_posts_custom_column', array( $this, 'add_order_label_column_content' ), 10, 2 );
			add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'add_order_label_column_content' ), 10, 2 );

			add_action( 'pr_shipping_dhl_label_created', array( $this, 'change_order_status' ), 10, 1 );
			add_action( 'woocommerce_email_order_details', array( $this, 'add_tracking_info' ), 10, 4 );
			add_filter( 'woocommerce_email_attachments', array( $this, 'attach_return_label_to_email' ), 10, 3 );
			add_action( 'woocommerce_order_status_changed', array( $this, 'create_label_on_status_changed' ), 10, 4 );

			// Add assets order list assets.
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_order_list_assets' ) );

			// Add 'DHL Request Pickup' to Order actions.
			add_action( 'handle_bulk_actions-edit-shop_order', array( $this, 'process_bulk_actions_pickup_request' ), 10, 3 );
			add_action( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'process_bulk_actions_pickup_request' ), 10, 3 );

			add_action( 'manage_posts_extra_tablenav', array( $this, 'bulk_actions_fields_pickup_request' ) );
			add_action( 'woocommerce_order_list_table_extra_tablenav', array( $this, 'bulk_actions_fields_pickup_request' ) );

			add_action( 'admin_footer', array( $this, 'modal_content_fields_pickup_request' ) );

			// Add customs item description option
			add_filter( 'pr_shipping_dhl_label_args', array( $this, 'override_item_desc_pr_shipping_dhl_label_args' ), 20, 2 );
		}

		/**
		 * Delivery Day options for the order screen, keyed by the Y-m-d day and labelled in the shop's date format.
		 *
		 * @param array $preferred_days The days from the DHL day lookup, keyed by day.
		 *
		 * @return array
		 *
		 * @since 4.1.3
		 */
		protected function get_preferred_day_options( array $preferred_days ) {
			$options = array();

			foreach ( array_keys( $preferred_days ) as $day ) {
				$options[ $day ] = PR_DHL_Front_End_Paket::format_preferred_day( $day );
			}

			return $options;
		}

		public function additional_meta_box_fields( $order_id, $is_disabled, $dhl_label_items, $dhl_obj ) {

			$order             = wc_get_order( $order_id );
			$base_country_code = PR_DHL()->get_base_country();

			$this->add_package_fields( $order_id, $is_disabled, $dhl_label_items, $dhl_obj );

			// Preferred options for Germany only
			if ( ( $base_country_code == 'DE' ) && ( $this->is_shipping_domestic( $order_id ) ) ) {

				if ( $this->is_cod_payment_method( $order_id ) ) {
					echo '<div class="shipment-dhl-row-container shipment-dhl-row-cod">';
					echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-cod-amount"></span> ' . esc_html__( 'COD', 'dhl-for-woocommerce' ) . '</div>';
					woocommerce_wp_text_input(
						array(
							'id'                => 'pr_dhl_cod_value',
							'class'             => 'wc_input_decimal',
							'label'             => esc_html__( 'COD Amount:', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_cod_value'] ) ? $dhl_label_items['pr_dhl_cod_value'] : $order->get_total(),
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);
					echo '</div>'; // END -- COD Amount
				}

				if ( ! empty( $this->shipping_dhl_settings['dhl_participation_return'] ) ) {

					echo '<hr/>';

					echo '<div class="shipment-dhl-row-container shipment-dhl-row-return-addr">';
					echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-return-addr"></span> ' . esc_html__( 'Return Address', 'dhl-for-woocommerce' ) . '</div>';

					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_return_address_enabled',
							'label'             => esc_html__( 'Create return label: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_return_address_enabled'] ) ? $dhl_label_items['pr_dhl_return_address_enabled'] : $this->shipping_dhl_settings['dhl_default_return_address_enabled'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_name',
								'label'             => esc_html__( 'Name:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_name'] ) ? $dhl_label_items['pr_dhl_return_name'] : $this->shipping_dhl_settings['dhl_return_name'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_company',
								'label'             => esc_html__( 'Company:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_company'] ) ? $dhl_label_items['pr_dhl_return_company'] : $this->shipping_dhl_settings['dhl_return_company'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_address',
								'label'             => esc_html__( 'Street Address:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_address'] ) ? $dhl_label_items['pr_dhl_return_address'] : $this->shipping_dhl_settings['dhl_return_address'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_address_no',
								'label'             => esc_html__( 'Street Address Number:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_address_no'] ) ? $dhl_label_items['pr_dhl_return_address_no'] : $this->shipping_dhl_settings['dhl_return_address_no'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_address_city',
								'label'             => esc_html__( 'City:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_address_city'] ) ? $dhl_label_items['pr_dhl_return_address_city'] : $this->shipping_dhl_settings['dhl_return_address_city'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_address_state',
								'label'             => esc_html__( 'State:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_address_state'] ) ? $dhl_label_items['pr_dhl_return_address_state'] : $this->shipping_dhl_settings['dhl_return_address_state'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_address_zip',
								'label'             => esc_html__( 'Postcode:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['dhl_return_address_zip'] ) ? $dhl_label_items['dhl_return_address_zip'] : $this->shipping_dhl_settings['dhl_return_address_zip'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_phone',
								'label'             => esc_html__( 'Phone:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_phone'] ) ? $dhl_label_items['pr_dhl_return_phone'] : $this->shipping_dhl_settings['dhl_return_phone'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_text_input(
							array(
								'id'                => 'pr_dhl_return_email',
								'label'             => esc_html__( 'Email:', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => isset( $dhl_label_items['pr_dhl_return_email'] ) ? $dhl_label_items['pr_dhl_return_email'] : $this->shipping_dhl_settings['dhl_return_email'],
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

					echo '</div>'; // END -- Return Address

					echo '<hr/>';
				}

				try {
					$shipping_address = $order->get_address( 'shipping' );

					$preferred_day_time = PR_DHL()->get_dhl_preferred_day_time( $shipping_address['postcode'] );

					if ( $preferred_day_time ) {
						$preferred_days = $this->get_preferred_day_options( $preferred_day_time['preferred_day'] );
					}
				} catch ( Exception $e ) {
					// catch exception
				}

				$preferred_days[0] = esc_html__( 'none', 'dhl-for-woocommerce' );

				// Keep a saved Sunday or public holiday (offered before 4.1.3), so saving the order does not silently replace it.
				$saved_day = isset( $dhl_label_items['pr_dhl_preferred_day'] ) ? $dhl_label_items['pr_dhl_preferred_day'] : '';
				if ( ! empty( $saved_day ) && ! isset( $preferred_days[ $saved_day ] ) && ! PR_DHL_API_Paket::is_bookable_preferred_day( $saved_day ) ) {
					/* translators: %s: delivery day saved on the order (Y-m-d). */
					$preferred_days[ $saved_day ] = sprintf( esc_html__( '%s (not available)', 'dhl-for-woocommerce' ), $saved_day );
				}

				echo '<div class="shipment-dhl-row-container shipment-dhl-row-delivery-options">';
				echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-delivery-options"></span> ' . esc_html__( 'Delivery Options', 'dhl-for-woocommerce' ) . '</div>';

				woocommerce_wp_select(
					array(
						'id'                => 'pr_dhl_preferred_day',
						'label'             => esc_html__( 'Delivery Day:', 'dhl-for-woocommerce' ),
						'description'       => '',
						'value'             => isset( $dhl_label_items['pr_dhl_preferred_day'] ) ? $dhl_label_items['pr_dhl_preferred_day'] : '',
						'options'           => $preferred_days,
						'custom_attributes' => array( $is_disabled => $is_disabled ),
					)
				);

				if ( isset( $dhl_label_items['pr_dhl_preferred_location'] ) ) {

					woocommerce_wp_text_input(
						array(
							'id'                => 'pr_dhl_preferred_location',
							'label'             => esc_html__( 'Preferred Location (80 characters max): ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => $dhl_label_items['pr_dhl_preferred_location'],
							'custom_attributes' => array(
								$is_disabled => $is_disabled,
								'maxlength'  => '80',
							),
						)
					);
				}

				if ( isset( $dhl_label_items['pr_dhl_preferred_neighbour_name'] ) && isset( $dhl_label_items['pr_dhl_preferred_neighbour_address'] ) ) {

					$neighbor_info = $dhl_label_items['pr_dhl_preferred_neighbour_name'] . ', ' . $dhl_label_items['pr_dhl_preferred_neighbour_address'];
					woocommerce_wp_text_input(
						array(
							'id'                => 'pr_dhl_preferred_neighbor',
							'label'             => esc_html__( 'Preferred Neighbor (80 characters max): ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => $neighbor_info,
							'custom_attributes' => array(
								$is_disabled => $is_disabled,
								'maxlength'  => '80',
							),
						)
					);
				}

				echo '</div>'; // END -- Delivery Options

				echo '<div class="shipment-dhl-row-container shipment-dhl-row-additional-services">';
					echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-additional-services"></span> ' . esc_html__( 'Additional Services', 'dhl-for-woocommerce' ) . '</div>';

					// Visual age, need 16 or 18, drop down
					$visual_age = $dhl_obj->get_dhl_visual_age();
					woocommerce_wp_select(
						array(
							'id'                => 'pr_dhl_age_visual',
							'label'             => esc_html__( 'Visual Age Check:', 'dhl-for-woocommerce' ),
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_age_visual'] ) ? $dhl_label_items['pr_dhl_age_visual'] : $this->shipping_dhl_settings['dhl_default_age_visual'],
							'options'           => $visual_age,
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);
				/*
					woocommerce_wp_checkbox( array(
					'id'                => 'pr_dhl_personally',
					'label'             => esc_html__( 'Personally: ', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => isset( $dhl_label_items['pr_dhl_personally'] ) ? $dhl_label_items['pr_dhl_personally'] : '',
					'custom_attributes' => array( $is_disabled => $is_disabled )
					) );
				*/
					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_no_neighbor',
							'label'             => esc_html__( 'No Neighbour Delivery: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_no_neighbor'] ) ? $dhl_label_items['pr_dhl_no_neighbor'] : $this->shipping_dhl_settings['dhl_default_no_neighbor'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_named_person',
							'label'             => esc_html__( 'Named Person Only: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_named_person'] ) ? $dhl_label_items['pr_dhl_named_person'] : $this->shipping_dhl_settings['dhl_default_named_person'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_signature_service',
							'label'             => esc_html__( 'Signed for by recipient: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => $dhl_label_items['pr_dhl_signature_service'] ?? $this->shipping_dhl_settings['dhl_default_signature_service'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					if ( API_Utils::recipient_services_available() ) {
						woocommerce_wp_checkbox(
							array(
								'id'                => 'pr_dhl_one_time_code',
								'label'             => esc_html__( 'One-Time Code: ', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => esc_html__( 'Requires the recipient\'s email address.', 'dhl-for-woocommerce' ),
								'value'             => $dhl_label_items['pr_dhl_one_time_code'] ?? ( $this->shipping_dhl_settings['dhl_default_one_time_code'] ?? 'no' ),
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_checkbox(
							array(
								'id'                => 'pr_dhl_second_delivery_attempt',
								'label'             => esc_html__( 'Second Delivery Attempt: ', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => $dhl_label_items['pr_dhl_second_delivery_attempt'] ?? ( $this->shipping_dhl_settings['dhl_default_second_delivery_attempt'] ?? 'no' ),
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_checkbox(
							array(
								'id'                => 'pr_dhl_no_packstation',
								'label'             => esc_html__( 'No Parcel Locker: ', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => $dhl_label_items['pr_dhl_no_packstation'] ?? ( $this->shipping_dhl_settings['dhl_default_no_packstation'] ?? 'no' ),
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);

						woocommerce_wp_checkbox(
							array(
								'id'                => 'pr_dhl_immediate_return',
								'label'             => esc_html__( 'Immediate Return: ', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => '',
								'value'             => $dhl_label_items['pr_dhl_immediate_return'] ?? ( $this->shipping_dhl_settings['dhl_default_immediate_return'] ?? 'no' ),
								'custom_attributes' => array( $is_disabled => $is_disabled ),
							)
						);
					}

					$this->crossborder_and_domestic_fields( $dhl_label_items, $is_disabled );

					echo '<hr/>';
					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_identcheck',
							'label'             => esc_html__( 'Ident-Check: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_identcheck'] ) ? $dhl_label_items['pr_dhl_identcheck'] : $this->shipping_dhl_settings['dhl_default_identcheck'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);
				/*
					woocommerce_wp_text_input( array(
					'id'                => 'pr_dhl_identcheck_fname',
					'label'             => esc_html__( 'Identity Check - First Name: ', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => isset( $dhl_label_items['pr_dhl_identcheck_fname'] ) ? $dhl_label_items['pr_dhl_identcheck_fname'] : '',
					'custom_attributes' => array( $is_disabled => $is_disabled )
					) );

					woocommerce_wp_text_input( array(
					'id'                => 'pr_dhl_identcheck_lname',
					'label'             => esc_html__( 'Identity Check - Last Name: ', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => isset( $dhl_label_items['pr_dhl_identcheck_lname'] ) ? $dhl_label_items['pr_dhl_identcheck_lname'] : '',
					'custom_attributes' => array( $is_disabled => $is_disabled )
					) );
				*/
					woocommerce_wp_text_input(
						array(
							'id'                => 'pr_dhl_identcheck_dob',
							'label'             => esc_html__( 'Ident-Check - Date of Birth: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_identcheck_dob'] ) ? $dhl_label_items['pr_dhl_identcheck_dob'] : '',
							'custom_attributes' => array( $is_disabled => $is_disabled ),
							'class'             => 'short date-picker',
						)
					);

					// $visual_age = $dhl_obj->get_dhl_visual_age();
					woocommerce_wp_select(
						array(
							'id'                => 'pr_dhl_identcheck_age',
							'label'             => esc_html__( 'Ident-Check - Minimum Age: ', 'dhl-for-woocommerce' ),
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_identcheck_age'] ) ? $dhl_label_items['pr_dhl_identcheck_age'] : $this->shipping_dhl_settings['dhl_default_identcheck_age'],
							'options'           => $visual_age,
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					echo '<hr/>';

					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_is_codeable',
							'label'             => esc_html__( 'Print Only If Codeable: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_is_codeable'] ) ? $dhl_label_items['pr_dhl_is_codeable'] : $this->shipping_dhl_settings['dhl_default_is_codeable'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					echo '<hr/>';

					woocommerce_wp_checkbox(
						array(
							'id'                => 'pr_dhl_routing',
							'label'             => esc_html__( 'Parcel Outlet Routing: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_routing'] ) ? $dhl_label_items['pr_dhl_routing'] : $this->shipping_dhl_settings['dhl_default_routing'],
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					woocommerce_wp_text_input(
						array(
							'id'                => 'pr_dhl_routing_email',
							'label'             => esc_html__( 'Parcel Outlet Routing - Email: ', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_routing_email'] ) ? $dhl_label_items['pr_dhl_routing_email'] : $this->get_default_dhl_rounting_email( $order_id ),
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

                    woocommerce_wp_checkbox(
                        array(
                            'id'                => 'pr_dhl_go_green_plus',
                            'label'             => esc_html__( 'GoGreen Plus:', 'dhl-for-woocommerce' ),
                            'placeholder'       => '',
                            'description'       => '',
                            'value'             => isset( $dhl_label_items['pr_dhl_go_green_plus'] ) ? $dhl_label_items['pr_dhl_go_green_plus'] : $this->shipping_dhl_settings['dhl_default_go_green_plus'],
                            'custom_attributes' => array( $is_disabled => $is_disabled ),
                        )
                    );
				echo '</div>'; // END -- Additional Services

			} else { // Non-domestic shipment

				// Outside EU.
				if ( $this->is_crossborder_shipment( $order_id ) ) {

					echo '<div class="shipment-dhl-row-container shipment-dhl-row-non-domestic">';
					echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-crossborder-domestic"></span> ' . esc_html__( 'Crossborder', 'dhl-for-woocommerce' ) . '</div>';

					// PDDP
					if ( $this->is_PDDP_required( $order ) ) {
						$PDDP_value = $dhl_label_items['pr_dhl_PDDP'] ?? '';
						// Explain why PDDP is greyed out while Paperless Customs is checked.
						$pddp_tip = $this->is_paperless_customs_required( $order ) ? esc_html__( 'Cannot be combined with Paperless Customs. Uncheck Paperless Customs to use PDDP.', 'dhl-for-woocommerce' ) : '';
						woocommerce_wp_checkbox(
							array(
								'id'                => 'pr_dhl_PDDP',
								'label'             => esc_html__( 'Postal Delivered Duty Paid::', 'dhl-for-woocommerce' ),
								'placeholder'       => '',
								'description'       => $pddp_tip,
								'desc_tip'          => '' !== $pddp_tip,
								'value'             => esc_attr( $PDDP_value ),
								'custom_attributes' => array(
									$is_disabled  => $is_disabled,
									'data-locked' => $is_disabled ? 'yes' : 'no',
								),
							)
						);
					}

					// Paperless Customs (DHL Paket International to Switzerland).
					// Rendered for any eligible-country order; JS shows it only when the product is V53WPAK.
					if ( $this->is_paperless_customs_required( $order ) ) {
						$paperless_default = empty( $this->shipping_dhl_settings['dhl_default_paperless_customs'] ) ? 'yes' : $this->shipping_dhl_settings['dhl_default_paperless_customs'];
						$paperless_value   = $dhl_label_items['pr_dhl_paperless_customs'] ?? ( 'yes' === $paperless_default ? 'yes' : '' );
						$paperless_product = $dhl_label_items['pr_dhl_product'] ?? $this->get_default_dhl_product( $order_id );
						$paperless_hidden  = 'V53WPAK' !== $paperless_product ? ' style="display:none;"' : '';
						echo '<div id="pr_dhl_paperless_customs_field"' . $paperless_hidden . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						woocommerce_wp_checkbox(
							array(
								'id'                => 'pr_dhl_paperless_customs',
								'label'             => esc_html__( 'Paperless Customs:', 'dhl-for-woocommerce' ),
								'description'       => esc_html__( 'Upload the commercial invoice digitally instead of attaching it to the parcel. Cannot be combined with Postal Delivered Duty Paid (PDDP).', 'dhl-for-woocommerce' ),
								'desc_tip'          => true,
								'value'             => $paperless_value,
								'custom_attributes' => array(
									$is_disabled  => $is_disabled,
									'data-locked' => $is_disabled ? 'yes' : 'no',
								),
							)
						);
						echo '<input type="hidden" name="pr_dhl_paperless_customs_rendered" value="1"' . ( $is_disabled ? ' disabled="disabled"' : '' ) . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						echo '</div>';
					}

					// Duties drop down.
					$duties_opt = $dhl_obj->get_dhl_duties();
					woocommerce_wp_select(
						array(
							'id'                => 'pr_dhl_duties',
							'label'             => esc_html__( 'Duties:', 'dhl-for-woocommerce' ),
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_duties'] ) ? $dhl_label_items['pr_dhl_duties'] : '',
							'options'           => $duties_opt,
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					woocommerce_wp_text_input(
						array(
							'id'                => 'pr_dhl_invoice_num',
							'class'             => '',
							'label'             => esc_html__( 'Invoice Number:', 'dhl-for-woocommerce' ),
							'placeholder'       => '',
							'description'       => '',
							'value'             => isset( $dhl_label_items['pr_dhl_invoice_num'] ) ? $dhl_label_items['pr_dhl_invoice_num'] : $order_id,
							'custom_attributes' => array( $is_disabled => $is_disabled ),
						)
					);

					// MRN, Required for DHL Paket International to Switzerland and DHL Europaket to all customs destinations.
					woocommerce_wp_text_input( array(
						'id'                => 'pr_dhl_mrn',
						'label'             => esc_html__( 'Movement Reference Number (MRN):', 'dhl-for-woocommerce' ),
						'placeholder'       => '25DE1234567890ABCDE',
						'description'       => '',
						'value'             => isset( $dhl_label_items['pr_dhl_mrn'] ) ? $dhl_label_items['pr_dhl_mrn'] : '',
						'custom_attributes' => array(
							'maxlength'  => 18,
							'pattern'    => '[0-9A-Z]{18}',
							$is_disabled => $is_disabled,
						),
					) );

					echo '</div>'; // END -- Non Domestic
				}

				echo '<div class="shipment-dhl-row-container shipment-dhl-row-additional-services">';
				echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-additional-services"></span> ' . esc_html__( 'Additional Services', 'dhl-for-woocommerce' ) . '</div>';

				$this->crossborder_and_domestic_fields( $dhl_label_items, $is_disabled );

				// Only for crossborder orders
				woocommerce_wp_select(
					array(
						'id'                => 'pr_dhl_endorsement',
						'label'             => esc_html__( 'Endorsement:', 'dhl-for-woocommerce' ),
						'description'       => '',
						'value'             => $dhl_label_items['pr_dhl_endorsement'] ?? $this->shipping_dhl_settings['dhl_default_endorsement'],
						'options'           => array(
							'IMMEDIATE'   => esc_html__( 'Sending back to sender', 'dhl-for-woocommerce' ),
							'ABANDONMENT' => esc_html__( 'Abandonment of parcel', 'dhl-for-woocommerce' ),
						),
						'custom_attributes' => array( $is_disabled => $is_disabled ),
					)
				);

				echo '</div>'; // END -- Additional fields
			}
		}

		/**
		 * Outputs the order meta box fields shared by domestic and cross-border shipments.
		 *
		 * @param array  $dhl_label_items The order's saved DHL label items.
		 * @param string $is_disabled     'disabled' once the label exists, otherwise empty.
		 *
		 * @return void
		 */
		public function crossborder_and_domestic_fields( $dhl_label_items, $is_disabled ) {

			woocommerce_wp_hidden_input(
				array(
					'id'          => 'pr_dhl_cdp_delivery',
					'label'       => esc_html__( 'Closest drop-point delivery: ', 'dhl-for-woocommerce' ),
					'placeholder' => '',
					'description' => '',
					'value'       => $this->is_cdp_delivery( $dhl_label_items ) ? 'yes' : 'no',
				)
			);

			woocommerce_wp_checkbox(
				array(
					'id'                => 'pr_dhl_additional_insurance',
					'label'             => esc_html__( 'Additional Insurance:', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => isset( $dhl_label_items['pr_dhl_additional_insurance'] ) ? $dhl_label_items['pr_dhl_additional_insurance'] : $this->shipping_dhl_settings['dhl_default_additional_insurance'],
					'custom_attributes' => array( $is_disabled => $is_disabled ),
				)
			);

			woocommerce_wp_checkbox(
				array(
					'id'                => 'pr_dhl_premium',
					'label'             => esc_html__( 'Premium: ', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => isset( $dhl_label_items['pr_dhl_premium'] ) ? $dhl_label_items['pr_dhl_premium'] : $this->shipping_dhl_settings['dhl_default_premium'],
					'custom_attributes' => array( $is_disabled => $is_disabled ),
				)
			);

			if ( ! $this->is_cdp_delivery( $dhl_label_items ) ) {

				$bulky_is_disabled = $is_disabled;
				woocommerce_wp_checkbox(
					array(
						'id'                => 'pr_dhl_bulky_goods',
						'label'             => esc_html__( 'Bulky Goods: ', 'dhl-for-woocommerce' ),
						'placeholder'       => '',
						'description'       => '',
						'value'             => isset( $dhl_label_items['pr_dhl_bulky_goods'] ) ? $dhl_label_items['pr_dhl_bulky_goods'] : $this->shipping_dhl_settings['dhl_default_bulky_goods'],
						'custom_attributes' => array( $bulky_is_disabled => $bulky_is_disabled ),
					)
				);

			} else {

				woocommerce_wp_checkbox(
					array(
						'id'                => 'pr_dhl_cdp_delivery_display',
						'label'             => esc_html__( 'Closest drop-point delivery: ', 'dhl-for-woocommerce' ),
						'placeholder'       => '',
						'description'       => '',
						'value'             => 'yes',
						'custom_attributes' => array( 'disabled' => 'disabled' ),
					)
				);

			}
		}

		protected function add_package_fields( $order_id, $is_disabled, $dhl_label_items, $dhl_obj ) {

			echo '<hr style="clear:both;">';

			$weight_uom = get_option( 'woocommerce_weight_unit' );
			$dim_uom    = get_option( 'woocommerce_dimension_unit' );

			$total_packages = isset( $dhl_label_items['pr_dhl_total_packages'] ) ? $dhl_label_items['pr_dhl_total_packages'] : '1';

			$packages_enabled = isset( $dhl_label_items['pr_dhl_multi_packages_enabled'] ) ? $dhl_label_items['pr_dhl_multi_packages_enabled'] : '';

			$numbers = array();
			for ( $i = 1; $i <= 50; $i++ ) {
				$numbers[ $i ] = $i;
			}

			echo '<div class="shipment-dhl-row-container shipment-dhl-row-packages">';
			echo '<div class="shipment-dhl-icon-container"><span class="shipment-dhl-icon shipment-dhl-icon-packages"></span> ' . esc_html__( 'Multiple Packages', 'dhl-for-woocommerce' ) . '</div>';

			woocommerce_wp_checkbox(
				array(
					'id'                => 'pr_dhl_multi_packages_enabled',
					'label'             => esc_html__( 'Send multiple packages: ', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => $packages_enabled,
					'custom_attributes' => array( $is_disabled => $is_disabled ),
				)
			);

			woocommerce_wp_select(
				array(
					'id'                => 'pr_dhl_total_packages',
					'name'              => 'pr_dhl_total_packages',
					'label'             => esc_html__( 'Total Packages:', 'dhl-for-woocommerce' ),
					'value'             => $total_packages,
					'options'           => $numbers,
					'custom_attributes' => array(
						$is_disabled   => $is_disabled,
						'data-current' => $total_packages,
						'autocomplete' => 'off',
					),
					'wrapper_class'     => 'dhl-total-packages',
				)
			);

			echo '<div class="total_packages_container" style="margin-bottom:15px;">
					<div class="package_header">
						<div class="package_header_field first">Package</div>
						<div class="package_header_field">Weight</div>
						<div class="package_header_field">Length</div>
						<div class="package_header_field">Width</div>
						<div class="package_header_field">Height</div>
					</div>';

			if ( empty( $packages_enabled ) ) {
				echo '	<div class="package_item">
							<div class="package_item_field package_number first"><input type="text" name="pr_dhl_packages_number[]" data-sequence="1" value="1" maxlength="70" /></div>
							<div class="package_item_field clearable"><input class="wc_input_decimal" type="text" name="pr_dhl_packages_weight[]" placeholder="' . esc_attr( $weight_uom ) . '" /></div>
							<div class="package_item_field clearable"><input class="wc_input_decimal" type="text" name="pr_dhl_packages_length[]" placeholder="' . esc_attr( $dim_uom ) . '" /></div>
							<div class="package_item_field clearable"><input class="wc_input_decimal" type="text" name="pr_dhl_packages_width[]" placeholder="' . esc_attr( $dim_uom ) . '" /></div>
							<div class="package_item_field clearable"><input class="wc_input_decimal" type="text" name="pr_dhl_packages_height[]" placeholder="' . esc_attr( $dim_uom ) . '" /></div>
						</div>';
			} else {
				for ( $i = 0, $seq = 1; $i < intval( $total_packages ); $i++, $seq++ ) {
					$number = ! empty( $dhl_label_items['pr_dhl_packages_number'][ $i ] ) ? $dhl_label_items['pr_dhl_packages_number'][ $i ] : $seq;
					$weight = ! empty( $dhl_label_items['pr_dhl_packages_weight'][ $i ] ) ? $dhl_label_items['pr_dhl_packages_weight'][ $i ] : '';
					$length = ! empty( $dhl_label_items['pr_dhl_packages_length'][ $i ] ) ? $dhl_label_items['pr_dhl_packages_length'][ $i ] : '';
					$width  = ! empty( $dhl_label_items['pr_dhl_packages_width'][ $i ] ) ? $dhl_label_items['pr_dhl_packages_width'][ $i ] : '';
					$height = ! empty( $dhl_label_items['pr_dhl_packages_height'][ $i ] ) ? $dhl_label_items['pr_dhl_packages_height'][ $i ] : '';

					echo '	<div class="package_item">
							<div class="package_item_field package_number first"><input type="text" name="pr_dhl_packages_number[]" data-sequence="' . esc_attr( $seq ) . '" value="' . esc_attr( $number ) . '" maxlength="70" autocomplete="off" disabled /></div>
							<div class="package_item_field clearable"><input type="text" class="wc_input_decimal" name="pr_dhl_packages_weight[]" value="' . esc_attr( $weight ) . '" placeholder="' . esc_attr( $weight_uom ) . '" autocomplete="off" ' . esc_attr( $is_disabled ) . '/></div>
							<div class="package_item_field clearable"><input type="text" class="wc_input_decimal" name="pr_dhl_packages_length[]" value="' . esc_attr( $length ) . '" placeholder="' . esc_attr( $dim_uom ) . '" autocomplete="off" ' . esc_attr( $is_disabled ) . '/></div>
							<div class="package_item_field clearable"><input type="text" class="wc_input_decimal" name="pr_dhl_packages_width[]" value="' . esc_attr( $width ) . '" placeholder="' . esc_attr( $dim_uom ) . '" autocomplete="off" ' . esc_attr( $is_disabled ) . '/></div>
							<div class="package_item_field clearable"><input type="text" class="wc_input_decimal" name="pr_dhl_packages_height[]" value="' . esc_attr( $height ) . '" placeholder="' . esc_attr( $dim_uom ) . '" autocomplete="off" ' . esc_attr( $is_disabled ) . '/></div>
						</div>';
				}
			}

			echo '</div>';
			echo '</div>'; // END -- Multiple Packages
			// echo '<hr style="clear:both;">';
		}

		/**
		 * Save the label meta box, keeping an unticked Paperless Customs box as an explicit opt-out.
		 *
		 * A native form submit ("Update") omits unticked checkboxes, so without this the
		 * default ('yes') would come back on reload and be used by bulk label creation.
		 *
		 * @since [*next-version*]
		 *
		 * @param int          $post_id The order ID.
		 * @param WP_Post|null $post    The post object, if any.
		 * @return array|void The saved label items, or nothing when nothing was saved.
		 */
		public function save_meta_box( $post_id, $post = null ) {
			$args = parent::save_meta_box( $post_id, $post );

			// The parent only returns data after verifying the nonce.
			// phpcs:disable WordPress.Security.NonceVerification.Missing
			if ( is_array( $args ) && ! empty( $_POST['pr_dhl_paperless_customs_rendered'] ) && ! isset( $_POST['pr_dhl_paperless_customs'] ) ) {
				$args['pr_dhl_paperless_customs'] = 'no';
				$this->save_dhl_label_items( $post_id, array( 'pr_dhl_paperless_customs' => 'no' ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			return $args;
		}

		/**
		 * Delete the label tracking data together with the Paperless Customs batchId of that label.
		 *
		 * @since [*next-version*]
		 *
		 * @param int $order_id The order ID.
		 * @return void
		 */
		public function delete_dhl_label_tracking( $order_id ) {
			parent::delete_dhl_label_tracking( $order_id );

			if ( ! class_exists( 'PR_DHL_API_REST_Parcel_DE' ) ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( $order && '' !== (string) $order->get_meta( PR_DHL_API_REST_Parcel_DE::PAPERLESS_BATCH_META_KEY ) ) {
				$order->delete_meta_data( PR_DHL_API_REST_Parcel_DE::PAPERLESS_BATCH_META_KEY );
				$order->save();
			}
		}

		/**
		 * The delivery day to send to DHL. A Sunday or German public holiday (offered before 4.1.3,
		 * and refused by DHL on the label) or a value that is not a date is removed from the order
		 * with a single note, so it is never sent and the merchant can follow up on a paid delivery
		 * day fee.
		 *
		 * @since 4.1.3
		 *
		 * @param WC_Order $order         The order.
		 * @param string   $preferred_day The saved delivery day.
		 *
		 * @return string The day, or '' when it was removed.
		 */
		protected function get_bookable_preferred_day( $order, $preferred_day ) {
			if ( PR_DHL_API_Paket::is_bookable_preferred_day( $preferred_day ) ) {
				return $preferred_day;
			}

			$this->save_dhl_label_items( $order->get_id(), array( 'pr_dhl_preferred_day' => '' ) );

			$order->add_order_note(
				sprintf(
					/* translators: %s: delivery day saved on the order (Y-m-d). */
					esc_html__( 'The DHL delivery day %s was removed from this order because DHL does not deliver on that day. DHL labels for this order are created without a delivery day; the customer may have paid the delivery day fee.', 'dhl-for-woocommerce' ),
					esc_html( (string) $preferred_day )
				)
			);

			return '';
		}

		/**
		 * IDs of the order meta box fields that are saved with the order and copied into the label request.
		 *
		 * @return array
		 */
		public function get_additional_meta_ids() {
			return array(
				'pr_dhl_signature_service',
				'pr_dhl_endorsement',
				'pr_dhl_PDDP',
				'pr_dhl_paperless_customs',
				'pr_dhl_cdp_delivery',
				'pr_dhl_cod_value',
				'pr_dhl_preferred_day',
				'pr_dhl_preferred_location',
				'pr_dhl_preferred_neighbor',
				'pr_dhl_duties',
				'pr_dhl_age_visual',
				'pr_dhl_additional_insurance',
				'pr_dhl_personally',
				'pr_dhl_no_neighbor',
				'pr_dhl_named_person',
				'pr_dhl_one_time_code',
				'pr_dhl_second_delivery_attempt',
				'pr_dhl_no_packstation',
				'pr_dhl_immediate_return',
				'pr_dhl_premium',
				'pr_dhl_bulky_goods',
				'pr_dhl_is_codeable',
				'pr_dhl_identcheck',
				'pr_dhl_identcheck_dob',
				'pr_dhl_identcheck_age',
				'pr_dhl_return_address_enabled',
				'pr_dhl_return_name',
				'pr_dhl_return_company',
				'pr_dhl_return_address',
				'pr_dhl_return_address_no',
				'pr_dhl_return_address_city',
				'pr_dhl_return_address_state',
				'pr_dhl_return_address_zip',
				'pr_dhl_return_phone',
				'pr_dhl_return_email',
				'pr_dhl_routing',
				'pr_dhl_routing_email',
				'pr_dhl_total_packages',
				'pr_dhl_multi_packages_enabled',
				'pr_dhl_packages_number',
				'pr_dhl_packages_weight',
				'pr_dhl_packages_length',
				'pr_dhl_packages_width',
				'pr_dhl_packages_height',
				'pr_dhl_invoice_num',
				'pr_dhl_description',
				'pr_dhl_mrn',
				'pr_dhl_go_green_plus',
			);
		}

		protected function get_tracking_url() {
			if ( $this->shipping_dhl_settings['dhl_tracking_url_language'] == 'en' ) {
				return PR_DHL_PAKET_TRACKING_URL_EN;
			}
			return PR_DHL_PAKET_TRACKING_URL;
		}

		/**
		 * IDs of the service checkboxes in the DHL meta box that are saved as 'yes' or 'no'.
		 *
		 * @since [*next-version*]
		 *
		 * @return string[]
		 */
		protected function get_checkbox_meta_ids() {
			return array(
				'pr_dhl_return_address_enabled',
				'pr_dhl_no_neighbor',
				'pr_dhl_named_person',
				'pr_dhl_signature_service',
				'pr_dhl_one_time_code',
				'pr_dhl_second_delivery_attempt',
				'pr_dhl_no_packstation',
				'pr_dhl_immediate_return',
				'pr_dhl_identcheck',
				'pr_dhl_is_codeable',
				'pr_dhl_routing',
				'pr_dhl_go_green_plus',
				'pr_dhl_PDDP',
				'pr_dhl_additional_insurance',
				'pr_dhl_premium',
				'pr_dhl_bulky_goods',
			);
		}

		public function get_product_package_description( $product_id ) {
			// $this->shipping_dhl_settings = PR_DHL()->get_shipping_dhl_settings();
			$dhl_desc_default = $this->shipping_dhl_settings['dhl_desc_default'];
			if ( ! $dhl_desc_default ) {
				$dhl_desc_default = 'product_name';
			}

			$product = wc_get_product( $product_id );

			// If product does not exist, i.e. deleted go to next one
			if ( empty( $product ) ) {
				return '';
			}

			$parent_product_id = 0;
			$parent_product    = null;
			if ( $product->get_type() === 'variation' ) {
				$parent_product_id = $product->get_parent_id();
			}

			$desc_array = array();

			switch ( $dhl_desc_default ) {
				case 'product_cat':
					// If child product, get terms from parent
					if ( $parent_product_id ) {
						$product_terms = get_the_terms( $parent_product_id, 'product_cat' );
					} else {
						$product_terms = get_the_terms( $product_id, 'product_cat' );
					}
					if ( $product_terms ) {
						foreach ( $product_terms as $key => $product_term ) {
							array_push( $desc_array, $product_term->name );
						}
					}
					break;
				case 'product_tag':
					// If child product, get terms from parent
					if ( $parent_product_id ) {
						$product_terms = get_the_terms( $parent_product_id, 'product_tag' );
					} else {
						$product_terms = get_the_terms( $product_id, 'product_tag' );
					}
					if ( $product_terms ) {
						foreach ( $product_terms as $key => $product_term ) {
							array_push( $desc_array, $product_term->name );
						}
					}
					break;
				case 'product_name':
					if ( $product->is_type( 'variation' ) ) {
						$parent_product  = wc_get_product( $parent_product_id );
						$variation_title = wc_get_formatted_variation( $product, true, false );
						$product_name    = $parent_product->get_title() . ' : ' . $variation_title;
					} else {
						$product_name = $product->get_title();
					}
					array_push( $desc_array, $product_name );
					break;

			}

			// Make sure there are no duplicate taxonomies
			$desc_array = array_unique( $desc_array );
			$desc_text  = implode( ', ', $desc_array );
			$desc_text  = mb_substr( $desc_text, 0, 50, 'UTF-8' );

			return $desc_text;
		}

		/**
		 * Adds the DHL Paket settings and the order's services to the label request.
		 *
		 * @param int   $order_id        Order ID.
		 * @param array $dhl_label_items The order's saved DHL label items.
		 *
		 * @return array
		 */
		protected function get_label_args_settings( $order_id, $dhl_label_items ) {

			$order            = wc_get_order( $order_id );
			$billing_address  = $order->get_address();
			$shipping_address = $order->get_address( 'shipping' );

			$shipping_address_email = '';
			// If shipping email doesn't exist, try to get billing email
			if ( ! isset( $shipping_address['email'] ) && isset( $billing_address['email'] ) ) {
				$shipping_address_email = $billing_address['email'];
			} else {
				$shipping_address_email = $shipping_address['email'];
			}

			// Get services etc.
			$meta_box_ids = $this->get_additional_meta_ids();

			foreach ( $meta_box_ids as $value ) {
				$api_key = str_replace( 'pr_dhl_', '', $value );
				if ( isset( $dhl_label_items[ $value ] ) ) {
					$args['order_details'][ $api_key ] = $dhl_label_items[ $value ];
				}
			}

			$args['order_details']['email_notification'] = $this->can_send_customer_email( $dhl_label_items ) ? 'yes' : 'no';

			// A delivery day saved at checkout that has since passed is shown as "none" on the order screen, and DHL rejects it.
			if ( ! empty( $args['order_details']['preferred_day'] ) && $args['order_details']['preferred_day'] < current_time( 'Y-m-d' ) ) {
				$args['order_details']['preferred_day'] = '';
			}

			// Bulk and status-change labels never render the order screen, which is where the invoice number gets its default.
			if ( empty( $args['order_details']['invoice_num'] ) ) {
				$args['order_details']['invoice_num'] = (string) $order_id;
			}

			if ( ! empty( $args['order_details']['preferred_day'] ) ) {
				$args['order_details']['preferred_day'] = $this->get_bookable_preferred_day( $order, $args['order_details']['preferred_day'] );
			}

			// if ( $this->is_crossborder_shipment( $order_id ) ) {
			// $dhl_label_items['pr_dhl_description'] = $this->get_package_description( $order_id );
			// $args['order_details']['description'] = $dhl_label_items['pr_dhl_description'];
			// }

			// Get settings
			// $this->shipping_dhl_settings = PR_DHL()->get_shipping_dhl_settings();

			$setting_ids = array( 'dhl_api_user', 'dhl_api_pwd', 'dhl_sandbox', 'dhl_add_logo', 'dhl_desc_default', 'dhl_shipper_reference', 'dhl_account_num', 'dhl_shipper_name', 'dhl_shipper_company', 'dhl_shipper_address', 'dhl_shipper_address_no', 'dhl_shipper_address_city', 'dhl_shipper_address_state', 'dhl_shipper_address_zip', 'dhl_shipper_phone', 'dhl_shipper_email', 'dhl_shipper_reference', 'dhl_bank_holder', 'dhl_bank_name', 'dhl_bank_iban', 'dhl_bank_bic', 'dhl_bank_ref', 'dhl_bank_ref_2', 'dhl_participation_return', 'dhl_split_return_label', 'dhl_email_notification', 'dhl_phone_notification', 'dhl_paperless_signature', 'dhl_paperless_logo', 'dhl_paperless_eori', 'dhl_paperless_vat' );

			foreach ( $setting_ids as $value ) {
				$api_key = str_replace( 'dhl_', '', $value );
				if ( isset( $this->shipping_dhl_settings[ $value ] ) ) {
					$args['dhl_settings'][ $api_key ] = htmlspecialchars_decode( $this->shipping_dhl_settings[ $value ] );

					if ( stripos( $value, 'bank_ref' ) !== false ) {

						$args['dhl_settings'][ $api_key ] = str_replace( '{order_id}', $order_id, $args['dhl_settings'][ $api_key ] );

						$args['dhl_settings'][ $api_key ] = str_replace( '{email}', $shipping_address_email, $args['dhl_settings'][ $api_key ] );
					}
				}
			}

			$args['dhl_settings']['shipper_country'] = PR_DHL()->get_base_country();
			$args['dhl_settings']['return_country']  = PR_DHL()->get_base_country();
			$args['dhl_settings']['participation']   = $this->shipping_dhl_settings[ 'dhl_participation_' . $dhl_label_items['pr_dhl_product'] ];
			$args['dhl_settings']['label_format']    = $this->shipping_dhl_settings['dhl_label_format'];

			return $args;
		}

		protected function delete_label_args( $order_id ) {
			$args = $this->get_dhl_label_tracking( $order_id );

			$args['api_user'] = $this->shipping_dhl_settings['dhl_api_user'];
			$args['api_pwd']  = $this->shipping_dhl_settings['dhl_api_pwd'];
			$args['sandbox']  = $this->shipping_dhl_settings['dhl_sandbox'];

			return $args;
		}

		protected function get_pickup_request_args() {

			$setting_ids = array( 'dhl_api_user', 'dhl_api_pwd', 'dhl_sandbox', 'dhl_add_logo', 'dhl_shipper_reference', 'dhl_account_num', 'dhl_shipper_name', 'dhl_shipper_company', 'dhl_shipper_address', 'dhl_shipper_address_no', 'dhl_shipper_address_city', 'dhl_shipper_address_state', 'dhl_shipper_address_zip', 'dhl_shipper_phone', 'dhl_shipper_email', 'dhl_shipper_reference', 'dhl_email_notification', 'dhl_phone_notification' );

			foreach ( $setting_ids as $value ) {
				$api_key = str_replace( 'dhl_', '', $value );
				if ( isset( $this->shipping_dhl_settings[ $value ] ) ) {
					$args['dhl_settings'][ $api_key ] = htmlspecialchars_decode( $this->shipping_dhl_settings[ $value ] );
				}
			}

			$args['dhl_settings']['shipper_country'] = PR_DHL()->get_base_country();
			$args['dhl_settings']['participation']   = ! empty( $this->dhl_label_items ) ? $this->shipping_dhl_settings[ 'dhl_participation_' . $this->dhl_label_items['pr_dhl_product'] ] : '';

			return $args;
		}

		protected function save_default_dhl_label_items( $order_id ) {

			parent::save_default_dhl_label_items( $order_id );

			$base_country_code = PR_DHL()->get_base_country();
			// Services and COD only for Germany
			if ( $base_country_code == 'DE' ) {

				$this->dhl_label_items = $this->get_dhl_label_items( $order_id );

				if ( $this->is_shipping_domestic( $order_id ) ) {
					// Domestic

					$settings_default_ids = array(
						'pr_dhl_is_codeable',
						'pr_dhl_return_address_enabled',
						'pr_dhl_return_name',
						'pr_dhl_return_company',
						'pr_dhl_return_address',
						'pr_dhl_return_address_no',
						'pr_dhl_return_address_city',
						'pr_dhl_return_address_state',
						'pr_dhl_return_address_zip',
						'pr_dhl_return_phone',
						'pr_dhl_return_email',
						'pr_dhl_age_visual',
						'pr_dhl_additional_insurance',
						'pr_dhl_no_neighbor',
						'pr_dhl_named_person',
						'pr_dhl_one_time_code',
						'pr_dhl_second_delivery_attempt',
						'pr_dhl_no_packstation',
						'pr_dhl_immediate_return',
						'pr_dhl_premium',
						'pr_dhl_bulky_goods',
						'pr_dhl_identcheck',
						'pr_dhl_identcheck_age',
						'pr_dhl_identcheck_dob',
						'pr_dhl_routing',
						'pr_dhl_signature_service',
						'pr_dhl_go_green_plus',
					);

					$order = wc_get_order( $order_id );
					if ( $this->is_cod_payment_method( $order_id ) && empty( $this->dhl_label_items['pr_dhl_cod_value'] ) ) {
						$this->dhl_label_items['pr_dhl_cod_value'] = $order->get_total();
					}
				} else {
					// International

					$settings_default_ids = array(
						'pr_dhl_additional_insurance',
						'pr_dhl_premium',
						'pr_dhl_bulky_goods',
						'pr_dhl_endorsement',
						'pr_dhl_paperless_customs',
					);

				}

				foreach ( $settings_default_ids as $default_id ) {
					$id_name = str_replace( 'pr_dhl_', '', $default_id );

					if ( ! isset( $this->dhl_label_items[ $default_id ] ) ) {
						$this->dhl_label_items[ $default_id ] = isset( $this->shipping_dhl_settings[ 'dhl_default_' . $id_name ] ) ? $this->shipping_dhl_settings[ 'dhl_default_' . $id_name ] : '';
						// Check alternate setting id format if not found in dhl_default prefix id
						if ( ! isset( $this->shipping_dhl_settings[ 'dhl_default_' . $id_name ] ) ) {
							$this->dhl_label_items[ $default_id ] = isset( $this->shipping_dhl_settings[ 'dhl_' . $id_name ] ) ? $this->shipping_dhl_settings[ 'dhl_' . $id_name ] : '';
						}
					}
				}

				// Paperless Customs: an empty/missing setting means the field's declared default ('yes').
				if ( in_array( 'pr_dhl_paperless_customs', $settings_default_ids, true ) && empty( $this->dhl_label_items['pr_dhl_paperless_customs'] )
					&& empty( $this->shipping_dhl_settings['dhl_default_paperless_customs'] ) ) {
					$this->dhl_label_items['pr_dhl_paperless_customs'] = 'yes';
				}

				$this->save_dhl_label_items( $order_id, $this->dhl_label_items );
			}
		}

		public function override_item_desc_pr_shipping_dhl_label_args( $args, $order_id ) {
			if ( $args['items'] ) {
				foreach ( $args['items'] as &$item ) {
					$customs_desc             = $this->get_product_package_description( $item['product_id'] );
					$item['item_description'] = ( $customs_desc ) ? $customs_desc : $item['item_description'];
				}
			}
			return $args;
		}

		/**
		 * Whether the customer's email may be sent to DHL for the shipment notification ("Send Customer Email").
		 *
		 * "Do not send" always wins. Otherwise the order's saved answer decides: 'yes' (or '1', saved by orders
		 * placed before 4.1.3) or 'no'. An empty or missing answer falls back to the setting, and only
		 * "Confirmed via terms & conditions" sends then.
		 *
		 * @param array $dhl_label_items The order's saved DHL label items.
		 *
		 * @return bool
		 */
		protected function can_send_customer_email( $dhl_label_items ) {
			$setting = isset( $this->shipping_dhl_settings['dhl_email_notification'] ) ? $this->shipping_dhl_settings['dhl_email_notification'] : '';

			if ( 'no' === $setting ) {
				return false;
			}

			$order_value = isset( $dhl_label_items['pr_dhl_email_notification'] ) ? $dhl_label_items['pr_dhl_email_notification'] : '';

			if ( in_array( $order_value, array( '1', 'yes' ), true ) ) {
				return true;
			}

			if ( 'no' === $order_value ) {
				return false;
			}

			return 'sendviatc' === $setting;
		}

		protected function get_default_dhl_rounting_email( $order_id ) {
			$order           = wc_get_order( $order_id );
			$billing_address = $order->get_address();
			return $billing_address['email'];
		}

		public function get_bulk_actions() {

			$shop_manager_actions = array();

			$shop_manager_actions = array(
				'pr_dhl_create_labels'  => esc_html__( 'DHL Create Labels', 'dhl-for-woocommerce' ),
				'pr_dhl_delete_labels'  => esc_html__( 'DHL Delete Labels', 'dhl-for-woocommerce' ),
				'pr_dhl_request_pickup' => esc_html__( 'DHL Request Pickup', 'dhl-for-woocommerce' ),
			);

			return $shop_manager_actions;
		}

		public function validate_bulk_actions( $action, $order_ids ) {

			$orders_count = count( $order_ids );

			if ( 'pr_dhl_create_labels' === $action || 'pr_dhl_request_pickup' === $action ) {

				if ( $orders_count < 1 ) {

					return esc_html__( 'No orders selected for the DHL bulk action, please select orders before performing the DHL action.', 'dhl-for-woocommerce' );

				}
			}

			return '';
		}

		protected function is_cod_payment_method( $order_id ) {
			$base_country_code = PR_DHL()->get_base_country();

			if ( ( $base_country_code == 'DE' ) && ( $this->is_shipping_domestic( $order_id ) ) ) {
				$order                   = wc_get_order( $order_id );
				$payment_method          = $order->get_payment_method();
				$dhl_cod_payment_methods = $this->shipping_dhl_settings['dhl_cod_payment_methods'];
				if ( is_array( $dhl_cod_payment_methods ) ) {
					if ( in_array( $payment_method, $dhl_cod_payment_methods ) ) {
						return true;
					}
				} else {
					return parent::is_cod_payment_method( $order_id );
				}
			} else {
				return false;
			}
		}

		public function change_order_status( $order_id ) {

			if ( isset( $this->shipping_dhl_settings['dhl_change_order_status_completed'] ) && ( $this->shipping_dhl_settings['dhl_change_order_status_completed'] == 'yes' ) ) {
				$order = wc_get_order( $order_id );
				$order->update_status( 'completed' );
			}
		}

		public function add_tracking_info( $order, $sent_to_admin, $plain_text, $email ) {

			if ( $email->id != 'customer_completed_order' ) {
				return;
			}

			if ( isset( $this->shipping_dhl_settings['dhl_add_tracking_info_completed'] ) && ( $this->shipping_dhl_settings['dhl_add_tracking_info_completed'] == 'yes' ) ) {
				$order_id      = $order->get_id();
				$tracking_note = $this->get_tracking_note( $order_id );

				if ( ! empty( $tracking_note ) ) {
					echo '<p>' . $tracking_note . '</p>';
				}
			}
		}

		/**
		 * Attaches the separate return label PDF to the configured customer email.
		 *
		 * @param array  $attachments The current email attachments.
		 * @param string $email_id    The WooCommerce email ID being sent.
		 * @param mixed  $order       The object the email is about (a WC_Order for order emails).
		 *
		 * @return array The attachments, with the return label added when applicable.
		 */
		public function attach_return_label_to_email( $attachments, $email_id, $order ) {

			if ( empty( $this->shipping_dhl_settings['dhl_email_return_label'] ) || 'yes' !== $this->shipping_dhl_settings['dhl_email_return_label'] ) {
				return $attachments;
			}

			$target_email = ! empty( $this->shipping_dhl_settings['dhl_email_return_label_email'] )
				? $this->shipping_dhl_settings['dhl_email_return_label_email']
				: 'customer_note';

			// Always deliver on the customer-note email that announces the return label
			// (it is sent the moment the label is created, so the customer always gets it),
			// plus the merchant-selected email when a different one is configured.
			$target_emails = array_unique( array( 'customer_note', $target_email ) );

			if ( ! in_array( $email_id, $target_emails, true ) ) {
				return $attachments;
			}

			if ( ! ( $order instanceof WC_Order ) ) {
				return $attachments;
			}

			$label_tracking_info = $this->get_dhl_label_tracking( $order->get_id() );

			// No DHL label on this order, so there is nothing to attach and nothing to report.
			if ( empty( $label_tracking_info ) ) {
				return $attachments;
			}

			$return_label_path = ! empty( $label_tracking_info['return_label_path'] )
				? PR_DHL()->resolve_label_file_path( $label_tracking_info['return_label_path'] )
				: '';

			if ( '' !== $return_label_path && file_exists( $return_label_path ) ) {
				$attachments[] = $return_label_path;
			} else {
				// The order has a DHL label and emailing the return label is enabled, but no separate
				// return label file is available to attach: either "Separate Return Label" was off when
				// the label was created, or the email fired before the label existed. Leave the email
				// unchanged and record why, so this is distinguishable from a wrong email selection.
				PR_DHL()->log_msg(
					sprintf(
						'Return label not attached to the "%1$s" email for order #%2$d: %3$s.',
						$email_id,
						$order->get_id(),
						empty( $label_tracking_info['return_label_path'] )
							? 'no separate return label was saved for this order'
							: 'the return label file is missing'
					)
				);
			}

			return $attachments;
		}

		/**
		 * Create the DHL label when the order reaches the status set in "Create label on order status",
		 * and add a private order note with the reason when it cannot be created.
		 *
		 * @param int      $order_id    The order ID.
		 * @param string   $status_from The previous order status.
		 * @param string   $status_to   The new order status.
		 * @param WC_Order $order       The order.
		 */
		public function create_label_on_status_changed( $order_id, $status_from, $status_to, $order ) {

			$status_setting = str_replace( 'wc-', '', $this->shipping_dhl_settings['dhl_create_label_on_status'] );
			if ( $status_setting !== $status_to ) {
				return;
			}

			$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );

			try {
				$messages = $this->process_bulk_actions( 'pr_dhl_create_labels', array( $order_id ) );

				if ( ! empty( $this->get_dhl_label_tracking( $order_id ) ) || ! $order ) {
					return;
				}

				$reason = $this->get_auto_label_failure_reason( $order, (array) $messages );
			} catch ( Exception $e ) {
				if ( ! $order ) {
					return;
				}

				$reason = $this->get_plain_text_reason( $e->getMessage() );
			}

			if ( '' === $reason ) {
				$reason = __( 'DHL did not return a reason. Create the label from the order to see the error.', 'dhl-for-woocommerce' );
			}

			$order->add_order_note(
				/* translators: %s is the reason DHL gave for not creating the label */
				sprintf( __( 'DHL label could not be created automatically: %s', 'dhl-for-woocommerce' ), $reason )
			);

			PR_DHL()->log_msg( sprintf( 'Automatic DHL label for order #%1$d could not be created: %2$s', $order_id, $reason ) );
		}

		/**
		 * Find the order's own errors among the label creation messages, without the "Order #X: " prefix.
		 *
		 * The prefix is built the way process_bulk_actions() builds it: escaped for a single label, or
		 * filtered through wp_kses_post() for a batch.
		 *
		 * @since [*next-version*]
		 *
		 * @param WC_Order $order    The order the label was created for.
		 * @param array    $messages The messages returned by process_bulk_actions().
		 *
		 * @return string The reason the label was not created, or an empty string when none was given.
		 */
		protected function get_auto_label_failure_reason( $order, $messages ) {
			$order_number = $order->get_order_number();
			$prefixes     = array_unique(
				array(
					/* translators: %1$s is the order number, %2$s is the error message */
					sprintf( esc_html__( 'Order #%1$s: %2$s', 'dhl-for-woocommerce' ), esc_html( $order_number ), '' ),
					/* translators: %1$s is the order number, %2$s is the error message */
					wp_kses_post( sprintf( __( 'Order #%1$s: %2$s', 'dhl-for-woocommerce' ), $order_number, '' ) ),
				)
			);
			/* translators: %s is the order number */
			$no_reason = sprintf( esc_html__( 'Order #%s: DHL label could not be created.', 'dhl-for-woocommerce' ), esc_html( $order_number ) );
			$errors    = array();

			foreach ( $messages as $message ) {
				if ( ! isset( $message['type'], $message['message'] ) || 'error' !== $message['type'] || $no_reason === $message['message'] ) {
					continue;
				}

				foreach ( $prefixes as $prefix ) {
					if ( '' !== $prefix && 0 === strpos( $message['message'], $prefix ) ) {
						$errors[] = $this->get_plain_text_reason( substr( $message['message'], strlen( $prefix ) ) );
						break;
					}
				}
			}

			return implode( ' ', array_filter( $errors ) );
		}

		/**
		 * Turn a DHL error message, which may hold HTML and entities, into one line of plain text.
		 *
		 * @since [*next-version*]
		 *
		 * @param string $message The error message.
		 *
		 * @return string
		 */
		protected function get_plain_text_reason( $message ) {
			$message = wp_strip_all_tags( str_replace( '<', ' <', (string) $message ) );

			return trim( preg_replace( '/\s+/', ' ', html_entity_decode( $message, ENT_QUOTES, 'UTF-8' ) ) );
		}

		protected function get_tracking_link( $order_id ) {
			$label_tracking_info = $this->get_dhl_label_tracking( $order_id );
			if ( empty( $label_tracking_info['tracking_number'] ) ) {
				return '';
			}

			$tracking_number   = $label_tracking_info['tracking_number'];
		  $tracking_link = array();

			if ( is_array( $tracking_number ) ) {
				foreach ( $tracking_number as $key => $value ) {
					$tracking_link[ $key ] = sprintf(
					// Translators: 1: Tracking URL, 2: Tracking value, 3: Tracking value (displayed as the link text).
						'<a href="%1$s%2$s" target="_blank">%3$s</a>',
						esc_url( $this->get_tracking_url() ),
						esc_attr( $value ),
						esc_attr( $value )
					);
				}

				$tracking_link_str = implode( '<br/>', $tracking_link );
			} else {
				$tracking_link_str = parent::get_tracking_link( $order_id );
			}

			return $tracking_link_str;
		}


		public function add_order_label_column_header( $columns ) {

			$new_columns = array();

			foreach ( $columns as $column_name => $column_info ) {
				$new_columns[ $column_name ] = $column_info;

				if ( 'order_total' === $column_name ) {
					$new_columns['dhl_label_created']   = esc_html__( 'DHL Label Created', 'dhl-for-woocommerce' );
					$new_columns['dhl_tracking_number'] = esc_html__( 'DHL Tracking Number', 'dhl-for-woocommerce' );
				}
			}

			return $new_columns;
		}

		public function add_order_label_column_content( $column, $post_id_or_order ) {
			$order = ( $post_id_or_order instanceof WC_Order ) ? $post_id_or_order : wc_get_order( $post_id_or_order );

			if ( ! ( $order instanceof WC_Order ) ) {
				return;
			}

			$order_id = $order->get_id();

			if ( 'dhl_label_created' === $column ) {
				echo $this->get_print_status( $order_id );
			}

			if ( 'dhl_tracking_number' === $column ) {
				$tracking_link = $this->get_tracking_link( $order_id );
				echo empty( $tracking_link ) ? '<strong>&ndash;</strong>' : $tracking_link;
			}
		}

		private function get_print_status( $order_id ) {
			$label_tracking_info = $this->get_dhl_label_tracking( $order_id );

			if ( empty( $label_tracking_info ) ) {
				return '<strong>&ndash;</strong>';
			} else {
				return '<span class="dashicons dashicons-yes"></span>';
			}
		}


		public function process_orders_action_request_pickup( $order_ids, $pickup_type, $pickup_date, $transportation_type = null ) {

			$array_messages = array();

			
			$args = $this->get_pickup_request_args();

			$pickup_business_hours             = array();
			$pickup_business_hours[0]['start'] = $this->shipping_dhl_settings['dhl_business_hours_1_start'];
			$pickup_business_hours[0]['end']   = $this->shipping_dhl_settings['dhl_business_hours_1_end'];
			$pickup_business_hours[1]['start'] = $this->shipping_dhl_settings['dhl_business_hours_2_start'];
			$pickup_business_hours[1]['end']   = $this->shipping_dhl_settings['dhl_business_hours_2_end'];

			$args['dhl_pickup_type'] = $pickup_type;
			$args['dhl_pickup_date'] = $pickup_date;

			$args['dhl_pickup_business_hours'] = $pickup_business_hours;
			// $args['dhl_pickup_transportation_type'] = $transportation_type; // Disabled, use bulky_goods to determine transportation type (see Pickup_Request_info.php)

			$pickup_shipments = array();
			foreach ( $order_ids as $order_id ) {
				$order = wc_get_order( $order_id );

				$this->save_default_dhl_label_items( $order_id );

				// Gather args for DHL API call
				$order_args = $this->get_label_args( $order_id );

				// Allow third parties to modify the args to the DHL APIs
				$order_args = apply_filters( 'pr_shipping_dhl_label_args', $order_args, $order_id );

				// Get label (s)
				$label_tracking_info = $this->get_dhl_label_tracking( $order_id );
				$tracking_number     = ( isset( $label_tracking_info['tracking_number'] ) ) ? $label_tracking_info['tracking_number'] : '';

				// Bulk status
				$order_has_bulky_goods = ( isset( $order_args['order_details']['bulky_goods'] ) && $order_args['order_details']['bulky_goods'] == 'yes' ) ? true : false;

				// For each tracking number (if any)
				if ( is_array( $tracking_number ) ) {
					foreach ( $tracking_number as $key => $value ) {
						$pickup_shipments[] = array(
							'order_id'            => $order_id,
							'transportation_type' => ( $order_has_bulky_goods ) ? 'SPERRGUT' : 'PAKET',
						// 'tracking_number' => $value, // Disabled, dont send shipmentNumber for a pickup Request
						);
					}
				} else {
					$pickup_shipments[] = array(
						'order_id'            => $order_id,
						'transportation_type' => ( $order_has_bulky_goods ) ? 'SPERRGUT' : 'PAKET',
					// 'tracking_number' => $tracking_number,  // Disabled, dont send shipmentNumber for a pickup Request
					);
				}
			}

			$args['dhl_pickup_shipments']      = $pickup_shipments;
			$args['dhl_pickup_billing_number'] = $args['dhl_settings']['account_num'] . self::DHL_PICKUP_PRODUCT . $args['dhl_settings']['participation'];

			// Allow third parties to modify the args to the DHL APIs
			$args = apply_filters( 'pr_shipping_dhl_paket_pickup_args', $args, $order_ids );

			// For our bulk api call, forcing DHL to match existing pickup address ( to avoid attempting to charge a Billing number )
			$forcePortalPickupAddressMatch = true;

			try {

				$base_country_code = PR_DHL()->get_base_country();
				$pickup_rest       = new PR_DHL_API_REST_Paket( $base_country_code );
				$pickup_response   = $pickup_rest->request_dhl_pickup( $args, $forcePortalPickupAddressMatch );
				//$pickup_response   = json_decode( $pickup_response );
				// Error?
				if ( isset( $pickup_response->confirmation->value->orderID ) ) {

					$response_pickup_order_number   = isset( $pickup_response->confirmation->value->orderID ) ? $pickup_response->confirmation->value->orderID : '';
					$response_pickup_date           = isset( $pickup_response->confirmation->value->confirmedShipments ) ? $pickup_response->confirmation->value->confirmedShipments[0]->orderDate : '';
					$response_pickup_free_of_charge = isset( $pickup_response->freeOfCharge ) ? $pickup_response->freeOfCharge : '';
					$response_pickup_type           = isset( $pickup_response->confirmation->type ) ? $pickup_response->confirmation->type : '';

					// add the message and flag to each order
					$order_numbers = array();
					foreach ( $order_ids as $order_id ) {
						$order = wc_get_order( $order_id );

						// add the order note
						// Translators: %s is the scheduled pickup date.
						$message = sprintf( esc_html__( 'DHL pickup scheduled for %s', 'dhl-for-woocommerce' ), esc_html( $response_pickup_date ) );
						$order->add_order_note( $message );

						$order->update_meta_data( '_pr_dhl_pickup_order_number', $response_pickup_order_number );
						$order->update_meta_data( '_pr_dhl_pickup_date', $response_pickup_date );
						$order->save();

						$order_numbers[] = $order->get_order_number();
					}

					array_push(
						$array_messages,
						array(
							// Translators: %s is a list of order numbers for which the DHL pickup request was created.
							'message' => sprintf( esc_html__( 'DHL Pickup Request created for Order(s): %s ', 'dhl-for-woocommerce' ), implode( ', ', $order_numbers ) ),
							'type'    => 'success',
						)
					);

				} else {
					// Errors
					if ( isset( $pickup_response[0]->code ) ) {
						$pickup_response_admin_notice = $pickup_response[0]->message;
					} else {
						$pickup_response_admin_notice = esc_html__( 'Error message detail is not exist!', 'dhl-for-woocommerce' );
					}

					array_push(
						$array_messages,
						array(
							// Translators: %s is the error message returned from the DHL pickup request.
							'message' => sprintf( esc_html__( 'DHL Pickup Request error: %s', 'dhl-for-woocommerce' ), $pickup_response_admin_notice ),
							'type'    => 'error',
						)
					);
				}
			} catch ( Exception $e ) {
				array_push(
					$array_messages,
					array(
						// Translators: %s is the error message returned from the DHL Pickup Request exception.
						'message' => sprintf( esc_html__( 'DHL Pickup Request error: %s', 'dhl-for-woocommerce' ), $e->getMessage() ),
						'type'    => 'error',
					)
				);
			}

			return $array_messages;
		}

		public function process_bulk_actions_pickup_request( $redirect_url, $action, $post_ids ) {
			if ( $action == 'pr_dhl_request_pickup' ) {

				$pickup_type         = isset( $_GET['dhlpickup'] ) ? sanitize_text_field( wp_unslash( $_GET['dhlpickup'] ) ) : '';
				$pickup_date         = isset( $_GET['dhlpickup_d'] ) ? sanitize_text_field( wp_unslash( $_GET['dhlpickup_d'] ) ) : '';
				$transportation_type = isset( $_GET['dhlpickup_t'] ) ? sanitize_text_field( wp_unslash( $_GET['dhlpickup_t'] ) ) : '';

				$array_messages = get_option( '_pr_dhl_bulk_action_confirmation' );
				if ( empty( $array_messages ) || ! is_array( $array_messages ) ) {
					$array_messages = array( 'msg_user_id' => get_current_user_id() );
				}

				$message = $this->validate_bulk_actions( $action, $post_ids );
				if ( ! empty( $message ) ) {
					array_push(
						$array_messages,
						array(
							'message' => $message,
							'type'    => 'error',
						)
					);
				} else {

					try {

						// Process all order ids
						$new_array_messages = $this->process_orders_action_request_pickup( $post_ids, $pickup_type, $pickup_date, $transportation_type );

						foreach ( $new_array_messages as $message ) {
							array_push( $array_messages, $message );
						}
					} catch ( Exception $e ) {
						array_push(
							$array_messages,
							array(
								'message' => $e->getMessage(),
								'type'    => 'error',
							)
						);
					}
				}

				update_option( '_pr_dhl_bulk_action_confirmation', $array_messages );

				$redirect_url = add_query_arg( 'dhl_pickup_done', count( $post_ids ), $redirect_url );
			}
			return $redirect_url;
		}

	  public function enqueue_order_list_assets() {
		  global $typenow, $pagenow, $current_screen;

		  $is_orders_list = API_Utils::is_HPOS()
			  ? ( wc_get_page_screen_id( 'shop-order' ) === $current_screen->id && 'admin.php' === $pagenow )
			  : ( 'shop_order' === $typenow && 'edit.php' === $pagenow );

		  if ( ! $is_orders_list ) {
			  return;
		  }

		  // Enqueue the assets
		  wp_enqueue_style( 'thickbox' );
		  wp_enqueue_script( 'thickbox' );

		  wp_enqueue_script(
			  'wc-shipment-dhl-paket-order-bulk-js',
			  PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl-paket-order-bulk.js',
			  array(),
			  PR_DHL_VERSION,
			  true
		  );
	  }

		public function bulk_actions_fields_pickup_request() {
			global $typenow, $pagenow, $current_screen;

			$is_orders_list = API_Utils::is_HPOS()
			? ( wc_get_page_screen_id( 'shop-order' ) === $current_screen->id && 'admin.php' === $pagenow )
			: ( 'shop_order' === $typenow && 'edit.php' === $pagenow );

			if ( ! $is_orders_list ) {
				return;
			}

			// Hidden inputs
			woocommerce_wp_hidden_input(
				array(
					'id'    => 'dhlpickup',
					'name'  => 'dhlpickup',
					'value' => 'asap',
				)
			);
			woocommerce_wp_hidden_input(
				array(
					'id'    => 'dhlpickup_d',
					'name'  => 'dhlpickup_d',
					'value' => gmdate( 'Y-m-d', strtotime( '+1 day' ) ),
				)
			);
			/*
			//Disabled here, set later if bulky goods is yes on order product
			woocommerce_wp_hidden_input( array(
			'id'                => 'dhlpickup_t',
			'name'                  => 'dhlpickup_t',
			'value'             => 'PAKET',
			));
			*/
		}

		public function modal_content_fields_pickup_request() {
			global $typenow, $pagenow, $current_screen;

			$is_orders_list = API_Utils::is_HPOS()
			? ( wc_get_page_screen_id( 'shop-order' ) === $current_screen->id && 'admin.php' === $pagenow )
			: ( 'shop_order' === $typenow && 'edit.php' === $pagenow );

			if ( ! $is_orders_list ) {
				return;
			}

			// Bugfix, warnings shown for Order table results with no Orders
			/*if ( empty( $thepostid ) && empty( $post ) ) return;*/
			?>
		<div id="dhl-paket-pickup-modal" style="display:none;">

			<?php
			echo '<div id="dhl-paket-action-request-pickup">';

			echo '<h3>' . esc_html__( 'Schedule a DHL Pickup Request.', 'dhl-for-woocommerce' ) . '</h3>';
			echo '<b>' . esc_html__( 'Your Shipper address and business hours from Settings will be used for the pickup.', 'dhl-for-woocommerce' ) . '</b><br>';
			echo '<hr>';

			/*
			$transport_options = [
				'PAKET' => 'PAKET',
				'SPERRGUT' => 'SPERRGUT'
			];

			woocommerce_wp_select( array(
				'id'                => 'pr_dhl_request_pickup_transportation_type',
				'label'             => esc_html__( 'Transportation Type:', 'dhl-for-woocommerce' ),
				'description'       => '',
				'value'             => 'PAKET',
				'options'           => $transport_options,
			) );

			echo '<hr><br>';
			*/

			woocommerce_wp_radio(
				array(
					'id'          => 'pr_dhl_request_pickup_modal',
					'label'       => esc_html__( 'Request Pickup: ', 'dhl-for-woocommerce' ),
					'placeholder' => '',
					'description' => '',
					'value'       => 'asap',
					'class'       => 'short',
					'options'     => array(
						'asap' => esc_html__( 'Pickup ASAP', 'dhl-for-woocommerce' ),
						'date' => esc_html__( 'Pickup Date', 'dhl-for-woocommerce' ),
					),
				)
			);

			echo '<div class="pr_dhl_request_pickup_date_field" style="display: none;">';

			woocommerce_wp_text_input(
				array(
					'id'                => 'pr_dhl_request_pickup_date_modal',
					'label'             => esc_html__( 'Pickup Date: ', 'dhl-for-woocommerce' ),
					'placeholder'       => '',
					'description'       => '',
					'value'             => gmdate( 'Y-m-d', strtotime( '+1 day' ) ),
					'custom_attributes' => array(
						'min' => gmdate( 'Y-m-d' ),
						'max' => gmdate( 'Y-m-d', strtotime( '+30 days' ) ),
					),
					'class'             => 'short',
					'type'              => 'date',
				)
			);

			echo '</div>';
			echo '<br><button type="button" class="button button-primary" id="pr_dhl_pickup_proceed">' . esc_html__( 'Submit', 'dhl-for-woocommerce' ) . '</button>';

			echo '</div>';
			?>
		</div>
			<?php
		}

		/**
		 * Whether the Paperless Customs checkbox should show for this order.
		 *
		 * @since [*next-version*]
		 *
		 * @param WC_Order $order The order being rendered.
		 * @return bool True if Paperless Customs applies to this order.
		 */
		public function is_paperless_customs_required( $order ) {
			// Country check only; the product is toggled client-side and enforced server-side.
			return \PR\DHL\Utils\API_Utils::is_paperless_customs_eligible( $order->get_shipping_country(), 'V53WPAK', false );
		}

		protected function is_PDDP_required( $order ) {
			if ( ! is_a( $order, 'WC_Order' ) ) {
				return false;
			}

			$shipping_address    = $order->get_address( 'shipping' );
			$shipping_country    = $shipping_address['country'];

			if ( ! in_array( $shipping_country, API_Utils::PDDP_supported_countries(), true ) ) {
				return false;
			}

			// Special rules for the United States.
			if ( in_array( $shipping_country, array( 'US', 'PR' ), true ) ) {
				$order_total = (float) $order->get_total();
				$currency    = strtoupper( $order->get_currency() );

				// Allow only USD or EUR currencies.
				if ( ! in_array( $currency, array( 'USD', 'EUR' ), true ) ) {
					return false;
				}

				if ( ( 'USD' === $currency && $order_total > 800 ) ||
					( 'EUR' === $currency && $order_total > 680 ) ) {
					return false;
				}
			}

			return true;
		}

		public function is_cdp_delivery( $dhl_label_items ) {

			if ( isset( $dhl_label_items['pr_dhl_cdp_delivery'] ) && 'yes' === $dhl_label_items['pr_dhl_cdp_delivery'] ) {
				return true;
			}

			return false;
		}
	}

endif;
