<?php
	/*
* @Author 		engr.sumonazma@gmail.com
* Copyright: 	mage-people.com
*/
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('TTBM_Woocommerce')) {
		class TTBM_Woocommerce {
			public function __construct() {
				add_filter('woocommerce_add_to_cart_validation', array($this, 'validate_add_to_cart'), 90, 6);
				add_filter('woocommerce_add_cart_item_data', array($this, 'add_cart_item_data'), 90, 3);
				add_action('woocommerce_before_calculate_totals', array($this, 'before_calculate_totals'), 90, 1);
				add_filter('woocommerce_cart_item_thumbnail', array($this, 'cart_item_thumbnail'), 90, 3);
				add_filter('woocommerce_cart_item_price', array($this, 'cart_item_price'), 90, 3);
				add_filter('woocommerce_cart_item_subtotal', array($this, 'cart_item_subtotal'), 90, 3);
				add_filter('woocommerce_get_item_data', array($this, 'get_item_data'), 90, 2);
				//************//
				add_action('woocommerce_after_checkout_validation', array($this, 'after_checkout_validation'));
				add_action('woocommerce_check_cart_items', array($this, 'validate_cart_inventory'));
				add_action('woocommerce_checkout_create_order_line_item', array($this, 'checkout_create_order_line_item'), 90, 4);
				add_filter('woocommerce_order_item_display_meta_key', array($this, 'order_item_display_meta_key'), 10, 3);
				add_filter('woocommerce_order_item_display_meta_value', array($this, 'order_item_display_meta_value'), 10, 3);
				add_action('woocommerce_checkout_order_processed', array($this, 'woocommerce_before_thankyou'), 90);
				add_action('woocommerce_store_api_checkout_order_processed', array($this, 'woocommerce_before_thankyou'), 90);
				add_filter('woocommerce_order_status_changed', array($this, 'order_status_changed'), 10, 4);
				//*******************//
				//*******************//
				add_action('ttbm_wc_order_status_change', array($this, 'wc_order_status_change'), 10, 3);
				/*
				 * Trashing or deleting an order changes no order status, so the
				 * booking rows kept holding their seats. The data store fires the
				 * woocommerce_* hooks; the legacy order list trashes the post directly.
				 */
				add_action('woocommerce_trash_order', array($this, 'release_trashed_order'));
				add_action('woocommerce_before_delete_order', array($this, 'release_trashed_order'));
				add_action('woocommerce_untrash_order', array($this, 'restore_untrashed_order'));
				add_action('trashed_post', array($this, 'release_trashed_order_post'));
				add_action('before_delete_post', array($this, 'release_trashed_order_post'));
				add_action('untrashed_post', array($this, 'restore_untrashed_order_post'));
			}
			/**
			 * Set ttbm_order_status on every booking and extra-service row of an
			 * order -- the value the seat and service counts read.
			 */
			public static function set_order_booking_status($order_id, $status): void {
				$order_id = absint($order_id);
				if (!$order_id || '' === (string) $status) {
					return;
				}
				foreach (array('ttbm_booking', 'ttbm_service_booking') as $post_type) {
					$booking_ids = get_posts(array(
						'post_type' => $post_type,
						'post_status' => 'any',
						'posts_per_page' => -1,
						'fields' => 'ids',
						'no_found_rows' => true,
						'meta_query' => array(
							array(
								'key' => 'ttbm_order_id',
								'value' => $order_id,
								'compare' => '=',
							),
						),
					));
					foreach ($booking_ids as $booking_id) {
						update_post_meta($booking_id, 'ttbm_order_status', $status);
					}
				}
				TTBM_Function::flush_booking_request_cache();
			}
			private static function is_wc_order_post($post_id): bool {
				return function_exists('wc_get_order_types') && in_array(get_post_type($post_id), wc_get_order_types('order-count'), true);
			}
			public function release_trashed_order($order_id) {
				self::set_order_booking_status($order_id, 'trash');
			}
			public function restore_untrashed_order($order_id) {
				$order = wc_get_order($order_id);
				if ($order) {
					self::set_order_booking_status($order_id, $order->get_status());
				}
			}
			public function release_trashed_order_post($post_id) {
				if (self::is_wc_order_post($post_id)) {
					$this->release_trashed_order($post_id);
				}
			}
			public function restore_untrashed_order_post($post_id) {
				if (self::is_wc_order_post($post_id)) {
					$this->restore_untrashed_order($post_id);
				}
			}
			private static function resolve_booking_tour_id($product_id) {
				$product_id = absint($product_id);
				$valid_nonce = isset($_POST['ttbm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce');
				$submitted_tour_id = $valid_nonce && isset($_POST['ttbm_id']) ? absint(wp_unslash($_POST['ttbm_id'])) : 0;
				if ($submitted_tour_id && get_post_type($submitted_tour_id) == TTBM_Function::get_cpt_name()) {
					$submitted_product_id = absint(TTBM_Global_Function::get_post_info($submitted_tour_id, 'link_wc_product', 0));
					if ($submitted_product_id === $product_id) {
						return TTBM_Function::post_id_multi_language($submitted_tour_id);
					}
				}
				$linked_ttbm_id = TTBM_Global_Function::get_post_info($product_id, 'link_ttbm_id', $product_id);
				$linked_ttbm_id = is_string(get_post_status($linked_ttbm_id)) ? $linked_ttbm_id : $product_id;
				return TTBM_Function::post_id_multi_language($linked_ttbm_id);
			}
			private static function normalize_price($price) {
				if (!is_scalar($price) || '' === trim((string) $price)) {
					return null;
				}
				$price = wc_format_decimal((string) $price);
				return is_numeric($price) && is_finite((float) $price) && (float) $price >= 0 ? (float) $price : null;
			}
			public function validate_add_to_cart($passed, $product_id, $quantity = 1, $variation_id = 0, $variations = array(), $cart_item_data = array()) {
				if (!$passed) {
					return false;
				}
				/*
				 * Hidden tour/hotel products are published so WooCommerce can add
				 * them from the booking handlers, but they are not shop products.
				 * Reject an ordinary add-to-cart unless the request came from the
				 * matching handler: a nonce-checked tour form or a hotel cart item
				 * that already carries server-validated booking data.
				 */
				$product_id = absint($product_id);
				$linked_id = absint(get_post_meta($product_id, 'link_ttbm_id', true));
				$linked_type = $linked_id ? get_post_type($linked_id) : '';
				if ('ttbm_hotel' === $linked_type) {
					if (!class_exists('TTBM_Hotel_Booking')) {
						wc_add_notice(esc_html__('Hotel rooms can only be booked through the hotel booking form.', 'tour-booking-manager'), 'error');
						return false;
					}
					$hotel_validation = TTBM_Hotel_Booking::validate_linked_product_add($product_id, (array) $cart_item_data);
					if (is_wp_error($hotel_validation)) {
						wc_add_notice($hotel_validation->get_error_message(), 'error');
						return false;
					}
					return $passed;
				}
				if (!isset($_POST['ttbm_form_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce')) {
					return $passed;
				}
				$tour_id = self::resolve_booking_tour_id($product_id);
				if (get_post_type($tour_id) != TTBM_Function::get_cpt_name()) {
					return $passed;
				}
				$names = isset($_POST['ticket_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ticket_name'])) : array();
				$qty = isset($_POST['ticket_qty']) ? array_map('absint', wp_unslash((array) $_POST['ticket_qty'])) : array();
				$hotel_id = isset($_POST['ttbm_tour_hotel_list']) ? absint(wp_unslash($_POST['ttbm_tour_hotel_list'])) : 0;
				$start_date = isset($_POST['ttbm_start_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_start_date'])) : '';
				$requested_tickets = array();
				if ($hotel_id) {
					$hotel_info = self::cart_hotel_info();
					$assigned = array_map('absint', (array) TTBM_Function::get_hotel_list($tour_id));
					if (!in_array($hotel_id, $assigned, true) || empty($hotel_info['ttbm_hotel_num_of_day'])) {
						wc_add_notice(esc_html__('Please select a valid hotel and date range.', 'tour-booking-manager'), 'error');
						return false;
					}
				}
				foreach ($names as $i => $name) {
					if (empty($qty[$i])) {
						continue;
					}
					$price = TTBM_Function::get_price_by_name($name, $tour_id, $hotel_id, $qty[$i], $start_date);
					if (null === self::normalize_price($price)) {
						wc_add_notice(esc_html__('The selected ticket price is unavailable. Please refresh the tour page and try again.', 'tour-booking-manager'), 'error');
						return false;
					}
					$requested_tickets[] = array('ticket_name' => $name, 'ticket_qty' => $qty[$i], 'ttbm_date' => $start_date);
				}
				/* validate_ticket_availability() checks the departure of each ticket it
				   is given. Extra services are sold per departure too, so a request with
				   no ticket rows still has to name a departure the tour runs. */
				if (empty($requested_tickets) && 'general' === TTBM_Function::get_tour_type($tour_id)) {
					$date_check = TTBM_Function::validate_booking_date($tour_id, $start_date);
					if (is_wp_error($date_check)) {
						wc_add_notice($date_check->get_error_message(), 'error');
						return false;
					}
				}
				$result = TTBM_Function::validate_ticket_availability($tour_id, $requested_tickets);
				if (is_wp_error($result)) {
					wc_add_notice($result->get_error_message(), 'error');
					return false;
				}
				// A hotel tour's tickets are rooms: hold them to the hotel's free rooms.
				if ($hotel_id && 'hotel' === TTBM_Function::get_tour_type($tour_id)) {
					$hotel_request = TTBM_Function::hotel_request_from_booking($hotel_info, $requested_tickets);
					$result = $hotel_request ? TTBM_Function::validate_hotel_room_requests(array($hotel_request)) : true;
					if (is_wp_error($result)) {
						wc_add_notice($result->get_error_message(), 'error');
						return false;
					}
				}
				$service_names = isset($_POST['service_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['service_name'])) : array();
				$service_qty = isset($_POST['service_qty']) ? array_map('absint', wp_unslash((array) $_POST['service_qty'])) : array();
				foreach ($service_names as $i => $service_name) {
					if (empty($service_qty[$i])) {
						continue;
					}
					$price = TTBM_Function::get_extra_service_price_by_name($tour_id, $service_name);
					if (null === self::normalize_price($price)) {
						wc_add_notice(esc_html__('The selected extra service price is unavailable. Please refresh the tour page and try again.', 'tour-booking-manager'), 'error');
						return false;
					}
				}
				return $passed;
			}
			public function add_cart_item_data($cart_item_data, $product_id) {
				$product_id = self::resolve_booking_tour_id($product_id);
				if (get_post_type($product_id) == TTBM_Function::get_cpt_name() && (isset($_POST['ttbm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce'))) {
					/* Tickets first: the seat filters may trim the request, and the
					   price must be for the tickets actually kept. */
					$ticket_info = self::cart_ticket_info($product_id);
					$total_price = self::get_cart_total_price($product_id, $ticket_info);
					$hotel_info = self::cart_hotel_info();
					$cart_item_data['ttbm_hotel_info'] = apply_filters('ttbm_hotel_info_filter', $hotel_info, $product_id);
					$cart_item_data['ttbm_date'] = isset($_POST['ttbm_start_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_start_date'])) : '';
					$cart_item_data['ttbm_end_date'] = TTBM_Function::get_travel_end_datetime($product_id, $cart_item_data['ttbm_date']);
					$cart_item_data['ttbm_ticket_info'] = $ticket_info;
					$cart_item_data['ttbm_user_info'] = apply_filters('ttbm_user_info_data', array(), $product_id);
					$cart_item_data['ttbm_extra_service_info'] = self::cart_extra_service_info($product_id);
					$cart_item_data['ttbm_tp'] = $total_price;
					$cart_item_data['line_total'] = $total_price;
					$cart_item_data['line_subtotal'] = $total_price;
					$cart_item_data = apply_filters('ttbm_add_cart_item', $cart_item_data, $product_id);
				}
				$cart_item_data['ttbm_translation_ttbm_id'] = apply_filters('ttbm_get_translation_post_id', $product_id);
				$cart_item_data['ttbm_id'] = $product_id;
				//echo '<pre>';print_r($cart_item_data['ttbm_user_info']);echo '</pre>';
				// echo '<pre>';print_r($cart_item_data);echo '</pre>';die();
				return $cart_item_data;
			}
			private function get_ttbm_cart_total($cart_item) {
				$ttbm_id = array_key_exists('ttbm_id', $cart_item) ? $cart_item['ttbm_id'] : 0;
				$ttbm_id = TTBM_Function::post_id_multi_language($ttbm_id);
				if (get_post_type($ttbm_id) != TTBM_Function::get_cpt_name()) {
					return null;
				}
				foreach (array('ttbm_tp', 'custom_price') as $price_key) {
					if (array_key_exists($price_key, $cart_item) && $cart_item[$price_key] !== '') {
						return (float) wc_format_decimal($cart_item[$price_key]);
					}
				}
				$total_price = 0.0;
				$has_price_data = false;
				$hotel_info = isset($cart_item['ttbm_hotel_info']) && is_array($cart_item['ttbm_hotel_info']) ? $cart_item['ttbm_hotel_info'] : array();
				$hotel_days = !empty($hotel_info['ttbm_hotel_num_of_day']) ? max(1, absint($hotel_info['ttbm_hotel_num_of_day'])) : 1;
				$ticket_type = isset($cart_item['ttbm_ticket_info']) && is_array($cart_item['ttbm_ticket_info']) ? $cart_item['ttbm_ticket_info'] : array();
				foreach ($ticket_type as $ticket) {
					$ticket_price = isset($ticket['ticket_price']) ? (float) wc_format_decimal($ticket['ticket_price']) : 0.0;
					$ticket_qty = isset($ticket['ticket_qty']) ? absint($ticket['ticket_qty']) : 0;
					if ($ticket_qty < 1) {
						continue;
					}
					$has_price_data = true;
					$total_price += $ticket_price * $ticket_qty * $hotel_days;
				}
				$extra_service = isset($cart_item['ttbm_extra_service_info']) && is_array($cart_item['ttbm_extra_service_info']) ? $cart_item['ttbm_extra_service_info'] : array();
				foreach ($extra_service as $service) {
					$service_price = isset($service['service_price']) ? (float) wc_format_decimal($service['service_price']) : 0.0;
					$service_qty = isset($service['service_qty']) ? absint($service['service_qty']) : 0;
					if ($service_qty < 1) {
						continue;
					}
					$has_price_data = true;
					$total_price += $service_price * $service_qty;
				}
				return $has_price_data ? $total_price : null;
			}
			private function format_ttbm_cart_total($cart_item, $total_price) {
				if (function_exists('WC') && WC()->cart && isset($cart_item['data'])) {
					if (WC()->cart->display_prices_including_tax()) {
						$total_price = wc_get_price_including_tax($cart_item['data'], array('qty' => 1, 'price' => $total_price));
					} else {
						$total_price = wc_get_price_excluding_tax($cart_item['data'], array('qty' => 1, 'price' => $total_price));
					}
				}
				return wc_price($total_price);
			}
			public function before_calculate_totals($cart_object) {
				foreach ($cart_object->cart_contents as $cart_item_key => $value) {
					$total_price = $this->get_ttbm_cart_total($value);
					if ($total_price === null) {
						continue;
					}
					$cart_object->cart_contents[$cart_item_key]['ttbm_tp'] = $total_price;
					$cart_object->cart_contents[$cart_item_key]['data']->set_price($total_price);
					$cart_object->cart_contents[$cart_item_key]['data']->set_regular_price($total_price);
					$cart_object->cart_contents[$cart_item_key]['data']->set_sale_price($total_price);
					$cart_object->cart_contents[$cart_item_key]['data']->set_sold_individually('yes');
					$cart_object->cart_contents[$cart_item_key]['data']->get_price();
				}
			}
			public function cart_item_price($price, $cart_item) {
				$total_price = $this->get_ttbm_cart_total($cart_item);
				return $total_price === null ? $price : $this->format_ttbm_cart_total($cart_item, $total_price);
			}
			public function cart_item_subtotal($subtotal, $cart_item) {
				$total_price = $this->get_ttbm_cart_total($cart_item);
				return $total_price === null ? $subtotal : $this->format_ttbm_cart_total($cart_item, $total_price);
			}
			public function cart_item_thumbnail($thumbnail, $cart_item) {
				$ttbm_id = array_key_exists('ttbm_id', $cart_item) ? $cart_item['ttbm_id'] : 0;
				$ttbm_id = TTBM_Function::post_id_multi_language($ttbm_id);
				if (get_post_type($ttbm_id) == TTBM_Function::get_cpt_name()) {
					$thumbnail = '<div class="bg_image_area" data-href="' . esc_url(get_the_permalink($ttbm_id)) . '"><div data-bg-image="' . esc_url(TTBM_Global_Function::get_image_url($ttbm_id)) . '"></div></div>';
				}
				return $thumbnail;
			}
			public function get_item_data($item_data, $cart_item) {
				ob_start();
				$ttbm_id = array_key_exists('ttbm_id', $cart_item) ? $cart_item['ttbm_id'] : 0;
				$ttbm_id = TTBM_Function::post_id_multi_language($ttbm_id);
				if (get_post_type($ttbm_id) == TTBM_Function::get_cpt_name()) {
					$this->show_cart_item($cart_item, $ttbm_id);
					do_action('ttbm_show_cart_item', $cart_item, $ttbm_id);
				}
				$item_data[] = array('key' => esc_html__('Booking Details ', 'tour-booking-manager'), 'value' => ob_get_clean());
				return $item_data;
			}
			//**************//
			public function after_checkout_validation() {
				global $woocommerce;
				if (!$woocommerce || !$woocommerce->cart) {
					return;
				}
				$items = $woocommerce->cart->get_cart();
				foreach ($items as $values) {
					$ttbm_id = array_key_exists('ttbm_id', $values) ? $values['ttbm_id'] : 0;
					$ttbm_id = TTBM_Function::post_id_multi_language($ttbm_id);
					if (get_post_type($ttbm_id) == TTBM_Function::get_cpt_name()) {
						do_action('ttbm_validate_cart_item', $values, $ttbm_id);
					}
				}
				$this->validate_cart_inventory();
			}
			public function validate_cart_inventory() {
				if (!WC()->cart) {
					return;
				}
				$lines = array();
				foreach (WC()->cart->get_cart() as $values) {
					/* A hotel-only line has its own checks (TTBM_Hotel_Booking); it is
					   collected here so it competes with tour + hotel lines for rooms. */
					if (!empty($values['ttbm_hotel_booking']) && isset($values['ttbm_hotel_info']) && is_array($values['ttbm_hotel_info'])) {
						$rooms = array();
						foreach ((array) ($values['room_ordered_data_info'] ?? array()) as $room_key => $room) {
							$name = is_array($room) && !empty($room['name']) && is_scalar($room['name']) ? (string) $room['name'] : (string) $room_key;
							$rooms[$name] = ($rooms[$name] ?? 0) + (is_array($room) ? absint($room['quantity'] ?? 0) : 0);
						}
						$lines[] = array('hotel_request' => array(
							'hotel_id' => absint($values['ttbm_hotel_info']['hotel_id'] ?? 0),
							'check_in' => (string) ($values['ttbm_hotel_info']['ttbm_checkin_date'] ?? ''),
							'check_out' => (string) ($values['ttbm_hotel_info']['ttbm_checkout_date'] ?? ''),
							'rooms' => $rooms,
						));
						continue;
					}
					$ttbm_id = TTBM_Function::post_id_multi_language($values['ttbm_id'] ?? 0);
					if (get_post_type($ttbm_id) != TTBM_Function::get_cpt_name()) {
						continue;
					}
					$lines[] = array(
						'tour_id' => $ttbm_id,
						'ticket_info' => $values['ttbm_ticket_info'] ?? array(),
						'hotel_info' => $values['ttbm_hotel_info'] ?? array(),
						'date' => (string) ($values['ttbm_date'] ?? ''),
					);
				}
				foreach (TTBM_Function::validate_booking_inventory($lines) as $error) {
					wc_add_notice($error->get_error_message(), 'error');
				}
			}
			/** Show visitor text stored on older tour and hotel orders as text, not markup. */
			public function order_item_display_meta_value($display, $meta = null, $item = null) {
				return self::stored_text_as_text($display, is_object($meta) ? $meta->value : null, $item);
			}
			/** Same as order_item_display_meta_value(), for the label. */
			public function order_item_display_meta_key($display, $meta = null, $item = null) {
				return self::stored_text_as_text($display, is_object($meta) ? $meta->key : null, $item);
			}
			/**
			 * Orders placed before this text was stored escaped still hold it as typed.
			 * The display value has already been through wp_kses_post(), which made
			 * elements of any "<" + whitespace, so it is rebuilt from the stored text.
			 */
			private static function stored_text_as_text($display, $raw, $item) {
				if (!is_string($raw) || !preg_match('/<[\s\x00-\x1F]/', $raw)) {
					return $display;
				}
				if (!($item instanceof WC_Order_Item_Product)) {
					return $display;
				}
				if (!$item->get_meta('_ttbm_id', true) && !$item->get_meta('Customer Name', true) && !$item->get_meta('_ttbm_hotel_booking_data', true)) {
					return $display;
				}
				return wp_kses_post(preg_replace('/<(?=[\s\x00-\x1F])/', '&lt;', $raw));
			}
			public function checkout_create_order_line_item($item, $cart_item_key, $values) {
				$ttbm_id = array_key_exists('ttbm_id', $values) ? $values['ttbm_id'] : 0;
				$ttbm_id = TTBM_Function::post_id_multi_language($ttbm_id);
				//echo '<pre>';print_r($values);echo '</pre>';die();
			if (get_post_type($ttbm_id) == TTBM_Function::get_cpt_name()) {
				$hotel_info = isset($values['ttbm_hotel_info']) ? $values['ttbm_hotel_info'] : [];
				$ticket_type = isset($values['ttbm_ticket_info']) ? $values['ttbm_ticket_info'] : [];
				$extra_service = isset($values['ttbm_extra_service_info']) ? $values['ttbm_extra_service_info'] : [];
				$user_info = isset($values['ttbm_user_info']) ? $values['ttbm_user_info'] : [];
				$date = isset($values['ttbm_date']) ? $values['ttbm_date'] : '';
				/* Derived from the schedule, not the cart: carts saved before the
				   end date was scoped to the date type still hold a stale value. */
				$end_date = TTBM_Function::get_travel_end_datetime($ttbm_id, $date);
					$data_format = TTBM_Global_Function::check_time_exit_date($date) ? 'full' : 'date';
					$start_date = TTBM_Global_Function::date_format($date, $data_format);
					$end_data_format = TTBM_Global_Function::check_time_exit_date($end_date) ? 'full' : 'date';
					$formatted_end_date = $end_date ? TTBM_Global_Function::date_format($end_date, $end_data_format) : '';
					$location = TTBM_Global_Function::get_post_info($ttbm_id, 'ttbm_location_name');
					$date_text = TTBM_Function::get_name() . ' ' . esc_html__('Date', 'tour-booking-manager');
					$end_date_text = TTBM_Function::get_name() . ' ' . esc_html__('End Date', 'tour-booking-manager');
					$location_text = TTBM_Function::get_name() . ' ' . esc_html__('Location', 'tour-booking-manager');
					$item->add_meta_data($date_text, $start_date);
					if ($formatted_end_date) {
						$item->add_meta_data($end_date_text, $formatted_end_date);
					}
					if (!empty($location) && TTBM_Global_Function::get_post_info($ttbm_id, 'ttbm_display_location', 'on') != 'off') {
						$item->add_meta_data($location_text, TTBM_Security::order_item_text($location));
					}
					if (is_array($ticket_type) && ! empty($ticket_type)) {
						if (is_array($hotel_info) && ! empty($hotel_info)) {
							$item->add_meta_data(esc_html__('Hotel Name', 'tour-booking-manager'), get_the_title($hotel_info['hotel_id']));
								$item->add_meta_data(esc_html__('Check In Date', 'tour-booking-manager'), $hotel_info['ttbm_checkin_date']);
								$item->add_meta_data(esc_html__('Check Out Date', 'tour-booking-manager'), $hotel_info['ttbm_checkout_date']);
							$item->add_meta_data(esc_html__('Duration ', 'tour-booking-manager'), $hotel_info['ttbm_hotel_num_of_day']);
						}
						foreach ($ticket_type as $ticket) {
							if (is_array($hotel_info) && ! empty($hotel_info)) {
								$item->add_meta_data(esc_html__('Room Name', 'tour-booking-manager'), TTBM_Security::order_item_text($ticket['ticket_name']));
							} else {
								$item->add_meta_data(TTBM_Function::ticket_name_text(), TTBM_Security::order_item_text($ticket['ticket_name']));
							}
							$item->add_meta_data(TTBM_Function::ticket_qty_text(), $ticket['ticket_qty']);
							if (is_array($hotel_info) && ! empty($hotel_info)) {
								$item->add_meta_data(TTBM_Function::ticket_price_text(), ' ( ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, $ticket['ticket_price'])) . ' x ' . esc_html($ticket['ticket_qty']) . 'x' . esc_html($hotel_info['ttbm_hotel_num_of_day']) . ') = ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, ($ticket['ticket_price'] * $ticket['ticket_qty'] * $hotel_info['ttbm_hotel_num_of_day']))));
							} else {
								$item->add_meta_data(TTBM_Function::ticket_price_text(), ' ( ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, $ticket['ticket_price'])) . ' x ' . esc_html($ticket['ticket_qty']) . ') = ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, ($ticket['ticket_price'] * $ticket['ticket_qty']))));
							}
						}
						if (sizeof($extra_service) > 0) {
							foreach ($extra_service as $service) {
								$item->add_meta_data(TTBM_Function::service_name_text(), TTBM_Security::order_item_text($service['service_name']));
								$item->add_meta_data(TTBM_Function::service_qty_text(), $service['service_qty']);
								$item->add_meta_data(TTBM_Function::service_price_text(), ' ( ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, $service['service_price'])) . ' x ' . esc_html($service['service_qty']) . ') = ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, ($service['service_price'] * $service['service_qty']))));
							}
						}
					}
					$item->add_meta_data('_ttbm_id', $ttbm_id);
					/*
					 * The raw, unformatted schedule values. The human-readable copies
					 * added above are localised display strings, so consumers that need
					 * to parse the date (emails, exports) need these. WooCommerce hides
					 * underscore-prefixed keys from the order table, so they stay internal.
					 */
					$item->add_meta_data('_ttbm_date', $date);
					$item->add_meta_data('_ttbm_end_date', $end_date);
					$item->add_meta_data('_ttbm_hotel_info', $hotel_info);
					$item->add_meta_data('_ttbm_ticket_info', $ticket_type);
					$item->add_meta_data('_ttbm_user_info', $user_info);
					$item->add_meta_data('_ttbm_service_info', $extra_service);
					do_action('ttbm_checkout_create_order_line_item', $item, $values);
				}
			}
			public function woocommerce_before_thankyou($order_id) {
				if (is_object($order_id)) {
					$order_id = $order_id->get_id();
				}
				if ($order_id) {
					// echo "<pre>";print_r($order);echo "</pre>";exit;
					// $order_id = $order->get_id();
					$order = wc_get_order($order_id);
					$order_status = $order->get_status();
					if ($order_status != 'failed') {
						$bookings = array();
						foreach ($order->get_items() as $item_id => $item) {
							if (!self::check_duplicate_order($order_id, $item_id)) {
								$ttbm_id = TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_id');
								$ttbm_id = TTBM_Function::post_id_multi_language($ttbm_id);
								if (get_post_type($ttbm_id) == TTBM_Function::get_cpt_name()) {
									$ticket = TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_ticket_info');
									$hotel = TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_hotel_info');
									$user = TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_user_info');
									$service = TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_service_info');
									$bookings[] = array(
										'ttbm_id' => $ttbm_id,
										'date' => (string) TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_date'),
										'ticket_info' => $ticket ? TTBM_Global_Function::data_sanitize($ticket) : [],
										'hotel_info' => $hotel ? TTBM_Global_Function::data_sanitize($hotel) : [],
										'user_info' => $user ? TTBM_Global_Function::data_sanitize($user) : [],
										'service_info' => $service ? TTBM_Global_Function::data_sanitize($service) : [],
									);
								}
							}
						}
						if ($bookings) {
							self::write_order_bookings($order_id, $bookings);
						}
					}
					do_action('ttbm_send_mail', $order_id);
					update_post_meta($order_id, 'ttbm_initial_email_send', 'yes');
				}
			}
			/**
			 * Write an order's booking rows. The cart was checked at checkout
			 * validation, but another order can take the same seats before this
			 * one is placed, so the seats are checked again and the rows written
			 * while holding the booking lock (TTBM_Function::acquire_booking_lock()).
			 * When the seats are gone the checkout is stopped before payment, the
			 * way WooCommerce stops it for its own stock (wc_reserve_stock_for_order()).
			 *
			 * @param int   $order_id
			 * @param array $bookings The order's tour lines (see woocommerce_before_thankyou()).
			 * @throws Exception When the seats are gone or the lock is busy, during a checkout that catches it.
			 */
			private static function write_order_bookings($order_id, array $bookings) {
				$lock = TTBM_Function::acquire_booking_lock();
				if (is_wp_error($lock)) {
					self::stop_checkout($lock);
				}
				try {
					if (!is_wp_error($lock)) {
						$lines = array();
						foreach ($bookings as $booking) {
							$lines[] = array(
								'tour_id' => $booking['ttbm_id'],
								'ticket_info' => $booking['ticket_info'],
								'hotel_info' => $booking['hotel_info'],
								'date' => $booking['date'],
							);
						}
						$errors = TTBM_Function::validate_booking_inventory($lines);
						if ($errors) {
							self::stop_checkout(reset($errors));
						}
					}
					foreach ($bookings as $booking) {
						self::add_billing_data($booking['ticket_info'], $booking['hotel_info'], $booking['user_info'], $booking['ttbm_id'], $order_id);
						self::add_extra_service_data($booking['service_info'], $booking['ttbm_id'], $order_id);
					}
				} finally {
					if (!is_wp_error($lock)) {
						TTBM_Function::release_booking_lock();
					}
				}
			}
			/**
			 * Stop the checkout that is placing this order, before payment. Both
			 * checkouts catch an exception thrown from their order-processed hook
			 * and show its message. Anywhere else nothing would catch it, so the
			 * booking goes ahead as it did before the re-check.
			 *
			 * @throws Exception
			 */
			private static function stop_checkout(WP_Error $error) {
				$message = $error->get_error_message();
				if (doing_action('woocommerce_store_api_checkout_order_processed') && class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
					throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException(esc_html($error->get_error_code()), esc_html($message), 409);
				}
				if (doing_action('woocommerce_store_api_checkout_order_processed') || (doing_action('woocommerce_checkout_order_processed') && defined('WOOCOMMERCE_CHECKOUT') && WOOCOMMERCE_CHECKOUT)) {
					throw new Exception(esc_html($message));
				}
			}
			public function order_status_changed($order_id) {
				$order = wc_get_order($order_id);
				$order_status = $order->get_status();
				foreach ($order->get_items() as $item_id => $item_values) {
					$tour_id = TTBM_Global_Function::get_order_item_meta($item_id, '_ttbm_id');
					$tour_id = TTBM_Function::post_id_multi_language($tour_id);
					if (get_post_type($tour_id) == TTBM_Function::get_cpt_name()) {
						if ($order->has_status('processing')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('pending')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('on-hold')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('completed')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('cancelled')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('refunded')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('failed')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
						if ($order->has_status('requested')) {
							do_action('ttbm_wc_order_status_change', $order_status, $tour_id, $order_id);
						}
					}
				}
			}
			//**************************//
		public function show_cart_item($cart_item, $ttbm_id) {
			$ticket_type = isset($cart_item['ttbm_ticket_info']) ? $cart_item['ttbm_ticket_info'] : [];
			$extra_service = isset($cart_item['ttbm_extra_service_info']) ? $cart_item['ttbm_extra_service_info'] : [];
			$tour_name = TTBM_Function::get_name();
			$location = TTBM_Global_Function::get_post_info($ttbm_id, 'ttbm_location_name');
			$date = isset($cart_item['ttbm_date']) ? $cart_item['ttbm_date'] : '';
			$end_date = TTBM_Function::get_travel_end_datetime($ttbm_id, $date);
			$data_format = TTBM_Global_Function::check_time_exit_date($date) ? 'full' : 'date';
			$end_data_format = TTBM_Global_Function::check_time_exit_date($end_date) ? 'full' : 'date';
			$hotel_info = isset($cart_item['ttbm_hotel_info']) ? $cart_item['ttbm_hotel_info'] : array();
				?>
                <div class="ttbm_style">
					<?php do_action('ttbm_before_cart_item_display', $cart_item, $ttbm_id); ?>
                    <div class="dLayout_xs bgTransparent marXsT">
                        <ul class="cart_list">
							<?php if (!empty($location) && TTBM_Global_Function::get_post_info($ttbm_id, 'ttbm_display_location', 'on') != 'off') { ?>
                                <li>
                                    <span class="fas fa-map-marker-alt"></span>&nbsp;
                                    <h6><?php echo esc_html($tour_name) . ' ' . esc_html__('Location', 'tour-booking-manager'); ?> :&nbsp;</h6>
                                    <span><?php echo esc_html($location); ?></span>
                                </li>
							<?php } ?>
							<?php if (is_array($hotel_info) && ! empty($hotel_info)) { ?>
                                <li>
                                    <span class="fas fa-hotel"></span>&nbsp;
                                    <h6><?php esc_html_e('Hotel Name', 'tour-booking-manager'); ?> :&nbsp;</h6>
                                    <span><?php echo esc_html(get_the_title($hotel_info['hotel_id'])); ?></span>
                                </li>
                                <li>
                                    <span class="far fa-calendar-check"></span>&nbsp;
                                    <h6><?php esc_html_e('Checkin Date : ', 'tour-booking-manager'); ?>&nbsp;</h6>
                                    <span><?php echo esc_html($hotel_info['ttbm_checkin_date']); ?></span>
                                </li>
                                <li>
                                    <span class="fas fa-calendar-times"></span>&nbsp;
                                    <h6><?php esc_html_e('Checkout Date : ', 'tour-booking-manager'); ?>&nbsp;</h6>
                                    <span><?php echo esc_html($hotel_info['ttbm_checkout_date']); ?></span>
                                </li>
                                <li>
                                    <span class="fas fa-stopwatch"></span>&nbsp;
                                    <h6><?php esc_html_e('Duration : ', 'tour-booking-manager'); ?>&nbsp;</h6>
                                    <span><?php echo esc_html($hotel_info['ttbm_hotel_num_of_day']); ?>&nbsp;<?php echo esc_html__('Days', 'tour-booking-manager'); ?></span>
                                </li>
							<?php } else { ?>
                                <li>
                                    <span class="far fa-calendar-alt"></span>&nbsp;&nbsp;
                                    <h6><?php echo esc_html($tour_name . ' ' . esc_html__('Date', 'tour-booking-manager')); ?> :&nbsp;</h6>
                                    <span><?php echo esc_html(TTBM_Global_Function::date_format($date, $data_format)); ?></span>
                                </li>
								<?php if ($end_date) { ?>
                                <li>
                                    <span class="far fa-calendar-alt"></span>&nbsp;&nbsp;
                                    <h6><?php echo esc_html($tour_name . ' ' . esc_html__('End Date', 'tour-booking-manager')); ?> :&nbsp;</h6>
                                    <span><?php echo esc_html(TTBM_Global_Function::date_format($end_date, $end_data_format)); ?></span>
                                </li>
								<?php } ?>
							<?php } ?>
                        </ul>
                    </div>
					<?php if (is_array($ticket_type) && ! empty($ticket_type)) { ?>
                        <h5 class="mb_xs">
							<?php if (is_array($hotel_info) && ! empty($hotel_info)) { ?>
								<?php esc_html_e('Room List ', 'tour-booking-manager'); ?>
							<?php } else { ?>
								<?php esc_html_e('Ticket List ', 'tour-booking-manager'); ?>
							<?php } ?>
                        </h5>
						<?php foreach ($ticket_type as $ticket) { ?>
                            <div class="dLayout_xs">
                                <ul class="cart_list">
									<?php if (is_array($hotel_info) && ! empty($hotel_info)) { ?>
                                        <li>
                                            <h6><?php esc_html_e('Room Name', 'tour-booking-manager'); ?> :&nbsp;</h6>
                                            <span>&nbsp; <?php echo esc_html($ticket['ticket_name']); ?></span>
                                        </li>
                                        <li>
                                            <h6><?php echo esc_html(TTBM_Function::ticket_qty_text()); ?> :&nbsp;</h6>
                                            <span><?php echo esc_html($ticket['ticket_qty']); ?></span>
                                        </li>
                                        <li>
                                            <h6><?php echo esc_html(TTBM_Function::ticket_price_text()); ?> :&nbsp;</h6>
                                            <span><?php echo ' ( ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, $ticket['ticket_price'])) . ' x ' . esc_html($ticket['ticket_qty']) . ' x ' . esc_html($hotel_info['ttbm_hotel_num_of_day']) . ') = ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, ($ticket['ticket_price'] * $ticket['ticket_qty'] * $hotel_info['ttbm_hotel_num_of_day']))); ?></span>
                                        </li>
									<?php } else {
										?>
                                        <li>
                                            <h6><?php echo esc_html(TTBM_Function::ticket_name_text()); ?> :&nbsp;</h6>
                                            <span><?php echo esc_html($ticket['ticket_name']); ?></span>
                                        </li>
                                        <li>
                                            <h6><?php echo esc_html(TTBM_Function::ticket_qty_text()); ?> :&nbsp;</h6>
                                            <span><?php echo esc_html($ticket['ticket_qty']); ?></span>
                                        </li>
                                        <li>
                                            <h6><?php echo esc_html(TTBM_Function::ticket_price_text()); ?> :&nbsp;</h6>
                                            <span><?php echo ' ( ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, $ticket['ticket_price'])) . ' x ' . esc_html($ticket['ticket_qty']) . ') = ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, ($ticket['ticket_price'] * $ticket['ticket_qty']))); ?></span>
                                        </li>
									<?php } ?>
                                </ul>
                            </div>
						<?php } ?>
					<?php } ?>

					<?php if (sizeof($extra_service) > 0) { ?>
                        <h5 class="mb_xs"><?php esc_html_e('Extra Services', 'tour-booking-manager'); ?></h5>
						<?php foreach ($extra_service as $service) { ?>
                            <div class="dLayout_xs">
                                <ul class="cart_list">
                                    <li>
                                        <h6><?php echo esc_html(TTBM_Function::service_name_text()); ?> :&nbsp;</h6>
                                        <span><?php echo esc_html($service['service_name']); ?></span>
                                    </li>
                                    <li>
                                        <h6><?php echo esc_html(TTBM_Function::service_qty_text()); ?> :&nbsp;</h6>
                                        <span><?php echo esc_html($service['service_qty']); ?></span>
                                    </li>
                                    <li>
                                        <h6><?php echo esc_html(TTBM_Function::service_price_text()); ?> :&nbsp;</h6>
                                        <span><?php echo ' ( ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, $service['service_price'])) . ' x ' . esc_html($service['service_qty']) . ') = ' . wp_kses_post(TTBM_Global_Function::wc_price($ttbm_id, ($service['service_price'] * $service['service_qty']))); ?></span>
                                    </li>
                                </ul>
                            </div>
						<?php } ?>
					<?php } ?>
					<?php do_action('ttbm_after_cart_item_display', $cart_item, $ttbm_id); ?>
                </div>
				<?php
			}
			public function wc_order_status_change($order_status, $tour_id, $order_id) {
				$args = array(
					'post_type' => 'ttbm_booking',
					'posts_per_page' => -1,
					'meta_query' => array(
						'relation' => 'AND',
						array(
							array(
								'key' => 'ttbm_id',
								'value' => $tour_id,
								'compare' => '='
							),
							array(
								'key' => 'ttbm_order_id',
								'value' => $order_id,
								'compare' => '='
							)
						)
					)
				);
				$loop = new WP_Query($args);
				foreach ($loop->posts as $user) {
					$user_id = $user->ID;
					update_post_meta($user_id, 'ttbm_order_status', $order_status);
				}
				$args = array(
					'post_type' => 'ttbm_service_booking',
					'posts_per_page' => -1,
					'meta_query' => array(
						'relation' => 'AND',
						array(
							array(
								'key' => 'ttbm_id',
								'value' => $tour_id,
								'compare' => '='
							),
							array(
								'key' => 'ttbm_order_id',
								'value' => $order_id,
								'compare' => '='
							)
						)
					)
				);
				$loop = new WP_Query($args);
				foreach ($loop->posts as $user) {
					$user_id = $user->ID;
					update_post_meta($user_id, 'ttbm_order_status', $order_status);
				}
			}
			//**********************//
			public static function add_extra_service_data($service_info, $ttbm_id, $order_id): array {
				$order = wc_get_order($order_id);
				$order_meta = get_post_meta($order_id);
				$order_status = $order->get_status();
				$payment_method = $order_meta['_payment_method_title'][0] ?? '';
				//$user_id = $order_meta['_customer_user'][0] ?? '';
				$user_id = $order->get_user_id() ?? '';
				$zdata = [];
				if (is_array($service_info) && sizeof($service_info) > 0) {
					foreach ($service_info as $key => $_ticket) {
						$zdata[$key]['ttbm_service_name'] = $_ticket['service_name'];
						$zdata[$key]['ttbm_service_price'] = $_ticket['service_price'];
						$zdata[$key]['ttbm_service_total_price'] = ($_ticket['service_price'] * $_ticket['service_qty']);
						$zdata[$key]['ttbm_date'] = $_ticket['ttbm_date'];
						$zdata[$key]['ttbm_service_qty'] = $_ticket['service_qty'];
						$zdata[$key]['ttbm_id'] = $ttbm_id;
						$zdata[$key]['ttbm_order_id'] = $order_id;
						$zdata[$key]['ttbm_order_status'] = $order_status;
						$zdata[$key]['ttbm_payment_method'] = $payment_method;
						$zdata[$key]['ttbm_user_id'] = $user_id;
						self::add_cpt_data('ttbm_service_booking', '#' . $order_id . $zdata[$key]['ttbm_service_name'], $zdata[$key]);
					}
				}
				return $zdata;
			}

            public static function ttbm_hotel_booking_info_with_travel( $ticket_info, $hotel_info, $order_id ){
                $order = wc_get_order($order_id);
                $order_status = $order->get_status();
                // The title, as the hotel-only checkout stores it (TTBM_Hotel_Booking).
                $payment_method = $order->get_payment_method_title();
                $user_id = $order->get_user_id() ?? '';
                $billing_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
                $billing_email = $order->get_billing_email();
                $billing_phone = $order->get_billing_phone();
                $billing_address = $order->get_billing_address_1() . ' ' . $order->get_billing_address_2();
                $hotel_id = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['hotel_id'] : 0;
                $checkin_date = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['ttbm_checkin_date'] : '';
                $checkout_date = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['ttbm_checkout_date'] : '';
                $num_of_day = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['ttbm_hotel_num_of_day'] : 1;
                $order_created_date = $order->get_date_created()->date('Y-m-d H:i:s');;
                $order_title = 'Hotel Booking #' . $order_id;
                $order_description = '';
                $hotel_title = get_the_title($hotel_id);
                $hotel_booking_status = 'In Progress';
                $custom_order_id = wp_insert_post(array(
                    'post_title' => $order_title,
                    'post_type' => 'ttbm_hotel_booking',
                    'post_status' => 'publish',
                    'post_author' => 1,
                ));
                // Rooms x nights, as charged per ticket row in add_billing_data().
                $price = 0;
                foreach ((array) $ticket_info as $room) {
                    $price += (float) ($room['price'] ?? 0) * (int) ($room['quantity'] ?? 0) * (int) $num_of_day;
                }

                if ($custom_order_id) {
                    // Store meta data in the custom post
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_order_id', $order_id);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_date', $order_created_date);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_status', $order_status);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_customer_id', $user_id);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_customer_name', $billing_name);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_customer_email', $billing_email);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_room_info', $ticket_info);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_checkin_date', $checkin_date);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_checkout_date', $checkout_date);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_status', $hotel_booking_status);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_days', $num_of_day);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_price', $price);
                    update_post_meta($custom_order_id, '_ttbm_hotel_id', $hotel_id);
                    update_post_meta($custom_order_id, '_ttbm_hotel_title', $hotel_title);
                    update_post_meta($custom_order_id, '_ttbm_hotel_booking_payment_method', $payment_method);
                }

            }

			public static function add_billing_data($ticket_info, $hotel_info, $user_info, $ttbm_id, $order_id) {
				$order = wc_get_order($order_id);
				$order_status = $order->get_status();
				$payment_method = $order->get_payment_method();
				$user_id = $order->get_user_id() ?? '';
				$billing_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
				$billing_email = $order->get_billing_email();
				$billing_phone = $order->get_billing_phone();
				$billing_address = $order->get_billing_address_1() . ' ' . $order->get_billing_address_2();
				$hotel_id = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['hotel_id'] : 0;
				$checkin_date = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['ttbm_checkin_date'] : '';
				$checkout_date = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['ttbm_checkout_date'] : '';
				$num_of_day = is_array($hotel_info) && ! empty($hotel_info) ? $hotel_info['ttbm_hotel_num_of_day'] : 1;
                $order_description = [];

				if (is_array($ticket_info) && sizeof($ticket_info) > 0) {

					$count = 0;
					foreach ($ticket_info as $_ticket) {
						//$qty = apply_filters('ttbm_group_ticket_qty_actual', $_ticket['ticket_qty'],$ttbm_id,$_ticket['ticket_name']);
						$qty = $_ticket['ticket_qty'];
						for ($key = 0; $key < $qty; $key++) {
							$group_attendee_id = '';
							$group_count = 0;
							$actual_qty = apply_filters('ttbm_group_ticket_qty_actual', 1, $ttbm_id, $_ticket['ticket_name']);
							for ($j = 0; $j < $actual_qty; $j++) {
								$group_id = $actual_qty > 1 ? 'on' : '';
								if ($group_count > 0) {
									$current_group_id = TTBM_Global_Function::get_post_info($group_attendee_id, 'ttbm_group_id');
									$group_id = ($current_group_id && $current_group_id != 'on') ? $current_group_id : $group_attendee_id;
								}
								$zdata[$count]['ttbm_ticket_name'] = $_ticket['ticket_name'];
								$zdata[$count]['ttbm_ticket_price'] = $_ticket['ticket_price'] * $num_of_day;
								$zdata[$count]['ttbm_ticket_total_price'] = ($_ticket['ticket_price'] * $qty) * $num_of_day;
								$zdata[$count]['ttbm_date'] = isset($_ticket['ttbm_date']) ? $_ticket['ttbm_date'] : '';
								$zdata[$count]['ttbm_ticket_qty'] = $_ticket['ticket_qty'];
								$zdata[$count]['ttbm_group_id'] = $group_id;
								$zdata[$count]['ttbm_hotel_id'] = $hotel_id;
								$zdata[$count]['ttbm_checkin_date'] = $checkin_date;
								$zdata[$count]['ttbm_checkout_date'] = $checkout_date;
								$zdata[$count]['ttbm_hotel_num_of_day'] = $num_of_day;
								$zdata[$count]['ttbm_id'] = $ttbm_id;
								$zdata[$count]['ttbm_order_id'] = $order_id;
								$zdata[$count]['ttbm_order_status'] = $order_status;
								$zdata[$count]['ttbm_payment_method'] = $payment_method;
								$zdata[$count]['ttbm_user_id'] = $user_id;
								$zdata[$count]['ttbm_billing_name'] = $billing_name;
								$zdata[$count]['ttbm_billing_email'] = $billing_email;
								$zdata[$count]['ttbm_billing_phone'] = $billing_phone;
								$zdata[$count]['ttbm_billing_address'] = $billing_address;
								$user_data = apply_filters('ttbm_user_booking_data_arr', $zdata[$count], $count, $user_info, $ttbm_id);
								$group_attendee_id = self::add_cpt_data('ttbm_booking', $user_data['ttbm_billing_name'], $user_data);
								$count++;
								$group_count++;
							}
						}

//                        $key = str_replace(' ', '', $_ticket['ticket_name']);
                        $room_name_key = preg_replace('/[^A-Za-z0-9]/', '', $_ticket['ticket_name'] );
                        // Non-Latin names reduce to "" and would overwrite each other.
                        $room_name_key = $room_name_key !== '' ? $room_name_key : (string) $_ticket['ticket_name'];
                        $order_description[$room_name_key] = [
                            'quantity' => (int) $_ticket['ticket_qty'],
                            'price'    => (float) $_ticket['ticket_price'],
                            // The key above is empty for non-Latin names; room counting matches on this.
                            'name'     => (string) $_ticket['ticket_name'],
                        ];
					}

                    // Only a tour booked with a hotel is a hotel booking. Every other tour
                    // order used to be logged too, with no hotel and no dates, and showed
                    // in Hotel Manager > Bookings as "January 1, 1970".
                    if ($hotel_id > 0) {
                        self::ttbm_hotel_booking_info_with_travel( $order_description, $hotel_info, $order_id );
                    }
				}
			}
			public static function cart_ticket_info($tour_id) {
				$ticket_info = [];
				if (isset($_POST['ttbm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce')) {
					$start_date = isset($_POST['ttbm_start_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_start_date'])) : '';
					$hotel_id = isset($_POST['ttbm_tour_hotel_list']) ? sanitize_text_field(wp_unslash($_POST['ttbm_tour_hotel_list'])) : 0;
					$names = isset($_POST['ticket_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ticket_name'])) : [];
					$qty = isset($_POST['ticket_qty']) ? array_map('absint', wp_unslash((array) $_POST['ticket_qty'])) : [];
					$max_qty = isset($_POST['ticket_max_qty']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ticket_max_qty'])) : [];
					if (!empty($names)) {
						for ($i = 0; $i < count($names); $i++) {
							if (isset($qty[$i]) && $qty[$i] > 0) {
								$name = $names[$i] ?? '';
								$ticket_info[$i]['ticket_name'] = $name;
								$ticket_price = self::normalize_price(TTBM_Function::get_price_by_name($name, $tour_id, $hotel_id, $qty[$i], $start_date));
								if (null === $ticket_price) {
									continue;
								}
								$ticket_info[$i]['ticket_price'] = $ticket_price;
								$ticket_info[$i]['ticket_qty'] = $qty[$i];
								$ticket_info[$i]['qroup_qty'] = apply_filters('ttbm_group_actual_qty', 1, $tour_id, $name);
								$ticket_info[$i]['ttbm_max_qty'] = $max_qty[$i] ?? '';
								$ticket_info[$i]['ttbm_date'] = $start_date ?? '';
							}
						}
					}
				}
				return apply_filters('ttbm_cart_ticket_info_data_prepare', $ticket_info, $tour_id);
			}
			public static function cart_hotel_info(): array {
				$hotel_info = array();
				if (isset($_POST['ttbm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce')) {
					$hotel_id = isset($_POST['ttbm_tour_hotel_list']) ? sanitize_text_field(wp_unslash($_POST['ttbm_tour_hotel_list'])) : 0;
					if ($hotel_id > 0) {
						$hotel_info['hotel_id'] = $hotel_id;
						$hotel_info['ttbm_checkin_date'] = isset($_POST['ttbm_checkin_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_checkin_date'])) : '';
						$hotel_info['ttbm_checkout_date'] = isset($_POST['ttbm_checkout_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_checkout_date'])) : '';
						$dates = TTBM_Global_Function::parse_date_range_string($hotel_info['ttbm_checkin_date'] . ' - ' . $hotel_info['ttbm_checkout_date']);
						if (!$dates || strtotime($dates[1]) <= strtotime($dates[0])) {
							return array();
						}
						$hotel_info['ttbm_checkin_date'] = $dates[0];
						$hotel_info['ttbm_checkout_date'] = $dates[1];
						$hotel_info['ttbm_hotel_num_of_day'] = (int) date_create($dates[0])->diff(date_create($dates[1]))->days;
					}
				}
				return $hotel_info;
			}
			public static function cart_extra_service_info($tour_id): array {
				$extra_service = array();
				if (isset($_POST['ttbm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce')) {
					$start_date = isset($_POST['ttbm_start_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_start_date'])) : '';
					$service_name = isset($_POST['service_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['service_name'])) : [];
					$service_qty = isset($_POST['service_qty']) ? array_map('absint', wp_unslash((array) $_POST['service_qty'])) : [];
					$extra_service = array();
					if (sizeof($service_name) > 0) {
						for ($i = 0; $i < count($service_name); $i++) {
							$requested_qty = isset($service_qty[$i]) ? absint($service_qty[$i]) : 0;
							if ($requested_qty > 0) {
								$name = $service_name[$i] ?? '';
								$available = TTBM_Function::get_extra_service_available($tour_id, $start_date, $name);
								if ($available < 1) {
									continue;
								}
								if ($requested_qty > $available) {
									$requested_qty = $available;
								}
								$extra_service[$i]['service_name'] = $name;
								$service_price = self::normalize_price(TTBM_Function::get_extra_service_price_by_name($tour_id, $name));
								if (null === $service_price) {
									continue;
								}
								$extra_service[$i]['service_price'] = $service_price;
								$extra_service[$i]['service_qty'] = $requested_qty;
								$extra_service[$i]['ttbm_date'] = $start_date ?? '';
							}
						}
					}
				}
				return $extra_service;
			}
			/**
			 * Seat filters (Shared Quantity, Time-wise Stock) trim a request down
			 * to what is still free -- a stale page, a race for the last seats.
			 * Cap each submitted quantity to what cart_ticket_info() kept, or the
			 * customer is charged for tickets they will not get.
			 */
			private static function cap_qty_to_ticket_info(array $names, array $qty, array $ticket_info): array {
				$kept = array();
				foreach ($ticket_info as $ticket) {
					$name = isset($ticket['ticket_name']) ? (string) $ticket['ticket_name'] : '';
					$kept[$name] = ($kept[$name] ?? 0) + absint($ticket['ticket_qty'] ?? 0);
				}
				foreach ($names as $i => $name) {
					$allowed = min(absint($qty[$i] ?? 0), $kept[$name] ?? 0);
					$qty[$i] = $allowed;
					if (isset($kept[$name])) {
						$kept[$name] -= $allowed;
					}
				}
				return $qty;
			}
			public static function get_cart_total_price($tour_id, $ticket_info = null) {
				$total_price = 0;
				$total_qty = 0;
				if (isset($_POST['ttbm_form_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_form_nonce'])), 'ttbm_form_nonce')) {
					$names = isset($_POST['ticket_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ticket_name'])) : [];
					$qty = isset($_POST['ticket_qty']) ? array_map('absint', wp_unslash((array) $_POST['ticket_qty'])) : [];
					if (is_array($ticket_info)) {
						$qty = self::cap_qty_to_ticket_info($names, $qty, $ticket_info);
					}
					$hotel_id = isset($_POST['ttbm_tour_hotel_list']) ? sanitize_text_field(wp_unslash($_POST['ttbm_tour_hotel_list'])) : 0;
					$start_date = isset($_POST['ttbm_start_date']) ? sanitize_text_field(wp_unslash($_POST['ttbm_start_date'])) : '';
					$hotel_info = self::cart_hotel_info();
					$ttbm_hotel_num_of_day = !empty($hotel_info['ttbm_hotel_num_of_day']) ? $hotel_info['ttbm_hotel_num_of_day'] : 1;
					if (sizeof($names) > 0) {
						foreach ($names as $i => $name) {
							if (isset($qty[$i]) && $qty[$i] > 0) {
								$ticket_price = self::normalize_price(TTBM_Function::get_price_by_name($name, $tour_id, $hotel_id, $qty[$i], $start_date));
								if (null === $ticket_price) {
									continue;
								}
								$total_qty = $total_qty + $qty[$i];
								$price = $ticket_price * $qty[$i];
								if ($hotel_id > 0) {
									$price = $price * $ttbm_hotel_num_of_day;
								}
								$total_price = $total_price + $price;
							}
						}
                        if($total_qty>0){
                            $total_price=apply_filters('ttbm_total_price_filter',$total_price,$tour_id,$total_qty);
                        }
					}
					$service_name = isset($_POST['service_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['service_name'])) : [];
					$service_qty = isset($_POST['service_qty']) ? array_map('absint', wp_unslash((array) $_POST['service_qty'])) : [];
					if (sizeof($service_name) > 0) {
						for ($i = 0; $i < count($service_name); $i++) {
							$requested_qty = isset($service_qty[$i]) ? absint($service_qty[$i]) : 0;
							if ($requested_qty > 0) {
								$name = $service_name[$i] ?? '';
								$available = TTBM_Function::get_extra_service_available($tour_id, $start_date, $name);
								if ($available < 1) {
									continue;
								}
								if ($requested_qty > $available) {
									$requested_qty = $available;
								}
								$service_price = self::normalize_price(TTBM_Function::get_extra_service_price_by_name($tour_id, $name));
								if (null === $service_price) {
									continue;
								}
								$price = $service_price * $requested_qty;
								$total_price = $total_price + $price;
							}
						}
					}
				}
				return $total_price;
			}
			public static function add_cpt_data($cpt_name, $title, $meta_data = array(), $status = 'publish', $cat = array()) {
				$new_post = array(
					'post_title' => $title,
					'post_content' => '',
					'post_category' => $cat,
					'tags_input' => array(),
					'post_status' => $status,
					'post_type' => $cpt_name
				);
				//wp_reset_postdata();
				$post_id = wp_insert_post($new_post);
				if (sizeof($meta_data) > 0) {
					foreach ($meta_data as $key => $value) {
						update_post_meta($post_id, $key, $value);
					}
				}
				if ($cpt_name == 'ttbm_booking') {
					$ttbm_pin = $meta_data['ttbm_user_id'] . $meta_data['ttbm_order_id'] . $meta_data['ttbm_id'] . $post_id;
					update_post_meta($post_id, 'ttbm_pin', $ttbm_pin);
				}
				wp_reset_postdata();
				return $post_id;
			}
			public static function check_duplicate_order($order_id, $ttbm_id) {
				$args = array(
					'post_type' => 'ttbm_booking',
					'meta_query' => array(
						'relation' => 'AND',
						array(
							'key' => 'ttbm_order_id',
							'value' => $order_id,
							'compare' => '=',
						),
						array(
							'key' => 'ttbm_id',
							'value' => $ttbm_id,
							'compare' => '=',
						),
					),
				);
				$query = new WP_Query($args);
				if ($query->have_posts()) {
					return true;
				} else {
					return false;
				}
			}
		}
		new TTBM_Woocommerce();
	}
