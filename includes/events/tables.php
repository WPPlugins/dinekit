<?php
/**
 * Events with table bookings: one flow for a bottomless brunch or a tasting
 * night. The guest picks a sitting and how many are coming, DineKit reserves
 * a real table in the diary for them, and then each guest at that table
 * chooses their food. The event's capacity counts the seats booked, so the
 * event and the diary can never disagree.
 *
 * Off for every event until the restaurant switches it on for that event.
 *
 * @package DineKit
 */

namespace DineKit\Events\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Does this event take table bookings?
 *
 * @param int $event_id Event id.
 * @return bool
 */
function enabled( $event_id ) {
	return '1' === (string) get_post_meta( (int) $event_id, 'dinekit_event_tables', true );
}

/**
 * Sitting times as typed ("11:00, 13:30"), cleaned and sorted.
 *
 * @param mixed $raw Text or list.
 * @return string[]
 */
function clean_sittings( $raw ) {
	$list = is_array( $raw ) ? $raw : preg_split( '/[\s,;]+/', (string) $raw );
	$out  = array();
	foreach ( (array) $list as $t ) {
		if ( preg_match( '/^(\d{1,2})[:.](\d{2})$/', trim( (string) $t ), $m ) && (int) $m[1] < 24 && (int) $m[2] < 60 ) {
			$out[] = sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
		}
	}
	$out = array_values( array_unique( $out ) );
	sort( $out );
	return array_slice( $out, 0, 12 );
}

/**
 * The event's sittings (H:i). With none typed, the event's own time is the
 * one sitting.
 *
 * @param int $event_id Event id.
 * @return string[]
 */
function sittings( $event_id ) {
	$list = clean_sittings( (string) get_post_meta( (int) $event_id, 'dinekit_event_sittings', true ) );
	if ( ! $list ) {
		$list = clean_sittings( (string) get_post_meta( (int) $event_id, 'dinekit_event_time', true ) );
	}
	return $list;
}

/**
 * The live bookings made for an event (not cancelled, not no-shows).
 *
 * @param int $event_id Event id.
 * @return int[] Booking ids.
 */
function bookings_of( $event_id ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_booking',
			'post_status'    => 'publish',
			'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one event's bookings.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_key'       => 'dinekit_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => (int) $event_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	return array_values(
		array_filter(
			array_map( 'intval', $ids ),
			static function ( $id ) {
				return ! in_array( (string) get_post_meta( $id, 'dinekit_status', true ), array( 'cancelled', 'no_show' ), true );
			}
		)
	);
}

/**
 * Seats booked for an event so far.
 *
 * @param int $event_id Event id.
 * @return int
 */
function covers_booked( $event_id ) {
	$n = 0;
	foreach ( bookings_of( $event_id ) as $id ) {
		$n += (int) get_post_meta( $id, 'dinekit_party', true );
	}
	return $n;
}

/**
 * Seats still free at the event (null = no limit).
 *
 * @param int $event_id Event id.
 * @return int|null
 */
function spaces_left( $event_id ) {
	$cap = (int) get_post_meta( (int) $event_id, 'dinekit_event_capacity', true );
	return $cap > 0 ? max( 0, $cap - covers_booked( $event_id ) ) : null;
}

/**
 * The booking behind a guest's link, when it belongs to this event and is
 * still live. 0 otherwise.
 *
 * @param int    $event_id Event id.
 * @param string $token    The booking's private token.
 * @return int
 */
function booking_for( $event_id, $token ) {
	require_once DINEKIT_DIR . 'includes/bookings/extras.php';
	$id = \DineKit\Bookings\Extras\booking_by_token( (string) $token );
	if ( ! $id || (int) get_post_meta( $id, 'dinekit_event_id', true ) !== (int) $event_id ) {
		return 0;
	}
	return in_array( (string) get_post_meta( $id, 'dinekit_status', true ), array( 'cancelled', 'no_show' ), true ) ? 0 : (int) $id;
}

