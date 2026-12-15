<?php
/**
 * Site settings file ability contracts (T-066).
 *
 * @package RockStarLab\ImportExport\Abilities
 */

namespace RockStarLab\ImportExport\Abilities;

use RockStarLab\ImportExport\Service\Site_Settings_Service;

defined( 'ABSPATH' ) || exit;

/** Export, preview and import of widgets, Customizer, Additional CSS, reading, permalinks and menu locations. */
class Site_Settings_Catalog {
	/**
	 * Return contracts.
	 *
	 * @return array
	 */
	public static function definitions() {
		$s        = Workflow_Schemas::string();
		$b        = [ 'type' => 'boolean' ];
		$n        = Workflow_Schemas::integer();
		$strings  = Workflow_Schemas::items( $s, 1000 );
		$sections = Workflow_Schemas::items( Workflow_Schemas::string( Site_Settings_Service::SECTIONS ), 7 );
		$file     = [
			'type'        => 'object',
			'description' => 'The settings object returned by site-settings-export (format rsl-ie-site-settings). Images are downloaded from their source URLs.',
		];
		$theme    = Workflow_Schemas::object(
			[
				'file'        => $s,
				'file_name'   => $s,
				'active'      => $s,
				'active_name' => $s,
				'match'       => $b,
				'installed'   => $b,
			],
			[ 'file', 'file_name', 'active', 'active_name', 'match', 'installed' ]
		);
		$result   = Workflow_Schemas::object(
			[
				'dry_run'  => $b,
				'sections' => Workflow_Schemas::items(
					Workflow_Schemas::object(
						[
							'key'      => $s,
							'label'    => $s,
							'status'   => Workflow_Schemas::string( [ 'planned', 'applied', 'skipped', 'failed' ] ),
							'changes'  => Workflow_Schemas::items(
								Workflow_Schemas::object(
									[
										'label'  => $s,
										'before' => $s,
										'after'  => $s,
									],
									[ 'label', 'before', 'after' ]
								),
								1000
							),
							'warnings' => $strings,
						],
						[ 'key', 'label', 'status', 'changes', 'warnings' ]
					),
					7
				),
				'unknown'  => $strings,
				'media'    => Workflow_Schemas::object(
					[
						'added'  => $n,
						'reused' => $n,
						'failed' => $n,
					],
					[ 'added', 'reused', 'failed' ]
				),
				'theme'    => $theme,
				'warnings' => $strings,
			],
			[ 'dry_run', 'sections', 'unknown', 'media', 'theme', 'warnings' ]
		);
		$inspect  = Workflow_Schemas::object(
			[
				'source'     => Workflow_Schemas::object(
					[
						'home_url'   => $s,
						'theme'      => $s,
						'theme_name' => $s,
					],
					[ 'home_url', 'theme', 'theme_name' ]
				),
				'created_at' => $s,
				'sections'   => Workflow_Schemas::items(
					Workflow_Schemas::object(
						[
							'key'     => $s,
							'label'   => $s,
							'summary' => $s,
							'current' => $s,
						],
						[ 'key', 'label', 'summary', 'current' ]
					),
					7
				),
				'theme'      => $theme,
				'unknown'    => $strings,
				'images'     => $n,
				'left_out'   => $strings,
			],
			[ 'source', 'created_at', 'sections', 'theme', 'unknown', 'images', 'left_out' ]
		);
		$choices  = [
			'sections'   => $sections,
			'theme_mods' => Workflow_Schemas::string( [ 'skip', 'store' ] ),
		];
		return [
			'site-settings-export'  => [
				'label'       => 'Site Settings Export',
				'description' => 'Read the site settings of this site (this subsite on multisite) as one object: widgets (all areas, inactive and block widgets included), Customizer settings (theme mods) of the active theme, Additional CSS, menu locations (menus by slug), site title/tagline/icon, reading (homepage and posts page by slug, posts per page, search engine visibility) and permalinks. Values whose key looks like a password, token, API key or license are left out (listed in left_out). Images are referenced by URL. Import the object on another site with site-settings-import. sections limits the sections (default all).',
				'input'       => Workflow_Schemas::object( [ 'sections' => $sections ] ),
				'output'      => Workflow_Schemas::object(
					[
						'settings' => [ 'type' => 'object' ],
						'images'   => $n,
						'left_out' => $strings,
					],
					[ 'settings', 'images', 'left_out' ]
				),
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
			'site-settings-preview' => [
				'label'       => 'Site Settings Preview',
				'description' => 'Check a site settings object without changing anything: what each section holds, what it replaces on this site, and a dry run with "before → after" lines per section, warnings (pages or menus not found by slug, images that cannot be added, code removed without unfiltered_html) and unknown keys that would be skipped. When the object comes from another theme, theme_mods decides what happens with the theme sections (Customizer, Additional CSS, menu locations): skip (default) or store them for that theme.',
				'input'       => Workflow_Schemas::object( [ 'settings' => $file ] + $choices, [ 'settings' ] ),
				'output'      => Workflow_Schemas::object(
					[
						'file' => $inspect,
						'plan' => $result,
					],
					[ 'file', 'plan' ]
				),
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
			'site-settings-import'  => [
				'label'       => 'Site Settings Import',
				'description' => 'Destructive: replace the chosen sections of this site (this subsite on multisite) with those of a site settings object. Widget areas are replaced (not added to), so importing twice gives the same result. Only the options of these sections are written; any other key (siteurl, active_plugins, users_can_register…) is skipped and listed in unknown. Widget HTML is cleaned by the widget itself (kses without unfiltered_html), CSS with markup is refused and needs edit_css, serialized strings are refused. Pages and menus are matched by slug, images are downloaded and added to the Media Library (reused on a second import), the old site address is replaced with this one. dry_run=true changes nothing. Needs manage_options (and edit_theme_options for theme sections).',
				'input'       => Workflow_Schemas::object( [ 'settings' => $file ] + $choices + [ 'dry_run' => $b ], [ 'settings' ] ),
				'output'      => $result,
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			],
		];
	}
}
