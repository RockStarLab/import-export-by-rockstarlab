<?php
/**
 * General Plugin Settings Page
 *
 * @package RockStarLab\ImportExport\View
 */

use RockStarLab\ImportExport\Helper\Admin_Menu_Settings;
use RockStarLab\ImportExport\Helper\Pro_Addon;

defined( 'ABSPATH' ) || exit;

$rsl_ie_admin_menu_settings = Admin_Menu_Settings::get_settings();
$rsl_ie_admin_menu_items    = Admin_Menu_Settings::get_menu_items();
$rsl_ie_notice_nonce        = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified before reading the notice flag.
$rsl_ie_notice_verified     = wp_verify_nonce( $rsl_ie_notice_nonce, 'rsl_ie_plugin_settings_notice' );
?>

<div id="rsl-ie-plugin-settings" class="wrap">
	<h1>
		<span class="dashicons dashicons-admin-settings"></span>
		<?php esc_html_e( 'Plugin Options', 'import-export-by-rockstarlab' ); ?>
	</h1>
	<?php
	$rsl_ie_options_active_tab = 'settings';
	require RSL_IE_PATH . 'app/View/settings/partials/plugin-options-tabs.php';
	?>

	<?php if ( $rsl_ie_notice_verified && isset( $_GET['settings-updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified above. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'import-export-by-rockstarlab' ); ?></p></div>
	<?php endif; ?>

	<div class="rsl-ie-settings-container">
		<div class="rsl-ie-settings-section">
			<div class="rsl-ie-settings-section-header">
				<h2><?php esc_html_e( 'Admin menu', 'import-export-by-rockstarlab' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Customize the plugin title and choose which submenu links are visible. Hidden pages remain available by direct URL.', 'import-export-by-rockstarlab' ); ?></p>
			</div>

			<div class="rsl-ie-settings-section-body">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="rsl_ie_save_admin_menu_settings">
					<?php wp_nonce_field( 'rsl_ie_save_admin_menu_settings' ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="rsl-ie-menu-title"><?php esc_html_e( 'Plugin menu title', 'import-export-by-rockstarlab' ); ?></label></th>
							<td>
								<input id="rsl-ie-menu-title" name="menu_title" type="text" class="regular-text" maxlength="100" value="<?php echo esc_attr( $rsl_ie_admin_menu_settings['menu_title'] ); ?>">
								<p class="description"><?php esc_html_e( 'Replaces “Content Sync, Import, Export” in the WordPress admin menu.', 'import-export-by-rockstarlab' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Visible submenu items', 'import-export-by-rockstarlab' ); ?></th>
							<td>
								<fieldset>
										<legend class="screen-reader-text"><span><?php esc_html_e( 'Visible submenu items', 'import-export-by-rockstarlab' ); ?></span></legend>
										<?php foreach ( $rsl_ie_admin_menu_items as $rsl_ie_item_key => $rsl_ie_item_label ) : ?>
											<?php if ( in_array( $rsl_ie_item_key, [ 'functions', 'content_updater' ], true ) && ! Pro_Addon::is_pro_active() ) : ?>
												<?php continue; ?>
											<?php endif; ?>
										<label class="rsl-ie-menu-visibility-option">
											<input type="checkbox" name="visible_items[]" value="<?php echo esc_attr( $rsl_ie_item_key ); ?>" <?php checked( ! empty( $rsl_ie_admin_menu_settings['visible_items'][ $rsl_ie_item_key ] ) ); ?>>
											<?php echo esc_html( $rsl_ie_item_label ); ?>
										</label><br>
									<?php endforeach; ?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'Plugin Options always remains visible so these settings cannot lock you out.', 'import-export-by-rockstarlab' ); ?></p>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Save Settings', 'import-export-by-rockstarlab' ) ); ?>
				</form>
			</div>
		</div>

		<div class="rsl-ie-settings-section">
			<div class="rsl-ie-settings-section-header">
				<h2><?php esc_html_e( 'Hierarchical content lists', 'import-export-by-rockstarlab' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Add a quick filter to Pages and hierarchical custom post types.', 'import-export-by-rockstarlab' ); ?></p>
			</div>

			<div class="rsl-ie-settings-section-body">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="rsl_ie_save_content_list_settings">
					<?php wp_nonce_field( 'rsl_ie_save_content_list_settings' ); ?>

					<label for="rsl-ie-show-tree-action">
						<input id="rsl-ie-show-tree-action" name="show_tree_action" type="checkbox" value="1" <?php checked( ! empty( $rsl_ie_admin_menu_settings['show_tree_action'] ) ); ?>>
						<strong><?php esc_html_e( 'Show the “Show tree” row action', 'import-export-by-rockstarlab' ); ?></strong>
					</label>
					<p class="description">
						<?php esc_html_e( 'When enabled, hovering a Page or hierarchical custom post type row shows “Show tree” next to Edit. Clicking it filters the table to that item and all descendants at every depth.', 'import-export-by-rockstarlab' ); ?>
					</p>

					<?php submit_button( __( 'Save Settings', 'import-export-by-rockstarlab' ) ); ?>
				</form>
			</div>
		</div>

		<?php
		$rsl_ie_transfer_i18n = [
			'chooseFile'   => __( 'Choose a settings file first.', 'import-export-by-rockstarlab' ),
			'tooLarge'     => sprintf( /* translators: %s: size such as 5 MB. */ __( 'The file is too large. A settings file is at most %s.', 'import-export-by-rockstarlab' ), size_format( \RockStarLab\ImportExport\Service\Settings_Transfer_Service::MAX_BYTES ) ),
			'failed'       => __( 'The request failed. Reload the page and try again.', 'import-export-by-rockstarlab' ),
			/* translators: 1: site address, 2: date and time. */
			'from'         => __( 'File from %1$s, made %2$s.', 'import-export-by-rockstarlab' ),
			'section'      => __( 'Section', 'import-export-by-rockstarlab' ),
			'item'         => __( 'Item', 'import-export-by-rockstarlab' ),
			'action'       => __( 'Action', 'import-export-by-rockstarlab' ),
			'details'      => __( 'Details', 'import-export-by-rockstarlab' ),
			'password'     => __( 'Server password (optional, not stored in the file)', 'import-export-by-rockstarlab' ),
			'apply'        => __( 'Load these settings', 'import-export-by-rockstarlab' ),
			'cancel'       => __( 'Cancel', 'import-export-by-rockstarlab' ),
			'nothing'      => __( 'The file has nothing to load.', 'import-export-by-rockstarlab' ),
			'previewTitle' => __( 'Check what will change, then load the settings.', 'import-export-by-rockstarlab' ),
			'resultTitle'  => __( 'Settings loaded. Schedules and triggers are paused until you turn them on.', 'import-export-by-rockstarlab' ),
			'token'        => __( 'Webhook token (shown only now):', 'import-export-by-rockstarlab' ),
			'confirm'      => __( 'Load the settings from this file into this site?', 'import-export-by-rockstarlab' ),
		];
		?>
		<div class="rsl-ie-settings-section" id="rsl-ie-settings-transfer" data-i18n="<?php echo esc_attr( wp_json_encode( $rsl_ie_transfer_i18n ) ); ?>" data-max-bytes="<?php echo esc_attr( (string) \RockStarLab\ImportExport\Service\Settings_Transfer_Service::MAX_BYTES ); ?>">
			<div class="rsl-ie-settings-section-header">
				<h2><?php esc_html_e( 'Transfer settings', 'import-export-by-rockstarlab' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Move mapping templates, schedules, triggers, notifications, FTP/SFTP servers and general settings to another site with one file, for example from staging to the live site.', 'import-export-by-rockstarlab' ); ?></p>
			</div>

			<div class="rsl-ie-settings-section-body">
				<div class="rsl-ie-transfer-columns">
					<form class="rsl-ie-transfer-column" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="rsl_ie_settings_transfer_download">
						<?php wp_nonce_field( 'rsl_ie_settings_transfer_download' ); ?>
						<h3><?php esc_html_e( 'Download settings file', 'import-export-by-rockstarlab' ); ?></h3>
						<p class="description"><?php esc_html_e( 'Saved passwords, tokens and keys are not included: server passwords, the AI key, Content Sync connections and webhook tokens stay on this site, and web addresses with a login, parameters after "?" or a key-like part are left out. A key hidden in an ordinary-looking address or text cannot always be recognized, so look through the file before you share it. Schedules and triggers arrive paused. Schedules of uploaded files are not transferred: their file stays on this site.', 'import-export-by-rockstarlab' ); ?></p>
						<p class="rsl-ie-transfer-actions">
							<button type="submit" class="button button-primary" id="rsl-ie-transfer-download"><span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e( 'Download settings file', 'import-export-by-rockstarlab' ); ?></button>
						</p>
					</form>

					<div class="rsl-ie-transfer-column">
						<h3><?php esc_html_e( 'Upload settings file', 'import-export-by-rockstarlab' ); ?></h3>
						<?php
						$rsl_ie_picker_id     = 'rsl-ie-transfer-file';
						$rsl_ie_picker_accept = '.json,application/json';
						$rsl_ie_picker_label  = __( 'Upload settings file', 'import-export-by-rockstarlab' );
						require RSL_IE_PATH . 'app/View/settings/partials/file-picker.php';
						?>
						<div class="rsl-ie-transfer-replace">
							<label for="rsl-ie-transfer-replace">
								<input type="checkbox" id="rsl-ie-transfer-replace" value="1">
								<?php esc_html_e( 'Replace existing items with the same name', 'import-export-by-rockstarlab' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off: items whose name already exists on this site are skipped. Loading the same file twice adds nothing new.', 'import-export-by-rockstarlab' ); ?></p>
						</div>
						<p class="rsl-ie-transfer-actions">
							<button type="button" class="button button-primary" id="rsl-ie-transfer-upload"><span class="dashicons dashicons-upload" aria-hidden="true"></span><?php esc_html_e( 'Upload settings file', 'import-export-by-rockstarlab' ); ?></button>
							<span class="spinner" id="rsl-ie-transfer-spinner"></span>
						</p>
					</div>
				</div>
				<div id="rsl-ie-transfer-message" role="status" aria-live="polite"></div>
				<div id="rsl-ie-transfer-preview"></div>
			</div>
		</div>
	</div>
</div>
