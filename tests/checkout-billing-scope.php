<?php
/**
 * wp eval-file /absolute/path/to/tests/checkout-billing-scope.php
 * Run with WooCommerce and Tour Free active (EventPress optional).
 *
 * "Show Billing Info" off must remove WooCommerce's billing fields only from
 * carts holding a tour or hotel booking. add_cart_item_data() stamps ttbm_id
 * on every product added to the cart, so before the fix an EventPress ticket
 * or a plain product also lost its billing fields (no customer email, and
 * card gateways then failed for lack of billing details).
 *
 * The cart lines are built by TTBM's registered add-to-cart callback, so they
 * carry the same ttbm_id a live cart (or a cart saved in a
 * session before the fix) carries. Fixtures run in a rolled-back transaction;
 * the cart and payment settings are restored afterwards.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!class_exists('TTBM_Payment_Settings') || !function_exists('WC')) {
	WP_CLI::error('Activate WooCommerce and Tour Booking Manager before running this test.');
}
if (!WC()->cart && function_exists('wc_load_cart')) {
	wc_load_cart();
}
if (!WC()->cart) {
	WP_CLI::error('WooCommerce cart could not be loaded.');
}
// The first get_cart() call loads the session cart over cart_contents; do it
// now so the fixture lines set below are what the filter actually sees.
WC()->cart->get_cart();

global $wpdb;
$checks = 0;
$failures = array();
$saved_cart = WC()->cart->cart_contents;
$saved_settings = get_option('ttbm_payment_settings', null);
$assert = static function ($condition, $message) use (&$checks, &$failures) {
	$checks++;
	if (!$condition) {
		$failures[] = $message;
		WP_CLI::log('FAIL ' . $message);
	}
};
$make_product = static function ($title) {
	$product_id = wp_insert_post(array('post_type' => 'product', 'post_status' => 'publish', 'post_title' => $title));
	foreach (array('_price' => 10, '_regular_price' => 10, '_virtual' => 'yes', '_stock_status' => 'instock') as $key => $value) {
		update_post_meta($product_id, $key, $value);
	}
	return $product_id;
};
$link = static function ($post_type, $title, $back_link_key) use ($make_product) {
	$post_id = wp_insert_post(array('post_type' => $post_type, 'post_status' => 'publish', 'post_title' => $title));
	$product_id = $make_product($title . ' product');
	update_post_meta($post_id, 'link_wc_product', $product_id);
	update_post_meta($product_id, $back_link_key, $post_id);
	return $product_id;
};
// TTBM's own registered callbacks. Only they run: EventPress validates a real
// ticket selection in woocommerce_add_cart_item_data and rejects a bare
// fixture line, which is not what this test is about.
$ttbm_callback = static function ($hook, $class, $method) {
	foreach ((array) ($GLOBALS['wp_filter'][$hook]->callbacks ?? array()) as $callbacks) {
		foreach ($callbacks as $callback) {
			if (is_array($callback['function']) && $callback['function'][0] instanceof $class && $method === $callback['function'][1]) {
				return $callback['function'];
			}
		}
	}
	return null;
};
$ttbm_cart_item_data = $ttbm_callback('woocommerce_add_cart_item_data', 'TTBM_Woocommerce', 'add_cart_item_data');
// Only TTBM's own checkout-fields callback runs: other plugins on the bench
// (eCab re-injects billing fields at priority 999) would mask the result.
$ttbm_checkout_fields = $ttbm_callback('woocommerce_checkout_fields', 'TTBM_Payment_Settings', 'maybe_hide_billing_fields');
if (!$ttbm_checkout_fields) {
	WP_CLI::error('TTBM_Payment_Settings::maybe_hide_billing_fields is not hooked.');
}
if (!$ttbm_cart_item_data) {
	WP_CLI::error('TTBM_Woocommerce::add_cart_item_data is not hooked.');
}
// A cart line as WooCommerce builds it on add-to-cart, with TTBM's cart data.
$line = static function ($product_id) use ($ttbm_cart_item_data) {
	$data = (array) call_user_func($ttbm_cart_item_data, array(), $product_id, 0, 1);
	return array_merge($data, array(
		'key' => 'line-' . $product_id,
		'product_id' => $product_id,
		'variation_id' => 0,
		'quantity' => 1,
		'data' => wc_get_product($product_id),
	));
};
$billing_kept = static function (array $product_ids) use ($line, $ttbm_checkout_fields) {
	$cart = array();
	foreach ($product_ids as $product_id) {
		$item = $line($product_id);
		$cart[$item['key']] = $item;
	}
	WC()->cart->cart_contents = $cart;
	if (count(WC()->cart->get_cart()) !== count($cart)) {
		WP_CLI::error('The fixture cart was replaced before the checkout fields were built.');
	}
	$fields = call_user_func($ttbm_checkout_fields, array(
		'billing' => array('billing_email' => array('required' => true)),
		'order' => array(),
	));
	return isset($fields['billing']['billing_email']);
};
$set_show_billing = static function ($value) {
	$opts = (array) get_option('ttbm_payment_settings', array());
	$opts['ttbm_payment_show_billing_info'] = $value;
	update_option('ttbm_payment_settings', $opts);
};

$wpdb->query('START TRANSACTION');
try {
	$tour_product = $link(TTBM_Function::get_cpt_name(), 'Billing scope tour', 'link_ttbm_id');
	$hotel_product = $link('ttbm_hotel', 'Billing scope hotel', 'link_ttbm_id');
	$event_product = $link('mep_events', 'Billing scope event', 'link_mep_event');
	$plain_product = $make_product('Billing scope plain product');

	// The stray stamp this fix has to tolerate (it is also in carts saved before it).
	$event_line = $line($event_product);
	$assert(!empty($event_line['ttbm_id']), 'Precondition: add_cart_item_data no longer stamps ttbm_id on a non-tour line; update this test.');

	$set_show_billing('off');
	$assert($billing_kept(array($event_product)), 'Show Billing Info off removed billing fields from an EventPress ticket cart.');
	$assert($billing_kept(array($plain_product)), 'Show Billing Info off removed billing fields from a plain WooCommerce product cart.');
	$assert($billing_kept(array($event_product, $plain_product)), 'Show Billing Info off removed billing fields from a cart with no tour or hotel.');
	$assert(!$billing_kept(array($tour_product)), 'Show Billing Info off kept billing fields on a tour cart.');
	$assert(!$billing_kept(array($hotel_product)), 'Show Billing Info off kept billing fields on a hotel cart.');
	$assert(!$billing_kept(array($event_product, $tour_product)), 'Show Billing Info off kept billing fields on a cart that also holds a tour.');
	WC()->cart->cart_contents = array();
	$assert($billing_kept(array()), 'Show Billing Info off removed billing fields from an empty cart.');

	$set_show_billing('on');
	$assert($billing_kept(array($tour_product)), 'Show Billing Info on removed billing fields from a tour cart.');
	$assert($billing_kept(array($event_product)), 'Show Billing Info on removed billing fields from an EventPress ticket cart.');
} finally {
	$wpdb->query('ROLLBACK');
	WC()->cart->cart_contents = $saved_cart;
	if (null === $saved_settings) {
		delete_option('ttbm_payment_settings');
	} else {
		update_option('ttbm_payment_settings', $saved_settings);
	}
	wp_cache_flush();
}
if ($failures) {
	WP_CLI::error(count($failures) . ' of ' . $checks . ' checkout billing scope checks failed.');
}
WP_CLI::success($checks . ' checkout billing scope checks passed.');
