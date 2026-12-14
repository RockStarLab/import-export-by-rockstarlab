<?php
/**
 * Plain PHP objects (stdClass) inside synced meta values.
 *
 * Content Sync sends meta as JSON, and JSON turns an object into an array on the other site.
 * Plugins that keep objects in meta (page builders, for example) then read an array where they
 * expect an object and drop the data. A stdClass is sent as a marked array and turned back into
 * an object before it is saved. Only stdClass is rebuilt: other classes are never created.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Sync_Meta_Objects {

	const MARK = '__rsl_ie_object';

	/**
	 * Mark a stdClass so it survives JSON. Call it on the sending site.
	 *
	 * @param mixed    $value Meta value (as read from the database).
	 * @param callable $child Converts each property value (recursion of the caller).
	 * @return mixed
	 */
	public static function pack( $value, callable $child ) {
		$props = [];
		foreach ( get_object_vars( $value ) as $key => $item ) {
			$props[ $key ] = $child( $item );
		}
		return [
			self::MARK => 'stdClass',
			'props'    => (object) $props,
		];
	}

	/**
	 * Rebuild marked values as objects. Call it on the receiving site before saving.
	 *
	 * @param mixed $value Received value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	public static function restore( $value, $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > 64 ) {
			return $value;
		}
		if ( 2 === count( $value ) && isset( $value[ self::MARK ] ) && 'stdClass' === $value[ self::MARK ] && array_key_exists( 'props', $value ) && is_array( $value['props'] ) ) {
			$object = new \stdClass();
			foreach ( $value['props'] as $key => $item ) {
				// PHP refuses property names that start with a NUL byte; such a key is dropped.
				if ( 0 === strpos( (string) $key, "\0" ) ) {
					continue;
				}
				$object->{$key} = self::restore( $item, $depth + 1 );
			}
			return $object;
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::restore( $item, $depth + 1 );
		}
		return $value;
	}

	/**
	 * Save one synced meta value, objects included.
	 *
	 * wp_slash() leaves objects alone, and update_post_meta() unslashes them in place, a second time
	 * when it adds a new key. So every string is slashed here, and a new key is added directly.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value, unslashed.
	 * @return void
	 */
	public static function save( $post_id, $key, $value ) {
		$slashed = map_deep(
			$value,
			static function ( $item ) {
				return is_string( $item ) ? wp_slash( $item ) : $item;
			}
		);
		if ( metadata_exists( 'post', $post_id, $key ) ) {
			update_post_meta( $post_id, $key, $slashed );
			return;
		}
		add_post_meta( $post_id, $key, $slashed, true );
	}
}
