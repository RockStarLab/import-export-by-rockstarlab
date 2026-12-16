<?php
/**
 * SEO plugins without a field group of their own (All in One SEO, SEOPress, The SEO Framework)
 * as field providers of the import and export wizards.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

use RockStarLab\ImportExport\Service\Field_Provider;
use RockStarLab\ImportExport\Service\Field_Providers;

defined( 'ABSPATH' ) || exit;

/**
 * One SEO plugin: the same short list of fields for each (title, description, canonical URL,
 * noindex, nofollow, Open Graph and X title, description and image, keyphrase), one column each.
 *
 * Columns start with the plugin ID ("aioseo_title", "seopress_title", "tsf_title"). The general
 * Field_Providers glue lists them on step 4 of the import and step 3 of the export, exports them,
 * writes them after the post is saved (an empty cell keeps the stored value), logs a bad value
 * with its row and shows them in the dry run. Yoast SEO and Rank Math keep their own groups.
 *
 * Field types:
 *  - text, textarea: plain text;
 *  - url: an address (canonical URL);
 *  - robots: yes / no / default;
 *  - image: an image URL; a file of another site is downloaded when the import downloads media.
 */
abstract class Seo_Plugin_Fields extends Field_Provider {

	/**
	 * Whether the running import downloads media (null: no import is running).
	 *
	 * @var bool|null
	 */
	private static $download_media = null;

	/**
	 * Hook the providers and the Content Sync of All in One SEO.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'rsl_ie_field_providers', [ __CLASS__, 'add_providers' ] );
		// Before Field_Providers writes the cells (priority 20): note whether the import downloads media.
		add_action( 'rsl_ie_import_item_saved', [ __CLASS__, 'note_importer' ], 5, 3 );
		Seo_Aioseo_Fields::register_sync();
	}

	/**
	 * The SEO providers.
	 *
	 * @return Seo_Plugin_Fields[]
	 */
	public static function providers() {
		return [ new Seo_Aioseo_Fields(), new Seo_Seopress_Fields(), new Seo_Tsf_Fields() ];
	}

	/**
	 * Filter rsl_ie_field_providers.
	 *
	 * @param array $providers Providers.
	 * @return array
	 */
	public static function add_providers( $providers ) {
		$providers = is_array( $providers ) ? $providers : [];
		foreach ( self::providers() as $provider ) {
			$providers[] = $provider;
		}
		return $providers;
	}

	/**
	 * Remember whether the import that saved this row downloads media.
	 *
	 * @param int   $id       Saved object.
	 * @param array $item     Row.
	 * @param mixed $importer Importer.
	 * @return void
	 */
	public static function note_importer( $id, $item = [], $importer = null ) {
		unset( $id, $item );
		self::$download_media = is_object( $importer ) && method_exists( $importer, 'downloads_media' ) ? (bool) $importer->downloads_media() : null;
	}

	/**
	 * Fields of the plugin: name => [ label, type, meta ]. A field kept in post meta names its
	 * meta key ("meta"), an image also the key of its attachment ID ("id_meta") and of its size
	 * ("size_meta": [ width key, height key ]); a robots field the stored value of "yes", "no"
	 * and "default" ("robots", null: no meta).
	 *
	 * @return array<string,array>
	 */
	abstract protected function fields();

