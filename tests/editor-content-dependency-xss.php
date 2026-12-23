<?php
/**
 * Security regression for stored XSS planted by a Contributor in their own
 * tour or hotel (Patchstack, WpTravelly <= 2.3.21):
 *
 *  A. FAQ answers, itinerary days and hotel FAQ answers were filtered with the
 *     'post' kses rules, which keep class and data-*, so a
 *     <p class="dependency-field" data-depends=...> reached the admin
 *     field-dependency script on the edit screen.
 *  B. Ticket table: keys of the decoded ttbm_ticket_type array were neither
 *     cleaned nor escaped in templates/ticket/regular_ticket.php, and the key
 *     could be written through core's Custom Fields.
 *
 * Run on a development site with WooCommerce and WpTravelly active:
 *   wp eval-file wp-content/plugins/tour-booking-manager/tests/editor-content-dependency-xss.php
 * RBFW_TEST_SOFT-style: TTBM_TEST_SOFT=1 logs every failure and keeps going.
 * The browser half is tests/editor-content-dependency-xss.cjs.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( ! class_exists( 'TTBM_Settings_faq' ) || ! class_exists( 'TTBM_Daywise_Details' ) || ! class_exists( 'TTBM_Hotel_Faq' ) ) {
	WP_CLI::error( 'WpTravelly is not active.' );
}
require_once ABSPATH . 'wp-admin/includes/user.php';

$checks = 0;
$failed = 0;
$soft   = (bool) getenv( 'TTBM_TEST_SOFT' );
$assert = static function ( $condition, $message ) use ( &$checks, &$failed, $soft ) {
	++$checks;
	if ( ! $condition ) {
		if ( ! $soft ) {
			throw new RuntimeException( 'FAIL: ' . $message );
		}
		++$failed;
		WP_CLI::log( 'FAIL: ' . $message );
		return;
	}
	WP_CLI::log( 'PASS: ' . $message );
};
// Versions before the fix have no filter of their own; they used the post rules.
$kses = method_exists( 'TTBM_Security', 'kses_content' ) ? array( 'TTBM_Security', 'kses_content' ) : 'wp_kses_post';

// The reporter's answer (Code tab), as the browser sends it.
$payload = '<p class="dependency-field" data-depends="[{&quot;&lt;img src=x onerror=window.vhxss=(window.vhxss||0)+1;console.log(&#96;VHXSS&#96;,&#96;D1&#96;);document.title=&#96;VHXSS&#96;+document.title&gt;&quot;: {&quot;type&quot;: &quot;equal&quot;, &quot;value&quot;: &quot;1&quot;}}]">VH faq text</p>';
$no_dep  = static function ( $html ) {
	return false === stripos( (string) $html, 'data-depends' ) && false === stripos( (string) $html, 'dependency-field' );
};
// Rendered pages: no element may carry the dependency hook or an event
// handler (inert escaped text that merely mentions them is harmless).
$no_dep_dom = static function ( $html ) {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . (string) $html . '</div>' );
	libxml_clear_errors();
	foreach ( $doc->getElementsByTagName( '*' ) as $el ) {
		if ( $el->hasAttribute( 'data-depends' ) || preg_match( '/(^|\s)dependency-field(\s|$)/', $el->getAttribute( 'class' ) ) ) {
			return false;
		}
		foreach ( $el->attributes as $attr ) {
			if ( 0 === stripos( $attr->name, 'on' ) ) {
				return false;
			}
		}
	}
	return true;
};

$users      = array();
$posts      = array();
$saved_user = get_current_user_id();
$saved_post = $_POST;
$saved_req  = $_REQUEST;

$make_user = static function ( $role ) use ( &$users ) {
	$id      = wp_insert_user(
		array(
			'user_login' => 'ttbmxss_' . $role . '_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => 'ttbmxss_' . $role . '_' . wp_generate_password( 6, false ) . '@example.invalid',
			'role'       => $role,
		)
	);
	$users[] = $id;
	return $id;
};

$ajax = static function ( $callback, array $post ) {
	$_POST    = wp_slash( $post );
	$_REQUEST = $_POST;
	$die      = static function () {
		return static function () {
			throw new RuntimeException( 'ttbm-test-die' );
		};
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die );
	ob_start();
	try {
		call_user_func( $callback );
	} catch ( RuntimeException $e ) {
		if ( 'ttbm-test-die' !== $e->getMessage() ) {
			ob_end_clean();
			throw $e;
		}
	} finally {
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die );
	}
	return json_decode( ob_get_clean(), true );
};
$render = static function ( $callback, ...$args ) {
	ob_start();
	call_user_func_array( $callback, $args );
	return ob_get_clean();
};

try {
	$contributor = $make_user( 'contributor' );
	$subscriber  = $make_user( 'subscriber' );
	$editor      = $make_user( 'editor' );

	$tour = wp_insert_post( array( 'post_type' => 'ttbm_tour', 'post_status' => 'pending', 'post_title' => 'TTBM XSS probe tour', 'post_author' => $contributor ) );
	$hotel = wp_insert_post( array( 'post_type' => 'ttbm_hotel', 'post_status' => 'pending', 'post_title' => 'TTBM XSS probe hotel', 'post_author' => $contributor ) );
	$posts = array( $tour, $hotel );

	$faq     = ( new ReflectionClass( 'TTBM_Settings_faq' ) )->newInstanceWithoutConstructor();
	$day     = ( new ReflectionClass( 'TTBM_Daywise_Details' ) )->newInstanceWithoutConstructor();
	$hfaq    = ( new ReflectionClass( 'TTBM_Hotel_Faq' ) )->newInstanceWithoutConstructor();

	/* ── A1. The filter ── */
	$clean = call_user_func( $kses, $payload );
	$assert( $no_dep( $clean ) && false === stripos( $clean, 'class=' ), 'filter drops class and data-depends' );
	$assert( false !== strpos( $clean, 'VH faq text</p>' ), 'filter keeps the answer text' );
	$rich       = '<p><strong>Bold</strong> <a href="https://example.com/x" title="t">link</a> <img src="https://example.com/a.png" alt="A" data-x="1" class="alignleft"></p><ul><li>one</li></ul>';
	$rich_clean = call_user_func( $kses, $rich );
	$assert( false !== strpos( $rich_clean, '<strong>Bold</strong>' ) && false !== strpos( $rich_clean, 'href="https://example.com/x"' ) && false !== strpos( $rich_clean, 'alt="A"' ) && false !== strpos( $rich_clean, '<li>one</li>' ), 'filter keeps ordinary formatting, links and images' );
	$assert( false === strpos( $rich_clean, 'data-x' ) && false === strpos( $rich_clean, 'alignleft' ), 'filter drops class and data-* on every tag' );

	/* ── A2. Saves through the real AJAX handlers, as the Contributor ── */
	wp_set_current_user( $contributor );
	$nonce = wp_create_nonce( 'ttbm_admin_nonce' );
	$res = $ajax( array( $faq, 'save_faq_data_settings' ), array( 'nonce' => $nonce, 'ttbm_faq_postID' => $tour, 'ttbm_faq_title' => 'Q', 'ttbm_faq_content' => $payload ) );
	$stored = get_post_meta( $tour, 'mep_event_faq', true );
	$assert( ! empty( $res['success'] ) && is_array( $stored ) && 1 === count( $stored ), 'Contributor can still add a FAQ to their own tour' );
	$assert( $no_dep( $stored[0]['ttbm_faq_content'] ?? '' ) && false !== strpos( $stored[0]['ttbm_faq_content'] ?? '', 'VH faq text' ), 'tour FAQ add stores the answer without class/data-depends' );
	$res = $ajax( array( $faq, 'faq_data_update' ), array( 'nonce' => $nonce, 'ttbm_faq_postID' => $tour, 'ttbm_faq_itemID' => 0, 'ttbm_faq_title' => 'Q', 'ttbm_faq_content' => $payload . '<p>v2</p>' ) );
	$stored = get_post_meta( $tour, 'mep_event_faq', true );
	$assert( $no_dep( $stored[0]['ttbm_faq_content'] ?? '' ) && false !== strpos( $stored[0]['ttbm_faq_content'] ?? '', 'v2' ), 'tour FAQ update stores no class/data-depends' );

	$res = $ajax( array( $day, 'save_daywise_data_settings' ), array( 'nonce' => $nonce, 'ttbm_daywise_postID' => $tour, 'ttbm_day_title' => 'Day', 'ttbm_day_time' => '', 'ttbm_day_content' => $payload ) );
	$stored = get_post_meta( $tour, 'ttbm_daywise_details', true );
	$assert( ! empty( $res['success'] ) && $no_dep( $stored[0]['ttbm_day_content'] ?? 'data-depends' ) && false !== strpos( $stored[0]['ttbm_day_content'] ?? '', 'VH faq text' ), 'itinerary day add stores no class/data-depends' );
	$res = $ajax( array( $day, 'daywise_data_update' ), array( 'nonce' => $nonce, 'ttbm_daywise_postID' => $tour, 'ttbm_daywise_itemID' => 0, 'ttbm_day_title' => 'Day', 'ttbm_day_time' => '', 'ttbm_day_content' => $payload . '<p>v2</p>' ) );
	$stored = get_post_meta( $tour, 'ttbm_daywise_details', true );
	$assert( $no_dep( $stored[0]['ttbm_day_content'] ?? 'data-depends' ) && false !== strpos( $stored[0]['ttbm_day_content'] ?? '', 'v2' ), 'itinerary day update stores no class/data-depends' );

	$res = $ajax( array( $hfaq, 'save_faq_data_settings' ), array( 'nonce' => $nonce, 'ttbm_faq_postID' => $hotel, 'ttbm_hotel_faq_title' => 'Q', 'ttbm_hotel_faq_content' => $payload ) );
	$stored = get_post_meta( $hotel, 'ttbm_hotel_faq', true );
	$assert( ! empty( $res['success'] ) && $no_dep( $stored[0]['content'] ?? 'data-depends' ) && false !== strpos( $stored[0]['content'] ?? '', 'VH faq text' ), 'hotel FAQ add stores no class/data-depends' );
	$res = $ajax( array( $hfaq, 'faq_data_update' ), array( 'nonce' => $nonce, 'ttbm_faq_postID' => $hotel, 'ttbm_faq_itemID' => 0, 'ttbm_hotel_faq_title' => 'Q', 'ttbm_hotel_faq_content' => $payload . '<p>v2</p>' ) );
	$stored = get_post_meta( $hotel, 'ttbm_hotel_faq', true );
	$assert( $no_dep( $stored[0]['content'] ?? 'data-depends' ) && false !== strpos( $stored[0]['content'] ?? '', 'v2' ), 'hotel FAQ update stores no class/data-depends' );

	// Refused requests stay refused.
	$before = get_post_meta( $tour, 'mep_event_faq', true );
	wp_set_current_user( $subscriber );
	$ajax( array( $faq, 'save_faq_data_settings' ), array( 'nonce' => wp_create_nonce( 'ttbm_admin_nonce' ), 'ttbm_faq_postID' => $tour, 'ttbm_faq_title' => 'x', 'ttbm_faq_content' => 'x' ) );
	$assert( $before === get_post_meta( $tour, 'mep_event_faq', true ), 'Subscriber cannot add a FAQ to the tour' );
	wp_set_current_user( $contributor );
	$ajax( array( $faq, 'save_faq_data_settings' ), array( 'nonce' => 'bad', 'ttbm_faq_postID' => $tour, 'ttbm_faq_title' => 'x', 'ttbm_faq_content' => 'x' ) );
	$assert( $before === get_post_meta( $tour, 'mep_event_faq', true ), 'FAQ add with an invalid nonce is refused' );

	/* ── A3. Text stored by 2.3.21 is filtered when printed ── */
	update_post_meta( $tour, 'mep_event_faq', array( array( 'ttbm_faq_title' => 'Old', 'ttbm_faq_content' => $payload ) ) );
	update_post_meta( $tour, 'ttbm_daywise_details', array( array( 'ttbm_day_title' => 'Old', 'ttbm_day_time' => '', 'ttbm_day_content' => $payload ) ) );
	update_post_meta( $tour, 'ttbm_display_faq', 'on' );
	update_post_meta( $hotel, 'ttbm_hotel_faq', array( array( 'title' => 'Old', 'content' => $payload ) ) );
	wp_set_current_user( $editor );
	$outputs = array(
		'tour edit screen, FAQ'       => $render( array( $faq, 'show_faq_data' ), $tour ),
		'tour edit screen, itinerary' => $render( array( $day, 'show_daywise_data' ), $tour ),
		'hotel edit screen, FAQ'      => $render( array( $hfaq, 'show_faq_data' ), $hotel ),
		'tour page, FAQ'              => $render( static function () use ( $tour ) { $ttbm_post_id = $tour; include TTBM_Function::template_path( 'layout/faq.php' ); } ),
	);
	foreach ( $outputs as $where => $html ) {
		$assert( false !== strpos( $html, 'VH faq text' ), $where . ': text is shown' );
		$assert( $no_dep_dom( $html ), $where . ': stored data-depends payload is not printed as markup' );
	}

	/* ── B. Ticket table keys ── */
	$assert( is_protected_meta( 'ttbm_ticket_type', 'post' ), 'ttbm_ticket_type cannot be written through core Custom Fields' );
	$evil_key = "0'><img src=x onerror=window.vhxss=1>";
	$rows     = TTBM_Global_Function::data_sanitize( wp_json_encode( array( $evil_key => array( 'ticket_type_name' => 'VH adult' ), "Kid's" => array( 'ticket_type_name' => 'Kid' ), 3 => array( 'ticket_type_name' => 'Three' ) ) ) );
	$keys     = array_map( 'strval', array_keys( $rows ) );
	$assert( ! array_filter( $keys, static function ( $k ) { return false !== strpbrk( $k, '<>' ); } ), 'decoded keys carry no markup' );
	$assert( in_array( "Kid's", $keys, true ) && in_array( '3', $keys, true ), 'ordinary keys are kept unchanged' );

	update_post_meta( $tour, 'ttbm_ticket_type', wp_slash( wp_json_encode( array( $evil_key => array( 'ticket_type_name' => 'VH adult', 'ticket_type_price' => '10', 'ticket_type_qty' => '20', 'ticket_type_qty_type' => 'inputbox' ) ) ) ) );
	update_post_meta( $tour, 'ttbm_travel_start_date', gmdate( 'Y-m-d', strtotime( '+60 days' ) ) );
	$ticket_html = $render( static function () use ( $tour ) { $ttbm_post_id = $tour; $tour_id = $tour; include TTBM_Function::template_path( 'ticket/regular_ticket.php' ); } );
	$assert( false !== strpos( $ticket_html, "ticket_name[" ), 'ticket table renders' );
	$assert( false === stripos( $ticket_html, '<img src=x' ), 'no <img> element in the ticket table' );
} finally {
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
	wp_set_current_user( $saved_user );
	$_POST    = $saved_post;
	$_REQUEST = $saved_req;
}

if ( $failed ) {
	WP_CLI::error( "{$failed} of {$checks} checks failed." );
}
WP_CLI::success( "{$checks} checks passed." );
