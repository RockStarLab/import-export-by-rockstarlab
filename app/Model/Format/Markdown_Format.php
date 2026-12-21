<?php
/**
 * Markdown export: a ZIP with one Markdown file per post.
 *
 * @package RockStarLab\ImportExport\Model\Format
 */

namespace RockStarLab\ImportExport\Model\Format;

use RockStarLab\ImportExport\Helper\Html_Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Writes each exported row as a Markdown file with YAML front matter, laid
 * out for Hugo (content/posts/<slug>.md) or Jekyll
 * (_posts/<yyyy-mm-dd>-<slug>.md). The post content is converted from HTML
 * to Markdown; the other exported fields go into the front matter.
 * Export only: Markdown files are not read back by the importer.
 */
class Markdown_Format implements File_Format_Interface {

	/**
	 * Fields that become front matter keys with another name, or the body.
	 */
	private const KEYS = [
		'post_title'         => 'title',
		'post_date'          => 'date',
		'post_modified'      => 'lastmod',
		'post_name'          => 'slug',
		'post_excerpt'       => 'description',
		'post_author'        => 'author',
		'author_name'        => 'author',
		'featured_image_url' => 'image',
		'featured_image'     => 'image',
		'permalink'          => 'wordpress_url',
		'category_names'     => 'categories',
		'taxonomy_category'  => 'categories',
		'categories'         => 'categories',
		'tag_names'          => 'tags',
		'taxonomy_post_tag'  => 'tags',
		'tags'               => 'tags',
		'ID'                 => 'wordpress_id',
	];

