<?php
/**
 * Reporting — analytics over a date range (covers, revenue, top dishes, busiest
 * times, sources) and the printable pre-shift service sheet for a single day.
 * Read-only, assembled from booking/order/event data. No custom tables.
 *
 * @package DineKit
 */

namespace DineKit\Reports;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Currency bits for the client formatter.
 *
 * @return array<string,string>
 */
function currency() {
	require_once DINEKIT_DIR . 'includes/settings.php';
	$s = \DineKit\Settings\get();
	return array(
		'currency'    => (string) $s['currency'],
		'currencyPos' => 'after' === $s['currencyPosition'] ? 'after' : 'before',
	);
}

/**
 * Bookings whose dinekit_date falls in [from, to].
 *
 * @param string $from Y-m-d.
 * @param string $to   Y-m-d.
 * @return \WP_Post[]
 */
function bookings_between( $from, $to ) {
	$q = new \WP_Query(
		array(
			'post_type'      => 'dinekit_booking',
			'post_status'    => 'publish',
			'posts_per_page' => 2000,
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => 'dinekit_date',
					'value'   => array( $from, $to ),
					'compare' => 'BETWEEN',
					'type'    => 'DATE',
				),
			),
		)
	);
	return $q->posts;
}

/**
 * The tax on an order's original sale. Uses the copy kept when it was paid
 * (or rebuilt from its lines). An order refunded before 1.2.31, whose refunds
 * carry no tax of their own, keeps the old after-refunds figure so nothing is
 * taken off twice.
 *
 * @param int $order_id Order id.
 * @return array<string,mixed>|null
 */
function sale_tax( $order_id ) {
	require_once DINEKIT_DIR . 'includes/tax.php';
	$refunded = (float) get_post_meta( $order_id, 'dinekit_order_refunded', true ) > 0
		|| in_array( (string) get_post_meta( $order_id, 'dinekit_order_payment', true ), array( 'refunded', 'part_refunded' ), true );
	if ( ! $refunded ) {
		return \DineKit\Tax\summary( $order_id );
	}
	require_once DINEKIT_DIR . 'includes/ledger.php';
	foreach ( \DineKit\Ledger\for_order( $order_id ) as $r ) {
		if ( 'refund' === $r['kind'] && ! is_array( $r['tax'] ) ) {
			return \DineKit\Tax\summary( $order_id ); // Older refund: no tax record.
		}
	}
	$snap = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tax_sale', true ), true );
	return is_array( $snap ) && ! empty( $snap['summary'] ) ? $snap['summary'] : \DineKit\Tax\summary( $order_id, true );
}

/**
 * Add tax summary rows into a by-rate map.
 *
 * @param array<string,array<string,mixed>> $map  Map, by reference.
 * @param array<int,array<string,mixed>>    $rows Rows (gross, net, tax).
 * @return void
 */
function add_tax_rows( &$map, $rows ) {
	foreach ( (array) $rows as $row ) {
		$key = $row['id'] . '|' . $row['rate'];
		if ( ! isset( $map[ $key ] ) ) {
			$map[ $key ] = array(
				'name'  => $row['name'],
				'rate'  => (float) $row['rate'],
				'gross' => 0.0,
				'net'   => 0.0,
				'tax'   => 0.0,
			);
		}
		$map[ $key ]['gross'] += (float) $row['gross'];
		$map[ $key ]['net']   += (float) $row['net'];
		$map[ $key ]['tax']   += (float) $row['tax'];
	}
}

/**
 * A by-rate map as output rows, lowest rate first.
 *
 * @param array<string,array<string,mixed>> $map Map.
 * @return array<int,array<string,mixed>>
 */
function tax_rows_out( $map ) {
	$out = array();
	foreach ( $map as $row ) {
		$out[] = array(
			'name'  => $row['name'],
			'rate'  => $row['rate'],
			'gross' => number_format( $row['gross'], 2, '.', '' ),
			'net'   => number_format( $row['net'], 2, '.', '' ),
			'tax'   => number_format( $row['tax'], 2, '.', '' ),
		);
	}
	usort(
		$out,
		static function ( $a, $b ) {
			return $a['rate'] <=> $b['rate'];
		}
	);
	return $out;
}

