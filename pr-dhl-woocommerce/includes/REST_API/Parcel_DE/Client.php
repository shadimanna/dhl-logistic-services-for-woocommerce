<?php

namespace PR\DHL\REST_API\Parcel_DE;

use Exception;
use PR\DHL\REST_API\API_Client;
use PR\DHL\REST_API\Response;

/**
 * The API client for DHL Paket.
 */
class Client extends API_Client {

	/**
	 * Tolerance for float rounding when comparing kilogram weights.
	 */
	const WEIGHT_TOLERANCE = 0.0001;

	/**
	 * Most item units for which the customs split searches every placement.
	 */
	const SPLIT_SEARCH_MAX_UNITS = 60;

	/**
	 * Most search steps the customs split takes before it gives up.
	 */
	const SPLIT_SEARCH_MAX_STEPS = 100000;

	/**
	 * Creates multiple item on the remote API.
	 *
	 * @param  Item_Info[] $items_info set of Items.
	 *
	 * @return array.
	 * @throws Exception
	 * @since [*next-version*]
	 */
	public function create_items( array $items_info ) {
		// Prepare the request route and data
		$route = $this->request_order_route();
		$data  = $this->request_info_to_request_data( $items_info );

		// Request-level params (print format, combine, encoding) come from shared settings, so the first item represents the whole batch.
		$route    = $this->add_request_params( $route, $items_info[0] );
		$response = $this->post( $route, $data );

		// Return the response body on success
		if ( 200 === $response->status ) {
			return array(
				'items'    => $response->body->items,
				'warnings' => $this->get_items_warnings( $response->body->items ),
			);
		}

		if ( 207 === $response->status ) {
			$labels_data = array(
				'items' => array(),
			);

			$ref_prefix = apply_filters( 'pr_shipping_dhl_paket_label_ref_no_prefix', 'order_' );

			foreach ( $response->body->items as $index => $item ) {
				if ( 200 === $item->sstatus->statusCode ) {
					$labels_data['items'][] = $item;
				} else {
					// DHL returns the items in request order, so a rejected item without a reference maps to the shipment sent at its position.
					$ref_no                  = isset( $item->shipmentRefNo ) ? $item->shipmentRefNo : ( $data['shipments'][ $index ]['refNo'] ?? '' );
					$order_id                = '' !== (string) $ref_no ? (int) str_replace( $ref_prefix, '', $ref_no ) : '';
					$error_message           = $this->generate_error_message( $this->get_item_error_message( $item ) );
					$labels_data['errors'][] = array(
						'order_id' => $order_id,
						'message'  => wp_kses_post(
							sprintf(
							// Translators: %s is replaced with the error message returned from the API.
								__( 'Error creating label: %s', 'dhl-for-woocommerce' ),
								$error_message
							)
						),
					);
				}
			}

			// A 207 always carries at least one failed item, which get_dhl_label() rejects
			// before any warning is surfaced, so weak warnings only matter on the 200 path.
			return $labels_data;
		}

		// Otherwise throw an exception using the response's error messages
		$message = $this->get_response_error_message( $response );

		throw new Exception(
			wp_kses_post(
				sprintf(
				// Translators: %s is replaced with the error message returned from the API.
					__( 'Error creating label: %s', 'dhl-for-woocommerce' ),
					$message
				)
			)
		);
	}

