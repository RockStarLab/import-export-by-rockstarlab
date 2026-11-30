<?php
/** Carry TablePress tables with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A post shows a table through [table id=N /] or <!-- wp:tablepress/table {"id":"N"} /-->. The
 * table ID is TablePress's own number, kept in the tablepress_tables option next to the
 * table post; copying the post alone leaves the other site with an empty block or another
 * table. The sender adds each table in TablePress's format (name, description, cells,
 * options, visibility); the receiver saves it with TablePress's model, which gives it a
 * table ID on that site, and re-points the shortcodes and blocks.
 */
class Sync_TablePress {
	const PAYLOAD_KEY = 'rsl_ie_tablepress_tables';
	const MAP_OPTION  = 'rsl_ie_tablepress_sources';
	const MAX_TABLES  = 20;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return class_exists( '\TablePress' ) && isset( \TablePress::$model_table ) && is_object( \TablePress::$model_table );
	}

	/**
	 * Table IDs shown by post content, in order.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === stripos( $content, '[table' ) && false === strpos( $content, 'wp:tablepress/table' ) ) ) {
			return array();
		}
		preg_match_all( '/\[table\s[^\]]*\bid\s*=\s*["\']?([A-Za-z0-9_-]+)|<!--\s+wp:tablepress\/table\s+\{[^}]*"id"\s*:\s*"([A-Za-z0-9_-]+)"/', $content, $m );
		$ids = array_merge( $m[1], $m[2] );
		return array_values( array_unique( array_filter( array_map( 'strval', $ids ), 'strlen' ) ) );
	}

	/** TablePress data of one table, ready to send, or null. */
	private static function table_data( $id ) {
		if ( ! current_user_can( 'tablepress_edit_table', $id ) && ! current_user_can( 'edit_posts' ) ) {
			return null;
		}
		$table = \TablePress::$model_table->load( (string) $id, true, true );
		if ( is_wp_error( $table ) || ! is_array( $table ) ) {
			return null;
		}
		$options = (array) ( $table['options'] ?? array() );
		unset( $options['last_editor'] );
		return array(
			'name'        => (string) ( $table['name'] ?? '' ),
			'description' => (string) ( $table['description'] ?? '' ),
			'data'        => (array) ( $table['data'] ?? array() ),
			'options'     => $options,
			'visibility'  => (array) ( $table['visibility'] ?? array() ),
		);
	}

	/**
	 * Sender: add the tables a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post ) {
			return $post_data;
		}
		$tables = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_TABLES ) as $id ) {
			$data = self::table_data( $id );
			if ( $data ) {
				$tables[ 't' . $id ] = array(
					'id'     => (string) $id,
					'site'   => untrailingslashit( home_url() ),
					'origin' => self::origin_of( (string) $id ),
					'data'   => $data,
				);
			}
		}
		if ( $tables ) {
			$post_data[ self::PAYLOAD_KEY ] = $tables;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the tables of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$tables = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $tables ) || ! $tables || ! self::active() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$map = self::import( $tables );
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
	 * Create or update tables from received data.
	 *
	 * @param array $tables Entries of [id, site, origin, data].
	 * @return array Source table ID => local table ID.
	 */
	public static function import( array $tables ) {
		$map     = array();
		$sources = (array) get_option( self::MAP_OPTION, array() );
		foreach ( array_slice( $tables, 0, self::MAX_TABLES, true ) as $t ) {
			$source_id = is_array( $t ) ? (string) ( $t['id'] ?? '' ) : '';
			$data      = is_array( $t ) && is_array( $t['data'] ?? null ) ? $t['data'] : null;
			if ( '' === $source_id || ! $data || empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
				continue;
			}
			$site  = untrailingslashit( esc_url_raw( (string) ( $t['site'] ?? '' ) ) );
			$local = self::find( $source_id, $site, (array) ( $t['origin'] ?? array() ), $sources );
			$rows  = array_values( array_map( static function ( $row ) { return array_values( array_map( 'strval', (array) $row ) ); }, $data['data'] ) );
			$cols  = count( $rows[0] ?? array() );
			$vis   = (array) ( $data['visibility'] ?? array() );
			$new   = array(
				'name'        => sanitize_text_field( (string) ( $data['name'] ?? '' ) ),
				'description' => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
				'data'        => $rows,
				'options'     => (array) ( $data['options'] ?? array() ),
				'visibility'  => array(
					'rows'    => count( (array) ( $vis['rows'] ?? array() ) ) === count( $rows ) ? array_map( 'intval', $vis['rows'] ) : array_fill( 0, count( $rows ), 1 ),
					'columns' => count( (array) ( $vis['columns'] ?? array() ) ) === $cols ? array_map( 'intval', $vis['columns'] ) : array_fill( 0, $cols, 1 ),
				),
			);
			if ( '' !== $local ) {
				if ( ! current_user_can( 'tablepress_edit_table', $local ) && ! current_user_can( 'edit_posts' ) ) {
					$map[ $source_id ] = $local;
					continue;
				}
				$existing = \TablePress::$model_table->load( $local, true, true );
				if ( is_wp_error( $existing ) ) {
					$local = '';
				} else {
					$new['id'] = $local;
					$prepared  = \TablePress::$model_table->prepare_table( $existing, $new, false );
					$saved     = is_wp_error( $prepared ) ? $prepared : \TablePress::$model_table->save( $prepared );
					if ( ! is_wp_error( $saved ) ) {
						$map[ $source_id ] = $local;
					}
					continue;
				}
			}
			$new['id'] = false;
			$prepared  = \TablePress::$model_table->prepare_table( \TablePress::$model_table->get_table_template(), $new, false );
			$added     = is_wp_error( $prepared ) ? $prepared : \TablePress::$model_table->add( $prepared );
			if ( is_wp_error( $added ) || '' === (string) $added ) {
				continue;
			}
			$local                                = (string) $added;
			$map[ $source_id ]                    = $local;
			$sources[ $site . '|' . $source_id ] = $local;
		}
		update_option( self::MAP_OPTION, $sources, false );
		return $map;
	}

	/** Where a table came from, when it was synced here: [site, id]. */
	private static function origin_of( $id ) {
		foreach ( (array) get_option( self::MAP_OPTION, array() ) as $key => $local ) {
			if ( (string) $local === (string) $id && false !== strrpos( $key, '|' ) ) {
				$pos = strrpos( $key, '|' );
				return array(
					'site' => substr( $key, 0, $pos ),
					'id'   => substr( $key, $pos + 1 ),
				);
			}
		}
		return array();
	}

	/** Local copy of a source table: synced earlier from that site, the same table on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $origin, array $sources ) {
		$key = $site . '|' . $source_id;
		if ( isset( $sources[ $key ] ) && \TablePress::$model_table->table_exists( (string) $sources[ $key ] ) ) {
			return (string) $sources[ $key ];
		}
		$here = untrailingslashit( home_url() );
		if ( $here === $site && \TablePress::$model_table->table_exists( $source_id ) ) {
			return $source_id;
		}
		if ( ! empty( $origin['id'] ) && $here === untrailingslashit( (string) ( $origin['site'] ?? '' ) ) && \TablePress::$model_table->table_exists( (string) $origin['id'] ) ) {
			return (string) $origin['id'];
		}
		return '';
	}

	/**
	 * Re-point table IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source ID => local ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (string) $id ] ) ? (string) $map[ (string) $id ] : $id; };
		$content = preg_replace_callback( '/(\[table\s[^\]]*\bid\s*=\s*["\']?)([A-Za-z0-9_-]+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:tablepress\/table\s+\{[^}]*"id"\s*:\s*")([A-Za-z0-9_-]+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