/**
 * Money taken and refunded between two dates (site time, inclusive), from
 * the payment ledger: a payment counts on the day it was taken, a refund or
 * removal on the day it was made. Also fills the tax taken back by refunds.
 *
 * @param string                            $from       Y-m-d.
 * @param string                            $to         Y-m-d.
 * @param array<string,array<string,mixed>> $refund_map By-rate refund tax, by reference.
 * @return array<string,mixed>
 */
function money_between( $from, $to, &$refund_map ) {
	require_once DINEKIT_DIR . 'includes/ledger.php';
	$ids  = get_posts(
		array(
			'post_type'   => \DineKit\Ledger\POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => 5000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- a report needs every record in its dates (ids only).
			'fields'      => 'ids',
			// Offline cash can be recorded a little after it was taken.
			'date_query'  => array(
				array(
					'after'     => gmdate( 'Y-m-d', strtotime( $from ) - 2 * DAY_IN_SECONDS ),
					'before'    => gmdate( 'Y-m-d 23:59:59', strtotime( $to ) + 2 * DAY_IN_SECONDS ),
					'inclusive' => true,
				),
			),
		)
	);
	$recs = array();
	foreach ( $ids as $id ) {
		$r = \DineKit\Ledger\get( $id );
		if ( $r ) {
			$recs[ $r['id'] ] = $r;
		}
	}
	$local = static function ( $iso ) {
		return '' === $iso ? '' : get_date_from_gmt( str_replace( array( 'T', 'Z' ), array( ' ', '' ), $iso ), 'Y-m-d' );
	};
	$out   = array(
		'taken'      => 0.0,
		'refunds'    => 0.0,
		'net'        => 0.0,
		'unreceived' => 0.0,
		'methods'    => array(),
	);
	foreach ( $recs as $r ) {
		$day = 'payment' === $r['kind'] ? $local( $r['taken_at'] ) : $local( $r['recorded_at'] );
		if ( $day < $from || $day > $to ) {
			continue;
		}
		$amt = (float) $r['amount'];
		if ( 'payment' === $r['kind'] ) {
			if ( $r['received'] ) {
				$out['taken']                  += $amt;
				$out['methods'][ $r['method'] ] = ( $out['methods'][ $r['method'] ] ?? 0 ) + $amt;
			} else {
				$out['unreceived'] += $amt;
			}
		} elseif ( 'void' === $r['kind'] ) {
			// A removed payment: off the day it was removed. Its original may be
			// outside the range, so look it up.
			$orig = $recs[ $r['links_to'] ] ?? \DineKit\Ledger\get( (int) $r['links_to'] );
			if ( $orig && $orig['received'] ) {
				$out['taken']                     -= $amt;
				$out['methods'][ $orig['method'] ] = ( $out['methods'][ $orig['method'] ] ?? 0 ) - $amt;
			} elseif ( $orig ) {
				$out['unreceived'] -= $amt;
			}
		} elseif ( 'refund' === $r['kind'] ) {
			$out['refunds'] += $amt;
			if ( is_array( $r['tax'] ) ) {
				add_tax_rows( $refund_map, $r['tax']['rows'] ?? array() );
			}
		}
	}
	$out['net'] = $out['taken'] - $out['refunds'];
	foreach ( array( 'taken', 'refunds', 'net', 'unreceived' ) as $k ) {
		$out[ $k ] = number_format( $out[ $k ], 2, '.', '' );
	}
	foreach ( $out['methods'] as $m => $v ) {
		$out['methods'][ $m ] = number_format( $v, 2, '.', '' );
	}
	return $out;
}

/**
 * Analytics aggregate for a date range.
 *
 * @param string $from      Y-m-d.
 * @param string $to        Y-m-d (inclusive).
 * @param bool   $with_prev Also aggregate the preceding period of equal length
 *                          (one level only — the recursive call passes false).
 * @return array<string,mixed>
 */