	/**
	 * Transforms an item info object into a request data array.
	 *
	 * @param  array<Item_Info> $items_info.
	 *
	 * @return array.
	 */
	public function request_info_to_request_data( array $items_info ) {
		$data = array(
			'profile'   => apply_filters( 'pr_shipping_dhl_paket_label_shipment_profile', 'STANDARD_GRUPPENPROFIL' ),
			'shipments' => array(),
		);

		foreach ( $items_info as $item_info ) {
			$shipment = array(
				'product'       => $item_info->shipment['product'],
				'refNo'         => apply_filters( 'pr_shipping_dhl_paket_label_ref_no_prefix', 'order_' ) . $item_info->shipment['refNo'],
				'billingNumber' => $item_info->shipment['billingNumber'],
				'costCenter'    => $item_info->shipment['costCenter'],
				'shipper'       => $this->get_shipper_address( $item_info ),
				'consignee'     => $this->get_consignee_address( $item_info ),
			);

			$services = $this->services_mappimng( $item_info );
			if ( ! empty( $services ) ) {
				$shipment['services'] = $services;
			}

			// Is Multiple package
			if ( isset( $item_info->args['order_details']['multi_packages_enabled'] ) && ( $item_info->args['order_details']['multi_packages_enabled'] == 'yes' ) ) {
				$total_packages = intval( $item_info->shipment['total_packages'] );
				$package_items  = $item_info->isCrossBorder ? $this->split_items_across_packages( $item_info, $total_packages ) : array();

				for ( $i = 0; $i < $total_packages; $i++ ) {
					if ( $item_info->isCrossBorder ) {
						$shipment['customs'] = $this->get_customs( $item_info, $package_items[ $i ], 0 === $i );
					}

					$shipment['details'] = array(
						'weight' => array(
							'uom'   => 'kg' === $item_info->weightUom ? 'kg' : 'g', // its converted to grams in item_info.
							'value' => $item_info->args['order_details']['packages_weight'][ $i ],
						),
						'dim'    => array(
							'uom'    => $item_info->args['order_details']['dimUom'],
							'height' => $item_info->args['order_details']['packages_height'][ $i ],
							'length' => $item_info->args['order_details']['packages_length'][ $i ],
							'width'  => $item_info->args['order_details']['packages_width'][ $i ],
						),
					);

					$data['shipments'][] = $this->unset_empty_values( $shipment );
				}
			} else {
				if ( $item_info->isCrossBorder ) {
					$shipment['customs'] = $this->get_customs( $item_info );
				}

				$shipment['details'] = array(
					'weight' => array(
						'uom'   => 'kg' === $item_info->weightUom ? 'kg' : 'g', // its converted to grams in item_info.
						'value' => $item_info->shipment['weight'],
					),
				);

				$data['shipments'][] = $this->unset_empty_values( $shipment );
			}
		}

		return $data;
	}

	/**
	 * Shipment selected services mapping.
	 *
	 * @param  Item_Info $request_info  .
	 *
	 * @return array.
	 */
	protected function services_mappimng( Item_Info $request_info ) {
		$services = array();
		foreach ( $request_info->services as $key => $service ) {
			/**
			 * GoGreenService.
			 * We should send a value to the API, even when not selected to allow the merchant to turn this option off.
			 */
			if ( 'goGreenPlus' === $key && ! empty( $service ) ) {
				$services[ $key ] = 'yes' === $service;
				continue;
			}

			// If checkbox not checked.
			if ( empty( $request_info->services[ $key ] ) || ( $request_info->services[ $key ] == 'no' ) ) {
				continue;
			}

			if ( 'yes' === $request_info->services[ $key ] ) {
				$services[ $key ] = true;
			} else {
				$services[ $key ] = $request_info->services[ $key ];
			}

			switch ( $key ) {
				case 'shippingConfirmation':
					$services[ $key ] = array(
						'email' => $request_info->contactAddress['email'],
					);
					break;
				case 'identCheck':
					$ident_check      = array(
						'firstName'   => $request_info->args['shipping_address']['first_name'] ?? '',
						'lastName'    => $request_info->args['shipping_address']['last_name'] ?? '',
						'dateOfBirth' => $request_info->args['order_details']['identcheck_dob'] ?? '',
						'minimumAge'  => $request_info->args['order_details']['identcheck_age'] ?? '',
					);
					$services[ $key ] = $ident_check;
					break;
				case 'additionalInsurance':
					$services[ $key ] = array(
						'currency' => $request_info->shipment['currency'],
						'value'    => $request_info->shipment['value'],
					);
					break;
				case 'parcelOutletRouting':
					$services[ $key ] = $request_info->shipment['routing_email'];
					break;
				case 'cashOnDelivery':
					if ( ! empty( $request_info->shipment['cod_value'] ) ) {
						$bank_data_map = array(
							'bank_holder' => 'accountHolder',
							'bank_name'   => 'bankName',
							'bank_iban'   => 'iban',
							'bank_bic'    => 'bic',
						);

						$bank_data = array();
						foreach ( $bank_data_map as $bank_data_key => $bank_data_value ) {
							if ( isset( $request_info->args['dhl_settings'][ $bank_data_key ] ) ) {
								$bank_data[ $bank_data_value ] = $request_info->args['dhl_settings'][ $bank_data_key ];
							}
						}

						$services['cashOnDelivery'] = array(
							'amount'        => array(
								'currency' => $request_info->shipment['currency'],
								'value'    => $request_info->shipment['cod_value'],
							),
							'bankAccount'   => $bank_data,
							'transferNote1' => $request_info->args['dhl_settings']['bank_ref'] ?? '',
							'transferNote2' => $request_info->args['dhl_settings']['bank_ref_2'] ?? '',
						);

					}
					break;

				case 'dhlRetoure':
					$services[ $key ] = array(
						'refNo'         => apply_filters( 'pr_shipping_dhl_paket_label_ref_no_prefix', 'order_' ) . $request_info->shipment['refNo'],
						'billingNumber' => $request_info->args['dhl_settings']['account_num'] . $request_info->dhl_return_product . $request_info->args['dhl_settings']['participation_return'],
						'returnAddress' => $this->get_return_address( $request_info ),
					);

					if ( isset( $request_info->services['goGreenPlus'] ) ) {
						$services[ $key ]['goGreenPlus'] = 'yes' === $request_info->services['goGreenPlus'];
					}
					break;
			}
		}

		return $services;
	}

