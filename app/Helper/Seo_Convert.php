<?php
/**
 * Moving SEO data from one SEO plugin to another through export and import.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * One table of the SEO fields that Yoast SEO, Rank Math, All in One SEO, SEOPress and
 * The SEO Framework have in common, and of their title variables.
 *
 * A file exported on a site with plugin X has the columns of X. When X is not active on the
 * receiving site but another SEO plugin Y is, Auto Map on step 4 (import.js) and the automatic
 * mapping of WP-CLI (Import_Header_Aliases::suggest) send those columns to the fields of Y.
 * The importer (Post_Importer::prepare) then turns every value into the format of Y: robots
 * settings, title variables (%%title%% => %title% => #post_title) and keyphrase lists. A variable
 * without a counterpart stays as it is and the Jobs Log gets a warning with the row.
 *
 * Common fields: title, description, canonical, noindex, nofollow, og_title, og_description,
 * og_image, twitter_title, twitter_description, twitter_image, keyphrase. Rank Math keeps
 * noindex and nofollow in one list (rank_math_robots, field "robots"); The SEO Framework has one
 * image for Open Graph and X (tsf_social_image, counted as og_image) and no keyphrase.
 */
class Seo_Convert {

	/** Plugins in the order a receiver is chosen when several are active. */
	const PLUGINS = [ 'yoast', 'rankmath', 'aioseo', 'seopress', 'tsf' ];

