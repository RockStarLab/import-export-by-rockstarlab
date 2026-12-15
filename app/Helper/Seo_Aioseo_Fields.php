<?php
/**
 * All in One SEO fields of posts in the import and export wizards and in Content Sync.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * All in One SEO keeps the SEO settings of a post in its own table (aioseo_posts). The _aioseo_*
 * post meta is only a copy for translation plugins: AIOSEO does not read it back, so writing the
 * meta would change nothing on the page. Values are read with AIOSEO's Post model (getPost) and
 * saved with Post::savePost, the call its own editor and REST API use: it saves only the keys it
 * gets, sanitizes them, keeps the meta copy and the image data up to date and fires its hooks.
 *
 * Robots: noindex and nofollow apply when the post does not use the site default, so "yes" and
 * "no" switch the post to its own robots settings and "default" back to the site default.
 */
class Seo_Aioseo_Fields extends Seo_Plugin_Fields {

	/** Post payload key of the AIOSEO settings in Content Sync. */
	const SYNC_KEY = 'rsl_ie_aioseo';

	/** AIOSEO post model. */
	const MODEL = '\\AIOSEO\\Plugin\\Common\\Models\\Post';

	/**
	 * Provider ID (start of the column names).
	 *
	 * @return string
	 */
	public function id() {
		return 'aioseo';
	}

	/**
	 * Plugin name.
	 *
	 * @return string
	 */
	public function label() {
		return 'All in One SEO';
	}

	/**
	 * Whether All in One SEO is active and has the post model.
	 *
	 * @return bool
	 */
	public function is_active() {
		return function_exists( 'aioseo' ) && class_exists( self::MODEL ) && method_exists( self::MODEL, 'savePost' );
	}

	/**
	 * Fields.
	 *
	 * @return array<string,array>
	 */
	protected function fields() {
		$labels = self::labels();
		return [
			'title'               => self::field( $labels['title'], 'text' ),
			'description'         => self::field( $labels['description'], 'textarea' ),
			'canonical'           => self::field( $labels['canonical'], 'url' ),
			'noindex'             => self::field( $labels['noindex'], 'robots' ),
			'nofollow'            => self::field( $labels['nofollow'], 'robots' ),
			'og_title'            => self::field( $labels['og_title'], 'text' ),
			'og_description'      => self::field( $labels['og_description'], 'textarea' ),
			'og_image'            => self::field( $labels['og_image'], 'image' ),
			'twitter_title'       => self::field( $labels['twitter_title'], 'text' ),
			'twitter_description' => self::field( $labels['twitter_description'], 'textarea' ),
			'twitter_image'       => self::field( $labels['twitter_image'], 'image' ),
			'keyphrase'           => self::field( $labels['keyphrase'], 'text' ),
		];
	}