	/**
	 * Prepare shipment items.
	 *
	 * @param array $items Customs items, as parsed by Item_Info.
	 *
	 * @return array.
	 */
	protected function prepare_items( array $items ) {
		$prepared = array();
		foreach ( $items as $item ) {
			$prepared[] = array(
				'itemDescription'  => $item['itemDescription'],
				'countryOfOrigin'  => $item['countryOfOrigin'],
				'hsCode'           => $item['hsCode'],
				'packagedQuantity' => $item['packagedQuantity'],
				'itemValue'        => array(
					'currency' => $item['itemValue']['currency'],
					'value'    => $item['itemValue']['amount'],
				),
				'itemWeight'       => array(
					'uom'   => 'kg' === $item['itemWeight']['uom'] ? 'kg' : 'g', // its converted to grams in item_info.
					'value' => $item['itemWeight']['value'],
				),
			);
		}

		return $prepared;
	}

	/**
	 * Splits the order's customs items across the packages of a multi-package shipment, so each package
	 * declares only its own goods.
	 *
	 * The order screen records only each package's weight and size, not its contents, so the item units
	 * are placed by weight: no package declares more item weight than its own weight, and every package
	 * declares at least one unit. When the order has fewer units than packages (one bulky item shipped in
	 * several boxes), every package declares all items, with each item's value split across the packages
	 * so customs sees the order's value once. A split is also kept in the item info's package_quantities,
	 * for the order note.
	 *
	 * @param Item_Info $request_info   The shipment's item info.
	 * @param int       $total_packages Number of packages.
	 *
	 * @return array One list of customs items per package, each with packagedQuantity set to the units in that package.
	 *
	 * @throws Exception When the items cannot be split to fit the package weights.
	 */
	protected function split_items_across_packages( Item_Info $request_info, $total_packages ) {
		$weights      = array();
		$quantities   = array();
		$items_weight = 0;
		foreach ( $request_info->items as $index => $item ) {
			$weights[ $index ]    = floatval( $item['itemWeight']['value'] );
			$quantities[ $index ] = max( 0, intval( $item['packagedQuantity'] ) );
			$items_weight        += $weights[ $index ] * $quantities[ $index ];
		}

		$capacity = array();
		for ( $i = 0; $i < $total_packages; $i++ ) {
			$capacity[ $i ] = floatval( $request_info->args['order_details']['packages_weight'][ $i ] );
		}

		if ( array_sum( $quantities ) < $total_packages ) {
			if ( min( $capacity ) + self::WEIGHT_TOLERANCE < $items_weight ) {
				throw new Exception(
					esc_html__( 'This order has fewer items than packages, so every package declares all items for customs and must weigh at least as much as all items together. Check the package weights, or use fewer packages.', 'dhl-for-woocommerce' )
				);
			}

			return $this->split_item_values( $request_info->items, $total_packages );
		}

		$order = array_keys( $quantities );
		usort(
			$order,
			function ( $a, $b ) use ( $weights ) {
				return ( $weights[ $b ] <=> $weights[ $a ] ) ?: $a <=> $b;
			}
		);

		$contents = $this->place_units_worst_fit( $order, $quantities, $weights, $capacity );
		if ( null === $contents ) {
			$contents = $this->place_units_by_search( $order, $quantities, $weights, $capacity );
		}

		if ( null === $contents ) {
			throw new Exception(
				esc_html__( 'The items could not be split across the packages by weight: each package must weigh at least as much as the items declared in it. Check the package weights, or use fewer packages.', 'dhl-for-woocommerce' )
			);
		}

		$packages = array();
		foreach ( $contents as $i => $package_quantities ) {
			ksort( $package_quantities );
			$request_info->package_quantities[ $i ] = $package_quantities;

			$packages[ $i ] = array();
			foreach ( $package_quantities as $index => $quantity ) {
				$item                     = $request_info->items[ $index ];
				$item['packagedQuantity'] = $quantity;
				$packages[ $i ][]         = $item;
			}
		}

		return $packages;
	}

