<?php
/**
 * Site settings file: widgets, Customizer, Additional CSS, reading, permalinks and menu locations.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Helper\Content_Sync_Replacer;
use RockStarLab\ImportExport\Helper\Fs;
use RockStarLab\ImportExport\Helper\Media_Download;
use RockStarLab\ImportExport\Helper\Media_Hash;
use RockStarLab\ImportExport\Helper\Upload_Subdir;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and applies the site settings file (Export / Import → Site settings).
 *
 * One service for the file and for Content Sync (T-067): build() returns the data, apply() writes it.
 *
 * The file is untrusted input. Only the options named in this class are written, and each one
 * only through its section: nothing in the file names an option, a class or code. Objects are
 * never created (the file is JSON; serialized strings are refused). Widget instances go through
 * the widget's own update() (core cleaning, kses without unfiltered_html), Additional CSS through
 * the Customizer check (no markup, edit_css), and everything else through sanitize_option().
 * Values whose key looks like a password, token, key or license are never written to the file.
 * Pages and menus are carried by slug, images by file (ZIP) or source URL, and are matched again
 * on the receiving site. A section is replaced whole: importing the same file twice gives the
 * same result as once.
 */
class Site_Settings_Service {
	/** File type marker. */
	const FORMAT = 'rsl-ie-site-settings';

	/** Format version this plugin writes and reads. */
	const VERSION = 1;

	/** Largest JSON file (and largest JSON inside a ZIP). */
	const MAX_JSON_BYTES = 5242880;

	/** Largest ZIP file. */
	const MAX_ZIP_BYTES = 31457280;

	/** Largest image inside a ZIP or downloaded. */
	const MAX_IMAGE_BYTES = 10485760;

	/** Most images in one file. */
	const MAX_IMAGES = 100;

	/** Most widgets in one file. */
	const MAX_WIDGETS = 500;

	/** Name of the JSON file inside the ZIP. */
	const JSON_NAME = 'site-settings.json';

	/** Sections, in the order they are written. */
	const SECTIONS = [ 'site_identity', 'reading', 'permalinks', 'customizer', 'menu_locations', 'custom_css', 'widgets' ];

	/** Sections that belong to one theme. */
	const THEME_SECTIONS = [ 'customizer', 'menu_locations', 'custom_css' ];

	/** Options of the reading section. */
	const READING_KEYS = [ 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'posts_per_rss', 'rss_use_excerpt', 'blog_public' ];

	/** Options of the permalinks section. */
	const PERMALINK_KEYS = [ 'permalink_structure', 'category_base', 'tag_base' ];

	/** Options of the site identity section. */
	const IDENTITY_KEYS = [ 'blogname', 'blogdescription', 'site_icon' ];

	/** Theme mods that other sections own (or WordPress keeps for itself). */
	const MOD_SKIP = [ 'nav_menu_locations', 'custom_css_post_id', 'sidebars_widgets' ];

