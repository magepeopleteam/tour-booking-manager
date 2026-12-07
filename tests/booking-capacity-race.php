<?php
/**
 * Regression test: two checkouts must not sell the same seat.
 *
 * Availability is read from the ttbm_booking rows, and a seat counts only
 * once its row exists. The checkouts checked the seats, then ran filters and
 * created the order, and wrote the rows last, with nothing to stop another
 * checkout from passing the same check in between: both booked, and a ticket
 * type of capacity 1 ended up with 2 seats sold. Reported by toritake000 (free
 * ticket, custom checkout, a booking completed inside ttbm_hotel_info_filter).
 * Every checkout now re-checks the seats and writes its rows under one lock.
 *
 * Run without WooCommerce (Custom Payment checkout), all plugins skipped:
 * wp --skip-plugins --skip-themes eval-file wp-content/plugins/tour-booking-manager/tests/booking-capacity-race.php
 * Prefix TTBM_TEST_PRO_CHECKOUT=1 to run PRO's copy of the custom checkout.
 * With WooCommerce and Tour Free loaded, the WooCommerce order checks run too.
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
$other_db = null;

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
	// A date-only tour running daily for a month, with the given ticket types.
	$make_tour = static function ($tickets) use ($cpt, $day) {
		$id = wp_insert_post(array('post_type' => $cpt, 'post_status' => 'publish', 'post_title' => 'Capacity race fixture'));
		$meta = array(
			'ttbm_travel_type' => 'repeated',
			'ttbm_travel_repeated_start_date' => $day('+1 day'),
			'ttbm_travel_repeated_end_date' => $day('+30 days'),
			'ttbm_travel_repeated_after' => 1,
			'mep_disable_ticket_time' => 'no',
			'ttbm_ticket_type' => $tickets,
		);
		foreach ($meta as $key => $value) {
			update_post_meta($id, $key, $value);
		}
		return $id;
	};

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
	$created_orders = array();
	add_action('ttbm_custom_order_created', static function ($order_id) use (&$created_orders) {
		$created_orders[] = (int) $order_id;
	});
	// The request an unauthenticated visitor can send to admin-ajax.php?action=ttbm_custom_checkout.
	$book = static function ($tour, $ticket, $date, $qty) use ($process, $checkout) {
		wp_set_current_user(0);
		$_POST = array(
			'ticket_name' => array($ticket),
			'ticket_qty' => array((string) $qty),
			'ttbm_billing_name' => 'Anon Guest',
			'ttbm_billing_email' => 'anon@example.invalid',
			'ttbm_billing_phone' => '5550100',
			'ttbm_start_date' => $date,
			'ttbm_payment_method' => 'offline',
		);
		TTBM_Function::flush_request_cache();
		return $process->invoke($checkout, $tour);
	};
	// Runs $competitor to completion inside $booking, after its seat check and
	// before its order exists -- the reporter's interleaving, made deterministic.
	$race = static function (callable $competitor, callable $booking) {
		$once = static function ($hotel_info) use (&$once, $competitor) {
			remove_filter('ttbm_hotel_info_filter', $once, 1);
			$saved = $_POST;
			$competitor();
			$_POST = $saved;
			return $hotel_info;
		};
		add_filter('ttbm_hotel_info_filter', $once, 1);
		$result = $booking();
		remove_filter('ttbm_hotel_info_filter', $once, 1);
		return $result;
	};
	$sold = static function ($tour, $date, $ticket) {
		TTBM_Function::flush_request_cache();
		return TTBM_Function::get_total_sold($tour, $date, $ticket);
	};
	$rows = static function ($order_id) {
		return count(get_posts(array('post_type' => 'ttbm_booking', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => 'ttbm_order_id', 'meta_value' => $order_id)));
	};
	$ok = static function ($result) {
		return is_array($result) && !empty($result['order_id']);
	};
	$stock_error = static function ($result) {
		return is_wp_error($result) && 'ttbm_insufficient_stock' === $result->get_error_code();
	};

	/* ---- The reported race: a free ticket of capacity 1 ---- */
	$free_tour = $make_tour(array(array('ticket_type_name' => 'Free', 'ticket_type_qty' => 1, 'ticket_type_price' => 0)));
	$d = $day('+4 days');
	$b = null;
	$a = $race(static function () use (&$b, $book, $free_tour, $d) {
		$b = $book($free_tour, 'Free', $d, 1);
	}, static function () use ($book, $free_tour, $d) {
		return $book($free_tour, 'Free', $d, 1);
	});
	$assert($ok($b), 'The booking that completes first gets the seat');
	$assert($stock_error($a), 'The booking that checked first but wrote last is refused');
	$assert(1 === $sold($free_tour, $d, 'Free'), 'Capacity 1 stays at 1 seat sold (sold: ' . $sold($free_tour, $d, 'Free') . ')');
	$lost = end($created_orders);
	$assert('failed' === get_post_status($lost) && 0 === $rows($lost), 'The refused order is marked failed and holds no seat');
	$assert('' !== (string) get_post_meta($lost, '_ttbm_failure_reason', true), 'The refused order keeps the reason');
	$assert('publish' === get_post_status($b['order_id']) && 1 === $rows($b['order_id']), 'The winning order is confirmed with its seat');

	/* ---- Sequential bookings, as before ---- */
	$e = $day('+5 days');
	$assert($ok($book($free_tour, 'Free', $e, 1)), 'A free seat books');
	$assert($stock_error($book($free_tour, 'Free', $e, 1)), 'A sold-out departure is refused');
	$assert(1 === $sold($free_tour, $e, 'Free'), 'Sequential bookings stay at capacity');

	/* ---- The Offline gateway: rows are written while the order is pending ---- */
	$paid_tour = $make_tour(array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 1, 'ticket_type_price' => 20)));
	$b = null;
	$a = $race(static function () use (&$b, $book, $paid_tour, $d) {
		$b = $book($paid_tour, 'Adult', $d, 1);
	}, static function () use ($book, $paid_tour, $d) {
		return $book($paid_tour, 'Adult', $d, 1);
	});
	$assert($ok($b) && 'pending' === $b['state'], 'An Offline booking that completes first is pending with its seat');
	$assert($stock_error($a), 'An Offline booking that wrote last is refused');
	$assert(1 === $sold($paid_tour, $d, 'Adult'), 'An Offline departure of capacity 1 stays at 1 seat sold');

	/* ---- Quantities: the re-check counts what the competitor took ---- */
	$group_tour = $make_tour(array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 3, 'ticket_type_price' => 0)));
	$b = null;
	$a = $race(static function () use (&$b, $book, $group_tour, $d) {
		$b = $book($group_tour, 'Adult', $d, 2);
	}, static function () use ($book, $group_tour, $d) {
		return $book($group_tour, 'Adult', $d, 2);
	});
	$assert($ok($b) && $stock_error($a), '2 + 2 seats on a capacity of 3: the second is refused');
	$assert(2 === $sold($group_tour, $d, 'Adult'), 'Capacity 3 holds the 2 seats sold');

	/* ---- No false refusals: interleaved bookings that fit both book ---- */
	$two_tour = $make_tour(array(array('ticket_type_name' => 'Free', 'ticket_type_qty' => 2, 'ticket_type_price' => 0)));
	$b = null;
	$a = $race(static function () use (&$b, $book, $two_tour, $d) {
		$b = $book($two_tour, 'Free', $d, 1);
	}, static function () use ($book, $two_tour, $d) {
		return $book($two_tour, 'Free', $d, 1);
	});
	$assert($ok($b) && $ok($a), 'Interleaved bookings within capacity both book');
	$assert(2 === $sold($two_tour, $d, 'Free'), 'Capacity 2 is filled exactly');

	/* ---- The booking lock ---- */
	$lock_name = new ReflectionMethod('TTBM_Function', 'booking_lock_name');
	$lock_name->setAccessible(true);
	$name = $lock_name->invoke(null);
	$lock_owner = static function () use ($wpdb, $name) {
		return $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $name));
	};
	$me = $wpdb->get_var('SELECT CONNECTION_ID()');
	$assert(strlen($name) <= 64, 'The lock name fits the 64-character limit');
	$assert(null === $lock_owner(), 'The lock is free between checkouts');
	$assert(true === TTBM_Function::acquire_booking_lock(), 'The lock is acquired');
	$assert($me === $lock_owner(), 'This connection holds the lock');
	$assert(true === TTBM_Function::acquire_booking_lock(), 'A nested acquire shares the lock');
	TTBM_Function::release_booking_lock();
	$assert($me === $lock_owner(), 'The inner release keeps the lock');
	TTBM_Function::release_booking_lock();
	$assert(null === $lock_owner(), 'The outer release frees the lock');
	TTBM_Function::release_booking_lock();
	$assert(null === $lock_owner(), 'An extra release does nothing');

	// A filter that throws while the rows are written must not leave the lock held.
	$throwing = static function () {
		throw new RuntimeException('fixture');
	};
	$throw_tour = $make_tour(array(array('ticket_type_name' => 'Free', 'ticket_type_qty' => 5, 'ticket_type_price' => 0)));
	add_filter('ttbm_user_booking_data_arr', $throwing);
	$threw = false;
	try {
		$book($throw_tour, 'Free', $d, 1);
	} catch (RuntimeException $exception) {
		$threw = true;
	}
	remove_filter('ttbm_user_booking_data_arr', $throwing);
	$assert($threw && null === $lock_owner(), 'An exception while writing releases the lock');
	$assert(true === TTBM_Function::acquire_booking_lock() && $me === $lock_owner(), 'The lock is usable again after an exception');
	TTBM_Function::release_booking_lock();

	/* ---- Another request holds the lock ---- */
	$other_db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
	$assert('1' === (string) $other_db->get_var($other_db->prepare('SELECT GET_LOCK(%s, 0)', $name)), 'A second connection takes the lock');
	add_filter('ttbm_booking_lock_timeout', '__return_zero');
	$busy_tour = $make_tour(array(array('ticket_type_name' => 'Free', 'ticket_type_qty' => 5, 'ticket_type_price' => 0)));
	$busy = $book($busy_tour, 'Free', $d, 1);
	$busy_order = end($created_orders);
	$assert(is_wp_error($busy) && 'ttbm_booking_busy' === $busy->get_error_code(), 'A checkout that cannot get the lock asks the visitor to retry');
	$assert(0 === $rows($busy_order) && 'failed' === get_post_status($busy_order), 'It writes no seat');
	// A paid gateway return or an admin confirming the order is not blocked by a busy lock.
	$finalized = $checkout->finalize_order($busy_order, 'processing', 'offline');
	$assert(true === $finalized && 1 === $rows($busy_order) && 'processing' === get_post_status($busy_order), 'A paid return still records its seats when the lock is busy');
	$other_db->query($other_db->prepare('SELECT RELEASE_LOCK(%s)', $name));
	remove_filter('ttbm_booking_lock_timeout', '__return_zero');

	/* ---- finalize_order() writes an order's seats once ---- */
	$assert(true === $checkout->finalize_order($busy_order, 'processing', 'offline'), 'A replayed finalize succeeds');
	$assert(1 === $rows($busy_order), 'A replayed finalize writes no second seat');

	/* ---- The shared validator ---- */
	$pool_tour = $make_tour(array(array('ticket_type_name' => 'Free', 'ticket_type_qty' => 1, 'ticket_type_price' => 0)));
	$line = array('tour_id' => $pool_tour, 'ticket_info' => array(array('ticket_name' => 'Free', 'ticket_qty' => 1, 'ttbm_date' => $d)), 'hotel_info' => array(), 'date' => $d);
	TTBM_Function::flush_request_cache();
	$assert(array() === TTBM_Function::validate_booking_inventory(array($line)), 'One line within capacity passes');
	$errors = TTBM_Function::validate_booking_inventory(array($line, $line));
	$assert(1 === count($errors) && 'ttbm_insufficient_stock' === $errors[0]->get_error_code(), 'Two lines for the last seat count against each other');
	$errors = TTBM_Function::validate_booking_inventory(array(array('tour_id' => $pool_tour, 'ticket_info' => array(), 'date' => $day('+45 days'))));
	$assert(1 === count($errors) && 'ttbm_invalid_date' === $errors[0]->get_error_code(), 'A services-only line still needs a departure the tour runs');
	$errors = TTBM_Function::validate_booking_inventory(array(array('hotel_request' => array('hotel_id' => $pool_tour, 'check_in' => $d, 'check_out' => $e, 'rooms' => array('Room' => 1)))));
	$assert(1 === count($errors) && 'ttbm_invalid_hotel' === $errors[0]->get_error_code(), 'Hotel-only lines go to the room check');

	/* ---- WooCommerce: the order's rows (only when WooCommerce + Tour are loaded) ---- */
	if ($ttbm_test_wc) {
		$wc_tour = $make_tour(array(array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 1, 'ticket_type_price' => 20)));
		$make_order = static function () use ($wc_tour, $d) {
			$order = wc_create_order(array('status' => 'pending'));
			$item = new WC_Order_Item_Product();
			$item->set_name('Capacity race fixture');
			$item->set_quantity(1);
			$item->add_meta_data('_ttbm_id', $wc_tour);
			$item->add_meta_data('_ttbm_date', $d);
			$item->add_meta_data('_ttbm_ticket_info', array(array('ticket_name' => 'Adult', 'ticket_price' => 20, 'ticket_qty' => 1, 'ttbm_date' => $d)));
			$item->add_meta_data('_ttbm_hotel_info', array());
			$item->add_meta_data('_ttbm_user_info', array());
			$item->add_meta_data('_ttbm_service_info', array());
			$order->add_item($item);
			$order->save();
			return $order;
		};
		$placed = static function ($order, $hook) {
			try {
				if ('woocommerce_store_api_checkout_order_processed' === $hook) {
					do_action($hook, $order);
				} else {
					do_action($hook, $order->get_id(), array(), $order);
				}
			} catch (Exception $exception) {
				return $exception;
			}
			return null;
		};
		wc_maybe_define_constant('WOOCOMMERCE_CHECKOUT', true);
		$first = $make_order();
		$assert(null === $placed($first, 'woocommerce_checkout_order_processed'), 'A WooCommerce order with a free seat is placed');
		$assert(1 === $rows($first->get_id()), 'It writes its seat');

		$second = $make_order();
		$stopped = $placed($second, 'woocommerce_checkout_order_processed');
		$assert($stopped instanceof Exception && false !== strpos($stopped->getMessage(), 'no longer available'), 'A classic checkout for a seat taken since validation is stopped before payment');
		$assert(0 === $rows($second->get_id()), 'The stopped order writes no seat');

		$third = $make_order();
		$stopped = $placed($third, 'woocommerce_store_api_checkout_order_processed');
		$route_exception = 'Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		$assert($stopped instanceof $route_exception && 409 === $stopped->getCode() && 'ttbm_insufficient_stock' === $stopped->getErrorCode(), 'A block checkout for a taken seat gets a 409 ttbm_insufficient_stock');
		$assert(0 === $rows($third->get_id()), 'The stopped block-checkout order writes no seat');
		$assert(1 === $sold($wc_tour, $d, 'Adult'), 'The WooCommerce departure stays at capacity');
	}
} catch (Throwable $error) {
	$failures[] = 'Unexpected ' . get_class($error) . ': ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine();
} finally {
	if ($other_db) {
		$other_db->close();
	}
	$_POST = $saved_post;
	$_REQUEST = $saved_request;
	wp_set_current_user($saved_user);
}

if ($failures) {
	WP_CLI::error(count($failures) . " of {$checks} capacity race checks failed:\n- " . implode("\n- ", $failures));
}
WP_CLI::success("Capacity race regression checks passed: {$checks}" . ($ttbm_test_wc ? ' (Custom Payment + WooCommerce).' : (getenv('TTBM_TEST_PRO_CHECKOUT') ? ' (PRO Custom Payment).' : ' (Custom Payment).')));
