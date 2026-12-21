<?php
/**
 * Regression test: a tour page must not print the text of a linked post that the
 * visitor could not read on that post's own page (WpTravelly <= 2.3.20).
 *
 * Covers the guide panel (full and short), the "Places You'll See" pop-over, the hotel
 * cards and the automatic list teaser, for password-protected and unpublished posts,
 * and the guide / place IDs accepted when a tour is saved.
 *
 * Run inside a WordPress site with the plugin active:
 * wp eval-file /absolute/path/to/tests/linked-post-body-password.php
 * All writes happen inside a transaction that is rolled back.
 * TTBM_TEST_SOFT=1 lists every failure instead of stopping at the first.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}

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

global $wpdb;
$wpdb->query('START TRANSACTION');
register_shutdown_function(static function () use ($wpdb) {
	$wpdb->query('ROLLBACK');
	wp_cache_flush();
});

$make = static function ($type, $status, $name, $extra = array()) {
	return wp_insert_post(array_merge(array(
		'post_type' => $type,
		'post_status' => $status,
		'post_title' => 'Name ' . $name,
		'post_content' => 'BODY-' . $name . ' one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen END-' . $name,
	), $extra));
};
$render = static function ($template, $tour_id) {
	$ttbm_post_id = $tour_id;
	$tour_id = $tour_id;
	$all_dates = array(gmdate('Y-m-d', strtotime('+5 days')));
	ob_start();
	include TTBM_Function::template_path($template);
	return ob_get_clean();
};
$protected = array('post_password' => 'LabPassword123!');

$admin = wp_insert_user(array('user_login' => 'ttbm_body_admin', 'user_pass' => wp_generate_password(), 'user_email' => 'ttbm_body_admin@example.test', 'role' => 'administrator'));
$contributor = wp_insert_user(array('user_login' => 'ttbm_body_contributor', 'user_pass' => wp_generate_password(), 'user_email' => 'ttbm_body_contributor@example.test', 'role' => 'contributor'));

wp_set_current_user($admin);
$guides = array(
	'open' => $make('ttbm_guide', 'publish', 'g-open'),
	'locked' => $make('ttbm_guide', 'publish', 'g-locked', $protected),
	'draft' => $make('ttbm_guide', 'draft', 'g-draft'),
	'private' => $make('ttbm_guide', 'private', 'g-private'),
	'trash' => $make('ttbm_guide', 'trash', 'g-trash'),
	'page' => $make('page', 'publish', 'g-page'),
);
$places = array(
	'open' => $make('ttbm_places', 'publish', 'p-open'),
	'locked' => $make('ttbm_places', 'publish', 'p-locked', $protected),
	'draft' => $make('ttbm_places', 'draft', 'p-draft'),
	'post' => $make('post', 'private', 'p-post'),
);
$hotels = array(
	'open' => $make('ttbm_hotel', 'publish', 'h-open'),
	'locked' => $make('ttbm_hotel', 'publish', 'h-locked', $protected),
	'lockedexcerpt' => $make('ttbm_hotel', 'publish', 'h-lockedexcerpt', $protected + array('post_excerpt' => 'EXCERPT-h-lockedexcerpt')),
	'draft' => $make('ttbm_hotel', 'draft', 'h-draft'),
);
$cpt = TTBM_Function::get_cpt_name();
$tour = $make($cpt, 'publish', 't-open');
$locked_tour = $make($cpt, 'publish', 't-locked', $protected);
update_post_meta($tour, 'ttbm_display_tour_guide', 'on');
update_post_meta($tour, 'ttbm_tour_guide', array_map('strval', array_values($guides)));
update_post_meta($tour, 'ttbm_display_hiphop', 'on');
update_post_meta($tour, 'ttbm_hiphop_places', array_map(static function ($id) {
	return array('ttbm_city_place_id' => $id, 'ttbm_place_label' => 'Label ' . $id);
}, array_values($places)));
update_post_meta($tour, 'ttbm_type', 'hotel');
update_post_meta($tour, 'ttbm_hotels', array_values($hotels));

// 1. Anonymous visitor.
wp_set_current_user(0);
foreach (array('full', 'short') as $style) {
	update_post_meta($tour, 'ttbm_guide_description_style', $style);
	$html = $render('layout/tour_guide.php', $tour);
	$assert(false !== strpos($html, 'BODY-g-open') && false !== strpos($html, 'END-g-open'), "guide ($style): a public guide is shown in full");
	$assert(false === strpos($html, 'BODY-g-locked') && false === strpos($html, 'END-g-locked'), "guide ($style): a password-protected body is withheld");
	$assert(false !== strpos($html, 'Name g-locked'), "guide ($style): a password-protected guide keeps its name");
	foreach (array('draft', 'private', 'trash', 'page') as $key) {
		$assert(false === strpos($html, 'g-' . $key), "guide ($style): nothing of a $key is shown");
	}
	$assert(2 === substr_count($html, 'class="ttbm_tour_guide_item'), "guide ($style): two guides listed");
}
$html = $render('layout/hiphop_place.php', $tour);
$assert(false !== strpos($html, 'BODY-p-open'), 'place: a public place keeps its description');
$assert(4 === substr_count($html, 'ttbm_place_caption'), 'place: every place keeps its label');
foreach (array('locked', 'draft', 'post') as $key) {
	$assert(false === strpos($html, 'BODY-p-' . $key), "place: the text of a $key place is withheld");
}
$html = $render('ticket/hotel_default_selection.php', $tour);
$assert(false !== strpos($html, 'BODY-h-open'), 'hotel card: a public hotel keeps its description');
foreach (array('BODY-h-locked', 'EXCERPT-h-lockedexcerpt', 'BODY-h-draft') as $marker) {
	$assert(false === strpos($html, $marker), "hotel card: $marker is withheld");
}
$assert(false !== strpos($render('layout/description_short.php', $tour), 'BODY-t-open'), 'list teaser: a public tour keeps its automatic teaser');
$assert(false === strpos($render('layout/description_short.php', $locked_tour), 'BODY-t-locked'), 'list teaser: the text of a password-protected tour is withheld');
update_post_meta($locked_tour, 'ttbm_short_description', 'Written teaser');
$assert(false !== strpos($render('layout/description_short.php', $locked_tour), 'Written teaser'), 'list teaser: a short description written for the list is still shown');

// 2. One guide left after filtering must not start the carousel.
update_post_meta($tour, 'ttbm_guide_style', 'carousel');
update_post_meta($tour, 'ttbm_tour_guide', array($guides['open'], $guides['draft']));
$assert(false === strpos($render('layout/tour_guide.php', $tour), 'owl-carousel'), 'guide: no carousel for a single visible guide');
update_post_meta($tour, 'ttbm_tour_guide', array($guides['draft']));
$assert('' === trim($render('layout/tour_guide.php', $tour)), 'guide: no empty panel when no guide is visible');

// 3. Visitor who entered the password, and a user who may read private posts.
update_post_meta($tour, 'ttbm_guide_description_style', 'full');
update_post_meta($tour, 'ttbm_tour_guide', array_values($guides));
require_once ABSPATH . WPINC . '/class-phpass.php';
$_COOKIE['wp-postpass_' . COOKIEHASH] = (new PasswordHash(8, true))->HashPassword('LabPassword123!');
$assert(false !== strpos($render('layout/tour_guide.php', $tour), 'END-g-locked'), 'guide: the right password shows the body');
$_COOKIE['wp-postpass_' . COOKIEHASH] = (new PasswordHash(8, true))->HashPassword('wrong');
$assert(false === strpos($render('layout/tour_guide.php', $tour), 'BODY-g-locked'), 'guide: a wrong password does not');
unset($_COOKIE['wp-postpass_' . COOKIEHASH]);
wp_set_current_user($admin);
$html = $render('layout/tour_guide.php', $tour);
$assert(false !== strpos($html, 'BODY-g-private'), 'guide: an administrator sees a private guide');
$assert(false === strpos($html, 'BODY-g-draft'), 'guide: a draft stays hidden for everyone');

// 4. IDs accepted on save (the filter used by the tour save handler).
if (!method_exists('TTBM_Security', 'readable_post_ids')) {
	$assert(false, 'save: submitted guide IDs are checked');
} else {
	wp_set_current_user($contributor);
	$submitted = array((string) $guides['open'], $guides['locked'], $guides['draft'], $guides['private'], $guides['page'], $places['open'], '0', '-1', 'abc', array('x'), $guides['open'], 999999999);
	$assert(array($guides['open'], $guides['locked']) === TTBM_Security::readable_post_ids($submitted, 'ttbm_guide'), 'save: a contributor can only store guides they may read');
	$assert(array() === TTBM_Security::readable_post_ids($places['post'], 'ttbm_places'), 'save: a private post cannot be stored as a place');
	$assert(array($places['open']) === TTBM_Security::readable_post_ids($places['open'], 'ttbm_places'), 'save: a public place can');
	wp_set_current_user($admin);
	$assert(array($guides['open'], $guides['locked'], $guides['draft'], $guides['private']) === TTBM_Security::readable_post_ids(array_diff_key($guides, array('trash' => 0)), 'ttbm_guide'), 'save: an administrator can store any guide, but no other post type');
}

if ($failed) {
	WP_CLI::error($failed . ' failed, ' . $checks . ' passed.');
}
WP_CLI::success($checks . ' linked post checks passed.');
