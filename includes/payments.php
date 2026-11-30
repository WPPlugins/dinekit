<?php
/**
 * Payments — Stripe PaymentIntents (on-site, no redirect) + a signature-verified
 * webhook. Uses the merchant's own keys via the REST API (no bundled SDK); card
 * data never touches this server (PCI SAQ-A). Fulfilment is driven by the
 * webhook, not the client return.
 *
 * @package DineKit
 */

namespace DineKit\Payments;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boot the module.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Currencies Stripe charges in whole units (no minor unit / "pence").
 *
 * @return string[] Upper-case ISO 4217 codes.
 */
function zero_decimal_currencies() {
	return array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );
}

/**
 * The currency every PaymentIntent is created in.
 *
 * The Stripe account being charged is the only source that cannot disagree
 * with itself, so its `default_currency` wins (cached per key for a day). If
 * Stripe cannot be reached we fall back to the venue's country / symbol from
 * Settings. If neither resolves we refuse rather than guess: a wrong currency
 * is a real overcharge, not a cosmetic slip.
 *
 * @return string|\WP_Error Lower-case ISO 4217 code, or WP_Error.
 */
function charge_currency() {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	require_once DINEKIT_DIR . 'includes/settings.php';
	require_once DINEKIT_DIR . 'includes/localisation.php';

	$code = '';
	$sk   = \DineKit\Integrations\active_secret();
	if ( '' !== $sk ) {
		$key    = 'dinekit_stripe_currency_' . md5( $sk );
		$cached = get_transient( $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			$code = $cached;
		} else {
			$account = \DineKit\Integrations\stripe_request( 'GET', 'account' );
			if ( ! is_wp_error( $account ) && 200 === $account['code'] && ! empty( $account['json']['default_currency'] ) ) {
				$code = strtolower( sanitize_key( (string) $account['json']['default_currency'] ) );
				set_transient( $key, $code, DAY_IN_SECONDS );
			}
		}
	}

	if ( '' === $code ) {
		$settings = \DineKit\Settings\get();
		$code     = strtolower( \DineKit\L10n\currency_code( (string) $settings['country'], (string) $settings['currency'] ) );
	}

	/**
	 * Filter the currency DineKit charges in (lower-case ISO 4217).
	 *
	 * @param string $code Resolved code, or '' when nothing resolved.
	 */
	$code = strtolower( sanitize_key( (string) apply_filters( 'dinekit_charge_currency', $code ) ) );

	if ( 3 !== strlen( $code ) ) {
		return new \WP_Error(
			'dinekit_pay_currency',
			__( 'Card payments are not set up for this venue’s currency yet. Please pay in person, or ask the restaurant to set its Country in DineKit settings.', 'dinekit' ),
			array( 'status' => 400 )
		);
	}
	return $code;
}

/**
 * Convert a major-unit amount (e.g. 12.99) into what Stripe expects for the
 * currency: minor units for most (1299), whole units for zero-decimal ones.
 *
 * @param float  $amount   Amount in major units.
 * @param string $currency ISO 4217 code (any case).
 * @return int
 */
function minor_units( $amount, $currency ) {
	$whole = in_array( strtoupper( (string) $currency ), zero_decimal_currencies(), true );
	return (int) round( (float) $amount * ( $whole ? 1 : 100 ) );
}

/**
 * Whether a payment with this reference is already on an order's bill (or on
 * the bill it was merged into).
 *
 * @param int    $order_id Order id; updated to the bill that holds payments.
 * @param string $ref      Payment reference (Stripe PaymentIntent id).
 * @return bool
 */
function tender_recorded( &$order_id, $ref ) {
	$merged = (int) get_post_meta( $order_id, 'dinekit_order_merged_into', true );
	if ( $merged ) {
		$order_id = $merged;
	}
	if ( '' === $ref ) {
		return false;
	}
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	foreach ( is_array( $tenders ) ? $tenders : array() as $t ) {
		if ( isset( $t['ref'] ) && $t['ref'] === $ref ) {
			return true;
		}
	}
	return false;
}

