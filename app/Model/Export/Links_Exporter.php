<?php
/**
 * Links Exporter
 *
 * Exports the links found in the content of posts and pages, one row per link.
 *
 * @package RockStarLab\ImportExport\Model\Export
 */

namespace RockStarLab\ImportExport\Model\Export;

defined( 'ABSPATH' ) || exit;

class Links_Exporter extends Abstract_Exporter {

	/**
	 * Rows built in this request, keyed by the options that shape them.
	 *
	 * @var array<string,array>
	 */
	private static $cache = [];

	public function get_name() {
		return 'links';
	}

	public function get_description() {
		return __( 'Export the links in posts and pages, one row per link', 'import-export-by-rockstarlab' );
	}

	public function get_supported_filters() {
		return [
			'post_types'  => __( 'Post types whose content is read (default: post and page)', 'import-export-by-rockstarlab' ),
			'post_status' => __( 'Post statuses (default: publish)', 'import-export-by-rockstarlab' ),
			'link_scope'  => __( 'external (default), internal or all', 'import-export-by-rockstarlab' ),
			'link_source' => __( 'links (default), images (img tags in the content) or all', 'import-export-by-rockstarlab' ),
			'filters'     => __( 'Conditions on the columns, for example link_host contains example.com', 'import-export-by-rockstarlab' ),
		];
	}

	public function get_available_fields() {
		return [ 'post_id', 'post_title', 'post_type', 'post_status', 'permalink', 'link_url', 'link_host', 'link_text', 'link_type', 'link_rel', 'link_target', 'nofollow', 'element', 'attachment_id' ];
	}

	public function get_default_fields() {
		return [ 'post_id', 'post_title', 'permalink', 'link_url', 'link_text', 'link_rel', 'link_target' ];
	}

	public function validate_options( $options ) {
		$validation = parent::validate_options( $options );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		if ( isset( $options['link_scope'] ) && ! in_array( $options['link_scope'], [ 'external', 'internal', 'all' ], true ) ) {
			return new \WP_Error( 'invalid_link_scope', __( 'link_scope must be external, internal or all.', 'import-export-by-rockstarlab' ) );
		}
		if ( isset( $options['link_source'] ) && ! in_array( $options['link_source'], [ 'links', 'images', 'all' ], true ) ) {
			return new \WP_Error( 'invalid_link_source', __( 'link_source must be links, images or all.', 'import-export-by-rockstarlab' ) );
		}
		return true;
	}

	public function get_count( $options = [] ) {
		return count( $this->rows( $options ) );
	}

	public function get_data( $options = [] ) {
		$rows   = $this->rows( $options );
		$offset = max( 0, (int) ( $options['offset'] ?? 0 ) );
		$limit  = (int) ( $options['limit'] ?? -1 );
		return array_slice( $rows, $offset, $limit > 0 ? $limit : null );
	}

