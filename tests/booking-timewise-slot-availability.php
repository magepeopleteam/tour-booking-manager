<?php
/**
 * wp eval-file /absolute/path/to/tests/booking-timewise-slot-availability.php
 * Run with WooCommerce and Tour Free active. With Tour PRO active the real
 * Capacity Override rules are checked too. Fixtures are removed even when an
 * assertion fails.
 *
 * Regression: the seat count of a time-wise stock slot must match the ticket
 * table and checkout. The time slot list, the add-to-cart trim and the cart
 * notice used to read the raw slot stock. So when a PRO Capacity Override cut
 * the 13:00 departure from 80 to 60 seats, the list still said "80 seats left",
 * and "20 seats left" after 60 were sold, while the ticket table said sold out.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}

$checks = 0;
$failures = array();
$posts = array();
$assert = static function ($condition, $message) use (&$checks, &$failures) {
	$checks++;
	if (!$condition) {
		$failures[] = $message;
		WP_CLI::log('FAIL ' . $message);
	}
};
$settings = get_option('ttbm_basic_gen_settings');
$settings_filter = static function () use ($settings) {
	$value = is_array($settings) ? $settings : array();
	$value['ttbm_set_book_status'] = array('processing', 'completed');
	return $value;
};
add_filter('pre_option_ttbm_basic_gen_settings', $settings_filter);
add_filter('pre_wp_mail', '__return_false');
$day = gmdate('Y-m-d', strtotime(current_time('Y-m-d') . ' +10 days'));
$departure = $day . ' 13:00';
$cut_departure = null;
/* Stands in for PRO's Capacity Override (same seam, same priority): 13:00 loses 20 seats. */
$stand_in = static function ($total, $tour_id, $tour_date = '') use (&$cut_departure) {
	return $cut_departure && $tour_date === $cut_departure ? max(0, (int) $total - 20) : $total;
};

/**
 * The time slot list as rendered, in both booking styles, keyed by slot value:
 * label text, whether the slot is disabled, and the chip's data-available.
 */
$render_slots = static function ($tour, $date) {
	$parsed = array();
	foreach (array('regular_ticket', 'availability_section') as $style) {
		TTBM_Function::flush_request_cache();
		ob_start();
		TTBM_Layout::render_time_slots($tour, $date, TTBM_Function::get_time($tour, $date), $style);
		$html = ob_get_clean();
		$dom = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		$xpath = new DOMXPath($dom);
		if ('regular_ticket' === $style) {
			foreach ($xpath->query('//select[@name="ttbm_select_time"]/option[@value!=""]') as $option) {
				$parsed['select'][$option->getAttribute('value')] = array(
					'label' => trim(preg_replace('/\s+/', ' ', $option->textContent)),
					'disabled' => $option->hasAttribute('disabled'),
				);
			}
		} else {
			foreach ($xpath->query('//span[@data-radio]') as $chip) {
				$parsed['chips'][$chip->getAttribute('data-radio')] = array(
					'label' => trim(preg_replace('/\s+/', ' ', $chip->textContent)),
					'available' => $chip->hasAttribute('data-available') ? (int) $chip->getAttribute('data-available') : null,
					'sold_out' => false !== strpos($chip->getAttribute('class'), 'ttbm-time-slot--sold-out'),
				);
			}
		}
	}
	return $parsed;
};
/*
 * Seats the ticket table and checkout see: the total, plus each ticket row
 * when the override restates those rows as well (PRO does; the stand-in
 * filter only moves the total). Returns -1 when the two disagree.
 */
$table_available = static function ($tour, $datetime, $check_rows) {
	TTBM_Function::flush_request_cache();
	$total = (int) TTBM_Function::get_total_available($tour, $datetime);
	if (!$check_rows) {
		return $total;
	}
	$info = TTBM_Function::get_ticket_availability_info($tour, $datetime);
	return (int) ($info['Adult']['available_qty'] ?? -2) === $total ? $total : -1;
};
$book = static function ($tour, $datetime, $tickets) use (&$posts) {
	$ids = array();
	foreach ($tickets as $name => $qty) {
		$id = wp_insert_post(array('post_type' => 'ttbm_booking', 'post_status' => 'publish', 'post_title' => 'Slot availability fixture'));
		$posts[] = $id;
		$ids[] = $id;
		foreach (array('ttbm_id' => $tour, 'ttbm_date' => $datetime, 'ttbm_ticket_name' => $name, 'ttbm_ticket_qty' => $qty, 'ttbm_order_id' => 0, 'ttbm_order_status' => 'processing') as $key => $value) {
			update_post_meta($id, $key, $value);
		}
	}
	return $ids;
};

