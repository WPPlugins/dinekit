<?php
/**
 * Receipt numbers and the reprint log.
 *
 * Off until the restaurant switches on "Number my receipts" (Settings → Tax
 * and receipts). Then each order gets the next receipt number the moment it is
 * fully paid, from one counter that never repeats or goes back. The number is
 * kept on the order for good, whatever happens to the order later.
 *
 * Every time a receipt is sent to a printer or emailed (the moment staff start
 * the print: DineKit can't see whether paper came out) it is written to the order's
 * receipt log (when, who, how). The first print is the original; any later
 * print is marked COPY on the paper itself.
 *
 * Integrations: action `dinekit_receipt_issued` ( int $order_id, string $receipt_no ).
 *
 * @package DineKit
 */

namespace DineKit\Receipts;

defined( 'ABSPATH' ) || exit;

const COUNTER  = 'dinekit_receipt_counter';
const META_NO  = 'dinekit_order_receipt_no';
const META_AT  = 'dinekit_order_receipt_at';
const META_LOG = 'dinekit_order_receipt_log';

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	// Any payment saved to the ledger may be the one that settles the bill.
	add_action( 'dinekit_payment_recorded', __NAMESPACE__ . '\\on_payment', 20, 2 );
	// A number that could not be issued at payment time is retried.
	add_action( 'dinekit_receipt_retry', __NAMESPACE__ . '\\retry' );
}

/**
 * True when the restaurant numbers its receipts.
 *
 * @return bool
 */
function enabled() {
	require_once DINEKIT_DIR . 'includes/tax.php';
	return ! empty( \DineKit\Tax\settings()['receipt_numbers'] );
}

/**
 * Receipt number as printed: the prefix plus at least six digits.
 *
 * @param int $n Counter value.
 * @return string
 */
function format( $n ) {
	require_once DINEKIT_DIR . 'includes/tax.php';
	return (string) \DineKit\Tax\settings()['receipt_prefix'] . str_pad( (string) (int) $n, 6, '0', STR_PAD_LEFT );
}

/**
 * The next counter value, in one database statement so two tills paying at
 * the same moment can never get the same number.
 *
 * @return int
 */
function next_counter() {
	global $wpdb;
	if ( false === get_option( COUNTER ) ) {
		add_option( COUNTER, 0, '', 'no' );
	}
	$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( CAST( option_value AS UNSIGNED ) + 1 ) WHERE option_name = %s", COUNTER ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$n    = $done ? (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_delete( COUNTER, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	// No fallback: a number taken any other way could be handed out twice.
	// 0 means "not now"; issue() tries again shortly.
	return $n > 0 ? $n : 0;
}

/**
 * Give an order its receipt number if it has none yet.
 *
 * Fails safe: two tills paying at once are kept apart by a per-order database
 * lock, and the number is only announced (action `dinekit_receipt_issued`)
 * after it has been read back from the database. If the lock, the counter or
 * the save fails, the order is left without a number, nothing is announced,
 * and DineKit tries again a minute later (WP-Cron), up to 30 times. A failed
 * attempt can leave a gap in the sequence, never a duplicate.
 *
 * @param int $order_id Order id.
 * @return string The receipt number ('' when numbering is off or not issued yet).
 */
function issue( $order_id ) {
	global $wpdb;
	$order_id = (int) $order_id;
	$have     = (string) get_post_meta( $order_id, META_NO, true );
	if ( '' !== $have || ! enabled() || 'dinekit_order' !== get_post_type( $order_id ) ) {
		return $have;
	}
	$lock = 'dinekit_receipt_' . $order_id;
	$got  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( 1 !== $got ) {
		retry_later( $order_id, __( 'Receipt number not issued yet (the order was busy). Trying again shortly.', 'dinekit' ) );
		return '';
	}
	wp_cache_delete( $order_id, 'post_meta' );
	$have = (string) get_post_meta( $order_id, META_NO, true );
	if ( '' === $have ) {
		$n = next_counter();
		if ( $n < 1 ) {
			retry_later( $order_id, __( 'Receipt number not issued yet (the counter could not be updated). Trying again shortly.', 'dinekit' ) );
		} else {
			$number = format( $n );
			update_post_meta( $order_id, META_NO, $number );
			update_post_meta( $order_id, META_AT, gmdate( 'Y-m-d\TH:i:s\Z' ) );
			// Read it back from the database itself before telling anyone.
			wp_cache_delete( $order_id, 'post_meta' );
			if ( (string) get_post_meta( $order_id, META_NO, true ) === $number ) {
				$have = $number;
				delete_post_meta( $order_id, 'dinekit_order_receipt_tries' );
				/**
				 * An order has been given its receipt number (once per order,
				 * fired only after the number is saved).
				 *
				 * @param int    $order_id   Order id.
				 * @param string $receipt_no Receipt number as printed.
				 */
				do_action( 'dinekit_receipt_issued', $order_id, $have );
			} else {
				delete_post_meta( $order_id, META_AT );
				retry_later( $order_id, __( 'Receipt number not issued yet (it could not be saved). Trying again shortly.', 'dinekit' ) );
			}
		}
	}
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $have;
}

