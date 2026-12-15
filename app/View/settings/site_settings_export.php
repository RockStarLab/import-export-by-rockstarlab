<?php
/**
 * Export → Site settings: choose sections and download one file.
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;

$rsl_ie_ss_labels  = \RockStarLab\ImportExport\Service\Site_Settings_Service::labels();
$rsl_ie_ss_summary = ( new \RockStarLab\ImportExport\Service\Site_Settings_Service() )->current_summary();
?>
<div id="rsl-ie-site-settings-export" class="import-export-by-rockstarlab wrap">
	<h1><?php esc_html_e( 'Export Data', 'import-export-by-rockstarlab' ); ?></h1>
	<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=rsl-ie-export' ) ); ?>"><?php esc_html_e( 'Back to content types', 'import-export-by-rockstarlab' ); ?></a></p>
	<h2><?php esc_html_e( 'Site settings', 'import-export-by-rockstarlab' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'One file with the look and the main settings of this site: widgets, Customizer settings of the active theme, Additional CSS, menu locations, site title and icon, reading and permalink settings. Import it on another site under Import → Site settings. Pages, posts and menus themselves are not in this file: move them with their own content types first.', 'import-export-by-rockstarlab' ); ?>
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rsl-ie-site-settings-form">
		<input type="hidden" name="action" value="rsl_ie_site_settings_download">
		<?php wp_nonce_field( 'rsl_ie_site_settings_download' ); ?>
		<fieldset class="rsl-ie-site-settings-sections">
			<legend class="screen-reader-text"><?php esc_html_e( 'Sections', 'import-export-by-rockstarlab' ); ?></legend>
			<?php foreach ( \RockStarLab\ImportExport\Service\Site_Settings_Service::screen_order() as $rsl_ie_ss_key ) : ?>
				<p>
					<label>
						<input type="checkbox" name="sections[]" value="<?php echo esc_attr( $rsl_ie_ss_key ); ?>" checked>
						<strong><?php echo esc_html( $rsl_ie_ss_labels[ $rsl_ie_ss_key ] ); ?></strong>
					</label>
					<br><span class="description"><?php echo esc_html( $rsl_ie_ss_summary[ $rsl_ie_ss_key ] ?? '' ); ?></span>
				</p>
			<?php endforeach; ?>
		</fieldset>
		<p>
			<label>
				<input type="checkbox" name="include_images" value="1" checked>
				<?php esc_html_e( 'Include images (logo, site icon, header and background images, images in widgets): the file becomes a ZIP', 'import-export-by-rockstarlab' ); ?>
			</label>
			<br><span class="description"><?php esc_html_e( 'Without images the file is JSON and the other site downloads the images from this site, if it can reach it.', 'import-export-by-rockstarlab' ); ?></span>
		</p>
		<p class="description"><?php esc_html_e( 'Values whose name looks like a password, token, API key or license key are left out of the file.', 'import-export-by-rockstarlab' ); ?></p>
		<p>
			<button type="submit" class="button button-primary button-large rsl-ie-site-settings-download">
				<span class="dashicons dashicons-download"></span>
				<?php esc_html_e( 'Download settings file', 'import-export-by-rockstarlab' ); ?>
			</button>
		</p>
	</form>
</div>
