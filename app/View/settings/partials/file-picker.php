<?php
/**
 * Styled file input: drop area, button and the name of the chosen file.
 *
 * Set before require: $rsl_ie_picker_id (input id), $rsl_ie_picker_accept (accept attribute),
 * $rsl_ie_picker_label (accessible name of the input). file-picker.js shows the chosen file.
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;
?>
<label class="rsl-ie-file-picker" for="<?php echo esc_attr( $rsl_ie_picker_id ); ?>">
	<input type="file" id="<?php echo esc_attr( $rsl_ie_picker_id ); ?>" accept="<?php echo esc_attr( $rsl_ie_picker_accept ); ?>" aria-label="<?php echo esc_attr( $rsl_ie_picker_label ); ?>">
	<span class="rsl-ie-file-picker-icon dashicons dashicons-media-default" aria-hidden="true"></span>
	<span class="rsl-ie-file-picker-text">
		<span class="rsl-ie-file-picker-empty"><?php esc_html_e( 'Drag & Drop your file here', 'import-export-by-rockstarlab' ); ?></span>
		<strong class="rsl-ie-file-picker-name" aria-live="polite"></strong>
		<span class="rsl-ie-file-picker-size"></span>
	</span>
	<span class="button" aria-hidden="true"><?php esc_html_e( 'Select File', 'import-export-by-rockstarlab' ); ?></span>
</label>
