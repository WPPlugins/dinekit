<?php
/**
 * Bookings, the extras a busy restaurant asks for: its own questions on the
 * booking form, a seating area the guest can choose, blocking an area or a
 * time for online bookings, a pre-order note for large parties, a reminder
 * email, and a private page where the guest can cancel or change the booking
 * and add it to their calendar.
 *
 * Every one of them is off or empty until the restaurant sets it up.
 *
 * @package DineKit
 */

namespace DineKit\Bookings\Extras;

defined( 'ABSPATH' ) || exit;

const TOKEN_META = 'dinekit_manage_token';
const CRON       = 'dinekit_booking_reminders';

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	add_action( 'template_redirect', __NAMESPACE__ . '\\maybe_render_page' );
	add_action( CRON, __NAMESPACE__ . '\\run_reminders' );
	add_action( 'init', __NAMESPACE__ . '\\keep_scheduled' );
}

/**
 * Booking settings (loaded on demand).
 *
 * @return array<string,mixed>
 */
function settings() {
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	return \DineKit\Bookings\Settings\get();
}

/*
 * ---------------------------------------------------------------------------
 * Settings: cleaning what the restaurant typed
 * ---------------------------------------------------------------------------
 */

/**
 * The restaurant's own questions, cleaned. Up to 8.
 *
 * @param mixed $raw Raw list.
 * @return array<int,array<string,mixed>>
 */
function clean_questions( $raw ) {
	$out = array();
	foreach ( is_array( $raw ) ? $raw : array() as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$label = mb_substr( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 0, 120 );
		if ( '' === $label ) {
			continue;
		}
		$type    = in_array( ( $row['type'] ?? '' ), array( 'text', 'yesno', 'number', 'choice' ), true ) ? (string) $row['type'] : 'text';
		$options = array();
		if ( 'choice' === $type ) {
			$list = is_array( $row['options'] ?? null ) ? $row['options'] : preg_split( '/[\r\n,]+/', (string) ( $row['options'] ?? '' ) );
			foreach ( (array) $list as $opt ) {
				$opt = mb_substr( sanitize_text_field( (string) $opt ), 0, 60 );
				if ( '' !== $opt && ! in_array( $opt, $options, true ) ) {
					$options[] = $opt;
				}
			}
			$options = array_slice( $options, 0, 12 );
			if ( count( $options ) < 2 ) {
				$type = 'text'; // A choice needs at least two answers to choose from.
			}
		}
		$id    = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $row['id'] ?? '' ) ) );
		$out[] = array(
			'id'       => '' !== $id ? substr( $id, 0, 12 ) : 'q' . substr( md5( $label . count( $out ) ), 0, 8 ),
			'label'    => $label,
			'type'     => $type,
			'options'  => 'choice' === $type ? $options : array(),
			'required' => ! empty( $row['required'] ),
		);
		if ( count( $out ) >= 8 ) {
			break;
		}
	}
	return $out;
}

/**
 * Blocks (an area or the whole restaurant closed to online bookings for a
 * time), cleaned. Blocks that ended more than a day ago are dropped.
 *
 * @param mixed $raw Raw list.
 * @return array<int,array<string,mixed>>
 */
function clean_blocks( $raw ) {
	$out   = array();
	$today = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );
	$hm    = static function ( $t ) {
		return preg_match( '/^(\d{1,2})[:.](\d{2})$/', trim( (string) $t ), $m ) && (int) $m[1] < 24 && (int) $m[2] < 60 ? sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] ) : '';
	};
	foreach ( is_array( $raw ) ? $raw : array() as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$date = (string) ( $row['date'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $date < $today ) {
			continue;
		}
		$from = $hm( $row['from'] ?? '' );
		$to   = $hm( $row['to'] ?? '' );
		// No times = the whole day.
		if ( '' === $from || '' === $to ) {
			$from = '00:00';
			$to   = '23:59';
		}
		if ( $to <= $from ) {
			continue;
		}
		$id    = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $row['id'] ?? '' ) ) );
		$out[] = array(
			'id'   => '' !== $id ? substr( $id, 0, 12 ) : 'b' . substr( md5( $date . $from . $to . count( $out ) . wp_rand() ), 0, 8 ),
			'date' => $date,
			'from' => $from,
			'to'   => $to,
			'area' => max( 0, (int) ( $row['area'] ?? 0 ) ),
			'note' => mb_substr( sanitize_text_field( (string) ( $row['note'] ?? '' ) ), 0, 80 ),
		);
		if ( count( $out ) >= 200 ) {
			break;
		}
	}
	usort(
		$out,
		static function ( $a, $b ) {
			return strcmp( $a['date'] . $a['from'], $b['date'] . $b['from'] );
		}
	);
	return $out;
}

