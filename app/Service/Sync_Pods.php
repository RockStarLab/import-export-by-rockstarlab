<?php
/** Carry Pods relationship and file fields with their posts (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Pods keeps a multi-value relationship or file field as one meta row per value (plus an ordered
 * _pods_<field> list and, when enabled, the podsrel table). The generic meta payload carries only the first
 * row, with IDs of the source site. The sender adds each such field as an ordered list (and the files to the
 * post media); after the batch is saved, the receiver points post IDs at the local copies, file IDs at the
 * local attachments, and saves the field through Pods so every storage Pods uses is updated.
 */
class Sync_Pods {
	const PAYLOAD_KEY = 'rsl_ie_pods';
	const MAX_VALUES  = 200;

	/** @var array Local post ID => [post type, fields], until the batch is saved. */
	private static $received = array();

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return function_exists( 'pods' ) && function_exists( 'pods_api' );
	}

	/**
	 * Relationship and file fields of a post type pod.
	 *
	 * @param string $post_type Post type.
	 * @return array<string, array{kind: string, target: string}> kind: post|file|simple.
	 */
	private static function fields( $post_type ) {
		if ( ! self::active() || '' === (string) $post_type ) {
			return array();
		}
		$pod = pods_api()->load_pod( array( 'name' => $post_type ), false );
		if ( empty( $pod ) || 'post_type' !== ( is_array( $pod ) ? ( $pod['type'] ?? '' ) : $pod->get_type() ) ) {
			return array();
		}
		$fields = is_array( $pod ) ? (array) ( $pod['fields'] ?? array() ) : (array) $pod->get_fields();
		$out    = array();
		foreach ( $fields as $name => $field ) {
			$type   = (string) ( is_array( $field ) ? ( $field['type'] ?? '' ) : $field->get_type() );
			$object = (string) ( is_array( $field ) ? ( $field['pick_object'] ?? '' ) : $field->get_arg( 'pick_object' ) );
			$val    = (string) ( is_array( $field ) ? ( $field['pick_val'] ?? '' ) : $field->get_arg( 'pick_val' ) );
			if ( 'file' === $type ) {
				$out[ (string) $name ] = array( 'kind' => 'file', 'target' => 'attachment' );
			} elseif ( 'pick' === $type && 'post_type' === $object && '' !== $val ) {
				$out[ (string) $name ] = array( 'kind' => 'post', 'target' => $val );
			} elseif ( 'pick' === $type && 'media' === $object ) {
				$out[ (string) $name ] = array( 'kind' => 'file', 'target' => 'attachment' );
			} elseif ( 'pick' === $type && 'custom-simple' === $object ) {
				$out[ (string) $name ] = array( 'kind' => 'simple', 'target' => '' );
			}
		}
		return $out;
	}

	/** Values of a field in Pods order. */
	private static function values( $post_id, $name ) {
		$order = get_post_meta( $post_id, '_pods_' . $name, true );
		$rows  = is_array( $order ) && $order ? $order : get_post_meta( $post_id, $name, false );
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$row = maybe_unserialize( $row );
			foreach ( is_array( $row ) ? $row : array( $row ) as $v ) {
				if ( is_scalar( $v ) && '' !== (string) $v ) {
					$out[] = (string) $v;
				}
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, self::MAX_VALUES );
	}

	/**
	 * Attachment IDs in Pods file fields of a post.
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function file_ids( $post_id ) {
		$ids = array();
		foreach ( self::fields( (string) get_post_type( $post_id ) ) as $name => $f ) {
			if ( 'file' === $f['kind'] ) {
				foreach ( self::values( $post_id, $name ) as $v ) {
					if ( 'attachment' === get_post_type( (int) $v ) ) {
						$ids[] = (int) $v;
					}
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Sender: add relationship, file and multi-value fields as ordered lists.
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
		foreach ( self::fields( $post->post_type ) as $name => $f ) {
			if ( metadata_exists( 'post', $post->ID, $name ) || metadata_exists( 'post', $post->ID, '_pods_' . $name ) ) {
				$out[ $name ] = array( 'kind' => $f['kind'], 'values' => self::values( $post->ID, $name ) );
			}
		}
		if ( $out ) {
			$post_data[ self::PAYLOAD_KEY ] = $out;
		}
		return $post_data;
	}

	/** Receiver: keep the fields until the batch and its media are saved. */
	public static function received( $post_id, $post_data ) {
		if ( is_array( $post_data ) && isset( $post_data[ self::PAYLOAD_KEY ] ) && is_array( $post_data[ self::PAYLOAD_KEY ] ) ) {
			self::$received[ (int) $post_id ] = $post_data[ self::PAYLOAD_KEY ];
		}
	}

	/**
	 * Receiver: save the kept fields through Pods with local IDs.
	 *
	 * @param array $source_to_local Source post ID => local post ID for this batch.
	 * @param array $image_map       Source attachment ID => local attachment ID.
	 */
	public static function fix_received( array $source_to_local, array $image_map ) {
		if ( ! self::$received || ! self::active() ) {
			self::$received = array();
			return;
		}
		$source_to_local = array_map( 'intval', $source_to_local );
		$posts           = self::$received;
		self::$received  = array();
		foreach ( $posts as $post_id => $fields ) {
			$type  = (string) get_post_type( $post_id );
			$known = self::fields( $type );
			$save  = array();
			foreach ( $fields as $name => $field ) {
				$name = (string) $name;
				if ( ! isset( $known[ $name ] ) || ! is_array( $field ) || ! is_array( $field['values'] ?? null ) ) {
					continue; // Only fields this site defines the same way.
				}
				$values = array();
				foreach ( array_slice( $field['values'], 0, self::MAX_VALUES ) as $v ) {
					if ( 'simple' === $known[ $name ]['kind'] ) {
						$values[] = sanitize_text_field( (string) $v );
					} elseif ( 'file' === $known[ $name ]['kind'] ) {
						$local = (int) ( $image_map[ (int) $v ] ?? 0 );
						if ( $local > 0 ) {
							$values[] = $local;
						}
					} else {
						$local = self::local_post( (int) $v, $known[ $name ]['target'], $source_to_local );
						if ( $local > 0 ) {
							$values[] = $local;
						}
					}
				}
				$save[ $name ] = $values;
			}
			if ( $save ) {
				pods( $type, (int) $post_id )->save( $save );
			}
		}
	}

	/** Local copy of a source post: from this batch, or from an earlier sync. */
	private static function local_post( $source_id, $post_type, array $source_to_local ) {
		if ( $source_id <= 0 ) {
			return 0;
		}
		if ( ! empty( $source_to_local[ $source_id ] ) ) {
			return (int) $source_to_local[ $source_id ];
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
