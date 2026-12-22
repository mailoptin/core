<?php if (empty($attributes['id']) || '––––' === $attributes['id']) return; // the select's empty choice, which older versions saved ?>
<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php
	// older blocks saved the numeric optin id; newer ones save the optin uuid.
	$mo_optin_id = is_numeric($attributes['id']) ? absint($attributes['id']) : sanitize_text_field($attributes['id']);
	$mo_optin = do_shortcode(sprintf('[mo-optin-form id="%s"]', esc_attr($mo_optin_id)));
	// A form with display rules starts hidden, and mailoptin.js, which shows it, isn't in the editor.
	if (defined('REST_REQUEST') && REST_REQUEST && 'edit' === ($_GET['context'] ?? '')) {
		$mo_optin = preg_replace('/(<div id=[^>]*\bmoOptinForm\b[^>]*)display: ?none/', '$1', $mo_optin, 1);
	}
	echo $mo_optin;
	?>
</div>
