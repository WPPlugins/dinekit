<?php
/**
 * Payment ledger: one permanent record per money event on an order.
 *
 * Every payment, refund, removed payment (void) and payment-method change
 * (correction) is written here as its own private post. Records are never
 * edited or deleted by DineKit: a mistake is fixed by a new record that links
 * to the original. The post ID is the payment's stable ID, and because IDs only
 * go up it is also the cursor an integration uses to catch up after downtime.
 *
 * Integrations:
 * - Actions (fire after the record is saved, each passes the ID and the record):
 *   `dinekit_payment_recorded`, `dinekit_payment_refunded`,
 *   `dinekit_payment_voided`, `dinekit_payment_corrected`.
 * - REST (order-manager permission):
 *   GET /dinekit/v1/payments?after=<id>&per_page=<n>
 *   GET /dinekit/v1/payments/<id>
 *   GET /dinekit/v1/orders/<id>/payments
 *
 * The ledger starts when the site updates to the version that added it; older
 * orders keep their tender list only.
 *
 * @package DineKit
 */

namespace DineKit\Ledger;

defined( 'ABSPATH' ) || exit;

const POST_TYPE = 'dinekit_payment';

/**
 * Records newer than this many seconds are held back from the catch-up list,
 * so a cursor can never step past a record that is still being written.
 */
const SETTLE_SECONDS = 5;

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'init', __NAMESPACE__ . '\\register' );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Register the private payment post type.
 *
 * @return void
 */
function register() {
	register_post_type(
		POST_TYPE,
		array(
			'labels'              => array(
				'name'          => __( 'Payments', 'dinekit' ),
				'singular_name' => __( 'Payment', 'dinekit' ),
			),
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'show_in_rest'        => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'query_var'           => false,
			'supports'            => array( 'title' ),
			'rewrite'             => false,
			'has_archive'         => false,
			'map_meta_cap'        => true,
		)
	);
}

/**
 * The kinds of record, each with the action fired when one is saved.
 *
 * @return array<string,string>
 */
function kinds() {
	return array(
		'payment'    => 'dinekit_payment_recorded',
		'refund'     => 'dinekit_payment_refunded',
		'void'       => 'dinekit_payment_voided',
		'correction' => 'dinekit_payment_corrected',
	);
}

/**
 * Methods that move no money into the till: a comped bill and a bill put on
 * account are recorded, but flagged as not received.
 *
 * @return string[]
 */
function unreceived_methods() {
	return array( 'comp', 'account' );
}

/**
 * The currency to stamp on a record (upper-case ISO 4217). Uses the code card
 * payments already resolved when it is cached, else the venue's settings. Never
 * calls Stripe, so recording a cash payment can't wait on the network.
 *
 * @return string
 */
function currency() {
	require_once DINEKIT_DIR . 'includes/settings.php';
	require_once DINEKIT_DIR . 'includes/localisation.php';
	$settings = \DineKit\Settings\get();
	$code     = \DineKit\L10n\currency_code( (string) ( $settings['country'] ?? '' ), (string) ( $settings['currency'] ?? '' ) );
	/** This filter is documented in includes/payments.php */
	$code = (string) apply_filters( 'dinekit_charge_currency', strtolower( (string) $code ) );
	$code = strtoupper( sanitize_key( $code ) );
	return 3 === strlen( $code ) ? $code : '';
}

/**
 * A client-supplied "when it really happened" time, accepted only when it is
 * a valid timestamp from the last seven days and not in the future (a little
 * clock drift allowed). Otherwise ''. Lets a cash payment taken offline keep
 * the time it was taken rather than the time the tablet reconnected.
 *
 * @param string $raw ISO 8601 time.
 * @return string UTC time as Y-m-d H:i:s, or ''.
 */
function clean_taken_at( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '';
	}
	$ts = strtotime( $raw );
	if ( false === $ts || $ts > time() + 300 || $ts < time() - 7 * DAY_IN_SECONDS ) {
		return '';
	}
	return gmdate( 'Y-m-d H:i:s', $ts );
}

/**
 * Write one record and fire its action.
 *
 * @param array<string,mixed> $args {
 *     @type int    $order        Order ID (required).
 *     @type string $kind         payment|refund|void|correction (required).
 *     @type string $method       cash|card|voucher|comp|account.
 *     @type float  $amount       Amount in major units, always positive.
 *     @type string $taken_at     UTC Y-m-d H:i:s when it really happened ('' = now).
 *     @type string $via          pos|qr|online|terminal|manager.
 *     @type string $ref          DineKit's own reference (offline queue ref).
 *     @type string $provider_ref Card processor reference (PaymentIntent / refund ID).
 *     @type string $currency     ISO 4217 code the processor charged in ('' = venue's).
 *     @type int    $links_to     The record this one reverses or corrects.
 *     @type string $reason       Why (refunded items, manager note).
 *     @type string $reason_code  Refund reason key (complaint, quality, wrong_item, staff_mistake, cancelled, promotion, other).
 *     @type string $note         Refund note typed by staff.
 *     @type string $from_method  For a correction: the old method.
 *     @type string $to_method    For a correction: the new method.
 *     @type float  $rounding     Cash rounding: the cash received minus the amount settled (0 = none).
 * }
 * @param bool $fire Fire the action now. Pass false when the caller still has
 *                   order data to save, then call fire() once it has.
 * @return int Record ID, or 0 when nothing was written.
 */
