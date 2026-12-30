<?php
/**
 * WP Job Manager (free plugin from wordpress.org) job listings in import and export files.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * WP Job Manager keeps the details of a job listing in post meta with private keys
 * (_job_location, _application, _job_expires, _remote_position, _filled...) and the job type and
 * category in its own taxonomies. A field provider (see Field_Provider): columns
 * "wp_job_manager_<field>", shown on the mapping screen under their WP Job Manager labels, so a
 * spreadsheet from HR ("Location", "Apply", "Expires", "Remote") maps without knowing the keys.
 *
 * Import turns the cells into what WP Job Manager stores: yes/no columns into 1 or 0, an expiry
 * date in any common format (and the "Dates in the File" option of the import) into YYYY-MM-DD,
 * the salary unit into its codes (HOUR, MONTH...). A job type must exist on the site (the types
 * are a fixed list the admin keeps): an unknown type is logged with the row and not created.
 * Categories that do not exist yet are created. An application cell that is neither an email
 * address nor a URL is saved, with a warning.
 */
class WP_Job_Manager_Fields extends Field_Provider {

	/** Separator of several names in one cell (categories, job types). */
	const SEPARATOR = '|';

	/** Post type of job listings. */
	const POST_TYPE = 'job_listing';

	/**
	 * "Dates in the File" option of the running import.
	 *
	 * @var string
	 */
	private static $date_order = 'auto';

	/**
	 * Hook the provider.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'rsl_ie_field_providers', [ __CLASS__, 'add_provider' ] );
		add_filter( 'rsl_ie_export_default_fields', [ __CLASS__, 'default_fields' ], 10, 2 );
		add_filter( 'rsl_ie_import_item', [ __CLASS__, 'import_item' ], 10, 2 );
	}

	/**
	 * Filter rsl_ie_field_providers.
	 *
	 * @param array $providers Providers.
	 * @return array
	 */
	public static function add_provider( $providers ) {
		$providers   = is_array( $providers ) ? $providers : [];
		$providers[] = new self();
		return $providers;
	}

	/**
	 * Whether WP Job Manager is active.
	 *
	 * @return bool
	 */
	public static function plugin_active() {
		return defined( 'JOB_MANAGER_VERSION' ) && post_type_exists( self::POST_TYPE );
	}

	/** {@inheritDoc} */
	public function id() {
		return 'wp_job_manager';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'WP Job Manager';
	}

	/** {@inheritDoc} */
	public function is_active() {
		return self::plugin_active();
	}

	/** {@inheritDoc} */
	public function knows_column( $name ) {
		return isset( self::fields()[ $name ] );
	}

