<?php
/**
 * QR order-at-table — a guest scans a per-table QR, orders on their phone, and
 * the round joins that table's open dine-in tab and auto-fires to the kitchen
 * (shows on the POS + Orders board). Reuses the order page in "table mode".
 * Pay model is a setting (add-to-tab vs pay-upfront, see ordering settings).
 *
 * @package DineKit
 */

namespace DineKit\TableOrder;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boot: REST routes.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Ensure a table has a QR-order token; returns it.
 *
 * @param int $table_id Table id.
 * @return string
 */
function ensure_token( $table_id ) {
	$token = (string) get_post_meta( $table_id, 'dinekit_table_token', true );
	if ( '' === $token ) {
		$token = wp_generate_password( 16, false );
		update_post_meta( $table_id, 'dinekit_table_token', $token );
	}
	return $token;
}

/**
 * Find a table id by its QR token.
 *
 * @param string $token Token.
 * @return int 0 if not found.
 */
function table_by_token( $token ) {
	if ( '' === $token ) {
		return 0;
	}
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_table',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_key'       => 'dinekit_table_token', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/**
 * The public order-page URL for a table (order page + ?dinekit_table=token), or
 * '' if no ordering page exists yet.
 *
 * @param int $table_id Table id.
 * @return string
 */
function table_url( $table_id ) {
	require_once DINEKIT_DIR . 'includes/sample.php';
	$page = \DineKit\Sample\order_page( 'table' );
	if ( empty( $page['url'] ) ) {
		return '';
	}
	return add_query_arg( 'dinekit_table', ensure_token( $table_id ), $page['url'] );
}

/**
 * The table's current open dine-in tab, or 0.
 *
 * @param int $table_id Table id.
 * @return int
 */
function open_tab( $table_id ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			// The table's main bill: the earliest open one that was not split off
			// (a split bill may be being paid at this very moment).
			'orderby'        => 'date',
			'order'          => 'ASC',
			'meta_key'       => 'dinekit_order_table_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => (int) $table_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	foreach ( $ids as $oid ) {
		if ( 'dine_in' !== get_post_meta( $oid, 'dinekit_order_channel', true ) ) {
			continue;
		}
		if ( '1' === (string) get_post_meta( $oid, 'dinekit_order_archived', true ) ) {
			continue;
		}
		if ( (int) get_post_meta( $oid, 'dinekit_order_split_from', true ) ) {
			continue;
		}
		$st = (string) get_post_meta( $oid, 'dinekit_order_status', true );
		if ( in_array( $st, array( 'open', 'sent', 'preparing', 'served', 'bill' ), true ) ) {
			return (int) $oid;
		}
	}
	return 0;
}

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	$ns = 'dinekit/v1';
	// Public: place a table QR order.
	register_rest_route(
		$ns,
		'/table-order/(?P<token>[A-Za-z0-9]+)',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_place',
			'permission_callback' => '__return_true',
		)
	);
	// Staff: list per-table QR order links (ensures tokens).
	register_rest_route(
		$ns,
		'/pos/table-qr',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\rest_links',
			'permission_callback' => function () {
				require_once DINEKIT_DIR . 'includes/access.php';
				return \DineKit\Access\can( 'orders' );
			},
		)
	);
}