function record( $args, $fire = true ) {
	$order = (int) ( $args['order'] ?? 0 );
	$kind  = (string) ( $args['kind'] ?? '' );
	if ( $order <= 0 || ! isset( kinds()[ $kind ] ) ) {
		return 0;
	}
	$amount       = round( abs( (float) ( $args['amount'] ?? 0 ) ), 2 );
	$method       = sanitize_key( (string) ( $args['method'] ?? '' ) );
	$provider_ref = sanitize_text_field( (string) ( $args['provider_ref'] ?? '' ) );
	$currency     = strtoupper( sanitize_key( (string) ( $args['currency'] ?? '' ) ) );
	$currency     = 3 === strlen( $currency ) ? $currency : '';

	// The same processor event must never become two records (a capture and
	// its webhook both report one payment).
	if ( '' !== $provider_ref ) {
		$existing = find_by_provider_ref( $provider_ref, $kind );
		if ( $existing ) {
			return $existing;
		}
	}

	$now      = gmdate( 'Y-m-d H:i:s' );
	$taken_at = (string) ( $args['taken_at'] ?? '' );
	$taken_at = '' !== $taken_at ? $taken_at : $now;
	$number   = (int) get_post_meta( $order, 'dinekit_order_number', true );

	$meta = array(
		'dinekit_pay_order'        => $order,
		'dinekit_pay_order_number' => $number,
		'dinekit_pay_kind'         => $kind,
		'dinekit_pay_method'       => $method,
		'dinekit_pay_amount'       => number_format( $amount, 2, '.', '' ),
		'dinekit_pay_currency'     => '' !== $currency ? $currency : currency(),
		'dinekit_pay_received'     => ( 'payment' === $kind && ! in_array( $method, unreceived_methods(), true ) ) ? 1 : 0,
		'dinekit_pay_taken_at'     => $taken_at,
		'dinekit_pay_via'          => sanitize_key( (string) ( $args['via'] ?? '' ) ),
		'dinekit_pay_ref'          => sanitize_text_field( (string) ( $args['ref'] ?? '' ) ),
		'dinekit_pay_provider_ref' => $provider_ref,
		'dinekit_pay_links_to'     => (int) ( $args['links_to'] ?? 0 ),
		'dinekit_pay_reason'       => sanitize_text_field( (string) ( $args['reason'] ?? '' ) ),
		'dinekit_pay_reason_code'  => sanitize_key( (string) ( $args['reason_code'] ?? '' ) ),
		'dinekit_pay_note'         => sanitize_text_field( (string) ( $args['note'] ?? '' ) ),
		'dinekit_pay_from_method'  => sanitize_key( (string) ( $args['from_method'] ?? '' ) ),
		'dinekit_pay_to_method'    => sanitize_key( (string) ( $args['to_method'] ?? '' ) ),
		'dinekit_pay_user'         => get_current_user_id(),
	);
	// Cash rounding: only stored when there is some, so older records read as 0.
	$rounding = round( (float) ( $args['rounding'] ?? 0 ), 2 );
	if ( 0.0 !== $rounding ) {
		$meta['dinekit_pay_rounding'] = number_format( $rounding, 2, '.', '' );
	}
	// A refund keeps the tax it reverses, by rate, and the order lines it covers.
	if ( ! empty( $args['tax'] ) && is_array( $args['tax'] ) ) {
		$meta['dinekit_pay_tax'] = wp_slash( wp_json_encode( $args['tax'] ) );
	}
	if ( ! empty( $args['lines'] ) && is_array( $args['lines'] ) ) {
		$meta['dinekit_pay_lines'] = wp_slash( wp_json_encode( $args['lines'] ) );
	}

	$id = wp_insert_post(
		array(
			'post_type'     => POST_TYPE,
			'post_status'   => 'publish',
			/* translators: 1: kind of record, 2: order number. */
			'post_title'    => sprintf( __( '%1$s for order #%2$d', 'dinekit' ), $kind, $number ),
			'post_date'     => get_date_from_gmt( $now ),
			'post_date_gmt' => $now,
			'meta_input'    => $meta,
		),
		true
	);
	if ( is_wp_error( $id ) || ! $id ) {
		return 0;
	}
	$id = (int) $id;
	if ( $fire ) {
		fire( $id );
	}
	return $id;
}