	/** Fields whose text can hold title variables. */
	const TEXT_FIELDS = [ 'title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ];

	/** Robots fields. */
	const ROBOTS_FIELDS = [ 'noindex', 'nofollow', 'robots' ];

	/** Item key of the conversion warnings, logged by the importer with the row number. */
	const NOTES_KEY = '_rsl_ie_seo_notes';

	/**
	 * Variables of the five plugins: one key per meaning => names in yoast, rankmath, aioseo,
	 * seopress (null: the plugin has none). The first name is written, all names are read.
	 * The SEO Framework has no variables. Checked against the plugins' code on 2026-12-13:
	 * Yoast WPSEO_Replace_Vars (retrieve_*), Rank Math includes/replace-variables
	 * (register_replacement), AIOSEO app/Common/Utils/Tags.php, SEOPress
	 * inc/functions/variables.
	 *
	 * @return array<string, array<string, string[]|null>>
	 */
	public static function variables() {
		$same = static function ( $yoast, $rankmath, $aioseo, $seopress ) {
			return [
				'yoast'    => null === $yoast ? null : (array) $yoast,
				'rankmath' => null === $rankmath ? null : (array) $rankmath,
				'aioseo'   => null === $aioseo ? null : (array) $aioseo,
				'seopress' => null === $seopress ? null : (array) $seopress,
			];
		};
		return [
			'title'             => $same( 'title', 'title', 'post_title', [ 'post_title', 'title' ] ),
			'sitename'          => $same( 'sitename', 'sitename', [ 'site_title', 'blog_title' ], [ 'sitetitle', 'sitename' ] ),
			'sitedesc'          => $same( 'sitedesc', 'sitedesc', [ 'tagline', 'site_description' ], [ 'tagline', 'sitedesc' ] ),
			'sep'               => $same( 'sep', 'sep', 'separator_sa', 'sep' ),
			'excerpt'           => $same( 'excerpt', 'excerpt', 'post_excerpt', [ 'post_excerpt', 'excerpt' ] ),
			'excerpt_only'      => $same( 'excerpt_only', 'excerpt_only', 'post_excerpt_only', null ),
			'categories'        => $same( 'category', 'categories', 'categories', 'post_category' ),
			'primary_category'  => $same( 'primary_category', 'category', null, null ),
			'tags'              => $same( 'tag', 'tags', null, 'post_tag' ),
			'date'              => $same( 'date', 'date', 'post_date', 'post_date' ),
			'modified'          => $same( 'modified', 'modified', 'post_modified_date', 'post_modified_date' ),
			'author'            => $same( 'name', 'name', 'author_name', 'post_author' ),
			'author_first_name' => $same( 'author_first_name', null, 'author_first_name', 'author_first_name' ),
			'author_last_name'  => $same( 'author_last_name', null, 'author_last_name', 'author_last_name' ),
			'author_bio'        => $same( 'user_description', 'user_description', 'author_bio', 'author_bio' ),
			'currentyear'       => $same( 'currentyear', 'currentyear', 'current_year', 'currentyear' ),
			'currentmonth'      => $same( 'currentmonth', 'currentmonth', 'current_month', 'currentmonth' ),
			'currentday'        => $same( 'currentday', 'currentday', 'current_day', 'currentday' ),
			'currentdate'       => $same( 'currentdate', 'currentdate', 'current_date', 'currentdate' ),
			'currenttime'       => $same( 'currenttime', 'currenttime', null, 'currenttime' ),
			'page'              => $same( 'page', 'page', 'page_number', 'page' ),
			'pagenumber'        => $same( 'pagenumber', 'pagenumber', null, 'current_pagination' ),
			'pagetotal'         => $same( 'pagetotal', 'pagetotal', null, null ),
			'focuskw'           => $same( 'focuskw', 'focuskw', null, 'target_keyword' ),
			'id'                => $same( 'id', 'id', null, null ),
			'pt_single'         => $same( 'pt_single', 'pt_single', null, null ),
			'pt_plural'         => $same( 'pt_plural', 'pt_plural', null, 'cpt_plural' ),
			'parent_title'      => $same( 'parent_title', 'parent_title', 'parent_title', null ),
			'post_content'      => $same( 'post_content', null, 'post_content', 'post_content' ),
			'permalink'         => $same( 'permalink', 'url', 'permalink', 'post_url' ),
			'term_title'        => $same( 'term_title', 'term', 'taxonomy_title', 'term_title' ),
			'term_description'  => $same( 'term_description', 'term_description', 'taxonomy_description', 'term_description' ),
			'archive_title'     => $same( 'archive_title', null, 'archive_title', 'archive_title' ),
			'search'            => $same( 'searchphrase', 'search_query', 'search_term', 'search_keywords' ),
		];
	}

	/**
	 * All in One SEO smart tags (app/Common/Utils/Tags.php): "#" followed by one of these names
	 * is a variable; any other "#word" is text.
	 *
	 * @return string[]
	 */
	private static function aioseo_tags() {
		return [ 'alt_tag', 'archive_date', 'archive_title', 'attachment_caption', 'attachment_description', 'author_bio', 'author_first_name', 'author_last_name', 'author_link', 'author_link_alt', 'author_name', 'author_url', 'blog_link', 'blog_title', 'categories', 'category', 'category_link', 'category_link_alt', 'current_date', 'current_day', 'current_month', 'current_year', 'custom_field', 'description', 'featured_image', 'featured_image_url', 'page_number', 'parent_title', 'permalink', 'post_content', 'post_date', 'post_day', 'post_excerpt', 'post_excerpt_only', 'post_link', 'post_link_alt', 'post_modified_date', 'post_month', 'post_title', 'post_year', 'search_term', 'separator_sa', 'site_description', 'site_link', 'site_link_alt', 'site_title', 'tagline', 'tax_name', 'tax_parent_name', 'taxonomy_description', 'taxonomy_title' ];
	}

	/**
	 * Plugin names.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		return [
			'yoast'    => 'Yoast SEO',
			'rankmath' => 'Rank Math',
			'aioseo'   => 'All in One SEO',
			'seopress' => 'SEOPress',
			'tsf'      => 'The SEO Framework',
		];
	}

	/**
	 * Active SEO plugins, in the order of PLUGINS.
	 *
	 * @return string[]
	 */
	public static function active() {
		$active = [];
		if ( defined( 'WPSEO_VERSION' ) ) {
			$active[] = 'yoast';
		}
		if ( Seo_Fields::is_rank_math_active() ) {
			$active[] = 'rankmath';
		}
		foreach ( Seo_Plugin_Fields::providers() as $provider ) {
			if ( $provider->is_active() ) {
				$active[] = $provider->id();
			}
		}
		return array_values( array_intersect( self::PLUGINS, $active ) );
	}

	/**
	 * Column of every common field, per plugin: the column of this plugin's own export, which is
	 * also the import field (Yoast: the post meta key).
	 *
	 * @return array<string, array<string,string>>
	 */
	public static function columns() {
		$yoast = [
			'title'               => '_yoast_wpseo_title',
			'description'         => '_yoast_wpseo_metadesc',
			'canonical'           => '_yoast_wpseo_canonical',
			'noindex'             => '_yoast_wpseo_meta-robots-noindex',
			'nofollow'            => '_yoast_wpseo_meta-robots-nofollow',
			'og_title'            => '_yoast_wpseo_opengraph-title',
			'og_description'      => '_yoast_wpseo_opengraph-description',
			'og_image'            => '_yoast_wpseo_opengraph-image',
			'twitter_title'       => '_yoast_wpseo_twitter-title',
			'twitter_description' => '_yoast_wpseo_twitter-description',
			'twitter_image'       => '_yoast_wpseo_twitter-image',
			'keyphrase'           => '_yoast_wpseo_focuskw',
		];
		$rankmath = [
			'title'               => 'rank_math_title',
			'description'         => 'rank_math_description',
			'canonical'           => 'rank_math_canonical_url',
			'robots'              => 'rank_math_robots',
			'og_title'            => 'rank_math_facebook_title',
			'og_description'      => 'rank_math_facebook_description',
			'og_image'            => 'rank_math_facebook_image',
			'twitter_title'       => 'rank_math_twitter_title',
			'twitter_description' => 'rank_math_twitter_description',
			'twitter_image'       => 'rank_math_twitter_image',
			'keyphrase'           => 'rank_math_focus_keyword',
		];
		$common = [ 'title', 'description', 'canonical', 'noindex', 'nofollow', 'og_title', 'og_description', 'og_image', 'twitter_title', 'twitter_description', 'twitter_image', 'keyphrase' ];
		$out    = [
			'yoast'    => $yoast,
			'rankmath' => $rankmath,
		];
		foreach ( [ 'aioseo', 'seopress' ] as $id ) {
			foreach ( $common as $field ) {
				$out[ $id ][ $field ] = $id . '_' . $field;
			}
		}
		foreach ( [ 'title', 'description', 'canonical', 'noindex', 'nofollow', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ] as $field ) {
			$out['tsf'][ $field ] = 'tsf_' . $field;
		}
		// One image for Open Graph and X.
		$out['tsf']['og_image'] = 'tsf_social_image';
		return $out;
	}

	/**
	 * Comparable column name: lower case, no BOM, no "meta_" prefix; the Yoast fields of step 4
	 * ("yoast_wpseo_title") name the meta key without its "_".
	 *
	 * @param mixed $column Column or field name.
	 * @return string
	 */
	public static function normalize( $column ) {
		$column = strtolower( trim( (string) preg_replace( '/^\x{FEFF}/u', '', (string) $column ) ) );
		if ( 0 === strpos( $column, 'meta_' ) ) {
			$column = substr( $column, 5 );
		}
		if ( 0 === strpos( $column, 'yoast_wpseo_' ) ) {
			$column = '_' . $column;
		}
		return $column;
	}

	/**
	 * Normalized column => [ plugin, field ] for every known SEO column, the raw post meta keys of
	 * other exporters included (Import_Header_Aliases::seo_plugin_headers).
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	private static function column_index() {
		static $index = null;
		if ( null !== $index ) {
			return $index;
		}
		$index = [];
		foreach ( self::columns() as $plugin => $fields ) {
			foreach ( $fields as $field => $column ) {
				$index[ self::normalize( $column ) ] = [ $plugin, $field ];
			}
		}
		foreach ( Import_Header_Aliases::seo_plugin_headers() as $column => $aliases ) {
			$known = $index[ self::normalize( $column ) ] ?? null;
			if ( ! $known ) {
				continue;
			}
			foreach ( $aliases as $alias ) {
				$index[ self::normalize( $alias ) ] = $known;
			}
		}
		$index['_genesis_noindex']  = [ 'tsf', 'noindex' ];
		$index['_genesis_nofollow'] = [ 'tsf', 'nofollow' ];
		return $index;
	}

	/**
	 * SEO plugin and common field of a column. Field null: a column of the plugin that has no
	 * counterpart in the other plugins (cornerstone, schema, breadcrumb title...).
	 *
	 * @param string $column Column or field name.
	 * @return array{plugin:string,field:string|null}|null Null: not an SEO column.
	 */
	public static function identify( $column ) {
		$name  = self::normalize( $column );
		$known = self::column_index()[ $name ] ?? null;
		if ( $known ) {
			return [
				'plugin' => $known[0],
				'field'  => $known[1],
			];
		}
		$prefixes = [
			'_yoast_wpseo_' => 'yoast',
			'rank_math_'    => 'rankmath',
			'aioseo_'       => 'aioseo',
			'_aioseo_'      => 'aioseo',
			'seopress_'     => 'seopress',
			'_seopress_'    => 'seopress',
			'tsf_'          => 'tsf',
			'_genesis_'     => 'tsf',
		];
		foreach ( $prefixes as $prefix => $plugin ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return [
					'plugin' => $plugin,
					'field'  => null,
				];
			}
		}
		return null;
	}

