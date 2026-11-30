<?php
/**
 * Ordering REST API — public place-order + admin order board.
 *
 * @package DineKit
 */

namespace DineKit\Ordering\Rest;

use DineKit\Ordering;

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
	return \DineKit\Access\can( 'orders' );
}

/**
 * Ordering settings anyone with Orders may change during service: online
 * ordering on or off, pausing it, and the service charge on a bill. Everything
 * else needs the Settings permission.
 *
 * @return string[]
 */
function service_keys() {
	return array( 'enabled', 'pause_mins', 'service_pct' );
}

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	$ns = 'dinekit/v1';

	// Admin order board.
	register_rest_route(
		$ns,
		'/orders',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\list_orders',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\create_order',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);
	register_rest_route(
		$ns,
		'/orders/settings',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\get_settings',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\save_settings',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);
	register_rest_route(
		$ns,
		'/orders/(?P<id>\d+)',
		array(
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => __NAMESPACE__ . '\\update_order',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => __NAMESPACE__ . '\\delete_order',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);

	// POS: the order-taking item grid (authenticated staff), and appending lines
	// to an open dine-in tab.
	register_rest_route(
		$ns,
		'/pos/menu',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\pos_menu',
			'permission_callback' => __NAMESPACE__ . '\\can_manage',
		)
	);
	register_rest_route(
		$ns,
		'/orders/(?P<id>\d+)/lines',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\add_lines',
			'permission_callback' => __NAMESPACE__ . '\\can_manage',
		)
	);
	// POS: a single table's past (settled) orders, for the order-pad history panel.
	register_rest_route(
		$ns,
		'/orders/table/(?P<id>\d+)/history',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\table_history',
			'permission_callback' => __NAMESPACE__ . '\\can_manage',
		)
	);
	register_rest_route(
		$ns,
		'/pos/item-stock',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\set_item_stock',
			'permission_callback' => __NAMESPACE__ . '\\can_manage',
		)
	);

	// Public: place an order. Named distinctly from the admin /orders* family so
	// route matching can't fold it into an admin-permissioned route.
	register_rest_route(
		$ns,
		'/checkout',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\place_order',
			'permission_callback' => '__return_true',
		)
	);

	// Public: the guest's own unpaid order, by its key: pick the payment up
	// again after a refresh, or switch to paying on collection.
	register_rest_route(
		$ns,
		'/checkout-order/(?P<id>\\d+)',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\checkout_order_state',
			'permission_callback' => '__return_true',
		)
	);
	register_rest_route(
		$ns,
		'/checkout-order/(?P<id>\\d+)/pay-later',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\checkout_order_pay_later',
			'permission_callback' => '__return_true',
		)
	);

	// Public: which delivery zone a postcode is in (its fee and minimum).
	register_rest_route(
		$ns,
		'/delivery-zone',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\delivery_zone',
			'permission_callback' => '__return_true',
		)
	);

	// Public: which fulfilment times are already full. Same naming rule as
	// /checkout — anything starting "orders" inherits the admin permission.
	register_rest_route(
		$ns,
		'/checkout-slots',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\checkout_slots',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * GET /checkout-slots?times=asap,19:00,19:15 — the subset that is at capacity.
 *
 * Public and read-only. It reveals only whether a slot is full (never counts or
 * order details), which is the same thing the diner would learn by trying to
 * check out. Input is capped and format-validated so it can't be used to make
 * the site do arbitrary work.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function checkout_slots( $request ) {
	$raw   = (string) $request->get_param( 'times' );
	$times = array_filter(
		array_map( 'trim', explode( ',', $raw ) ),
		static function ( $t ) {
			return 'asap' === $t || preg_match( '/^\d{1,2}:\d{2}$/', $t );
		}
	);
	$times = array_slice( array_values( $times ), 0, 60 );

	// Optional scheduled day (pre-orders): capacity is counted against THAT
	// day, and the response carries the day's open periods so the picker can
	// offer only times the venue actually trades.
	$settings = Ordering\get_settings();
	$date     = sanitize_text_field( (string) $request->get_param( 'date' ) );
	$max_day  = wp_date( 'Y-m-d', strtotime( '+' . (int) $settings['preorder_days'] . ' days' ) );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $date <= wp_date( 'Y-m-d' ) || $date > $max_day ) {
		$date = '';
	}
	$out = array(
		'full' => $times ? array_values( Ordering\full_slots( $times, $date ) ) : array(),
	);
	if ( '' !== $date ) {
		$out['periods'] = Ordering\periods_for_date( $date );
	} else {
		// Today: the exact times the server will accept (now + prep, inside
		// today's opening hours), so the picker never offers one it would refuse.
		// While closed, only when the restaurant takes orders for later today.
		require_once DINEKIT_DIR . 'includes/table-order.php';
		$token             = preg_replace( '/[^A-Za-z0-9]/', '', (string) $request->get_param( 'table' ) );
		$state             = Ordering\today_checkout_state( '' !== $token && \DineKit\TableOrder\table_by_token( $token ) ? 'table' : 'collection' );
		$out['accepting']  = $state['accepting'];
		$out['laterToday'] = $state['later'];
		$out['message']    = $state['message'];
		$out['slots']      = ( $state['accepting'] || $state['later'] ) ? Ordering\today_slots() : array();
	}
	return rest_ensure_response( $out );
}

/* -------------------------------------------------------------------------- */
/* Admin                                                                      */
/* -------------------------------------------------------------------------- */

/**
 * Serialize an order.
 *
 * @param int $id Order id.
 * @return array<string,mixed>
 */
function order_response( $id ) {
	require_once DINEKIT_DIR . 'includes/track.php';
	require_once DINEKIT_DIR . 'includes/tax.php';
	require_once DINEKIT_DIR . 'includes/receipts.php';
	$items     = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	$history   = json_decode( (string) get_post_meta( $id, 'dinekit_order_history', true ), true );
	$emaillog  = json_decode( (string) get_post_meta( $id, 'dinekit_order_email_log', true ), true );
	$channel   = (string) get_post_meta( $id, 'dinekit_order_channel', true );
	$table_id  = (int) get_post_meta( $id, 'dinekit_order_table_id', true );
	$pay_token = (string) get_post_meta( $id, 'dinekit_order_pay_token', true );
	$member_id = (int) get_post_meta( $id, 'dinekit_order_member', true );
	$tenders   = json_decode( (string) get_post_meta( $id, 'dinekit_order_tenders', true ), true );
	$tenders   = is_array( $tenders ) ? $tenders : array();
	$food      = (float) get_post_meta( $id, 'dinekit_order_total', true );
	$service   = (float) get_post_meta( $id, 'dinekit_order_service', true );
	$tip       = (float) get_post_meta( $id, 'dinekit_order_tip', true );
	$discount  = (float) get_post_meta( $id, 'dinekit_order_discount', true );
	$tax_added = \DineKit\Tax\added( $id );
	$rounding  = 0.0; // Cash rounding: what the rounded cash payments added or took off.
	$paid      = 0.0;
	foreach ( $tenders as $t ) {
		$paid     += (float) $t['amount'];
		$rounding += (float) ( $t['rounding'] ?? 0 );
	}
	$rounding = round( $rounding, 2 );
	$grand    = round( $food + $service + $tip - $discount + $tax_added + $rounding, 2 );
	return array(
		'id'             => (int) $id,
		'number'         => (int) get_post_meta( $id, 'dinekit_order_number', true ),
		'items'          => is_array( $items ) ? $items : array(),
		'total'          => (string) get_post_meta( $id, 'dinekit_order_total', true ),
		'status'         => (string) get_post_meta( $id, 'dinekit_order_status', true ),
		'name'           => (string) get_post_meta( $id, 'dinekit_order_name', true ),
		'email'          => (string) get_post_meta( $id, 'dinekit_order_email', true ),
		'phone'          => (string) get_post_meta( $id, 'dinekit_order_phone', true ),
		'notes'          => (string) get_post_meta( $id, 'dinekit_order_notes', true ),
		'when'           => (string) get_post_meta( $id, 'dinekit_order_when', true ),
		'whenDate'       => (string) get_post_meta( $id, 'dinekit_order_when_date', true ),
		'payment'        => (string) get_post_meta( $id, 'dinekit_order_payment', true ),
		'source'         => (string) get_post_meta( $id, 'dinekit_order_source', true ),
		'fulfilment'     => 'delivery' === get_post_meta( $id, 'dinekit_order_fulfilment', true ) ? 'delivery' : 'collection',
		'address'        => (string) get_post_meta( $id, 'dinekit_order_address', true ),
		// The delivery zone the order's postcode fell in ('' when zones are not used).
		'zone'           => (string) get_post_meta( $id, 'dinekit_order_zone', true ),
		'fee'            => (string) get_post_meta( $id, 'dinekit_order_fee', true ),
		'channel'        => '' !== $channel ? $channel : 'online',
		'tableId'        => $table_id,
		'table'          => $table_id ? (string) get_the_title( $table_id ) : '',
		'covers'         => (int) get_post_meta( $id, 'dinekit_order_covers', true ),
		'tenders'        => $tenders,
		// Dishes already paid for by item (line uids), and the bill this one was split from.
		'paidLines'      => Ordering\paid_line_uids( $id ),
		'splitFrom'      => (int) get_post_meta( $id, 'dinekit_order_split_from', true ),
		// Tax inside the bill, from the rates stored on the order (null when none).
		'tax'            => \DineKit\Tax\summary( $id ),
		// The original sale's tax, kept as it was when the bill was paid (refunds
		// never change it; each refund's own tax is on its payment record). Null
		// until the order is paid in full or refunded.
		'taxSale'        => json_decode( (string) get_post_meta( $id, 'dinekit_order_tax_sale', true ), true ),
		// The restaurant's legal details for receipts (only the filled-in ones).
		'business'       => (object) \DineKit\Tax\business(),
		'service'        => number_format( $service, 2, '.', '' ),
		'tip'            => number_format( $tip, 2, '.', '' ),
		'discount'       => number_format( $discount, 2, '.', '' ),
		// What makes up the discount: manual discounts, complimentary items and
		// loyalty points, each with who gave it, when and why.
		'adjustments'    => Ordering\adjustments( $id ),
		// Items taken off the bill (who, when, why), and sent dishes the kitchen
		// still has to be told were cancelled.
		'removedLines'   => (array) ( json_decode( (string) get_post_meta( $id, 'dinekit_order_removed_lines', true ), true ) ?? array() ),
		'kitchenCancels' => (array) ( json_decode( (string) get_post_meta( $id, 'dinekit_order_kitchen_cancels', true ), true ) ?? array() ),
		// The language the guest was reading when they ordered (null = the
		// restaurant's own). Information for staff; the order is not translated.
		'guestLanguage'  => function_exists( '\DineKit\Languages\order_language' ) ? \DineKit\Languages\order_language( $id ) : null,
		// Dish names, sizes and options that read differently in the kitchen's
		// language (original => kitchen wording). Empty when none is chosen.
		'kitchenWords'   => (object) ( function_exists( '\DineKit\Languages\kitchen_words' ) ? \DineKit\Languages\kitchen_words( $items ) : array() ),
		// The printed receipt's language ('' = the restaurant's own) and the dish
		// words that differ in it.
		'receiptLang'    => function_exists( '\DineKit\Languages\receipt_language' ) ? \DineKit\Languages\receipt_language( $id ) : '',
		'receiptWords'   => (object) ( function_exists( '\DineKit\Languages\receipt_words' ) ? \DineKit\Languages\receipt_words( $id, $items ) : array() ),
		// Tax added on top of the prices ('0.00' when prices include tax).
		'taxAdded'       => number_format( $tax_added, 2, '.', '' ),
		'taxMode'        => \DineKit\Tax\order_exclusive( $id ) ? 'exclusive' : 'inclusive',
		// So the till can keep the tax right while it is offline (see posOffline.js).
		'taxRates'       => \DineKit\Tax\order_exclusive( $id ) ? (object) wp_list_pluck( \DineKit\Tax\rates(), 'rate' ) : null,
		'taxCharge'      => \DineKit\Tax\order_exclusive( $id ) ? \DineKit\Tax\charge_rate( $id ) : null,
		// Cash rounding already inside grandTotal (signed; '0.00' when none).
		'cashRounding'   => number_format( $rounding, 2, '.', '' ),
		'grandTotal'     => number_format( $grand, 2, '.', '' ),
		'paid'           => number_format( $paid, 2, '.', '' ),
		'balance'        => number_format( round( $grand - $paid, 2 ), 2, '.', '' ),
		'payUrl'         => '' !== $pay_token ? add_query_arg( 'dinekit_pay', $pay_token, home_url( '/' ) ) : '',
		'memberId'       => $member_id,
		'memberName'     => $member_id ? (string) get_the_title( $member_id ) : '',
		'memberPoints'   => $member_id ? (int) get_post_meta( $member_id, 'dinekit_member_points', true ) : 0,
		'redeem'         => (int) get_post_meta( $id, 'dinekit_order_redeem', true ),
		// What one loyalty point takes off a bill (Orders → Settings → Loyalty).
		'pointValue'     => function_exists( '\DineKit\Loyalty\redeem_value' ) ? round( \DineKit\Loyalty\redeem_value(), 6 ) : 0.05,
		'pi'             => (string) get_post_meta( $id, 'dinekit_order_pi', true ),
		'archived'       => '1' === (string) get_post_meta( $id, 'dinekit_order_archived', true ),
		'refundDue'      => '1' === (string) get_post_meta( $id, 'dinekit_order_refund_due', true ),
		'printed'        => (string) get_post_meta( $id, 'dinekit_order_printed', true ),
		'history'        => is_array( $history ) ? $history : array(),
		'emailLog'       => is_array( $emaillog ) ? $emaillog : array(),
		// When it should be ready (set on accept; staff can move it) and the page
		// where the guest follows the order. Empty for table tabs.
		'readyAt'        => \DineKit\Track\ready_ts( $id ) ? gmdate( 'Y-m-d\TH:i:s\Z', \DineKit\Track\ready_ts( $id ) ) : '',
		'readyLabel'     => \DineKit\Track\ready_label( $id ),
		'trackUrl'       => ( 'dine_in' !== $channel && '' !== (string) get_post_meta( $id, \DineKit\Track\TOKEN_META, true ) ) ? \DineKit\Track\url( $id ) : '',
		'placed'         => (string) get_post_time( 'c', false, $id ),
		'checkedAt'      => (string) get_post_meta( $id, 'dinekit_order_checked', true ),
	) + \DineKit\Receipts\response_fields( $id );
}