	/** Names that are never accepted as theme mods (they are site options elsewhere). */
	const RESERVED = [ 'siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'active_plugins', 'template', 'stylesheet', 'db_version', 'wp_user_roles', 'cron', 'rewrite_rules', 'upload_path', 'upload_url_path', 'auth_key', 'secure_auth_key', 'logged_in_key', 'nonce_key' ];

	/** Image extensions accepted for settings images (SVG only cleaned, as in Content Sync: Sync_SVG). */
	const IMAGE_TYPES = [ 'jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'ico', 'bmp', 'svg' ];

	/** Attachment meta with the md5 of the source URL, so a second import reuses the image. */
	const SOURCE_META = '_rsl_ie_site_settings_source';

	/**
	 * Images collected while building a file: source attachment ID or URL => entry.
	 *
	 * @var array
	 */
	private $media = [];

	/**
	 * Local paths of collected images, by ref.
	 *
	 * @var array
	 */
	private $paths = [];

	/**
	 * Keys left out of the file because they look like secrets.
	 *
	 * @var string[]
	 */
	private $secret_keys = [];

	/**
	 * Notes of one apply (warnings shown in the result).
	 *
	 * @var string[]
	 */
	private $warnings = [];

	/**
	 * Section being built (images remember which sections use them).
	 *
	 * @var string
	 */
	private $section = '';

	/*
	 * ---------------------------------------------------------------------
	 * Sections
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Section labels.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		return [
			'widgets'        => __( 'Widgets', 'import-export-by-rockstarlab' ),
			'customizer'     => __( 'Customizer settings of the theme', 'import-export-by-rockstarlab' ),
			'custom_css'     => __( 'Additional CSS', 'import-export-by-rockstarlab' ),
			'site_identity'  => __( 'Site title, tagline and site icon', 'import-export-by-rockstarlab' ),
			'reading'        => __( 'Reading', 'import-export-by-rockstarlab' ),
			'permalinks'     => __( 'Permalinks', 'import-export-by-rockstarlab' ),
			'menu_locations' => __( 'Menu locations', 'import-export-by-rockstarlab' ),
		];
	}

	/**
	 * Sections in screen order.
	 *
	 * @return string[]
	 */
	public static function screen_order() {
		return [ 'widgets', 'customizer', 'custom_css', 'menu_locations', 'site_identity', 'reading', 'permalinks' ];
	}

	/**
	 * What each section holds on this site now (for the export screen).
	 *
	 * @return array<string,string>
	 */
	public function current_summary() {
		$widgets = 0;
		$areas   = 0;
		foreach ( (array) get_option( 'sidebars_widgets', [] ) as $sidebar => $ids ) {
			if ( 'array_version' === $sidebar || ! is_array( $ids ) ) {
				continue;
			}
			++$areas;
			$widgets += count( $ids );
		}
		$mods      = array_filter( array_diff_key( (array) get_theme_mods(), array_flip( self::MOD_SKIP ) ), 'is_string', ARRAY_FILTER_USE_KEY );
		$locations = array_filter( (array) get_nav_menu_locations() );
		$theme     = wp_get_theme();
		return [
			/* translators: 1: number of widgets, 2: number of widget areas. */
			'widgets'        => sprintf( __( '%1$d widgets in %2$d areas, including inactive widgets', 'import-export-by-rockstarlab' ), $widgets, $areas ),
			/* translators: 1: number of settings, 2: theme name. */
			'customizer'     => sprintf( __( '%1$d settings of the theme %2$s (logo, colors, header, footer and other theme options)', 'import-export-by-rockstarlab' ), count( $mods ), $theme->get( 'Name' ) ),
			/* translators: %d: number of characters. */
			'custom_css'     => sprintf( __( '%d characters', 'import-export-by-rockstarlab' ), strlen( (string) wp_get_custom_css() ) ),
			/* translators: %d: number of menu locations. */
			'menu_locations' => sprintf( __( '%d menu locations with a menu (menus are matched by slug; the menus themselves are moved with the Menus content type)', 'import-export-by-rockstarlab' ), count( $locations ) ),
			'site_identity'  => (string) get_option( 'blogname' ),
			'reading'        => __( 'Homepage, posts page, posts per page, search engine visibility', 'import-export-by-rockstarlab' ),
			'permalinks'     => (string) get_option( 'permalink_structure' ) ?: __( 'Plain', 'import-export-by-rockstarlab' ),
		];
	}

	/*
	 * ---------------------------------------------------------------------
	 * Abilities (site-settings-export, site-settings-preview, site-settings-import)
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Run an ability.
	 *
	 * @param string $name  Ability name without namespace.
	 * @param array  $input Input (checked against the schema by core).
	 * @return array|\WP_Error
	 */
	public function execute( $name, array $input ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$sections = isset( $input['sections'] ) && is_array( $input['sections'] ) ? array_map( 'strval', $input['sections'] ) : [];
		if ( 'site-settings-export' === $name ) {
			$data = $this->build( $sections );
			return is_wp_error( $data ) ? $data : [
				'settings' => $data,
				'images'   => count( $data['media'] ),
				'left_out' => array_values( (array) ( $data['left_out'] ?? [] ) ),
			];
		}
		$settings = isset( $input['settings'] ) ? json_decode( (string) wp_json_encode( $input['settings'] ), true ) : null;
		if ( strlen( (string) wp_json_encode( $settings ) ) > self::MAX_JSON_BYTES ) {
			return self::too_large();
		}
		$data = $this->check_data( $settings );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$choices = [
			'sections'   => $sections,
			'theme_mods' => (string) ( $input['theme_mods'] ?? 'skip' ),
			'dry_run'    => 'site-settings-preview' === $name || ! empty( $input['dry_run'] ),
		];
		$plan    = $this->apply( [ 'data' => $data ], $choices );
		if ( 'site-settings-preview' !== $name || is_wp_error( $plan ) ) {
			return $plan;
		}
		return [
			'file' => $this->inspect( $data ),
			'plan' => $plan,
		];
	}

	/*
	 * ---------------------------------------------------------------------
	 * Export
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The settings of this site (this subsite on multisite) as file data.
	 *
	 * @param string[] $sections Sections to include (empty: all).
	 * @return array|\WP_Error File data; image paths are in paths().
	 */
	public function build( array $sections = [] ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$sections = $sections ? array_values( array_intersect( self::SECTIONS, $sections ) ) : self::SECTIONS;
		if ( ! $sections ) {
			return new \WP_Error( 'rsl_ie_site_settings_no_sections', __( 'Choose at least one section.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$this->media       = [];
		$this->paths       = [];
		$this->secret_keys = [];
		$theme             = wp_get_theme();
		$data              = [
			'format'         => self::FORMAT,
			'format_version' => self::VERSION,
			'created_at'     => gmdate( 'c' ),
			'source'         => [
				'home_url'       => home_url( '/' ),
				'site_url'       => site_url( '/' ),
				'uploads_url'    => (string) ( wp_get_upload_dir()['baseurl'] ?? '' ),
				'plugin_version' => defined( 'RSL_IE_VERSION' ) ? RSL_IE_VERSION : '',
				'theme'          => get_stylesheet(),
				'theme_name'     => (string) $theme->get( 'Name' ),
				'template'       => get_template(),
				'multisite'      => is_multisite(),
			],
			'sections'       => [],
		];
		foreach ( $sections as $section ) {
			$this->section                = $section;
			$data['sections'][ $section ] = $this->{'export_' . $section}();
		}
		$data['media'] = array_values( $this->media );
		if ( $this->secret_keys ) {
			$data['left_out'] = array_values( array_unique( $this->secret_keys ) );
		}
		return $data;
	}

	/**
	 * Local paths of the images of the last build(), by ref.
	 *
	 * @return array<string,string>
	 */
	public function paths() {
		return $this->paths;
	}

	/**
	 * Write the settings file to a temporary file: JSON, or ZIP with the images.
	 *
	 * @param string[] $sections    Sections.
	 * @param bool     $with_images Put the images into a ZIP.
	 * @return array{path:string,filename:string,mime:string}|\WP_Error
	 */
	public function export_file( array $sections, $with_images ) {
		$data = $this->build( $sections );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$base = 'site-settings-' . ( '' !== $host ? $host . '-' : '' ) . wp_date( 'Y-m-d' );
		Fs::require_admin_include( 'file.php' );
		$tmp = wp_tempnam( $base );
		if ( ! $tmp ) {
			return new \WP_Error( 'rsl_ie_site_settings_temp', __( 'Could not create a temporary file.', 'import-export-by-rockstarlab' ), [ 'status' => 500 ] );
		}
		$images = $with_images && $data['media'] && class_exists( '\ZipArchive' );
		if ( $images ) {
			$used = [];
			foreach ( $data['media'] as $i => $entry ) {
				$path = $this->paths[ $entry['ref'] ] ?? '';
				if ( '' === $path || ! is_file( $path ) || filesize( $path ) > self::MAX_IMAGE_BYTES ) {
					continue;
				}
				$name = $entry['ref'] . '-' . sanitize_file_name( wp_basename( $path ) );
				$name = preg_replace( '/[^A-Za-z0-9._-]/', '', $name );
				if ( isset( $used[ $name ] ) ) {
					continue;
				}
				$used[ $name ]               = $path;
				$data['media'][ $i ]['file'] = 'images/' . $name;
			}
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $tmp, \ZipArchive::OVERWRITE ) ) {
				wp_delete_file( $tmp );
				return new \WP_Error( 'rsl_ie_site_settings_zip', __( 'Could not create the ZIP file.', 'import-export-by-rockstarlab' ), [ 'status' => 500 ] );
			}
			$zip->addFromString( self::JSON_NAME, (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			foreach ( $used as $name => $path ) {
				$zip->addFile( $path, 'images/' . $name );
			}
			$zip->close();
			return [
				'path'     => $tmp,
				'filename' => $base . '.zip',
				'mime'     => 'application/zip',
			];
		}
		file_put_contents( $tmp, (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary file of this request.
		return [
			'path'     => $tmp,
			'filename' => $base . '.json',
			'mime'     => 'application/json',
		];
	}

	/**
	 * Widgets of every area, inactive widgets included.
	 *
	 * @return array
	 */
	private function export_widgets() {
		global $wp_registered_sidebars;
		$out   = [];
		$count = 0;
		foreach ( (array) get_option( 'sidebars_widgets', [] ) as $sidebar => $ids ) {
			if ( 'array_version' === $sidebar || ! is_array( $ids ) ) {
				continue;
			}
			$widgets = [];
			foreach ( $ids as $widget_id ) {
				$parsed = self::parse_widget_id( $widget_id );
				if ( ! $parsed || $count >= self::MAX_WIDGETS ) {
					continue;
				}
				$all      = get_option( 'widget_' . $parsed[0], [] );
				$instance = is_array( $all ) && isset( $all[ $parsed[1] ] ) && is_array( $all[ $parsed[1] ] ) ? $all[ $parsed[1] ] : null;
				if ( null === $instance ) {
					continue;
				}
				$instance = $this->without_secrets( $instance, $parsed[0] );
				$item     = [
					'id_base'  => $parsed[0],
					'settings' => $instance,
				];
				if ( 'nav_menu' === $parsed[0] && ! empty( $instance['nav_menu'] ) ) {
					$menu = wp_get_nav_menu_object( (int) $instance['nav_menu'] );
					if ( $menu ) {
						$item['menu'] = [
							'slug' => $menu->slug,
							'name' => $menu->name,
						];
					}
				}
				$this->collect_widget_media( $parsed[0], $instance );
				$widgets[] = $item;
				++$count;
			}
			$out[ $sidebar ] = [
				'name'    => 'wp_inactive_widgets' === $sidebar ? __( 'Inactive widgets', 'import-export-by-rockstarlab' ) : (string) ( $wp_registered_sidebars[ $sidebar ]['name'] ?? $sidebar ),
				'widgets' => $widgets,
			];
		}
		return [ 'sidebars' => $out ];
	}

	/**
	 * Theme mods of the active theme.
	 *
	 * @return array
	 */
	private function export_customizer() {
		$mods = [];
		foreach ( self::shown_mods( (array) get_theme_mods() ) as $key => $value ) {
			if ( ! is_string( $key ) || in_array( $key, self::MOD_SKIP, true ) || in_array( strtolower( $key ), self::RESERVED, true ) ) {
				continue;
			}
			if ( self::secret_key( $key ) || self::has_object( $value ) ) {
				$this->secret_keys[] = 'customizer.' . $key;
				continue;
			}
			$mods[ $key ] = $this->without_secrets( $value, 'customizer.' . $key );
		}
		$this->collect_media_ids( $mods );
		$this->collect_urls( $mods );
		return [
			'theme'      => get_stylesheet(),
			'theme_name' => (string) wp_get_theme()->get( 'Name' ),
			'mods'       => $mods,
		];
	}

	/**
	 * Theme mods of the active theme with the logo the site really shows.
	 *
	 * Core keeps the logo in the option `site_logo` as well (Customizer and the Site Logo block
	 * write both) and `get_theme_mod( 'custom_logo' )` returns `site_logo` when it is set, so
	 * the raw `custom_logo` theme mod can be an old value.
	 *
	 * @param array $mods Raw theme mods of the active theme.
	 * @return array
	 */
	private static function shown_mods( array $mods ) {
		$site_logo = get_option( 'site_logo' );
		if ( false === $site_logo ) {
			return $mods;
		}
		if ( (int) $site_logo > 0 ) {
			$mods['custom_logo'] = (int) $site_logo;
		} else {
			unset( $mods['custom_logo'] );
		}
		return $mods;
	}

	/**
	 * Keep the core option `site_logo` in step with the `custom_logo` theme mod just written for
	 * the active theme, as `set_theme_mod()` / `remove_theme_mod()` do: otherwise the site keeps
	 * showing its old logo.
	 *
	 * @param array $mods Theme mods written.
	 * @return void
	 */
	private static function sync_site_logo( array $mods ) {
		$logo = isset( $mods['custom_logo'] ) ? (int) $mods['custom_logo'] : 0;
		if ( $logo > 0 ) {
			if ( (int) get_option( 'site_logo' ) !== $logo ) {
				update_option( 'site_logo', $logo );
			}
		} elseif ( false !== get_option( 'site_logo' ) ) {
			// Core then removes the custom_logo theme mod too (_delete_custom_logo_on_remove_site_logo).
			delete_option( 'site_logo' );
		}
	}

	/**
	 * Additional CSS of the active theme.
	 *
	 * @return array
	 */
	private function export_custom_css() {
		$css = (string) wp_get_custom_css( get_stylesheet() );
		$this->collect_urls( $css );
		return [
			'theme' => get_stylesheet(),
			'css'   => $css,
		];
	}

	/**
	 * Title, tagline and site icon.
	 *
	 * @return array
	 */
	private function export_site_identity() {
		$icon = (int) get_option( 'site_icon' );
		if ( $icon ) {
			$this->add_attachment( $icon );
		}
		return [
			'blogname'        => (string) get_option( 'blogname' ),
			'blogdescription' => (string) get_option( 'blogdescription' ),
			'site_icon'       => $icon,
		];
	}

	/**
	 * Reading settings; pages by slug.
	 *
	 * @return array
	 */
	private function export_reading() {
		$out = [];
		foreach ( self::READING_KEYS as $key ) {
			$value = get_option( $key );
			if ( in_array( $key, [ 'page_on_front', 'page_for_posts' ], true ) ) {
				$page        = (int) $value ? get_post( (int) $value ) : null;
				$out[ $key ] = $page && 'page' === $page->post_type ? [
					'slug'  => $page->post_name,
					'path'  => get_page_uri( $page ),
					'title' => $page->post_title,
				] : null;
				continue;
			}
			$out[ $key ] = 'show_on_front' === $key ? (string) $value : (int) $value;
		}
		return $out;
	}

	/**
	 * Permalink structure and the category and tag bases.
	 *
	 * @return array
	 */
	private function export_permalinks() {
		$out = [];
		foreach ( self::PERMALINK_KEYS as $key ) {
			$out[ $key ] = (string) get_option( $key );
		}
		return $out;
	}

	/**
	 * Menu locations of the active theme; menus by slug.
	 *
	 * @return array
	 */
	private function export_menu_locations() {
		$registered = get_registered_nav_menus();
		$locations  = [];
		foreach ( (array) get_nav_menu_locations() as $location => $menu_id ) {
			$menu = (int) $menu_id ? wp_get_nav_menu_object( (int) $menu_id ) : false;
			if ( ! $menu || ! is_string( $location ) ) {
				continue;
			}
			$locations[ $location ] = [
				'slug'  => $menu->slug,
				'name'  => $menu->name,
				'label' => (string) ( $registered[ $location ] ?? $location ),
			];
		}
		return [
			'theme'     => get_stylesheet(),
			'locations' => $locations,
		];
	}

	/**
	 * Collect the images a widget uses.
	 *
	 * @param string $id_base  Widget type.
	 * @param array  $instance Settings.
	 */
	private function collect_widget_media( $id_base, array $instance ) {
		if ( ! empty( $instance['attachment_id'] ) && 0 === strpos( $id_base, 'media_' ) ) {
			$this->add_attachment( (int) $instance['attachment_id'] );
		}
		if ( 'media_gallery' === $id_base && ! empty( $instance['ids'] ) && is_array( $instance['ids'] ) ) {
			foreach ( $instance['ids'] as $id ) {
				$this->add_attachment( (int) $id );
			}
		}
		$this->collect_urls( $instance );
		array_walk_recursive(
			$instance,
			function ( $value ) {
				if ( is_string( $value ) && preg_match_all( '/"id":(\d+)|wp-image-(\d+)/', $value, $m ) ) {
					foreach ( array_filter( array_merge( $m[1], $m[2] ) ) as $id ) {
						$this->add_attachment( (int) $id );
					}
				}
			}
		);
	}

	/**
	 * Collect attachment IDs held in image-like keys (custom_logo, background_image.attachment_id).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Depth.
	 */
	private function collect_media_ids( $value, $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > 40 ) {
			return;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::image_key( $key ) && is_numeric( $item ) && (int) $item > 0 ) {
				$this->add_attachment( (int) $item );
			} elseif ( is_string( $key ) && self::image_key( $key ) && is_array( $item ) ) {
				// Responsive values: {"desktop": 12, "mobile": 14}.
				foreach ( $item as $sub ) {
					if ( is_numeric( $sub ) && (int) $sub > 0 ) {
						$this->add_attachment( (int) $sub );
					}
				}
				$this->collect_media_ids( $item, $depth + 1 );
			} elseif ( is_array( $item ) ) {
				$this->collect_media_ids( $item, $depth + 1 );
			}
		}
	}

	/**
	 * Collect images of this site's uploads folder named by URL in strings.
	 *
	 * @param mixed $value Value.
	 */
	private function collect_urls( $value ) {
		$base = (string) ( wp_get_upload_dir()['baseurl'] ?? '' );
		$host = preg_replace( '#^https?:#i', '', $base );
		if ( '' === $host ) {
			return;
		}
		$walk = function ( $text ) use ( $host ) {
			if ( ! is_string( $text ) || false === strpos( $text, $host ) ) {
				return;
			}
			if ( preg_match_all( '#(?:https?:)?' . preg_quote( $host, '#' ) . '/[^\s"\'()<>\\\\]+\.(?:' . implode( '|', self::IMAGE_TYPES ) . ')#i', $text, $m ) ) {
				foreach ( array_unique( $m[0] ) as $url ) {
					$url = 0 === strpos( $url, '//' ) ? set_url_scheme( 'http:' . $url ) : $url;
					$id  = attachment_url_to_postid( preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $url ) );
					if ( $id ) {
						$this->add_attachment( $id );
					}
				}
			}
		};
		if ( is_array( $value ) ) {
			array_walk_recursive( $value, $walk );
		} else {
			$walk( $value );
		}
	}

	/**
	 * Add an image attachment of this site to the file.
	 *
	 * @param int $id Attachment ID.
	 */
	private function add_attachment( $id ) {
		$id = (int) $id;
		if ( isset( $this->media[ $id ] ) ) {
			$this->media[ $id ]['sections'] = array_values( array_unique( array_merge( $this->media[ $id ]['sections'], [ $this->section ] ) ) );
			return;
		}
		if ( $id < 1 || count( $this->media ) >= self::MAX_IMAGES || 'attachment' !== get_post_type( $id ) ) {
			return;
		}
		$url  = (string) wp_get_attachment_url( $id );
		$path = (string) get_attached_file( $id );
		$ext  = strtolower( (string) pathinfo( $url, PATHINFO_EXTENSION ) );
		if ( '' === $url || ! in_array( $ext, self::IMAGE_TYPES, true ) ) {
			return;
		}
		$urls = [ $url ];
		$meta = wp_get_attachment_metadata( $id );
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size => $info ) {
			$src = wp_get_attachment_image_src( $id, $size );
			if ( $src && ! empty( $src[0] ) ) {
				$urls[] = $src[0];
			}
		}
		$ref               = 'm' . ( count( $this->media ) + 1 );
		$this->media[ $id ] = [
			'ref'    => $ref,
			'id'     => $id,
			'url'    => $url,
			'urls'   => array_values( array_unique( $urls ) ),
			'title'  => get_the_title( $id ),
			'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'subdir'   => Upload_Subdir::of_attachment( $id ),
			'sections' => [ $this->section ],
		];
		if ( '' !== $path && is_file( $path ) ) {
			$this->paths[ $ref ] = $path;
		}
	}

	/**
	 * Leave out keys that look like secrets, recursively.
	 *
	 * @param mixed  $value Value.
	 * @param string $where Name for the note.
	 * @param int    $depth Depth.
	 * @return mixed
	 */
	private function without_secrets( $value, $where, $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > 40 ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::secret_key( $key ) ) {
				$this->secret_keys[] = $where . '.' . $key;
				unset( $value[ $key ] );
				continue;
			}
			if ( is_object( $item ) ) {
				unset( $value[ $key ] );
				continue;
			}
			$value[ $key ] = $this->without_secrets( $item, $where, $depth + 1 );
		}
		return $value;
	}

	/**
	 * Put back this site's values that an export never carries (secret keys, PHP objects),
	 * recursively, so applying settings does not delete them.
	 *
	 * @param mixed    $incoming Value about to be written.
	 * @param mixed    $current  Value this site has now.
	 * @param string[] $kept     Names of the values put back.
	 * @param string   $where    Name for the note.
	 * @param int      $depth    Depth.
	 * @return mixed
	 */
	private static function keep_secrets( $incoming, $current, array &$kept, $where, $depth = 0 ) {
		if ( $depth > 40 || ! is_array( $incoming ) || ! is_array( $current ) ) {
			return $incoming;
		}
		foreach ( $current as $key => $value ) {
			if ( ! array_key_exists( $key, $incoming ) ) {
				if ( ( is_string( $key ) && self::secret_key( $key ) ) || is_object( $value ) ) {
					$incoming[ $key ] = $value;
					$kept[]           = $where . '.' . $key;
				}
				continue;
			}
			if ( is_array( $value ) && is_array( $incoming[ $key ] ) ) {
				$incoming[ $key ] = self::keep_secrets( $incoming[ $key ], $value, $kept, $where . '.' . $key, $depth + 1 );
			}
		}
		return $incoming;
	}

	/**
	 * Whether a key names a secret (password, token, key, license...).
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function secret_key( $key ) {
		return (bool) preg_match( '/(pass(word|wd)?|secret|token|api[_-]?key|apikey|licen[cs]e|private[_-]?key|(^|[_-])auth([_-]|$)|authorization|oauth|client[_-]?id|access[_-]?key|(^|[_-])key$|credential|(^|[_-])api$|webhook|smtp|bearer)/i', (string) $key );
	}

	/**
	 * Whether a key holds an image (custom_logo, background_image, header_image...).
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	private static function image_key( $key ) {
		return 'attachment_id' === $key || (bool) preg_match( '/(^|_)(logo|image|icon|img|background|bg|favicon|photo|avatar)(_id)?$/i', $key );
	}

	/**
	 * Whether a value holds a PHP object.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function has_object( $value ) {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_object( $item ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Split a widget ID into type and number.
	 *
	 * @param mixed $widget_id Widget ID such as text-3.
	 * @return array{0:string,1:int}|null
	 */
	private static function parse_widget_id( $widget_id ) {
		return is_string( $widget_id ) && preg_match( '/^([a-z0-9_-]+)-(\d+)$/i', $widget_id, $m ) ? [ $m[1], (int) $m[2] ] : null;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Read a file
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Read an uploaded settings file (JSON, or ZIP with site-settings.json and images/).
	 *
	 * Images of a ZIP are copied to temporary files; call cleanup() with the result when done.
	 *
	 * @param string $path        Local file.
	 * @param bool   $with_images Copy the images of a ZIP (false: only the JSON, for the preview).
	 * @return array{data:array,files:array}|\WP_Error
	 */
	public function read_file( $path, $with_images = true ) {
		$size = is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( $size < 1 ) {
			return new \WP_Error( 'rsl_ie_site_settings_empty', __( 'The file is empty. Choose a site settings file (.json or .zip) downloaded from Export → Site settings. Nothing was changed.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local temporary file.
		$magic  = $handle ? (string) fread( $handle, 4 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local temporary file.
		if ( $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local temporary file.
		}
		if ( "PK\x03\x04" === $magic ) {
			return $this->read_zip( $path, $size, $with_images );
		}
		if ( $size > self::MAX_JSON_BYTES ) {
			return self::too_large();
		}
		$data = $this->parse( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary file.
		return is_wp_error( $data ) ? $data : [
			'data'  => $data,
			'files' => [],
		];
	}

	/**
	 * Error for a file over the limit.
	 *
	 * @return \WP_Error
	 */
	public static function too_large() {
		return new \WP_Error(
			'rsl_ie_site_settings_too_large',
			/* translators: 1: size such as 5 MB, 2: size such as 30 MB. */
			sprintf( __( 'The file is too large. A site settings file is at most %1$s (JSON) or %2$s (ZIP with images). Nothing was changed.', 'import-export-by-rockstarlab' ), size_format( self::MAX_JSON_BYTES ), size_format( self::MAX_ZIP_BYTES ) ),
			[ 'status' => 413 ]
		);
	}

	/**
	 * Read a ZIP.
	 *
	 * @param string $path        Local file.
	 * @param int    $size        Size.
	 * @param bool   $with_images Copy the images to temporary files.
	 * @return array|\WP_Error
	 */
	private function read_zip( $path, $size, $with_images = true ) {
		if ( $size > self::MAX_ZIP_BYTES ) {
			return self::too_large();
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_zip', __( 'This server cannot open ZIP files (the PHP zip extension is missing). Export the settings without images (JSON).', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) || $zip->numFiles > self::MAX_IMAGES + 10 ) {
			return self::wrong_format();
		}
		$stat = $zip->statName( self::JSON_NAME );
		if ( ! $stat ) {
			$zip->close();
			return self::wrong_format();
		}
		if ( (int) $stat['size'] > self::MAX_JSON_BYTES ) {
			$zip->close();
			return self::too_large();
		}
		$data = $this->parse( (string) $zip->getFromName( self::JSON_NAME ) );
		if ( is_wp_error( $data ) ) {
			$zip->close();
			return $data;
		}
		$files = [];
		Fs::require_admin_include( 'file.php' );
		foreach ( $with_images ? $data['media'] : [] as $entry ) {
			$name = (string) ( $entry['file'] ?? '' );
			if ( ! preg_match( '#^images/[A-Za-z0-9._-]{1,180}$#', $name ) || ! in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), self::IMAGE_TYPES, true ) ) {
				continue;
			}
			$info = $zip->statName( $name );
			if ( ! $info || (int) $info['size'] > self::MAX_IMAGE_BYTES ) {
				continue;
			}
			$tmp = wp_tempnam( wp_basename( $name ) );
			if ( ! $tmp ) {
				continue;
			}
			file_put_contents( $tmp, (string) $zip->getFromName( $name ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary copy of a ZIP entry.
			$files[ $entry['ref'] ] = $tmp;
		}
		$zip->close();
		return [
			'data'  => $data,
			'files' => $files,
		];
	}

	/**
	 * Remove the temporary image files of read_file().
	 *
	 * @param array $read Result of read_file().
	 */
	public static function cleanup( $read ) {
		foreach ( (array) ( $read['files'] ?? [] ) as $tmp ) {
			if ( is_string( $tmp ) && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * Error for a file of another kind.
	 *
	 * @return \WP_Error
	 */
	private static function wrong_format() {
		return new \WP_Error( 'rsl_ie_site_settings_format', __( 'This is not a site settings file. Choose a .json or .zip file downloaded from Export → Site settings. Nothing was changed.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
	}

	/**
	 * Parse and check the JSON of a settings file.
	 *
	 * @param string $json File contents.
	 * @return array|\WP_Error
	 */
	public function parse( $json ) {
		$json = (string) $json;
		if ( '' === trim( $json ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_empty', __( 'The file is empty. Choose a site settings file (.json or .zip) downloaded from Export → Site settings. Nothing was changed.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		if ( strlen( $json ) > self::MAX_JSON_BYTES ) {
			return self::too_large();
		}
		$data = json_decode( $json, true, 64 );
		return $this->check_data( $data );
	}

	/**
	 * Check decoded file data (also used for ability input).
	 *
	 * @param mixed $data Decoded data.
	 * @return array|\WP_Error
	 */
	public function check_data( $data ) {
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) || ! isset( $data['sections'] ) || ! is_array( $data['sections'] ) ) {
			return self::wrong_format();
		}
		$version = $data['format_version'] ?? 0;
		if ( ! is_int( $version ) || $version < 1 ) {
			return self::wrong_format();
		}
		if ( $version > self::VERSION ) {
			$from = isset( $data['source']['plugin_version'] ) && is_string( $data['source']['plugin_version'] ) ? sanitize_text_field( $data['source']['plugin_version'] ) : '';
			return new \WP_Error(
				'rsl_ie_site_settings_newer',
				'' !== $from
					/* translators: %s: plugin version that made the file. */
					? sprintf( __( 'This file was made by a newer version of Import Export by RockStarLab (%s). Update the plugin on this site to version %s or later and try again. Nothing was changed.', 'import-export-by-rockstarlab' ), $from, $from )
					: __( 'This file was made by a newer version of Import Export by RockStarLab. Update the plugin on this site and try again. Nothing was changed.', 'import-export-by-rockstarlab' ),
				[ 'status' => 400 ]
			);
		}
		$data['source'] = isset( $data['source'] ) && is_array( $data['source'] ) ? $data['source'] : [];
		$media          = [];
		foreach ( array_slice( isset( $data['media'] ) && is_array( $data['media'] ) ? $data['media'] : [], 0, self::MAX_IMAGES ) as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['ref'] ) || ! is_string( $entry['ref'] ) || ! preg_match( '/^m\d{1,4}$/', $entry['ref'] ) ) {
				continue;
			}
			$media[ $entry['ref'] ] = [
				'ref'    => $entry['ref'],
				'id'     => isset( $entry['id'] ) && is_numeric( $entry['id'] ) ? (int) $entry['id'] : 0,
				'url'    => isset( $entry['url'] ) && is_string( $entry['url'] ) ? esc_url_raw( $entry['url'], [ 'http', 'https' ] ) : '',
				'urls'   => array_values( array_filter( array_map( static function ( $u ) {
					return is_string( $u ) ? esc_url_raw( $u, [ 'http', 'https' ] ) : '';
				}, isset( $entry['urls'] ) && is_array( $entry['urls'] ) ? array_slice( $entry['urls'], 0, 40 ) : [] ) ) ),
				'title'  => isset( $entry['title'] ) && is_string( $entry['title'] ) ? sanitize_text_field( $entry['title'] ) : '',
				'alt'    => isset( $entry['alt'] ) && is_string( $entry['alt'] ) ? sanitize_text_field( $entry['alt'] ) : '',
				'subdir' => Upload_Subdir::clean( $entry['subdir'] ?? '' ),
				'file'     => isset( $entry['file'] ) && is_string( $entry['file'] ) ? $entry['file'] : '',
				'sections' => isset( $entry['sections'] ) && is_array( $entry['sections'] ) ? array_values( array_intersect( self::SECTIONS, $entry['sections'] ) ) : [],
			];
		}
		$data['media'] = $media;
		return $data;
	}

	/**
	 * What the file holds, for the screen before the import.
	 *
	 * @param array $data Checked file data.
	 * @return array
	 */
	public function inspect( array $data ) {
		$sections = [];
		$labels   = self::labels();
		foreach ( self::screen_order() as $key ) {
			if ( ! isset( $data['sections'][ $key ] ) || ! is_array( $data['sections'][ $key ] ) ) {
				continue;
			}
			$sections[] = [
				'key'     => $key,
				'label'   => $labels[ $key ],
				'summary' => $this->file_summary( $key, $data['sections'][ $key ] ),
				'current' => $this->site_summary( $key ),
			];
		}
		$theme = $this->theme_info( $data );
		return [
			'source'   => [
				'home_url'   => esc_url_raw( (string) ( $data['source']['home_url'] ?? '' ) ),
				'theme'      => $theme['file'],
				'theme_name' => sanitize_text_field( (string) ( $data['source']['theme_name'] ?? $theme['file'] ) ),
			],
			'created_at' => sanitize_text_field( (string) ( $data['created_at'] ?? '' ) ),
			'sections'   => $sections,
			'theme'      => $theme,
			'unknown'    => $this->unknown_keys( $data ),
			'images'     => count( $data['media'] ),
			'left_out'   => array_slice( array_map( 'sanitize_text_field', array_filter( (array) ( $data['left_out'] ?? [] ), 'is_string' ) ), 0, 50 ),
		];
	}

	/**
	 * File theme and active theme.
	 *
	 * @param array $data File data.
	 * @return array{file:string,file_name:string,active:string,active_name:string,match:bool,installed:bool}
	 */
	private function theme_info( array $data ) {
		$file = '';
		foreach ( self::THEME_SECTIONS as $section ) {
			if ( isset( $data['sections'][ $section ]['theme'] ) && is_string( $data['sections'][ $section ]['theme'] ) ) {
				$file = $data['sections'][ $section ]['theme'];
				break;
			}
		}
		if ( '' === $file && isset( $data['source']['theme'] ) && is_string( $data['source']['theme'] ) ) {
			$file = $data['source']['theme'];
		}
		$file = self::valid_theme( $file ) ? $file : '';
		return [
			'file'        => $file,
			'file_name'   => sanitize_text_field( (string) ( $data['source']['theme_name'] ?? $file ) ),
			'active'      => get_stylesheet(),
			'active_name' => (string) wp_get_theme()->get( 'Name' ),
			'match'       => '' === $file || get_stylesheet() === $file,
			'installed'   => '' !== $file && wp_get_theme( $file )->exists(),
		];
	}

	/**
	 * Whether a theme folder name is acceptable as part of an option name.
	 *
	 * @param mixed $theme Theme folder name.
	 * @return bool
	 */
	private static function valid_theme( $theme ) {
		return is_string( $theme ) && (bool) preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $theme ) && false === strpos( $theme, '..' );
	}

	/**
	 * Names in the file that no section reads (skipped, never written).
	 *
	 * @param array $data File data.
	 * @return string[]
	 */
	private function unknown_keys( array $data ) {
		$unknown = [];
		foreach ( $data['sections'] as $section => $values ) {
			if ( ! in_array( $section, self::SECTIONS, true ) ) {
				$unknown[] = (string) $section;
				continue;
			}
			if ( ! is_array( $values ) ) {
				continue;
			}
			$known = [
				'widgets'        => [ 'sidebars' ],
				'customizer'     => [ 'theme', 'theme_name', 'mods' ],
				'custom_css'     => [ 'theme', 'css' ],
				'site_identity'  => self::IDENTITY_KEYS,
				'reading'        => self::READING_KEYS,
				'permalinks'     => self::PERMALINK_KEYS,
				'menu_locations' => [ 'theme', 'locations' ],
			][ $section ];
			foreach ( array_keys( $values ) as $key ) {
				if ( ! in_array( $key, $known, true ) ) {
					$unknown[] = $section . '.' . $key;
				}
			}
			if ( 'customizer' === $section && isset( $values['mods'] ) && is_array( $values['mods'] ) ) {
				foreach ( array_keys( $values['mods'] ) as $key ) {
					if ( ! is_string( $key ) || in_array( strtolower( $key ), self::RESERVED, true ) || in_array( $key, self::MOD_SKIP, true ) ) {
						$unknown[] = 'customizer.' . $key;
					}
				}
			}
		}
		return array_slice( array_map( static function ( $key ) {
			return sanitize_text_field( mb_substr( (string) $key, 0, 80 ) );
		}, $unknown ), 0, 200 );
	}

	/**
	 * Short text of a section in the file.
	 *
	 * @param string $key    Section.
	 * @param array  $values Section data.
	 * @return string
	 */
	private function file_summary( $key, array $values ) {
		switch ( $key ) {
			case 'widgets':
				$areas   = isset( $values['sidebars'] ) && is_array( $values['sidebars'] ) ? $values['sidebars'] : [];
				$widgets = 0;
				foreach ( $areas as $area ) {
					$widgets += is_array( $area ) && isset( $area['widgets'] ) && is_array( $area['widgets'] ) ? count( $area['widgets'] ) : 0;
				}
				/* translators: 1: number of widgets, 2: number of areas. */
				return sprintf( __( '%1$d widgets in %2$d areas', 'import-export-by-rockstarlab' ), $widgets, count( $areas ) );
			case 'customizer':
				/* translators: %d: number of settings. */
				return sprintf( __( '%d settings', 'import-export-by-rockstarlab' ), isset( $values['mods'] ) && is_array( $values['mods'] ) ? count( $values['mods'] ) : 0 );
			case 'custom_css':
				/* translators: %d: number of characters. */
				return sprintf( __( '%d characters', 'import-export-by-rockstarlab' ), strlen( is_string( $values['css'] ?? null ) ? $values['css'] : '' ) );
			case 'menu_locations':
				/* translators: %d: number of menu locations. */
				return sprintf( __( '%d menu locations', 'import-export-by-rockstarlab' ), isset( $values['locations'] ) && is_array( $values['locations'] ) ? count( $values['locations'] ) : 0 );
			case 'site_identity':
				return sanitize_text_field( (string) ( is_scalar( $values['blogname'] ?? '' ) ? $values['blogname'] ?? '' : '' ) );
			case 'reading':
				return 'page' === ( $values['show_on_front'] ?? '' ) ? __( 'A static page as the homepage', 'import-export-by-rockstarlab' ) : __( 'Latest posts on the homepage', 'import-export-by-rockstarlab' );
			case 'permalinks':
				$structure = is_string( $values['permalink_structure'] ?? null ) ? $values['permalink_structure'] : '';
				return '' !== $structure ? wp_strip_all_tags( $structure ) : __( 'Plain', 'import-export-by-rockstarlab' );
		}
		return '';
	}

	/**
	 * Short text of a section on this site.
	 *
	 * @param string $key Section.
	 * @return string
	 */
	private function site_summary( $key ) {
		$summary = $this->current_summary();
		if ( 'widgets' === $key ) {
			$widgets = 0;
			$areas   = 0;
			foreach ( (array) get_option( 'sidebars_widgets', [] ) as $sidebar => $ids ) {
				if ( 'array_version' !== $sidebar && is_array( $ids ) ) {
					++$areas;
					$widgets += count( $ids );
				}
			}
			/* translators: 1: number of widgets, 2: number of areas. */
			return sprintf( __( '%1$d widgets in %2$d areas', 'import-export-by-rockstarlab' ), $widgets, $areas );
		}
		if ( 'customizer' === $key ) {
			/* translators: %d: number of settings. */
			return sprintf( __( '%d settings', 'import-export-by-rockstarlab' ), count( array_filter( array_diff_key( (array) get_theme_mods(), array_flip( self::MOD_SKIP ) ), 'is_string', ARRAY_FILTER_USE_KEY ) ) );
		}
		if ( 'menu_locations' === $key ) {
			/* translators: %d: number of menu locations. */
			return sprintf( __( '%d menu locations', 'import-export-by-rockstarlab' ), count( array_filter( (array) get_nav_menu_locations() ) ) );
		}
		if ( 'reading' === $key ) {
			return 'page' === get_option( 'show_on_front' ) ? __( 'A static page as the homepage', 'import-export-by-rockstarlab' ) : __( 'Latest posts on the homepage', 'import-export-by-rockstarlab' );
		}
		return $summary[ $key ] ?? '';
	}

	/*
	 * ---------------------------------------------------------------------
	 * Import
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Apply a settings file, or only report what it would change (dry run).
	 *
	 * @param array         $read     Result of read_file() (data + image files), or ['data' => …].
	 * @param array         $choices  sections (string[]; empty: all in the file), theme_mods ('skip' or 'store',
	 *                                used when the file comes from another theme), dry_run (bool).
	 * @param callable|null $resolver Optional fn( array $entry ): string|int|\WP_Error local file of an image,
	 *                                or the ID of an attachment Content Sync has already copied here
	 *                                (negative: it was already here); default: ZIP file, then the URL.
	 * @return array|\WP_Error
	 */
	public function apply( array $read, array $choices = [], $resolver = null ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$data = $this->check_data( $read['data'] ?? null );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$dry      = ! empty( $choices['dry_run'] );
		$wanted   = isset( $choices['sections'] ) && is_array( $choices['sections'] ) && $choices['sections'] ? array_map( 'strval', $choices['sections'] ) : self::SECTIONS;
		$sections = array_values( array_filter( self::SECTIONS, static function ( $s ) use ( $data, $wanted ) {
			return in_array( $s, $wanted, true ) && isset( $data['sections'][ $s ] ) && is_array( $data['sections'][ $s ] );
		} ) );
		if ( ! $sections ) {
			return new \WP_Error( 'rsl_ie_site_settings_no_sections', __( 'Choose at least one section that is in the file.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$theme      = $this->theme_info( $data );
		$theme_mode = 'store' === ( $choices['theme_mods'] ?? '' ) ? 'store' : 'skip';
		$lock       = $dry ? true : Job_Lock::acquire_resource( 'site_settings', 'current' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( false === $lock ) {
			return new \WP_Error( 'rsl_ie_site_settings_busy', __( 'Site settings are being imported in another tab or process. Wait until it finishes and try again.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] );
		}
		$this->warnings = [];
		try {
			$unknown = $this->unknown_keys( $data );
			$context = [
				'dry'      => $dry,
				'theme'    => $theme,
				'target'   => $theme['match'] ? get_stylesheet() : ( 'store' === $theme_mode ? $theme['file'] : '' ),
				'source'   => $this->source_domain( $data ),
				'html'     => current_user_can( 'unfiltered_html' ),
				'id_map'     => [],
				'url_map'    => [],
				'source_ids' => [],
				'media'    => [
					'added'  => 0,
					'reused' => 0,
					'failed' => 0,
				],
				'sections' => $sections,
			];
			if ( array_intersect( $sections, [ 'customizer', 'custom_css', 'widgets', 'site_identity' ] ) ) {
				$this->resolve_media( $data, $read['files'] ?? [], $resolver, $context );
			}
			$results = [];
			foreach ( $sections as $section ) {
				$results[] = $this->apply_section( $section, $data['sections'][ $section ], $context );
			}
			if ( $unknown ) {
				$this->warnings[] = sprintf(
					/* translators: 1: number, 2: list of names. */
					_n( 'Skipped %1$d unknown setting: %2$s. Only the settings of the sections above are imported.', 'Skipped %1$d unknown settings: %2$s. Only the settings of the sections above are imported.', count( $unknown ), 'import-export-by-rockstarlab' ),
					count( $unknown ),
					implode( ', ', array_slice( $unknown, 0, 20 ) ) . ( count( $unknown ) > 20 ? ', …' : '' )
				);
			}
			return [
				'dry_run'  => $dry,
				'sections' => $results,
				'unknown'  => $unknown,
				'media'    => $context['media'],
				'theme'    => $theme,
				'warnings' => array_values( array_unique( $this->warnings ) ),
			];
		} finally {
			if ( is_string( $lock ) ) {
				Job_Lock::release( $lock );
			}
		}
	}

	/**
	 * Source host of the file, for replacing its address with this site's address.
	 *
	 * @param array $data File data.
	 * @return string
	 */
	private function source_domain( array $data ) {
		$url  = is_string( $data['source']['home_url'] ?? null ) ? $data['source']['home_url'] : '';
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		$port = wp_parse_url( $url, PHP_URL_PORT );
		$path = rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		return $host . ( $port ? ':' . (int) $port : '' ) . $path;
	}

	/**
	 * This site's address in the form of source_domain().
	 *
	 * @return string
	 */
	private static function target_domain() {
		$url  = home_url( '/' );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return (string) wp_parse_url( $url, PHP_URL_HOST ) . ( $port ? ':' . (int) $port : '' ) . rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}

	/**
	 * Find or add the images of the file and build the ID and URL maps.
	 *
	 * @param array         $data     File data.
	 * @param array         $files    Images from the ZIP by ref.
	 * @param callable|null $resolver Image resolver.
	 * @param array         $context  Apply context (maps and counters are filled in).
	 */
	private function resolve_media( array $data, array $files, $resolver, array &$context ) {
		foreach ( $data['media'] as $ref => $entry ) {
			if ( $entry['sections'] && ! array_intersect( $entry['sections'], $context['sections'] ) ) {
				continue;
			}
			if ( $entry['id'] ) {
				$context['source_ids'][ $entry['id'] ] = true;
			}
			$key      = md5( (string) $entry['url'] );
			$existing = get_posts(
				[
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => self::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One indexed lookup per image.
					'meta_value'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One indexed lookup per image.
				]
			);
			$id = $existing ? (int) $existing[0] : 0;
			if ( ! $id && $context['dry'] ) {
				if ( isset( $files[ $ref ] ) || '' !== $entry['url'] ) {
					++$context['media']['added'];
				} else {
					++$context['media']['failed'];
				}
				continue;
			}
			if ( ! $id ) {
				$id = $this->import_image( $entry, $files[ $ref ] ?? '', $resolver, $key );
				if ( is_wp_error( $id ) ) {
					++$context['media']['failed'];
					/* translators: 1: image file name, 2: reason. */
					$this->warnings[] = sprintf( __( 'Image %1$s was not added: %2$s', 'import-export-by-rockstarlab' ), wp_basename( (string) $entry['url'] ), $id->get_error_message() );
					continue;
				}
				if ( $id < 0 ) {
					$id = -$id;
					++$context['media']['reused'];
				} else {
					++$context['media']['added'];
				}
			} else {
				++$context['media']['reused'];
			}
			if ( $entry['id'] ) {
				$context['id_map'][ $entry['id'] ] = $id;
			}
			$new = (string) wp_get_attachment_url( $id );
			foreach ( $entry['urls'] ?: [ $entry['url'] ] as $old ) {
				if ( '' === $old ) {
					continue;
				}
				$to = $new;
				if ( preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+$/i', $old, $m ) ) {
					$sized = image_downsize( $id, [ (int) $m[1], (int) $m[2] ] );
					$to    = $sized && ! empty( $sized[0] ) ? $sized[0] : $new;
				}
				$context['url_map'][ $old ]                         = $to;
				$context['url_map'][ self::without_scheme( $old ) ] = self::without_scheme( $to );
			}
		}
		// Longer addresses first is what strtr() does; same-site files keep their own address.
		$context['url_map'] = array_filter(
			$context['url_map'],
			static function ( $to, $from ) {
				return '' !== $from && $to !== $from;
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Add one image to the Media Library.
	 *
	 * @param array         $entry    Media entry.
	 * @param string        $file     Local file from the ZIP, or ''.
	 * @param callable|null $resolver Resolver.
	 * @param string        $key      md5 of the source URL.
	 * @return int|\WP_Error New attachment ID, or minus the ID of an identical image already here.
	 */
	private function import_image( array $entry, $file, $resolver, $key ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_image_upload', __( 'you do not have the right to upload files on this site.', 'import-export-by-rockstarlab' ) );
		}
		$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $entry['url'], PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		if ( '' !== $ext && ! in_array( $ext, self::IMAGE_TYPES, true ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_image_type', __( 'only JPEG, PNG, GIF, WebP, AVIF, ICO, BMP and SVG images are imported.', 'import-export-by-rockstarlab' ) );
		}
		$tmp = '';
		if ( '' !== $file && is_file( $file ) ) {
			$tmp = wp_tempnam( wp_basename( $file ) );
			copy( $file, $tmp );
		} elseif ( is_callable( $resolver ) ) {
			$tmp = call_user_func( $resolver, $entry );
			// Content Sync (T-067) has already copied the image with its media transport: the resolver
			// gives the attachment ID here (negative: the image was already here).
			if ( is_int( $tmp ) && 0 !== $tmp ) {
				$found = abs( $tmp );
				if ( 'attachment' !== get_post_type( $found ) || 0 !== strpos( (string) get_post_mime_type( $found ), 'image/' ) ) {
					return new \WP_Error( 'rsl_ie_site_settings_image_missing', __( 'the file is not an image of this site.', 'import-export-by-rockstarlab' ) );
				}
				update_post_meta( $found, self::SOURCE_META, $key );
				return $tmp > 0 ? $found : -$found;
			}
		} elseif ( '' !== $entry['url'] ) {
			$tmp = Media_Download::fetch( $entry['url'], 30 );
		}
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		if ( ! is_string( $tmp ) || '' === $tmp || ! is_file( $tmp ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_image_missing', __( 'the file is not in the settings file and could not be downloaded.', 'import-export-by-rockstarlab' ) );
		}
		if ( filesize( $tmp ) > self::MAX_IMAGE_BYTES ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'rsl_ie_site_settings_image_size', __( 'the image is larger than 10 MB.', 'import-export-by-rockstarlab' ) );
		}
		$same = Media_Hash::find_duplicate( $tmp );
		if ( $same && 'attachment' === get_post_type( (int) $same ) ) {
			wp_delete_file( $tmp );
			update_post_meta( (int) $same, self::SOURCE_META, $key );
			return -(int) $same;
		}
		Fs::load_media_core();
		$name  = sanitize_file_name( wp_basename( (string) wp_parse_url( $entry['url'], PHP_URL_PATH ) ) );
		$name  = '' !== $name ? $name : 'image.' . ( $ext ?: 'png' );
		// SVG is cleaned and accepted as in Content Sync and the media import; without a sanitizer
		// the site's own upload rules decide (WordPress refuses SVG by default).
		if ( ! Sync_SVG::sanitize( $tmp, $name ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'invalid_svg', __( 'The SVG file contains code that is not allowed in images.', 'import-export-by-rockstarlab' ) );
		}
		$mimes = Sync_SVG::mimes();
		$check = wp_check_filetype_and_ext( $tmp, $name, $mimes );
		if ( empty( $check['ext'] ) || ! in_array( strtolower( $check['ext'] ), self::IMAGE_TYPES, true ) || 0 !== strpos( (string) $check['type'], 'image/' ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'rsl_ie_site_settings_image_type', 'svg' === $ext ? __( 'this site does not accept SVG files (WordPress refuses them unless an SVG plugin or Elementor cleans them).', 'import-export-by-rockstarlab' ) : __( 'only JPEG, PNG, GIF, WebP, AVIF, ICO, BMP and SVG images are imported.', 'import-export-by-rockstarlab' ) );
		}
		$allow = static function ( $list ) use ( $mimes ) {
			return $list + $mimes;
		};
		add_filter( 'upload_mimes', $allow );
		try {
			$id = Upload_Subdir::with(
				$entry['subdir'],
				static function () use ( $tmp, $name, $entry ) {
					return media_handle_sideload(
						[
							'name'     => $name,
							'tmp_name' => $tmp,
						],
						0,
						'' !== $entry['title'] ? $entry['title'] : null
					);
				}
			);
		} finally {
			remove_filter( 'upload_mimes', $allow );
		}
		if ( is_wp_error( $id ) ) {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return $id;
		}
		update_post_meta( $id, self::SOURCE_META, $key );
		if ( '' !== $entry['alt'] ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $entry['alt'] );
		}
		return (int) $id;
	}

	/**
	 * Apply or plan one section.
	 *
	 * @param string $section Section.
	 * @param array  $values  Section data from the file.
	 * @param array  $context Apply context.
	 * @return array Section result.
	 */
	private function apply_section( $section, array $values, array $context ) {
		$label  = self::labels()[ $section ];
		$result = [
			'key'      => $section,
			'label'    => $label,
			'status'   => $context['dry'] ? 'planned' : 'applied',
			'changes'  => [],
			'warnings' => [],
		];
		$theme_bound = in_array( $section, self::THEME_SECTIONS, true );
		if ( $theme_bound && '' === $context['target'] ) {
			$result['status']     = 'skipped';
			$result['warnings'][] = sprintf(
				/* translators: 1: theme of the file, 2: active theme. */
				__( 'Skipped: the file is from the theme %1$s, the active theme is %2$s.', 'import-export-by-rockstarlab' ),
				$context['theme']['file_name'] ?: $context['theme']['file'],
				$context['theme']['active_name']
			);
			return $result;
		}
		if ( in_array( $section, [ 'customizer', 'menu_locations', 'custom_css', 'widgets' ], true ) && ! current_user_can( 'edit_theme_options' ) ) {
			$result['status']     = 'skipped';
			$result['warnings'][] = __( 'Skipped: you do not have the right to change the theme options (edit_theme_options).', 'import-export-by-rockstarlab' );
			return $result;
		}
		$before = count( $this->warnings );
		$plan   = $this->{'plan_' . $section}( $values, $context );
		if ( is_wp_error( $plan ) ) {
			$result['status']     = 'failed';
			$result['warnings'][] = $plan->get_error_message();
			return $result;
		}
		$result['changes']  = $plan['changes'];
		$result['warnings'] = array_merge( $result['warnings'], array_slice( $this->warnings, $before ) );
		array_splice( $this->warnings, $before );
		if ( ! empty( $plan['skip'] ) ) {
			$result['status'] = 'skipped';
			return $result;
		}
		if ( $context['dry'] ) {
			return $result;
		}
		$written = $this->write( $plan['write'] );
		if ( is_wp_error( $written ) ) {
			$result['status']     = 'failed';
			$result['warnings'][] = $written->get_error_message();
			return $result;
		}
		if ( ! empty( $plan['after'] ) && is_callable( $plan['after'] ) ) {
			call_user_func( $plan['after'] );
		}
		return $result;
	}

	/**
	 * Write the options of one section in one database transaction.
	 *
	 * @param callable $write Writes; returns true or \WP_Error.
	 * @return true|\WP_Error
	 */
	private function write( callable $write ) {
		global $wpdb;
		ignore_user_abort( true );
		$sqlite = defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
		if ( ! $sqlite ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One section is written as one transaction.
		}
		try {
			$done = call_user_func( $write );
		} catch ( \Throwable $e ) {
			$done = new \WP_Error( 'rsl_ie_site_settings_write', $e->getMessage() );
		}
		if ( is_wp_error( $done ) ) {
			if ( ! $sqlite ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
			return $done;
		}
		if ( ! $sqlite ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		}
		return true;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Section plans: changes (before → after) and the write
	 * ---------------------------------------------------------------------
	 */

	/**
	 * One change line.
	 *
	 * @param string $label  Setting.
	 * @param mixed  $before Value now.
	 * @param mixed  $after  Value after the import.
	 * @return array
	 */
	private static function change( $label, $before, $after ) {
		return [
			'label'  => (string) $label,
			'before' => (string) $before,
			'after'  => (string) $after,
		];
	}

	/**
	 * Site title, tagline and site icon.
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array
	 */
	private function plan_site_identity( array $values, array $context ) {
		$new = [];
		foreach ( [ 'blogname', 'blogdescription' ] as $key ) {
			if ( isset( $values[ $key ] ) && is_string( $values[ $key ] ) ) {
				$new[ $key ] = sanitize_option( $key, $values[ $key ] );
			}
		}
		if ( array_key_exists( 'site_icon', $values ) ) {
			$old_id = is_numeric( $values['site_icon'] ) ? (int) $values['site_icon'] : 0;
			if ( ! $old_id ) {
				$new['site_icon'] = 0;
			} elseif ( isset( $context['id_map'][ $old_id ] ) ) {
				$new['site_icon'] = (int) $context['id_map'][ $old_id ];
			} elseif ( $context['dry'] ) {
				$new['site_icon'] = -1;
			} else {
				$this->warnings[] = __( 'The site icon image could not be added, so the site icon was not changed.', 'import-export-by-rockstarlab' );
			}
		}
		$labels  = [
			'blogname'        => __( 'Site title', 'import-export-by-rockstarlab' ),
			'blogdescription' => __( 'Tagline', 'import-export-by-rockstarlab' ),
			'site_icon'       => __( 'Site icon', 'import-export-by-rockstarlab' ),
		];
		$changes = [];
		foreach ( $new as $key => $value ) {
			$now = get_option( $key );
			if ( 'site_icon' === $key ) {
				$changes[] = self::change( $labels[ $key ], (int) $now ? wp_basename( (string) wp_get_attachment_url( (int) $now ) ) : '—', -1 === $value ? __( 'image from the file', 'import-export-by-rockstarlab' ) : ( $value ? wp_basename( (string) wp_get_attachment_url( $value ) ) : '—' ) );
				continue;
			}
			$changes[] = self::change( $labels[ $key ], $now, $value );
		}
		return [
			'changes' => $changes,
			'write'   => static function () use ( $new ) {
				foreach ( $new as $key => $value ) {
					update_option( $key, $value );
				}
				return true;
			},
		];
	}

	/**
	 * Reading settings.
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array
	 */
	private function plan_reading( array $values, array $context ) {
		$new = [];
		foreach ( [ 'posts_per_page', 'posts_per_rss' ] as $key ) {
			if ( isset( $values[ $key ] ) && is_numeric( $values[ $key ] ) ) {
				$new[ $key ] = max( 1, (int) sanitize_option( $key, (int) $values[ $key ] ) );
			}
		}
		foreach ( [ 'rss_use_excerpt', 'blog_public' ] as $key ) {
			if ( isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ) {
				$new[ $key ] = (int) (bool) $values[ $key ];
			}
		}
		$pages = [];
		foreach ( [ 'page_on_front', 'page_for_posts' ] as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$ref = $values[ $key ];
			if ( ! is_array( $ref ) ) {
				$pages[ $key ] = 0;
				continue;
			}
			$page = $this->find_page( $ref );
			if ( $page ) {
				$pages[ $key ] = $page->ID;
				continue;
			}
			$name             = sanitize_text_field( (string) ( $ref['title'] ?? '' ) ) . ' (' . sanitize_title( (string) ( $ref['slug'] ?? '' ) ) . ')';
			$this->warnings[] = 'page_on_front' === $key
				/* translators: %s: page title and slug. */
				? sprintf( __( 'The homepage %s is not on this site, so the homepage setting was not changed. Move the page first (Pages export and import, or Content Sync), then import the settings again.', 'import-export-by-rockstarlab' ), $name )
				/* translators: %s: page title and slug. */
				: sprintf( __( 'The posts page %s is not on this site, so no posts page is set. Move the page first, then import the settings again.', 'import-export-by-rockstarlab' ), $name );
			if ( 'page_for_posts' === $key ) {
				$pages[ $key ] = 0;
			}
		}
		$front = isset( $values['show_on_front'] ) && in_array( $values['show_on_front'], [ 'posts', 'page' ], true ) ? $values['show_on_front'] : null;
		if ( 'page' === $front && ! isset( $pages['page_on_front'] ) ) {
			$front = null; // The homepage is missing: keep the homepage setting as it is.
		}
		if ( null !== $front ) {
			$new['show_on_front'] = $front;
		}
		$new    += $pages;
		$labels  = [
			'show_on_front'   => __( 'Your homepage displays', 'import-export-by-rockstarlab' ),
			'page_on_front'   => __( 'Homepage', 'import-export-by-rockstarlab' ),
			'page_for_posts'  => __( 'Posts page', 'import-export-by-rockstarlab' ),
			'posts_per_page'  => __( 'Blog pages show at most', 'import-export-by-rockstarlab' ),
			'posts_per_rss'   => __( 'Syndication feeds show the most recent', 'import-export-by-rockstarlab' ),
			'rss_use_excerpt' => __( 'For each post in a feed, include', 'import-export-by-rockstarlab' ),
			'blog_public'     => __( 'Search engine visibility', 'import-export-by-rockstarlab' ),
		];
		$text    = static function ( $key, $value ) {
			switch ( $key ) {
				case 'show_on_front':
					return 'page' === $value ? __( 'A static page', 'import-export-by-rockstarlab' ) : __( 'Your latest posts', 'import-export-by-rockstarlab' );
				case 'page_on_front':
				case 'page_for_posts':
					return (int) $value ? get_the_title( (int) $value ) : '—';
				case 'rss_use_excerpt':
					return (int) $value ? __( 'Excerpt', 'import-export-by-rockstarlab' ) : __( 'Full text', 'import-export-by-rockstarlab' );
				case 'blog_public':
					return (int) $value ? __( 'Visible to search engines', 'import-export-by-rockstarlab' ) : __( 'Discourage search engines', 'import-export-by-rockstarlab' );
			}
			return (string) $value;
		};
		$changes = [];
		foreach ( $new as $key => $value ) {
			$changes[] = self::change( $labels[ $key ], $text( $key, get_option( $key ) ), $text( $key, $value ) );
		}
		return [
			'changes' => $changes,
			'write'   => static function () use ( $new ) {
				foreach ( $new as $key => $value ) {
					update_option( $key, $value );
				}
				return true;
			},
		];
	}

	/**
	 * Find a page of this site by path, then by slug.
	 *
	 * @param array $ref { slug, path, title }.
	 * @return \WP_Post|null
	 */
	private function find_page( array $ref ) {
		$path = isset( $ref['path'] ) && is_string( $ref['path'] ) ? trim( $ref['path'], '/' ) : '';
		if ( '' !== $path ) {
			$page = \RockStarLab\ImportExport\Helper\Post_By_Path::find( $path, 'page' );
			if ( $page && 'trash' !== $page->post_status ) {
				return $page;
			}
		}
		$slug = isset( $ref['slug'] ) && is_string( $ref['slug'] ) ? sanitize_title( $ref['slug'] ) : '';
		if ( '' === $slug ) {
			return null;
		}
		$found = get_posts(
			[
				'post_type'      => 'page',
				'name'           => $slug,
				'post_status'    => [ 'publish', 'private', 'draft', 'pending', 'future' ],
				'posts_per_page' => 1,
			]
		);
		return $found ? $found[0] : null;
	}

	/**
	 * Permalinks; rewrite rules are rebuilt after the write.
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array|\WP_Error
	 */
	private function plan_permalinks( array $values, array $context ) {
		$new = [];
		foreach ( self::PERMALINK_KEYS as $key ) {
			if ( ! isset( $values[ $key ] ) || ! is_string( $values[ $key ] ) ) {
				continue;
			}
			$value = sanitize_option( $key, $values[ $key ] );
			if ( 'permalink_structure' === $key && '' !== $value && ! preg_match( '/%[a-z_]+%/', $value ) ) {
				/* translators: %s: permalink structure. */
				$this->warnings[] = sprintf( __( 'The permalink structure %s has no tag such as %%postname%%, so it was not changed.', 'import-export-by-rockstarlab' ), $value );
				continue;
			}
			$new[ $key ] = $value;
		}
		$labels  = [
			'permalink_structure' => __( 'Permalink structure', 'import-export-by-rockstarlab' ),
			'category_base'       => __( 'Category base', 'import-export-by-rockstarlab' ),
			'tag_base'            => __( 'Tag base', 'import-export-by-rockstarlab' ),
		];
		$changes = [];
		foreach ( $new as $key => $value ) {
			$now       = (string) get_option( $key );
			$changes[] = self::change( $labels[ $key ], '' !== $now ? $now : ( 'permalink_structure' === $key ? __( 'Plain', 'import-export-by-rockstarlab' ) : '—' ), '' !== $value ? $value : ( 'permalink_structure' === $key ? __( 'Plain', 'import-export-by-rockstarlab' ) : '—' ) );
		}
		return [
			'changes' => $changes,
			'write'   => static function () use ( $new ) {
				global $wp_rewrite;
				if ( isset( $new['permalink_structure'] ) ) {
					$wp_rewrite->set_permalink_structure( $new['permalink_structure'] );
				}
				if ( isset( $new['category_base'] ) ) {
					$wp_rewrite->set_category_base( $new['category_base'] );
				}
				if ( isset( $new['tag_base'] ) ) {
					$wp_rewrite->set_tag_base( $new['tag_base'] );
				}
				return true;
			},
			'after'   => static function () {
				// Rebuild now (and .htaccess on Apache), then once more on the next request, when
				// post types register their rules with the new structure.
				Fs::require_admin_include( 'misc.php' );
				flush_rewrite_rules( true );
				delete_option( 'rewrite_rules' );
			},
		];
	}

	/**
	 * Customizer settings (theme mods).
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array
	 */
	private function plan_customizer( array $values, array $context ) {
		$theme = $context['target'];
		$mods  = isset( $values['mods'] ) && is_array( $values['mods'] ) ? $values['mods'] : [];
		$clean = [];
		$cut   = 0;
		// Without unfiltered_html every value goes through the Customizer's own checks, as if the
		// user saved it in the Customizer; settings the Customizer does not know are not imported.
		$manager      = $context['html'] ? null : self::customizer_manager();
		$unregistered = [];
		$invalid      = [];
		foreach ( $mods as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key || in_array( strtolower( $key ), self::RESERVED, true ) || in_array( $key, self::MOD_SKIP, true ) || strlen( $key ) > 191 ) {
				continue; // Counted as unknown.
			}
			// Translated under its own key, so a top-level image mod (custom_logo: 12) is mapped too.
			$value = $this->translate( [ $key => $value ], $context, true )[ $key ];
			$value = $this->clean_value( $value, $context['html'], $cut );
			if ( self::refused() === $value ) {
				continue;
			}
			if ( ! $context['html'] ) {
				$setting = $manager && $theme === get_stylesheet() ? $manager->get_setting( $key ) : null;
				if ( ! $setting || 'theme_mod' !== $setting->type || ! $setting->check_capabilities() ) {
					$unregistered[] = $key;
					continue;
				}
				$valid = $setting->validate( $value );
				$value = true === $valid ? $setting->sanitize( $value ) : null;
				if ( null === $value || is_wp_error( $value ) ) {
					$invalid[] = $key;
					continue;
				}
			}
			$clean[ $key ] = $value;
		}
		if ( $cut ) {
			/* translators: %d: number of values. */
			$this->warnings[] = sprintf( __( 'Code was removed from %d Customizer values: you do not have the right to add unfiltered HTML on this site.', 'import-export-by-rockstarlab' ), $cut );
		}
		if ( $unregistered ) {
			$this->warnings[] = sprintf(
				/* translators: 1: number, 2: list of names. */
				_n( 'Skipped %1$d Customizer setting that the active theme does not register in the Customizer: %2$s. Without the right to add unfiltered HTML only settings the Customizer can check are imported.', 'Skipped %1$d Customizer settings that the active theme does not register in the Customizer: %2$s. Without the right to add unfiltered HTML only settings the Customizer can check are imported.', count( $unregistered ), 'import-export-by-rockstarlab' ),
				count( $unregistered ),
				implode( ', ', array_slice( $unregistered, 0, 20 ) ) . ( count( $unregistered ) > 20 ? ', …' : '' )
			);
		}
		if ( $invalid ) {
			$this->warnings[] = sprintf(
				/* translators: 1: number, 2: list of names. */
				_n( 'Skipped %1$d Customizer value that the Customizer does not accept: %2$s.', 'Skipped %1$d Customizer values that the Customizer does not accept: %2$s.', count( $invalid ), 'import-export-by-rockstarlab' ),
				count( $invalid ),
				implode( ', ', array_slice( $invalid, 0, 20 ) ) . ( count( $invalid ) > 20 ? ', …' : '' )
			);
		}
		$option  = 'theme_mods_' . $theme;
		$current = get_option( $option, [] );
		$current = is_array( $current ) ? $current : [];
		$active  = get_option( 'stylesheet' ) === $theme;
		if ( $active ) {
			$current = self::shown_mods( $current );
		}
		// An export never carries secrets (API keys, tokens, licences) or PHP objects: this site's
		// own values stay, so a push from staging does not delete live's keys.
		$kept    = [];
		$secrets = [];
		foreach ( $current as $key => $value ) {
			if ( ! is_string( $key ) || in_array( $key, self::MOD_SKIP, true ) ) {
				continue;
			}
			if ( array_key_exists( $key, $clean ) ) {
				$clean[ $key ] = self::keep_secrets( $clean[ $key ], $value, $kept, $key );
			} elseif ( self::secret_key( $key ) || self::has_object( $value ) ) {
				$secrets[] = $key;
				$kept[]    = $key;
			}
		}
		if ( $kept ) {
			$this->warnings[] = sprintf(
				/* translators: 1: number, 2: list of names. */
				_n( 'Kept %1$d Customizer value of this site that looks like a secret (key, token, licence) and is never exported: %2$s.', 'Kept %1$d Customizer values of this site that look like secrets (keys, tokens, licences) and are never exported: %2$s.', count( $kept ), 'import-export-by-rockstarlab' ),
				count( $kept ),
				implode( ', ', array_slice( $kept, 0, 20 ) ) . ( count( $kept ) > 20 ? ', …' : '' )
			);
		}
		$changed = 0;
		foreach ( $clean as $key => $value ) {
			if ( ! array_key_exists( $key, $current ) || $current[ $key ] !== $value ) {
				++$changed;
			}
		}
		// Skipped values keep what the site has: a refused value never deletes the current one.
		$hold    = array_merge( self::MOD_SKIP, $unregistered, $invalid, $secrets );
		$own     = array_filter( array_diff_key( $current, array_flip( self::MOD_SKIP ) ), 'is_string', ARRAY_FILTER_USE_KEY );
		$gone    = array_keys( array_diff_key( $own, $clean, array_flip( $hold ) ) );
		$removed = count( $gone );
		if ( $gone ) {
			$this->warnings[] = sprintf(
				/* translators: 1: number, 2: list of names. */
				_n( '%1$d Customizer setting of this site is not in the settings being applied and will be removed: %2$s.', '%1$d Customizer settings of this site are not in the settings being applied and will be removed: %2$s.', $removed, 'import-export-by-rockstarlab' ),
				$removed,
				implode( ', ', array_slice( $gone, 0, 20 ) ) . ( $removed > 20 ? ', …' : '' )
			);
		}
		$changes = [
			self::change(
				$theme === get_stylesheet() ? __( 'Settings of the active theme', 'import-export-by-rockstarlab' ) : sprintf( /* translators: %s: theme folder. */ __( 'Settings saved for the theme %s (used when it is activated)', 'import-export-by-rockstarlab' ), $theme ),
				/* translators: %d: number of settings. */
				sprintf( __( '%d settings', 'import-export-by-rockstarlab' ), count( $own ) ),
				/* translators: 1: number of settings, 2: number changed, 3: number removed. */
				sprintf( __( '%1$d settings (%2$d new or changed, %3$d removed)', 'import-export-by-rockstarlab' ), count( $clean ) + count( array_intersect_key( array_diff_key( $own, $clean ), array_flip( $hold ) ) ), $changed, $removed )
			),
		];
		return [
			'changes' => $changes,
			'write'   => static function () use ( $option, $clean, $hold, $active ) {
				$now   = get_option( $option, [] );
				$now   = is_array( $now ) ? $now : [];
				$keep  = array_intersect_key( $now, array_flip( $hold ) );
				$value = $clean + $keep;
				if ( $value !== $now && ! update_option( $option, $value ) ) {
					return new \WP_Error( 'rsl_ie_site_settings_write', __( 'The Customizer settings could not be saved.', 'import-export-by-rockstarlab' ) );
				}
				// A logo value that was refused keeps what the site shows now.
				if ( $active && ( array_key_exists( 'custom_logo', $clean ) || ! in_array( 'custom_logo', $hold, true ) ) ) {
					self::sync_site_logo( $value );
				}
				return true;
			},
			'after'   => static function () use ( $theme ) {
				if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
					wp_clean_theme_json_cache();
				}
				if ( get_stylesheet() === $theme ) {
					self::customizer_saved();
				}
			},
		];
	}

	/**
	 * Customizer with the settings of core and the active theme registered, to check values.
	 *
	 * @return \WP_Customize_Manager|null
	 */
	private static function customizer_manager() {
		global $wp_customize;
		$saved = $wp_customize;
		try {
			if ( ! class_exists( '\WP_Customize_Manager' ) ) {
				require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
			}
			$manager      = new \WP_Customize_Manager();
			$wp_customize = $manager; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Themes read the global while registering; restored below.
			do_action( 'customize_register', $manager ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			return $manager;
		} catch ( \Throwable $e ) {
			unset( $e ); // A theme callback failed: no setting can be checked, so none is imported.
			return null;
		} finally {
			$wp_customize = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore.
		}
	}

	/**
	 * Tell the theme that its Customizer settings were saved, as the Customizer does.
	 *
	 * Themes that build a CSS file from their settings (Blocksy, Astra, Kadence…) rebuild
	 * it on `customize_save_after`; without it the site keeps the old generated CSS.
	 */
	private static function customizer_saved() {
		try {
			if ( ! class_exists( '\WP_Customize_Manager' ) ) {
				require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
			}
			$manager = new \WP_Customize_Manager();
			do_action( 'customize_save_after', $manager ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		} catch ( \Throwable $e ) {
			unset( $e ); // A theme callback failed: the settings are saved anyway.
		}
	}

	/**
	 * Additional CSS through the Customizer check.
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array|\WP_Error
	 */
	private function plan_custom_css( array $values, array $context ) {
		$css = isset( $values['css'] ) && is_string( $values['css'] ) ? $values['css'] : '';
		if ( ! current_user_can( 'edit_css' ) ) {
			$this->warnings[] = __( 'Skipped: you do not have the right to edit CSS on this site (edit_css, which needs unfiltered HTML).', 'import-export-by-rockstarlab' );
			return [
				'changes' => [],
				'skip'    => true,
			];
		}
		$css = $this->translate( $css, $context, false );
		// The check of WP_Customize_Custom_CSS_Setting::validate(): markup is not allowed in CSS.
		if ( preg_match( '#</?\w+#', $css ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_css', __( 'The Additional CSS in the file contains HTML markup, which is not allowed in CSS. It was not imported.', 'import-export-by-rockstarlab' ) );
		}
		$theme = $context['target'];
		$now   = (string) wp_get_custom_css( $theme );
		return [
			'changes' => [
				/* translators: %d: number of characters. */
				self::change( __( 'Additional CSS', 'import-export-by-rockstarlab' ), sprintf( __( '%d characters', 'import-export-by-rockstarlab' ), strlen( $now ) ), sprintf( __( '%d characters', 'import-export-by-rockstarlab' ), strlen( $css ) ) ),
			],
			'write'   => static function () use ( $css, $theme, $now ) {
				if ( $css === $now ) {
					return true;
				}
				$post = wp_update_custom_css_post( $css, [ 'stylesheet' => $theme ] );
				return is_wp_error( $post ) ? $post : true;
			},
		];
	}

	/**
	 * Menu locations; menus by slug.
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array
	 */
	private function plan_menu_locations( array $values, array $context ) {
		$theme     = $context['target'];
		$option    = 'theme_mods_' . $theme;
		$mods      = get_option( $option, [] );
		$mods      = is_array( $mods ) ? $mods : [];
		$current   = isset( $mods['nav_menu_locations'] ) && is_array( $mods['nav_menu_locations'] ) ? $mods['nav_menu_locations'] : [];
		$locations = [];
		$missing   = [];
		foreach ( isset( $values['locations'] ) && is_array( $values['locations'] ) ? $values['locations'] : [] as $location => $ref ) {
			if ( ! is_string( $location ) || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $location ) || ! is_array( $ref ) ) {
				continue;
			}
			$menu = $this->find_menu( $ref );
			if ( $menu ) {
				$locations[ $location ] = (int) $menu->term_id;
			} else {
				$missing[] = sanitize_text_field( (string) ( $ref['name'] ?? '' ) ) . ' (' . sanitize_title( (string) ( $ref['slug'] ?? '' ) ) . ')';
			}
		}
		if ( $missing ) {
			$this->warnings[] = sprintf(
				/* translators: %s: list of menus. */
				__( 'Not on this site, so these locations have no menu: %s. Move the menus first (Menus export and import), then import the settings again.', 'import-export-by-rockstarlab' ),
				implode( ', ', array_unique( $missing ) )
			);
		}
		$registered = get_registered_nav_menus();
		$name       = static function ( $id ) {
			$menu = (int) $id ? wp_get_nav_menu_object( (int) $id ) : false;
			return $menu ? $menu->name : '—';
		};
		$changes    = [];
		foreach ( array_unique( array_merge( array_keys( $current ), array_keys( $locations ) ) ) as $location ) {
			$before = $name( $current[ $location ] ?? 0 );
			$after  = $name( $locations[ $location ] ?? 0 );
			if ( $before !== $after || isset( $locations[ $location ] ) ) {
				$changes[] = self::change( (string) ( $registered[ $location ] ?? $location ), $before, $after );
			}
		}
		return [
			'changes' => $changes,
			'write'   => static function () use ( $option, $locations ) {
				$mods                       = get_option( $option, [] );
				$mods                       = is_array( $mods ) ? $mods : [];
				$mods['nav_menu_locations'] = $locations;
				update_option( $option, $mods );
				return true;
			},
		];
	}

	/**
	 * Find a menu of this site by slug, then by name.
	 *
	 * @param array $ref { slug, name }.
	 * @return \WP_Term|null
	 */
	private function find_menu( array $ref ) {
		foreach ( [ 'slug', 'name' ] as $field ) {
			$value = isset( $ref[ $field ] ) && is_string( $ref[ $field ] ) ? $ref[ $field ] : '';
			if ( '' === $value ) {
				continue;
			}
			$term = get_term_by( $field, 'slug' === $field ? sanitize_title( $value ) : $value, 'nav_menu' );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}
		return null;
	}

	/**
	 * Widgets: each area in the file replaces the same area here.
	 *
	 * @param array $values  File section.
	 * @param array $context Context.
	 * @return array
	 */
	private function plan_widgets( array $values, array $context ) {
		global $wp_widget_factory, $wp_registered_sidebars;
		$file    = isset( $values['sidebars'] ) && is_array( $values['sidebars'] ) ? $values['sidebars'] : [];
		$current = get_option( 'sidebars_widgets', [] );
		$current = is_array( $current ) ? $current : [];
		$planned = [];
		$orphans = [];
		$skipped = [];
		$cut     = [];
		$total   = 0;
		$menus   = [];
		$kept    = [];
		$options = [];
		// This site's widgets of each area by type, in order: the n-th widget of a type in the file
		// keeps the secrets of the n-th widget of that type here (an export never carries them).
		$existing = [];
		foreach ( $current as $area_id => $ids ) {
			foreach ( is_array( $ids ) ? $ids : [] as $widget_id ) {
				$parsed = self::parse_widget_id( $widget_id );
				if ( ! $parsed ) {
					continue;
				}
				if ( ! isset( $options[ $parsed[0] ] ) ) {
					$all                    = get_option( 'widget_' . $parsed[0], [] );
					$options[ $parsed[0] ] = is_array( $all ) ? $all : [];
				}
				if ( isset( $options[ $parsed[0] ][ $parsed[1] ] ) && is_array( $options[ $parsed[0] ][ $parsed[1] ] ) ) {
					$existing[ $area_id ][ $parsed[0] ][] = $options[ $parsed[0] ][ $parsed[1] ];
				}
			}
		}
		foreach ( $file as $sidebar => $area ) {
			if ( ! is_string( $sidebar ) || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $sidebar ) || ! is_array( $area ) || 'array_version' === $sidebar ) {
				continue;
			}
			$list = [];
			foreach ( isset( $area['widgets'] ) && is_array( $area['widgets'] ) ? $area['widgets'] : [] as $widget ) {
				if ( $total >= self::MAX_WIDGETS || ! is_array( $widget ) || ! isset( $widget['id_base'] ) || ! is_string( $widget['id_base'] ) || ! isset( $widget['settings'] ) || ! is_array( $widget['settings'] ) ) {
					continue;
				}
				$id_base = $widget['id_base'];
				$object  = preg_match( '/^[a-z0-9_-]{1,100}$/i', $id_base ) && $wp_widget_factory && method_exists( $wp_widget_factory, 'get_widget_object' ) ? $wp_widget_factory->get_widget_object( $id_base ) : null;
				if ( ! $object ) {
					$skipped[] = sanitize_text_field( $id_base );
					continue;
				}
				$settings = $this->translate( $widget['settings'], $context, false );
				if ( 'nav_menu' === $id_base ) {
					$menu                 = isset( $widget['menu'] ) && is_array( $widget['menu'] ) ? $this->find_menu( $widget['menu'] ) : null;
					$settings['nav_menu'] = $menu ? (int) $menu->term_id : 0;
					if ( ! $menu && ! empty( $widget['menu'] ) ) {
						$menus[] = sanitize_text_field( (string) ( $widget['menu']['name'] ?? '' ) ) . ' (' . sanitize_title( (string) ( $widget['menu']['slug'] ?? '' ) ) . ')';
					}
				}
				$lost  = 0;
				$raw   = $this->clean_value( $settings, true, $lost );
				$check = 0;
				if ( ! $context['html'] ) {
					$this->clean_value( $settings, false, $check );
				}
				if ( self::refused() === $raw ) {
					$skipped[] = sanitize_text_field( $id_base );
					continue;
				}
				// Core cleaning of the widget type (kses without unfiltered_html, media schema...).
				$instance = $object->update( $raw, [] );
				if ( ! is_array( $instance ) ) {
					$skipped[] = sanitize_text_field( $id_base );
					continue;
				}
				if ( ! $context['html'] ) {
					$instance = $this->clean_value( $instance, false, $check );
				}
				if ( $check ) {
					$cut[] = ( isset( $raw['title'] ) && is_string( $raw['title'] ) && '' !== $raw['title'] ? sanitize_text_field( $raw['title'] ) . ' — ' : '' ) . $object->name;
				}
				$mine = isset( $existing[ $sidebar ][ $id_base ] ) ? array_shift( $existing[ $sidebar ][ $id_base ] ) : null;
				if ( is_array( $mine ) ) {
					$instance = self::keep_secrets( $instance, $mine, $kept, $object->name );
				}
				$list[] = [ $id_base, $instance ];
				++$total;
			}
			if ( 'wp_inactive_widgets' !== $sidebar && ! isset( $wp_registered_sidebars[ $sidebar ] ) ) {
				if ( isset( $file['wp_inactive_widgets'] ) ) {
					$orphans = array_merge( $orphans, $list );
					/* translators: 1: widget area name, 2: number of widgets. */
					$this->warnings[] = sprintf( __( 'The widget area %1$s is not in the active theme: its %2$d widgets were added to Inactive widgets.', 'import-export-by-rockstarlab' ), sanitize_text_field( (string) ( is_string( $area['name'] ?? null ) ? $area['name'] : $sidebar ) ), count( $list ) );
				} else {
					/* translators: 1: widget area name, 2: number of widgets. */
					$this->warnings[] = sprintf( __( 'The widget area %1$s is not in the active theme: its %2$d widgets were not imported.', 'import-export-by-rockstarlab' ), sanitize_text_field( (string) ( is_string( $area['name'] ?? null ) ? $area['name'] : $sidebar ) ), count( $list ) );
				}
				continue;
			}
			$planned[ $sidebar ] = $list;
		}
		if ( $orphans ) {
			// Only together with the inactive widgets of the file, which replace this site's
			// inactive widgets: appended to this site's own list, a second import would add them again.
			$planned['wp_inactive_widgets'] = array_merge( $planned['wp_inactive_widgets'] ?? [], $orphans );
		}
		if ( $skipped ) {
			$this->warnings[] = sprintf(
				/* translators: %s: list of widget types. */
				__( 'Widgets of these types are not available on this site (their plugin is not active) and were not imported: %s.', 'import-export-by-rockstarlab' ),
				implode( ', ', array_unique( $skipped ) )
			);
		}
		if ( $menus ) {
			$this->warnings[] = sprintf(
				/* translators: %s: list of menus. */
				__( 'Navigation Menu widgets show no menu, because these menus are not on this site: %s. Move the menus first, then import the settings again.', 'import-export-by-rockstarlab' ),
				implode( ', ', array_unique( $menus ) )
			);
		}
		if ( $kept ) {
			$this->warnings[] = sprintf(
				/* translators: %s: list of widget settings. */
				__( 'Kept widget settings of this site that look like secrets (keys, tokens, licences) and are never exported: %s.', 'import-export-by-rockstarlab' ),
				implode( ', ', array_slice( array_unique( $kept ), 0, 20 ) ) . ( count( array_unique( $kept ) ) > 20 ? ', …' : '' )
			);
		}
		if ( $cut ) {
			$this->warnings[] = sprintf(
				/* translators: %s: list of widgets. */
				__( 'Scripts and other code were removed from these widgets, because you do not have the right to add unfiltered HTML on this site: %s.', 'import-export-by-rockstarlab' ),
				implode( ', ', array_unique( $cut ) )
			);
		}
		$changes = [];
		foreach ( $planned as $sidebar => $list ) {
			$name      = 'wp_inactive_widgets' === $sidebar ? __( 'Inactive widgets', 'import-export-by-rockstarlab' ) : (string) ( $wp_registered_sidebars[ $sidebar ]['name'] ?? $sidebar );
			$changes[] = self::change(
				$name,
				/* translators: %d: number of widgets. */
				sprintf( _n( '%d widget', '%d widgets', count( (array) ( $current[ $sidebar ] ?? [] ) ), 'import-export-by-rockstarlab' ), count( (array) ( $current[ $sidebar ] ?? [] ) ) ),
				/* translators: %d: number of widgets. */
				sprintf( _n( '%d widget', '%d widgets', count( $list ), 'import-export-by-rockstarlab' ), count( $list ) )
			);
		}
		return [
			'changes' => $changes,
			'write'   => static function () use ( $planned ) {
				$sidebars = get_option( 'sidebars_widgets', [] );
				$sidebars = is_array( $sidebars ) ? $sidebars : [];
				$options  = [];
				$load     = static function ( $id_base ) use ( &$options ) {
					if ( ! isset( $options[ $id_base ] ) ) {
						$value                = get_option( 'widget_' . $id_base, [] );
						$options[ $id_base ] = is_array( $value ) ? $value : [];
					}
				};
				// Remove the widgets of the replaced areas, so a second import adds nothing.
				foreach ( array_keys( $planned ) as $sidebar ) {
					foreach ( (array) ( $sidebars[ $sidebar ] ?? [] ) as $widget_id ) {
						$parsed = self::parse_widget_id( $widget_id );
						if ( $parsed ) {
							$load( $parsed[0] );
							unset( $options[ $parsed[0] ][ $parsed[1] ] );
						}
					}
				}
				foreach ( $planned as $sidebar => $list ) {
					$ids = [];
					foreach ( $list as $item ) {
						list( $id_base, $instance ) = $item;
						$load( $id_base );
						$numbers                         = array_filter( array_keys( $options[ $id_base ] ), 'is_int' );
						$number                          = max( array_merge( [ 1 ], $numbers ) ) + 1;
						$options[ $id_base ][ $number ] = $instance;
						$ids[]                           = $id_base . '-' . $number;
					}
					$sidebars[ $sidebar ] = $ids;
				}
				foreach ( $options as $id_base => $value ) {
					$value['_multiwidget'] = 1;
					update_option( 'widget_' . $id_base, $value );
				}
				update_option( 'sidebars_widgets', $sidebars );
				return true;
			},
		];
	}

	/*
	 * ---------------------------------------------------------------------
	 * Values
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Point images, attachment IDs and the old site address at this site.
	 *
	 * @param mixed $value    Value.
	 * @param array $context  Context (id_map, url_map, source).
	 * @param bool  $by_keys  Map numbers in image-like keys (theme mods).
	 * @param int   $depth    Depth.
	 * @param bool  $image    Parent key holds an image.
	 * @return mixed
	 */
	private function translate( $value, array $context, $by_keys, $depth = 0, $image = false ) {
		if ( $depth > 40 ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$is_image = is_string( $key ) && self::image_key( $key );
				$slot     = $image && ( is_int( $key ) || in_array( $key, [ 'desktop', 'tablet', 'mobile', 'id' ], true ) );
				if ( ( ( $by_keys && $is_image ) || 'attachment_id' === $key || $slot ) && ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) && (int) $item > 0 ) {
					$mapped        = $this->map_id( (int) $item, $context );
					$value[ $key ] = is_string( $item ) ? (string) $mapped : $mapped;
					continue;
				}
				if ( 'ids' === $key && is_array( $item ) ) {
					$value[ $key ] = array_values( array_filter( array_map( function ( $id ) use ( $context ) {
						return is_numeric( $id ) ? $this->map_id( (int) $id, $context ) : 0;
					}, $item ) ) );
					continue;
				}
				$value[ $key ] = $this->translate( $item, $context, $by_keys, $depth + 1, $by_keys && $is_image );
			}
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( $context['url_map'] ) {
			$value = strtr( $value, $context['url_map'] );
		}
		if ( $context['id_map'] && ( false !== strpos( $value, 'wp-image-' ) || false !== strpos( $value, '"id":' ) ) ) {
			$ids   = $context['id_map'];
			$value = preg_replace_callback(
				'/(<!--\s+wp:(?:image|cover|media-text|gallery)\s+\{[^}]*?"(?:id|mediaId)":)(\d+)|(wp-image-)(\d+)/',
				static function ( $m ) use ( $ids ) {
					if ( '' !== ( $m[1] ?? '' ) ) {
						return $m[1] . ( $ids[ (int) $m[2] ] ?? $m[2] );
					}
					return $m[3] . ( $ids[ (int) $m[4] ] ?? $m[4] );
				},
				$value
			);
		}
		if ( '' !== $context['source'] && $context['source'] !== self::target_domain() ) {
			$value = Content_Sync_Replacer::replace_text_public( $value, $context['source'], self::target_domain() );
		}
		return $value;
	}

	/**
	 * URL without its scheme (//host/path).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function without_scheme( $url ) {
		return preg_replace( '#^https?:#i', '', (string) $url );
	}

	/**
	 * Attachment ID of this site for a source attachment ID (0 when the image is not here).
	 *
	 * @param int   $id      Source ID.
	 * @param array $context Context.
	 * @return int
	 */
	private function map_id( $id, array $context ) {
		if ( isset( $context['id_map'][ $id ] ) ) {
			return (int) $context['id_map'][ $id ];
		}
		// Only images of the file are translated; any other number is left as it is.
		return isset( $context['source_ids'][ $id ] ) && ! $context['dry'] ? 0 : $id;
	}

	/**
	 * Marker of a refused value.
	 *
	 * @return \stdClass
	 */
	private static function refused() {
		static $marker = null;
		if ( null === $marker ) {
			$marker = new \stdClass();
		}
		return $marker;
	}

	/**
	 * Refuse serialized strings and objects; without unfiltered_html, run strings through kses.
	 *
	 * @param mixed $value   Value.
	 * @param bool  $html    The importer may add unfiltered HTML.
	 * @param int   $cut     Number of strings that lost code (increased).
	 * @param int   $depth   Depth.
	 * @return mixed Cleaned value, or self::refused() when the value is refused.
	 */
	private function clean_value( $value, $html, &$cut, $depth = 0 ) {
		if ( $depth > 40 || is_object( $value ) ) {
			return self::refused();
		}
		if ( is_array( $value ) ) {
			$out = [];
			foreach ( $value as $key => $item ) {
				$item = $this->clean_value( $item, $html, $cut, $depth + 1 );
				if ( self::refused() !== $item ) {
					$out[ $key ] = $item;
				}
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			if ( is_serialized( $value ) ) {
				return self::refused(); // Never unserialized; a serialized string has no place in these settings.
			}
			if ( ! $html && false !== strpos( $value, '<' ) ) {
				$kept = wp_kses_post( $value );
				if ( $kept !== $value ) {
					++$cut;
				}
				return $kept;
			}
		}
		return $value;
	}
}
