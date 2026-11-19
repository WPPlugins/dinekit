<?php
/**
 * Events REST API (dinekit/v1/events + public dinekit/v1/event/{token}).
 *
 * @package DineKit
 */

namespace DineKit\Events\Rest;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook routes.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Manage permission.
 *
 * @return bool
 */
function can_manage() {
	require_once DINEKIT_DIR . 'includes/access.php';
	return \DineKit\Access\can( 'events' );
}

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	$ns = 'dinekit/v1';

	register_rest_route(
		$ns,
		'/events',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\list_events',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\create_event',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);
	register_rest_route(
		$ns,
		'/events/(?P<id>\d+)',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\get_event',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => __NAMESPACE__ . '\\update_event',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => __NAMESPACE__ . '\\delete_event',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);
	register_rest_route(
		$ns,
		'/events/(?P<id>\d+)/guests/(?P<gid>\d+)',
		array(
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => __NAMESPACE__ . '\\delete_guest',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => __NAMESPACE__ . '\\update_guest',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);

	// Public: view an event by token + submit a guest pre-order.
	register_rest_route(
		$ns,
		'/event/(?P<token>[a-z0-9]+)',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\public_event',
			'permission_callback' => '__return_true',
		)
	);
	register_rest_route(
		$ns,
		'/event/(?P<token>[a-z0-9]+)/guest',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\public_submit',
			'permission_callback' => '__return_true',
		)
	);
}

/* -------------------------------------------------------------------------- */
/* Helpers                                                                    */
/* -------------------------------------------------------------------------- */

/**
 * Guests of an event.
 *
 * @param int $event_id Event id.
 * @return \WP_Post[]
 */