/**
 * POST /orders — staff creates an order manually (phone/walk-in). Amount is
 * recomputed server-side; no rate-limit/honeypot (admin-only).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function create_order( $request ) {
	// Idempotency: a client that queued this order offline sends a stable
	// clientRef. If we've already created an order for that ref (e.g. the tablet
	// reconnected and replayed the queue), return the existing one instead of
	// minting a duplicate.
	$client_ref = sanitize_text_field( (string) $request->get_param( 'clientRef' ) );
	if ( '' !== $client_ref ) {
		$existing = find_order_by_client_ref( $client_ref );
		if ( $existing ) {
			return rest_ensure_response( order_response( $existing ) );
		}
	}
	$channel  = (string) $request->get_param( 'channel' );
	$channel  = in_array( $channel, array( 'online', 'takeaway', 'dine_in', 'delivery' ), true ) ? $channel : 'takeaway';
	$dine_in  = 'dine_in' === $channel;
	$computed = Ordering\recompute( (array) $request->get_param( 'items' ) );
	$bad      = Ordering\options_error( $computed );
	if ( $bad ) {
		return $bad;
	}
	// A dine-in tab may be opened empty (items added as the meal goes); every
	// other channel needs at least one line.
	if ( empty( $computed['items'] ) && ! $dine_in ) {
		return new \WP_Error( 'dinekit_order_empty', __( 'Add at least one item.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
	if ( '' === $name ) {
		$name = __( 'Walk-in', 'dinekit' );
	}
	$when = sanitize_text_field( (string) $request->get_param( 'when' ) );
	if ( 'asap' !== $when && ! preg_match( '/^\d{1,2}:\d{2}$/', $when ) ) {
		$when = 'asap';
	}
	$payment = (string) $request->get_param( 'payment' );
	$payment = in_array( $payment, array( 'paid', 'unpaid', 'on_collection' ), true ) ? $payment : 'unpaid';

	$number  = Ordering\next_number();
	$post_id = wp_insert_post(
		array(
			'post_type'   => 'dinekit_order',
			'post_status' => 'publish',
			/* translators: %d: order number. */
			'post_title'  => sprintf( __( 'Order #%d', 'dinekit' ), $number ),
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return new \WP_Error( 'dinekit_order_save', __( 'Could not create the order.', 'dinekit' ), array( 'status' => 500 ) );
	}

	update_post_meta( $post_id, 'dinekit_order_number', $number );
	update_post_meta( $post_id, 'dinekit_order_items', wp_slash( wp_json_encode( $computed['items'] ) ) );
	update_post_meta( $post_id, 'dinekit_order_total', number_format( $computed['total'], 2, '.', '' ) );
	// A counter order rung up on the till (`held`) waits like a tab until staff
	// send it; only then does it reach the kitchen. Phone orders go straight in.
	$held = 'takeaway' === $channel && rest_sanitize_boolean( $request->get_param( 'held' ) );
	update_post_meta( $post_id, 'dinekit_order_status', ( $dine_in || $held ) ? 'open' : 'new' );
	update_post_meta( $post_id, 'dinekit_order_channel', $channel );
	if ( $dine_in ) {
		update_post_meta( $post_id, 'dinekit_order_table_id', (int) $request->get_param( 'tableId' ) );
		update_post_meta( $post_id, 'dinekit_order_covers', max( 0, (int) $request->get_param( 'covers' ) ) );
	}
	update_post_meta( $post_id, 'dinekit_order_name', $name );
	update_post_meta( $post_id, 'dinekit_order_email', sanitize_email( (string) $request->get_param( 'email' ) ) );
	update_post_meta( $post_id, 'dinekit_order_phone', sanitize_text_field( (string) $request->get_param( 'phone' ) ) );
	update_post_meta( $post_id, 'dinekit_order_notes', sanitize_textarea_field( (string) $request->get_param( 'notes' ) ) );
	update_post_meta( $post_id, 'dinekit_order_when', $when );
	update_post_meta( $post_id, 'dinekit_order_payment', $payment );
	update_post_meta( $post_id, 'dinekit_order_source', 'staff' );
	if ( '' !== $client_ref ) {
		update_post_meta( $post_id, 'dinekit_order_client_ref', $client_ref );
	}
	Ordering\log_event( $post_id, __( 'Order created by staff', 'dinekit' ) );
	if ( $dine_in ) {
		// Opening a tab seats the table in the diary too (marks a due booking
		// seated, or books a walk-in) — every screen reads the same floor.
		// After the name/covers meta above so the diary entry carries them.
		Ordering\link_booking_for_tab( $post_id );
	}

	return rest_ensure_response( order_response( $post_id ) );
}

/**
 * Find an existing order by its client idempotency ref (offline-queue replay).
 *
 * @param string $ref Client-supplied stable ref.
 * @return int Order post id, or 0 if none.
 */
function find_order_by_client_ref( $ref ) {
	if ( '' === $ref ) {
		return 0;
	}
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => 'dinekit_order_client_ref',
					'value' => $ref,
				),
			),
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/**
 * GET /orders — active by default; `?archived=1` returns the archive.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function list_orders( $request ) {
	$archived = '1' === (string) $request->get_param( 'archived' );
	$posts    = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 300,
			'no_found_rows'  => true,
			'orderby'        => 'date',
			'order'          => 'DESC',
			// Archived orders are kept forever (never hard-deleted) but hidden by default.
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => 'dinekit_order_archived',
					'value'   => '1',
					'compare' => $archived ? '=' : '!=',
				),
				$archived ? array(
					'key'     => 'dinekit_order_archived',
					'value'   => 'x', // Never matches — archived view only wants the =1 branch.
					'compare' => '=',
				) : array(
					'key'     => 'dinekit_order_archived',
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
	// Online orders still waiting for their card payment stay off every
	// screen (orders, kitchen, app) until paid or switched to pay on collection.
	$posts  = array_values(
		array_filter(
			$posts,
			static function ( $post ) {
				return ! Ordering\awaiting_card_payment( $post->ID );
			}
		)
	);
	$orders = array_map(
		static function ( $post ) {
			return order_response( $post->ID );
		},
		$posts
	);
	return rest_ensure_response( $orders );
}

/**
 * GET /orders/table/:id/history — a single table's settled (closed) orders,
 * newest first, for the order-pad history panel.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function table_history( $request ) {
	$table_id = (int) $request['id'];
	if ( ! $table_id ) {
		return rest_ensure_response( array() );
	}
	// TODAY only: mid-service the till cares about this service's tabs (fix a
	// payment, check what the last party had) — the full archive lives on the
	// Orders screen, not the order pad.
	$today  = current_time( 'Y-m-d' );
	$posts  = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 30,
			'no_found_rows'  => true,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'date_query'     => array(
				array(
					'after'     => $today . ' 00:00:00',
					'inclusive' => true,
				),
			),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'AND',
				array(
					'key'   => 'dinekit_order_table_id',
					'value' => $table_id,
				),
				array(
					'key'   => 'dinekit_order_status',
					'value' => 'completed',
				),
			),
		)
	);
	$orders = array_map(
		static function ( $post ) {
			return order_response( $post->ID );
		},
		$posts
	);
	return rest_ensure_response( $orders );
}

/**
 * Drop an idempotency ref recorded for an action that then failed, so the
 * client's retry (offline queue, second tap) runs again instead of replaying
 * as already done.
 *
 * @param int    $id  Order id.
 * @param string $ref The client's action ref ('' = none sent).
 * @return void
 */
function forget_action_ref( $id, $ref ) {
	if ( '' === $ref ) {
		return;
	}
	$refs = json_decode( (string) get_post_meta( $id, 'dinekit_order_applied_refs', true ), true );
	$refs = is_array( $refs ) ? array_values( array_diff( $refs, array( $ref ) ) ) : array();
	update_post_meta( $id, 'dinekit_order_applied_refs', wp_slash( wp_json_encode( $refs ) ) );
}

/**
 * The refusal for any write to a bill that was merged into another.
 *
 * @param int $into Order id that now holds the lines.
 * @return \WP_Error
 */
function merged_error( $into ) {
	return new \WP_Error(
		'dinekit_order_merged',
		/* translators: %d: order number. */
		sprintf( __( 'This bill was added to order #%d. Please use that bill.', 'dinekit' ), (int) get_post_meta( $into, 'dinekit_order_number', true ) ),
		array( 'status' => 409 )
	);
}