	/**
	 * Every matching link row, in post ID order.
	 *
	 * @param array $options Options.
	 * @return array[]
	 */
	private function rows( array $options ) {
		// post_types is the option of this export; post_type (the shared option of other exports) works too.
		$types = $options['post_types'] ?? ( $options['post_type'] ?? [ 'post', 'page' ] );
		$types = is_string( $types ) ? explode( ',', $types ) : (array) $types;
		$types = array_values( array_filter( array_map( 'sanitize_key', array_map( 'trim', $types ) ), 'post_type_exists' ) );
		$types = $types ? $types : [ 'post', 'page' ];
		$stat  = (array) ( $options['post_status'] ?? [ 'publish' ] );
		$stat  = array_map( 'sanitize_key', is_string( $options['post_status'] ?? null ) ? explode( ',', $options['post_status'] ) : $stat );
		$scope = in_array( $options['link_scope'] ?? '', [ 'internal', 'all' ], true ) ? $options['link_scope'] : 'external';
		$conds = is_array( $options['filters'] ?? null ) ? $options['filters'] : [];
		$src   = in_array( $options['link_source'] ?? '', [ 'images', 'all' ], true ) ? $options['link_source'] : 'links';
		// Conditions on post_status and link_type (the Filters step) choose what is read.
		foreach ( $conds as $c ) {
			$field = is_array( $c ) ? ( $c['field'] ?? '' ) : '';
			if ( 'post_status' === $field && in_array( $c['condition'] ?? '', [ 'equals', 'in' ], true ) ) {
				$stat = array_map( 'sanitize_key', array_map( 'trim', is_array( $c['value'] ) ? $c['value'] : explode( ',', (string) $c['value'] ) ) );
			}
			if ( 'link_type' === $field ) {
				$scope = 'all';
			}
			// A condition on element (a or img) decides itself which kinds are read.
			if ( 'element' === $field ) {
				$src = 'all';
			}
		}
		$key   = md5( wp_json_encode( [ $types, $stat, $scope, $conds, $src ] ) );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$ids  = get_posts(
			[
				'post_type'        => $types,
				'post_status'      => $stat,
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => false,
			]
		);
		$rows = [];
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$found = [];
			if ( 'images' !== $src && false !== stripos( $post->post_content, '<a' ) ) {
				$found = self::links_in( $post->post_content );
			}
			if ( 'links' !== $src && false !== stripos( $post->post_content, '<img' ) ) {
				$found = array_merge( $found, self::images_in( $post->post_content ) );
			}
			foreach ( $found as $link ) {
				$host = strtolower( (string) wp_parse_url( $link['href'], PHP_URL_HOST ) );
				$type = ( '' === $host || $host === $home || preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home ) ) ? 'internal' : 'external';
				if ( 'all' !== $scope && $type !== $scope ) {
					continue;
				}
				$row = [
					'post_id'     => (int) $post->ID,
					'post_title'  => get_the_title( $post ),
					'post_type'   => $post->post_type,
					'post_status' => $post->post_status,
					'permalink'   => get_permalink( $post ),
					'link_url'    => $link['href'],
					'link_host'   => $host,
					'link_text'   => $link['text'],
					'link_type'   => $type,
					'link_rel'    => $link['rel'],
					'link_target' => $link['target'],
					'nofollow'    => preg_match( '/(^|\s)nofollow(\s|$)/i', $link['rel'] ) ? 'yes' : 'no',
					'element'     => $link['element'] ?? 'a',
				];
				$row['attachment_id'] = 'img' === $row['element'] && 'internal' === $type ? self::attachment_id( $link ) : '';
				if ( self::row_matches( $row, $conds ) ) {
					$rows[] = $row;
				}
			}
		}
		self::$cache[ $key ] = $rows;
		return $rows;
	}

	/**
	 * Links with an http(s) or relative href in a piece of HTML.
	 *
	 * @param string $html HTML.
	 * @return array[] [ href, text, rel, target ]
	 */
	public static function links_in( $html ) {
		$out = [];
		if ( ! preg_match_all( '#<a\s([^>]*)>(.*?)</a>#is', (string) $html, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $a ) {
			$attrs = [];
			if ( preg_match_all( '#([a-z][a-z0-9_:-]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $a[1], $at, PREG_SET_ORDER ) ) {
				foreach ( $at as $x ) {
					$val                          = '' !== ( $x[3] ?? '' ) ? $x[3] : ( '' !== ( $x[4] ?? '' ) ? $x[4] : ( $x[5] ?? '' ) );
					$attrs[ strtolower( $x[1] ) ] = html_entity_decode( $val, ENT_QUOTES, 'UTF-8' );
				}
			}
			$href = trim( (string) ( $attrs['href'] ?? '' ) );
			if ( '' === $href || '#' === $href[0] || preg_match( '#^(mailto|tel|javascript|data):#i', $href ) ) {
				continue;
			}
			$text = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $a[2] ), ENT_QUOTES, 'UTF-8' ) ) );
			if ( '' === $text && preg_match( '#<img[^>]*\salt\s*=\s*"([^"]*)"#i', $a[2], $alt ) ) {
				$text = '[image] ' . html_entity_decode( $alt[1], ENT_QUOTES, 'UTF-8' );
			}
			$out[] = [
				'href'   => $href,
				'text'   => $text,
				'rel'    => trim( (string) ( $attrs['rel'] ?? '' ) ),
				'target' => trim( (string) ( $attrs['target'] ?? '' ) ),
			];
		}
		return $out;
	}

	/**
	 * Images (img tags with an http(s) or relative src) in a piece of HTML.
	 *
	 * @param string $html HTML.
	 * @return array[] [ href (the src), text (the alt), rel, target, element, class ]
	 */
	public static function images_in( $html ) {
		$out = [];
		if ( ! preg_match_all( '#<img\s([^>]*?)/?>#is', (string) $html, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $img ) {
			$attrs = [];
			if ( preg_match_all( '#([a-z][a-z0-9_:-]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $img[1], $at, PREG_SET_ORDER ) ) {
				foreach ( $at as $x ) {
					$val                          = '' !== ( $x[3] ?? '' ) ? $x[3] : ( '' !== ( $x[4] ?? '' ) ? $x[4] : ( $x[5] ?? '' ) );
					$attrs[ strtolower( $x[1] ) ] = html_entity_decode( $val, ENT_QUOTES, 'UTF-8' );
				}
			}
			$src = trim( (string) ( $attrs['src'] ?? '' ) );
			if ( '' === $src || preg_match( '#^(data|blob):#i', $src ) ) {
				continue;
			}
			$out[] = [
				'href'    => $src,
				'text'    => trim( (string) ( $attrs['alt'] ?? '' ) ),
				'rel'     => '',
				'target'  => '',
				'element' => 'img',
				'class'   => (string) ( $attrs['class'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * The Media Library item an image on this site shows: the wp-image-<id> class, else its file address.
	 *
	 * @param array $img A row of images_in().
	 * @return int|string Attachment ID, or '' when the file is not in the Media Library.
	 */
	private static function attachment_id( array $img ) {
		if ( preg_match( '/(^|\s)wp-image-(\d+)(\s|$)/', (string) ( $img['class'] ?? '' ), $c ) && 'attachment' === get_post_type( (int) $c[2] ) ) {
			return (int) $c[2];
		}
		$url = (string) $img['href'];
		if ( '/' === substr( $url, 0, 1 ) && '/' !== substr( $url, 1, 1 ) ) {
			$url = home_url( $url );
		}
		$id = attachment_url_to_postid( $url );
		if ( ! $id ) {
			// A resized copy (photo-300x200.jpg) belongs to the original file.
			$id = attachment_url_to_postid( preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $url ) );
		}
		return $id ? (int) $id : '';
	}

	/**
	 * Check a row against simple column conditions (all must match).
	 *
	 * @param array $row   Row.
	 * @param array $conds Conditions [ field, condition, value ].
	 * @return bool
	 */
	private static function row_matches( array $row, array $conds ) {
		foreach ( $conds as $c ) {
			if ( ! is_array( $c ) || empty( $c['field'] ) || ! array_key_exists( $c['field'], $row ) ) {
				continue;
			}
			$v    = strtolower( (string) $row[ $c['field'] ] );
			$want = $c['value'] ?? '';
			$list = array_map( 'strtolower', array_map( 'trim', is_array( $want ) ? $want : explode( ',', (string) $want ) ) );
			$w    = strtolower( (string) ( is_array( $want ) ? implode( ',', $want ) : $want ) );
			switch ( $c['condition'] ?? 'equals' ) {
				case 'not_equals':
					$ok = $v !== $w;
					break;
				case 'contains':
					$ok = '' !== $w && false !== strpos( $v, $w );
					break;
				case 'not_contains':
					$ok = '' === $w || false === strpos( $v, $w );
					break;
				case 'in':
					$ok = in_array( $v, $list, true );
					break;
				case 'not_in':
					$ok = ! in_array( $v, $list, true );
					break;
				case 'is_empty':
					$ok = '' === $v;
					break;
				case 'is_not_empty':
					$ok = '' !== $v;
					break;
				default:
					$ok = $v === $w;
			}
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}
}