/*
 * ---------------------------------------------------------------------------
 * Questions and answers
 * ---------------------------------------------------------------------------
 */

/**
 * Check and tidy what a guest answered. Returns the answers to store
 * (question id => label + value), or the label of the first required
 * question left empty.
 *
 * @param mixed $raw Raw answers: question id => value.
 * @return array{answers:array<int,array<string,string>>,missing:string}
 */
function read_answers( $raw ) {
	$raw     = is_array( $raw ) ? $raw : array();
	$answers = array();
	$missing = '';
	foreach ( (array) settings()['questions'] as $q ) {
		$value = isset( $raw[ $q['id'] ] ) ? $raw[ $q['id'] ] : '';
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( 'yesno' === $q['type'] ) {
			$value = in_array( strtolower( $value ), array( 'yes', '1', 'true', 'on' ), true ) ? 'yes' : ( in_array( strtolower( $value ), array( 'no', '0', 'false' ), true ) ? 'no' : '' );
		} elseif ( 'number' === $q['type'] ) {
			$value = '' === $value || ! is_numeric( $value ) ? '' : (string) max( 0, min( 9999, (int) $value ) );
		} elseif ( 'choice' === $q['type'] ) {
			$value = in_array( $value, (array) $q['options'], true ) ? $value : '';
		} else {
			$value = mb_substr( sanitize_text_field( $value ), 0, 300 );
		}
		if ( '' === $value ) {
			if ( ! empty( $q['required'] ) && '' === $missing ) {
				$missing = (string) $q['label'];
			}
			continue;
		}
		$answers[] = array(
			'id'    => (string) $q['id'],
			'label' => (string) $q['label'],
			'value' => $value,
		);
	}
	return array(
		'answers' => $answers,
		'missing' => $missing,
	);
}

/**
 * A booking's stored answers, with yes/no in words.
 *
 * @param int $id Booking id.
 * @return array<int,array{label:string,value:string}>
 */
function answers_of( $id ) {
	$raw = json_decode( (string) get_post_meta( (int) $id, 'dinekit_answers', true ), true );
	$out = array();
	foreach ( is_array( $raw ) ? $raw : array() as $a ) {
		if ( ! isset( $a['label'], $a['value'] ) ) {
			continue;
		}
		$value = (string) $a['value'];
		if ( 'yes' === $value ) {
			$value = __( 'Yes', 'dinekit' );
		} elseif ( 'no' === $value ) {
			$value = __( 'No', 'dinekit' );
		}
		$out[] = array(
			'label' => (string) $a['label'],
			'value' => $value,
		);
	}
	return $out;
}

/*
 * ---------------------------------------------------------------------------
 * Areas guests can choose
 * ---------------------------------------------------------------------------
 */

/**
 * The areas a guest can ask for: every area that has at least one table in
 * service. Empty when the restaurant has not switched the choice on.
 *
 * @return array<int,array{id:int,name:string}>
 */
function guest_areas() {
	if ( empty( settings()['guest_area'] ) ) {
		return array();
	}
	require_once DINEKIT_DIR . 'includes/bookings/availability.php';
	$out = array();
	foreach ( \DineKit\Bookings\Availability\all_tables() as $t ) {
		if ( $t['areaId'] && 'maintenance' !== $t['status'] && ! isset( $out[ $t['areaId'] ] ) ) {
			$out[ $t['areaId'] ] = array(
				'id'   => (int) $t['areaId'],
				'name' => (string) $t['area'],
			);
		}
	}
	return count( $out ) > 1 ? array_values( $out ) : array();
}

/*
 * ---------------------------------------------------------------------------
 * Pre-order note for large parties
 * ---------------------------------------------------------------------------
 */

/**
 * The pre-order note for a party of this size ('' when it does not apply).
 *
 * @param int $party Party size.
 * @return string
 */