/**
 * PATCH /orders/:id — accept/reject, change status/payment, or archive. Every
 * change is written to the order's history trail.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function update_order( $request ) {
	$id = (int) $request['id'];
	if ( 'dinekit_order' !== get_post_type( $id ) ) {
		return new \WP_Error( 'dinekit_order_404', __( 'Order not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$action   = (string) $request->get_param( 'action' );
	$statuses = Ordering\statuses();

	// This bill's food and total now live on another bill. A stale screen acting on
	// it would bring it back and bill the same food twice.
	$merged_into = (int) get_post_meta( $id, 'dinekit_order_merged_into', true );
	if ( $merged_into && null === $request->get_param( 'archived' ) ) {
		return merged_error( $merged_into );
	}

	// Idempotency: a write queued while the tablet was offline carries a stable
	// ref that was also sent on the original (unanswered) attempt. If we already
	// applied that ref, return the order untouched rather than doing it twice —
	// without this, replaying a `void_line` would remove a second line and a
	// `fire` would open a second kitchen round.
	$action_ref = sanitize_text_field( (string) $request->get_param( 'ref' ) );
	if ( '' !== $action_ref ) {
		$applied_refs = json_decode( (string) get_post_meta( $id, 'dinekit_order_applied_refs', true ), true );
		$applied_refs = is_array( $applied_refs ) ? $applied_refs : array();
		if ( in_array( $action_ref, $applied_refs, true ) ) {
			return rest_ensure_response( order_response( $id ) );
		}
		$applied_refs[] = $action_ref;
		update_post_meta( $id, 'dinekit_order_applied_refs', wp_slash( wp_json_encode( array_slice( $applied_refs, -200 ) ) ) );
	}

	// Rejecting or cancelling releases/refunds the payment — a sensitive action
	// gated by its own permission (admins always pass).
	if ( 'reject' === $action || 'refund' === $action || 'cancelled' === (string) $request->get_param( 'status' ) ) {
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can( 'refunds' ) ) {
			return new \WP_Error( 'dinekit_no_refund', __( 'You do not have permission to void or refund orders.', 'dinekit' ), array( 'status' => 403 ) );
		}
		// Payments taken at the till have nothing for Stripe to reverse here, so
		// cancelling would keep the money on the books and tell the customer it was
		// refunded. The payment has to be dealt with first.
		$taken = json_decode( (string) get_post_meta( $id, 'dinekit_order_tenders', true ), true );
		if ( 'refund' !== $action && ! empty( $taken ) && 'refunded' !== (string) get_post_meta( $id, 'dinekit_order_payment', true ) ) {
			return new \WP_Error( 'dinekit_cancel_paid', __( 'This order has a payment recorded. Refund or remove the payment first, then cancel it.', 'dinekit' ), array( 'status' => 409 ) );
		}
	}

	require_once DINEKIT_DIR . 'includes/activity.php';
	$num = (int) get_post_meta( $id, 'dinekit_order_number', true );

	if ( 'accept' === $action ) {
		$accepted = Ordering\accept_order( $id, (int) $request->get_param( 'readyMins' ) );
		if ( is_wp_error( $accepted ) ) {
			forget_action_ref( $id, $action_ref ); // A retry must run again, not replay as done.
			return $accepted;
		}
	} elseif ( 'ready_time' === $action ) {
		// Move the ready time: "add" minutes to it, or ready in "mins" from now.
		require_once DINEKIT_DIR . 'includes/track.php';
		$st = (string) get_post_meta( $id, 'dinekit_order_status', true );
		if ( in_array( $st, array( 'completed', 'cancelled', 'ready', 'served' ), true ) ) {
			return new \WP_Error( 'dinekit_ready_late', __( 'This order is already ready or finished, so its time can no longer be changed.', 'dinekit' ), array( 'status' => 400 ) );
		}
		$add  = (int) $request->get_param( 'add' );
		$mins = (int) $request->get_param( 'mins' );
		$base = \DineKit\Track\ready_ts( $id );
		$base = $base ? max( $base, time() ) : \DineKit\Track\default_ready_ts( $id );
		$ts   = $mins > 0 ? time() + min( 600, $mins ) * MINUTE_IN_SECONDS : $base + max( -120, min( 600, $add ) ) * MINUTE_IN_SECONDS;
		\DineKit\Track\set_ready( $id, $ts );
		/* translators: %s: a time, e.g. 19:45. */
		Ordering\log_event( $id, sprintf( __( 'Ready time set to %s', 'dinekit' ), \DineKit\Track\ready_label( $id ) ) );
		// Tell the guest, once the order has been accepted (before that, the
		// accepted email carries the time).
		if ( ! Ordering\awaiting_acceptance( $id ) ) {
			require_once DINEKIT_DIR . 'includes/ordering/emails.php';
			\DineKit\Ordering\Emails\ready_time_changed( $id );
		}
	} elseif ( 'reject' === $action ) {
		update_post_meta( $id, 'dinekit_order_status', 'cancelled' );
		Ordering\log_event( $id, __( 'Rejected & cancelled', 'dinekit' ) );
		Ordering\release_or_refund( $id ); // Releases the hold, or refunds if already captured.
		require_once DINEKIT_DIR . 'includes/ordering/emails.php';
		Ordering\Emails\cancelled( $id );
		/* translators: %d: order number. */
		\DineKit\Activity\log( 'refund', sprintf( __( 'Rejected & refunded order #%d', 'dinekit' ), $num ) );
	} elseif ( 'refund' === $action ) {
		// Refund a served/completed order (e.g. a post-meal issue) without
		// cancelling it. A `lines` list refunds just those items (partial);
		// otherwise the whole order is refunded.
		$lines_in    = $request->get_param( 'lines' );
		$reason_code = Ordering\clean_reason( $request->get_param( 'reasonCode' ) );
		$reason_note = substr( sanitize_text_field( (string) $request->get_param( 'reasonNote' ) ), 0, 200 );
		if ( is_array( $lines_in ) && ! empty( $lines_in ) ) {
			$amount = Ordering\refund_lines( $id, array_map( 'intval', $lines_in ), $reason_code, $reason_note );
			if ( is_wp_error( $amount ) ) {
				forget_action_ref( $id, $action_ref ); // Nothing changed: a retry must run.
				return $amount;
			}
			if ( $amount > 0 ) {
				/* translators: 1: amount, 2: order number. */
				\DineKit\Activity\log( 'refund', sprintf( __( 'Partially refunded %1$s on order #%2$d', 'dinekit' ), number_format( $amount, 2 ), $num ) );
			}
		} else {
			$why = array(
				'reason_code' => $reason_code,
				'note'        => $reason_note,
			);
			// Releases an uncaptured hold or refunds a captured payment.
			Ordering\release_or_refund( $id, $why );
			// Cash / non-Stripe payment has nothing to call an API for — record the
			// manual refund so the order + books reflect it.
			if ( '' === (string) get_post_meta( $id, 'dinekit_order_pi', true ) && in_array( (string) get_post_meta( $id, 'dinekit_order_payment', true ), array( 'paid', 'part_refunded' ), true ) ) {
				update_post_meta( $id, 'dinekit_order_payment', 'refunded' );
				Ordering\ledger_manual_refund( $id, max( 0, Ordering\grand_total( $id ) - (float) get_post_meta( $id, 'dinekit_order_refunded', true ) ), '', array_merge( Ordering\full_refund_extra( $id ), $why ) );
			}
			$phrase = Ordering\reason_phrase( $reason_code, $reason_note );
			Ordering\log_event( $id, '' !== $phrase ? __( 'Refunded', 'dinekit' ) . ' — ' . $phrase : __( 'Refunded', 'dinekit' ) );
			/* translators: %d: order number. */
			\DineKit\Activity\log( 'refund', sprintf( __( 'Refunded order #%d', 'dinekit' ), $num ) );
		}
	} elseif ( 'resend' === $action ) {
		require_once DINEKIT_DIR . 'includes/ordering/emails.php';
		$sent = Ordering\Emails\resend_confirmation( $id );
		Ordering\log_event( $id, $sent ? __( 'Receipt re-sent to customer', 'dinekit' ) : __( 'Receipt resend failed', 'dinekit' ) );
		if ( $sent ) {
			\DineKit\Receipts\log_receipt( $id, 'email' );
		}
	} elseif ( 'printed' === $action ) {
		update_post_meta( $id, 'dinekit_order_printed', current_time( 'c' ) );
		$station = sanitize_key( (string) $request->get_param( 'station' ) );
		/* translators: %s: station name (kitchen/bar/all). */
		Ordering\log_event( $id, sprintf( __( 'Ticket printed (%s)', 'dinekit' ), Ordering\station_word( $station ) ) );
	} elseif ( 'fire' === $action ) {
		// Dine-in: commit the not-yet-fired lines as a round to the kitchen.
		// Optional ticket note for THIS round ("no rush", "allergy at seat 2")
		// — rides on the round's lines, shows on the KDS ticket and prints.
		Ordering\fire_unfired( $id, sanitize_text_field( (string) $request->get_param( 'fireNote' ) ) );
		// A tab paid in full while dishes were still unsent (a card or offline cash
		// payment that arrived first) closes once the last of them is sent.
		if ( 'paid' === (string) get_post_meta( $id, 'dinekit_order_payment', true )
			&& 'dine_in' === (string) get_post_meta( $id, 'dinekit_order_channel', true )
			&& 'completed' !== (string) get_post_meta( $id, 'dinekit_order_status', true )
			&& 0 === Ordering\unsent_dine_in_lines( $id ) ) {
			Ordering\close_settled_tab( $id );
		}
	} elseif ( 'kitchen_stage' === $action ) {
		// Advance ONE fired round (identified by its firedAt) through the kitchen —
		// new → preparing → ready → done — independently of the tab's other rounds.
		$round = (string) $request->get_param( 'round' );
		$stage = sanitize_key( (string) $request->get_param( 'stage' ) );
		if ( ! in_array( $stage, array( 'new', 'preparing', 'ready', 'done' ), true ) ) {
			$stage = 'new';
		}
		$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
		$items = is_array( $items ) ? $items : array();
		$hit   = false;
		foreach ( $items as &$li ) {
			// Match by the unique round id; fall back to firedAt for pre-existing
			// rounds fired before round ids were stored.
			$lid = isset( $li['firedId'] ) ? (string) $li['firedId'] : (string) ( isset( $li['firedAt'] ) ? $li['firedAt'] : '' );
			if ( ! empty( $li['fired'] ) && $lid === $round && ( isset( $li['kstage'] ) ? $li['kstage'] : 'new' ) !== 'done' ) {
				$li['kstage'] = $stage;
				$hit          = true;
				if ( 'done' === $stage && empty( $li['doneAt'] ) ) {
					$li['doneAt'] = current_time( 'c' ); // served — for the tab's time-to-serve.
				}
			}
		}
		unset( $li );
		// Legacy rounds: lines fired before round ids existed have NO firedId or
		// firedAt, so the board sends the 'r' fallback key and nothing above can
		// match — the Start button would silently do nothing. Advance those
		// lines as one round (and stamp ids so next time they match normally).
		if ( ! $hit ) {
			$legacy_id = 'legacy-' . $id;
			foreach ( $items as &$li ) {
				if ( ! empty( $li['fired'] ) && empty( $li['firedId'] ) && empty( $li['firedAt'] ) && ( isset( $li['kstage'] ) ? $li['kstage'] : 'new' ) !== 'done' ) {
					$li['firedId'] = $legacy_id;
					$li['kstage']  = $stage;
					if ( 'done' === $stage && empty( $li['doneAt'] ) ) {
						$li['doneAt'] = current_time( 'c' );
					}
				}
			}
			unset( $li );
		}
		update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $items ) ) );
		// A round the kitchen has finished takes its cancelled dishes with it.
		if ( 'done' === $stage ) {
			$cancels = json_decode( (string) get_post_meta( $id, 'dinekit_order_kitchen_cancels', true ), true );
			if ( is_array( $cancels ) && $cancels ) {
				$left = array();
				foreach ( $cancels as $c ) {
					if ( (string) ( $c['round'] ?? '' ) !== $round ) {
						$left[] = $c;
					}
				}
				update_post_meta( $id, 'dinekit_order_kitchen_cancels', wp_slash( wp_json_encode( $left ) ) );
			}
		}
		// Tab status for the till: it drops to 'served'/'completed' only once NO
		// round is still cooking; otherwise it stays on the board.
		$active = false;
		foreach ( $items as $li ) {
			if ( ! empty( $li['fired'] ) && ( isset( $li['kstage'] ) ? $li['kstage'] : 'new' ) !== 'done' ) {
				$active = true;
				break;
			}
		}
		// A bill already settled stays settled: the kitchen finishing its food must
		// never reopen it or change what was paid.
		if ( ! in_array( (string) get_post_meta( $id, 'dinekit_order_status', true ), array( 'completed', 'cancelled' ), true ) ) {
			if ( $active ) {
				update_post_meta( $id, 'dinekit_order_status', 'sent' );
			} else {
				$chan = (string) get_post_meta( $id, 'dinekit_order_channel', true );
				update_post_meta( $id, 'dinekit_order_status', 'dine_in' === $chan ? 'served' : 'completed' );
			}
		}
	} elseif ( 'void_line' === $action ) {
		$idx   = (int) $request->get_param( 'line' );
		$uid   = sanitize_text_field( (string) $request->get_param( 'lineUid' ) );
		$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
		$items = is_array( $items ) ? $items : array();
		if ( '' !== $uid ) {
			// Prefer the stable line id: an index can shift if another tablet
			// edited the tab (e.g. mid-outage) — a uid can't hit the wrong line.
			// If the uid is gone, the line was already voided → idempotent no-op.
			$idx = -1;
			foreach ( $items as $i => $li ) {
				if ( isset( $li['uid'] ) && $li['uid'] === $uid ) {
					$idx = $i;
					break;
				}
			}
		}
		if ( $idx >= 0 && isset( $items[ $idx ] ) ) {
			// Voiding a line already fired to the kitchen is a manager action.
			if ( ! empty( $items[ $idx ]['fired'] ) ) {
				require_once DINEKIT_DIR . 'includes/access.php';
				if ( ! \DineKit\Access\can( 'refunds' ) ) {
					return new \WP_Error( 'dinekit_no_void', __( 'You do not have permission to void a fired item.', 'dinekit' ), array( 'status' => 403 ) );
				}
			}
			if ( ! empty( $items[ $idx ]['refunded'] ) ) {
				return new \WP_Error( 'dinekit_line_refunded', __( 'That item has already been refunded, so it stays on the bill as a record.', 'dinekit' ), array( 'status' => 409 ) );
			}
			$line        = $items[ $idx ];
			$voided      = (string) $line['title'];
			$before      = Ordering\grand_total( $id );
			$keep_items  = (string) get_post_meta( $id, 'dinekit_order_items', true );
			$keep_total  = (string) get_post_meta( $id, 'dinekit_order_total', true );
			$keep_adjust = (string) get_post_meta( $id, 'dinekit_order_adjustments', true );
			$keep_disc   = (string) get_post_meta( $id, 'dinekit_order_discount', true );
			array_splice( $items, $idx, 1 );
			$total = 0.0;
			foreach ( $items as $li ) {
				$total += (float) $li['lineTotal'];
			}
			update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $items ) ) );
			// Keep any delivery fee (the part of the total that isn't food).
			$fee = max( 0, round( (float) $keep_total - $total - (float) ( $line['lineTotal'] ?? 0 ), 2 ) );
			update_post_meta( $id, 'dinekit_order_total', number_format( $total + $fee, 2, '.', '' ) );
			Ordering\sync_adjustments( $id );
			// Once money has been taken, the bill is protected (see can_change_bill()).
			$ok = Ordering\can_change_bill( $id, $before );
			if ( is_wp_error( $ok ) ) {
				update_post_meta( $id, 'dinekit_order_items', wp_slash( $keep_items ) );
				update_post_meta( $id, 'dinekit_order_total', $keep_total );
				update_post_meta( $id, 'dinekit_order_adjustments', wp_slash( $keep_adjust ) );
				update_post_meta( $id, 'dinekit_order_discount', $keep_disc );
				forget_action_ref( $id, $action_ref );
				return $ok;
			}
			$after_paid = Ordering\paid_so_far( $id ) > 0;
			$why        = Ordering\reason_phrase( Ordering\clean_reason( $request->get_param( 'reasonCode' ) ), sanitize_text_field( (string) $request->get_param( 'reasonNote' ) ) );
			// A record of what came off, by whom: removing an item is never silent.
			$removed   = json_decode( (string) get_post_meta( $id, 'dinekit_order_removed_lines', true ), true );
			$removed   = is_array( $removed ) ? $removed : array();
			$removed[] = array_merge(
				array(
					'uid'       => (string) ( $line['uid'] ?? '' ),
					'title'     => $voided,
					'qty'       => (int) ( $line['qty'] ?? 1 ),
					'lineTotal' => number_format( (float) ( $line['lineTotal'] ?? 0 ), 2, '.', '' ),
					'fired'     => ! empty( $line['fired'] ),
					'afterPaid' => $after_paid,
					'reason'    => $why,
				),
				Ordering\actor()
			);
			update_post_meta( $id, 'dinekit_order_removed_lines', wp_slash( wp_json_encode( array_slice( $removed, -100 ) ) ) );
			// A dish the kitchen already has, and hasn't finished, is cancelled
			// on the Kitchen Display rather than vanishing from it.
			if ( ! empty( $line['fired'] ) && 'done' !== ( $line['kstage'] ?? 'new' ) ) {
				$cancels   = json_decode( (string) get_post_meta( $id, 'dinekit_order_kitchen_cancels', true ), true );
				$cancels   = is_array( $cancels ) ? $cancels : array();
				$cancel    = array(
					'id'      => wp_generate_password( 10, false ),
					'uid'     => (string) ( $line['uid'] ?? '' ),
					'title'   => $voided,
					'qty'     => (int) ( $line['qty'] ?? 1 ),
					'size'    => (string) ( $line['priceLabel'] ?? '' ),
					'round'   => (string) ( $line['firedId'] ?? ( $line['firedAt'] ?? 'r' ) ),
					'firedAt' => (string) ( $line['firedAt'] ?? '' ),
					'station' => (string) ( $line['station'] ?? '' ),
					'at'      => current_time( 'c' ),
				);
				$cancels[] = $cancel;
				update_post_meta( $id, 'dinekit_order_kitchen_cancels', wp_slash( wp_json_encode( array_slice( $cancels, -50 ) ) ) );
				Ordering\kitchen_item_cancelled( $id, $cancel );
			}
			$event = ! empty( $line['fired'] )
				/* translators: %s: item name. */
				? sprintf( __( 'Cancelled %s (already sent to the kitchen)', 'dinekit' ), $voided )
				/* translators: %s: item name. */
				: sprintf( __( 'Removed %s from the tab', 'dinekit' ), $voided );
			if ( $after_paid ) {
				/* translators: 1: what happened, 2: amount. */
				$event = sprintf( __( '%1$s after a part payment (−%2$s)', 'dinekit' ), $event, number_format( (float) ( $line['lineTotal'] ?? 0 ), 2 ) );
			}
			Ordering\log_event( $id, '' !== $why ? $event . ' — ' . $why : $event );
		}
	} elseif ( 'check' === $action ) {
		// Floor staff checked in on the table — resets the "needs a check" timer.
		update_post_meta( $id, 'dinekit_order_checked', current_time( 'c' ) );
		Ordering\log_event( $id, __( 'Table checked', 'dinekit' ) );
	} elseif ( 'set_charges' === $action ) {
		$before = Ordering\grand_total( $id );
		$keep   = array();
		foreach ( array( 'service', 'tip', 'discount', 'adjustments' ) as $k ) {
			$keep[ $k ] = (string) get_post_meta( $id, 'dinekit_order_' . $k, true );
		}
		$changed = false;
		foreach ( array( 'service', 'tip' ) as $k ) {
			if ( null !== $request->get_param( $k ) ) {
				$val     = number_format( max( 0, (float) $request->get_param( $k ) ), 2, '.', '' );
				$changed = $changed || number_format( (float) $keep[ $k ], 2, '.', '' ) !== $val;
				update_post_meta( $id, 'dinekit_order_' . $k, $val );
			}
		}
		// An older till (or the offline queue) may still send a plain discount
		// amount: it becomes the bill's one manual discount, gated like the new
		// discount control.
		if ( null !== $request->get_param( 'discount' ) ) {
			require_once DINEKIT_DIR . 'includes/access.php';
			if ( ! \DineKit\Access\can( 'refunds' ) ) {
				forget_action_ref( $id, $action_ref );
				return new \WP_Error( 'dinekit_no_discount', __( 'You do not have permission to give discounts.', 'dinekit' ), array( 'status' => 403 ) );
			}
			$list = array();
			foreach ( Ordering\adjustments( $id ) as $a ) {
				if ( 'discount' !== ( $a['kind'] ?? '' ) ) {
					$list[] = $a;
				}
			}
			$amt = round( max( 0, (float) $request->get_param( 'discount' ) ), 2 );
			if ( $amt > 0 ) {
				$list[] = array_merge(
					array(
						'id'     => wp_generate_password( 10, false ),
						'kind'   => 'discount',
						'amount' => $amt,
					),
					Ordering\actor()
				);
			}
			Ordering\save_adjustments( $id, $list );
			$changed = true;
		}
		$ok = Ordering\can_change_bill( $id, $before );
		if ( is_wp_error( $ok ) ) {
			foreach ( $keep as $k => $v ) {
				update_post_meta( $id, 'dinekit_order_' . $k, 'adjustments' === $k ? wp_slash( $v ) : $v );
			}
			forget_action_ref( $id, $action_ref );
			return $ok;
		}
		if ( $changed ) {
			Ordering\log_event( $id, __( 'Service/tip/discount updated', 'dinekit' ) );
		}
	} elseif ( 'discount' === $action || 'comp_line' === $action || 'remove_adjustment' === $action ) {
		// Manual discount (fixed amount or %), a complimentary item, or taking
		// either off again. Manager actions, like refunds and comps.
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can( 'refunds' ) ) {
			forget_action_ref( $id, $action_ref );
			return new \WP_Error( 'dinekit_no_discount', __( 'You do not have permission to give discounts or complimentary items.', 'dinekit' ), array( 'status' => 403 ) );
		}
		$res = Ordering\adjust_bill( $id, $action, $request );
		if ( is_wp_error( $res ) ) {
			forget_action_ref( $id, $action_ref );
			return $res;
		}
	} elseif ( 'kitchen_cancel_seen' === $action ) {
		// The kitchen has seen a cancelled dish: it comes off the board.
		$cid     = sanitize_text_field( (string) $request->get_param( 'cancelId' ) );
		$cancels = json_decode( (string) get_post_meta( $id, 'dinekit_order_kitchen_cancels', true ), true );
		$cancels = is_array( $cancels ) ? $cancels : array();
		$left    = array();
		foreach ( $cancels as $c ) {
			if ( ( $c['id'] ?? '' ) !== $cid ) {
				$left[] = $c;
			}
		}
		update_post_meta( $id, 'dinekit_order_kitchen_cancels', wp_slash( wp_json_encode( $left ) ) );
	} elseif ( 'tender' === $action ) {
		$ttype = sanitize_key( (string) $request->get_param( 'tenderType' ) );
		$ttype = in_array( $ttype, array( 'cash', 'card', 'voucher', 'comp', 'account' ), true ) ? $ttype : 'cash';
		if ( 'voucher' === $ttype && empty( Ordering\get_settings()['vouchers'] ) ) {
			return new \WP_Error( 'dinekit_no_vouchers', __( 'Voucher payments are switched off in Orders, Settings.', 'dinekit' ), array( 'status' => 403 ) );
		}
		// Comping (writing off) a bill is a manager action — gate it like refunds.
		if ( 'comp' === $ttype ) {
			require_once DINEKIT_DIR . 'includes/access.php';
			if ( ! \DineKit\Access\can( 'refunds' ) ) {
				return new \WP_Error( 'dinekit_no_comp', __( 'You do not have permission to comp a bill.', 'dinekit' ), array( 'status' => 403 ) );
			}
		}
		$amt = round( (float) $request->get_param( 'amount' ), 2 );
		// Cash the till took while offline is replayed later: that money has
		// already changed hands, so it is always recorded.
		$replayed = (bool) $request->get_param( 'replayed' );
		// Paying separately: which dishes this payment is for, and the tip the
		// guest adds to it (part of the amount, added to the bill's tip).
		$pay_lines = Ordering\clean_line_uids( (array) $request->get_param( 'lines' ) );
		$pay_tip   = max( 0, round( (float) $request->get_param( 'tip' ), 2 ) );
		if ( $pay_lines && ! $replayed ) {
			$on_bill = array();
			foreach ( (array) json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true ) as $li ) {
				if ( isset( $li['uid'] ) && empty( $li['refunded'] ) ) {
					$on_bill[] = (string) $li['uid'];
				}
			}
			if ( array_diff( $pay_lines, $on_bill ) || array_intersect( $pay_lines, Ordering\paid_line_uids( $id ) ) ) {
				forget_action_ref( $id, $action_ref );
				return new \WP_Error( 'dinekit_lines_paid', __( 'Some of those dishes are already paid or no longer on the bill. Refresh and try again.', 'dinekit' ), array( 'status' => 409 ) );
			}
		}
		$tip_before = (string) get_post_meta( $id, 'dinekit_order_tip', true );
		if ( $pay_tip > 0 && $pay_tip < $amt ) {
			update_post_meta( $id, 'dinekit_order_tip', number_format( (float) $tip_before + $pay_tip, 2, '.', '' ) );
		} else {
			$pay_tip = 0.0;
		}
		if ( ! $replayed ) {
			$ok = Ordering\can_settle( $id, $amt );
			if ( is_wp_error( $ok ) ) {
				update_post_meta( $id, 'dinekit_order_tip', $tip_before );
				forget_action_ref( $id, $action_ref );
				return $ok;
			}
		}
		// Cash rounding: the till sends the amount due; the cash actually taken is
		// that amount rounded to the venue's step, and the difference is kept.
		$due_amt  = $amt;
		$rounding = 0.0;
		if ( 'cash' === $ttype && $amt > 0 ) {
			$amt      = Ordering\round_cash( $due_amt );
			$rounding = round( $amt - $due_amt, 2 );
		}
		require_once DINEKIT_DIR . 'includes/ledger.php';
		$saved = Ordering\add_tender(
			$id,
			$ttype,
			$amt,
			'',
			sanitize_text_field( (string) $request->get_param( 'ref' ) ),
			\DineKit\Ledger\clean_taken_at( (string) $request->get_param( 'takenAt' ) ),
			$replayed,
			$rounding,
			array(
				'lines' => $pay_lines,
				'tip'   => $pay_tip,
			)
		);
		if ( is_wp_error( $saved ) ) {
			update_post_meta( $id, 'dinekit_order_tip', $tip_before );
			forget_action_ref( $id, $action_ref );
			return $saved;
		}
		if ( $pay_tip > 0 ) {
			/* translators: %s: tip amount. */
			Ordering\log_event( $id, sprintf( __( 'Tip of %s added with a payment', 'dinekit' ), number_format_i18n( $pay_tip, 2 ) ) );
		}
		require_once DINEKIT_DIR . 'includes/settings.php';
		$sym = isset( \DineKit\Settings\get()['currency'] ) ? \DineKit\Settings\get()['currency'] : '£';
		/* translators: 1: order number, 2: currency symbol, 3: amount, 4: tender type. */
		\DineKit\Activity\log( 'order', sprintf( __( 'Order #%1$d — %2$s%3$s taken (%4$s)', 'dinekit' ), $num, $sym, number_format_i18n( $amt, 2 ), Ordering\tender_word( $ttype ) ) );
	} elseif ( 'remove_tender' === $action ) {
		// Manager fix-up: a mis-keyed payment (wrong cash amount, wrong button)
		// comes OFF the order so it can be settled again correctly. Same gate
		// as refunds/voids. The ledger's void is written first: if it can't be,
		// nothing changes (see Ordering\remove_tender()).
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can( 'refunds' ) ) {
			return new \WP_Error( 'dinekit_no_amend', __( 'You do not have permission to amend payments.', 'dinekit' ), array( 'status' => 403 ) );
		}
		$done = Ordering\remove_tender( $id, (int) $request->get_param( 'tenderIndex' ), (string) $request->get_param( 'tenderType' ), (float) $request->get_param( 'amount' ), (string) $request->get_param( 'reason' ) );
		if ( is_wp_error( $done ) ) {
			forget_action_ref( $id, $action_ref );
			return $done;
		}
	} elseif ( 'cancel_tab' === $action ) {
		// The accidental-open escape hatch: a tab with nothing fired and
		// nothing paid can be walked back entirely — the tab cancels, the
		// auto-booked walk-in cancels (a REAL booking it seated returns to
		// confirmed), and the table frees with no bussing: nothing happened.
		$tab_channel = (string) get_post_meta( $id, 'dinekit_order_channel', true );
		$held_order  = 'takeaway' === $tab_channel && 'open' === (string) get_post_meta( $id, 'dinekit_order_status', true );
		if ( 'dine_in' !== $tab_channel && ! $held_order ) {
			return new \WP_Error( 'dinekit_not_tab', __( 'Only dine-in tabs can be cancelled this way.', 'dinekit' ), array( 'status' => 400 ) );
		}
		$tenders = json_decode( (string) get_post_meta( $id, 'dinekit_order_tenders', true ), true );
		if ( is_array( $tenders ) && count( $tenders ) > 0 ) {
			return new \WP_Error( 'dinekit_tab_paid', __( 'Money has been taken on this tab — settle or amend it instead.', 'dinekit' ), array( 'status' => 400 ) );
		}
		$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
		foreach ( (array) $items as $li ) {
			if ( ! empty( $li['fired'] ) ) {
				return new \WP_Error( 'dinekit_tab_fired', __( 'The kitchen already has part of this tab — void the lines instead.', 'dinekit' ), array( 'status' => 400 ) );
			}
		}
		update_post_meta( $id, 'dinekit_order_status', 'cancelled' );
		Ordering\log_event( $id, __( 'Tab cancelled — opened by mistake, nothing fired or paid', 'dinekit' ) );
		$bid = (int) get_post_meta( $id, 'dinekit_order_booking', true );
		if ( $bid && 'dinekit_booking' === get_post_type( $bid ) && 'seated' === (string) get_post_meta( $bid, 'dinekit_status', true ) ) {
			if ( 'pos' === (string) get_post_meta( $bid, 'dinekit_source', true ) ) {
				update_post_meta( $bid, 'dinekit_status', 'cancelled' );
			} else {
				update_post_meta( $bid, 'dinekit_status', 'confirmed' );
			}
		}
	} elseif ( 'retype_tender' === $action ) {
		// Manager fix-up for "pressed voucher, meant cash": swap a payment's
		// METHOD in place. The amount and the settle are untouched. The ledger's
		// correction is written first: if it can't be, nothing changes.
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can( 'refunds' ) ) {
			return new \WP_Error( 'dinekit_no_amend', __( 'You do not have permission to amend payments.', 'dinekit' ), array( 'status' => 403 ) );
		}
		$new = sanitize_key( (string) $request->get_param( 'newType' ) );
		if ( ! in_array( $new, array( 'cash', 'card', 'voucher', 'comp', 'account' ), true ) ) {
			return new \WP_Error( 'dinekit_bad_type', __( 'Unknown payment method.', 'dinekit' ), array( 'status' => 400 ) );
		}
		if ( 'voucher' === $new && empty( Ordering\get_settings()['vouchers'] ) ) {
			return new \WP_Error( 'dinekit_no_vouchers', __( 'Voucher payments are switched off in Orders, Settings.', 'dinekit' ), array( 'status' => 403 ) );
		}
		$done = Ordering\retype_tender( $id, (int) $request->get_param( 'tenderIndex' ), (string) $request->get_param( 'tenderType' ), (float) $request->get_param( 'amount' ), $new, (string) $request->get_param( 'reason' ) );
		if ( is_wp_error( $done ) ) {
			forget_action_ref( $id, $action_ref );
			return $done;
		}
	} elseif ( 'reopen' === $action ) {
		// Manager fix-up: a tab settled/closed by mistake goes back on the floor.
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can( 'refunds' ) ) {
			return new \WP_Error( 'dinekit_no_amend', __( 'You do not have permission to reopen a settled tab.', 'dinekit' ), array( 'status' => 403 ) );
		}
		if ( 'dine_in' !== (string) get_post_meta( $id, 'dinekit_order_channel', true ) ) {
			return new \WP_Error( 'dinekit_not_tab', __( 'Only dine-in tabs can be reopened.', 'dinekit' ), array( 'status' => 400 ) );
		}
		Ordering\reopen_tab( $id );
		Ordering\log_event( $id, __( 'Tab reopened by manager', 'dinekit' ) );
	} elseif ( 'pay_link' === $action ) {
		// A QR the guest cannot pay with is worse than none.
		require_once DINEKIT_DIR . 'includes/integrations.php';
		if ( ! \DineKit\Integrations\stripe_ready() ) {
			return new \WP_Error( 'dinekit_pay_not_ready', __( 'Card payments are not set up yet. Connect Stripe in Integrations to use Pay by QR.', 'dinekit' ), array( 'status' => 409 ) );
		}
		require_once DINEKIT_DIR . 'includes/pay.php';
		\DineKit\Pay\ensure_token( $id );
	} elseif ( 'email_receipt' === $action ) {
		require_once DINEKIT_DIR . 'includes/ordering/emails.php';
		$to = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( is_email( $to ) ) {
			Ordering\Emails\receipt( $id, $to );
			Ordering\log_event( $id, __( 'Receipt emailed', 'dinekit' ) );
			\DineKit\Receipts\log_receipt( $id, 'email' );
		}
	} elseif ( 'split' === $action ) {
		// Some dishes go to their own bill on the same table (or another open
		// bill there), to be paid with their own tip and receipt.
		$into = Ordering\split_tab( $id, (array) $request->get_param( 'lineUids' ), (int) $request->get_param( 'into' ) );
		if ( is_wp_error( $into ) ) {
			forget_action_ref( $id, $action_ref );
			return $into;
		}
		$res              = order_response( $id );
		$res['splitInto'] = order_response( $into );
		return rest_ensure_response( $res );
	} elseif ( 'transfer' === $action ) {
		// Moving to a free table takes the booking along. Moving onto another bill
		// only happens when the client explicitly names that bill to merge into.
		$into  = (int) $request->get_param( 'mergeInto' );
		$moved = $into ? Ordering\merge_tab( $id, $into ) : Ordering\move_tab( $id, (int) $request->get_param( 'tableId' ) );
		if ( is_wp_error( $moved ) ) {
			forget_action_ref( $id, $action_ref ); // A retry must run again, not replay as done.
			return $moved;
		}
		if ( $into ) {
			return rest_ensure_response( order_response( $into ) );
		}
	} elseif ( 'reopen' === $action ) {
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can( 'refunds' ) ) {
			return new \WP_Error( 'dinekit_no_reopen', __( 'You do not have permission to reopen a closed bill.', 'dinekit' ), array( 'status' => 403 ) );
		}
		update_post_meta( $id, 'dinekit_order_status', 'open' );
		Ordering\log_event( $id, __( 'Tab reopened', 'dinekit' ) );
	} elseif ( 'member' === $action ) {
		update_post_meta( $id, 'dinekit_order_member', (int) $request->get_param( 'memberId' ) );
	} elseif ( 'redeem' === $action ) {
		require_once DINEKIT_DIR . 'includes/loyalty.php';
		$member = (int) get_post_meta( $id, 'dinekit_order_member', true );
		if ( $member ) {
			$have    = (int) get_post_meta( $member, 'dinekit_member_points', true );
			$balance = Ordering\grand_total( $id );
			foreach ( (array) json_decode( (string) get_post_meta( $id, 'dinekit_order_tenders', true ), true ) as $t ) {
				$balance -= (float) $t['amount'];
			}
			$max_by_bal = (int) floor( round( max( 0, $balance ) / \DineKit\Loyalty\redeem_value(), 4 ) );
			$pts        = min( (int) $request->get_param( 'points' ), $have, $max_by_bal );
			if ( $pts > 0 ) {
				update_post_meta( $id, 'dinekit_order_redeem', $pts );
				// The points' value is the bill's loyalty adjustment (one per bill),
				// kept apart from any manual discount or complimentary item.
				$list = array();
				foreach ( Ordering\adjustments( $id ) as $a ) {
					if ( 'loyalty' !== ( $a['kind'] ?? '' ) ) {
						$list[] = $a;
					}
				}
				$list[] = array_merge(
					array(
						'id'     => 'loyalty',
						'kind'   => 'loyalty',
						'amount' => round( $pts * \DineKit\Loyalty\redeem_value(), 2 ),
						'points' => $pts,
					),
					Ordering\actor()
				);
				Ordering\save_adjustments( $id, $list );
				/* translators: %d: points redeemed. */
				Ordering\log_event( $id, sprintf( __( 'Redeemed %d loyalty points', 'dinekit' ), $pts ) );
			}
		}
	} elseif ( 'close' === $action ) {
		$ok = Ordering\can_settle( $id );
		if ( is_wp_error( $ok ) ) {
			forget_action_ref( $id, $action_ref );
			return $ok;
		}
		update_post_meta( $id, 'dinekit_order_status', 'completed' );
		Ordering\log_event( $id, __( 'Tab closed', 'dinekit' ) );
		// Shared with the settle path in add_tender() so the two can't drift.
		Ordering\flag_table_for_bussing( $id );
		Ordering\complete_linked_booking( $id );
	}

	$status = (string) $request->get_param( 'status' );
	// "Start" on the Kitchen Display (or any client) moving a held order to
	// preparing IS accepting it — run the whole accept lifecycle, not a bare
	// status write, or the card hold is never captured and no ticket prints.
	if ( 'preparing' === $status && Ordering\awaiting_acceptance( $id ) ) {
		$accepted = Ordering\accept_order( $id );
		if ( is_wp_error( $accepted ) ) {
			forget_action_ref( $id, $action_ref ); // A retry must run again, not replay as done.
			return $accepted;
		}
		$status = '';
	}
	if ( 'completed' === $status ) {
		$ok = Ordering\can_settle( $id );
		if ( is_wp_error( $ok ) ) {
			forget_action_ref( $id, $action_ref );
			return $ok;
		}
	}
	if ( '' !== $status && array_key_exists( $status, $statuses ) ) {
		update_post_meta( $id, 'dinekit_order_status', $status );
		/* translators: %s: order status label. */
		Ordering\log_event( $id, sprintf( __( 'Status changed to %s', 'dinekit' ), $statuses[ $status ] ) );
		// Collection order ready → optional "come and get it" SMS (BYO Twilio;
		// the module guards toggle/config/phone and sends once per order).
		if ( 'ready' === $status ) {
			require_once DINEKIT_DIR . 'includes/sms.php';
			\DineKit\SMS\order_ready( $id );
		}
		// When the kitchen finishes a round (Ready → Done → served/completed), mark
		// the lines it just made as done. That way, if a LATER round is fired for
		// the same tab, the Kitchen Display shows only the NEW items — not the ones
		// it already cooked.
		if ( in_array( $status, array( 'served', 'completed' ), true ) ) {
			$kitems = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
			if ( is_array( $kitems ) ) {
				$touched = false;
				foreach ( $kitems as &$kl ) {
					if ( ! empty( $kl['fired'] ) && ( isset( $kl['kstage'] ) ? $kl['kstage'] : 'new' ) !== 'done' ) {
						$kl['kstage'] = 'done';
						if ( empty( $kl['doneAt'] ) ) {
							$kl['doneAt'] = current_time( 'c' );
						}
						$touched = true;
					}
				}
				unset( $kl );
				if ( $touched ) {
					update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $kitems ) ) );
				}
			}
		}
		// Cancelling (incl. a manager overriding an already-accepted order) must
		// refund/release the payment — not just via the Reject action.
		if ( 'cancelled' === $status && 'reject' !== $action ) {
			Ordering\release_or_refund( $id );
			require_once DINEKIT_DIR . 'includes/ordering/emails.php';
			Ordering\Emails\cancelled( $id );
			/* translators: %d: order number. */
			\DineKit\Activity\log( 'refund', sprintf( __( 'Cancelled & refunded order #%d', 'dinekit' ), $num ) );
		}
	}

	if ( null !== $request->get_param( 'payment' ) ) {
		$pay = sanitize_text_field( (string) $request->get_param( 'payment' ) );
		update_post_meta( $id, 'dinekit_order_payment', $pay );
		/* translators: %s: payment status. */
		Ordering\log_event( $id, sprintf( __( 'Payment marked %s', 'dinekit' ), Ordering\payment_word( $pay ) ) );
	}

	if ( null !== $request->get_param( 'archived' ) ) {
		$arch = (bool) $request->get_param( 'archived' );
		update_post_meta( $id, 'dinekit_order_archived', $arch ? 1 : 0 );
		Ordering\log_event( $id, $arch ? __( 'Archived', 'dinekit' ) : __( 'Restored from archive', 'dinekit' ) );
	}

	return rest_ensure_response( order_response( $id ) );
}

