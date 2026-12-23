<?php
/** Carry posts that a page shows by ID (Contact Form 7, Mailchimp for WP and HappyForms forms, Visualizer charts, WP Table Builder tables, HurryTimer countdowns) with the page (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * Some plugins keep a form, chart, table or timer as its own post and show it by post ID: Mailchimp
 * for WP ([mc4wp_form id="N"], block mailchimp-for-wp/form), HappyForms ([happyforms id="N"],
 * [form id="N"], block thethemefoundry/happyforms), Visualizer ([visualizer id="N"], block
 * visualizer/chart), WP Table Builder ([wptb id="N"], block wptb/table-block) and HurryTimer
 * ([hurrytimer id="N"]). Images of the source site inside their HTML are copied as media. Copying the page alone leaves the other site
 * pointing at a post that is missing there or is something else. The sender adds each form post
 * (title, status, content, its own meta); the receiver finds the copy made by an earlier sync or
 * creates it, replaces its meta and re-points the shortcodes and blocks. Submissions and plugin
 * settings (API keys) are not sent.
 */
class Sync_Shortcode_Posts {
	const PAYLOAD_KEY = 'rsl_ie_shortcode_posts';
	const MAX_POSTS   = 20;

	/** Post type => shortcodes (tag => ID attribute) and blocks (name => ID attribute). */
	const TYPES = array(
		'mc4wp-form' => array(
			'shortcodes' => array( 'mc4wp_form' => 'id' ),
			'blocks'     => array( 'mailchimp-for-wp/form' => 'id' ),
		),
		'happyform'  => array(
			'shortcodes' => array(
				'happyforms' => 'id',
				'form'       => 'id',
			),
			'blocks'     => array( 'thethemefoundry/happyforms' => 'id' ),
		),
		'visualizer'           => array(
			'shortcodes' => array( 'visualizer' => 'id' ),
			'blocks'     => array( 'visualizer/chart' => 'id' ),
			// The rendered chart is cached per chart: drop it so the page shows the new data.
			'transients' => array( 'visualizer-chart-cache_%d' ),
		),
		'wptb-tables'          => array(
			'shortcodes' => array( 'wptb' => 'id' ),
			'blocks'     => array( 'wptb/table-block' => 'id' ),
			// The saved table HTML names its own table ID in a class that the front end styles by.
			'own_id'     => array( 'wptb-element-main-table_setting-%d', 'data-table-id="%d"' ),
		),
		'hurrytimer_countdown' => array(
			'shortcodes' => array( 'hurrytimer' => 'id' ),
			'blocks'     => array(),
			// Timer colours and sizes live in one CSS file that HurryTimer rebuilds on save in wp-admin only.
			'after'      => array( 'Hurrytimer\\CSS_Builder', 'generate_css' ),
		),
		'advanced_ads'         => array(
			'shortcodes' => array( 'the_ad' => 'id' ),
			// The block names its ad as "ad_<id>" (groups and placements are not posts).
			'blocks'     => array( 'advads/gblock' => 'itemID:ad_' ),
		),
		'wpcf7_contact_form'   => array(
			// Since Contact Form 7 5.8 the shortcode names the form by the start of its _hash meta,
			// which is sent with the form, so a hash keeps working; numeric IDs are re-pointed.
			'shortcodes' => array( 'contact-form-7' => 'id' ),
			'blocks'     => array( 'contact-form-7/contact-form-selector' => 'id' ),
			'hash'       => '_hash',
		),
		'ninja-table'          => array(
			'shortcodes' => array( 'ninja_tables' => 'id' ),
			'blocks'     => array( 'ninja-tables/guten-block' => 'tableId' ),
			// Caches and the "logged in only" marker belong to the table on its own site.
			'skip_meta'  => '/^(?:_ninja_table_cache_|_external_cached_data$|_last_external_cached_time$|__ninja_cached_table_html|__last_ninja_table_last_cached_time$|_nt_dt_fopts_version$|_last_edited_|_ninja_table_logged_in_only$)/',
			// Rows are not post meta: they live in the plugin's own database tables.
			'rows'       => true,
		),
	);