	/**
	 * AIOSEO data of a post.
	 *
	 * @param int $post_id Post.
	 * @return object|null
	 */
	private static function model( $post_id ) {
		$class = self::MODEL;
		try {
			$post = $class::getPost( (int) $post_id );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_object( $post ) ? $post : null;
	}

	/**
	 * Stored value of a field as a cell.
	 *
	 * @param int    $post_id Post.
	 * @param string $name    Field.
	 * @return string
	 */
	protected function read( $post_id, $name ) {
		$post = self::model( $post_id );
		if ( ! $post ) {
			return '';
		}
		switch ( $name ) {
			case 'canonical':
				return (string) $post->canonical_url;
			case 'noindex':
			case 'nofollow':
				if ( ! empty( $post->robots_default ) ) {
					return '';
				}
				return empty( $post->{'robots_' . $name} ) ? 'no' : 'yes';
			case 'og_image':
				return 'custom_image' === $post->og_image_type ? (string) $post->og_image_custom_url : '';
			case 'twitter_image':
				return empty( $post->twitter_use_og ) && 'custom_image' === $post->twitter_image_type ? (string) $post->twitter_image_custom_url : '';
			case 'keyphrase':
				return self::keyphrase( $post );
			default:
				return is_scalar( $post->{$name} ?? null ) ? (string) $post->{$name} : '';
		}
	}

	/**
	 * Focus keyphrase: the focus_keyword column (AIOSEO 5), else the older keyphrases JSON.
	 *
	 * @param object $post AIOSEO post.
	 * @return string
	 */
	private static function keyphrase( $post ) {
		$class = self::MODEL;
		if ( method_exists( $class, 'getKeywordColumnsWithLegacyFallback' ) ) {
			$columns = $class::getKeywordColumnsWithLegacyFallback( $post );
			return is_string( $columns['focus_keyword'] ?? null ) ? $columns['focus_keyword'] : '';
		}
		$phrases = is_string( $post->keyphrases ) ? json_decode( $post->keyphrases, true ) : json_decode( (string) wp_json_encode( $post->keyphrases ), true );
		return is_array( $phrases ) && isset( $phrases['focus']['keyphrase'] ) && is_scalar( $phrases['focus']['keyphrase'] ) ? (string) $phrases['focus']['keyphrase'] : '';
	}

	/**
	 * Store a prepared value.
	 *
	 * @param int    $post_id Post.
	 * @param string $name    Field.
	 * @param mixed  $value   Value.
	 * @return true|\WP_Error
	 */
	protected function write( $post_id, $name, $value ) {
		return self::save( $post_id, $this->save_data( $post_id, $name, $value ) );
	}

	/**
	 * Keys of Post::savePost for one field.
	 *
	 * @param int    $post_id Post.
	 * @param string $name    Field.
	 * @param mixed  $value   Prepared value ('' clears the field).
	 * @return array
	 */
	private function save_data( $post_id, $name, $value ) {
		switch ( $name ) {
			case 'canonical':
				return [ 'canonicalUrl' => (string) $value ];
			case 'noindex':
			case 'nofollow':
				if ( 'yes' !== $value && 'no' !== $value ) {
					return [ 'default' => true ];
				}
				return [
					'default' => false,
					$name     => 'yes' === $value,
				];
			case 'og_image':
				$url = is_array( $value ) ? (string) ( $value['url'] ?? '' ) : (string) $value;
				return '' === $url ? [ 'og_image_type' => 'default' ] : [
					'og_image_type'       => 'custom_image',
					'og_image_custom_url' => $url,
				];
			case 'twitter_image':
				$url = is_array( $value ) ? (string) ( $value['url'] ?? '' ) : (string) $value;
				return '' === $url ? [ 'twitter_image_type' => 'default' ] : [
					'twitter_use_og'           => false,
					'twitter_image_type'       => 'custom_image',
					'twitter_image_custom_url' => $url,
				];
			case 'twitter_title':
			case 'twitter_description':
				// Own X texts: AIOSEO shows them only when X does not reuse the Open Graph data.
				return '' === (string) $value ? [ $name => '' ] : [
					$name            => (string) $value,
					'twitter_use_og' => false,
				];
			case 'keyphrase':
				$data  = [ 'focus_keyword' => (string) $value ];
				$class = self::MODEL;
				$post  = self::model( $post_id );
				if ( $post && method_exists( $class, 'getKeyphrasesFromKeywordColumns' ) ) {
					// The keyphrases JSON is what the editor sidebar and the analysis read.
					$data['keyphrases'] = $class::getKeyphrasesFromKeywordColumns( (string) $value, $post->additional_keywords ?? null, $post->keyphrases ?? null, $post->truseo ?? null );
				} elseif ( $post ) {
					$data['keyphrases'] = [
						'focus'      => [ 'keyphrase' => (string) $value ],
						'additional' => [],
					];
				}
				return $data;
			default:
				return [ $name => (string) $value ];
		}
	}

	/**
	 * Save with AIOSEO.
	 *
	 * @param int   $post_id Post.
	 * @param array $data    Post::savePost data.
	 * @return true|\WP_Error
	 */
	private static function save( $post_id, array $data ) {
		if ( ! $data ) {
			return true;
		}
		$class = self::MODEL;
		try {
			$error = $class::savePost( (int) $post_id, $data );
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
		}
		if ( is_string( $error ) && '' !== $error ) {
			/* translators: %s: error of All in One SEO. */
			return new \WP_Error( 'rsl_ie_aioseo_save', sprintf( __( 'All in One SEO did not save the value: %s', 'import-export-by-rockstarlab' ), $error ) );
		}
		return true;
	}

	// ── Content Sync ───────────────────────────────────────────────────────────

	/**
	 * Hook Content Sync: the sender adds the AIOSEO settings to a post, the receiver saves them.
	 *
	 * @return void
	 */
	public static function register_sync() {
		add_filter( 'rsl_ie_sync_post_payload', [ __CLASS__, 'sync_payload' ], 10, 2 );
		add_action( 'rsl_ie_sync_post_received', [ __CLASS__, 'sync_received' ], 10, 2 );
	}

	/**
	 * Sender: AIOSEO settings of a post, as the cells of a file export.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function sync_payload( $post_data, $post ) {
		$self = new self();
		if ( ! is_array( $post_data ) || ! $post instanceof \WP_Post || ! $self->is_active() ) {
			return $post_data;
		}
		$values = [];
		foreach ( array_keys( $self->fields() ) as $name ) {
			$values[ $name ] = $self->read( (int) $post->ID, $name );
		}
		if ( array_filter( $values, 'strlen' ) ) {
			$post_data[ self::SYNC_KEY ] = [
				'site'   => untrailingslashit( home_url() ),
				'values' => $values,
			];
		}
		return $post_data;
	}

	/**
	 * Receiver: save the AIOSEO settings of a received post. Addresses of the sending site point
	 * at this site; images are the copies in this media library (downloaded when missing).
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 * @return void
	 */
	public static function sync_received( $post_id, $post_data ) {
		$sync = is_array( $post_data ) ? ( $post_data[ self::SYNC_KEY ] ?? null ) : null;
		$self = new self();
		if ( ! is_array( $sync ) || ! is_array( $sync['values'] ?? null ) || ! $self->is_active() || ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		$source = untrailingslashit( esc_url_raw( (string) ( $sync['site'] ?? '' ) ) );
		$fields = $self->fields();
		$data   = [];
		foreach ( $sync['values'] as $name => $cell ) {
			if ( ! is_string( $name ) || ! isset( $fields[ $name ] ) || ! is_scalar( $cell ) ) {
				continue;
			}
			$cell = trim( (string) $cell );
			$type = $fields[ $name ]['type'];
			if ( 'image' === $type && '' !== $cell ) {
				// The copy Content Sync made of the file, else the file downloaded from the sender.
				$image = self::local_image( self::local_url( $cell, $source ), (int) $post_id, false );
				if ( 0 === $image['id'] ) {
					$image = self::local_image( $cell, (int) $post_id, true );
				}
				$value = $image['url'];
			} elseif ( 'url' === $type ) {
				$value = esc_url_raw( self::local_url( $cell, $source ) );
			} elseif ( 'robots' === $type ) {
				$value = (string) self::robots_value( '' === $cell ? 'default' : $cell );
			} else {
				$value = self::clean_text( $cell, 'textarea' === $type );
			}
			$data = array_merge( $data, $self->save_data( (int) $post_id, $name, $value ) );
		}
		// One save: the sync carries the whole set, an empty value clears the field.
		self::save( (int) $post_id, $data );
	}

	/**
	 * A URL of the sending site as the same address on this site.
	 *
	 * @param string $url    URL.
	 * @param string $source Home URL of the sending site.
	 * @return string
	 */
	private static function local_url( $url, $source ) {
		if ( '' === $source || '' === $url ) {
			return $url;
		}
		$home = untrailingslashit( home_url() );
		if ( $url === $source || 0 === strpos( $url, $source . '/' ) ) {
			return $home . substr( $url, strlen( $source ) );
		}
		return $url;
	}
}
