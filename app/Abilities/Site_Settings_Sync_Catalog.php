<?php
/**
 * Site settings Content Sync ability contracts (T-067).
 *
 * @package RockStarLab\ImportExport\Abilities
 */

namespace RockStarLab\ImportExport\Abilities;

use RockStarLab\ImportExport\Service\Site_Settings_Service;

defined( 'ABSPATH' ) || exit;

/** Preview and run a push or pull of site settings with a connected site. */
class Site_Settings_Sync_Catalog {
	/**
	 * Return contracts.
	 *
	 * @return array
	 */
	public static function definitions() {
		$s        = Workflow_Schemas::string();
		$b        = [ 'type' => 'boolean' ];
		$n        = Workflow_Schemas::integer();
		$base     = Site_Settings_Catalog::definitions();
		$plan     = $base['site-settings-import']['output'];
		$file     = $base['site-settings-preview']['output']['properties']['file'];
		$sections = Workflow_Schemas::items( Workflow_Schemas::string( Site_Settings_Service::SECTIONS ), 7 );
		$input    = [
			'site_id'   => Workflow_Schemas::integer( 1 ),
			'direction' => Workflow_Schemas::string( [ 'push', 'pull' ] ),
			'sections'  => $sections,
		];
		$output   = Workflow_Schemas::object(
			[
				'direction' => Workflow_Schemas::string( [ 'push', 'pull' ] ),
				'site'      => Workflow_Schemas::object(
					[
						'id'   => $n,
						'name' => $s,
						'url'  => $s,
					],
					[ 'id', 'name', 'url' ]
				),
				'job_id'    => $n,
				'dry_run'   => $b,
				'target'    => $s,
				'plan'      => $plan,
				'file'      => [
					'oneOf' => [
						[ 'type' => 'null' ],
						$file,
					],
				],
				'skipped'   => Workflow_Schemas::items(
					Workflow_Schemas::object(
						[
							'key'    => $s,
							'label'  => $s,
							'reason' => $s,
						],
						[ 'key', 'label', 'reason' ]
					),
					7
				),
				'conflicts' => Workflow_Schemas::items(
					Workflow_Schemas::object(
						[
							'key'         => $s,
							'label'       => $s,
							'synced_at'   => $s,
							'overwritten' => $b,
							'message'     => $s,
						],
						[ 'key', 'label', 'synced_at', 'overwritten', 'message' ]
					),
					7
				),
			],
			[ 'direction', 'site', 'job_id', 'dry_run', 'target', 'plan', 'file', 'skipped', 'conflicts' ]
		);
		return [
			'site-settings-sync-preview' => [
				'label'       => 'Site Settings Sync Preview',
				'description' => 'Content Sync of site settings, preview only: what a push (this site → connected site site_id) or pull (connected site → this site) would replace on the receiving site, section by section (widgets, customizer, custom_css, menu_locations, site_identity, reading, permalinks; default all), with "before → after" lines, warnings and the sections left out. Nothing is written on either site. Theme sections (customizer, custom_css, menu_locations) are left out with a reason when the two sites use different themes. conflicts lists sections changed on the receiving site after the last settings sync; site-settings-sync skips them unless overwrite_changed is true. Needs the plugin 2.3.25 or newer on the other site.',
				'input'       => Workflow_Schemas::object( $input, [ 'site_id', 'direction' ] ),
				'output'      => $output,
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
			'site-settings-sync'         => [
				'label'       => 'Site Settings Sync',
				'description' => 'Destructive: push (direction push) the site settings of this site to connected site site_id, or pull (direction pull) them from it. Each chosen section replaces the same section on the receiving site with the rules of site-settings-import: only the options of the sections are written, pages and menus are matched by slug, images are copied with the Content Sync media transport and linked again, the old site address is replaced. Sections changed on the receiving site after the last settings sync are skipped and listed in conflicts unless overwrite_changed is true. The connection must allow the direction (a receive-only connection refuses push). Writes a Jobs Log row (job_id) with a line per section. Needs manage_options and edit_theme_options here and for the user bound to the site key on the other site. Run site-settings-sync-preview first.',
				'input'       => Workflow_Schemas::object( $input + [ 'overwrite_changed' => $b ], [ 'site_id', 'direction' ] ),
				'output'      => $output,
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			],
		];
	}
}
