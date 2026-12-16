<?php
/**
 * wp eval-file /absolute/path/to/tests/hotel-linked-product-ownership.php
 * Run with WooCommerce and Tour Booking Manager active.
 *
 * A hotel save only ever syncs (publishes, renames, re-prices) the hotel's own
 * hidden WooCommerce product: the one whose link_ttbm_id points back at the
 * hotel. link_wc_product, link_ttbm_id and check_if_run_once cannot be written
 * through core's Custom Fields (the meta[] fields of the edit form or the
 * add-meta AJAX).
 *
 * Fixtures are deleted afterwards. TTBM_TEST_SOFT=1 logs every failure and
 * keeps going.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!class_exists('TTBM_Hidden_Hotel_Product') || !class_exists('WC_Product')) {
	WP_CLI::error('Activate WooCommerce and Tour Booking Manager before running this test.');
}
require_once ABSPATH . 'wp-admin/includes/post.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$checks = 0;
$failed = 0;
$soft = (bool) getenv('TTBM_TEST_SOFT');
$assert = static function ($condition, $message) use (&$checks, &$failed, $soft) {
	if (!$condition) {
		if (!$soft) {
			throw new RuntimeException($message);
		}
		$failed++;
		WP_CLI::log('FAIL ' . $message);
		return;
	}
	$checks++;
	WP_CLI::log('PASS ' . $message);
};

$posts = array();
$users = array();
$suffix = wp_generate_password(6, false);
$user = static function ($role) use (&$users, $suffix) {
	$id = wp_insert_user(array(
		'user_login' => 'ttbmlink_' . $role . '_' . $suffix,
		'user_pass' => wp_generate_password(),
		'user_email' => 'ttbmlink_' . $role . '_' . $suffix . '@example.test',
		'role' => $role,
	));
	$users[] = $id;
	return $id;
};
$own_products = static function ($hotel_id) {
	return get_posts(array('post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => 'link_ttbm_id', 'meta_value' => $hotel_id));
};
$meta_row = static function ($post_id, $key) {
	global $wpdb;
	return (int) $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $post_id, $key));
};
// The hotel edit screen's "Save Draft": core edit_post() with the hotel nonce,
// optionally carrying core Custom Fields rows (meta[<row id>][key|value]).
$save_hotel_form = static function ($hotel_id, $extra = array()) {
	$post = get_post($hotel_id);
	$_POST = array_merge(array(
		'post_ID' => $hotel_id,
		'post_type' => 'ttbm_hotel',
		'action' => 'editpost',
		'original_post_status' => $post->post_status,
		'post_status' => $post->post_status,
		'post_title' => $post->post_title,
		'content' => $post->post_content,
		'ttbm_hotel_type_nonce' => wp_create_nonce('ttbm_hotel_type_nonce'),
	), $extra);
	$_REQUEST = $_POST;
	try {
		edit_post();
	} finally {
		$_POST = array();
		$_REQUEST = array();
	}
	clean_post_cache($hotel_id);
};

$admin = $user('administrator');
$contributor = $user('contributor');

try {
	wp_set_current_user($admin);
	$target_product = new WC_Product_Simple();
	$target_product->set_name('Travel Adapter fixture');
	$target_product->set_regular_price('49');
	$target_product->set_status('publish');
	$target_product_id = $target_product->save();
	$posts[] = $target_product_id;
	$target_slug = get_post_field('post_name', $target_product_id);
	$draft = wp_insert_post(array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Autumn price list fixture'));
	$private = wp_insert_post(array('post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Staff notes fixture'));
	$published = wp_insert_post(array('post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Opening hours fixture'));
	array_push($posts, $draft, $private, $published);
	$published_slug = get_post_field('post_name', $published);

	/* ── 1. Core Custom Fields cannot write the link keys ─────────────────────────── */
	foreach (array('link_wc_product', 'link_ttbm_id', 'check_if_run_once') as $key) {
		$assert(is_protected_meta($key, 'post'), "custom fields: '$key' is protected meta");
	}
	$assert(!is_protected_meta('ordinary_custom_field', 'post'), 'custom fields: unrelated keys stay editable');

	wp_set_current_user($contributor);
	$hotel = wp_insert_post(array('post_type' => 'ttbm_hotel', 'post_status' => 'draft', 'post_title' => 'POC hotel fixture', 'post_author' => $contributor));
	$posts[] = $hotel;
	$_POST = array('metakeyinput' => 'link_wc_product', 'metavalue' => (string) $target_product_id);
	$added = add_meta($hotel);
	$_POST = array();
	$assert(false === $added && '' === get_post_meta($hotel, 'link_wc_product', true), 'custom fields: core add_meta() refuses link_wc_product on the Contributor\'s hotel');

	/* ── 2. The first save makes the hotel's own hidden product ───────────────────── */
	$save_hotel_form($hotel);
	$own = $own_products($hotel);
	$own_id = (int) get_post_meta($hotel, 'link_wc_product', true);
	$assert(1 === count($own) && $own_id === (int) $own[0] && 'publish' === get_post_status($own_id), 'first save: the hotel gets one published hidden product of its own');
	$row = $meta_row($hotel, 'link_wc_product');
	$assert($row > 0, 'first save: the hotel has a link_wc_product row');

	/* ── 3. The report: meta[<row>] on the hotel's Save Draft aimed at others' content */
	foreach (array(
		'a published product' => $target_product_id,
		'a draft post' => $draft,
		'a private post' => $private,
		'a published post' => $published,
	) as $label => $target) {
		$save_hotel_form($hotel, array('meta' => array($row => array('key' => 'link_wc_product', 'value' => (string) $target))));
		clean_post_cache($target);
		$assert((int) get_post_meta($hotel, 'link_wc_product', true) === $own_id, "report path ($label): the hotel stays linked to its own product");
	}
	$product_after = wc_get_product($target_product_id);
	$assert(
		'Travel Adapter fixture' === $product_after->get_name()
		&& $target_slug === $product_after->get_slug()
		&& '49' === (string) $product_after->get_regular_price()
		&& '49' === (string) $product_after->get_price()
		&& !$product_after->get_virtual()
		&& !$product_after->get_sold_individually()
		&& 'taxable' === $product_after->get_tax_status(),
		'report path: the targeted product keeps its title, slug, price, tax status and type'
	);
	$assert('draft' === get_post_status($draft) && 'private' === get_post_status($private), 'report path: the draft and private posts are not published');
	$assert('Opening hours fixture' === get_the_title($published) && $published_slug === get_post_field('post_name', $published), 'report path: the published post keeps its title and slug');

	/* ── 4. The handler itself, with the link already pointing elsewhere ──────────── */
	// For example a link written before this fix, or by a direct database edit.
	update_post_meta($hotel, 'link_wc_product', $target_product_id);
	$save_hotel_form($hotel);
	clean_post_cache($target_product_id);
	$assert('Travel Adapter fixture' === get_the_title($target_product_id) && '49' === (string) wc_get_product($target_product_id)->get_price(), 'stored foreign link: the product is not synced');
	$assert((int) get_post_meta($hotel, 'link_wc_product', true) === $own_id, 'stored foreign link: the hotel is re-pointed at its own product');
	update_post_meta($hotel, 'link_wc_product', $draft);
	$save_hotel_form($hotel);
	$assert('draft' === get_post_status($draft) && 'Autumn price list fixture' === get_the_title($draft), 'stored foreign link: a draft post is neither published nor renamed');
	delete_post_meta($hotel, 'link_wc_product');
	$save_hotel_form($hotel);
	$assert((int) get_post_meta($hotel, 'link_wc_product', true) === $own_id && 1 === count($own_products($hotel)), 'missing link: the hotel finds its own product again instead of making a second one');

	/* ── 5. Normal use still works ────────────────────────────────────────────────── */
	wp_set_current_user($admin);
	$admin_hotel = wp_insert_post(array('post_type' => 'ttbm_hotel', 'post_status' => 'publish', 'post_title' => 'Admin hotel fixture'));
	$posts[] = $admin_hotel;
	$save_hotel_form($admin_hotel);
	$admin_product = (int) get_post_meta($admin_hotel, 'link_wc_product', true);
	$assert($admin_product > 0 && 'product' === get_post_type($admin_product) && $admin_hotel === (int) get_post_meta($admin_product, 'link_ttbm_id', true), 'admin hotel: linked to a product that points back at it');
	wp_update_post(array('ID' => $admin_product, 'post_status' => 'draft'));
	wp_update_post(array('ID' => $admin_hotel, 'post_title' => 'Admin hotel fixture renamed'));
	$save_hotel_form($admin_hotel);
	clean_post_cache($admin_product);
	$assert('publish' === get_post_status($admin_product) && 'Admin hotel fixture renamed' === get_the_title($admin_product), 'admin hotel: its own product is re-published and takes the hotel title');
	$assert('0' === (string) get_post_meta($admin_product, '_price', true) && 'yes' === get_post_meta($admin_product, '_virtual', true), 'admin hotel: its own product is still synced as a hidden product');
	$assert($own_id !== $admin_product, 'admin hotel: hotels do not share products');
} finally {
	$_POST = array();
	$_REQUEST = array();
	wp_set_current_user(0);
	foreach ($posts as $id) {
		if ('ttbm_hotel' === get_post_type($id)) {
			foreach ($own_products($id) as $pid) {
				wp_delete_post($pid, true);
			}
		}
		wp_delete_post($id, true);
	}
	foreach ($users as $uid) {
		wp_delete_user($uid);
	}
}

WP_CLI::log(sprintf('%d checks, %d passed, %d failed.', $checks + $failed, $checks, $failed));
if ($failed) {
	WP_CLI::error('Hotel linked product checks failed.');
}
WP_CLI::success('Hotel linked product checks passed.');
