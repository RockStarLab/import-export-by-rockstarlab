<?php
/**
 * Form entries from Gravity Forms, Contact Form 7 (Flamingo) and Fluent Forms as an export source.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Reads entries of one form. Columns: entry_id, date_created (site time), status
 * (active, spam or trash), the form fields under their labels, then source_url,
 * ip, user_agent and user. Only entries are read; nothing is written.
 */
class Form_Entries_Service {
	const SOURCES        = [ 'gravityforms', 'flamingo', 'fluentform', 'ninjaforms', 'formidable', 'forminator', 'everestforms', 'givewp' ];
	/** GiveWP donation columns: label => donation meta key (form order). */
	const GIVE_FIELDS    = [
		'First name'      => '_give_donor_billing_first_name',
		'Last name'       => '_give_donor_billing_last_name',
		'Email'           => '_give_payment_donor_email',
		'Amount'          => '_give_payment_total',
		'Currency'        => '_give_payment_currency',
		'Donation form'   => '_give_payment_form_title',
		'Donor ID'        => '_give_payment_donor_id',
		'Payment gateway' => '_give_payment_gateway',
		'Transaction ID'  => '_give_payment_transaction_id',
		'Mode'            => '_give_payment_mode',
		'Anonymous'       => '_give_anonymous_donation',
		'Company'         => '_give_donation_company',
		'Phone'           => '_give_payment_donor_phone',
		'Address'         => '_give_donor_billing_address1',
		'Address 2'       => '_give_donor_billing_address2',
		'City'            => '_give_donor_billing_city',
		'State'           => '_give_donor_billing_state',
		'Postcode'        => '_give_donor_billing_zip',
		'Country'         => '_give_donor_billing_country',
		'Comment'         => '_give_donation_comment',
	];
	/** GiveWP donation post status => status in the file. */
	const GIVE_STATE     = [
		'publish'           => 'complete',
		'pending'           => 'pending',
		'processing'        => 'processing',
		'refunded'          => 'refunded',
		'failed'            => 'failed',
		'cancelled'         => 'cancelled',
		'abandoned'         => 'abandoned',
		'revoked'           => 'revoked',
		'preapproval'       => 'preapproval',
		'give_subscription' => 'renewal',
	];
	const SKIP_FMT_TYPES = [ 'html', 'section', 'page-break', 'captcha', 'stripe', 'stripe-ocs', 'paypal', 'password' ];
	const SKIP_EVF_TYPES = [ 'html', 'title', 'captcha', 'recaptcha', 'divider', 'reset', 'private-note', 'credit-card', 'authorize-net' ];
	const SKIP_FM_TYPES  = [ 'submit', 'html', 'divider', 'end_divider', 'break', 'captcha', 'summary', 'form' ];
	const SKIP_NF_TYPES  = [ 'submit', 'html', 'hr', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'note', 'spam', 'confirm', 'unknown' ];
	/** Ninja Forms submission post status per export status (Ninja Forms has no spam status). */
	const NF_STATE       = [
		'active' => [ 'publish' ],
		'spam'   => [],
		'trash'  => [ 'trash' ],
	];
	const SKIP_FF_TYPES  = [ 'custom_html', 'section_break', 'recaptcha', 'hcaptcha', 'turnstile', 'shortcode', 'action_hook', 'form_step', 'custom_submit_button', 'cpt_selection' ];
	/** Fluent Forms submission status => export status (read and unread entries are both active). */
	const FF_STATE       = [
		'active' => [ 'unread', 'read' ],
		'spam'   => [ 'spam' ],
		'trash'  => [ 'trashed' ],
	];
	const STATUSES       = [ 'active', 'spam', 'trash' ];
	const BASE_START     = [ 'entry_id', 'date_created', 'status' ];
	const BASE_END       = [ 'source_url', 'ip', 'user_agent', 'user' ];
	const SKIP_GF_TYPES  = [ 'html', 'section', 'page', 'captcha', 'turnstile' ];
	const FLAMINGO_TYPE  = 'flamingo_inbound';
	const FLAMINGO_TAX   = 'flamingo_inbound_channel';
	const FLAMINGO_STATE = array(
		'active' => 'publish',
		'spam'   => 'flamingo-spam',
		'trash'  => 'trash',
	);

	/**
	 * Dispatch an ability.
	 *
	 * @param string $name  Ability suffix.
	 * @param array  $input Input.
	 * @return array|\WP_Error
	 */
	public function execute( $name, array $input = array() ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		if ( 'form-entry-forms' === $name ) {
			return array(
				'sources' => array_keys( self::available_sources() ),
				'forms'   => $this->forms(),
			);
		}
		if ( 'form-entry-fields' === $name ) {
			$source = (string) ( $input['form_source'] ?? '' );
			$id     = (int) ( $input['form_id'] ?? 0 );
			$fields = $this->fields( $source, $id );
			if ( is_wp_error( $fields ) ) {
				return $fields;
			}
			$out = array();
			foreach ( $fields as $name_key => $label ) {
				$out[] = array(
					'name'  => (string) $name_key,
					'label' => (string) $label,
				);
			}
			return array(
				'fields'         => $out,
				'default_fields' => $this->default_fields( $source, $id ),
			);
		}
		return $this->error( 'operation', __( 'Unknown operation.', 'import-export-by-rockstarlab' ) );
	}

	/**
	 * Installed form plugins this site can export from.
	 *
	 * @return array source => label
	 */
	public static function available_sources() {
		$out = array();
		if ( class_exists( 'GFAPI' ) ) {
			$out['gravityforms'] = 'Gravity Forms';
		}
		if ( class_exists( 'Flamingo_Inbound_Message' ) && taxonomy_exists( self::FLAMINGO_TAX ) ) {
			$out['flamingo'] = 'Contact Form 7 (Flamingo)';
		}
		if ( defined( 'FLUENTFORM_VERSION' ) && self::ff_table_exists() ) {
			$out['fluentform'] = 'Fluent Forms';
		}
		if ( function_exists( 'Ninja_Forms' ) && post_type_exists( 'nf_sub' ) ) {
			$out['ninjaforms'] = 'Ninja Forms';
		}
		if ( class_exists( 'FrmEntry' ) && self::fm_table_exists() ) {
			$out['formidable'] = 'Formidable Forms';
		}
		if ( class_exists( 'Forminator_API' ) && post_type_exists( 'forminator_forms' ) && self::fmt_table_exists() ) {
			$out['forminator'] = 'Forminator';
		}
		if ( function_exists( 'evf' ) && post_type_exists( 'everest_form' ) && self::evf_table_exists() ) {
			$out['everestforms'] = 'Everest Forms';
		}
		if ( defined( 'GIVE_VERSION' ) && post_type_exists( 'give_forms' ) && self::give_table_exists() ) {
			$out['givewp'] = 'GiveWP';
		}
		return $out;
	}