/**
 * Fire the action for a saved record.
 *
 * @param int $id Record ID.
 * @return void
 */
function fire( $id ) {
	$rec = get( (int) $id );
	if ( ! $rec ) {
		return;
	}

	/**
	 * A money event has been saved to the payment ledger. The action name says
	 * which kind: dinekit_payment_recorded, dinekit_payment_refunded,
	 * dinekit_payment_voided or dinekit_payment_corrected.
	 *
	 * @param int                 $id     Payment record ID (stable, never reused).
	 * @param array<string,mixed> $record The record, as the REST API returns it.
	 */
	switch ( $rec['kind'] ) {
		case 'refund':
			do_action( 'dinekit_payment_refunded', (int) $id, $rec );
			break;
		case 'void':
			do_action( 'dinekit_payment_voided', (int) $id, $rec );
			break;
		case 'correction':
			do_action( 'dinekit_payment_corrected', (int) $id, $rec );
			break;
		default:
			do_action( 'dinekit_payment_recorded', (int) $id, $rec );
	}
}

/**
 * The record already written for a processor reference, or 0.
 *
 * @param string $provider_ref Processor reference.
 * @param string $kind         Record kind.
 * @return int
 */
function find_by_provider_ref( $provider_ref, $kind ) {
	$ids = get_posts(
		array(
			'post_type'   => POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => 1,
			'fields'      => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'  => array(
				array(
					'key'   => 'dinekit_pay_provider_ref',
					'value' => $provider_ref,
				),
				array(
					'key'   => 'dinekit_pay_kind',
					'value' => $kind,
				),
			),
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/**
 * The first payment record on an order that matches a processor reference, or
 * 0. Used to link a card refund to the payment it returns.
 *
 * @param int    $order        Order ID.
 * @param string $provider_ref Processor reference.
 * @return int
 */
function payment_for( $order, $provider_ref ) {
	foreach ( for_order( $order ) as $r ) {
		if ( 'payment' === $r['kind'] && ( '' === $provider_ref || $r['provider_ref'] === $provider_ref ) ) {
			return (int) $r['id'];
		}
	}
	return 0;
}

/**
 * A UTC MySQL time as ISO 8601 with a Z, or ''.
 *
 * @param string $utc Y-m-d H:i:s in UTC.
 * @return string
 */
function iso( $utc ) {
	return '' === (string) $utc ? '' : str_replace( ' ', 'T', (string) $utc ) . 'Z';
}

/**
 * The label for a refund reason key, in the site's language ('' when none).
 *
 * @param string $code Reason key.
 * @return string
 */
function reason_label( $code ) {
	if ( '' === $code ) {
		return '';
	}
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	return (string) ( \DineKit\Ordering\adjustment_reasons()[ $code ] ?? '' );
}

/**
 * One record in its public shape, or null.
 *
 * @param int $id Record ID.
 * @return array<string,mixed>|null
 */
function get( $id ) {
	$post = get_post( (int) $id );
	if ( ! $post || POST_TYPE !== $post->post_type ) {
		return null;
	}
	$m      = function ( $key ) use ( $post ) {
		return get_post_meta( $post->ID, 'dinekit_pay_' . $key, true );
	};
	$kind   = (string) $m( 'kind' );
	$amount = (float) $m( 'amount' );
	$sign   = array(
		'payment'    => 1,
		'refund'     => -1,
		'void'       => -1,
		'correction' => 0,
	);
	return array(
		'id'                     => (int) $post->ID,
		'order_id'               => (int) $m( 'order' ),
		'order_number'           => (int) $m( 'order_number' ),
		'kind'                   => $kind,
		'method'                 => (string) $m( 'method' ),
		'received'               => (bool) (int) $m( 'received' ),
		'amount'                 => number_format( $amount, 2, '.', '' ),
		'signed_amount'          => number_format( $amount * ( $sign[ $kind ] ?? 0 ), 2, '.', '' ),
		// Cash rounding. `amount` is always the money actually received;
		// `rounding_adjustment` is that minus the amount the payment settled
		// (positive = rounded up, negative = rounded down, 0.00 = none), and
		// `amount_before_rounding` is what was due before rounding. On a void
		// they describe the payment that was removed.
		'rounding_adjustment'    => number_format( (float) $m( 'rounding' ), 2, '.', '' ),
		'amount_before_rounding' => number_format( $amount - (float) $m( 'rounding' ), 2, '.', '' ),
		'currency'               => (string) $m( 'currency' ),
		'taken_at'               => iso( (string) $m( 'taken_at' ) ),
		'recorded_at'            => iso( $post->post_date_gmt ),
		'via'                    => (string) $m( 'via' ),
		'ref'                    => (string) $m( 'ref' ),
		'provider_ref'           => (string) $m( 'provider_ref' ),
		'links_to'               => (int) $m( 'links_to' ),
		'reason'                 => (string) $m( 'reason' ),
		// Why staff gave the money back (refunds): a fixed key, its label in the
		// site's language, and any note they typed. Empty when none was given.
		'reason_code'            => (string) $m( 'reason_code' ),
		'reason_label'           => reason_label( (string) $m( 'reason_code' ) ),
		'note'                   => (string) $m( 'note' ),
		'from_method'            => (string) $m( 'from_method' ),
		'to_method'              => (string) $m( 'to_method' ),
		'user_id'                => (int) $m( 'user' ),
		// Refunds: the tax reversed, by rate (positive amounts), or null when the
		// order carries no tax. Lines: the order lines the refund covers.
		'tax'                    => json_decode( (string) $m( 'tax' ), true ),
		'lines'                  => (array) ( json_decode( (string) $m( 'lines' ), true ) ?? array() ),
	);
}

/**
 * All records for one order, oldest first.
 *
 * @param int $order Order ID.
 * @return array<int,array<string,mixed>>
 */
function for_order( $order ) {
	$ids = get_posts(
		array(
			'post_type'   => POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => 100,
			'fields'      => 'ids',
			'orderby'     => 'ID',
			'order'       => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_key'    => 'dinekit_pay_order',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'  => (int) $order,
		)
	);
	return array_values( array_filter( array_map( __NAMESPACE__ . '\\get', $ids ) ) );
}

/**
 * Records after a cursor, oldest first, stopping before any record still
 * inside the settle window so the next cursor can never skip one.
 *
 * @param int $after    Return records with an ID above this.
 * @param int $per_page Most to return (1–500).
 * @return array{items:array<int,array<string,mixed>>,next_after:int,more:bool}
 */
function since( $after, $per_page ) {
	global $wpdb;
	$after    = max( 0, (int) $after );
	$per_page = max( 1, min( 500, (int) $per_page ) );
	// A direct ID-ordered read: WP_Query can't express "ID greater than".
	$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT ID, post_date_gmt FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
			POST_TYPE,
			$after,
			$per_page + 1
		)
	);
	$cutoff = gmdate( 'Y-m-d H:i:s', time() - SETTLE_SECONDS );
	$items  = array();
	$next   = $after;
	$more   = false;
	foreach ( (array) $rows as $i => $row ) {
		if ( $i >= $per_page || (string) $row->post_date_gmt > $cutoff ) {
			$more = true;
			break;
		}
		$rec = get( (int) $row->ID );
		if ( $rec ) {
			$items[] = $rec;
		}
		$next = (int) $row->ID;
	}
	return array(
		'items'      => $items,
		'next_after' => $next,
		'more'       => $more,
	);
}