/**
 * Note a failed attempt on the order and try again in a minute.
 *
 * @param int    $order_id Order id.
 * @param string $why      What happened, for the order's history.
 * @return void
 */
function retry_later( $order_id, $why ) {
	$tries = (int) get_post_meta( $order_id, 'dinekit_order_receipt_tries', true ) + 1;
	update_post_meta( $order_id, 'dinekit_order_receipt_tries', $tries );
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	if ( $tries > 30 ) {
		\DineKit\Ordering\log_event( $order_id, __( 'Receipt number could not be issued after 30 tries. Printing the receipt will try again.', 'dinekit' ) );
		return;
	}
	if ( 1 === $tries ) {
		\DineKit\Ordering\log_event( $order_id, $why );
	}
	if ( ! wp_next_scheduled( 'dinekit_receipt_retry', array( $order_id ) ) ) {
		wp_schedule_single_event( time() + 60, 'dinekit_receipt_retry', array( $order_id ) );
	}
}

/**
 * WP-Cron retry for an order still waiting for its number.
 *
 * @param int $order_id Order id.
 * @return void
 */
function retry( $order_id ) {
	issue( (int) $order_id );
}

/**
 * After a payment is saved: number the receipt once the bill is covered.
 *
 * @param int                 $id     Ledger record id.
 * @param array<string,mixed> $record Ledger record.
 * @return void
 */
function on_payment( $id, $record ) {
	$order_id = (int) ( $record['order_id'] ?? 0 );
	if ( ! $order_id || ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	$paid    = 0.0;
	foreach ( is_array( $tenders ) ? $tenders : array() as $t ) {
		$paid += (float) ( $t['amount'] ?? 0 );
	}
	$grand = \DineKit\Ordering\grand_total( $order_id );
	if ( $grand > 0 && round( $paid - $grand, 2 ) >= 0 ) {
		issue( $order_id );
	}
}

/**
 * The receipt log of an order, oldest first.
 *
 * @param int $order_id Order id.
 * @return array<int,array<string,mixed>>
 */
function log_for( $order_id ) {
	$log = json_decode( (string) get_post_meta( (int) $order_id, META_LOG, true ), true );
	return is_array( $log ) ? $log : array();
}

/**
 * Write one print or email of a receipt to the order's log.
 *
 * @param int    $order_id Order id.
 * @param string $how      'print' or 'email'.
 * @return array<string,mixed> The entry, with `copy` true for a reprint.
 */
function log_receipt( $order_id, $how ) {
	$how     = 'email' === $how ? 'email' : 'print';
	$log     = log_for( $order_id );
	$printed = 0;
	foreach ( $log as $e ) {
		if ( 'print' === ( $e['how'] ?? '' ) ) {
			++$printed;
		}
	}
	$user  = wp_get_current_user();
	$entry = array(
		'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'how'     => $how,
		'copy'    => 'print' === $how && $printed > 0,
		'user'    => (int) $user->ID,
		'by'      => $user->ID ? (string) $user->display_name : '',
		'receipt' => (string) get_post_meta( (int) $order_id, META_NO, true ),
	);
	$log[] = $entry;
	update_post_meta( (int) $order_id, META_LOG, wp_slash( wp_json_encode( array_slice( $log, -100 ) ) ) );
	return $entry;
}

/**
 * The receipt fields for the order REST response.
 *
 * @param int $order_id Order id.
 * @return array<string,mixed>
 */
function response_fields( $order_id ) {
	return array(
		'receiptNo'     => (string) get_post_meta( (int) $order_id, META_NO, true ),
		'receiptIssued' => (string) get_post_meta( (int) $order_id, META_AT, true ),
		'receiptLog'    => log_for( $order_id ),
	);
}

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	register_rest_route(
		'dinekit/v1',
		'/orders/(?P<id>\d+)/receipt',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_log',
			'permission_callback' => static function () {
				require_once DINEKIT_DIR . 'includes/access.php';
				return \DineKit\Access\can( 'orders' );
			},
		)
	);
}

/**
 * POST /orders/<id>/receipt — record a print (body: how=print|email). A paid
 * order without a number yet gets one first. Returns the entry plus the
 * order's receipt fields, so the till knows whether to print COPY.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_log( $request ) {
	$id = (int) $request['id'];
	if ( 'dinekit_order' !== get_post_type( $id ) ) {
		return new \WP_Error( 'dinekit_order_missing', __( 'Order not found.', 'dinekit' ), array( 'status' => 404 ) );
	}
	if ( enabled() && '' === (string) get_post_meta( $id, META_NO, true ) ) {
		on_payment( 0, array( 'order_id' => $id ) );
	}
	$entry = log_receipt( $id, (string) $request->get_param( 'how' ) );
	return rest_ensure_response( array( 'entry' => $entry ) + response_fields( $id ) );
}
