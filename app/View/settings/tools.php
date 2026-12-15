<?php
/**
 * Plugin maintenance tools.
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;
?>

<div id="rsl-ie-tools" class="import-export-by-rockstarlab wrap">
	<h1><?php esc_html_e( 'Tools', 'import-export-by-rockstarlab' ); ?></h1>

	<h2 class="nav-tab-wrapper">
		<a href="#rsl-ie-media-hash-panel" class="nav-tab nav-tab-active" data-rsl-ie-tools-tab="media-hash"><?php esc_html_e( 'Media Hash Index', 'import-export-by-rockstarlab' ); ?></a>
		<a href="#rsl-ie-search-replace-panel" class="nav-tab" data-rsl-ie-tools-tab="search-replace"><?php esc_html_e( 'Search & Replace', 'import-export-by-rockstarlab' ); ?></a>
		<a href="#rsl-ie-debug-panel" class="nav-tab" data-rsl-ie-tools-tab="debug"><?php esc_html_e( 'Debug', 'import-export-by-rockstarlab' ); ?></a>
	</h2>

	<div id="rsl-ie-media-hash-panel" class="rsl-ie-tools-panel" data-rsl-ie-tools-panel="media-hash">
		<div id="rsl-ie-media-hash-tool" class="card" style="max-width: 820px;">
			<h2><?php esc_html_e( 'Media Hash Index', 'import-export-by-rockstarlab' ); ?></h2>
			<p>
				<?php esc_html_e( 'Build an MD5 hash index for every file in the WordPress Media Library. Import, Media Sync, and Content Sync use this index to identify identical files even when their names or URLs differ.', 'import-export-by-rockstarlab' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'The scan reads files in small batches and does not modify the files themselves. Existing hashes are refreshed.', 'import-export-by-rockstarlab' ); ?>
			</p>

			<table class="widefat striped" style="margin: 20px 0;">
				<tbody>
					<tr><th><?php esc_html_e( 'Media files', 'import-export-by-rockstarlab' ); ?></th><td id="rsl-ie-hash-total">—</td></tr>
					<tr><th><?php esc_html_e( 'Indexed', 'import-export-by-rockstarlab' ); ?></th><td id="rsl-ie-hash-indexed">—</td></tr>
					<tr><th><?php esc_html_e( 'Without a hash', 'import-export-by-rockstarlab' ); ?></th><td id="rsl-ie-hash-unindexed">—</td></tr>
				</tbody>
			</table>

			<div id="rsl-ie-hash-progress-wrap" hidden>
				<progress id="rsl-ie-hash-progress" max="100" value="0" style="width: 100%;"></progress>
				<p id="rsl-ie-hash-progress-text" aria-live="polite"></p>
			</div>

			<p>
				<button type="button" class="button button-primary" id="rsl-ie-start-hash-index">
					<?php esc_html_e( 'Start scan', 'import-export-by-rockstarlab' ); ?>
				</button>
				<span class="spinner" id="rsl-ie-hash-spinner"></span>
			</p>
			<div id="rsl-ie-hash-result" class="notice inline" hidden><p></p></div>
		</div>
	</div>

	<div id="rsl-ie-search-replace-panel" class="rsl-ie-tools-panel" data-rsl-ie-tools-panel="search-replace" hidden>
		<?php if ( ! \RockStarLab\ImportExport\Service\Search_Replace_Service::user_can_use() ) : ?>
		<div id="rsl-ie-search-replace-network-only" class="card" style="max-width: 980px;">
			<h2><?php esc_html_e( 'Search & Replace', 'import-export-by-rockstarlab' ); ?></h2>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'On a multisite network only a super admin can use Search & Replace: a replacement in the database can change settings that only the network administrator may change (active plugins, site address, theme). Ask the network administrator to run it.', 'import-export-by-rockstarlab' ); ?></p>
			</div>
		</div>
		<?php else : ?>
		<?php $rsl_ie_sr_backup = \RockStarLab\ImportExport\Service\Pre_Import_Backup::state(); ?>
		<div id="rsl-ie-search-replace-tool" class="card" style="max-width: 980px;">
			<h2><?php esc_html_e( 'Search & Replace', 'import-export-by-rockstarlab' ); ?></h2>
			<p>
				<?php esc_html_e( 'Find a text in the database of this site and replace it, for example the old address after moving the site to a new domain or to https. Serialized values (widgets, theme settings, plugin options) and JSON (page builders) stay valid.', 'import-export-by-rockstarlab' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Always start with a dry run: it changes nothing and shows how many rows and matches each table has. Replace becomes available after a dry run with the same settings.', 'import-export-by-rockstarlab' ); ?>
			</p>

			<div id="rsl-ie-sr-unfinished" class="notice notice-warning inline" hidden>
				<p class="rsl-ie-sr-unfinished-text"></p>
				<p>
					<button type="button" class="button button-primary" id="rsl-ie-sr-continue"><?php esc_html_e( 'Continue', 'import-export-by-rockstarlab' ); ?></button>
					<button type="button" class="button" id="rsl-ie-sr-discard"><?php esc_html_e( 'Cancel the replacement', 'import-export-by-rockstarlab' ); ?></button>
				</p>
			</div>

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><label for="rsl-ie-sr-search"><?php esc_html_e( 'Find', 'import-export-by-rockstarlab' ); ?></label></th>
						<td>
							<input type="text" id="rsl-ie-sr-search" class="large-text code" autocomplete="off" spellcheck="false" placeholder="http://old-site.com" aria-describedby="rsl-ie-sr-search-help">
							<p class="description" id="rsl-ie-sr-search-help"><?php esc_html_e( 'At least 3 characters. Plain text, not a regular expression.', 'import-export-by-rockstarlab' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rsl-ie-sr-replace"><?php esc_html_e( 'Replace with', 'import-export-by-rockstarlab' ); ?></label></th>
						<td><input type="text" id="rsl-ie-sr-replace" class="large-text code" autocomplete="off" spellcheck="false" placeholder="https://new-site.com"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Options', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<label><input type="checkbox" id="rsl-ie-sr-case" checked> <?php esc_html_e( 'Match case', 'import-export-by-rockstarlab' ); ?></label><br>
							<label><input type="checkbox" id="rsl-ie-sr-skip-guid" checked> <?php esc_html_e( 'Do not change the guid column of posts', 'import-export-by-rockstarlab' ); ?></label>
							<p class="description"><?php esc_html_e( 'WordPress recommends keeping the guid unchanged: feed readers use it to tell new posts from old ones.', 'import-export-by-rockstarlab' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tables', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<p>
								<button type="button" class="button button-small" id="rsl-ie-sr-select-site"><?php esc_html_e( 'Select all tables of this site', 'import-export-by-rockstarlab' ); ?></button>
								<button type="button" class="button button-small" id="rsl-ie-sr-select-none"><?php esc_html_e( 'Select none', 'import-export-by-rockstarlab' ); ?></button>
								<span class="spinner" id="rsl-ie-sr-tables-spinner"></span>
							</p>
							<div id="rsl-ie-sr-tables" class="rsl-ie-sr-tables" style="max-height: 340px; overflow: auto; border: 1px solid #dcdcde;"></div>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Backup', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<div id="rsl-ie-sr-backup" data-available="<?php echo $rsl_ie_sr_backup['available'] ? '1' : '0'; ?>" data-provider="<?php echo esc_attr( $rsl_ie_sr_backup['provider'] ); ?>" data-provider-name="<?php echo esc_attr( $rsl_ie_sr_backup['name'] ); ?>" data-provider-url="<?php echo esc_url( $rsl_ie_sr_backup['url'] ); ?>">
								<label>
									<input type="checkbox" id="rsl-ie-sr-backup-checkbox" <?php checked( $rsl_ie_sr_backup['available'] ); ?> <?php disabled( ! $rsl_ie_sr_backup['available'] ); ?> aria-describedby="rsl-ie-sr-backup-help">
									<?php esc_html_e( 'Make a backup before replacing', 'import-export-by-rockstarlab' ); ?>
								</label>
								<p class="description" id="rsl-ie-sr-backup-help">
									<?php if ( $rsl_ie_sr_backup['available'] ) : ?>
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: backup plugin name, e.g. UpdraftPlus. */
												__( '%s backs up the database before the first row is changed. If the backup fails, nothing is replaced. To undo the replacement, restore this backup.', 'import-export-by-rockstarlab' ),
												$rsl_ie_sr_backup['name']
											)
										);
										?>
									<?php else : ?>
										<?php esc_html_e( 'Backups need the UpdraftPlus plugin (free). Without a backup a replacement cannot be undone.', 'import-export-by-rockstarlab' ); ?>
										<?php if ( 'inactive' === $rsl_ie_sr_backup['reason'] && $rsl_ie_sr_backup['install_url'] ) : ?>
											<a href="<?php echo esc_url( $rsl_ie_sr_backup['install_url'] ); ?>"><?php esc_html_e( 'Install a backup plugin', 'import-export-by-rockstarlab' ); ?></a>
										<?php elseif ( $rsl_ie_sr_backup['message'] ) : ?>
											<?php echo esc_html( $rsl_ie_sr_backup['message'] ); ?>
										<?php endif; ?>
									<?php endif; ?>
								</p>
							</div>
						</td>
					</tr>
				</tbody>
			</table>

			<p>
				<button type="button" class="button button-secondary" id="rsl-ie-sr-dry-run"><?php esc_html_e( 'Dry run', 'import-export-by-rockstarlab' ); ?></button>
				<button type="button" class="button button-primary" id="rsl-ie-sr-replace-button" disabled><?php esc_html_e( 'Replace', 'import-export-by-rockstarlab' ); ?></button>
				<button type="button" class="button-link" id="rsl-ie-sr-cancel" hidden><?php esc_html_e( 'Cancel', 'import-export-by-rockstarlab' ); ?></button>
				<span class="spinner" id="rsl-ie-sr-spinner"></span>
			</p>

			<div id="rsl-ie-sr-progress-wrap" hidden>
				<progress id="rsl-ie-sr-progress" max="100" value="0" style="width: 100%;"></progress>
				<p id="rsl-ie-sr-progress-text" aria-live="polite"></p>
			</div>
			<div id="rsl-ie-sr-message" class="notice inline" hidden><p></p></div>
			<div id="rsl-ie-sr-result" hidden></div>
		</div>
		<?php endif; ?>
	</div>

	<div id="rsl-ie-debug-panel" class="rsl-ie-tools-panel" data-rsl-ie-tools-panel="debug" hidden>
		<div id="rsl-ie-debug-tool" class="card" style="max-width: 980px;">
			<h2><?php esc_html_e( 'Debug Site Info', 'import-export-by-rockstarlab' ); ?></h2>
			<p>
				<?php esc_html_e( 'Generate a safe support snapshot with WordPress, plugin, theme, server, database, upload, cron, and filesystem details. Sensitive values such as API keys and passwords are not included.', 'import-export-by-rockstarlab' ); ?>
			</p>

			<p>
				<button type="button" class="button button-primary" id="rsl-ie-load-debug-info">
					<?php esc_html_e( 'Load site info', 'import-export-by-rockstarlab' ); ?>
				</button>
				<span class="spinner" id="rsl-ie-debug-spinner"></span>
				<button type="button" class="button button-secondary" id="rsl-ie-copy-debug-info" style="display:none;">
					<span class="dashicons dashicons-clipboard"></span>
					<?php esc_html_e( 'Copy site info', 'import-export-by-rockstarlab' ); ?>
				</button>
			</p>

			<textarea id="rsl-ie-debug-site-info" class="large-text code" rows="24" readonly hidden></textarea>
			<div id="rsl-ie-debug-result" class="notice inline" hidden><p></p></div>
		</div>
	</div>
</div>
