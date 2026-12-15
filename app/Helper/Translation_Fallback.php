<?php
/**
 * Translation fallback
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Fills the gaps of a language pack (wp-content/languages/plugins/) with the translations that
 * ship inside the plugin: strings missing from the pack show in the plugin's own language file,
 * strings present in the pack always come from the pack.
 */
class Translation_Fallback {

	/** @var string Text domain. */
	private $domain;

	/** @var string Absolute path of the plugin's languages directory, no trailing slash. */
	private $dir;

	/**
	 * @param string $domain Text domain.
	 * @param string $dir    Plugin languages directory.
	 */
	public function __construct( $domain, $dir ) {
		$this->domain = $domain;
		$this->dir    = untrailingslashit( $dir );
	}

	/**
	 * Registers the hooks and merges the bundled files for the current locale.
	 */
	public function register() {
		add_action( 'change_locale', array( $this, 'merge_php' ) );
		add_filter( 'load_script_translations', array( $this, 'merge_script' ), 10, 4 );
		$this->merge_php();
	}

	/**
	 * PHP strings: loads the pack first (just-in-time), then appends the bundled .mo to the same
	 * domain. WP_Translation_Controller looks files up in load order, so the pack wins.
	 */
	public function merge_php() {
		if ( ! class_exists( '\WP_Translation_Controller' ) ) {
			return;
		}
		$locale = determine_locale();
		$mo     = $this->dir . '/' . $this->domain . '-' . $locale . '.mo';
		if ( ! is_readable( $mo ) ) {
			return;
		}
		// Triggers the just-in-time load of the pack (or of the bundled file when there is no pack).
		translate( '', $this->domain );
		\WP_Translation_Controller::get_instance()->load_file( $mo, $this->domain, $locale );
	}

	/**
	 * Script (JSON) strings: WordPress reads one JSON file per script. Merges the bundled and the pack
	 * file of that script, pack entries win.
	 *
	 * @param string       $translations JSON of the file WordPress picked.
	 * @param string|false $file         Its path.
	 * @param string       $handle       Script handle.
	 * @param string       $domain       Text domain.
	 * @return string
	 */
	public function merge_script( $translations, $file, $handle, $domain ) {
		if ( $domain !== $this->domain || ! is_string( $file ) || '' === $file ) {
			return $translations;
		}
		$name   = basename( $file );
		$pack   = WP_LANG_DIR . '/plugins/' . $name;
		$bundle = $this->dir . '/' . $name;
		if ( ! is_readable( $pack ) || ! is_readable( $bundle ) || realpath( $pack ) === realpath( $bundle ) ) {
			return $translations;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$pack_data   = json_decode( (string) file_get_contents( $pack ), true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bundle_data = json_decode( (string) file_get_contents( $bundle ), true );
		if ( ! is_array( $pack_data ) || ! is_array( $bundle_data ) ) {
			return $translations;
		}
		$key = isset( $pack_data['locale_data'][ $this->domain ] ) ? $this->domain : 'messages';
		$bkey = isset( $bundle_data['locale_data'][ $this->domain ] ) ? $this->domain : 'messages';
		if ( ! isset( $pack_data['locale_data'][ $key ], $bundle_data['locale_data'][ $bkey ] ) ) {
			return $translations;
		}
		$pack_data['locale_data'][ $key ] += $bundle_data['locale_data'][ $bkey ];
		return (string) wp_json_encode( $pack_data );
	}
}
