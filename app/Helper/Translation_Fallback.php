<?php
/**
 * Translation fallback
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the translations that ship inside the plugin win over a language pack
 * (wp-content/languages/plugins/) and over other files of the same text domain: the bundled
 * files are complete and follow every release, a pack from translate.wordpress.org can lag
 * behind or miss strings. Strings missing from the bundled file still come from the other files.
 */
class Translation_Fallback {

	/** @var string Text domain. */
	private $domain;

	/** @var string Absolute path of the bundled languages directory, no trailing slash. */
	private $dir;

	/** @var string[] Other directories with files of this domain, loaded after the bundled one. */
	private $extra_dirs;

	/**
	 * @param string   $domain     Text domain.
	 * @param string   $dir        Bundled languages directory.
	 * @param string[] $extra_dirs Other directories that hold files of the domain (besides WP_LANG_DIR/plugins).
	 */
	public function __construct( $domain, $dir, array $extra_dirs = array() ) {
		$this->domain     = $domain;
		$this->dir        = untrailingslashit( $dir );
		$this->extra_dirs = array_map( 'untrailingslashit', $extra_dirs );
	}

	/**
	 * Registers the hooks and loads the files of the current locale.
	 */
	public function register() {
		add_action( 'change_locale', array( $this, 'merge_php' ) );
		add_filter( 'load_script_translations', array( $this, 'merge_script' ), 10, 4 );
		$this->merge_php();
	}

	/**
	 * PHP strings: loads the bundled .mo first, then the language pack and the other files.
	 * WordPress looks a string up in the files of a domain in load order, so the bundled file wins.
	 */
	public function merge_php() {
		$locale = determine_locale();
		$bundle = $this->dir . '/' . $this->domain . '-' . $locale . '.mo';
		if ( ! is_readable( $bundle ) ) {
			return;
		}
		// A reloadable unload keeps the files of the locale in the controller: drop them too,
		// or a pack loaded earlier (just-in-time) would stay in front of the bundled file.
		if ( class_exists( '\WP_Translation_Controller' ) ) {
			\WP_Translation_Controller::get_instance()->unload_textdomain( $this->domain, $locale );
		}
		unload_textdomain( $this->domain, true );
		load_textdomain( $this->domain, $bundle, $locale );

		$dirs = array_merge( array( WP_LANG_DIR . '/plugins' ), $this->extra_dirs );
		$seen = array( realpath( $bundle ) );
		foreach ( $dirs as $dir ) {
			$mo = $dir . '/' . $this->domain . '-' . $locale . '.mo';
			$php = substr( $mo, 0, -3 ) . '.l10n.php';
			if ( ! is_readable( $mo ) && ! is_readable( $php ) ) {
				continue;
			}
			$real = is_readable( $mo ) ? realpath( $mo ) : realpath( $php );
			if ( in_array( $real, $seen, true ) ) {
				continue;
			}
			$seen[] = $real;
			load_textdomain( $this->domain, $mo, $locale );
		}
	}

	/**
	 * Script (JSON) strings: WordPress reads one JSON file per script, the bundled one first.
	 * Adds the strings that only the language pack file of that script has; bundled entries win.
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
		$pack_data = json_decode( (string) file_get_contents( $pack ), true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bundle_data = json_decode( (string) file_get_contents( $bundle ), true );
		if ( ! is_array( $pack_data ) || ! is_array( $bundle_data ) ) {
			return $translations;
		}
		$pkey = isset( $pack_data['locale_data'][ $this->domain ] ) ? $this->domain : 'messages';
		$bkey = isset( $bundle_data['locale_data'][ $this->domain ] ) ? $this->domain : 'messages';
		if ( ! isset( $pack_data['locale_data'][ $pkey ], $bundle_data['locale_data'][ $bkey ] ) ) {
			return $translations;
		}
		$bundle_data['locale_data'][ $bkey ] += $pack_data['locale_data'][ $pkey ];
		return (string) wp_json_encode( $bundle_data );
	}
}
