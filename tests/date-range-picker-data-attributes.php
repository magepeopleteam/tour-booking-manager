<?php
/**
 * Regression test for stored XSS through the date range picker's data-* options.
 *
 * A Contributor could put <div id="ttbm_date_start_end_input" data-template="...">
 * in a post next to any [ttbm-...] shortcode; the tour search script bound the
 * picker to that bare id and the bundled library read its HTML template (and
 * parentEl/locale/ranges) from the element's data-* attributes, so the markup
 * ran on page load for whoever opened the post (e.g. an Editor previewing it).
 *
 * Covers: why a scoped <input> selector is safe after kses, shortcode-aware
 * asset loading, and guards against the vulnerable JS patterns coming back.
 * The browser-level proof lives in the PR description (headless Chromium).
 *
 * Run with WP-CLI, with application plugins disabled:
 * wp --skip-plugins --skip-themes eval-file wp-content/plugins/tour-booking-manager/tests/date-range-picker-data-attributes.php
 * No database writes.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}

$ttbm_test_root = dirname(__DIR__);
require_once $ttbm_test_root . '/inc/TTBM_Global_Function.php';

$ttbm_test_checks = 0;
$ttbm_test_assert = static function ($condition, $message) use (&$ttbm_test_checks) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$ttbm_test_checks++;
};
$ttbm_test_source = static function ($relative) use ($ttbm_test_root) {
	$path = $ttbm_test_root . '/' . $relative;
	if (!is_readable($path)) {
		throw new RuntimeException('Missing file: ' . $relative);
	}
	return (string) file_get_contents($path);
};

// 1. What survives a Contributor's kses (content_save_pre -> wp_filter_post_kses).
$carrier = '<div id="ttbm_date_start_end_input" data-template="&lt;img src=x onerror=alert(1)&gt;">pick dates</div>';
$kept = wp_kses_post($carrier);
$ttbm_test_assert(false !== strpos($kept, 'id="ttbm_date_start_end_input"') && false !== strpos($kept, 'data-template='), 'Precondition changed: kses no longer keeps id/data-* on a <div>.');
$ttbm_test_assert(false === stripos(wp_kses_post('<input id="ttbm_date_start_end_input" name="ttbm_date_start_end_input" data-template="x">'), '<input'), 'kses kept an <input>: the input-scoped picker selectors are no longer enough on their own.');
$ttbm_test_assert(false === stripos(wp_kses_post('<form class="ttbm-hotel-search-form"><input id="ttbm_date_range" name="search_date_range"></form>'), '<input'), 'kses kept a hotel search <input>.');
$ttbm_test_assert(false !== stripos(wp_kses_post('<textarea id="ttbm_date_start_end_input" name="ttbm_date_start_end_input"></textarea>'), '<textarea'), 'Precondition changed: kses strips <textarea>; the selectors must still require the input tag.');

// 2. Shortcode-aware asset loading.
$ttbm_test_noop = static function () {
	return '';
};
foreach (array('ttbm-related', 'ttbm-top-search', 'travel-list', 'wptravelly-hotel-search', 'ttbmtest-wrapper') as $tag) {
	if (!shortcode_exists($tag)) {
		add_shortcode($tag, $ttbm_test_noop);
	}
}
$ttbm_test_assert(TTBM_Global_Function::is_ttbm_shortcode_tag('ttbm-related'), 'ttbm- tag not recognised.');
$ttbm_test_assert(TTBM_Global_Function::is_ttbm_shortcode_tag('travel-list'), 'travel- tag not recognised.');
$ttbm_test_assert(TTBM_Global_Function::is_ttbm_shortcode_tag('wptravelly-hotel-search'), 'wptravelly- tag not recognised.');
$ttbm_test_assert(!TTBM_Global_Function::is_ttbm_shortcode_tag('gallery'), 'Foreign tag recognised as TTBM.');
$ttbm_test_assert(!TTBM_Global_Function::is_ttbm_shortcode_tag(''), 'Empty tag recognised.');
$ttbm_test_assert(!TTBM_Global_Function::is_ttbm_shortcode_tag(array('ttbm-related')), 'Non-string tag recognised.');

$loads = array(
	'[ttbm-related]',
	'Intro [ttbm-related id="12"] outro',
	'[travel-list show="4"]',
	'[wptravelly-hotel-search]',
	'[ttbmtest-wrapper][ttbm-top-search][/ttbmtest-wrapper]',
	// Elementor _elementor_data is JSON: attribute quotes arrive escaped.
	'[{"elType":"widget","settings":{"shortcode":"[ttbm-top-search location=\\"rome\\"]"}}]',
);
foreach ($loads as $content) {
	$ttbm_test_assert(TTBM_Global_Function::content_has_ttbm_shortcode($content), 'Registered shortcode not detected: ' . $content);
}
$skips = array(
	'',
	'No shortcode here.',
	'[ttbm-not-registered]',
	'Text mentioning [ttbm- without a tag',
	'[[ttbm-related]]',
	'<div id="ttbm_date_start_end_input" data-template="x">[ttbm-</div>',
	'[ttbm-relatedx]',
);
foreach ($skips as $content) {
	$ttbm_test_assert(!TTBM_Global_Function::content_has_ttbm_shortcode($content), 'Look-alike treated as a shortcode: ' . $content);
}
$ttbm_test_assert(!TTBM_Global_Function::content_has_ttbm_shortcode(null), 'null content treated as a shortcode.');

$deps = $ttbm_test_source('inc/TTBM_Dependencies.php');
$ttbm_test_assert(false === strpos($deps, "strpos(\$post->post_content, '[ttbm-')"), 'Asset gate still uses a raw "[ttbm-" substring.');
$ttbm_test_assert(1 === preg_match("#'ttbm_date_range_picker_js',[^;]*filemtime\(#", $deps), 'Patched picker library is not cache-busted.');

// 3. The vulnerable JS patterns must not come back.
$library = $ttbm_test_source('assets/date_range_picker/date_range_picker.js');
$ttbm_test_assert(false === strpos($library, '$.extend(this.element.data(), options)'), 'Library merges raw element data-* into its options again.');
$ttbm_test_assert(false !== strpos($library, 'readDataApiOptions(this.element)'), 'Library no longer filters data-* options.');
$ttbm_test_assert(1 === preg_match('/var DATA_API_OPTIONS = \{(.*?)\};/s', $library, $whitelist), 'DATA_API_OPTIONS whitelist missing.');
foreach (array('template', 'parentEl', 'locale', 'ranges', 'buttonClasses', 'applyButtonClasses', 'cancelButtonClasses', 'applyClass', 'cancelClass') as $markup_option) {
	$ttbm_test_assert(1 !== preg_match('/\b' . $markup_option . '\s*:/', $whitelist[1]), 'Markup option readable from data-*: ' . $markup_option);
}
$ttbm_test_assert(false !== strpos($library, '$.fn.daterangepicker.defaultTemplate = DEFAULT_TEMPLATE;'), 'defaultTemplate is not exposed to callers.');
$ttbm_test_assert(!file_exists($ttbm_test_root . '/assets/date_range_picker/date_range_picker.min.js'), 'Unpatched minified library copy is back.');

$callers = array(
	'assets/frontend/filter_pagination.js' => array('#ttbm_date_start_end_input'),
	'assets/frontend/ttbm_hotel_script.js' => array('#ttbm_date_range'),
	'assets/frontend/ttbm_registration.js' => array(),
);
foreach ($callers as $file => $bare_ids) {
	$js = $ttbm_test_source($file);
	$ttbm_test_assert(false !== strpos($js, 'template: $.fn.daterangepicker.defaultTemplate'), $file . ' does not pass an explicit picker template.');
	foreach ($bare_ids as $bare_id) {
		$ttbm_test_assert(1 !== preg_match('/\$\(\s*[\'"]' . preg_quote($bare_id, '/') . '[\'"]\s*\)/', $js), $file . ' looks up ' . $bare_id . ' by bare id again.');
	}
}

WP_CLI::success("Date range picker data-* regression checks passed: {$ttbm_test_checks}");