	/**
	 * Write the ZIP.
	 *
	 * @param array|\Traversable $data Rows.
	 * @param string             $file_path Target ZIP.
	 * @param array              $options flavor: hugo (default) or jekyll.
	 * @return bool|\WP_Error
	 */
	public function generate( $data, $file_path, $options = [] ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'zip_unavailable', __( 'The ZIP extension of PHP is needed for a Markdown export.', 'import-export-by-rockstarlab' ) );
		}
		$flavor = 'jekyll' === ( $options['flavor'] ?? '' ) ? 'jekyll' : 'hugo';
		$zip    = new \ZipArchive();
		if ( true !== $zip->open( $file_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return new \WP_Error( 'file_write_error', __( 'Cannot write the Markdown export file.', 'import-export-by-rockstarlab' ) );
		}
		$used  = [];
		$count = 0;
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			list( $name, $text ) = $this->file( $row, $flavor, $count );
			$base = $name;
			$n    = 2;
			while ( isset( $used[ $name ] ) ) {
				$name = preg_replace( '/\.md$/', '', $base ) . '-' . ( $n++ ) . '.md';
			}
			$used[ $name ] = true;
			$zip->addFromString( $name, $text );
			++$count;
		}
		if ( 0 === $count ) {
			$zip->addFromString( 'README.md', "No posts matched this export.\n" );
		}
		return $zip->close() ? true : new \WP_Error( 'file_write_error', __( 'Cannot write the Markdown export file.', 'import-export-by-rockstarlab' ) );
	}

	/**
	 * File name and text of one row.
	 *
	 * @param array  $row Row.
	 * @param string $flavor hugo or jekyll.
	 * @param int    $index Row number.
	 * @return array{0:string,1:string}
	 */
	private function file( array $row, $flavor, $index ) {
		$front = [];
		$body  = '';
		foreach ( $row as $field => $value ) {
			if ( 'post_content' === $field ) {
				$body = Html_Markdown::convert( is_scalar( $value ) ? (string) $value : '' );
				continue;
			}
			if ( 'post_status' === $field ) {
				if ( 'publish' !== $value && '' !== $value ) {
					$front['draft'] = true;
				}
				continue;
			}
			$key = self::KEYS[ $field ] ?? (string) $field;
			if ( isset( $front[ $key ] ) && '' !== $front[ $key ] && [] !== $front[ $key ] ) {
				continue;
			}
			if ( in_array( $key, [ 'categories', 'tags' ], true ) ) {
				$front[ $key ] = $this->terms( $value );
				continue;
			}
			if ( in_array( $key, [ 'date', 'lastmod' ], true ) ) {
				$front[ $key ] = $this->date( $value );
				continue;
			}
			$front[ $key ] = is_scalar( $value ) || null === $value ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$title = (string) ( $front['title'] ?? '' );
		$slug  = sanitize_title( (string) ( $front['slug'] ?? '' ) );
		if ( '' === $slug && isset( $row['permalink'] ) && is_string( $row['permalink'] ) && null === wp_parse_url( $row['permalink'], PHP_URL_QUERY ) ) {
			$slug = sanitize_title( basename( (string) wp_parse_url( $row['permalink'], PHP_URL_PATH ) ) );
		}
		if ( '' === $slug ) {
			$slug = sanitize_title( $title );
		}
		// WordPress keeps non-Latin slugs percent-encoded; a file name should be readable.
		$plain = preg_replace( '#[/\\\\\x00-\x1f\x7f]+#u', '-', rawurldecode( $slug ) );
		$slug  = null === $plain ? $slug : $plain;
		if ( '' === $slug ) {
			$slug = 'post-' . ( $index + 1 );
		}
		if ( 'jekyll' === $flavor ) {
			// Jekyll publishes every file in _posts unless it says published: false.
			if ( ! empty( $front['draft'] ) ) {
				unset( $front['draft'] );
				$front['published'] = false;
			}
			$front = [ 'layout' => 'post' ] + $front;
			$day   = preg_match( '/^(\d{4}-\d{2}-\d{2})/', (string) ( $front['date'] ?? '' ), $m ) ? $m[1] : gmdate( 'Y-m-d' );
			$name  = '_posts/' . $day . '-' . $slug . '.md';
		} else {
			$name = 'content/posts/' . $slug . '.md';
		}
		return [ $name, "---\n" . $this->yaml( $front ) . "---\n\n" . $body ];
	}

	/**
	 * Term names from a names list, a JSON term list or an array.
	 *
	 * @param mixed $value Cell.
	 * @return string[]
	 */
	private function terms( $value ) {
		if ( is_string( $value ) && '' !== $value && in_array( $value[0], [ '[', '{' ], true ) ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				$value = $decoded;
			}
		}
		$names = [];
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$names[] = is_array( $item ) ? (string) ( $item['name'] ?? $item['slug'] ?? '' ) : (string) $item;
			}
		} else {
			$names = preg_split( '/\s*[,|]\s*/', (string) $value );
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $names ), 'strlen' ) ) );
	}

	/**
	 * Site-time date as ISO 8601 with the site offset.
	 *
	 * @param mixed $value Cell.
	 * @return string
	 */
	private function date( $value ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $value ) ) {
			return $value;
		}
		try {
			return ( new \DateTimeImmutable( $value, wp_timezone() ) )->format( 'c' );
		} catch ( \Exception $e ) {
			return $value;
		}
	}

	/**
	 * Front matter as YAML.
	 *
	 * @param array $front Keys and values.
	 * @return string
	 */
	private function yaml( array $front ) {
		$out = '';
		foreach ( $front as $key => $value ) {
			$key = preg_match( '/^[A-Za-z_][A-Za-z0-9_-]*$/', (string) $key ) ? (string) $key : $this->quote( (string) $key );
			if ( is_bool( $value ) ) {
				$out .= $key . ': ' . ( $value ? 'true' : 'false' ) . "\n";
			} elseif ( is_array( $value ) ) {
				if ( $value ) {
					$out .= $key . ': [' . implode( ', ', array_map( [ $this, 'quote' ], $value ) ) . "]\n";
				}
			} elseif ( '' === $value ) {
				continue;
			} elseif ( preg_match( '/^(0|[1-9]\d{0,15})$/', (string) $value ) ) {
				$out .= $key . ': ' . $value . "\n";
			} else {
				$out .= $key . ': ' . $this->quote( (string) $value ) . "\n";
			}
		}
		return $out;
	}

	/**
	 * Double-quoted YAML string.
	 *
	 * @param string $value Text.
	 * @return string
	 */
	private function quote( $value ) {
		return '"' . str_replace( [ '\\', '"', "\r", "\n", "\t" ], [ '\\\\', '\\"', '', '\n', '\t' ], (string) $value ) . '"';
	}

	/**
	 * Markdown files are not imported.
	 *
	 * @param string $file_path File.
	 * @param array  $options Options.
	 * @return \WP_Error
	 */
	public function parse( $file_path, $options = [] ) {
		return $this->import_error();
	}

	/**
	 * Markdown files are not imported.
	 *
	 * @param string $file_path File.
	 * @param int    $offset Offset.
	 * @param int    $limit Limit.
	 * @param array  $options Options.
	 * @return \WP_Error
	 */
	public function parse_chunk( $file_path, $offset, $limit, $options = [] ) {
		return $this->import_error();
	}

	/**
	 * Markdown files are not imported.
	 *
	 * @param string $file_path File.
	 * @return \WP_Error
	 */
	public function validate( $file_path ) {
		return $this->import_error();
	}

	/**
	 * Markdown files are not imported.
	 *
	 * @param string $file_path File.
	 * @param array  $options Options.
	 * @return \WP_Error
	 */
	public function get_headers( $file_path, $options = [] ) {
		return $this->import_error();
	}

	/**
	 * Markdown files are not imported.
	 *
	 * @param string $file_path File.
	 * @return \WP_Error
	 */
	public function count_rows( $file_path ) {
		return $this->import_error();
	}

	/**
	 * No import extensions.
	 *
	 * @return string[]
	 */
	public function get_extensions() {
		return [];
	}

	/**
	 * MIME type of the export.
	 *
	 * @return string[]
	 */
	public function get_mime_types() {
		return [];
	}

	/**
	 * Error for an import attempt.
	 *
	 * @return \WP_Error
	 */
	private function import_error() {
		return new \WP_Error( 'unsupported_format', __( 'Markdown is an export format; it cannot be imported.', 'import-export-by-rockstarlab' ) );
	}
}
