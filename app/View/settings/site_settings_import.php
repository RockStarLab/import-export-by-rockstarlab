<?php
/**
 * Import → Site settings: upload a site settings file, check it, dry run, import.
 *
 * The script module site-settings.js drives the screen.
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="rsl-ie-site-settings-import" class="import-export-by-rockstarlab wrap" data-max-bytes="<?php echo esc_attr( (string) \RockStarLab\ImportExport\Service\Site_Settings_Service::MAX_ZIP_BYTES ); ?>">
	<h1><?php esc_html_e( 'Import Data', 'import-export-by-rockstarlab' ); ?></h1>
	<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=rsl-ie-import' ) ); ?>"><?php esc_html_e( 'Back to content types', 'import-export-by-rockstarlab' ); ?></a></p>
	<h2><?php esc_html_e( 'Site settings', 'import-export-by-rockstarlab' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'Load a site settings file (.json or .zip) made under Export → Site settings: widgets, Customizer settings, Additional CSS, menu locations, site title and icon, reading and permalinks. Each section you import replaces the same section on this site. Pages and menus are found on this site by slug, so move them first.', 'import-export-by-rockstarlab' ); ?>
	</p>

	<div class="rsl-ie-site-settings-upload">
		<h3><?php esc_html_e( 'Site settings file', 'import-export-by-rockstarlab' ); ?></h3>
		<?php
		$rsl_ie_picker_id     = 'rsl-ie-site-settings-file';
		$rsl_ie_picker_accept = '.json,.zip,application/json,application/zip';
		$rsl_ie_picker_label  = __( 'Site settings file', 'import-export-by-rockstarlab' );
		require __DIR__ . '/partials/file-picker.php';
		?>
		<p>
			<button type="button" class="button button-primary" id="rsl-ie-site-settings-check"><?php esc_html_e( 'Check file', 'import-export-by-rockstarlab' ); ?></button>
			<span class="spinner"></span>
		</p>
	</div>

	<div class="rsl-ie-site-settings-message" role="status" aria-live="polite"></div>

	<div class="rsl-ie-site-settings-preview" hidden>
		<h3><?php esc_html_e( 'What the file holds and what it replaces here', 'import-export-by-rockstarlab' ); ?></h3>
		<p class="rsl-ie-site-settings-source"></p>
		<div class="rsl-ie-site-settings-theme notice notice-warning inline" hidden></div>
		<div class="rsl-ie-site-settings-unknown notice notice-warning inline" hidden></div>
		<table class="widefat striped rsl-ie-site-settings-table">
			<thead>
				<tr>
					<th class="check-column"></th>
					<th><?php esc_html_e( 'Section', 'import-export-by-rockstarlab' ); ?></th>
					<th><?php esc_html_e( 'In the file', 'import-export-by-rockstarlab' ); ?></th>
					<th><?php esc_html_e( 'On this site now (will be replaced)', 'import-export-by-rockstarlab' ); ?></th>
				</tr>
			</thead>
			<tbody></tbody>
		</table>
		<table class="form-table" role="presentation">
			<tr class="rsl-ie-pre-import-backup-row">
				<th scope="row"><?php esc_html_e( 'Backup', 'import-export-by-rockstarlab' ); ?></th>
				<td><?php require __DIR__ . '/partials/pre-import-backup.php'; ?></td>
			</tr>
		</table>
		<div class="rsl-ie-pre-import-backup-stage" hidden></div>
		<p>
			<button type="button" class="button" id="rsl-ie-site-settings-dry-run"><?php esc_html_e( 'Dry run (change nothing)', 'import-export-by-rockstarlab' ); ?></button>
			<button type="button" class="button button-primary" id="rsl-ie-site-settings-apply"><?php esc_html_e( 'Import settings', 'import-export-by-rockstarlab' ); ?></button>
			<span class="spinner"></span>
		</p>
	</div>

	<div class="rsl-ie-site-settings-result" hidden></div>
</div>
