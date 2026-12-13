<?php
/**
 * Field plugins (Meta Box and others) in the import and export wizards.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Content_Sync_Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registry of Field_Provider instances, the glue to the importers and exporters,
 * and helpers providers share (media by URL, posts by slug, terms, users).
 *
 * Columns of a provider start with its prefix ("metabox_venue"). On import they are taken
 * out of the row before the post is saved and written after it, so the field plugin
 * gets the final object ID (and a new post in "create" mode).
 */
class Field_Providers {

	/**
	 * Row key that holds the provider cells of an import row.
	 */
	const ITEM_KEY = '_rsl_ie_field_values';

	/**
	 * Meta key of cells waiting for a related object of a later row.
	 */
	const PENDING_META_KEY = '_rsl_ie_field_values_pending';

	/**
	 * Hook the import.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'rsl_ie_import_item_saved', [ __CLASS__, 'import_item_saved' ], 20, 3 );
		add_filter( 'rsl_ie_dry_run_fields', [ __CLASS__, 'dry_run_fields' ], 10, 4 );
		add_action( 'rsl_ie_import_rows_done', [ __CLASS__, 'resolve_pending' ], 10, 2 );
	}

	/**
	 * Every registered provider whose field plugin is active, by ID.
	 *
	 * @return Field_Provider[]
	 */
	public static function active() {
		global $wp_filter;
		static $cache = null;
		static $key   = null;
		// Exports ask once per cell: keep the list until a callback of the filter is added or removed.
		$hook = $wp_filter['rsl_ie_field_providers'] ?? null;
		$sig  = $hook instanceof \WP_Hook ? md5( (string) wp_json_encode( array_map( 'array_keys', $hook->callbacks ) ) ) : '';
		if ( null !== $cache && $key === $sig ) {
			return $cache;
		}
		$out = [];
		/**
		 * Field plugins of the import and export wizards.
		 *
		 * @param Field_Provider[] $providers Providers.
		 */
		foreach ( (array) apply_filters( 'rsl_ie_field_providers', [] ) as $provider ) {
			if ( $provider instanceof Field_Provider && '' !== sanitize_key( $provider->id() ) && $provider->is_active() ) {
				$out[ sanitize_key( $provider->id() ) ] = $provider;
			}
		}
		$cache = $out;
		$key   = $sig;
		return $out;
	}

	/**
	 * Active providers the site may use for an object type.
	 *
	 * @param string $object_type post, term or user.
	 * @return Field_Provider[]
	 */
	public static function usable( $object_type = 'post' ) {
		return array_filter(
			self::active(),
			static function ( Field_Provider $provider ) use ( $object_type ) {
				return $provider->is_allowed() && in_array( $object_type, (array) $provider->object_types(), true );
			}
		);
	}

	/**
	 * Field groups for the wizards.
	 *
	 * @param array $target Target (object_type, subtype).
	 * @return array|\WP_Error List of [ provider, provider_label, id, title, fields ]; an error when
	 *                         a field plugin is active but the site may not use it.
	 */
	public static function field_groups( array $target ) {
		$target = self::target( $target );
		$out    = [];
		$denied = false;
		foreach ( self::active() as $id => $provider ) {
			if ( ! in_array( $target['object_type'], (array) $provider->object_types(), true ) ) {
				continue;
			}
			if ( ! $provider->is_allowed() ) {
				$denied = true;
				continue;
			}
			foreach ( (array) $provider->groups( $target ) as $group ) {
				$fields = [];
				foreach ( (array) ( $group['fields'] ?? [] ) as $field ) {
					if ( empty( $field['name'] ) ) {
						continue;
					}
					$fields[] = [
						'name'     => $provider->column_prefix() . $field['name'],
						'label'    => (string) ( $field['label'] ?? $field['name'] ),
						'type'     => (string) ( $field['type'] ?? 'text' ),
						'kind'     => (string) ( $field['kind'] ?? Field_Provider::KIND_TEXT ),
						'clone'    => ! empty( $field['clone'] ),
						'multiple' => ! empty( $field['multiple'] ),
					];
				}
				if ( $fields ) {
					$out[] = [
						'provider'       => $id,
						'provider_label' => $provider->label(),
						'id'             => (string) ( $group['id'] ?? '' ),
						'title'          => (string) ( $group['title'] ?? '' ),
						'fields'         => $fields,
					];
				}
			}
		}
		if ( ! $out && $denied ) {
			return new \WP_Error( 'rsl_ie_field_provider_denied', __( 'These fields are not available on this site.', 'import-export-by-rockstarlab' ), [ 'status' => 403 ] );
		}
		return $out;
	}