/**
 * DELETE /orders/:id — orders are financial records, so this ARCHIVES rather
 * than hard-deleting (nothing is ever lost).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function delete_order( $request ) {
	$id = (int) $request['id'];
	if ( 'dinekit_order' !== get_post_type( $id ) ) {
		return new \WP_Error( 'dinekit_order_404', __( 'Order not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	update_post_meta( $id, 'dinekit_order_archived', 1 );
	Ordering\log_event( $id, __( 'Archived', 'dinekit' ) );
	return rest_ensure_response( order_response( $id ) );
}

/**
 * GET /pos/menu — the orderable item grid for staff order-taking (authenticated).
 * Thin wrapper over the same feed the public order page uses.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function pos_menu( $request ) {
	// No menu asked for = the venue's chosen till menu (Ordering settings), so
	// Take Order and New Order show the same dishes. 0 = every menu.
	$menu_id = null === $request->get_param( 'menu' )
		? Ordering\pos_menu_id()
		: (int) $request->get_param( 'menu' );
	return rest_ensure_response(
		array(
			'sections' => Ordering\orderable_menu( $menu_id ),
		)
	);
}

/**
 * POST /pos/item-stock — 86 a menu item (mark out of stock) or restock it.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function set_item_stock( $request ) {
	$item_id = (int) $request->get_param( 'itemId' );
	if ( 'dinekit_menu_item' !== get_post_type( $item_id ) ) {
		return new \WP_Error( 'dinekit_item_404', __( 'Item not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$out = (bool) $request->get_param( 'out' );
	update_post_meta( $item_id, 'dinekit_stock', $out ? 'out' : 'in' );
	return rest_ensure_response(
		array(
			'itemId'    => $item_id,
			'available' => ! $out,
		)
	);
}

/**
 * POST /orders/:id/lines — append lines to an open tab (dine-in). Prices are
 * recomputed server-side; new lines are unfired until the round is fired.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function add_lines( $request ) {
	$id = (int) $request['id'];
	if ( 'dinekit_order' !== get_post_type( $id ) ) {
		return new \WP_Error( 'dinekit_order_404', __( 'Order not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$merged_into = (int) get_post_meta( $id, 'dinekit_order_merged_into', true );
	if ( $merged_into ) {
		return merged_error( $merged_into );
	}
	$computed = Ordering\recompute( (array) $request->get_param( 'items' ) );
	$bad      = Ordering\options_error( $computed );
	if ( $bad ) {
		return $bad;
	}
	if ( empty( $computed['items'] ) ) {
		return new \WP_Error( 'dinekit_order_empty', __( 'Add at least one item.', 'dinekit' ), array( 'status' => 400 ) );
	}
	// Idempotency: a queued-offline batch carries a stable ref. If this batch was
	// already applied (queue replayed), don't append the lines a second time.
	$batch_ref = sanitize_text_field( (string) $request->get_param( 'ref' ) );
	if ( '' !== $batch_ref ) {
		$applied = json_decode( (string) get_post_meta( $id, 'dinekit_order_applied_refs', true ), true );
		$applied = is_array( $applied ) ? $applied : array();
		if ( in_array( $batch_ref, $applied, true ) ) {
			return rest_ensure_response( order_response( $id ) );
		}
		$applied[] = $batch_ref;
		update_post_meta( $id, 'dinekit_order_applied_refs', wp_slash( wp_json_encode( array_slice( $applied, -200 ) ) ) );
	}
	$existing = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	$existing = is_array( $existing ) ? $existing : array();
	$merged   = array_merge( $existing, $computed['items'] );
	$total    = 0.0;
	foreach ( $merged as $li ) {
		$total += (float) $li['lineTotal'];
	}
	update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $merged ) ) );
	update_post_meta( $id, 'dinekit_order_total', number_format( $total, 2, '.', '' ) );
	Ordering\sync_adjustments( $id ); // A percentage discount follows the food.
	$n = count( $computed['items'] );
	/* translators: %d: number of items added. */
	Ordering\log_event( $id, sprintf( _n( 'Added %d item to the tab', 'Added %d items to the tab', $n, 'dinekit' ), $n ) );
	return rest_ensure_response( order_response( $id ) );
}

