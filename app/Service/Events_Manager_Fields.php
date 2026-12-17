<?php
/**
 * Events Manager (free plugin from wordpress.org) events and locations in import and export files.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Events Manager keeps an event's dates, location and tickets in post meta and in its own tables
 * (em_events, em_locations, em_tickets); the calendar and the "upcoming events" lists read the
 * tables. A field provider (see Field_Provider): columns "events_manager_<field>".
 *
 * Export writes portable cells: dates in the event's own time zone, the location by name with its
 * address, organizers, categories and tags by name, ticket types as JSON. Import keeps the cells
 * of a row, and after the row is saved writes them through Events Manager's own objects
 * (EM_Event::save_meta(), EM_Location, EM_Ticket), so the tables and the post meta agree and the
 * event shows in the calendar. A location is found by name (one location for every event that
 * names it) or created. A date that cannot be read, or an end before the start, is logged with
 * the row and not written; a new event without a start date stays a draft, as Events Manager
 * keeps it.
 *
 * Not covered: bookings of attendees (personal data), recurrence rules (a recurring event is
 * imported as a single event on its first date, with a warning), paid Events Manager Pro add-ons.
 */
class Events_Manager_Fields extends Field_Provider {

	/** Separator of several names in one cell (organizers, categories, tags). */
	const SEPARATOR = ' | ';

	/**
	 * Cells of the rows saved in this request, by post ID: field => prepared value.
	 *
	 * @var array<int, array>
	 */
	private static $pending = [];

	/**
	 * An import row of an event or location is being saved: Events Manager's own save_post
	 * handler is held back (it would turn a new event without dates into a draft); this class
	 * writes the event after the row.
	 *
	 * @var bool
	 */
	private static $importing = false;

	/**
	 * Events read for the export, by post ID.
	 *
	 * @var array<int, \EM_Event>
	 */
	private static $export_cache = [];

	/**
	 * Hook the provider.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'rsl_ie_field_providers', [ __CLASS__, 'add_provider' ] );
		add_filter( 'rsl_ie_export_default_fields', [ __CLASS__, 'default_fields' ], 10, 2 );
		add_filter( 'rsl_ie_import_item', [ __CLASS__, 'import_item' ], 10, 2 );
		// After Field_Providers (priority 20) has handed over the cells of the row.
		add_action( 'rsl_ie_import_item_saved', [ __CLASS__, 'item_saved' ], 30, 3 );
		add_filter( 'rsl_ie_dry_run_fields', [ __CLASS__, 'dry_run_fields' ], 20, 4 );
		add_action( 'save_post', [ __CLASS__, 'hold_em_save_post' ], 0, 1 );
		add_action( 'save_post', [ __CLASS__, 'release_em_save_post' ], 2, 1 );
		add_action( 'shutdown', [ __CLASS__, 'flush_all' ], 0 );
		add_action(
			'rsl_ie_import_rows_done',
			static function () {
				self::$importing = false;
			}
		);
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
	 * Whether Events Manager is active.
	 *
	 * @return bool
	 */
	public static function plugin_active() {
		return defined( 'EM_VERSION' ) && class_exists( '\EM_Event' ) && class_exists( '\EM_Location' ) && defined( 'EM_POST_TYPE_EVENT' ) && post_type_exists( EM_POST_TYPE_EVENT );
	}

	/**
	 * Event post type of Events Manager.
	 *
	 * @return string
	 */
	public static function event_type() {
		return defined( 'EM_POST_TYPE_EVENT' ) ? (string) EM_POST_TYPE_EVENT : 'event';
	}

	/**
	 * Location post type of Events Manager.
	 *
	 * @return string
	 */
	public static function location_type() {
		return defined( 'EM_POST_TYPE_LOCATION' ) ? (string) EM_POST_TYPE_LOCATION : 'location';
	}

	/** {@inheritDoc} */
	public function id() {
		return 'events_manager';
	}

	/** {@inheritDoc} */
	/** {@inheritDoc} */
	public function knows_column( $name ) {
		return isset( self::fields( self::event_type() )[ $name ] ) || isset( self::fields( self::location_type() )[ $name ] );
	}