	/**
	 * Columns of field plugins for a post type, for get-content-schema and import-prepare
	 * (WP-CLI, AI agents): [ name, label, type, kind, group ].
	 *
	 * @param string $post_type Post type.
	 * @return array
	 */
	public static function schema_fields( $post_type ) {
		$groups = '' === (string) $post_type ? [] : self::field_groups(
			[
				'object_type' => 'post',
				'subtype'     => (string) $post_type,
			]
		);
		$out    = [];
		foreach ( is_wp_error( $groups ) ? [] : $groups as $group ) {
			foreach ( $group['fields'] as $field ) {
				$out[] = [
					'name'  => $field['name'],
					'label' => $field['label'],
					'type'  => $field['type'],
					'kind'  => $field['kind'],
					'group' => $group['provider_label'] . ( '' !== $group['title'] ? ': ' . $group['title'] : '' ),
				];
			}
		}
		return $out;
	}

	/**
	 * Provider and field name of a column, when a usable provider owns the column.
	 *
	 * @param string $column      Column (target field) name.
	 * @param string $object_type Object type.
	 * @return array|null [ Field_Provider, field name ].
	 */
	public static function resolve_column( $column, $object_type = 'post' ) {
		if ( ! is_string( $column ) || '' === $column ) {
			return null;
		}
		foreach ( self::active() as $provider ) {
			$prefix = $provider->column_prefix();
			if ( strlen( $column ) > strlen( $prefix ) && 0 === strpos( $column, $prefix ) ) {
				if ( ! $provider->is_allowed() || ! in_array( $object_type, (array) $provider->object_types(), true ) ) {
					return null;
				}
				return [ $provider, substr( $column, strlen( $prefix ) ) ];
			}
		}
		return null;
	}

