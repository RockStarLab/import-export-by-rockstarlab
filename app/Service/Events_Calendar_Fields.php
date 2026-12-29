<?php
/** The Events Calendar events in export and import files. */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * An event keeps its venue and organizers as post IDs of this site, and The Events Calendar
 * lists an event only after it has written the UTC dates, the duration and the occurrence row.
 * Export writes the venue and organizer names (plus their address and contacts); import finds
 * or creates the venue and organizers by name and saves the event through The Events Calendar,
 * so the event shows in the calendar on the new site.
 */
class Events_Calendar_Fields {
	const POST_TYPE = 'tribe_events';

	/** Columns with the venue and organizer details (export and import). */
	const VENUE_FIELDS = array(
		'event_venue_address'  => '_VenueAddress',
		'event_venue_city'     => '_VenueCity',
		'event_venue_state'    => '_VenueStateProvince',
		'event_venue_zip'      => '_VenueZip',
		'event_venue_country'  => '_VenueCountry',
		'event_venue_phone'    => '_VenuePhone',
		'event_venue_website'  => '_VenueURL',
	);

	const ORGANIZER_FIELDS = array(
		'event_organizer_email'   => '_OrganizerEmail',
		'event_organizer_phone'   => '_OrganizerPhone',
		'event_organizer_website' => '_OrganizerWebsite',
	);

	/** Event fields added to the default export columns. */
	const EVENT_FIELDS = array( '_EventStartDate', '_EventEndDate', '_EventAllDay', '_EventTimezone', '_EventVenueID', '_EventOrganizerID', '_EventCost', '_EventCurrencySymbol', '_EventURL' );

	/** Separator between several organizers in one cell. */
	const SEPARATOR = ' | ';

	/** Content Sync payload key with the venue and organizers of a pushed or pulled event. */
	const SYNC_KEY = 'rsl_ie_tec_event';

