<?php
/**
 * Strong Testimonials: client fields for an import of testimonials.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the client fields of Strong Testimonials (name, email, company, website, rating and the
 * custom fields added to its form), so a file of reviews can be mapped before the site has any
 * testimonial: meta keys are otherwise found only from existing posts.
 */
class Strong_Testimonials_Fields {

	const POST_TYPE = 'wpm-testimonial';
	const TAXONOMY  = 'wpm-testimonial-category';

	/** Hooks: an imported testimonial gets its website written the way the Strong Testimonials form saves it. */
	public static function register() {
		add_action( 'rsl_ie_import_item_saved', array( __CLASS__, 'testimonial_saved' ), 10, 1 );
	}

	/**
	 * A sheet often has "www.example.com" or "example.com" in the website column; the form of
	 * Strong Testimonials saves such a value with its scheme, and without one the link on the
	 * testimonial would point to a page of this site.
	 *
	 * @param int $post_id Saved post.
	 */
	public static function testimonial_saved( $post_id ) {
		$post_id = (int) $post_id;
		if ( self::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		foreach ( self::url_fields() as $key ) {
			$value = trim( (string) get_post_meta( $post_id, $key, true ) );
			if ( '' !== $value && ! preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $value ) && ! str_starts_with( $value, '/' ) && preg_match( '/^[^\s\/]+\.[a-z]{2,}(?:[\/?#]\S*)?$/i', $value ) ) {
				update_post_meta( $post_id, $key, esc_url_raw( 'https://' . $value ) );
			}
		}
	}

	/** Meta keys of the url fields of the testimonial forms. */
	private static function url_fields() {
		$keys  = array();
		$forms = get_option( 'wpmtst_custom_forms' );
		foreach ( is_array( $forms ) ? $forms : array() as $form ) {
			foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
				if ( 'url' === ( $field['input_type'] ?? '' ) && 'post' !== ( $field['record_type'] ?? '' ) ) {
					$keys[] = sanitize_key( (string) ( $field['name'] ?? '' ) );
				}
			}
		}
		return $keys ? array_unique( array_filter( $keys ) ) : array( 'company_website' );
	}

	/**
	 * Import target fields for the Strong Testimonials post type.
	 *
	 * @param string $post_type Post type being imported.
	 * @return array List of [ name, label ].
	 */
	public static function import_fields( $post_type ) {
		if ( self::POST_TYPE !== $post_type || ! post_type_exists( self::POST_TYPE ) ) {
			return array();
		}
		$fields = array();
		$forms  = get_option( 'wpmtst_custom_forms' );
		if ( is_array( $forms ) ) {
			foreach ( $forms as $form ) {
				foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
					$name = sanitize_key( (string) ( $field['name'] ?? '' ) );
					// Title, text and image are post fields; only the client fields are post meta.
					if ( '' === $name || ! in_array( (string) ( $field['record_type'] ?? '' ), array( 'custom', 'optional' ), true ) ) {
						continue;
					}
					$label           = trim( wp_strip_all_tags( (string) ( $field['label'] ?? '' ) ) );
					$fields[ $name ] = '' !== $label ? $label : $name;
				}
			}
		}
		if ( ! $fields ) {
			// The form is saved on the first visit to the testimonials screens; until then these are its fields.
			$fields = array(
				'client_name'     => __( 'Full Name', 'import-export-by-rockstarlab' ),
				'email'           => __( 'Email', 'import-export-by-rockstarlab' ),
				'company_name'    => __( 'Company Name', 'import-export-by-rockstarlab' ),
				'company_website' => __( 'Company Website', 'import-export-by-rockstarlab' ),
				'star_rating'     => __( 'Star rating', 'import-export-by-rockstarlab' ),
			);
		}
		$out = array();
		foreach ( $fields as $name => $label ) {
			$out[] = array(
				'name'  => 'meta_' . $name,
				'label' => $label,
			);
		}
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			$out[] = array(
				'name'  => 'taxonomy_' . self::TAXONOMY,
				'label' => __( 'Testimonial category', 'import-export-by-rockstarlab' ),
			);
		}
		return $out;
	}
}
