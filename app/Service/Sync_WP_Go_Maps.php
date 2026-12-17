<?php
/** Carry WP Go Maps maps with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a map through [wpgmza id="N"] or the block <!-- wp:gutenberg-wpgmza/block {"id":"N"} /-->.
 * The map and everything on it (markers, polygons, polylines, circles, rectangles, labels, image
 * overlays) live in WP Go Maps' own tables, so the page alone shows another map or none on the other
 * site. The sender adds the map row and the rows of each shape table; the receiver creates the map the
 * first time and later updates the same map, replacing its shapes, then re-points the page.
 */
class Sync_WP_Go_Maps {
	const PAYLOAD_KEY = 'rsl_ie_wp_go_maps';
	const MAP_OPTION  = 'rsl_ie_wp_go_maps_map';
	const MAX_MAPS    = 10;
	const MAX_ROWS    = 5000;

	/** Tables of things on a map, each with a map_id column. */
	const CHILD_TABLES = array( 'wpgmza', 'wpgmza_polygon', 'wpgmza_polylines', 'wpgmza_circles', 'wpgmza_rectangles', 'wpgmza_point_labels', 'wpgmza_image_overlays' );

	/** Columns that may hold HTML shown to visitors. */
	const HTML_COLUMNS = array( 'description', 'title', 'map_title', 'name', 'polyname', 'address' );

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB
	}

	private static function active() {
		global $wpdb;
		return defined( 'WPGMZA_VERSION' ) && self::table_exists( $wpdb->prefix . 'wpgmza_maps' );
	}

	/**
	 * Map IDs shown by post content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === strpos( $content, '[wpgmza' ) && false === strpos( $content, 'wp:gutenberg-wpgmza/block' ) ) ) {
			return array();
		}
		preg_match_all( '/\[wpgmza\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:gutenberg-wpgmza\/block\s+\{[^}]*"id"\s*:\s*"?(\d+)/', $content, $m );
		$out = array();
		foreach ( array_merge( $m[1], $m[2] ) as $id ) {
			if ( '' !== $id && (int) $id > 0 ) {
				$out[] = (int) $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Columns of a table: name => true when the column is a spatial POINT.
	 *
	 * @param string $table Full table name.
	 * @return array
	 */
	private static function columns( $table ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ) as $col ) { // phpcs:ignore WordPress.DB
			$out[ (string) $col['Field'] ] = 0 === stripos( (string) $col['Type'], 'point' );
		}
		return $out;
	}

	/**
	 * Rows of a table, POINT columns as WKT text.
	 *
	 * @param string $table Full table name.
	 * @param string $where Column to match.
	 * @param int    $id    Value.
	 * @return array
	 */
	private static function rows( $table, $where, $id ) {
		global $wpdb;
		$select = array();
		foreach ( self::columns( $table ) as $name => $is_point ) {
			$select[] = $is_point ? "ST_AsText(`{$name}`) AS `{$name}`" : "`{$name}`";
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ' . implode( ', ', $select ) . " FROM `{$table}` WHERE `{$where}` = %d ORDER BY id LIMIT %d", $id, self::MAX_ROWS ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Sender: add the maps a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || ! current_user_can( 'manage_options' ) ) {
			return $post_data;
		}
		global $wpdb;
		$maps = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_MAPS ) as $id ) {
			$map = self::rows( $wpdb->prefix . 'wpgmza_maps', 'id', $id );
			if ( ! $map ) {
				continue;
			}
			unset( $map[0]['id'] );
			$children = array();
			foreach ( self::CHILD_TABLES as $short ) {
				if ( ! self::table_exists( $wpdb->prefix . $short ) ) {
					continue;
				}
				$rows = self::rows( $wpdb->prefix . $short, 'map_id', $id );
				foreach ( $rows as $i => $row ) {
					unset( $rows[ $i ]['id'], $rows[ $i ]['map_id'] );
				}
				$children[ $short ] = $rows;
			}
			$maps[ $id ] = array(
				'id'       => $id,
				'site'     => untrailingslashit( home_url() ),
				'map'      => $map[0],
				'children' => $children,
			);
		}
		if ( $maps ) {
			$post_data[ self::PAYLOAD_KEY ] = $maps;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the maps of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$maps = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $maps ) || ! $maps || ! self::active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$map = self::import( $maps );
		if ( ! $map ) {
			return;
		}
		$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		$fixed   = self::apply( $content, $map );
		if ( $fixed !== $content ) {
			global $wpdb;
			// Direct update: the post is mid-save, and its own hooks run when the sync finishes it.
			$wpdb->update( $wpdb->posts, array( 'post_content' => $fixed ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( (int) $post_id );
		}
	}

	/**
	 * A received value for a column, or null to leave the column out.
	 *
	 * @param string $column Column name.
	 * @param mixed  $value  Value.
	 * @return mixed
	 */
	private static function value( $column, $value ) {
		if ( null === $value || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		// Settings are stored serialized or as JSON; never let a serialized object through.
		if ( 1 === preg_match( '/(?:^|[;{])[OC]:\d+:"/', $value ) ) {
			return null;
		}
		if ( in_array( $column, self::HTML_COLUMNS, true ) && ! current_user_can( 'unfiltered_html' ) ) {
			return wp_kses_post( $value );
		}
		return $value;
	}

	/**
	 * Insert or update one row; POINT columns are written from WKT.
	 *
	 * @param string   $table  Full table name.
	 * @param array    $row    Column => value.
	 * @param int|null $id     Row to update, or null to insert.
	 * @return int Row ID.
	 */
	private static function write( $table, array $row, $id = null ) {
		global $wpdb;
		$columns = self::columns( $table );
		$parts   = array();
		$values  = array();
		foreach ( $row as $column => $value ) {
			$column = (string) $column;
			if ( 'id' === $column || ! array_key_exists( $column, $columns ) ) {
				continue;
			}
			$value = self::value( $column, $value );
			if ( null === $value ) {
				$parts[] = "`{$column}` = NULL";
				continue;
			}
			if ( $columns[ $column ] ) {
				if ( ! preg_match( '/^POINT\(\s*-?[0-9.]+(?:e-?\d+)?\s+-?[0-9.]+(?:e-?\d+)?\s*\)$/i', (string) $value ) ) {
					$value = 'POINT(0 0)';
				}
				$parts[]  = "`{$column}` = ST_GeomFromText(%s)";
				$values[] = $value;
			} else {
				$parts[]  = "`{$column}` = %s";
				$values[] = (string) $value;
			}
		}
		if ( ! $parts ) {
			return (int) $id;
		}
		$set = implode( ', ', $parts );
		if ( $id ) {
			$values[] = (int) $id;
			$wpdb->query( $values ? $wpdb->prepare( "UPDATE `{$table}` SET {$set} WHERE id = %d", $values ) : "UPDATE `{$table}` SET {$set}" ); // phpcs:ignore WordPress.DB
			return (int) $id;
		}
		$wpdb->query( $values ? $wpdb->prepare( "INSERT INTO `{$table}` SET {$set}", $values ) : "INSERT INTO `{$table}` SET {$set}" ); // phpcs:ignore WordPress.DB
		return (int) $wpdb->insert_id;
	}

	/**
	 * Create or update maps from received data.
	 *
	 * @param array $maps Entries of [id, site, map, children].
	 * @return array Source map ID => local map ID.
	 */
	public static function import( array $maps ) {
		global $wpdb;
		$known = get_option( self::MAP_OPTION, array() );
		$known = is_array( $known ) ? $known : array();
		$out   = array();
		$table = $wpdb->prefix . 'wpgmza_maps';
		foreach ( array_slice( $maps, 0, self::MAX_MAPS, true ) as $item ) {
			$source = is_array( $item ) ? absint( $item['id'] ?? 0 ) : 0;
			if ( ! $source || ! is_array( $item['map'] ?? null ) ) {
				continue;
			}
			$site = untrailingslashit( esc_url_raw( (string) ( $item['site'] ?? '' ) ) );
			if ( $site === untrailingslashit( home_url() ) ) {
				$out[ $source ] = $source;
				continue;
			}
			$key   = md5( $site ) . ':' . $source;
			$local = isset( $known[ $key ] ) ? (int) $known[ $key ] : 0;
			if ( $local && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE id = %d", $local ) ) ) { // phpcs:ignore WordPress.DB
				$local = 0;
			}
			$local = self::write( $table, $item['map'], $local ?: null );
			if ( ! $local ) {
				continue;
			}
			foreach ( self::CHILD_TABLES as $short ) {
				$child = $wpdb->prefix . $short;
				if ( ! isset( $item['children'][ $short ] ) || ! is_array( $item['children'][ $short ] ) || ! self::table_exists( $child ) ) {
					continue;
				}
				$wpdb->delete( $child, array( 'map_id' => $local ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				foreach ( array_slice( $item['children'][ $short ], 0, self::MAX_ROWS ) as $row ) {
					if ( is_array( $row ) ) {
						$row['map_id'] = $local;
						self::write( $child, $row );
					}
				}
			}
			$known[ $key ]  = $local;
			$out[ $source ] = $local;
		}
		update_option( self::MAP_OPTION, $known, false );
		return $out;
	}

	/**
	 * Point map shortcodes and blocks at the local maps.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source map ID => local map ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (int) $id ] ) ? (string) $map[ (int) $id ] : $id; };
		$content = preg_replace_callback( '/(\[wpgmza\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:gutenberg-wpgmza\/block\s+\{[^}]*"id"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