	public static function register() {
		add_filter( 'rsl_ie_export_default_fields', array( __CLASS__, 'default_fields' ), 10, 2 );
		add_action( 'rsl_ie_import_item_saved', array( __CLASS__, 'imported' ), 10, 2 );
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'sync_payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_posts_received', array( __CLASS__, 'sync_batch_received' ), 10, 2 );
	}

	/**
	 * Sender: the venue and organizer IDs of an event mean nothing on the other site, so send
	 * them as names with their details, the same as an export row.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Event.
	 * @return array
	 */
	public static function sync_payload( $post_data, $post ) {
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type || ! self::active() ) {
			return $post_data;
		}
		$row = array();
		foreach ( array( '_EventVenueID', '_EventOrganizerID' ) as $field ) {
			$row[ $field ] = (string) self::export_value( $field, $post->ID );
		}
		foreach ( array_merge( array_keys( self::VENUE_FIELDS ), array_keys( self::ORGANIZER_FIELDS ) ) as $column ) {
			$value = self::export_value( $column, $post->ID );
			if ( null !== $value && '' !== (string) $value ) {
				$row[ $column ] = (string) $value;
			}
		}
		$post_data[ self::SYNC_KEY ] = $row;
		return $post_data;
	}

	/**
	 * Receiver: after the batch is saved with its meta (the raw venue and organizer IDs of the
	 * other site included), fix each received event.
	 *
	 * @param array $map        Source post ID => local post ID.
	 * @param array $posts_data Received posts.
	 */
	public static function sync_batch_received( $map, $posts_data ) {
		if ( ! is_array( $map ) || ! is_array( $posts_data ) ) {
			return;
		}
		foreach ( $posts_data as $post_data ) {
			$source = is_array( $post_data ) ? (int) ( $post_data['ID'] ?? 0 ) : 0;
			if ( $source && ! empty( $map[ $source ] ) ) {
				self::sync_received( (int) $map[ $source ], $post_data );
			}
		}
	}

	/**
	 * Receiver: find or create the venue and organizers by name and save the event through
	 * The Events Calendar, so it is listed in the calendar of this site.
	 *
	 * @param int   $post_id   Local event.
	 * @param array $post_data Received post.
	 */
	public static function sync_received( $post_id, $post_data ) {
		$row = is_array( $post_data ) ? ( $post_data[ self::SYNC_KEY ] ?? null ) : null;
		if ( ! is_array( $row ) || self::POST_TYPE !== get_post_type( (int) $post_id ) || ! self::active() ) {
			return;
		}
		$meta = array();
		foreach ( $row as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$meta[ (string) $key ] = sanitize_text_field( (string) $value );
			}
		}
		self::imported( (int) $post_id, array( 'post_meta' => $meta ) );
	}

	public static function active() {
		return function_exists( 'tribe_events' ) && post_type_exists( self::POST_TYPE );
	}

	/** Event, venue and organizer columns for an export of events. */
	public static function default_fields( $fields, $post_type ) {
		if ( self::POST_TYPE !== $post_type || ! self::active() ) {
			return $fields;
		}
		return array_values( array_unique( array_merge( (array) $fields, self::EVENT_FIELDS, array_keys( self::VENUE_FIELDS ), array_keys( self::ORGANIZER_FIELDS ) ) ) );
	}

	/**
	 * Export value of an event field, or null when the field is not one of these.
	 *
	 * @param string $field   Column.
	 * @param int    $post_id Event ID.
	 * @return string|null
	 */
	public static function export_value( $field, $post_id ) {
		if ( self::POST_TYPE !== get_post_type( $post_id ) || ! self::active() ) {
			return null;
		}
		if ( '_EventVenueID' === $field ) {
			$id = (int) get_post_meta( $post_id, '_EventVenueID', true );
			return $id > 0 ? (string) get_post_field( 'post_title', $id, 'raw' ) : '';
		}
		if ( '_EventOrganizerID' === $field ) {
			return implode( self::SEPARATOR, array_map( static function ( $id ) { return (string) get_post_field( 'post_title', $id, 'raw' ); }, self::organizer_ids( $post_id ) ) );
		}
		if ( isset( self::VENUE_FIELDS[ $field ] ) ) {
			$id = (int) get_post_meta( $post_id, '_EventVenueID', true );
			return $id > 0 ? (string) get_post_meta( $id, self::VENUE_FIELDS[ $field ], true ) : '';
		}
		if ( isset( self::ORGANIZER_FIELDS[ $field ] ) ) {
			$ids = self::organizer_ids( $post_id );
			return $ids ? (string) get_post_meta( $ids[0], self::ORGANIZER_FIELDS[ $field ], true ) : '';
		}
		return null;
	}

	/**
	 * Import columns named like the export columns, so Auto Map finds them.
	 *
	 * @param string $post_type Post type of the import.
	 * @return array[] name and label of each column.
	 */
	public static function import_fields( $post_type ) {
		if ( self::POST_TYPE !== $post_type || ! self::active() ) {
			return array();
		}
		$labels = array(
			'_EventStartDate'         => __( 'Event start', 'import-export-by-rockstarlab' ),
			'_EventEndDate'           => __( 'Event end', 'import-export-by-rockstarlab' ),
			'_EventAllDay'            => __( 'All day event', 'import-export-by-rockstarlab' ),
			'_EventTimezone'          => __( 'Event time zone', 'import-export-by-rockstarlab' ),
			'_EventVenueID'           => __( 'Venue (name)', 'import-export-by-rockstarlab' ),
			'_EventOrganizerID'       => __( 'Organizers (names)', 'import-export-by-rockstarlab' ),
			'_EventCost'              => __( 'Event cost', 'import-export-by-rockstarlab' ),
			'_EventCurrencySymbol'    => __( 'Currency symbol', 'import-export-by-rockstarlab' ),
			'_EventURL'               => __( 'Event website', 'import-export-by-rockstarlab' ),
			'event_venue_address'     => __( 'Venue address', 'import-export-by-rockstarlab' ),
			'event_venue_city'        => __( 'Venue city', 'import-export-by-rockstarlab' ),
			'event_venue_state'       => __( 'Venue state or province', 'import-export-by-rockstarlab' ),
			'event_venue_zip'         => __( 'Venue postal code', 'import-export-by-rockstarlab' ),
			'event_venue_country'     => __( 'Venue country', 'import-export-by-rockstarlab' ),
			'event_venue_phone'       => __( 'Venue phone', 'import-export-by-rockstarlab' ),
			'event_venue_website'     => __( 'Venue website', 'import-export-by-rockstarlab' ),
			'event_organizer_email'   => __( 'Organizer email', 'import-export-by-rockstarlab' ),
			'event_organizer_phone'   => __( 'Organizer phone', 'import-export-by-rockstarlab' ),
			'event_organizer_website' => __( 'Organizer website', 'import-export-by-rockstarlab' ),
		);
		$out    = array();
		foreach ( array_merge( self::EVENT_FIELDS, array_keys( self::VENUE_FIELDS ), array_keys( self::ORGANIZER_FIELDS ) ) as $name ) {
			$out[] = array( 'name' => $name, 'label' => $labels[ $name ] ?? $name );
		}
		return $out;
	}

	private static function organizer_ids( $post_id ) {
		return array_values( array_filter( array_map( 'intval', (array) get_post_meta( $post_id, '_EventOrganizerID', false ) ) ) );
	}

	/**
	 * After an event row was saved: venue and organizers by name, then The Events Calendar's own save.
	 *
	 * @param int   $id   Event ID.
	 * @param array $item Import row.
	 */
	public static function imported( $id, $item ) {
		if ( self::POST_TYPE !== get_post_type( $id ) || ! self::active() ) {
			return;
		}
		$meta = isset( $item['post_meta'] ) && is_array( $item['post_meta'] ) ? $item['post_meta'] : array();
		foreach ( array_merge( array_keys( self::VENUE_FIELDS ), array_keys( self::ORGANIZER_FIELDS ) ) as $key ) {
			if ( isset( $item[ $key ] ) && ! isset( $meta[ $key ] ) ) {
				$meta[ $key ] = $item[ $key ];
			}
			delete_post_meta( $id, $key );
		}
		$start = (string) get_post_meta( $id, '_EventStartDate', true );
		if ( '' === $start ) {
			return;
		}
		$end   = (string) get_post_meta( $id, '_EventEndDate', true );
		$end   = '' !== $end ? $end : $start;
		$start = strtotime( $start );
		$end   = strtotime( $end );
		if ( false === $start || false === $end ) {
			return;
		}
		$data = array(
			'EventStartDate' => gmdate( 'Y-m-d', $start ),
			'EventStartTime' => gmdate( 'H:i:s', $start ),
			'EventEndDate'   => gmdate( 'Y-m-d', $end ),
			'EventEndTime'   => gmdate( 'H:i:s', $end ),
			'EventAllDay'    => in_array( strtolower( (string) get_post_meta( $id, '_EventAllDay', true ) ), array( 'yes', '1', 'true' ), true ) ? 'yes' : 'no',
		);
		foreach ( array( 'EventTimezone', 'EventCost', 'EventCurrencySymbol', 'EventURL' ) as $key ) {
			$value = (string) get_post_meta( $id, '_' . $key, true );
			if ( '' !== $value ) {
				$data[ $key ] = $value;
			}
		}
		if ( array_key_exists( '_EventVenueID', $meta ) ) {
			$venue = self::venue( (string) $meta['_EventVenueID'], $meta );
			delete_post_meta( $id, '_EventVenueID' );
			$data['venue'] = array( 'VenueID' => $venue ? $venue : '' );
		} elseif ( (int) get_post_meta( $id, '_EventVenueID', true ) ) {
			// No venue column (an update of other fields): keep the venue, The Events Calendar's save clears a missing one.
			$data['venue'] = array( 'VenueID' => (int) get_post_meta( $id, '_EventVenueID', true ) );
		}
		if ( array_key_exists( '_EventOrganizerID', $meta ) ) {
			$organizers = array();
			foreach ( array_filter( array_map( 'trim', explode( trim( self::SEPARATOR ), (string) $meta['_EventOrganizerID'] ) ), 'strlen' ) as $name ) {
				$organizer = self::organizer( $name, $organizers ? array() : $meta );
				if ( $organizer ) {
					$organizers[] = $organizer;
				}
			}
			delete_post_meta( $id, '_EventOrganizerID' );
			$data['organizer'] = array( 'OrganizerID' => $organizers );
		} elseif ( self::organizer_ids( $id ) ) {
			$data['organizer'] = array( 'OrganizerID' => self::organizer_ids( $id ) );
		}
		if ( ! class_exists( '\\Tribe__Events__API' ) || ! \Tribe__Events__API::saveEventMeta( (int) $id, $data, get_post( $id ) ) ) {
			return;
		}
		// The calendar lists events from its own table (The Events Calendar 6 and later).
		if ( class_exists( '\\TEC\\Events\\Custom_Tables\\V1\\Updates\\Events' ) && function_exists( 'tribe' ) ) {
			tribe( \TEC\Events\Custom_Tables\V1\Updates\Events::class )->update( (int) $id );
		}
	}

	/** Venue ID for a cell: a venue ID of this site, or a venue name (created when missing). */
	private static function venue( $value, $meta ) {
		$fields = array();
		foreach ( self::VENUE_FIELDS as $column => $key ) {
			if ( isset( $meta[ $column ] ) && '' !== (string) $meta[ $column ] ) {
				$fields[ str_replace( 'event_venue_', '', $column ) ] = self::cell( $meta[ $column ] );
			}
		}
		return self::find_or_create( 'tribe_venue', $value, $fields, 'tribe_venues', array( 'state' => 'state_province', 'phone' => 'phone', 'website' => 'website' ) );
	}

	/** Organizer ID for a name (created when missing). */
	private static function organizer( $value, $meta ) {
		$fields = array();
		foreach ( self::ORGANIZER_FIELDS as $column => $key ) {
			if ( isset( $meta[ $column ] ) && '' !== (string) $meta[ $column ] ) {
				$fields[ str_replace( 'event_organizer_', '', $column ) ] = self::cell( $meta[ $column ] );
			}
		}
		return self::find_or_create( 'tribe_organizer', $value, $fields, 'tribe_organizers', array() );
	}

	/** A cell without the apostrophe a spreadsheet export puts before +, -, = and @. */
	private static function cell( $value ) {
		$value = (string) $value;
		return (string) preg_replace( "/^\\\\*'(?=[=+\\-@])/", '', $value );
	}

	private static function find_or_create( $post_type, $value, $fields, $repository, $rename ) {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return $post_type === get_post_type( (int) $value ) ? (int) $value : 0;
		}
		global $wpdb;
		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY ID LIMIT 1", $post_type, $value ) );
		if ( $found ) {
			return $found;
		}
		if ( ! function_exists( $repository ) ) {
			return 0;
		}
		$args = array( 'title' => $value, 'status' => 'publish' );
		foreach ( $fields as $key => $field_value ) {
			$args[ $rename[ $key ] ?? $key ] = $field_value;
		}
		$post = $repository()->set_args( $args )->create();
		return $post instanceof \WP_Post ? (int) $post->ID : 0;
	}
}