	/** Form hashes received in this request (Contact Form 7): shortcode IDs that start one of them are left as they are. */
	private static $hashes = array();

	/** Form hashes that another local form already uses: full hash => local copy ID, so shortcodes name the copy by its ID. */
	private static $rehash = array();

	/** Most rows of one Ninja Tables table sent with a page. */
	const MAX_ROWS = 5000;

	/** Meta that belongs to the copy itself, never sent or overwritten. */
	const SKIP_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_rsl_ie_source_id', '_rsl_ie_original_post_id', '_rsl_ie_origin_site', '_rsl_ie_source_site' );

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	/** Post types of this list registered on this site. */
	private static function active_types() {
		return array_values( array_filter( array_keys( self::TYPES ), 'post_type_exists' ) );
	}

	private static function skip_meta( $key, $type = '' ) {
		$key = (string) $key;
		if ( '' !== $type && ! empty( self::TYPES[ $type ]['skip_meta'] ) && 1 === preg_match( self::TYPES[ $type ]['skip_meta'], $key ) ) {
			return true;
		}
		// Credentials a plugin saved for a remote data source stay on the site that holds them.
		return in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_rsl_ie_' ) || Sync_Origin::SITE_META === $key || 0 === strpos( $key, '__transient' ) || 1 === preg_match( '/auth|passw|secret|token|api_?key/i', $key );
	}

	/**
	 * Form post IDs shown by post content, with the post type each shortcode or block expects.
	 *
	 * @param string $content Post content.
	 * @param array  $types   Post types to look for (default: all known).
	 * @return array List of [id, type].
	 */
	public static function refs( $content, array $types = array() ) {
		$out = array();
		if ( ! is_string( $content ) || '' === $content ) {
			return $out;
		}
		foreach ( self::TYPES as $type => $how ) {
			if ( $types && ! in_array( $type, $types, true ) ) {
				continue;
			}
			foreach ( $how['shortcodes'] as $tag => $attr ) {
				if ( false === strpos( $content, '[' . $tag ) ) {
					continue;
				}
				if ( ! empty( $how['hash'] ) ) {
					preg_match_all( '/\[' . preg_quote( $tag, '/' ) . '\s[^\]]*\b' . preg_quote( $attr, '/' ) . '\s*=\s*["\']?([0-9a-zA-Z]+)/', $content, $m );
					foreach ( $m[1] as $token ) {
						$id = self::hash_to_id( $token, $type );
						if ( $id ) {
							$out[ $type . ':' . $id ] = array( $id, $type );
						}
					}
					continue;
				}
				preg_match_all( '/\[' . preg_quote( $tag, '/' ) . '\s[^\]]*\b' . preg_quote( $attr, '/' ) . '\s*=\s*["\']?(\d+)/', $content, $m );
				foreach ( $m[1] as $id ) {
					$out[ $type . ':' . (int) $id ] = array( (int) $id, $type );
				}
			}
			foreach ( $how['blocks'] as $block => $attr ) {
				if ( false === strpos( $content, 'wp:' . $block ) ) {
					continue;
				}
				list( $attr, $prefix ) = array_pad( explode( ':', $attr, 2 ), 2, '' );
				preg_match_all( '/<!--\s+wp:' . preg_quote( $block, '/' ) . '\s+\{[^}]*"' . preg_quote( $attr, '/' ) . '"\s*:\s*"?' . preg_quote( $prefix, '/' ) . '(\d+)/', $content, $m );
				foreach ( $m[1] as $id ) {
					$out[ $type . ':' . (int) $id ] = array( (int) $id, $type );
				}
			}
		}
		return array_values( array_filter( $out, static function ( $r ) { return $r[0] > 0; } ) );
	}

