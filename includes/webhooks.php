<?php
/**
 * Payment webhooks: tell the restaurant's own system about every money event.
 *
 * Off until the restaurant enters a web address. Then every record written to
 * the payment ledger (payment, refund, void, correction) is sent there as a
 * signed JSON POST, straight after the page that caused it has finished. A
 * delivery that fails is tried again later (5 min, 30 min, 2 h, 6 h). Each
 * delivery is saved on its ledger record the moment it is queued, so a request
 * that ends early loses nothing: a sweep sends whatever is still pending. A
 * delivery that fails every retry is marked failed and can be resent from the
 * settings screen. Nothing is ever sent anywhere else.
 *
 * Body:
 *   { "id": "<delivery id>", "event": "payment.recorded", "created_at": "<ISO 8601 UTC>",
 *     "site": "<home url>", "data": <the ledger record, as GET /payments/<id> returns it> }
 * Events: payment.recorded, payment.refunded, payment.voided, payment.corrected
 * (and ping, from the Send test button).
 *
 * Since 1.2.37 the restaurant can also ask for bookings and orders:
 *   booking.created, booking.status_changed  (data = the booking, as GET /bookings returns it)
 *   order.created, order.status_changed      (data = the order, as GET /orders returns it)
 * A status change adds "previous_status" to data. These are off until ticked.
 * Each one is kept in a small outbox record (post type dinekit_outbox) until
 * it has been delivered, so it gets the same retries as a payment.
 *
 * Headers:
 *   X-DineKit-Event, X-DineKit-Delivery (same id on every retry),
 *   X-DineKit-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<raw body>" with the secret>
 *
 * A receiver should answer 2xx quickly and treat the delivery id as the
 * de-duplication key. The ledger REST cursor (GET /payments?after=<id>) is the
 * way to catch up on anything missed while it was down.
 *
 * @package DineKit
 */

namespace DineKit\Webhooks;

defined( 'ABSPATH' ) || exit;

const OPTION     = 'dinekit_webhooks';
const LOG_OPTION = 'dinekit_webhooks_log';
const RETRY_HOOK = 'dinekit_webhook_retry';
const LOG_SIZE   = 25;
const SWEEP_HOOK = 'dinekit_webhook_sweep';
// Delivery state on each ledger record: JSON details, and a plain status
// (pending | sent | failed) that can be queried.
const STATE_META  = 'dinekit_pay_webhook';
const STATUS_META = 'dinekit_pay_webhook_status';
// Booking and order events wait here until delivered (see queue_object()).
const OUTBOX = 'dinekit_outbox';

/**
 * Seconds to wait before each retry (after attempt 1, 2, 3, 4).
 *
 * @return int[]
 */
function retry_delays() {
	return array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS );
}

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	foreach ( events() as $action => $event ) {
		add_action(
			$action,
			static function ( $id ) use ( $event ) {
				queue( $event, (int) $id );
			},
			10,
			1
		);
	}
	add_action( RETRY_HOOK, __NAMESPACE__ . '\\retry', 10, 4 );
	add_action( SWEEP_HOOK, __NAMESPACE__ . '\\sweep' );
	add_action( 'dinekit_daily_sweep', __NAMESPACE__ . '\\sweep' );
	add_action( 'dinekit_daily_sweep', __NAMESPACE__ . '\\prune_outbox' );
	add_action( 'init', __NAMESPACE__ . '\\register_outbox' );

	// Bookings and orders (each only when the restaurant ticked it).
	add_action(
		'dinekit_booking_created',
		static function ( $id ) {
			queue_object( 'booking.created', 'bookings', (int) $id );
		},
		10,
		1
	);
	add_action(
		'dinekit_booking_status_changed',
		static function ( $id, $new_status, $old_status ) {
			queue_object( 'booking.status_changed', 'bookings', (int) $id, array( 'previous_status' => (string) $old_status ) );
		},
		10,
		3
	);
	add_action(
		'dinekit_order_created',
		static function ( $id ) {
			queue_object( 'order.created', 'orders', (int) $id );
		},
		10,
		1
	);
	add_action(
		'dinekit_order_status_changed',
		static function ( $id, $new_status, $old_status ) {
			queue_object( 'order.status_changed', 'orders', (int) $id, array( 'previous_status' => (string) $old_status ) );
		},
		10,
		3
	);
}

