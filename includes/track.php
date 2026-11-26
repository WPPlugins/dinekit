<?php
/**
 * After the order: when it will be ready, and a page where the guest can
 * follow it.
 *
 * Every online order gets a private link (an unguessable token, like the
 * pay-by-QR link). The page behind it shows the order number, where the order
 * has got to (received, being prepared, ready, done) and the time it should
 * be ready. It refreshes itself. It shows no name, address or items.
 *
 * The ready time is set when the restaurant accepts the order: by default
 * now + the prep time (or the time the guest chose), or the minutes staff
 * pick. Staff can move it later ("+10 min"); the guest is told by email.
 *
 * @package DineKit
 */

namespace DineKit\Track;

defined( 'ABSPATH' ) || exit;

const TOKEN_META = 'dinekit_order_track_token';
const READY_META = 'dinekit_order_ready_at';

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	add_action( 'template_redirect', __NAMESPACE__ . '\\maybe_render_page' );
}

/**
 * The order's follow-my-order token (made on first use).
 *
 * @param int $order_id Order id.
 * @return string
 */
function ensure_token( $order_id ) {
	$token = (string) get_post_meta( $order_id, TOKEN_META, true );
	if ( '' === $token ) {
		$token = wp_generate_password( 24, false );
		update_post_meta( $order_id, TOKEN_META, $token );
	}
	return $token;
}

/**
 * The address of the page where the guest follows this order.
 *
 * @param int $order_id Order id.
 * @return string
 */
function url( $order_id ) {
	return add_query_arg( 'dinekit_track', ensure_token( (int) $order_id ), home_url( '/' ) );
}

/**
 * Find an order by its token.
 *
 * @param string $token Token.
 * @return int 0 when there is none.
 */
function order_by_token( $token ) {
	$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
	if ( strlen( $token ) < 16 ) {
		return 0;
	}
	$posts = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_key'       => TOKEN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	return $posts ? (int) $posts[0] : 0;
}

/**
 * When the order should be ready (unix time), or 0 when nobody has said yet.
 *
 * @param int $order_id Order id.
 * @return int
 */
function ready_ts( $order_id ) {
	return (int) get_post_meta( (int) $order_id, READY_META, true );
}

/**
 * The ready time the restaurant's own settings give this order: the time the
 * guest chose, or now + the prep time (delivery: the delivery estimate).
 *
 * @param int $order_id Order id.
 * @return int Unix time.
 */
function default_ready_ts( $order_id ) {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$s    = \DineKit\Ordering\get_settings();
	$when = (string) get_post_meta( $order_id, 'dinekit_order_when', true );
	$date = (string) get_post_meta( $order_id, 'dinekit_order_when_date', true );
	if ( preg_match( '/^\d{1,2}:\d{2}$/', $when ) ) {
		$day = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : wp_date( 'Y-m-d' );
		$at  = date_create_immutable( $day . ' ' . $when, wp_timezone() );
		if ( $at ) {
			return max( time(), $at->getTimestamp() );
		}
	}
	$mins = 'delivery' === get_post_meta( $order_id, 'dinekit_order_fulfilment', true ) ? (int) $s['delivery_mins'] : (int) $s['prep_mins'];
	return time() + max( 0, $mins ) * MINUTE_IN_SECONDS;
}

/**
 * Set the ready time.
 *
 * @param int $order_id Order id.
 * @param int $ts       Unix time.
 * @return int The time saved.
 */
function set_ready( $order_id, $ts ) {
	// To the whole minute, and never in the past by more than a moment.
	$ts = (int) ( floor( max( (int) $ts, time() ) / 60 ) * 60 );
	update_post_meta( (int) $order_id, READY_META, $ts );
	return $ts;
}

/**
 * The ready time as the guest reads it ("19:45", or "Sat 22 Nov, 19:45" when
 * it is not today). '' when not set.
 *
 * @param int $order_id Order id.
 * @return string
 */
