<?php
/** Point Popup Maker popups and the posts that open them at local IDs (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A popup keeps its display conditions in popup_settings with post IDs of the source site, and a page opens
 * a popup with the class popmake-<popup ID> or [popup_trigger id="<popup ID>"]. After a batch is saved, the
 * receiver points those IDs at the local copies. A post or popup that is not on this site yet is remembered
 * and fixed by a later batch, so popups and pages can be pushed in any order.
 */
class Sync_Popup_Maker {
	const SOURCE_META  = '_rsl_ie_pum_source';  // Popup: conditions as received, while some IDs are not local yet.
	const PENDING_META = '_rsl_ie_pum_pending'; // Post: source popup IDs in its content that are not local yet.
	const MAX_PENDING  = 100;
	const THEME_KEY    = 'rsl_ie_pum_theme_name'; // Payload: title of the popup's theme on the source site.
	const THEME_META   = '_rsl_ie_pum_theme_name'; // Popup: that title, to find the same theme here.

	/** @var int[] Local post IDs received in this batch. */
	private static $received = array();

	public static function register() {
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
	}

	private static function active() {
		return post_type_exists( 'popup' ) && ( class_exists( 'Popup_Maker' ) || function_exists( 'pum' ) );
	}

	/**
	 * Sender: name the popup's theme. Theme IDs differ between sites, while the stock themes
	 * (Light Box, Enterprise Blue, ...) have the same titles everywhere.
	 *
	 * @param array    $post_data Outgoing post.
	 * @param \WP_Post $post      Source post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! $post instanceof \WP_Post || 'popup' !== $post->post_type || ! self::active() ) {
			return $post_data;
		}
		$settings = get_post_meta( $post->ID, 'popup_settings', true );
		$theme    = is_array( $settings ) ? (int) ( $settings['theme_id'] ?? 0 ) : 0;
		if ( $theme > 0 && 'popup_theme' === get_post_type( $theme ) ) {
			$post_data[ self::THEME_KEY ] = get_the_title( $theme );
		}
		return $post_data;
	}

	/**
	 * Receiver: remember the post until the batch is saved.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data = array() ) {
		self::$received[] = (int) $post_id;
		if ( is_array( $post_data ) && isset( $post_data[ self::THEME_KEY ] ) && 'popup' === get_post_type( (int) $post_id ) ) {
			update_post_meta( (int) $post_id, self::THEME_META, sanitize_text_field( (string) $post_data[ self::THEME_KEY ] ) );
		}
	}

	/**
	 * Receiver: point conditions, cookies, the theme and popup links at local IDs.
	 *
	 * @param array $source_to_local Source post ID => local post ID for this batch.
	 */
	public static function fix_received( array $source_to_local ) {
		$posts          = array_values( array_unique( array_filter( self::$received ) ) );
		self::$received = array();
		if ( ! $posts || ! self::active() ) {
			return;
		}
		$map = array();
		foreach ( $source_to_local as $s => $l ) {
			$map[ (int) $s ] = (int) $l;
		}
		foreach ( $posts as $post_id ) {
			if ( 'popup' === get_post_type( $post_id ) ) {
				$settings = get_post_meta( $post_id, 'popup_settings', true );
				if ( is_array( $settings ) ) {
					self::fix_popup( $post_id, $settings, $map );
				}
			}
			self::fix_links( $post_id, self::ids_in_content( (string) get_post_field( 'post_content', $post_id ) ), $map );
		}
		// Popups and pages from earlier batches that waited for posts of this batch.
		foreach ( self::waiting( self::SOURCE_META, 'popup' ) as $popup_id ) {
			if ( ! in_array( $popup_id, $posts, true ) ) {
				$settings = get_post_meta( $popup_id, self::SOURCE_META, true );
				if ( is_array( $settings ) ) {
					self::fix_popup( $popup_id, $settings, $map );
				}
			}
		}
		foreach ( self::waiting( self::PENDING_META, 'any' ) as $waiting_id ) {
			if ( ! in_array( $waiting_id, $posts, true ) ) {
				self::fix_links( $waiting_id, array_map( 'intval', (array) get_post_meta( $waiting_id, self::PENDING_META, true ) ), $map );
			}
		}
	}