function range_data( $from, $to, $with_prev = true ) {
	// Seed a day-by-day map so quiet days still show on the chart.
	$per_day = array();
	$start   = strtotime( $from );
	$end     = strtotime( $to );
	for ( $t = $start; $t <= $end; $t += DAY_IN_SECONDS ) {
		$per_day[ gmdate( 'Y-m-d', $t ) ] = array(
			'covers'   => 0,
			'revenue'  => 0.0,
			'orders'   => 0,
			'bookings' => 0,
		);
	}

	/* ---- Bookings ---- */
	$covers     = 0;
	$party_sum  = 0;
	$party_n    = 0;
	$confirmed  = 0;
	$no_show    = 0;
	$cancelled  = 0;
	$by_source  = array();
	$by_weekday = array_fill( 0, 7, 0 );
	$by_hour    = array();

	foreach ( bookings_between( $from, $to ) as $post ) {
		$status = (string) get_post_meta( $post->ID, 'dinekit_status', true );
		$party  = (int) get_post_meta( $post->ID, 'dinekit_party', true );
		$date   = (string) get_post_meta( $post->ID, 'dinekit_date', true );
		$source = (string) get_post_meta( $post->ID, 'dinekit_source', true );
		$source = '' !== $source ? $source : 'admin';

		if ( 'no_show' === $status ) {
			++$no_show;
			continue;
		}
		if ( 'cancelled' === $status ) {
			++$cancelled;
			continue;
		}

		++$confirmed;
		$covers    += $party;
		$party_sum += $party;
		++$party_n;
		$by_source[ $source ] = ( $by_source[ $source ] ?? 0 ) + 1;

		if ( isset( $per_day[ $date ] ) ) {
			$per_day[ $date ]['covers']   += $party;
			$per_day[ $date ]['bookings'] += 1;
		}
		$ts = strtotime( $date );
		if ( $ts ) {
			$by_weekday[ (int) gmdate( 'w', $ts ) ] += $party;
		}
		$hour = (int) substr( (string) get_post_meta( $post->ID, 'dinekit_time', true ), 0, 2 );
		if ( $hour >= 0 && $hour <= 23 ) {
			$by_hour[ $hour ] = ( $by_hour[ $hour ] ?? 0 ) + $party;
		}
	}

	/* ---- Orders (revenue + top dishes) ---- */
	require_once DINEKIT_DIR . 'includes/tax.php';
	$revenue     = 0.0;
	$orders_n    = 0;
	$dish_map    = array();
	$tax_map     = array();
	$charges     = array(
		'service'  => 0.0,
		'tips'     => 0.0,
		'discount' => 0.0,
	);
	$order_posts = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 2000,
			'no_found_rows'  => true,
		)
	);
	foreach ( $order_posts as $post ) {
		$date = get_post_time( 'Y-m-d', false, $post );
		if ( $date < $from || $date > $to ) {
			continue;
		}
		if ( 'cancelled' === (string) get_post_meta( $post->ID, 'dinekit_order_status', true ) ) {
			continue;
		}
		$total    = (float) get_post_meta( $post->ID, 'dinekit_order_total', true );
		$revenue += $total;
		++$orders_n;
		if ( isset( $per_day[ $date ] ) ) {
			$per_day[ $date ]['revenue'] += $total;
			$per_day[ $date ]['orders']  += 1;
		}
		// Tax on the original sale, by rate, on the order's date. Refunds are
		// taken off on the day they were made (below).
		if ( $with_prev ) {
			$summary = sale_tax( $post->ID );
			add_tax_rows( $tax_map, $summary ? $summary['rows'] : array() );
			$charges['service']  += (float) get_post_meta( $post->ID, 'dinekit_order_service', true );
			$charges['tips']     += (float) get_post_meta( $post->ID, 'dinekit_order_tip', true );
			$charges['discount'] += (float) get_post_meta( $post->ID, 'dinekit_order_discount', true );
		}
		$lines = json_decode( (string) get_post_meta( $post->ID, 'dinekit_order_items', true ), true );
		foreach ( (array) $lines as $line ) {
			$title = (string) ( $line['title'] ?? '' );
			if ( '' === $title ) {
				continue;
			}
			if ( ! isset( $dish_map[ $title ] ) ) {
				$dish_map[ $title ] = array(
					'title'   => $title,
					'qty'     => 0,
					'revenue' => 0.0,
				);
			}
			$dish_map[ $title ]['qty']     += (int) ( $line['qty'] ?? 1 );
			$dish_map[ $title ]['revenue'] += (float) ( $line['lineTotal'] ?? 0 );
		}
	}

	// Top dishes by quantity.
	usort(
		$dish_map,
		static function ( $a, $b ) {
			return $b['qty'] <=> $a['qty'];
		}
	);
	$top_dishes = array_slice( array_values( $dish_map ), 0, 10 );
	foreach ( $top_dishes as &$d ) {
		$d['revenue'] = number_format( $d['revenue'], 2, '.', '' );
	}
	unset( $d );

	// Money actually taken and refunded, on the day it happened (payment ledger),
	// and the tax each refund in the range took back.
	$money      = null;
	$refund_map = array();
	if ( $with_prev ) {
		$money = money_between( $from, $to, $refund_map );
	}
	$net_map = $tax_map;
	foreach ( $refund_map as $key => $row ) {
		if ( ! isset( $net_map[ $key ] ) ) {
			$net_map[ $key ]          = $row;
			$net_map[ $key ]['gross'] = 0.0;
			$net_map[ $key ]['net']   = 0.0;
			$net_map[ $key ]['tax']   = 0.0;
		}
		foreach ( array( 'gross', 'net', 'tax' ) as $k ) {
			$net_map[ $key ][ $k ] -= $row[ $k ];
		}
	}
	// Tax by rate, lowest rate first. Empty when no order in the range carries tax.
	$tax_rows     = tax_rows_out( $tax_map );
	$tax_refunds  = tax_rows_out( $refund_map );
	$tax_net_rows = $tax_refunds ? tax_rows_out( $net_map ) : $tax_rows;

	// Shape per-day for the client (ordered array).
	$days = array();
	foreach ( $per_day as $date => $row ) {
		$days[] = array(
			'date'     => $date,
			'covers'   => $row['covers'],
			'revenue'  => number_format( $row['revenue'], 2, '.', '' ),
			'orders'   => $row['orders'],
			'bookings' => $row['bookings'],
		);
	}

	// Busiest hour.
	$busiest_hour = null;
	if ( $by_hour ) {
		ksort( $by_hour );
		arsort( $by_hour );
		$busiest_hour = (int) array_key_first( $by_hour );
	}

	$sources = array();
	arsort( $by_source );
	foreach ( $by_source as $name => $n ) {
		$sources[] = array(
			'source' => $name,
			'count'  => $n,
		);
	}

	$span_days   = max( 1, (int) round( ( $end - $start ) / DAY_IN_SECONDS ) + 1 );
	$total_seats = $confirmed + $no_show;

	// Preceding period of the same length, for the KPI delta badges.
	$prev = null;
	if ( $with_prev ) {
		$prev_to   = gmdate( 'Y-m-d', $start - DAY_IN_SECONDS );
		$prev_from = gmdate( 'Y-m-d', $start - $span_days * DAY_IN_SECONDS );
		$prev_full = range_data( $prev_from, $prev_to, false );
		$prev      = array(
			'covers'   => $prev_full['covers'],
			'bookings' => $prev_full['bookings'],
			'revenue'  => $prev_full['revenue'],
			'orders'   => $prev_full['orders'],
		);
	}

	return array_merge(
		currency(),
		array(
			'prev'         => $prev,
			'from'         => $from,
			'to'           => $to,
			'covers'       => $covers,
			'bookings'     => $confirmed,
			'avgParty'     => $party_n ? round( $party_sum / $party_n, 1 ) : 0,
			'noShow'       => $no_show,
			'cancelled'    => $cancelled,
			'noShowRate'   => $total_seats ? (int) round( ( $no_show / $total_seats ) * 100 ) : 0,
			'revenue'      => number_format( $revenue, 2, '.', '' ),
			'orders'       => $orders_n,
			'avgOrder'     => $orders_n ? number_format( $revenue / $orders_n, 2, '.', '' ) : '0.00',
			'coversPerDay' => round( $covers / $span_days, 1 ),
			'perDay'       => $days,
			'topDishes'    => $top_dishes,
			// Tax on sales (orders dated in the range, as sold), tax taken back by
			// refunds made in the range, and what is left.
			'tax'          => $tax_rows,
			'taxRefunds'   => $tax_refunds,
			'taxNet'       => $tax_net_rows,
			// Orders dated in the range: service charges, tips and discounts.
			'charges'      => array_map(
				static function ( $v ) {
					return number_format( $v, 2, '.', '' );
				},
				$charges
			),
			// Money taken and refunded in the range, from the payment ledger.
			'money'        => $money,
			'sources'      => $sources,
			'byWeekday'    => array_values( $by_weekday ),
			'busiestHour'  => $busiest_hour,
		)
	);
}