function ready_label( $order_id ) {
	$ts = ready_ts( $order_id );
	if ( ! $ts ) {
		return '';
	}
	$time = wp_date( (string) get_option( 'time_format' ), $ts );
	if ( wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d' ) ) {
		return (string) $time;
	}
	return wp_date( 'D j M', $ts ) . ', ' . $time;
}

/**
 * Where an order has got to, in the four steps the guest sees.
 *
 * @param int $order_id Order id.
 * @return string awaiting_payment | received | preparing | ready | done | cancelled
 */
function stage( $order_id ) {
	$status  = (string) get_post_meta( $order_id, 'dinekit_order_status', true );
	$payment = (string) get_post_meta( $order_id, 'dinekit_order_payment', true );
	if ( 'cancelled' === $status ) {
		return 'cancelled';
	}
	if ( in_array( $status, array( 'completed', 'served' ), true ) ) {
		return 'done';
	}
	if ( 'ready' === $status ) {
		return 'ready';
	}
	if ( 'pending' === $payment ) {
		return 'awaiting_payment';
	}
	if ( 'new' === $status ) {
		return 'received';
	}
	return 'preparing';
}

/**
 * What the follow-my-order page shows. No name, contact details or items.
 *
 * @param int $order_id Order id.
 * @return array<string,mixed>
 */