	/**
	 * Forms with their number of entries (all statuses but trash).
	 *
	 * @return array
	 */
	public function forms() {
		$out = array();
		if ( class_exists( 'GFAPI' ) ) {
			foreach ( (array) \GFAPI::get_forms( null, false, 'title' ) as $form ) {
				$out[] = array(
					'source'  => 'gravityforms',
					'form_id' => (int) $form['id'],
					'title'   => (string) $form['title'],
					'active'  => ! empty( $form['is_active'] ),
					'entries' => (int) \GFAPI::count_entries( (int) $form['id'], array( 'status' => 'active' ) ),
				);
			}
		}
		if ( isset( self::available_sources()['flamingo'] ) ) {
			$parent = get_term_by( 'slug', 'contact-form-7', self::FLAMINGO_TAX );
			$terms  = get_terms(
				array(
					'taxonomy'   => self::FLAMINGO_TAX,
					'hide_empty' => false,
				)
			);
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				if ( $parent && (int) $term->term_id === (int) $parent->term_id ) {
					continue; // The "Contact Form 7" group itself is not a form.
				}
				$out[] = array(
					'source'  => 'flamingo',
					'form_id' => (int) $term->term_id,
					'title'   => (string) $term->name,
					'active'  => true,
					'entries' => $this->flamingo_count( (int) $term->term_id, array( 'status' => 'active' ) ),
				);
			}
		}
		if ( isset( self::available_sources()['fluentform'] ) ) {
			global $wpdb;
			$forms = $wpdb->get_results( "SELECT id, title, status FROM {$wpdb->prefix}fluentform_forms ORDER BY title ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fluent Forms table, no input.
			foreach ( (array) $forms as $form ) {
				$out[] = [
					'source'  => 'fluentform',
					'form_id' => (int) $form['id'],
					'title'   => (string) $form['title'],
					'active'  => 'published' === (string) $form['status'],
					'entries' => $this->ff_count( (int) $form['id'], [ 'status' => 'active' ] ),
				];
			}
		}
		if ( isset( self::available_sources()['ninjaforms'] ) ) {
			foreach ( (array) \Ninja_Forms()->form()->get_forms() as $form ) {
				$out[] = [
					'source'  => 'ninjaforms',
					'form_id' => (int) $form->get_id(),
					'title'   => (string) $form->get_setting( 'title' ),
					'active'  => true,
					'entries' => $this->nf_count( (int) $form->get_id(), [ 'status' => 'active' ] ),
				];
			}
		}
		if ( isset( self::available_sources()['formidable'] ) ) {
			global $wpdb;
			$forms = $wpdb->get_results( "SELECT id, name, status FROM {$wpdb->prefix}frm_forms WHERE is_template = 0 AND ( parent_form_id = 0 OR parent_form_id IS NULL ) AND status <> 'trash' ORDER BY name ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Formidable table, no input.
			foreach ( (array) $forms as $form ) {
				$out[] = [
					'source'  => 'formidable',
					'form_id' => (int) $form['id'],
					'title'   => (string) $form['name'],
					'active'  => 'published' === (string) $form['status'],
					'entries' => $this->fm_count( (int) $form['id'], [ 'status' => 'active' ] ),
				];
			}
		}
		if ( isset( self::available_sources()['forminator'] ) ) {
			$forms = get_posts(
				[
					'post_type'      => 'forminator_forms',
					'post_status'    => [ 'publish', 'draft', 'private' ],
					'posts_per_page' => 500,
					'orderby'        => 'title',
					'order'          => 'ASC',
				]
			);
			foreach ( $forms as $form ) {
				// Forminator keeps the form name in its settings; post_title holds a slug.
				$meta   = get_post_meta( $form->ID, 'forminator_form_meta', true );
				$name   = is_array( $meta ) ? (string) ( $meta['settings']['formName'] ?? '' ) : '';
				$out[] = [
					'source'  => 'forminator',
					'form_id' => (int) $form->ID,
					'title'   => '' !== $name ? $name : (string) $form->post_title,
					'active'  => 'publish' === $form->post_status,
					'entries' => $this->fmt_count( (int) $form->ID, [ 'status' => 'active' ] ),
				];
			}
		}
		if ( isset( self::available_sources()['everestforms'] ) ) {
			$forms = get_posts(
				[
					'post_type'      => 'everest_form',
					'post_status'    => [ 'publish', 'draft', 'private' ],
					'posts_per_page' => 500,
					'orderby'        => 'title',
					'order'          => 'ASC',
				]
			);
			foreach ( $forms as $form ) {
				$out[] = [
					'source'  => 'everestforms',
					'form_id' => (int) $form->ID,
					'title'   => (string) $form->post_title,
					'active'  => 'publish' === $form->post_status,
					'entries' => $this->evf_count( (int) $form->ID, [ 'status' => 'active' ] ),
				];
			}
		}
		if ( isset( self::available_sources()['givewp'] ) ) {
			$forms = get_posts(
				[
					'post_type'      => 'give_forms',
					'post_status'    => [ 'publish', 'draft', 'private' ],
					'posts_per_page' => 500,
					'orderby'        => 'title',
					'order'          => 'ASC',
				]
			);
			foreach ( $forms as $form ) {
				$out[] = [
					'source'  => 'givewp',
					'form_id' => (int) $form->ID,
					'title'   => (string) $form->post_title,
					'active'  => 'publish' === $form->post_status,
					'entries' => $this->give_count( (int) $form->ID, [ 'status' => 'active' ] ),
				];
			}
		}
		return $out;
	}

	/**
	 * Columns of a form: key => label. Form field keys are their labels, so the
	 * file reads like the form.
	 *
	 * @param string $source  gravityforms|flamingo|fluentform.
	 * @param int    $form_id Form ID or Flamingo channel term ID.
	 * @return array|\WP_Error
	 */
	public function fields( $source, $form_id ) {
		$map = $this->field_map( $source, $form_id );
		if ( is_wp_error( $map ) ) {
			return $map;
		}
		$labels = self::base_labels( $source );
		$out    = array();
		foreach ( $labels as $key => $label ) {
			if ( in_array( $key, self::BASE_END, true ) ) {
				foreach ( $map as $column => $unused ) {
					$out[ $column ] = $column;
				}
				$map = array();
			}
			$out[ $key ] = $label;
		}
		return $out;
	}

	/**
	 * Headers of the entry columns that are not form fields.
	 *
	 * @param string $source Source.
	 * @return array key => label
	 */
	private static function base_labels( $source ) {
		$labels = array(
			'entry_id'     => __( 'Entry ID', 'import-export-by-rockstarlab' ),
			'date_created' => __( 'Date', 'import-export-by-rockstarlab' ),
			'status'       => __( 'Status', 'import-export-by-rockstarlab' ),
			'source_url'   => __( 'Page URL', 'import-export-by-rockstarlab' ),
			'ip'           => __( 'IP address', 'import-export-by-rockstarlab' ),
			'user_agent'   => __( 'Browser (user agent)', 'import-export-by-rockstarlab' ),
			'user'         => __( 'WordPress user', 'import-export-by-rockstarlab' ),
		];
		if ( 'givewp' === $source ) {
			// GiveWP keeps no page URL or browser for a donation.
			$labels['entry_id'] = __( 'Donation ID', 'import-export-by-rockstarlab' );
			unset( $labels['source_url'], $labels['user_agent'] );
		}
		if ( 'flamingo' === $source ) {
			$labels = array_slice( $labels, 0, 3, true ) + array(
				'subject'    => __( 'Subject', 'import-export-by-rockstarlab' ),
				'from_name'  => __( 'From name', 'import-export-by-rockstarlab' ),
				'from_email' => __( 'From email', 'import-export-by-rockstarlab' ),
			) + array_slice( $labels, 3, null, true );
		}
		return $labels;
	}

	/**
	 * Columns exported when none are chosen: everything except IP, browser and user
	 * (and the page URL for Ninja Forms, which does not store it).
	 *
	 * @param string $source  Source.
	 * @param int    $form_id Form.
	 * @return array|\WP_Error
	 */
	public function default_fields( $source, $form_id ) {
		$fields = $this->fields( $source, $form_id );
		// Ninja Forms keeps no page URL, so the column would always be empty.
		$skip = in_array( $source, [ 'ninjaforms', 'forminator', 'givewp' ], true ) ? [ 'source_url', 'ip', 'user_agent', 'user' ] : [ 'ip', 'user_agent', 'user' ];
		return is_wp_error( $fields ) ? $fields : array_values( array_diff( array_keys( $fields ), $skip ) );
	}

	/**
	 * Number of entries matching the filters.
	 *
	 * @param string $source  Source.
	 * @param int    $form_id Form.
	 * @param array  $filters Export filters.
	 * @return int|\WP_Error
	 */
	public function count( $source, $form_id, array $filters = array() ) {
		$query = $this->query( $source, $form_id, $filters );
		if ( is_wp_error( $query ) ) {
			return $query;
		}
		if ( 'gravityforms' === $source ) {
			return (int) \GFAPI::count_entries( (int) $form_id, $query );
		}
		if ( 'fluentform' === $source ) {
			return $this->ff_count( (int) $form_id, $query );
		}
		if ( 'ninjaforms' === $source ) {
			return $this->nf_count( (int) $form_id, $query );
		}
		if ( 'formidable' === $source ) {
			return $this->fm_count( (int) $form_id, $query );
		}
		if ( 'forminator' === $source ) {
			return $this->fmt_count( (int) $form_id, $query );
		}
		if ( 'everestforms' === $source ) {
			return $this->evf_count( (int) $form_id, $query );
		}
		if ( 'givewp' === $source ) {
			return $this->give_count( (int) $form_id, $query );
		}
		return $this->flamingo_count( (int) $form_id, $query );
	}

	/**
	 * Entries as rows, oldest first.
	 *
	 * @param string $source  Source.
	 * @param int    $form_id Form.
	 * @param array  $filters Filters.
	 * @param int    $offset  Offset.
	 * @param int    $limit   Limit (-1 = all, capped at 5000).
	 * @return array|\WP_Error
	 */
	public function rows( $source, $form_id, array $filters, $offset, $limit ) {
		$query = $this->query( $source, $form_id, $filters );
		if ( is_wp_error( $query ) ) {
			return $query;
		}
		$limit = $limit > 0 ? min( 5000, (int) $limit ) : 5000;
		$map   = $this->field_map( $source, $form_id );
		if ( is_wp_error( $map ) ) {
			return $map;
		}
		if ( 'fluentform' === $source ) {
			return $this->ff_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
		}
		if ( 'ninjaforms' === $source ) {
			return $this->nf_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
		}
		if ( 'formidable' === $source ) {
			return $this->fm_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
		}
		if ( 'forminator' === $source ) {
			return $this->fmt_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
		}
		if ( 'everestforms' === $source ) {
			return $this->evf_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
		}
		if ( 'givewp' === $source ) {
			return $this->give_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
		}
		return 'gravityforms' === $source ? $this->gf_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit ) : $this->flamingo_rows( (int) $form_id, $query, $map, max( 0, (int) $offset ), $limit );
	}

