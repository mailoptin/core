<?php
// "id" is where blocks saved before "optin" existed keep the optin's uuid or numeric id.
$mo_optin_id = ! empty($attributes['optin']) ? $attributes['optin'] : ($attributes['id'] ?? '');

if (empty($mo_optin_id) || '––––' === $mo_optin_id) return; // the select's empty choice, which older versions saved
?>
<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php
	$mo_optin = do_shortcode(sprintf('[mo-optin-form id="%s"]', esc_attr(sanitize_text_field($mo_optin_id))));
	// A form with display rules starts hidden, and mailoptin.js, which shows it, isn't in the editor.
	if (defined('REST_REQUEST') && REST_REQUEST && 'edit' === ($_GET['context'] ?? '')) {
		$mo_optin = preg_replace('/(<div id=[^>]*\bmoOptinForm\b[^>]*)display: ?none/', '$1', $mo_optin, 1);
	}
	echo $mo_optin;
	?>
</div>
