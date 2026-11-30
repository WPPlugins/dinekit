<?php
/**
 * Loyalty — a simple points scheme for the POS. Members (a CPT) earn points per
 * £ spent when a tab settles and can redeem points as a discount on a bill.
 * No custom tables. The two rates are set in Orders → Settings → Loyalty; the
 * constants below are the defaults. With "points on online orders" on, a
 * guest can tick a box at the online checkout and collect points too.
 *
 * @package DineKit
 */

namespace DineKit\Loyalty;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CPT          = 'dinekit_member';
const EARN_RATE    = 1.0;  // Points earned per £1 spent.
const REDEEM_VALUE = 0.05; // £ value of one point when redeemed (20 pts = £1).

/**
 * Boot: CPT + REST.
 *
 * @return void
 */
function init() {
	add_action( 'init', __NAMESPACE__ . '\\register_cpt' );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	// Points are given when an order is paid, however it was paid (till, card
	// online, card on collection).
	add_action( 'added_post_meta', __NAMESPACE__ . '\\on_payment_meta', 10, 4 );
	add_action( 'updated_post_meta', __NAMESPACE__ . '\\on_payment_meta', 10, 4 );
	// Points spent online come back if the order is cancelled before it is paid.
	add_action( 'added_post_meta', __NAMESPACE__ . '\\on_order_cancelled', 10, 4 );
	add_action( 'updated_post_meta', __NAMESPACE__ . '\\on_order_cancelled', 10, 4 );
}

/**
 * Points earned for every 1 of currency spent.
 *
 * @return float
 */
function earn_rate() {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$s = \DineKit\Ordering\get_settings();
	return isset( $s['loyalty_earn'] ) ? max( 0.0, (float) $s['loyalty_earn'] ) : EARN_RATE;
}

/**
 * What one point is worth when it is redeemed, in currency.
 *
 * @return float
 */
function redeem_value() {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$s   = \DineKit\Ordering\get_settings();
	$per = isset( $s['loyalty_redeem'] ) ? (int) $s['loyalty_redeem'] : 0;
	return $per > 0 ? 1.0 / $per : REDEEM_VALUE;
}

/**
 * Are points offered at the online checkout?
 *
 * @return bool
 */
function online_enabled() {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	return ! empty( \DineKit\Ordering\get_settings()['loyalty_online'] );
}

/**
 * Points an amount earns.
 *
 * @param float $amount Amount paid.
 * @return int
 */
function points_for( $amount ) {
	return (int) floor( round( max( 0.0, (float) $amount ) * earn_rate(), 4 ) );
}

/**
 * The member with this email or phone, or a new one. Email is checked first.
 *
 * @param string $name  Guest name.
 * @param string $email Guest email.
 * @param string $phone Guest phone.
 * @return int Member id (0 when there is nothing to go on).
 */