/**
 * The outbox record type: private, never shown anywhere.
 *
 * @return void
 */
function register_outbox() {
	register_post_type(
		OUTBOX,
		array(
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
		)
	);
}

/**
 * What can be sent, by group: group => event names.
 *
 * @return array<string,string[]>
 */
function topics() {
	return array(
		'payments' => array_values( events() ),
		'bookings' => array( 'booking.created', 'booking.status_changed' ),
		'orders'   => array( 'order.created', 'order.status_changed' ),
	);
}

/**
 * Ledger action => webhook event name.
 *
 * @return array<string,string>
 */
function events() {
	return array(
		'dinekit_payment_recorded'  => 'payment.recorded',
		'dinekit_payment_refunded'  => 'payment.refunded',
		'dinekit_payment_voided'    => 'payment.voided',
		'dinekit_payment_corrected' => 'payment.corrected',
	);
}

/**
 * Saved settings.
 *
 * @return array{url:string,secret:string,topics:string[]}
 */
function settings() {
	$s = get_option( OPTION );
	$s = is_array( $s ) ? $s : array();
	// Payments only, unless the restaurant chose otherwise (as before 1.2.37).
	$topics = isset( $s['topics'] ) && is_array( $s['topics'] ) ? $s['topics'] : array( 'payments' );
	return array(
		'url'    => (string) ( $s['url'] ?? '' ),
		'secret' => (string) ( $s['secret'] ?? '' ),
		'topics' => array_values( array_intersect( array_keys( topics() ), array_map( 'strval', $topics ) ) ),
	);
}

/**
 * Is this group of events switched on (and is there somewhere to send it)?
 *
 * @param string $topic payments | bookings | orders.
 * @return bool
 */
function wants( $topic ) {
	$s = settings();
	return '' !== $s['url'] && in_array( $topic, $s['topics'], true );
}

/**
 * A usable endpoint: https, or http on a local/development site.
 *
 * @param string    $url Raw.
 * @param bool|null $dev Treat as a local/development site (null = ask WordPress).
 * @return string Clean URL, or '' when not allowed.
 */
function endpoint_url( $url, $dev = null ) {
	$raw = trim( (string) $url );
	// Must be typed as a full address: esc_url_raw() would turn "not a url"
	// into "http://notaurl".
	if ( ! preg_match( '#^https?://[^\s/?\#]+#i', $raw ) ) {
		return '';
	}
	$url  = esc_url_raw( $raw, array( 'https', 'http' ) );
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( '' === $url || '' === $host ) {
		return '';
	}
	$dev = null === $dev ? in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) : (bool) $dev;
	if ( $dev ) {
		return $url; // A developer's own machine may use http and local names.
	}
	// Live sites: https to a public address only (no localhost or private
	// network addresses), the same check WordPress uses for safe requests.
	if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $url ) ) {
		return '';
	}
	return $url;
}

/**
 * A new signing secret.
 *
 * @return string
 */
function new_secret() {
	return 'whsec_' . wp_generate_password( 32, false );
}

/**
 * Save (patch semantics). A secret is created the first time a URL is saved.
 *
 * @param array<string,mixed> $input Raw: url, regenerate (bool), topics (string[]).
 * @return array{url:string,secret:string,topics:string[]}|\WP_Error
 */