	/**
	 * Whether a post is an event that already repeats on this site (a recurring set):
	 * its recurrence is kept and the dates of a row are not written over it.
	 *
	 * @param int $post_id Post ID, 0 for a new post.
	 * @return bool
	 */
	public static function is_recurring_event( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 || self::event_type() !== get_post_type( $post_id ) || ! class_exists( '\EM_Event' ) ) {
			return false;
		}
		$event = new \EM_Event( $post_id, 'post_id' );
		return ! empty( $event->event_id ) && $event->is_recurring( true );
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Events Manager';
	}

	/** {@inheritDoc} */
	public function is_active() {
		return self::plugin_active();
	}

	/**
	 * Fields of a post type: name => [ label, kind, group ].
	 *
	 * @param string $post_type Post type.
	 * @return array<string, array>
	 */
	public static function fields( $post_type ) {
		if ( ! self::plugin_active() ) {
			return [];
		}
		$location = [
			'location_address'   => [ __( 'Location address', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
			'location_town'      => [ __( 'Location city', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
			'location_state'     => [ __( 'Location state or province', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
			'location_postcode'  => [ __( 'Location postal code', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
			'location_region'    => [ __( 'Location region', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
			'location_country'   => [ __( 'Location country (code)', 'import-export-by-rockstarlab' ), self::KIND_CHOICE ],
			'location_latitude'  => [ __( 'Location latitude', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
			'location_longitude' => [ __( 'Location longitude', 'import-export-by-rockstarlab' ), self::KIND_TEXT ],
		];
		if ( self::location_type() === $post_type ) {
			$out = [];
			foreach ( $location as $name => $field ) {
				$out[ $name ] = [ $field[0], $field[1], 'location' ];
			}
			return $out;
		}
		if ( self::event_type() !== $post_type ) {
			return [];
		}
		$out = [
			'start'     => [ __( 'Event start (date and time)', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'event' ],
			'end'       => [ __( 'Event end (date and time)', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'event' ],
			'all_day'   => [ __( 'All day event', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, 'event' ],
			'timezone'  => [ __( 'Event time zone', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'event' ],
			'recurrence' => [ __( 'Recurrence', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, 'event' ],
			'url'       => [ __( 'Event link (URL)', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'event' ],
		];
		if ( defined( 'EM_TAXONOMY_CATEGORY' ) && taxonomy_exists( EM_TAXONOMY_CATEGORY ) ) {
			$out['categories'] = [ __( 'Event categories', 'import-export-by-rockstarlab' ), self::KIND_RELATION, 'event' ];
		}
		if ( defined( 'EM_TAXONOMY_TAG' ) && taxonomy_exists( EM_TAXONOMY_TAG ) ) {
			$out['tags'] = [ __( 'Event tags', 'import-export-by-rockstarlab' ), self::KIND_RELATION, 'event' ];
		}
		$out['location'] = [ __( 'Location (name)', 'import-export-by-rockstarlab' ), self::KIND_RELATION, 'location' ];
		foreach ( $location as $name => $field ) {
			$out[ $name ] = [ $field[0], $field[1], 'location' ];
		}
		if ( taxonomy_exists( self::organizer_taxonomy() ) ) {
			$out['organizers']        = [ __( 'Organizers (names)', 'import-export-by-rockstarlab' ), self::KIND_RELATION, 'organizers' ];
			$out['organizer_email']   = [ __( 'Organizer email', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'organizers' ];
			$out['organizer_phone']   = [ __( 'Organizer phone', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'organizers' ];
			$out['organizer_website'] = [ __( 'Organizer website', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'organizers' ];
		}
		if ( self::em_option( 'dbem_rsvp_enabled' ) ) {
			$out['bookings'] = [ __( 'Bookings enabled', 'import-export-by-rockstarlab' ), self::KIND_CHOICE, 'bookings' ];
			$out['spaces']   = [ __( 'Total spaces', 'import-export-by-rockstarlab' ), self::KIND_TEXT, 'bookings' ];
			$out['tickets']  = [ __( 'Tickets (JSON: name, price, spaces, description)', 'import-export-by-rockstarlab' ), self::KIND_REPEATER, 'bookings' ];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function groups( array $target ) {
		$titles = [
			'event'      => __( 'Event', 'import-export-by-rockstarlab' ),
			'location'   => __( 'Location', 'import-export-by-rockstarlab' ),
			'organizers' => __( 'Organizers', 'import-export-by-rockstarlab' ),
			'bookings'   => __( 'Bookings and tickets', 'import-export-by-rockstarlab' ),
		];
		$groups = [];
		foreach ( self::fields( (string) ( $target['subtype'] ?? '' ) ) as $name => $field ) {
			$group = $field[2];
			if ( ! isset( $groups[ $group ] ) ) {
				$groups[ $group ] = [
					'id'     => $group,
					'title'  => $titles[ $group ],
					'fields' => [],
				];
			}
			$groups[ $group ]['fields'][] = [
				'name'  => $name,
				'label' => $field[0],
				'type'  => self::field_type( $name ),
				'kind'  => $field[1],
			];
		}
		return array_values( $groups );
	}

	/**
	 * Type shown with a field on the mapping screen.
	 *
	 * @param string $name Field.
	 * @return string
	 */
	private static function field_type( $name ) {
		$types = [
			'start'             => 'datetime',
			'end'               => 'datetime',
			'all_day'           => 'yes/no',
			'bookings'          => 'yes/no',
			'url'               => 'url',
			'organizer_website' => 'url',
			'organizer_email'   => 'email',
			'categories'        => 'terms',
			'tags'              => 'terms',
			'organizers'        => 'terms',
			'location'          => 'location',
			'tickets'           => 'json',
			'spaces'            => 'number',
			'location_latitude' => 'number',
			'location_longitude' => 'number',
		];
		return $types[ $name ] ?? 'text';
	}

	/**
	 * Filter rsl_ie_export_default_fields: the event and location columns in a default export.
	 *
	 * @param array  $fields    Columns.
	 * @param string $post_type Post type.
	 * @return array
	 */
	public static function default_fields( $fields, $post_type ) {
		$names = array_keys( self::fields( (string) $post_type ) );
		if ( ! $names ) {
			return $fields;
		}
		$prefix = ( new self() )->column_prefix();
		foreach ( $names as $name ) {
			$fields[] = $prefix . $name;
		}
		return array_values( array_unique( (array) $fields ) );
	}

	// ── Export ───────────────────────────────────────────────────────────────

	/** {@inheritDoc} */
	public function export_value( array $target, $name ) {
		$post_id = (int) ( $target['id'] ?? 0 );
		$type    = $post_id > 0 ? (string) get_post_type( $post_id ) : (string) ( $target['subtype'] ?? '' );
		if ( ! isset( self::fields( $type )[ $name ] ) ) {
			return null;
		}
		if ( $post_id < 1 ) {
			return '';
		}
		if ( self::location_type() === $type ) {
			$location = new \EM_Location( $post_id, 'post_id' );
			return self::location_cell( $location, $name );
		}
		$event = self::export_event( $post_id );
		if ( ! $event ) {
			return '';
		}
		return self::event_cell( $event, $name );
	}

	/**
	 * Event of a post for the export (read once per post).
	 *
	 * @param int $post_id Post.
	 * @return \EM_Event|null
	 */
	private static function export_event( $post_id ) {
		if ( ! isset( self::$export_cache[ $post_id ] ) ) {
			if ( count( self::$export_cache ) > 50 ) {
				self::$export_cache = [];
			}
			$event                          = new \EM_Event( (int) $post_id, 'post_id' );
			self::$export_cache[ $post_id ] = $event;
		}
		return self::$export_cache[ $post_id ];
	}

	/**
	 * Cell of an event field.
	 *
	 * @param \EM_Event $event Event.
	 * @param string    $name  Field.
	 * @return string
	 */
	private static function event_cell( $event, $name ) {
		switch ( $name ) {
			case 'start':
			case 'end':
				$date = (string) $event->{'event_' . $name . '_date'};
				$time = (string) $event->{'event_' . $name . '_time'};
				return '' === $date ? '' : trim( $date . ' ' . ( '' !== $time ? $time : '00:00:00' ) );
			case 'all_day':
				return '' === (string) $event->event_start_date ? '' : ( ! empty( $event->event_all_day ) ? 'yes' : 'no' );
			case 'timezone':
				return '' === (string) $event->event_start_date ? '' : (string) $event->event_timezone;
			case 'recurrence':
				if ( '' === (string) $event->event_start_date ) {
					return '';
				}
				if ( $event->is_recurring( true ) ) {
					$rule = wp_strip_all_tags( (string) $event->get_recurrence_description() );
					return '' !== trim( $rule ) ? 'recurring: ' . trim( $rule ) : 'recurring';
				}
				return 'recurrence' === (string) $event->event_type ? 'occurrence' : 'no';
			case 'url':
				if ( 'url' !== (string) $event->event_location_type ) {
					return '';
				}
				$el = $event->get_event_location();
				return $el ? (string) $el->url : '';
			case 'categories':
				return self::term_names( (int) $event->post_id, EM_TAXONOMY_CATEGORY );
			case 'tags':
				return self::term_names( (int) $event->post_id, EM_TAXONOMY_TAG );
			case 'organizers':
				return self::term_names( (int) $event->post_id, self::organizer_taxonomy() );
			case 'organizer_email':
			case 'organizer_phone':
			case 'organizer_website':
				$terms = wp_get_object_terms( (int) $event->post_id, self::organizer_taxonomy(), [ 'orderby' => 'term_order' ] );
				if ( is_wp_error( $terms ) || ! $terms ) {
					return '';
				}
				return (string) get_term_meta( (int) $terms[0]->term_id, $name, true );
			case 'bookings':
				return '' === (string) $event->event_start_date ? '' : ( ! empty( $event->event_rsvp ) ? 'yes' : 'no' );
			case 'spaces':
				return ! empty( $event->event_rsvp ) && (int) $event->event_spaces > 0 ? (string) (int) $event->event_spaces : '';
			case 'tickets':
				return self::tickets_cell( $event );
			case 'location':
				$location = self::event_location( $event );
				return $location ? (string) $location->location_name : '';
		}
		if ( 0 === strpos( $name, 'location_' ) ) {
			$location = self::event_location( $event );
			return $location ? self::location_cell( $location, $name ) : '';
		}
		return '';
	}

	/**
	 * Physical location of an event.
	 *
	 * @param \EM_Event $event Event.
	 * @return \EM_Location|null
	 */
	private static function event_location( $event ) {
		if ( empty( $event->location_id ) ) {
			return null;
		}
		$location = new \EM_Location( (int) $event->location_id );
		return ! empty( $location->location_id ) ? $location : null;
	}

	/**
	 * Cell of a location field.
	 *
	 * @param \EM_Location $location Location.
	 * @param string       $name     Field.
	 * @return string
	 */
	private static function location_cell( $location, $name ) {
		$value = $location->{$name};
		if ( in_array( $name, [ 'location_latitude', 'location_longitude' ], true ) ) {
			return null === $value || '' === (string) $value || 0.0 === (float) $value ? '' : (string) (float) $value;
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Names of the terms of a post, " | " between them.
	 *
	 * @param int    $post_id  Post.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private static function term_names( $post_id, $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return '';
		}
		$names = wp_get_object_terms( $post_id, $taxonomy, [ 'fields' => 'names' ] );
		return is_wp_error( $names ) ? '' : implode( self::SEPARATOR, array_map( 'strval', $names ) );
	}

	/**
	 * Ticket types of an event as JSON.
	 *
	 * @param \EM_Event $event Event.
	 * @return string
	 */
	private static function tickets_cell( $event ) {
		if ( empty( $event->event_id ) ) {
			return '';
		}
		$out = [];
		foreach ( self::tickets_of( $event ) as $ticket ) {
			$row = [
				'name'   => (string) $ticket->ticket_name,
				'price'  => null === $ticket->ticket_price || '' === (string) $ticket->ticket_price ? '0' : (string) (float) $ticket->ticket_price,
				'spaces' => (int) $ticket->ticket_spaces,
			];
			if ( '' !== (string) $ticket->ticket_description ) {
				$row['description'] = (string) $ticket->ticket_description;
			}
			$out[] = $row;
		}
		return $out ? (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
	}

	/**
	 * Tickets of an event, read from the table.
	 *
	 * @param \EM_Event $event Event.
	 * @return \EM_Ticket[]
	 */
	private static function tickets_of( $event ) {
		if ( empty( $event->event_id ) || ! class_exists( '\EM_Tickets' ) ) {
			return [];
		}
		$tickets = new \EM_Tickets( (int) $event->get_event_id() );
		return array_values( (array) $tickets->tickets );
	}

	// ── Import: cells ────────────────────────────────────────────────────────

	/** {@inheritDoc} */
	public function prepare_value( array $target, $name, $cell, $dry_run ) {
		$post_id = (int) ( $target['id'] ?? 0 );
		$type    = $post_id > 0 ? (string) get_post_type( $post_id ) : (string) ( $target['subtype'] ?? '' );
		if ( ! isset( self::fields( $type )[ $name ] ) ) {
			return new \WP_Error( 'rsl_ie_em_field', __( 'this column is only for Events Manager events and locations', 'import-export-by-rockstarlab' ) );
		}
		$cell = self::cell( $cell );
		if ( in_array( $name, [ 'start', 'end', 'all_day', 'timezone' ], true ) && self::is_recurring_event( $post_id ) ) {
			// One warning for the row (on the start column), the other date cells are left out silently.
			return [
				'value'    => null,
				'display'  => '',
				'warnings' => 'start' === $name ? [ __( 'the event repeats on this site: its recurrence is kept, the dates of the row are not written', 'import-export-by-rockstarlab' ) ] : [],
				'skip'     => true,
			];
		}
		$out  = [
			'value'    => $cell,
			'display'  => $cell,
			'warnings' => [],
		];
		switch ( $name ) {
			case 'start':
			case 'end':
				$parsed = self::parse_datetime( $cell, 'end' === $name );
				if ( ! $parsed ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_date', sprintf( __( '"%s" is not a date and time (write it like 2027-03-15 18:00)', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $parsed;
				$out['display'] = trim( ( $parsed['date'] ?? '' ) . ' ' . ( $parsed['time'] ?? '' ) );
				return $out;
			case 'all_day':
			case 'bookings':
				$bool = self::parse_bool( $cell );
				if ( null === $bool ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_bool', sprintf( __( '"%s" is not yes or no', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $bool;
				$out['display'] = $bool ? 'yes' : 'no';
				return $out;
			case 'timezone':
				$zone = self::parse_timezone( $cell );
				if ( '' === $zone ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_timezone', sprintf( __( '"%s" is not a time zone (write it like Europe/Berlin or UTC+3)', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $zone;
				$out['display'] = $zone;
				return $out;
			case 'recurrence':
				$plain = strtolower( $cell );
				if ( ! self::is_recurring_event( $post_id ) && ! in_array( $plain, [ 'no', 'single', '0', 'false', 'occurrence' ], true ) ) {
					$out['warnings'][] = __( 'the recurrence rule is not imported: the event is saved as a single event on the dates of its row', 'import-export-by-rockstarlab' );
				}
				return $out;
			case 'url':
				$url = esc_url_raw( $cell );
				if ( '' === $url || ! preg_match( '~^https?://[^\s/?#]+~i', $url ) ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_url', sprintf( __( '"%s" is not a web address', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $url;
				$out['display'] = $url;
				return $out;
			case 'categories':
			case 'tags':
			case 'organizers':
				$taxonomy = 'categories' === $name ? EM_TAXONOMY_CATEGORY : ( 'tags' === $name ? EM_TAXONOMY_TAG : self::organizer_taxonomy() );
				$names    = self::split_names( $cell );
				$shown    = [];
				foreach ( $names as $term_name ) {
					$exists  = (bool) get_term_by( 'name', $term_name, $taxonomy );
					/* translators: %s: term name. */
					$shown[] = $exists ? $term_name : sprintf( __( '%s (new)', 'import-export-by-rockstarlab' ), $term_name );
				}
				$out['value']   = $names;
				$out['display'] = implode( self::SEPARATOR, $shown );
				return $out;
			case 'location':
				$found          = self::find_location( $cell, [] );
				$out['value']   = $cell;
				/* translators: %s: location name. */
				$out['display'] = $found ? $cell : sprintf( __( '%s (new)', 'import-export-by-rockstarlab' ), $cell );
				return $out;
			case 'location_country':
				$code = self::country_code( $cell );
				if ( '' === $code ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_country', sprintf( __( '"%s" is not a country (write the two-letter code, like DE)', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = $code;
				$out['display'] = $code;
				return $out;
			case 'location_latitude':
			case 'location_longitude':
				$limit = 'location_latitude' === $name ? 90 : 180;
				$num   = str_replace( ',', '.', $cell );
				if ( ! is_numeric( $num ) || abs( (float) $num ) > $limit ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_coordinate', sprintf( __( '"%s" is not a coordinate', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value']   = (string) (float) $num;
				$out['display'] = $out['value'];
				return $out;
			case 'spaces':
				if ( ! preg_match( '/^\d+$/', $cell ) ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_spaces', sprintf( __( '"%s" is not a whole number', 'import-export-by-rockstarlab' ), $cell ) );
				}
				$out['value'] = (int) $cell;
				return $out;
			case 'tickets':
				$tickets = self::parse_tickets( $cell );
				if ( is_wp_error( $tickets ) ) {
					return $tickets;
				}
				$out['value']   = $tickets;
				$out['display'] = implode( ', ', array_map( static function ( $t ) { return $t['name'] . ' (' . $t['price'] . ', ' . $t['spaces'] . ')'; }, $tickets ) );
				return $out;
			case 'organizer_email':
				if ( ! is_email( $cell ) ) {
					/* translators: %s: value from the file. */
					return new \WP_Error( 'rsl_ie_em_email', sprintf( __( '"%s" is not an email address', 'import-export-by-rockstarlab' ), $cell ) );
				}
				return $out;
			case 'organizer_website':
				$out['value'] = esc_url_raw( $cell );
				return $out;
		}
		$out['value'] = sanitize_text_field( $cell );
		return $out;
	}

	/** {@inheritDoc} */
	public function save_value( array $target, $name, $value ) {
		$post_id = (int) ( $target['id'] ?? 0 );
		if ( $post_id < 1 ) {
			return new \WP_Error( 'rsl_ie_em_target', __( 'the event was not saved', 'import-export-by-rockstarlab' ) );
		}
		self::$pending[ $post_id ][ $name ] = $value;
		return true;
	}

	/**
	 * A cell without the apostrophe a spreadsheet export puts before +, -, = and @.
	 *
	 * @param mixed $value Cell.
	 * @return string
	 */
	private static function cell( $value ) {
		return trim( (string) preg_replace( "/^\\\\*'(?=[=+\\-@])/", '', (string) $value ) );
	}

	/**
	 * Names of a cell: " | " or "|" between them, or a JSON list.
	 *
	 * @param string $cell Cell.
	 * @return string[]
	 */
	private static function split_names( $cell ) {
		return array_values( array_unique( Field_Providers::split_list( $cell ) ) );
	}

	/**
	 * Date and time of a cell, in the formats spreadsheets and other plugins write.
	 * 2027-03-15 18:00, 2027-03-15T18:00:00, 15.03.2027 18:00, 03/15/2027 6:00 PM, 2027-03-15 (no time).
	 * An end may be a time alone (the start date).
	 *
	 * @param string $cell     Cell.
	 * @param bool   $time_only Allow a time without a date.
	 * @return array|null [ 'date' => Y-m-d|null, 'time' => H:i:s|null ].
	 */
	public static function parse_datetime( $cell, $time_only = false ) {
		$cell = trim( preg_replace( '/\s+/', ' ', (string) $cell ) );
		if ( '' === $cell ) {
			return null;
		}
		// 2027-03-15T18:00:00+02:00, 2027-03-15 18:00:00 UTC: the clock time as written.
		$cell = (string) preg_replace( '/(\d)T(\d)/', '$1 $2', $cell );
		$cell = (string) preg_replace( '/(:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2}| UTC)$/i', '$1', $cell );
		$dates = [ 'Y-m-d', 'Y/m/d', 'd.m.Y', 'd.m.y', 'm/d/Y', 'd/m/Y' ];
		$times = [ 'H:i:s', 'H:i', 'g:i A', 'g:i a', 'g:iA', 'g:ia', 'h:i A', 'g A', 'gA' ];
		if ( $time_only ) {
			foreach ( $times as $time_format ) {
				$time = self::exact( $time_format, $cell );
				if ( $time ) {
					return [
						'date' => null,
						'time' => $time->format( 'H:i:s' ),
					];
				}
			}
		}
		foreach ( $dates as $date_format ) {
			// 03/15/2027 is m/d/Y; 15/03/2027 can only be d/m/Y.
			$date = self::exact( $date_format, $cell );
			if ( $date ) {
				return [
					'date' => $date->format( 'Y-m-d' ),
					'time' => null,
				];
			}
			foreach ( $times as $time_format ) {
				$both = self::exact( $date_format . ' ' . $time_format, $cell );
				if ( $both ) {
					return [
						'date' => $both->format( 'Y-m-d' ),
						'time' => $both->format( 'H:i:s' ),
					];
				}
			}
		}
		return null;
	}

	/**
	 * Date of a cell in exactly this format (no overflow such as February 30).
	 *
	 * @param string $format Format.
	 * @param string $cell   Cell.
	 * @return \DateTimeImmutable|null
	 */
	private static function exact( $format, $cell ) {
		$date = \DateTimeImmutable::createFromFormat( '!' . $format, $cell, new \DateTimeZone( 'UTC' ) );
		if ( ! $date ) {
			return null;
		}
		$errors = \DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}
		// The same text again, leading zeros aside: no part of the cell was ignored.
		$plain = static function ( $text ) {
			return strtolower( (string) preg_replace( '/(?<!\d)0+(?=\d)/', '', (string) $text ) );
		};
		return $plain( $date->format( $format ) ) === $plain( $cell ) ? $date : null;
	}

	/**
	 * Yes or no of a cell.
	 *
	 * @param string $cell Cell.
	 * @return bool|null
	 */
	private static function parse_bool( $cell ) {
		$cell = strtolower( trim( (string) $cell ) );
		if ( in_array( $cell, [ 'yes', 'y', '1', 'true', 'on', 'да', 'так' ], true ) ) {
			return true;
		}
		if ( in_array( $cell, [ 'no', 'n', '0', 'false', 'off', 'нет', 'ні' ], true ) ) {
			return false;
		}
		return null;
	}

	/**
	 * Time zone name of a cell: an identifier (Europe/Berlin) or an offset (UTC+3, +03:00).
	 *
	 * @param string $cell Cell.
	 * @return string '' when the cell is not a time zone.
	 */
	private static function parse_timezone( $cell ) {
		$cell = trim( (string) $cell );
		if ( in_array( $cell, timezone_identifiers_list(), true ) || 'UTC' === strtoupper( $cell ) ) {
			return 'UTC' === strtoupper( $cell ) ? 'UTC' : $cell;
		}
		if ( preg_match( '/^(?:UTC|GMT)?\s*([+-])(\d{1,2})(?::?(\d{2}))?$/i', $cell, $m ) && (int) $m[2] <= 14 ) {
			// Events Manager writes offsets as UTC+03:00.
			return sprintf( 'UTC%s%02d:%02d', $m[1], (int) $m[2], isset( $m[3] ) ? (int) $m[3] : 0 );
		}
		return '';
	}

	/**
	 * Two-letter country code of a cell (a code or a country name of Events Manager's list).
	 *
	 * @param string $cell Cell.
	 * @return string
	 */
	private static function country_code( $cell ) {
		$countries = function_exists( 'em_get_countries' ) ? (array) em_get_countries() : [];
		$upper     = strtoupper( trim( $cell ) );
		if ( isset( $countries[ $upper ] ) ) {
			return $upper;
		}
		foreach ( $countries as $code => $country ) {
			if ( 0 === strcasecmp( (string) $country, trim( $cell ) ) ) {
				return (string) $code;
			}
		}
		return '';
	}

	/**
	 * Ticket types of a cell: a JSON list of { name, price, spaces, description }.
	 *
	 * @param string $cell Cell.
	 * @return array|\WP_Error
	 */
	private static function parse_tickets( $cell ) {
		$data = json_decode( $cell, true );
		if ( is_array( $data ) && isset( $data['name'] ) ) {
			$data = [ $data ];
		}
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'rsl_ie_em_tickets', __( 'tickets must be a JSON list like [{"name":"Standard","price":10,"spaces":50}]', 'import-export-by-rockstarlab' ) );
		}
		$out = [];
		foreach ( $data as $ticket ) {
			$name = is_array( $ticket ) ? trim( (string) ( $ticket['name'] ?? '' ) ) : '';
			if ( '' === $name ) {
				return new \WP_Error( 'rsl_ie_em_tickets', __( 'every ticket needs a name', 'import-export-by-rockstarlab' ) );
			}
			$price  = str_replace( ',', '.', (string) ( $ticket['price'] ?? '0' ) );
			$spaces = (string) ( $ticket['spaces'] ?? '10' );
			if ( '' === $price ) {
				$price = '0';
			}
			if ( ! is_numeric( $price ) || (float) $price < 0 || ! preg_match( '/^\d+$/', $spaces ) ) {
				/* translators: %s: ticket name. */
				return new \WP_Error( 'rsl_ie_em_tickets', sprintf( __( 'ticket "%s": the price must be a number and the spaces a whole number', 'import-export-by-rockstarlab' ), $name ) );
			}
			$out[] = [
				'name'        => sanitize_text_field( $name ),
				'price'       => (string) (float) $price,
				'spaces'      => max( 1, (int) $spaces ),
				'description' => isset( $ticket['description'] ) ? sanitize_textarea_field( (string) $ticket['description'] ) : null,
			];
		}
		return $out;
	}

	// ── Import: rows ─────────────────────────────────────────────────────────

	/**
	 * Filter rsl_ie_import_item: an event or location row is about to be saved. Its "_event_id" and
	 * "_location_id" custom fields (IDs of the other site, e.g. from a "post_meta" column) are
	 * dropped: this site's IDs are found after the save.
	 *
	 * @param array $item     Row.
	 * @param mixed $importer Importer.
	 * @return array
	 */
	public static function import_item( $item, $importer = null ) {
		if ( ! is_array( $item ) || ! self::plugin_active() || ! is_object( $importer ) || ! method_exists( $importer, 'field_provider_target' ) ) {
			return $item;
		}
		$target = (array) $importer->field_provider_target( 0 );
		if ( ! in_array( (string) ( $target['subtype'] ?? '' ), [ self::event_type(), self::location_type() ], true ) ) {
			return $item;
		}
		if ( ! ( method_exists( $importer, 'is_dry_run' ) && $importer->is_dry_run() ) ) {
			self::$importing = true;
		}
		if ( isset( $item['post_meta'] ) && is_array( $item['post_meta'] ) ) {
			unset( $item['post_meta']['_event_id'], $item['post_meta']['_location_id'] );
		}
		return $item;
	}

	/**
	 * Action save_post, priority 0: while an import row is saved, hold back Events Manager's own
	 * handler (priority 1). The row is written to its tables in item_saved().
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	public static function hold_em_save_post( $post_id ) {
		if ( ! self::$importing || ! in_array( get_post_type( $post_id ), [ self::event_type(), self::location_type() ], true ) ) {
			return;
		}
		$GLOBALS['EM_SAVING_EVENT']    = true;
		$GLOBALS['EM_SAVING_LOCATION'] = true;
	}

	/**
	 * Action save_post, priority 2: let Events Manager's handler run again.
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	public static function release_em_save_post( $post_id ) {
		if ( ! self::$importing || ! in_array( get_post_type( $post_id ), [ self::event_type(), self::location_type() ], true ) ) {
			return;
		}
		$GLOBALS['EM_SAVING_EVENT']    = false;
		$GLOBALS['EM_SAVING_LOCATION'] = false;
	}

	/**
	 * After an import row is saved: write the event (or location) to Events Manager.
	 *
	 * @param int   $id       Saved post.
	 * @param array $item     Row.
	 * @param mixed $importer Importer.
	 * @return void
	 */
	public static function item_saved( $id, $item = [], $importer = null ) {
		unset( $item );
		self::$importing = false;
		$id              = (int) $id;
		if ( ! self::plugin_active() || ! in_array( get_post_type( $id ), [ self::event_type(), self::location_type() ], true ) ) {
			return;
		}
		$job = is_object( $importer ) && method_exists( $importer, 'get_job_id' ) ? (int) $importer->get_job_id() : 0;
		$row = is_object( $importer ) && method_exists( $importer, 'get_current_row' ) ? (int) $importer->get_current_row() : 0;
		self::flush( $id, $job, $row );
	}

	/**
	 * At the end of the request: cells saved outside an import (the table editor).
	 *
	 * @return void
	 */
	public static function flush_all() {
		foreach ( array_keys( self::$pending ) as $post_id ) {
			self::flush( (int) $post_id, 0, 0 );
		}
	}

	/**
	 * Write the cells of one post.
	 *
	 * @param int $post_id Post.
	 * @param int $job     Job (log).
	 * @param int $row     Row (log).
	 * @return void
	 */
	public static function flush( $post_id, $job = 0, $row = 0 ) {
		$cells = self::$pending[ $post_id ] ?? [];
		unset( self::$pending[ $post_id ] );
		if ( ! self::plugin_active() || ! get_post( $post_id ) ) {
			return;
		}
		$warn  = static function ( $message ) use ( $job, $row ) {
			if ( $job > 0 ) {
				Job_Log::write(
					$job,
					'warning',
					/* translators: 1: row number, 2: problem. */
					sprintf( __( 'Row %1$d: Events Manager: %2$s', 'import-export-by-rockstarlab' ), $row, $message )
				);
			}
		};
		$allow = static function () {
			return true;
		};
		// The import already checked the user; a background run has no current user.
		add_filter( 'em_object_can_manage', $allow, 100 );
		add_filter( 'em_event_can_manage', $allow, 100 );
		try {
			if ( self::location_type() === get_post_type( $post_id ) ) {
				self::save_location_post( $post_id, $cells );
			} else {
				self::save_event( $post_id, $cells, $warn );
			}
		} finally {
			remove_filter( 'em_object_can_manage', $allow, 100 );
			remove_filter( 'em_event_can_manage', $allow, 100 );
			unset( self::$export_cache[ $post_id ] );
		}
	}

	/**
	 * A location post of the import: its address into Events Manager.
	 *
	 * @param int   $post_id Location post.
	 * @param array $cells   Prepared cells.
	 * @return void
	 */
	private static function save_location_post( $post_id, array $cells ) {
		self::fix_id_meta( $post_id, '_location_id', EM_LOCATIONS_TABLE, 'location_id' );
		$location = new \EM_Location( $post_id, 'post_id' );
		foreach ( $cells as $name => $value ) {
			if ( 0 === strpos( $name, 'location_' ) ) {
				$location->{$name} = $value;
			}
		}
		$location->location_name = get_the_title( $post_id );
		$location->save_meta();
		self::forget( 'em_locations', (int) $location->location_id, $post_id );
	}

	/**
	 * Point an "_event_id" / "_location_id" custom field to this site's table row of the post.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key.
	 * @param string $table   Table.
	 * @param string $column  ID column.
	 * @return void
	 */
	private static function fix_id_meta( $post_id, $key, $table, $column ) {
		global $wpdb;
		$blog = is_multisite() && defined( 'EM_MS_GLOBAL' ) && EM_MS_GLOBAL ? $wpdb->prepare( ' AND blog_id = %d', get_current_blog_id() ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Events Manager's own table; table and column are constants.
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE post_id = %d{$blog} ORDER BY {$column} LIMIT 1", $post_id ) );
		if ( $id > 0 ) {
			update_post_meta( $post_id, $key, $id );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	/**
	 * Drop the cached copy Events Manager keeps of an event or location.
	 *
	 * @param string $group   Cache group.
	 * @param int    $id      Event or location ID.
	 * @param int    $post_id Post.
	 * @return void
	 */
	private static function forget( $group, $id, $post_id ) {
		if ( $id > 0 ) {
			wp_cache_delete( $id, $group );
		}
		wp_cache_delete( $post_id, $group . '_ids' );
	}

	/**
	 * An event post of the import: dates, location, terms and tickets through Events Manager.
	 *
	 * @param int      $post_id Event post.
	 * @param array    $cells   Prepared cells.
	 * @param callable $warn    Logger.
	 * @return void
	 */
	private static function save_event( $post_id, array $cells, callable $warn ) {
		self::fix_id_meta( $post_id, '_event_id', EM_EVENTS_TABLE, 'event_id' );
		self::forget( 'em_events', (int) get_post_meta( $post_id, '_event_id', true ), $post_id );
		$event     = new \EM_Event( $post_id, 'post_id' );
		$had_dates = '' !== (string) $event->event_start_date;
		// The warnings about recurrence come from prepare_value() (the same text in the dry run and the Jobs Log).
		if ( $event->is_recurring( true ) ) {
			unset( $cells['start'], $cells['end'], $cells['all_day'], $cells['timezone'] );
		}

		$dates = self::row_dates( $event, $cells );
		if ( is_wp_error( $dates ) ) {
			$warn( $dates->get_error_message() );
			$dates = null;
		}
		if ( $dates ) {
			$event->event_type = $event->is_recurring( true ) ? $event->event_type : 'single';
			$event->set_timezone( $dates['timezone'] );
			$event->event_all_day    = $dates['all_day'] ? 1 : 0;
			$event->event_start_date = $dates['start_date'];
			$event->event_end_date   = $dates['end_date'];
			$event->event_start_time = $dates['start_time'];
			$event->event_end_time   = $dates['end_time'];
			$event->event_start      = null;
			$event->event_end        = null;
		} elseif ( $had_dates ) {
			// Refresh the UTC copies in case the row changed the time zone only through the custom fields.
			$event->set_timezone( (string) $event->event_timezone );
		}
		if ( '' === (string) $event->event_start_date ) {
			$warn( __( 'the event has no start date, so it is saved as a draft (Events Manager does not list events without dates)', 'import-export-by-rockstarlab' ) );
			if ( 'draft' !== get_post_status( $post_id ) && 'trash' !== get_post_status( $post_id ) ) {
				wp_update_post(
					[
						'ID'          => $post_id,
						'post_status' => 'draft',
					]
				);
			}
			// The draft still keeps the location and the terms of its row: once the dates are fixed
			// (in Events Manager or by a new import) the event is complete.
			if ( isset( $cells['location'] ) ) {
				$location_id = self::location_for( (string) $cells['location'], $cells, $warn );
				if ( $location_id > 0 ) {
					update_post_meta( $post_id, '_location_id', $location_id );
				}
			}
			self::save_terms( $post_id, $cells );
			return;
		}

		// Location: by name (found or created), or the address of the event's current location.
		if ( isset( $cells['location'] ) ) {
			$location_id = self::location_for( (string) $cells['location'], $cells, $warn );
			if ( $location_id > 0 ) {
				$event->location_id = $location_id;
				$event->location    = null;
				if ( 'url' !== (string) $event->event_location_type ) {
					$event->event_location_type = null;
				}
			}
		} elseif ( self::has_location_cells( $cells ) ) {
			if ( ! empty( $event->location_id ) ) {
				self::update_location( new \EM_Location( (int) $event->location_id ), $cells );
			} else {
				$warn( __( 'the location address was not saved: the row has no location name', 'import-export-by-rockstarlab' ) );
			}
		}
		if ( empty( $event->location_id ) ) {
			$event->location_id = 0;
		}
		if ( isset( $cells['url'] ) ) {
			$event->event_location_type = 'url';
			$event->event_location      = null;
			$link                       = $event->get_event_location();
			if ( $link ) {
				$link->url  = (string) $cells['url'];
				$link->text = (string) $cells['url'];
			}
		}
		if ( isset( $cells['bookings'] ) ) {
			$event->event_rsvp = $cells['bookings'] ? 1 : 0;
		} elseif ( ! empty( $cells['tickets'] ) ) {
			$event->event_rsvp = 1;
		}
		if ( isset( $cells['spaces'] ) ) {
			$event->event_spaces = (int) $cells['spaces'];
		}

		$post = get_post( $post_id );
		// Events Manager 7 lists only events of an archetype (the post type) and of a type.
		if ( empty( $event->event_archetype ) ) {
			$event->event_archetype = class_exists( '\EM\Archetypes' ) && \EM\Archetypes::get_from_cpt( $post->post_type ) ? \EM\Archetypes::get_from_cpt( $post->post_type ) : self::event_type();
		}
		if ( empty( $event->event_type ) ) {
			$event->event_type = 'single';
		}
		$event->event_name  = $post->post_title;
		$event->event_slug  = $post->post_name;
		$event->post_status = $post->post_status;
		$saved              = $event->save_meta();
		if ( ! $saved ) {
			$warn( wp_strip_all_tags( implode( ' ', array_map( 'strval', (array) $event->get_errors() ) ) ) );
		}

		self::save_terms( $post_id, $cells );
		if ( ! empty( $cells['tickets'] ) && ! empty( $event->event_id ) ) {
			self::save_tickets( $event, (array) $cells['tickets'], $warn );
		}
		self::forget( 'em_events', (int) $event->event_id, $post_id );
	}

	/**
	 * Categories, tags and organizers of an event from the row (missing terms are created).
	 *
	 * @param int   $post_id Event post.
	 * @param array $cells   Prepared cells.
	 * @return void
	 */
	private static function save_terms( $post_id, array $cells ) {
		foreach ( [ 'categories' => EM_TAXONOMY_CATEGORY, 'tags' => EM_TAXONOMY_TAG ] as $name => $taxonomy ) {
			if ( isset( $cells[ $name ] ) && taxonomy_exists( $taxonomy ) ) {
				wp_set_object_terms( $post_id, self::term_ids( (array) $cells[ $name ], $taxonomy ), $taxonomy );
			}
		}
		if ( isset( $cells['organizers'] ) && taxonomy_exists( self::organizer_taxonomy() ) ) {
			$ids = self::term_ids( (array) $cells['organizers'], self::organizer_taxonomy() );
			wp_set_object_terms( $post_id, $ids, self::organizer_taxonomy() );
			if ( $ids ) {
				foreach ( [ 'organizer_email', 'organizer_phone', 'organizer_website' ] as $key ) {
					if ( isset( $cells[ $key ] ) && '' !== (string) $cells[ $key ] ) {
						update_term_meta( $ids[0], $key, (string) $cells[ $key ] );
					}
				}
			}
		}
	}

	/**
	 * Start, end and time zone of an event after a row: the row's cells over the stored values.
	 *
	 * @param \EM_Event $event Event.
	 * @param array     $cells Prepared cells.
	 * @return array|\WP_Error|null Null when the row does not change the dates.
	 */
	public static function row_dates( $event, array $cells ) {
		if ( ! array_intersect( [ 'start', 'end', 'all_day', 'timezone' ], array_keys( $cells ) ) ) {
			return null;
		}
		$timezone = (string) ( $cells['timezone'] ?? '' );
		if ( '' === $timezone ) {
			$timezone = '' !== (string) $event->event_start_date ? (string) $event->event_timezone : self::default_timezone();
		}
		$start = $cells['start'] ?? null;
		if ( null === $start || empty( $start['date'] ) ) {
			if ( '' === (string) $event->event_start_date ) {
				return new \WP_Error( 'rsl_ie_em_no_start', __( 'the row has no start date, the dates were not saved', 'import-export-by-rockstarlab' ) );
			}
			$start = [
				'date' => (string) $event->event_start_date,
				'time' => (string) $event->event_start_time,
			];
		}
		$all_day = array_key_exists( 'all_day', $cells ) ? (bool) $cells['all_day'] : ( isset( $cells['start'] ) ? null === $start['time'] : ! empty( $event->event_all_day ) );
		$end     = $cells['end'] ?? null;
		if ( null === $end ) {
			if ( isset( $cells['start'] ) || '' === (string) $event->event_end_date ) {
				// A new start without an end: the event ends on the same day, as Events Manager does.
				$end = [
					'date' => $start['date'],
					'time' => null === $start['time'] ? null : $start['time'],
				];
			} else {
				$end = [
					'date' => (string) $event->event_end_date,
					'time' => (string) $event->event_end_time,
				];
			}
		} elseif ( empty( $end['date'] ) ) {
			$end['date'] = $start['date'];
		}
		$start_time = $all_day ? '00:00:00' : ( null !== $start['time'] ? $start['time'] : '00:00:00' );
		$end_time   = $all_day ? '23:59:59' : ( null !== $end['time'] ? $end['time'] : $start_time );
		if ( $end['date'] . ' ' . $end_time < $start['date'] . ' ' . $start_time ) {
			return new \WP_Error(
				'rsl_ie_em_end_before_start',
				/* translators: 1: start, 2: end. */
				sprintf( __( 'the event ends (%2$s) before it starts (%1$s), the dates were not saved', 'import-export-by-rockstarlab' ), $start['date'] . ' ' . $start_time, $end['date'] . ' ' . $end_time )
			);
		}
		return [
			'timezone'   => $timezone,
			'all_day'    => $all_day,
			'start_date' => $start['date'],
			'start_time' => $start_time,
			'end_date'   => $end['date'],
			'end_time'   => $end_time,
		];
	}

	/**
	 * Time zone of a new event: Events Manager's default, else the site's.
	 *
	 * @return string
	 */
	private static function default_timezone() {
		$zone = (string) self::em_option( 'dbem_timezone_default' );
		if ( '' === $zone ) {
			$zone = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		}
		return $zone;
	}

	/**
	 * Whether the row has location address cells.
	 *
	 * @param array $cells Cells.
	 * @return bool
	 */
	private static function has_location_cells( array $cells ) {
		foreach ( array_keys( $cells ) as $name ) {
			if ( 0 === strpos( $name, 'location_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Location of this site with the name (the one with the same address first), or null.
	 *
	 * @param string $name  Location name.
	 * @param array  $cells Cells of the row (address).
	 * @return \EM_Location|null
	 */
	private static function find_location( $name, array $cells ) {
		global $wpdb;
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lookup by exact title, like the Events Calendar venues.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY ID LIMIT 20", self::location_type(), $name ) );
		$first = null;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$location = new \EM_Location( $id, 'post_id' );
			if ( empty( $location->location_id ) ) {
				continue;
			}
			if ( ! isset( $cells['location_address'] ) || 0 === strcasecmp( trim( (string) $location->location_address ), trim( (string) $cells['location_address'] ) ) ) {
				return $location;
			}
			$first = $first ? $first : $location;
		}
		return $first;
	}

	/**
	 * Location ID for a name: found (its address updated from the row) or created.
	 *
	 * @param string   $name  Location name.
	 * @param array    $cells Cells of the row.
	 * @param callable $warn  Logger.
	 * @return int
	 */
	private static function location_for( $name, array $cells, callable $warn ) {
		$location = self::find_location( $name, $cells );
		if ( $location ) {
			self::update_location( $location, $cells );
			return (int) $location->location_id;
		}
		$location                = new \EM_Location();
		$location->location_name = $name;
		foreach ( $cells as $key => $value ) {
			if ( 0 === strpos( $key, 'location_' ) ) {
				$location->{$key} = $value;
			}
		}
		$location->force_status = 'publish';
		if ( ! $location->save() || empty( $location->location_id ) ) {
			/* translators: 1: location name, 2: reason. */
			$warn( sprintf( __( 'the location "%1$s" could not be created: %2$s', 'import-export-by-rockstarlab' ), $name, wp_strip_all_tags( implode( ' ', array_map( 'strval', (array) $location->get_errors() ) ) ) ) );
			return 0;
		}
		return (int) $location->location_id;
	}

	/**
	 * Write the address cells of a row into a location when they differ.
	 *
	 * @param \EM_Location $location Location.
	 * @param array        $cells    Cells.
	 * @return void
	 */
	private static function update_location( $location, array $cells ) {
		if ( empty( $location->location_id ) ) {
			return;
		}
		$changed = false;
		foreach ( $cells as $key => $value ) {
			if ( 0 === strpos( $key, 'location_' ) && (string) $location->{$key} !== (string) $value ) {
				$location->{$key} = $value;
				$changed          = true;
			}
		}
		if ( $changed ) {
			$location->save_meta();
			self::forget( 'em_locations', (int) $location->location_id, (int) $location->post_id );
		}
	}

	/**
	 * Term IDs for names (a missing term is created).
	 *
	 * @param string[] $names    Names.
	 * @param string   $taxonomy Taxonomy.
	 * @return int[]
	 */
	private static function term_ids( array $names, $taxonomy ) {
		$ids = [];
		foreach ( $names as $name ) {
			$term = get_term_by( 'name', $name, $taxonomy );
			if ( ! $term ) {
				$made = wp_insert_term( $name, $taxonomy );
				$term = is_wp_error( $made ) ? null : get_term( (int) $made['term_id'], $taxonomy );
			}
			if ( $term && ! is_wp_error( $term ) ) {
				$ids[] = (int) $term->term_id;
			}
		}
		return $ids;
	}

	/**
	 * Ticket types of a row: a ticket with the same name is updated, a new name is added.
	 * Tickets not in the cell are kept (they may have bookings).
	 *
	 * @param \EM_Event $event   Event.
	 * @param array     $tickets Parsed tickets.
	 * @param callable  $warn    Logger.
	 * @return void
	 */
	private static function save_tickets( $event, array $tickets, callable $warn ) {
		$existing = [];
		foreach ( self::tickets_of( $event ) as $ticket ) {
			$existing[ strtolower( (string) $ticket->ticket_name ) ] = $ticket;
		}
		foreach ( $tickets as $data ) {
			$ticket = $existing[ strtolower( $data['name'] ) ] ?? new \EM_Ticket();
			if ( empty( $ticket->ticket_id ) ) {
				$ticket->ticket_status = 1;
			} elseif ( (string) (float) $ticket->ticket_price === $data['price'] && (int) $ticket->ticket_spaces === (int) $data['spaces'] && ( null === $data['description'] || (string) $ticket->ticket_description === $data['description'] ) ) {
				continue;
			}
			$ticket->event_id     = (int) $event->get_event_id();
			$ticket->ticket_name  = $data['name'];
			$ticket->ticket_price = (float) $data['price'];
			$ticket->ticket_spaces = (int) $data['spaces'];
			if ( null !== $data['description'] ) {
				$ticket->ticket_description = $data['description'];
			}
			if ( ! $ticket->save() ) {
				/* translators: 1: ticket name, 2: reason. */
				$warn( sprintf( __( 'the ticket "%1$s" was not saved: %2$s', 'import-export-by-rockstarlab' ), $data['name'], wp_strip_all_tags( implode( ' ', array_map( 'strval', (array) $ticket->get_errors() ) ) ) ) );
			}
		}
	}

	// ── Dry run ──────────────────────────────────────────────────────────────

	/**
	 * Filter rsl_ie_dry_run_fields: whether the dates of the row can be saved (end after start, a
	 * start date for a new event). The cells themselves are listed by Field_Providers.
	 *
	 * @param array         $fields   Fields of the dry run row.
	 * @param array         $item     Row.
	 * @param \WP_Post|null $before   Existing post.
	 * @param mixed         $importer Importer.
	 * @return array
	 */
	public static function dry_run_fields( $fields, $item, $before = null, $importer = null ) {
		if ( ! self::plugin_active() || ! is_object( $importer ) || ! method_exists( $importer, 'field_provider_target' ) ) {
			return $fields;
		}
		$target = Field_Providers::target( (array) $importer->field_provider_target( $before ? (int) $before->ID : 0 ) );
		if ( self::event_type() !== $target['subtype'] ) {
			return $fields;
		}
		$provider = new self();
		$prefix   = $provider->column_prefix();
		$cells    = [];
		foreach ( (array) ( $item[ Field_Providers::ITEM_KEY ] ?? [] ) as $column => $cell ) {
			$name = 0 === strpos( (string) $column, $prefix ) ? substr( (string) $column, strlen( $prefix ) ) : '';
			if ( in_array( $name, [ 'start', 'end', 'all_day', 'timezone' ], true ) ) {
				$prepared = $provider->prepare_value( $target, $name, (string) $cell, true );
				if ( ! is_wp_error( $prepared ) && empty( $prepared['skip'] ) ) {
					$cells[ $name ] = $prepared['value'];
				}
			}
		}
		$event = $before ? new \EM_Event( (int) $before->ID, 'post_id' ) : new \EM_Event();
		$dates = self::row_dates( $event, $cells );
		if ( null === $dates && '' === (string) $event->event_start_date && ! isset( $cells['start'] ) ) {
			$dates = new \WP_Error( 'rsl_ie_em_no_start', __( 'the event has no start date, so it is saved as a draft (Events Manager does not list events without dates)', 'import-export-by-rockstarlab' ) );
		}
		if ( is_wp_error( $dates ) ) {
			$fields[] = [
				'field'   => $provider->label() . ': ' . __( 'Event dates', 'import-export-by-rockstarlab' ),
				'old'     => $before && '' !== (string) $event->event_start_date ? $event->event_start_date . ' ' . $event->event_start_time . ' - ' . $event->event_end_date . ' ' . $event->event_end_time : null,
				/* translators: %s: reason. */
				'new'     => sprintf( __( 'not changed: %s', 'import-export-by-rockstarlab' ), $dates->get_error_message() ),
				'changed' => false,
			];
		}
		return $fields;
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Organizer taxonomy of Events Manager 7 (exists when organizers are turned on).
	 *
	 * @return string
	 */
	private static function organizer_taxonomy() {
		return class_exists( '\EM\Organizers' ) ? (string) \EM\Organizers::TAXONOMY : 'event-organizers';
	}

	/**
	 * Option of Events Manager.
	 *
	 * @param string $name Option.
	 * @return mixed
	 */
	private static function em_option( $name ) {
		return function_exists( 'em_get_option' ) ? em_get_option( $name ) : get_option( $name );
	}
}