	/**
	 * Move the provider cells of an import row under ITEM_KEY. Empty cells are dropped:
	 * an empty cell keeps the stored value, as for ACF columns.
	 *
	 * @param array  $item        Import row.
	 * @param string $object_type Object type.
	 * @return array
	 */
	public static function split_item( array $item, $object_type = 'post' ) {
		if ( ! self::active() ) {
			return $item;
		}
		foreach ( array_keys( $item ) as $key ) {
			if ( ! is_string( $key ) || null === self::resolve_column( $key, $object_type ) ) {
				continue;
			}
			$value = $item[ $key ];
			unset( $item[ $key ] );
			if ( is_array( $value ) ) {
				$value = (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
			if ( null === $value || '' === trim( (string) $value ) ) {
				continue;
			}
			$item[ self::ITEM_KEY ][ $key ] = (string) $value;
		}
		return $item;
	}

	/**
	 * After a row is saved: write its provider cells, and log each problem with the row number.
	 *
	 * @param int   $id       Saved object ID.
	 * @param array $item     Import row.
	 * @param mixed $importer Importer.
	 * @return void
	 */
	public static function import_item_saved( $id, $item, $importer = null ) {
		if ( empty( $item[ self::ITEM_KEY ] ) || ! is_array( $item[ self::ITEM_KEY ] ) || ! is_object( $importer ) || ! method_exists( $importer, 'field_provider_target' ) ) {
			return;
		}
		$target = self::target( (array) $importer->field_provider_target( (int) $id ) );
		if ( $target['id'] < 1 ) {
			return;
		}
		$row     = method_exists( $importer, 'get_current_row' ) ? (int) $importer->get_current_row() : 0;
		$job_id  = method_exists( $importer, 'get_job_id' ) ? (int) $importer->get_job_id() : 0;
		$pending = self::write_cells( $target, (array) $item[ self::ITEM_KEY ], $job_id, $row, $job_id > 0 );
		if ( $pending ) {
			// A related post may be a row further down the file: try again when the job's rows are done.
			update_metadata(
				$target['object_type'],
				$target['id'],
				self::PENDING_META_KEY,
				wp_slash(
					[
						'job'   => $job_id,
						'row'   => $row,
						'cells' => $pending,
					]
				)
			);
		}
	}

	/**
	 * Write provider cells of one object.
	 *
	 * @param array $target    Target.
	 * @param array $cells     Column => cell.
	 * @param int   $job_id    Job (for the log).
	 * @param int   $row       Row number (for the log).
	 * @param bool  $can_defer Keep cells with a missing related object for later instead of warning.
	 * @return array Cells kept for later.
	 */
	private static function write_cells( array $target, array $cells, $job_id, $row, $can_defer ) {
		$later = [];
		foreach ( $cells as $column => $cell ) {
			$resolved = self::resolve_column( (string) $column, $target['object_type'] );
			if ( ! $resolved ) {
				continue;
			}
			list( $provider, $name ) = $resolved;
			$prepared = $provider->prepare_value( $target, $name, (string) $cell, false );
			if ( is_wp_error( $prepared ) ) {
				self::warn( $job_id, $row, $provider, $name, $prepared->get_error_message() );
				continue;
			}
			if ( $can_defer && ! empty( $prepared['retry'] ) ) {
				$later[ $column ] = (string) $cell;
			} else {
				foreach ( (array) ( $prepared['warnings'] ?? [] ) as $warning ) {
					self::warn( $job_id, $row, $provider, $name, (string) $warning );
				}
			}
			if ( ! empty( $prepared['skip'] ) ) {
				continue;
			}
			$saved = $provider->save_value( $target, $name, $prepared['value'] ?? null );
			if ( is_wp_error( $saved ) ) {
				self::warn( $job_id, $row, $provider, $name, $saved->get_error_message() );
			}
		}
		return $later;
	}

	/**
	 * When the rows of an import job are done: write the cells that named a related object
	 * not imported yet, and log what is still missing.
	 *
	 * @param int   $job_id   Job.
	 * @param mixed $importer Importer.
	 * @return void
	 */
	public static function resolve_pending( $job_id, $importer = null ) {
		global $wpdb;
		if ( ! is_object( $importer ) || ! method_exists( $importer, 'field_provider_target' ) ) {
			return;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::PENDING_META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Small marker set written by this class.
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$pending = get_post_meta( $id, self::PENDING_META_KEY, true );
			if ( ! is_array( $pending ) || (int) ( $pending['job'] ?? 0 ) !== (int) $job_id ) {
				continue;
			}
			delete_post_meta( $id, self::PENDING_META_KEY );
			if ( get_post( $id ) ) {
				self::write_cells( self::target( (array) $importer->field_provider_target( $id ) ), (array) ( $pending['cells'] ?? [] ), (int) $job_id, (int) ( $pending['row'] ?? 0 ), false );
			}
		}
	}

	/**
	 * Dry run: "current → new" of each provider cell of the row. Nothing is written or downloaded.
	 *
	 * @param array         $fields   Fields of the dry run table.
	 * @param array         $item     Import row.
	 * @param \WP_Post|null $before   Existing post, null when the row creates one.
	 * @param mixed         $importer Importer.
	 * @return array
	 */
	public static function dry_run_fields( $fields, $item, $before = null, $importer = null ) {
		if ( empty( $item[ self::ITEM_KEY ] ) || ! is_array( $item[ self::ITEM_KEY ] ) || ! is_object( $importer ) || ! method_exists( $importer, 'field_provider_target' ) ) {
			return $fields;
		}
		$target = self::target( (array) $importer->field_provider_target( $before ? (int) $before->ID : 0 ) );
		$labels = [];
		foreach ( $item[ self::ITEM_KEY ] as $column => $cell ) {
			$resolved = self::resolve_column( (string) $column, $target['object_type'] );
			if ( ! $resolved ) {
				continue;
			}
			list( $provider, $name ) = $resolved;
			$prepared = $provider->prepare_value( $target, $name, (string) $cell, true );
			$old      = $target['id'] > 0 ? (string) $provider->dry_run_old( $target, $name ) : null;
			$skipped = is_wp_error( $prepared ) || ! empty( $prepared['skip'] );
			$plain   = $skipped ? (string) $old : (string) ( $prepared['display'] ?? $cell );
			$new     = $plain;
			if ( is_wp_error( $prepared ) ) {
				/* translators: %s: reason. */
				$new = sprintf( __( 'not changed: %s', 'import-export-by-rockstarlab' ), $prepared->get_error_message() );
			} elseif ( ! empty( $prepared['warnings'] ) ) {
				$new .= ' (' . implode( '; ', array_map( 'strval', (array) $prepared['warnings'] ) ) . ')';
			}
			if ( ! isset( $labels[ $provider->id() ] ) ) {
				$labels[ $provider->id() ] = [];
				foreach ( (array) $provider->groups( $target ) as $group ) {
					foreach ( (array) ( $group['fields'] ?? [] ) as $field ) {
						$labels[ $provider->id() ][ (string) ( $field['name'] ?? '' ) ] = (string) ( $field['label'] ?? '' );
					}
				}
			}
			$label    = (string) ( $labels[ $provider->id() ][ $name ] ?? '' );
			$fields[] = [
				'field'   => $provider->label() . ': ' . ( '' !== $label ? $label : $name ),
				'old'     => null === $old ? null : \RockStarLab\ImportExport\Model\Import\Abstract_Importer::dry_run_text( $old ),
				'new'     => (string) \RockStarLab\ImportExport\Model\Import\Abstract_Importer::dry_run_text( $new ),
				'changed' => ! $skipped && ( null === $old || $old !== $plain ),
			];
		}
		return $fields;
	}

	/**
	 * Export cell of a provider column, or null when no usable provider owns the column.
	 *
	 * @param array  $target Target (object_type, subtype, id).
	 * @param string $column Column name.
	 * @return string|null
	 */
	public static function export_cell( array $target, $column ) {
		$target   = self::target( $target );
		$resolved = self::resolve_column( (string) $column, $target['object_type'] );
		if ( ! $resolved ) {
			return null;
		}
		list( $provider, $name ) = $resolved;
		$value                   = $provider->export_value( $target, $name );
		return null === $value ? '' : (string) $value;
	}

	/**
	 * Target with all keys.
	 *
	 * @param array $target Target.
	 * @return array
	 */
	public static function target( array $target ) {
		return [
			'object_type' => sanitize_key( (string) ( $target['object_type'] ?? 'post' ) ),
			'subtype'     => sanitize_key( (string) ( $target['subtype'] ?? '' ) ),
			'id'          => absint( $target['id'] ?? 0 ),
		];
	}

	/**
	 * Log one problem of a provider cell.
	 *
	 * @param int            $job_id   Job.
	 * @param int            $row      Row number.
	 * @param Field_Provider $provider Provider.
	 * @param string         $name     Field name.
	 * @param string         $message  Problem.
	 * @return void
	 */
	private static function warn( $job_id, $row, Field_Provider $provider, $name, $message ) {
		Job_Log::write(
			$job_id,
			'warning',
			sprintf(
				/* translators: 1: row number, 2: plugin name such as Meta Box, 3: field name, 4: problem. */
				__( 'Row %1$d: %2$s field "%3$s": %4$s', 'import-export-by-rockstarlab' ),
				$row,
				$provider->label(),
				$name,
				$message
			)
		);
	}

	// ── Helpers for providers ────────────────────────────────────────────────

	/**
	 * Values of a cell with several values: a JSON list, or values separated by "|".
	 *
	 * @param string $cell Cell.
	 * @return string[]
	 */
	public static function split_list( $cell ) {
		$cell = trim( (string) $cell );
		if ( '' === $cell ) {
			return [];
		}
		if ( '[' === $cell[0] ) {
			$decoded = json_decode( $cell, true );
			if ( is_array( $decoded ) ) {
				return array_values( array_filter( array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, $decoded ), 'strlen' ) );
			}
		}
		return array_values( array_filter( array_map( 'trim', explode( '|', $cell ) ), 'strlen' ) );
	}

	/**
	 * Attachment ID for a media URL: a file this site already has (same URL, an earlier import
	 * of the same source URL, same file contents), else the file downloaded into the media library.
	 *
	 * @param string $url       URL (or attachment ID of this site).
	 * @param int    $parent_id Post the new attachment belongs to.
	 * @return int|\WP_Error
	 */
	public static function media_id( $url, $parent_id = 0 ) {
		$url = trim( (string) $url );
		if ( ctype_digit( $url ) ) {
			return 'attachment' === get_post_type( (int) $url ) ? (int) $url : new \WP_Error( 'rsl_ie_media_missing', sprintf( /* translators: %s: attachment ID. */ __( 'there is no media file with ID %s', 'import-export-by-rockstarlab' ), $url ) );
		}
		if ( ! Content_Sync_Media::is_valid_url( $url ) ) {
			/* translators: %s: value from the file. */
			return new \WP_Error( 'rsl_ie_media_bad_url', sprintf( __( '"%s" is not a file URL', 'import-export-by-rockstarlab' ), $url ) );
		}
		$id = \RockStarLab\ImportExport\Helper\ACF_Fields::media_id_from_url( $url, (int) $parent_id );
		if ( $id > 0 ) {
			return $id;
		}
		if ( ! Content_Sync_Media::is_wordpress_uploads_url( $url ) ) {
			$id = self::sideload( $url, (int) $parent_id );
			if ( ! is_wp_error( $id ) ) {
				return $id;
			}
		}
		/* translators: %s: URL. */
		return new \WP_Error( 'rsl_ie_media_failed', sprintf( __( 'could not load the file %s', 'import-export-by-rockstarlab' ), $url ) );
	}

	/**
	 * Download a file that is not in a WordPress uploads folder.
	 *
	 * @param string $url       URL.
	 * @param int    $parent_id Parent post.
	 * @return int|\WP_Error
	 */
	private static function sideload( $url, $parent_id ) {
		$existing = Content_Sync_Media::attachment_by_source_url_hash( $url );
		if ( $existing > 0 ) {
			return (int) $existing;
		}
		\RockStarLab\ImportExport\Helper\Fs::load_media_core();
		$tmp = \RockStarLab\ImportExport\Helper\Media_Download::fetch( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		$name = rawurldecode( wp_basename( (string) Content_Sync_Media::url_path( $url ) ) );
		$id   = media_handle_sideload(
			[
				'name'     => '' !== $name ? $name : 'file',
				'tmp_name' => $tmp,
			],
			$parent_id
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		$source = Content_Sync_Media::canonicalize_import_media_url( $url );
		if ( '' !== $source ) {
			update_post_meta( (int) $id, 'rsl_ie_source_url', $source );
			update_post_meta( (int) $id, 'rsl_ie_source_url_hash', md5( $source ) );
		}
		return (int) $id;
	}

	/**
	 * Post ID for a slug, a title or an ID of this site.
	 *
	 * @param string   $ref        Slug, title or ID.
	 * @param string[] $post_types Allowed post types.
	 * @return int 0 when there is no such post.
	 */
	public static function post_id( $ref, array $post_types = [] ) {
		$ref        = trim( (string) $ref );
		$post_types = $post_types ? array_values( array_filter( array_map( 'sanitize_key', $post_types ) ) ) : [ 'any' ];
		if ( '' === $ref ) {
			return 0;
		}
		$query = static function ( $args ) use ( $post_types ) {
			$ids = get_posts(
				array_merge(
					[
						'post_type'        => $post_types,
						'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'future' ],
						'numberposts'      => 1,
						'fields'           => 'ids',
						'suppress_filters' => true,
						'orderby'          => 'ID',
						'order'            => 'ASC',
					],
					$args
				)
			);
			return $ids ? (int) $ids[0] : 0;
		};
		$id = $query( [ 'name' => sanitize_title( $ref ) ] );
		if ( ! $id ) {
			$id = $query( [ 'title' => $ref ] );
		}
		if ( ! $id && ctype_digit( $ref ) ) {
			$post = get_post( (int) $ref );
			$id   = $post && ( [ 'any' ] === $post_types || in_array( $post->post_type, $post_types, true ) ) ? (int) $post->ID : 0;
		}
		return $id;
	}

	/**
	 * Term ID for a slug, a name or an ID in the given taxonomies.
	 *
	 * @param string   $ref        Slug, name or ID.
	 * @param string[] $taxonomies Taxonomies.
	 * @return int
	 */
	public static function term_id( $ref, array $taxonomies ) {
		$ref = trim( (string) $ref );
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) || '' === $ref ) {
				continue;
			}
			foreach ( [ 'slug', 'name' ] as $by ) {
				$term = get_term_by( $by, 'slug' === $by ? sanitize_title( $ref ) : $ref, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					return (int) $term->term_id;
				}
			}
			if ( ctype_digit( $ref ) ) {
				$term = get_term( (int) $ref, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					return (int) $term->term_id;
				}
			}
		}
		return 0;
	}

	/**
	 * User ID for a login, an email or an ID.
	 *
	 * @param string $ref Login, email or ID.
	 * @return int
	 */
	public static function user_id( $ref ) {
		$ref = trim( (string) $ref );
		if ( '' === $ref ) {
			return 0;
		}
		$user = get_user_by( 'login', $ref );
		if ( ! $user && is_email( $ref ) ) {
			$user = get_user_by( 'email', $ref );
		}
		if ( ! $user && ctype_digit( $ref ) ) {
			$user = get_user_by( 'id', (int) $ref );
		}
		return $user ? (int) $user->ID : 0;
	}
}
