<?php
/** Carry Everest Forms forms with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a form through [everest_form id="N"] or the block
 * <!-- wp:everest-forms/form-selector {"formId":"N"} /-->. The form is its own post (everest_form)
 * whose post_content is a JSON document with the fields, settings and the form's own ID. Copying the
 * page alone leaves the other site pointing at an ID it does not have. The sender adds each form
 * (title, status, JSON); the receiver finds the copy made by an earlier sync or creates the post,
 * saves the JSON with the local ID and re-points shortcodes and blocks. Entries are not sent.
 */
class Sync_Everest_Forms {
	const PAYLOAD_KEY = 'rsl_ie_everest_forms';
	const TYPE        = 'everest_form';
	const MAX_FORMS   = 20;
	const MAX_BYTES   = 1048576;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return post_type_exists( self::TYPE );
	}

	/**
	 * Form IDs shown by post content, in order.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === strpos( $content, 'everest_form' ) && false === strpos( $content, 'everest-forms/' ) ) ) {
			return array();
		}
		preg_match_all( '/\[everest_form\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:everest-forms\/form-selector\s+\{[^}]*"formId"\s*:\s*"?(\d+)/', $content, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $x ) {
			$id = (int) ( '' !== ( $x[1] ?? '' ) ? $x[1] : ( $x[2] ?? 0 ) );
			if ( $id > 0 ) {
				$out[ $id ] = $id;
			}
		}
		return array_values( $out );
	}

	/**
	 * Sender: add the forms a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || self::TYPE === $post->post_type ) {
			return $post_data;
		}
		$forms = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_FORMS ) as $id ) {
			$form = get_post( $id );
			if ( ! $form || self::TYPE !== $form->post_type || ! current_user_can( 'manage_options' ) ) {
				continue;
			}
			$json = (string) $form->post_content;
			if ( strlen( $json ) > self::MAX_BYTES || ! is_array( json_decode( $json, true ) ) ) {
				continue;
			}
			$forms[ $id ] = array_merge(
				array(
					'id'     => $id,
					'site'   => untrailingslashit( home_url() ),
					'title'  => $form->post_title,
					'status' => $form->post_status,
					'json'   => $json,
				),
				Sync_Origin::payload( $id )
			);
		}
		if ( $forms ) {
			$post_data[ self::PAYLOAD_KEY ] = $forms;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the forms of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$forms = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $forms ) || ! $forms || ! self::active() ) {
			return;
		}
		$map = self::import( $forms );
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
	 * Create or update forms from received data.
	 *
	 * @param array $forms Entries of [id, site, title, status, json, rsl_ie_origin].
	 * @return array Source ID => local ID.
	 */
	public static function import( array $forms ) {
		$map = array();
		foreach ( array_slice( $forms, 0, self::MAX_FORMS, true ) as $f ) {
			$source_id = is_array( $f ) ? absint( $f['id'] ?? 0 ) : 0;
			$json      = is_array( $f ) && is_string( $f['json'] ?? null ) && strlen( $f['json'] ) <= self::MAX_BYTES ? $f['json'] : '';
			$data      = '' !== $json ? json_decode( $json, true ) : null;
			if ( ! $source_id || ! is_array( $data ) ) {
				continue;
			}
			$site   = untrailingslashit( esc_url_raw( (string) ( $f['site'] ?? '' ) ) );
			$title  = sanitize_text_field( (string) ( $f['title'] ?? '' ) );
			$status = in_array( $f['status'] ?? '', array( 'publish', 'draft' ), true ) ? $f['status'] : 'publish';
			$local  = self::find( $source_id, $site, $f );
			if ( ! $local ) {
				$local = wp_insert_post(
					array(
						'post_type'   => self::TYPE,
						'post_status' => $status,
						'post_title'  => '' !== $title ? $title : 'Form',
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
			}
			// The JSON names the form by its own ID; on this site that is the local post.
			$data['id'] = $local;
			if ( isset( $data['settings'] ) && is_array( $data['settings'] ) && '' !== $title ) {
				$data['settings']['form_title'] = $title;
			}
			// Keep content filters away from the JSON (Everest Forms does the same when it saves a form).
			$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
			if ( $kses ) {
				kses_remove_filters();
			}
			$rel = false !== has_filter( 'content_save_pre', 'wp_targeted_link_rel' );
			if ( $rel ) {
				wp_remove_targeted_link_rel_filters();
			}
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $local,
						'post_title'   => '' !== $title ? $title : get_the_title( $local ),
						'post_status'  => $status,
						'post_content' => wp_json_encode( $data ),
					)
				)
			);
			if ( $kses ) {
				kses_init_filters();
			}
			if ( $rel ) {
				wp_init_targeted_link_rel_filters();
			}
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** Local copy of a source form: synced earlier from that site, the form itself on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $f ) {
		$origin = isset( $f['rsl_ie_origin'] ) && is_array( $f['rsl_ie_origin'] ) ? $f['rsl_ie_origin'] : array();
		if ( ! empty( $origin['id'] ) && ! empty( $origin['site'] ) && Sync_Origin::is_this_site( (string) $origin['site'] ) ) {
			$own = get_post( absint( $origin['id'] ) );
			if ( $own && self::TYPE === $own->post_type ) {
				return (int) $own->ID;
			}
		}
		if ( '' !== $site && Sync_Origin::is_this_site( $site ) ) {
			$own = get_post( $source_id );
			return $own && self::TYPE === $own->post_type ? (int) $own->ID : 0;
		}
		$found = get_posts(
			array(
				'post_type'        => self::TYPE,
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
	 * Re-point form IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source ID => local ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) {
			return isset( $map[ (int) $id ] ) ? (string) $map[ (int) $id ] : $id;
		};
		$content = preg_replace_callback(
			'/(\[everest_form\s[^\]]*\bid\s*=\s*["\']?)(\d+)/',
			static function ( $x ) use ( $swap ) {
				return $x[1] . $swap( $x[2] );
			},
			$content
		);
		$content = preg_replace_callback(
			'/(<!--\s+wp:everest-forms\/form-selector\s+\{[^}]*"formId"\s*:\s*"?)(\d+)/',
			static function ( $x ) use ( $swap ) {
				return $x[1] . $swap( $x[2] );
			},
			$content
		);
		return (string) $content;
	}
}