/**
 * The reverse of minor_units(): what the customer sees for a Stripe amount.
 *
 * @param int    $units    Stripe amount.
 * @param string $currency ISO 4217 code (any case).
 * @return float
 */
function display_amount( $units, $currency ) {
	$whole = in_array( strtoupper( (string) $currency ), zero_decimal_currencies(), true );
	return $whole ? (float) $units : (float) $units / 100;
}

/**
 * Build the PaymentIntent parameters for a charge, in the resolved currency,
 * and let site code adjust them before they reach Stripe.
 *
 * @param float               $amount  Amount in major units.
 * @param array<string,mixed> $extra   Intent fields beyond amount/currency.
 * @param string              $context 'order' | 'deposit' | 'table' | 'terminal'.
 * @param int                 $post_id The order or booking being charged.
 * @return array<string,mixed>|\WP_Error
 */
function intent_params( $amount, $extra, $context, $post_id ) {
	$currency = charge_currency();
	if ( is_wp_error( $currency ) ) {
		return $currency;
	}
	$params = array_merge(
		array(
			'amount'   => minor_units( $amount, $currency ),
			'currency' => $currency,
		),
		$extra
	);

	/**
	 * Filter the parameters sent to Stripe when creating a PaymentIntent.
	 *
	 * @param array<string,mixed> $params  Form fields for POST /v1/payment_intents.
	 * @param string              $context 'order' | 'deposit' | 'table' | 'terminal'.
	 * @param int                 $post_id The order or booking being charged.
	 */
	$params = apply_filters( 'dinekit_payment_intent_params', $params, $context, $post_id );
	if ( ! is_array( $params ) || empty( $params['currency'] ) || (int) $params['amount'] < 1 ) {
		return new \WP_Error( 'dinekit_pay_amount', __( 'This order has no payable total.', 'dinekit' ), array( 'status' => 400 ) );
	}
	return $params;
}

/**
 * POST to the Stripe API with the merchant's secret key (form-encoded).
 *
 * @param string              $path            Endpoint path, e.g. 'payment_intents'.
 * @param array<string,mixed> $body            Form fields (supports one nested level via bracket keys).
 * @param string              $idempotency_key Optional Stripe Idempotency-Key.
 * @return array<string,mixed>|\WP_Error Decoded JSON, or WP_Error.
 */