	/**
	 * Popup settings with local IDs. $settings holds the IDs of the source site.
	 *
	 * @param int   $popup_id Local popup.
	 * @param array $settings Settings with source IDs.
	 * @param array $map      Source post ID => local post ID for this batch.
	 */
	private static function fix_popup( $popup_id, array $settings, array $map ) {
		$source_settings = $settings;
		$missing         = false;
		$source_popup    = (int) get_post_meta( $popup_id, '_rsl_ie_original_post_id', true );

		if ( isset( $settings['conditions'] ) && is_array( $settings['conditions'] ) ) {
			foreach ( $settings['conditions'] as $g => $group ) {
				foreach ( (array) $group as $c => $condition ) {
					if ( ! is_array( $condition ) ) {
						continue;
					}
					$post_type = self::condition_post_type( (string) ( $condition['target'] ?? '' ) );
					if ( '' === $post_type || ! isset( $condition['settings'] ) || ! is_array( $condition['settings'] ) ) {
						continue;
					}
					foreach ( array( 'selected', 'ids' ) as $key ) {
						if ( ! isset( $condition['settings'][ $key ] ) ) {
							continue;
						}
						$raw    = $condition['settings'][ $key ];
						$is_csv = ! is_array( $raw );
						$ids    = $is_csv ? wp_parse_id_list( (string) $raw ) : array_map( 'intval', $raw );
						$local  = array();
						foreach ( $ids as $id ) {
							$l = self::local_post( $id, $post_type, $map );
							if ( $l > 0 ) {
								$local[] = $l;
							} else {
								$missing = true;
							}
						}
						$settings['conditions'][ $g ][ $c ]['settings'][ $key ] = $is_csv ? implode( ',', $local ) : $local;
					}
				}
			}
		}

		// Cookies named after the source popup (pum-<ID>, the plugin default) follow the local ID.
		if ( $source_popup > 0 ) {
			$from = 'pum-' . $source_popup;
			$to   = 'pum-' . $popup_id;
			foreach ( array( 'triggers', 'cookies' ) as $list ) {
				foreach ( (array) ( $settings[ $list ] ?? array() ) as $i => $item ) {
					foreach ( array( 'cookie_name', 'name' ) as $key ) {
						if ( ! isset( $item['settings'][ $key ] ) ) {
							continue;
						}
						$v = $item['settings'][ $key ];
						if ( is_array( $v ) ) {
							$settings[ $list ][ $i ]['settings'][ $key ] = array_map(
								static function ( $n ) use ( $from, $to ) {
									return $from === $n ? $to : $n;
								},
								$v
							);
						} elseif ( $from === $v ) {
							$settings[ $list ][ $i ]['settings'][ $key ] = $to;
						}
					}
				}
			}
		}

		if ( ! empty( $settings['theme_id'] ) ) {
			$theme = self::local_post( (int) $settings['theme_id'], 'popup_theme', $map );
			if ( $theme <= 0 && 'popup_theme' !== get_post_type( (int) $settings['theme_id'] ) ) {
				$theme = self::theme_by_title( (string) get_post_meta( $popup_id, self::THEME_META, true ) );
			}
			if ( $theme <= 0 && 'popup_theme' !== get_post_type( (int) $settings['theme_id'] ) ) {
				$theme = (int) get_option( 'popmake_default_theme', 0 );
				if ( 'popup_theme' !== get_post_type( $theme ) ) {
					$theme = function_exists( 'pum_get_default_theme_id' ) ? (int) pum_get_default_theme_id() : 0;
				}
				if ( 'popup_theme' !== get_post_type( $theme ) ) {
					$theme = self::theme_by_title( 'Default Theme' );
				}
			}
			if ( $theme > 0 ) {
				$settings['theme_id'] = $theme;
			}
		}

		update_post_meta( $popup_id, 'popup_settings', $settings );
		if ( $missing ) {
			update_post_meta( $popup_id, self::SOURCE_META, $source_settings );
		} else {
			delete_post_meta( $popup_id, self::SOURCE_META );
		}
	}