	/**
	 * Data for Auto Map in the admin (rslIeData.headerAliases.seo).
	 *
	 * @return array
	 */
	public static function for_js() {
		$sources = [];
		foreach ( self::column_index() as $column => $known ) {
			$sources[ $column ] = $known;
		}
		return [
			'labels'  => self::labels(),
			'order'   => self::PLUGINS,
			'active'  => self::active(),
			'columns' => self::columns(),
			'sources' => $sources,
		];
	}

	/**
	 * Fields of the receiving plugin a source field goes to. Rank Math robots feeds noindex and
	 * nofollow; noindex and nofollow both feed Rank Math robots.
	 *
	 * @param string $field    Common field of the source.
	 * @param string $receiver Receiving plugin.
	 * @return string[] Fields of the receiver.
	 */
	public static function receiver_fields( $field, $receiver ) {
		$columns = self::columns()[ $receiver ] ?? [];
		if ( 'robots' === $field ) {
			return array_values( array_intersect( [ 'noindex', 'nofollow' ], array_keys( $columns ) ) );
		}
		if ( in_array( $field, [ 'noindex', 'nofollow' ], true ) && isset( $columns['robots'] ) ) {
			return [ 'robots' ];
		}
		return isset( $columns[ $field ] ) ? [ $field ] : [];
	}

