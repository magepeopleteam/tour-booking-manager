<?php
if (!defined('ABSPATH')) {
	die;
}

/** Keep operational records behind the same permission as the booking screens. */
if (!class_exists('TTBM_Security')) {
	class TTBM_Security {
		private static function internal_post_types() {
			return array('ttbm_booking', 'ttbm_service_booking', 'ttbm_custom_order', 'ttbm_hotel_booking', 'ttbm_ahistory', 'ttbm_reg_form');
		}

		/**
		 * Keys that core's Custom Fields (meta[] on save, the add-meta AJAX) must not write.
		 * link_wc_product / link_ttbm_id tie a tour or hotel to its hidden WooCommerce
		 * product, and check_if_run_once records that the product was made; the plugin
		 * writes all of them itself.
		 */
		public static function protected_meta($protected, $meta_key, $meta_type) {
			if ('post' === $meta_type && in_array($meta_key, array('ttbm_theme_file', 'ttbm_hotel_template', 'link_wc_product', 'link_ttbm_id', 'check_if_run_once', 'ttbm_ticket_type'), true)) {
				return true;
			}
			return $protected;
		}

		public static function post_type_args($args, $post_type) {
			if (!in_array($post_type, self::internal_post_types(), true)) {
				return $args;
			}
			$args['show_ui'] = isset($args['show_ui']) ? $args['show_ui'] : !empty($args['public']);
			$args['public'] = false;
			$args['publicly_queryable'] = false;
			$args['exclude_from_search'] = true;
			$args['has_archive'] = false;
			$args['rewrite'] = false;
			$args['map_meta_cap'] = false;
			$args['capabilities'] = array_fill_keys(array(
				'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts',
				'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts',
				'delete_published_posts', 'delete_others_posts', 'edit_private_posts',
				'edit_published_posts', 'create_posts',
			), 'manage_options');
			return $args;
		}

		/**
		 * Whether the current visitor may see a guide, place, hotel or tour at all:
		 * right post type, and published (or private and readable by this user).
		 */
		public static function can_view_post($post_id, $post_type): bool {
			$post_id = absint($post_id);
			if (!$post_id || $post_type !== get_post_type($post_id)) {
				return false;
			}
			$status = get_post_status($post_id);
			return 'publish' === $status || ('private' === $status && current_user_can('read_post', $post_id));
		}

		/**
		 * Whether the body of that post may be printed. Templates that read post_content or
		 * post_excerpt with get_post_field() bypass core's password form, so they must ask here.
		 */
		public static function can_view_post_body($post_id, $post_type): bool {
			return self::can_view_post($post_id, $post_type) && !post_password_required(absint($post_id));
		}

		/**
		 * HTML allowed in text written in the tour and hotel editors (FAQ answers,
		 * itinerary days): the post allow-list without class and data-* attributes.
		 * The admin scripts act on elements by class and read data-* values (for
		 * example .dependency-field and its data-depends JSON), so this text must
		 * not be able to carry them onto the edit screen of the user who reviews it.
		 */
		public static function content_allowed_html(): array {
			$allowed = wp_kses_allowed_html('post');
			foreach ($allowed as $tag => $attributes) {
				if (!is_array($attributes)) {
					continue;
				}
				foreach (array_keys($attributes) as $attribute) {
					if ('class' === $attribute || 0 === strpos($attribute, 'data-')) {
						unset($attributes[$attribute]);
					}
				}
				$allowed[$tag] = $attributes;
			}
			return $allowed;
		}

		/** Filter editor text on save and on output (text stored by older versions is filtered when printed). */
		public static function kses_content($content): string {
			return wp_kses(is_scalar($content) ? (string) $content : '', self::content_allowed_html());
		}

		/**
		 * Escape plain text that is stored as a visible order item detail.
		 *
		 * WooCommerce prints these details through rawurldecode() and wp_kses_post().
		 * sanitize_text_field() keeps a "<" followed by whitespace, and wp_kses_post()
		 * turns that back into a real element, so the text has to be stored escaped.
		 * Percent sequences are encoded too, or "%3C" would become "<" on display.
		 */
		public static function order_item_text($text): string {
			$text = esc_html(is_scalar($text) ? (string) $text : '');
			return (string) preg_replace('/%(?=[0-9A-Fa-f]{2})/', '&#37;', $text);
		}

		/** Submitted IDs reduced to posts of that type which the current user may read. */
		public static function readable_post_ids($ids, $post_type): array {
			$ids = array_unique(array_filter(array_map('absint', array_filter((array) $ids, 'is_scalar'))));
			return array_values(array_filter($ids, static function ($id) use ($post_type) {
				return $post_type === get_post_type($id) && current_user_can('read_post', $id);
			}));
		}

		/** Core REST permits reading published posts regardless of their edit capability. */
		public static function rest_access($result, $server, $request) {
			foreach (self::internal_post_types() as $post_type) {
				$type = get_post_type_object($post_type);
				if (!$type || !$type->show_in_rest) {
					continue;
				}
				$namespace = !empty($type->rest_namespace) ? $type->rest_namespace : 'wp/v2';
				$base = !empty($type->rest_base) ? $type->rest_base : $post_type;
				$route = '/' . trim($namespace, '/') . '/' . trim($base, '/');
				if (preg_match('~^' . preg_quote($route, '~') . '(?:/|$)~i', $request->get_route()) && !current_user_can('manage_options')) {
					return new WP_Error('ttbm_private_records', __('You do not have permission to access booking records.', 'tour-booking-manager'), array('status' => rest_authorization_required_code()));
				}
			}
			return $result;
		}
	}
	add_filter('register_post_type_args', array('TTBM_Security', 'post_type_args'), 20, 2);
	add_filter('rest_pre_dispatch', array('TTBM_Security', 'rest_access'), 10, 3);
	add_filter('is_protected_meta', array('TTBM_Security', 'protected_meta'), 10, 3);
}
