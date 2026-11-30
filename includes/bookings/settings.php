<?php
/**
 * Booking settings — the rules that drive the public booking widget
 * (max party, notice, slot times, deposit trigger, confirm mode).
 *
 * @package DineKit
 */

namespace DineKit\Bookings\Settings;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OPTION = 'dinekit_booking_settings';

/**
 * Default booking settings.
 *
 * @return array<string,mixed>
 */
function defaults() {
	return array(
		'online_enabled'     => true,
		'auto_confirm'       => false, // false = requests (pending); true = instant confirm.
		'allow_waitlist'     => true,  // Offer a waitlist / penciled-in slot when full.
		'waitlist_auto'      => 'off', // When a table frees: off | tell (the next guest) | confirm (and tell).
		'min_party'          => 1,
		'max_party'          => 8,
		'min_notice'         => 2,     // Hours of lead time required.
		'same_day_cutoff'    => '',    // H:i after which guests can no longer book online for today ('' = off).
		'max_days_ahead'     => 90,
		'slot_interval'      => 30,    // Minutes between selectable times.
		'fixed_times'        => array(), // Fixed sittings (H:i). A service containing any of them offers only those.
		'open_time'          => '12:00',
		'close_time'         => '22:00',
		'turn_time'          => 120,   // Minutes a table is held per sitting.
		'turn_big_party'     => 0,     // Parties of this size or more get their own turn time (0 = off).
		'turn_big_mins'      => 180,   // Their turn time, minutes.
		'buffer'             => 0,     // Minutes between sittings on the same table.
		'check_mins'         => 0,     // Flash an occupied table not visited in N mins (0 = off).
		'deposit_over'       => 0,     // Party >= this needs a deposit (0 = off).
		'deposit_amount'     => 0,     // Per guest; display only until Stripe (B10).
		'covers_per_hour'    => 0,    // Max covers booked within a clock-hour (0 = unlimited).
		'covers_per_slot'    => 0,    // Max covers arriving per arrival slot, all bookings combined (0 = off).
		'cover_slot_mins'    => 15,   // Arrival slot length for covers_per_slot, minutes.
		'suggest_window'     => 120,  // When a slot is full, suggest free slots within N mins (0 = off).
		'intro'              => '',    // Optional blurb shown above the form.
		// Extras (includes/bookings/extras.php). All off or empty until set up.
		'questions'          => array(), // The restaurant's own questions on the booking form.
		'guest_area'         => false,   // Let guests choose a seating area.
		'blocks'             => array(), // An area, or everywhere, closed to online bookings for a time.
		'preorder_party'     => 0,       // Parties of this size or more are asked to pre-order (0 = off).
		'preorder_note'      => '',      // What they are told (may contain a web address).
		'reminder_hours'     => 0,       // Email a reminder this many hours before (0 = off).
		'guest_manage'       => false,   // Guests can cancel or change their booking from their emails.
		'guest_manage_hours' => 2,       // ...until this many hours before the booking.
		'emails_enabled'     => true,  // Send diner + staff notification emails.
		'notify_email'       => '',    // Staff recipient (empty = site admin email).
		// Widget appearance — emitted as CSS custom properties on the public form.
		'widget_accent'      => '#4f46e5', // Brand accent (buttons, focus, links).
		'widget_radius'      => 16,        // Card corner radius, px.
		'widget_style'       => 'light',   // light | dark.
		'widget_font'        => 'system',  // system | inherit (use the theme's font).
	);
}

/**
 * Get merged settings.
 *
 * @return array<string,mixed>
 */
