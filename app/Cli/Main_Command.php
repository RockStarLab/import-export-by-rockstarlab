<?php
/**
 * `wp rsl-ie`: import and export files, list jobs and call any ability from the command line.
 *
 * @package RockStarLab\ImportExport\Cli
 */

namespace RockStarLab\ImportExport\Cli;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Import and export WordPress content, and run Content Sync, Media Sync, Import, Export jobs, from WP-CLI.
 *
 * Run the commands as an administrator (--user=<login>). Jobs started here run in the same process until they finish, so WP-Cron is not needed; add --no-wait to leave them to WP-Cron.
 *
 * Exit codes: 0 done, 1 error or failed job, 2 finished with failed rows, 3 still running after --timeout.
 *
 * ## EXAMPLES
 *
 *     # Import posts from a CSV file, matching columns by name
 *     $ wp rsl-ie import products.csv --type=post --user=admin
 *
 *     # Export published posts to Excel
 *     $ wp rsl-ie export --type=post --format=xlsx --status=publish --output=posts.xlsx --user=admin
 *
 *     # Call any ability with JSON input
 *     $ wp rsl-ie ability job-list '{"limit":5}' --user=admin
 */
class Main_Command {

	/**
	 * Import a local CSV, Excel, JSON or XML file.
	 *
	 * Columns are matched to fields by exact name unless you give a mapping template or a mapping.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the file (CSV, TSV, XLSX, ODS, JSON, XML or a ZIP with one of them).
	 *
	 * [--type=<type>]
	 * : What to import: post, page, comment, media or site_settings (a site settings file, .json or .zip, from `wp rsl-ie export --type=site_settings`). With the PRO plugin also product, order, coupon, customer, review, refund, attribute, shipping-zone, tax-rate, user, taxonomy, menu, custom_post_types and database_table.
	 * ---
	 * default: post
	 * ---
	 *
	 * [--post-type=<post_type>]
	 * : PRO, with --type=custom_post_types: the post type, for example event (--type=event alone also works).
	 *
	 * [--taxonomy=<taxonomy>]
	 * : PRO, with --type=taxonomy: the taxonomy of rows without a taxonomy column, for example category.
	 *
	 * [--table=<table>]
	 * : PRO, with --type=database_table: the full table name.
	 *
	 * [--template=<template_id>]
	 * : Apply a saved mapping template (tpl_...). See: wp rsl-ie ability mapping-template-list
	 *
	 * [--mapping=<json>]
	 * : Mapping as JSON, @file.json or - for STDIN: [{"source_field":"Title","target_field":"post_title"}, ...]
	 *
	 * [--options=<json>]
	 * : Import options as JSON, @file.json or -, for example {"if_exists":"update","unique_field":"post_title"}.
	 *
	 * [--if-exists=<mode>]
	 * : What to do when the item already exists. Without this option (and without if_exists in --options)
	 * existing items are skipped; the Import screen preselects "update" instead.
	 * "ignore" is the old name of "update" and does the same.
	 * ---
	 * options:
	 *   - skip
	 *   - update
	 *   - create
	 *   - ignore
	 * ---
	 *
	 * [--unique-field=<field>]
	 * : Field used to find existing items, for example post_title, post_name or ID.
	 *
	 * [--status=<status>]
	 * : Post status for imported posts when the file has none (publish, draft...).
	 *
	 * [--missing-records=<action>]
	 * : PRO, posts, pages, custom post types and products. What a repeat run of this import (restart, schedule, trigger) does with items that an earlier run created and the file no longer has: keep (default), draft, trash, out_of_stock (products) or delete. The first run changes nothing.
	 *
	 * [--missing-records-confirm]
	 * : Required with --missing-records=delete: the items are deleted permanently.
	 *
	 * [--delimiter=<char>]
	 * : CSV delimiter. Use "tab" for tab-separated files. Detected automatically when omitted.
	 *
	 * [--encoding=<encoding>]
	 * : File encoding, for example Windows-1252. Detected automatically when omitted.
	 *
	 * [--sheet=<sheet>]
	 * : Excel (XLSX) only: name or number (1 = first) of the sheet to import. Default: the first sheet with data.
	 *
	 * [--[no-]header]
	 * : The first row holds column names (default). Use --no-header when the first row is data.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--dry-run]
	 * : Run the whole file through the import without writing anything (same matching, checks and row errors), print how many rows would be created, updated, skipped or fail, and import nothing. Content types without dry run support only check the file and the mapping. With --type=site_settings: print "now → after import" for each setting and change nothing.
	 *
	 * [--sections=<sections>]
	 * : With --type=site_settings: comma-separated sections to import (widgets, customizer, custom_css, menu_locations, site_identity, reading, permalinks). Default: all sections in the file. Each section replaces the same section of this site.
	 *
	 * [--theme-mods=<mode>]
	 * : With --type=site_settings, when the file comes from another theme: skip the Customizer, Additional CSS and menu locations (default), or store them for the theme of the file (they apply when it is activated).
	 * ---
	 * options:
	 *   - skip
	 *   - store
	 * ---
	 *
	 * [--[no-]wait]
	 * : Run the job here until it finishes (default), or leave it to WP-Cron.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--timeout=<seconds>]
	 * : Stop waiting after this many seconds; the job continues with WP-Cron.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * [--porcelain]
	 * : Print only the job ID.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rsl-ie import coffee.csv --type=post --if-exists=update --unique-field=post_title --user=admin
	 *     $ wp rsl-ie import prices.csv --template=tpl_0123456789ab --user=admin
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function import( $args, $assoc ) {
		Cli_Helper::require_admin();
		if ( 'site_settings' === strtolower( trim( (string) ( $assoc['type'] ?? '' ) ) ) ) {
			self::import_site_settings( (string) $args[0], $assoc );
			return;
		}
		$assoc             = Cli_Helper::post_type_shortcut( $assoc );
		list( $ns, $type ) = Cli_Helper::resolve_type( $assoc['type'] ?? 'post', false );
		// Everything that can be checked without the file is checked before it is uploaded.
		$given = isset( $assoc['options'] ) ? Cli_Helper::json_arg( $assoc['options'], 'options' ) : [];
		Cli_Helper::require_target( $type, Cli_Helper::target_options( $given, $assoc ), false );
		$file              = Cli_Helper::upload( $args[0], Cli_Helper::parser_options( $assoc ) );
		$options           = array();
		if ( isset( $assoc['template'] ) ) {
			$applied = Cli_Helper::call(
				'rsl-ie/mapping-template-apply',
				array(
					'template_id' => (string) $assoc['template'],
					'file_id'     => $file['file_id'],
				)
			);
			$mapping = $applied['mapping'];
			$options = (array) ( $applied['options'] ?? array() );
			if ( ! empty( $applied['missing'] ) ) {
				WP_CLI::warning( 'Template columns missing from the file (their fields stay empty): ' . implode( ', ', array_map( array( __CLASS__, 'label' ), (array) $applied['missing'] ) ) );
			}
		} elseif ( isset( $assoc['mapping'] ) ) {
			$mapping = Cli_Helper::json_arg( $assoc['mapping'], 'mapping' );
		} else {
			$prepare = array(
				'file_id'     => $file['file_id'],
				'import_type' => $type,
			);
			$target  = Cli_Helper::target_options( array(), $assoc );
			if ( 'taxonomy' === $type ) {
				unset( $target['taxonomy'] ); // Rows name their taxonomy; it is an import option, not a target.
			}
			if ( $target && 'rsl-ie-pro/' === $ns ) {
				$prepare['options'] = $target;
			}
			$prepared = Cli_Helper::call( $ns . 'import-prepare', $prepare );
			$mapping  = (array) ( $prepared['mapping'] ?? array() );
		}
		if ( ! $mapping ) {
			WP_CLI::error( 'No column matches a field by name. Give a mapping with --mapping or --template. File columns: ' . implode( ', ', array_map( 'strval', (array) ( $file['headers'] ?? array() ) ) ) );
		}
		$options = array_merge( $options, $given );
		$options = Cli_Helper::target_options( $options, $assoc );
		if ( 'taxonomy' === $type && isset( $options['taxonomy'] ) ) {
			// The taxonomy importer calls it default_taxonomy.
			$options['default_taxonomy'] = $options['default_taxonomy'] ?? $options['taxonomy'];
			unset( $options['taxonomy'] );
		}
		if ( isset( $assoc['if-exists'] ) ) {
			$options['if_exists'] = (string) $assoc['if-exists'];
		}
		if ( isset( $assoc['unique-field'] ) ) {
			$options['unique_field'] = (string) $assoc['unique-field'];
			// --unique-field=ID with an "ID" column: the column is the key (auto mapping leaves it out,
			// and every row was skipped as "no match").
			$id_col = array_search( 'ID', array_map( 'strval', (array) ( $file['headers'] ?? array() ) ), true );
			if ( 'ID' === $options['unique_field'] && false !== $id_col && ! in_array( 'ID', array_column( $mapping, 'target_field' ), true ) ) {
				$mapping[] = array(
					'source_index' => (int) $id_col,
					'target_field' => 'ID',
				);
			}
		}
		if ( isset( $assoc['status'] ) ) {
			$options['post_status'] = (string) $assoc['status'];
		}
		if ( isset( $assoc['missing-records'] ) ) {
			$options['missing_records'] = (string) $assoc['missing-records'];
		}
		if ( ! empty( $assoc['missing-records-confirm'] ) ) {
			$options['missing_records_confirm'] = true;
		}
		$input = [
			'file_id'     => $file['file_id'],
			'import_type' => $type,
			'mapping'     => array_values( $mapping ),
		);
		if ( $options ) {
			$input['options'] = $options;
		}
		// Some importers (WooCommerce orders) name the match options duplicate_check and duplicate_mode.
		$known = Cli_Helper::known_options( $ns . 'import-start', 'import_type', $type );
		if ( is_array( $known ) && in_array( 'duplicate_check', $known, true ) ) {
			foreach ( [ 'unique_field' => 'duplicate_check', 'if_exists' => 'duplicate_mode' ] as $from => $to ) {
				if ( isset( $options[ $from ] ) && ! in_array( $from, $known, true ) ) {
					$options[ $to ] = $options[ $to ] ?? $options[ $from ];
					unset( $options[ $from ] );
				}
			}
			$input['options'] = $options;
		}
		// Database tables name the match mode duplicate_handling.
		if ( is_array( $known ) && in_array( 'duplicate_handling', $known, true ) && ! in_array( 'if_exists', $known, true ) && ! in_array( 'duplicate_mode', $known, true ) ) {
			if ( isset( $options['if_exists'] ) ) {
				$options['duplicate_handling'] = $options['duplicate_handling'] ?? $options['if_exists'];
				unset( $options['if_exists'] );
			}
			// As the help says: without --if-exists, existing rows are skipped (the importer alone would update them).
			$options['duplicate_handling'] = $options['duplicate_handling'] ?? 'skip';
			$input['options']              = $options;
		}
		Cli_Helper::check_options( $ns . 'import-start', 'import_type', $type, $options );
		$format = $assoc['format'] ?? 'table';
		if ( ! empty( $assoc['dry-run'] ) ) {
			$checked = null;
			// The full dry run: the same batches as the import, nothing written. PRO runs it for
			// products and users too; other types answer rsl_ie_dry_run_unsupported and get the file check.
			if ( in_array( $ns, [ 'rsl-ie/', 'rsl-ie-pro/' ], true ) ) {
				$checked = Cli_Helper::try_call( $ns . 'import-validate', $input + [ 'dry_run' => true ] );
				if ( is_wp_error( $checked ) && 'rsl_ie_dry_run_unsupported' !== $checked->get_error_code() ) {
					Cli_Helper::try_call( 'rsl-ie/upload-abort', [ 'file_id' => $file['file_id'] ] );
					Cli_Helper::fail( $checked );
				}
				$checked = is_wp_error( $checked ) ? null : $checked;
			}
			if ( null === $checked ) {
				$checked = Cli_Helper::call( $ns . 'import-validate', $input );
			}
			$dry = isset( $checked['dry_run'] ) && is_array( $checked['dry_run'] ) ? $checked['dry_run'] : null;
			if ( 'table' === $format ) {
				WP_CLI::log( sprintf( 'File: %s, %d rows', $file['file_name'] ?? basename( $args[0] ), (int) ( $file['total_rows'] ?? 0 ) ) );
				$headers = array_values( (array) ( $file['headers'] ?? array() ) );
				foreach ( $mapping as $map ) {
					$column = $map['source_field'] ?? ( $headers[ (int) ( $map['source_index'] ?? -1 ) ] ?? ( '#' . ( $map['source_index'] ?? '?' ) ) );
					WP_CLI::log( '  ' . $column . ' -> ' . $map['target_field'] );
				}
				// Columns that match no field are left out of the import: name them, so a header such as
				// "Content" (instead of post_content) is not dropped without a word.
				$used     = [];
				foreach ( $mapping as $map ) {
					if ( isset( $map['source_index'] ) ) {
						$used[ (int) $map['source_index'] ] = true;
					} elseif ( isset( $map['source_field'] ) ) {
						$idx = array_search( (string) $map['source_field'], array_map( 'strval', $headers ), true );
						if ( false !== $idx ) {
							$used[ (int) $idx ] = true;
						}
					}
				}
				$unmapped = [];
				foreach ( $headers as $idx => $header ) {
					if ( empty( $used[ $idx ] ) && '' !== trim( (string) $header ) ) {
						$unmapped[] = (string) $header;
						WP_CLI::log( '  ' . $header . ' -> (not imported: no field with this name)' );
					}
				}
				if ( $unmapped ) {
					WP_CLI::warning( 1 === count( $unmapped ) ? '1 column matches no field and will be skipped. Rename it to a field name or map it with --mapping.' : sprintf( '%d columns match no field and will be skipped. Rename them to field names or map them with --mapping.', count( $unmapped ) ) );
				}
				if ( $dry ) {
					WP_CLI::log( sprintf( 'Dry run: %d to create, %d to update, %d skipped, %d failed.', (int) $dry['created'], (int) $dry['updated'], (int) $dry['skipped'], (int) $dry['failed'] ) );
					foreach ( array_slice( (array) $dry['errors'], 0, 20 ) as $error ) {
						WP_CLI::log( sprintf( '  Row %d: %s', (int) ( $error['row'] ?? 0 ), (string) ( $error['message'] ?? '' ) ) );
					}
					if ( (int) $dry['errors_total'] > 20 ) {
						WP_CLI::log( sprintf( '  ... and %d more row errors.', (int) $dry['errors_total'] - 20 ) );
					}
					WP_CLI::success( 'Dry run finished. Nothing was imported.' );
				} else {
					WP_CLI::log( 'A full dry run is not available for this content type yet: only the file and the mapping were checked.' );
					WP_CLI::success( 'The file and the mapping are valid. Nothing was imported.' );
				}
			} else {
				WP_CLI::print_value(
					array(
						'file'       => $file,
						'mapping'    => $mapping,
						'options'    => $options,
						'validation' => $checked,
					),
					array( 'format' => $format )
				);
			}
			Cli_Helper::try_call( 'rsl-ie/upload-abort', array( 'file_id' => $file['file_id'] ) );
			return;
		}
		$input['request_id'] = Cli_Helper::request_id( 'import' );
		$started             = Cli_Helper::call( $ns . 'import-start', $input );
		if ( 'table' === $format && empty( $assoc['porcelain'] ) ) {
			WP_CLI::log( sprintf( 'Job %d started: %s, %d rows.', (int) $started['job_id'], $type, (int) ( $file['total_rows'] ?? 0 ) ) );
		}
		Cli_Helper::wait_and_finish( (int) $started['job_id'], $assoc );
	}

	/**
	 * Export content to a CSV, Excel, JSON or XML file.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : What to export: post, page, comment, media, urls, links (one row per link in post content), form_entries or site_settings (widgets, Customizer, Additional CSS, menu locations, site title and icon, reading, permalinks: one .json file, or .zip with --zip-images). With the PRO plugin also product, order, coupon, customer, review, refund, attribute, shipping-zone, tax-rate, user, taxonomy, menu, custom_post_types and database_table.
	 * ---
	 * default: post
	 * ---
	 *
	 * [--post-type=<post_type>]
	 * : PRO, with --type=custom_post_types: the post type, for example event (--type=event alone also works).
	 *
	 * [--taxonomy=<taxonomy>]
	 * : PRO, with --type=taxonomy: the taxonomy, for example category.
	 *
	 * [--table=<table>]
	 * : PRO, with --type=database_table: the full table name.
	 *
	 * [--format=<format>]
	 * : File format.
	 * ---
	 * default: csv
	 * options:
	 *   - csv
	 *   - xlsx
	 *   - ods
	 *   - json
	 *   - xml
	 *   - markdown
	 * ---
	 *
	 * [--flavor=<flavor>]
	 * : With --format=markdown: file layout for Hugo (content/posts/<slug>.md) or Jekyll (_posts/<date>-<slug>.md).
	 * ---
	 * default: hugo
	 * options:
	 *   - hugo
	 *   - jekyll
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields, for example ID,post_title,post_date. All default fields when omitted.
	 *
	 * [--status=<status>]
	 * : Post status, or several separated by commas (publish,draft). For orders: order status (completed,processing).
	 *
	 * [--search=<text>]
	 * : Only items that contain this text.
	 *
	 * [--options=<json>]
	 * : Export options, filters and (PRO) field_functions as JSON, @file.json or -, for example {"field_functions":{"product_cat":["term_names"]}}. See: wp rsl-ie ability export-start --help-schema
	 *
	 * [--name=<name>]
	 * : File name without extension. Defaults to <type>-export-<date>.
	 *
	 * [--output=<path>]
	 * : Copy the finished file here (a file path or a folder). Defaults to the current folder.
	 *
	 * [--zip-images]
	 * : Save a ZIP with the CSV, JSON or XLSX file and the images of this site it links to (featured images, galleries, images in the content) in an images folder; the file points to images/<name>. Import the ZIP on another site to bring the images along. With --type=site_settings: the logo, site icon, header, background and widget images.
	 *
	 * [--sections=<sections>]
	 * : With --type=site_settings: comma-separated sections (widgets, customizer, custom_css, menu_locations, site_identity, reading, permalinks). Default: all.
	 *
	 * [--[no-]wait]
	 * : Run the job here until it finishes (default), or leave it to WP-Cron.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--timeout=<seconds>]
	 * : Stop waiting after this many seconds; the job continues with WP-Cron.
	 *
	 * [--format-output=<format>]
	 * : Output format of the summary.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * [--porcelain]
	 * : Print only the path of the exported file.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rsl-ie export --type=post --fields=ID,post_title,post_date --status=publish --user=admin
	 *     $ wp rsl-ie export --type=page --format=xlsx --output=/tmp/pages.xlsx --user=admin
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function export( $args, $assoc ) {
		Cli_Helper::require_admin();
		if ( 'site_settings' === strtolower( trim( (string) ( $assoc['type'] ?? '' ) ) ) ) {
			self::export_site_settings( $assoc );
			return;
		}
		$assoc             = Cli_Helper::post_type_shortcut( $assoc );
		list( $ns, $type ) = Cli_Helper::resolve_type( $assoc['type'] ?? 'post', true );
		self::check_output( $assoc['output'] ?? getcwd() );
		$options = Cli_Helper::target_options( isset( $assoc['options'] ) ? Cli_Helper::json_arg( $assoc['options'], 'options' ) : [], $assoc );
		Cli_Helper::require_target( $type, $options, true );
		if ( isset( $assoc['status'] ) ) {
			$list = Cli_Helper::csv_list( $assoc['status'] );
			if ( 'woo_order' === $type ) {
				// Orders filter by order status (completed,processing), an option of their own.
				$options['status'] = implode( ',', $list );
			} else {
				$options['post_status'] = 1 === count( $list ) ? $list[0] : $list;
			}
		}
		if ( isset( $assoc['search'] ) ) {
			$options['s'] = (string) $assoc['search'];
		}
		$name                               = (string) ( $assoc['name'] ?? ( $type . '-export-' . wp_date( 'Y-m-d-His' ) ) );
		$options['custom_export_file_name'] = $options['custom_export_file_name'] ?? $name;
		$input                              = array(
			'export_type' => $type,
			'format'      => (string) ( $assoc['format'] ?? 'csv' ),
			'options'     => $options,
			'request_id'  => Cli_Helper::request_id( 'export' ),
		];
		if ( 'markdown' === $input['format'] ) {
			$input['format_options'] = [ 'markdown_flavor' => 'jekyll' === ( $assoc['flavor'] ?? '' ) ? 'jekyll' : 'hugo' ];
		}
		if ( isset( $assoc['fields'] ) ) {
			$input['fields'] = Cli_Helper::csv_list( $assoc['fields'] );
			Cli_Helper::check_fields( $ns, $type, $input['fields'], $options );
		}
		// Filters, field functions and custom fields given in --options go where the ability takes them
		// (top-level inputs of export-start, next to "options").
		foreach ( [ 'filters', 'field_functions', 'custom_fields' ] as $top_key ) {
			if ( isset( $input['options'][ $top_key ] ) && Cli_Helper::takes_top_level( $ns . 'export-start', 'export_type', $type, $top_key ) ) {
				$input[ $top_key ] = $input['options'][ $top_key ];
				unset( $input['options'][ $top_key ] );
			}
		}
		Cli_Helper::check_options( $ns . 'export-start', 'export_type', $type, (array) ( $input['options'] ?? array() ) );
		$started = Cli_Helper::call( $ns . 'export-start', $input );
		$summary = $assoc['format-output'] ?? 'table';
		if ( 'table' === $summary && empty( $assoc['porcelain'] ) ) {
			WP_CLI::log( sprintf( 'Job %d started: %s export to %s.', (int) $started['job_id'], $type, $input['format'] ) );
		}
		$flags           = $assoc;
		$flags['format'] = $summary;
		$output          = $assoc['output'] ?? getcwd();
		$images          = ! empty( $assoc['zip-images'] );
		unset( $flags['zip-images'] );
		Cli_Helper::wait_and_finish(
			(int) $started['job_id'],
			$flags,
			static function ( $result ) use ( $output, $images ) {
				return 'completed' === ( $result['status'] ?? '' ) ? [ 'file' => self::copy_export( (int) $result['job_id'], (string) $output, $images ) ] : [];
			}
		);
	}

	/**
	 * `wp rsl-ie export --type=site_settings`: write the site settings file (no job).
	 *
	 * @param array $assoc Flags.
	 */
	private static function export_site_settings( array $assoc ) {
		$output = (string) ( $assoc['output'] ?? getcwd() );
		self::check_output( $output );
		$sections = isset( $assoc['sections'] ) ? Cli_Helper::csv_list( $assoc['sections'] ) : [];
		$unknown  = array_diff( $sections, \RockStarLab\ImportExport\Service\Site_Settings_Service::SECTIONS );
		if ( $unknown ) {
			WP_CLI::error( sprintf( 'Unknown section: %1$s. Sections: %2$s.', implode( ', ', $unknown ), implode( ', ', \RockStarLab\ImportExport\Service\Site_Settings_Service::SECTIONS ) ) );
		}
		$service = new \RockStarLab\ImportExport\Service\Site_Settings_Service();
		$file    = $service->export_file( $sections, ! empty( $assoc['zip-images'] ) );
		if ( is_wp_error( $file ) ) {
			Cli_Helper::fail( $file );
		}
		$name   = isset( $assoc['name'] ) ? sanitize_file_name( (string) $assoc['name'] ) . '.' . pathinfo( $file['filename'], PATHINFO_EXTENSION ) : $file['filename'];
		$target = is_dir( $output ) ? rtrim( $output, '/\\' ) . DIRECTORY_SEPARATOR . $name : $output;
		$copied = copy( $file['path'], $target );
		wp_delete_file( $file['path'] );
		if ( ! $copied ) {
			WP_CLI::error( 'Cannot write the file: ' . $target );
		}
		if ( ! empty( $assoc['porcelain'] ) ) {
			WP_CLI::line( $target );
			return;
		}
		WP_CLI::success( 'Site settings saved to ' . $target );
	}