/**
 * GET /orders/settings.
 *
 * @return \WP_REST_Response
 */
function get_settings() {
	require_once DINEKIT_DIR . 'includes/sample.php';
	$settings = Ordering\get_settings();
	// What the page and till-menu pickers can offer. Read-only: save_settings
	// only takes known keys, so this never round-trips into the option.
	$menus = array();
	$terms = get_terms(
		array(
			'taxonomy'   => 'dinekit_menu',
			'hide_empty' => false,
		)
	);
	if ( ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term ) {
			$menus[] = array(
				'id'   => (int) $term->term_id,
				'name' => $term->name,
			);
		}
	}
	$settings['choices'] = array(
		'pages' => \DineKit\Sample\find_pages( 'order' ),
		'menus' => $menus,
	);
	return rest_ensure_response( $settings );
}

/**
 * POST /orders/settings.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function save_settings( $request ) {
	require_once DINEKIT_DIR . 'includes/access.php';
	$data = (array) $request->get_json_params();
	if ( ! \DineKit\Access\can( 'settings' ) && array_diff( array_keys( $data ), service_keys() ) ) {
		return new \WP_Error( 'dinekit_no_settings', __( 'Changing the ordering settings needs the Settings permission. Ask your manager, or see Access Control.', 'dinekit' ), array( 'status' => 403 ) );
	}
	return rest_ensure_response( Ordering\save_settings( $data ) );
}

/* -------------------------------------------------------------------------- */
/* Public                                                                     */
/* -------------------------------------------------------------------------- */