	/**
	 * Post ID a shortcode token names: a form hash prefix (as Contact Form 7 looks it up first), else a numeric ID.
	 *
	 * @param string $token Shortcode ID value.
	 * @param string $type  Post type.
	 * @return int
	 */
	private static function hash_to_id( $token, $type ) {
		$key = (string) ( self::TYPES[ $type ]['hash'] ?? '' );
		if ( '' !== $key && 1 === preg_match( '/^[0-9a-f]{7,}$/', $token ) ) {
			$found = get_posts(
				array(
					'post_type'        => $type,
					'post_status'      => 'any',
					'posts_per_page'   => 1,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'meta_query'       => array( array( 'key' => $key, 'compare' => 'REGEXP', 'value' => '^' . $token ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
			if ( $found ) {
				return (int) $found[0];
			}
		}
		return ctype_digit( $token ) ? (int) $token : 0;
	}

	/**
	 * Sender: add the form posts a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		$types = self::active_types();
		if ( ! $types || ! $post instanceof \WP_Post || in_array( $post->post_type, $types, true ) || ! current_user_can( 'manage_options' ) ) {
			return $post_data;
		}
		$items = array();
		foreach ( array_slice( self::refs( $post->post_content, $types ), 0, self::MAX_POSTS ) as $ref ) {
			list( $id, $type ) = $ref;
			$form = get_post( $id );
			// The shortcode [form id] is generic: only a post of the expected type counts.
			if ( ! $form || $type !== $form->post_type ) {
				continue;
			}
			$meta = array();
			foreach ( get_post_meta( $id ) as $key => $values ) {
				if ( ! self::skip_meta( $key, $type ) && isset( $values[0] ) ) {
					$meta[ $key ] = maybe_unserialize( $values[0] );
				}
			}
			$rows = empty( self::TYPES[ $type ]['rows'] ) ? null : self::ninja_rows_export( $id );
			$items[ $type . ':' . $id ] = array_merge(
				array(
					'id'      => $id,
					'type'    => $type,
					'site'    => untrailingslashit( home_url() ),
					'title'   => $form->post_title,
					'status'  => $form->post_status,
					'content' => $form->post_content,
					'meta'    => $meta,
				),
				null === $rows ? array() : array( 'rows' => $rows ),
				Sync_Origin::payload( $id )
			);
		}
		if ( $items ) {
			$post_data[ self::PAYLOAD_KEY ] = $items;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the form posts of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$items = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $items ) || ! $items || ! self::active_types() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$map = self::import( $items );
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
	 * Create or update form posts from received data.
	 *
	 * @param array $items Entries of [id, type, site, title, status, content, meta, rsl_ie_origin].
	 * @return array Post type => [source ID => local ID].
	 */
	public static function import( array $items ) {
		$map = array();
		foreach ( array_slice( $items, 0, self::MAX_POSTS, true ) as $item ) {
			$source_id = is_array( $item ) ? absint( $item['id'] ?? 0 ) : 0;
			$type      = is_array( $item ) ? (string) ( $item['type'] ?? '' ) : '';
			if ( ! $source_id || ! isset( self::TYPES[ $type ] ) || ! post_type_exists( $type ) ) {
				continue;
			}
			$site   = untrailingslashit( esc_url_raw( (string) ( $item['site'] ?? '' ) ) );
			$local  = self::find( $source_id, $site, $item, $type );
			$status = in_array( (string) ( $item['status'] ?? '' ), array( 'publish', 'draft', 'private', 'pending' ), true ) ? (string) $item['status'] : 'publish';
			$fields = array(
				'post_title'   => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
				'post_status'  => $status,
				'post_content' => self::clean_text( (string) ( $item['content'] ?? '' ) ),
			);
			if ( $local ) {
				wp_update_post( wp_slash( array( 'ID' => $local ) + $fields ) );
			} else {
				$local = wp_insert_post( wp_slash( array( 'post_type' => $type ) + $fields ), true );
				if ( is_wp_error( $local ) || ! $local ) {
					continue;
				}
				$local = (int) $local;
				update_post_meta( $local, '_rsl_ie_source_id', $source_id );
				update_post_meta( $local, '_rsl_ie_original_post_id', $source_id );
				Sync_Origin::remember( $local, $site );
			}
			$meta = is_array( $item['meta'] ?? null ) ? $item['meta'] : array();
			$hash = (string) ( self::TYPES[ $type ]['hash'] ?? '' );
			if ( '' !== $hash ) {
				// A copy keeps the source hash only if no other form here uses it.
				$value = isset( $meta[ $hash ] ) && is_string( $meta[ $hash ] ) && 1 === preg_match( '/^[0-9a-f]{7,}$/', $meta[ $hash ] ) ? $meta[ $hash ] : '';
				$other = '' === $value ? 0 : self::hash_to_id( substr( $value, 0, 7 ), $type );
				if ( '' === $value || ( $other && $other !== $local ) ) {
					unset( $meta[ $hash ] );
					if ( '' !== $value ) {
						self::$rehash[ $value ] = $local;
					}
				} else {
					self::$hashes[] = $value;
				}
			}
			foreach ( array_keys( get_post_meta( $local ) ) as $key ) {
				if ( ! self::skip_meta( $key, $type ) && ! array_key_exists( $key, $meta ) && $key !== $hash ) {
					delete_post_meta( $local, $key );
				}
			}
			foreach ( $meta as $key => $value ) {
				$key = (string) $key;
				if ( '' === $key || self::skip_meta( $key, $type ) || sanitize_key( $key ) !== strtolower( $key ) ) {
					continue;
				}
				$value = is_array( $value ) ? self::clean( $value ) : ( is_scalar( $value ) ? self::clean_text( (string) $value ) : null );
				if ( null !== $value ) {
					update_post_meta( $local, $key, wp_slash( self::own_id( self::local_media( $value, $local ), $type, $source_id, $local ) ) );
				}
			}
			$content = (string) get_post_field( 'post_content', $local, 'raw' );
			$moved   = self::local_media( $content, $local );
			if ( $moved !== $content ) {
				wp_update_post( wp_slash( array( 'ID' => $local, 'post_content' => $moved ) ) );
			}
			if ( ! empty( self::TYPES[ $type ]['rows'] ) && isset( $item['rows'] ) && is_array( $item['rows'] ) ) {
				self::ninja_rows_import( $local, $item['rows'] );
			}
			foreach ( (array) ( self::TYPES[ $type ]['transients'] ?? array() ) as $transient ) {
				delete_transient( sprintf( $transient, $local ) );
			}
			clean_post_cache( $local );
			$map[ $type ][ $source_id ] = $local;
		}
		foreach ( array_keys( $map ) as $type ) {
			$after = self::TYPES[ $type ]['after'] ?? null;
			if ( $after && class_exists( $after[0] ) && method_exists( $after[0], 'get_instance' ) ) {
				$builder = call_user_func( array( $after[0], 'get_instance' ) );
				if ( is_object( $builder ) && method_exists( $builder, $after[1] ) ) {
					$builder->{$after[1]}();
				}
			}
		}
		return $map;
	}

	/**
	 * Rows of a Ninja Tables table: the classic engine keeps them in {prefix}ninja_table_items,
	 * the DataTables engine in a table of its own per table. Tables that read their rows from
	 * elsewhere (CSV or Google Sheets URL, a form, posts) have none to send.
	 *
	 * @param int $id Table post ID.
	 * @return array|null [engine, rows] or null.
	 */
	private static function ninja_rows_export( $id ) {
		global $wpdb;
		$provider = (string) get_post_meta( $id, '_ninja_tables_data_provider', true );
		if ( '' !== $provider && 'default' !== $provider ) {
			return null;
		}
		$dt_class = '\\NinjaTables\\App\\Modules\\DataTables\\Database\\DynamicTableManager';
		$engine   = '\\NinjaTables\\App\\Services\\Table\\Engine';
		if ( class_exists( $engine ) && class_exists( $dt_class ) && $engine::isDataTables( $id ) ) {
			$manager = new $dt_class( $id );
			if ( ! $manager->tableExists() ) {
				return array( 'engine' => 'datatables', 'rows' => array() );
			}
			$table = $manager->getTableName();
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY `__position`, `__id` LIMIT %d", self::MAX_ROWS ), ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $i => $row ) {
				unset( $rows[ $i ]['__id'], $rows[ $i ]['__created_at'], $rows[ $i ]['__updated_at'], $rows[ $i ]['__owner_id'] );
			}
			return array( 'engine' => 'datatables', 'rows' => (array) $rows );
		}
		$table = $wpdb->prefix . ( function_exists( 'ninja_tables_db_table_name' ) ? ninja_tables_db_table_name() : 'ninja_table_items' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT position, attribute, settings, value FROM `{$table}` WHERE table_id = %d ORDER BY position, id LIMIT %d", $id, self::MAX_ROWS ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array( 'engine' => 'footable', 'rows' => (array) $rows );
	}

	/**
	 * Replace the rows of the local Ninja Tables table with the received ones.
	 *
	 * @param int   $local Local table post ID.
	 * @param array $data  [engine, rows].
	 */
	private static function ninja_rows_import( $local, array $data ) {
		global $wpdb;
		$rows  = array_slice( array_values( array_filter( (array) ( $data['rows'] ?? array() ), 'is_array' ) ), 0, self::MAX_ROWS );
		$now   = current_time( 'mysql' );
		$clean = static function ( $value ) {
			if ( null === $value || ! is_scalar( $value ) ) {
				return null;
			}
			$decoded = json_decode( (string) $value, true );
			if ( is_array( $decoded ) ) {
				return wp_json_encode( self::clean( $decoded ) );
			}
			return self::clean_text( (string) $value );
		};
		$dt_class = '\\NinjaTables\\App\\Modules\\DataTables\\Database\\DynamicTableManager';
		if ( 'datatables' === ( $data['engine'] ?? '' ) ) {
			if ( ! class_exists( $dt_class ) ) {
				return;
			}
			$manager = new $dt_class( $local );
			$manager->syncColumns( (array) get_post_meta( $local, '_ninja_table_columns', true ) );
			if ( ! $manager->tableExists() ) {
				return;
			}
			$manager->truncateTable();
			$table   = $manager->getTableName();
			$columns = array_diff( (array) $manager->getExistingColumns(), array( '__id', '__created_at', '__updated_at', '__owner_id' ) );
			foreach ( $rows as $row ) {
				$insert = array( '__owner_id' => get_current_user_id() );
				foreach ( $row as $column => $value ) {
					if ( in_array( (string) $column, $columns, true ) ) {
						$insert[ (string) $column ] = '__position' === $column ? absint( $value ) : $clean( $value );
					}
				}
				$wpdb->insert( $table, $insert ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		} else {
			$table = $wpdb->prefix . ( function_exists( 'ninja_tables_db_table_name' ) ? ninja_tables_db_table_name() : 'ninja_table_items' );
			$wpdb->delete( $table, array( 'table_id' => (int) $local ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $rows as $row ) {
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array(
						'table_id'   => (int) $local,
						'position'   => isset( $row['position'] ) ? (int) $row['position'] : null,
						'owner_id'   => get_current_user_id(),
						'attribute'  => sanitize_text_field( (string) ( $row['attribute'] ?? 'value' ) ),
						'settings'   => $clean( $row['settings'] ?? null ),
						'value'      => $clean( $row['value'] ?? null ),
						'created_at' => $now,
						'updated_at' => $now,
					)
				);
			}
		}
		if ( class_exists( '\\NinjaTables\\App\\Support\\TableCache' ) ) {
			\NinjaTables\App\Support\TableCache::clearTableDataCache( (int) $local );
		}
	}

	/**
	 * Point the post's own source ID inside its saved HTML at the local copy.
	 *
	 * @param mixed  $value     Value.
	 * @param string $type      Post type.
	 * @param int    $source_id Source post ID.
	 * @param int    $local     Local post ID.
	 * @return mixed
	 */
	private static function own_id( $value, $type, $source_id, $local ) {
		$patterns = (array) ( self::TYPES[ $type ]['own_id'] ?? array() );
		if ( ! $patterns || $source_id === $local ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::own_id( $v, $type, $source_id, $local );
			}
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		foreach ( $patterns as $pattern ) {
			$from  = preg_quote( sprintf( $pattern, $source_id ), '/' );
			$value = (string) preg_replace( '/' . $from . '(?![0-9])/', sprintf( $pattern, $local ), $value );
		}
		return $value;
	}

	/**
	 * Images and file links of the source site in HTML (a table cell, form markup) are copied to this
	 * site's Media Library and pointed at the local files, as Content Sync does for post content.
	 *
	 * @param mixed $value   Value.
	 * @param int   $post_id Local post the files belong to.
	 * @return mixed
	 */
	private static function local_media( $value, $post_id ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::local_media( $v, $post_id );
			}
			return $value;
		}
		if ( ! is_string( $value ) || false === stripos( $value, '<img' ) || ! class_exists( '\RockStarLab\ImportExport\Helper\ACF_Fields' ) ) {
			return $value;
		}
		return \RockStarLab\ImportExport\Helper\ACF_Fields::replace_media_urls_in_html( $value, (int) $post_id );
	}

	/** Form markup: kses with form elements allowed for users who may post unfiltered HTML, plain post kses otherwise. */
	private static function clean_text( $value ) {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return $value;
		}
		return wp_kses_post( $value );
	}

	private static function clean( array $value ) {
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$value[ $k ] = self::clean( $v );
			} elseif ( is_string( $v ) ) {
				$value[ $k ] = self::clean_text( $v );
			} elseif ( ! is_scalar( $v ) && null !== $v ) {
				unset( $value[ $k ] );
			}
		}
		return $value;
	}

	/** Local copy of a source form post: synced earlier from that site, the post itself on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $item, $type ) {
		$origin = isset( $item['rsl_ie_origin'] ) && is_array( $item['rsl_ie_origin'] ) ? $item['rsl_ie_origin'] : array();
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
	 * Re-point form post IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Post type => [source ID => local ID].
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		foreach ( $map as $type => $ids ) {
			if ( ! isset( self::TYPES[ $type ] ) || ! is_array( $ids ) || ! $ids ) {
				continue;
			}
			$swap = static function ( $id ) use ( $ids ) { return isset( $ids[ (int) $id ] ) ? (string) $ids[ (int) $id ] : $id; };
			foreach ( self::TYPES[ $type ]['shortcodes'] as $tag => $attr ) {
				if ( ! empty( self::TYPES[ $type ]['hash'] ) ) {
					$hashes  = self::$hashes;
					$rehash  = self::$rehash;
					$content = preg_replace_callback(
						'/(\[' . preg_quote( $tag, '/' ) . '\s[^\]]*\b' . preg_quote( $attr, '/' ) . '\s*=\s*["\']?)([0-9a-zA-Z]+)/',
						static function ( $m ) use ( $swap, $hashes, $rehash ) {
							foreach ( $rehash as $hash => $local ) {
								if ( strlen( $m[2] ) >= 7 && 0 === strpos( (string) $hash, $m[2] ) ) {
									return $m[1] . $local;
								}
							}
							foreach ( $hashes as $hash ) {
								if ( strlen( $m[2] ) >= 7 && 0 === strpos( $hash, $m[2] ) ) {
									return $m[0];
								}
							}
							return ctype_digit( $m[2] ) ? $m[1] . $swap( $m[2] ) : $m[0];
						},
						$content
					);
					continue;
				}
				$content = preg_replace_callback( '/(\[' . preg_quote( $tag, '/' ) . '\s[^\]]*\b' . preg_quote( $attr, '/' ) . '\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
			}
			foreach ( self::TYPES[ $type ]['blocks'] as $block => $attr ) {
				list( $attr, $prefix ) = array_pad( explode( ':', $attr, 2 ), 2, '' );
				$content                = preg_replace_callback( '/(<!--\s+wp:' . preg_quote( $block, '/' ) . '\s+\{[^}]*"' . preg_quote( $attr, '/' ) . '"\s*:\s*"?' . preg_quote( $prefix, '/' ) . ')(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
			}
		}
		return (string) $content;
	}
}
