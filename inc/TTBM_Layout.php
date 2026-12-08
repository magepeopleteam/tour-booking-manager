<?php
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('TTBM_Layout')) {
		class TTBM_Layout {
			public function __construct() {
				add_action('ttbm_hidden_item_table', array($this, 'hidden_item_table'), 10, 2);
				add_action('ttbm_time_select', array($this, 'time_select'), 20, 2);
			}
			/****************************/
			public function hidden_item_table($hook_name, $data = array()) {
				?>
                <div class="ttbm_hidden_content">
                    <table>
                        <tbody class="ttbm_hidden_item">
						<?php do_action($hook_name, $data); ?>
                        </tbody>
                    </table>
                </div>
				<?php
			}
			/*****************************/
			public static function switch_button($name, $checked = '') {
				$active_class = $checked ? ' mActive' : '';
				?>
                <label class="roundSwitchLabel">
                    <input type="checkbox" name="<?php echo esc_attr($name); ?>" <?php echo esc_attr($checked); ?>>
                    <span class="roundSwitch<?php echo esc_attr($active_class); ?>" data-collapse-target="#<?php echo esc_attr($name); ?>"></span>
                </label>
				<?php
			}
			public static function single_image_button($name) {
				?>
                <div class="ttbm_add_single_image">
                    <input type="hidden" name="<?php echo esc_attr($name); ?>"/>
                    <button type="button" class="_dButton_xs">
                        <span class="fas fa-plus-square"></span>
						<?php esc_html_e('Add Image', 'tour-booking-manager'); ?>
                    </button>
                </div>
				<?php
			}
			public static function add_multi_image($name, $images) {
				$images = is_array($images) ? TTBM_Global_Function::array_to_string($images) : $images;
				?>
                <div class="ttbm_multi_image_area">
                    <input type="hidden" class="ttbm_multi_image_value" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($images); ?>"/>
                    <div class="ttbm_multi_image">
						<?php
							$all_images = explode(',', $images);
							if ($images && sizeof($all_images) > 0) {
								foreach ($all_images as $image) {
									?>
                                    <div class="ttbm_multi_image_item" data-image-id="<?php echo esc_attr($image); ?>">
                                        <span class="fas fa-times circleIcon_xs ttbm_remove_multi_image"></span>
                                        <img class="w-100" src="<?php echo esc_url(TTBM_Global_Function::get_image_url('', $image, 'medium')); ?>" alt="<?php echo esc_attr($image); ?>"/>
                                    </div>
									<?php
								}
							}
						?>
                    </div>
                    <div class="">
						<?php TTBM_Custom_Layout::add_new_button(esc_html__('Add Image', 'tour-booking-manager'), 'ttbm_add_multi_image', '_themeButton_xs'); ?>
                    </div>
                </div>
				<?php
			}
			public static function availability_button( $tour_id, $compact = false ) {
				$label = $compact
					? TTBM_Function::get_translation_settings( 'ttbm_string_check_availability', esc_html__( 'Check', 'tour-booking-manager' ) )
					: TTBM_Function::get_translation_settings( 'ttbm_string_check_availability', esc_html__( 'Check availability', 'tour-booking-manager' ) );
				?>
                <button class="navy_blueButton ttbm_check_ability ttbm-date-select__action" type="button">
					<span class="ttbm-date-select__action-icon fas fa-search" aria-hidden="true"></span>
					<span class="ttbm_check_ability__label">
						<?php
						echo esc_html( $label );
						?>
					</span>
                </button>
				<?php
			}
			public static function render_time_slots( $tour_id, $date, $time_slots, $check_ability = '' ) {
				if ( ! is_array( $time_slots ) || empty( $time_slots ) ) {
					return;
				}
				$check_ability  = $check_ability ?: TTBM_Global_Function::get_post_info( $tour_id, 'ttbm_ticketing_system', 'availability_section' );
				$base_timestamp = strtotime( $date );
				$base_date      = $base_timestamp ? gmdate( 'Y-m-d', $base_timestamp ) : $date;
				$timewise_stock = TTBM_Function::is_timewise_stock_enabled( $tour_id );
				if ( $timewise_stock ) {
					/*
					 * Each slot needs its own sold count. Pull every booking row for
					 * this tour once up front so those lookups resolve in PHP instead
					 * of firing a query per slot.
					 */
					TTBM_Function::prime_sold_cache( array( $tour_id ) );
				}
				$slots          = array();
				foreach ( $time_slots as $time_slot ) {
					$slot_time = TTBM_Function::normalize_time_value( $time_slot );
					if ( ! $slot_time ) {
						continue;
					}
					$slot_label = is_array( $time_slot ) ? ( $time_slot['label'] ?? $time_slot['mep_ticket_time_name'] ?? $slot_time ) : $slot_time;
					$slot_timestamp = strtotime( $base_date . ' ' . $slot_time );
					if ( ! $slot_timestamp ) {
						continue;
					}
					$availability = $timewise_stock
						? TTBM_Function::get_timewise_slot_availability( $tour_id, $base_date, $slot_time )
						: array( 'enabled' => false );
					$slot_value = gmdate( 'Y-m-d H:i', $slot_timestamp );
					$slots[] = array(
						'value'     => $slot_value,
						'label'     => $slot_label,
						/*
						 * false = this slot has no cap of its own; render it exactly as before.
						 * Otherwise read the seat count the ticket table and checkout use, not the
						 * raw slot pool: a later filter (PRO's date Capacity Override) can change it.
						 */
						'available' => ! empty( $availability['enabled'] ) ? max( 0, (int) TTBM_Function::get_total_available( $tour_id, $slot_value ) ) : false,
					);
				}
				if ( empty( $slots ) ) {
					return;
				}
				$slot_count = count( $slots );
				?>
				<div class="ttbm-time-slots">
					<div class="ttbm-time-slots__header">
						<span class="ttbm-time-slots__title"><?php esc_html_e( 'Select Time', 'tour-booking-manager' ); ?></span>
						<span class="ttbm-time-slots__count">
							<?php
							printf(
								esc_html( _n( '%d slot available', '%d slots available', $slot_count, 'tour-booking-manager' ) ),
								(int) $slot_count
							);
							?>
						</span>
					</div>
					<?php if ( $check_ability === 'availability_section' ) { ?>
						<div class="ttbm-time-slots__list" role="group" aria-label="<?php esc_attr_e( 'Select Time', 'tour-booking-manager' ); ?>">
							<input type="text" data-radio-value name="ttbm_select_time" class="dNone formControl" value=""/>
							<?php foreach ( $slots as $slot ) {
								$sold_out = ( false !== $slot['available'] && $slot['available'] < 1 );
								?>
								<span class="customRadio button_type ttbm-time-slot<?php echo esc_attr( $sold_out ? ' mage_disabled ttbm-time-slot--sold-out' : '' ); ?>"
									data-radio="<?php echo esc_attr( $slot['value'] ); ?>"
									<?php if ( false !== $slot['available'] ) { ?>data-available="<?php echo esc_attr( $slot['available'] ); ?>"<?php } ?>
									<?php echo $sold_out ? 'aria-disabled="true"' : ''; ?>>
									<span class="ttbm-time-slot__label"><?php echo esc_html( $slot['label'] ); ?></span>
									<?php if ( false !== $slot['available'] ) { ?>
										<small class="ttbm-time-slot__stock">
											<?php
											echo $sold_out
												? esc_html__( 'Sold out', 'tour-booking-manager' )
												/* translators: %d: seats still available on this time slot */
												: esc_html( sprintf( _n( '%d seat left', '%d seats left', $slot['available'], 'tour-booking-manager' ), $slot['available'] ) );
											?>
										</small>
									<?php } ?>
								</span>
							<?php } ?>
						</div>
					<?php } else { ?>
						<label class="ttbm-time-slots__select">
							<select class="formControl" name="ttbm_select_time">
								<option value="" selected disabled><?php esc_html_e( 'Select Time', 'tour-booking-manager' ); ?></option>
								<?php foreach ( $slots as $slot ) {
									$sold_out = ( false !== $slot['available'] && $slot['available'] < 1 );
									$option_label = $slot['label'];
									if ( false !== $slot['available'] ) {
										/* Escaped once, at output on the option below. */
										$option_label .= $sold_out
											? ' - ' . __( 'Sold out', 'tour-booking-manager' )
											/* translators: %d: seats still available on this time slot */
											: ' - ' . sprintf( _n( '%d seat left', '%d seats left', $slot['available'], 'tour-booking-manager' ), $slot['available'] );
									}
									?>
									<option value="<?php echo esc_attr( $slot['value'] ); ?>" <?php disabled( $sold_out ); ?>><?php echo esc_html( $option_label ); ?></option>
								<?php } ?>
							</select>
						</label>
					<?php } ?>
				</div>
				<?php
			}
			public static function time_select( $tour_id, $date ) {
				if ( class_exists( 'TTBM_Layout_Pro' ) ) {
					return;
				}
				$time_slots = TTBM_Function::get_time( $tour_id, $date );
				self::render_time_slots( $tour_id, $date, $time_slots );
			}
			public static function ttbm_add_button($button_text, $class = 'ttbm_add_item', $button_class = '_themeButton_xs ', $icon_class = 'fas fa-plus-square') {
				?>
                <button class="<?php echo esc_attr($button_class . ' ' . $class); ?>" type="button">
                    <span class="<?php echo esc_attr($icon_class); ?> pe-1"></span>
                    <span class="ml_xs"><?php echo esc_html($button_text); ?></span>
                </button>
				<?php
			}
			public static function add_new_button($button_text, $class = 'ttbm_add_item', $button_class = 'btn', $icon_class = 'fas fa-plus-square') {
				?>
                <button class="<?php echo esc_attr($button_class . ' ' . $class); ?>" type="button">
                    <span class="<?php echo esc_attr($icon_class); ?>"></span>
                    <span class="ml_xs"><?php echo esc_html($button_text); ?></span>
                </button>
				<?php
			}
			public static function move_remove_button() {
				?>
                <div class="allCenter">
                    <div class="buttonGroup max_100">
                        <button class="_warningButton_xs ttbm_item_remove" type="button">
                            <span class="fas fa-trash-alt mp_zero"></span>
                        </button>
                        <div class="_mpBtn_themeButton_xs ttbm_sortable_button" type="">
                            <span class="fas fa-expand-arrows-alt mp_zero"></span>
                        </div>
                    </div>
                </div>
				<?php
			}
			public static function qty_input($name, $available_seat, $ticket_qty_type, $default_qty, $min_qty, $max_qty, $ticket_price_raw, $input_name, $tour_id = '') {
                $default_qty = max($default_qty, $min_qty);
				$data_ticket_name = preg_replace('/[^A-Za-z0-9\-]/', '', $name);
				// Always use plus/minus text input (ignore dropdown setting).
				// Show quantity input if available seats >= minimum quantity required
				// This allows booking when tickets are available (e.g., 1 available with min_qty 0 or 1)
				if ($available_seat >= $min_qty && $available_seat > 0) {
					$effective_max = $max_qty > 0 ? min((int)$max_qty, (int)$available_seat) : (int)$available_seat;

					?>
                    <div class="ticket-type-name"  data-ticket-type-name="<?php echo esc_attr($data_ticket_name); ?>">
                        <div class="groupContent qtyIncDec" data-ticket-type-name="<?php echo esc_html($data_ticket_name); ?>">
                            <div class="decQty addonGroupContent" aria-label="<?php esc_attr_e( 'Decrease quantity', 'tour-booking-manager' ); ?>">
                                <span class="qty-btn-icon" aria-hidden="true"></span>
                            </div>
                            <label>
                                <input type="text"
                                       class="formControl inputIncDec"
                                       data-price="<?php echo esc_attr($ticket_price_raw); ?>"
                                       name="<?php echo esc_attr($input_name); ?>"
                                       value="<?php echo esc_attr(max(0, $default_qty)); ?>"
                                       min="<?php echo esc_attr($min_qty); ?>"
                                       max="<?php echo esc_attr($effective_max); ?>"
                                />
                            </label>
                            <div class="incQty addonGroupContent" aria-label="<?php esc_attr_e( 'Increase quantity', 'tour-booking-manager' ); ?>">
                                <span class="qty-btn-icon" aria-hidden="true"></span>
                            </div>
                        </div>
                    </div>
				<?php } else { ?>
                    <input type="hidden" name="<?php echo esc_attr($input_name); ?>"/>
                    <span class='textWarning'>
					<?php
						$no_seat_msg = get_option('ttbm_basic_translation_settings');
						$default_msg = esc_html__('Sorry, Not Available', 'tour-booking-manager');
						echo isset($no_seat_msg['ttbm_no_seat_available']) ? esc_html($no_seat_msg['ttbm_no_seat_available']) : esc_html($default_msg);
					?>
					</span>
					<?php
				}
			}
			public static function tour_list_in_select() {
				$label = TTBM_Function::get_name();
				?>
                <label class="min_400 ttbm_id_select">
                    <select name="ttbm_id" class="formControl ttbm_select2" id="all_tour_list" required>
                        <option value="" selected><?php echo esc_html__('Select', 'tour-booking-manager') . ' ' . esc_html($label); ?></option>
						<?php
							$post_query = TTBM_Global_Function::query_post_type(TTBM_Function::get_cpt_name());
							$all_posts = $post_query->posts;
							foreach ($all_posts as $post) {
								$ttbm_post_id = $post->ID;
								$tour_id = TTBM_Function::post_id_multi_language($ttbm_post_id);
								if ($ttbm_post_id == $tour_id) {
									$recurring = TTBM_Function::recurring_check($ttbm_post_id);
									$tour_type = TTBM_Function::get_tour_type($ttbm_post_id);
									?>
                                    <option value="<?php echo esc_attr($ttbm_post_id); ?>" data-recurring="<?php echo esc_attr($recurring ? 'yes' : ''); ?>">
										<?php echo esc_html(get_the_title($ttbm_post_id)); ?>
										<?php echo esc_html($recurring ? '- Multi date' : ''); ?>
										<?php echo esc_html($tour_type == 'hotel' ? '- Hotel' : ''); ?>
                                    </option>
									<?php
								}
							}
							wp_reset_postdata();
						?>
                    </select>
                </label>
				<?php
			}
			public static function hotel_list_in_select($hotel_list_id) {
				$label = TTBM_Function::get_name();
				?>
                <label class="min_400 ttbm_id_select">
                    <select name="ttbm_id" class="formControl ttbm_select2" id="<?php echo esc_attr($hotel_list_id) ?>" required>
                        <option value="" selected><?php echo esc_html__('All hotels', 'tour-booking-manager'); ?></option>
						<?php
							$post_query = TTBM_Global_Function::query_post_type('ttbm_hotel');
							$all_posts = $post_query->posts;
							foreach ($all_posts as $post) {
								$ttbm_post_id = $post->ID;
								$hotel_id = TTBM_Function::post_id_multi_language($ttbm_post_id);
								if ($ttbm_post_id == $hotel_id) {
									$recurring = TTBM_Function::recurring_check($ttbm_post_id);
									$tour_type = TTBM_Function::get_tour_type($ttbm_post_id);
									?>
                                    <option value="<?php echo esc_attr($ttbm_post_id); ?>" data-recurring="<?php echo esc_attr($recurring ? 'yes' : ''); ?>">
										<?php echo esc_html(get_the_title($ttbm_post_id)); ?>
										<?php echo esc_html($recurring ? '- Multi date' : ''); ?>
										<?php echo esc_html($tour_type == 'hotel' ? '- Hotel' : ''); ?>
                                    </option>
									<?php
								}
							}
							wp_reset_postdata();
						?>
                    </select>
                </label>
				<?php
			}
			/****************************/
			public static function pro_text() {
				ob_start();
				if (!class_exists('TTBM_Woocommerce_Plugin_Pro')) {
					?>
                    &nbsp;
                    <h6 class="ttbm_pro_badge">Pro</h6>
					<?php
				}
				return ob_get_clean();
			}
			public static function no_pro_disabled($name): string {
				$text = '';
				if (!class_exists('TTBM_Woocommerce_Plugin_Pro')) {
					if ($name == 'ttbm_particular_dates' || $name == 'mep_ticket_times_global' || $name == 'mep_disable_ticket_time') {
						$text = 'disabled';
					}
					if ($name == 'mep_ticket_times_sat' || $name == 'mep_ticket_times_sun' || $name == 'mep_ticket_times_mon') {
						$text = 'disabled';
					}
					if ($name == 'mep_ticket_times_tue' || $name == 'mep_ticket_times_wed' || $name == 'mep_ticket_times_thu') {
						$text = 'disabled';
					}
					if ($name == 'mep_ticket_times_fri' || $name == 'mep_ticket_off_dates' || $name == 'mep_ticket_offdays' || $name == 'ttbm_enable_off_schedule') {
						$text = 'disabled';
					}
				}
				return $text;
			}
		}
		new TTBM_Layout();
	}