function guests_of( $event_id ) {
	return get_posts(
		array(
			'post_type'      => 'dinekit_guest',
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'no_found_rows'  => true,
			'meta_key'       => 'dinekit_guest_event', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => (int) $event_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
}

/**
 * Serialize an event for the admin.
 *
 * @param int $id Event id.
 * @return array<string,mixed>
 */
function event_response( $id ) {
	$post  = get_post( $id );
	$token = (string) get_post_meta( $id, 'dinekit_event_token', true );
	$page  = \DineKit\Events\events_page_url();

	// Groups (companies/teams) with their own guest counts + share links.
	$guests = guests_of( $id );
	$counts = array();
	foreach ( $guests as $g ) {
		$gg = (string) get_post_meta( $g->ID, 'dinekit_guest_group', true );
		if ( '' !== $gg ) {
			$counts[ $gg ] = ( $counts[ $gg ] ?? 0 ) + 1;
		}
	}
	$groups = array();
	foreach ( \DineKit\Events\event_groups( $id ) as $grp ) {
		$gid      = (string) ( $grp['id'] ?? '' );
		$groups[] = array(
			'id'         => $gid,
			'name'       => (string) ( $grp['name'] ?? '' ),
			'size'       => (int) ( $grp['size'] ?? 0 ),
			'guestCount' => (int) ( $counts[ $gid ] ?? 0 ),
			'shareUrl'   => $page ? add_query_arg(
				array(
					'dkevent' => $token,
					'g'       => $gid,
				),
				$page
			) : '',
		);
	}

	return array(
		'id'           => (int) $id,
		'name'         => $post->post_title,
		'date'         => (string) get_post_meta( $id, 'dinekit_event_date', true ),
		'time'         => (string) get_post_meta( $id, 'dinekit_event_time', true ),
		'menu'         => (int) get_post_meta( $id, 'dinekit_event_menu', true ),
		'capacity'     => (int) get_post_meta( $id, 'dinekit_event_capacity', true ),
		'deadline'     => (string) get_post_meta( $id, 'dinekit_event_deadline', true ),
		'price'        => (int) get_post_meta( $id, 'dinekit_event_price', true ),
		'status'       => '' !== (string) get_post_meta( $id, 'dinekit_event_status', true ) ? (string) get_post_meta( $id, 'dinekit_event_status', true ) : 'draft',
		'intro'        => (string) get_post_meta( $id, 'dinekit_event_intro', true ),
		'token'        => $token,
		'shareUrl'     => $page ? add_query_arg( 'dkevent', $token, $page ) : '',
		'groups'       => $groups,
		'optional'     => \DineKit\Events\optional_courses( $id ),
		'guestCount'   => count( $guests ),
		// Table bookings as part of the event: on/off, the sittings as typed,
		// and how many seats and tables are booked so far.
		'tables'       => \DineKit\Events\Tables\enabled( $id ),
		'sittings'     => implode( ', ', \DineKit\Events\Tables\clean_sittings( (string) get_post_meta( $id, 'dinekit_event_sittings', true ) ) ),
		'coversBooked' => \DineKit\Events\Tables\enabled( $id ) ? \DineKit\Events\Tables\covers_booked( $id ) : 0,
		'tablesBooked' => \DineKit\Events\Tables\enabled( $id ) ? count( \DineKit\Events\Tables\bookings_of( $id ) ) : 0,
	);
}

/**
 * Serialize a guest.
 *
 * @param \WP_Post $post Guest post.
 * @return array<string,mixed>
 */
function guest_response( $post ) {
	$sel          = json_decode( (string) get_post_meta( $post->ID, 'dinekit_guest_selections', true ), true );
	$ids          = static function ( $key ) use ( $post ) {
		return array_values( array_filter( array_map( 'intval', explode( ',', (string) get_post_meta( $post->ID, $key, true ) ) ) ) );
	};
	$names        = static function ( $id_list, $taxonomy ) {
		$out = array();
		foreach ( $id_list as $id ) {
			$term = get_term( $id, $taxonomy );
			if ( $term && ! is_wp_error( $term ) ) {
				$out[] = \DineKit\PostTypes\term_label( $term );
			}
		}
		return $out;
	};
	$allergen_ids = $ids( 'dinekit_guest_allergens' );
	$dietary_ids  = $ids( 'dinekit_guest_dietary' );
	return array(
		'id'            => (int) $post->ID,
		'name'          => $post->post_title,
		'email'         => (string) get_post_meta( $post->ID, 'dinekit_guest_email', true ),
		'group'         => (string) get_post_meta( $post->ID, 'dinekit_guest_group', true ),
		'selections'    => is_array( $sel ) ? $sel : array(),
		'allergens'     => $allergen_ids,
		'dietary'       => $dietary_ids,
		'allergenNames' => $names( $allergen_ids, 'dinekit_allergen' ),
		'dietaryNames'  => $names( $dietary_ids, 'dinekit_dietary' ),
		'notes'         => (string) get_post_meta( $post->ID, 'dinekit_guest_notes', true ),
		// The table booking this guest belongs to (events with table bookings).
		'bookingId'     => (int) get_post_meta( $post->ID, 'dinekit_guest_booking', true ),
		'table'         => ( static function () use ( $post ) {
			$bid = (int) get_post_meta( $post->ID, 'dinekit_guest_booking', true );
			if ( ! $bid ) {
				return '';
			}
			$tid = (int) get_post_meta( $bid, 'dinekit_combo_id', true );
			$tid = $tid ? $tid : (int) get_post_meta( $bid, 'dinekit_table_id', true );
			return trim( get_post_meta( $bid, 'dinekit_time', true ) . ' · ' . ( $tid ? get_the_title( $tid ) : '' ) . ' · ' . get_post_meta( $bid, 'dinekit_name', true ), ' ·' );
		} )(),
	);
}

/**
 * Build the consolidated kitchen prep sheet for an event.
 *
 * @param int $event_id Event id.
 * @return array<string,mixed>
 */
function prep_sheet( $event_id ) {
	$guests      = guests_of( $event_id );
	$item_counts = array();
	$allergens   = array();

	foreach ( $guests as $g ) {
		$sel = json_decode( (string) get_post_meta( $g->ID, 'dinekit_guest_selections', true ), true );
		if ( is_array( $sel ) ) {
			foreach ( $sel as $item_id ) {
				$item_id = (int) $item_id;
				if ( $item_id ) {
					$item_counts[ $item_id ] = ( $item_counts[ $item_id ] ?? 0 ) + 1;
				}
			}
		}
		$aids = array_filter( array_map( 'intval', explode( ',', (string) get_post_meta( $g->ID, 'dinekit_guest_allergens', true ) ) ) );
		foreach ( $aids as $aid ) {
			$term = get_term( $aid, 'dinekit_allergen' );
			if ( $term && ! is_wp_error( $term ) ) {
				$allergens[ $aid ]['name']     = \DineKit\PostTypes\term_label( $term );
				$allergens[ $aid ]['guests'][] = $g->post_title;
			}
		}
	}

	$items = array();
	foreach ( $item_counts as $item_id => $count ) {
		$items[] = array(
			'id'    => $item_id,
			'title' => wp_specialchars_decode( get_the_title( $item_id ), ENT_QUOTES ),
			'count' => $count,
		);
	}
	usort( $items, fn( $a, $b ) => $b['count'] <=> $a['count'] );

	// The same totals grouped by course, in menu order, so the kitchen reads
	// starters, then mains, then desserts. Dishes no longer on the menu land in
	// a trailing "Other" group rather than vanishing from the sheet.
	$by_course = array();
	$placed    = array();
	$menu      = (int) get_post_meta( $event_id, 'dinekit_event_menu', true );
	foreach ( $menu ? \DineKit\Events\courses( $menu ) : array() as $course ) {
		$rows = array();
		foreach ( $course['items'] as $it ) {
			if ( ! empty( $item_counts[ $it['id'] ] ) && empty( $placed[ $it['id'] ] ) ) {
				$rows[]              = array(
					'id'    => (int) $it['id'],
					'title' => wp_specialchars_decode( $it['title'], ENT_QUOTES ),
					'count' => $item_counts[ $it['id'] ],
				);
				$placed[ $it['id'] ] = true;
			}
		}
		if ( $rows ) {
			$by_course[] = array(
				'id'    => (int) $course['id'],
				'name'  => $course['name'],
				'items' => $rows,
			);
		}
	}
	$other = array_values( array_filter( $items, fn( $row ) => empty( $placed[ $row['id'] ] ) ) );
	if ( $other ) {
		$by_course[] = array(
			'id'    => 0,
			'name'  => __( 'Other', 'dinekit' ),
			'items' => $other,
		);
	}

	return array(
		'totalGuests' => count( $guests ),
		'items'       => $items,
		'courses'     => $by_course,
		'allergens'   => array_values( $allergens ),
	);
}

/* -------------------------------------------------------------------------- */
/* Admin                                                                      */
/* -------------------------------------------------------------------------- */

/**
 * GET /events.
 *
 * @return \WP_REST_Response
 */
function list_events() {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$posts  = get_posts(
		array(
			'post_type'      => 'dinekit_event',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'no_found_rows'  => true,
			'orderby'        => 'meta_value',
			'meta_key'       => 'dinekit_event_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'order'          => 'ASC',
		)
	);
	$events = array();
	foreach ( $posts as $post ) {
		$events[] = event_response( $post->ID );
	}
	return rest_ensure_response( $events );
}

/**
 * Apply event fields from a request.
 *
 * @param int              $id      Event id.
 * @param \WP_REST_Request $request Request.
 * @return void
 */
function apply_event_fields( $id, $request ) {
	if ( null !== $request->get_param( 'name' ) ) {
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => sanitize_text_field( (string) $request->get_param( 'name' ) ),
			)
		);
	}
	$map = array(
		'date'     => array( 'dinekit_event_date', 'text' ),
		'time'     => array( 'dinekit_event_time', 'text' ),
		'deadline' => array( 'dinekit_event_deadline', 'text' ),
		'status'   => array( 'dinekit_event_status', 'text' ),
		'intro'    => array( 'dinekit_event_intro', 'text' ),
		'menu'     => array( 'dinekit_event_menu', 'int' ),
		'capacity' => array( 'dinekit_event_capacity', 'int' ),
		'price'    => array( 'dinekit_event_price', 'int' ),
	);
	foreach ( $map as $param => $conf ) {
		$value = $request->get_param( $param );
		if ( null === $value ) {
			continue;
		}
		update_post_meta( $id, $conf[0], 'int' === $conf[1] ? absint( $value ) : sanitize_text_field( (string) $value ) );
	}

	// Table bookings as part of the event, and its sittings.
	if ( null !== $request->get_param( 'tables' ) ) {
		update_post_meta( $id, 'dinekit_event_tables', rest_sanitize_boolean( $request->get_param( 'tables' ) ) ? '1' : '' );
	}
	if ( null !== $request->get_param( 'sittings' ) ) {
		update_post_meta( $id, 'dinekit_event_sittings', implode( ',', \DineKit\Events\Tables\clean_sittings( $request->get_param( 'sittings' ) ) ) );
	}

	// Courses a guest may skip (section ids), e.g. a side nobody has to take.
	if ( null !== $request->get_param( 'optional' ) ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $request->get_param( 'optional' ) ) ) ) );
		update_post_meta( $id, 'dinekit_event_optional', implode( ',', $ids ) );
	}

	// Groups (companies/teams). Each needs a stable id; keep the client's or mint one.
	if ( null !== $request->get_param( 'groups' ) ) {
		$clean = array();
		$n     = 0;
		foreach ( (array) $request->get_param( 'groups' ) as $g ) {
			if ( ! is_array( $g ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $g['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$gid = sanitize_key( (string) ( $g['id'] ?? '' ) );
			if ( '' === $gid ) {
				$gid = 'g' . ( ++$n );
			}
			$clean[] = array(
				'id'   => $gid,
				'name' => $name,
				'size' => absint( $g['size'] ?? 0 ),
			);
		}
		update_post_meta( $id, 'dinekit_event_groups', wp_slash( wp_json_encode( $clean ) ) );
	}
}

/**
 * POST /events.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function create_event( $request ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$id   = wp_insert_post(
		array(
			'post_type'   => 'dinekit_event',
			'post_status' => 'publish',
			'post_title'  => '' !== $name ? $name : __( 'New event', 'dinekit' ),
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	update_post_meta( $id, 'dinekit_event_token', \DineKit\Events\make_token() );
	update_post_meta( $id, 'dinekit_event_status', 'draft' );
	update_post_meta( $id, 'dinekit_event_capacity', 0 );
	apply_event_fields( $id, $request );
	return rest_ensure_response( event_response( $id ) );
}

/**
 * GET /events/:id — event + guests + prep sheet + its menu courses.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function get_event( $request ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$id                  = (int) $request['id'];
	$menu                = (int) get_post_meta( $id, 'dinekit_event_menu', true );
	$response            = event_response( $id );
	$response['courses'] = $menu ? \DineKit\Events\courses( $menu ) : array();
	$response['guests']  = array_map( __NAMESPACE__ . '\\guest_response', guests_of( $id ) );
	$response['prep']    = prep_sheet( $id );
	return rest_ensure_response( $response );
}

/**
 * PATCH /events/:id.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function update_event( $request ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$id = (int) $request['id'];
	apply_event_fields( $id, $request );
	return rest_ensure_response( event_response( $id ) );
}

/**
 * DELETE /events/:id (and its guests).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function delete_event( $request ) {
	$id = (int) $request['id'];
	foreach ( guests_of( $id ) as $g ) {
		wp_delete_post( $g->ID, true );
	}
	wp_delete_post( $id, true );
	return rest_ensure_response( array( 'deleted' => true ) );
}

/**
 * DELETE /events/:id/guests/:gid.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function delete_guest( $request ) {
	wp_delete_post( (int) $request['gid'], true );
	return rest_ensure_response( array( 'deleted' => true ) );
}

/**
 * A name that's only digits/punctuation isn't a real guest name — staff were
 * numbering guests ("1", "2") which makes the prep sheet unreadable.
 *
 * @param string $name Candidate name.
 * @return bool True if the name has no letters.
 */
function is_placeholder_name( $name ) {
	return '' === $name || ! preg_match( '/\p{L}/u', $name );
}

/**
 * PATCH /events/:id/guests/:gid — staff edit a guest's name, group, choices or
 * notes (e.g. fixing a typo or reassigning a company). Only the fields present
 * in the request are touched.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function update_guest( $request ) {
	$event_id = (int) $request['id'];
	$gid      = (int) $request['gid'];
	if ( (int) get_post_meta( $gid, 'dinekit_guest_event', true ) !== $event_id ) {
		return new \WP_Error( 'dinekit_guest_missing', __( 'Guest not found.', 'dinekit' ), array( 'status' => 404 ) );
	}

	$params = $request->get_params();

	if ( array_key_exists( 'name', $params ) ) {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		if ( is_placeholder_name( $name ) ) {
			return new \WP_Error( 'dinekit_guest_name', __( 'Please enter a real name, not just a number.', 'dinekit' ), array( 'status' => 400 ) );
		}
		wp_update_post(
			array(
				'ID'         => $gid,
				'post_title' => $name,
			)
		);
	}

	if ( array_key_exists( 'group', $params ) ) {
		require_once DINEKIT_DIR . 'includes/events/events.php';
		$group    = sanitize_key( (string) $request->get_param( 'group' ) );
		$group_ok = '' !== $group && '' !== \DineKit\Events\group_name( $event_id, $group );
		update_post_meta( $gid, 'dinekit_guest_group', $group_ok ? $group : '' );
	}

	if ( array_key_exists( 'selections', $params ) ) {
		$sel_in = (array) $request->get_param( 'selections' );
		$sel    = array();
		foreach ( $sel_in as $section => $item ) {
			$sel[ (int) $section ] = (int) $item;
		}
		update_post_meta( $gid, 'dinekit_guest_selections', wp_slash( wp_json_encode( $sel ) ) );
	}

	if ( array_key_exists( 'notes', $params ) ) {
		update_post_meta( $gid, 'dinekit_guest_notes', sanitize_textarea_field( (string) $request->get_param( 'notes' ) ) );
	}

	return rest_ensure_response( guest_response( get_post( $gid ) ) );
}

/* -------------------------------------------------------------------------- */
/* Public                                                                     */
/* -------------------------------------------------------------------------- */

/**
 * GET /event/:token — public event + courses + allergen/dietary options.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function public_event( $request ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$event = \DineKit\Events\event_by_token( (string) $request['token'] );
	if ( ! $event || 'published' !== get_post_meta( $event->ID, 'dinekit_event_status', true ) ) {
		return new \WP_Error( 'dinekit_event_missing', __( 'Event not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$menu     = (int) get_post_meta( $event->ID, 'dinekit_event_menu', true );
	$deadline = (string) get_post_meta( $event->ID, 'dinekit_event_deadline', true );

	$group = sanitize_key( (string) $request->get_param( 'g' ) );

	return rest_ensure_response(
		array(
			'name'      => $event->post_title,
			'date'      => (string) get_post_meta( $event->ID, 'dinekit_event_date', true ),
			'time'      => (string) get_post_meta( $event->ID, 'dinekit_event_time', true ),
			'intro'     => (string) get_post_meta( $event->ID, 'dinekit_event_intro', true ),
			'deadline'  => $deadline,
			'closed'    => deadline_passed( $deadline ) || full( $event->ID ),
			'courses'   => $menu ? \DineKit\Events\courses( $menu ) : array(),
			'group'     => $group,
			'groupName' => $group ? \DineKit\Events\group_name( $event->ID, $group ) : '',
			'allergens' => taxonomy_options( 'dinekit_allergen' ),
			'dietary'   => taxonomy_options( 'dinekit_dietary' ),
		)
	);
}

/**
 * Has an event's order deadline passed?
 *
 * @param string $deadline Y-m-d.
 * @return bool
 */
function deadline_passed( $deadline ) {
	if ( '' === $deadline ) {
		return false;
	}
	return strtotime( $deadline . ' 23:59:59' ) < (int) current_time( 'timestamp' );
}

/**
 * Is an event at capacity?
 *
 * @param int $event_id Event id.
 * @return bool
 */
function full( $event_id ) {
	$cap = (int) get_post_meta( $event_id, 'dinekit_event_capacity', true );
	// With table bookings the capacity counts seats booked, not forms sent.
	if ( \DineKit\Events\Tables\enabled( $event_id ) ) {
		return 0 === \DineKit\Events\Tables\spaces_left( $event_id );
	}
	return $cap > 0 && count( guests_of( $event_id ) ) >= $cap;
}

/**
 * Simple {id,name} list for a taxonomy.
 *
 * @param string $taxonomy Taxonomy.
 * @return array<int,array<string,mixed>>
 */
function taxonomy_options( $taxonomy ) {
	$terms = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
		)
	);
	$out   = array();
	if ( is_array( $terms ) ) {
		foreach ( $terms as $t ) {
			$out[] = array(
				'id'   => (int) $t->term_id,
				'name' => \DineKit\PostTypes\term_label( $t ),
			);
		}
	}
	return $out;
}