	/**
	 * Stored value of a field as a cell.
	 *
	 * @param int    $post_id Post.
	 * @param string $name    Field.
	 * @return string
	 */
	protected function read( $post_id, $name ) {
		$field = $this->fields()[ $name ];
		$value = get_post_meta( (int) $post_id, $field['meta'], true );
		if ( 'robots' === $field['type'] ) {
			foreach ( [ 'yes', 'no', 'default' ] as $cell ) {
				$stored = $field['robots'][ $cell ];
				if ( null !== $stored && (string) $stored === (string) $value ) {
					return 'default' === $cell ? '' : $cell;
				}
			}
			// No meta: what "no" means when the plugin stores nothing for it, else the default.
			return null === $field['robots']['no'] && null === $field['robots']['default'] ? 'no' : '';
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Store a prepared value.
	 *
	 * @param int    $post_id Post.
	 * @param string $name    Field.
	 * @param mixed  $value   Prepared value (an image is [ url, id ]).
	 * @return true|\WP_Error
	 */
	protected function write( $post_id, $name, $value ) {
		$field = $this->fields()[ $name ];
		if ( 'robots' === $field['type'] ) {
			$stored = $field['robots'][ (string) $value ] ?? null;
			return self::set_meta( $post_id, $field['meta'], $stored );
		}
		if ( 'image' === $field['type'] ) {
			$url = is_array( $value ) ? (string) ( $value['url'] ?? '' ) : (string) $value;
			$id  = is_array( $value ) ? (int) ( $value['id'] ?? 0 ) : 0;
			self::set_meta( $post_id, $field['meta'], '' !== $url ? $url : null );
			if ( ! empty( $field['id_meta'] ) ) {
				// A string: SEO plugins sanitize the ID as text.
				self::set_meta( $post_id, $field['id_meta'], $id > 0 ? (string) $id : null );
			}
			if ( ! empty( $field['size_meta'] ) ) {
				$data = $id > 0 ? wp_get_attachment_metadata( $id ) : [];
				self::set_meta( $post_id, $field['size_meta'][0], ! empty( $data['width'] ) ? (string) (int) $data['width'] : null );
				self::set_meta( $post_id, $field['size_meta'][1], ! empty( $data['height'] ) ? (string) (int) $data['height'] : null );
			}
			return true;
		}
		return self::set_meta( $post_id, $field['meta'], '' !== (string) $value ? (string) $value : null );
	}

	/**
	 * Update a post meta value, or delete it for null.
	 *
	 * @param int         $post_id Post.
	 * @param string      $key     Meta key.
	 * @param string|null $value   Value.
	 * @return true
	 */
	public static function set_meta( $post_id, $key, $value ) {
		if ( null === $value ) {
			delete_post_meta( (int) $post_id, $key );
		} else {
			// SEOPress registers sanitize_text_field() for its meta, which would cut "%xx" out of variables; the value is already clean.
			$hook  = 'sanitize_post_meta_' . $key;
			$saved = isset( $GLOBALS['wp_filter'][ $hook ] ) ? clone $GLOBALS['wp_filter'][ $hook ] : null;
			remove_all_filters( $hook );
			update_post_meta( (int) $post_id, $key, wp_slash( $value ) );
			if ( null !== $saved ) {
				$GLOBALS['wp_filter'][ $hook ] = $saved;
			}
		}
		return true;
	}

	/**
	 * Labels shared by the three plugins.
	 *
	 * @return array<string,string>
	 */
	protected static function labels() {
		return [
			'title'               => __( 'SEO title', 'import-export-by-rockstarlab' ),
			'description'         => __( 'Meta description', 'import-export-by-rockstarlab' ),
			'canonical'           => __( 'Canonical URL', 'import-export-by-rockstarlab' ),
			'noindex'             => __( 'Noindex (yes, no, default)', 'import-export-by-rockstarlab' ),
			'nofollow'            => __( 'Nofollow (yes, no, default)', 'import-export-by-rockstarlab' ),
			'og_title'            => __( 'Open Graph title', 'import-export-by-rockstarlab' ),
			'og_description'      => __( 'Open Graph description', 'import-export-by-rockstarlab' ),
			'og_image'            => __( 'Open Graph image', 'import-export-by-rockstarlab' ),
			'twitter_title'       => __( 'X (Twitter) title', 'import-export-by-rockstarlab' ),
			'twitter_description' => __( 'X (Twitter) description', 'import-export-by-rockstarlab' ),
			'twitter_image'       => __( 'X (Twitter) image', 'import-export-by-rockstarlab' ),
			'social_image'        => __( 'Social image (Open Graph and X)', 'import-export-by-rockstarlab' ),
			'keyphrase'           => __( 'Focus keyphrase', 'import-export-by-rockstarlab' ),
		];
	}

	/**
	 * Fields of a post type: every post type a visitor can open.
	 *
	 * @param array $target Target.
	 * @return array
	 */
	public function groups( array $target ) {
		$type = (string) ( $target['subtype'] ?? '' );
		if ( '' === $type || 'attachment' === $type || ! post_type_exists( $type ) || ! is_post_type_viewable( $type ) ) {
			return [];
		}
		$fields = [];
		foreach ( $this->fields() as $name => $field ) {
			$kind = self::KIND_TEXT;
			if ( 'image' === $field['type'] ) {
				$kind = self::KIND_MEDIA;
			} elseif ( 'robots' === $field['type'] ) {
				$kind = self::KIND_CHOICE;
			}
			$fields[] = [
				'name'  => $name,
				'label' => $field['label'],
				'type'  => $field['type'],
				'kind'  => $kind,
			];
		}
		return [
			[
				'id'     => 'seo',
				'title'  => '',
				'fields' => $fields,
			],
		];
	}

	/**
	 * Export cell.
	 *
	 * @param array  $target Target.
	 * @param string $name   Field.
	 * @return string|null
	 */
	public function export_value( array $target, $name ) {
		if ( ! isset( $this->fields()[ $name ] ) ) {
			return null;
		}
		return (int) ( $target['id'] ?? 0 ) > 0 ? (string) $this->read( (int) $target['id'], (string) $name ) : '';
	}

	/**
	 * Turn a cell into a stored value.
	 *
	 * @param array  $target  Target.
	 * @param string $name    Field.
	 * @param string $cell    Cell.
	 * @param bool   $dry_run Dry run.
	 * @return array|\WP_Error
	 */
	public function prepare_value( array $target, $name, $cell, $dry_run ) {
		$fields = $this->fields();
		if ( ! isset( $fields[ $name ] ) ) {
			/* translators: %s: column name. */
			return new \WP_Error( 'rsl_ie_seo_unknown_field', sprintf( __( 'unknown column %s', 'import-export-by-rockstarlab' ), $name ) );
		}
		$cell = trim( (string) $cell );
		$type = $fields[ $name ]['type'];
		if ( 'robots' === $type ) {
			$value = self::robots_value( $cell );
			if ( null === $value ) {
				return self::skipped(
					/* translators: %s: value from the file. */
					sprintf( __( '"%s" is not one of: yes, no, default. The value was not changed.', 'import-export-by-rockstarlab' ), $cell )
				);
			}
			return self::prepared( $value, $value );
		}
		if ( 'url' === $type ) {
			$url = self::http_url( $cell );
			if ( '' === $url ) {
				/* translators: %s: value from the file. */
				return self::skipped( sprintf( __( '"%s" is not a URL. The value was not changed.', 'import-export-by-rockstarlab' ), $cell ) );
			}
			return self::prepared( $url, $url );
		}
		if ( 'image' === $type ) {
			return $this->prepare_image( (int) ( $target['id'] ?? 0 ), $cell, $dry_run );
		}
		$value = self::clean_text( $cell, 'textarea' === $type );
		return self::prepared( $value, $value );
	}

	/**
	 * A cell as an http(s) address, checked by its form only: scheme http or https and a valid
	 * host name or IP. The host is not looked up (wp_http_validate_url() does a DNS lookup and
	 * refuses a domain of a new site or a staging copy that has no DNS yet).
	 *
	 * @param string $cell Cell.
	 * @return string Clean URL, or '' when the cell is not one.
	 */
	public static function http_url( $cell ) {
		$cell = trim( (string) $cell );
		if ( ! preg_match( '#^https?://#i', $cell ) ) {
			return '';
		}
		$url = esc_url_raw( $cell, [ 'http', 'https' ] );
		// The host by hand: parse_url() mangles the bytes of a non-Latin domain name.
		$host = preg_match( '#^https?://(?:[^/?\#@]*@)?(\[[^\]]+\]|[^/?\#:]+)#i', $url, $m ) ? $m[1] : '';
		if ( '' === $host ) {
			return '';
		}
		$ip    = '[' === $host[0] ? (bool) filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) : (bool) filter_var( $host, FILTER_VALIDATE_IP );
		// Letters of any script: an international domain name may come without punycode.
		$label = '[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?';
		if ( ! $ip && ( strlen( $host ) > 253 || ! preg_match( '/^' . $label . '(?:\.' . $label . ')*\.?$/u', $host ) ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Sanitize a text value but keep "%": sanitize_text_field() strips "%xx" octets and would break
	 * template variables such as %%cf_price%%.
	 *
	 * @param string $text     Text.
	 * @param bool   $textarea Keep line breaks.
	 * @return string
	 */
	public static function clean_text( $text, $textarea = false ) {
		$text = str_replace( '%', '__rsl_ie_pct__', (string) $text );
		$text = $textarea ? sanitize_textarea_field( $text ) : sanitize_text_field( $text );
		return str_replace( '__rsl_ie_pct__', '%', $text );
	}

	/**
	 * Write a prepared value.
	 *
	 * @param array  $target Target.
	 * @param string $name   Field.
	 * @param mixed  $value  Value.
	 * @return true|\WP_Error
	 */
	public function save_value( array $target, $name, $value ) {
		$post_id = (int) ( $target['id'] ?? 0 );
		if ( $post_id < 1 || ! isset( $this->fields()[ $name ] ) ) {
			return new \WP_Error( 'rsl_ie_seo_no_post', __( 'there is no post to save the value to', 'import-export-by-rockstarlab' ) );
		}
		return $this->write( $post_id, (string) $name, $value );
	}

	/**
	 * Image cell: a file of this site stays; a file of another site is downloaded into the media
	 * library when the import downloads media, else the URL is kept as it is.
	 *
	 * @param int    $post_id Post (parent of a downloaded file).
	 * @param string $cell    URL.
	 * @param bool   $dry_run Dry run: nothing is downloaded.
	 * @return array|\WP_Error
	 */
	protected function prepare_image( $post_id, $cell, $dry_run ) {
		$url = self::http_url( $cell );
		if ( '' === $url ) {
			/* translators: %s: value from the file. */
			return self::skipped( sprintf( __( '"%s" is not an image URL. The value was not changed.', 'import-export-by-rockstarlab' ), $cell ) );
		}
		if ( $dry_run ) {
			return self::prepared(
				[
					'url' => $url,
					'id'  => 0,
				],
				$url
			);
		}
		$image = self::local_image( $url, $post_id, false !== self::$download_media );
		$out   = self::prepared( $image, $image['url'] );
		if ( '' !== $image['error'] ) {
			$out['warnings'][] = $image['error'];
		}
		return $out;
	}

	/**
	 * The image of a URL on this site.
	 *
	 * @param string $url      Image URL.
	 * @param int    $post_id  Parent of a downloaded file.
	 * @param bool   $download Download a file of another site.
	 * @return array{url:string,id:int,error:string} The URL to store and its attachment (0: none).
	 */
	public static function local_image( $url, $post_id = 0, $download = true ) {
		$url   = esc_url_raw( (string) $url );
		$local = '' !== $url ? Content_Sync_Media::attachment_url_to_original_postid( $url ) : 0;
		if ( $local > 0 ) {
			return [
				'url'   => $url,
				'id'    => (int) $local,
				'error' => '',
			];
		}
		if ( '' === $url || ! $download ) {
			return [
				'url'   => $url,
				'id'    => 0,
				'error' => '',
			];
		}
		$id = Field_Providers::media_id( $url, (int) $post_id );
		if ( is_wp_error( $id ) ) {
			return [
				'url'   => $url,
				'id'    => 0,
				'error' => $id->get_error_message() . ' ' . __( 'The URL was kept.', 'import-export-by-rockstarlab' ),
			];
		}
		$local_url = (string) wp_get_attachment_url( (int) $id );
		return [
			'url'   => '' !== $local_url ? $local_url : $url,
			'id'    => (int) $id,
			'error' => '',
		];
	}

	/**
	 * Value of a robots cell: yes, no, default, or null for anything else.
	 *
	 * @param string $cell Cell.
	 * @return string|null
	 */
	public static function robots_value( $cell ) {
		$cell = strtolower( trim( (string) $cell ) );
		if ( in_array( $cell, [ 'yes', 'y', '1', 'true', 'on', 'noindex', 'nofollow' ], true ) ) {
			return 'yes';
		}
		if ( in_array( $cell, [ 'no', 'n', '0', 'false', 'off', 'index', 'follow', '-1' ], true ) ) {
			return 'no';
		}
		if ( 'default' === $cell ) {
			return 'default';
		}
		return null;
	}

	/**
	 * One field of fields(): its label, cell type (text, textarea, url, robots, image), the post
	 * meta key it is stored in (meta-based plugins) and extra keys (robots map, id_meta, size_meta).
	 *
	 * @param string $label Label.
	 * @param string $type  Cell type.
	 * @param string $meta  Post meta key ('' when the plugin keeps the value elsewhere).
	 * @param array  $extra Extra keys.
	 * @return array
	 */
	protected static function field( $label, $type, $meta = '', array $extra = [] ) {
		return array_merge(
			[
				'label' => (string) $label,
				'type'  => (string) $type,
				'meta'  => (string) $meta,
			],
			$extra
		);
	}

	/**
	 * Result of prepare_value for a good cell.
	 *
	 * @param mixed  $value   Value.
	 * @param string $display Text of the dry run.
	 * @return array
	 */
	protected static function prepared( $value, $display ) {
		return [
			'value'    => $value,
			'display'  => (string) $display,
			'warnings' => [],
			'skip'     => false,
		];
	}

	/**
	 * Result of prepare_value for a cell that is not written.
	 *
	 * @param string $warning Why.
	 * @return array
	 */
	protected static function skipped( $warning ) {
		return [
			'value'    => null,
			'display'  => '',
			'warnings' => [ (string) $warning ],
			'skip'     => true,
		];
	}
}
