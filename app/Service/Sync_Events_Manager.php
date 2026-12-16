<?php
/** Carry the Events Manager rows of an event (dates, location, tickets) with the event post (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Events Manager keeps an event's dates, location and tickets in its own tables (em_events,
 * em_locations, em_tickets); the post meta only mirrors them, with this site's row IDs. A synced
 * event without those rows is missing from Events Manager's lists, or points to another event's row.
 *
 * The sender adds the event's dates, its location and its ticket types to the payload. The receiver,
 * after the post, its meta and its terms are written, saves the event through Events Manager's own
 * objects (EM_Event, EM_Location, EM_Ticket): the event row is this site's, the location is the one
 * synced earlier from the same source (found again by its source), the same site's own location on a
 * pull back, a location with the same name, or a new one; tickets are matched by name, and a ticket the
 * source no longer has is removed when nobody booked it. Bookings of attendees are not synced.
 * A recurring event arrives as a single event on its first dates (the recurrence rules are not synced).
 *
 * While a sync writes an event or location post, Events Manager's own save_post handler is held back:
 * without its form data it would turn a new event into a draft.
 */
class Sync_Events_Manager {
	const PAYLOAD_KEY = 'rsl_ie_events_manager';
	const SOURCE_META = '_rsl_ie_em_source';

	/** Event fields sent as they are. */
	const EVENT_FIELDS = array( 'event_start_date', 'event_end_date', 'event_start_time', 'event_end_time', 'event_all_day', 'event_timezone', 'event_rsvp', 'event_rsvp_date', 'event_rsvp_time', 'event_rsvp_spaces', 'event_spaces', 'event_private', 'event_location_type' );

	/** Location fields sent as they are. */
	const LOCATION_FIELDS = array( 'location_name', 'location_slug', 'location_address', 'location_town', 'location_state', 'location_postcode', 'location_region', 'location_country', 'location_latitude', 'location_longitude' );

	/** Ticket fields sent as they are. */
	const TICKET_FIELDS = array( 'ticket_name', 'ticket_description', 'ticket_price', 'ticket_spaces', 'ticket_min', 'ticket_max', 'ticket_start', 'ticket_end', 'ticket_members', 'ticket_members_roles', 'ticket_guests', 'ticket_required', 'ticket_status', 'ticket_order' );

	/** Posts whose save_post this class held back (post ID => true). */
	private static $held = array();

