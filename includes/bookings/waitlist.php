<?php
/**
 * Waitlist: when a table frees (a booking is cancelled, marked no-show, or
 * finishes early), look at the guests penciled in for that day and either
 * tell the first one who now fits, or confirm their booking and tell them.
 *
 * Off by default (Booking settings, "When a table frees up"). Runs once at the
 * end of the request that freed the table, never on page loads.
 *
 * @package DineKit
 */

namespace DineKit\Bookings\Waitlist;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Days to check at the end of this request.
 *
 * @var array<string,bool>
 */
$GLOBALS['dinekit_waitlist_days'] = array();

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'added_post_meta', __NAMESPACE__ . '\\on_meta', 10, 4 );
	add_action( 'updated_post_meta', __NAMESPACE__ . '\\on_meta', 10, 4 );
	add_action( 'shutdown', __NAMESPACE__ . '\\run_queued' );
}

/**
 * The setting: 'off', 'tell' or 'confirm'.
 *
 * @return string
 */
function mode() {
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	$m = (string) ( \DineKit\Bookings\Settings\get()['waitlist_auto'] ?? 'off' );
	return in_array( $m, array( 'tell', 'confirm' ), true ) ? $m : 'off';
}

/**
 * A booking's status changed to one that frees its table: check its day.
 *
 * @param int    $meta_id Meta id.
 * @param int    $post_id Post id.
 * @param string $key     Meta key.
 * @param mixed  $value   New value.
 * @return void
 */
function on_meta( $meta_id, $post_id, $key, $value ) {
	unset( $meta_id );
	if ( 'dinekit_status' !== $key || ! in_array( (string) $value, array( 'cancelled', 'no_show', 'completed' ), true ) ) {
		return;
	}
	if ( 'dinekit_booking' !== get_post_type( $post_id ) ) {
		return;
	}
	$date = (string) get_post_meta( $post_id, 'dinekit_date', true );
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
		$GLOBALS['dinekit_waitlist_days'][ $date ] = true;
	}
}

/**
 * End of request: check each queued day once.
 *
 * @return void
 */
function run_queued() {
	$days = isset( $GLOBALS['dinekit_waitlist_days'] ) ? array_keys( (array) $GLOBALS['dinekit_waitlist_days'] ) : array();
	if ( empty( $days ) || 'off' === mode() ) {
		return;
	}
	$GLOBALS['dinekit_waitlist_days'] = array();
	foreach ( $days as $date ) {
		check_day( $date );
	}
}

/**
 * Guests penciled in (no table) for a day, first come first served.
 *
 * @param string $date Y-m-d.
 * @return int[] Booking ids.
 */
function waiting_on( $date ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_booking',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one day's bookings.
				array(
					'key'   => 'dinekit_date',
					'value' => $date,
				),
				array(
					'key'   => 'dinekit_status',
					'value' => 'provisional',
				),
			),
		)
	);
	$out = array();
	foreach ( $ids as $id ) {
		if ( get_post_meta( $id, 'dinekit_archived', true ) ) {
			continue;
		}
		if ( (int) get_post_meta( $id, 'dinekit_table_id', true ) || (int) get_post_meta( $id, 'dinekit_combo_id', true ) ) {
			continue; // Penciled in on a table by staff: not waiting for one.
		}
		$out[] = (int) $id;
	}
	return $out;
}

/**
 * Check one day's waitlist against the tables now free.
 *
 * @param string $date Y-m-d.
 * @return int[] Bookings told or confirmed.
 */
function check_day( $date ) {
	$mode = mode();
	if ( 'off' === $mode || $date < current_time( 'Y-m-d' ) ) {
		return array();
	}
	require_once DINEKIT_DIR . 'includes/bookings/availability.php';
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	$cap   = (int) \DineKit\Bookings\Settings\get()['covers_per_hour'];
	$now   = current_time( 'H:i' );
	$today = current_time( 'Y-m-d' );
	$done  = array();
	foreach ( waiting_on( $date ) as $id ) {
		$time  = substr( (string) get_post_meta( $id, 'dinekit_time', true ), 0, 5 );
		$party = max( 1, (int) get_post_meta( $id, 'dinekit_party', true ) );
		if ( $date === $today && $time <= $now ) {
			continue;
		}
		if ( 'tell' === $mode && get_post_meta( $id, 'dinekit_waitlist_told', true ) ) {
			continue;
		}
		if ( ! \DineKit\Bookings\Availability\is_slot_available( $date, $time, $party, $cap ) ) {
			continue;
		}
		if ( 'confirm' === $mode ) {
			if ( confirm( $id, $date, $time, $party ) ) {
				$done[] = $id;
			}
			continue; // The next guest may fit a different table.
		}
		tell( $id );
		$done[] = $id;
		break; // One free table, one guest told; staff decide from there.
	}
	return $done;
}