	/**
	 * Declares every item in every package, with each item's unit value split across the packages so the
	 * packages together declare the item's value once. The cents left over go to the first packages.
	 *
	 * @param array $items          Customs items, as parsed by Item_Info.
	 * @param int   $total_packages Number of packages.
	 *
	 * @return array One list of customs items per package.
	 */
	protected function split_item_values( array $items, $total_packages ) {
		$packages = array_fill( 0, $total_packages, array() );
		foreach ( $items as $item ) {
			$cents = (int) round( floatval( $item['itemValue']['amount'] ) * 100 );
			$share = intdiv( $cents, $total_packages );
			$extra = $cents - $share * $total_packages;

			for ( $i = 0; $i < $total_packages; $i++ ) {
				$item['itemValue']['amount'] = number_format( ( $share + ( $i < $extra ? 1 : 0 ) ) / 100, 2, '.', '' );
				$packages[ $i ][]            = $item;
			}
		}

		return $packages;
	}

	/**
	 * Places item units heaviest first, each into the package with the most weight left. Once only as many
	 * units are left as there are empty packages, the remaining units go into the empty packages.
	 *
	 * @param array $order      Item indexes, heaviest unit first.
	 * @param array $quantities Units per item index.
	 * @param array $weights    Unit weight per item index.
	 * @param array $capacity   Weight per package.
	 *
	 * @return array|null Units per item index for each package, or null when a unit does not fit.
	 */
	protected function place_units_worst_fit( array $order, array $quantities, array $weights, array $capacity ) {
		$contents   = array_fill( 0, count( $capacity ), array() );
		$empty      = count( $capacity );
		$units_left = array_sum( $quantities );

		foreach ( $order as $index ) {
			for ( $q = 0; $q < $quantities[ $index ]; $q++ ) {
				$only_empty = $empty >= $units_left;
				$target     = null;
				foreach ( $capacity as $i => $left ) {
					if ( $only_empty && ! empty( $contents[ $i ] ) ) {
						continue;
					}
					if ( null === $target || $left > $capacity[ $target ] ) {
						$target = $i;
					}
				}

				if ( $weights[ $index ] > $capacity[ $target ] + self::WEIGHT_TOLERANCE ) {
					return null;
				}

				if ( empty( $contents[ $target ] ) ) {
					--$empty;
				}
				$capacity[ $target ]            -= $weights[ $index ];
				$contents[ $target ][ $index ]   = ( $contents[ $target ][ $index ] ?? 0 ) + 1;
				--$units_left;
			}
		}

		return $contents;
	}

