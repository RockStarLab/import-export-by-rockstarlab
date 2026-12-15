<?php
/**
 * SEOPress fields of posts in the import and export wizards.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * SEOPress keeps the SEO settings of a post in post meta (_seopress_*), as its own meta box saves
 * them: noindex and nofollow are "yes" or no meta at all; a social image is a URL plus the
 * attachment ID and size.
 */
class Seo_Seopress_Fields extends Seo_Plugin_Fields {

	/**
	 * Provider ID (start of the column names).
	 *
	 * @return string
	 */
	public function id() {
		return 'seopress';
	}

	/**
	 * Plugin name.
	 *
	 * @return string
	 */
	public function label() {
		return 'SEOPress';
	}

	/**
	 * Whether SEOPress is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'SEOPRESS_VERSION' );
	}

	/**
	 * Fields.
	 *
	 * @return array<string,array>
	 */
	protected function fields() {
		$labels = self::labels();
		$robots = [
			'yes'     => 'yes',
			'no'      => null,
			'default' => null,
		];
		$image  = static function ( $key ) {
			return [
				'id_meta'   => $key . '_attachment_id',
				'size_meta' => [ $key . '_width', $key . '_height' ],
			];
		};
		return [
			'title'               => self::field( $labels['title'], 'text', '_seopress_titles_title' ),
			'description'         => self::field( $labels['description'], 'textarea', '_seopress_titles_desc' ),
			'canonical'           => self::field( $labels['canonical'], 'url', '_seopress_robots_canonical' ),
			'noindex'             => self::field( $labels['noindex'], 'robots', '_seopress_robots_index', [ 'robots' => $robots ] ),
			'nofollow'            => self::field( $labels['nofollow'], 'robots', '_seopress_robots_follow', [ 'robots' => $robots ] ),
			'og_title'            => self::field( $labels['og_title'], 'text', '_seopress_social_fb_title' ),
			'og_description'      => self::field( $labels['og_description'], 'textarea', '_seopress_social_fb_desc' ),
			'og_image'            => self::field( $labels['og_image'], 'image', '_seopress_social_fb_img', $image( '_seopress_social_fb_img' ) ),
			'twitter_title'       => self::field( $labels['twitter_title'], 'text', '_seopress_social_twitter_title' ),
			'twitter_description' => self::field( $labels['twitter_description'], 'textarea', '_seopress_social_twitter_desc' ),
			'twitter_image'       => self::field( $labels['twitter_image'], 'image', '_seopress_social_twitter_img', $image( '_seopress_social_twitter_img' ) ),
			// Several target keywords, separated by commas.
			'keyphrase'           => self::field( __( 'Target keywords', 'import-export-by-rockstarlab' ), 'text', '_seopress_analysis_target_kw' ),
		];
	}
}