	/**
	 * Point popmake-<ID> and [popup_trigger id] in a post at local popups.
	 *
	 * @param int   $post_id Local post.
	 * @param int[] $ids     Source popup IDs still in its content.
	 * @param array $map     Source post ID => local post ID for this batch.
	 */
	private static function fix_links( $post_id, array $ids, array $map ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			delete_post_meta( $post_id, self::PENDING_META );
			return;
		}
		$local   = array();
		$pending = array();
		foreach ( $ids as $id ) {
			$l = self::local_post( $id, 'popup', $map );
			if ( $l > 0 ) {
				$local[ $id ] = $l;
			} else {
				$pending[] = $id;
			}
		}
		if ( $local ) {
			$content = (string) get_post_field( 'post_content', $post_id );
			$fixed   = preg_replace_callback(
				'/(\bpopmake-)(\d+)\b|(\[popup_trigger\b[^\]]*?\bid\s*=\s*["\']?)(\d+)/i',
				static function ( $m ) use ( $local ) {
					if ( '' !== $m[1] ) {
						return isset( $local[ (int) $m[2] ] ) ? $m[1] . $local[ (int) $m[2] ] : $m[0];
					}
					return isset( $local[ (int) $m[4] ] ) ? $m[3] . $local[ (int) $m[4] ] : $m[0];
				},
				$content
			);
			if ( is_string( $fixed ) && $fixed !== $content ) {
				global $wpdb;
				// Direct update: no revisions, no save_post handlers for a link fix.
				$wpdb->update( $wpdb->posts, array( 'post_content' => $fixed ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_post_cache( (int) $post_id );
			}
		}
		if ( $pending ) {
			update_post_meta( $post_id, self::PENDING_META, $pending );
		} else {
			delete_post_meta( $post_id, self::PENDING_META );
		}
	}

	/**
	 * Popup IDs in popmake-<ID> classes and [popup_trigger id] shortcodes.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function ids_in_content( $content ) {
		if ( '' === $content || ( false === stripos( $content, 'popmake-' ) && false === stripos( $content, 'popup_trigger' ) ) ) {
			return array();
		}
		preg_match_all( '/\bpopmake-(\d+)\b|\[popup_trigger\b[^\]]*?\bid\s*=\s*["\']?(\d+)/i', $content, $m );
		$ids = array();
		foreach ( array_merge( $m[1], $m[2] ) as $id ) {
			if ( '' !== $id ) {
				$ids[] = (int) $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/** Post type of a condition that selects posts: page_selected, post_ID, product_children, … */
	private static function condition_post_type( $target ) {
		if ( ! preg_match( '/^([a-z0-9_\-]+)_(selected|ID|children)$/i', $target, $m ) ) {
			return '';
		}
		return post_type_exists( $m[1] ) ? $m[1] : '';
	}

	/** Posts that still wait for IDs. */
	private static function waiting( $meta_key, $post_type ) {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => $post_type,
					'post_status'      => 'any',
					'posts_per_page'   => self::MAX_PENDING,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'meta_key'         => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			)
		);
	}

	/** Local copy of a source post: from this batch, or from an earlier sync. */
	/**
	 * A published theme of this site with the given title, or 0.
	 *
	 * @param string $title Theme title.
	 * @return int
	 */
	private static function theme_by_title( $title ) {
		if ( '' === $title ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'        => 'popup_theme',
				'post_status'      => 'publish',
				'title'            => $title,
				'posts_per_page'   => 1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	private static function local_post( $source_id, $post_type, array $map ) {
		if ( $source_id <= 0 ) {
			return 0;
		}
		if ( ! empty( $map[ $source_id ] ) && get_post_type( (int) $map[ $source_id ] ) === $post_type ) {
			return (int) $map[ $source_id ];
		}
		$found = get_posts(
			array(
				'post_type'        => $post_type,
				'post_status'      => 'any',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => '_rsl_ie_original_post_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $source_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $found ? (int) $found[0] : 0;
	}
}
