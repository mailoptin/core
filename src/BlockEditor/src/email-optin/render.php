<?php
// "id" is where blocks saved before "optin" existed keep the optin's uuid or numeric id.
$mo_optin_id = ! empty($attributes['optin']) ? $attributes['optin'] : ($attributes['id'] ?? '');

if (empty($mo_optin_id)) return;
?>
<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php echo do_shortcode(sprintf('[mo-optin-form id="%s"]', esc_attr(sanitize_text_field($mo_optin_id)))); ?>
</div>
