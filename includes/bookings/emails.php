<?php
/**
 * Booking notification emails — transactional messages to the diner and the
 * restaurant. Sent via wp_mail (respects the site's mail setup). All content
 * is escaped; these fire only in response to a booking the user made.
 *
 * @package DineKit
 */

namespace DineKit\Bookings\Emails;

use DineKit\Bookings;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Are notification emails switched on?
 *
 * @return bool
 */
function enabled() {
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	$s = \DineKit\Bookings\Settings\get();
	return ! empty( $s['emails_enabled'] );
}

/**
 * The staff recipient (falls back to the site admin email).
 *
 * @return string
 */
function admin_recipient() {
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	$s = \DineKit\Bookings\Settings\get();
	return ! empty( $s['notify_email'] ) && is_email( $s['notify_email'] )
		? $s['notify_email']
		: (string) get_option( 'admin_email' );
}

/**
 * Gather a booking's details for an email.
 *
 * @param int $id Booking id.
 * @return array<string,mixed>
 */
function booking_data( $id ) {
	$table_id = (int) get_post_meta( $id, 'dinekit_table_id', true );
	$combo_id = (int) get_post_meta( $id, 'dinekit_combo_id', true );
	$table    = $combo_id ? get_the_title( $combo_id ) : ( $table_id ? get_the_title( $table_id ) : '' );
	$date     = (string) get_post_meta( $id, 'dinekit_date', true );
	$time     = (string) get_post_meta( $id, 'dinekit_time', true );

	// Date AND time follow the site's own formats (Settings → General), so a
	// US diner reads "September 9, 2026 · 7:30 PM", not "… · 19:30".
	require_once DINEKIT_DIR . 'includes/hours.php';

	return array(
		'id'      => (int) $id,
		'name'    => (string) get_post_meta( $id, 'dinekit_name', true ),
		'email'   => (string) get_post_meta( $id, 'dinekit_email', true ),
		'phone'   => (string) get_post_meta( $id, 'dinekit_phone', true ),
		'date'    => $date,
		'dateFmt' => $date ? date_i18n( (string) get_option( 'date_format', 'j M Y' ), strtotime( $date . ' 00:00:00' ) ) : '',
		'time'    => $time,
		'timeFmt' => \DineKit\Hours\format_time( $time ),
		'party'   => (int) get_post_meta( $id, 'dinekit_party', true ),
		'notes'   => (string) get_post_meta( $id, 'dinekit_notes', true ),
		'status'  => (string) get_post_meta( $id, 'dinekit_status', true ),
		'table'   => $table,
		'deposit' => (int) get_post_meta( $id, 'dinekit_deposit_required', true ),
	);
}

/**
 * The booking's core details as HTML (no header/lead — the branded shell adds
 * those). Facts stay intact regardless of the venue's branding + wording.
 *
 * @param array<string,mixed> $d Booking data.
 * @return string
 */
function booking_inner( $d ) {
	$rows = array(
		__( 'Name', 'dinekit' )   => $d['name'],
		__( 'Date', 'dinekit' )   => $d['dateFmt'],
		__( 'Time', 'dinekit' )   => $d['timeFmt'],
		__( 'Guests', 'dinekit' ) => (string) $d['party'],
	);
	if ( $d['table'] ) {
		$rows[ __( 'Table', 'dinekit' ) ] = $d['table'];
	}
	if ( $d['phone'] ) {
		$rows[ __( 'Phone', 'dinekit' ) ] = $d['phone'];
	}
	if ( $d['notes'] ) {
		$rows[ __( 'Notes', 'dinekit' ) ] = $d['notes'];
	}
	// Extras: the area asked for and the answers to the restaurant's questions.
	if ( ! empty( $d['id'] ) ) {
		$area = (string) get_post_meta( (int) $d['id'], 'dinekit_area_pref_name', true );
		if ( '' !== $area ) {
			$rows[ __( 'Area asked for', 'dinekit' ) ] = $area;
		}
		require_once DINEKIT_DIR . 'includes/bookings/extras.php';
		foreach ( \DineKit\Bookings\Extras\answers_of( (int) $d['id'] ) as $answer ) {
			$rows[ $answer['label'] ] = $answer['value'];
		}
	}

	$html = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
	foreach ( $rows as $label => $value ) {
		$html .= '<tr>' .
			'<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#64748b;width:110px">' . esc_html( $label ) . '</td>' .
			'<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;font-weight:600">' . esc_html( $value ) . '</td>' .
			'</tr>';
	}
	$html .= '</table>';
	if ( $d['deposit'] ) {
		$html .= '<p style="font-size:13px;color:#d97706;margin:14px 0 0">' . esc_html__( 'A deposit may be required for this booking.', 'dinekit' ) . '</p>';
	}
	return $html;
}

/**
 * What only the guest's copy carries: the pre-order note for a large party,
 * and the links to add the booking to a calendar and to change or cancel it.
 *
 * @param int $id Booking id.
 * @return string HTML.
 */
