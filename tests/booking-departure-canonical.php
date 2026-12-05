<?php
/**
 * Regression test: a booking must name a departure exactly as the tour runs it.
 *
 * Seats and extra services are counted by matching the stored departure
 * string (DATETIME for a timed slot, LIKE for a date-only tour), and each
 * booking stores the posted ttbm_start_date as is. A request that parsed to a
 * real departure but was spelled differently ("10:00:30", "T10:00", another
 * date format, a timezone suffix) passed the checks against the real slot,
 * was saved in a bucket of its own and was never counted again, so an
 * unauthenticated visitor could book a departure past its capacity.
 * Reported to WPScan by Charith Herath (request 12068489).
 *
 * Run without WooCommerce (Custom Payment checkout), all plugins skipped:
 * wp --skip-plugins --skip-themes eval-file wp-content/plugins/tour-booking-manager/tests/booking-departure-canonical.php
 * Prefix TTBM_TEST_PRO_CHECKOUT=1 to run PRO's copy of the custom checkout.
 * With WooCommerce and Tour Free loaded, the WooCommerce add-to-cart checks run too.
 * Everything runs in a transaction that is rolled back.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}

$ttbm_test_root = dirname(__DIR__);
if (!class_exists('TTBM_Function')) {
	if (!defined('TTBM_PLUGIN_DIR')) {
		define('TTBM_PLUGIN_DIR', $ttbm_test_root);
	}
	if (!defined('TTBM_PLUGIN_URL')) {
		define('TTBM_PLUGIN_URL', plugins_url('', $ttbm_test_root . '/tour-booking-manager.php'));
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if (!function_exists('wc_format_decimal')) {
		require_once dirname($ttbm_test_root) . '/woocommerce/includes/wc-formatting-functions.php';
	}
	require_once $ttbm_test_root . '/inc/TTBM_Global_Function.php';
	require_once $ttbm_test_root . '/inc/TTBM_Function.php';
	require_once $ttbm_test_root . '/inc/TTBM_Query.php';
	require_once $ttbm_test_root . '/inc/TTBM_Security.php';
	require_once $ttbm_test_root . '/admin/TTBM_CPT.php';
	require_once $ttbm_test_root . '/inc/TTBM_Custom_Order_CPT.php';
	// TTBM_TEST_PRO_CHECKOUT=1 exercises PRO's copy of the checkout instead of the free one.
	$ttbm_test_checkout_root = getenv('TTBM_TEST_PRO_CHECKOUT') ? dirname($ttbm_test_root) . '/tour-booking-manager-pro' : $ttbm_test_root;
	require_once $ttbm_test_checkout_root . '/inc/gateways/TTBM_Payment_Gateway_Manager.php';
	require_once $ttbm_test_checkout_root . '/inc/TTBM_Custom_Checkout.php';
}
$ttbm_test_wc = class_exists('TTBM_Woocommerce') && function_exists('WC');

$checks = 0;
$failures = array();
$assert = static function ($condition, $message) use (&$checks, &$failures) {
	$checks++;
	if (!$condition) {
		$failures[] = $message;
		WP_CLI::log('FAIL ' . $message);
	}
};

global $wpdb;
$saved_post = $_POST;
$saved_request = $_REQUEST;
$saved_user = get_current_user_id();
$wpdb->query('START TRANSACTION');
register_shutdown_function(static function () use ($wpdb) {
	$wpdb->query('ROLLBACK');
});
add_filter('pre_wp_mail', '__return_false');
add_filter('pre_http_request', static function () {
	return new WP_Error('ttbm_test_offline', 'Outbound HTTP is disabled in this test.');
});

try {
	if (!post_type_exists('ttbm_booking')) {
		(new ReflectionClass('TTBM_CPT'))->newInstanceWithoutConstructor()->ttbm_cpt();
	}
	if (!post_type_exists('ttbm_custom_order')) {
		TTBM_Custom_Order_CPT::register_cpt();
	}
	$cpt = TTBM_Function::get_cpt_name();
	$day = static function ($offset) {
		return gmdate('Y-m-d', strtotime(current_time('Y-m-d') . ' ' . $offset));
	};
	$make_tour = static function ($meta) use ($cpt) {
		$id = wp_insert_post(array('post_type' => $cpt, 'post_status' => 'publish', 'post_title' => 'Departure canonical fixture'));
		foreach ($meta as $key => $value) {
			update_post_meta($id, $key, $value);
		}
		return $id;
	};
	$base = array(
		'ttbm_travel_type' => 'repeated',
		'ttbm_travel_repeated_start_date' => $day('+1 day'),
		'ttbm_travel_repeated_end_date' => $day('+30 days'),
		'ttbm_travel_repeated_after' => 1,
		'ttbm_ticket_type' => array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 2, 'ticket_type_price' => 20)),
		'ttbm_extra_service_data' => array(array('service_name' => 'Lunch', 'service_qty' => 1, 'service_price' => 5)),
	);
	$slot_tour = $make_tour(array_merge($base, array(
		'mep_disable_ticket_time' => 'yes',
		'mep_ticket_times_global' => array(
			array('mep_ticket_time_name' => 'Morning', 'mep_ticket_time' => '10:00'),
			array('mep_ticket_time_name' => 'Afternoon', 'mep_ticket_time' => '14:00'),
		),
	)));
	$day_tour = $make_tour(array_merge($base, array('mep_disable_ticket_time' => 'no', 'mep_ticket_times_global' => array())));

	TTBM_Payment_Gateway_Manager::get_instance();
	$offline = new class extends TTBM_Abstract_Payment_Gateway {
		protected function init_gateway() { $this->id = 'offline'; $this->title = 'Fixture'; }
		public function is_enabled() { return true; }
		public function process_payment($data) { return true; }
		public function verify_payment($id) { return false; }
	};
	TTBM_Payment_Gateway_Manager::get_instance()->register_gateway($offline);
	$checkout = TTBM_Custom_Checkout::instance();
	$process = new ReflectionMethod('TTBM_Custom_Checkout', 'process_booking');
	$process->setAccessible(true);
	// The request an unauthenticated visitor can send to admin-ajax.php?action=ttbm_custom_checkout.
	$book = static function ($tour, $date, $qty, $services = array()) use ($process, $checkout) {
		wp_set_current_user(0);
		$_POST = array(
			'ticket_name' => array('Adult'),
			'ticket_qty' => array((string) $qty),
			'ttbm_billing_name' => 'Anon Guest',
			'ttbm_billing_email' => 'anon@example.invalid',
			'ttbm_billing_phone' => '5550100',
			'ttbm_start_date' => $date,
			'ttbm_payment_method' => 'offline',
		);
		if ($services) {
			$_POST['service_name'] = array_keys($services);
			$_POST['service_qty'] = array_map('strval', array_values($services));
		}
		TTBM_Function::flush_request_cache();
		return $process->invoke($checkout, $tour);
	};
	// Every seat / service actually recorded for one departure, whatever string it
	// was stored under. The checkout writes one ttbm_booking row per seat and one
	// ttbm_service_booking row per service line (quantity in $qty_key).
	$recorded = static function ($post_type, $tour, $day, $time, $qty_key) {
		$total = 0;
		$rows = get_posts(array('post_type' => $post_type, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => 'ttbm_id', 'meta_value' => $tour));
		foreach ($rows as $row) {
			$stored = (string) get_post_meta($row, 'ttbm_date', true);
			$ts = strtotime($stored);
			if (false === $ts || gmdate('Y-m-d', $ts) !== $day || ('' !== $time && gmdate('H:i', $ts) !== $time)) {
				continue;
			}
			$total += '' === $qty_key ? 1 : max(0, (int) get_post_meta($row, $qty_key, true));
		}
		return $total;
	};
	$ok = static function ($result) {
		return is_array($result) && !empty($result['order_id']);
	};

	/* ---- The reporter's vectors (already refused since the 2.3.18 schedule checks) ---- */
	$d = $day('+4 days');
	$assert(is_wp_error($book($slot_tour, $d . ' 10:03', 2)), 'A minute that is not a slot is refused');
	$assert(is_wp_error($book($slot_tour, $day('+45 days') . ' 10:00', 2)), 'A date the tour does not run is refused');

	/* ---- Timed slot: equivalent spellings must not open a new bucket ---- */
	$assert($ok($book($slot_tour, $d . ' 10:00', 1)), 'The form value books normally');
	$variants = array($d . ' 10:00:30', $d . 'T10:00', $d . ' 10:00:59', $d . ' 16:00 +0600', $d . ' 10:00am', $d . ' 10:00 UTC');
	foreach ($variants as $variant) {
		$assert(!$ok($book($slot_tour, $variant, 1)), 'A non-canonical departure is refused: "' . $variant . '"');
	}
	$sold = $recorded('ttbm_booking', $slot_tour, $d, '10:00', '');
	$assert($sold <= 2, "The 10:00 slot holds at most its 2 seats (recorded: {$sold})");
	$assert($ok($book($slot_tour, $d . ' 10:00', 1)), 'The last seat still books with the form value');
	$assert(is_wp_error($book($slot_tour, $d . ' 10:00', 1)), 'A full slot is refused');

	/* ---- Date-only tour: other date formats must not open a new bucket ---- */
	$e = $day('+6 days');
	$e_ts = strtotime($e);
	$assert($ok($book($day_tour, $e, 1)), 'A date-only tour books with the form value');
	foreach (array(gmdate('d-m-Y', $e_ts), gmdate('Y/m/d', $e_ts), gmdate('F j, Y', $e_ts), gmdate('j M Y', $e_ts)) as $variant) {
		$assert(!$ok($book($day_tour, $variant, 1)), 'A non-canonical date is refused: "' . $variant . '"');
	}
	$sold = $recorded('ttbm_booking', $day_tour, $e, '', '');
	$assert($sold <= 2, "The date-only departure holds at most its 2 seats (recorded: {$sold})");

	/* ---- Extra services are counted per departure the same way ---- */
	$assert($ok($book($slot_tour, $d . ' 14:00', 1, array('Lunch' => 1))), 'A ticket with the last Lunch books');
	$assert(!$ok($book($slot_tour, $d . ' 14:00:30', 1, array('Lunch' => 1))), 'A second Lunch through a non-canonical time is refused');
	$lunch = $recorded('ttbm_service_booking', $slot_tour, $d, '14:00', 'ttbm_service_qty');
	$assert($lunch <= 1, "Lunch stock of 1 holds (recorded: {$lunch})");

	/* ---- The validator itself ---- */
	TTBM_Function::flush_request_cache();
	$assert(true === TTBM_Function::validate_booking_date($slot_tour, $day('+5 days') . ' 14:00'), 'validate_booking_date accepts Y-m-d H:i');
	$assert(true === TTBM_Function::validate_booking_date($day_tour, $day('+5 days')), 'validate_booking_date accepts Y-m-d on a date-only tour');
	$assert(is_wp_error(TTBM_Function::validate_booking_date($slot_tour, $day('+5 days') . ' 14:00:00')), 'validate_booking_date refuses seconds');
	$assert(is_wp_error(TTBM_Function::validate_booking_date($day_tour, gmdate('m/d/Y', strtotime($day('+5 days'))))), 'validate_booking_date refuses another date format');

	/* ---- WooCommerce add to cart (only when WooCommerce + Tour are loaded) ---- */
	if ($ttbm_test_wc) {
		if (!WC()->cart && function_exists('wc_load_cart')) {
			wc_load_cart();
		}
		$product = new WC_Product_Simple();
		$product->set_name('Departure canonical hidden product');
		$product->set_status('publish');
		$product->set_regular_price(0);
		$product->save();
		update_post_meta($product->get_id(), 'link_ttbm_id', $slot_tour);
		update_post_meta($slot_tour, 'link_wc_product', $product->get_id());
		$woo = (new ReflectionClass('TTBM_Woocommerce'))->newInstanceWithoutConstructor();
		$add = static function ($date, $tickets, $services = array()) use ($woo, $product, $slot_tour) {
			wc_clear_notices();
			$_POST = array(
				'ttbm_form_nonce' => wp_create_nonce('ttbm_form_nonce'),
				'ttbm_id' => (string) $slot_tour,
				'add-to-cart' => (string) $product->get_id(),
				'ttbm_start_date' => $date,
				'ticket_name' => array('Adult'),
				'ticket_qty' => array((string) $tickets),
			);
			if ($services) {
				$_POST['service_name'] = array_keys($services);
				$_POST['service_qty'] = array_map('strval', array_values($services));
			}
			TTBM_Function::flush_request_cache();
			return (bool) $woo->validate_add_to_cart(true, $product->get_id(), 1);
		};
		$w = $day('+7 days');
		$assert($add($w . ' 10:00', 1), 'WooCommerce: the form value is added to the cart');
		$assert(!$add($w . ' 10:00:30', 1), 'WooCommerce: a non-canonical time is refused');
		$assert(!$add($w . ' 10:03', 1), 'WooCommerce: a minute that is not a slot is refused');
		$assert(!$add($day('+45 days') . ' 10:00', 1), 'WooCommerce: a date the tour does not run is refused');
		$assert(!$add($day('+45 days') . ' 10:00', 0, array('Lunch' => 1)), 'WooCommerce: services without a ticket are refused on a date the tour does not run');
		$assert(!$add($w . ' 10:00:30', 0, array('Lunch' => 1)), 'WooCommerce: services without a ticket are refused on a non-canonical time');
	} else {
		WP_CLI::log('WooCommerce not loaded: add-to-cart checks skipped.');
	}
} finally {
	$_POST = $saved_post;
	$_REQUEST = $saved_request;
	wp_set_current_user($saved_user);
	$wpdb->query('ROLLBACK');
}

if ($failures) {
	WP_CLI::error(count($failures) . " of {$checks} departure checks failed.");
}
WP_CLI::success("Departure canonical regression checks passed: {$checks}" . ($ttbm_test_wc ? ' (Custom Payment + WooCommerce).' : (getenv('TTBM_TEST_PRO_CHECKOUT') ? ' (PRO Custom Payment).' : ' (Custom Payment).')));