	/**
	 * Custom field for an SEO column when no SEO plugin is active (T-114): the column becomes the
	 * custom field with the same key (`meta_<key>`), so SEO data moved before the SEO plugin is
	 * installed is kept. Auto Map in the admin applies the same rule (import.js planSeoConversion).
	 *
	 * @param string $column Column name.
	 * @return string Import field, or '' when the column is not an SEO column or a plugin is active.
	 */
	public static function meta_target( $column ) {
		if ( self::active() || ! self::identify( $column ) ) {
			return '';
		}
		return 'meta_' . self::normalize( $column );
	}

	/**
	 * Import fields for an SEO column of a plugin that is not active (WP-CLI and the
	 * import-prepare ability, Import_Header_Aliases::suggest): the fields of the first active SEO
	 * plugin. Columns of an active plugin, or of a site without SEO plugins, get none.
	 *
	 * @param string   $column  Column name.
	 * @param string[] $columns Normalized column names of the file.
	 * @return string[]
	 */
	public static function suggest_fields( $column, array $columns = [] ) {
		$source = self::identify( $column );
		$active = self::active();
		if ( ! $source || null === $source['field'] || ! $active || in_array( $source['plugin'], $active, true ) ) {
			return [];
		}
		$receiver = $active[0];
		$out      = [];
		foreach ( self::receiver_fields( $source['field'], $receiver ) as $field ) {
			$target = self::columns()[ $receiver ][ $field ];
			// The file also has the receiver's own column: that one wins.
			if ( in_array( self::normalize( $target ), array_map( [ __CLASS__, 'normalize' ], $columns ), true ) ) {
				continue;
			}
			$out[] = $target;
		}
		return $out;
	}

	/**
	 * Turn the values of SEO columns mapped to the fields of another SEO plugin into the format of
	 * that plugin (Post_Importer::prepare). Warnings go to the row under NOTES_KEY.
	 *
	 * @param array $raw_rows Source rows (column => value), in the order of $prepared.
	 * @param array $prepared Prepared rows (field => value).
	 * @param array $mapping  Import mapping (list of source_field/target_field, or source => target).
	 * @return array
	 */
	public static function convert_rows( array $raw_rows, array $prepared, array $mapping ) {
		$pairs = [];
		foreach ( $mapping as $key => $entry ) {
			$source = is_array( $entry ) ? (string) ( $entry['source_field'] ?? '' ) : ( is_string( $key ) ? $key : '' );
			$target = is_array( $entry ) ? (string) ( $entry['target_field'] ?? '' ) : ( is_string( $entry ) ? $entry : '' );
			$from   = '' !== $source ? self::identify( $source ) : null;
			$to     = '' !== $target ? self::identify( $target ) : null;
			if ( ! $from || ! $to || null === $from['field'] || null === $to['field'] || $from['plugin'] === $to['plugin'] ) {
				continue;
			}
			$pairs[] = [ $source, $target, $from, $to ];
		}
		if ( ! $pairs ) {
			return $prepared;
		}
		$raw_rows = array_values( $raw_rows );
		$position = 0;
		foreach ( $prepared as $index => $item ) {
			$row = is_array( $raw_rows[ $position ] ?? null ) ? $raw_rows[ $position ] : [];
			++$position;
			if ( ! is_array( $item ) ) {
				continue;
			}
			foreach ( $pairs as list( $source, $target, $from, $to ) ) {
				if ( ! array_key_exists( $target, $item ) || ! is_scalar( $item[ $target ] ) ) {
					continue;
				}
				$notes           = [];
				$item[ $target ] = self::convert_value( $from, $to, (string) $item[ $target ], $row, $source, $notes, self::row_context( $item ) );
				foreach ( $notes as $note ) {
					$item[ self::NOTES_KEY ][] = $note;
				}
			}
			$prepared[ $index ] = $item;
		}
		return $prepared;
	}