function guest_extra_html( $id ) {
	require_once DINEKIT_DIR . 'includes/bookings/extras.php';
	$html   = '';
	$status = (string) get_post_meta( $id, 'dinekit_status', true );
	$note   = in_array( $status, array( 'pending', 'confirmed' ), true ) ? \DineKit\Bookings\Extras\preorder_note( (int) get_post_meta( $id, 'dinekit_party', true ) ) : '';
	if ( '' !== $note ) {
		$html .= '<p style="font-size:14px;margin:14px 0 0;padding:10px 12px;background:#fffbeb;border-radius:8px">' . wp_kses(
			\DineKit\Bookings\Extras\linked( $note ),
			array(
				'a' => array(
					'href' => array(),
					'rel'  => array(),
				),
			)
		) . '</p>';
	}
	// A table booked for an event: the link where each guest chooses their food.
	$event_id = (int) get_post_meta( $id, 'dinekit_event_id', true );
	if ( $event_id && in_array( $status, array( 'pending', 'confirmed' ), true ) && is_readable( DINEKIT_DIR . 'includes/events/tables.php' ) ) {
		require_once DINEKIT_DIR . 'includes/events/tables.php';
		$link = \DineKit\Events\Tables\party_url( $event_id, $id );
		if ( '' !== $link ) {
			$html .= '<p style="font-size:14px;margin:14px 0 0"><a href="' . esc_url( $link ) . '">' . esc_html__( 'Choose the food for each guest at your table', 'dinekit' ) . '</a></p>';
		}
	}
	return $html . \DineKit\Bookings\Extras\manage_html( $id );
}

/**
 * Remind the guest about a confirmed booking (Bookings settings → reminder).
 *
 * @param int $id Booking id.
 * @return void
 */
function reminder( $id ) {
	if ( ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d = booking_data( $id );
	if ( ! is_email( $d['email'] ) ) {
		return;
	}
	$send = static function () use ( $id ) {
		$d = booking_data( $id );
		$t = \DineKit\Emails\template( 'booking_reminder', booking_vars( $d ) );
		\DineKit\Emails\send( $d['email'], $t['subject'], booking_inner( $d ) . guest_extra_html( $id ), $t['intro'] );
	};
	if ( function_exists( '\DineKit\Languages\with_language' ) ) {
		\DineKit\Languages\with_language( \DineKit\Languages\guest_language_of( (int) $id ), $send );
	} else {
		$send();
	}
}

/**
 * Template placeholders for a booking.
 *
 * @param array<string,mixed> $d Booking data.
 * @return array<string,string>
 */
function booking_vars( $d ) {
	return array(
		'name' => (string) $d['name'],
		'site' => (string) wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		'date' => (string) ( $d['dateFmt'] ? $d['dateFmt'] : $d['date'] ),
		'time' => (string) $d['timeFmt'],
	);
}

/**
 * Notify diner + staff that a new booking has come in.
 *
 * @param int  $id           Booking id.
 * @param bool $notify_staff Also alert the restaurant (false for admin-entered).
 * @return void
 */
function new_booking( $id, $notify_staff = true ) {
	if ( ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d     = booking_data( $id );
	$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$inner = booking_inner( $d );

	// Diner, in the language they booked in.
	$to_diner = static function () use ( $id, $site ) {
		$d     = booking_data( $id );
		$inner = booking_inner( $d ) . guest_extra_html( $id );
		if ( 'provisional' === $d['status'] ) {
			/* translators: %s: guest name. */
			$intro = sprintf( __( 'Hi %s, you’re on our waitlist — we’ll be in touch if a table frees up.', 'dinekit' ), $d['name'] );
			/* translators: %s: site name. */
			$subject = sprintf( __( 'You’re on the waitlist at %s', 'dinekit' ), $site );
		} elseif ( 'confirmed' === $d['status'] ) {
			$t       = \DineKit\Emails\template( 'booking_confirmation', booking_vars( $d ) );
			$intro   = $t['intro'];
			$subject = $t['subject'];
		} else {
			/* translators: %s: guest name. */
			$intro = sprintf( __( 'Hi %s, thanks for your booking request — we’ll confirm shortly.', 'dinekit' ), $d['name'] );
			/* translators: %s: site name. */
			$subject = sprintf( __( 'Your booking request at %s', 'dinekit' ), $site );
		}
		\DineKit\Emails\send( $d['email'], $subject, $inner, $intro );
	};
	if ( is_email( $d['email'] ) ) {
		if ( function_exists( '\DineKit\Languages\with_language' ) ) {
			\DineKit\Languages\with_language( \DineKit\Languages\guest_language_of( (int) $id ), $to_diner );
		} else {
			$to_diner();
		}
	}

	// Staff.
	if ( ! $notify_staff ) {
		return;
	}
	$subject = sprintf(
		/* translators: 1: guest name, 2: date, 3: time, 4: party size. */
		__( 'New booking: %1$s — %2$s %3$s (%4$dp)', 'dinekit' ),
		$d['name'],
		$d['dateFmt'],
		$d['timeFmt'],
		$d['party']
	);
	\DineKit\Emails\send( admin_recipient(), $subject, $inner, __( 'A new booking has come in:', 'dinekit' ) );
}

/**
 * Notify the diner when a booking is confirmed or cancelled.
 *
 * @param int    $id     Booking id.
 * @param string $status New status.
 * @return void
 */
function status_changed( $id, $status ) {
	if ( ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d = booking_data( $id );
	if ( ! is_email( $d['email'] ) ) {
		return;
	}
	$key = 'confirmed' === $status ? 'booking_confirmation' : ( 'cancelled' === $status ? 'booking_cancelled' : '' );
	if ( '' === $key ) {
		return;
	}
	// In the language the guest booked in.
	$send = static function () use ( $id, $key ) {
		$d = booking_data( $id );
		$t = \DineKit\Emails\template( $key, booking_vars( $d ) );
		\DineKit\Emails\send( $d['email'], $t['subject'], booking_inner( $d ) . guest_extra_html( $id ), $t['intro'] );
	};
	if ( function_exists( '\DineKit\Languages\with_language' ) ) {
		\DineKit\Languages\with_language( \DineKit\Languages\guest_language_of( (int) $id ), $send );
	} else {
		$send();
	}
}