	/**
	 * `wp rsl-ie import <file> --type=site_settings`: dry run or import of a site settings file.
	 *
	 * @param string $path  File.
	 * @param array  $assoc Flags.
	 */
	private static function import_site_settings( $path, array $assoc ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			WP_CLI::error( 'The file does not exist or cannot be read: ' . $path );
		}
		$sections = isset( $assoc['sections'] ) ? Cli_Helper::csv_list( $assoc['sections'] ) : [];
		$unknown  = array_diff( $sections, \RockStarLab\ImportExport\Service\Site_Settings_Service::SECTIONS );
		if ( $unknown ) {
			WP_CLI::error( sprintf( 'Unknown section: %1$s. Sections: %2$s.', implode( ', ', $unknown ), implode( ', ', \RockStarLab\ImportExport\Service\Site_Settings_Service::SECTIONS ) ) );
		}
		$service = new \RockStarLab\ImportExport\Service\Site_Settings_Service();
		$read    = $service->read_file( $path );
		if ( is_wp_error( $read ) ) {
			Cli_Helper::fail( $read );
		}
		$result = $service->apply(
			$read,
			[
				'sections'   => $sections,
				'theme_mods' => (string) ( $assoc['theme-mods'] ?? 'skip' ),
				'dry_run'    => ! empty( $assoc['dry-run'] ),
			]
		);
		\RockStarLab\ImportExport\Service\Site_Settings_Service::cleanup( $read );
		if ( is_wp_error( $result ) ) {
			Cli_Helper::fail( $result );
		}
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( 'table' !== $format ) {
			WP_CLI::print_value( $result, [ 'format' => $format ] );
			return;
		}
		$rows = [];
		foreach ( $result['sections'] as $section ) {
			foreach ( $section['changes'] ?: [ [ 'label' => '-', 'before' => '', 'after' => '' ] ] as $change ) {
				$rows[] = [
					'section' => $section['label'],
					'status'  => $section['status'],
					'setting' => $change['label'],
					'before'  => $change['before'],
					'after'   => $change['after'],
				];
			}
		}
		WP_CLI\Utils\format_items( 'table', $rows, [ 'section', 'status', 'setting', 'before', 'after' ] );
		foreach ( $result['sections'] as $section ) {
			foreach ( $section['warnings'] as $warning ) {
				WP_CLI::warning( $section['label'] . ': ' . $warning );
			}
		}
		foreach ( $result['warnings'] as $warning ) {
			WP_CLI::warning( $warning );
		}
		$media = $result['media'];
		if ( $media['added'] || $media['reused'] || $media['failed'] ) {
			WP_CLI::log( sprintf( 'Images: %d added, %d already here, %d not added.', $media['added'], $media['reused'], $media['failed'] ) );
		}
		WP_CLI::success( $result['dry_run'] ? 'Dry run finished. Nothing was changed.' : 'Site settings imported.' );
	}

	/**
	 * Stop before starting a job when the export cannot be saved where asked.
	 *
	 * @param string $output File path or folder.
	 */
	public static function check_output( $output ) {
		$folder = is_dir( $output ) ? $output : dirname( $output );
		if ( ! is_dir( $folder ) ) {
			WP_CLI::error( 'The folder does not exist: ' . $folder );
		}
		if ( ! wp_is_writable( $folder ) ) {
			WP_CLI::error( 'The folder is not writable: ' . $folder );
		}
	}

	/**
	 * Copy a finished export file out of the plugin's private storage.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $output File path or folder.
	 * @return string Path written.
	 */
	public static function copy_export( $job_id, $output, $images = false ) {
		$file = Cli_Helper::call( 'rsl-ie/file-get', [ 'job_id' => (int) $job_id ] );
		if ( $images ) {
			$zip = ( new \RockStarLab\ImportExport\Service\File_Service() )->download( (string) $file['file_id'], true, true );
			if ( is_wp_error( $zip ) ) {
				WP_CLI::error( $zip->get_error_message() );
			}
			$target = is_dir( $output ) ? rtrim( $output, '/\\' ) . DIRECTORY_SEPARATOR . $zip['filename'] : $output;
			$out    = fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! $out ) {
				fclose( $zip['stream'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				WP_CLI::error( 'Cannot write the file: ' . $target );
			}
			stream_copy_to_stream( $zip['stream'], $out );
			fclose( $zip['stream'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $target;
		}
		$rec  = \RockStarLab\ImportExport\Service\File_Store::get( (string) $file['file_id'] );
		if ( is_wp_error( $rec ) || empty( $rec['path'] ) || ! is_file( $rec['path'] ) ) {
			WP_CLI::error( sprintf( 'The file of job %d is no longer available.', $job_id ) );
		}
		$target = is_dir( $output ) ? rtrim( $output, '/\\' ) . DIRECTORY_SEPARATOR . basename( (string) $rec['file_name'] ) : $output;
		if ( ! is_dir( dirname( $target ) ) ) {
			WP_CLI::error( 'The folder does not exist: ' . dirname( $target ) );
		}
		if ( ! copy( $rec['path'], $target ) ) {
			WP_CLI::error( 'Cannot write the file: ' . $target );
		}
		return $target;
	}

	/**
	 * List the jobs in Jobs Log.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only jobs with this status.
	 * ---
	 * options:
	 *   - pending
	 *   - processing
	 *   - paused
	 *   - completed
	 *   - failed
	 *   - cancelled
	 * ---
	 *
	 * [--type=<type>]
	 * : Only jobs of this kind, for example import or export.
	 *
	 * [--favorites]
	 * : Only the jobs you starred (wp rsl-ie job favorite <id>).
	 *
	 * [--limit=<number>]
	 * : How many jobs, newest first.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Columns to show.
	 * ---
	 * default: job_id,operation,content_type,job_name,status,total,success,failed,skipped
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rsl-ie jobs --status=failed --user=admin
	 *     $ wp rsl-ie jobs --favorites --user=admin
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function jobs( $args, $assoc ) {
		Cli_Helper::require_admin();
		$input = array( 'limit' => max( 1, min( 100, (int) ( $assoc['limit'] ?? 20 ) ) ) );
		foreach ( array( 'status', 'type' ) as $key ) {
			if ( isset( $assoc[ $key ] ) ) {
				$input[ $key ] = (string) $assoc[ $key ];
			}
		}
		if ( ! empty( $assoc['favorites'] ) ) {
			$input['favorites_only'] = true;
		}
		$jobs   = (array) ( Cli_Helper::call( 'rsl-ie/job-list', $input )['jobs'] ?? array() );
		$format = $assoc['format'] ?? 'table';
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $jobs, 'job_id' ) ) );
			return;
		}
		$fields = Cli_Helper::csv_list( $assoc['fields'] ?? 'job_id,operation,content_type,job_name,status,total,success,failed,skipped' );
		WP_CLI\Utils\format_items( $format, Cli_Helper::rows( $jobs, $fields ), $fields );
	}

	/**
	 * Push or pull site settings with a connected Content Sync site.
	 *
	 * Widgets, Customizer settings, Additional CSS, menu locations, site title and icon, reading and
	 * permalinks, with the rules of the site settings file (`wp rsl-ie import --type=site_settings`):
	 * each section replaces the same section on the receiving site, pages and menus are matched by
	 * slug, images are copied and linked again, the old site address is replaced. Theme sections are
	 * left out when the sites use different themes. Sections changed on the receiving site after the
	 * last settings sync are skipped unless --overwrite-changed. The other site needs the plugin
	 * 2.3.25 or newer.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : ID of the connected site (Content Sync; `wp rsl-ie ability connection-list`).
	 *
	 * --direction=<direction>
	 * : push: send the settings of this site; pull: get the settings of the other site.
	 * ---
	 * options:
	 *   - push
	 *   - pull
	 * ---
	 *
	 * [--sections=<sections>]
	 * : Comma-separated sections: widgets, customizer, custom_css, menu_locations, site_identity, reading, permalinks. Default: all.
	 *
	 * [--dry-run]
	 * : Show "before → after" on the receiving site and change nothing.
	 *
	 * [--overwrite-changed]
	 * : Also replace sections changed on the receiving site after the last settings sync.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rsl-ie site-settings-sync 3 --direction=push --sections=widgets,customizer --dry-run --user=admin
	 *     $ wp rsl-ie site-settings-sync 3 --direction=push --sections=widgets,customizer --yes --user=admin
	 *
	 * @subcommand site-settings-sync
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function site_settings_sync( $args, $assoc ) {
		Cli_Helper::require_admin();
		$dry_run = ! empty( $assoc['dry-run'] );
		$input   = [
			'site_id'           => (int) ( $args[0] ?? 0 ),
			'direction'         => (string) ( $assoc['direction'] ?? '' ),
			'sections'          => isset( $assoc['sections'] ) ? Cli_Helper::csv_list( $assoc['sections'] ) : [],
			'overwrite_changed' => ! empty( $assoc['overwrite-changed'] ),
		];
		$service = new \RockStarLab\ImportExport\Service\Site_Settings_Sync_Service();
		if ( ! $dry_run && empty( $assoc['yes'] ) ) {
			WP_CLI::confirm( 'push' === $input['direction'] ? 'Replace the chosen sections on the other site with the settings of this site?' : 'Replace the chosen sections of this site with the settings of the other site?' );
		}
		$result = $dry_run ? $service->preview( $input ) : $service->run( $input );
		if ( is_wp_error( $result ) ) {
			Cli_Helper::fail( $result );
		}
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( 'table' !== $format ) {
			WP_CLI::print_value( $result, [ 'format' => $format ] );
			return;
		}
		$rows = [];
		foreach ( $result['plan']['sections'] as $section ) {
			foreach ( $section['changes'] ?: [ [ 'label' => '-', 'before' => '', 'after' => '' ] ] as $change ) {
				$rows[] = [
					'section' => $section['label'],
					'status'  => $section['status'],
					'setting' => $change['label'],
					'before'  => $change['before'],
					'after'   => $change['after'],
				];
			}
		}
		if ( $rows ) {
			WP_CLI\Utils\format_items( 'table', $rows, [ 'section', 'status', 'setting', 'before', 'after' ] );
		}
		foreach ( $result['plan']['sections'] as $section ) {
			foreach ( $section['warnings'] as $warning ) {
				WP_CLI::warning( $section['label'] . ': ' . $warning );
			}
		}
		foreach ( $result['skipped'] as $skip ) {
			WP_CLI::warning( $skip['label'] . ': ' . $skip['reason'] );
		}
		foreach ( $result['conflicts'] as $conflict ) {
			WP_CLI::warning( $conflict['label'] . ': ' . $conflict['message'] . ( $conflict['overwritten'] ? ' Replaced (--overwrite-changed).' : ( $dry_run ? ' It will be skipped unless --overwrite-changed.' : ' Skipped; use --overwrite-changed to replace it.' ) ) );
		}
		foreach ( $result['plan']['warnings'] as $warning ) {
			WP_CLI::warning( $warning );
		}
		$media = $result['plan']['media'];
		if ( $media['added'] || $media['reused'] || $media['failed'] ) {
			WP_CLI::log( sprintf( 'Images: %d added, %d already there, %d not added.', $media['added'], $media['reused'], $media['failed'] ) );
		}
		if ( $dry_run ) {
			WP_CLI::success( 'Dry run finished. Nothing was changed.' );
			return;
		}
		$applied = 0;
		foreach ( $result['plan']['sections'] as $section ) {
			$applied += 'applied' === (string) ( $section['status'] ?? '' ) ? 1 : 0;
		}
		if ( ! $applied ) {
			// Every section was skipped (conflict, theme) or failed: not a success.
			WP_CLI::warning( sprintf( 'No section was replaced. Jobs Log: job %d.', (int) $result['job_id'] ) );
			WP_CLI::halt( 1 );
		}
		WP_CLI::success( sprintf( 'Site settings %1$s %2$s. Jobs Log: job %3$d.', 'push' === $result['direction'] ? 'pushed to' : 'pulled from', $result['site']['name'], (int) $result['job_id'] ) );
	}

	/**
	 * Find and replace a text in the database of this site, keeping serialized data valid.
	 *
	 * The same engine and the same numbers as Tools > Search & Replace. Serialized values,
	 * serialized objects (rewritten as text, no class is loaded) and JSON with escaped slashes
	 * stay valid. This plugin's own tables and settings (keys, tokens, encrypted passwords) are
	 * never changed. On a multisite network only the tables of the site given with --url are
	 * used; network tables need a super admin and --tables.
	 *
	 * ## OPTIONS
	 *
	 * <from>
	 * : Text to find, at least 3 characters (plain text, not a regular expression).
	 *
	 * <to>
	 * : Replacement (can be empty: "").
	 *
	 * [--tables=<tables>]
	 * : Comma-separated full table names. Default: all tables with this site's prefix.
	 *
	 * [--dry-run]
	 * : Only count: nothing is written.
	 *
	 * [--case-insensitive]
	 * : Ignore the case of ASCII letters (default: match case).
	 *
	 * [--include-guid]
	 * : Also change the guid column of posts (default: leave it, as WordPress recommends).
	 *
	 * [--confirm-site-url]
	 * : Allow a replacement that changes siteurl or home.
	 *
	 * [--include-key-columns]
	 * : Also change key columns: option_name, meta_key, user_login, user_pass and user_activation_key (default: leave them, a change there renames settings or removes roles).
	 *
	 * [--yes]
	 * : Replace without asking for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format of the table summary.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Count first
	 *     $ wp rsl-ie search-replace http://old.test https://new.test --dry-run --user=admin
	 *
	 *     # Then replace (the summary is also saved in Jobs Log)
	 *     $ wp rsl-ie search-replace http://old.test https://new.test --user=admin
	 *
	 * @subcommand search-replace
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function search_replace( $args, $assoc ) {
		Cli_Helper::require_admin();
		$service = new \RockStarLab\ImportExport\Service\Search_Replace_Service( 'cli' );
		$dry_run = ! empty( $assoc['dry-run'] );
		$input   = [
			'search'         => (string) ( $args[0] ?? '' ),
			'replace'        => (string) ( $args[1] ?? '' ),
			'tables'         => isset( $assoc['tables'] ) ? (string) $assoc['tables'] : null,
			'case_sensitive' => empty( $assoc['case-insensitive'] ),
			'skip_guid'      => empty( $assoc['include-guid'] ),
		];
		$request = $service->normalize( $input );
		if ( is_wp_error( $request ) ) {
			WP_CLI::error( $request->get_error_message() );
		}
		if ( ! $dry_run ) {
			if ( $service->touches_site_url( $request ) && empty( $assoc['confirm-site-url'] ) ) {
				WP_CLI::error( 'This replacement changes siteurl or home. Add --confirm-site-url to allow it.' );
			}
			WP_CLI::confirm( sprintf( 'Replace "%s" with "%s" in %d tables? This cannot be undone without a backup.', $request['search'], $request['replace'], count( $request['tables'] ) ), $assoc );
		}
		$progress = static function ( $out ) {
			WP_CLI::debug( sprintf( '%d%%: %d rows checked, %d matches', $out['progress'], $out['rows_checked'], $out['replacements'] ), 'rsl-ie' );
		};
		$out      = $service->run(
			$input,
			$dry_run,
			[
				'confirmed'           => true,
				'confirm_site_url'    => ! empty( $assoc['confirm-site-url'] ),
				'include_key_columns' => ! empty( $assoc['include-key-columns'] ),
				'source'              => 'cli',
			],
			$progress
		);
		if ( is_wp_error( $out ) ) {
			WP_CLI::error( $out->get_error_message() );
		}
		$rows = array_map(
			static function ( $t ) use ( $dry_run ) {
				return [
					'table'   => $t['table'],
					'rows'    => $t['rows'],
					'changed' => $dry_run ? $t['matched'] : $t['changed'],
					'matches' => $t['changes'],
					'notes'   => trim( $t['warning'] . ( $t['skipped'] ? ' ' . $t['skipped'] . ' values left unchanged.' : '' ) . ( $t['failed'] ? ' ' . $t['failed'] . ' rows not saved.' : '' ) ),
				];
			},
			$out['tables']
		);
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, [ 'table', 'rows', 'changed', 'matches', 'notes' ] );
		if ( 'completed' !== $out['status'] ) {
			WP_CLI::error( sprintf( 'Search & Replace %s after %d rows.', $out['status'], $out['rows_checked'] ) );
		}
		if ( $dry_run ) {
			WP_CLI::success( sprintf( 'Dry run: %d matches in %d rows would be replaced (%d rows checked). Nothing was changed.', $out['replacements'], $out['rows_matched'], $out['rows_checked'] ) );
			return;
		}
		WP_CLI::success( sprintf( 'Replaced %d matches in %d rows (%d rows checked). Jobs Log: job #%d.', $out['replacements'], $out['rows_changed'], $out['rows_checked'], $out['job_id'] ) );
	}

	/**
	 * List the abilities of the plugin (the same ones AI agents use).
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Only abilities whose name or description contains this text.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rsl-ie abilities --search=trigger --user=admin
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function abilities( $args, $assoc ) {
		Cli_Helper::require_admin();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			WP_CLI::error( 'The WordPress Abilities API is not available on this site.' );
		}
		$search = strtolower( (string) ( $assoc['search'] ?? '' ) );
		$rows   = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 !== strpos( $name, 'rsl-ie/' ) && 0 !== strpos( $name, 'rsl-ie-pro/' ) ) {
				continue;
			}
			$text = (string) $ability->get_description();
			if ( '' !== $search && false === strpos( strtolower( $name . ' ' . $text ), $search ) ) {
				continue;
			}
			$rows[] = array(
				'name'        => $name,
				'description' => 'table' === ( $assoc['format'] ?? 'table' ) ? wp_html_excerpt( $text, 90, '...' ) : $text,
			);
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'name', 'description' ) );
	}

	/**
	 * Run one ability with JSON input and print its JSON result.
	 *
	 * The name can be short (job-list) or full (rsl-ie/job-list, rsl-ie-pro/...).
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Ability name.
	 *
	 * [<input>]
	 * : Input as JSON, @file.json or - for STDIN. Defaults to {}.
	 *
	 * [--help-schema]
	 * : Print the description and the input and output schema instead of running it.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rsl-ie ability job-list '{"limit":3}' --user=admin
	 *     $ wp rsl-ie ability trigger-create @trigger.json --user=admin
	 *     $ wp rsl-ie ability export-start --help-schema --user=admin
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function ability( $args, $assoc ) {
		Cli_Helper::require_admin();
		$ability = Cli_Helper::find_ability( $args[0] );
		if ( ! $ability ) {
			WP_CLI::error( sprintf( 'Unknown ability "%s". See: wp rsl-ie abilities', $args[0] ) );
		}
		$format = $assoc['format'] ?? 'json';
		if ( ! empty( $assoc['help-schema'] ) ) {
			$result = array(
				'name'          => $ability->get_name(),
				'description'   => $ability->get_description(),
				'input_schema'  => $ability->get_input_schema(),
				'output_schema' => $ability->get_output_schema(),
			);
		} else {
			$input  = isset( $args[1] ) ? Cli_Helper::json_arg( $args[1], 'input' ) : array();
			$result = Cli_Helper::call( $ability->get_name(), $input );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			return;
		}
		WP_CLI::print_value( $result, array( 'format' => $format ) );
	}

	/**
	 * Readable label for a template column.
	 *
	 * @param mixed $column Column entry.
	 * @return string
	 */
	private static function label( $column ) {
		return is_array( $column ) ? (string) ( $column['source_field'] ?? $column['column'] ?? wp_json_encode( $column ) ) : (string) $column;
	}
}