/**
 * POST /table-order/:token — add a round to the table's tab and fire it.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_place( $request ) {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$table_id = table_by_token( (string) $request['token'] );
	if ( ! $table_id ) {
		return new \WP_Error( 'dinekit_table_404', __( 'This table code is not valid.', 'dinekit' ), array( 'status' => 404 ) );
	}
	if ( empty( \DineKit\Ordering\get_settings()['table_enabled'] ) ) {
		return new \WP_Error( 'dinekit_table_off', __( 'Table ordering is closed at the moment. Please ask a member of staff.', 'dinekit' ), array( 'status' => 403 ) );
	}

	// Light per-IP rate limit against spam (physical QR, so generous).
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$key = 'dinekit_tqr_' . md5( $ip . '|' . $table_id );
	$n   = (int) get_transient( $key );
	if ( $n > 40 ) {
		return new \WP_Error( 'dinekit_table_rate', __( 'Too many orders — please ask a member of staff.', 'dinekit' ), array( 'status' => 429 ) );
	}
	set_transient( $key, $n + 1, HOUR_IN_SECONDS );

	$computed = \DineKit\Ordering\recompute( (array) $request->get_param( 'items' ) );
	$bad      = \DineKit\Ordering\options_error( $computed );
	if ( ! $bad ) {
		$bad = \DineKit\Ordering\menu_error( $computed, $request->get_param( 'menuId' ), $request->get_param( 'menuSig' ), 'table' );
	}
	if ( $bad ) {
		return $bad;
	}
	if ( empty( $computed['items'] ) ) {
		return new \WP_Error( 'dinekit_table_empty', __( 'Please choose at least one item.', 'dinekit' ), array( 'status' => 400 ) );
	}

	$now  = current_time( 'c' );
	$name = get_the_title( $table_id );
	// Find-or-create the table's tab under a per-table lock: two guests sending
	// their first round together must land on ONE tab, not open one each.
	\DineKit\Ordering\lock_table( $table_id );
	$oid = open_tab( $table_id );
	if ( ! $oid ) {
		$number = \DineKit\Ordering\next_number();
		$oid    = wp_insert_post(
			array(
				'post_type'   => 'dinekit_order',
				'post_status' => 'publish',
				/* translators: %d: order number. */
				'post_title'  => sprintf( __( 'Order #%d', 'dinekit' ), $number ),
			),
			true
		);
		if ( is_wp_error( $oid ) ) {
			\DineKit\Ordering\unlock_table( $table_id );
			return new \WP_Error( 'dinekit_table_save', __( 'Could not start the order.', 'dinekit' ), array( 'status' => 500 ) );
		}
		update_post_meta( $oid, 'dinekit_order_number', $number );
		update_post_meta( $oid, 'dinekit_order_channel', 'dine_in' );
		update_post_meta( $oid, 'dinekit_order_table_id', $table_id );
		update_post_meta( $oid, 'dinekit_order_source', 'qr' );
		/* translators: %s: table name. */
		update_post_meta( $oid, 'dinekit_order_name', sprintf( __( 'Table %s', 'dinekit' ), $name ) );
		// The tab must be findable before the next guest's request looks for it,
		// and its items row must EXIST: update_post_meta()'s compare-and-swap
		// below only compares against an existing row — with none, two
		// simultaneous first rounds would each add their own row.
		update_post_meta( $oid, 'dinekit_order_status', 'open' );
		update_post_meta( $oid, 'dinekit_order_items', '[]' );
	}
	\DineKit\Ordering\unlock_table( $table_id );
	if ( function_exists( '\DineKit\Languages\remember_order_language' ) ) {
		\DineKit\Languages\remember_order_language( $oid, $request->get_param( 'lang' ) );
	}

	// The guest's note for THIS round ("no coriander", "nut allergy at seat 2").
	// It rides on the round's own lines exactly as a staff-fired round's note
	// does, so a later round from the same table can never overwrite it.
	$fnote = sanitize_text_field( (string) $request->get_param( 'notes' ) );

	// A unique id for THIS round — never the timestamp alone, which only has
	// second precision, so two guests sending within the same second would
	// otherwise merge into one Kitchen Display ticket.
	$round_id = uniqid( 'r', true );

	// Append the new lines, marked fired (auto-fire to the kitchen).
	//
	// Compare-and-swap on the stored JSON rather than a plain read-modify-write:
	// two guests at the same table pressing "Send to kitchen" together would both
	// read the same list, and the slower write would silently drop the other's
	// entire round. `update_post_meta()`'s $prev_value only matches while the
	// value is still the one we read, so a lost race re-reads and re-applies.
	$total = 0.0;
	$saved = false;
	for ( $attempt = 0; $attempt < 10; $attempt++ ) {
		// Post meta is cached for the life of the request, so a retry would keep
		// re-reading the same stale list and never win. Drop it and read the DB.
		wp_cache_delete( $oid, 'post_meta' );
		$raw      = (string) get_post_meta( $oid, 'dinekit_order_items', true );
		$existing = json_decode( $raw, true );
		$existing = is_array( $existing ) ? $existing : array();
		foreach ( $computed['items'] as $line ) {
			$line['fired']   = true;
			$line['firedAt'] = $now;
			$line['firedId'] = $round_id; // Groups this round's lines on the KDS.
			$line['kstage']  = 'new';     // A fresh round starts in the kitchen's "New" column.
			if ( '' !== $fnote ) {
				$line['fnote'] = $fnote;
			}
			$existing[] = $line;
		}
		$total = 0.0;
		foreach ( $existing as $li ) {
			$total += (float) $li['lineTotal'];
		}
		$next = wp_slash( wp_json_encode( $existing ) );
		// $raw is the stored (unslashed) value, which is what $prev_value is
		// compared against; the value we write is slashed as WordPress expects.
		$saved = '' === $raw
			? (bool) add_post_meta( $oid, 'dinekit_order_items', $next, true )
			: (bool) update_post_meta( $oid, 'dinekit_order_items', $next, $raw );
		if ( $saved ) {
			break;
		}
		usleep( 50000 ); // Another round landed first — re-read and re-apply.
	}
	if ( ! $saved ) {
		return new \WP_Error( 'dinekit_table_busy', __( 'The kitchen is busy right now — please try again in a moment.', 'dinekit' ), array( 'status' => 409 ) );
	}
	update_post_meta( $oid, 'dinekit_order_total', number_format( $total, 2, '.', '' ) );
	\DineKit\Ordering\sync_adjustments( $oid ); // A percentage discount follows the food.
	update_post_meta( $oid, 'dinekit_order_status', 'sent' );
	$count = count( $computed['items'] );
	/* translators: %d: number of items. */
	\DineKit\Ordering\log_event( $oid, sprintf( _n( 'Guest ordered %d item at the table (QR)', 'Guest ordered %d items at the table (QR)', $count, 'dinekit' ), $count ) . ( '' !== $fnote ? ' — “' . $fnote . '”' : '' ) );

	// Fire a kitchen ticket if an email printer is configured.
	$settings = \DineKit\Ordering\get_settings();
	if ( ! empty( $settings['printer_email'] ) ) {
		require_once DINEKIT_DIR . 'includes/ordering/emails.php';
		\DineKit\Ordering\Emails\printer_ticket( $oid );
	}
	\DineKit\Ordering\fire_round( $oid, $round_id, 'qr' );

	return rest_ensure_response(
		array(
			'ok'     => true,
			'table'  => $name,
			'number' => (int) get_post_meta( $oid, 'dinekit_order_number', true ),
		)
	);
}

/**
 * GET /pos/table-qr — per-table order links for printing QR codes.
 *
 * @return \WP_REST_Response
 */
function rest_links() {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_table',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'no_found_rows'  => true,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		)
	);
	$out = array();
	foreach ( $ids as $tid ) {
		$out[] = array(
			'id'   => (int) $tid,
			'name' => get_the_title( $tid ),
			'url'  => table_url( $tid ),
		);
	}
	return rest_ensure_response( $out );
}