function save( $input ) {
	$s = settings();
	if ( array_key_exists( 'url', $input ) ) {
		$raw = trim( (string) $input['url'] );
		$url = endpoint_url( $raw );
		if ( '' !== $raw && '' === $url ) {
			return new \WP_Error( 'dinekit_webhook_url', __( 'Please enter a full web address starting with https:// that can be reached from the internet (not a local or private network address, and on the standard port).', 'dinekit' ), array( 'status' => 400 ) );
		}
		$s['url'] = $url;
	}
	if ( array_key_exists( 'topics', $input ) ) {
		$s['topics'] = array_values( array_intersect( array_keys( topics() ), array_map( 'strval', (array) $input['topics'] ) ) );
	}
	if ( ( '' !== $s['url'] && '' === $s['secret'] ) || ! empty( $input['regenerate'] ) ) {
		$s['secret'] = new_secret();
	}
	update_option( OPTION, $s, false );
	return $s;
}

/**
 * Build the body + headers for one delivery.
 *
 * @param string              $event    Event name.
 * @param array<string,mixed> $data     Record.
 * @param string              $delivery Delivery id.
 * @param string              $secret   Signing secret.
 * @return array{body:string,headers:array<string,string>}
 */
function build( $event, $data, $delivery, $secret ) {
	$body = (string) wp_json_encode(
		array(
			'id'         => $delivery,
			'event'      => $event,
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'site'       => home_url( '/' ),
			'data'       => $data,
		)
	);
	return array(
		'body'    => $body,
		'headers' => array(
			'Content-Type'        => 'application/json',
			'User-Agent'          => 'DineKit/' . ( defined( 'DINEKIT_VERSION' ) ? DINEKIT_VERSION : '1' ) . '; ' . home_url( '/' ),
			'X-DineKit-Event'     => $event,
			'X-DineKit-Delivery'  => $delivery,
			'X-DineKit-Signature' => signature( $body, $secret ),
		),
	);
}

/**
 * The signature header value for a body, signed now.
 *
 * @param string   $body   Raw JSON body.
 * @param string   $secret Secret.
 * @param int|null $time   Unix time (for tests).
 * @return string
 */
function signature( $body, $secret, $time = null ) {
	$t = null === $time ? time() : (int) $time;
	return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret );
}

/**
 * Deliveries waiting for the end of this request (by reference).
 *
 * @return array<int,array{event:string,id:int,delivery:string}>
 */
function &pending() {
	static $queue = array();
	return $queue;
}

/**
 * Delivery state saved on a ledger record, or null when it was never queued.
 *
 * @param int $id Ledger record id.
 * @return array<string,mixed>|null
 */
function state( $id ) {
	$st = json_decode( (string) get_post_meta( (int) $id, STATE_META, true ), true );
	return is_array( $st ) ? $st : null;
}

/**
 * Save a record's delivery state (JSON details + a plain status for queries).
 *
 * @param int                 $id Ledger record id.
 * @param array<string,mixed> $st State.
 * @return void
 */
function save_state( $id, $st ) {
	update_post_meta( (int) $id, STATE_META, wp_slash( wp_json_encode( $st ) ) );
	update_post_meta( (int) $id, STATUS_META, (string) $st['status'] );
}

/**
 * Queue a ledger record for delivery. The delivery is written to the database
 * straight away (so nothing is lost if the request dies), then sent once the
 * current request has finished, so a slow endpoint never slows down the till
 * or the checkout. A sweep picks up anything that was never sent.
 *
 * @param string $event Event name.
 * @param int    $id    Ledger record id.
 * @return void
 */
function queue( $event, $id ) {
	if ( ! wants( 'payments' ) || null !== state( $id ) ) {
		return;
	}
	enqueue( $event, (int) $id );
}

/**
 * Queue a booking or order event. It gets its own outbox record, which is
 * then delivered, retried and listed exactly like a payment record. The
 * booking or order is read when the delivery is first sent (after the page
 * that caused it has finished), and that copy is what every retry sends.
 *
 * @param string              $event  Event name.
 * @param string              $topic  bookings | orders.
 * @param int                 $object_id Booking or order id.
 * @param array<string,mixed> $extra  Extra fields for data (previous_status).
 * @return int Outbox record id (0 when nothing was queued).
 */
