<?php
	if (!defined('ABSPATH')) {
		die;
	}
	$ttbm_post_id = $ttbm_post_id ?? get_the_id();
	$faqs = get_post_meta($ttbm_post_id, 'mep_event_faq', true);
	$display_faq = get_post_meta($ttbm_post_id, 'ttbm_display_faq', true);
	if (!empty($faqs) && $display_faq == 'on') {
		?>
        <div class="ttbm_wp_editor ttbm_faq_section">
			<h2 class="content-title ttbm_section_title"><?php esc_html_e( 'FAQ', 'tour-booking-manager' ); ?></h2>

            <div class="ttbm_faq_content ttbm_faq_list">
                <?php foreach ($faqs as $key => $faq) { ?>
                    <div class="ttbm_faq_item">
                        <div class="ttbm_faq_title justifyBetween" data-open-icon="fa-plus" data-close-icon="fa-minus" data-collapse-target="#ttbm_faq_datails_<?php echo esc_attr($key); ?>" data-add-class="active">
                            <h5><?php echo esc_html($faq['ttbm_faq_title']); ?></h5>
                            <span data-icon class="fas fa-plus" aria-hidden="true"></span>
                        </div>
                        <div data-collapse="#ttbm_faq_datails_<?php echo esc_attr($key); ?>">
                            <div class="ttbm_faq_content ttbm_wp_editor">
                                <?php echo TTBM_Security::kses_content(html_entity_decode($faq['ttbm_faq_content'])); ?>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>
        </div>
	<?php } ?>