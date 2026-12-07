<?php
/**
 * wp eval-file /absolute/path/to/tests/booking-inventory-and-date-rules.php
 * Run with WooCommerce and Tour Free active. With Tour PRO active the PRO copy
 * of the custom checkout is exercised; run once more with
 * --skip-plugins=tour-booking-manager-pro for the free copy.
 * Fixtures are removed even when an assertion fails.
 *
 * Regression coverage for five booking-integrity defects:
 * - departures are checked on the server against the schedule (window, off
 *   days and dates, registration end, stop-sale hours, time slots);
 * - a date-only or off-slot request cannot bypass a time slot's stock;
 * - hotel rooms are capped in the tour + hotel channel, rooms sold through the
 *   custom checkout are counted, and a booking record stops holding rooms once
 *   its order is cancelled, refunded, trashed or deleted;
 * - cancelling, trashing or deleting an order releases its seats;
 * - only store managers can make a ticket or a room free.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}

$checks = 0;
$failures = array();
$posts = array();
$orders = array();
$users = array();
$tours = array();
$hotels = array();
$saved_post = $_POST;
$saved_get = $_GET;
$saved_request = $_REQUEST;
$saved_user = get_current_user_id();
if (function_exists('wc_load_cart') && function_exists('WC') && !WC()->cart) {
	wc_load_cart();
}
$saved_cart = (function_exists('WC') && WC()->cart) ? WC()->cart->cart_contents : array();
$assert = static function ($condition, $message) use (&$checks, &$failures) {
	$checks++;
	if (!$condition) {
		$failures[] = $message;
		WP_CLI::log('FAIL ' . $message);
	}
};
$make_post = static function ($type, $meta = array(), $args = array()) use (&$posts) {
	$id = wp_insert_post(array_merge(array('post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Inventory regression fixture'), $args));
	$posts[] = $id;
	foreach ($meta as $key => $value) {
		update_post_meta($id, $key, $value);
	}
	return $id;
};
$day = static function ($offset) {
	return gmdate('Y-m-d', strtotime(current_time('Y-m-d') . ' ' . $offset));
};
$stop_hours = 0;
$settings = get_option('ttbm_basic_gen_settings');
$settings_filter = static function () use ($settings, &$stop_hours) {
	$value = is_array($settings) ? $settings : array();
	$value['ttbm_set_book_status'] = array('processing', 'completed');
	$value['ttbm_ticket_expire_time'] = $stop_hours;
	return $value;
};
add_filter('pre_option_ttbm_basic_gen_settings', $settings_filter);
add_filter('pre_wp_mail', '__return_false');
$redirect_guard = static function () {
	throw new RuntimeException('ttbm_test_redirect');
};
$ticket = static function ($date, $qty = 1, $name = 'Adult') {
	return array('ticket_name' => $name, 'ticket_qty' => $qty, 'ticket_price' => 20, 'ttbm_date' => $date);
};
$accepts = static function ($tour, $date, $qty = 1) use ($ticket) {
	TTBM_Function::flush_request_cache();
	return true === TTBM_Function::validate_ticket_availability($tour, array($ticket($date, $qty)));
};
$rejects = static function ($tour, $date, $qty = 1) use ($ticket) {
	TTBM_Function::flush_request_cache();
	return is_wp_error(TTBM_Function::validate_ticket_availability($tour, array($ticket($date, $qty))));
};
$repeated = static function ($extra = array()) use ($day) {
	return array_merge(array(
		'ttbm_travel_type' => 'repeated',
		'ttbm_travel_repeated_start_date' => $day('+1 day'),
		'ttbm_travel_repeated_end_date' => $day('+30 days'),
		'ttbm_travel_repeated_after' => 1,
		'mep_disable_ticket_time' => 'yes',
		'mep_ticket_times_global' => array(
			array('mep_ticket_time_name' => 'Morning', 'mep_ticket_time' => '10:00'),
			array('mep_ticket_time_name' => 'Afternoon', 'mep_ticket_time' => '14:00'),
		),
		'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 10, 'ticket_type_price' => 20)),
	), $extra);
};
$hidden_product = static function ($linked_id) use (&$posts) {
	$product = new WC_Product_Simple();
	$product->set_name('Inventory regression hidden product');
	$product->set_status('publish');
	$product->set_regular_price(0);
	$product->save();
	$posts[] = $product->get_id();
	update_post_meta($product->get_id(), 'link_ttbm_id', $linked_id);
	update_post_meta($linked_id, 'link_wc_product', $product->get_id());
	return $product;
};
$make_order = static function ($status) use (&$orders) {
	$order = wc_create_order();
	$order->set_billing_email('inventory-guest@example.invalid');
	$order->set_status($status);
	$order->save();
	$orders[] = $order->get_id();
	return $order;
};
// Puts an order's booking rows out of the seat count, so a scenario that failed
// to release them cannot make the next one fail for the wrong reason.
$reset_rows = static function ($order_id) {
	foreach (get_posts(array('post_type' => array('ttbm_booking', 'ttbm_service_booking'), 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => 'ttbm_order_id', 'meta_value' => $order_id)) as $row_id) {
		update_post_meta($row_id, 'ttbm_order_status', 'cancelled');
	}
	TTBM_Function::flush_request_cache();
};
$woocommerce = (new ReflectionClass('TTBM_Woocommerce'))->newInstanceWithoutConstructor();
$checkout = TTBM_Custom_Checkout::instance();
$process = new ReflectionMethod('TTBM_Custom_Checkout', 'process_booking');
$process->setAccessible(true);
TTBM_Payment_Gateway_Manager::get_instance(); // Loads the gateway classes.
$offline = new class extends TTBM_Abstract_Payment_Gateway {
	protected function init_gateway() { $this->id = 'offline'; $this->title = 'Fixture'; }
	public function is_enabled() { return true; }
	public function process_payment($data) { return true; }
	public function verify_payment($id) { return false; }
};
TTBM_Payment_Gateway_Manager::get_instance()->register_gateway($offline);
$book = static function ($tour, $date, $qty, $extra = array()) use ($process, $checkout) {
	wp_set_current_user(0);
	$_POST = array_merge(array(
		'ticket_name' => array('Adult'),
		'ticket_qty' => array((string) $qty),
		'ttbm_billing_name' => 'Inventory Guest',
		'ttbm_billing_email' => 'inventory-guest@example.invalid',
		'ttbm_billing_phone' => '123',
		'ttbm_start_date' => $date,
		'ttbm_payment_method' => 'offline',
	), $extra);
	TTBM_Function::flush_request_cache();
	return $process->invoke($checkout, $tour);
};

try {
	$cpt = TTBM_Function::get_cpt_name();

	/* ---------------- Date rules are enforced on the server ---------------- */
	$off_day = strtolower(gmdate('D', strtotime($day('+3 days'))));
	$slot_tour = $make_post($cpt, $repeated(array(
		'ttbm_enable_off_schedule' => 'yes',
		'mep_ticket_offdays' => array($off_day),
		'mep_ticket_off_dates' => array(array('mep_ticket_off_date' => $day('+5 days'))),
	)));
	$tours[] = $slot_tour;
	$assert($accepts($slot_tour, $day('+4 days') . ' 10:00'), 'A scheduled departure is accepted');
	$assert($accepts($slot_tour, $day('+4 days') . ' 14:00'), 'The second slot of a day is accepted');
	$assert($accepts($slot_tour, $day('+1 day') . ' 10:00'), 'Tomorrow is accepted without stop-sale hours');
	$assert($rejects($slot_tour, $day('-1 day') . ' 10:00'), 'A past date is rejected');
	$assert($rejects($slot_tour, $day('+45 days') . ' 10:00'), 'A date after the repeat window is rejected');
	$assert($rejects($slot_tour, $day('+3 days') . ' 10:00'), 'An off day is rejected');
	$assert($rejects($slot_tour, $day('+5 days') . ' 10:00'), 'An off date is rejected');
	$assert($rejects($slot_tour, $day('+4 days') . ' 11:00'), 'A time that is not a slot is rejected');
	$assert($rejects($slot_tour, $day('+4 days')), 'A date without a time is rejected when the day has slots');
	$assert($rejects($slot_tour, 'not-a-date'), 'A garbage date is rejected');
	$stop_hours = 48;
	$assert($rejects($slot_tour, $day('+1 day') . ' 10:00'), 'A departure inside the stop-sale window is rejected');
	$assert($accepts($slot_tour, $day('+4 days') . ' 10:00'), 'A departure outside the stop-sale window is still accepted');
	$stop_hours = 0;

	$fixed_tour = $make_post($cpt, array(
		'ttbm_travel_type' => 'fixed',
		'ttbm_travel_start_date' => $day('+10 days'),
		'ttbm_travel_end_date' => $day('+12 days'),
		'ttbm_travel_reg_end_date' => $day('-1 day'),
		'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 10, 'ticket_type_price' => 20)),
	));
	$tours[] = $fixed_tour;
	$assert($rejects($fixed_tour, $day('+10 days')), 'A fixed tour is rejected after its registration end date');
	update_post_meta($fixed_tour, 'ttbm_travel_reg_end_date', $day('+8 days'));
	$assert($accepts($fixed_tour, $day('+10 days')), 'A fixed tour is accepted before its registration end date');
	$assert($rejects($fixed_tour, $day('+11 days')), 'A fixed tour is rejected on a day it does not depart');

	$particular_tour = $make_post($cpt, array(
		'ttbm_travel_type' => 'particular',
		'ttbm_particular_dates' => array(array('ttbm_particular_start_date' => $day('+6 days'), 'ttbm_particular_start_time' => '09:30')),
		'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 10, 'ticket_type_price' => 20)),
	));
	$tours[] = $particular_tour;
	$assert($accepts($particular_tour, $day('+6 days') . ' 09:30'), 'A particular date at its time is accepted');
	$assert($rejects($particular_tour, $day('+7 days') . ' 09:30'), 'A date that is not one of the particular dates is rejected');
	$assert($rejects($particular_tour, $day('+6 days') . ' 10:30'), 'A particular date at another time is rejected');

	/* The date the booking form itself posts must pass the server check. */
	$form_date = static function ($tour, $date = '') {
		TTBM_Function::flush_request_cache();
		ob_start();
		do_action('ttbm_booking_panel', $tour, $date, '');
		$html = ob_get_clean();
		return preg_match("/name='ttbm_start_date'[^>]*value='([^']*)'/", $html, $match) ? $match[1] : null;
	};
	$form_tours = array(
		'repeated tour with slots' => array($slot_tour, ''),
		'repeated tour, later date picked' => array($slot_tour, $day('+4 days')),
		'repeated tour, second slot picked' => array($slot_tour, $day('+4 days') . ' 14:00'),
		'particular date with a time' => array($particular_tour, ''),
		'fixed tour' => array($fixed_tour, ''),
		'particular date without a time' => array($make_post($cpt, array(
			'ttbm_travel_type' => 'particular',
			'ttbm_particular_dates' => array(array('ttbm_particular_start_date' => $day('+8 days'), 'ttbm_particular_start_time' => '')),
			'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 10, 'ticket_type_price' => 20)),
		)), ''),
		'fixed tour with a start time' => array($make_post($cpt, array(
			'ttbm_travel_type' => 'fixed',
			'ttbm_travel_start_date' => $day('+9 days'),
			'ttbm_travel_start_time' => '08:00',
			'ttbm_travel_reg_end_date' => $day('+7 days'),
			'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 10, 'ticket_type_price' => 20)),
		)), ''),
		'repeated tour without slots' => array($make_post($cpt, $repeated(array('mep_disable_ticket_time' => 'no', 'mep_ticket_times_global' => array()))), ''),
		'repeated tour without slots but a start time' => array($make_post($cpt, $repeated(array('mep_disable_ticket_time' => 'no', 'ttbm_travel_start_time' => '09:00'))), ''),
	);
	foreach ($form_tours as $label => $form_tour) {
		$tours[] = $form_tour[0];
		$posted = $form_date($form_tour[0], $form_tour[1]);
		$assert(is_string($posted) && '' !== $posted && $accepts($form_tour[0], $posted), "The booking form's own date is accepted: $label (" . var_export($posted, true) . ')');
	}

	$slot_product = $hidden_product($slot_tour);
	$_POST = array('ttbm_form_nonce' => wp_create_nonce('ttbm_form_nonce'), 'ttbm_id' => $slot_tour, 'ticket_name' => array('Adult'), 'ticket_qty' => array(1), 'ttbm_start_date' => $day('-1 day') . ' 10:00');
	wc_clear_notices();
	TTBM_Function::flush_request_cache();
	$assert(false === $woocommerce->validate_add_to_cart(true, $slot_product->get_id()), 'Add to cart rejects a past departure');
	$_POST['ttbm_start_date'] = $day('+4 days') . ' 10:00';
	wc_clear_notices();
	TTBM_Function::flush_request_cache();
	$assert(true === $woocommerce->validate_add_to_cart(true, $slot_product->get_id()), 'Add to cart accepts a scheduled departure');
	wc_clear_notices();
	$assert(is_wp_error($book($slot_tour, $day('+5 days') . ' 10:00', 1)), 'Custom checkout rejects an off date');

	/* ---------------- Time-wise stock cannot be bypassed ---------------- */
	$timewise_tour = $make_post($cpt, $repeated(array(
		'ttbm_enable_timewise_stock' => 'on',
		'mep_ticket_times_global' => array(array('mep_ticket_time_name' => 'Morning', 'mep_ticket_time' => '10:00', 'mep_ticket_time_stock' => 5)),
		'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 100, 'ticket_type_price' => 20)),
	)));
	$tours[] = $timewise_tour;
	$slot_day = $day('+4 days');
	$assert($rejects($timewise_tour, $slot_day, 2), 'A date-only request cannot bypass the slot stock');
	$assert($rejects($timewise_tour, $slot_day . ' 10:01', 2), 'An off-slot time cannot open a stock pool of its own');
	$assert($rejects($timewise_tour, $slot_day . ' 10:00', 6), 'The slot stock is enforced');
	$assert($accepts($timewise_tour, $slot_day . ' 10:00', 5), 'A request within the slot stock is accepted');
	$assert(is_wp_error($book($timewise_tour, $slot_day, 50)), 'Custom checkout rejects a date-only request on a slot tour');

	/* ---------------- Custom orders release their seats ---------------- */
	$seat_tour = $make_post($cpt, $repeated(array(
		'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 20, 'ticket_type_price' => 20)),
	)));
	$tours[] = $seat_tour;
	$departure = $day('+4 days') . ' 10:00';
	$available = static function () use ($seat_tour, $departure) {
		TTBM_Function::flush_request_cache();
		$info = TTBM_Function::get_ticket_availability_info($seat_tour, $departure);
		return (int) ($info['Adult']['available_qty'] ?? -1);
	};
	$hold = $book($seat_tour, $departure, 20);
	$assert(is_array($hold) && 'pending' === ($hold['state'] ?? ''), 'An offline booking is created as pending');
	$assert(0 === $available(), 'A pending offline order holds its seats');
	$assert(is_wp_error($book($seat_tour, $departure, 1)), 'A sold-out departure rejects another booking');
	$_GET = array('ttbm_payment_cancel' => 1, 'order_id' => $hold['order_id'], 'key' => $hold['order_key']);
	$redirected = false;
	add_filter('wp_redirect', $redirect_guard, 1);
	try {
		$checkout->handle_payment_return();
	} catch (RuntimeException $redirect) {
		$redirected = 'ttbm_test_redirect' === $redirect->getMessage();
	}
	remove_filter('wp_redirect', $redirect_guard, 1);
	$_GET = array();
	$assert($redirected && 'cancelled' === get_post_status($hold['order_id']), 'The customer cancel link cancels the order');
	$assert(20 === $available(), 'The customer cancel link releases the seats');
	$reset_rows($hold['order_id']);

	$hold = $book($seat_tour, $departure, 20);
	$assert(is_array($hold) && 0 === $available(), 'A second pending order holds the seats');
	if (is_array($hold)) {
		wp_trash_post($hold['order_id']);
		$assert(20 === $available(), 'A trashed custom order releases its seats');
		wp_untrash_post($hold['order_id']);
		$assert('pending' === get_post_status($hold['order_id']), 'A restored custom order gets its own status back, not draft');
		$assert(0 === $available(), 'A restored custom order holds its seats again');
		wp_delete_post($hold['order_id'], true);
		$assert(20 === $available(), 'A deleted custom order releases its seats');
		$reset_rows($hold['order_id']);
	}

	/* ---------------- WooCommerce orders release seats when trashed ---------------- */
	$wc_order = $make_order('processing');
	TTBM_Woocommerce::add_billing_data(array(array('ticket_name' => 'Adult', 'ticket_price' => 20, 'ticket_qty' => 3, 'ttbm_date' => $departure)), array(), array(), $seat_tour, $wc_order->get_id());
	$assert(17 === $available(), 'A processing WooCommerce order holds its seats');
	$wc_order->delete(false);
	$assert(20 === $available(), 'A trashed WooCommerce order releases its seats');
	$wc_order = wc_get_order($wc_order->get_id());
	if ($wc_order && method_exists($wc_order, 'untrash')) {
		$wc_order->untrash();
		$assert(17 === $available(), 'A restored WooCommerce order holds its seats again');
	}
	$wc_order_id = end($orders);
	$wc_order = wc_get_order($wc_order_id);
	if ($wc_order) {
		$wc_order->delete(true);
	}
	$assert(20 === $available(), 'A deleted WooCommerce order releases its seats');
	$reset_rows($wc_order_id);

	/* ---------------- Hotel rooms ---------------- */
	$hotel = $make_post('ttbm_hotel', array('ttbm_room_details' => array(
		array('ttbm_hotel_room_name' => 'Deluxe Room', 'ttbm_hotel_room_price' => 50, 'ttbm_hotel_room_qty' => 2),
		array('ttbm_hotel_room_name' => 'Suite-King', 'ttbm_hotel_room_price' => 90, 'ttbm_hotel_room_qty' => 1),
		array('ttbm_hotel_room_name' => 'غرفة مفردة', 'ttbm_hotel_room_price' => 40, 'ttbm_hotel_room_qty' => 1),
		array('ttbm_hotel_room_name' => 'جناح', 'ttbm_hotel_room_price' => 70, 'ttbm_hotel_room_qty' => 1),
	)));
	$hotels[] = $hotel;
	$hotel_tour = $make_post($cpt, $repeated(array('ttbm_type' => 'hotel', 'ttbm_hotels' => array($hotel))));
	$tours[] = $hotel_tour;
	$check_in = $day('+20 days');
	$check_out = $day('+23 days');
	$free_rooms = static function () use ($hotel, $check_in, $check_out) {
		$rooms = array();
		foreach (TTBM_Global_Function::ttbm_get_full_room_ticket_info($hotel, $check_in, $check_out) as $room) {
			$rooms[$room['ttbm_hotel_room_name']] = (int) $room['available'];
		}
		return $rooms;
	};
	$hotel_product = $hidden_product($hotel_tour);
	$hotel_post = static function ($qty, $in, $out) use ($hotel_tour, $hotel) {
		return array('ttbm_form_nonce' => wp_create_nonce('ttbm_form_nonce'), 'ttbm_id' => $hotel_tour, 'ticket_name' => array('Deluxe Room'), 'ticket_qty' => array($qty), 'ttbm_start_date' => $in, 'ttbm_tour_hotel_list' => $hotel, 'ttbm_checkin_date' => $in, 'ttbm_checkout_date' => $out);
	};
	$_POST = $hotel_post(50, $check_in, $check_out);
	wc_clear_notices();
	$assert(false === $woocommerce->validate_add_to_cart(true, $hotel_product->get_id()), 'Tour + hotel add to cart cannot book more rooms than the hotel has');
	$_POST = $hotel_post(2, $check_in, $check_out);
	wc_clear_notices();
	$assert(true === $woocommerce->validate_add_to_cart(true, $hotel_product->get_id()), 'Tour + hotel add to cart within the room capacity is accepted');
	$_POST = $hotel_post(1, $day('-2 days'), $day('+1 day'));
	wc_clear_notices();
	$assert(false === $woocommerce->validate_add_to_cart(true, $hotel_product->get_id()), 'Tour + hotel add to cart rejects a past check-in');
	wc_clear_notices();

	if (function_exists('WC') && WC()->cart) {
		$cart_line = static function ($qty) use ($hotel_product, $hotel_tour, $hotel, $check_in, $check_out) {
			return array(
				'data' => $hotel_product, 'product_id' => $hotel_product->get_id(), 'variation_id' => 0, 'quantity' => 1,
				'ttbm_id' => $hotel_tour, 'ttbm_date' => $check_in,
				'ttbm_hotel_info' => array('hotel_id' => $hotel, 'ttbm_checkin_date' => $check_in, 'ttbm_checkout_date' => $check_out, 'ttbm_hotel_num_of_day' => 3),
				'ttbm_ticket_info' => array(array('ticket_name' => 'Deluxe Room', 'ticket_price' => 50, 'ticket_qty' => $qty, 'ttbm_date' => $check_in)),
			);
		};
		WC()->cart->cart_contents = array('inventory-a' => $cart_line(2), 'inventory-b' => $cart_line(1));
		wc_clear_notices();
		$woocommerce->validate_cart_inventory();
		$assert(wc_notice_count('error') > 0, 'Two cart lines cannot split an over-capacity room request');
		WC()->cart->cart_contents = array('inventory-a' => $cart_line(2));
		wc_clear_notices();
		$woocommerce->validate_cart_inventory();
		$assert(0 === wc_notice_count('error'), 'A cart within the room capacity passes');
		WC()->cart->cart_contents = array();
		wc_clear_notices();
	}

	$hotel_info = array('hotel_id' => $hotel, 'ttbm_checkin_date' => $check_in, 'ttbm_checkout_date' => $check_out, 'ttbm_hotel_num_of_day' => 3);
	$hotel_order = $make_order('processing');
	TTBM_Woocommerce::add_billing_data(array(
		array('ticket_name' => 'Deluxe Room', 'ticket_price' => 50, 'ticket_qty' => 2, 'ttbm_date' => $check_in),
		array('ticket_name' => 'Suite-King', 'ticket_price' => 90, 'ticket_qty' => 1, 'ttbm_date' => $check_in),
		array('ticket_name' => 'غرفة مفردة', 'ticket_price' => 40, 'ticket_qty' => 1, 'ttbm_date' => $check_in),
	), $hotel_info, array(), $hotel_tour, $hotel_order->get_id());
	$rooms = $free_rooms();
	$assert(0 === $rooms['Deluxe Room'], 'Booked rooms are counted');
	$assert(0 === $rooms['Suite-King'], 'A room name with punctuation is counted');
	$assert(0 === $rooms['غرفة مفردة'], 'A non-Latin room name is counted');
	$assert(1 === $rooms['جناح'], 'Another non-Latin room is not counted by mistake');
	$hotel_order->update_status('cancelled');
	$assert(2 === $free_rooms()['Deluxe Room'], 'A cancelled order releases its rooms');
	$hotel_order->update_status('processing');
	$assert(0 === $free_rooms()['Deluxe Room'], 'A re-opened order holds its rooms again');
	$hotel_order->update_status('refunded');
	$assert(2 === $free_rooms()['Deluxe Room'], 'A refunded order releases its rooms');
	$hotel_order->update_status('processing');
	$hotel_order->delete(false);
	$assert(2 === $free_rooms()['Deluxe Room'], 'A trashed order releases its rooms');
	$hotel_order = wc_get_order($hotel_order->get_id());
	if ($hotel_order) {
		$hotel_order->delete(true);
	}
	$assert(2 === $free_rooms()['Deluxe Room'], 'A deleted order releases its rooms');
	foreach (get_posts(array('post_type' => 'ttbm_hotel_booking', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => '_ttbm_hotel_id', 'meta_value' => $hotel)) as $record_id) {
		wp_delete_post($record_id, true);
	}

	$hotel_booking_post = array('ticket_name' => array('Deluxe Room'), 'ttbm_tour_hotel_list' => $hotel, 'ttbm_checkin_date' => $check_in, 'ttbm_checkout_date' => $check_out);
	$assert(is_wp_error($book($hotel_tour, $check_in, 3, $hotel_booking_post)), 'Custom checkout cannot book more rooms than the hotel has');
	$assert(is_wp_error($book($hotel_tour, $day('-2 days'), 1, array_merge($hotel_booking_post, array('ttbm_checkin_date' => $day('-2 days'), 'ttbm_checkout_date' => $day('+1 day'))))), 'Custom checkout rejects a past check-in');
	$hotel_hold = $book($hotel_tour, $check_in, 2, $hotel_booking_post);
	$assert(is_array($hotel_hold), 'Custom checkout books rooms within capacity');
	$assert(0 === $free_rooms()['Deluxe Room'], 'Rooms sold through the custom checkout are counted');
	if (is_array($hotel_hold)) {
		wp_trash_post($hotel_hold['order_id']);
		$assert(2 === $free_rooms()['Deluxe Room'], 'A trashed custom hotel order releases its rooms');
	}
	// Baseline code never releases hotel records; drop them so later stays start clean.
	foreach (get_posts(array('post_type' => 'ttbm_hotel_booking', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => '_ttbm_hotel_id', 'meta_value' => $hotel)) as $record_id) {
		wp_delete_post($record_id, true);
	}

	$build = new ReflectionMethod('TTBM_Hotel_Booking', 'build_hotel_booking_request');
	$build->setAccessible(true);
	$room_request = array('DeluxeRoom' => array('quantity' => 1));
	$assert(is_array($build->invoke(null, $hotel, $check_in . ' - ' . $check_out, $room_request)), 'A hotel-only stay in the future is accepted');
	$assert(is_wp_error($build->invoke(null, $hotel, $day('-10 days') . ' - ' . $day('-7 days'), $room_request)), 'A hotel-only stay with a past check-in is rejected');

	/* ---------------- Only store managers can make tickets or rooms free ---------------- */
	if (!function_exists('wp_delete_user')) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	$make_user = static function ($role) use (&$users) {
		$id = wp_insert_user(array('user_login' => 'zz_inventory_' . $role . '_' . wp_generate_password(6, false, false), 'user_pass' => wp_generate_password(24), 'role' => $role, 'user_email' => 'zz-' . wp_generate_password(8, false, false) . '@example.invalid'));
		$users[] = $id;
		return $id;
	};
	$author = $make_user('author');
	$admin = $make_user('administrator');
	$assert(method_exists('TTBM_Function', 'user_can_set_free_price') && !TTBM_Function::user_can_set_free_price($author), 'An author cannot make a ticket free');
	$assert(method_exists('TTBM_Function', 'user_can_set_free_price') && TTBM_Function::user_can_set_free_price($admin), 'An administrator can make a ticket free');
	if (get_role('shop_manager')) {
		$shop_manager = $make_user('shop_manager');
		$assert(method_exists('TTBM_Function', 'user_can_set_free_price') && TTBM_Function::user_can_set_free_price($shop_manager), 'A shop manager can make a ticket free');
	}

	$tour_settings = (new ReflectionClass('TTBM_Settings'))->newInstanceWithoutConstructor();
	$save_tour = static function ($tour_id, $prices, $sale_prices) use ($tour_settings) {
		$_POST = array(
			'ttbm_ticket_type_nonce' => wp_create_nonce('ttbm_ticket_type_nonce'),
			'post_title' => 'Inventory author tour',
			'ttbm_display_registration' => 'on',
			'ttbm_type' => 'general',
			'ticket_type_name' => array('Adult', 'Child'),
			'ttbm_hidden_ticket_text' => array('Adult_' . $tour_id, 'Child_' . $tour_id),
			'ticket_type_price' => $prices,
			'ticket_type_sale_price' => $sale_prices,
			'ticket_type_qty' => array('10', '10'),
		);
		$tour_settings->save_settings($tour_id);
		$saved = array();
		foreach ((array) get_post_meta($tour_id, 'ttbm_ticket_type', true) as $row) {
			$saved[$row['ticket_type_name']] = array((string) $row['ticket_type_price'], (string) ($row['sale_price'] ?? ''));
		}
		return $saved;
	};
	wp_set_current_user($author);
	$author_tour = $make_post($cpt, array('ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_price' => '30', 'sale_price' => '', 'ticket_type_qty' => '10'))), array('post_status' => 'draft', 'post_author' => $author));
	$tours[] = $author_tour;
	$validate_tickets = new ReflectionMethod('TTBM_Settings', 'validate_ticket_fields');
	$validate_tickets->setAccessible(true);
	$_POST = array('ttbm_display_registration' => 'on', 'ttbm_type' => 'general', 'ticket_type_name' => array('Adult'), 'ttbm_hidden_ticket_text' => array('Adult_x'), 'ticket_type_price' => array('0'), 'ticket_type_qty' => array('10'));
	$assert(is_string($validate_tickets->invoke($tour_settings, $author_tour)), 'An author making a ticket free gets a validation message');
	$saved = $save_tour($author_tour, array('0', '0'), array('', ''));
	$assert(isset($saved['Adult']) && '30' === $saved['Adult'][0], 'An author cannot turn a paid ticket free');
	$assert(!isset($saved['Child']), 'An author cannot add a new free ticket');
	$saved = $save_tour($author_tour, array('30', '15'), array('0.00', ''));
	$assert(isset($saved['Adult']) && '' === $saved['Adult'][1] && '15' === ($saved['Child'][0] ?? ''), 'An author cannot make a ticket free through its sale price, and paid tickets still save');
	wp_set_current_user($admin);
	$saved = $save_tour($author_tour, array('0', '15'), array('', ''));
	$assert('0' === ($saved['Adult'][0] ?? ''), 'An administrator can still make a ticket free');
	wp_set_current_user($author);
	$saved = $save_tour($author_tour, array('0', '20'), array('', ''));
	$assert('0' === ($saved['Adult'][0] ?? '') && '20' === ($saved['Child'][0] ?? ''), 'An author can keep a ticket an administrator made free');

	$hotel_settings = (new ReflectionClass('TTBM_Settings_Hotel'))->newInstanceWithoutConstructor();
	$author_hotel = $make_post('ttbm_hotel', array('ttbm_room_details' => array(array('ttbm_hotel_room_name' => 'Deluxe', 'ttbm_hotel_room_price' => '50', 'ttbm_hotel_room_qty' => '2'))), array('post_status' => 'draft', 'post_author' => $author));
	$hotels[] = $author_hotel;
	$_POST = array(
		'ttbm_hotel_type_nonce' => wp_create_nonce('ttbm_hotel_type_nonce'),
		'post_title' => 'Inventory author hotel',
		'_thumbnail_id' => '1',
		'ttbm_hotel_room_name' => array('Deluxe', 'Basic'),
		'ttbm_hotel_room_price' => array('0', '0'),
		'ttbm_hotel_room_qty' => array('2', '2'),
	);
	$hotel_settings->save_hotel($author_hotel);
	$room_prices = array();
	foreach ((array) get_post_meta($author_hotel, 'ttbm_room_details', true) as $row) {
		$room_prices[$row['ttbm_hotel_room_name']] = (string) $row['ttbm_hotel_room_price'];
	}
	$assert('50' === ($room_prices['Deluxe'] ?? ''), 'An author cannot turn a paid room free');
	$assert(!isset($room_prices['Basic']), 'An author cannot add a new free room');
} finally {
	remove_filter('wp_redirect', $redirect_guard, 1);
	$_POST = $saved_post;
	$_GET = $saved_get;
	$_REQUEST = $saved_request;
	if (function_exists('WC') && WC()->cart) {
		WC()->cart->cart_contents = $saved_cart;
	}
	wc_clear_notices();
	wp_set_current_user($saved_user);
	foreach ($orders as $order_id) {
		$order = wc_get_order($order_id);
		if ($order) {
			$order->delete(true);
		}
	}
	$linked = array();
	if ($tours) {
		foreach (array('ttbm_booking' => 'ttbm_id', 'ttbm_service_booking' => 'ttbm_id', 'ttbm_custom_order' => '_ttbm_tour_id') as $type => $key) {
			$linked = array_merge($linked, get_posts(array('post_type' => $type, 'post_status' => array('any', 'trash'), 'fields' => 'ids', 'numberposts' => -1, 'meta_query' => array(array('key' => $key, 'value' => $tours, 'compare' => 'IN')))));
		}
	}
	if ($hotels) {
		$linked = array_merge($linked, get_posts(array('post_type' => 'ttbm_hotel_booking', 'post_status' => array('any', 'trash'), 'fields' => 'ids', 'numberposts' => -1, 'meta_query' => array(array('key' => '_ttbm_hotel_id', 'value' => $hotels, 'compare' => 'IN')))));
	}
	$fixtures = array_merge($tours, $hotels);
	if ($fixtures) {
		// TTBM creates a hidden WooCommerce product for every saved tour and hotel.
		$linked = array_merge($linked, get_posts(array('post_type' => 'product', 'post_status' => array('any', 'trash'), 'fields' => 'ids', 'numberposts' => -1, 'meta_query' => array(array('key' => 'link_ttbm_id', 'value' => $fixtures, 'compare' => 'IN')))));
	}
	foreach (array_unique(array_merge($linked, $posts)) as $post_id) {
		wp_delete_post($post_id, true);
	}
	foreach ($users as $user_id) {
		wp_delete_user($user_id);
	}
	remove_filter('pre_option_ttbm_basic_gen_settings', $settings_filter);
	remove_filter('pre_wp_mail', '__return_false');
	TTBM_Function::flush_request_cache();
}

if ($failures) {
	WP_CLI::error(count($failures) . ' of ' . $checks . ' booking inventory and date-rule checks failed.');
}
WP_CLI::success($checks . ' booking inventory and date-rule checks passed.');