function get() {
	$stored = get_option( OPTION, array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	return array_merge( defaults(), $stored );
}

/**
 * Save settings (sanitized).
 *
 * @param array<string,mixed> $data Incoming.
 * @return array<string,mixed>
 */
function save( $data ) {
	$current = get();

	$bools = array( 'online_enabled', 'auto_confirm', 'emails_enabled', 'allow_waitlist', 'guest_area', 'guest_manage' );
	foreach ( $bools as $key ) {
		if ( isset( $data[ $key ] ) ) {
			$current[ $key ] = (bool) $data[ $key ];
		}
	}

	if ( isset( $data['notify_email'] ) ) {
		$email                   = sanitize_email( (string) $data['notify_email'] );
		$current['notify_email'] = is_email( $email ) ? $email : '';
	}

	$ints = array(
		'min_party'          => array( 1, 50 ),
		'max_party'          => array( 1, 100 ),
		'min_notice'         => array( 0, 720 ),
		'max_days_ahead'     => array( 1, 730 ),
		'slot_interval'      => array( 5, 240 ),
		'turn_time'          => array( 15, 480 ),
		'turn_big_party'     => array( 0, 100 ),
		'turn_big_mins'      => array( 15, 600 ),
		'buffer'             => array( 0, 120 ),
		'check_mins'         => array( 0, 120 ),
		'deposit_over'       => array( 0, 100 ),
		'deposit_amount'     => array( 0, 100000 ),
		'covers_per_hour'    => array( 0, 1000 ),
		'covers_per_slot'    => array( 0, 1000 ),
		'cover_slot_mins'    => array( 5, 120 ),
		'suggest_window'     => array( 0, 360 ),
		'widget_radius'      => array( 0, 32 ),
		'preorder_party'     => array( 0, 100 ),
		'reminder_hours'     => array( 0, 168 ),
		'guest_manage_hours' => array( 0, 168 ),
	);
	foreach ( $ints as $key => $range ) {
		if ( isset( $data[ $key ] ) ) {
			$current[ $key ] = max( $range[0], min( $range[1], absint( $data[ $key ] ) ) );
		}
	}
	// A party floor above the ceiling would make every request invalid.
	if ( $current['min_party'] > $current['max_party'] ) {
		$current['min_party'] = $current['max_party'];
	}

	if ( isset( $data['widget_accent'] ) ) {
		$hex = sanitize_hex_color( (string) $data['widget_accent'] );
		if ( $hex ) {
			$current['widget_accent'] = $hex;
		}
	}
	if ( isset( $data['widget_style'] ) && in_array( (string) $data['widget_style'], array( 'light', 'dark' ), true ) ) {
		$current['widget_style'] = (string) $data['widget_style'];
	}
	if ( isset( $data['widget_font'] ) && in_array( (string) $data['widget_font'], array( 'system', 'inherit' ), true ) ) {
		$current['widget_font'] = (string) $data['widget_font'];
	}
	if ( isset( $data['waitlist_auto'] ) && in_array( (string) $data['waitlist_auto'], array( 'off', 'tell', 'confirm' ), true ) ) {
		$current['waitlist_auto'] = (string) $data['waitlist_auto'];
	}

	foreach ( array( 'open_time', 'close_time' ) as $key ) {
		if ( isset( $data[ $key ] ) && preg_match( '/^\d{1,2}:\d{2}$/', (string) $data[ $key ] ) ) {
			$current[ $key ] = (string) $data[ $key ];
		}
	}
	if ( isset( $data['intro'] ) ) {
		$current['intro'] = sanitize_text_field( (string) $data['intro'] );
	}
	// Same-day cut-off: a time of day, or empty for none.
	if ( isset( $data['same_day_cutoff'] ) ) {
		$cut                        = trim( (string) $data['same_day_cutoff'] );
		$current['same_day_cutoff'] = ( preg_match( '/^(\d{1,2})[:.](\d{2})$/', $cut, $m ) && (int) $m[1] < 24 && (int) $m[2] < 60 ) ? sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] ) : '';
	}
	// Fixed sittings: a list, or text such as "18:00, 20:00" / "18.00 20:00".
	if ( isset( $data['fixed_times'] ) ) {
		$raw   = is_array( $data['fixed_times'] ) ? $data['fixed_times'] : preg_split( '/[\s,;]+/', (string) $data['fixed_times'] );
		$times = array();
		foreach ( (array) $raw as $t ) {
			if ( preg_match( '/^(\d{1,2})[:.](\d{2})$/', trim( (string) $t ), $m ) && (int) $m[1] < 24 && (int) $m[2] < 60 ) {
				$times[] = sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
			}
		}
		$times = array_values( array_unique( $times ) );
		sort( $times );
		$current['fixed_times'] = array_slice( $times, 0, 24 );
	}

	// Extras: the restaurant's own questions, blocks and the pre-order note.
	if ( isset( $data['questions'] ) || isset( $data['blocks'] ) ) {
		require_once DINEKIT_DIR . 'includes/bookings/extras.php';
		if ( isset( $data['questions'] ) ) {
			$current['questions'] = \DineKit\Bookings\Extras\clean_questions( $data['questions'] );
		}
		if ( isset( $data['blocks'] ) ) {
			$current['blocks'] = \DineKit\Bookings\Extras\clean_blocks( $data['blocks'] );
		}
	}
	if ( isset( $data['preorder_note'] ) ) {
		$current['preorder_note'] = mb_substr( sanitize_textarea_field( (string) $data['preorder_note'] ), 0, 500 );
	}

	update_option( OPTION, $current );
	return $current;
}