try {
	$tour = wp_insert_post(array('post_type' => TTBM_Function::get_cpt_name(), 'post_status' => 'publish', 'post_title' => 'Slot availability fixture'));
	$posts[] = $tour;
	foreach (array(
		'ttbm_tour_type' => 'general',
		'ttbm_travel_type' => 'repeated',
		'ttbm_travel_repeated_start_date' => gmdate('Y-m-d', strtotime($day . ' -9 days')),
		'ttbm_travel_repeated_end_date' => gmdate('Y-m-d', strtotime($day . ' +20 days')),
		'ttbm_travel_repeated_after' => 1,
		'mep_disable_ticket_time' => 'yes',
		'ttbm_enable_timewise_stock' => 'on',
		'mep_ticket_times_global' => array(
			array('mep_ticket_time_name' => 'Morning', 'mep_ticket_time' => '10:00', 'mep_ticket_time_stock' => 80),
			array('mep_ticket_time_name' => 'Afternoon', 'mep_ticket_time' => '13:00', 'mep_ticket_time_stock' => 80),
			/* No stock: this slot sells from the ticket types and shows no count. */
			array('mep_ticket_time_name' => 'Evening', 'mep_ticket_time' => '18:00'),
		),
		'ttbm_ticket_type' => array(
			array('ticket_type_name' => 'Adult', 'ticket_type_qty' => 80, 'ticket_type_price' => 40),
			array('ticket_type_name' => 'Child', 'ticket_type_qty' => 80, 'ticket_type_price' => 20),
		),
	) as $key => $value) {
		update_post_meta($tour, $key, $value);
	}
	$morning = $day . ' 10:00';
	$evening = $day . ' 18:00';

	/* ---------------- No override: unchanged behaviour ---------------- */
	$slots = $render_slots($tour, $day);
	$assert('Afternoon - 80 seats left' === ($slots['select'][$departure]['label'] ?? ''), 'Without an override the list shows the slot stock');
	$assert(80 === ($slots['chips'][$departure]['available'] ?? null), 'Without an override the chip carries the slot stock');
	$assert('Evening' === ($slots['select'][$evening]['label'] ?? ''), 'A slot without stock shows no count');
	$assert(isset($slots['chips'][$evening]) && null === $slots['chips'][$evening]['available'], 'A slot without stock has no data-available');

	/* ---------------- Overrides ---------------- */
	$variants = array(
		'seam filter at priority 30' => array(
			'rows' => false,
			'on' => static function () use (&$cut_departure, $departure, $stand_in) {
				$cut_departure = $departure;
				add_filter('ttbm_total_available_qty', $stand_in, 30, 3);
			},
			'off' => static function () use (&$cut_departure, $stand_in) {
				$cut_departure = null;
				remove_filter('ttbm_total_available_qty', $stand_in, 30);
			},
		),
	);
	if (class_exists('TTBM_Ticket_Capacity_Override')) {
		foreach (array('reduce' => 20, 'override' => 60) as $mode => $amount) {
			$variants["PRO Capacity Override ($mode)"] = array(
				'rows' => true,
				'on' => static function () use ($tour, $day, $mode, $amount) {
					update_post_meta($tour, TTBM_Ticket_Capacity_Override::meta_key(), array(array(
						'id' => 'slot_test', 'type' => 'single', 'ticket_type' => 'Adult', 'start' => $day, 'end' => $day,
						'time' => '13:00', 'adjustment_mode' => $mode, 'amount' => $amount,
					)));
				},
				'off' => static function () use ($tour) {
					delete_post_meta($tour, TTBM_Ticket_Capacity_Override::meta_key());
				},
			);
		}
	} else {
		WP_CLI::log('Tour PRO inactive: checked the override seam only.');
	}

	foreach ($variants as $label => $variant) {
		$variant['on']();
		try {
			$slots = $render_slots($tour, $day);
			$assert(60 === $table_available($tour, $departure, $variant['rows']), "$label: ticket table shows 60");
			$assert('Afternoon - 60 seats left' === ($slots['select'][$departure]['label'] ?? ''), "$label: list shows the ticket table's 60, not the slot's 80");
			$assert(60 === ($slots['chips'][$departure]['available'] ?? null), "$label: chip carries 60");
			$assert('Morning - 80 seats left' === ($slots['select'][$morning]['label'] ?? ''), "$label: other slots keep their stock");

			$trimmed = apply_filters('ttbm_cart_ticket_info_data_prepare', array(array('ticket_name' => 'Adult', 'ticket_qty' => 70, 'ttbm_date' => $departure)), $tour);
			$assert(60 === (int) ($trimmed[0]['ticket_qty'] ?? 0), "$label: add to cart trims 70 to 60");
			if (function_exists('wc_add_notice')) {
				wc_clear_notices();
				do_action('ttbm_validate_cart_item', array('ttbm_ticket_info' => array(array('ticket_name' => 'Adult', 'ticket_qty' => 61)), 'ttbm_date' => $departure), $tour);
				$notices = implode(' ', array_column(wc_get_notices('error'), 'notice'));
				$assert(false !== strpos($notices, 'Only 60 seat(s)'), "$label: cart check rejects 61 seats with the right count");
				wc_clear_notices();
				do_action('ttbm_validate_cart_item', array('ttbm_ticket_info' => array(array('ticket_name' => 'Adult', 'ticket_qty' => 60)), 'ttbm_date' => $departure), $tour);
				$assert(0 === wc_notice_count('error'), "$label: cart check accepts 60 seats");
				wc_clear_notices();
			}

			/* The customer's order: 30 adults + 30 children fill the departure. */
			$booked = $book($tour, $departure, array('Adult' => 30, 'Child' => 30));
			$slots = $render_slots($tour, $day);
			$assert(0 === $table_available($tour, $departure, $variant['rows']), "$label: ticket table sold out");
			$assert('Afternoon - Sold out' === ($slots['select'][$departure]['label'] ?? ''), "$label: list says sold out, not 20 seats left");
			$assert(true === ($slots['select'][$departure]['disabled'] ?? false), "$label: a full departure cannot be picked");
			$assert(true === ($slots['chips'][$departure]['sold_out'] ?? false), "$label: chip is marked sold out");
			$trimmed = apply_filters('ttbm_cart_ticket_info_data_prepare', array(array('ticket_name' => 'Adult', 'ticket_qty' => 5, 'ttbm_date' => $departure)), $tour);
			$assert(array() === $trimmed, "$label: add to cart keeps nothing on a full departure");

			/* Cancelling the order gives the 60 seats back. */
			foreach ($booked as $id) {
				update_post_meta($id, 'ttbm_order_status', 'cancelled');
			}
			$slots = $render_slots($tour, $day);
			$assert('Afternoon - 60 seats left' === ($slots['select'][$departure]['label'] ?? ''), "$label: cancelling restores 60, not 80");
		} finally {
			$variant['off']();
			foreach (get_posts(array('post_type' => 'ttbm_booking', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'ttbm_id', 'meta_value' => $tour)) as $id) {
				wp_delete_post($id, true);
			}
		}
	}

	$slots = $render_slots($tour, $day);
	$assert('Afternoon - 80 seats left' === ($slots['select'][$departure]['label'] ?? ''), 'Removing the override restores the slot stock');

	/*
	 * PRO: a slot without stock sells from the ticket types, so its total is
	 * the sum of the ticket rows. PRO used to treat every slot of a time-wise
	 * tour as a pool and took a rule off that total a second time.
	 */
	if (class_exists('TTBM_Ticket_Capacity_Override')) {
		update_post_meta($tour, TTBM_Ticket_Capacity_Override::meta_key(), array(array(
			'id' => 'evening_test', 'type' => 'single', 'ticket_type' => 'Adult', 'start' => $day, 'end' => $day,
			'time' => '18:00', 'adjustment_mode' => 'reduce', 'amount' => 20,
		)));
		TTBM_Function::flush_request_cache();
		$info = TTBM_Function::get_ticket_availability_info($tour, $evening);
		$assert(60 === (int) ($info['Adult']['available_qty'] ?? -1) && 80 === (int) ($info['Child']['available_qty'] ?? -1), 'PRO: a rule on a slot without stock moves only its ticket type');
		TTBM_Function::flush_request_cache();
		$assert(140 === (int) TTBM_Function::get_total_available($tour, $evening), 'PRO: a slot without stock is not a pool, so its rule applies once (needs PRO with the slot-pool fix)');
		delete_post_meta($tour, TTBM_Ticket_Capacity_Override::meta_key());
	}
} finally {
	if (!empty($tour)) {
		$posts = array_merge($posts, get_posts(array('post_type' => 'ttbm_booking', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'ttbm_id', 'meta_value' => $tour)));
	}
	foreach (array_reverse(array_unique($posts)) as $id) {
		$linked = (int) get_post_meta($id, 'link_wc_product', true);
		wp_delete_post($id, true);
		if ($linked && !in_array($linked, $posts, true)) {
			wp_delete_post($linked, true);
		}
	}
	remove_filter('ttbm_total_available_qty', $stand_in, 30);
	remove_filter('pre_option_ttbm_basic_gen_settings', $settings_filter);
	remove_filter('pre_wp_mail', '__return_false');
	if (function_exists('wc_clear_notices')) {
		wc_clear_notices();
	}
	TTBM_Function::flush_request_cache();
}
$assert($settings === get_option('ttbm_basic_gen_settings'), 'Stored settings unchanged');
if ($failures) {
	WP_CLI::error(count($failures) . " of $checks checks failed.");
}
WP_CLI::success("$checks checks passed.");
