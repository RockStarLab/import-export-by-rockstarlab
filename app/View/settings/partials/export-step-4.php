<?php
/**
 * Export Step 4: Export Format
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;
?>

<!-- Step 4: Export Format -->
<div class="rsl-ie-step rsl-ie-step-4" data-step="4">
	<div class="rsl-ie-step-header">
		<h2><?php esc_html_e( 'Step 4: Export Format', 'import-export-by-rockstarlab' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Choose the format for your export file', 'import-export-by-rockstarlab' ); ?></p>
	</div>

	<div class="rsl-ie-step-content">
		<?php
		/**
		 * Controls above the format choice (PRO: product feed templates). Inputs marked
		 * data-rsl-ie-export-option are sent as export options when they are visible.
		 */
		do_action( 'rsl_ie_export_step_4_options' );
		?>
		<div class="rsl-ie-format-selection">
			<label class="rsl-ie-format-option">
				<input type="radio" name="format" value="csv" checked>
				<div class="rsl-ie-format-card">
					<span class="dashicons dashicons-media-spreadsheet"></span>
					<h3>CSV</h3>
					<p><?php esc_html_e( 'Comma-separated values, best for spreadsheets', 'import-export-by-rockstarlab' ); ?></p>
				</div>
			</label>

			<label class="rsl-ie-format-option">
				<input type="radio" name="format" value="json">
				<div class="rsl-ie-format-card">
					<span class="dashicons dashicons-media-code"></span>
					<h3>JSON</h3>
					<p><?php esc_html_e( 'JavaScript Object Notation, best for APIs', 'import-export-by-rockstarlab' ); ?></p>
				</div>
			</label>

			<label class="rsl-ie-format-option">
				<input type="radio" name="format" value="xlsx">
				<div class="rsl-ie-format-card">
					<span class="dashicons dashicons-media-spreadsheet"></span>
					<h3>XLSX</h3>
					<p><?php esc_html_e( 'Excel workbook format for spreadsheet applications', 'import-export-by-rockstarlab' ); ?></p>
				</div>
			</label>

			<label class="rsl-ie-format-option">
				<input type="radio" name="format" value="ods">
				<div class="rsl-ie-format-card">
					<span class="dashicons dashicons-media-spreadsheet"></span>
					<h3>ODS</h3>
					<p><?php esc_html_e( 'OpenDocument spreadsheet format for LibreOffice and OpenOffice', 'import-export-by-rockstarlab' ); ?></p>
				</div>
			</label>

			<label class="rsl-ie-format-option">
				<input type="radio" name="format" value="xml">
				<div class="rsl-ie-format-card">
					<span class="dashicons dashicons-media-code"></span>
					<h3>XML</h3>
					<p><?php esc_html_e( 'Structured XML format for portable data exchange', 'import-export-by-rockstarlab' ); ?></p>
				</div>
			</label>

			<label class="rsl-ie-format-option">
				<input type="radio" name="format" value="markdown">
				<div class="rsl-ie-format-card">
					<span class="dashicons dashicons-editor-code"></span>
					<h3>Markdown</h3>
					<p><?php esc_html_e( 'One .md file per post in a ZIP, for Hugo or Jekyll', 'import-export-by-rockstarlab' ); ?></p>
				</div>
			</label>
		</div>

		<div class="rsl-ie-format-options">
			<div class="rsl-ie-csv-options">
				<h3><?php esc_html_e( 'CSV Options', 'import-export-by-rockstarlab' ); ?></h3>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Delimiter', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<select name="csv_delimiter" class="regular-text">
								<option value=",">,<?php esc_html_e( ' (Comma)', 'import-export-by-rockstarlab' ); ?></option>
								<option value=";">; <?php esc_html_e( ' (Semicolon)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="tab">\t <?php esc_html_e( ' (Tab)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="|">| <?php esc_html_e( ' (Pipe)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="custom"><?php echo esc_html_x( 'Custom', 'CSV delimiter option', 'import-export-by-rockstarlab' ); ?></option>
							</select>
						</td>
					</tr>
					<tr class="rsl-ie-custom-delimiter-row" style="display:none;">
						<th><?php esc_html_e( 'Custom Delimiter', 'import-export-by-rockstarlab' ); ?></th>
						<td>
						<input type="text" name="csv_custom_delimiter" class="regular-text" maxlength="10" placeholder="<?php esc_attr_e( 'Enter a delimiter (any string)', 'import-export-by-rockstarlab' ); ?>">
						<p class="description"><?php esc_html_e( 'Up to 10 characters, for example ;; or |~|', 'import-export-by-rockstarlab' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Include Header Row', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="csv_include_header" checked>
								<?php esc_html_e( 'First row contains column names', 'import-export-by-rockstarlab' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'UTF-8 BOM', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="csv_use_bom">
								<?php esc_html_e( 'Add a byte order mark so Excel shows accented letters and emojis correctly', 'import-export-by-rockstarlab' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>

			<div class="rsl-ie-json-options" style="display:none;">
				<h3><?php esc_html_e( 'JSON Options', 'import-export-by-rockstarlab' ); ?></h3>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Pretty Print', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="json_pretty_print" checked>
								<?php esc_html_e( 'Format with indentation for readability', 'import-export-by-rockstarlab' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>

			<div class="rsl-ie-markdown-options" style="display:none;">
				<h3><?php esc_html_e( 'Markdown Options', 'import-export-by-rockstarlab' ); ?></h3>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Site generator', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<select name="markdown_flavor">
								<option value="hugo"><?php esc_html_e( 'Hugo: content/posts/slug.md', 'import-export-by-rockstarlab' ); ?></option>
								<option value="jekyll"><?php esc_html_e( 'Jekyll: _posts/date-slug.md', 'import-export-by-rockstarlab' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'The content becomes Markdown; title, date, slug, excerpt, categories, tags and the other chosen fields go into the front matter.', 'import-export-by-rockstarlab' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="rsl-ie-xml-options" style="display:none;">
				<h3><?php esc_html_e( 'XML Options', 'import-export-by-rockstarlab' ); ?></h3>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Pretty Print', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="xml_pretty_print" checked>
								<?php esc_html_e( 'Format with indentation for readability', 'import-export-by-rockstarlab' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>

			<div class="rsl-ie-xlsx-options rsl-ie-ods-options" style="display:none;">
				<h3><?php esc_html_e( 'Spreadsheet Options', 'import-export-by-rockstarlab' ); ?></h3>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Include Header Row', 'import-export-by-rockstarlab' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="spreadsheet_include_header" checked>
								<?php esc_html_e( 'First row contains column names', 'import-export-by-rockstarlab' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>

				<div class="rsl-ie-common-options">
					<h3><?php esc_html_e( 'Processing Options', 'import-export-by-rockstarlab' ); ?></h3>
					<table class="form-table">
						<tr>
							<th>
								<label for="rsl-ie-custom-export-file-name">
									<?php esc_html_e( 'Custom export file name', 'import-export-by-rockstarlab' ); ?>
									<span class="required">*</span>
								</label>
							</th>
							<td>
								<input type="text" name="custom_export_file_name" id="rsl-ie-custom-export-file-name" value="" required class="regular-text">
								<p class="description"><?php esc_html_e( 'Enter the file name without extension. The extension is added automatically from the selected file format. Use {job_id} to keep the current automatic export ID in the filename.', 'import-export-by-rockstarlab' ); ?></p>
							</td>
						</tr>
						<tr class="rsl-ie-variation-rows-option">
							<th><?php esc_html_e( 'Variations', 'import-export-by-rockstarlab' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="variation_rows" value="1">
									<?php esc_html_e( 'One row per variation', 'import-export-by-rockstarlab' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Variable products are replaced by their enabled variations, each with its own SKU, price, stock, image and link. Use this for Google Merchant Center and other product feeds.', 'import-export-by-rockstarlab' ); ?></p>
							</td>
						</tr>
						<tr class="rsl-ie-line-item-rows-option">
							<th><?php esc_html_e( 'Order items', 'import-export-by-rockstarlab' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="line_item_rows" value="1">
									<?php esc_html_e( 'One row per order item', 'import-export-by-rockstarlab' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Each product in an order gets its own row with the Item columns (name, SKU, quantity, totals), and the order columns repeat on every row. Without this option, the Item columns list all items of the order in one cell.', 'import-export-by-rockstarlab' ); ?></p>
							</td>
						</tr>
						<?php $rsl_ie_remote_servers = \RockStarLab\ImportExport\Service\Remote_File_Service::servers(); ?>
						<tr class="rsl-ie-remote-destination-option">
							<th><label for="rsl-ie-remote-destination-server"><?php esc_html_e( 'Upload to a server', 'import-export-by-rockstarlab' ); ?></label></th>
							<td>
								<?php if ( $rsl_ie_remote_servers ) : ?>
									<select id="rsl-ie-remote-destination-server" name="remote_destination_server">
										<option value=""><?php esc_html_e( 'No, only keep the file here', 'import-export-by-rockstarlab' ); ?></option>
										<?php foreach ( $rsl_ie_remote_servers as $rsl_ie_remote ) : ?>
											<option value="<?php echo esc_attr( $rsl_ie_remote['id'] ); ?>"><?php echo esc_html( $rsl_ie_remote['label'] ); ?></option>
										<?php endforeach; ?>
									</select>
									<input type="text" name="remote_destination_folder" id="rsl-ie-remote-destination-folder" class="regular-text code" value="/" placeholder="/exports/" aria-label="<?php esc_attr_e( 'Folder on the server', 'import-export-by-rockstarlab' ); ?>">
									<p class="description"><?php esc_html_e( 'The finished file is uploaded to this folder on the FTP or SFTP server, with the file name above. A file with the same name is replaced. Scheduled exports upload a new file on every run.', 'import-export-by-rockstarlab' ); ?></p>
								<?php else : ?>
									<p class="description">
										<?php esc_html_e( 'Upload finished exports to an FTP or SFTP server: save the server once.', 'import-export-by-rockstarlab' ); ?>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=rsl-ie-servers&add=1' ) ); ?>"><?php esc_html_e( 'Add a server', 'import-export-by-rockstarlab' ); ?></a>
									</p>
								<?php endif; ?>
							</td>
						</tr>
						<tr class="rsl-ie-public-feed-option">
							<th><label for="rsl-ie-public-feed"><?php esc_html_e( 'Public feed', 'import-export-by-rockstarlab' ); ?></label></th>
							<td>
								<input type="text" name="public_feed" id="rsl-ie-public-feed" class="regular-text code" value="" placeholder="google-shopping" pattern="[A-Za-z0-9 _\-]{0,60}">
								<p class="description"><?php esc_html_e( 'Also publish the file at a fixed address, wp-content/uploads/rsl-ie-feeds/<name>.<extension>, replaced by every run of this export or its schedule. Give this address to Google Merchant Center, Meta, Pinterest or a price comparison site. Anyone with the address can open the file, so export only what may be public. Leave empty to keep the file private.', 'import-export-by-rockstarlab' ); ?></p>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Batch size', 'import-export-by-rockstarlab' ); ?></th>
							<td>
							<input type="number" name="items_per_iteration" value="50" min="1" max="500" class="small-text">
							<p class="description"><?php esc_html_e( 'Number of items written per request (1–500). Larger batches finish big exports much faster; lower it only if the export stops with a time or memory error.', 'import-export-by-rockstarlab' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
		</div>

		<div class="rsl-ie-step-actions">
			<button type="button" class="button button-secondary rsl-ie-prev-step">
				<span class="dashicons dashicons-arrow-left-alt2"></span>
				<?php esc_html_e( 'Previous', 'import-export-by-rockstarlab' ); ?>
			</button>
			<button type="button" class="button button-primary button-large rsl-ie-start-export">
				<span class="dashicons dashicons-upload"></span>
				<?php esc_html_e( 'Start Export', 'import-export-by-rockstarlab' ); ?>
			</button>
		</div>
	</div>
</div>
