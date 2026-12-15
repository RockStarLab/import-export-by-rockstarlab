<?php
/**
 * The SEO Framework fields of posts in the import and export wizards.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * The SEO Framework keeps the SEO settings of a post in post meta (_genesis_*, _open_graph_*,
 * _twitter_*, _social_image_*), as its own post meta defaults list them. Noindex and nofollow are
 * 1 (on), -1 (off) or no meta (the site default). One social image serves Open Graph and X;
 * a focus keyphrase is part of a paid extension and is not in the free plugin.
 */
class Seo_Tsf_Fields extends Seo_Plugin_Fields {

	/**
	 * Provider ID (start of the column names).
	 *
	 * @return string
	 */
	public function id() {
		return 'tsf';
	}

	/**
	 * Plugin name.
	 *
	 * @return string
	 */
	public function label() {
		return 'The SEO Framework';
	}

	/**
	 * Whether The SEO Framework is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'THE_SEO_FRAMEWORK_VERSION' );
	}

	/**
	 * Fields.
	 *
	 * @return array<string,array>
	 */
	protected function fields() {
		$labels = self::labels();
		$robots = [
			'yes'     => '1',
			'no'      => '-1',
			'default' => null,
		];
		return [
			'title'               => self::field( $labels['title'], 'text', '_genesis_title' ),
			'description'         => self::field( $labels['description'], 'textarea', '_genesis_description' ),
			'canonical'           => self::field( $labels['canonical'], 'url', '_genesis_canonical_uri' ),
			'noindex'             => self::field( $labels['noindex'], 'robots', '_genesis_noindex', [ 'robots' => $robots ] ),
			'nofollow'            => self::field( $labels['nofollow'], 'robots', '_genesis_nofollow', [ 'robots' => $robots ] ),
			'og_title'            => self::field( $labels['og_title'], 'text', '_open_graph_title' ),
			'og_description'      => self::field( $labels['og_description'], 'textarea', '_open_graph_description' ),
			'social_image'        => self::field( $labels['social_image'], 'image', '_social_image_url', [ 'id_meta' => '_social_image_id' ] ),
			'twitter_title'       => self::field( $labels['twitter_title'], 'text', '_twitter_title' ),
			'twitter_description' => self::field( $labels['twitter_description'], 'textarea', '_twitter_description' ),
		];
	}
}
