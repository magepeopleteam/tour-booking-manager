<?php
/**
 * Run with WP-CLI, with application plugins disabled:
 * wp --skip-plugins --skip-themes eval-file wp-content/plugins/tour-booking-manager/tests/place-publish-capability.php
 * Fixtures run in a rolled-back transaction.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!defined('DOING_AJAX')) {
	define('DOING_AJAX', true);
}

$ttbm_test_root = dirname(__DIR__);
set_error_handler(static function ($severity, $message, $file, $line) use ($ttbm_test_root) {
	if ((error_reporting() & $severity) && 0 === strpos($file, $ttbm_test_root . '/')) {
		throw new ErrorException($message, 0, $severity, $file, $line);
	}
	return false;
});

if (!defined('TTBM_PLUGIN_DIR')) {
	define('TTBM_PLUGIN_DIR', $ttbm_test_root);
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once $ttbm_test_root . '/inc/TTBM_Global_Function.php';
require_once $ttbm_test_root . '/inc/TTBM_Function.php';
require_once $ttbm_test_root . '/admin/TTBM_CPT.php';
require_once $ttbm_test_root . '/inc/TTBM_Layout.php';
require_once $ttbm_test_root . '/admin/settings/tour/TTBM_Settings.php';
require_once $ttbm_test_root . '/inc/TTBM_Custom_Layout.php';
require_once $ttbm_test_root . '/admin/settings/tour/TTBM_Settings_place_you_see.php';

$checks = 0;
$assert = static function ($condition, $message) use (&$checks) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$checks++;
};

$die_response = '';
$die_handler = static function () use (&$die_response) {
	return static function ($message) use (&$die_response) {
		$die_response = (string) $message;
		throw new RuntimeException('wp_die_intercepted');
	};
};
add_filter('wp_die_handler', $die_handler);
add_filter('wp_die_ajax_handler', $die_handler);

$call_ajax = static function ($callback) use (&$die_response) {
	$die_response = '';
	ob_start();
	try {
		$callback();
	} catch (RuntimeException $e) {
		if ('wp_die_intercepted' !== $e->getMessage()) {
			ob_end_clean();
			throw $e;
		}
	}
	$output = ob_get_clean();
	return '' !== $output ? $output : $die_response;
};

global $wpdb;
$wpdb->query('START TRANSACTION');
register_shutdown_function(static function () use ($wpdb) {
	$wpdb->query('ROLLBACK');
});

try {
	(new ReflectionClass('TTBM_CPT'))->newInstanceWithoutConstructor()->ttbm_cpt();
	$handler = new TTBM_Settings_place_you_see();

	// 1. No nopriv hooks registered for place admin handlers.
	$assert(false === has_action('wp_ajax_nopriv_load_ttbm_place_you_see_form'), 'nopriv hook still registered for load_ttbm_place_you_see_form');
	$assert(false === has_action('wp_ajax_nopriv_ttbm_reload_place_you_see_list'), 'nopriv hook still registered for ttbm_reload_place_you_see_list');
	$assert(false === has_action('wp_ajax_nopriv_ttbm_reload_place_dropdown_options'), 'nopriv hook still registered for ttbm_reload_place_dropdown_options');
	$assert(false === has_action('wp_ajax_nopriv_ttbm_new_place_save'), 'nopriv hook still registered for ttbm_new_place_save');

	// Create disposable users with real WP roles.
	$sub_id = wp_insert_user([
		'user_login' => 'ttbm_test_sub_' . wp_generate_password(6, false),
		'user_pass'  => wp_generate_password(12),
		'role'       => 'subscriber',
	]);
	$contrib_id = wp_insert_user([
		'user_login' => 'ttbm_test_contrib_' . wp_generate_password(6, false),
		'user_pass'  => wp_generate_password(12),
		'role'       => 'contributor',
	]);
	$editor_id = wp_insert_user([
		'user_login' => 'ttbm_test_editor_' . wp_generate_password(6, false),
		'user_pass'  => wp_generate_password(12),
		'role'       => 'editor',
	]);
	$assert(!is_wp_error($sub_id) && !is_wp_error($contrib_id) && !is_wp_error($editor_id), 'Failed to create test users');

	// Create disposable attachment fixtures.
	$public_image_id = wp_insert_post([
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_title'     => 'Public Place Image',
		'post_mime_type' => 'image/jpeg',
		'post_author'    => $editor_id,
		'meta_input'     => ['_wp_attached_file' => '2026/11/test-place.jpg'],
	]);
	$trashed_image_id = wp_insert_post([
		'post_type'      => 'attachment',
		'post_status'    => 'trash',
		'post_title'     => 'Trashed Place Image',
		'post_mime_type' => 'image/jpeg',
		'post_author'    => $editor_id,
	]);
	$pdf_attachment_id = wp_insert_post([
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_title'     => 'Not An Image',
		'post_mime_type' => 'application/pdf',
		'post_author'    => $editor_id,
	]);
	$private_parent_id = wp_insert_post([
		'post_type'   => 'post',
		'post_status' => 'private',
		'post_title'  => 'Private Parent Post',
		'post_author' => $editor_id,
	]);
	$private_image_id = wp_insert_post([
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_title'     => 'Private Attachment',
		'post_mime_type' => 'image/png',
		'post_parent'    => $private_parent_id,
		'post_author'    => $editor_id,
	]);
	$non_attachment_id = wp_insert_post([
		'post_type'   => 'ttbm_tour',
		'post_status' => 'publish',
		'post_title'  => 'Not an attachment',
		'post_author' => $editor_id,
	]);

	// 2. Subscriber cannot load form or save place (even with valid nonce).
	wp_set_current_user($sub_id);
	$sub_form = $call_ajax([$handler, 'load_ttbm_place_you_see_form']);
	$assert(false !== strpos($sub_form, 'permission'), 'Subscriber was not denied form load');

	$_POST = [
		'_wp_nonce'   => wp_create_nonce('ttbm_add_new_place_popup'),
		'name'        => 'Subscriber Place',
		'description' => 'Should fail',
		'image'       => (string) $public_image_id,
	];
	$sub_save = json_decode($call_ajax([$handler, 'ttbm_new_place_save']), true);
	$assert(is_array($sub_save) && empty($sub_save['success']), 'Subscriber was allowed to save place');

	// 3. Contributor can load form and get nonce.
	wp_set_current_user($contrib_id);
	$contrib_form = $call_ajax([$handler, 'load_ttbm_place_you_see_form']);
	$assert(preg_match('/name="ttbm_add_new_place_popup"\s+value="([^"]+)"/', $contrib_form, $m) === 1, 'Contributor form did not render nonce');
	$contrib_nonce = $m[1];

	// 4. Invalid nonce is rejected.
	$_POST = [
		'_wp_nonce'   => 'invalid_nonce',
		'name'        => 'Bad Nonce Place',
		'description' => 'x',
		'image'       => (string) $public_image_id,
	];
	$bad_nonce = json_decode($call_ajax([$handler, 'ttbm_new_place_save']), true);
	$assert(is_array($bad_nonce) && empty($bad_nonce['success']), 'Invalid nonce was accepted');

	// 5. Attachment validation: non-attachment, trashed, non-image, private parent attachment all rejected.
	foreach ([$non_attachment_id, $trashed_image_id, $pdf_attachment_id, $private_image_id] as $bad_img) {
		$_POST = [
			'_wp_nonce'   => $contrib_nonce,
			'name'        => 'Bad Image Place',
			'description' => 'x',
			'image'       => (string) $bad_img,
		];
		$bad_res = json_decode($call_ajax([$handler, 'ttbm_new_place_save']), true);
		$assert(is_array($bad_res) && empty($bad_res['success']), 'Invalid/unauthorized attachment ID ' . $bad_img . ' was accepted');
	}

	// 6. Contributor with valid public image creates a PENDING place (not published).
	$_POST = [
		'_wp_nonce'   => $contrib_nonce,
		'name'        => 'Contributor Pending Place',
		'description' => 'Pending review',
		'image'       => (string) $public_image_id,
	];
	$contrib_res = json_decode($call_ajax([$handler, 'ttbm_new_place_save']), true);
	$assert(is_array($contrib_res) && !empty($contrib_res['success']), 'Contributor valid place save failed: ' . wp_json_encode($contrib_res));
	$contrib_place_id = (int) ($contrib_res['data']['post_id'] ?? 0);
	$assert($contrib_place_id > 0, 'Contributor place ID missing');
	$contrib_post = get_post($contrib_place_id);
	$assert($contrib_post && 'ttbm_places' === $contrib_post->post_type, 'Created post is not ttbm_places');
	$assert('pending' === $contrib_post->post_status, 'Contributor place was not saved as pending (got ' . ($contrib_post ? $contrib_post->post_status : 'null') . ')');
	$assert((int) get_post_thumbnail_id($contrib_place_id) === (int) $public_image_id, 'Contributor place thumbnail not set');

	// 7. Editor with valid image creates a PUBLISHED place.
	wp_set_current_user($editor_id);
	$_POST = [
		'_wp_nonce'   => wp_create_nonce('ttbm_add_new_place_popup'),
		'name'        => 'Editor Published Place',
		'description' => 'Published immediately',
		'image'       => (string) $public_image_id,
	];
	$editor_res = json_decode($call_ajax([$handler, 'ttbm_new_place_save']), true);
	$assert(is_array($editor_res) && !empty($editor_res['success']), 'Editor valid place save failed');
	$editor_place_id = (int) ($editor_res['data']['post_id'] ?? 0);
	$editor_post = get_post($editor_place_id);
	$assert($editor_post && 'publish' === $editor_post->post_status, 'Editor place was not saved as publish');
	$assert((int) get_post_thumbnail_id($editor_place_id) === (int) $public_image_id, 'Editor place thumbnail not set');

	WP_CLI::success("Place publish capability regression checks passed: {$checks}");
} finally {
	$wpdb->query('ROLLBACK');
}