/**
 * The pre-shift service sheet for one day: the FOH/kitchen briefing — every
 * booking with party, table, allergies, VIP flag and notes, plus the day's
 * events and an aggregated allergen alert list.
 *
 * @param string $date Y-m-d.
 * @return array<string,mixed>
 */
function service_sheet( $date ) {
	require_once DINEKIT_DIR . 'includes/guests.php';

	$covers    = 0;
	$rows      = array();
	$allergens = array();

	$posts = new \WP_Query(
		array(
			'post_type'      => 'dinekit_booking',
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => 'dinekit_date',
					'value' => $date,
				),
			),
		)
	);
	foreach ( $posts->posts as $post ) {
		$status = (string) get_post_meta( $post->ID, 'dinekit_status', true );
		if ( in_array( $status, array( 'cancelled', 'no_show' ), true ) ) {
			continue;
		}
		$party    = (int) get_post_meta( $post->ID, 'dinekit_party', true );
		$name     = (string) get_post_meta( $post->ID, 'dinekit_name', true );
		$email    = (string) get_post_meta( $post->ID, 'dinekit_email', true );
		$table_id = (int) get_post_meta( $post->ID, 'dinekit_table_id', true );
		$combo_id = (int) get_post_meta( $post->ID, 'dinekit_combo_id', true );
		$profile  = \DineKit\Guests\get_profile( $email, $name );

		$covers += $party;
		if ( '' !== $profile['allergens'] ) {
			foreach ( preg_split( '/[,;]+/', $profile['allergens'] ) as $a ) {
				$a = trim( $a );
				if ( '' !== $a ) {
					$allergens[ strtolower( $a ) ] = $a;
				}
			}
		}

		$rows[] = array(
			'time'      => (string) get_post_meta( $post->ID, 'dinekit_time', true ),
			'name'      => $name,
			'party'     => $party,
			'phone'     => (string) get_post_meta( $post->ID, 'dinekit_phone', true ),
			'table'     => $combo_id ? get_the_title( $combo_id ) : ( $table_id ? get_the_title( $table_id ) : '' ),
			'status'    => $status,
			'notes'     => (string) get_post_meta( $post->ID, 'dinekit_notes', true ),
			'vip'       => $profile['vip'],
			'tags'      => $profile['tags'],
			'allergens' => $profile['allergens'],
			'guestNote' => $profile['notes'],
		);
	}
	usort(
		$rows,
		static function ( $a, $b ) {
			return strcmp( $a['time'], $b['time'] );
		}
	);

	// Covers per hour, for the prep summary.
	$prep = array();
	foreach ( $rows as $r ) {
		$hour          = (int) substr( $r['time'], 0, 2 );
		$prep[ $hour ] = ( $prep[ $hour ] ?? 0 ) + $r['party'];
	}
	ksort( $prep );
	$prep_rows = array();
	foreach ( $prep as $hour => $c ) {
		$prep_rows[] = array(
			'hour'   => sprintf( '%02d:00', $hour ),
			'covers' => $c,
		);
	}

	/* ---- Events that day ---- */
	$events = array();
	foreach ( get_posts(
		array(
			'post_type'      => 'dinekit_event',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'no_found_rows'  => true,
		)
	) as $post ) {
		if ( (string) get_post_meta( $post->ID, 'dinekit_event_date', true ) !== $date ) {
			continue;
		}
		$events[] = array(
			'name' => $post->post_title,
			'time' => (string) get_post_meta( $post->ID, 'dinekit_event_time', true ),
		);
	}

	return array(
		'date'          => $date,
		'covers'        => $covers,
		'bookings'      => count( $rows ),
		'rows'          => $rows,
		'prep'          => $prep_rows,
		'events'        => $events,
		'allergenAlert' => array_values( $allergens ),
	);
}