/**
 * GET /delivery-zone?postcode= — the zone a postcode is in, for the checkout.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function delivery_zone( $request ) {
	$zone = Ordering\zone_for( sanitize_text_field( (string) $request->get_param( 'postcode' ) ) );
	if ( false === $zone ) {
		return rest_ensure_response( array( 'zones' => false ) );
	}
	if ( null === $zone ) {
		return rest_ensure_response(
			array(
				'zones'   => true,
				'ok'      => false,
				'message' => __( 'Sorry, we don’t deliver to that postcode. You can still order for collection.', 'dinekit' ),
			)
		);
	}
	return rest_ensure_response(
		array(
			'zones' => true,
			'ok'    => true,
			'name'  => (string) $zone['name'],
			'fee'   => (float) $zone['fee'],
			'min'   => (float) $zone['min'],
		)
	);
}

/**
 * POST /order — place a collection order. Public; guarded by honeypot + per-IP
 * rate limit + full server-side price recomputation.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function place_order( $request ) {
	$settings = Ordering\get_settings();

	// Scheduled pre-order for a future day? Validated hard: within the
	// configured window, a concrete time (not ASAP), and the venue must be
	// open at that date+time per Opening Hours.
	$when_date = sanitize_text_field( (string) $request->get_param( 'whenDate' ) );
	if ( wp_date( 'Y-m-d' ) === $when_date ) {
		$when_date = ''; // "Today" is just a normal order.
	}
	if ( '' !== $when_date ) {
		$max_day = wp_date( 'Y-m-d', strtotime( '+' . (int) $settings['preorder_days'] . ' days' ) );
		if (
			(int) $settings['preorder_days'] <= 0
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $when_date )
			|| $when_date < wp_date( 'Y-m-d' )
			|| $when_date > $max_day
		) {
			return new \WP_Error( 'dinekit_order_day', __( 'That day isn’t available for pre-orders.', 'dinekit' ), array( 'status' => 400 ) );
		}
	}

	// Trading window (ordering enabled + Opening Hours + last-orders cutoff).
	// Enforced server-side: the public JS also hides checkout, but that's cosmetic.
	// A valid FUTURE-day pre-order skips the "are we open right now" gate — that's
	// the whole point of scheduling — but still requires ordering to be enabled
	// and the venue to be open at the scheduled time (checked below).
	// While closed, a restaurant may take orders for later today: a concrete
	// time inside today's opening hours, held for staff to accept.
	$closed_later = false;
	// A table QR order paid upfront follows the table switch, not the collection one.
	require_once DINEKIT_DIR . 'includes/table-order.php';
	$token_in = preg_replace( '/[^A-Za-z0-9]/', '', (string) $request->get_param( 'tableToken' ) );
	$channel  = '' !== $token_in && \DineKit\TableOrder\table_by_token( $token_in ) ? 'table' : 'collection';
	if ( '' === $when_date ) {
		$state = Ordering\today_checkout_state( $channel );
		if ( ! $state['accepting'] ) {
			$asked = (string) $request->get_param( 'when' );
			if ( ! $state['later'] ) {
				return new \WP_Error( 'dinekit_order_off', $state['message'], array( 'status' => 403 ) );
			}
			if ( ! preg_match( '/^\d{1,2}:\d{2}$/', $asked ) || ! Ordering\valid_today_time( $asked ) ) {
				return new \WP_Error( 'dinekit_order_when', __( 'We’re closed right now. Please choose a time later today.', 'dinekit' ), array( 'status' => 400 ) );
			}
			$closed_later = true;
		}
	} elseif ( empty( $settings[ 'table' === $channel ? 'table_enabled' : 'enabled' ] ) ) {
		return new \WP_Error( 'dinekit_order_off', __( 'Online ordering is currently unavailable.', 'dinekit' ), array( 'status' => 403 ) );
	}

	// Honeypot.
	if ( '' !== trim( (string) $request->get_param( 'hp' ) ) ) {
		return rest_ensure_response(
			array(
				'ok'     => true,
				'number' => 0,
			)
		);
	}
	// Rate limit.
	$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'na';
	$rl   = 'dinekit_order_rl_' . md5( $ip );
	$hits = (int) get_transient( $rl );
	if ( $hits >= 10 ) {
		return new \WP_Error( 'dinekit_order_rl', __( 'Too many attempts — please try again shortly.', 'dinekit' ), array( 'status' => 429 ) );
	}
	set_transient( $rl, $hits + 1, HOUR_IN_SECONDS );

	// Recompute the order authoritatively.
	$computed = Ordering\recompute( (array) $request->get_param( 'items' ) );
	$bad      = Ordering\options_error( $computed );
	if ( ! $bad ) {
		$bad = Ordering\menu_error( $computed, $request->get_param( 'menuId' ), $request->get_param( 'menuSig' ), $channel );
	}
	if ( $bad ) {
		return $bad;
	}
	if ( empty( $computed['items'] ) ) {
		return new \WP_Error( 'dinekit_order_empty', __( 'Your basket is empty.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( $settings['min_order'] > 0 && $computed['total'] < (float) $settings['min_order'] ) {
		return new \WP_Error( 'dinekit_order_min', __( 'Your order is below the minimum.', 'dinekit' ), array( 'status' => 400 ) );
	}

	// Fulfilment: collection (default) or delivery (when enabled). Delivery needs
	// an address, may have its own minimum, and adds a flat fee to the total.
	$fulfilment = ( 'delivery' === $request->get_param( 'fulfilment' ) && ! empty( $settings['delivery_enabled'] ) ) ? 'delivery' : 'collection';
	$address    = '';
	$fee        = 0.0;
	if ( 'delivery' === $fulfilment ) {
		$address = sanitize_textarea_field( (string) $request->get_param( 'address' ) );
		if ( '' === trim( $address ) ) {
			return new \WP_Error( 'dinekit_order_addr', __( 'Please enter a delivery address.', 'dinekit' ), array( 'status' => 400 ) );
		}
		// Zones by postcode (when the restaurant set them up): each has its own
		// fee and minimum, and a postcode outside every zone is not delivered to.
		$postcode = mb_substr( sanitize_text_field( (string) $request->get_param( 'postcode' ) ), 0, 12 );
		$zone     = Ordering\zone_for( $postcode );
		if ( null === $zone ) {
			return new \WP_Error( 'dinekit_order_zone', '' === trim( $postcode ) ? __( 'Please enter your postcode, so we can check that we deliver to you.', 'dinekit' ) : __( 'Sorry, we don’t deliver to that postcode. You can still order for collection.', 'dinekit' ), array( 'status' => 400 ) );
		}
		$min_spend = $zone ? (float) $zone['min'] : (float) $settings['delivery_min'];
		if ( $min_spend > 0 && $computed['total'] < $min_spend ) {
			return new \WP_Error( 'dinekit_order_dmin', __( 'Your order is below the delivery minimum.', 'dinekit' ), array( 'status' => 400 ) );
		}
		$fee = $zone ? (float) $zone['fee'] : (float) $settings['delivery_fee'];
		if ( $zone && false === stripos( Ordering\postcode_key( $address ), Ordering\postcode_key( $postcode ) ) ) {
			$address = trim( $address ) . "\n" . strtoupper( trim( $postcode ) ); // The driver needs it with the address.
		}
		$delivery_zone = $zone ? (string) $zone['name'] : '';
	}
	$grand = $computed['total'] + $fee;

	$name  = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$email = sanitize_email( (string) $request->get_param( 'email' ) );
	$phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
	if ( '' === $name || ( ! is_email( $email ) && '' === $phone ) ) {
		return new \WP_Error( 'dinekit_order_who', __( 'Please enter your name and a contact email or phone.', 'dinekit' ), array( 'status' => 400 ) );
	}

	$when = sanitize_text_field( (string) $request->get_param( 'when' ) );
	if ( 'asap' !== $when && ! preg_match( '/^\d{1,2}:\d{2}$/', $when ) ) {
		$when = 'asap';
	}
	if ( '' !== $when_date ) {
		if ( 'asap' === $when ) {
			return new \WP_Error( 'dinekit_order_when', __( 'Please choose a time for your pre-order.', 'dinekit' ), array( 'status' => 400 ) );
		}
		if ( ! Ordering\open_at( $when_date, $when ) ) {
			return new \WP_Error( 'dinekit_order_when', __( 'We’re closed at that time — please choose another.', 'dinekit' ), array( 'status' => 400 ) );
		}
	} elseif ( 'asap' !== $when && ! Ordering\valid_today_time( $when ) ) {
		// Today: a chosen time must still be ahead (prep time included) and, when
		// ordering follows Opening Hours, while the venue is open.
		return new \WP_Error( 'dinekit_order_when', __( 'That time is no longer available — please choose another.', 'dinekit' ), array( 'status' => 400 ) );
	}

	// Slot capacity: throttle how many orders target the same kitchen time slot so
	// a rush doesn't swamp the pass. Rejected before any order/payment is created.
	$slot = Ordering\slot_key( $when, $when_date );
	if ( (int) $settings['slot_max'] > 0 && Ordering\slot_count( $slot ) >= (int) $settings['slot_max'] ) {
		return new \WP_Error( 'dinekit_slot_full', __( 'That time slot is fully booked — please choose another time.', 'dinekit' ), array( 'status' => 409 ) );
	}

	$number  = Ordering\next_number();
	$post_id = wp_insert_post(
		array(
			'post_type'   => 'dinekit_order',
			'post_status' => 'publish',
			/* translators: %d: order number. */
			'post_title'  => sprintf( __( 'Order #%d', 'dinekit' ), $number ),
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return new \WP_Error( 'dinekit_order_save', __( 'Could not place your order. Please try again.', 'dinekit' ), array( 'status' => 500 ) );
	}
	// Which language the guest was reading, for staff to see. The order itself
	// is always kept in the restaurant's own language.
	if ( function_exists( '\DineKit\Languages\remember_order_language' ) ) {
		\DineKit\Languages\remember_order_language( $post_id, $request->get_param( 'lang' ) );
	}

	// Auto-accept sends it straight to the kitchen; otherwise it's held as "new"
	// for the restaurant to accept or reject first. A future-day pre-order is
	// ALWAYS held — auto-accept would put tomorrow's food on today's kitchen
	// screen; the KDS also hides it until its day. An order taken while closed
	// is held too, so nobody's kitchen screen fills up overnight.
	$auto = ! empty( $settings['auto_accept'] ) && '' === $when_date && ! $closed_later;
	update_post_meta( $post_id, 'dinekit_order_number', $number );
	update_post_meta( $post_id, 'dinekit_order_items', wp_slash( wp_json_encode( $computed['items'] ) ) );
	update_post_meta( $post_id, 'dinekit_order_total', number_format( $grand, 2, '.', '' ) );
	update_post_meta( $post_id, 'dinekit_order_status', $auto ? 'preparing' : 'new' );
	update_post_meta( $post_id, 'dinekit_order_name', $name );
	update_post_meta( $post_id, 'dinekit_order_email', $email );
	update_post_meta( $post_id, 'dinekit_order_phone', $phone );
	update_post_meta( $post_id, 'dinekit_order_notes', sanitize_textarea_field( (string) $request->get_param( 'notes' ) ) );
	update_post_meta( $post_id, 'dinekit_order_when', $when );
	update_post_meta( $post_id, 'dinekit_order_when_date', $when_date );
	update_post_meta( $post_id, 'dinekit_order_slot', $slot );
	update_post_meta( $post_id, 'dinekit_order_source', 'online' );
	update_post_meta( $post_id, 'dinekit_order_fulfilment', $fulfilment );
	update_post_meta( $post_id, 'dinekit_order_address', $address );
	if ( ! empty( $delivery_zone ) ) {
		update_post_meta( $post_id, 'dinekit_order_zone', $delivery_zone );
	}
	update_post_meta( $post_id, 'dinekit_order_fee', number_format( $fee, 2, '.', '' ) );
	// Table QR order with pay-upfront: tag it dine-in for that table + fire to the
	// kitchen (fulfilment/delivery don't apply).
	$tqr         = 0;
	$table_token = sanitize_text_field( (string) $request->get_param( 'tableToken' ) );
	if ( '' !== $table_token ) {
		require_once DINEKIT_DIR . 'includes/table-order.php';
		$tqr = \DineKit\TableOrder\table_by_token( $table_token );
		if ( $tqr ) {
			update_post_meta( $post_id, 'dinekit_order_channel', 'dine_in' );
			update_post_meta( $post_id, 'dinekit_order_table_id', $tqr );
			update_post_meta( $post_id, 'dinekit_order_source', 'qr' );
			update_post_meta( $post_id, 'dinekit_order_status', 'sent' );
		}
	}
	Ordering\log_event( $post_id, __( 'Order received online', 'dinekit' ) );
	// Tax added on top of the prices (0 when prices include tax).
	require_once DINEKIT_DIR . 'includes/tax.php';
	$grand = round( $grand + \DineKit\Tax\added( $post_id ), 2 );
	if ( $auto ) {
		Ordering\log_event( $post_id, __( 'Auto-accepted', 'dinekit' ) );
	}

	// When Stripe is connected and there's something to charge, hold the order as
	// awaiting payment (the webhook flips it to 'paid'); otherwise pay-on-collection.
	require_once DINEKIT_DIR . 'includes/integrations.php';
	// The restaurant may let collection guests choose to pay when they collect.
	$pay_later = ! empty( $settings['pay_later'] ) && ! $tqr && 'collection' === $fulfilment && rest_sanitize_boolean( $request->get_param( 'payLater' ) );
	$pay       = \DineKit\Integrations\stripe_ready() && $grand > 0 && ! $pay_later;
	update_post_meta( $post_id, 'dinekit_order_payment', $pay ? 'pending' : 'on_collection' );
	// Waiting for the card: kept off the orders screens, with no emails or
	// tickets, until it is paid (Stripe webhook) or the guest chooses to pay
	// when they collect. The key lets this guest pick the checkout up again.
	$pay_key = '';
	if ( $pay && ! $tqr ) {
		$pay_key = wp_generate_password( 24, false );
		update_post_meta( $post_id, 'dinekit_order_pay_key', $pay_key );
		update_post_meta( $post_id, 'dinekit_order_release_pending', '1' );
		wp_schedule_single_event( time() + 60 * max( 15, (int) $settings['unpaid_mins'] ), 'dinekit_expire_unpaid', array( (int) $post_id ) );
	}
	if ( $pay_later ) {
		Ordering\log_event( $post_id, __( 'Guest chose to pay on collection', 'dinekit' ) );
	}
	// A tip the guest chose at checkout: only with a card payment now, only when
	// the restaurant asks for tips, never more than the order itself.
	$tip = 0.0;
	if ( $pay && ! empty( $settings['online_tips'] ) ) {
		$tip = min( max( 0.0, round( (float) $request->get_param( 'tip' ), 2 ) ), round( $grand, 2 ) );
		if ( $tip > 0 ) {
			update_post_meta( $post_id, 'dinekit_order_tip', number_format( $tip, 2, '.', '' ) );
			/* translators: %s: tip amount. */
			Ordering\log_event( $post_id, sprintf( __( 'Guest added a tip of %s', 'dinekit' ), number_format( $tip, 2 ) ) );
		}
	}
	// Loyalty points, when the restaurant offers them online and the guest asked.
	$points = 0;
	if ( ! $tqr && rest_sanitize_boolean( $request->get_param( 'loyalty' ) ) && is_readable( DINEKIT_DIR . 'includes/loyalty.php' ) ) {
		require_once DINEKIT_DIR . 'includes/loyalty.php';
		if ( \DineKit\Loyalty\online_enabled() ) {
			$member = \DineKit\Loyalty\find_or_create( $name, $email, $phone );
			if ( $member ) {
				update_post_meta( $post_id, 'dinekit_order_member', $member );
				$points = \DineKit\Loyalty\points_for( $grand );
			}
		}
	}
	// Points the guest chose to spend (after proving they are theirs with the
	// emailed code). Their value comes off this order straight away.
	$spent = 0;
	$pass  = (string) $request->get_param( 'loyaltyPass' );
	if ( ! $tqr && '' !== $pass && (int) $request->get_param( 'spendPoints' ) > 0 && is_readable( DINEKIT_DIR . 'includes/loyalty.php' ) ) {
		require_once DINEKIT_DIR . 'includes/loyalty.php';
		$owner = \DineKit\Loyalty\spend_online_enabled() ? \DineKit\Loyalty\member_for_pass( $pass ) : 0;
		if ( $owner ) {
			$spent = \DineKit\Loyalty\spend_on_order( $post_id, $owner, (int) $request->get_param( 'spendPoints' ) );
		}
		if ( $spent > 0 ) {
			// What is left to pay, without the tip (the tip stays as the guest chose it).
			$grand  = round( Ordering\grand_total( $post_id ) - $tip, 2 );
			$points = $points > 0 ? \DineKit\Loyalty\points_for( $grand ) : 0;
			// Nothing left to pay by card: no card payment at all.
			if ( $pay && $grand + $tip <= 0 ) {
				$pay = false;
				update_post_meta( $post_id, 'dinekit_order_payment', 'paid' );
				delete_post_meta( $post_id, 'dinekit_order_pay_key' );
				delete_post_meta( $post_id, 'dinekit_order_release_pending' );
				$pay_key = '';
			}
		}
	}
	// A table order with nothing to pay online goes to the kitchen now. One being
	// paid for goes when the payment succeeds (see the Stripe webhook).
	if ( $tqr && ! $pay ) {
		Ordering\fire_unfired( $post_id, '', 'qr' );
	}

	// The private page where the guest follows this order (not for table orders).
	$track_url = '';
	if ( ! $tqr && is_readable( DINEKIT_DIR . 'includes/track.php' ) ) {
		require_once DINEKIT_DIR . 'includes/track.php';
		$track_url = \DineKit\Track\url( $post_id );
		if ( $auto && '' === $pay_key ) {
			\DineKit\Track\set_ready( $post_id, \DineKit\Track\default_ready_ts( $post_id ) );
		}
	}
	require_once DINEKIT_DIR . 'includes/ordering/emails.php';
	if ( '' === $pay_key ) {
		\DineKit\Ordering\Emails\new_order( $post_id );
	}
	// Auto-accepted orders are confirmed on arrival — print the kitchen ticket
	// now. Held orders print when a staff member accepts them (see update_order).
	// Integrations get the same accept hooks as a staff accept, once per order.
	// QR table rounds are fired, not accepted, so they are left out.
	$auto_accept = '' === $pay_key && $auto && 'dine_in' !== (string) get_post_meta( $post_id, 'dinekit_order_channel', true ) && Ordering\claim_acceptance( $post_id );
	if ( $auto_accept ) {
		/** This action is documented in includes/ordering/ordering.php */
		do_action( 'dinekit_before_accept_order', $post_id, 'auto' );
	}
	if ( $auto && ! $tqr && '' === $pay_key ) {
		\DineKit\Ordering\Emails\printer_ticket( $post_id );
	}
	if ( $auto_accept ) {
		Ordering\fire_accepted( $post_id, 'auto' );
	}

	// Honest copy: a held order has been *received*, not confirmed — the
	// restaurant still has to accept it (support ticket #14).
	$held = Ordering\awaiting_acceptance( $post_id );
	if ( $pay ) {
		$message = __( 'Almost there — please pay to confirm your order.', 'dinekit' );
	} elseif ( $held ) {
		$message = __( 'Order received! The restaurant is checking it now — we’ll email you as soon as it’s accepted.', 'dinekit' );
	} else {
		$message = 'delivery' === $fulfilment
			? __( 'Order placed! We’ll deliver it to you.', 'dinekit' )
			: __( 'Order placed! We’ll have it ready for collection.', 'dinekit' );
	}

	return rest_ensure_response(
		array(
			'ok'      => true,
			'id'      => $pay ? $post_id : 0,
			'pay'     => $pay,
			// Lets this guest come back to the payment after a refresh.
			'key'     => $pay_key,
			'held'    => $held,
			'number'  => $number,
			'total'   => number_format( $grand + $tip, 2, '.', '' ),
			// The tip included in total ('0.00' when none).
			'tip'     => number_format( $tip, 2, '.', '' ),
			// Tax added on top of the prices, included in total ('0.00' when included).
			'tax'     => number_format( \DineKit\Tax\added( $post_id ), 2, '.', '' ),
			// Loyalty points this order will earn (0 when not collecting).
			'points'  => $points,
			// Where the guest can follow the order ('' for table orders).
			'track'   => $tqr ? '' : $track_url,
			'message' => $message,
		)
	);
}