	/**
	 * Searches every placement of the item units when the quick placement found none, for orders with
	 * few enough units to search.
	 *
	 * @param array $order      Item indexes, heaviest unit first.
	 * @param array $quantities Units per item index.
	 * @param array $weights    Unit weight per item index.
	 * @param array $capacity   Weight per package.
	 *
	 * @return array|null Units per item index for each package, or null when there is none or the search is too large.
	 */
	protected function place_units_by_search( array $order, array $quantities, array $weights, array $capacity ) {
		$units = array();
		foreach ( $order as $index ) {
			for ( $q = 0; $q < $quantities[ $index ]; $q++ ) {
				$units[] = $index;
			}
		}

		if ( count( $units ) > self::SPLIT_SEARCH_MAX_UNITS ) {
			return null;
		}

		$state = array(
			'units'    => $units,
			'weights'  => $weights,
			'capacity' => $capacity,
			'filled'   => array_fill( 0, count( $capacity ), 0 ),
			'placed'   => array(),
			'budget'   => self::SPLIT_SEARCH_MAX_STEPS,
		);

		if ( ! $this->search_unit_placement( $state, 0, count( $capacity ) ) ) {
			return null;
		}

		$contents = array_fill( 0, count( $capacity ), array() );
		foreach ( $state['placed'] as $position => $package ) {
			$index                         = $units[ $position ];
			$contents[ $package ][ $index ] = ( $contents[ $package ][ $index ] ?? 0 ) + 1;
		}

		return $contents;
	}

	/**
	 * Depth-first step of place_units_by_search(): places the unit at $position and the ones after it.
	 *
	 * @param array $state    Search state: units, weights, capacity left, units per package, placements, step budget.
	 * @param int   $position Position of the unit to place.
	 * @param int   $empty    Number of packages without a unit.
	 *
	 * @return bool Whether every unit was placed and no package is empty.
	 */
	private function search_unit_placement( array &$state, $position, $empty ) {
		if ( count( $state['units'] ) === $position ) {
			return 0 === $empty;
		}

		if ( --$state['budget'] < 0 || $empty > count( $state['units'] ) - $position ) {
			return false;
		}

		$weight = $state['weights'][ $state['units'][ $position ] ];
		$tried  = array();
		foreach ( $state['capacity'] as $i => $left ) {
			// Packages with the same weight left and the same emptiness lead to the same outcome.
			$key = sprintf( '%.4f|%d', $left, $state['filled'][ $i ] > 0 );
			if ( isset( $tried[ $key ] ) || $weight > $left + self::WEIGHT_TOLERANCE ) {
				continue;
			}
			$tried[ $key ] = true;

			$state['capacity'][ $i ] -= $weight;
			++$state['filled'][ $i ];
			$state['placed'][ $position ] = $i;

			if ( $this->search_unit_placement( $state, $position + 1, 1 === $state['filled'][ $i ] ? $empty - 1 : $empty ) ) {
				return true;
			}

			$state['capacity'][ $i ] += $weight;
			--$state['filled'][ $i ];
		}

		return false;
	}

