<?php
/** Point post IDs in block attributes (menu links, page lists, WooCommerce product blocks) at local copies. */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Some blocks store a post ID in their attributes: Navigation links and submenus ("id"), Page List
 * ("parentPageID"), and WooCommerce Hand-picked Products ("products"), Single Product and Featured Product
 * ("productId"), Product Collection (query.woocommerceHandPickedProducts). On the other site these IDs point
 * at nothing or at other posts. After a batch is saved, the receiver points them at the local copies (this
 * batch, else an earlier sync). IDs whose post is not on this site yet wait and are fixed by a later batch.
 */
class Sync_Block_Post_Refs {
	const PENDING_META = '_rsl_ie_block_refs_pending';
	const MAX_PENDING  = 100;
	const BLOCKS       = 'navigation-link|navigation-submenu|page-list|woocommerce\/handpicked-products|woocommerce\/single-product|woocommerce\/featured-product|woocommerce\/product-collection';

	/** @var int[] Local post IDs received in this batch. */
	private static $received = array();

	public static function register() {
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 1 );
	}

	/** Receiver: remember the post until the batch is saved. */
	public static function received( $post_id ) {
		self::$received[] = (int) $post_id;
	}

	/**
	 * Receiver: rewrite received posts, then posts that waited for posts of this batch.
	 *
	 * @param array $source_to_local Source post ID => local post ID for this batch.
	 */
	public static function fix_received( array $source_to_local ) {
		$posts          = array_values( array_unique( array_filter( self::$received ) ) );
		self::$received = array();
		if ( ! $posts ) {
			return;
		}
		$map = array();
		foreach ( $source_to_local as $s => $l ) {
			$map[ (int) $s ] = (int) $l;
		}
		foreach ( $posts as $post_id ) {
			self::fix_post( $post_id, null, $map );
		}
		$waiting = get_posts(
			array(
				// "any" leaves out navigation menus and patterns (excluded from search), which wait too.
				'post_type'        => array_values( array_unique( array_merge( get_post_types( array( 'exclude_from_search' => false ) ), array( 'wp_navigation', 'wp_block' ) ) ) ),
				'post_status'      => 'any',
				'posts_per_page'   => self::MAX_PENDING,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => self::PENDING_META, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( array_map( 'intval', $waiting ) as $waiting_id ) {
			if ( ! in_array( $waiting_id, $posts, true ) ) {
				self::fix_post( $waiting_id, array_map( 'intval', (array) get_post_meta( $waiting_id, self::PENDING_META, true ) ), $map );
			}
		}
	}

	/**
	 * Rewrite one post. $only: source IDs still waiting (null: every ID in the content is a source ID).
	 *
	 * @param int        $post_id Local post.
	 * @param int[]|null $only    Source IDs to rewrite.
	 * @param array      $map     Source post ID => local post ID for this batch.
	 */
	private static function fix_post( $post_id, $only, array $map ) {
		$content = (string) get_post_field( 'post_content', $post_id );
		$pending = array();
		$fixed   = self::rewrite(
			$content,
			static function ( $id, $post_type ) use ( $only, $map ) {
				if ( null !== $only && ! in_array( (int) $id, $only, true ) ) {
					return (int) $id;
				}
				return self::local_post( (int) $id, $post_type, $map );
			},
			$pending
		);
		if ( $fixed !== $content ) {
			global $wpdb;
			// Direct update: no revisions, no save_post handlers for an ID fix.
			$wpdb->update( $wpdb->posts, array( 'post_content' => $fixed ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( (int) $post_id );
		}
		$pending = array_slice( array_values( array_unique( $pending ) ), 0, 500 );
		if ( $pending ) {
			update_post_meta( $post_id, self::PENDING_META, $pending );
		} else {
			delete_post_meta( $post_id, self::PENDING_META );
		}
	}

	/**
	 * Swap post IDs in the attributes of the known blocks; other bytes stay.
	 *
	 * @param string   $content Block markup.
	 * @param callable $lookup  fn( int $id, string $post_type ): local ID, the same ID to keep it, 0 when missing.
	 * @param array    $pending Gets the IDs the lookup could not find.
	 * @return string
	 */
	public static function rewrite( $content, callable $lookup, array &$pending ) {
		if ( ! is_string( $content ) || '' === $content || ! preg_match( '/<!--\s+wp:(?:' . self::BLOCKS . ')\s/', $content ) ) {
			return $content;
		}
		return (string) preg_replace_callback(
			'/<!--\s+wp:(' . self::BLOCKS . ')\s+(\{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?})(\s+\/?-->)/s',
			static function ( $m ) use ( $lookup, &$pending ) {
				$attrs = json_decode( $m[2], true );
				if ( ! is_array( $attrs ) ) {
					return $m[0];
				}
				$changed = $attrs;
				$swap    = static function ( $id, $post_type ) use ( $lookup, &$pending ) {
					if ( ! is_numeric( $id ) || (int) $id <= 0 || '' === $post_type || ! post_type_exists( $post_type ) ) {
						return $id;
					}
					$local = (int) call_user_func( $lookup, (int) $id, $post_type );
					if ( $local > 0 ) {
						return is_string( $id ) ? (string) $local : $local;
					}
					$pending[] = (int) $id;
					return $id;
				};
				switch ( $m[1] ) {
					case 'navigation-link':
					case 'navigation-submenu':
						if ( isset( $changed['id'] ) && 'post-type' === ( $changed['kind'] ?? '' ) ) {
							$changed['id'] = $swap( $changed['id'], sanitize_key( (string) ( $changed['type'] ?? '' ) ) );
						}
						break;
					case 'page-list':
						if ( isset( $changed['parentPageID'] ) ) {
							$changed['parentPageID'] = $swap( $changed['parentPageID'], 'page' );
						}
						break;
					case 'woocommerce/handpicked-products':
						if ( isset( $changed['products'] ) && is_array( $changed['products'] ) ) {
							foreach ( $changed['products'] as $k => $id ) {
								$changed['products'][ $k ] = $swap( $id, 'product' );
							}
						}
						break;
					case 'woocommerce/single-product':
					case 'woocommerce/featured-product':
						if ( isset( $changed['productId'] ) ) {
							$changed['productId'] = $swap( $changed['productId'], 'product' );
						}
						break;
					case 'woocommerce/product-collection':
						if ( isset( $changed['query']['woocommerceHandPickedProducts'] ) && is_array( $changed['query']['woocommerceHandPickedProducts'] ) ) {
							foreach ( $changed['query']['woocommerceHandPickedProducts'] as $k => $id ) {
								$changed['query']['woocommerceHandPickedProducts'][ $k ] = $swap( $id, 'product' );
							}
						}
						break;
				}
				if ( $changed === $attrs ) {
					return $m[0];
				}
				return '<!-- wp:' . $m[1] . ' ' . serialize_block_attributes( Sync_Synced_Patterns::keep_empty_objects( $changed, json_decode( $m[2] ) ) ) . $m[3];
			},
			$content
		);
	}

	/** Local copy of a source post: from this batch, or from an earlier sync; 0 when not here. */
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