function stripe_post( $path, $body, $idempotency_key = '' ) {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$sk = \DineKit\Integrations\active_secret();
	if ( '' === $sk ) {
		return new \WP_Error( 'dinekit_pay_nokey', __( 'Stripe is not connected.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$headers = array(
		'Authorization' => 'Bearer ' . $sk,
		'Content-Type'  => 'application/x-www-form-urlencoded',
	);
	// Stripe answers a repeated key with the first result instead of acting
	// twice, so a retry after a lost reply can never refund twice.
	if ( '' !== $idempotency_key ) {
		$headers['Idempotency-Key'] = $idempotency_key;
	}
	$res = wp_remote_post(
		'https://api.stripe.com/v1/' . $path,
		array(
			'headers' => $headers,
			'timeout' => 20,
			'body'    => $body,
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( (int) wp_remote_retrieve_response_code( $res ) >= 300 ) {
		$msg = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : __( 'Payment could not be started.', 'dinekit' );
		return new \WP_Error( 'dinekit_pay_api', $msg, array( 'status' => 402 ) );
	}
	return is_array( $json ) ? $json : array();
}

/**
 * GET from the Stripe API with the merchant's secret key.
 *
 * @param string $path Endpoint path, e.g. 'payment_intents/pi_123'.
 * @return array<string,mixed>|\WP_Error Decoded JSON, or WP_Error.
 */
function stripe_get( $path ) {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$sk = \DineKit\Integrations\active_secret();
	if ( '' === $sk ) {
		return new \WP_Error( 'dinekit_pay_nokey', __( 'Stripe is not connected.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$res = wp_remote_get(
		'https://api.stripe.com/v1/' . $path,
		array(
			'headers' => array( 'Authorization' => 'Bearer ' . $sk ),
			'timeout' => 20,
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( (int) wp_remote_retrieve_response_code( $res ) >= 300 ) {
		$msg = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : __( 'Payment could not be started.', 'dinekit' );
		return new \WP_Error( 'dinekit_pay_api', $msg, array( 'status' => 402 ) );
	}
	return is_array( $json ) ? $json : array();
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
		'/payments/intent',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\create_intent',
			'permission_callback' => '__return_true',
		)
	);
	register_rest_route(
		$ns,
		'/stripe-webhook',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\handle_webhook',
			'permission_callback' => '__return_true', // Authenticated by Stripe signature, not WP.
		)
	);
}

/**
 * POST /payments/intent — one entry point for both payable surfaces. Dispatches
 * on the params: `booking` → a table deposit, otherwise `order` → an online
 * order. Either way the amount is computed server-side, never trusted from the
 * client.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function create_intent( $request ) {
	if ( absint( $request->get_param( 'booking' ) ) > 0 ) {
		return create_booking_intent( $request );
	}
	return create_order_intent( $request );
}

/**
 * The deposit due for a booking, in the smallest currency unit (pence), or 0 if
 * no deposit applies. Computed from the deposit rule × the party size.
 *
 * @param int $booking_id Booking post id.
 * @return int
 */
function booking_deposit_pence( $booking_id ) {
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	$party = (int) get_post_meta( $booking_id, 'dinekit_party', true );
	if ( ! \DineKit\Bookings\Settings\needs_deposit( $party ) ) {
		return 0;
	}
	$per = (int) \DineKit\Bookings\Settings\get()['deposit_amount']; // Whole units per guest.
	return max( 0, $per * 100 * $party );
}

/**
 * Start a PaymentIntent for a booking deposit. Amount is derived from the
 * deposit rule and the stored party size, never the client.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function create_booking_intent( $request ) {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$booking_id = absint( $request->get_param( 'booking' ) );
	if ( ! $booking_id || 'dinekit_booking' !== get_post_type( $booking_id ) ) {
		return new \WP_Error( 'dinekit_pay_booking', __( 'Booking not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$pence = booking_deposit_pence( $booking_id );
	if ( $pence < 1 ) {
		return new \WP_Error( 'dinekit_pay_nodep', __( 'No deposit is required for this booking.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( '1' === (string) get_post_meta( $booking_id, 'dinekit_deposit_paid', true ) ) {
		return new \WP_Error( 'dinekit_pay_paid', __( 'This deposit has already been paid.', 'dinekit' ), array( 'status' => 409 ) );
	}

	$params = intent_params(
		$pence / 100,
		array(
			'automatic_payment_methods[enabled]' => 'true',
			'metadata[booking_id]'               => (string) $booking_id,
			'metadata[kind]'                     => 'deposit',
			'metadata[site]'                     => home_url(),
		),
		'deposit',
		$booking_id
	);
	if ( is_wp_error( $params ) ) {
		return $params;
	}
	$intent = stripe_post( 'payment_intents', $params );
	if ( is_wp_error( $intent ) ) {
		return $intent;
	}

	update_post_meta( $booking_id, 'dinekit_deposit_pi', sanitize_text_field( (string) ( $intent['id'] ?? '' ) ) );
	update_post_meta( $booking_id, 'dinekit_deposit_amount', $pence );

	return rest_ensure_response(
		array(
			'clientSecret'   => (string) ( $intent['client_secret'] ?? '' ),
			'publishableKey' => \DineKit\Integrations\active_publishable(),
			'amount'         => (int) $params['amount'],
			'currency'       => (string) $params['currency'],
			'displayAmount'  => display_amount( (int) $params['amount'], (string) $params['currency'] ),
		)
	);
}

/**
 * POST /payments/intent — start a PaymentIntent for an existing online order.
 * The amount is recomputed from the stored order total server-side (never
 * trusted from the client).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function create_order_intent( $request ) {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$order_id = absint( $request->get_param( 'order' ) );
	if ( ! $order_id || 'dinekit_order' !== get_post_type( $order_id ) ) {
		return new \WP_Error( 'dinekit_pay_order', __( 'Order not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	// An order placed since 1.2.40 is paid with its own key, so nobody else can
	// start a payment on it.
	$own_key = (string) get_post_meta( $order_id, 'dinekit_order_pay_key', true );
	if ( '' !== $own_key && ! hash_equals( $own_key, (string) $request->get_param( 'key' ) ) ) {
		return new \WP_Error( 'dinekit_pay_order', __( 'This checkout has ended. Please start a new order.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$state = (string) get_post_meta( $order_id, 'dinekit_order_payment', true );
	if ( in_array( $state, array( 'paid', 'authorized', 'on_collection', 'expired', 'refunded', 'part_refunded' ), true ) || 'cancelled' === (string) get_post_meta( $order_id, 'dinekit_order_status', true ) ) {
		return new \WP_Error( 'dinekit_pay_done', __( 'This order no longer needs paying here.', 'dinekit' ), array( 'status' => 409 ) );
	}
	require_once DINEKIT_DIR . 'includes/tax.php';
	// Food + any delivery fee, plus tax when it is added on top of the prices,
	// plus any tip the guest chose, less loyalty points spent: the order's own
	// grand total, the same figure staff see.
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$total = \DineKit\Ordering\grand_total( $order_id );
	if ( $total <= 0 ) {
		return new \WP_Error( 'dinekit_pay_amount', __( 'This order has no payable total.', 'dinekit' ), array( 'status' => 400 ) );
	}

	// Receive-and-hold: authorize only (hold the card) and capture when the
	// restaurant accepts. Auto-accept: charge immediately.
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	// A table order is sent to the kitchen, never accepted, so a hold on it would
	// never be captured: it is always charged straight away.
	$is_table = 'dine_in' === (string) get_post_meta( $order_id, 'dinekit_order_channel', true );
	$hold     = ! $is_table && empty( \DineKit\Ordering\get_settings()['auto_accept'] );
	$extra    = array(
		'automatic_payment_methods[enabled]' => 'true',
		'metadata[order_id]'                 => (string) $order_id,
		'metadata[site]'                     => home_url(),
	);
	if ( $hold ) {
		$extra['capture_method'] = 'manual';
	}
	$params = intent_params( $total, $extra, 'order', $order_id );
	if ( is_wp_error( $params ) ) {
		return $params;
	}

	// A retry (declined card, refresh) uses the same payment, never a second
	// one, so the guest cannot be charged twice for one order.
	$intent = null;
	$old_pi = (string) get_post_meta( $order_id, 'dinekit_order_pi', true );
	if ( '' !== $old_pi ) {
		$old = stripe_get( 'payment_intents/' . rawurlencode( $old_pi ) );
		if ( ! is_wp_error( $old ) ) {
			$st = (string) ( $old['status'] ?? '' );
			if ( in_array( $st, array( 'succeeded', 'requires_capture', 'processing' ), true ) ) {
				return new \WP_Error( 'dinekit_pay_done', __( 'This order is already paid.', 'dinekit' ), array( 'status' => 409 ) );
			}
			if ( in_array( $st, array( 'requires_payment_method', 'requires_confirmation', 'requires_action' ), true ) && (int) ( $old['amount'] ?? 0 ) === (int) $params['amount'] ) {
				$intent = $old;
			}
		}
	}
	if ( null === $intent ) {
		$intent = stripe_post( 'payment_intents', $params );
	}
	if ( is_wp_error( $intent ) ) {
		return $intent;
	}

	update_post_meta( $order_id, 'dinekit_order_pi', sanitize_text_field( (string) ( $intent['id'] ?? '' ) ) );

	return rest_ensure_response(
		array(
			'clientSecret'   => (string) ( $intent['client_secret'] ?? '' ),
			'publishableKey' => \DineKit\Integrations\active_publishable(),
			'amount'         => (int) $params['amount'],
			'currency'       => (string) $params['currency'],
			'displayAmount'  => display_amount( (int) $params['amount'], (string) $params['currency'] ),
			'hold'           => $hold,
		)
	);
}

/**
 * Verify a Stripe webhook signature (t=…,v1=… scheme, HMAC-SHA256 over "t.payload").
 *
 * @param string $payload    Raw request body.
 * @param string $sig_header The Stripe-Signature header.
 * @param string $secret     The endpoint signing secret (whsec_…).
 * @return bool
 */
function verify_signature( $payload, $sig_header, $secret ) {
	if ( '' === $secret || '' === $sig_header ) {
		return false;
	}
	$ts = '';
	$v1 = '';
	foreach ( explode( ',', $sig_header ) as $part ) {
		$kv = explode( '=', trim( $part ), 2 );
		if ( 2 !== count( $kv ) ) {
			continue;
		}
		if ( 't' === $kv[0] ) {
			$ts = $kv[1];
		} elseif ( 'v1' === $kv[0] ) {
			$v1 = $kv[1];
		}
	}
	if ( '' === $ts || '' === $v1 ) {
		return false;
	}
	$expected = hash_hmac( 'sha256', $ts . '.' . $payload, $secret );
	return hash_equals( $expected, $v1 );
}

/**
 * POST /stripe-webhook — fulfil on payment_intent.succeeded. Idempotent.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function handle_webhook( $request ) {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$payload = $request->get_body();
	$sig     = (string) $request->get_header( 'stripe_signature' );
	$secret  = \DineKit\Integrations\active_webhook_secret();

	if ( ! verify_signature( $payload, $sig, $secret ) ) {
		return new \WP_Error( 'dinekit_wh_sig', __( 'Invalid signature.', 'dinekit' ), array( 'status' => 400 ) );
	}

	$event = json_decode( $payload, true );
	$id    = isset( $event['id'] ) ? sanitize_text_field( (string) $event['id'] ) : '';
	$type  = isset( $event['type'] ) ? (string) $event['type'] : '';

	// Idempotency — never process the same event twice.
	$processed = (array) get_option( 'dinekit_stripe_events', array() );
	if ( '' !== $id && isset( $processed[ $id ] ) ) {
		return rest_ensure_response(
			array(
				'ok'  => true,
				'dup' => true,
			)
		);
	}

	$meta       = isset( $event['data']['object']['metadata'] ) && is_array( $event['data']['object']['metadata'] ) ? $event['data']['object']['metadata'] : array();
	$order_id   = isset( $meta['order_id'] ) ? absint( $meta['order_id'] ) : 0;
	$booking_id = isset( $meta['booking_id'] ) ? absint( $meta['booking_id'] ) : 0;

	// A held (manual-capture) card fires amount_capturable_updated on authorize,
	// before it's captured — reflect that as "authorized" so the board shows it.
	if ( 'payment_intent.amount_capturable_updated' === $type && $order_id && 'dinekit_order' === get_post_type( $order_id ) ) {
		if ( 'paid' !== (string) get_post_meta( $order_id, 'dinekit_order_payment', true ) ) {
			update_post_meta( $order_id, 'dinekit_order_payment', 'authorized' );
		}
	}

	if ( 'payment_intent.succeeded' === $type ) {
		if ( $order_id && 'dinekit_order' === get_post_type( $order_id ) ) {
			if ( ! empty( $meta['pos_pay'] ) ) {
				// Pay-by-QR against a POS tab: record a card tender + auto-close.
				$obj = $event['data']['object'];
				$got = isset( $obj['amount_received'] ) ? (int) $obj['amount_received'] : (int) ( $obj['amount'] ?? 0 );
				require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
				// A tip the guest added on the Pay by QR page goes on the bill now
				// that it is paid (once, however often Stripe sends this event).
				$tip_add = round( (float) ( $meta['dk_tip_add'] ?? 0 ), 2 );
				if ( $tip_add > 0 && ! tender_recorded( $order_id, sanitize_text_field( (string) ( $obj['id'] ?? '' ) ) ) ) {
					update_post_meta( $order_id, 'dinekit_order_tip', number_format( (float) get_post_meta( $order_id, 'dinekit_order_tip', true ) + $tip_add, 2, '.', '' ) );
					/* translators: %s: tip amount. */
					\DineKit\Ordering\log_event( $order_id, sprintf( __( 'Guest added a tip of %s when paying by QR', 'dinekit' ), number_format( $tip_add, 2 ) ) );
				}
				\DineKit\Ordering\add_tender(
					$order_id,
					'card',
					display_amount( $got, (string) ( $obj['currency'] ?? '' ) ),
					'qr',
					sanitize_text_field( (string) ( $obj['id'] ?? '' ) ),
					'',
					null,
					0.0,
					array(
						'lines' => '' !== (string) ( $meta['dk_lines'] ?? '' ) ? explode( ',', (string) $meta['dk_lines'] ) : array(),
						'tip'   => (float) ( $meta['dk_tip'] ?? 0 ),
					)
				);
			} else {
				update_post_meta( $order_id, 'dinekit_order_payment', 'paid' );
				// Upfront card payment (online, table QR). A held card is recorded
				// when it is captured; capture_payment() and this event share the
				// PaymentIntent ID, so the ledger keeps one record either way.
				$obj = $event['data']['object'];
				$got = isset( $obj['amount_received'] ) ? (int) $obj['amount_received'] : (int) ( $obj['amount'] ?? 0 );
				require_once DINEKIT_DIR . 'includes/ledger.php';
				\DineKit\Ledger\record(
					array(
						'order'        => $order_id,
						'kind'         => 'payment',
						'method'       => 'card',
						'amount'       => display_amount( $got, (string) ( $obj['currency'] ?? '' ) ),
						'via'          => 'online',
						'currency'     => (string) ( $obj['currency'] ?? '' ),
						'provider_ref' => sanitize_text_field( (string) ( $obj['id'] ?? '' ) ),
					)
				);
				// A table order paid upfront goes to the kitchen now the money is in.
				if ( 'dine_in' === (string) get_post_meta( $order_id, 'dinekit_order_channel', true ) ) {
					require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
					\DineKit\Ordering\fire_unfired( $order_id, '', 'qr' );
				}
			}
		}
		if ( $booking_id && 'dinekit_booking' === get_post_type( $booking_id ) ) {
			update_post_meta( $booking_id, 'dinekit_deposit_paid', 1 );
			require_once DINEKIT_DIR . 'includes/bookings/register.php';
			\DineKit\Bookings\log_event( $booking_id, __( 'Deposit paid', 'dinekit' ) );
			// A paid deposit secures the table — promote a pending request to confirmed.
			if ( 'pending' === (string) get_post_meta( $booking_id, 'dinekit_status', true ) ) {
				update_post_meta( $booking_id, 'dinekit_status', 'confirmed' );
			}
		}
	}

	// The card went through (held or charged): the order now shows on the
	// screens, and its emails and kitchen ticket go out. Once per order.
	if ( in_array( $type, array( 'payment_intent.amount_capturable_updated', 'payment_intent.succeeded' ), true ) && $order_id && 'dinekit_order' === get_post_type( $order_id ) && empty( $meta['pos_pay'] ) ) {
		require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
		delete_post_meta( $order_id, 'dinekit_order_pay_key' );
		\DineKit\Ordering\release_new_order( $order_id );
	}

	if ( '' !== $id ) {
		$processed[ $id ] = time();
		if ( count( $processed ) > 500 ) {
			$processed = array_slice( $processed, -500, null, true );
		}
		update_option( 'dinekit_stripe_events', $processed, false );
	}

	return rest_ensure_response( array( 'ok' => true ) );
}