	/**
	 * For international shipments, Get necessary information for customs about the exported goods.
	 *
	 * @param Item_Info  $request_info        The shipment's item info.
	 * @param array|null $items               The customs items to declare, or null for all of the order's items.
	 * @param bool       $with_postal_charges Whether to declare the order's shipping and fees. In a multi-package
	 *                                        shipment only the first package declares them, so they are counted once.
	 *
	 * @return array.
	 */
	protected function get_customs( Item_Info $request_info, $items = null, $with_postal_charges = true ) {
		if ( null === $items ) {
			$items = $request_info->items;
		}

		// Items description
		$item_description = '';
		foreach ( $items as $item ) {
			$item_description .= ! empty( $item_description ) ? ', ' : '';
			$item_description .= $item['itemDescription'];
		}

		$additional_fee = floatval( $request_info->args['order_details']['additional_fee'] );
		$shipping_fee   = floatval( $request_info->args['order_details']['shipping_fee'] );

		$customs = array(
			'invoiceNo'         => $request_info->args['order_details']['invoice_num'],
			'exportType'        => apply_filters( 'pr_shipping_dhl_paket_label_shipment_export_type', 'COMMERCIAL_GOODS' ),
			'exportDescription' => substr( $item_description, 0, 80 ),
			'items'             => $this->prepare_items( $items ),
			'postalCharges'     => array(
				'currency' => $request_info->args['order_details']['currency'],
				'value'    => $with_postal_charges ? $additional_fee + $shipping_fee : 0,
			),
		);
		if ( 'V54EPAK' === $request_info->shipment['product'] ) {
			$duties                        = $request_info->args['order_details']['duties'] ?? '';
			$customs['shippingConditions'] = ( empty( $duties ) || 'DDU' === $duties ) ? 'DAP' : $duties;
		}

		if ( ! empty( $request_info->shipment['mrn'] ) ) {
			$customs['MRN'] = $request_info->shipment['mrn'];
		}

		return $customs;
	}

	/**
	 * Consignee address information.
	 * Either a doorstep address (contact address) including contact information or a droppoint address.
	 * One of packstation (parcel locker), or post office (postfiliale/retail shop).
	 *
	 * @param  Item_Info $request_info.
	 *
	 * @return array.
	 */
	protected function get_consignee_address( Item_Info $request_info ) {
		if ( $request_info->pos_rs || $request_info->pos_po ) {
			$address_fields = array( 'name', 'postNumber', 'retailID', 'postalCode', 'city', 'country', 'email' );

			return $this->get_address( $address_fields, $request_info->postOfficeAddress );
		}

		if ( $request_info->pos_ps ) {
			$address_fields = array( 'name', 'postNumber', 'lockerID', 'postalCode', 'city', 'country' );

			return $this->get_address( $address_fields, $request_info->packStationAddress );
		}

		// Normal shipping address.
		$address_fields = array(
			'name1',
			'name2',
			'addressStreet',
			'addressHouse',
			'additionalAddressInformation1',
			'postalCode',
			'city',
			'state',
			'country',
			'phone',
			'email',
		);

		return $this->get_address( $address_fields, $request_info->contactAddress );
	}

	/**
	 * Shipper address information.
	 *
	 * @param  Item_Info $request_info.
	 *
	 * @return array.
	 */
	protected function get_shipper_address( Item_Info $request_info ) {
		$address_fields = array(
			'name1',
			'phone',
			'email',
			'addressStreet',
			'addressHouse',
			'postalCode',
			'city',
			'state',
			'country',
			'shipperRef',
		);

		return $this->get_address( $address_fields, $request_info->shipper );
	}

	/**
	 * Return address information.
	 *
	 * @param  Item_Info $request_info.
	 *
	 * @return array.
	 */
	protected function get_return_address( Item_Info $request_info ) {
		$address_fields = array(
			'name1',
			'phone',
			'email',
			'addressStreet',
			'addressHouse',
			'postalCode',
			'city',
			'state',
			'country',
		);

		return $this->get_address( $address_fields, $request_info->returnAddress );
	}

	/**
	 * Get required address.
	 *
	 * @param  array $address_fields
	 * @param  array $address
	 *
	 * @return array
	 */
	protected function get_address( array $address_fields, array $address ) {
		$modified_address = array();

		// Set only nonempty fields.
		foreach ( $address_fields as $address_field ) {
			if ( isset( $address[ $address_field ] ) && '' !== $address[ $address_field ] ) {
				$modified_address[ $address_field ] = $address[ $address_field ];
			}
		}

		return $modified_address;
	}

