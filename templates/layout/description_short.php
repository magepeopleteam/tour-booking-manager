<?php
	if ( ! defined( 'ABSPATH' ) ) {
		die;
	} // Cannot access pages directly.
	$ttbm_post_id = $ttbm_post_id ?? get_the_id();
	$description = TTBM_Global_Function::get_post_info( $ttbm_post_id, 'ttbm_short_description' );
	// The automatic teaser is cut from the tour's own text, so it follows the tour's password.
	if ( strlen($description) == 0 && ! post_password_required( $ttbm_post_id ) )
	{
		$post_content = get_post_field( 'post_content', $ttbm_post_id );
		$post_content = sanitize_text_field($post_content);
		$description = substr($post_content,0,100);
		$description = (strlen($description) >= 100) ? $description.'...':$description;
	}
	
	if ( $description ) 
	{
	?>
	<div class="ttbm_description ttbm_wp_editor" >
		<div data-placeholder>
			<?php echo esc_html($description,'tour-booking-manager'); ?>
		</div>
	</div>
	<?php 
	}