function queue_object( $event, $topic, $object_id, $extra = array() ) {
	if ( ! wants( $topic ) || $object_id <= 0 ) {
		return 0;
	}
	$id = wp_insert_post(
		array(
			'post_type'   => OUTBOX,
			'post_status' => 'publish',
			'post_title'  => $event . ' #' . (int) $object_id,
			'meta_input'  => array(
				'dinekit_out_kind'   => 'orders' === $topic ? 'order' : 'booking',
				'dinekit_out_object' => (int) $object_id,
				'dinekit_out_extra'  => wp_slash( (string) wp_json_encode( $extra ) ),
			),
		)
	);
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	enqueue( $event, (int) $id );
	return (int) $id;
}

/**
 * The booking or order an outbox record is about, as it will be sent. Read
 * once, then kept, so a retry sends the same thing.
 *
 * @param int $id Outbox record id.
 * @return array<string,mixed>|null
 */
function outbox_data( $id ) {
	$saved = json_decode( (string) get_post_meta( $id, 'dinekit_out_data', true ), true );
	if ( is_array( $saved ) ) {
		return $saved;
	}
	$object = (int) get_post_meta( $id, 'dinekit_out_object', true );
	$kind   = (string) get_post_meta( $id, 'dinekit_out_kind', true );
	if ( 'order' === $kind && 'dinekit_order' === get_post_type( $object ) ) {
		require_once DINEKIT_DIR . 'includes/ordering/rest.php';
		$data = \DineKit\Ordering\Rest\order_response( $object );
		// For the till only: not part of the order.
		unset( $data['taxRates'], $data['taxCharge'], $data['business'] );
	} elseif ( 'booking' === $kind && 'dinekit_booking' === get_post_type( $object ) ) {
		require_once DINEKIT_DIR . 'includes/bookings/rest.php';
		$data = \DineKit\Bookings\Rest\booking_response( $object );
	} else {
		return null;
	}
	$extra = json_decode( (string) get_post_meta( $id, 'dinekit_out_extra', true ), true );
	$data  = (array) $data + ( is_array( $extra ) ? $extra : array() );
	update_post_meta( $id, 'dinekit_out_data', wp_slash( (string) wp_json_encode( $data ) ) );
	return $data;
}

/**
 * Delete outbox records that are finished with: delivered ones after 3 days,
 * failed ones after 30 (they can be sent again until then).
 *
 * @return void
 */