	/** Notes for the pull message. */
	private static $notes = array();

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_posts_received', array( __CLASS__, 'received' ), 20, 2 );
		add_filter( 'rsl_ie_content_sync_after_pull', array( __CLASS__, 'after_pull' ), 10, 1 );
		add_filter( 'rsl_ie_content_sync_after_push', array( __CLASS__, 'after_push' ), 10, 4 );
		add_filter( 'rsl_ie_authorize_sync_post_type', array( __CLASS__, 'authorize' ), 5, 3 );
		add_action( 'save_post', array( __CLASS__, 'hold' ), 0, 1 );
		add_action( 'save_post', array( __CLASS__, 'release' ), 2, 1 );
	}

	private static function active() {
		return Events_Manager_Fields::plugin_active() && defined( 'EM_EVENTS_TABLE' ) && defined( 'EM_LOCATIONS_TABLE' );
	}

	private static function types() {
		return array( Events_Manager_Fields::event_type(), Events_Manager_Fields::location_type() );
	}

	/** Whether this request writes received Content Sync posts. */
	private static function receiving() {
		$on = \RockStarLab\ImportExport\Helper\Sync_Conflict::receiving( true );
		\RockStarLab\ImportExport\Helper\Sync_Conflict::receiving( $on );
		return $on;
	}

	/**
	 * A site without Events Manager: say why events cannot be synchronized instead of a bare
	 * "not allowed" or a licence message. It receives (sync_pull: push to it, pull into it) or
	 * sends (pull from it: the list of its posts, then the posts).
	 *
	 * @param mixed  $result    Earlier result.
	 * @param string $type      Post type.
	 * @param string $operation Operation.
	 * @return mixed
	 */
	public static function authorize( $result, $type, $operation ) {
		if ( null !== $result || post_type_exists( (string) $type ) || ! in_array( (string) $type, array( 'event', 'location', 'event-recurring' ), true ) ) {
			return $result;
		}
		if ( 'sync_pull' === $operation ) {
			/* translators: %s: post type. */
			$message = __( 'The post type "%s" is not registered on the receiving site. Events Manager events and locations can be synchronized only when Events Manager is active on both sites: activate it on the receiving site and synchronize again.', 'import-export-by-rockstarlab' );
		} else {
			/* translators: %s: post type. */
			$message = __( 'Events Manager is not active on the site the events are pulled from (the post type "%s" is not registered there). Events Manager events and locations can be synchronized only when Events Manager is active on both sites: activate it on that site and synchronize again.', 'import-export-by-rockstarlab' );
		}
		return new \WP_Error(
			'rsl_ie_sync_events_manager_inactive',
			sprintf( $message, (string) $type ),
			array( 'status' => 403 ) // As other refusals: the push reports it in these words.
		);
	}

	/**
	 * Action save_post, priority 0: a sync writes an event or location post; hold back Events
	 * Manager's handler (priority 1), received() writes the rows.
	 *
	 * @param int $post_id Post.
	 */
	public static function hold( $post_id ) {
		if ( ! empty( $GLOBALS['EM_SAVING_EVENT'] ) || ! empty( $GLOBALS['EM_SAVING_LOCATION'] ) || ! self::active() || ! in_array( get_post_type( $post_id ), self::types(), true ) || ! self::receiving() ) {
			return;
		}
		self::$held[ (int) $post_id ]  = true;
		$GLOBALS['EM_SAVING_EVENT']    = true;
		$GLOBALS['EM_SAVING_LOCATION'] = true;
	}

	/**
	 * Action save_post, priority 2: Events Manager's handler runs again for later saves.
	 *
	 * @param int $post_id Post.
	 */
	public static function release( $post_id ) {
		if ( empty( self::$held[ (int) $post_id ] ) ) {
			return;
		}
		unset( self::$held[ (int) $post_id ] );
		$GLOBALS['EM_SAVING_EVENT']    = false;
		$GLOBALS['EM_SAVING_LOCATION'] = false;
	}

	// ── Sender ───────────────────────────────────────────────────────────────

	/**
	 * Sender: add the Events Manager data of an event or location.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::types(), true ) ) {
			return $post_data;
		}
		$data = array(
			'version' => 1,
			'site'    => untrailingslashit( home_url() ),
		);
		if ( Events_Manager_Fields::location_type() === $post->post_type ) {
			$location = new \EM_Location( (int) $post->ID, 'post_id' );
			if ( empty( $location->location_id ) ) {
				return $post_data;
			}
			$data['kind']     = 'location';
			$data['location'] = self::location_data( $location );
		} else {
			$event = new \EM_Event( (int) $post->ID, 'post_id' );
			if ( empty( $event->event_id ) ) {
				return $post_data;
			}
			$fields = array();
			foreach ( self::EVENT_FIELDS as $field ) {
				$fields[ $field ] = $event->{$field};
			}
			if ( 'url' === (string) $event->event_location_type ) {
				$link = $event->get_event_location();
				if ( $link ) {
					$fields['url']      = (string) $link->url;
					$fields['url_text'] = (string) $link->text;
				}
			}
			$fields['recurring'] = method_exists( $event, 'is_recurring' ) && $event->is_recurring( true );
			$data['kind']        = 'event';
			$data['event']       = $fields;
			$data['location']    = null;
			if ( ! empty( $event->location_id ) ) {
				$location = new \EM_Location( (int) $event->location_id );
				if ( ! empty( $location->location_id ) ) {
					$data['location'] = self::location_data( $location );
				}
			}
			$data['tickets'] = array();
			foreach ( self::tickets_of( $event ) as $ticket ) {
				$row = array();
				foreach ( self::TICKET_FIELDS as $field ) {
					$row[ $field ] = $ticket->{$field};
				}
				$data['tickets'][] = $row;
			}
		}
		$post_data[ self::PAYLOAD_KEY ] = $data;
		return $post_data;
	}

	private static function location_data( $location ) {
		$out = array(
			'post_id' => (int) $location->post_id,
			'origin'  => (string) get_post_meta( (int) $location->post_id, self::SOURCE_META, true ),
			'status'  => (string) get_post_status( (int) $location->post_id ),
		);
		foreach ( self::LOCATION_FIELDS as $field ) {
			$out[ $field ] = $location->{$field};
		}
		// Events Manager loads empty coordinates (NULL) as 0: send what the table holds.
		global $wpdb;
		$coords = $wpdb->get_row( $wpdb->prepare( 'SELECT location_latitude, location_longitude FROM ' . EM_LOCATIONS_TABLE . ' WHERE location_id = %d', (int) $location->location_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Events Manager's own table.
		if ( is_array( $coords ) ) {
			$out['location_latitude']  = $coords['location_latitude'];
			$out['location_longitude'] = $coords['location_longitude'];
		}
		$owner = get_userdata( (int) get_post_field( 'post_author', (int) $location->post_id ) );
		// The receiver gives a new location the same author when it has a user with this email.
		$out['owner_email'] = $owner ? (string) $owner->user_email : '';
		return $out;
	}

	/** Ticket types of an event (no child tickets of timeslots). */
	private static function tickets_of( $event ) {
		$out = array();
		foreach ( $event->get_tickets()->tickets as $ticket ) {
			if ( $ticket instanceof \EM_Ticket && ! empty( $ticket->ticket_id ) && empty( $ticket->ticket_parent ) ) {
				$out[] = $ticket;
			}
		}
		return $out;
	}

	/**
	 * Sender, after a push: say what the other site did not get.
	 *
	 * @param string[] $notes      Notes.
	 * @param array    $site       Site.
	 * @param array    $post_map   Map.
	 * @param array    $posts_data Pushed posts.
	 * @return string[]
	 */
	public static function after_push( $notes, $site, $post_map, $posts_data ) {
		unset( $site, $post_map );
		$note = self::recurring_note( (array) $posts_data );
		if ( $note ) {
			$notes   = (array) $notes;
			$notes[] = $note;
		}
		return $notes;
	}

	private static function recurring_note( array $posts_data ) {
		$count = 0;
		foreach ( $posts_data as $post_data ) {
			if ( is_array( $post_data ) && ! empty( $post_data[ self::PAYLOAD_KEY ]['event']['recurring'] ) ) {
				++$count;
			}
		}
		if ( ! $count ) {
			return '';
		}
		/* translators: %d: number of events. */
		return sprintf( _n( 'Events Manager: %d recurring event arrived as a single event on its first dates (recurrence rules are not synchronized).', 'Events Manager: %d recurring events arrived as single events on their first dates (recurrence rules are not synchronized).', $count, 'import-export-by-rockstarlab' ), $count );
	}

	/**
	 * Receiver, after a pull: notes for the message.
	 *
	 * @param string[] $notes Notes.
	 * @return string[]
	 */
	public static function after_pull( $notes ) {
		$notes       = array_merge( (array) $notes, self::$notes );
		self::$notes = array();
		return $notes;
	}

	// ── Receiver ─────────────────────────────────────────────────────────────

	/**
	 * Receiver: every post of the batch is written; write the Events Manager rows.
	 *
	 * @param array $map        Source post ID => local post ID.
	 * @param array $posts_data Received posts.
	 */
	public static function received( $map, $posts_data ) {
		$map         = array_map( 'intval', (array) $map );
		self::$notes = array();
		$items       = array();
		$missing     = 0;
		foreach ( (array) $posts_data as $post_data ) {
			if ( ! is_array( $post_data ) || ! in_array( $post_data['post_type'] ?? '', array( 'event', 'location', Events_Manager_Fields::event_type(), Events_Manager_Fields::location_type() ), true ) ) {
				continue;
			}
			$local = $map[ (int) ( $post_data['ID'] ?? 0 ) ] ?? 0;
			if ( ! $local || ! get_post( $local ) ) {
				continue;
			}
			$data = $post_data[ self::PAYLOAD_KEY ] ?? null;
			if ( ! is_array( $data ) || empty( $data['kind'] ) ) {
				// The source sent no Events Manager data: never keep its row IDs here.
				++$missing;
				if ( self::active() ) {
					self::fix_id_meta( $local, '_event_id', EM_EVENTS_TABLE, 'event_id' );
					self::fix_id_meta( $local, '_location_id', EM_LOCATIONS_TABLE, 'location_id' );
				}
				continue;
			}
			$items[] = array( $local, $data );
		}
		if ( $missing && self::active() ) {
			/* translators: %d: number of posts. */
			self::$notes[] = sprintf( _n( 'Events Manager: %d event or location came without its dates, location and tickets (Events Manager is not active on the other site or its Import Export plugin is older): update the plugin there and synchronize again.', 'Events Manager: %d events or locations came without their dates, location and tickets (Events Manager is not active on the other site or its Import Export plugin is older): update the plugin there and synchronize again.', $missing, 'import-export-by-rockstarlab' ), $missing );
		}
		if ( ! $items || ! self::active() ) {
			return;
		}
		// Locations first: the events of the batch find them.
		usort(
			$items,
			static function ( $a, $b ) {
				return ( 'location' === $a[1]['kind'] ? 0 : 1 ) - ( 'location' === $b[1]['kind'] ? 0 : 1 );
			}
		);
		$allow = static function () {
			return true;
		};
		add_filter( 'em_object_can_manage', $allow, 100 );
		add_filter( 'em_event_can_manage', $allow, 100 );
		$recurring = 0;
		try {
			foreach ( $items as $item ) {
				list( $local, $data ) = $item;
				if ( ! current_user_can( 'edit_post', $local ) ) {
					continue;
				}
				$site = untrailingslashit( esc_url_raw( (string) ( $data['site'] ?? '' ) ) );
				if ( 'location' === $data['kind'] && Events_Manager_Fields::location_type() === get_post_type( $local ) ) {
					self::receive_location( $local, (array) ( $data['location'] ?? array() ), $site );
				} elseif ( 'event' === $data['kind'] && Events_Manager_Fields::event_type() === get_post_type( $local ) ) {
					$recurring += self::receive_event( $local, $data, $site, $map );
				}
			}
		} finally {
			remove_filter( 'em_object_can_manage', $allow, 100 );
			remove_filter( 'em_event_can_manage', $allow, 100 );
		}
		if ( $recurring ) {
			$note = self::recurring_note( (array) $posts_data );
			if ( $note ) {
				self::$notes[] = $note;
			}
		}
	}

	/** A synced location post: its row from the received fields. */
	private static function receive_location( $post_id, array $fields, $site ) {
		self::fix_id_meta( $post_id, '_location_id', EM_LOCATIONS_TABLE, 'location_id' );
		$location = new \EM_Location( $post_id, 'post_id' );
		self::set_location_fields( $location, $fields );
		$location->location_name = get_the_title( $post_id );
		$location->location_slug = get_post_field( 'post_name', $post_id );
		$location->save_meta();
		self::forget( 'em_locations', (int) $location->location_id, $post_id );
		self::remember( $post_id, $site, (int) ( $fields['post_id'] ?? 0 ) );
	}

	/**
	 * A synced event: dates, location and tickets through Events Manager.
	 *
	 * @return int 1 when the source event repeats.
	 */
	private static function receive_event( $post_id, array $data, $site, array $map ) {
		$fields = (array) ( $data['event'] ?? array() );
		self::fix_id_meta( $post_id, '_event_id', EM_EVENTS_TABLE, 'event_id' );
		self::forget( 'em_events', (int) get_post_meta( $post_id, '_event_id', true ), $post_id );
		$event = new \EM_Event( $post_id, 'post_id' );
		if ( ! empty( $event->event_id ) && $event->is_recurring( true ) ) {
			// A repeating event of this site keeps its own dates and recurrences.
			return ! empty( $fields['recurring'] ) ? 1 : 0;
		}
		foreach ( self::EVENT_FIELDS as $field ) {
			if ( array_key_exists( $field, $fields ) ) {
				$event->{$field} = is_scalar( $fields[ $field ] ) ? $fields[ $field ] : null;
			}
		}
		$zone = (string) ( $fields['event_timezone'] ?? '' );
		if ( '' !== $zone ) {
			$event->set_timezone( $zone );
		}
		$event->event_start = null;
		$event->event_end   = null;
		$event->event_type  = 'single';
		$event->location_id = self::resolve_location( is_array( $data['location'] ?? null ) ? $data['location'] : array(), $site, $map );
		$event->location    = null;
		if ( 'url' === (string) ( $fields['event_location_type'] ?? '' ) ) {
			$event->event_location = null;
			$link                  = $event->get_event_location();
			if ( $link ) {
				$link->url  = esc_url_raw( (string) ( $fields['url'] ?? '' ) );
				$link->text = sanitize_text_field( (string) ( $fields['url_text'] ?? '' ) );
			}
		}
		$post = get_post( $post_id );
		if ( empty( $event->event_archetype ) ) {
			$event->event_archetype = class_exists( '\EM\Archetypes' ) && \EM\Archetypes::get_from_cpt( $post->post_type ) ? \EM\Archetypes::get_from_cpt( $post->post_type ) : Events_Manager_Fields::event_type();
		}
		$event->event_name  = $post->post_title;
		$event->event_slug  = $post->post_name;
		$event->event_owner = (int) $post->post_author;
		$event->post_status = $post->post_status;
		$event->save_meta();
		if ( ! empty( $event->event_id ) ) {
			self::receive_tickets( $event, (array) ( $data['tickets'] ?? array() ) );
		}
		self::forget( 'em_events', (int) $event->event_id, $post_id );
		return ! empty( $fields['recurring'] ) ? 1 : 0;
	}

	/** Ticket types: same name updated, new name added, a ticket the source does not have removed unless booked. */
	private static function receive_tickets( $event, array $tickets ) {
		$existing = array();
		foreach ( self::tickets_of( $event ) as $ticket ) {
			$existing[ strtolower( (string) $ticket->ticket_name ) ] = $ticket;
		}
		foreach ( $tickets as $row ) {
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['ticket_name'] ?? '' ) ) ) {
				continue;
			}
			$key    = strtolower( sanitize_text_field( (string) $row['ticket_name'] ) );
			$ticket = $existing[ $key ] ?? new \EM_Ticket();
			unset( $existing[ $key ] );
			$changed = empty( $ticket->ticket_id );
			foreach ( self::TICKET_FIELDS as $field ) {
				if ( ! array_key_exists( $field, $row ) || ! ( is_scalar( $row[ $field ] ) || null === $row[ $field ] ) ) {
					continue;
				}
				$value = 'ticket_description' === $field ? wp_kses_post( (string) $row[ $field ] ) : ( null === $row[ $field ] ? null : sanitize_text_field( (string) $row[ $field ] ) );
				if ( (string) $ticket->{$field} !== (string) $value ) {
					$ticket->{$field} = $value;
					$changed          = true;
				}
			}
			if ( $changed ) {
				$ticket->event_id = (int) $event->event_id;
				$ticket->save();
			}
		}
		foreach ( $existing as $ticket ) {
			$ticket->delete(); // Events Manager keeps a ticket that has bookings.
		}
	}

	/** Local location ID for the received one (0 when the event has none). */
	private static function resolve_location( array $fields, $site, array $map ) {
		$source = (int) ( $fields['post_id'] ?? 0 );
		$name   = sanitize_text_field( (string) ( $fields['location_name'] ?? '' ) );
		if ( ! $source && '' === $name ) {
			return 0;
		}
		$post_id = self::find_location_post( $source, $site, (string) ( $fields['origin'] ?? '' ), $map, $name, (string) ( $fields['location_address'] ?? '' ) );
		if ( $post_id ) {
			$location = new \EM_Location( $post_id, 'post_id' );
			if ( ! empty( $location->location_id ) ) {
				$before = array();
				foreach ( self::LOCATION_FIELDS as $field ) {
					$before[ $field ] = (string) $location->{$field};
				}
				self::set_location_fields( $location, $fields );
				$after = array();
				foreach ( self::LOCATION_FIELDS as $field ) {
					$after[ $field ] = (string) $location->{$field};
				}
				if ( $before !== $after ) {
					$location->save_meta();
					self::forget( 'em_locations', (int) $location->location_id, $post_id );
				}
				self::remember( $post_id, $site, $source );
				return (int) $location->location_id;
			}
		}
		$location = new \EM_Location();
		self::set_location_fields( $location, $fields );
		$owner = is_email( (string) ( $fields['owner_email'] ?? '' ) ) ? get_user_by( 'email', (string) $fields['owner_email'] ) : false;
		$location->force_status = in_array( $fields['status'] ?? '', array( 'publish', 'draft', 'pending', 'private' ), true ) ? $fields['status'] : 'publish';
		if ( ! $location->save() || empty( $location->location_id ) ) {
			return 0;
		}
		// Same author as on the source when this site has a user with that email; else the user the sync runs as (key owner).
		if ( $owner && user_can( $owner, 'edit_posts' ) && (int) $owner->ID !== (int) get_post_field( 'post_author', (int) $location->post_id ) ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_author' => (int) $owner->ID ), array( 'ID' => (int) $location->post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Author only, without save_post (no edit of a synced post).
			clean_post_cache( (int) $location->post_id );
			$wpdb->update( EM_LOCATIONS_TABLE, array( 'location_owner' => (int) $owner->ID ), array( 'location_id' => (int) $location->location_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Events Manager's own table.
			$location->location_owner = (int) $owner->ID;
			self::forget( 'em_locations', (int) $location->location_id, (int) $location->post_id );
		}
		// EM writes 0,0 for a new location without coordinates; 0,0 is a real point, keep them empty.
		if ( self::no_coordinates( $fields ) && ( null !== $location->location_latitude || null !== $location->location_longitude ) ) {
			$location->location_latitude  = null;
			$location->location_longitude = null;
			$location->save_meta();
		}
		self::remember( (int) $location->post_id, $site, $source );
		return (int) $location->location_id;
	}

	/** Location post of this site for a received location. */
	private static function find_location_post( $source, $site, $origin, array $map, $name, $address ) {
		global $wpdb;
		$type = Events_Manager_Fields::location_type();
		if ( $source && isset( $map[ $source ] ) && get_post_type( $map[ $source ] ) === $type ) {
			return (int) $map[ $source ];
		}
		if ( $source && '' !== $site ) {
			$ids = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => self::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- Bounded identity lookup.
					'meta_value'     => $site . '|' . $source, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
			if ( $ids ) {
				return (int) $ids[0];
			}
		}
		$home = untrailingslashit( home_url() );
		// Pulled back: the other site's location came from this site.
		if ( '' !== $origin && 0 === strpos( $origin, $home . '|' ) ) {
			$own = (int) substr( $origin, strlen( $home ) + 1 );
			if ( $own && get_post_type( $own ) === $type ) {
				return $own;
			}
		}
		if ( $source && $home === $site && get_post_type( $source ) === $type ) {
			return $source;
		}
		if ( '' === $name ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lookup by exact title, as the Events Manager import does.
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY ID LIMIT 20", $type, $name ) );
		$first = 0;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$address_here = (string) get_post_meta( $id, '_location_address', true );
			if ( 0 === strcasecmp( trim( $address_here ), trim( $address ) ) ) {
				return $id;
			}
			$first = $first ? $first : $id;
		}
		return $first;
	}

	private static function set_location_fields( $location, array $fields ) {
		foreach ( self::LOCATION_FIELDS as $field ) {
			if ( array_key_exists( $field, $fields ) && ( is_scalar( $fields[ $field ] ) || null === $fields[ $field ] ) ) {
				$empty              = null === $fields[ $field ] || ( '' === (string) $fields[ $field ] && in_array( $field, array( 'location_latitude', 'location_longitude' ), true ) );
				$location->{$field} = $empty ? null : sanitize_text_field( (string) $fields[ $field ] );
			}
		}
	}

	/** The source location has no coordinates. */
	private static function no_coordinates( array $fields ) {
		foreach ( array( 'location_latitude', 'location_longitude' ) as $field ) {
			if ( array_key_exists( $field, $fields ) && null !== $fields[ $field ] && '' !== (string) $fields[ $field ] ) {
				return false;
			}
		}
		return true;
	}

	/** Remember which source location a local one is, unless it is this site's own. */
	private static function remember( $post_id, $site, $source ) {
		if ( $post_id && $source && '' !== $site && untrailingslashit( home_url() ) !== $site ) {
			update_post_meta( $post_id, self::SOURCE_META, $site . '|' . $source );
		}
	}

	/** Point "_event_id" / "_location_id" to this site's row of the post (or remove it). */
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

	private static function forget( $group, $id, $post_id ) {
		if ( $id > 0 ) {
			wp_cache_delete( $id, $group );
		}
		wp_cache_delete( $post_id, $group . '_ids' );
	}
}