	/**
	 * One value in the format of the receiving plugin.
	 *
	 * @param array  $from   Source plugin and field.
	 * @param array  $to     Receiving plugin and field.
	 * @param string $value  Cell.
	 * @param array  $row    Source row (the other robots column of the source plugin is read here).
	 * @param string $column  Source column (for the warning).
	 * @param array  $notes   Warnings, added to.
	 * @param array  $context Values of the row for The SEO Framework (row_context()).
	 * @return string
	 */
	public static function convert_value( array $from, array $to, $value, array $row, $column, array &$notes, array $context = [] ) {
		if ( in_array( $from['field'], self::ROBOTS_FIELDS, true ) || in_array( $to['field'], self::ROBOTS_FIELDS, true ) ) {
			$states = self::robots_states( $from, $value, $row );
			if ( 'robots' === $to['field'] ) {
				return self::rank_math_robots( $states );
			}
			$flag = in_array( $to['field'], [ 'noindex', 'nofollow' ], true ) ? $to['field'] : 'noindex';
			return self::robots_cell( $to['plugin'], $flag, $states[ $flag ] );
		}
		if ( 'keyphrase' === $to['field'] ) {
			// Yoast and All in One SEO take one keyphrase; Rank Math and SEOPress a comma list.
			if ( in_array( $to['plugin'], [ 'yoast', 'aioseo' ], true ) && in_array( $from['plugin'], [ 'rankmath', 'seopress' ], true ) ) {
				$value = trim( (string) strtok( $value, ',' ) );
			}
			return $value;
		}
		if ( in_array( $to['field'], self::TEXT_FIELDS, true ) ) {
			if ( 'tsf' === $to['plugin'] ) {
				return self::tsf_text( $value, $from['plugin'], $to['field'], $column, $notes, $context );
			}
			return self::convert_variables( $value, $from['plugin'], $to['plugin'], $column, $notes );
		}
		return $value;
	}