function prune_outbox() {
	foreach ( array(
		'sent'   => 3,
		'failed' => 30,
	) as $status => $days ) {
		$ids = get_posts(
			array(
				'post_type'   => OUTBOX,
				'post_status' => 'publish',
				'numberposts' => 100,
				'fields'      => 'ids',
				'date_query'  => array( array( 'before' => $days . ' days ago' ) ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_key'    => STATUS_META,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'  => $status,
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}
}

/**
 * Save a pending delivery on a record and send it when this request ends.
 *
 * @param string $event Event name.
 * @param int    $id    Ledger or outbox record id.
 * @return void
 */
function enqueue( $event, $id ) {
	$delivery = wp_generate_uuid4();
	save_state(
		$id,
		array(
			'status'   => 'pending',
			'event'    => $event,
			'delivery' => $delivery,
			'attempts' => 0,
			'next_at'  => time(),
		)
	);
	if ( ! wp_next_scheduled( SWEEP_HOOK ) ) {
		wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, SWEEP_HOOK );
	}
	$queue =& pending();
	if ( empty( $queue ) ) {
		add_action( 'shutdown', __NAMESPACE__ . '\\flush', 1 );
	}
	$queue[] = array(
		'event'    => $event,
		'id'       => $id,
		'delivery' => $delivery,
	);
}

/**
 * Send everything queued during this request.
 *
 * @return void
 */
function flush() {
	$pending =& pending();
	$queue   = $pending;
	$pending = array();
	if ( empty( $queue ) ) {
		return;
	}
	// Let the visitor's page finish loading before we talk to the endpoint.
	if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		fastcgi_finish_request();
	}
	foreach ( $queue as $q ) {
		send_record( (int) $q['id'] );
	}
}

/**
 * Cron retry (scheduled by an earlier failed attempt).
 *
 * @param string $event    Event.
 * @param int    $id       Ledger record id.
 * @param string $delivery Delivery id (retries scheduled before 1.2.31 only).
 * @param int    $attempt  Attempt number (retries scheduled before 1.2.31 only).
 * @return void
 */
function retry( $event, $id, $delivery = '', $attempt = 0 ) {
	// A retry scheduled by 1.2.30 carries its own delivery id and attempt.
	if ( null === state( $id ) && '' !== (string) $delivery ) {
		save_state(
			(int) $id,
			array(
				'status'   => 'pending',
				'event'    => (string) $event,
				'delivery' => (string) $delivery,
				'attempts' => max( 0, (int) $attempt - 1 ),
				'next_at'  => time(),
			)
		);
	}
	send_record( (int) $id );
}

/**
 * Send every delivery that is due and still pending: a safety net for a
 * request that ended before it could send, or a retry that cron missed.
 *
 * @return int How many were attempted.
 */
function sweep() {
	if ( '' === settings()['url'] ) {
		return 0;
	}
	require_once DINEKIT_DIR . 'includes/ledger.php';
	$ids = get_posts(
		array(
			'post_type'   => array( \DineKit\Ledger\POST_TYPE, OUTBOX ),
			'post_status' => 'publish',
			'numberposts' => 50,
			'fields'      => 'ids',
			'orderby'     => 'ID',
			'order'       => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_key'    => STATUS_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'  => 'pending',
		)
	);
	$n = 0;
	foreach ( $ids as $id ) {
		$st = state( $id );
		if ( $st && (int) ( $st['next_at'] ?? 0 ) <= time() ) {
			send_record( (int) $id );
			++$n;
		}
	}
	if ( count( $ids ) >= 50 && ! wp_next_scheduled( SWEEP_HOOK ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, SWEEP_HOOK );
	}
	return $n;
}

/**
 * Attempt the delivery saved on a ledger record and save the outcome:
 * sent, pending again (with the next try scheduled) or failed for good
 * after the last retry. Failed deliveries can be resent from the settings
 * screen (POST /webhooks/resend).
 *
 * @param int $id Ledger record id.
 * @return bool Delivered.
 */
function send_record( $id ) {
	$st = state( $id );
	if ( ! $st || 'pending' !== $st['status'] ) {
		return false; // Already sent, failed for good, or never queued.
	}
	$attempt = (int) $st['attempts'] + 1;
	$res     = deliver( (string) $st['event'], (int) $id, (string) $st['delivery'], $attempt );
	$wait    = retry_delays();
	$st      = array_merge(
		$st,
		array(
			'attempts'  => $attempt,
			'last_code' => $res['code'],
			'last_at'   => time(),
		)
	);
	if ( $res['ok'] ) {
		$st['status'] = 'sent';
		unset( $st['next_at'] );
	} elseif ( isset( $wait[ $attempt - 1 ] ) ) {
		$st['status']  = 'pending';
		$st['next_at'] = time() + $wait[ $attempt - 1 ];
		wp_schedule_single_event( $st['next_at'], RETRY_HOOK, array( (string) $st['event'], (int) $id ) );
	} else {
		$st['status'] = 'failed';
		unset( $st['next_at'] );
	}
	save_state( $id, $st );
	return $res['ok'];
}

/**
 * Put failed deliveries back in line and send them now (same delivery id, so
 * the receiver can still de-duplicate). Empty $ids = every failed delivery.
 *
 * @param int[] $ids Ledger record ids.
 * @return int How many were delivered.
 */
function resend( $ids = array() ) {
	$ids = $ids ? array_map( 'intval', $ids ) : wp_list_pluck( failed(), 'payment' );
	$ok  = 0;
	foreach ( $ids as $id ) {
		$st = state( $id );
		if ( ! $st || 'failed' !== $st['status'] ) {
			continue;
		}
		$st['status']   = 'pending';
		$st['attempts'] = 0;
		$st['next_at']  = time();
		save_state( $id, $st );
		$ok += send_record( $id ) ? 1 : 0;
	}
	return $ok;
}

/**
 * Deliveries that gave up after every retry, newest first (most recent 50).
 *
 * @return array<int,array<string,mixed>>
 */
function failed() {
	require_once DINEKIT_DIR . 'includes/ledger.php';
	$ids = get_posts(
		array(
			'post_type'   => array( \DineKit\Ledger\POST_TYPE, OUTBOX ),
			'post_status' => 'publish',
			'numberposts' => 50,
			'fields'      => 'ids',
			'orderby'     => 'ID',
			'order'       => 'DESC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_key'    => STATUS_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'  => 'failed',
		)
	);
	$out = array();
	foreach ( $ids as $id ) {
		$st    = state( $id );
		$out[] = array(
			// The record to send again (a payment record, or an outbox record).
			'payment'  => (int) $id,
			// The number to show: the payment record, booking or order.
			'ref'      => OUTBOX === get_post_type( $id ) ? (int) get_post_meta( $id, 'dinekit_out_object', true ) : (int) $id,
			'order'    => (int) get_post_meta( $id, 'dinekit_pay_order_number', true ),
			'event'    => (string) ( $st['event'] ?? '' ),
			'delivery' => (string) ( $st['delivery'] ?? '' ),
			'attempts' => (int) ( $st['attempts'] ?? 0 ),
			'code'     => (int) ( $st['last_code'] ?? 0 ),
			'at'       => ! empty( $st['last_at'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $st['last_at'] ) : '',
		);
	}
	return $out;
}

/**
 * Send one delivery now and log it. Retrying is send_record()'s job.
 *
 * @param string $event    Event name.
 * @param int    $id       Ledger record id (0 for ping).
 * @param string $delivery Delivery id.
 * @param int    $attempt  Attempt number (1 = first try).
 * @return array{ok:bool,code:int}
 */
function deliver( $event, $id, $delivery, $attempt ) {
	$s = settings();
	if ( '' === $s['url'] ) {
		return array(
			'ok'   => false,
			'code' => 0,
		);
	}
	$ref = (int) $id;
	if ( 'ping' === $event ) {
		$data = array( 'message' => 'DineKit test delivery' );
	} elseif ( OUTBOX === get_post_type( $id ) ) {
		$ref  = (int) get_post_meta( $id, 'dinekit_out_object', true );
		$data = outbox_data( (int) $id );
		if ( ! $data ) {
			return array(
				'ok'   => false,
				'code' => 0,
			);
		}
	} else {
		require_once DINEKIT_DIR . 'includes/ledger.php';
		$data = \DineKit\Ledger\get( $id );
		if ( ! $data ) {
			return array(
				'ok'   => false,
				'code' => 0,
			);
		}
	}
	$msg  = build( $event, $data, $delivery, $s['secret'] );
	$send = in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ? 'wp_remote_post' : 'wp_safe_remote_post';
	$res  = $send(
		$s['url'],
		array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => $msg['headers'],
			'body'        => $msg['body'],
		)
	);
	$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
	$ok   = $code >= 200 && $code < 300;
	$wait = retry_delays();
	$next = ( ! $ok && 'ping' !== $event && isset( $wait[ $attempt - 1 ] ) ) ? time() + $wait[ $attempt - 1 ] : 0;
	log_delivery(
		array(
			'delivery' => $delivery,
			'event'    => $event,
			'payment'  => $ref,
			'attempt'  => $attempt,
			'code'     => $code,
			'ok'       => $ok,
			'error'    => is_wp_error( $res ) ? substr( $res->get_error_message(), 0, 160 ) : '',
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'retry_at' => $next ? gmdate( 'Y-m-d\TH:i:s\Z', $next ) : '',
			'gave_up'  => ! $ok && 'ping' !== $event && ! $next,
		)
	);
	return array(
		'ok'   => $ok,
		'code' => $code,
	);
}

/**
 * Keep the most recent deliveries for the settings screen.
 *
 * @param array<string,mixed> $row Row.
 * @return void
 */
function log_delivery( $row ) {
	$log = get_option( LOG_OPTION );
	$log = is_array( $log ) ? $log : array();
	array_unshift( $log, $row );
	update_option( LOG_OPTION, array_slice( $log, 0, LOG_SIZE ), false );
}

/**
 * Recent deliveries, newest first.
 *
 * @return array<int,array<string,mixed>>
 */
function recent() {
	$log = get_option( LOG_OPTION );
	return is_array( $log ) ? array_values( $log ) : array();
}

/**
 * Who may manage webhooks: whoever may change settings.
 *
 * @return bool
 */
function can_manage() {
	require_once DINEKIT_DIR . 'includes/access.php';
	return \DineKit\Access\can( 'settings' );
}

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	register_rest_route(
		'dinekit/v1',
		'/webhooks',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\rest_get',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\rest_save',
				'permission_callback' => __NAMESPACE__ . '\\can_manage',
			),
		)
	);
	register_rest_route(
		'dinekit/v1',
		'/webhooks/resend',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_resend',
			'permission_callback' => __NAMESPACE__ . '\\can_manage',
		)
	);
	register_rest_route(
		'dinekit/v1',
		'/webhooks/test',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_test',
			'permission_callback' => __NAMESPACE__ . '\\can_manage',
		)
	);
}

