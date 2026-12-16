<?php
/**
 * Export Step 2: Filter Data
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;
?>

<!-- Step 2: Filters -->
<div class="rsl-ie-step rsl-ie-step-2" data-step="2">
	<div class="rsl-ie-step-header">
		<h2><?php esc_html_e( 'Step 2: Filter Data', 'import-export-by-rockstarlab' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Apply filters to select specific data to export', 'import-export-by-rockstarlab' ); ?></p>
	</div>

	<div class="rsl-ie-step-content">
		
		<!-- Database Table Selection (shown only for database_table type) -->
		<div class="rsl-ie-table-selection-section" style="display:none;">
			<div class="rsl-ie-section-header">
				<h3>
					<span class="dashicons dashicons-database-view"></span>
					<?php esc_html_e( 'Select Database Table', 'import-export-by-rockstarlab' ); ?>
				</h3>
				<p class="description"><?php esc_html_e( 'Choose which database table you want to export', 'import-export-by-rockstarlab' ); ?></p>
			</div>

			<div class="rsl-ie-table-selector">
				<label for="rsl-ie-table-name"><?php esc_html_e( 'Database Table:', 'import-export-by-rockstarlab' ); ?></label>
				<select id="rsl-ie-table-name" name="table_name" class="rsl-ie-table-dropdown">
					<option value=""><?php esc_html_e( 'Loading tables...', 'import-export-by-rockstarlab' ); ?></option>
				</select>
				<span class="spinner" style="float:none;margin:0 10px;"></span>
			</div>

			<div class="rsl-ie-table-info" style="display:none;">
				<div class="rsl-ie-info-card">
					<h4><?php esc_html_e( 'Table Information', 'import-export-by-rockstarlab' ); ?></h4>
					<div class="rsl-ie-table-stats">
						<div class="rsl-ie-stat">
							<span class="label"><?php esc_html_e( 'Total Rows:', 'import-export-by-rockstarlab' ); ?></span>
							<span class="value rsl-ie-table-row-count">-</span>
						</div>
						<div class="rsl-ie-stat">
							<span class="label"><?php esc_html_e( 'Total Columns:', 'import-export-by-rockstarlab' ); ?></span>
							<span class="value rsl-ie-table-column-count">-</span>
						</div>
					</div>
					<div class="rsl-ie-table-columns">
						<h5><?php esc_html_e( 'Available Columns:', 'import-export-by-rockstarlab' ); ?></h5>
						<div class="rsl-ie-columns-list"></div>
					</div>
				</div>
			</div>
		</div>

		<!-- Item Count Summary (Top) -->
		<div class="rsl-ie-filter-summary-top">
			<div class="rsl-ie-summary-card">
				<div class="rsl-ie-summary-icon">
					<span class="dashicons dashicons-database"></span>
				</div>
				<div class="rsl-ie-summary-content">
					<div class="rsl-ie-summary-label"><?php esc_html_e( 'Total Items Available', 'import-export-by-rockstarlab' ); ?></div>
					<div class="rsl-ie-item-count">
						<span class="rsl-ie-count-value">-</span>
						<div class="spinner"></div>
					</div>
				</div>
				<button type="button" class="button rsl-ie-refresh-count">
					<span class="dashicons dashicons-update"></span>
				</button>
			</div>
		</div>

		<!-- Form Entries: choose the form -->
		<div class="rsl-ie-form-entry-section" style="display:none;">
			<div class="rsl-ie-section-header">
				<h3>
					<span class="dashicons dashicons-feedback"></span>
					<?php esc_html_e( 'Select Form', 'import-export-by-rockstarlab' ); ?>
				</h3>
				<p class="description"><?php esc_html_e( 'Choose the form whose entries you want to export. The number shows its entries that are not spam or in the trash.', 'import-export-by-rockstarlab' ); ?></p>
			</div>
			<div class="rsl-ie-table-selector rsl-ie-form-entry-selector">
				<label for="rsl-ie-form-entry-form"><?php esc_html_e( 'Form:', 'import-export-by-rockstarlab' ); ?></label>
				<select id="rsl-ie-form-entry-form" class="rsl-ie-table-dropdown">
					<option value=""><?php esc_html_e( 'Loading forms…', 'import-export-by-rockstarlab' ); ?></option>
				</select>
				<span class="spinner" style="float:none;margin:0 10px;"></span>
			</div>
			<p class="notice notice-error inline rsl-ie-form-entry-error" style="display:none;"></p>
			<p class="description rsl-ie-form-entry-help"><?php esc_html_e( 'Only active entries are exported unless you add a Status filter (spam or trash). Dates are in your site\'s time zone.', 'import-export-by-rockstarlab' ); ?></p>
		</div>

		<!-- URLs Export Selection (shown only for URLs Export type) -->
		<div class="rsl-ie-url-export-section" style="display:none;">
			<div class="rsl-ie-section-header">
				<h3>
					<span class="dashicons dashicons-admin-links"></span>
					<?php esc_html_e( 'Select URL Content Types', 'import-export-by-rockstarlab' ); ?>
				</h3>
				<p class="description"><?php esc_html_e( 'Choose public content types whose frontend URLs should be exported.', 'import-export-by-rockstarlab' ); ?></p>
			</div>

			<div class="rsl-ie-url-export-types">
				<p class="description"><?php esc_html_e( 'Loading URL content types...', 'import-export-by-rockstarlab' ); ?></p>
			</div>
		</div>

		<!-- Custom Filters Section -->
		<div class="rsl-ie-custom-filters-section">
			<div class="rsl-ie-section-header">
				<h3>
					<span class="dashicons dashicons-filter"></span>
					<?php esc_html_e( 'Customize Filters', 'import-export-by-rockstarlab' ); ?>
				</h3>
				<p class="description"><?php esc_html_e( 'Add custom filters to narrow down your export', 'import-export-by-rockstarlab' ); ?></p>
			</div>

			<!-- Filters Container -->
			<div class="rsl-ie-filters-list" id="rsl-ie-filters-list">
				<!-- Filters will be added here dynamically -->
			</div>
			<p class="notice notice-error inline rsl-ie-filter-error" role="alert" style="display:none;"></p>

			<!-- Add Filter Button -->
			<div class="rsl-ie-add-filter-wrap">
				<button type="button" class="button button-secondary rsl-ie-add-filter">
					<span class="dashicons dashicons-plus-alt2"></span>
					<?php esc_html_e( 'Add Filter', 'import-export-by-rockstarlab' ); ?>
				</button>
			</div>
		</div>

		<!-- Hidden Template for Filter Row -->
		<template id="rsl-ie-filter-row-template">
			<div class="rsl-ie-filter-row">
				<div class="rsl-ie-filter-row-inner">
					<!-- Field Selection -->
					<div class="rsl-ie-filter-field-wrap">
						<label><?php esc_html_e( 'Field', 'import-export-by-rockstarlab' ); ?></label>
						<select class="rsl-ie-filter-field" name="filter_field[]">
							<option value=""><?php esc_html_e( 'Select Field...', 'import-export-by-rockstarlab' ); ?></option>
						</select>
					</div>

					<!-- Condition Selection -->
					<div class="rsl-ie-filter-condition-wrap">
						<label><?php esc_html_e( 'Condition', 'import-export-by-rockstarlab' ); ?></label>
						<select class="rsl-ie-filter-condition" name="filter_condition[]">
							<option value=""><?php esc_html_e( 'Select...', 'import-export-by-rockstarlab' ); ?></option>
						</select>
					</div>

					<!-- Value Input -->
					<div class="rsl-ie-filter-value-wrap">
						<label><?php esc_html_e( 'Value', 'import-export-by-rockstarlab' ); ?></label>
						<?php // Date fields: an exact date or a relative one kept as words and counted at every run (T-129). ?>
						<div class="rsl-ie-date-mode-wrap" hidden>
							<select class="rsl-ie-date-mode" aria-label="<?php esc_attr_e( 'Date type', 'import-export-by-rockstarlab' ); ?>">
								<option value="exact"><?php esc_html_e( 'Exact date', 'import-export-by-rockstarlab' ); ?></option>
								<option value="relative"><?php esc_html_e( 'Relative date', 'import-export-by-rockstarlab' ); ?></option>
							</select>
							<select class="rsl-ie-date-relative" aria-label="<?php esc_attr_e( 'Relative date', 'import-export-by-rockstarlab' ); ?>" hidden>
								<option value="today"><?php esc_html_e( 'Today', 'import-export-by-rockstarlab' ); ?></option>
								<option value="yesterday"><?php esc_html_e( 'Yesterday', 'import-export-by-rockstarlab' ); ?></option>
								<option value="monday this week"><?php esc_html_e( 'Start of this week (Monday)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="sunday this week"><?php esc_html_e( 'End of this week (Sunday)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="monday last week"><?php esc_html_e( 'Start of last week (Monday)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="sunday last week"><?php esc_html_e( 'End of last week (Sunday)', 'import-export-by-rockstarlab' ); ?></option>
								<option value="first day of this month midnight"><?php esc_html_e( 'Start of this month', 'import-export-by-rockstarlab' ); ?></option>
								<option value="last day of this month midnight"><?php esc_html_e( 'End of this month', 'import-export-by-rockstarlab' ); ?></option>
								<option value="first day of last month midnight"><?php esc_html_e( 'Start of last month', 'import-export-by-rockstarlab' ); ?></option>
								<option value="last day of last month midnight"><?php esc_html_e( 'End of last month', 'import-export-by-rockstarlab' ); ?></option>
								<option value="days_ago"><?php esc_html_e( 'N days ago', 'import-export-by-rockstarlab' ); ?></option>
								<option value="custom"><?php esc_html_e( 'Other (type it)', 'import-export-by-rockstarlab' ); ?></option>
							</select>
							<input type="number" class="rsl-ie-date-days" min="1" max="3650" step="1" value="7" aria-label="<?php esc_attr_e( 'Days ago', 'import-export-by-rockstarlab' ); ?>" hidden>
						</div>
						<input type="text" class="rsl-ie-filter-value" name="filter_value[]" placeholder="<?php esc_attr_e( 'Enter value...', 'import-export-by-rockstarlab' ); ?>">
						<p class="description rsl-ie-date-relative-help" hidden><?php esc_html_e( 'Write your own words in English, for example "first monday of this month" or "today -14 days", or a date such as 2026-12-07 or 07.12.2026. Counted in the site time zone each time the export runs, so a saved job or schedule always takes the current dates.', 'import-export-by-rockstarlab' ); ?></p>
					</div>

					<!-- Remove Button -->
					<div class="rsl-ie-filter-actions">
						<button type="button" class="button button-link-delete rsl-ie-remove-filter" title="<?php esc_attr_e( 'Remove filter', 'import-export-by-rockstarlab' ); ?>">
							<span class="dashicons dashicons-trash"></span>
						</button>
					</div>
				</div>
			</div>
		</template>

		<div class="rsl-ie-step-actions">
			<button type="button" class="button button-secondary rsl-ie-prev-step">
				<span class="dashicons dashicons-arrow-left-alt2"></span>
				<?php esc_html_e( 'Previous', 'import-export-by-rockstarlab' ); ?>
			</button>
			<button type="button" class="button button-primary button-large rsl-ie-next-step">
				<?php esc_html_e( 'Next Step', 'import-export-by-rockstarlab' ); ?>
				<span class="dashicons dashicons-arrow-right-alt2"></span>
			</button>
		</div>
	</div>
</div>