	/**
	 * Check a source and form before use.
	 *
	 * @param string $source  Source.
	 * @param int    $form_id Form.
	 * @return true|\WP_Error
	 */
	public function check_form( $source, $form_id ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		if ( ! isset( self::available_sources()[ $source ] ) ) {
			return $this->error( 'form_source_unavailable', __( 'Choose Gravity Forms, Contact Form 7 (Flamingo), Fluent Forms, Ninja Forms, Formidable Forms, Forminator, Everest Forms or GiveWP; the plugin must be active.', 'import-export-by-rockstarlab' ) );
		}
		if ( 'gravityforms' === $source ) {
			$form = \GFAPI::get_form( (int) $form_id );
			return $form ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'fluentform' === $source ) {
			return null !== self::ff_form( (int) $form_id ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'ninjaforms' === $source ) {
			return self::nf_form_exists( (int) $form_id ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'formidable' === $source ) {
			return self::fm_inputs( (int) $form_id, true ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'forminator' === $source ) {
			return 'forminator_forms' === get_post_type( (int) $form_id ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'everestforms' === $source ) {
			return 'everest_form' === get_post_type( (int) $form_id ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'givewp' === $source ) {
			return 'give_forms' === get_post_type( (int) $form_id ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
		}
		$term = get_term( (int) $form_id, self::FLAMINGO_TAX );
		return $term && ! is_wp_error( $term ) ? true : $this->error( 'form_not_found', __( 'Form not found.', 'import-export-by-rockstarlab' ), 404 );
	}

	/**
	 * Form field columns: column => gravity field ID or Flamingo field name.
	 *
	 * @param string $source  Source.
	 * @param int    $form_id Form.
	 * @return array|\WP_Error
	 */
	private function field_map( $source, $form_id ) {
		$check = $this->check_form( $source, $form_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// Column headers of the entry columns are taken too: a form field labelled "Date" must not
		// share the header of the entry date.
		$lower = static function ( $s ) { return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s ); };
		// Subject and From are entry columns of Flamingo only; a field named Subject in another form keeps its name.
		$taken = array_map( $lower, array_merge( self::BASE_START, self::BASE_END, 'flamingo' === $source ? [ 'subject', 'from_name', 'from_email' ] : [], array_values( self::base_labels( $source ) ) ) );
		$out   = [];
		$add   = static function ( $label, $ref ) use ( &$out, $taken, $lower ) {
			$label = trim( wp_strip_all_tags( (string) $label ) );
			$label = '' === $label ? 'Field ' . $ref : $label;
			$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 80 ) : substr( $label, 0, 80 );
			$key   = $label;
			for ( $n = 2; isset( $out[ $key ] ) || in_array( $lower( $key ), $taken, true ); $n++ ) {
				$key = $label . ' (' . $n . ')';
			}
			$out[ $key ] = $ref;
		};
		if ( 'gravityforms' === $source ) {
			$form = \GFAPI::get_form( (int) $form_id );
			foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
				if ( ! is_object( $field ) || in_array( $field->type, self::SKIP_GF_TYPES, true ) ) {
					continue;
				}
				$add( ! empty( $field->adminLabel ) ? $field->adminLabel : $field->label, (string) $field->id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Gravity Forms property.
			}
			return $out;
		}
		if ( 'fluentform' === $source ) {
			$form   = self::ff_form( (int) $form_id );
			$fields = json_decode( (string) ( $form['form_fields'] ?? '' ), true );
			foreach ( self::ff_inputs( is_array( $fields ) ? (array) ( $fields['fields'] ?? [] ) : [] ) as $name => $label ) {
				$add( $label, $name );
			}
			return $out;
		}
		if ( 'ninjaforms' === $source ) {
			foreach ( self::nf_inputs( (int) $form_id ) as $field_id => $label ) {
				$add( $label, (string) $field_id );
			}
			return $out;
		}
		if ( 'formidable' === $source ) {
			foreach ( self::fm_inputs( (int) $form_id ) as $field_id => $label ) {
				$add( $label, (string) $field_id );
			}
			return $out;
		}
		if ( 'forminator' === $source ) {
			foreach ( self::fmt_inputs( (int) $form_id ) as $element_id => $field ) {
				$add( $field['label'], (string) $element_id );
			}
			return $out;
		}
		if ( 'everestforms' === $source ) {
			foreach ( self::evf_inputs( (int) $form_id ) as $meta_key => $field ) {
				$add( $field['label'], (string) $meta_key );
			}
			return $out;
		}
		if ( 'givewp' === $source ) {
			foreach ( self::GIVE_FIELDS as $label => $meta_key ) {
				$add( $label, $meta_key );
			}
			return $out;
		}
		// Flamingo keeps no form definition: collect field names from recent messages.
		$ids   = get_posts(
			array(
				'post_type'      => self::FLAMINGO_TYPE,
				'post_status'    => array_values( self::FLAMINGO_STATE ),
				'tax_query'      => array( $this->channel_query( $form_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- One channel.
				'posts_per_page' => 200,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		$names = array();
		foreach ( array_reverse( $ids ) as $id ) {
			$fields = get_post_meta( $id, '_fields', true );
			foreach ( is_array( $fields ) ? array_keys( $fields ) : array() as $name ) {
				$names[ (string) $name ] = true;
			}
		}
		foreach ( array_keys( $names ) as $name ) {
			$add( $name, $name );
		}
		return $out;
	}

	/**
	 * Turn export filters into a Gravity Forms search or Flamingo query description.
	 *
	 * @param string $source  Source.
	 * @param int    $form_id Form.
	 * @param array  $filters Filters (field, condition, value).
	 * @return array|\WP_Error ['status' => ..., 'from' => ..., 'to' => ..., 'ids' => [...], 'fields' => [...]]
	 */
	private function query( $source, $form_id, array $filters ) {
		$map = $this->field_map( $source, $form_id );
		if ( is_wp_error( $map ) ) {
			return $map;
		}
		$q = array(
			'status' => 'active',
			'from'   => '',
			'to'     => '',
			'ids'    => array(),
			'fields' => array(),
		);
		foreach ( $filters as $filter ) {
			if ( ! is_array( $filter ) || ! isset( $filter['field'], $filter['condition'] ) ) {
				continue;
			}
			$field = (string) $filter['field'];
			$cond  = (string) $filter['condition'];
			$value = $filter['value'] ?? '';
			$value = is_array( $value ) ? implode( ',', array_map( 'strval', $value ) ) : (string) $value;
			if ( 'status' === $field && 'givewp' === $source ) {
				$values = array_values( array_filter( array_map( 'trim', explode( ',', strtolower( $value ) ) ) ) );
				$known  = array_values( self::GIVE_STATE );
				if ( ! in_array( $cond, [ 'equals', 'in' ], true ) || ! $values || array_diff( $values, $known ) ) {
					/* translators: %s: comma-separated list of donation statuses. */
					return $this->error( 'form_status_filter', sprintf( __( 'Filter Status by one or more of: %s.', 'import-export-by-rockstarlab' ), implode( ', ', $known ) ) );
				}
				$q['status'] = $values;
			} elseif ( 'status' === $field ) {
				$values = array_values( array_filter( array_map( 'trim', explode( ',', strtolower( $value ) ) ) ) );
				if ( ! in_array( $cond, array( 'equals', 'in' ), true ) || 1 !== count( $values ) || ! in_array( $values[0], self::STATUSES, true ) ) {
					return $this->error( 'form_status_filter', __( 'Filter Status by one value: active, spam or trash.', 'import-export-by-rockstarlab' ) );
				}
				$q['status'] = $values[0];
			} elseif ( 'date_created' === $field ) {
				$range = $this->date_range( $cond, $value );
				if ( is_wp_error( $range ) ) {
					return $range;
				}
				$q['from'] = max( $q['from'], $range[0] );
				$q['to']   = '' === $q['to'] ? $range[1] : ( '' === $range[1] ? $q['to'] : min( $q['to'], $range[1] ) );
			} elseif ( 'entry_id' === $field ) {
				if ( ! in_array( $cond, array( 'equals', 'in' ), true ) ) {
					return $this->error( 'form_id_filter', __( 'Filter Entry ID with "equals" or "in".', 'import-export-by-rockstarlab' ) );
				}
				$q['ids'] = array_values( array_filter( array_map( 'absint', explode( ',', $value ) ) ) );
				if ( ! $q['ids'] ) {
					$q['ids'] = array( 0 );
				}
			} elseif ( isset( $map[ $field ] ) || ( 'flamingo' === $source && in_array( $field, array( 'subject', 'from_name', 'from_email' ), true ) ) ) {
				if ( ! in_array( $cond, array( 'equals', 'not_equals', 'contains', 'not_contains' ), true ) ) {
					return $this->error( 'form_field_filter', __( 'Filter form fields with equals, not equals, contains or does not contain.', 'import-export-by-rockstarlab' ) );
				}
				$q['fields'][] = array(
					'ref'       => $map[ $field ] ?? $field,
					'condition' => $cond,
					'value'     => $value,
				);
			} else {
				/* translators: %s: column name. */
				return $this->error( 'form_filter_field', sprintf( __( 'This form cannot be filtered by "%s".', 'import-export-by-rockstarlab' ), $field ) );
			}
		}
		if ( in_array( $source, [ 'flamingo', 'fluentform', 'ninjaforms', 'formidable', 'forminator', 'everestforms', 'givewp' ], true ) ) {
			return $q;
		}
		$search = array( 'status' => $q['status'] );
		if ( '' !== $q['from'] ) {
			$search['start_date'] = $q['from'];
		}
		if ( '' !== $q['to'] ) {
			$search['end_date'] = $q['to'];
		}
		$ops           = array(
			'equals'       => 'is',
			'not_equals'   => 'isnot',
			'contains'     => 'contains',
			'not_contains' => 'not contains',
		);
		$field_filters = array();
		if ( $q['ids'] ) {
			$field_filters[] = array(
				'key'      => 'id',
				'operator' => 'in',
				'value'    => $q['ids'],
			);
		}
		foreach ( $q['fields'] as $f ) {
			$field_filters[] = array(
				'key'      => $f['ref'],
				'operator' => $ops[ $f['condition'] ],
				'value'    => $f['value'],
			);
		}
		if ( $field_filters ) {
			$field_filters['mode']   = 'all';
			$search['field_filters'] = $field_filters;
		}
		return $search;
	}

	/**
	 * Date filter to a local "from"/"to" pair (Y-m-d H:i:s, inclusive).
	 *
	 * @param string $cond  Condition.
	 * @param string $value Value: a date, or "from,to" for between.
	 * @return array|\WP_Error
	 */
	private function date_range( $cond, $value ) {
		$parse = static function ( $v, $end ) {
			$v = trim( (string) $v );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
				return $v . ( $end ? ' 23:59:59' : ' 00:00:00' );
			}
			return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v ) ? ( 16 === strlen( $v ) ? $v . ':00' : $v ) : null;
		};
		$parts = array_map( 'trim', explode( ',', $value ) );
		switch ( $cond ) {
			case 'equals':
				$from = $parse( $parts[0], false );
				$to   = $parse( $parts[0], true );
				break;
			case 'greater':
				$end = $parse( $parts[0], true );
				// One second after, so "greater than 2026-10-05" starts on 2026-10-06.
				$from = null === $end ? null : gmdate( 'Y-m-d H:i:s', strtotime( $end . ' UTC' ) + 1 );
				$to   = '';
				break;
			case 'equals_or_greater':
				$from = $parse( $parts[0], false );
				$to   = '';
				break;
			case 'less':
				$from  = '';
				$start = $parse( $parts[0], false );
				// One second before, so "less than 2026-10-01" ends at 2026-09-30 23:59:59.
				$to = null === $start ? null : gmdate( 'Y-m-d H:i:s', strtotime( $start . ' UTC' ) - 1 );
				break;
			case 'equals_or_less':
				$from = '';
				$to   = $parse( $parts[0], true );
				break;
			case 'between':
				$from = $parse( $parts[0], false );
				$to   = $parse( $parts[1] ?? '', true );
				break;
			default:
				$from = null;
				$to   = null;
		}
		if ( null === $from || null === $to ) {
			return $this->error( 'form_date_filter', __( 'Filter Date with a date like 2026-10-01 (between takes two dates separated by a comma).', 'import-export-by-rockstarlab' ) );
		}
		return array( $from, $to );
	}

	/**
	 * Gravity Forms rows.
	 *
	 * @param int   $form_id Form.
	 * @param array $search  Search criteria.
	 * @param array $map     Column => field ID.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function gf_rows( $form_id, array $search, array $map, $offset, $limit ) {
		$form    = \GFAPI::get_form( $form_id );
		$entries = \GFAPI::get_entries(
			$form_id,
			$search,
			array(
				'key'       => 'id',
				'direction' => 'ASC',
			),
			array(
				'offset'    => $offset,
				'page_size' => $limit,
			)
		);
		$rows    = array();
		foreach ( is_wp_error( $entries ) ? array() : $entries as $entry ) {
			$row = array(
				'entry_id'     => (int) $entry['id'],
				'date_created' => get_date_from_gmt( (string) $entry['date_created'], 'Y-m-d H:i:s' ),
				'status'       => (string) $entry['status'],
			);
			foreach ( $map as $column => $field_id ) {
				$field          = \GFAPI::get_field( $form, $field_id );
				$row[ $column ] = $field ? $this->text( $field->get_value_export( $entry, (string) $field_id, false, true ) ) : '';
			}
			$user   = ! empty( $entry['created_by'] ) ? get_userdata( (int) $entry['created_by'] ) : false;
			$row   += array(
				'source_url' => (string) ( $entry['source_url'] ?? '' ),
				'ip'         => (string) ( $entry['ip'] ?? '' ),
				'user_agent' => (string) ( $entry['user_agent'] ?? '' ),
				'user'       => $user ? $user->user_login : '',
			);
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Flamingo messages as rows.
	 *
	 * @param int   $term_id Channel.
	 * @param array $q       Query description.
	 * @param array $map     Column => field name.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function flamingo_rows( $term_id, array $q, array $map, $offset, $limit ) {
		$args  = $this->flamingo_args( $term_id, $q ) + array(
			'posts_per_page' => $limit,
			'offset'         => $offset,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		$posts = get_posts( $args );
		$state = array_flip( self::FLAMINGO_STATE );
		$rows  = array();
		foreach ( $posts as $post ) {
			$meta = get_post_meta( $post->ID, '_meta', true );
			$meta = is_array( $meta ) ? $meta : array();
			$row  = array(
				'entry_id'     => (int) $post->ID,
				'date_created' => (string) $post->post_date,
				'status'       => $state[ $post->post_status ] ?? $post->post_status,
				'subject'      => $this->text( get_post_meta( $post->ID, '_subject', true ) ),
				'from_name'    => $this->text( get_post_meta( $post->ID, '_from_name', true ) ),
				'from_email'   => $this->text( get_post_meta( $post->ID, '_from_email', true ) ),
			);
			foreach ( $map as $column => $name ) {
				$row[ $column ] = $this->text( get_post_meta( $post->ID, '_field_' . $name, true ) );
			}
			$row   += array(
				'source_url' => (string) ( ! empty( $meta['post_url'] ) ? $meta['post_url'] : ( $meta['url'] ?? '' ) ),
				'ip'         => (string) ( $meta['remote_ip'] ?? '' ),
				'user_agent' => (string) ( $meta['user_agent'] ?? '' ),
				'user'       => (string) ( $meta['user_login'] ?? '' ),
			);
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Count Flamingo messages.
	 *
	 * @param int   $term_id Channel.
	 * @param array $q       Query description (status, from, to, ids, fields).
	 * @return int
	 */
	private function flamingo_count( $term_id, array $q ) {
		$q    += array(
			'from'   => '',
			'to'     => '',
			'ids'    => array(),
			'fields' => array(),
		);
		$query = new \WP_Query(
			$this->flamingo_args( $term_id, $q ) + array(
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * WP_Query arguments for one Flamingo channel.
	 *
	 * @param int   $term_id Channel.
	 * @param array $q       Query description.
	 * @return array
	 */
	private function flamingo_args( $term_id, array $q ) {
		$args = array(
			'post_type'        => self::FLAMINGO_TYPE,
			'post_status'      => self::FLAMINGO_STATE[ $q['status'] ?? 'active' ],
			'tax_query'        => array( $this->channel_query( $term_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- One channel.
			'suppress_filters' => true,
		);
		if ( '' !== $q['from'] || '' !== $q['to'] ) {
			$date = array( 'inclusive' => true );
			if ( '' !== $q['from'] ) {
				$date['after'] = $q['from'];
			}
			if ( '' !== $q['to'] ) {
				$date['before'] = $q['to'];
			}
			$args['date_query'] = array( $date );
		}
		if ( $q['ids'] ) {
			$args['post__in'] = $q['ids'];
		}
		$meta = array();
		foreach ( $q['fields'] as $f ) {
			$key    = in_array( $f['ref'], array( 'subject', 'from_name', 'from_email' ), true ) ? '_' . $f['ref'] : '_field_' . $f['ref'];
			$meta[] = array(
				'key'     => $key,
				'value'   => $f['value'],
				'compare' => array(
					'equals'       => '=',
					'not_equals'   => '!=',
					'contains'     => 'LIKE',
					'not_contains' => 'NOT LIKE',
				)[ $f['condition'] ],
			);
		}
		if ( $meta ) {
			$args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery -- Optional filter.
		}
		return $args;
	}

	/** Whether the Fluent Forms submissions table exists. */
	private static function ff_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'fluentform_submissions';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** One Fluent Forms form row, or null. */
	private static function ff_form( $form_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, title, form_fields FROM {$wpdb->prefix}fluentform_forms WHERE id = %d", $form_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Input fields of a Fluent Forms form in form order: name => label (columns and steps opened up).
	 *
	 * @param array $fields Form elements.
	 * @return array
	 */
	private static function ff_inputs( array $fields ) {
		$out = [];
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			foreach ( (array) ( $field['columns'] ?? [] ) as $column ) {
				$out += self::ff_inputs( (array) ( $column['fields'] ?? [] ) );
			}
			$name = (string) ( $field['attributes']['name'] ?? '' );
			if ( '' === $name || in_array( (string) ( $field['element'] ?? '' ), self::SKIP_FF_TYPES, true ) ) {
				continue;
			}
			$settings     = (array) ( $field['settings'] ?? [] );
			$label        = (string) ( ! empty( $settings['admin_field_label'] ) ? $settings['admin_field_label'] : ( $settings['label'] ?? '' ) );
			$out[ $name ] = '' !== trim( wp_strip_all_tags( $label ) ) ? $label : $name;
		}
		return $out;
	}

	/**
	 * SQL WHERE (with values) for Fluent Forms submissions of one form.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description (status, from, to, ids, fields).
	 * @return array [ sql, values ]
	 */
	private function ff_where( $form_id, array $q ) {
		global $wpdb;
		$q     += [ 'status' => 'active', 'from' => '', 'to' => '', 'ids' => [], 'fields' => [] ];
		$states = self::FF_STATE[ $q['status'] ] ?? self::FF_STATE['active'];
		$sql    = 's.form_id = %d AND s.status IN (' . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ')';
		$vals   = array_merge( [ (int) $form_id ], $states );
		// created_at is stored in site time.
		if ( '' !== $q['from'] ) {
			$sql   .= ' AND s.created_at >= %s';
			$vals[] = $q['from'];
		}
		if ( '' !== $q['to'] ) {
			$sql   .= ' AND s.created_at <= %s';
			$vals[] = $q['to'];
		}
		if ( $q['ids'] ) {
			$sql .= ' AND s.id IN (' . implode( ',', array_map( 'absint', $q['ids'] ) ) . ')';
		}
		$ops = [ 'equals' => '= %s', 'not_equals' => '= %s', 'contains' => 'LIKE %s', 'not_contains' => 'LIKE %s' ];
		foreach ( $q['fields'] as $f ) {
			$value  = in_array( $f['condition'], [ 'contains', 'not_contains' ], true ) ? '%' . $wpdb->esc_like( $f['value'] ) . '%' : $f['value'];
			$not    = in_array( $f['condition'], [ 'not_equals', 'not_contains' ], true ) ? 'NOT ' : '';
			$sql   .= " AND {$not}EXISTS (SELECT 1 FROM {$wpdb->prefix}fluentform_entry_details d WHERE d.submission_id = s.id AND d.field_name = %s AND d.field_value " . $ops[ $f['condition'] ] . ')';
			$vals[] = (string) $f['ref'];
			$vals[] = $value;
		}
		return [ $sql, $vals ];
	}

	/** Number of Fluent Forms entries matching a query description. */
	private function ff_count( $form_id, array $q ) {
		global $wpdb;
		list( $where, $vals ) = $this->ff_where( $form_id, $q );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}fluentform_submissions s WHERE $where", $vals ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Fluent Forms entries as rows.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @param array $map     Column => field name.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function ff_rows( $form_id, array $q, array $map, $offset, $limit ) {
		global $wpdb;
		list( $where, $vals ) = $this->ff_where( $form_id, $q );
		$vals[]  = (int) $limit;
		$vals[]  = (int) $offset;
		$entries = $wpdb->get_results( $wpdb->prepare( "SELECT s.* FROM {$wpdb->prefix}fluentform_submissions s WHERE $where ORDER BY s.id ASC LIMIT %d OFFSET %d", $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$state   = [];
		foreach ( self::FF_STATE as $export => $list ) {
			foreach ( $list as $one ) {
				$state[ $one ] = $export;
			}
		}
		$rows = [];
		foreach ( (array) $entries as $entry ) {
			$response = json_decode( (string) $entry['response'], true );
			$response = is_array( $response ) ? $response : [];
			$row      = [
				'entry_id'     => (int) $entry['id'],
				'date_created' => (string) $entry['created_at'],
				'status'       => $state[ (string) $entry['status'] ] ?? (string) $entry['status'],
			];
			foreach ( $map as $column => $name ) {
				$value = $response[ $name ] ?? '';
				// A name field keeps first, middle and last name apart: one cell reads "Nino Beridze".
				if ( is_array( $value ) && array_intersect( array_keys( $value ), [ 'first_name', 'middle_name', 'last_name' ] ) ) {
					$value = implode( ' ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) );
				}
				$row[ $column ] = $this->text( $value );
			}
			$user   = ! empty( $entry['user_id'] ) ? get_userdata( (int) $entry['user_id'] ) : false;
			$row   += [
				'source_url' => (string) ( $entry['source_url'] ?? '' ),
				'ip'         => (string) ( $entry['ip'] ?? '' ),
				// Fluent Forms keeps the browser and device names, not the full user agent.
				'user_agent' => implode( ', ', array_diff( array_filter( [ (string) ( $entry['browser'] ?? '' ), (string) ( $entry['device'] ?? '' ) ], 'strlen' ), [ 'unknown' ] ) ),
				'user'       => $user ? $user->user_login : '',
			];
			$rows[] = $row;
		}
		return $rows;
	}

	/** Whether a Ninja Forms form exists. */
	private static function nf_form_exists( $form_id ) {
		if ( $form_id <= 0 ) {
			return false;
		}
		foreach ( (array) \Ninja_Forms()->form()->get_forms() as $form ) {
			if ( (int) $form->get_id() === $form_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Input fields of a Ninja Forms form in form order: field ID => label.
	 *
	 * @param int $form_id Form.
	 * @return array
	 */
	private static function nf_inputs( $form_id ) {
		$fields = (array) \Ninja_Forms()->form( $form_id )->get_fields();
		uasort(
			$fields,
			static function ( $a, $b ) {
				return (int) $a->get_setting( 'order' ) <=> (int) $b->get_setting( 'order' );
			}
		);
		$out = [];
		foreach ( $fields as $field ) {
			if ( ! is_object( $field ) || in_array( (string) $field->get_setting( 'type' ), self::SKIP_NF_TYPES, true ) ) {
				continue;
			}
			$admin = (string) $field->get_setting( 'admin_label' );
			$label = '' !== trim( $admin ) ? $admin : (string) $field->get_setting( 'label' );
			$out[ (int) $field->get_id() ] = '' !== trim( wp_strip_all_tags( $label ) ) ? $label : (string) $field->get_setting( 'key' );
		}
		return $out;
	}

	/**
	 * WP_Query arguments for the submissions of one Ninja Forms form.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @return array|null Null when the status has no Ninja Forms equivalent.
	 */
	private function nf_args( $form_id, array $q ) {
		$q     += [ 'status' => 'active', 'from' => '', 'to' => '', 'ids' => [], 'fields' => [] ];
		$states = self::NF_STATE[ $q['status'] ] ?? self::NF_STATE['active'];
		if ( ! $states ) {
			return null;
		}
		$meta = [
			[
				'key'   => '_form_id',
				'value' => (string) $form_id,
			],
		];
		foreach ( $q['fields'] as $f ) {
			$meta[] = [
				'key'     => '_field_' . $f['ref'],
				'value'   => $f['value'],
				'compare' => [
					'equals'       => '=',
					'not_equals'   => '!=',
					'contains'     => 'LIKE',
					'not_contains' => 'NOT LIKE',
				][ $f['condition'] ],
			];
		}
		$args = [
			'post_type'        => 'nf_sub',
			'post_status'      => $states,
			'meta_query'       => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery -- Submissions of one form.
			'suppress_filters' => true,
		];
		if ( '' !== $q['from'] || '' !== $q['to'] ) {
			$date = [ 'inclusive' => true ];
			if ( '' !== $q['from'] ) {
				$date['after'] = $q['from'];
			}
			if ( '' !== $q['to'] ) {
				$date['before'] = $q['to'];
			}
			$args['date_query'] = [ $date ];
		}
		if ( $q['ids'] ) {
			$args['post__in'] = $q['ids'];
		}
		return $args;
	}

	/** Number of Ninja Forms submissions matching a query description. */
	private function nf_count( $form_id, array $q ) {
		$args = $this->nf_args( $form_id, $q );
		if ( null === $args ) {
			return 0;
		}
		$query = new \WP_Query(
			$args + [
				'posts_per_page' => 1,
				'fields'         => 'ids',
			]
		);
		return (int) $query->found_posts;
	}

	/**
	 * Ninja Forms submissions as rows.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @param array $map     Column => field ID.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function nf_rows( $form_id, array $q, array $map, $offset, $limit ) {
		$args = $this->nf_args( $form_id, $q );
		if ( null === $args ) {
			return [];
		}
		$posts = get_posts(
			$args + [
				'posts_per_page' => $limit,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			]
		);
		$rows  = [];
		foreach ( $posts as $post ) {
			$row = [
				'entry_id'     => (int) $post->ID,
				'date_created' => (string) $post->post_date,
				'status'       => 'trash' === $post->post_status ? 'trash' : 'active',
			];
			foreach ( $map as $column => $field_id ) {
				$row[ $column ] = $this->text( get_post_meta( $post->ID, '_field_' . $field_id, true ) );
			}
			$user   = $post->post_author ? get_userdata( (int) $post->post_author ) : false;
			$row   += [
				'source_url' => '',
				'ip'         => '',
				'user_agent' => '',
				'user'       => $user ? $user->user_login : '',
			];
			$rows[] = $row;
		}
		return $rows;
	}

	/** Whether the Formidable Forms entries table exists. */
	private static function fm_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'frm_items';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Input fields of a Formidable form in form order: field ID => label.
	 *
	 * @param int  $form_id Form.
	 * @param bool $exists  Only tell whether the form exists.
	 * @return array|bool
	 */
	private static function fm_inputs( $form_id, $exists = false ) {
		global $wpdb;
		$form = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}frm_forms WHERE id = %d AND is_template = 0", $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $exists ) {
			return null !== $form;
		}
		if ( null === $form ) {
			return [];
		}
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, type, field_key FROM {$wpdb->prefix}frm_fields WHERE form_id = %d ORDER BY field_order ASC, id ASC", $form_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out    = [];
		foreach ( (array) $fields as $field ) {
			if ( in_array( (string) $field['type'], self::SKIP_FM_TYPES, true ) ) {
				continue;
			}
			$label                       = (string) $field['name'];
			$out[ (int) $field['id'] ] = '' !== trim( wp_strip_all_tags( $label ) ) ? $label : (string) $field['field_key'];
		}
		return $out;
	}

	/**
	 * SQL WHERE (with values) for the entries of one Formidable form: submitted entries
	 * only (drafts are left out); the spam and trash status filters match nothing.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description (status, from, to, ids, fields).
	 * @return array|null [ sql, values ], or null when the status cannot match.
	 */
	private function fm_where( $form_id, array $q ) {
		global $wpdb;
		$q += [ 'status' => 'active', 'from' => '', 'to' => '', 'ids' => [], 'fields' => [] ];
		if ( 'active' !== $q['status'] ) {
			return null;
		}
		$sql  = 'i.form_id = %d AND i.is_draft = 0 AND ( i.parent_item_id = 0 OR i.parent_item_id IS NULL )';
		$vals = [ (int) $form_id ];
		// created_at is stored in UTC; the filters are in site time.
		if ( '' !== $q['from'] ) {
			$sql   .= ' AND i.created_at >= %s';
			$vals[] = get_gmt_from_date( $q['from'] );
		}
		if ( '' !== $q['to'] ) {
			$sql   .= ' AND i.created_at <= %s';
			$vals[] = get_gmt_from_date( $q['to'] );
		}
		if ( $q['ids'] ) {
			$sql .= ' AND i.id IN (' . implode( ',', array_map( 'absint', $q['ids'] ) ) . ')';
		}
		$ops = [ 'equals' => '= %s', 'not_equals' => '= %s', 'contains' => 'LIKE %s', 'not_contains' => 'LIKE %s' ];
		foreach ( $q['fields'] as $f ) {
			$value  = in_array( $f['condition'], [ 'contains', 'not_contains' ], true ) ? '%' . $wpdb->esc_like( $f['value'] ) . '%' : $f['value'];
			$not    = in_array( $f['condition'], [ 'not_equals', 'not_contains' ], true ) ? 'NOT ' : '';
			$sql   .= " AND {$not}EXISTS (SELECT 1 FROM {$wpdb->prefix}frm_item_metas m WHERE m.item_id = i.id AND m.field_id = %d AND m.meta_value " . $ops[ $f['condition'] ] . ')';
			$vals[] = (int) $f['ref'];
			$vals[] = $value;
		}
		return [ $sql, $vals ];
	}

	/** Number of Formidable entries matching a query description. */
	private function fm_count( $form_id, array $q ) {
		global $wpdb;
		$where = $this->fm_where( $form_id, $q );
		if ( null === $where ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}frm_items i WHERE {$where[0]}", $where[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Formidable entries as rows.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @param array $map     Column => field ID.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function fm_rows( $form_id, array $q, array $map, $offset, $limit ) {
		global $wpdb;
		$where = $this->fm_where( $form_id, $q );
		if ( null === $where ) {
			return [];
		}
		$vals    = array_merge( $where[1], [ (int) $limit, (int) $offset ] );
		$entries = $wpdb->get_results( $wpdb->prepare( "SELECT i.* FROM {$wpdb->prefix}frm_items i WHERE {$where[0]} ORDER BY i.id ASC LIMIT %d OFFSET %d", $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = [];
		foreach ( (array) $entries as $entry ) {
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT field_id, meta_value FROM {$wpdb->prefix}frm_item_metas WHERE item_id = %d", (int) $entry['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by    = [];
			foreach ( (array) $metas as $meta ) {
				$by[ (int) $meta['field_id'] ] = maybe_unserialize( $meta['meta_value'] );
			}
			$row = [
				'entry_id'     => (int) $entry['id'],
				'date_created' => get_date_from_gmt( (string) $entry['created_at'] ),
				'status'       => 'active',
			];
			foreach ( $map as $column => $field_id ) {
				$value = $by[ (int) $field_id ] ?? '';
				// A name field keeps first, middle and last name apart: one cell reads "Nino Beridze".
				if ( is_array( $value ) && array_intersect( array_keys( $value ), [ 'first', 'middle', 'last' ] ) ) {
					$value = implode( ' ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) );
				}
				$row[ $column ] = $this->text( $value );
			}
			$desc   = json_decode( (string) $entry['description'], true );
			$desc   = is_array( $desc ) ? $desc : (array) maybe_unserialize( (string) $entry['description'] );
			$user   = ! empty( $entry['user_id'] ) ? get_userdata( (int) $entry['user_id'] ) : false;
			$row   += [
				'source_url' => (string) ( $desc['referrer'] ?? '' ),
				'ip'         => (string) ( $entry['ip'] ?? '' ),
				'user_agent' => (string) ( $desc['browser'] ?? '' ),
				'user'       => $user ? $user->user_login : '',
			];
			$rows[] = $row;
		}
		return $rows;
	}

	/** Whether the Forminator entries table exists. */
	private static function fmt_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'frmt_form_entry';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Input fields of a Forminator form in form order: element ID => label, type and option labels.
	 *
	 * @param int $form_id Form (forminator_forms post ID).
	 * @return array
	 */
	private static function fmt_inputs( $form_id ) {
		$meta = get_post_meta( (int) $form_id, 'forminator_form_meta', true );
		$out  = [];
		foreach ( is_array( $meta ) ? (array) ( $meta['fields'] ?? [] ) : [] as $field ) {
			$id   = is_array( $field ) ? (string) ( $field['element_id'] ?? ( $field['id'] ?? '' ) ) : '';
			$type = (string) ( $field['type'] ?? '' );
			if ( '' === $id || in_array( $type, self::SKIP_FMT_TYPES, true ) ) {
				continue;
			}
			$options = [];
			foreach ( (array) ( $field['options'] ?? [] ) as $option ) {
				if ( is_array( $option ) && isset( $option['value'] ) ) {
					$options[ (string) $option['value'] ] = (string) ( $option['label'] ?? $option['value'] );
				}
			}
			$label      = (string) ( $field['field_label'] ?? '' );
			$out[ $id ] = [
				'label'   => '' !== trim( wp_strip_all_tags( $label ) ) ? $label : $id,
				'type'    => $type,
				'options' => $options,
			];
		}
		return $out;
	}

	/**
	 * SQL WHERE (with values) for the entries of one Forminator form. Active means submitted and
	 * not spam; drafts and abandoned entries are left out. Forminator deletes entries outright, so
	 * the trash status matches nothing.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description (status, from, to, ids, fields).
	 * @return array|null [ sql, values ], or null when the status cannot match.
	 */
	private function fmt_where( $form_id, array $q ) {
		global $wpdb;
		$q += [ 'status' => 'active', 'from' => '', 'to' => '', 'ids' => [], 'fields' => [] ];
		if ( 'trash' === $q['status'] ) {
			return null;
		}
		$sql  = "e.form_id = %d AND e.entry_type = 'custom-forms'";
		$sql .= 'spam' === $q['status'] ? " AND ( e.is_spam = 1 OR e.status = 'spam' )" : " AND e.is_spam = 0 AND e.status = 'active'";
		$vals = [ (int) $form_id ];
		// date_created is stored in site time.
		if ( '' !== $q['from'] ) {
			$sql   .= ' AND e.date_created >= %s';
			$vals[] = $q['from'];
		}
		if ( '' !== $q['to'] ) {
			$sql   .= ' AND e.date_created <= %s';
			$vals[] = $q['to'];
		}
		if ( $q['ids'] ) {
			$sql .= ' AND e.entry_id IN (' . implode( ',', array_map( 'absint', $q['ids'] ) ) . ')';
		}
		$ops    = [ 'equals' => '= %s', 'not_equals' => '= %s', 'contains' => 'LIKE %s', 'not_contains' => 'LIKE %s' ];
		$inputs = $q['fields'] ? self::fmt_inputs( (int) $form_id ) : [];
		foreach ( $q['fields'] as $f ) {
			$value = in_array( $f['condition'], [ 'contains', 'not_contains' ], true ) ? '%' . $wpdb->esc_like( $f['value'] ) . '%' : $f['value'];
			// A choice field stores the option value; accept its label as well.
			$options = $inputs[ (string) $f['ref'] ]['options'] ?? [];
			if ( $options && in_array( $f['condition'], [ 'equals', 'not_equals' ], true ) ) {
				$found = array_search( (string) $f['value'], $options, true );
				if ( false !== $found ) {
					$value = (string) $found;
				}
			}
			$not    = in_array( $f['condition'], [ 'not_equals', 'not_contains' ], true ) ? 'NOT ' : '';
			$sql   .= " AND {$not}EXISTS (SELECT 1 FROM {$wpdb->prefix}frmt_form_entry_meta m WHERE m.entry_id = e.entry_id AND m.meta_key = %s AND m.meta_value " . $ops[ $f['condition'] ] . ')';
			$vals[] = (string) $f['ref'];
			$vals[] = $value;
		}
		return [ $sql, $vals ];
	}

	/** Number of Forminator entries matching a query description. */
	private function fmt_count( $form_id, array $q ) {
		global $wpdb;
		$where = $this->fmt_where( $form_id, $q );
		if ( null === $where ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}frmt_form_entry e WHERE {$where[0]}", $where[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Forminator entries as rows. Choice fields show the option labels, compound fields
	 * (name, address) one cell, uploads the file URL.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @param array $map     Column => element ID.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function fmt_rows( $form_id, array $q, array $map, $offset, $limit ) {
		global $wpdb;
		$where = $this->fmt_where( $form_id, $q );
		if ( null === $where ) {
			return [];
		}
		$inputs  = self::fmt_inputs( (int) $form_id );
		$vals    = array_merge( $where[1], [ (int) $limit, (int) $offset ] );
		$entries = $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM {$wpdb->prefix}frmt_form_entry e WHERE {$where[0]} ORDER BY e.entry_id ASC LIMIT %d OFFSET %d", $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = [];
		foreach ( (array) $entries as $entry ) {
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}frmt_form_entry_meta WHERE entry_id = %d", (int) $entry['entry_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by    = [];
			foreach ( (array) $metas as $meta ) {
				$by[ (string) $meta['meta_key'] ] = maybe_unserialize( $meta['meta_value'] );
			}
			$row = [
				'entry_id'     => (int) $entry['entry_id'],
				'date_created' => (string) $entry['date_created'],
				'status'       => ( ! empty( $entry['is_spam'] ) || 'spam' === $entry['status'] ) ? 'spam' : 'active',
			];
			foreach ( $map as $column => $element_id ) {
				$value   = $by[ (string) $element_id ] ?? '';
				$options = $inputs[ (string) $element_id ]['options'] ?? [];
				if ( is_array( $value ) && isset( $value['file'] ) && is_array( $value['file'] ) ) {
					$value = $value['file']['file_url'] ?? '';
				} elseif ( $options ) {
					$parts = is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) );
					$value = array_map(
						static function ( $v ) use ( $options ) {
							return $options[ (string) $v ] ?? $v;
						},
						array_filter( array_map( 'strval', array_filter( (array) $parts, 'is_scalar' ) ), 'strlen' )
					);
				} elseif ( is_array( $value ) ) {
					// Name and address keep their parts apart: one cell reads "Nino Beridze".
					$value = implode( ' ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) );
				}
				$row[ $column ] = $this->text( $value );
			}
			$user   = ! empty( $by['_forminator_user_id'] ) ? get_userdata( (int) $by['_forminator_user_id'] ) : false;
			$row   += [
				'source_url' => '',
				'ip'         => (string) ( $by['_forminator_user_ip'] ?? '' ),
				'user_agent' => '',
				'user'       => $user ? $user->user_login : '',
			];
			$rows[] = $row;
		}
		return $rows;
	}

	/** Whether the Everest Forms entries table exists. */
	private static function evf_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'evf_entries';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Input fields of an Everest Forms form in form order: meta key => label, type and choice labels.
	 *
	 * @param int $form_id Form (everest_form post ID).
	 * @return array
	 */
	private static function evf_inputs( $form_id ) {
		$data = json_decode( (string) get_post_field( 'post_content', (int) $form_id ), true );
		$out  = [];
		foreach ( is_array( $data ) ? (array) ( $data['form_fields'] ?? [] ) : [] as $field_id => $field ) {
			$type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
			$key  = is_array( $field ) ? (string) ( $field['meta-key'] ?? '' ) : '';
			if ( '' === $key || in_array( $type, self::SKIP_EVF_TYPES, true ) ) {
				continue;
			}
			$options = [];
			foreach ( (array) ( $field['choices'] ?? [] ) as $choice ) {
				if ( is_array( $choice ) && isset( $choice['label'] ) ) {
					$value             = isset( $choice['value'] ) && '' !== (string) $choice['value'] ? (string) $choice['value'] : (string) $choice['label'];
					$options[ $value ] = (string) $choice['label'];
				}
			}
			$label             = (string) ( $field['label'] ?? '' );
			$out[ sanitize_key( $key ) ] = [
				'label'   => '' !== trim( wp_strip_all_tags( $label ) ) ? $label : (string) $field_id,
				'type'    => $type,
				'options' => $options,
			];
		}
		return $out;
	}

	/**
	 * SQL WHERE (with values) for the entries of one Everest Forms form. Active means every
	 * status but spam, trash and draft. Dates are stored in UTC.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description (status, from, to, ids, fields).
	 * @return array [ sql, values ]
	 */
	private function evf_where( $form_id, array $q ) {
		global $wpdb;
		$q   += [ 'status' => 'active', 'from' => '', 'to' => '', 'ids' => [], 'fields' => [] ];
		$sql  = 'e.form_id = %d';
		$vals = [ (int) $form_id ];
		if ( 'active' === $q['status'] ) {
			$sql .= " AND e.status NOT IN ( 'spam', 'trash', 'draft' )";
		} else {
			$sql   .= ' AND e.status = %s';
			$vals[] = $q['status'];
		}
		if ( '' !== $q['from'] ) {
			$sql   .= ' AND e.date_created >= %s';
			$vals[] = get_gmt_from_date( $q['from'] );
		}
		if ( '' !== $q['to'] ) {
			$sql   .= ' AND e.date_created <= %s';
			$vals[] = get_gmt_from_date( $q['to'] );
		}
		if ( $q['ids'] ) {
			$sql .= ' AND e.entry_id IN (' . implode( ',', array_map( 'absint', $q['ids'] ) ) . ')';
		}
		$ops = [ 'equals' => '= %s', 'not_equals' => '= %s', 'contains' => 'LIKE %s', 'not_contains' => 'LIKE %s' ];
		$inputs = $q['fields'] ? self::evf_inputs( (int) $form_id ) : [];
		foreach ( $q['fields'] as $f ) {
			$value = in_array( $f['condition'], [ 'contains', 'not_contains' ], true ) ? '%' . $wpdb->esc_like( $f['value'] ) . '%' : $f['value'];
			$not   = in_array( $f['condition'], [ 'not_equals', 'not_contains' ], true ) ? 'NOT ' : '';
			$test  = 'm.meta_value ' . $ops[ $f['condition'] ];
			$extra = [];
			// Choice fields keep their labels, often in a stored list: match a label (or its value) as one item.
			$options = $inputs[ (string) $f['ref'] ]['options'] ?? [];
			if ( $options && in_array( $f['condition'], [ 'equals', 'not_equals' ], true ) ) {
				$label = $options[ (string) $f['value'] ] ?? (string) $f['value'];
				$test  = '( m.meta_value = %s OR m.meta_value LIKE %s )';
				$value = $label;
				$extra = [ '%' . $wpdb->esc_like( '"' . $label . '"' ) . '%' ];
			}
			$sql   .= " AND {$not}EXISTS (SELECT 1 FROM {$wpdb->prefix}evf_entrymeta m WHERE m.entry_id = e.entry_id AND m.meta_key = %s AND {$test})";
			$vals[] = (string) $f['ref'];
			$vals[] = $value;
			$vals   = array_merge( $vals, $extra );
		}
		return [ $sql, $vals ];
	}

	/** Number of Everest Forms entries matching a query description. */
	private function evf_count( $form_id, array $q ) {
		global $wpdb;
		$where = $this->evf_where( $form_id, $q );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}evf_entries e WHERE {$where[0]}", $where[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Everest Forms entries as rows, dates in site time. Choice fields show their labels.
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @param array $map     Column => meta key.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function evf_rows( $form_id, array $q, array $map, $offset, $limit ) {
		global $wpdb;
		$where   = $this->evf_where( $form_id, $q );
		$inputs  = self::evf_inputs( (int) $form_id );
		$vals    = array_merge( $where[1], [ (int) $limit, (int) $offset ] );
		$entries = $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM {$wpdb->prefix}evf_entries e WHERE {$where[0]} ORDER BY e.entry_id ASC LIMIT %d OFFSET %d", $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = [];
		foreach ( (array) $entries as $entry ) {
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}evf_entrymeta WHERE entry_id = %d", (int) $entry['entry_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by    = [];
			foreach ( (array) $metas as $meta ) {
				$by[ (string) $meta['meta_key'] ] = maybe_unserialize( $meta['meta_value'] );
			}
			$status = (string) $entry['status'];
			$row    = [
				'entry_id'     => (int) $entry['entry_id'],
				'date_created' => get_date_from_gmt( (string) $entry['date_created'] ),
				'status'       => in_array( $status, [ 'spam', 'trash' ], true ) ? $status : 'active',
			];
			foreach ( $map as $column => $meta_key ) {
				$value   = $by[ (string) $meta_key ] ?? '';
				$options = $inputs[ (string) $meta_key ]['options'] ?? [];
				if ( is_array( $value ) && isset( $value['label'] ) ) {
					$value = $value['label'];
				} elseif ( is_array( $value ) && isset( $value['file_url'] ) ) {
					$value = $value['file_url'];
				} elseif ( $options && is_scalar( $value ) && isset( $options[ (string) $value ] ) ) {
					$value = $options[ (string) $value ];
				}
				$row[ $column ] = $this->text( $value );
			}
			$user   = ! empty( $entry['user_id'] ) ? get_userdata( (int) $entry['user_id'] ) : false;
			$row   += [
				'source_url' => (string) ( $entry['referer'] ?? '' ),
				'ip'         => (string) ( $entry['user_ip_address'] ?? '' ),
				'user_agent' => (string) ( $entry['user_device'] ?? '' ),
				'user'       => $user ? $user->user_login : '',
			];
			$rows[] = $row;
		}
		return $rows;
	}

	/** Whether the GiveWP donation meta table exists. */
	private static function give_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'give_donationmeta';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * SQL WHERE (with values) for the donations of one GiveWP form. Active means every
	 * donation status; a Status filter picks statuses (complete, pending, refunded ...).
	 *
	 * @param int   $form_id Form (give_forms post ID).
	 * @param array $q       Query description (status, from, to, ids, fields).
	 * @return array [ sql, values ]
	 */
	private function give_where( $form_id, array $q ) {
		global $wpdb;
		$q     += [ 'status' => 'active', 'from' => '', 'to' => '', 'ids' => [], 'fields' => [] ];
		$sql    = "p.post_type = 'give_payment' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}give_donationmeta f WHERE f.donation_id = p.ID AND f.meta_key = '_give_payment_form_id' AND f.meta_value = %s)";
		$vals   = [ (string) (int) $form_id ];
		$states = is_array( $q['status'] ) ? array_keys( array_intersect( self::GIVE_STATE, $q['status'] ) ) : array_keys( self::GIVE_STATE );
		$sql   .= ' AND p.post_status IN (' . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ')';
		$vals   = array_merge( $vals, $states );
		if ( '' !== $q['from'] ) {
			$sql   .= ' AND p.post_date >= %s';
			$vals[] = $q['from'];
		}
		if ( '' !== $q['to'] ) {
			$sql   .= ' AND p.post_date <= %s';
			$vals[] = $q['to'];
		}
		if ( $q['ids'] ) {
			$sql .= ' AND p.ID IN (' . implode( ',', array_map( 'absint', $q['ids'] ) ) . ')';
		}
		$ops = [ 'equals' => '= %s', 'not_equals' => '= %s', 'contains' => 'LIKE %s', 'not_contains' => 'LIKE %s' ];
		foreach ( $q['fields'] as $f ) {
			$value  = in_array( $f['condition'], [ 'contains', 'not_contains' ], true ) ? '%' . $wpdb->esc_like( $f['value'] ) . '%' : $f['value'];
			$not    = in_array( $f['condition'], [ 'not_equals', 'not_contains' ], true ) ? 'NOT ' : '';
			$sql   .= " AND {$not}EXISTS (SELECT 1 FROM {$wpdb->prefix}give_donationmeta m WHERE m.donation_id = p.ID AND m.meta_key = %s AND m.meta_value {$ops[ $f['condition'] ]})";
			$vals[] = (string) $f['ref'];
			$vals[] = $value;
		}
		return [ $sql, $vals ];
	}

	/** Number of GiveWP donations matching a query description. */
	private function give_count( $form_id, array $q ) {
		global $wpdb;
		$where = $this->give_where( $form_id, $q );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where[0]}", $where[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * GiveWP donations as rows, oldest first; Amount without trailing zeros (50.00).
	 *
	 * @param int   $form_id Form.
	 * @param array $q       Query description.
	 * @param array $map     Column => meta key.
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	private function give_rows( $form_id, array $q, array $map, $offset, $limit ) {
		global $wpdb;
		$where = $this->give_where( $form_id, $q );
		$vals  = array_merge( $where[1], [ (int) $limit, (int) $offset ] );
		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_status, p.post_date FROM {$wpdb->posts} p WHERE {$where[0]} ORDER BY p.post_date ASC, p.ID ASC LIMIT %d OFFSET %d", $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = [];
		foreach ( (array) $posts as $post ) {
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}give_donationmeta WHERE donation_id = %d", (int) $post['ID'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$by    = [];
			foreach ( (array) $metas as $meta ) {
				$by[ (string) $meta['meta_key'] ] = maybe_unserialize( $meta['meta_value'] );
			}
			$row = [
				'entry_id'     => (int) $post['ID'],
				'date_created' => (string) $post['post_date'],
				'status'       => self::GIVE_STATE[ $post['post_status'] ] ?? (string) $post['post_status'],
			];
			foreach ( $map as $column => $meta_key ) {
				$value = $by[ (string) $meta_key ] ?? '';
				if ( '_give_payment_total' === $meta_key && is_numeric( $value ) ) {
					$value = number_format( (float) $value, 2, '.', '' );
				} elseif ( '_give_anonymous_donation' === $meta_key ) {
					$value = '' === (string) $value ? '' : ( (int) $value ? 'yes' : 'no' );
				}
				$row[ $column ] = $this->text( $value );
			}
			$donor_user = ! empty( $by['_give_payment_donor_id'] ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}give_donors WHERE id = %d", (int) $by['_give_payment_donor_id'] ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$user       = $donor_user ? get_userdata( $donor_user ) : false;
			$row += [
				'source_url' => '',
				'ip'         => (string) ( $by['_give_payment_donor_ip'] ?? '' ),
				'user_agent' => '',
				'user'       => $user ? $user->user_login : '',
			];
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Tax query for one channel (not its children).
	 *
	 * @param int $term_id Channel.
	 * @return array
	 */
	private function channel_query( $term_id ) {
		return array(
			'taxonomy'         => self::FLAMINGO_TAX,
			'field'            => 'term_id',
			'terms'            => array( (int) $term_id ),
			'include_children' => false,
		);
	}

	/**
	 * Flatten a stored value to text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function text( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( array( $this, 'text' ), $value ) );
		}
		return is_scalar( $value ) ? wp_specialchars_decode( (string) $value, ENT_QUOTES ) : '';
	}

	/**
	 * Error with status.
	 *
	 * @param string $code    Code suffix.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return \WP_Error
	 */
	private function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'rsl_ie_' . $code, $message, array( 'status' => $status ) );
	}
}
