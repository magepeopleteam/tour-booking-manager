<?php
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('TTBM_Settings_Hotel')) {
		class TTBM_Settings_Hotel {
			public function __construct() {
				add_action('add_meta_boxes', [$this, 'hotel_settings_meta']);
				add_action('save_post', array($this, 'save_hotel'), 99, 1);
				add_filter('wp_insert_post_data', [$this, 'filter_insert_post_data'], 99, 2);
				add_action('wp_ajax_ttbm_save_post_title', [$this, 'ajax_save_post_title']);
				add_action('wp_ajax_ttbm_save_hotel_settings', [$this, 'ajax_save_hotel_settings']);
				add_action('admin_notices', [$this, 'render_title_required_notice']);
				add_action('admin_notices', [$this, 'render_featured_image_required_notice']);
			}
			/**
			 * Resolve hotel/tour title from custom UI field before the DB write.
			 * Title support is removed, so a stale hidden post_title must not win.
			 *
			 * @param array $data    Sanitized post data.
			 * @param array $postarr Raw post array.
			 * @return array
			 */
			public function filter_insert_post_data($data, $postarr) {
				if (!is_admin() || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
					return $data;
				}
				$post_type = isset($data['post_type']) ? $data['post_type'] : '';
				$tour_cpt = class_exists('TTBM_Function') ? TTBM_Function::get_cpt_name() : 'ttbm_tour';
				if ($post_type !== 'ttbm_hotel' && $post_type !== $tour_cpt) {
					return $data;
				}
				$title = self::resolve_submitted_title_from_request();
				if ($title !== '') {
					$data['post_title'] = $title;
				}
				return $data;
			}
			/**
			 * Prefer visible UI title, then any posted post_title.
			 *
			 * @return string
			 */
			public static function resolve_submitted_title_from_request() {
				$title = '';
				if (isset($_POST['ttbm_post_title_ui']) && !is_array($_POST['ttbm_post_title_ui'])) {
					$title = trim(sanitize_text_field(wp_unslash($_POST['ttbm_post_title_ui'])));
				}
				if ($title === '' && isset($_POST['post_title']) && !is_array($_POST['post_title'])) {
					$title = trim(sanitize_text_field(wp_unslash($_POST['post_title'])));
				}
				return $title;
			}
			/**
			 * Persist title via AJAX so Update survives classic form POST gaps.
			 */
			public function ajax_save_post_title() {
				if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'ttbm_admin_nonce')) {
					wp_send_json_error(array('message' => 'Invalid nonce'), 403);
				}
				$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
				if (!$post_id || !current_user_can('edit_post', $post_id)) {
					wp_send_json_error(array('message' => 'Forbidden'), 403);
				}
				$post_type = get_post_type($post_id);
				$tour_cpt = class_exists('TTBM_Function') ? TTBM_Function::get_cpt_name() : 'ttbm_tour';
				if ($post_type !== 'ttbm_hotel' && $post_type !== $tour_cpt) {
					wp_send_json_error(array('message' => 'Invalid post type'), 400);
				}
				$title = isset($_POST['title']) ? trim(sanitize_text_field(wp_unslash($_POST['title']))) : '';
				if ($title === '') {
					wp_send_json_error(array('message' => 'Title required'), 400);
				}
				if ((string) get_post_field('post_title', $post_id) !== $title) {
					remove_action('save_post', array($this, 'save_hotel'), 99);
					wp_update_post(array(
						'ID' => $post_id,
						'post_title' => $title,
					));
					add_action('save_post', array($this, 'save_hotel'), 99, 1);
				}
				wp_send_json_success(array('title' => $title));
			}
			/** Saved rooms of a hotel, keyed by room name. */
			private static function stored_room_rows($rooms): array {
				$rows = array();
				foreach ((array) $rooms as $row) {
					if (is_array($row) && isset($row['ttbm_hotel_room_name']) && is_scalar($row['ttbm_hotel_room_name'])) {
						$rows[(string) $row['ttbm_hotel_room_name']] = $row;
					}
				}
				return $rows;
			}
			/**
			 * Whether this save would make a room free that is not free already.
			 * Only users allowed by TTBM_Function::user_can_set_free_price() may.
			 */
			private static function is_new_free_room(array $stored_rooms, string $name, $price): bool {
				if (!TTBM_Function::is_free_price_pair($price) || TTBM_Function::user_can_set_free_price()) {
					return false;
				}
				$stored = $stored_rooms[$name] ?? null;
				return !(is_array($stored) && TTBM_Function::is_free_price_pair($stored['ttbm_hotel_room_price'] ?? ''));
			}
			/**
			 * Save the modern hotel editor form without relying on the classic submit.
			 */
			public function ajax_save_hotel_settings() {
				if (!check_ajax_referer('ttbm_admin_nonce', 'nonce', false)) {
					wp_send_json_error(array('message' => __('Security verification failed. Refresh the page and try again.', 'tour-booking-manager')), 403);
				}
				$post_id = isset($_POST['post_ID']) && !is_array($_POST['post_ID']) ? absint($_POST['post_ID']) : 0;
				if (!$post_id || get_post_type($post_id) !== 'ttbm_hotel' || !current_user_can('edit_post', $post_id)) {
					wp_send_json_error(array('message' => __('You are not allowed to update this hotel.', 'tour-booking-manager')), 403);
				}
				if (!isset($_POST['ttbm_hotel_type_nonce']) || is_array($_POST['ttbm_hotel_type_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_hotel_type_nonce'])), 'ttbm_hotel_type_nonce')) {
					wp_send_json_error(array('message' => __('The hotel form has expired. Refresh the page and try again.', 'tour-booking-manager')), 403);
				}
				$title = self::resolve_submitted_title_from_request();
				if ($title === '') {
					wp_send_json_error(array('message' => __('Hotel title is required.', 'tour-booking-manager')), 400);
				}
				$thumb_id = isset($_POST['_thumbnail_id']) && !is_array($_POST['_thumbnail_id'])
					? (int) sanitize_text_field(wp_unslash($_POST['_thumbnail_id']))
					: (int) get_post_thumbnail_id($post_id);
				if ($thumb_id <= 0) {
					wp_send_json_error(array('message' => __('Featured image is required before saving this hotel.', 'tour-booking-manager')), 400);
				}
				$stored_rooms = self::stored_room_rows(get_post_meta($post_id, 'ttbm_room_details', true));
				$room_names = isset($_POST['ttbm_hotel_room_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_name'])) : array();
				$room_prices = isset($_POST['ttbm_hotel_room_price']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_price'])) : array();
				foreach ($room_names as $i => $room_name) {
					if ($room_name !== '' && self::is_new_free_room($stored_rooms, $room_name, $room_prices[$i] ?? '')) {
						wp_send_json_error(array('message' => __('Only a store manager can make a room free. Enter a room price above zero.', 'tour-booking-manager')), 400);
					}
				}
				if ((int) get_post_thumbnail_id($post_id) !== $thumb_id) {
					set_post_thumbnail($post_id, $thumb_id);
				}
				$post_update = array(
					'ID' => $post_id,
					'post_title' => $title,
				);
				// Slug. This endpoint stands in for the classic form submit, so
				// edit_post() -- the only Core code that reads $_POST['post_name'] --
				// never runs. An emptied field rebuilds the slug from the title,
				// exactly like Core's own Slug box.
				if (isset($_POST['post_name']) && !is_array($_POST['post_name'])) {
					$submitted_slug = sanitize_title(wp_unslash($_POST['post_name']));
					if ($submitted_slug !== (string) get_post_field('post_name', $post_id)) {
						$post_update['post_name'] = $submitted_slug;
					}
				}
				$requested_status = isset($_POST['requested_post_status']) && !is_array($_POST['requested_post_status']) ? sanitize_key(wp_unslash($_POST['requested_post_status'])) : '';
				if ($requested_status === 'publish') {
					$post_type_object = get_post_type_object('ttbm_hotel');
					$publish_capability = $post_type_object && isset($post_type_object->cap->publish_posts)
						? $post_type_object->cap->publish_posts
						: 'publish_posts';
					if (!current_user_can($publish_capability)) {
						wp_send_json_error(array('message' => __('You are not allowed to publish this hotel.', 'tour-booking-manager')), 403);
					}
					$post_update['post_status'] = 'publish';
				}

				TTBM_Settings::prepare_seo_plugins_for_ajax_save($post_id);
				$result = wp_update_post($post_update, true);
				if (is_wp_error($result)) {
					wp_send_json_error(array('message' => $result->get_error_message()), 500);
				}

				wp_send_json_success(
					array(
						'message' => __('Hotel saved successfully.', 'tour-booking-manager'),
						'rooms' => get_post_meta($post_id, 'ttbm_room_details', true),
						'post_status' => get_post_status($post_id),
						// WordPress may still adjust the slug (sanitising, or
						// de-duplicating it), so report what was actually stored.
						'post_name' => (string) get_post_field('post_name', $post_id),
					)
				);
			}
			public function hotel_settings_meta() {
				add_meta_box('ttbm_meta_box_panel', esc_html__('Hotel Settings', 'tour-booking-manager'), array($this, 'hotel_settings'), 'ttbm_hotel', 'normal', 'high');
			}
			public function hotel_settings() {
				$hotel_id = get_the_id();
				?>
				<?php
				wp_nonce_field('ttbm_hotel_type_nonce', 'ttbm_hotel_type_nonce');
				$hotel_map_location = (string) get_post_meta($hotel_id, 'ttbm_hotel_map_location', true);
				$hotel_map_lat = (string) get_post_meta($hotel_id, 'ttbm_map_latitude', true);
				$hotel_map_lng = (string) get_post_meta($hotel_id, 'ttbm_map_longitude', true);
				$hotel_title = (string) get_the_title($hotel_id);
				?>
                <input type="hidden" id="ttbm_post_title_submit" name="post_title" value="<?php echo esc_attr($hotel_title); ?>">
                <input type="hidden" id="ttbm_hotel_map_location_submit" name="ttbm_hotel_map_location" value="<?php echo esc_attr($hotel_map_location); ?>">
                <input type="hidden" id="ttbm_map_latitude_submit" name="ttbm_map_latitude" value="<?php echo esc_attr($hotel_map_lat); ?>">
                <input type="hidden" id="ttbm_map_longitude_submit" name="ttbm_map_longitude" value="<?php echo esc_attr($hotel_map_lng); ?>">
				<?php $wizard_steps = self::wizard_steps(); ?>
                <div id="ttbm_content" class="ttbm_configuration ttbm-tour-wizard" data-wizard="<?php echo esc_attr(wp_json_encode(array_values($wizard_steps))); ?>">
                    <div class="ttbm_style ttbm_settings">
						<?php TTBM_Settings::render_wizard_nav($wizard_steps, __('Hotel setup steps', 'tour-booking-manager')); ?>
                        <div class="ttbmTabs leftTabs d-flex justify-content-between">
                            <ul class="tabLists meta-sidebar _mL">
								<div class="meta-sidebar-toggle"><i class="mi mi-angle-right"></i></div>
                                <li data-tabs-target="#ttbm_general_info" title="<?php esc_attr_e('Overview', 'tour-booking-manager'); ?>"><i class="mi mi-settings"></i> <span><?php esc_html_e('Overview', 'tour-booking-manager'); ?></span></li>
                                <li data-tabs-target="#ttbm_settings_hotel_location" class="ttbm_hotel_map_location" title="<?php esc_attr_e('Map Location', 'tour-booking-manager'); ?>"><i class="mi mi-marker"></i> <span><?php esc_html_e('Map Location', 'tour-booking-manager'); ?></span></li>
                                <li data-tabs-target="#ttbm_settings_pricing" title="<?php esc_attr_e('Pricing', 'tour-booking-manager'); ?>"><i class="mi mi-coins"></i> <span><?php esc_html_e('Pricing', 'tour-booking-manager'); ?></span></li>
                                <li data-tabs-target="#ttbm_settings_hotel_feature" title="<?php esc_attr_e('Features', 'tour-booking-manager'); ?>"><i class="mi mi-features"></i> <span><?php esc_html_e('Features', 'tour-booking-manager'); ?></span></li>
                                <li data-tabs-target="#ttbm_settings_hotel_activity" title="<?php esc_attr_e('Activities', 'tour-booking-manager'); ?>"><i class="mi mi-practice"></i> <span><?php esc_html_e('Activities', 'tour-booking-manager'); ?></span></li>
                                <li data-tabs-target="#ttbm_settings_hotel_area_info" title="<?php esc_attr_e('Area Info', 'tour-booking-manager'); ?>"><i class="mi mi-search-location"></i> <span><?php esc_html_e('Area Info', 'tour-booking-manager'); ?></span></li>
                                <li data-tabs-target="#ttbm_settings_hotel_faq" title="<?php esc_attr_e('FAQ', 'tour-booking-manager'); ?>"><i class="mi mi-messages-question"></i> <span><?php esc_html_e('FAQ', 'tour-booking-manager'); ?></span></li>
                            </ul>
                            <div class="tabsContent">
								<?php do_action('add_ttbm_settings_hotel_tab_content', $hotel_id); ?>
								<?php TTBM_Settings::render_wizard_footer(); ?>
                            </div>
                            <div class="ttbm-right-sidebar">
								<?php do_action('ttbm_hotel_right_sidebar_content', $hotel_id); ?>
                            </div>
                        </div>
                    </div>
                </div>
				<?php
			}
			/**
			 * Step-based layout of the hotel editor, same engine as TTBM_Settings::wizard_steps().
			 * 'panes' = tab panels shown stacked in the step, 'acc' = panels shown as collapsible
			 * cards, 'validate' = window.* validators that must pass before Next. Tab panels added
			 * by add-ons and not listed here are placed in the last step by the JS. Filterable.
			 */
			public static function wizard_steps(): array {
				$steps = array(
					'basic' => array(
						'key' => 'basic', 'icon' => 'fas fa-info-circle',
						'label' => __('Basic Info', 'tour-booking-manager'),
						'hint' => __('Title, description & map location', 'tour-booking-manager'),
						'panes' => array('#ttbm_general_info', '#ttbm_settings_hotel_location'), 'acc' => array(),
						'validate' => array('ttbmValidateTitle', 'ttbmValidateHotelLocation', 'ttbmValidateHotelMapLocation'),
					),
					'pricing' => array(
						'key' => 'pricing', 'icon' => 'fas fa-bed',
						'label' => __('Rooms & Pricing', 'tour-booking-manager'),
						'hint' => __('Room types, prices & availability', 'tour-booking-manager'),
						'panes' => array('#ttbm_settings_pricing'), 'acc' => array(),
						'validate' => array('ttbmValidateHotelRooms'),
					),
					'features' => array(
						'key' => 'features', 'icon' => 'fas fa-concierge-bell',
						'label' => __('Features & Activities', 'tour-booking-manager'),
						'hint' => __('What the hotel offers', 'tour-booking-manager'),
						'panes' => array('#ttbm_settings_hotel_feature', '#ttbm_settings_hotel_activity'), 'acc' => array(),
						'validate' => array(),
					),
					'more' => array(
						'key' => 'more', 'icon' => 'fas fa-sliders-h',
						'label' => __('Area & FAQ', 'tour-booking-manager'),
						'hint' => __('What is nearby & common questions', 'tour-booking-manager'),
						'panes' => array('#ttbm_settings_hotel_area_info', '#ttbm_settings_hotel_faq'), 'acc' => array(),
						'validate' => array(),
					),
				);
				return apply_filters('ttbm_hotel_wizard_steps', $steps);
			}
			public function render_title_required_notice(): void {
				$user_id = get_current_user_id();
				if (!get_transient('ttbm_hotel_title_required_' . $user_id)) {
					return;
				}
				delete_transient('ttbm_hotel_title_required_' . $user_id);
				?>
				<div class="notice notice-error is-dismissible">
					<p><strong><?php esc_html_e('Hotel title is required.', 'tour-booking-manager'); ?></strong></p>
				</div>
				<?php
			}
			public function render_featured_image_required_notice(): void {
				$user_id = get_current_user_id();
				if (!get_transient('ttbm_hotel_featured_image_required_' . $user_id)) {
					return;
				}
				delete_transient('ttbm_hotel_featured_image_required_' . $user_id);
				?>
				<div class="notice notice-error is-dismissible">
					<p><strong><?php esc_html_e('Featured image is required before publishing this hotel.', 'tour-booking-manager'); ?></strong></p>
				</div>
				<?php
			}
			public function save_hotel($post_id) {
				if (!isset($_POST['ttbm_hotel_type_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttbm_hotel_type_nonce'])), 'ttbm_hotel_type_nonce')) {
					return;
				}
				if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
					return;
				}
				if (!current_user_can('edit_post', $post_id)) {
					return;
				}
				if (get_post_type($post_id) !== 'ttbm_hotel') {
					return;
				}
				$submitted_title = self::resolve_submitted_title_from_request();
				if ($submitted_title === '') {
					remove_action('save_post', array($this, 'save_hotel'), 99);
					wp_update_post(['ID' => $post_id, 'post_status' => 'draft']);
					add_action('save_post', array($this, 'save_hotel'), 99, 1);
					set_transient('ttbm_hotel_title_required_' . get_current_user_id(), 1, 60);
					return;
				}
				// Title support is removed for hotels; persist the custom field value explicitly.
				$current_title = (string) get_post_field('post_title', $post_id);
				if ($current_title !== $submitted_title) {
					remove_action('save_post', array($this, 'save_hotel'), 99);
					$result = wp_update_post([
						'ID' => $post_id,
						'post_title' => $submitted_title,
					], true);
					if (is_wp_error($result) || (string) get_post_field('post_title', $post_id) !== $submitted_title) {
						global $wpdb;
						$wpdb->update(
							$wpdb->posts,
							array('post_title' => $submitted_title),
							array('ID' => $post_id),
							array('%s'),
							array('%d')
						);
						clean_post_cache($post_id);
					}
					add_action('save_post', array($this, 'save_hotel'), 99, 1);
				}
				// Some edit flows omit the custom featured-image field from the POST.
				// An existing valid thumbnail must not block every hotel setting below.
				$thumb_id = isset($_POST['_thumbnail_id']) && !is_array($_POST['_thumbnail_id'])
					? (int) sanitize_text_field(wp_unslash($_POST['_thumbnail_id']))
					: (int) get_post_thumbnail_id($post_id);
				if ($thumb_id <= 0) {
					remove_action('save_post', array($this, 'save_hotel'), 99);
					wp_update_post(['ID' => $post_id, 'post_status' => 'draft']);
					add_action('save_post', array($this, 'save_hotel'), 99, 1);
					set_transient('ttbm_hotel_featured_image_required_' . get_current_user_id(), 1, 60);
					return;
				}
				if (get_post_type($post_id) == 'ttbm_hotel') {
					$slider = isset($_POST['ttbm_display_slider_hotel']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_slider_hotel'])) ? 'on' : 'off';
					$hotel_faq_status = isset($_POST['ttbm_hotel_faq_status']) && sanitize_text_field(wp_unslash($_POST['ttbm_hotel_faq_status'])) ? 'on' : 'off';
					$images = isset($_POST['ttbm_gallery_images_hotel']) ? sanitize_text_field(wp_unslash($_POST['ttbm_gallery_images_hotel'])) : '';
					$all_images = explode(',', $images);
					update_post_meta($post_id, 'ttbm_display_slider_hotel', $slider);
					update_post_meta($post_id, 'ttbm_hotel_faq_status', $hotel_faq_status);
					update_post_meta($post_id, 'ttbm_gallery_images_hotel', $all_images);
				}
				if (get_post_type($post_id) == 'ttbm_hotel') {
					$ttbm_display_hotel_review = isset($_POST['ttbm_display_hotel_review']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_review'])) ? 'on' : 'off';
					$ttbm_display_service_review = isset($_POST['ttbm_display_service_review']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_service_review'])) ? 'on' : 'off';
					$ttbm_hotel_service_review = isset($_POST['ttbm_hotel_service_review']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_service_review'])) : '';
					$ttbm_hotel_service_rating = isset($_POST['ttbm_hotel_service_rating']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_service_rating'])) : '';
					$ttbm_hotel_review_title = isset($_POST['ttbm_hotel_review_title']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_review_title'])) : '';
					$ttbm_hotel_review_rating = isset($_POST['ttbm_hotel_review_rating']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_review_rating'])) : '';
					
					$ttbm_display_hotel_popular = isset($_POST['ttbm_display_hotel_popular']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_popular'])) ? 'on' : 'off';
					$ttbm_display_hotel_popular_text = isset($_POST['ttbm_display_hotel_popular_text']) ? sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_popular_text'])) : 'Popular';

					$ttbm_display_hotel_feature = isset($_POST['ttbm_display_hotel_feature']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_feature'])) ? 'on' : 'off';
					$ttbm_display_hotel_feature_text = isset($_POST['ttbm_display_hotel_feature_text']) ? sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_feature_text'])) : 'Feature';

					$ttbm_display_hotel_testimonial = isset($_POST['ttbm_display_hotel_testimonial']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_testimonial'])) ? 'on' : 'off';
					$ttbm_hotel_testimonial_title = isset($_POST['ttbm_hotel_testimonial_title']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_testimonial_title'])) : '';
					$ttbm_hotel_testimonial_text = isset($_POST['ttbm_hotel_testimonial_text']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_testimonial_text'])) : '';

					$ttbm_display_hotel_map 	= isset($_POST['ttbm_display_hotel_map']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_map'])) ? 'on' : 'off';
					$previous_hotel_location = (string) get_post_meta($post_id, 'ttbm_hotel_map_location', true);
					$previous_map_latitude = (string) get_post_meta($post_id, 'ttbm_map_latitude', true);
					$previous_map_longitude = (string) get_post_meta($post_id, 'ttbm_map_longitude', true);
					$ttbm_hotel_map_location 	= isset($_POST['ttbm_hotel_map_location']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_map_location'])) : $previous_hotel_location;
					$ttbm_map_latitude 	= array_key_exists('ttbm_map_latitude', $_POST) ? sanitize_text_field(wp_unslash($_POST['ttbm_map_latitude'])) : $previous_map_latitude;
					$ttbm_map_longitude 	= array_key_exists('ttbm_map_longitude', $_POST) ? sanitize_text_field(wp_unslash($_POST['ttbm_map_longitude'])) : $previous_map_longitude;
					if (class_exists('TTBM_Settings_Location')) {
						list($ttbm_map_latitude, $ttbm_map_longitude) = TTBM_Settings_Location::resolve_map_coordinates(
							$ttbm_hotel_map_location,
							$ttbm_map_latitude,
							$ttbm_map_longitude,
							$previous_hotel_location
						);
					}

					update_post_meta($post_id, 'ttbm_display_hotel_testimonial', $ttbm_display_hotel_testimonial);

					update_post_meta($post_id, 'ttbm_display_hotel_feature_text', $ttbm_display_hotel_feature_text);
					update_post_meta($post_id, 'ttbm_display_hotel_feature', $ttbm_display_hotel_feature);

                    update_post_meta($post_id, 'ttbm_display_hotel_popular', $ttbm_display_hotel_popular);
					update_post_meta($post_id, 'ttbm_display_hotel_popular_text', $ttbm_display_hotel_popular_text);

					update_post_meta($post_id, 'ttbm_hotel_testimonial_title', $ttbm_hotel_testimonial_title);
					update_post_meta($post_id, 'ttbm_hotel_testimonial_text', $ttbm_hotel_testimonial_text);
					
					update_post_meta($post_id, 'ttbm_display_hotel_review', $ttbm_display_hotel_review);
					update_post_meta($post_id, 'ttbm_display_service_review', $ttbm_display_service_review);
					update_post_meta($post_id, 'ttbm_hotel_service_review', $ttbm_hotel_service_review);
					update_post_meta($post_id, 'ttbm_hotel_service_rating', $ttbm_hotel_service_rating);
					update_post_meta($post_id, 'ttbm_hotel_review_title', $ttbm_hotel_review_title);
					update_post_meta($post_id, 'ttbm_hotel_review_rating', $ttbm_hotel_review_rating);
					
					update_post_meta($post_id, 'ttbm_display_hotel_map', $ttbm_display_hotel_map);
					update_post_meta($post_id, 'ttbm_hotel_map_location', $ttbm_hotel_map_location);
					update_post_meta($post_id, 'ttbm_map_latitude', $ttbm_map_latitude);
					update_post_meta($post_id, 'ttbm_map_longitude', $ttbm_map_longitude);
				
				}
				if (get_post_type($post_id) == 'ttbm_hotel') {
					$ttbm_display_location = isset($_POST['ttbm_display_hotel_location']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_location'])) ? 'on' : 'off';
					$ttbm_display_property_highlights = isset($_POST['ttbm_display_property_highlights']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_property_highlights'])) ? 'on' : 'off';
					$ttbm_display_hotel_parking = isset($_POST['ttbm_display_hotel_parking']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_parking'])) ? 'on' : 'off';
					$ttbm_hotel_property_highlights = isset($_POST['ttbm_hotel_property_highlights']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_property_highlights'])) : '';
					$ttbm_hotel_parking = isset($_POST['ttbm_hotel_parking']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_parking'])) : '';
					$ttbm_hotel_breakfast = isset($_POST['ttbm_hotel_breakfast']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_breakfast'])) : '';
					$ttbm_display_hotel_breakfast = isset($_POST['ttbm_display_hotel_breakfast']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_breakfast'])) ? 'on' : 'off';
					$ttbm_display_hotel_rating = isset($_POST['ttbm_display_hotel_rating']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_rating'])) ? 'on' : 'off';
					$ttbm_location_name = isset($_POST['ttbm_hotel_location']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_location'])) : '';
					$ttbm_hotel_rating = isset($_POST['ttbm_hotel_rating']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_rating'])) : '';
					update_post_meta($post_id, 'ttbm_hotel_rating', $ttbm_hotel_rating);
					update_post_meta($post_id, 'ttbm_display_hotel_rating', $ttbm_display_hotel_rating);
					update_post_meta($post_id, 'ttbm_display_property_highlights', $ttbm_display_property_highlights);
					update_post_meta($post_id, 'ttbm_hotel_property_highlights', $ttbm_hotel_property_highlights);
					update_post_meta($post_id, 'ttbm_display_hotel_location', $ttbm_display_location);
					update_post_meta($post_id, 'ttbm_hotel_location', $ttbm_location_name);
					update_post_meta($post_id, 'ttbm_display_hotel_parking', $ttbm_display_hotel_parking);
					update_post_meta($post_id, 'ttbm_hotel_parking', $ttbm_hotel_parking);
					update_post_meta($post_id, 'ttbm_display_hotel_breakfast', $ttbm_display_hotel_breakfast);
					update_post_meta($post_id, 'ttbm_hotel_breakfast', $ttbm_hotel_breakfast);
					/***************/
					$ttbm_display_distance = isset($_POST['ttbm_display_hotel_distance']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_hotel_distance'])) ? 'on' : 'off';
					$ttbm_hotel_distance_des = isset($_POST['ttbm_hotel_distance_des']) ? sanitize_text_field(wp_unslash($_POST['ttbm_hotel_distance_des'])) : '';
					update_post_meta($post_id, 'ttbm_display_hotel_distance', $ttbm_display_distance);
					update_post_meta($post_id, 'ttbm_hotel_distance_des', $ttbm_hotel_distance_des);
				}
				if (get_post_type($post_id) == 'ttbm_hotel') {
					$advance_option = isset($_POST['ttbm_display_advance']) && sanitize_text_field(wp_unslash($_POST['ttbm_display_advance'])) ? 'on' : 'off';
					update_post_meta($post_id, 'ttbm_display_advance', $advance_option);
					/************************/
					$old_ticket_type = TTBM_Global_Function::get_post_info($post_id, 'ttbm_room_details', array());
					$new_ticket_type = array();
					$icon = isset($_POST['room_type_icon']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['room_type_icon'])) : [];
					$names = isset($_POST['ttbm_hotel_room_name']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_name'])) : [];
					$ticket_price = isset($_POST['ttbm_hotel_room_price']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_price'])) : [];
					$sale_price = isset($_POST['sale_price']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['sale_price'])) : [];
					$qty = isset($_POST['ttbm_hotel_room_qty']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_qty'])) : [];
					$adult_qty = isset($_POST['ttbm_hotel_room_capacity_adult']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_capacity_adult'])) : [];
					$child_qty = isset($_POST['ttbm_hotel_room_capacity_child']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['ttbm_hotel_room_capacity_child'])) : [];
					$rsv = isset($_POST['room_reserve_qty']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['room_reserve_qty'])) : [];
					$qty_type = isset($_POST['room_qty_type']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['room_qty_type'])) : [];
					$description = isset($_POST['room_description']) ? array_map('sanitize_text_field', wp_unslash((array) $_POST['room_description'])) : [];
					$stored_rooms = self::stored_room_rows($old_ticket_type);
					$count = count($names);
					for ($i = 0; $i < $count; $i++) {
						$regular_price = $ticket_price[$i] ?? '';
						$available_qty = $qty[$i] ?? '';
						if ($names[$i] && is_numeric($regular_price) && (float) $regular_price >= 0 && is_numeric($available_qty) && (int) $available_qty > 0) {
							/* Keep the saved price rather than store a free room this user
							   may not create; a new room cannot start free. */
							if (self::is_new_free_room($stored_rooms, $names[$i], $regular_price)) {
								$stored = $stored_rooms[$names[$i]] ?? null;
								if (!is_array($stored)) {
									continue;
								}
								$regular_price = (string) ($stored['ttbm_hotel_room_price'] ?? '');
							}
							$new_ticket_type[] = array(
								'room_type_icon' => $icon[$i] ?? '',
								'ttbm_hotel_room_name' => $names[$i],
								'ttbm_hotel_room_price' => $regular_price,
								'sale_price' => $sale_price[$i] ?? '',
								'ttbm_hotel_room_qty' => $available_qty,
								'ttbm_hotel_room_capacity_adult' => $adult_qty[$i] ?? 0,
								'ttbm_hotel_room_capacity_child' => $child_qty[$i] ?? 0,
								'room_reserve_qty' => $rsv[$i] ?? 0,
								'room_qty_type' => $qty_type[$i] ?? 'inputbox',
								'room_description' => $description[$i] ?? '',
							);
						}
					}
					$ticket_type_list = apply_filters('ttbm_hotel_type_arr_save', $new_ticket_type);
					if (!empty($ticket_type_list) && $ticket_type_list != $old_ticket_type) {
						update_post_meta($post_id, 'ttbm_room_details', $ticket_type_list);
					} elseif (empty($ticket_type_list) && $old_ticket_type) {
						delete_post_meta($post_id, 'ttbm_room_details', $old_ticket_type);
					}
				}
				
			}
		}
		new TTBM_Settings_Hotel();
	}
