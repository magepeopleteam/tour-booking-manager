<?php
/**
 * wp eval-file /absolute/path/to/tests/order-item-plain-text.php
 * Run with WooCommerce and Tour Free active, with or without PRO.
 *
 * Text typed by a guest or a tour author must stay text when WooCommerce prints
 * order item details (order screen, emails, My Account). WooCommerce prints them
 * through rawurldecode() and wp_kses_post(), so "<" + form feed and "%3C" both
 * have to survive as text, on new orders and on orders stored by older versions.
 *
 * Fixtures run in a rolled-back transaction.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!class_exists('TTBM_Hotel_Booking') || !class_exists('WC_Order')) {
	WP_CLI::error('Activate WooCommerce and Tour Booking Manager before running this test.');
}

$checks = 0;
$failures = 0;
$assert = static function ($condition, $message) use (&$checks, &$failures) {
	$checks++;
	if (!$condition) {
		$failures++;
	}
	WP_CLI::log(($condition ? 'PASS ' : 'FAIL ') . $message);
};
// Display values of an item as WooCommerce prints them, keyed by label. Tickets
// and services share labels by default, so rows with one label are joined.
$shown = static function ($item) {
	$item = new WC_Order_Item_Product($item->get_id());
	$rows = array();
	foreach ($item->get_formatted_meta_data('_', true) as $row) {
		if (isset($rows[$row->key])) {
			$rows[$row->key]->display_value .= $row->display_value;
		} else {
			$rows[$row->key] = $row;
		}
	}
	return $rows;
};
// Elements other than WooCommerce's own <p>, and the visible text.
$parse = static function ($html) {
	$doc = new DOMDocument();
	libxml_use_internal_errors(true);
	$doc->loadHTML('<?xml encoding="utf-8"?><section>' . $html . '</section>');
	libxml_clear_errors();
	$tags = array();
	foreach ($doc->getElementsByTagName('section')->item(0)->getElementsByTagName('*') as $el) {
		$tags[] = $el->nodeName;
	}
	return array(array_values(array_diff($tags, array('p', 'br'))), trim($doc->getElementsByTagName('section')->item(0)->textContent));
};
$new_item = static function ($order, $product_id) {
	$item = new WC_Order_Item_Product();
	$item->set_name('Fixture');
	$item->set_product_id($product_id);
	$item->set_quantity(1);
	return $item;
};

$bad = array(
	'form feed' => "<\fdiv class=\"tagsdiv\" id=\"zz\">x<\f/div>",
	'space' => '< div class="tagsdiv" id="zz">x< /div>',
	'tab' => "<\tdiv class=\"tagsdiv\" id=\"zz\">x<\t/div>",
	'percent sequence' => '%3C%0Cdiv class="tagsdiv" id="zz"%3Ex%3C%0C/div%3E',
	'plain tag' => '<div class="tagsdiv" id="zz">x</div>',
);

global $wpdb;
$wpdb->query('START TRANSACTION');
try {
	$hotel_id = wp_insert_post(array('post_type' => 'ttbm_hotel', 'post_status' => 'publish', 'post_title' => 'Plain text hotel'));
	$product_id = wp_insert_post(array('post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Plain text product'));
	update_post_meta($hotel_id, 'link_wc_product', $product_id);
	update_post_meta($product_id, 'link_ttbm_id', $hotel_id);
	$tour_id = wp_insert_post(array('post_type' => TTBM_Function::get_cpt_name(), 'post_status' => 'publish', 'post_title' => 'Plain text tour'));

	$hotel_order = static function ($first, $last) use ($new_item, $product_id) {
		$order = wc_create_order();
		$order->set_billing_first_name($first);
		$order->set_billing_last_name($last);
		$item = $new_item($order, $product_id);
		do_action('woocommerce_checkout_create_order_line_item', $item, 'fixture', array('ttbm_hotel_booking' => 'yes', 'ttbm_hotel_id' => $product_id), $order);
		$order->add_item($item);
		$order->save();
		return $item;
	};
	foreach ($bad as $name => $text) {
		$rows = $shown($hotel_order($text, 'Lee'));
		list($tags, $visible) = $parse($rows['Customer Name']->display_value ?? '');
		$assert(array() === $tags && false !== strpos($visible, 'Lee'), "hotel order: guest name stays text ($name)");
	}
	$rows = $shown($hotel_order("Zoë \"Zed\"", "O'Brien & Co 50% 100%25"));
	list($tags, $visible) = $parse($rows['Customer Name']->display_value ?? '');
	$assert(array() === $tags && "Zoë \"Zed\" O'Brien & Co 50% 100%25" === html_entity_decode(str_replace(array('“', '”', '’'), array('"', '"', "'"), $visible), ENT_QUOTES), 'hotel order: ordinary name reads unchanged - ' . $visible);

	$tour_order = static function ($text) use ($new_item, $product_id, $tour_id) {
		update_post_meta($tour_id, 'ttbm_location_name', wp_slash($text));
		$order = wc_create_order();
		$item = $new_item($order, $product_id);
		do_action('woocommerce_checkout_create_order_line_item', $item, 'fixture', array(
			'ttbm_id' => $tour_id,
			'ttbm_date' => gmdate('Y-m-d', time() + WEEK_IN_SECONDS),
			'ttbm_ticket_info' => array(array('ticket_name' => $text, 'ticket_qty' => 2, 'ticket_price' => 10)),
			'ttbm_extra_service_info' => array(array('service_name' => $text, 'service_qty' => 1, 'service_price' => 5)),
		), $order);
		$order->add_item($item);
		$order->save();
		return $item;
	};
	$location_label = TTBM_Function::get_name() . ' ' . esc_html__('Location', 'tour-booking-manager');
	$text_labels = array($location_label, TTBM_Function::ticket_name_text(), TTBM_Function::service_name_text());
	foreach ($bad as $name => $text) {
		$rows = $shown($tour_order($text));
		foreach ($text_labels as $label) {
			// Post meta is read back sanitized, so a location may lose its markup or be empty.
			$html = $rows[$label]->display_value ?? ($label === $location_label ? 'removed' : '<div>');
			$assert(array() === $parse($html)[0], "tour order: $label stays text ($name)");
		}
	}
	$rows = $shown($tour_order('Adult & Child'));
	$assert(0 === strpos($parse($rows[TTBM_Function::ticket_name_text()]->display_value)[1], 'Adult & Child'), 'tour order: ordinary ticket name reads unchanged');
	$price = $rows[TTBM_Function::ticket_price_text()]->display_value ?? '';
	$assert(in_array('span', $parse($price)[0], true) && false !== strpos($parse($price)[1], ' x 2)'), 'tour order: price keeps its markup');
	$info = $tour_order('Adult & Child')->get_meta('_ttbm_ticket_info', true);
	$assert('Adult & Child' === $info[0]['ticket_name'], 'tour order: internal booking data is not escaped');

	// Orders stored by older versions hold the text as it was typed.
	$stored = static function ($metas) use ($new_item, $product_id) {
		$order = wc_create_order();
		$item = $new_item($order, $product_id);
		foreach ($metas as $key => $value) {
			$item->add_meta_data($key, $value);
		}
		$order->add_item($item);
		$order->save();
		return $item;
	};
	unset($bad['plain tag']);
	foreach ($bad as $name => $text) {
		$rows = $shown($stored(array('Customer Name' => $text . ' Lee')));
		$assert(array() === $parse($rows['Customer Name']->display_value)[0], "older hotel order: guest name is shown as text ($name)");
		$rows = $shown($stored(array('_ttbm_id' => $tour_id, 'Guest Name' => $text)));
		$assert(array() === $parse($rows['Guest Name']->display_value)[0], "older tour order: attendee field is shown as text ($name)");
	}
	$rows = $shown($stored(array('_ttbm_id' => $tour_id, 'Price' => '<span class="amount">10</span>')));
	$assert(array('span') === $parse($rows['Price']->display_value)[0], 'older tour order: price keeps its markup');
	$rows = $shown($stored(array('Note' => '< b>other plugin< /b>')));
	$assert(array('b') === $parse($rows['Note']->display_value)[0], 'order lines of other products are not changed');
} finally {
	$wpdb->query('ROLLBACK');
	wp_cache_flush();
}
if ($failures) {
	WP_CLI::error(sprintf('%d of %d checks failed.', $failures, $checks));
}
WP_CLI::success(sprintf('%d checks passed.', $checks));
