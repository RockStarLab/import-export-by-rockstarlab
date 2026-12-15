<?php
/**
 * Search & Replace ability contract: dry run only.
 *
 * A live replacement is not published as an ability: it is a destructive action over the
 * whole database and needs a person to confirm it (Tools > Search & Replace or WP-CLI).
 *
 * @package RockStarLab\ImportExport\Abilities
 */

namespace RockStarLab\ImportExport\Abilities;

defined( 'ABSPATH' ) || exit;

/** Closed schema for the Search & Replace dry run. */
class Search_Replace_Catalog {
	/**
	 * Return contracts.
	 *
	 * @return array
	 */
	public static function definitions() {
		$s       = Workflow_Schemas::string();
		$n       = Workflow_Schemas::integer();
		$b       = [ 'type' => 'boolean' ];
		$table   = Workflow_Schemas::object(
			[
				'table'    => $s,
				'rows'     => $n,
				'matched'  => $n,
				'changes'  => $n,
				'skipped'  => $n,
				'warning'  => $s,
				'done'     => $b,
				'estimate' => $n,
			],
			[ 'table', 'rows', 'matched', 'changes', 'done' ]
		);
		$example = Workflow_Schemas::object(
			[
				'table'  => $s,
				'column' => $s,
				'key'    => $s,
				'before' => $s,
				'after'  => $s,
				'length' => $n,
			],
			[ 'table', 'column', 'key', 'before', 'after' ]
		);
		return [
			'search-replace-preview' => [
				'label'       => 'Search Replace Preview',
				'description' => 'Dry run of a database search and replace on this site: counts, per table, the rows and matches that a replacement of search with replace would change, with up to 20 before/after examples. Nothing is written. Serialized values and JSON (escaped slashes) are counted the way the replacement would change them; this plugin\'s own tables and settings are never included. tables: full table names of this site (default: all tables with this site\'s prefix). A large database can need several calls: while status is "running", call again with the returned run_id only. The replacement itself is not available as an ability: a person runs it in Tools > Search & Replace or with wp rsl-ie search-replace.',
				'input'       => Workflow_Schemas::object(
					[
						'search'         => [
							'type'      => 'string',
							'minLength' => 3,
							'maxLength' => 2000,
						],
						'replace'        => [
							'type'      => 'string',
							'maxLength' => 2000,
						],
						'tables'         => Workflow_Schemas::items( $s, 1000 ),
						'case_sensitive' => $b,
						'skip_guid'      => $b,
						'run_id'         => $s,
					]
				),
				'output'      => Workflow_Schemas::object(
					[
						'run_id'       => $s,
						'status'       => Workflow_Schemas::string( [ 'running', 'completed', 'cancelled', 'failed' ] ),
						'search'       => $s,
						'replace'      => $s,
						'progress'     => $n,
						'rows_checked' => $n,
						'rows_matched' => $n,
						'replacements' => $n,
						'skipped'      => $n,
						'site_url'     => $b,
						'tables'       => Workflow_Schemas::items( $table, 1000 ),
						'examples'     => Workflow_Schemas::items( $example, 20 ),
					],
					[ 'run_id', 'status', 'rows_checked', 'rows_matched', 'replacements', 'tables', 'examples' ]
				),
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
		];
	}
}