/**
 * Who may read the ledger: whoever may run orders.
 *
 * @return bool
 */
function can_read() {
	require_once DINEKIT_DIR . 'includes/access.php';
	return \DineKit\Access\can( 'orders' );
}

/**
 * Register the read-only routes.
 *
 * @return void
 */
function register_routes() {
	$ns = 'dinekit/v1';
	register_rest_route(
		$ns,
		'/payments',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\rest_list',
			'permission_callback' => __NAMESPACE__ . '\\can_read',
			'args'                => array(
				'after'    => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 100,
					'minimum' => 1,
					'maximum' => 500,
				),
			),
		)
	);
	register_rest_route(
		$ns,
		'/payments/(?P<id>\d+)',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\rest_one',
			'permission_callback' => __NAMESPACE__ . '\\can_read',
		)
	);
	register_rest_route(
		$ns,
		'/orders/(?P<id>\d+)/payments',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\rest_order',
			'permission_callback' => __NAMESPACE__ . '\\can_read',
		)
	);
}

/**
 * GET /payments.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function rest_list( $request ) {
	return rest_ensure_response( since( (int) $request->get_param( 'after' ), (int) $request->get_param( 'per_page' ) ) );
}

/**
 * GET /payments/:id.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_one( $request ) {
	$rec = get( (int) $request['id'] );
	if ( ! $rec ) {
		return new \WP_Error( 'dinekit_payment_404', __( 'Payment not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	return rest_ensure_response( $rec );
}

/**
 * GET /orders/:id/payments.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_order( $request ) {
	$id = (int) $request['id'];
	if ( 'dinekit_order' !== get_post_type( $id ) ) {
		return new \WP_Error( 'dinekit_order_404', __( 'Order not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	require_once DINEKIT_DIR . 'includes/tax.php';
	return rest_ensure_response(
		array(
			'items' => for_order( $id ),
			// The order's tax as stored when it was sold (null when none).
			'tax'   => \DineKit\Tax\summary( $id ),
		)
	);
}
