<?php
/**
 * Jobs Log Page
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;
?>

<div id="rsl-ie-jobs-log" class="import-export-by-rockstarlab wrap">
	<h1><?php esc_html_e( 'Jobs Log', 'import-export-by-rockstarlab' ); ?></h1>
	<?php
	$rsl_ie_active_tab = 'jobs';
	require RSL_IE_PATH . 'app/View/settings/partials/jobs-tabs.php';
	?>

	<div class="rsl-ie-jobs-log">
		<!-- Filters -->
		<div class="rsl-ie-jobs-filters">
			<div class="rsl-ie-filter-group">
				<label for="filter-type"><?php esc_html_e( 'Type:', 'import-export-by-rockstarlab' ); ?></label>
				<select id="filter-type" class="rsl-ie-filter-select">
					<option value=""><?php esc_html_e( 'All Types', 'import-export-by-rockstarlab' ); ?></option>
					<option value="import"><?php esc_html_e( 'Import', 'import-export-by-rockstarlab' ); ?></option>
					<option value="export"><?php esc_html_e( 'Export', 'import-export-by-rockstarlab' ); ?></option>
					<option value="media_sync"><?php esc_html_e( 'Media Sync', 'import-export-by-rockstarlab' ); ?></option>
					<option value="ai_url"><?php esc_html_e( 'AI URL Importer', 'import-export-by-rockstarlab' ); ?></option>
					<option value="search_replace"><?php esc_html_e( 'Search & Replace', 'import-export-by-rockstarlab' ); ?></option>
					<?php if ( \RockStarLab\ImportExport\Helper\Pro_Addon::is_pro_active() ) : ?>
					<option value="content_update"><?php esc_html_e( 'Content Update', 'import-export-by-rockstarlab' ); ?></option>
					<?php endif; ?>
					<option value="content_sync_push"><?php esc_html_e( 'Content Sync - Push', 'import-export-by-rockstarlab' ); ?></option>
					<option value="content_sync_pull"><?php esc_html_e( 'Content Sync - Pull', 'import-export-by-rockstarlab' ); ?></option>
					<option value="migration_export"><?php esc_html_e( 'Content Migration - Export File', 'import-export-by-rockstarlab' ); ?></option>
					<option value="migration_import"><?php esc_html_e( 'Content Migration - Import File', 'import-export-by-rockstarlab' ); ?></option>
					<option value="migration_sync_push"><?php esc_html_e( 'Content Migration - Sync Push', 'import-export-by-rockstarlab' ); ?></option>
					<option value="migration_sync_pull"><?php esc_html_e( 'Content Migration - Sync Pull', 'import-export-by-rockstarlab' ); ?></option>
				</select>
			</div>

			<div class="rsl-ie-filter-group">
				<label for="filter-status"><?php esc_html_e( 'Status:', 'import-export-by-rockstarlab' ); ?></label>
				<select id="filter-status" class="rsl-ie-filter-select">
					<option value=""><?php esc_html_e( 'All Statuses', 'import-export-by-rockstarlab' ); ?></option>
					<option value="pending"><?php esc_html_e( 'Pending', 'import-export-by-rockstarlab' ); ?></option>
					<option value="processing"><?php esc_html_e( 'Processing', 'import-export-by-rockstarlab' ); ?></option>
					<option value="completed"><?php esc_html_e( 'Completed', 'import-export-by-rockstarlab' ); ?></option>
					<option value="failed"><?php esc_html_e( 'Failed', 'import-export-by-rockstarlab' ); ?></option>
					<option value="paused"><?php esc_html_e( 'Paused', 'import-export-by-rockstarlab' ); ?></option>
					<option value="cancelled"><?php esc_html_e( 'Cancelled', 'import-export-by-rockstarlab' ); ?></option>
				</select>
			</div>

			<div class="rsl-ie-filter-group rsl-ie-filter-favorites">
				<label for="filter-favorites">
					<input type="checkbox" id="filter-favorites" value="1" />
					<?php esc_html_e( 'Favorites only', 'import-export-by-rockstarlab' ); ?>
				</label>
			</div>

			<div class="rsl-ie-filter-buttons">
				<button class="button rsl-ie-filter-apply"><?php esc_html_e( 'Apply Filters', 'import-export-by-rockstarlab' ); ?></button>
				<button class="button rsl-ie-filter-reset"><?php esc_html_e( 'Reset', 'import-export-by-rockstarlab' ); ?></button>
			</div>
		</div>

		<!-- Loading state -->
		<div class="rsl-ie-jobs-loading" style="display: none;">
			<span class="spinner is-active"></span>
			<p><?php esc_html_e( 'Loading jobs...', 'import-export-by-rockstarlab' ); ?></p>
		</div>

		<!-- Jobs table -->
		<div class="rsl-ie-jobs-table-wrapper">
			<table class="wp-list-table widefat fixed striped rsl-ie-jobs-table">
				<thead>
					<tr>
						<th class="column-favorite"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Favorite', 'import-export-by-rockstarlab' ); ?></span></th>
						<th class="column-id"><?php esc_html_e( 'ID', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-job-name"><?php esc_html_e( 'Job Name', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-type"><?php esc_html_e( 'Type', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-status"><?php esc_html_e( 'Status', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-progress"><?php esc_html_e( 'Progress', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-items"><?php esc_html_e( 'Items', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-created"><?php esc_html_e( 'Created', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-elapsed"><?php esc_html_e( 'Elapsed', 'import-export-by-rockstarlab' ); ?></th>
						<th class="column-actions"><?php esc_html_e( 'Actions', 'import-export-by-rockstarlab' ); ?></th>
					</tr>
				</thead>
				<tbody id="jobs-table-body">
					<tr class="no-items">
						<td colspan="10"><?php esc_html_e( 'No jobs found.', 'import-export-by-rockstarlab' ); ?></td>
					</tr>
				</tbody>
			</table>
		</div>

		<!-- Pagination -->
		<div class="rsl-ie-jobs-pagination" style="display: none;">
			<div class="pagination-info">
				<span class="displaying-num"></span>
			</div>
			<div class="pagination-links">
				<button class="button first-page" disabled>&laquo;</button>
				<button class="button prev-page" disabled>&lsaquo;</button>
				<span class="current-page">1</span> / <span class="total-pages">1</span>
				<button class="button next-page" disabled>&rsaquo;</button>
				<button class="button last-page" disabled>&raquo;</button>
			</div>
		</div>
	</div>
</div>

<!-- Job Details Modal -->
<div id="job-details-modal" class="rsl-ie-modal" style="display: none;">
	<div class="rsl-ie-modal-overlay"></div>
	<div class="rsl-ie-modal-content">
		<div class="rsl-ie-modal-header">
			<h2><?php esc_html_e( 'Job Details', 'import-export-by-rockstarlab' ); ?></h2>
			<button class="rsl-ie-modal-close">&times;</button>
		</div>
		<div class="rsl-ie-modal-body">
			<div id="job-details-content"></div>
		</div>
		<div class="rsl-ie-modal-footer">
			<button class="button rsl-ie-modal-close"><?php esc_html_e( 'Close', 'import-export-by-rockstarlab' ); ?></button>
		</div>
	</div>
</div>

<!-- Confirm Delete Modal -->
<div id="confirm-delete-modal" class="rsl-ie-modal" style="display: none;">
	<div class="rsl-ie-modal-overlay"></div>
	<div class="rsl-ie-modal-content rsl-ie-modal-small">
		<div class="rsl-ie-modal-header">
			<h2><?php esc_html_e( 'Confirm Delete', 'import-export-by-rockstarlab' ); ?></h2>
			<button class="rsl-ie-modal-close">&times;</button>
		</div>
		<div class="rsl-ie-modal-body">
			<p><?php esc_html_e( 'Are you sure you want to delete this job? This action cannot be undone.', 'import-export-by-rockstarlab' ); ?></p>
			<p class="description"><?php esc_html_e( 'Associated files will also be deleted.', 'import-export-by-rockstarlab' ); ?></p>
		</div>
		<div class="rsl-ie-modal-footer">
			<button class="button rsl-ie-modal-close"><?php esc_html_e( 'Cancel', 'import-export-by-rockstarlab' ); ?></button>
			<button class="button button-primary rsl-ie-confirm-delete"><?php esc_html_e( 'Delete', 'import-export-by-rockstarlab' ); ?></button>
		</div>
	</div>
</div>