/**
 * POST /event/:token/guest — a guest submits their pre-order.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function public_submit( $request ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$event = \DineKit\Events\event_by_token( (string) $request['token'] );
	if ( ! $event || 'published' !== get_post_meta( $event->ID, 'dinekit_event_status', true ) ) {
		return new \WP_Error( 'dinekit_event_missing', __( 'Event not found.', 'dinekit' ), array( 'status' => 404 ) );
	}

	// Honeypot.
	if ( '' !== trim( (string) $request->get_param( 'hp' ) ) ) {
		return rest_ensure_response( array( 'ok' => true ) );
	}
	// Rate limit per IP.
	$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'na';
	$rl   = 'dinekit_guest_rl_' . md5( $ip );
	$hits = (int) get_transient( $rl );
	if ( $hits >= 15 ) {
		return new \WP_Error( 'dinekit_guest_rl', __( 'Too many attempts — please try again later.', 'dinekit' ), array( 'status' => 429 ) );
	}
	set_transient( $rl, $hits + 1, HOUR_IN_SECONDS );

	$deadline = (string) get_post_meta( $event->ID, 'dinekit_event_deadline', true );
	// Events with table bookings: a guest chooses food for a table that is
	// already booked, one set of choices per seat.
	$booking_id = 0;
	if ( \DineKit\Events\Tables\enabled( $event->ID ) ) {
		$booking_id = \DineKit\Events\Tables\booking_for( $event->ID, (string) $request->get_param( 'booking' ) );
		if ( ! $booking_id ) {
			return new \WP_Error( 'dinekit_event_table', __( 'Please reserve your table first, then choose your food.', 'dinekit' ), array( 'status' => 400 ) );
		}
		if ( deadline_passed( $deadline ) ) {
			return new \WP_Error( 'dinekit_event_closed', __( 'Sorry, this event is closed for orders.', 'dinekit' ), array( 'status' => 409 ) );
		}
		if ( \DineKit\Events\Tables\guests_in( $booking_id ) >= (int) get_post_meta( $booking_id, 'dinekit_party', true ) ) {
			return new \WP_Error( 'dinekit_event_table_full', __( 'Everyone at this table has already chosen their food. Please contact the restaurant to change a choice.', 'dinekit' ), array( 'status' => 409 ) );
		}
	} elseif ( deadline_passed( $deadline ) || full( $event->ID ) ) {
		return new \WP_Error( 'dinekit_event_closed', __( 'Sorry, this event is closed for orders.', 'dinekit' ), array( 'status' => 409 ) );
	}

	$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
	if ( '' === $name ) {
		return new \WP_Error( 'dinekit_guest_name', __( 'Please enter your name.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( is_placeholder_name( $name ) ) {
		return new \WP_Error( 'dinekit_guest_name', __( 'Please enter your name (not just a number).', 'dinekit' ), array( 'status' => 400 ) );
	}

	$sel_in = (array) $request->get_param( 'selections' );
	$sel    = array();
	foreach ( $sel_in as $section => $item ) {
		if ( (int) $item ) {
			$sel[ (int) $section ] = (int) $item;
		}
	}
	$to_ids = static function ( $value ) {
		return implode( ',', array_filter( array_map( 'absint', (array) $value ) ) );
	};

	$gid = wp_insert_post(
		array(
			'post_type'   => 'dinekit_guest',
			'post_status' => 'publish',
			'post_title'  => $name,
		),
		true
	);
	if ( is_wp_error( $gid ) ) {
		return new \WP_Error( 'dinekit_guest_save', __( 'Could not save your choices. Please try again.', 'dinekit' ), array( 'status' => 500 ) );
	}

	// Tag the guest to a company/team group if the link carried a valid one.
	$group    = sanitize_key( (string) $request->get_param( 'group' ) );
	$group_ok = '' !== $group && '' !== \DineKit\Events\group_name( $event->ID, $group );

	update_post_meta( $gid, 'dinekit_guest_event', (int) $event->ID );
	if ( $booking_id ) {
		update_post_meta( $gid, 'dinekit_guest_booking', $booking_id );
	}
	update_post_meta( $gid, 'dinekit_guest_group', $group_ok ? $group : '' );
	update_post_meta( $gid, 'dinekit_guest_email', sanitize_email( (string) $request->get_param( 'email' ) ) );
	update_post_meta( $gid, 'dinekit_guest_selections', wp_slash( wp_json_encode( $sel ) ) );
	update_post_meta( $gid, 'dinekit_guest_allergens', $to_ids( $request->get_param( 'allergens' ) ) );
	update_post_meta( $gid, 'dinekit_guest_dietary', $to_ids( $request->get_param( 'dietary' ) ) );
	update_post_meta( $gid, 'dinekit_guest_notes', sanitize_textarea_field( (string) $request->get_param( 'notes' ) ) );

	$left = $booking_id ? max( 0, (int) get_post_meta( $booking_id, 'dinekit_party', true ) - \DineKit\Events\Tables\guests_in( $booking_id ) ) : 0;
	return rest_ensure_response(
		array(
			'ok'      => true,
			// Guests at this table who still have to choose (table events only).
			'left'    => $left,
			'message' => __( 'Thanks! Your choices are in.', 'dinekit' ),
		)
	);
}
