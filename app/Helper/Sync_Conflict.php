<?php
/**
 * Content Sync: do not overwrite a record that was changed on the receiving site after the last sync.
 *
 * Every synced post keeps a small state in `_rsl_ie_sync_state`:
 *   v    – version of the post on this site (a random token). A sync copies the sender's token, a local
 *          edit makes a new one;
 *   base – the version this site last exchanged with another site (sent or received);
 *   seen – the versions of this post that left or reached this site (newest last, at most SEEN_MAX);
 *   edit – who changed the post here after the last sync and when (user ID, Unix time);
 *   last – the edit that was sent on to another site; a post received by a sync has none;
 *   sync – when the post was last received by a sync (Unix time).
 *
 * The sender sends its v, base and seen. The receiver keeps its post when its own version is none of
 * them: then the receiver has content the sender has not seen. Every connected site keeps the version it
 * last exchanged with the sender, and that version is in the sender's seen list, so pushing one post to
 * several sites one after another is no conflict on any of them (a single shared base made the second
 * site look changed). Dates are not used: the receiver writes the sender's dates, and WooCommerce moves
 * the modified date on every stock change.
 *
 * Automated saves that both sites make on their own are not edits: WP-Cron publishing a scheduled post
 * and WooCommerce starting or ending a scheduled sale.
 *
 * A post without the state (synced by a version before 2.4, or never synced) is never a conflict; it gets
 * the state on its next sync. A state without seen (written before it existed) counts its base as seen.
 * The state starts with _rsl_ie_: exports skip it, Content Sync never sends it as meta, and file imports
 * refuse it (Import_Origin::is_plugin_key()).
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Sync_Conflict {

	/** Post meta with the sync state. */
	const META = '_rsl_ie_sync_state';

	/** Version of the conflict check protocol (route sync-conflicts, sync_state_version in send-content). */
	const PROTOCOL = 1;

	/** How many exchanged versions a post remembers. */
	const SEEN_MAX = 20;

	/**
	 * Saves made now are automated changes both sites make on their own (scheduled publish, scheduled sale).
	 *
	 * @var int
	 */
	private static $automation = 0;

	/**
	 * This request writes posts for Content Sync (received push, pull): its saves are not edits.
	 *
	 * @var bool
	 */
	private static $receiving = false;

	/**
	 * Hooks are added once.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Watch edits of synced posts.
	 *
	 * @return void
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 99, 2 );
		// Variations saved with "Save changes" in the Variations panel (no save_post of the product).
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'on_save_variation' ), 99, 1 );
		add_action( 'woocommerce_rest_insert_product_variation_object', array( __CLASS__, 'on_rest_variation' ), 99, 1 );
		// WooCommerce saves that change only meta (price, SKU, attributes) do not fire save_post.
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'on_wc_save' ), 99, 1 );
		add_action( 'woocommerce_before_product_variation_object_save', array( __CLASS__, 'on_wc_save' ), 99, 1 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'on_rest_request' ), 5, 3 );
		// WP-Cron publishes a scheduled post, WooCommerce starts or ends a scheduled sale: the other site
		// does the same at the same time, so these saves are not edits made here.
		foreach ( array( 'publish_future_post', 'woocommerce_scheduled_sales', 'wc_product_start_scheduled_sale', 'wc_product_end_scheduled_sale' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'automation_start' ), 1, 0 );
			add_action( $hook, array( __CLASS__, 'automation_end' ), PHP_INT_MAX, 0 );
		}
	}

	/**
	 * An automated change both sites make on their own begins.
	 *
	 * @return void
	 */
	public static function automation_start() {
		++self::$automation;
	}

	/**
	 * The automated change ended.
	 *
	 * @return void
	 */
	public static function automation_end() {
		self::$automation = max( 0, self::$automation - 1 );
	}

	/**
	 * Mark (or unmark) this request as one that writes received sync content.
	 *
	 * @param bool $on Whether saves are sync writes.
	 * @return bool The previous value.
	 */
	public static function receiving( $on = true ) {
		$previous        = self::$receiving;
		self::$receiving = (bool) $on;
		return $previous;
	}

	/**
	 * Requests to the Content Sync API of this plugin (push received from another site, variation pages)
	 * write content for the sync. Webhook triggers run imports: their saves stay edits.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function on_rest_request( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request ) {
			$route = ltrim( (string) $request->get_route(), '/' );
			if ( 0 === strpos( $route, 'rsl-ie/' ) && false === strpos( $route, '/triggers/' ) ) {
				self::$receiving = true;
			}
		}
		return $response;
	}

	/**
	 * A post was saved: a synced post changed on this site.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( self::$receiving || self::$automation || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		if ( 'product_variation' === $post->post_type ) {
			// Variation writes inside plugin jobs are syncs or imports of the product, not an edit here.
			if ( class_exists( '\RockStarLab\ImportExport\Service\Job_Lock' ) && \RockStarLab\ImportExport\Service\Job_Lock::holds_any_job() ) {
				return;
			}
			$post_id = (int) $post->post_parent;
		} elseif ( 'product' === $post->post_type && self::writing_variations( (int) $post_id ) ) {
			return;
		}
		self::edited( (int) $post_id );
	}

	/**
	 * A WooCommerce product or variation saved through its CRUD (REST, admin, other plugins).
	 *
	 * @param \WC_Product $product Product about to be saved.
	 * @return void
	 */
	public static function on_wc_save( $product ) {
		if ( self::$receiving || self::$automation || ! is_object( $product ) || ! method_exists( $product, 'get_changes' ) || ! $product->get_id() ) {
			return;
		}
		// Stock, sales and rating counters change with orders and reviews: not an edit of the product.
		$counters = array( 'stock_quantity', 'stock_status', 'total_sales', 'date_modified', 'rating_counts', 'average_rating', 'review_count' );
		if ( ! array_diff( array_keys( (array) $product->get_changes() ), $counters ) ) {
			return;
		}
		$post_id = (int) $product->get_id();
		if ( 'variation' === $product->get_type() ) {
			if ( class_exists( '\RockStarLab\ImportExport\Service\Job_Lock' ) && \RockStarLab\ImportExport\Service\Job_Lock::holds_any_job() ) {
				return;
			}
			$post_id = (int) $product->get_parent_id();
		} elseif ( self::writing_variations( $post_id ) ) {
			return; // WC_Product_Variable::sync() of the product while a sync writes its variations.
		}
		self::edited( $post_id );
	}

	/**
	 * Whether this process writes the variations of a product for Content Sync (PRO holds the
	 * "woo-parent" lock of the product while a received or pulled variation page is written, also in
	 * its WP-Cron queue, outside the receiving request).
	 *
	 * @param int $product_id Product.
	 * @return bool
	 */
	private static function writing_variations( $product_id ) {
		return class_exists( '\RockStarLab\ImportExport\Service\Job_Lock' ) && \RockStarLab\ImportExport\Service\Job_Lock::holds_resource( 'woo-parent', (int) $product_id );
	}

	/**
	 * A variation saved from the Variations panel changes its product.
	 *
	 * @param int $variation_id Variation.
	 * @return void
	 */
	public static function on_save_variation( $variation_id ) {
		if ( self::$receiving || self::$automation ) {
			return;
		}
		self::edited( (int) wp_get_post_parent_id( (int) $variation_id ) );
	}

	/**
	 * A variation was saved through the WooCommerce REST API.
	 *
	 * @param object $variation WC_Product_Variation.
	 * @return void
	 */
	public static function on_rest_variation( $variation ) {
		if ( self::$receiving || self::$automation || ! is_object( $variation ) || ! method_exists( $variation, 'get_parent_id' ) ) {
			return;
		}
		self::edited( (int) $variation->get_parent_id() );
	}

	/**
	 * Record a change of a synced post on this site.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function edited( $post_id ) {
		$post_id = absint( $post_id );
		$state   = $post_id ? self::state( $post_id ) : array();
		if ( ! $state ) {
			return;
		}
		$state['v']    = self::token();
		$state['edit'] = array(
			'user' => (int) get_current_user_id(),
			'time' => time(),
		);
		update_post_meta( $post_id, self::META, $state );
	}

	/**
	 * Sync state of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array Empty when the post has none.
	 */
	public static function state( $post_id ) {
		$state = get_post_meta( (int) $post_id, self::META, true );
		if ( ! is_array( $state ) || ! isset( $state['v'] ) || ! is_string( $state['v'] ) || '' === $state['v'] ) {
			return array();
		}
		$seen = isset( $state['seen'] ) && is_array( $state['seen'] ) ? array_values( array_filter( $state['seen'], 'is_string' ) ) : array();
		if ( ! isset( $state['seen'] ) && ! empty( $state['base'] ) && is_string( $state['base'] ) ) {
			$seen = array( $state['base'] ); // State written before seen existed: its base was exchanged.
		}
		$state['seen'] = $seen;
		return $state;
	}

	/**
	 * Add a version to the exchanged versions of a state.
	 *
	 * @param array  $state   State from state().
	 * @param string $version Version.
	 * @return array
	 */
	private static function seen( array $state, $version ) {
		$seen   = isset( $state['seen'] ) && is_array( $state['seen'] ) ? array_values( array_diff( $state['seen'], array( $version ) ) ) : array();
		$seen[] = (string) $version;
		$state['seen'] = array_slice( $seen, -self::SEEN_MAX );
		return $state;
	}

	/**
	 * Give a post about to be sent a version when it has none.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function ensure( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id && ! self::state( $post_id ) && get_post( $post_id ) ) {
			update_post_meta( $post_id, self::META, array( 'v' => self::token() ) );
		}
	}

	/**
	 * Fields added to an outgoing post: its version, the version it last exchanged and all versions it
	 * exchanged. The version that leaves now is remembered as exchanged (also when another site pulls it).
	 *
	 * @param int $post_id Local post.
	 * @return array{rsl_ie_sync?: array{v: string, base: string, seen: string[]}}
	 */
	public static function payload( $post_id ) {
		$state = self::state( $post_id );
		if ( ! $state ) {
			return array();
		}
		if ( end( $state['seen'] ) !== $state['v'] ) {
			$state = self::seen( $state, $state['v'] );
			update_post_meta( (int) $post_id, self::META, $state );
		}
		return array(
			'rsl_ie_sync' => array(
				'v'    => (string) $state['v'],
				'base' => isset( $state['base'] ) ? (string) $state['base'] : '',
				'seen' => $state['seen'],
			),
		);
	}

	/**
	 * Version fields of a received post, cleaned.
	 *
	 * @param array $post_data Received post.
	 * @return array{v: string, base: string, seen: string[]}
	 */
	public static function incoming( array $post_data ) {
		$raw   = isset( $post_data['rsl_ie_sync'] ) && is_array( $post_data['rsl_ie_sync'] ) ? $post_data['rsl_ie_sync'] : array();
		$clean = static function ( $value ) {
			return is_string( $value ) && preg_match( '/^[A-Za-z0-9-]{1,64}$/D', $value ) ? $value : '';
		};
		$seen  = isset( $raw['seen'] ) && is_array( $raw['seen'] ) ? array_slice( array_values( $raw['seen'] ), -self::SEEN_MAX ) : array();
		return array(
			'v'    => $clean( $raw['v'] ?? '' ),
			'base' => $clean( $raw['base'] ?? '' ),
			'seen' => array_values( array_filter( array_map( $clean, $seen ) ) ),
		);
	}

	/**
	 * Whether writing a received post over a local post would lose a change made here.
	 *
	 * @param int   $local_id  Local post the received post would overwrite.
	 * @param array $post_data Received post (with rsl_ie_sync when the sender has a version).
	 * @return array|null Conflict (target_id, changed_at, changed_by, via), or null.
	 */
	public static function check( $local_id, array $post_data ) {
		$local_id = absint( $local_id );
		$state    = $local_id ? self::state( $local_id ) : array();
		if ( ! $state ) {
			return null;
		}
		$in = self::incoming( $post_data );
		if ( '' !== $in['v'] && hash_equals( $state['v'], $in['v'] ) ) {
			return null; // This site already has exactly the sender's version.
		}
		$known = array_filter( array_merge( $in['seen'], array( $in['base'] ) ) );
		if ( $known ) {
			foreach ( $known as $version ) {
				if ( hash_equals( $state['v'], $version ) ) {
					return null; // The sender already had this site's version: nothing changed here since.
				}
			}
		} elseif ( empty( $state['edit'] ) ) {
			return null; // The sender knows no exchange: only a change made here counts.
		}
		if ( empty( $state['edit'] ) && empty( $state['base'] ) && empty( $state['sync'] ) && empty( $state['last'] ) ) {
			// Only versioned when it was read for another site (ensure()), never received or changed here since:
			// nothing on this site is newer than what the sender has.
			return null;
		}
		return array( 'target_id' => $local_id ) + self::describe( $local_id, $state );
	}

	/**
	 * When and how the local post changed after the last sync.
	 *
	 * @param int   $local_id Local post.
	 * @param array $state    Its state.
	 * @return array changed_at (Unix time), changed_by (display name, '' for a program), via (edit|sync|'').
	 */
	private static function describe( $local_id, array $state ) {
		$edit = ! empty( $state['edit'] ) ? $state['edit'] : ( $state['last'] ?? array() );
		if ( ! empty( $edit ) && is_array( $edit ) ) {
			$user = ! empty( $edit['user'] ) ? get_userdata( (int) $edit['user'] ) : false;
			return array(
				'changed_at' => (int) ( $edit['time'] ?? 0 ),
				'changed_by' => $user ? (string) $user->display_name : '',
				'via'        => 'edit',
			);
		}
		if ( ! empty( $state['sync'] ) ) {
			return array(
				'changed_at' => (int) $state['sync'],
				'changed_by' => '',
				'via'        => 'sync',
			);
		}
		$modified = get_post_field( 'post_modified_gmt', $local_id );
		return array(
			'changed_at' => $modified ? (int) strtotime( $modified . ' UTC' ) : 0,
			'changed_by' => '',
			'via'        => '',
		);
	}

	/**
	 * A received post was written here: it now has the sender's version.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 * @return void
	 */
	public static function received( $post_id, array $post_data ) {
		$in      = self::incoming( $post_data );
		$version = '' !== $in['v'] ? $in['v'] : self::token();
		$old     = self::state( (int) $post_id );
		$state   = array(
			'v'    => $version,
			'base' => $version,
			'seen' => $old ? $old['seen'] : array(),
			'sync' => time(),
		);
		update_post_meta( (int) $post_id, self::META, self::seen( $state, $version ) );
	}

	/**
	 * Posts were sent and written on the other site: what was sent is now exchanged.
	 *
	 * @param int[] $post_ids Local posts.
	 * @return void
	 */
	public static function sent( array $post_ids ) {
		foreach ( array_unique( array_map( 'absint', $post_ids ) ) as $post_id ) {
			$state = $post_id ? self::state( $post_id ) : array();
			if ( ! $state ) {
				continue;
			}
			$state['base'] = $state['v'];
			if ( ! empty( $state['edit'] ) ) {
				$state['last'] = $state['edit']; // Who made the version that was sent on: a chain of sites names this person in the warning.
			}
			unset( $state['edit'] );
			update_post_meta( $post_id, self::META, self::seen( $state, $state['v'] ) );
		}
	}

	/**
	 * A conflict for a result list and the Jobs Log.
	 *
	 * @param array  $conflict  Conflict from check() or from the other site.
	 * @param int    $post_id   ID on this site of the skipped record (the sent post for a push).
	 * @param int    $remote_id ID of the record on the other site.
	 * @param string $title     Title of the record.
	 * @return array
	 */
	public static function entry( array $conflict, $post_id, $remote_id, $title ) {
		$time = absint( $conflict['changed_at'] ?? 0 );
		return array(
			'post_id'    => absint( $post_id ),
			'remote_id'  => absint( $remote_id ),
			'title'      => (string) $title,
			'changed_at' => $time ? gmdate( 'Y-m-d\TH:i:s\Z', $time ) : '',
			'changed_by' => is_string( $conflict['changed_by'] ?? null ) ? sanitize_text_field( $conflict['changed_by'] ) : '',
			'via'        => in_array( $conflict['via'] ?? '', array( 'edit', 'sync' ), true ) ? $conflict['via'] : '',
		);
	}

	/**
	 * Readable warning of one skipped record.
	 *
	 * @param array  $entry Entry from entry().
	 * @param string $where Name of the site where it changed, or '' for this site.
	 * @return string
	 */
	public static function message( array $entry, $where ) {
		/* translators: prepositional phrase "on this site", used as "Changed on %1$s ...". */
		$where = '' === (string) $where ? __( 'this site', 'import-export-by-rockstarlab' ) : (string) $where;
		$time  = ! empty( $entry['changed_at'] ) ? strtotime( $entry['changed_at'] ) : 0;
		$date  = $time ? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $time ) : __( 'after the last sync', 'import-export-by-rockstarlab' );
		if ( 'edit' === ( $entry['via'] ?? '' ) && '' !== (string) ( $entry['changed_by'] ?? '' ) ) {
			/* translators: 1: site name or "this site", 2: date and time, 3: user display name */
			return sprintf( __( 'Changed on %1$s %2$s by %3$s.', 'import-export-by-rockstarlab' ), $where, $date, $entry['changed_by'] );
		}
		if ( 'edit' === ( $entry['via'] ?? '' ) ) {
			/* translators: 1: site name or "this site", 2: date and time */
			return sprintf( __( 'Changed on %1$s %2$s by an automated process (import, schedule or another plugin).', 'import-export-by-rockstarlab' ), $where, $date );
		}
		if ( 'sync' === ( $entry['via'] ?? '' ) ) {
			/* translators: 1: site name or "this site", 2: date and time */
			return sprintf( __( 'Changed on %1$s %2$s: it received this record from another site.', 'import-export-by-rockstarlab' ), $where, $date );
		}
		/* translators: 1: site name or "this site", 2: date and time */
		return sprintf( __( 'Changed on %1$s %2$s.', 'import-export-by-rockstarlab' ), $where, $date );
	}

	/**
	 * Lines for the job result (Jobs Log, notifications) about skipped records.
	 *
	 * @param array  $entries   Entries from entry().
	 * @param string $direction push or pull.
	 * @param string $where     Name of the other site (push) or '' (pull).
	 * @return array{notes: array, attention: string[]}
	 */
	public static function job_lines( array $entries, $direction, $where ) {
		if ( ! $entries ) {
			return array(
				'notes'     => array(),
				'attention' => array(),
			);
		}
		$ids     = implode( ', ', array_map( 'absint', array_column( $entries, 'post_id' ) ) );
		$summary = 'push' === $direction
			/* translators: 1: number of records, 2: site name, 3: comma-separated post IDs */
			? sprintf( _n( '%1$d record skipped because it was changed on %2$s after the last sync (ID %3$s). Push it again with "Push anyway" to overwrite.', '%1$d records skipped because they were changed on %2$s after the last sync (IDs %3$s). Push them again with "Push anyway" to overwrite.', count( $entries ), 'import-export-by-rockstarlab' ), count( $entries ), $where, $ids )
			/* translators: 1: number of records, 2: comma-separated post IDs */
			: sprintf( _n( '%1$d record skipped because it was changed on this site after the last sync (ID %2$s). Pull it again with "Pull anyway" to overwrite.', '%1$d records skipped because they were changed on this site after the last sync (IDs %2$s). Pull them again with "Pull anyway" to overwrite.', count( $entries ), 'import-export-by-rockstarlab' ), count( $entries ), $ids );
		$notes   = array(
			array(
				'label' => __( 'Skipped', 'import-export-by-rockstarlab' ),
				'text'  => $summary,
			),
		);
		foreach ( $entries as $entry ) {
			$notes[] = array(
				/* translators: 1: post ID, 2: post title */
				'label' => sprintf( __( 'ID %1$d %2$s', 'import-export-by-rockstarlab' ), (int) $entry['post_id'], (string) $entry['title'] ),
				'text'  => self::message( $entry, 'push' === $direction ? $where : '' ),
			);
		}
		return array(
			'notes'     => $notes,
			'attention' => array( $summary ),
		);
	}

	/**
	 * Light copy of an outgoing post for the conflict check: what the receiver needs to find its own
	 * copy (ID, type, slug, origin, SKU, language terms) and the versions.
	 *
	 * @param array $post_data Prepared outgoing post.
	 * @return array
	 */
	public static function probe( array $post_data ) {
		$probe = array_intersect_key( $post_data, array_flip( array( 'ID', 'post_type', 'post_name', 'post_title', 'post_status', 'post_parent', 'rsl_ie_origin', 'rsl_ie_sync', 'terms', 'language', 'lang' ) ) );
		$probe['meta'] = isset( $post_data['meta']['_sku'] ) && is_scalar( $post_data['meta']['_sku'] ) ? array( '_sku' => (string) $post_data['meta']['_sku'] ) : array();
		return $probe;
	}

	/**
	 * Ask the other site which of the outgoing posts were changed there after the last sync.
	 *
	 * @param array $site         Connection.
	 * @param array $posts_data   Prepared outgoing posts.
	 * @param array $post_mapping Local ID => remote ID.
	 * @return array|null|\WP_Error Source post ID => conflict; null when the other site has no check (older version).
	 */
	public static function remote( array $site, array $posts_data, array $post_mapping ) {
		$response = Remote_API::post(
			(string) $site['remote_url'],
			'sync-conflicts',
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $site['api_key'],
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'posts'        => array_values( array_map( array( __CLASS__, 'probe' ), $posts_data ) ),
						'post_mapping' => (object) $post_mapping,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'rsl_ie_sync_failed', __( 'The other site did not answer, nothing was sent.', 'import-export-by-rockstarlab' ), array( 'status' => 503, 'nothing_sent' => true ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 404 === $code && ( ! is_array( $data ) || 'rest_no_route' === ( $data['code'] ?? '' ) ) ) {
			return null; // The other site runs a version without the check: push as before.
		}
		if ( 200 === $code && is_array( $data ) && ! empty( $data['success'] ) && ! isset( $data['data']['sync_state_version'] ) ) {
			return null; // An answer without the check (a version or proxy that does not know it): push as before.
		}
		if ( 200 !== $code || ! is_array( $data ) || empty( $data['success'] ) || self::PROTOCOL !== ( $data['data']['sync_state_version'] ?? null ) || ! is_array( $data['data']['conflicts'] ?? null ) ) {
			if ( in_array( $code, array( 401, 402, 403 ), true ) ) {
				return null; // Refusals (key, rights, license) are reported by the push itself, in its usual words.
			}
			return new \WP_Error( 'rsl_ie_sync_failed', __( 'The other site could not check for changes made there, nothing was sent. Try again.', 'import-export-by-rockstarlab' ), array( 'status' => 502, 'nothing_sent' => true ) );
		}
		$out = array();
		foreach ( $data['data']['conflicts'] as $conflict ) {
			if ( is_array( $conflict ) && ! empty( $conflict['source_id'] ) ) {
				$out[ absint( $conflict['source_id'] ) ] = array(
					'target_id'  => absint( $conflict['target_id'] ?? 0 ),
					'changed_at' => absint( $conflict['changed_at'] ?? 0 ),
					'changed_by' => is_string( $conflict['changed_by'] ?? null ) ? sanitize_text_field( $conflict['changed_by'] ) : '',
					'via'        => in_array( $conflict['via'] ?? '', array( 'edit', 'sync' ), true ) ? $conflict['via'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * New version token.
	 *
	 * @return string
	 */
	private static function token() {
		return str_replace( '-', '', wp_generate_uuid4() );
	}
}
