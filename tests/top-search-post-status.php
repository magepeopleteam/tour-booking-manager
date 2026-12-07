<?php
/**
 * Regression test for unpublished tour disclosure in admin-ajax search queries.
 *
 * Run with WP-CLI, with application plugins disabled:
 * wp --skip-plugins --skip-themes eval-file wp-content/plugins/tour-booking-manager/tests/top-search-post-status.php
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
require_once $ttbm_test_root . '/inc/TTBM_Tour_List.php';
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

global $wpdb;
$wpdb->query('START TRANSACTION');
register_shutdown_function(static function () use ($wpdb) {
	$wpdb->query('ROLLBACK');
});

try {
	(new ReflectionClass('TTBM_CPT'))->newInstanceWithoutConstructor()->ttbm_cpt();
	foreach (array('ttbm_tour_cat', 'ttbm_tour_org', 'ttbm_tour_location', 'ttbm_tour_activities', 'ttbm_tour_tag', 'ttbm_tour_features_list') as $tax) {
		if (!taxonomy_exists($tax)) {
			register_taxonomy($tax, 'ttbm_tour');
		}
	}
	$ttbm_test_assert(is_admin(), 'Expected is_admin() === true in admin-ajax simulation.');

	$future_date = gmdate('Y-m-d', strtotime('+10 days'));
	$loc_name    = 'TestLoc-' . wp_generate_password(6, false);

	$pub_id = wp_insert_post(array(
		'post_type'   => 'ttbm_tour',
		'post_status' => 'publish',
		'post_title'  => 'PUBTOUR-111',
	));
	$draft_id = wp_insert_post(array(
		'post_type'   => 'ttbm_tour',
		'post_status' => 'draft',
		'post_title'  => 'DRAFT-TOUR-222',
	));
	$pending_id = wp_insert_post(array(
		'post_type'   => 'ttbm_tour',
		'post_status' => 'pending',
		'post_title'  => 'PENDING-TOUR-333',
	));
	$future_id = wp_insert_post(array(
		'post_type'   => 'ttbm_tour',
		'post_status' => 'future',
		'post_date'   => gmdate('Y-m-d H:i:s', strtotime('+5 days')),
		'post_title'  => 'FUTURE-TOUR-444',
	));
	$private_id = wp_insert_post(array(
		'post_type'   => 'ttbm_tour',
		'post_status' => 'private',
		'post_title'  => 'PRIVATE-TOUR-555',
	));

	foreach (array($pub_id, $draft_id, $pending_id, $future_id, $private_id) as $tid) {
		$ttbm_test_assert($tid > 0 && !is_wp_error($tid), 'Fixture tour creation failed.');
		update_post_meta($tid, 'ttbm_upcoming_date', $future_date);
		update_post_meta($tid, 'ttbm_location_name', $loc_name);
	}

	// 1. Anonymous user in admin-ajax context.
	wp_set_current_user(0);

	$top_q = TTBM_Query::ttbm_query_for_top_search(50, 'ASC', 'date', '', '', '', '');
	$top_ids = wp_list_pluck($top_q->posts, 'ID');
	$ttbm_test_assert(in_array($pub_id, $top_ids, true), 'Published tour missing from ttbm_query_for_top_search().');
	$ttbm_test_assert(!in_array($draft_id, $top_ids, true), 'Draft tour leaked in ttbm_query_for_top_search().');
	$ttbm_test_assert(!in_array($pending_id, $top_ids, true), 'Pending tour leaked in ttbm_query_for_top_search().');
	$ttbm_test_assert(!in_array($future_id, $top_ids, true), 'Scheduled tour leaked in ttbm_query_for_top_search().');
	$ttbm_test_assert(!in_array($private_id, $top_ids, true), 'Private tour leaked in ttbm_query_for_top_search().');

	$main_q = TTBM_Query::ttbm_query(50, 'ASC');
	$main_ids = wp_list_pluck($main_q->posts, 'ID');
	$ttbm_test_assert(in_array($pub_id, $main_ids, true), 'Published tour missing from ttbm_query().');
	$ttbm_test_assert(!in_array($draft_id, $main_ids, true), 'Draft tour leaked in ttbm_query().');
	$ttbm_test_assert(!in_array($pending_id, $main_ids, true), 'Pending tour leaked in ttbm_query().');
	$ttbm_test_assert(!in_array($future_id, $main_ids, true), 'Scheduled tour leaked in ttbm_query().');
	$ttbm_test_assert(!in_array($private_id, $main_ids, true), 'Private tour leaked in ttbm_query().');

	$loc_q = TTBM_Query::get_all_tour_in_location($loc_name, '', 'ids');
	$loc_ids = array_map('intval', $loc_q->posts);
	$ttbm_test_assert(in_array($pub_id, $loc_ids, true), 'Published tour missing from get_all_tour_in_location().');
	$ttbm_test_assert(!in_array($draft_id, $loc_ids, true), 'Draft tour leaked in get_all_tour_in_location().');
	$ttbm_test_assert(!in_array($pending_id, $loc_ids, true), 'Pending tour leaked in get_all_tour_in_location().');
	$ttbm_test_assert(!in_array($future_id, $loc_ids, true), 'Scheduled tour leaked in get_all_tour_in_location().');
	$ttbm_test_assert(!in_array($private_id, $loc_ids, true), 'Private tour leaked in get_all_tour_in_location().');

	// 2. End-to-end ajax_top_search() handler with valid nonce vs invalid nonce.
	$shortcode = new TTBM_Shortcode();
	$_GET['ttbm_search_nonce'] = 'invalid-nonce';
	$_REQUEST['ttbm_search_nonce'] = 'invalid-nonce';
	$rejected = false;
	try {
		$shortcode->ajax_top_search();
	} catch (RuntimeException $e) {
		$rejected = ('request_rejected' === $e->getMessage());
	}
	$ttbm_test_assert($rejected, 'ajax_top_search() accepted an invalid nonce.');

	$nonce = wp_create_nonce('ttbm_search_nonce');
	$_GET['ttbm_search_nonce'] = $nonce;
	$_REQUEST['ttbm_search_nonce'] = $nonce;
	ob_start();
	try {
		$shortcode->ajax_top_search();
	} catch (RuntimeException $e) {
		$ttbm_test_assert('request_rejected' === $e->getMessage(), 'Unexpected ajax_top_search() failure: ' . $e->getMessage());
	}
	$ajax_html = ob_get_clean();
	$ttbm_test_assert(false !== strpos($ajax_html, 'PUBTOUR-111'), 'ajax_top_search() omitted published tour.');
	$ttbm_test_assert(false === strpos($ajax_html, 'DRAFT-TOUR-222'), 'ajax_top_search() leaked draft tour.');
	$ttbm_test_assert(false === strpos($ajax_html, 'PENDING-TOUR-333'), 'ajax_top_search() leaked pending tour.');
	$ttbm_test_assert(false === strpos($ajax_html, 'FUTURE-TOUR-444'), 'ajax_top_search() leaked scheduled tour.');
	$ttbm_test_assert(false === strpos($ajax_html, 'PRIVATE-TOUR-555'), 'ajax_top_search() leaked private tour.');

	// 3. Private tours visible to logged-in user when setting is enabled, still never draft/pending/future.
	add_filter('ttbm_private_tours_visible_to_user', static function ($visible, $uid) {
		return ((int) $uid) > 0;
	}, 10, 2);

	wp_set_current_user(0);
	$anon_priv_q = TTBM_Query::ttbm_query_for_top_search(50, 'ASC', 'date', '', '', '', '');
	$anon_priv_ids = wp_list_pluck($anon_priv_q->posts, 'ID');
	$ttbm_test_assert(!in_array($private_id, $anon_priv_ids, true), 'Anonymous user saw private tour.');

	$sub_id = wp_insert_user(array(
		'user_login' => 'ttbm_sub_' . wp_generate_password(6, false),
		'user_pass'  => wp_generate_password(12),
		'role'       => 'subscriber',
	));
	$ttbm_test_assert($sub_id > 0 && !is_wp_error($sub_id), 'Subscriber creation failed.');
	wp_set_current_user($sub_id);

	$sub_q = TTBM_Query::ttbm_query_for_top_search(50, 'ASC', 'date', '', '', '', '');
	$sub_ids = wp_list_pluck($sub_q->posts, 'ID');
	$ttbm_test_assert(in_array($pub_id, $sub_ids, true), 'Subscriber missed published tour.');
	$ttbm_test_assert(in_array($private_id, $sub_ids, true), 'Subscriber missed private tour when enabled.');
	$ttbm_test_assert(!in_array($draft_id, $sub_ids, true), 'Subscriber saw draft tour.');
	$ttbm_test_assert(!in_array($pending_id, $sub_ids, true), 'Subscriber saw pending tour.');
	$ttbm_test_assert(!in_array($future_id, $sub_ids, true), 'Subscriber saw scheduled tour.');

	WP_CLI::success("Top search post_status regression checks passed: {$ttbm_test_checks}");
} finally {
	$wpdb->query('ROLLBACK');
}
