<?php
/** Carry the versions and files of Download Monitor downloads with Content Sync (push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A Download Monitor download (dlm_download) keeps its files in child posts of the
 * dlm_download_version type: version number, file URLs in the _files meta (JSON list), size and
 * hashes. The sender adds the versions to the payload of the download and their files to its
 * media, so the files travel with it. The receiver creates or updates the versions under the
 * local download, points their file URLs at the local copies and moves a new copy into the
 * protected uploads/dlm_uploads folder. Download counts and logs stay on each site.
 */
class Sync_Download_Monitor {
	const POST_TYPE    = 'dlm_download';
	const VERSION_TYPE = 'dlm_download_version';
	const PAYLOAD_KEY  = 'rsl_ie_dlm_versions';
	const SOURCE_META  = '_rsl_ie_dlm_source_version';
	const VERSION_META = array( '_version', '_filesize', '_md5', '_sha1', '_sha256', '_crc32' );
	const FOLDER       = 'dlm_uploads';

	/** Received versions by local download ID, kept until the media of the batch is known. */
	private static $received = array();

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return post_type_exists( self::POST_TYPE ) && post_type_exists( self::VERSION_TYPE );
	}

	/** Version posts of a download, in Download Monitor order. */
	private static function versions( $download_id ) {
		return get_posts(
			array(
				'post_type'      => self::VERSION_TYPE,
				'post_parent'    => (int) $download_id,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'orderby'        => 'menu_order',
				'order'          => 'ASC',
			)
		);
	}

	/** File URLs of a version (the _files meta is a JSON list, older versions keep an array). */
	private static function files( $version_id ) {
		$files = get_post_meta( (int) $version_id, '_files', true );
		if ( is_string( $files ) ) {
			$files = json_decode( $files, true );
		}
		return array_values( array_filter( is_array( $files ) ? $files : array(), 'is_string' ) );
	}

	/** Attachment ID of each file URL of a version that is in the Media Library, by position. */
	private static function file_attachment_ids( $version_id ) {
		$out = array();
		foreach ( self::files( $version_id ) as $i => $url ) {
			$out[ $i ] = (int) \RockStarLab\ImportExport\Helper\Content_Sync_Media::attachment_url_to_original_postid( $url );
		}
		return $out;
	}

	/**
	 * Attachment IDs of the files of a download (all versions).
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function file_ids( $post_id ) {
		if ( self::POST_TYPE !== get_post_type( $post_id ) || ! self::active() ) {
			return array();
		}
		$out = array();
		foreach ( self::versions( $post_id ) as $version ) {
			foreach ( self::files( $version->ID ) as $url ) {
				$id = (int) \RockStarLab\ImportExport\Helper\Content_Sync_Media::attachment_url_to_original_postid( $url );
				if ( $id > 0 && 'attachment' === get_post_type( $id ) ) {
					$out[] = $id;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Sender: add the versions of a download to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type || ! self::active() ) {
			return $post_data;
		}
		$versions = array();
		foreach ( self::versions( $post->ID ) as $version ) {
			$meta = array();
			foreach ( self::VERSION_META as $key ) {
				$meta[ $key ] = (string) get_post_meta( $version->ID, $key, true );
			}
			$versions[] = array(
				'source_id'  => (int) $version->ID,
				'title'      => $version->post_title,
				'status'     => $version->post_status,
				'menu_order' => (int) $version->menu_order,
				'date'       => $version->post_date,
				'meta'       => $meta,
				'files'      => self::files( $version->ID ),
				'file_ids'   => self::file_attachment_ids( $version->ID ),
			);
		}
		$post_data[ self::PAYLOAD_KEY ] = $versions;
		return $post_data;
	}

	/**
	 * Receiver: keep the versions of a received download until the media of the batch is saved.
	 *
	 * @param int   $post_id   Local download.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		if ( is_array( $post_data ) && isset( $post_data[ self::PAYLOAD_KEY ] ) && is_array( $post_data[ self::PAYLOAD_KEY ] ) && self::POST_TYPE === get_post_type( (int) $post_id ) ) {
			self::$received[ (int) $post_id ] = $post_data[ self::PAYLOAD_KEY ];
		}
	}

	/**
	 * Receiver: write the versions of the received downloads, with their files pointed at the local copies.
	 *
	 * @param int[] $post_ids      Local posts of this sync.
	 * @param array $image_map     Source attachment ID => local attachment ID.
	 * @param array $image_sources Source media payload.
	 * @return void
	 */
	public static function fix_received( array $post_ids, array $image_map, array $image_sources ) {
		if ( ! self::active() ) {
			self::$received = array();
			return;
		}
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $post_id ) {
			if ( isset( self::$received[ $post_id ] ) && current_user_can( 'edit_post', $post_id ) ) {
				self::write_versions( $post_id, self::$received[ $post_id ], $image_map, $image_sources );
			}
			unset( self::$received[ $post_id ] );
		}
	}

	private static function write_versions( $download_id, array $versions, array $image_map, array $image_sources ) {
		$existing = array();
		foreach ( self::versions( $download_id ) as $version ) {
			$source = (int) get_post_meta( $version->ID, self::SOURCE_META, true );
			if ( $source > 0 ) {
				$existing[ $source ] = (int) $version->ID;
			}
		}
		$kept = array();
		foreach ( $versions as $version ) {
			$source = (int) ( $version['source_id'] ?? 0 );
			if ( $source <= 0 || ! is_array( $version ) ) {
				continue;
			}
			$status = in_array( $version['status'] ?? '', array( 'publish', 'draft', 'private' ), true ) ? $version['status'] : 'publish';
			$args   = array(
				'post_type'   => self::VERSION_TYPE,
				'post_parent' => (int) $download_id,
				'post_title'  => sanitize_text_field( (string) ( $version['title'] ?? '' ) ),
				'post_status' => $status,
				'menu_order'  => (int) ( $version['menu_order'] ?? 0 ),
			);
			if ( isset( $existing[ $source ] ) ) {
				$args['ID'] = $existing[ $source ];
				$id         = wp_update_post( $args, true );
			} else {
				if ( ! empty( $version['date'] ) && is_string( $version['date'] ) ) {
					$args['post_date'] = $version['date'];
				}
				$id = wp_insert_post( $args, true );
			}
			if ( is_wp_error( $id ) || ! $id ) {
				continue;
			}
			$id     = (int) $id;
			$kept[] = $id;
			update_post_meta( $id, self::SOURCE_META, $source );
			foreach ( self::VERSION_META as $key ) {
				if ( isset( $version['meta'][ $key ] ) && is_scalar( $version['meta'][ $key ] ) ) {
					update_post_meta( $id, $key, sanitize_text_field( (string) $version['meta'][ $key ] ) );
				}
			}
			$files = array();
			$file_ids = (array) ( $version['file_ids'] ?? array() );
			foreach ( (array) ( $version['files'] ?? array() ) as $i => $url ) {
				if ( is_string( $url ) && '' !== $url ) {
					$files[] = self::local_file_url( esc_url_raw( $url ), (int) ( $file_ids[ $i ] ?? 0 ), $image_map, $image_sources );
				}
			}
			update_post_meta( $id, '_files', wp_slash( wp_json_encode( array_values( array_filter( $files ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
		}
		// A version removed on the other site goes here too; versions made on this site stay.
		foreach ( $existing as $id ) {
			if ( ! in_array( $id, $kept, true ) ) {
				wp_delete_post( $id, true );
			}
		}
		delete_transient( 'dlm_file_version_ids_' . (int) $download_id );
	}

	/** URL of the local copy of a file that came with the sync, or the URL as it was sent. */
	private static function local_file_url( $url, $source_id, array $image_map, array $image_sources ) {
		$local = $source_id > 0 && ! empty( $image_map[ $source_id ] ) ? (int) $image_map[ $source_id ] : 0;
		if ( $local <= 0 && $image_map ) {
			// Sent without the attachment ID: follow the URL to the uploaded copy.
			$fixed = \RockStarLab\ImportExport\Helper\Content_Sync_Replacer::fix_local_image_urls_in_content( $url, $image_map, $image_sources );
			$local = is_string( $fixed ) ? (int) \RockStarLab\ImportExport\Helper\Content_Sync_Media::attachment_url_to_original_postid( $fixed ) : 0;
			$local = in_array( $local, array_map( 'intval', $image_map ), true ) ? $local : 0;
		}
		if ( $local <= 0 || 'attachment' !== get_post_type( $local ) ) {
			return $url;
		}
		self::move_to_protected_folder( $local );
		$local_url = wp_get_attachment_url( $local );
		return $local_url ? $local_url : $url;
	}

	/**
	 * Download Monitor keeps its files in uploads/dlm_uploads, which it protects from direct
	 * downloads. Move a copy that this sync just created there (same year/month).
	 *
	 * @param int $id Local attachment.
	 * @return void
	 */
	private static function move_to_protected_folder( $id ) {
		if ( wp_attachment_is_image( $id ) ) {
			return;
		}
		$created = strtotime( (string) get_post_field( 'post_date_gmt', $id ) . ' UTC' );
		if ( ! $created || $created < time() - 15 * MINUTE_IN_SECONDS ) {
			return;
		}
		$relative = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $relative || 0 === strpos( $relative, self::FOLDER . '/' ) ) {
			return;
		}
		$uploads = wp_upload_dir();
		$source  = trailingslashit( $uploads['basedir'] ) . $relative;
		$target  = trailingslashit( $uploads['basedir'] ) . self::FOLDER . '/' . ltrim( $relative, '/' );
		if ( ! is_file( $source ) || file_exists( $target ) || ! wp_mkdir_p( dirname( $target ) ) ) {
			return;
		}
		if ( @rename( $source, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.rename_rename -- Same-filesystem move inside uploads.
			update_post_meta( $id, '_wp_attached_file', self::FOLDER . '/' . ltrim( $relative, '/' ) );
		}
	}
}
