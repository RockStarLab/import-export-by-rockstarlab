<?php
/**
 * Import Step 5: Import Options
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;

$rsl_ie_current_site_url = \RockStarLab\ImportExport\Helper\Site_URL::current_request_site_url();
?>

<!-- Step 5: Import Options -->
<div class="rsl-ie-step rsl-ie-step-5" data-step="5">
	<div class="rsl-ie-step-header">
		<h2><?php esc_html_e( 'Step 5: Import Options', 'import-export-by-rockstarlab' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Configure how your data should be imported', 'import-export-by-rockstarlab' ); ?></p>
	</div>

	<div class="rsl-ie-step-content">
		<table class="form-table">
			<!-- Unique Field Selector -->
			<tr>
				<th scope="row">
					<label for="rsl-ie-unique-field"><?php esc_html_e( 'Check for Existing Items by Field', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<select id="rsl-ie-unique-field" name="unique_field" class="regular-text">
						<option value=""><?php esc_html_e( '-- Select Field --', 'import-export-by-rockstarlab' ); ?></option>
					</select>
					<p class="description">
						<?php esc_html_e( 'Select which field to use for checking if an item already exists (e.g., post_title, sku, user_email)', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Action if Match Found -->
			<tr>
				<th scope="row">
					<label><?php esc_html_e( 'If Match Found', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<fieldset>
						<label>
							<input type="radio" name="if_exists" value="update" checked>
							<strong><?php esc_html_e( 'Update', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Update existing item with new data', 'import-export-by-rockstarlab' ); ?>
						</label><br>
						<label>
							<input type="radio" name="if_exists" value="skip">
							<strong><?php esc_html_e( 'Skip', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Skip import for this item', 'import-export-by-rockstarlab' ); ?>
						</label><br>
						<label>
							<input type="radio" name="if_exists" value="create">
							<strong><?php esc_html_e( 'Create', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Always create new item', 'import-export-by-rockstarlab' ); ?>
						</label>
					</fieldset>
					<p class="description">
						<?php esc_html_e( 'What to do when an item with matching field value is found', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Action if No Match Found -->
			<tr>
				<th scope="row">
					<label><?php esc_html_e( 'If No Match Found', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<fieldset>
						<label>
							<input type="radio" name="if_not_exists" value="create" checked>
							<strong><?php esc_html_e( 'Create', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Create new item', 'import-export-by-rockstarlab' ); ?>
						</label><br>
						<label>
							<input type="radio" name="if_not_exists" value="skip">
							<strong><?php esc_html_e( 'Skip', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Skip import for this item', 'import-export-by-rockstarlab' ); ?>
						</label>
					</fieldset>
					<p class="description">
						<?php esc_html_e( 'What to do when no matching item is found', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Taxonomy for term imports -->
			<tr class="rsl-ie-taxonomy-option" style="display: none;">
				<th scope="row">
					<label for="rsl-ie-default-taxonomy"><?php esc_html_e( 'Taxonomy', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<select id="rsl-ie-default-taxonomy" name="default_taxonomy">
						<?php
						$rsl_ie_taxonomies = get_taxonomies( [ 'show_ui' => true ], 'objects' );
						$rsl_ie_default    = isset( $rsl_ie_taxonomies['product_cat'] ) ? 'product_cat' : 'category';
						foreach ( $rsl_ie_taxonomies as $rsl_ie_tax ) {
							printf( '<option value="%1$s"%3$s>%2$s (%1$s)</option>', esc_attr( $rsl_ie_tax->name ), esc_html( $rsl_ie_tax->labels->name ), selected( $rsl_ie_tax->name, $rsl_ie_default, false ) );
						}
						?>
					</select>
					<p class="description">
						<?php esc_html_e( 'Rows without a taxonomy column (or with an empty one) are imported into this taxonomy.', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Stock for order imports (PRO) -->
			<tr class="rsl-ie-order-stock-option" style="display: none;">
				<th scope="row"><?php esc_html_e( 'Product Stock', 'import-export-by-rockstarlab' ); ?></th>
				<td>
					<label>
						<input type="checkbox" id="rsl-ie-order-stock-management" name="stock_management" value="1">
						<?php esc_html_e( 'Reduce the stock of ordered products', 'import-export-by-rockstarlab' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Use this when the orders were placed in another store that sells the same stock. A new order lowers the stock. When the same order is imported again with Update, a cancelled or refunded order puts its stock back and a changed quantity is corrected, so stock is never taken twice. Products are found by SKU.', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Date Order -->
			<tr>
				<th scope="row">
					<label for="rsl-ie-date-order"><?php esc_html_e( 'Dates in the File', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<select id="rsl-ie-date-order" name="date_order">
						<option value="auto"><?php esc_html_e( 'Detect automatically', 'import-export-by-rockstarlab' ); ?></option>
						<option value="dmy"><?php esc_html_e( 'Day first (DD/MM/YYYY)', 'import-export-by-rockstarlab' ); ?></option>
						<option value="mdy"><?php esc_html_e( 'Month first (MM/DD/YYYY)', 'import-export-by-rockstarlab' ); ?></option>
					</select>
					<p class="description">
						<?php esc_html_e( 'How to read numeric dates such as 03/04/2024 in date columns. Detect automatically looks at the whole file: if some dates can only be day first, such as 15/03/2024, every date is read day first, and the same for month first. When all dates fit both ways, 03/04/2024 becomes 4 March, so choose Day first for European files.', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Row Filter -->
			<tr>
				<th scope="row">
					<label for="rsl-ie-enable-row-filter"><?php esc_html_e( 'Filter Rows', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<label>
						<input type="checkbox" id="rsl-ie-enable-row-filter" name="row_filter_enabled" value="1">
						<?php esc_html_e( 'Import only the rows where columns meet these conditions', 'import-export-by-rockstarlab' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Other rows in the file are not imported. Text comparisons ignore letter case; greater/less than compare numbers and YYYY-MM-DD dates.', 'import-export-by-rockstarlab' ); ?>
					</p>
					<div id="rsl-ie-row-filter-repeater" class="rsl-ie-row-filter-repeater" style="display: none;">
						<p>
							<label>
								<?php esc_html_e( 'Rows must match', 'import-export-by-rockstarlab' ); ?>
								<select name="row_filters_match" class="rsl-ie-row-filter-match">
									<option value="all"><?php esc_html_e( 'all conditions', 'import-export-by-rockstarlab' ); ?></option>
									<option value="any"><?php esc_html_e( 'any condition', 'import-export-by-rockstarlab' ); ?></option>
								</select>
							</label>
						</p>
						<div class="rsl-ie-row-filter-rows">
							<div class="rsl-ie-row-filter-row">
								<select class="rsl-ie-row-filter-field" aria-label="<?php esc_attr_e( 'Column', 'import-export-by-rockstarlab' ); ?>"></select>
								<select class="rsl-ie-row-filter-operator" aria-label="<?php esc_attr_e( 'Condition', 'import-export-by-rockstarlab' ); ?>">
									<option value="equals"><?php esc_html_e( 'equals', 'import-export-by-rockstarlab' ); ?></option>
									<option value="not_equals"><?php esc_html_e( 'does not equal', 'import-export-by-rockstarlab' ); ?></option>
									<option value="contains"><?php esc_html_e( 'contains', 'import-export-by-rockstarlab' ); ?></option>
									<option value="not_contains"><?php esc_html_e( 'does not contain', 'import-export-by-rockstarlab' ); ?></option>
									<option value="starts_with"><?php esc_html_e( 'starts with', 'import-export-by-rockstarlab' ); ?></option>
									<option value="in"><?php esc_html_e( 'is one of (comma-separated)', 'import-export-by-rockstarlab' ); ?></option>
									<option value="not_in"><?php esc_html_e( 'is none of (comma-separated)', 'import-export-by-rockstarlab' ); ?></option>
									<option value="greater_than"><?php esc_html_e( 'greater than / after', 'import-export-by-rockstarlab' ); ?></option>
									<option value="less_than"><?php esc_html_e( 'less than / before', 'import-export-by-rockstarlab' ); ?></option>
									<option value="is_empty"><?php esc_html_e( 'is empty', 'import-export-by-rockstarlab' ); ?></option>
									<option value="is_not_empty"><?php esc_html_e( 'is not empty', 'import-export-by-rockstarlab' ); ?></option>
								</select>
								<input type="text" class="regular-text rsl-ie-row-filter-value" placeholder="<?php esc_attr_e( 'Value', 'import-export-by-rockstarlab' ); ?>">
								<button type="button" class="button button-secondary rsl-ie-remove-row-filter" aria-label="<?php esc_attr_e( 'Remove condition', 'import-export-by-rockstarlab' ); ?>">
									<span class="dashicons dashicons-no-alt"></span>
								</button>
							</div>
						</div>
						<button type="button" class="button button-secondary rsl-ie-add-row-filter">
							<span class="dashicons dashicons-plus-alt2"></span>
							<?php esc_html_e( 'Add Condition', 'import-export-by-rockstarlab' ); ?>
						</button>
					</div>
				</td>
			</tr>

			<!-- Batch Size -->
			<tr>
				<th scope="row">
					<label><?php esc_html_e( 'Batch Size', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<input type="number" name="batch_size" value="50" min="1" max="500" class="small-text" data-default-value="50" data-media-value="5">
					<p class="description"><?php esc_html_e( 'Number of items to process per request. A batch stops early after about 20 seconds and continues in the next request, so larger values are safe.', 'import-export-by-rockstarlab' ); ?></p>
				</td>
			</tr>

			<!-- Auto Import Media (for posts, pages, products) -->
			<tr class="rsl-ie-media-import-option" style="display: none;">
				<th scope="row">
					<label for="rsl-ie-auto-import-media"><?php esc_html_e( 'Automatically Import Media Files', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<label>
						<input type="checkbox" id="rsl-ie-auto-import-media" name="auto_import_media" value="1" checked>
						<?php esc_html_e( 'Automatically download and import all media files from content to the media library', 'import-export-by-rockstarlab' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'When enabled, all images and media files found in content will be downloaded to your media library', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Featured image from the content (posts, pages) -->
			<tr class="rsl-ie-media-import-option" style="display: none;">
				<th scope="row">
					<label for="rsl-ie-featured-from-content"><?php esc_html_e( 'Featured Image From Content', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<label>
						<input type="checkbox" id="rsl-ie-featured-from-content" name="featured_from_content" value="1">
						<?php esc_html_e( 'Use the first image in the content as the featured image when the post has none', 'import-export-by-rockstarlab' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Works for new and updated posts. The image must be in the Media Library: turn on Automatically Import Media Files for images from other sites.', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Move matched items to the post type of this import -->
			<tr class="rsl-ie-change-post-type-option" style="display: none;">
				<th scope="row">
					<label for="rsl-ie-change-post-type"><?php esc_html_e( 'Change Post Type', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<label>
						<input type="checkbox" id="rsl-ie-change-post-type" name="change_post_type" value="1">
						<?php esc_html_e( 'Move items matched by ID to the post type of this import', 'import-export-by-rockstarlab' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Check for existing items by ID and choose Update. A post, page or item of another custom post type with that ID keeps its ID, content, comments, featured image and custom fields and becomes an item of this post type.', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Status of new items when the file has no status -->
			<tr class="rsl-ie-post-status-option" style="display: none;">
				<th scope="row">
					<label for="rsl-ie-post-status"><?php esc_html_e( 'Status of New Items', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<select id="rsl-ie-post-status" name="post_status">
						<option value="draft" selected><?php esc_html_e( 'Draft', 'import-export-by-rockstarlab' ); ?></option>
						<option value="publish"><?php esc_html_e( 'Published', 'import-export-by-rockstarlab' ); ?></option>
						<option value="pending"><?php esc_html_e( 'Pending Review', 'import-export-by-rockstarlab' ); ?></option>
						<option value="private"><?php esc_html_e( 'Private', 'import-export-by-rockstarlab' ); ?></option>
					</select>
					<p class="description">
						<?php esc_html_e( 'Used for new items when the file has no Status column. A Status column in the file takes precedence.', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Media Duplicate Handling -->
			<tr class="rsl-ie-media-duplicate-option" style="display: none;">
				<th scope="row">
					<label><?php esc_html_e( 'If Media File Already Exists', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<fieldset>
						<label>
							<input type="radio" name="media_duplicate_mode" value="skip" checked>
							<strong><?php esc_html_e( 'Skip', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Use existing media file (checked by filename, size, and hash)', 'import-export-by-rockstarlab' ); ?>
						</label><br>
						<label>
							<input type="radio" name="media_duplicate_mode" value="create">
							<strong><?php esc_html_e( 'Create New', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Always import as new media file', 'import-export-by-rockstarlab' ); ?>
						</label><br>
						<label>
							<input type="radio" name="media_duplicate_mode" value="replace">
							<strong><?php esc_html_e( 'Replace', 'import-export-by-rockstarlab' ); ?></strong> - 
							<?php esc_html_e( 'Replace existing media file with new one', 'import-export-by-rockstarlab' ); ?>
						</label>
					</fieldset>
					<p class="description">
						<?php esc_html_e( 'Duplicates are detected by comparing filename, file size, and MD5 hash for maximum accuracy', 'import-export-by-rockstarlab' ); ?>
					</p>
				</td>
			</tr>

			<!-- Replace Links / Strings -->
			<tr>
				<th scope="row">
					<label for="rsl-ie-enable-replace-links"><?php esc_html_e( 'Replace links', 'import-export-by-rockstarlab' ); ?></label>
				</th>
				<td>
					<label>
						<input type="checkbox" id="rsl-ie-enable-replace-links" name="replace_links" value="1">
						<?php esc_html_e( 'Find and replace links or other text values during import', 'import-export-by-rockstarlab' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Use this when importing content from another domain or when values need to be rewritten before they are saved.', 'import-export-by-rockstarlab' ); ?>
					</p>

					<div id="rsl-ie-replace-links-repeater" class="rsl-ie-replace-links-repeater" style="display: none;" data-current-site-url="<?php echo esc_attr( $rsl_ie_current_site_url ); ?>">
						<div class="rsl-ie-replace-links-header">
							<span><?php esc_html_e( 'Replace what', 'import-export-by-rockstarlab' ); ?></span>
							<span><?php esc_html_e( 'Replace to', 'import-export-by-rockstarlab' ); ?></span>
							<span class="screen-reader-text"><?php esc_html_e( 'Actions', 'import-export-by-rockstarlab' ); ?></span>
						</div>
						<div class="rsl-ie-replace-links-rows">
							<div class="rsl-ie-replace-links-row">
								<input type="text" class="regular-text rsl-ie-replace-what" name="replace_links_from[]" placeholder="<?php esc_attr_e( 'https://old-site.com', 'import-export-by-rockstarlab' ); ?>">
								<input type="text" class="regular-text rsl-ie-replace-to" name="replace_links_to[]" value="<?php echo esc_attr( $rsl_ie_current_site_url ); ?>">
								<button type="button" class="button button-secondary rsl-ie-remove-replace-link" aria-label="<?php esc_attr_e( 'Remove replacement row', 'import-export-by-rockstarlab' ); ?>">
									<span class="dashicons dashicons-no-alt"></span>
								</button>
							</div>
						</div>
						<button type="button" class="button button-secondary rsl-ie-add-replace-link">
							<span class="dashicons dashicons-plus-alt2"></span>
							<?php esc_html_e( 'Add More', 'import-export-by-rockstarlab' ); ?>
						</button>
					</div>
				</td>
			</tr>

			<?php
			/**
			 * More option rows of step 5 (the PRO addon). A row with data-rsl-ie-types="post,page" is shown
			 * only for those content types; fields with data-rsl-ie-option="<key>" are sent as options[key]
			 * and restored from templates. A visible element with data-rsl-ie-blocks-start="1" keeps
			 * Start Import and Dry run disabled.
			 */
			do_action( 'rsl_ie_import_step5_options' );
			?>

			<!-- Backup before import (UpdraftPlus) -->
			<tr class="rsl-ie-pre-import-backup-row">
				<th scope="row"><?php esc_html_e( 'Backup', 'import-export-by-rockstarlab' ); ?></th>
				<td><?php require __DIR__ . '/pre-import-backup.php'; ?></td>
			</tr>
		</table>

		<div class="rsl-ie-step-actions">
			<button type="button" class="button button-secondary rsl-ie-prev-step">
				<span class="dashicons dashicons-arrow-left-alt2"></span>
				<?php esc_html_e( 'Previous', 'import-export-by-rockstarlab' ); ?>
			</button>
			<button type="button" class="button button-secondary rsl-ie-template-save" title="<?php esc_attr_e( 'Save the field mapping and these settings to reuse them with the next file', 'import-export-by-rockstarlab' ); ?>">
				<span class="dashicons dashicons-saved" aria-hidden="true"></span>
				<?php esc_html_e( 'Save as Template', 'import-export-by-rockstarlab' ); ?>
			</button>
			<button type="button" class="button button-secondary button-large rsl-ie-dry-run" data-types="<?php echo esc_attr( implode( ',', \RockStarLab\ImportExport\Model\Import\Importer_Factory::dry_run_types() ) ); ?>" title="<?php esc_attr_e( 'Run the whole file with these settings without changing anything, and see what the import would create, update, skip or fail', 'import-export-by-rockstarlab' ); ?>">
				<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
				<?php esc_html_e( 'Dry run (no changes)', 'import-export-by-rockstarlab' ); ?>
			</button>
			<button type="button" class="button button-primary button-large rsl-ie-start-import">
				<span class="dashicons dashicons-download"></span>
				<span class="rsl-ie-start-import-text"><?php esc_html_e( 'Start Import', 'import-export-by-rockstarlab' ); ?></span>
			</button>
		</div>

		<div class="rsl-ie-dry-run-panel" hidden>
			<h3><?php esc_html_e( 'Dry run', 'import-export-by-rockstarlab' ); ?></h3>
			<p class="description"><?php esc_html_e( 'The whole file goes through the import with these settings, but nothing is saved: no posts, users or terms are created, no images are downloaded and no emails are sent.', 'import-export-by-rockstarlab' ); ?></p>
			<div class="rsl-ie-dry-run-progress">
				<div class="rsl-ie-dry-run-bar"><div class="rsl-ie-dry-run-bar-fill"></div></div>
			</div>
			<p class="rsl-ie-dry-run-status-line">
				<span class="rsl-ie-dry-run-status" role="status" aria-live="polite"></span>
				<button type="button" class="button button-link-delete rsl-ie-dry-run-cancel"><?php esc_html_e( 'Cancel', 'import-export-by-rockstarlab' ); ?></button>
			</p>
			<ul class="rsl-ie-dry-run-counts">
				<li><?php esc_html_e( 'Created', 'import-export-by-rockstarlab' ); ?>: <strong class="rsl-ie-dry-run-count-created">0</strong></li>
				<li><?php esc_html_e( 'Updated', 'import-export-by-rockstarlab' ); ?>: <strong class="rsl-ie-dry-run-count-updated">0</strong></li>
				<li><?php esc_html_e( 'Skipped', 'import-export-by-rockstarlab' ); ?>: <strong class="rsl-ie-dry-run-count-skipped">0</strong></li>
				<li><?php esc_html_e( 'Failed', 'import-export-by-rockstarlab' ); ?>: <strong class="rsl-ie-dry-run-count-failed">0</strong></li>
			</ul>
			<div class="rsl-ie-dry-run-errors"></div>
			<div class="rsl-ie-dry-run-preview"></div>
		</div>
		<style>
			.rsl-ie-dry-run-panel { margin-top: 20px; padding: 16px; background: #fff; border: 1px solid #c3c4c7; }
			.rsl-ie-dry-run-panel h3 { margin-top: 0; }
			.rsl-ie-dry-run-bar { height: 8px; background: #f0f0f1; border-radius: 4px; overflow: hidden; }
			.rsl-ie-dry-run-bar-fill { height: 100%; width: 0; background: #2271b1; transition: width .3s; }
			.rsl-ie-dry-run-counts { display: flex; flex-wrap: wrap; gap: 24px; margin: 12px 0; font-size: 14px; }
			.rsl-ie-dry-run-row { margin: 12px 0 20px; }
			.rsl-ie-dry-run-row-title { font-weight: 600; margin-bottom: 4px; }
			.rsl-ie-dry-run-table { table-layout: fixed; }
			.rsl-ie-dry-run-table td { white-space: pre-wrap; word-break: break-word; vertical-align: top; }
			.rsl-ie-dry-run-table td:first-child { width: 18%; font-family: monospace; }
			.rsl-ie-dry-run-table tr.rsl-ie-dry-run-changed td { background: #fcf9e8; }
			.rsl-ie-dry-run-table tr.rsl-ie-dry-run-changed td:last-child { font-weight: 600; }
		</style>
	</div>
</div>