/**
 * How many guests at a booking have sent their food choices.
 *
 * @param int $booking_id Booking id.
 * @return int
 */
function guests_in( $booking_id ) {
	return count(
		get_posts(
			array(
				'post_type'      => 'dinekit_guest',
				'post_status'    => 'publish',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one table's guests.
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'meta_key'       => 'dinekit_guest_booking', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (int) $booking_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		)
	);
}

/**
 * The link a party shares so each guest can choose their food.
 *
 * @param int $event_id   Event id.
 * @param int $booking_id Booking id.
 * @return string
 */
function party_url( $event_id, $booking_id ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	require_once DINEKIT_DIR . 'includes/bookings/extras.php';
	$page = \DineKit\Events\events_page_url();
	if ( ! $page ) {
		return '';
	}
	return add_query_arg(
		array(
			'dkevent' => (string) get_post_meta( (int) $event_id, 'dinekit_event_token', true ),
			'b'       => \DineKit\Bookings\Extras\ensure_token( (int) $booking_id ),
		),
		$page
	);
}

/**
 * Register the public route.
 *
 * @return void
 */
function register_routes() {
	register_rest_route(
		'dinekit/v1',
		'/event/(?P<token>[a-z0-9]+)/table',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_book',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * POST /event/<token>/table — reserve a table at an event.
 *
 * Public; guarded by a honeypot, a per-IP limit and the same table
 * availability the booking form uses.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_book( $request ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	require_once DINEKIT_DIR . 'includes/events/rest.php';
	require_once DINEKIT_DIR . 'includes/bookings/register.php';
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	require_once DINEKIT_DIR . 'includes/bookings/availability.php';
	require_once DINEKIT_DIR . 'includes/bookings/extras.php';

	$event = \DineKit\Events\event_by_token( (string) $request['token'] );
	if ( ! $event || 'published' !== get_post_meta( $event->ID, 'dinekit_event_status', true ) || ! enabled( $event->ID ) ) {
		return new \WP_Error( 'dinekit_event_missing', __( 'Event not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	if ( '' !== trim( (string) $request->get_param( 'hp' ) ) ) {
		return rest_ensure_response( array( 'ok' => true ) );
	}
	$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'na';
	$rl   = 'dinekit_book_rl_' . md5( $ip );
	$hits = (int) get_transient( $rl );
	if ( $hits >= 6 ) {
		return new \WP_Error( 'dinekit_booking_rl', __( 'Too many attempts — please try again a little later.', 'dinekit' ), array( 'status' => 429 ) );
	}
	set_transient( $rl, $hits + 1, HOUR_IN_SECONDS );

	$date = (string) get_post_meta( $event->ID, 'dinekit_event_date', true );
	if ( \DineKit\Events\Rest\deadline_passed( (string) get_post_meta( $event->ID, 'dinekit_event_deadline', true ) ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $date < wp_date( 'Y-m-d' ) ) {
		return new \WP_Error( 'dinekit_event_closed', __( 'Sorry, bookings for this event are closed.', 'dinekit' ), array( 'status' => 409 ) );
	}

	$cfg   = \DineKit\Bookings\Settings\get();
	$party = absint( $request->get_param( 'party' ) );
	$time  = sanitize_text_field( (string) $request->get_param( 'time' ) );
	$name  = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$email = sanitize_email( (string) $request->get_param( 'email' ) );
	$phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
	if ( $party < 1 || $party > max( 1, (int) $cfg['max_party'] ) || ! in_array( $time, sittings( $event->ID ), true ) ) {
		return new \WP_Error( 'dinekit_booking_when', __( 'Please choose a sitting and how many of you are coming.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( '' === $name || ! is_email( $email ) ) {
		return new \WP_Error( 'dinekit_booking_who', __( 'Please enter your name and a valid email address.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$left = spaces_left( $event->ID );
	if ( null !== $left && $party > $left ) {
		return new \WP_Error(
			'dinekit_event_full',
			0 === $left
				? __( 'Sorry, this event is fully booked.', 'dinekit' )
				/* translators: %d: number of places left. */
				: sprintf( _n( 'Sorry, only %d place is left at this event.', 'Sorry, only %d places are left at this event.', $left, 'dinekit' ), $left ),
			array( 'status' => 409 )
		);
	}

	// A real table from the diary, exactly as the booking form would give.
	\DineKit\Bookings\Availability\guest_scope( true );
	$free     = \DineKit\Bookings\Availability\available_tables( $date, $time, $party );
	$table_id = $free ? (int) $free[0]['id'] : 0;
	$combo_id = 0;
	if ( ! $table_id ) {
		$combos   = \DineKit\Bookings\Availability\available_combos( $date, $time, $party );
		$combo_id = $combos ? (int) $combos[0]['id'] : 0;
	}
	\DineKit\Bookings\Availability\guest_scope( false );
	if ( ! $table_id && ! $combo_id ) {
		return new \WP_Error( 'dinekit_booking_full', __( 'Sorry, we have no table for that many at that sitting. Please try another sitting.', 'dinekit' ), array( 'status' => 409 ) );
	}

	$post_id = wp_insert_post(
		array(
			'post_type'   => 'dinekit_booking',
			'post_status' => 'publish',
			'post_title'  => sprintf( '%s — %s %s (%dp)', $name, $date, $time, $party ),
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return new \WP_Error( 'dinekit_booking_save', __( 'Could not save your booking. Please try again.', 'dinekit' ), array( 'status' => 500 ) );
	}
	update_post_meta( $post_id, 'dinekit_date', $date );
	update_post_meta( $post_id, 'dinekit_time', $time );
	update_post_meta( $post_id, 'dinekit_party', $party );
	update_post_meta( $post_id, 'dinekit_table_id', $table_id );
	update_post_meta( $post_id, 'dinekit_combo_id', $combo_id );
	update_post_meta( $post_id, 'dinekit_name', $name );
	update_post_meta( $post_id, 'dinekit_email', $email );
	update_post_meta( $post_id, 'dinekit_phone', $phone );
	/* translators: %s: event name. */
	update_post_meta( $post_id, 'dinekit_notes', sprintf( __( 'Event: %s', 'dinekit' ), $event->post_title ) );
	// An event place is a firm booking: the guest goes straight on to choose food.
	update_post_meta( $post_id, 'dinekit_status', 'confirmed' );
	update_post_meta( $post_id, 'dinekit_source', 'online' );
	update_post_meta( $post_id, 'dinekit_event_id', (int) $event->ID );
	update_post_meta( $post_id, 'dinekit_event_name', $event->post_title );
	if ( function_exists( '\DineKit\Languages\remember_booking_language' ) ) {
		\DineKit\Languages\remember_booking_language( $post_id, $request->get_param( 'lang' ) );
	}
	$token = \DineKit\Bookings\Extras\ensure_token( $post_id );
	/* translators: %s: event name. */
	\DineKit\Bookings\log_event( $post_id, sprintf( __( 'Booked online for the event “%s”', 'dinekit' ), $event->post_title ) );

	require_once DINEKIT_DIR . 'includes/bookings/emails.php';
	\DineKit\Bookings\Emails\new_booking( $post_id );
	require_once DINEKIT_DIR . 'includes/bookings/rest.php';
	/** This action is documented in includes/bookings/rest.php */
	do_action( 'dinekit_booking_created', (int) $post_id, \DineKit\Bookings\Rest\booking_response( (int) $post_id ), 'online' );

	return rest_ensure_response(
		array(
			'ok'      => true,
			'booking' => $token,
			'party'   => $party,
			'next'    => party_url( $event->ID, $post_id ),
			'message' => __( 'Your table is booked. Now choose the food for each guest.', 'dinekit' ),
		)
	);
}