/**
 * Currency symbol from the plugin's general settings (fallback £).
 *
 * @return string
 */
function currency() {
	if ( is_readable( DINEKIT_DIR . 'includes/settings.php' ) ) {
		require_once DINEKIT_DIR . 'includes/settings.php';
		if ( function_exists( '\\DineKit\\Settings\\get' ) ) {
			$s = \DineKit\Settings\get();
			if ( ! empty( $s['currency'] ) ) {
				return (string) $s['currency'];
			}
		}
	}
	return '£';
}

/**
 * The subset of settings safe to expose to the public booking widget.
 *
 * @return array<string,mixed>
 */
function public_config() {
	$s = get();
	return array(
		'onlineEnabled' => (bool) $s['online_enabled'],
		'autoConfirm'   => (bool) $s['auto_confirm'],
		'allowWaitlist' => (bool) $s['allow_waitlist'],
		'minParty'      => (int) $s['min_party'],
		'maxParty'      => (int) $s['max_party'],
		'minNotice'     => (int) $s['min_notice'],
		'maxDaysAhead'  => (int) $s['max_days_ahead'],
		'slotInterval'  => (int) $s['slot_interval'],
		'openTime'      => (string) $s['open_time'],
		'closeTime'     => (string) $s['close_time'],
		'depositOver'   => (int) $s['deposit_over'],
		'depositAmount' => (int) $s['deposit_amount'],
		'currency'      => currency(),
	);
}

/**
 * Darken a #rrggbb color by a factor (0–1) — used for the widget's hover shade.
 *
 * @param string $hex    Color.
 * @param float  $factor Amount to darken (0.15 = 15%).
 * @return string
 */
function darken( $hex, $factor = 0.15 ) {
	$hex = ltrim( (string) $hex, '#' );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	if ( 6 !== strlen( $hex ) ) {
		return '#4338ca';
	}
	$out = '#';
	foreach ( str_split( $hex, 2 ) as $part ) {
		$out .= str_pad( dechex( (int) round( hexdec( $part ) * ( 1 - $factor ) ) ), 2, '0', STR_PAD_LEFT );
	}
	return $out;
}

/**
 * "r, g, b" channels of a #rrggbb color — used to build the focus-ring rgba().
 *
 * @param string $hex Color.
 * @return string
 */
function rgb_channels( $hex ) {
	$hex = ltrim( (string) $hex, '#' );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	if ( 6 !== strlen( $hex ) ) {
		return '79, 70, 229';
	}
	$parts = array_map( 'hexdec', str_split( $hex, 2 ) );
	return implode( ', ', $parts );
}

/**
 * Inline CSS custom-property overrides for the widget root, from the branding
 * settings. Returns '' when everything is still at its default.
 *
 * @return string style attribute value (no quotes).
 */
function widget_style_vars() {
	$s    = get();
	$vars = array(
		'--dkb-accent'      => (string) $s['widget_accent'],
		'--dkb-accent-dark' => darken( (string) $s['widget_accent'] ),
		'--dkb-accent-rgb'  => rgb_channels( (string) $s['widget_accent'] ),
		'--dkb-radius'      => (int) $s['widget_radius'] . 'px',
	);
	if ( 'inherit' === $s['widget_font'] ) {
		$vars['--dkb-font'] = 'inherit';
	}
	$css = '';
	foreach ( $vars as $name => $value ) {
		$css .= $name . ':' . $value . ';';
	}
	return $css;
}

/**
 * Whether a party of the given size needs a deposit.
 *
 * @param int $party Party size.
 * @return bool
 */
function needs_deposit( $party ) {
	$s = get();
	return $s['deposit_over'] > 0 && (int) $party >= (int) $s['deposit_over'];
}
