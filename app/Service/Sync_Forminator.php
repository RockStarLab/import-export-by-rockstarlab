<?php
/** Carry Forminator forms, polls and quizzes with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a module through [forminator_form id="N"] (also _poll, _quiz) or the block
 * <!-- wp:forminator/forms {"module_id":"N"} /--> (also polls, quizzes). The module is its own post
 * (forminator_forms, forminator_polls, forminator_quizzes) with fields, settings and notifications in
 * the forminator_form_meta meta. Copying the page alone leaves the other site pointing at an ID it does
 * not have. The sender adds each module (title, status, meta); the receiver finds the copy made by an
 * earlier sync or creates the post, saves the meta and re-points shortcodes and blocks. Entries are not sent.
 */
class Sync_Forminator {
	const PAYLOAD_KEY = 'rsl_ie_forminator';
	const META_KEY    = 'forminator_form_meta';
	const MAX_MODULES = 20;

	/** Shortcode / block slug => post type. */
	const TYPES = array(
		'form' => 'forminator_forms',
		'poll' => 'forminator_polls',
		'quiz' => 'forminator_quizzes',
	);

	/** Block slug => shortcode kind. */
	const BLOCKS = array(
		'forms'   => 'form',
		'polls'   => 'poll',
		'quizzes' => 'quiz',
	);

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return post_type_exists( self::TYPES['form'] );
	}

	/**
	 * Modules shown by post content, in order.
	 *
	 * @param string $content Post content.
	 * @return array List of [kind, id].
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || false === stripos( $content, 'forminator' ) ) {
			return array();
		}
		$out = array();
		preg_match_all( '/\[forminator_(form|poll|quiz)\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:forminator\/(forms|polls|quizzes)\s+\{[^}]*"module_id"\s*:\s*"?(\d+)/', $content, $m, PREG_SET_ORDER );
		foreach ( $m as $x ) {
			$kind = '' !== ( $x[1] ?? '' ) ? $x[1] : self::BLOCKS[ $x[3] ];
			$id   = (int) ( '' !== ( $x[2] ?? '' ) ? $x[2] : $x[4] );
			if ( $id > 0 ) {
				$out[ $kind . $id ] = array( $kind, $id );
			}
		}
		return array_values( $out );
	}

	/**
	 * Sender: add the modules a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || in_array( $post->post_type, self::TYPES, true ) ) {
			return $post_data;
		}
		$modules = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_MODULES ) as $ref ) {
			list( $kind, $id ) = $ref;
			$module            = get_post( $id );
			if ( ! $module || self::TYPES[ $kind ] !== $module->post_type || ! current_user_can( 'manage_options' ) ) {
				continue;
			}
			$meta = get_post_meta( $id, self::META_KEY, true );
			if ( ! is_array( $meta ) ) {
				continue;
			}
			$modules[ $kind . $id ] = array_merge(
				array(
					'id'     => $id,
					'kind'   => $kind,
					'site'   => untrailingslashit( home_url() ),
					'title'  => $module->post_title,
					'status' => $module->post_status,
					'meta'   => $meta,
				),
				Sync_Origin::payload( $id )
			);
		}
		if ( $modules ) {
			$post_data[ self::PAYLOAD_KEY ] = $modules;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the modules of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$modules = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $modules ) || ! $modules || ! self::active() ) {
			return;
		}
		$map = self::import( $modules );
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
	 * Create or update modules from received data.
	 *
	 * @param array $modules Entries of [id, kind, site, title, status, meta, rsl_ie_origin].
	 * @return array kind => [source ID => local ID].
	 */
	public static function import( array $modules ) {
		$map = array();
		foreach ( array_slice( $modules, 0, self::MAX_MODULES, true ) as $m ) {
			$kind      = is_array( $m ) ? (string) ( $m['kind'] ?? '' ) : '';
			$source_id = is_array( $m ) ? absint( $m['id'] ?? 0 ) : 0;
			$meta      = is_array( $m ) && is_array( $m['meta'] ?? null ) ? $m['meta'] : null;
			if ( ! isset( self::TYPES[ $kind ] ) || ! $source_id || ! $meta ) {
				continue;
			}
			$type   = self::TYPES[ $kind ];
			$site   = untrailingslashit( esc_url_raw( (string) ( $m['site'] ?? '' ) ) );
			$title  = sanitize_text_field( (string) ( $m['title'] ?? '' ) );
			$status = in_array( $m['status'] ?? '', array( 'publish', 'draft' ), true ) ? $m['status'] : 'draft';
			$local  = self::find( $type, $source_id, $site, $m );
			if ( ! $local ) {
				$local = wp_insert_post(
					array(
						'post_type'   => $type,
						'post_status' => $status,
						'post_title'  => '' !== $title ? $title : 'form',
					),
					true
				);
				if ( is_wp_error( $local ) || ! $local ) {
					continue;
				}
				$local = (int) $local;
				update_post_meta( $local, '_rsl_ie_source_id', $source_id );
				update_post_meta( $local, '_rsl_ie_original_post_id', $source_id );
				Sync_Origin::remember( $local, $site );
			} else {
				wp_update_post(
					array(
						'ID'          => $local,
						'post_title'  => '' !== $title ? $title : get_the_title( $local ),
						'post_status' => $status,
					)
				);
			}
			// Forminator keeps a slug in post_title and the name people see in settings.formName: keep both as sent.
			update_post_meta( $local, self::META_KEY, wp_slash( $meta ) );
			$map[ $kind ][ $source_id ] = $local;
		}
		return $map;
	}

	/** Local copy of a source module: synced earlier from that site, the module itself on a loopback, or one that went out from here. */
	private static function find( $type, $source_id, $site, array $m ) {
		$origin = isset( $m['rsl_ie_origin'] ) && is_array( $m['rsl_ie_origin'] ) ? $m['rsl_ie_origin'] : array();
		if ( ! empty( $origin['id'] ) && ! empty( $origin['site'] ) && Sync_Origin::is_this_site( (string) $origin['site'] ) ) {
			$own = get_post( absint( $origin['id'] ) );
			if ( $own && $type === $own->post_type ) {
				return (int) $own->ID;
			}
		}
		if ( '' !== $site && Sync_Origin::is_this_site( $site ) ) {
			$own = get_post( $source_id );
			return $own && $type === $own->post_type ? (int) $own->ID : 0;
		}
		$found = get_posts(
			array(
				'post_type'        => $type,
				'post_status'      => array( 'publish', 'draft', 'private', 'pending', 'future' ),
				'posts_per_page'   => 20,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_query'       => array( array( 'key' => '_rsl_ie_source_id', 'value' => (string) $source_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $found as $id ) {
			$from = (string) get_post_meta( $id, Sync_Origin::SITE_META, true );
			if ( '' === $from || '' === $site || Sync_Origin::same_site( $from, $site ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Re-point module IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     kind => [source ID => local ID].
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $kind, $id ) use ( $map ) {
			return isset( $map[ $kind ][ (int) $id ] ) ? (string) $map[ $kind ][ (int) $id ] : $id;
		};
		$content = preg_replace_callback(
			'/(\[forminator_(form|poll|quiz)\s[^\]]*\bid\s*=\s*["\']?)(\d+)/',
			static function ( $x ) use ( $swap ) {
				return $x[1] . $swap( $x[2], $x[3] );
			},
			$content
		);
		$content = preg_replace_callback(
			'/(<!--\s+wp:forminator\/(forms|polls|quizzes)\s+\{[^}]*"module_id"\s*:\s*"?)(\d+)/',
			static function ( $x ) use ( $swap ) {
				return $x[1] . $swap( self::BLOCKS[ $x[2] ], $x[3] );
			},
			$content
		);
		return (string) $content;
	}
}