/**
 * The order behind a guest's checkout key, or an error.
 *
 * @param \WP_REST_Request $request Request (id + key).
 * @return int|\WP_Error
 */
function checkout_order_from_key( $request ) {
	$id  = (int) $request['id'];
	$key = (string) $request->get_param( 'key' );
	$own = 'dinekit_order' === get_post_type( $id ) ? (string) get_post_meta( $id, 'dinekit_order_pay_key', true ) : '';
	if ( '' === $own || '' === $key || ! hash_equals( $own, $key ) ) {
		return new \WP_Error( 'dinekit_checkout_gone', __( 'This checkout has ended. Please start a new order.', 'dinekit' ), array( 'status' => 404 ) );
	}
	return $id;
}

/**
 * GET /checkout-order/:id?key= — where the guest's unpaid order stands.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function checkout_order_state( $request ) {
	$id = checkout_order_from_key( $request );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	require_once DINEKIT_DIR . 'includes/tax.php';
	$settings = Ordering\get_settings();
	$payment  = (string) get_post_meta( $id, 'dinekit_order_payment', true );
	$track    = '';
	if ( is_readable( DINEKIT_DIR . 'includes/track.php' ) ) {
		require_once DINEKIT_DIR . 'includes/track.php';
		$track = \DineKit\Track\url( $id );
	}
	return rest_ensure_response(
		array(
			'id'       => $id,
			'number'   => (int) get_post_meta( $id, 'dinekit_order_number', true ),
			'payment'  => $payment,
			'status'   => (string) get_post_meta( $id, 'dinekit_order_status', true ),
			'pay'      => 'pending' === $payment && Ordering\awaiting_card_payment( $id ),
			'total'    => number_format( Ordering\grand_total( $id ), 2, '.', '' ),
			'tax'      => number_format( \DineKit\Tax\added( $id ), 2, '.', '' ),
			'tip'      => number_format( (float) get_post_meta( $id, 'dinekit_order_tip', true ), 2, '.', '' ),
			'payLater' => ! empty( $settings['pay_later'] ) && 'delivery' !== (string) get_post_meta( $id, 'dinekit_order_fulfilment', true ),
			'held'     => Ordering\awaiting_acceptance( $id ),
			'track'    => $track,
		)
	);
}

/**
 * POST /checkout-order/:id/pay-later — the card did not go through (or the
 * guest changed their mind): pay when collecting instead. Collection only,
 * and only when the restaurant offers it.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function checkout_order_pay_later( $request ) {
	$id = checkout_order_from_key( $request );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	if ( empty( Ordering\get_settings()['pay_later'] ) || 'delivery' === (string) get_post_meta( $id, 'dinekit_order_fulfilment', true ) ) {
		return new \WP_Error( 'dinekit_no_pay_later', __( 'This order has to be paid online.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( 'pending' !== (string) get_post_meta( $id, 'dinekit_order_payment', true ) || ! Ordering\awaiting_card_payment( $id ) ) {
		return new \WP_Error( 'dinekit_pay_later_late', __( 'This order is already paid or no longer open.', 'dinekit' ), array( 'status' => 409 ) );
	}
	// Close the card payment first, so it can never be paid twice.
	$pi = (string) get_post_meta( $id, 'dinekit_order_pi', true );
	if ( '' !== $pi ) {
		require_once DINEKIT_DIR . 'includes/payments.php';
		$cancel = \DineKit\Payments\stripe_post( 'payment_intents/' . rawurlencode( $pi ) . '/cancel', array() );
		if ( is_wp_error( $cancel ) ) {
			$now = \DineKit\Payments\stripe_get( 'payment_intents/' . rawurlencode( $pi ) );
			if ( is_wp_error( $now ) || 'canceled' !== (string) ( $now['status'] ?? '' ) ) {
				return new \WP_Error( 'dinekit_pay_later_paid', __( 'Your card payment may already have gone through. Please check your email, or ask the restaurant.', 'dinekit' ), array( 'status' => 409 ) );
			}
		}
		delete_post_meta( $id, 'dinekit_order_pi' );
	}
	update_post_meta( $id, 'dinekit_order_payment', 'on_collection' );
	delete_post_meta( $id, 'dinekit_order_pay_key' );
	// A tip chosen for the card payment goes with it; the guest can tip in person.
	if ( (float) get_post_meta( $id, 'dinekit_order_tip', true ) > 0 ) {
		delete_post_meta( $id, 'dinekit_order_tip' );
		Ordering\log_event( $id, __( 'Online tip removed, as the guest will pay on collection', 'dinekit' ) );
	}
	Ordering\log_event( $id, __( 'Card payment not completed: the guest chose to pay on collection', 'dinekit' ) );
	Ordering\release_new_order( $id );
	return checkout_order_state_after( $id );
}

/**
 * The state payload for an order whose key has just been used up.
 *
 * @param int $id Order.
 * @return \WP_REST_Response
 */
function checkout_order_state_after( $id ) {
	$track = '';
	if ( is_readable( DINEKIT_DIR . 'includes/track.php' ) ) {
		require_once DINEKIT_DIR . 'includes/track.php';
		$track = \DineKit\Track\url( $id );
	}
	return rest_ensure_response(
		array(
			'ok'      => true,
			'id'      => (int) $id,
			'number'  => (int) get_post_meta( $id, 'dinekit_order_number', true ),
			'payment' => (string) get_post_meta( $id, 'dinekit_order_payment', true ),
			'held'    => Ordering\awaiting_acceptance( $id ),
			'track'   => $track,
		)
	);
}