	/**
	 * Unset/remove any items that are empty strings.
	 *
	 * @param  array $array.
	 *
	 * @return array.
	 */
	protected function unset_empty_values( array $array ) {
		foreach ( $array as $k => $v ) {
			if ( is_array( $v ) ) {
				$array[ $k ] = $this->unset_empty_values( $v );
			}

			if ( empty( $v ) && ! is_numeric( $v ) ) {
				// Don't unset GoGreenPlus value if its false.
				if ( 'goGreenPlus' === $k ) {
					continue;
				}

				unset( $array[ $k ] );
			}
		}

		return $array;
	}

	/**
	 * Get order rout, used for label creation.
	 *
	 * @return string.
	 */
	protected function request_order_route() {
		return 'v2/orders';
	}

	/**
	 * Add params to the API request.
	 *
	 * @return string.
	 */
	protected function add_request_params( $route, $item_info ) {
		// Print only if codeable.
		$route .= '?mustEncode=' . $item_info->shipment['mustEncode'];

		// Print only if codeable.
		$route .= '&printFormat=' . $item_info->shipment['printFormat'];

		// Ask DHL to return the return label as its own file instead of combining it with the shipping label.
		if ( isset( $item_info->args['dhl_settings']['split_return_label'] ) && 'yes' === $item_info->args['dhl_settings']['split_return_label'] ) {
			$route .= '&combine=false';
		}

		return $route;
	}

	/**
	 * Get delete shipment rout, used for label deletion.
	 *
	 * @return string.
	 */
	protected function delete_shipment_route( $shipment_number ) {
		$profile = apply_filters( 'pr_shipping_dhl_paket_label_shipment_profile', 'STANDARD_GRUPPENPROFIL' );
		return 'v2/orders?profile=' . $profile . '&shipment=' . $shipment_number;
	}

	/**
	 * Get response error messages.
	 *
	 * @param  Response $response  .
	 *
	 * @return string.
	 */
	protected function get_response_error_message( Response $response ) {
		$multiple_errors_list = array();

		if ( ! isset( $response->body->items ) || ! is_array( $response->body->items ) ) {
			return $response->body->detail ?? $response->body->title ?? sprintf(
				/* translators: %d: HTTP status code returned by DHL. */
				__( 'HTTP error %d', 'dhl-for-woocommerce' ),
				(int) $response->status
			);
		}

		foreach ( $response->body->items as $item ) {
			$errors_list = $this->get_item_error_message( $item );
			foreach ( $errors_list as $key => $list ) {
				if ( ! isset( $multiple_errors_list[ $key ] ) ) {
					$multiple_errors_list[ $key ] = array();
				}

				if ( is_array( $list ) ) {
					$multiple_errors_list[ $key ] += $list;
				} else {
					$multiple_errors_list[ $key ][] = $list;
				}
			}
		}

		return $this->generate_error_message( $multiple_errors_list );
	}

	/**
	 * Collect non-blocking (weak) validation warnings from successfully created labels.
	 *
	 * @since [*next-version*]
	 *
	 * @param array $items Successfully created label items from the API response.
	 *
	 * @return string[] Warning messages, empty when there are none.
	 */
	protected function get_items_warnings( $items ) {
		$warnings = array();

		foreach ( $items as $item ) {
			if ( empty( $item->validationMessages ) || ! is_array( $item->validationMessages ) ) {
				continue;
			}

			foreach ( $item->validationMessages as $message ) {
				// Hard errors are reported on the failure path; only surface weak validations here.
				$state = $message->validationState ?? '';
				if ( in_array( $state, array( 'Error', 'Invalid' ), true ) ) {
					continue;
				}

				if ( empty( $message->validationMessage ) ) {
					continue;
				}

				$property   = isset( $message->property ) ? '( ' . $message->property . ' ) : ' : '';
				$warnings[] = $property . $message->validationMessage;
			}
		}

		// A standing-order warning repeats on every shipment of a multi-package order.
		return array_values( array_unique( $warnings ) );
	}

