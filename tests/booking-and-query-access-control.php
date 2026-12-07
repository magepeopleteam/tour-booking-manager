<?php
/**
 * Regression test for unpublished/private tour & hotel access control in
 * frontend AJAX endpoints and admin-context WP_Query helpers.
 *
 * Run with WP-CLI, with application plugins disabled:
 * wp --skip-plugins --skip-themes eval-file wp-content/plugins/tour-booking-manager/tests/booking-and-query-access-control.php
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!defined('WP_ADMIN')) {
	define('WP_ADMIN', true);
}
if (!defined('DOING_AJAX')) {
	define('DOING_AJAX', true);
}

$ttbm_test_root = dirname(__DIR__);
if (!defined('TTBM_PLUGIN_DIR')) {
	define('TTBM_PLUGIN_DIR', $ttbm_test_root);
}
if (!defined('TTBM_PLUGIN_URL')) {
	define('TTBM_PLUGIN_URL', plugins_url('', $ttbm_test_root . '/tour-booking-manager.php'));
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once $ttbm_test_root . '/inc/TTBM_Global_Function.php';
require_once $ttbm_test_root . '/inc/TTBM_Function.php';
require_once $ttbm_test_root . '/inc/TTBM_Query.php';
require_once $ttbm_test_root . '/inc/TTBM_Booking.php';
require_once $ttbm_test_root . '/inc/TTBM_Hotel_Booking.php';
require_once $ttbm_test_root . '/inc/TTBM_Shortcodes.php';
require_once $ttbm_test_root . '/admin/TTBM_CPT.php';

$ttbm_test_checks = 0;
$ttbm_test_assert = static function ($condition, $message) use (&$ttbm_test_checks) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$ttbm_test_checks++;
};

$ttbm_test_die = static function () {
	return static function ($message = '') {
		throw new RuntimeException('request_rejected');
	};
};
add_filter('wp_die_handler', $ttbm_test_die);
add_filter('wp_die_ajax_handler', $ttbm_test_die);

$ttbm_test_rejected = static function ($callback) use ($ttbm_test_assert) {
	ob_start();
	$rejected = false;
	try {
		$callback();
	} catch (RuntimeException $e) {
		$rejected = ('request_rejected' === $e->getMessage());
	} finally {
		$out = ob_get_clean();
	}
	$ttbm_test_assert($rejected || false !== strpos($out, '"success":false'), 'Unpublished/unauthorized request was accepted: ' . $out);
};

global $wpdb;
$wpdb->query('START TRANSACTION');
register_shutdown_function(static function () use ($wpdb) {
	$wpdb->query('ROLLBACK');
});

try {
	(new ReflectionClass('TTBM_CPT'))->newInstanceWithoutConstructor()->ttbm_cpt();
	$future_date = gmdate('Y-m-d', strtotime('+10 days'));
	$check_out   = gmdate('Y-m-d', strtotime('+12 days'));

	// Tour fixtures.
	$pub_tour = wp_insert_post(array('post_type' => 'ttbm_tour', 'post_status' => 'publish', 'post_title' => 'Pub Tour'));
	$draft_tour = wp_insert_post(array('post_type' => 'ttbm_tour', 'post_status' => 'draft', 'post_title' => 'Draft Tour'));
	$pending_tour = wp_insert_post(array('post_type' => 'ttbm_tour', 'post_status' => 'pending', 'post_title' => 'Pending Tour'));
	$private_tour = wp_insert_post(array('post_type' => 'ttbm_tour', 'post_status' => 'private', 'post_title' => 'Private Tour'));
	$pw_tour = wp_insert_post(array('post_type' => 'ttbm_tour', 'post_status' => 'publish', 'post_title' => 'PW Tour', 'post_password' => 'secret123'));

	// Hotel fixtures.
	$pub_hotel = wp_insert_post(array('post_type' => 'ttbm_hotel', 'post_status' => 'publish', 'post_title' => 'Pub Hotel'));
	$draft_hotel = wp_insert_post(array('post_type' => 'ttbm_hotel', 'post_status' => 'draft', 'post_title' => 'Draft Hotel'));
	$private_hotel = wp_insert_post(array('post_type' => 'ttbm_hotel', 'post_status' => 'private', 'post_title' => 'Private Hotel'));

	// Hotel booking fixtures.
	$pub_hb = wp_insert_post(array('post_type' => 'ttbm_hotel_booking', 'post_status' => 'publish', 'post_title' => 'Pub HB'));
	$draft_hb = wp_insert_post(array('post_type' => 'ttbm_hotel_booking', 'post_status' => 'draft', 'post_title' => 'Draft HB'));
	foreach (array($pub_hb, $draft_hb) as $hb_id) {
		update_post_meta($hb_id, '_ttbm_hotel_id', $pub_hotel);
		update_post_meta($hb_id, '_ttbm_hotel_booking_checkin_date', $future_date);
		update_post_meta($hb_id, '_ttbm_hotel_booking_checkout_date', $check_out);
		update_post_meta($hb_id, '_ttbm_hotel_booking_room_info', array());
	}

	foreach (array($pub_tour, $draft_tour, $pending_tour, $private_tour, $pw_tour) as $tid) {
		update_post_meta($tid, 'ttbm_travel_start_date', $future_date);
		update_post_meta($tid, 'ttbm_top_picks_deals', array('popular'));
		update_post_meta($tid, 'ttbm_hiphop_places', array(array('ttbm_city_place_id' => 999991)));
		update_post_meta($tid, 'ttbm_hotel_list', array($pub_hotel, $draft_hotel));
		update_post_meta($tid, 'ttbm_ticket_type', array(array('ticket_type_name' => 'Standard', 'ticket_type_price' => '50', 'ticket_type_qty' => '10')));
	}

	wp_set_current_user(0);

	// 1. Query helpers in WP_ADMIN context must only return published tours/bookings.
	$deals = TTBM_Function::get_top_deals_post_ids('popular');
	$ttbm_test_assert(in_array($pub_tour, $deals, true), 'Published tour missing from get_top_deals_post_ids().');
	$ttbm_test_assert(!in_array($draft_tour, $deals, true), 'Draft tour leaked in get_top_deals_post_ids().');
	$ttbm_test_assert(!in_array($pending_tour, $deals, true), 'Pending tour leaked in get_top_deals_post_ids().');
	$ttbm_test_assert(!in_array($private_tour, $deals, true), 'Private tour leaked in get_top_deals_post_ids().');

	$place_map = TTBM_Function::get_city_place_ids_with_post_ids();
	$place_tours = $place_map[999991] ?? array();
	$ttbm_test_assert(in_array($pub_tour, $place_tours, true), 'Published tour missing from get_city_place_ids_with_post_ids().');
	$ttbm_test_assert(!in_array($draft_tour, $place_tours, true), 'Draft tour leaked in get_city_place_ids_with_post_ids().');
	$ttbm_test_assert(!in_array($pending_tour, $place_tours, true), 'Pending tour leaked in get_city_place_ids_with_post_ids().');

	$booked_hotels = TTBM_Shortcode::ttbm__get_booked_hotels($future_date, $check_out);
	$ttbm_test_assert(1 === count($booked_hotels), 'ttbm__get_booked_hotels() should only count published bookings (got ' . count($booked_hotels) . ').');

	// 2. TTBM_Booking AJAX handlers must reject unpublished/private/password-protected/wrong-CPT IDs.
	$booking = new TTBM_Booking();
	$nonce = wp_create_nonce('ttbm_frontend_nonce');
	$_POST['nonce'] = $nonce;
	$_REQUEST['tour_date'] = $future_date;
	$_POST['tour_date'] = $future_date;
	$_REQUEST['date_range'] = $future_date . ' - ' . $check_out;

	foreach (array($draft_tour, $pending_tour, $private_tour, $pw_tour, $pub_hotel, 0) as $bad_tour_id) {
		$_REQUEST['tour_id'] = $bad_tour_id;
		$_POST['tour_id'] = $bad_tour_id;
		$_REQUEST['hotel_id'] = $pub_hotel;

		$ttbm_test_rejected(static function () use ($booking) { $booking->get_ttbm_ticket(); });
		$ttbm_test_rejected(static function () use ($booking) { $booking->get_time_slots(); });
		$ttbm_test_rejected(static function () use ($booking) { $booking->get_ttbm_sold_ticket(); });
		$ttbm_test_rejected(static function () use ($booking) { $booking->get_ticket_availability(); });
		$ttbm_test_rejected(static function () use ($booking) { $booking->get_ttbm_hotel_room_list(); });
	}

	// Valid published tour succeeds in get_ticket_availability().
	$_REQUEST['tour_id'] = $pub_tour;
	$_POST['tour_id'] = $pub_tour;
	ob_start();
	try {
		$booking->get_ticket_availability();
	} catch (RuntimeException $e) {
		$ttbm_test_assert('request_rejected' === $e->getMessage(), 'Unexpected error: ' . $e->getMessage());
	}
	$avail_out = ob_get_clean();
	$ttbm_test_assert(false !== strpos($avail_out, '"success":true'), 'Published tour failed get_ticket_availability(): ' . $avail_out);

	// 3. TTBM_Hotel_Booking AJAX handlers must reject unpublished/private/wrong-CPT hotel IDs.
	$hotel_booking = new TTBM_Hotel_Booking();
	foreach (array($draft_hotel, $private_hotel, $pub_tour, 0) as $bad_hotel_id) {
		$_REQUEST['hotel_id'] = $bad_hotel_id;
		$ttbm_test_rejected(static function () use ($hotel_booking) { $hotel_booking->ttbm_get_hotel_room_list(); });
		$ttbm_test_rejected(static function () use ($hotel_booking) { $hotel_booking->ttbm_hotel_room_booking(); });
	}

	// Valid published hotel reaches ttbm_hotel_booking_panel.
	$panel_called = false;
	add_action('ttbm_hotel_booking_panel', static function ($s, $e, $hid) use (&$panel_called, $pub_hotel) {
		if ((int) $hid === (int) $pub_hotel) {
			$panel_called = true;
		}
	}, 10, 3);
	$_REQUEST['hotel_id'] = $pub_hotel;
	ob_start();
	try {
		$hotel_booking->ttbm_get_hotel_room_list();
	} catch (RuntimeException $e) {
		$ttbm_test_assert('request_rejected' === $e->getMessage(), 'Unexpected error: ' . $e->getMessage());
	}
	ob_end_clean();
	$ttbm_test_assert($panel_called, 'Published hotel did not reach ttbm_hotel_booking_panel.');

	// 4. Logged-in subscriber with private tours enabled can access private tour availability.
	add_filter('ttbm_private_tours_visible_to_user', static function ($visible, $uid) {
		return ((int) $uid) > 0;
	}, 10, 2);
	$sub_id = wp_insert_user(array(
		'user_login' => 'ttbm_sub_ac_' . wp_generate_password(6, false),
		'user_pass'  => wp_generate_password(12),
		'role'       => 'subscriber',
	));
	$ttbm_test_assert($sub_id > 0 && !is_wp_error($sub_id), 'Subscriber creation failed.');
	wp_set_current_user($sub_id);
	$_POST['nonce'] = wp_create_nonce('ttbm_frontend_nonce');
	$_REQUEST['tour_id'] = $private_tour;
	$_POST['tour_id'] = $private_tour;
	ob_start();
	try {
		$booking->get_ticket_availability();
	} catch (RuntimeException $e) {
		$ttbm_test_assert('request_rejected' === $e->getMessage(), 'Unexpected error: ' . $e->getMessage());
	}
	$priv_out = ob_get_clean();
	$ttbm_test_assert(false !== strpos($priv_out, '"success":true'), 'Subscriber with private tour visibility failed get_ticket_availability(): ' . $priv_out);

	WP_CLI::success("Booking and query access-control regression checks passed: {$ttbm_test_checks}");
} finally {
	$wpdb->query('ROLLBACK');
}