/**
 * Give a waiting guest the free table, confirm the booking and tell them.
 *
 * @param int    $id    Booking id.
 * @param string $date  Y-m-d.
 * @param string $time  H:i.
 * @param int    $party Party size.
 * @return bool
 */
function confirm( $id, $date, $time, $party ) {
	$tables = \DineKit\Bookings\Availability\available_tables( $date, $time, $party, $id );
	$table  = $tables ? (int) $tables[0]['id'] : 0;
	$combo  = 0;
	if ( ! $table ) {
		$combos = \DineKit\Bookings\Availability\available_combos( $date, $time, $party, $id );
		$combo  = $combos ? (int) $combos[0]['id'] : 0;
	}
	if ( ! $table && ! $combo ) {
		return false;
	}
	update_post_meta( $id, 'dinekit_table_id', $table );
	update_post_meta( $id, 'dinekit_combo_id', $combo );
	update_post_meta( $id, 'dinekit_status', 'confirmed' );
	\DineKit\Bookings\log_event( $id, __( 'A table came free: confirmed from the waitlist automatically', 'dinekit' ) );
	require_once DINEKIT_DIR . 'includes/bookings/emails.php';
	\DineKit\Bookings\Emails\status_changed( $id, 'confirmed' );
	require_once DINEKIT_DIR . 'includes/sms.php';
	\DineKit\SMS\booking_confirmed( $id );
	require_once DINEKIT_DIR . 'includes/activity.php';
	/* translators: %s: guest name. */
	\DineKit\Activity\log( 'booking', sprintf( __( 'Confirmed from the waitlist — %s', 'dinekit' ), (string) get_post_meta( $id, 'dinekit_name', true ) ) );
	require_once DINEKIT_DIR . 'includes/bookings/rest.php';
	/** This action is documented in includes/bookings/rest.php */
	do_action( 'dinekit_booking_status_changed', (int) $id, 'confirmed', 'provisional', \DineKit\Bookings\Rest\booking_response( (int) $id ) );
	return true;
}

/**
 * Tell a waiting guest a table has come free, and ask them to get in touch.
 *
 * @param int $id Booking id.
 * @return void
 */
function tell( $id ) {
	update_post_meta( $id, 'dinekit_waitlist_told', current_time( 'c' ) );
	\DineKit\Bookings\log_event( $id, __( 'A table came free: the guest was told', 'dinekit' ) );
	$send = static function () use ( $id ) {
		require_once DINEKIT_DIR . 'includes/hours.php';
		$name  = (string) get_post_meta( $id, 'dinekit_name', true );
		$date  = (string) get_post_meta( $id, 'dinekit_date', true );
		$time  = \DineKit\Hours\format_time( (string) get_post_meta( $id, 'dinekit_time', true ) );
		$venue = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$when  = date_i18n( (string) get_option( 'date_format' ), (int) strtotime( $date . ' 12:00:00' ) ) . ' ' . $time;
		$email = (string) get_post_meta( $id, 'dinekit_email', true );
		if ( is_email( $email ) ) {
			require_once DINEKIT_DIR . 'includes/emails.php';
			\DineKit\Emails\send(
				$email,
				/* translators: %s: restaurant name. */
				sprintf( __( 'A table has come free at %s', 'dinekit' ), $venue ),
				'<p>' . esc_html(
					/* translators: 1: guest name, 2: date and time. */
					sprintf( __( 'Hello %1$s, good news: a table has come free for your waitlist request on %2$s.', 'dinekit' ), $name, $when )
				) . '</p><p>' . esc_html__( 'Please reply to this email or call us to take it. Tables are offered to the waitlist in order, so it may go to the next guest if we do not hear from you.', 'dinekit' ) . '</p>'
			);
		}
		require_once DINEKIT_DIR . 'includes/sms.php';
		$phone = (string) get_post_meta( $id, 'dinekit_phone', true );
		if ( '' !== trim( $phone ) && \DineKit\SMS\configured() && ! empty( \DineKit\SMS\get_settings()['waitlist'] ) ) {
			\DineKit\SMS\send(
				$phone,
				/* translators: 1: restaurant name, 2: date and time. */
				sprintf( __( '%1$s: a table has come free for your waitlist request on %2$s. Please call us or reply to our email to take it.', 'dinekit' ), $venue, $when ),
				__( 'waitlist table free', 'dinekit' )
			);
		}
	};
	if ( function_exists( '\DineKit\Languages\with_language' ) ) {
		\DineKit\Languages\with_language( \DineKit\Languages\guest_language_of( (int) $id ), $send );
	} else {
		$send();
	}
}