	/**
	 * Get item erros.
	 *
	 * @param $item  .
	 *
	 * @return array.
	 */
	protected function get_item_error_message( $item ) {
		if ( isset( $item->message ) ) {
			return array( 'Error' => $item->message );
		}

		$multiple_errors_list = array();

		if ( isset( $item->sstatus ) && isset( $item->shipmentNo ) ) {
			$multiple_errors_list[ $item->sstatus->title ][] = $item->shipmentNo . $item->sstatus->detail;
		} elseif ( ! empty( $item->sstatus->detail ) && empty( $item->validationMessages ) ) {
			// DHL can reject an item with only a status detail, e.g. an unknown Paperless Customs batch ID.
			$multiple_errors_list['Error'][] = $item->sstatus->detail;
		}

		if ( empty( $item->validationMessages ) || ! is_array( $item->validationMessages ) ) {
			return $multiple_errors_list;
		}

		foreach ( $item->validationMessages as $message ) {
			if ( ! isset( $multiple_errors_list[ $message->validationState ] ) ) {
				$multiple_errors_list[ $message->validationState ] = array();
			}

			$property = isset( $message->property ) ? '( ' . $message->property . ' ) : ' : '';
			$multiple_errors_list[ $message->validationState ][] = $property . $message->validationMessage;
		}

		return $multiple_errors_list;
	}

	protected function generate_error_message( $multiple_errors_list ) {
		if ( isset( $multiple_errors_list['Error'] ) ) {
			$errors = $multiple_errors_list['Error'];
			unset( $multiple_errors_list['Error'] );

			$multiple_errors_list = array( 'Error' => $errors ) + $multiple_errors_list;
		}

		$error_message = '<br>';

		if ( ! empty( $multiple_errors_list ) ) {
			foreach ( $multiple_errors_list as $key => $errors ) {
				$error_message .= '<strong class="wc_dhl_error">' . $key . ' : </strong>';
				$error_message .= '<ul class="wc_dhl_error">';
				foreach ( $errors as $error ) {
					$error_message .= '<li>' . esc_html( $error ) . '</li>';
				}
				$error_message .= '</ul>';
			}
		}

		return $error_message;
	}

	/**
	 * Deletes an item from the remote API.
	 *
	 * @param int $shipment_number The Shipment number of the item to delete.
	 *
	 * @return \stdClass The response.
	 *
	 * @throws Unknown_Shipment_Exception When DHL does not know the shipment (already cancelled or never created).
	 * @throws Exception On any other error.
	 */
	public function delete_item( $shipment_number ) {
		// Compute the route to the API endpoint
		$route = $this->delete_shipment_route( $shipment_number );

		// Send the DELETE request
		$response = $this->delete( $route );

		// Return the response body on success
		if ( $response->status === 200 ) {
			return $response->body;
		}

		// Otherwise throw an exception using the response's error messages
		$message = sprintf(
			// Translators: %s is replaced with the error message returned from the API.
			__( 'Error deleting label: %s', 'dhl-for-woocommerce' ),
			$this->get_response_error_message( $response )
		);

		if ( $this->is_unknown_shipment_response( $response ) ) {
			throw new Unknown_Shipment_Exception( wp_kses_post( $message ) );
		}

		throw new Exception( wp_kses_post( $message ) );
	}

	/**
	 * Whether a failed cancellation response says DHL does not know any of the requested shipments.
	 *
	 * @since [*next-version*]
	 *
	 * @param Response $response The cancellation response.
	 *
	 * @return bool
	 */
	private function is_unknown_shipment_response( Response $response ) {
		// DHL answers 400 with UNKNOWN_SHIPMENT_NUMBER both for an already cancelled shipment and for one that never existed.
		if ( 400 !== (int) $response->status || empty( $response->body->items ) || ! is_array( $response->body->items ) ) {
			return false;
		}

		foreach ( $response->body->items as $item ) {
			if ( 'UNKNOWN_SHIPMENT_NUMBER' !== ( $item->sstatus->title ?? '' ) ) {
				return false;
			}
		}

		return true;
	}
}
