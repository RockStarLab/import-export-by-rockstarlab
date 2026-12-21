<?php
/** Carry the rating data of Site Reviews reviews with Content Sync (push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A Site Reviews review is a site-review post plus a row in the plugin's own glsr_ratings table
 * (rating, author name and email, type, pinned and verified flags) and its own tables of
 * assigned categories and posts. Without that row the review has no stars and no author on the
 * other site. The sender adds the row to the payload (categories by slug, assigned posts by
 * type and path); the receiver creates or updates the row through Site Reviews, so its counts
 * and summaries are recalculated. IP address and avatar are left out: Site Reviews makes the
 * avatar again on the receiving site.
 */
class Sync_Site_Reviews {
	const PAYLOAD_KEY = 'rsl_ie_site_review';
	const FIELDS      = array( 'rating', 'name', 'email', 'type', 'is_pinned', 'is_verified', 'response', 'url' );

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_posts_received', array( __CLASS__, 'batch_received' ), 10, 2 );
	}

	private static function active() {
		return function_exists( 'glsr' ) && function_exists( 'glsr_get_review' ) && class_exists( '\\GeminiLabs\\SiteReviews\\Database\\ReviewManager' );
	}

	private static function is_review( $post_id ) {
		return self::active() && glsr()->post_type === get_post_type( $post_id );
	}

	/**
	 * Sender: add the rating row of a review to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! $post instanceof \WP_Post || ! self::is_review( $post->ID ) ) {
			return $post_data;
		}
		$review = glsr_get_review( $post->ID );
		if ( ! $review || ! $review->isValid() ) {
			return $post_data;
		}
		$data   = $review->toArray();
		$values = array();
		foreach ( self::FIELDS as $field ) {
			$values[ $field ] = isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ? (string) $data[ $field ] : '';
		}
		$values['name']  = (string) ( $data['author'] ?? $values['name'] );
		$values['terms'] = array();
		foreach ( (array) ( $data['assigned_terms'] ?? array() ) as $term_id ) {
			$term = get_term( (int) $term_id, glsr()->taxonomy );
			if ( $term instanceof \WP_Term ) {
				$values['terms'][] = array( 'slug' => $term->slug, 'name' => $term->name );
			}
		}
		$values['posts'] = array();
		foreach ( (array) ( $data['assigned_posts'] ?? array() ) as $assigned_id ) {
			$assigned = get_post( (int) $assigned_id );
			if ( $assigned instanceof \WP_Post ) {
				$values['posts'][] = array( 'type' => $assigned->post_type, 'path' => get_page_uri( $assigned ) );
			}
		}
		$post_data[ self::PAYLOAD_KEY ] = $values;
		return $post_data;
	}

	/**
	 * Receiver: after the batch is saved, write the rating row of each received review.
	 *
	 * @param array $map        Source post ID => local post ID.
	 * @param array $posts_data Received posts.
	 */
	public static function batch_received( $map, $posts_data ) {
		if ( ! self::active() || ! is_array( $map ) || ! is_array( $posts_data ) ) {
			return;
		}
		foreach ( $posts_data as $post_data ) {
			$source = is_array( $post_data ) ? (int) ( $post_data['ID'] ?? 0 ) : 0;
			$values = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
			$local  = $source && ! empty( $map[ $source ] ) ? (int) $map[ $source ] : 0;
			if ( $local > 0 && is_array( $values ) && self::is_review( $local ) && current_user_can( 'edit_post', $local ) ) {
				self::write( $local, $values );
			}
		}
	}

	/**
	 * Create or update the rating row of a local review.
	 *
	 * @param int   $post_id Local review.
	 * @param array $values  Received rating data.
	 * @return void
	 */
	public static function write( $post_id, array $values ) {
		$data = array();
		foreach ( self::FIELDS as $field ) {
			if ( isset( $values[ $field ] ) && is_scalar( $values[ $field ] ) ) {
				$data[ $field ] = 'email' === $field ? sanitize_email( (string) $values[ $field ] ) : ( 'url' === $field ? esc_url_raw( (string) $values[ $field ] ) : sanitize_text_field( (string) $values[ $field ] ) );
			}
		}
		$data['is_pinned']   = ! empty( $data['is_pinned'] );
		$data['is_verified'] = ! empty( $data['is_verified'] );
		$term_ids            = array();
		foreach ( (array) ( $values['terms'] ?? array() ) as $term ) {
			$slug = is_array( $term ) ? sanitize_title( (string) ( $term['slug'] ?? '' ) ) : '';
			if ( '' === $slug ) {
				continue;
			}
			$found = get_term_by( 'slug', $slug, glsr()->taxonomy );
			if ( ! $found ) {
				$made  = wp_insert_term( sanitize_text_field( (string) ( $term['name'] ?? $slug ) ), glsr()->taxonomy, array( 'slug' => $slug ) );
				$found = is_wp_error( $made ) ? null : get_term( (int) $made['term_id'], glsr()->taxonomy );
			}
			if ( $found instanceof \WP_Term ) {
				$term_ids[] = (int) $found->term_id;
			}
		}
		$post_ids = array();
		foreach ( (array) ( $values['posts'] ?? array() ) as $assigned ) {
			$type = is_array( $assigned ) ? sanitize_key( (string) ( $assigned['type'] ?? '' ) ) : '';
			$path = is_array( $assigned ) ? (string) ( $assigned['path'] ?? '' ) : '';
			$page = '' !== $type && '' !== $path && post_type_exists( $type ) ? \RockStarLab\ImportExport\Helper\Post_By_Path::find( $path, $type ) : null;
			if ( $page instanceof \WP_Post ) {
				$post_ids[] = (int) $page->ID;
			}
		}
		$data['assigned_terms'] = $term_ids;
		$data['assigned_posts'] = $post_ids;
		$manager = glsr( \GeminiLabs\SiteReviews\Database\ReviewManager::class );
		$review  = glsr_get_review( $post_id );
		if ( $review && $review->isValid() ) {
			$manager->update( (int) $post_id, $data );
			return;
		}
		$post                   = get_post( $post_id );
		$data['title']          = $post ? $post->post_title : '';
		$data['content']        = $post ? $post->post_content : '';
		$data['terms']          = 1;
		$data['terms_exist']    = 1;
		$manager->createFromPost( (int) $post_id, $data );
		$review = $manager->get( (int) $post_id, true );
		if ( $review && $review->isValid() ) {
			// A new row gets its assigned categories and posts the same way an edit does.
			$manager->update( (int) $post_id, array( 'assigned_terms' => $term_ids, 'assigned_posts' => $post_ids ) );
			self::assign_terms( $manager, (int) $post_id, $term_ids );
		}
	}

	/**
	 * Content Sync sets the categories on the post before the rating row exists, so Site Reviews
	 * had no row to link them to, and setting the same terms again is no change for its hook.
	 * Link them to the new row directly (Site Reviews inserts with IGNORE, so this is idempotent).
	 *
	 * @param object $manager  Site Reviews ReviewManager.
	 * @param int    $post_id  Local review.
	 * @param int[]  $term_ids Category term IDs.
	 */
	private static function assign_terms( $manager, $post_id, array $term_ids ) {
		if ( empty( $term_ids ) || ! method_exists( $manager, 'assignTerm' ) ) {
			return;
		}
		$review = $manager->get( $post_id, true );
		if ( ! $review || ! $review->isValid() ) {
			return;
		}
		foreach ( $term_ids as $term_id ) {
			$manager->assignTerm( $review, (int) $term_id );
		}
	}
}