function preorder_note( $party ) {
	$s = settings();
	$n = (int) $s['preorder_party'];
	return ( $n > 0 && (int) $party >= $n ) ? trim( (string) $s['preorder_note'] ) : '';
}

/**
 * Text with any web addresses in it turned into links, safely.
 *
 * @param string $text Plain text.
 * @return string HTML.
 */
function linked( $text ) {
	return make_clickable( esc_html( (string) $text ) );
}

/*
 * ---------------------------------------------------------------------------
 * The guest's own page: look, cancel, change, add to calendar
 * ---------------------------------------------------------------------------
 */

/**
 * The booking's private token (made on first use).
 *
 * @param int $id Booking id.
 * @return string
 */
function ensure_token( $id ) {
	$token = (string) get_post_meta( (int) $id, TOKEN_META, true );
	if ( '' === $token ) {
		$token = wp_generate_password( 24, false );
		update_post_meta( (int) $id, TOKEN_META, $token );
	}
	return $token;
}

/**
 * The address of the guest's page for this booking.
 *
 * @param int $id Booking id.
 * @return string
 */
function url( $id ) {
	return add_query_arg( 'dinekit_booking', ensure_token( $id ), home_url( '/' ) );
}

/**
 * Find a booking by its token.
 *
 * @param string $token Token.
 * @return int 0 when there is none.
 */