function find_or_create( $name, $email, $phone ) {
	$email = sanitize_email( (string) $email );
	$phone = sanitize_text_field( (string) $phone );
	foreach ( array(
		'dinekit_member_email' => $email,
		'dinekit_member_phone' => $phone,
	) as $key => $value ) {
		if ( '' === $value ) {
			continue;
		}
		$found = get_posts(
			array(
				'post_type'      => CPT,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( $found ) {
			return (int) $found[0];
		}
	}
	if ( '' === $email && '' === $phone ) {
		return 0;
	}
	$name = sanitize_text_field( (string) $name );
	$id   = wp_insert_post(
		array(
			'post_type'   => CPT,
			'post_status' => 'publish',
			'post_title'  => '' !== $name ? $name : ( '' !== $email ? $email : $phone ),
		)
	);
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	update_post_meta( $id, 'dinekit_member_phone', $phone );
	update_post_meta( $id, 'dinekit_member_email', $email );
	update_post_meta( $id, 'dinekit_member_points', 0 );
	return (int) $id;
}

/**
 * An order has just become paid: give its member their points.
 *
 * @param int    $meta_id Meta id.
 * @param int    $post_id Order id.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 * @return void
 */
function on_payment_meta( $meta_id, $post_id, $key, $value ) {
	unset( $meta_id );
	if ( 'dinekit_order_payment' !== $key || 'paid' !== $value ) {
		return;
	}
	$member = (int) get_post_meta( $post_id, 'dinekit_order_member', true );
	if ( $member && CPT === get_post_type( $member ) ) {
		award( (int) $post_id, $member );
	}
}

/**
 * Register the member CPT.
 *
 * @return void
 */
function register_cpt() {
	register_post_type(
		CPT,
		array(
			'labels'       => array( 'name' => __( 'Members', 'dinekit' ) ),
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
		)
	);
}

/**
 * Serialize a member.
 *
 * @param int $id Member id.
 * @return array<string,mixed>
 */
function member_response( $id ) {
	return array(
		'id'     => (int) $id,
		'name'   => get_the_title( $id ),
		'phone'  => (string) get_post_meta( $id, 'dinekit_member_phone', true ),
		'email'  => (string) get_post_meta( $id, 'dinekit_member_email', true ),
		'points' => (int) get_post_meta( $id, 'dinekit_member_points', true ),
	);
}

/**
 * Adjust a member's points (never below zero).
 *
 * @param int $id    Member id.
 * @param int $delta Change (may be negative).
 * @return void
 */
function add_points( $id, $delta ) {
	$p = max( 0, (int) get_post_meta( $id, 'dinekit_member_points', true ) + (int) $delta );
	update_post_meta( $id, 'dinekit_member_points', $p );
}

/**
 * On settle: award earned points (minus any redeemed) to the tab's member. Runs
 * once per order (guarded by a flag).
 *
 * @param int $order_id  Order id.
 * @param int $member_id Member id.
 * @return void
 */
function award( $order_id, $member_id ) {
	if ( get_post_meta( $order_id, 'dinekit_order_loyalty_done', true ) ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$earned = points_for( \DineKit\Ordering\grand_total( $order_id ) );
	// Points spent online were already taken off when the order was placed.
	$redeemed = get_post_meta( $order_id, 'dinekit_order_redeem_taken', true ) ? 0 : (int) get_post_meta( $order_id, 'dinekit_order_redeem', true );
	add_points( $member_id, $earned - $redeemed );
	update_post_meta( $order_id, 'dinekit_order_loyalty_done', 1 );
}

/**
 * Register REST routes (member lookup + create), gated on the orders permission.
 *
 * @return void
 */
function register_routes() {
	$ns = 'dinekit/v1';
	require_once DINEKIT_DIR . 'includes/access.php';
	$ops = static function () {
		return \DineKit\Access\can( 'orders' );
	};
	register_rest_route(
		$ns,
		'/members',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\rest_search',
				'permission_callback' => $ops,
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\rest_create',
				'permission_callback' => $ops,
			),
		)
	);
	// Spending points at the online checkout: the guest proves the points are
	// theirs with a code emailed to the member's address.
	register_rest_route(
		$ns,
		'/loyalty/code',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_send_code',
			'permission_callback' => '__return_true',
		)
	);
	register_rest_route(
		$ns,
		'/loyalty/check',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_check_code',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * Can guests spend points at the online checkout?
 *
 * @return bool
 */
function spend_online_enabled() {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	return ! empty( \DineKit\Ordering\get_settings()['loyalty_spend'] );
}

/**
 * The member with exactly this email, or 0.
 *
 * @param string $email Email.
 * @return int
 */
function member_by_email( $email ) {
	$email = sanitize_email( (string) $email );
	if ( '' === $email ) {
		return 0;
	}
	$found = get_posts(
		array(
			'post_type'      => CPT,
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_key'       => 'dinekit_member_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	return $found ? (int) $found[0] : 0;
}

/**
 * Per-visitor rate limit for the public loyalty routes.
 *
 * @param string $what  Bucket name.
 * @param int    $limit Allowed per hour.
 * @return bool True when over the limit.
 */
function over_limit( $what, $limit ) {
	$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'na';
	$key  = 'dinekit_loy_rl_' . $what . '_' . md5( $ip );
	$hits = (int) get_transient( $key );
	if ( $hits >= $limit ) {
		return true;
	}
	set_transient( $key, $hits + 1, HOUR_IN_SECONDS );
	return false;
}

/**
 * POST /loyalty/code {email} — email a 6-digit code to a member with points.
 *
 * Always answers the same way, so nobody can find out who is a member.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_send_code( $request ) {
	if ( ! spend_online_enabled() ) {
		return new \WP_Error( 'dinekit_loy_off', __( 'Points cannot be used online here.', 'dinekit' ), array( 'status' => 403 ) );
	}
	if ( over_limit( 'code', 6 ) ) {
		return new \WP_Error( 'dinekit_loy_rl', __( 'Too many attempts — please try again shortly.', 'dinekit' ), array( 'status' => 429 ) );
	}
	$email  = sanitize_email( (string) $request->get_param( 'email' ) );
	$member = member_by_email( $email );
	$sent   = array(
		'ok'      => true,
		'message' => __( 'If this email has points with us, we have sent it a code. It works for 10 minutes.', 'dinekit' ),
	);
	if ( ! $member || (int) get_post_meta( $member, 'dinekit_member_points', true ) < 1 ) {
		return rest_ensure_response( $sent );
	}
	$code = (string) wp_rand( 100000, 999999 );
	set_transient(
		'dinekit_loy_code_' . md5( strtolower( $email ) ),
		array(
			'hash'   => wp_hash( $code ),
			'member' => $member,
			'tries'  => 0,
		),
		10 * MINUTE_IN_SECONDS
	);
	require_once DINEKIT_DIR . 'includes/emails.php';
	\DineKit\Emails\send(
		$email,
		/* translators: %s: restaurant name. */
		sprintf( __( 'Your code for using your points at %s', 'dinekit' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
		'<p style="font-size:28px;font-weight:700;letter-spacing:4px;margin:12px 0">' . esc_html( $code ) . '</p><p>' . esc_html__( 'Enter this code at the checkout to use your loyalty points. It works for 10 minutes. If you did not ask for it, you can ignore this email.', 'dinekit' ) . '</p>'
	);
	return rest_ensure_response( $sent );
}

/**
 * POST /loyalty/check {email, code} — the member's points, and a short-lived
 * pass that lets this checkout spend them.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_check_code( $request ) {
	if ( ! spend_online_enabled() ) {
		return new \WP_Error( 'dinekit_loy_off', __( 'Points cannot be used online here.', 'dinekit' ), array( 'status' => 403 ) );
	}
	if ( over_limit( 'check', 20 ) ) {
		return new \WP_Error( 'dinekit_loy_rl', __( 'Too many attempts — please try again shortly.', 'dinekit' ), array( 'status' => 429 ) );
	}
	$email = sanitize_email( (string) $request->get_param( 'email' ) );
	$code  = preg_replace( '/\D/', '', (string) $request->get_param( 'code' ) );
	$key   = 'dinekit_loy_code_' . md5( strtolower( $email ) );
	$entry = get_transient( $key );
	$wrong = new \WP_Error( 'dinekit_loy_code', __( 'That code is not right, or it has run out. Please check it, or ask for a new one.', 'dinekit' ), array( 'status' => 400 ) );
	if ( ! is_array( $entry ) || '' === $email ) {
		return $wrong;
	}
	if ( ! hash_equals( (string) $entry['hash'], wp_hash( $code ) ) ) {
		$entry['tries'] = (int) $entry['tries'] + 1;
		if ( $entry['tries'] >= 5 ) {
			delete_transient( $key );
		} else {
			set_transient( $key, $entry, 10 * MINUTE_IN_SECONDS );
		}
		return $wrong;
	}
	delete_transient( $key );
	$member = (int) $entry['member'];
	$pass   = wp_generate_password( 32, false );
	set_transient( 'dinekit_loy_pass_' . $pass, $member, 30 * MINUTE_IN_SECONDS );
	return rest_ensure_response(
		array(
			'ok'         => true,
			'pass'       => $pass,
			'points'     => (int) get_post_meta( $member, 'dinekit_member_points', true ),
			'pointValue' => round( redeem_value(), 6 ),
		)
	);
}

/**
 * The member a checkout pass belongs to, or 0.
 *
 * @param string $pass Pass from rest_check_code().
 * @return int
 */
function member_for_pass( $pass ) {
	$pass = preg_replace( '/[^A-Za-z0-9]/', '', (string) $pass );
	if ( '' === $pass ) {
		return 0;
	}
	$member = (int) get_transient( 'dinekit_loy_pass_' . $pass );
	return ( $member && CPT === get_post_type( $member ) ) ? $member : 0;
}

/**
 * Spend points on a new online order: take them off the member now (so they
 * cannot be spent twice) and show their value as the bill's loyalty discount.
 * They come back if the order is cancelled before it is paid.
 *
 * @param int $order_id Order id.
 * @param int $member   Member id.
 * @param int $points   Points asked for.
 * @return int Points actually spent.
 */
function spend_on_order( $order_id, $member, $points ) {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$have = (int) get_post_meta( $member, 'dinekit_member_points', true );
	// Points come off the food (as every discount does), never the delivery fee
	// or a tip, so a guest is never charged points they get nothing for.
	$food  = 0.0;
	$lines = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
	foreach ( is_array( $lines ) ? $lines : array() as $li ) {
		if ( empty( $li['refunded'] ) ) {
			$food += (float) ( $li['lineTotal'] ?? 0 );
		}
	}
	$max_bal = (int) floor( round( max( 0, $food ) / redeem_value(), 4 ) );
	$pts     = max( 0, min( (int) $points, $have, $max_bal ) );
	if ( $pts < 1 ) {
		return 0;
	}
	add_points( $member, -$pts );
	update_post_meta( $order_id, 'dinekit_order_member', $member );
	update_post_meta( $order_id, 'dinekit_order_redeem', $pts );
	update_post_meta( $order_id, 'dinekit_order_redeem_taken', 1 );
	\DineKit\Ordering\save_adjustments(
		$order_id,
		array(
			array(
				'id'     => 'loyalty',
				'kind'   => 'loyalty',
				'amount' => round( $pts * redeem_value(), 2 ),
				'points' => $pts,
				'by'     => 0,
				'byName' => __( 'Guest (online)', 'dinekit' ),
				'at'     => current_time( 'c' ),
			),
		)
	);
	/* translators: %d: points. */
	\DineKit\Ordering\log_event( $order_id, sprintf( __( 'Guest used %d loyalty points online', 'dinekit' ), $pts ) );
	return $pts;
}

/**
 * An order was cancelled: give back points that were taken for it online
 * and never paid for.
 *
 * @param int    $meta_id Meta id.
 * @param int    $post_id Order id.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 * @return void
 */
function on_order_cancelled( $meta_id, $post_id, $key, $value ) {
	unset( $meta_id );
	if ( 'dinekit_order_status' !== $key || 'cancelled' !== $value ) {
		return;
	}
	if ( ! get_post_meta( $post_id, 'dinekit_order_redeem_taken', true ) || get_post_meta( $post_id, 'dinekit_order_loyalty_done', true ) ) {
		return;
	}
	$member = (int) get_post_meta( $post_id, 'dinekit_order_member', true );
	$pts    = (int) get_post_meta( $post_id, 'dinekit_order_redeem', true );
	delete_post_meta( $post_id, 'dinekit_order_redeem_taken' );
	if ( $member && $pts > 0 && CPT === get_post_type( $member ) ) {
		add_points( $member, $pts );
		require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
		/* translators: %d: points. */
		\DineKit\Ordering\log_event( $post_id, sprintf( __( '%d loyalty points given back to the guest', 'dinekit' ), $pts ) );
	}
}

/**
 * GET /members?q= — search by name, phone or email.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function rest_search( $request ) {
	$q = sanitize_text_field( (string) $request->get_param( 'q' ) );
	if ( strlen( $q ) < 1 ) {
		return rest_ensure_response( array() );
	}
	$by_name = get_posts(
		array(
			'post_type'      => CPT,
			'post_status'    => 'publish',
			's'              => $q,
			'posts_per_page' => 10,
			'no_found_rows'  => true,
			'fields'         => 'ids',
		)
	);
	$by_meta = get_posts(
		array(
			'post_type'      => CPT,
			'post_status'    => 'publish',
			'posts_per_page' => 10,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'     => 'dinekit_member_phone',
					'value'   => $q,
					'compare' => 'LIKE',
				),
				array(
					'key'     => 'dinekit_member_email',
					'value'   => $q,
					'compare' => 'LIKE',
				),
			),
		)
	);
	$ids     = array_slice( array_values( array_unique( array_merge( $by_name, $by_meta ) ) ), 0, 10 );
	return rest_ensure_response( array_map( __NAMESPACE__ . '\\member_response', $ids ) );
}

/**
 * POST /members — create a member.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_create( $request ) {
	$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
	if ( '' === $name ) {
		$name = sanitize_text_field( (string) $request->get_param( 'phone' ) );
	}
	if ( '' === $name ) {
		return new \WP_Error( 'dinekit_member_name', __( 'Enter a name or phone.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$id = wp_insert_post(
		array(
			'post_type'   => CPT,
			'post_status' => 'publish',
			'post_title'  => $name,
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		return new \WP_Error( 'dinekit_member_save', __( 'Could not create the member.', 'dinekit' ), array( 'status' => 500 ) );
	}
	update_post_meta( $id, 'dinekit_member_phone', sanitize_text_field( (string) $request->get_param( 'phone' ) ) );
	update_post_meta( $id, 'dinekit_member_email', sanitize_email( (string) $request->get_param( 'email' ) ) );
	update_post_meta( $id, 'dinekit_member_points', 0 );
	return rest_ensure_response( member_response( $id ) );
}
