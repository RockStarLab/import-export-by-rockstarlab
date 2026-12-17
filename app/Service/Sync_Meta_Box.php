<?php
/** Carry Meta Box fields that core meta sync cannot copy as is (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Meta Box stores a "multiple" field that is not cloneable (image_advanced, file_advanced, checkbox_list,
 * multi-select, ...) as one meta row per value. The generic meta payload carries only the first row, and
 * media fields hold attachment IDs of the source site. The sender adds every row of such fields and the
 * files of media fields; the receiver writes all rows back after the media of the batch is saved, with
 * attachment IDs pointed at the local copies.
 */
class Sync_Meta_Box {
	const PAYLOAD_KEY = 'rsl_ie_meta_box';
	const MEDIA_TYPES = array( 'image', 'image_advanced', 'image_upload', 'plupload_image', 'thickbox_image', 'single_image', 'file', 'file_advanced', 'file_upload', 'video' );

	/** @var array Local post ID => received fields, until the media of the batch is saved. */
	private static $received = array();

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return function_exists( 'rwmb_get_object_fields' );
	}

	/**
	 * Meta Box fields of a post type that need special handling, keyed by meta key.
	 *
	 * @param string $post_type Post type.
	 * @return array<string, array{media: bool, multiple: bool, clone: bool}>
	 */
	private static function fields( $post_type ) {
		if ( ! self::active() ) {
			return array();
		}
		$out = array();
		foreach ( (array) rwmb_get_object_fields( $post_type ) as $field ) {
			if ( ! is_array( $field ) || empty( $field['id'] ) || ! empty( $field['storage'] ) && ! $field['storage'] instanceof \RWMB_Post_Storage ) {
				continue;
			}
			$media    = in_array( (string) ( $field['type'] ?? '' ), self::MEDIA_TYPES, true );
			$clone    = ! empty( $field['clone'] );
			$multiple = ! empty( $field['multiple'] ) && ! $clone;
			if ( $media || $multiple ) {
				$out[ (string) $field['id'] ] = array( 'media' => $media, 'multiple' => $multiple, 'clone' => $clone );
			}
		}
		return $out;
	}

	/**
	 * Attachment IDs in Meta Box media fields of a post (all rows, cloned values too).
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function file_ids( $post_id ) {
		$ids = array();
		foreach ( self::fields( (string) get_post_type( $post_id ) ) as $key => $f ) {
			if ( ! $f['media'] ) {
				continue;
			}
			foreach ( get_post_meta( $post_id, $key, false ) as $value ) {
				$value = maybe_unserialize( $value );
				if ( is_array( $value ) ) {
					array_walk_recursive(
						$value,
						static function ( $v ) use ( &$ids ) {
							if ( is_numeric( $v ) && (int) $v > 0 ) {
								$ids[] = (int) $v;
							}
						}
					);
				} elseif ( is_numeric( $value ) && (int) $value > 0 ) {
					$ids[] = (int) $value;
				}
			}
		}
		return array_values( array_unique( array_filter( $ids, static function ( $id ) { return 'attachment' === get_post_type( $id ); } ) ) );
	}

	/**
	 * Sender: add every row of multiple and media fields.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! $post instanceof \WP_Post ) {
			return $post_data;
		}
		$out = array();
		foreach ( self::fields( $post->post_type ) as $key => $f ) {
			if ( ! metadata_exists( 'post', $post->ID, $key ) ) {
				continue;
			}
			$out[ $key ] = array(
				'media'    => $f['media'],
				'multiple' => $f['multiple'],
				'rows'     => array_map( 'maybe_unserialize', get_post_meta( $post->ID, $key, false ) ),
			);
		}
		if ( $out ) {
			$post_data[ self::PAYLOAD_KEY ] = $out;
		}
		return $post_data;
	}

	/** Receiver: keep the fields of a received post until the media of the batch is saved. */
	public static function received( $post_id, $post_data ) {
		if ( is_array( $post_data ) && isset( $post_data[ self::PAYLOAD_KEY ] ) && is_array( $post_data[ self::PAYLOAD_KEY ] ) ) {
			self::$received[ (int) $post_id ] = $post_data[ self::PAYLOAD_KEY ];
		}
	}

	/**
	 * Receiver: write the kept fields, with attachment IDs pointed at the local copies.
	 *
	 * @param int[] $post_ids  Local posts of the batch.
	 * @param array $image_map Source attachment ID => local attachment ID.
	 */
	public static function fix_received( array $post_ids, array $image_map ) {
		foreach ( array_map( 'intval', $post_ids ) as $post_id ) {
			if ( ! isset( self::$received[ $post_id ] ) ) {
				continue;
			}
			$fields = self::$received[ $post_id ];
			unset( self::$received[ $post_id ] );
			$known = self::fields( (string) get_post_type( $post_id ) );
			foreach ( $fields as $key => $field ) {
				$key = (string) $key;
				if ( ! isset( $known[ $key ] ) || ! is_array( $field ) || ! is_array( $field['rows'] ?? null ) ) {
					continue; // Only fields this site defines the same way.
				}
				$rows = array_slice( $field['rows'], 0, 200 );
				if ( $known[ $key ]['media'] ) {
					$rows = array_values( array_filter( array_map( static function ( $row ) use ( $image_map ) { return self::map_ids( $row, $image_map ); }, $rows ), static function ( $row ) { return null !== $row && array() !== $row; } ) );
				}
				delete_post_meta( $post_id, $key );
				if ( $known[ $key ]['multiple'] ) {
					foreach ( $rows as $row ) {
						add_post_meta( $post_id, $key, wp_slash( $row ) );
					}
				} elseif ( $rows ) {
					update_post_meta( $post_id, $key, wp_slash( $rows[0] ) );
				}
			}
		}
	}

	/** Point attachment IDs at local copies; IDs without a copy are dropped. */
	private static function map_ids( $value, array $image_map ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$mapped = self::map_ids( $v, $image_map );
				if ( null !== $mapped ) {
					$out[ $k ] = $mapped;
				}
			}
			return array_values( $value ) === $value ? array_values( $out ) : $out;
		}
		if ( is_numeric( $value ) && (int) $value > 0 ) {
			return empty( $image_map[ (int) $value ] ) ? null : (string) (int) $image_map[ (int) $value ];
		}
		return $value;
	}
}