function booking_by_token( $token ) {
	$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
	if ( strlen( $token ) < 16 ) {
		return 0;
	}
	$posts = get_posts(
		array(
			'post_type'      => 'dinekit_booking',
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
 * When the booking starts (unix time), or 0.
 *
 * @param int $id Booking id.
 * @return int
 */
function starts_at( $id ) {
	$date = (string) get_post_meta( $id, 'dinekit_date', true );
	$time = (string) get_post_meta( $id, 'dinekit_time', true );
	$at   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && preg_match( '/^\d{1,2}:\d{2}$/', $time ) ? date_create_immutable( $date . ' ' . $time, wp_timezone() ) : false;
	return $at ? $at->getTimestamp() : 0;
}

/**
 * May the guest still cancel or change this booking themselves?
 *
 * @param int $id Booking id.
 * @return bool
 */
function guest_can_change( $id ) {
	$s = settings();
	if ( empty( $s['guest_manage'] ) ) {
		return false;
	}
	if ( ! in_array( (string) get_post_meta( $id, 'dinekit_status', true ), array( 'pending', 'confirmed', 'provisional' ), true ) ) {
		return false;
	}
	$start = starts_at( $id );
	return $start && time() < $start - max( 0, (int) $s['guest_manage_hours'] ) * HOUR_IN_SECONDS;
}

/**
 * The page with the booking form (for "change my booking"), or ''.
 *
 * @return string
 */
function booking_page_url() {
	require_once DINEKIT_DIR . 'includes/sample.php';
	foreach ( \DineKit\Sample\find_pages( 'booking' ) as $page ) {
		if ( 'publish' === $page['status'] ) {
			return (string) $page['url'];
		}
	}
	return '';
}

/**
 * Cancel a booking for the guest, exactly as staff would: status, history,
 * deposit refund, the guest's email, the hooks. Staff are told by email.
 *
 * @param int    $id   Booking id.
 * @param string $why  History line.
 * @param bool   $tell Email the guest the cancellation (not when they are re-booking).
 * @return void
 */
function cancel_for_guest( $id, $why, $tell = true ) {
	require_once DINEKIT_DIR . 'includes/bookings/register.php';
	require_once DINEKIT_DIR . 'includes/bookings/rest.php';
	require_once DINEKIT_DIR . 'includes/bookings/emails.php';
	$old = (string) get_post_meta( $id, 'dinekit_status', true );
	if ( 'cancelled' === $old ) {
		return;
	}
	update_post_meta( $id, 'dinekit_status', 'cancelled' );
	\DineKit\Bookings\log_event( $id, $why );
	if ( $tell ) {
		\DineKit\Bookings\Emails\status_changed( $id, 'cancelled' );
	}
	\DineKit\Bookings\refund_deposit( $id );
	// The restaurant hears about it straight away.
	if ( \DineKit\Bookings\Emails\enabled() ) {
		require_once DINEKIT_DIR . 'includes/emails.php';
		$d = \DineKit\Bookings\Emails\booking_data( $id );
		\DineKit\Emails\send(
			\DineKit\Bookings\Emails\admin_recipient(),
			/* translators: 1: guest name, 2: date, 3: time. */
			sprintf( __( 'Booking cancelled by the guest: %1$s — %2$s %3$s', 'dinekit' ), $d['name'], $d['dateFmt'], $d['timeFmt'] ),
			\DineKit\Bookings\Emails\booking_inner( $d ),
			$why
		);
	}
	/** This action is documented in includes/bookings/rest.php */
	do_action( 'dinekit_booking_status_changed', (int) $id, 'cancelled', $old, \DineKit\Bookings\Rest\booking_response( (int) $id ) );
}

/**
 * Register the public route the guest's page uses.
 *
 * @return void
 */
function register_routes() {
	register_rest_route(
		'dinekit/v1',
		'/booking/(?P<token>[A-Za-z0-9]{16,40})/cancel',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_cancel',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * POST /booking/<token>/cancel — the guest cancels their own booking.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_cancel( $request ) {
	$id = booking_by_token( (string) $request['token'] );
	if ( ! $id ) {
		return new \WP_Error( 'dinekit_booking_none', __( 'We could not find that booking.', 'dinekit' ), array( 'status' => 404 ) );
	}
	if ( 'cancelled' === (string) get_post_meta( $id, 'dinekit_status', true ) ) {
		return rest_ensure_response(
			array(
				'ok'      => true,
				'message' => __( 'This booking is already cancelled.', 'dinekit' ),
			)
		);
	}
	if ( ! guest_can_change( $id ) ) {
		return new \WP_Error( 'dinekit_booking_late', __( 'This booking can no longer be cancelled online. Please contact the restaurant.', 'dinekit' ), array( 'status' => 403 ) );
	}
	cancel_for_guest( $id, __( 'Cancelled by the guest online', 'dinekit' ) );
	return rest_ensure_response(
		array(
			'ok'      => true,
			'message' => __( 'Your booking is cancelled. Thank you for letting us know.', 'dinekit' ),
		)
	);
}

/**
 * A calendar file (.ics) for a booking.
 *
 * @param int $id Booking id.
 * @return string
 */
function calendar_file( $id ) {
	require_once DINEKIT_DIR . 'includes/bookings/availability.php';
	$start = starts_at( $id );
	$mins  = \DineKit\Bookings\Availability\duration( (int) get_post_meta( $id, 'dinekit_party', true ) );
	$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$text  = static function ( $s ) {
		return preg_replace( '/\r\n|\r|\n/', '\\n', addcslashes( (string) $s, ',;\\' ) );
	};
	$place = '';
	if ( is_readable( DINEKIT_DIR . 'includes/settings.php' ) ) {
		require_once DINEKIT_DIR . 'includes/settings.php';
		$venue = \DineKit\Settings\get();
		$place = implode( ', ', array_filter( array( (string) ( $venue['address'] ?? '' ), (string) ( $venue['city'] ?? '' ), (string) ( $venue['postcode'] ?? '' ) ) ) );
	}
	/* translators: 1: restaurant name, 2: party size. */
	$title = sprintf( __( 'Table at %1$s for %2$d', 'dinekit' ), $site, (int) get_post_meta( $id, 'dinekit_party', true ) );
	$lines = array(
		'BEGIN:VCALENDAR',
		'VERSION:2.0',
		'PRODID:-//DineKit//Booking//EN',
		'CALSCALE:GREGORIAN',
		'METHOD:PUBLISH',
		'BEGIN:VEVENT',
		'UID:dinekit-booking-' . (int) $id . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
		'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
		'DTSTART:' . gmdate( 'Ymd\THis\Z', $start ),
		'DTEND:' . gmdate( 'Ymd\THis\Z', $start + $mins * MINUTE_IN_SECONDS ),
		'SUMMARY:' . $text( $title ),
		'DESCRIPTION:' . $text( url( $id ) ),
	);
	if ( '' !== $place ) {
		$lines[] = 'LOCATION:' . $text( $place );
	}
	$lines[] = 'END:VEVENT';
	$lines[] = 'END:VCALENDAR';
	return implode( "\r\n", $lines ) . "\r\n";
}

/**
 * The block added to the guest's emails: add to calendar, and (when the
 * restaurant allows it) change or cancel.
 *
 * @param int $id Booking id.
 * @return string HTML.
 */
function manage_html( $id ) {
	$status = (string) get_post_meta( $id, 'dinekit_status', true );
	if ( ! in_array( $status, array( 'pending', 'confirmed', 'provisional' ), true ) ) {
		return '';
	}
	$link  = url( $id );
	$parts = array();
	if ( 'confirmed' === $status ) {
		$parts[] = '<a href="' . esc_url( add_query_arg( 'ics', '1', $link ) ) . '">' . esc_html__( 'Add to your calendar', 'dinekit' ) . '</a>';
	}
	if ( guest_can_change( $id ) ) {
		$parts[] = '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Change or cancel your booking', 'dinekit' ) . '</a>';
	}
	return $parts ? '<p style="font-size:14px;margin:14px 0 0">' . implode( ' &nbsp;·&nbsp; ', $parts ) . '</p>' : '';
}

/**
 * The guest's page for one booking (?dinekit_booking=<token>), or its
 * calendar file (&ics=1).
 *
 * @return void
 */
function maybe_render_page() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public read-only page keyed by an unguessable token.
	$token = isset( $_GET['dinekit_booking'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['dinekit_booking'] ) ) ) : '';
	$ics   = isset( $_GET['ics'] );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( '' === $token ) {
		return;
	}
	$id = booking_by_token( $token );
	if ( $id && $ics ) {
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="booking.ics"' );
		echo calendar_file( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a calendar file, each value escaped for that format.
		exit;
	}
	require_once DINEKIT_DIR . 'includes/bookings/emails.php';
	require_once DINEKIT_DIR . 'includes/bookings/register.php';
	$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$d      = $id ? \DineKit\Bookings\Emails\booking_data( $id ) : null;
	$status = $id ? (string) get_post_meta( $id, 'dinekit_status', true ) : '';
	$labels = \DineKit\Bookings\statuses();
	$can    = $id && guest_can_change( $id );
	$page   = $can ? booking_page_url() : '';
	$s      = settings();
	$accent = sanitize_hex_color( (string) $s['widget_accent'] );
	$accent = $accent ? $accent : '#4f46e5';
	$cfg    = wp_json_encode(
		array(
			'url'     => $id ? esc_url_raw( rest_url( 'dinekit/v1/booking/' . $token . '/cancel' ) ) : '',
			'confirm' => __( 'Cancel this booking?', 'dinekit' ),
			'yes'     => __( 'Yes, cancel it', 'dinekit' ),
			'no'      => __( 'Keep my booking', 'dinekit' ),
			'error'   => __( 'Something went wrong. Please try again, or contact the restaurant.', 'dinekit' ),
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
	<title><?php echo esc_html( sprintf( /* translators: %s: site name. */ __( 'Your booking · %s', 'dinekit' ), $site ) ); ?></title>
	<style>
		:root { --a: <?php echo esc_html( $accent ); ?>; }
		* { box-sizing: border-box; }
		body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f6f7f9; color: #111827; }
		.dinekit-manage { max-width: 460px; margin: 0 auto; padding: 28px 18px 40px; }
		.dinekit-manage__site { font-size: 14px; font-weight: 600; color: #6b7280; margin: 0 0 14px; text-align: center; }
		.dinekit-manage__card { background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; padding: 24px 22px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06); }
		.dinekit-manage__title { font-size: 24px; font-weight: 800; letter-spacing: -0.02em; margin: 0 0 4px; }
		.dinekit-manage__status { display: inline-block; font-size: 12.5px; font-weight: 700; padding: 4px 12px; border-radius: 999px; background: #eef2ff; color: var(--a); margin: 0 0 14px; }
		.dinekit-manage__rows { margin: 0; padding: 0; }
		.dinekit-manage__rows div { display: flex; justify-content: space-between; gap: 16px; padding: 9px 0; border-bottom: 1px solid #f1f5f9; font-size: 15px; }
		.dinekit-manage__rows dt { color: #6b7280; margin: 0; }
		.dinekit-manage__rows dd { margin: 0; font-weight: 600; text-align: right; }
		.dinekit-manage__note { font-size: 14px; color: #374151; line-height: 1.5; margin: 14px 0 0; }
		.dinekit-manage__actions { display: flex; flex-direction: column; gap: 10px; margin: 20px 0 0; }
		.dinekit-manage__btn { display: block; width: 100%; text-align: center; font: inherit; font-size: 15px; font-weight: 700; padding: 12px 16px; border-radius: 12px; border: 1px solid #d1d5db; background: #fff; color: #111827; text-decoration: none; cursor: pointer; }
		.dinekit-manage__btn--main { background: var(--a); border-color: var(--a); color: #fff; }
		.dinekit-manage__btn--danger { color: #b91c1c; border-color: #fecaca; }
		.dinekit-manage__btn[disabled] { opacity: 0.6; cursor: default; }
		.dinekit-manage__msg { font-size: 14.5px; font-weight: 600; margin: 14px 0 0; }
		.dinekit-manage__msg.is-ok { color: #047857; }
		.dinekit-manage__msg.is-no { color: #b91c1c; }
	</style>
</head>
<body>
	<main class="dinekit-manage" data-dk="booking-manage">
		<p class="dinekit-manage__site"><?php echo esc_html( $site ); ?></p>
		<div class="dinekit-manage__card">
			<?php if ( ! $d ) : ?>
				<p class="dinekit-manage__title"><?php esc_html_e( 'Booking not found', 'dinekit' ); ?></p>
				<p class="dinekit-manage__note"><?php esc_html_e( 'This link does not match a booking. Please check the link in your email, or contact the restaurant.', 'dinekit' ); ?></p>
			<?php else : ?>
				<p class="dinekit-manage__title"><?php esc_html_e( 'Your booking', 'dinekit' ); ?></p>
				<p class="dinekit-manage__status" data-dk="manage-status"><?php echo esc_html( $labels[ $status ] ?? $status ); ?></p>
				<dl class="dinekit-manage__rows">
					<div><dt><?php esc_html_e( 'Date', 'dinekit' ); ?></dt><dd><?php echo esc_html( $d['dateFmt'] ); ?></dd></div>
					<div><dt><?php esc_html_e( 'Time', 'dinekit' ); ?></dt><dd><?php echo esc_html( $d['timeFmt'] ); ?></dd></div>
					<div><dt><?php esc_html_e( 'Guests', 'dinekit' ); ?></dt><dd><?php echo esc_html( (string) $d['party'] ); ?></dd></div>
					<div><dt><?php esc_html_e( 'Name', 'dinekit' ); ?></dt><dd><?php echo esc_html( $d['name'] ); ?></dd></div>
				</dl>
				<?php
				$pre = in_array( $status, array( 'pending', 'confirmed' ), true ) ? preorder_note( (int) $d['party'] ) : '';
				if ( '' !== $pre ) :
					?>
					<p class="dinekit-manage__note" data-dk="manage-preorder">
					<?php
					echo wp_kses(
						linked( $pre ),
						array(
							'a' => array(
								'href' => array(),
								'rel'  => array(),
							),
						)
					);
					?>
																				</p>
				<?php endif; ?>
				<div class="dinekit-manage__actions">
					<?php if ( 'confirmed' === $status ) : ?>
						<a class="dinekit-manage__btn" data-dk="manage-ics" href="<?php echo esc_url( add_query_arg( 'ics', '1', url( $id ) ) ); ?>"><?php esc_html_e( 'Add to your calendar', 'dinekit' ); ?></a>
					<?php endif; ?>
					<?php if ( $can && '' !== $page ) : ?>
						<a class="dinekit-manage__btn" data-dk="manage-change" href="<?php echo esc_url( add_query_arg( 'dinekit_rebook', $token, $page ) ); ?>"><?php esc_html_e( 'Change date, time or guests', 'dinekit' ); ?></a>
					<?php endif; ?>
					<?php if ( $can ) : ?>
						<button type="button" class="dinekit-manage__btn dinekit-manage__btn--danger" data-dk="manage-cancel"><?php esc_html_e( 'Cancel booking', 'dinekit' ); ?></button>
					<?php endif; ?>
				</div>
				<?php if ( ! $can && in_array( $status, array( 'pending', 'confirmed', 'provisional' ), true ) ) : ?>
					<p class="dinekit-manage__note"><?php esc_html_e( 'To change or cancel this booking, please contact the restaurant.', 'dinekit' ); ?></p>
				<?php endif; ?>
				<p class="dinekit-manage__msg" data-dk="manage-msg" role="status" hidden></p>
			<?php endif; ?>
		</div>
	</main>
	<?php if ( $can ) : ?>
	<script>
	( function () {
		var cfg = <?php echo $cfg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output. ?>;
		var btn = document.querySelector( '[data-dk="manage-cancel"]' );
		var msg = document.querySelector( '[data-dk="manage-msg"]' );
		var box = btn.parentNode;
		function say( text, ok ) {
			msg.hidden = false;
			msg.textContent = text;
			msg.className = 'dinekit-manage__msg ' + ( ok ? 'is-ok' : 'is-no' );
		}
		btn.addEventListener( 'click', function () {
			// Ask once, on the page itself (no pop-up).
			if ( btn.getAttribute( 'data-armed' ) !== '1' ) {
				btn.setAttribute( 'data-armed', '1' );
				btn.textContent = cfg.yes;
				say( cfg.confirm, false );
				var keep = document.createElement( 'button' );
				keep.type = 'button';
				keep.className = 'dinekit-manage__btn';
				keep.setAttribute( 'data-dk', 'manage-keep' );
				keep.textContent = cfg.no;
				keep.addEventListener( 'click', function () { window.location.reload(); } );
				box.appendChild( keep );
				return;
			}
			btn.disabled = true;
			fetch( cfg.url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' } )
				.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
				.then( function ( res ) {
					if ( res.ok && res.d && res.d.ok ) {
						box.parentNode.removeChild( box );
						say( res.d.message, true );
						var st = document.querySelector( '[data-dk="manage-status"]' );
						if ( st ) { st.parentNode.removeChild( st ); }
					} else {
						btn.disabled = false;
						say( ( res.d && res.d.message ) || cfg.error, false );
					}
				} )
				.catch( function () { btn.disabled = false; say( cfg.error, false ); } );
		} );
	}() );
	</script>
	<?php endif; ?>
</body>
</html>
	<?php
	// phpcs:enable WordPress.WP.EnqueuedResources
	exit;
}

/*
 * ---------------------------------------------------------------------------
 * Reminder email
 * ---------------------------------------------------------------------------
 */

/**
 * Keep the hourly reminder check scheduled while reminders are on.
 *
 * @return void
 */
function keep_scheduled() {
	$on = (int) settings()['reminder_hours'] > 0;
	if ( $on && ! wp_next_scheduled( CRON ) ) {
		wp_schedule_event( time() + 300, 'hourly', CRON );
	} elseif ( ! $on && wp_next_scheduled( CRON ) ) {
		wp_clear_scheduled_hook( CRON );
	}
}

/**
 * Send the reminder for every confirmed booking that starts within the
 * chosen number of hours. Once per booking.
 *
 * @return int How many were sent.
 */
function run_reminders() {
	$hours = (int) settings()['reminder_hours'];
	if ( $hours <= 0 ) {
		return 0;
	}
	require_once DINEKIT_DIR . 'includes/bookings/emails.php';
	if ( ! \DineKit\Bookings\Emails\enabled() ) {
		return 0;
	}
	$now  = time();
	$sent = 0;
	$days = array_unique( array( wp_date( 'Y-m-d', $now ), wp_date( 'Y-m-d', $now + $hours * HOUR_IN_SECONDS ) ) );
	if ( $hours > 24 ) {
		for ( $t = $now; $t <= $now + $hours * HOUR_IN_SECONDS; $t += DAY_IN_SECONDS ) {
			$days[] = wp_date( 'Y-m-d', $t );
		}
		$days = array_unique( $days );
	}
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_booking',
			'post_status'    => 'publish',
			'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded hourly check.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				array(
					'key'     => 'dinekit_date',
					'value'   => array_values( $days ),
					'compare' => 'IN',
				),
				array(
					'key'   => 'dinekit_status',
					'value' => 'confirmed',
				),
			),
		)
	);
	foreach ( $ids as $id ) {
		$start = starts_at( $id );
		if ( ! $start || $start <= $now || $start > $now + $hours * HOUR_IN_SECONDS ) {
			continue;
		}
		if ( '1' === (string) get_post_meta( $id, 'dinekit_archived', true ) || ! add_post_meta( $id, 'dinekit_reminder_sent', $now, true ) ) {
			continue;
		}
		\DineKit\Bookings\Emails\reminder( (int) $id );
		++$sent;
	}
	return $sent;
}
