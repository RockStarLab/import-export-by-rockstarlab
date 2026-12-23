<?php
/** Carry Fluent Forms forms with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a form through [fluentform id="N"] or the block <!-- wp:fluentfom/guten-block {"formId":"N"} /-->.
 * Fluent Forms keeps forms in its own tables (fluentform_forms, fluentform_form_meta), so copying the page
 * alone leaves the other site pointing at a form ID it does not have. The sender adds each form in the shape
 * of a Fluent Forms export (form row and metas). The receiver runs it through the Fluent Forms importer, which
 * sanitizes fields and settings for the current user; when an earlier sync already made the form, the imported
 * data replaces that form's data and the extra row is removed, so the form keeps its ID. Entries are not sent.
 */
class Sync_Fluent_Forms {
	const PAYLOAD_KEY = 'rsl_ie_fluent_forms';
	const SOURCE_META = '_rsl_ie_source_id';
	const SITE_META   = '_rsl_ie_origin_site';
	const ORIGIN_META = '_rsl_ie_original_post_id';
	const MAX_FORMS   = 20;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return class_exists( '\FluentForm\App\Services\Transfer\TransferService' ) && class_exists( '\FluentForm\Framework\Http\Request\File' );
	}

	private static function tables() {
		global $wpdb;
		return array( $wpdb->prefix . 'fluentform_forms', $wpdb->prefix . 'fluentform_form_meta' );
	}

	/**
	 * Form IDs shown by post content, in order.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === stripos( $content, '[fluentform' ) && false === strpos( $content, 'wp:fluentfom/guten-block' ) ) ) {
			return array();
		}
		preg_match_all( '/\[fluentform\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:fluentfom\/guten-block\s+\{[^}]*"formId"\s*:\s*"?(\d+)/', $content, $m );
		$ids = array_map( 'intval', array_merge( $m[1], $m[2] ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	private static function meta( $form_id, $key ) {
		global $wpdb;
		list( , $meta ) = self::tables();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$meta} WHERE form_id = %d AND meta_key = %s LIMIT 1", $form_id, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function set_meta( $form_id, $key, $value ) {
		global $wpdb;
		list( , $meta ) = self::tables();
		$wpdb->delete( $meta, array( 'form_id' => (int) $form_id, 'meta_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery
		$wpdb->insert( $meta, array( 'form_id' => (int) $form_id, 'meta_key' => $key, 'value' => (string) $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery
	}

	private static function can_manage() {
		return current_user_can( 'fluentform_forms_manager' ) || current_user_can( 'fluentform_full_access' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Sender: add the forms a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || ! self::can_manage() ) {
			return $post_data;
		}
		global $wpdb;
		list( $forms_table, $meta_table ) = self::tables();
		$forms = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_FORMS ) as $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$forms_table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $row ) {
				continue;
			}
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, value FROM {$meta_table} WHERE form_id = %d ORDER BY id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$metas = array_values(
				array_filter(
					(array) $metas,
					static function ( $m ) {
						return '_total_views' !== $m['meta_key'] && 0 !== strpos( (string) $m['meta_key'], '_rsl_ie_' );
					}
				)
			);
			$item = array(
				'id'                  => (int) $row['id'],
				'title'               => (string) $row['title'],
				'status'              => (string) $row['status'],
				'type'                => (string) $row['type'],
				'has_payment'         => (int) $row['has_payment'],
				'form_fields'         => json_decode( (string) $row['form_fields'], true ),
				'appearance_settings' => $row['appearance_settings'],
				'conditions'          => $row['conditions'],
				'metas'               => $metas,
				'site'                => untrailingslashit( home_url() ),
			);
			$origin_id = absint( self::meta( $id, self::ORIGIN_META ) );
			if ( $origin_id ) {
				$item['rsl_ie_origin'] = array( 'id' => $origin_id, 'site' => self::meta( $id, self::SITE_META ) );
			}
			$forms[ 'f' . $id ] = $item;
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
		if ( ! is_array( $forms ) || ! $forms || ! self::active() || ! self::can_manage() ) {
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
	 * @param array $forms Export-shaped form items with id, site and rsl_ie_origin.
	 * @return array Source form ID => local form ID.
	 */
	public static function import( array $forms ) {
		global $wpdb;
		list( $forms_table, $meta_table ) = self::tables();
		$map = array();
		foreach ( array_slice( $forms, 0, self::MAX_FORMS, true ) as $f ) {
			$source_id = is_array( $f ) ? absint( $f['id'] ?? 0 ) : 0;
			if ( ! $source_id || ! is_array( $f['form_fields'] ?? null ) ) {
				continue;
			}
			$site  = untrailingslashit( esc_url_raw( (string) ( $f['site'] ?? '' ) ) );
			$local = self::find( $source_id, $site, $f );
			$made  = self::run_importer( $f );
			if ( ! $made ) {
				continue;
			}
			if ( $local && $local !== $made ) {
				// Move the freshly imported (sanitized) data onto the existing form so it keeps its ID.
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT title, status, appearance_settings, form_fields, has_payment, type, conditions FROM {$forms_table} WHERE id = %d", $made ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $row ) {
					$row['updated_at'] = current_time( 'mysql' );
					$wpdb->update( $forms_table, $row, array( 'id' => $local ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$meta_table} WHERE form_id = %d AND meta_key <> '_total_views' AND meta_key NOT LIKE %s", $local, $wpdb->esc_like( '_rsl_ie_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wpdb->update( $meta_table, array( 'form_id' => $local ), array( 'form_id' => $made ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				$wpdb->delete( $forms_table, array( 'id' => $made ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $meta_table, array( 'form_id' => $made ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} else {
				$local = $made;
				self::set_meta( $local, self::SOURCE_META, $source_id );
				self::set_meta( $local, self::ORIGIN_META, $source_id );
				self::set_meta( $local, self::SITE_META, $site );
			}
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** Import one form through Fluent Forms' own importer; returns the new form ID or 0. */
	private static function run_importer( array $f ) {
		$item = $f;
		unset( $item['site'], $item['rsl_ie_origin'] );
		$item['title'] = sanitize_text_field( (string) ( $item['title'] ?? '' ) );
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp           = wp_tempnam( 'rsl-ie-fluentform' );
		if ( ! $tmp ) {
			return 0;
		}
		file_put_contents( $tmp, wp_json_encode( array( $item ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		try {
			$file   = new \FluentForm\Framework\Http\Request\File( $tmp, 'sync.json', 'application/json' );
			$result = \FluentForm\App\Services\Transfer\TransferService::importForms( $file, false );
			$ids    = array_keys( (array) ( $result['inserted_forms'] ?? array() ) );
			return $ids ? (int) $ids[0] : 0;
		} catch ( \Throwable $e ) {
			return 0;
		} finally {
			wp_delete_file( $tmp );
		}
	}

	/** Local copy of a source form: synced earlier from that site, the form itself on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $f ) {
		global $wpdb;
		list( $forms_table, $meta_table ) = self::tables();
		$exists = static function ( $id ) use ( $wpdb, $forms_table ) {
			return $id && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$forms_table} WHERE id = %d", $id ) ) ? (int) $id : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$origin = isset( $f['rsl_ie_origin'] ) && is_array( $f['rsl_ie_origin'] ) ? $f['rsl_ie_origin'] : array();
		if ( ! empty( $origin['id'] ) && ! empty( $origin['site'] ) && Sync_Origin::is_this_site( (string) $origin['site'] ) ) {
			$own = $exists( absint( $origin['id'] ) );
			if ( $own ) {
				return $own;
			}
		}
		if ( '' !== $site && Sync_Origin::is_this_site( $site ) ) {
			return $exists( $source_id );
		}
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT form_id FROM {$meta_table} WHERE meta_key = %s AND value = %s ORDER BY id LIMIT 20", self::SOURCE_META, (string) $source_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $found as $id ) {
			$from = self::meta( (int) $id, self::SITE_META );
			if ( $exists( (int) $id ) && ( '' === $from || '' === $site || Sync_Origin::same_site( $from, $site ) ) ) {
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
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (int) $id ] ) ? (string) $map[ (int) $id ] : $id; };
		$content = preg_replace_callback( '/(\[fluentform\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:fluentfom\/guten-block\s+\{[^}]*"formId"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