	/**
	 * Fields: name => [ label, kind, meta key or taxonomy, type shown on the mapping screen ].
	 *
	 * @return array<string, array>
	 */
	public static function fields() {
		if ( ! self::plugin_active() ) {
			return [];
		}
		$out = [
			'location'        => [ __( 'Location', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_job_location', 'text' ],
			'remote'          => [ __( 'Remote position', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, '_remote_position', 'yes/no' ],
			'application'     => [ __( 'Application email or URL', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_application', 'email/url' ],
			'company_name'    => [ __( 'Company name', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_company_name', 'text' ],
			'company_website' => [ __( 'Company website', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_company_website', 'url' ],
			'company_tagline' => [ __( 'Company tagline', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_company_tagline', 'text' ],
			'salary'          => [ __( 'Salary', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_job_salary', 'text' ],
			'salary_currency' => [ __( 'Salary currency', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_job_salary_currency', 'text' ],
			'salary_unit'     => [ __( 'Salary unit (hour, day, week, month, year)', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, '_job_salary_unit', 'unit' ],
			'expires'         => [ __( 'Listing expiry date', 'import-export-by-rockstarlab' ), self::KIND_TEXT, '_job_expires', 'date' ],
			'filled'          => [ __( 'Position filled', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, '_filled', 'yes/no' ],
			'featured'        => [ __( 'Featured listing', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, '_featured', 'yes/no' ],
		];
		if ( taxonomy_exists( 'job_listing_type' ) ) {
			$out['job_type'] = [ __( 'Job type', 'import-export-by-rockstarlab' ), self::KIND_RELATION, 'job_listing_type', 'terms' ];
		}
		if ( taxonomy_exists( 'job_listing_category' ) ) {
			$out['categories'] = [ __( 'Job categories', 'import-export-by-rockstarlab' ), self::KIND_RELATION, 'job_listing_category', 'terms' ];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function groups( array $target ) {
		if ( self::POST_TYPE !== (string) ( $target['subtype'] ?? '' ) ) {
			return [];
		}
		$fields = [];
		foreach ( self::fields() as $name => $field ) {
			$fields[] = [
				'name'  => $name,
				'label' => $field[0],
				'type'  => $field[3],
				'kind'  => $field[1],
			];
		}
		return $fields ? [
			[
				'id'     => 'job',
				'title'  => __( 'Job listing', 'import-export-by-rockstarlab' ),
				'fields' => $fields,
			],
		] : [];
	}

	/**
	 * Filter rsl_ie_export_default_fields: the job columns in a default export of job listings.
	 *
	 * @param array  $fields    Columns.
	 * @param string $post_type Post type.
	 * @return array
	 */
	public static function default_fields( $fields, $post_type ) {
		if ( self::POST_TYPE !== (string) $post_type || ! self::plugin_active() ) {
			return $fields;
		}
		$prefix = ( new self() )->column_prefix();
		foreach ( array_keys( self::fields() ) as $name ) {
			$fields[] = $prefix . $name;
		}
		return array_values( array_unique( (array) $fields ) );
	}

	/**
	 * Filter rsl_ie_import_item: remember the "Dates in the File" option of the import.
	 *
	 * @param array $item     Row.
	 * @param mixed $importer Importer.
	 * @return array
	 */
	public static function import_item( $item, $importer = null ) {
		if ( is_object( $importer ) && method_exists( $importer, 'date_order' ) ) {
			self::$date_order = (string) $importer->date_order();
		}
		return $item;
	}

	// ── Export ───────────────────────────────────────────────────────────────

	/** {@inheritDoc} */
	public function export_value( array $target, $name ) {
		$fields  = self::fields();
		$post_id = (int) ( $target['id'] ?? 0 );
		if ( ! isset( $fields[ $name ] ) ) {
			return null;
		}
		if ( $post_id < 1 ) {
			return '';
		}
		$key = $fields[ $name ][2];
		if ( self::KIND_RELATION === $fields[ $name ][1] ) {
			$terms = get_the_terms( $post_id, $key );
			return is_array( $terms ) ? implode( ' ' . self::SEPARATOR . ' ', wp_list_pluck( $terms, 'name' ) ) : '';
		}
		$value = get_post_meta( $post_id, $key, true );
		if ( 'yes/no' === $fields[ $name ][3] ) {
			return '' === (string) $value ? '' : ( self::parse_bool( (string) $value ) ? '1' : '0' );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/** {@inheritDoc} Yes/no fields read as the dry run writes the new value, so an unchanged one is not marked. */
	public function dry_run_old( array $target, $name ) {
		$value  = $this->export_value( $target, $name );
		$fields = self::fields();
		if ( isset( $fields[ $name ] ) && 'yes/no' === $fields[ $name ][3] && '' !== (string) $value ) {
			return '1' === $value ? __( 'Yes', 'import-export-by-rockstarlab' ) : __( 'No', 'import-export-by-rockstarlab' );
		}
		return $value;
	}

	// ── Import ───────────────────────────────────────────────────────────────

	/** {@inheritDoc} */
	public function prepare_value( array $target, $name, $cell, $dry_run ) {
		$fields = self::fields();
		if ( ! isset( $fields[ $name ] ) ) {
			/* translators: %s: column name. */
			return new \WP_Error( 'rsl_ie_wpjm_field', sprintf( __( 'WP Job Manager has no field "%s"', 'import-export-by-rockstarlab' ), $name ) );
		}
		$cell = trim( (string) $cell );
		$type = $fields[ $name ][3];
		$out  = [
			'value'    => $cell,
			'display'  => $cell,
			'warnings' => [],
		];
		switch ( $type ) {
			case 'yes/no':
				$bool = self::parse_bool( $cell );
				if ( null === $bool ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_wpjm_bool', sprintf( __( '"%s" is not yes or no', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $bool ? 1 : 0;
				$out['display'] = $bool ? __( 'Yes', 'import-export-by-rockstarlab' ) : __( 'No', 'import-export-by-rockstarlab' );
				break;
			case 'date':
				$date = self::parse_date( $cell );
				if ( '' === $date ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_wpjm_date', sprintf( __( '"%s" is not a date', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $date;
				$out['display'] = $date;
				break;
			case 'unit':
				$unit = self::parse_unit( $cell );
				if ( '' === $unit ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_wpjm_unit', sprintf( __( '"%s" is not a salary unit (hour, day, week, month or year)', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $unit;
				$out['display'] = $unit;
				break;
			case 'email/url':
				if ( is_email( $cell ) ) {
					$out['value'] = sanitize_email( $cell );
				} elseif ( self::is_url( $cell ) ) {
					$out['value'] = esc_url_raw( $cell );
				} else {
					// WP Job Manager would turn the text into a broken link ("http://ask%20at...").
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_wpjm_application', sprintf( __( '"%s" is neither an email address nor a URL, so candidates could not apply', 'import-export-by-rockstarlab' ), $cell ) );
				}
				break;
			case 'url':
				$out['value'] = esc_url_raw( $cell );
				break;
			case 'terms':
				$taxonomy = $fields[ $name ][2];
				$names    = Field_Providers::split_list( str_replace( ',', self::SEPARATOR, $cell ) );
				$ids      = [];
				$missing  = [];
				foreach ( $names as $term_name ) {
					$id = Field_Providers::term_id( $term_name, [ $taxonomy ] );
					if ( $id ) {
						$ids[] = $id;
					} else {
						$missing[] = $term_name;
					}
				}
				if ( 'job_listing_type' === $taxonomy && $missing ) {
					$known             = get_terms(
						[
							'taxonomy'   => $taxonomy,
							'hide_empty' => false,
							'fields'     => 'names',
						]
					);
					$out['warnings'][] = sprintf(
						/* translators: 1: job type names from the file, 2: job types of the site. */
						__( 'no job type "%1$s" on this site (types: %2$s); add it in Job Listings > Job Types or use one of these', 'import-export-by-rockstarlab' ),
						implode( ', ', $missing ),
						is_array( $known ) ? implode( ', ', $known ) : ''
					);
					$missing = [];
					if ( ! $ids ) {
						$out['skip'] = true;
					}
				}
				$out['value']   = [
					'ids'    => $ids,
					'create' => $missing,
				];
				$out['display'] = implode( ', ', array_merge( $ids ? wp_list_pluck( array_map( 'get_term', $ids ), 'name' ) : [], $missing ) );
				break;
			default:
				$out['value'] = sanitize_text_field( $cell );
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function save_value( array $target, $name, $value ) {
		$fields  = self::fields();
		$post_id = (int) ( $target['id'] ?? 0 );
		if ( ! isset( $fields[ $name ] ) || $post_id < 1 ) {
			return true;
		}
		$key = $fields[ $name ][2];
		if ( 'terms' === $fields[ $name ][3] ) {
			$ids = array_map( 'intval', (array) ( $value['ids'] ?? [] ) );
			foreach ( (array) ( $value['create'] ?? [] ) as $term_name ) {
				$made = wp_insert_term( (string) $term_name, $key );
				if ( is_wp_error( $made ) ) {
					return $made;
				}
				$ids[] = (int) $made['term_id'];
			}
			$set = wp_set_object_terms( $post_id, $ids, $key );
			return is_wp_error( $set ) ? $set : true;
		}
		// update_post_meta(), so WP Job Manager's own hooks run (a featured listing moves to the top).
		update_post_meta( $post_id, $key, $value );
		return true;
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Whether a cell is a web address (http or https with a host); the host is not looked up.
	 *
	 * @param string $cell Cell.
	 * @return bool
	 */
	public static function is_url( $cell ) {
		$parts = wp_parse_url( (string) $cell );
		return is_array( $parts ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) && ! empty( $parts['host'] ) && false === strpos( (string) $cell, ' ' );
	}

	/**
	 * Yes or no of a cell.
	 *
	 * @param string $cell Cell.
	 * @return bool|null Null when the cell is neither.
	 */
	public static function parse_bool( $cell ) {
		$cell = mb_strtolower( trim( (string) $cell ) );
		if ( in_array( $cell, [ 'yes', 'y', '1', 'true', 'on', 'x', 'да', 'так' ], true ) ) {
			return true;
		}
		if ( in_array( $cell, [ 'no', 'n', '0', 'false', 'off', '', 'нет', 'ні' ], true ) ) {
			return false;
		}
		return null;
	}

	/**
	 * Expiry date of a cell as YYYY-MM-DD.
	 *
	 * @param string $cell Cell.
	 * @return string '' when the cell is not a date.
	 */
	public static function parse_date( $cell ) {
		$cell = trim( (string) $cell );
		if ( '' === $cell ) {
			return '';
		}
		$cell = \RockStarLab\ImportExport\Model\Import\Post_Importer::normalize_numeric_date( $cell, self::$date_order );
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})/', $cell, $m ) ) {
			return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] ) : '';
		}
		// A day and month that cannot be read either way (31/02/2027) stay as they were above.
		if ( preg_match( '#^\d{1,2}[/.\-]\d{1,2}[/.\-]\d{4}#', $cell ) ) {
			return '';
		}
		$ts = strtotime( $cell );
		return false === $ts ? '' : gmdate( 'Y-m-d', $ts );
	}

	/**
	 * Salary unit code of a cell.
	 *
	 * @param string $cell Cell.
	 * @return string
	 */
	public static function parse_unit( $cell ) {
		$cell = mb_strtolower( trim( (string) $cell ) );
		$map  = [
			'HOUR'  => [ 'hour', 'hourly', 'per hour', 'an hour', 'hr', 'час', 'в час', 'година', 'на годину' ],
			'DAY'   => [ 'day', 'daily', 'per day', 'a day', 'день', 'в день', 'на день' ],
			'WEEK'  => [ 'week', 'weekly', 'per week', 'a week', 'неделя', 'в неделю', 'тиждень', 'на тиждень' ],
			'MONTH' => [ 'month', 'monthly', 'per month', 'a month', 'месяц', 'в месяц', 'місяць', 'на місяць' ],
			'YEAR'  => [ 'year', 'yearly', 'annual', 'per year', 'a year', 'год', 'в год', 'рік', 'на рік' ],
		];
		foreach ( $map as $code => $names ) {
			if ( strtolower( $code ) === $cell || in_array( $cell, $names, true ) ) {
				return $code;
			}
		}
		return '';
	}
}