	/**
	 * Values of a prepared row that title variables stand for: post title, excerpt and date.
	 *
	 * @param array $item Prepared row.
	 * @return array{title:?string,excerpt:?string,date:?string}
	 */
	private static function row_context( array $item ) {
		$get = static function ( $key ) use ( $item ) {
			return isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) && '' !== trim( (string) $item[ $key ] ) ? wp_strip_all_tags( (string) $item[ $key ] ) : null;
		};
		return [
			'title'   => $get( 'post_title' ),
			'excerpt' => $get( 'post_excerpt' ),
			'date'    => $get( 'post_date' ),
		];
	}

	/**
	 * Separator of The SEO Framework titles (its setting), as text.
	 *
	 * @return string
	 */
	public static function tsf_separator() {
		$sep = '';
		if ( class_exists( '\The_SEO_Framework\Meta\Title' ) && method_exists( '\The_SEO_Framework\Meta\Title', 'get_separator' ) ) {
			$sep = (string) \The_SEO_Framework\Meta\Title::get_separator();
		} elseif ( function_exists( 'the_seo_framework' ) && method_exists( the_seo_framework(), 'get_separator' ) ) {
			$sep = (string) the_seo_framework()->get_separator();
		}
		$sep = trim( html_entity_decode( $sep, ENT_QUOTES, 'UTF-8' ) );
		return '' !== $sep ? $sep : '-';
	}

	/**
	 * A text with title variables for The SEO Framework, which has none. A text made only of
	 * variables is not written (empty value: TSF builds its default title or description); in a
	 * text with words of its own the variables get their values at import time: post title, site
	 * name, tagline, TSF separator, excerpt, post date, current date. "Separator + site name" at
	 * the end or start of a title is dropped: TSF adds the site name to a title itself. Any other
	 * variable is removed. The Jobs Log gets one line per cell that changed.
	 *
	 * @param string $text    Text.
	 * @param string $from    Source plugin.
	 * @param string $field   Receiving field (title, description, og_title...).
	 * @param string $column  Source column (for the log).
	 * @param array  $notes   Log lines, added to.
	 * @param array  $context Values of the row (row_context()).
	 * @return string
	 */
	public static function tsf_text( $text, $from, $field, $column = '', array &$notes = [], array $context = [] ) {
		$text    = (string) $text;
		$pattern = self::variable_patterns()[ $from ] ?? '';
		if ( '' === $text || '' === $pattern || ! preg_match( $pattern, $text ) ) {
			return $text;
		}
		// The meaning of each variable (key of variables()), or null for one TSF cannot fill.
		$table   = self::variables();
		$meaning = static function ( $match ) use ( $table, $from ) {
			$name = strtolower( $match[1] );
			foreach ( $table as $key => $names ) {
				if ( null !== $names[ $from ] && in_array( $name, $names[ $from ], true ) && strlen( $match[0] ) === strlen( self::write_variable( $from, $name ) ) ) {
					return $key;
				}
			}
			return null;
		};

		// Only variables, spaces and punctuation: let TSF build its own value.
		$rest = (string) preg_replace( $pattern, '', $text );
		if ( ! preg_match( '/[\p{L}\p{N}]/u', $rest ) ) {
			$notes[] = sprintf(
				/* translators: 1: column, 2: SEO plugin name. */
				__( 'column "%1$s": the value is a template of variables only, which %2$s does not have. It was not written: %2$s builds its default value.', 'import-export-by-rockstarlab' ),
				$column,
				'The SEO Framework'
			);
			return '';
		}

		$sep = self::tsf_separator();
		if ( 'title' === $field ) {
			// "... %%sep%% %%sitename%%" or "%%sitename%% %%sep%% ...": TSF adds the site name itself.
			$edge = static function ( $text, $tail ) use ( $pattern, $meaning ) {
				$guard = 0;
				while ( $guard++ < 4 ) {
					if ( ! preg_match_all( $pattern, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
						return $text;
					}
					$m     = $tail ? end( $all ) : reset( $all );
					$start = $m[0][1];
					$end   = $start + strlen( $m[0][0] );
					$gap   = $tail ? substr( $text, $end ) : substr( $text, 0, $start );
					$key   = $meaning( [ $m[0][0], $m[1][0] ] );
					if ( '' !== trim( $gap ) || ! in_array( $key, [ 'sitename', 'sep' ], true ) ) {
						return $text;
					}
					$text = $tail ? rtrim( substr( $text, 0, $start ) ) : ltrim( substr( $text, $end ) );
					if ( 'sep' === $key ) {
						return $text;
					}
				}
				return $text;
			};
			$before = $text;
			$text   = $edge( $edge( $text, true ), false );
			if ( $text !== $before ) {
				$notes[] = sprintf(
					/* translators: 1: column, 2: SEO plugin name. */
					__( 'column "%1$s": the site name at the edge of the title was removed: %2$s adds it to every title itself.', 'import-export-by-rockstarlab' ),
					$column,
					'The SEO Framework'
				);
			}
		}

		$date_format = (string) get_option( 'date_format' );
		$values      = [
			'title'        => $context['title'] ?? null,
			'sitename'     => wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ),
			'sitedesc'     => wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' ) ),
			'sep'          => $sep,
			'excerpt'      => $context['excerpt'] ?? null,
			'excerpt_only' => $context['excerpt'] ?? null,
			'date'         => isset( $context['date'] ) && false !== strtotime( $context['date'] ) ? date_i18n( $date_format, strtotime( $context['date'] ) ) : null,
			'currentyear'  => wp_date( 'Y' ),
			'currentmonth' => wp_date( 'F' ),
			'currentday'   => wp_date( 'j' ),
			'currentdate'  => wp_date( $date_format ),
		];
		$filled  = [];
		$removed = [];
		$out     = preg_replace_callback(
			$pattern,
			static function ( $match ) use ( $meaning, $values, &$filled, &$removed ) {
				$key = $meaning( $match );
				if ( null !== $key && isset( $values[ $key ] ) && '' !== (string) $values[ $key ] ) {
					$filled[] = trim( $match[0], '%#' );
					return (string) $values[ $key ];
				}
				$removed[] = trim( $match[0], '%#' );
				return '';
			},
			$text
		);
		$out = is_string( $out ) ? $out : $text;
		// Tidy what removed variables left: double spaces, doubled or hanging separators.
		$q   = preg_quote( $sep, '/' );
		$out = (string) preg_replace( '/\s+/u', ' ', $out );
		$out = (string) preg_replace( '/(' . $q . ')(\s*' . $q . ')+/u', '$1', $out );
		$out = trim( (string) preg_replace( '/^\s*' . $q . '\s*|\s*' . $q . '\s*$/u', '', $out ) );

		if ( $filled ) {
			$notes[] = sprintf(
				/* translators: 1: column, 2: SEO plugin name, 3: list of variable names. */
				__( 'column "%1$s": %2$s has no variables, so these were replaced with their values at import time: %3$s.', 'import-export-by-rockstarlab' ),
				$column,
				'The SEO Framework',
				implode( ', ', array_unique( $filled ) )
			);
		}
		if ( $removed ) {
			$notes[] = sprintf(
				/* translators: 1: column, 2: SEO plugin name, 3: list of variable names. */
				__( 'column "%1$s": these variables have no value for %2$s and were removed: %3$s.', 'import-export-by-rockstarlab' ),
				$column,
				'The SEO Framework',
				implode( ', ', array_unique( $removed ) )
			);
		}
		return $out;
	}

	/**
	 * Regular expression of the title variables of a plugin (match 1: the name).
	 *
	 * @return array<string,string>
	 */
	private static function variable_patterns() {
		return [
			'yoast'    => '/%%([a-z0-9_\-]+)%%/i',
			'seopress' => '/%%([a-z0-9_\-]+)%%/i',
			'rankmath' => '/%([a-z0-9_]+)(?:\([^)%]*\))?%/i',
			'aioseo'   => '/#(' . implode( '|', array_map( 'preg_quote', self::sorted_aioseo_tags() ) ) . ')(?![a-z0-9_])(?:-[a-z0-9_\-]+)?/i',
		];
	}

	/**
	 * Title variables of one plugin written for another. A variable without a counterpart stays
	 * as it is, with a warning.
	 *
	 * @param string $text   Text.
	 * @param string $from   Source plugin.
	 * @param string $to     Receiving plugin.
	 * @param string $column Source column (for the warning).
	 * @param array  $notes  Warnings, added to.
	 * @return string
	 */
	public static function convert_variables( $text, $from, $to, $column = '', array &$notes = [] ) {
		$text = (string) $text;
		if ( '' === $text || 'tsf' === $from || $from === $to ) {
			return $text;
		}
		$patterns = self::variable_patterns();
		if ( ! isset( $patterns[ $from ] ) ) {
			return $text;
		}
		$table   = self::variables();
		$labels  = self::labels();
		$missing = [];
		$out     = preg_replace_callback(
			$patterns[ $from ],
			static function ( $match ) use ( $table, $from, $to, &$missing ) {
				$name = strtolower( $match[1] );
				foreach ( $table as $names ) {
					if ( null !== $names[ $from ] && in_array( $name, $names[ $from ], true ) && strlen( $match[0] ) === strlen( self::write_variable( $from, $name ) ) ) {
						if ( 'tsf' !== $to && null !== $names[ $to ] ) {
							return self::write_variable( $to, $names[ $to ][0] );
						}
						break;
					}
				}
				$missing[] = $match[0];
				return $match[0];
			},
			$text
		);
		foreach ( array_unique( $missing ) as $variable ) {
			$notes[] = sprintf(
				/* translators: 1: column, 2: variable name such as cf_price, 3: SEO plugin name. */
				__( 'column "%1$s": the variable "%2$s" has no counterpart in %3$s and was kept as it is.', 'import-export-by-rockstarlab' ),
				$column,
				// Without its % signs: the Jobs Log strips "%cf", "%da"... as encoded characters.
				trim( $variable, '%#' ),
				$labels[ $to ] ?? $to
			);
		}
		return is_string( $out ) ? $out : $text;
	}

	/**
	 * AIOSEO tags, longest first (so "#post_excerpt_only" is not read as "#post_excerpt").
	 *
	 * @return string[]
	 */
	private static function sorted_aioseo_tags() {
		$tags = self::aioseo_tags();
		usort(
			$tags,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $tags;
	}

	/**
	 * A variable in the syntax of a plugin.
	 *
	 * @param string $plugin Plugin.
	 * @param string $name   Variable name.
	 * @return string
	 */
	private static function write_variable( $plugin, $name ) {
		if ( 'rankmath' === $plugin ) {
			return '%' . $name . '%';
		}
		if ( 'aioseo' === $plugin ) {
			return '#' . $name;
		}
		return '%%' . $name . '%%';
	}

	/**
	 * Noindex and nofollow of a source row: "yes", "no" or "" (the site default).
	 *
	 * @param array  $from  Source plugin and field.
	 * @param string $value Mapped cell.
	 * @param array  $row   Source row.
	 * @return array{noindex:string,nofollow:string}
	 */
	private static function robots_states( array $from, $value, array $row ) {
		$cells = [];
		foreach ( $row as $column => $cell ) {
			$known = is_string( $column ) && is_scalar( $cell ) ? self::identify( $column ) : null;
			if ( $known && $known['plugin'] === $from['plugin'] && in_array( $known['field'], self::ROBOTS_FIELDS, true ) && ! isset( $cells[ $known['field'] ] ) ) {
				$cells[ $known['field'] ] = (string) $cell;
			}
		}
		$cells[ $from['field'] ] = (string) $value;
		if ( 'rankmath' === $from['plugin'] ) {
			$list = self::rank_math_list( $cells['robots'] ?? '' );
			if ( ! $list ) {
				return [
					'noindex'  => '',
					'nofollow' => '',
				];
			}
			$noindex = '';
			if ( in_array( 'noindex', $list, true ) ) {
				$noindex = 'yes';
			} elseif ( in_array( 'index', $list, true ) ) {
				$noindex = 'no';
			}
			return [
				'noindex'  => $noindex,
				'nofollow' => in_array( 'nofollow', $list, true ) ? 'yes' : 'no',
			];
		}
		$out = [];
		foreach ( [ 'noindex', 'nofollow' ] as $flag ) {
			$out[ $flag ] = self::robots_state( $from['plugin'], $flag, $cells[ $flag ] ?? '' );
		}
		return $out;
	}

	/**
	 * State of one robots cell of a plugin.
	 *
	 * @param string $plugin Plugin.
	 * @param string $flag   noindex or nofollow.
	 * @param string $cell   Cell.
	 * @return string yes, no or "".
	 */
	private static function robots_state( $plugin, $flag, $cell ) {
		$cell = strtolower( trim( (string) $cell ) );
		if ( 'yoast' === $plugin ) {
			// Yoast: noindex 1 = noindex, 2 = index, empty/0 = post type default; nofollow 1 / 0.
			if ( '1' === $cell ) {
				return 'yes';
			}
			if ( ( 'noindex' === $flag && '2' === $cell ) || ( 'nofollow' === $flag && '0' === $cell ) ) {
				return 'no';
			}
			return '';
		}
		$value = Seo_Plugin_Fields::robots_value( $cell );
		// SEOPress stores only "on": its "no" is the site setting, not a forced index / follow.
		if ( 'seopress' === $plugin && 'no' === $value ) {
			return '';
		}
		return in_array( $value, [ 'yes', 'no' ], true ) ? $value : '';
	}

	/**
	 * Robots cell in the format of a plugin.
	 *
	 * @param string $plugin Receiving plugin.
	 * @param string $flag   noindex or nofollow.
	 * @param string $state  yes, no or "".
	 * @return string "" keeps the stored value.
	 */
	private static function robots_cell( $plugin, $flag, $state ) {
		if ( '' === $state ) {
			return '';
		}
		if ( 'yoast' === $plugin ) {
			if ( 'yes' === $state ) {
				return '1';
			}
			return 'noindex' === $flag ? '2' : '0';
		}
		return $state;
	}

	/**
	 * Rank Math robots list (JSON) of noindex and nofollow; "" when both use the default.
	 *
	 * @param array $states noindex and nofollow states.
	 * @return string
	 */
	private static function rank_math_robots( array $states ) {
		if ( '' === $states['noindex'] && 'yes' !== $states['nofollow'] ) {
			return '';
		}
		$list = [ 'yes' === $states['noindex'] ? 'noindex' : 'index' ];
		if ( 'yes' === $states['nofollow'] ) {
			$list[] = 'nofollow';
		}
		return (string) wp_json_encode( $list );
	}

	/**
	 * Rank Math robots cell as a list: serialized array, JSON list or comma list.
	 *
	 * @param string $cell Cell.
	 * @return string[]
	 */
	private static function rank_math_list( $cell ) {
		$cell = trim( (string) $cell );
		if ( '' === $cell ) {
			return [];
		}
		if ( is_serialized( $cell ) ) {
			$list = Serialized::maybe( $cell );
		} elseif ( '[' === $cell[0] || '{' === $cell[0] ) {
			$list = json_decode( $cell, true );
		} else {
			$list = explode( ',', $cell );
		}
		$list = is_array( $list ) ? $list : [];
		return array_values( array_filter( array_map( static function ( $v ) { return is_scalar( $v ) ? strtolower( trim( (string) $v ) ) : ''; }, $list ), 'strlen' ) );
	}
}