/**
 * Settings + recent deliveries.
 *
 * @return array<string,mixed>
 */
function payload() {
	return settings() + array(
		'events' => array_values( events() ),
		'groups' => topics(),
		'log'    => recent(),
		'failed' => failed(),
	);
}

/**
 * GET /webhooks.
 *
 * @return \WP_REST_Response
 */
function rest_get() {
	return rest_ensure_response( payload() );
}

/**
 * POST /webhooks. Body: url, regenerate, topics (payments, bookings, orders).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_save( $request ) {
	$body  = (array) $request->get_json_params();
	$body  = $body ? $body : (array) $request->get_params();
	$input = array();
	if ( array_key_exists( 'url', $body ) ) {
		$input['url'] = (string) $body['url'];
	}
	if ( ! empty( $body['regenerate'] ) ) {
		$input['regenerate'] = true;
	}
	if ( array_key_exists( 'topics', $body ) ) {
		$input['topics'] = (array) $body['topics'];
	}
	$saved = save( $input );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	return rest_ensure_response( payload() );
}

/**
 * POST /webhooks/test — send a ping now and report what came back.
 *
 * @return \WP_REST_Response|\WP_Error
 */
function rest_test() {
	if ( '' === settings()['url'] ) {
		return new \WP_Error( 'dinekit_webhook_none', __( 'Add a web address first.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$res = deliver( 'ping', 0, wp_generate_uuid4(), 1 );
	return rest_ensure_response( array( 'ok' => $res['ok'] ) + payload() );
}

/**
 * POST /webhooks/resend — send failed deliveries again. Body: payment (one
 * ledger record id) or nothing for every failed delivery.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_resend( $request ) {
	if ( '' === settings()['url'] ) {
		return new \WP_Error( 'dinekit_webhook_none', __( 'Add a web address first.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$one = (int) $request->get_param( 'payment' );
	$ok  = resend( $one ? array( $one ) : array() );
	return rest_ensure_response( array( 'delivered' => $ok ) + payload() );
}
