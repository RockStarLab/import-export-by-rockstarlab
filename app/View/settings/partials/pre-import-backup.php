<?php
/**
 * Checkbox "Back up before import" (reusable: import wizard step 5, later Content Updater
 * and the table editor). The script module PreImportBackup.js reads its data attributes.
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;

$rsl_ie_backup = \RockStarLab\ImportExport\Service\Pre_Import_Backup::state();
?>
<div class="rsl-ie-pre-import-backup" data-available="<?php echo $rsl_ie_backup['available'] ? '1' : '0'; ?>" data-provider="<?php echo esc_attr( $rsl_ie_backup['provider'] ); ?>" data-provider-name="<?php echo esc_attr( $rsl_ie_backup['name'] ); ?>" data-provider-url="<?php echo esc_url( $rsl_ie_backup['url'] ); ?>">
	<label>
		<input type="checkbox" class="rsl-ie-pre-import-backup-checkbox" name="backup_before_import" value="1" <?php checked( $rsl_ie_backup['checked'] ); ?> <?php disabled( ! $rsl_ie_backup['available'] ); ?> aria-describedby="rsl-ie-pre-import-backup-help">
		<?php esc_html_e( 'Back up the site before import', 'import-export-by-rockstarlab' ); ?>
	</label>
	<p class="description" id="rsl-ie-pre-import-backup-help">
		<?php if ( $rsl_ie_backup['available'] ) : ?>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: backup plugin name, e.g. UpdraftPlus. */
					__( '%s backs up the database before the first row is imported, plus the uploads folder only when this import can change media (it downloads media and maps an image or file field). Plugins and themes are not included. Old backups are deleted by the UpdraftPlus retention rules.', 'import-export-by-rockstarlab' ),
					$rsl_ie_backup['name']
				)
			);
			?>
		<?php else : ?>
			<?php echo esc_html( $rsl_ie_backup['message'] ); ?>
			<?php if ( 'inactive' === $rsl_ie_backup['reason'] && $rsl_ie_backup['install_url'] ) : ?>
				<a href="<?php echo esc_url( $rsl_ie_backup['install_url'] ); ?>"><?php esc_html_e( 'Install a backup plugin', 'import-export-by-rockstarlab' ); ?></a>
			<?php endif; ?>
		<?php endif; ?>
	</p>
</div>
