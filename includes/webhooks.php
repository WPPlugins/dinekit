<?php
/**
 * Payment webhooks: tell the restaurant's own system about every money event.
 *
 * Off until the restaurant enters a web address. Then every record written to
 * the payment ledger (payment, refund, void, correction) is sent there as a
 * signed JSON POST, straight after the page that caused it has finished. A
 * delivery that fails is tried again later (5 min, 30 min, 2 h, 6 h). Nothing
 * is ever sent anywhere else.
 *
 * Body:
 *   { "id": "<delivery id>", "event": "payment.recorded", "created_at": "<ISO 8601 UTC>",
 *     "site": "<home url>", "data": <the ledger record, as GET /payments/<id> returns it> }
 * Events: payment.recorded, payment.refunded, payment.voided, payment.corrected
 * (and ping, from the Send test button).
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
 * @return array{url:string,secret:string}
 */
function settings() {
	$s = get_option( OPTION );
	$s = is_array( $s ) ? $s : array();
	return array(
		'url'    => (string) ( $s['url'] ?? '' ),
		'secret' => (string) ( $s['secret'] ?? '' ),
	);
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
 * @param array<string,mixed> $input Raw: url, regenerate (bool).
 * @return array{url:string,secret:string}|\WP_Error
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
 * Queue a ledger record for delivery once the current request has finished,
 * so a slow endpoint never slows down the till or the checkout.
 *
 * @param string $event Event name.
 * @param int    $id    Ledger record id.
 * @return void
 */
function queue( $event, $id ) {
	if ( '' === settings()['url'] ) {
		return;
	}
	$queue =& pending();
	if ( empty( $queue ) ) {
		add_action( 'shutdown', __NAMESPACE__ . '\\flush', 1 );
	}
	$queue[] = array(
		'event'    => $event,
		'id'       => $id,
		'delivery' => wp_generate_uuid4(),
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
		deliver( $q['event'], $q['id'], $q['delivery'], 1 );
	}
}

/**
 * Cron retry.
 *
 * @param string $event    Event.
 * @param int    $id       Ledger record id.
 * @param string $delivery Delivery id.
 * @param int    $attempt  Attempt number.
 * @return void
 */
function retry( $event, $id, $delivery, $attempt ) {
	deliver( (string) $event, (int) $id, (string) $delivery, (int) $attempt );
}

/**
 * Send one delivery now, log it, and schedule a retry when it fails.
 *
 * @param string $event    Event name.
 * @param int    $id       Ledger record id (0 for ping).
 * @param string $delivery Delivery id.
 * @param int    $attempt  Attempt number (1 = first try).
 * @return bool Delivered (2xx).
 */
function deliver( $event, $id, $delivery, $attempt ) {
	$s = settings();
	if ( '' === $s['url'] ) {
		return false;
	}
	if ( 'ping' === $event ) {
		$data = array( 'message' => 'DineKit test delivery' );
	} else {
		require_once DINEKIT_DIR . 'includes/ledger.php';
		$data = \DineKit\Ledger\get( $id );
		if ( ! $data ) {
			return false;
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
	$next = 0;
	$wait = retry_delays();
	if ( ! $ok && 'ping' !== $event && isset( $wait[ $attempt - 1 ] ) ) {
		$next = time() + $wait[ $attempt - 1 ];
		wp_schedule_single_event( $next, RETRY_HOOK, array( $event, $id, $delivery, $attempt + 1 ) );
	}
	log_delivery(
		array(
			'delivery' => $delivery,
			'event'    => $event,
			'payment'  => $id,
			'attempt'  => $attempt,
			'code'     => $code,
			'ok'       => $ok,
			'error'    => is_wp_error( $res ) ? substr( $res->get_error_message(), 0, 160 ) : '',
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'retry_at' => $next ? gmdate( 'Y-m-d\TH:i:s\Z', $next ) : '',
		)
	);
	return $ok;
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
		'log'    => recent(),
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
 * POST /webhooks. Body: url, regenerate.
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
	$ok = deliver( 'ping', 0, wp_generate_uuid4(), 1 );
	return rest_ensure_response( array( 'ok' => $ok ) + payload() );
}
