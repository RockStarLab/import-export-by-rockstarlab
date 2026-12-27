<?php
/**
 * Relative dates in export date filters ("monday last week", "today -7 days").
 *
 * A filter keeps the words, not a date: the job, its schedule and a settings file store
 * "monday last week", and every run turns it into a date at the moment it runs, in the
 * site time zone (Settings > General), not the server's.
 *
 * A day-precise result (midnight) becomes Y-m-d, the same value the date picker of the
 * export screen sends, so a relative date filters exactly like the calendar date it stands
 * for. An expression with a time ("7 days ago", "now") keeps the time (Y-m-d H:i:s).
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Relative_Date {

	/**
	 * Filter fields that hold dates in the exporters of FREE and PRO.
	 */
	const DATE_FIELDS = [
		'post_date',
		'post_date_gmt',
		'post_modified',
		'post_modified_gmt',
		'comment_date',
		'comment_date_gmt',
		'user_registered',
		'order_date',
		'date_created',
		'date_modified',
		'completed_date',
		'paid_date',
		'date_expires',
		'last_sale_date',
		'last_order_date',
	];

	/**
	 * Whether a filter value is written in words and needs resolving.
	 *
	 * @param mixed $value Filter value.
	 * @return bool
	 */
	public static function is_relative( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		return '' !== $value && ! preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) && (bool) preg_match( '/[a-z]/i', $value );
	}

	/**
	 * Whether a filter row is a date filter whose value is a relative expression.
	 *
	 * @param array $filter Filter row (field, condition, value, optional relative flag).
	 * @return bool
	 */
	public static function applies( array $filter ) {
		$field = isset( $filter['field'] ) && is_string( $filter['field'] ) ? $filter['field'] : '';
		$dated = ! empty( $filter['relative'] ) || in_array( $field, (array) apply_filters( 'rsl_ie_export_date_filter_fields', self::DATE_FIELDS ), true );
		if ( ! $dated || ! isset( $filter['value'] ) || ! is_string( $filter['value'] ) ) {
			return false;
		}
		// A row the wizard marked relative is always checked: a date or readable words, nothing else.
		if ( ! empty( $filter['relative'] ) ) {
			return '' !== trim( $filter['value'] );
		}
		foreach ( self::parts( $filter ) as $part ) {
			if ( self::is_relative( $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve one expression in the site time zone.
	 *
	 * Strict (rows marked relative by the wizard): only a real date (2026-12-07, also 07.12.2026)
	 * or English words PHP can read; anything else (12345, words in another language, 2026-13-45)
	 * is refused instead of being dropped or matching nothing without a word.
	 *
	 * @param string                  $expression Relative expression.
	 * @param \DateTimeImmutable|null $now        Moment to count from (tests); default now.
	 * @param bool                    $strict     Refuse values that are neither a date nor words.
	 * @return string|\WP_Error Y-m-d for a whole day, Y-m-d H:i:s otherwise.
	 */
	public static function resolve( $expression, $now = null, $strict = false ) {
		$expression = trim( (string) $expression );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $expression, $m ) ) {
			return ! $strict || checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $expression : self::error( $expression );
		}
		// Day.month.year, as people in Europe write it, is the same calendar date.
		if ( $strict && preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $expression, $m ) ) {
			return checkdate( (int) $m[2], (int) $m[1], (int) $m[3] ) ? sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] ) : self::error( $expression );
		}
		if ( ! self::is_relative( $expression ) || preg_match( '/[^\x20-\x7E]/', $expression ) ) {
			return $strict ? self::error( $expression ) : $expression;
		}
		$parsed = date_parse( $expression );
		// A time zone in the words ("monday utc", a lone letter is a military zone) would bypass the site's.
		if ( strlen( $expression ) < 3 || ! empty( $parsed['error_count'] ) || ! empty( $parsed['warning_count'] ) || ! empty( $parsed['zone_type'] ) ) {
			return self::error( $expression );
		}
		try {
			$zone = wp_timezone();
			$base = $now instanceof \DateTimeImmutable ? $now->setTimezone( $zone ) : new \DateTimeImmutable( 'now', $zone );
			$date = $base->modify( $expression );
		} catch ( \Exception $e ) {
			return self::error( $expression );
		}
		if ( ! $date instanceof \DateTimeImmutable ) {
			return self::error( $expression );
		}
		// "first day of last month" names a calendar day, but PHP keeps the current time of day, so a
		// monthly export started at 21:00 would lose everything from the 1st before 21:00 (and from the
		// last day after it). Without a time in the words such a day is the whole day, as with "midnight".
		$relative = isset( $parsed['relative'] ) && is_array( $parsed['relative'] ) ? $parsed['relative'] : [];
		if ( false === $parsed['hour'] && ( ! empty( $relative['first_day_of_month'] ) || ! empty( $relative['last_day_of_month'] ) ) ) {
			$date = $date->setTime( 0, 0, 0 );
		}
		return '00:00:00' === $date->format( 'H:i:s' ) ? $date->format( 'Y-m-d' ) : $date->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Resolve the relative date filters of export options; other filters are kept.
	 *
	 * @param array                   $options Export options with "filters".
	 * @param \DateTimeImmutable|null $now     Moment to count from (tests).
	 * @return array|\WP_Error Options with dates, or the first unreadable expression.
	 */
	public static function resolve_filters( array $options, $now = null ) {
		if ( empty( $options['filters'] ) || ! is_array( $options['filters'] ) ) {
			return $options;
		}
		foreach ( $options['filters'] as $i => $filter ) {
			if ( ! is_array( $filter ) || ! self::applies( $filter ) ) {
				continue;
			}
			$values = [];
			foreach ( self::parts( $filter ) as $part ) {
				$value = self::resolve( $part, $now, ! empty( $filter['relative'] ) );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				$values[] = $value;
			}
			$options['filters'][ $i ]['value'] = implode( ',', $values );
		}
		return $options;
	}

	/**
	 * Check the relative date filters without changing them.
	 *
	 * @param array $filters Filter rows.
	 * @return true|\WP_Error
	 */
	public static function validate( array $filters ) {
		$result = self::resolve_filters( [ 'filters' => $filters ] );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * The values of a filter: two for "between", one otherwise.
	 *
	 * @param array $filter Filter row.
	 * @return string[]
	 */
	private static function parts( array $filter ) {
		$value = (string) $filter['value'];
		if ( 'between' === ( $filter['condition'] ?? '' ) && false !== strpos( $value, ',' ) ) {
			return array_map( 'trim', explode( ',', $value, 2 ) );
		}
		return [ trim( $value ) ];
	}

	/**
	 * Error for an expression PHP cannot read.
	 *
	 * @param string $expression Expression.
	 * @return \WP_Error
	 */
	private static function error( $expression ) {
		return new \WP_Error(
			'rsl_ie_invalid_relative_date',
			sprintf(
				/* translators: %s: date expression the user typed. */
				__( 'The date "%s" is not understood. Use a date such as 2026-12-07 or English words such as "today", "yesterday", "monday last week", "first day of last month" or "today -7 days".', 'import-export-by-rockstarlab' ),
				$expression
			),
			[ 'status' => 400 ]
		);
	}
}