function payload( $order_id ) {
	$stage    = stage( $order_id );
	$delivery = 'delivery' === get_post_meta( $order_id, 'dinekit_order_fulfilment', true );
	$ready    = ready_label( $order_id );
	$messages = array(
		'awaiting_payment' => __( 'We are waiting for your payment to go through.', 'dinekit' ),
		'received'         => __( 'We have your order. The restaurant is checking it now.', 'dinekit' ),
		'preparing'        => __( 'The restaurant has accepted your order and is preparing it.', 'dinekit' ),
		'ready'            => $delivery ? __( 'Your order is ready and will be on its way to you.', 'dinekit' ) : __( 'Your order is ready to collect.', 'dinekit' ),
		'done'             => $delivery ? __( 'Your order has been handed over. Enjoy!', 'dinekit' ) : __( 'Your order has been collected. Enjoy!', 'dinekit' ),
		'cancelled'        => __( 'This order was cancelled. If you paid by card, the payment is refunded.', 'dinekit' ),
	);
	return array(
		'number'     => (int) get_post_meta( $order_id, 'dinekit_order_number', true ),
		'stage'      => $stage,
		'message'    => $messages[ $stage ],
		'fulfilment' => $delivery ? 'delivery' : 'collection',
		// Shown only while it still matters.
		'readyAt'    => in_array( $stage, array( 'preparing', 'received' ), true ) ? $ready : '',
		'final'      => in_array( $stage, array( 'done', 'cancelled' ), true ),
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
		'/track/(?P<token>[A-Za-z0-9]{16,40})',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\rest_status',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * GET /track/<token>: where the order has got to.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_status( $request ) {
	$id = order_by_token( (string) $request['token'] );
	if ( ! $id ) {
		return new \WP_Error( 'dinekit_track_none', __( 'We could not find that order.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$res = rest_ensure_response( payload( $id ) );
	$res->header( 'Cache-Control', 'no-store' );
	return $res;
}

/**
 * The follow-my-order page (?dinekit_track=<token>).
 *
 * @return void
 */
function maybe_render_page() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only page keyed by an unguessable token.
	$token = isset( $_GET['dinekit_track'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['dinekit_track'] ) ) ) : '';
	if ( '' === $token ) {
		return;
	}
	$id    = order_by_token( $token );
	$data  = $id ? payload( $id ) : null;
	$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$steps = array(
		'received'  => __( 'Received', 'dinekit' ),
		'preparing' => __( 'Being prepared', 'dinekit' ),
		'ready'     => __( 'Ready', 'dinekit' ),
		'done'      => $data && 'delivery' === $data['fulfilment'] ? __( 'Handed over', 'dinekit' ) : __( 'Collected', 'dinekit' ),
	);
	require_once DINEKIT_DIR . 'includes/settings.php';
	$accent = sanitize_hex_color( (string) ( \DineKit\Settings\get()['accent'] ?? '' ) );
	$accent = $accent ? $accent : '#4f46e5';
	$cfg    = wp_json_encode(
		array(
			'url'   => $id ? esc_url_raw( rest_url( 'dinekit/v1/track/' . $token ) ) : '',
			'data'  => $data,
			'steps' => array_keys( $steps ),
			/* translators: %s: a time, e.g. 19:45. */
			'ready' => __( 'Ready at about %s', 'dinekit' ),
		)
	);

	nocache_headers();
	status_header( $id ? 200 : 404 );
	header( 'Content-Type: text/html; charset=utf-8' );
	// Standalone page: it exits before wp_head/wp_footer, so its small style
	// and script are output inline rather than enqueued.
	// phpcs:disable WordPress.WP.EnqueuedResources
	?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( sprintf( /* translators: %s: site name. */ __( 'Your order · %s', 'dinekit' ), $site ) ); ?></title>
	<style>
		:root { --a: <?php echo esc_html( $accent ); ?>; }
		* { box-sizing: border-box; }
		body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f6f7f9; color: #111827; }
		.dinekit-track { max-width: 460px; margin: 0 auto; padding: 28px 18px 40px; }
		.dinekit-track__site { font-size: 14px; font-weight: 600; color: #6b7280; margin: 0 0 14px; text-align: center; }
		.dinekit-track__card { background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; padding: 24px 22px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06); }
		.dinekit-track__num { font-size: 13px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: #6b7280; margin: 0 0 6px; }
		.dinekit-track__state { font-size: 26px; font-weight: 800; letter-spacing: -0.02em; margin: 0 0 8px; }
		.dinekit-track__msg { font-size: 15px; line-height: 1.5; color: #374151; margin: 0; }
		.dinekit-track__ready { display: inline-block; margin: 14px 0 0; padding: 8px 14px; border-radius: 999px; background: #eef2ff; background: color-mix(in srgb, var(--a) 10%, #fff); color: var(--a); font-weight: 700; font-size: 15px; }
		.dinekit-track__ready[hidden] { display: none; }
		.dinekit-track__steps { list-style: none; margin: 22px 0 0; padding: 0; }
		.dinekit-track__steps li { position: relative; padding: 0 0 18px 34px; font-size: 15px; color: #9ca3af; font-weight: 600; }
		.dinekit-track__steps li:last-child { padding-bottom: 0; }
		.dinekit-track__steps li::before { content: ""; position: absolute; left: 4px; top: 2px; width: 16px; height: 16px; border-radius: 50%; border: 2px solid #d1d5db; background: #fff; }
		.dinekit-track__steps li::after { content: ""; position: absolute; left: 11px; top: 22px; bottom: 0; width: 2px; background: #e5e7eb; }
		.dinekit-track__steps li:last-child::after { display: none; }
		.dinekit-track__steps li.is-done { color: #374151; }
		.dinekit-track__steps li.is-done::before { background: var(--a); border-color: var(--a); }
		.dinekit-track__steps li.is-done::after { background: var(--a); }
		.dinekit-track__steps li.is-now { color: #111827; }
		.dinekit-track__steps li.is-now::before { border-color: var(--a); box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.16); box-shadow: 0 0 0 4px color-mix(in srgb, var(--a) 18%, transparent); }
		.dinekit-track--cancelled .dinekit-track__steps { display: none; }
		.dinekit-track__foot { font-size: 12.5px; color: #9ca3af; text-align: center; margin: 16px 0 0; }
	</style>
</head>
<body>
	<main class="dinekit-track<?php echo $data && 'cancelled' === $data['stage'] ? ' dinekit-track--cancelled' : ''; ?>" data-dk="track">
		<p class="dinekit-track__site"><?php echo esc_html( $site ); ?></p>
		<div class="dinekit-track__card">
			<?php if ( ! $data ) : ?>
				<p class="dinekit-track__state"><?php esc_html_e( 'Order not found', 'dinekit' ); ?></p>
				<p class="dinekit-track__msg"><?php esc_html_e( 'This link does not match an order. Please check the link in your email, or contact the restaurant.', 'dinekit' ); ?></p>
			<?php else : ?>
				<p class="dinekit-track__num">
					<?php
					/* translators: %s: the order number. */
					echo esc_html( sprintf( __( 'Order #%s', 'dinekit' ), $data['number'] ) );
					?>
				</p>
				<p class="dinekit-track__state" data-dk="track-state" aria-live="polite">
					<?php
					$headings = array(
						'awaiting_payment' => __( 'Waiting for payment', 'dinekit' ),
						'received'         => __( 'Order received', 'dinekit' ),
						'preparing'        => __( 'Being prepared', 'dinekit' ),
						'ready'            => __( 'Ready', 'dinekit' ),
						'done'             => __( 'All done', 'dinekit' ),
						'cancelled'        => __( 'Cancelled', 'dinekit' ),
					);
					echo esc_html( $headings[ $data['stage'] ] );
					?>
				</p>
				<p class="dinekit-track__msg" data-dk="track-msg"><?php echo esc_html( $data['message'] ); ?></p>
				<p class="dinekit-track__ready" data-dk="track-ready"<?php echo '' === $data['readyAt'] ? ' hidden' : ''; ?>>
					<?php
					/* translators: %s: a time, e.g. 19:45. */
					echo esc_html( sprintf( __( 'Ready at about %s', 'dinekit' ), $data['readyAt'] ) );
					?>
				</p>
				<ol class="dinekit-track__steps" data-dk="track-steps">
					<?php
					$order = array_keys( $steps );
					$at    = array_search( 'awaiting_payment' === $data['stage'] ? 'received' : $data['stage'], $order, true );
					foreach ( $order as $i => $key ) {
						$class = false === $at ? '' : ( $i < $at || 'done' === $data['stage'] ? 'is-done' : ( $i === $at ? 'is-now' : '' ) );
						echo '<li data-step="' . esc_attr( $key ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $steps[ $key ] ) . '</li>';
					}
					?>
				</ol>
			<?php endif; ?>
		</div>
		<?php if ( $data && ! $data['final'] ) : ?>
			<p class="dinekit-track__foot"><?php esc_html_e( 'This page updates by itself. You can leave it open.', 'dinekit' ); ?></p>
		<?php endif; ?>
	</main>
	<?php if ( $data && ! $data['final'] ) : ?>
	<script>
	( function () {
		var cfg = <?php echo $cfg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output. ?>;
		var heads = <?php echo wp_json_encode( $headings ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output. ?>;
		var root = document.querySelector( '[data-dk="track"]' );
		function paint( d ) {
			root.querySelector( '[data-dk="track-state"]' ).textContent = heads[ d.stage ] || '';
			root.querySelector( '[data-dk="track-msg"]' ).textContent = d.message || '';
			var r = root.querySelector( '[data-dk="track-ready"]' );
			r.hidden = ! d.readyAt;
			r.textContent = d.readyAt ? cfg.ready.replace( '%s', d.readyAt ) : '';
			root.className = 'dinekit-track' + ( d.stage === 'cancelled' ? ' dinekit-track--cancelled' : '' );
			var at = cfg.steps.indexOf( d.stage === 'awaiting_payment' ? 'received' : d.stage );
			Array.prototype.forEach.call( root.querySelectorAll( '[data-step]' ), function ( li, i ) {
				li.className = at < 0 ? '' : ( i < at || d.stage === 'done' ? 'is-done' : ( i === at ? 'is-now' : '' ) );
			} );
		}
		var timer = setInterval( function () {
			if ( document.hidden ) { return; }
			fetch( cfg.url, { cache: 'no-store' } )
				.then( function ( r ) { return r.ok ? r.json() : null; } )
				.then( function ( d ) {
					if ( ! d ) { return; }
					paint( d );
					if ( d.final ) { clearInterval( timer ); }
				} )
				.catch( function () {} );
		}, 20000 );
	}() );
	</script>
	<?php endif; ?>
</body>
</html>
	<?php
	// phpcs:enable WordPress.WP.EnqueuedResources
	exit;
}
