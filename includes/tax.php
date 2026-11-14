<?php
/**
 * Tax (VAT/GST/sales tax) on orders, plus the business details printed on
 * receipts.
 *
 * Rates are the restaurant's own: a name and a percentage, nothing hard-coded
 * for any country. By default menu prices include tax and DineKit works out
 * the tax inside each price. A restaurant can instead have tax added on top
 * (North American style); each order remembers which way it was made. Nothing
 * changes for a restaurant that hasn't added a rate.
 *
 * Which rate a dish uses: its own rate, else its section's, else that
 * section's menu's, else the default rate. A paid option uses its own rate,
 * else its group's, else the dish's.
 *
 * Every order line keeps the rates it was sold at (`tax` on the line: the
 * per-unit amount at each rate). An order's tax summary is always rebuilt from
 * those stored figures, never from today's settings, so changing a rate later
 * never rewrites past orders.
 *
 * @package DineKit
 */

namespace DineKit\Tax;

defined( 'ABSPATH' ) || exit;

const OPTION = 'dinekit_tax';
const META   = 'dinekit_tax_rate';

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	// Fix the rate for service charge and delivery fee on each new order.
	add_action( 'save_post_dinekit_order', __NAMESPACE__ . '\\stamp_order', 10, 3 );
}

/**
 * Defaults.
 *
 * @return array<string,mixed>
 */
function defaults() {
	return array(
		'rates'           => array(), // Each rate has an id, a name and a percentage.
		'default_rate'    => '',      // Rate id used when nothing more specific is set.
		'charge_rate'     => '',      // Rate id for service charge + delivery fee ('' = default rate).
		'prices'          => 'inclusive', // 'inclusive' = menu prices include tax; 'exclusive' = tax is added on top.
		'receipt_numbers' => false,    // Give each paid order a receipt number (see includes/receipts.php).
		'receipt_prefix'  => '',       // Printed before the number, e.g. "R-".
		'legal_name'      => '',
		'company_no'      => '',
		'tax_no'          => '',
		'reg_address'     => '',
		'phone'           => '',
		'email'           => '',
	);
}

/**
 * A rate id: "tr_" + lowercase letters/digits, or ''.
 *
 * @param mixed $id Raw.
 * @return string
 */
function clean_id( $id ) {
	$id = is_scalar( $id ) ? (string) $id : '';
	return preg_match( '/^tr_[a-z0-9]{4,20}$/', $id ) ? $id : '';
}

/**
 * Saved settings over defaults.
 *
 * @return array<string,mixed>
 */
function settings() {
	$s = get_option( OPTION );
	return is_array( $s ) ? array_merge( defaults(), $s ) : defaults();
}

/**
 * Rates keyed by id.
 *
 * @return array<string,array{id:string,name:string,rate:float}>
 */
function rates() {
	$out = array();
	foreach ( (array) settings()['rates'] as $r ) {
		if ( is_array( $r ) && '' !== clean_id( $r['id'] ?? '' ) ) {
			$out[ $r['id'] ] = array(
				'id'   => (string) $r['id'],
				'name' => (string) ( $r['name'] ?? '' ),
				'rate' => (float) ( $r['rate'] ?? 0 ),
			);
		}
	}
	return $out;
}

/**
 * True once the restaurant has added at least one rate.
 *
 * @return bool
 */
function active() {
	return ! empty( rates() );
}

/**
 * True when tax is added on top of menu prices (and a rate exists). Only
 * decides how NEW orders are made: each order keeps the way it was made.
 *
 * @return bool
 */
function exclusive() {
	return active() && 'exclusive' === settings()['prices'];
}

/**
 * True when this order was made with tax added on top of its prices.
 *
 * @param int $order_id Order id.
 * @return bool
 */
function order_exclusive( $order_id ) {
	return 'exclusive' === (string) get_post_meta( (int) $order_id, 'dinekit_order_tax_mode', true );
}

/**
 * What a browser needs to show the tax that will be added on top of prices
 * (rate percentages + the rate for service charge and delivery fee), or null
 * when prices include tax. Display only: the server always decides.
 *
 * @return array{rates:array<string,float>,charge:string}|null
 */
function client_config() {
	if ( ! exclusive() ) {
		return null;
	}
	$s     = settings();
	$rates = array();
	foreach ( rates() as $id => $r ) {
		$rates[ $id ] = $r['rate'];
	}
	return array(
		'rates'  => $rates,
		'charge' => '' !== $s['charge_rate'] ? (string) $s['charge_rate'] : (string) $s['default_rate'],
	);
}

/**
 * The rate fixed on an order for its service charge and delivery fee.
 *
 * @param int $order_id Order id.
 * @return array{id:string,name:string,rate:float}
 */
function charge_rate( $order_id ) {
	$r = json_decode( (string) get_post_meta( (int) $order_id, 'dinekit_order_charge_tax', true ), true );
	if ( ! is_array( $r ) || empty( $r['id'] ) || 'none' === $r['id'] ) {
		return array(
			'id'   => 'none',
			'name' => __( 'No tax', 'dinekit' ),
			'rate' => 0.0,
		);
	}
	return array(
		'id'   => (string) $r['id'],
		'name' => (string) ( $r['name'] ?? '' ),
		'rate' => (float) ( $r['rate'] ?? 0 ),
	);
}

/**
 * The tax added on top of an order's prices: 0 for an order whose prices
 * include tax (every order made before this setting existed).
 *
 * @param int $order_id Order id.
 * @return float
 */
function added( $order_id ) {
	if ( ! order_exclusive( $order_id ) ) {
		return 0.0;
	}
	$t = summary( $order_id );
	return $t ? (float) $t['tax'] : 0.0;
}

/**
 * The tax added on top of some of an order's lines (for a partial refund),
 * at the rates stored on those lines. 0 for a tax-inclusive order.
 *
 * @param int                             $order_id Order id.
 * @param array<int,array<string,mixed>>  $lines    Order lines.
 * @return float
 */
function lines_added( $order_id, $lines ) {
	if ( ! order_exclusive( $order_id ) ) {
		return 0.0;
	}
	$tax = 0.0;
	foreach ( $lines as $li ) {
		if ( empty( $li['tax'] ) || ! is_array( $li['tax'] ) ) {
			continue;
		}
		$sum = 0.0;
		foreach ( $li['tax'] as $part ) {
			$sum += (float) $part['unit'];
		}
		$qty   = max( 1, (int) ( $li['qty'] ?? 1 ) );
		$scale = $sum > 0 ? (float) ( $li['lineTotal'] ?? 0 ) / ( $sum * $qty ) : 0;
		foreach ( $li['tax'] as $part ) {
			$tax += (float) $part['unit'] * $qty * $scale * (float) $part['rate'] / 100;
		}
	}
	return round( $tax, 2 );
}

/**
 * Sanitize + save (patch semantics: only keys sent change).
 *
 * @param array<string,mixed> $input Raw.
 * @return array<string,mixed> Saved settings.
 */
function save( $input ) {
	$input = (array) $input;
	$s     = settings();
	foreach ( array( 'legal_name', 'company_no', 'tax_no', 'phone' ) as $k ) {
		if ( isset( $input[ $k ] ) ) {
			$s[ $k ] = substr( sanitize_text_field( (string) $input[ $k ] ), 0, 120 );
		}
	}
	if ( isset( $input['email'] ) ) {
		$s['email'] = sanitize_email( (string) $input['email'] );
	}
	if ( isset( $input['prices'] ) ) {
		$s['prices'] = 'exclusive' === $input['prices'] ? 'exclusive' : 'inclusive';
	}
	if ( isset( $input['receipt_numbers'] ) ) {
		$s['receipt_numbers'] = rest_sanitize_boolean( $input['receipt_numbers'] );
	}
	if ( isset( $input['receipt_prefix'] ) ) {
		$s['receipt_prefix'] = substr( preg_replace( '/[^A-Za-z0-9\-\/_.]/', '', (string) $input['receipt_prefix'] ), 0, 12 );
	}
	if ( isset( $input['reg_address'] ) ) {
		$s['reg_address'] = substr( sanitize_textarea_field( (string) $input['reg_address'] ), 0, 300 );
	}
	if ( isset( $input['rates'] ) && is_array( $input['rates'] ) ) {
		$rates = array();
		foreach ( $input['rates'] as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$name = substr( sanitize_text_field( (string) ( $r['name'] ?? '' ) ), 0, 60 );
			// A row just added and not filled in yet is not a rate.
			if ( '' === $name && '' === trim( (string) ( $r['rate'] ?? '' ) ) ) {
				continue;
			}
			$pct = round( max( 0, min( 100, (float) str_replace( ',', '.', (string) ( $r['rate'] ?? 0 ) ) ) ), 3 );
			$id  = clean_id( $r['id'] ?? '' );
			if ( '' === $id ) {
				$id = 'tr_' . strtolower( wp_generate_password( 8, false ) );
			}
			if ( '' === $name ) {
				/* translators: %s: tax percentage. */
				$name = sprintf( __( 'Tax %s%%', 'dinekit' ), rtrim( rtrim( number_format( $pct, 3, '.', '' ), '0' ), '.' ) );
			}
			$rates[] = array(
				'id'   => $id,
				'name' => $name,
				'rate' => $pct,
			);
		}
		$s['rates'] = array_slice( $rates, 0, 20 );
	}
	$ids = wp_list_pluck( $s['rates'], 'id' );
	foreach ( array( 'default_rate', 'charge_rate' ) as $k ) {
		if ( isset( $input[ $k ] ) ) {
			$s[ $k ] = clean_id( $input[ $k ] );
		}
		if ( '' !== $s[ $k ] && ! in_array( $s[ $k ], $ids, true ) ) {
			$s[ $k ] = '';
		}
	}
	// The first rate added becomes the default, so tax starts working at once.
	if ( '' === $s['default_rate'] && ! empty( $ids ) ) {
		$s['default_rate'] = $ids[0];
	}
	update_option( OPTION, $s, false );
	return $s;
}

/**
 * The rate row for an id, or null.
 *
 * @param string $id Rate id.
 * @return array{id:string,name:string,rate:float}|null
 */
function rate( $id ) {
	$all = rates();
	return isset( $all[ (string) $id ] ) ? $all[ (string) $id ] : null;
}

/**
 * The rate set directly on a menu or section term ('' = inherit).
 *
 * @param int $term_id Term id.
 * @return string
 */
function term_rate( $term_id ) {
	$id = clean_id( get_term_meta( (int) $term_id, META, true ) );
	return ( '' !== $id && rate( $id ) ) ? $id : '';
}

/**
 * The rate id a dish is sold at ('' = no rate applies).
 *
 * @param int $item_id Menu item id.
 * @return string
 */
function item_rate_id( $item_id ) {
	$own = clean_id( get_post_meta( (int) $item_id, META, true ) );
	if ( '' !== $own && rate( $own ) ) {
		return $own;
	}
	$sections = wp_get_object_terms( (int) $item_id, 'dinekit_section', array( 'orderby' => 'term_id' ) );
	foreach ( is_wp_error( $sections ) ? array() : $sections as $sec ) {
		$r = term_rate( $sec->term_id );
		if ( '' !== $r ) {
			return $r;
		}
		$menu = (int) get_term_meta( $sec->term_id, 'dinekit_section_menu', true );
		if ( $menu ) {
			$r = term_rate( $menu );
			if ( '' !== $r ) {
				return $r;
			}
		}
	}
	$menus = wp_get_object_terms( (int) $item_id, 'dinekit_menu', array( 'orderby' => 'term_id' ) );
	foreach ( is_wp_error( $menus ) ? array() : $menus as $menu ) {
		$r = term_rate( $menu->term_id );
		if ( '' !== $r ) {
			return $r;
		}
	}
	$def = (string) settings()['default_rate'];
	return rate( $def ) ? $def : '';
}

/**
 * The per-unit tax split of one order line, for storing on the line: the
 * part of the price at each rate. Empty when no rates are set up, so orders
 * on a site without tax stay exactly as they were.
 *
 * @param int                             $item_id Menu item id.
 * @param float                           $base    Unit price before options.
 * @param array<int,array<string,mixed>>  $parts   Chosen paid options: {price, tax (rate id or '')}.
 * @return array<int,array{id:string,name:string,rate:float,unit:float}>
 */
function line_split( $item_id, $base, $parts ) {
	if ( ! active() ) {
		return array();
	}
	$dish   = item_rate_id( $item_id );
	$bucket = array();
	$add    = function ( $rid, $amount ) use ( &$bucket ) {
		$row = rate( $rid );
		$key = $row ? $row['id'] : 'none';
		if ( ! isset( $bucket[ $key ] ) ) {
			$bucket[ $key ] = array(
				'id'   => $key,
				'name' => $row ? $row['name'] : __( 'No tax', 'dinekit' ),
				'rate' => $row ? $row['rate'] : 0.0,
				'unit' => 0.0,
			);
		}
		$bucket[ $key ]['unit'] += (float) $amount;
	};
	$add( $dish, $base );
	foreach ( $parts as $p ) {
		if ( 0.0 === (float) $p['price'] ) {
			continue;
		}
		$rid = clean_id( $p['tax'] ?? '' );
		$add( ( '' !== $rid && rate( $rid ) ) ? $rid : $dish, (float) $p['price'] );
	}
	foreach ( $bucket as $k => $b ) {
		$bucket[ $k ]['unit'] = round( $b['unit'], 4 );
	}
	return array_values( $bucket );
}

/**
 * On a new order, store the rate for service charge and delivery fee as it is
 * today, so a later change of settings can't alter this order's tax.
 *
 * @param int      $post_id Order id.
 * @param \WP_Post $post    Post.
 * @param bool     $update  Whether this is an update.
 * @return void
 */
function stamp_order( $post_id, $post, $update ) {
	if ( $update || ! active() || '' !== (string) get_post_meta( $post_id, 'dinekit_order_charge_tax', true ) ) {
		return;
	}
	$s = settings();
	if ( 'exclusive' === $s['prices'] ) {
		update_post_meta( $post_id, 'dinekit_order_tax_mode', 'exclusive' );
	}
	$row = rate( '' !== $s['charge_rate'] ? $s['charge_rate'] : $s['default_rate'] );
	update_post_meta( $post_id, 'dinekit_order_charge_tax', wp_slash( wp_json_encode( $row ? $row : array( 'id' => 'none' ) ) ) );
}

/**
 * Split a tax-inclusive gross amount at a percentage.
 *
 * @param float $gross Gross.
 * @param float $rate  Percent.
 * @return array{net:float,tax:float}
 */
function split_gross( $gross, $rate ) {
	$net = $rate > 0 ? round( $gross / ( 1 + $rate / 100 ), 2 ) : round( $gross, 2 );
	return array(
		'net' => $net,
		'tax' => round( $gross - $net, 2 ),
	);
}

/**
 * Complimentary items on an order: line uid => amount.
 *
 * @param int $order_id Order id.
 * @return array<string,float>
 */
function comp_amounts( $order_id ) {
	$list = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_adjustments', true ), true );
	$out  = array();
	foreach ( is_array( $list ) ? $list : array() as $a ) {
		if ( 'comp' === ( $a['kind'] ?? '' ) && ! empty( $a['line'] ) ) {
			$out[ (string) $a['line'] ] = (float) ( $a['amount'] ?? 0 );
		}
	}
	return $out;
}

/**
 * The share of what was charged that the bill's discount took off (0 to 1),
 * not counting complimentary items. A partial refund gives back each line's
 * price less this share: the price the guest really paid for it.
 *
 * @param int $order_id Order id.
 * @return float
 */
function discount_fraction( $order_id ) {
	$discount = (float) get_post_meta( $order_id, 'dinekit_order_discount', true );
	if ( $discount <= 0 ) {
		return 0.0;
	}
	$comps = comp_amounts( $order_id );
	$items = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
	$food  = 0.0;
	$base  = 0.0;
	$comp  = 0.0;
	foreach ( is_array( $items ) ? $items : array() as $li ) {
		$line_total = (float) ( $li['lineTotal'] ?? 0 );
		$food      += $line_total;
		if ( isset( $li['uid'] ) && isset( $comps[ (string) $li['uid'] ] ) && empty( $li['refunded'] ) ) {
			$comp += $line_total;
		} else {
			$base += $line_total;
		}
	}
	$base += max( 0, (float) get_post_meta( $order_id, 'dinekit_order_total', true ) - $food ) + (float) get_post_meta( $order_id, 'dinekit_order_service', true );
	$rest  = max( 0, $discount - $comp );
	return $base > 0 ? min( 1, $rest / $base ) : 0.0;
}

/**
 * The tax summary of an order, from the figures stored on it.
 *
 * Food lines use their stored split (refunded lines left out). Service charge
 * and delivery fee use the rate fixed when the order was made. A discount is
 * shared across rates in proportion to their amounts. Tips carry no tax.
 * Null when the order holds no tax information (made before rates were set
 * up, or on a site without tax).
 *
 * Each row also says where its amount came from: food (food), service charge
 * and delivery (charges) and its share of the discount (discount), so the
 * allocation can be reconstructed later.
 *
 * @param int  $order_id         Order id.
 * @param bool $include_refunded True = the original sale, refunded lines included.
 * @return array<string,mixed>|null
 */
function summary( $order_id, $include_refunded = false ) {
	$items     = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
	$items     = is_array( $items ) ? $items : array();
	$rows      = array();
	$found     = false;
	$food      = 0.0;
	$put       = function ( $r, $amount, $part = 'food' ) use ( &$rows ) {
		$key = (string) $r['id'];
		if ( ! isset( $rows[ $key ] ) ) {
			$rows[ $key ] = array(
				'id'       => $key,
				'name'     => (string) $r['name'],
				'rate'     => (float) $r['rate'],
				'gross'    => 0.0,
				'food'     => 0.0,
				'charges'  => 0.0,
				'discount' => 0.0,
			);
		}
		$rows[ $key ]['gross'] += $amount;
		$rows[ $key ][ $part ] += $amount;
	};
	$comps     = comp_amounts( $order_id );
	$comp_sum  = 0.0;
	$comp_rows = array();
	$base_food = 0.0; // Food that was charged for, refunded lines included.
	foreach ( $items as $li ) {
		$line_total = (float) ( $li['lineTotal'] ?? 0 );
		$food      += $line_total;
		// A complimentary item is part of the sale at no charge: its own rates
		// carry its discount, so the tax on it comes off exactly.
		$is_comp = isset( $li['uid'] ) && isset( $comps[ (string) $li['uid'] ] ) && empty( $li['refunded'] );
		if ( $is_comp ) {
			$comp_sum += $line_total;
		} else {
			$base_food += $line_total;
		}
		$parts = array();
		if ( empty( $li['tax'] ) || ! is_array( $li['tax'] ) ) {
			if ( $line_total > 0 ) {
				$parts[] = array(
					array(
						'id'   => 'none',
						'name' => __( 'No tax', 'dinekit' ),
						'rate' => 0,
					),
					$line_total,
				);
			}
		} else {
			$found = true;
			$sum   = 0.0;
			foreach ( $li['tax'] as $part ) {
				$sum += (float) $part['unit'];
			}
			$qty = max( 1, (int) ( $li['qty'] ?? 1 ) );
			// Scale to the line's real total so the parts always add up to it.
			$scale = $sum > 0 ? $line_total / ( $sum * $qty ) : 0;
			foreach ( $li['tax'] as $part ) {
				$parts[] = array( $part, (float) $part['unit'] * $qty * $scale );
			}
		}
		if ( ! $include_refunded && ! empty( $li['refunded'] ) ) {
			continue;
		}
		foreach ( $parts as $pa ) {
			$put( $pa[0], $pa[1] );
			if ( $is_comp ) {
				$key               = (string) $pa[0]['id'];
				$comp_rows[ $key ] = ( $comp_rows[ $key ] ?? 0.0 ) + $pa[1];
			}
		}
	}
	if ( ! $found ) {
		return null;
	}
	foreach ( $comp_rows as $key => $amt ) {
		$rows[ $key ]['gross']    -= $amt;
		$rows[ $key ]['discount'] += $amt;
	}

	// Service charge + any delivery fee (the part of the total that isn't food).
	$charge_rate = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_charge_tax', true ), true );
	if ( ! is_array( $charge_rate ) || empty( $charge_rate['id'] ) || 'none' === $charge_rate['id'] ) {
		$charge_rate = array(
			'id'   => 'none',
			'name' => __( 'No tax', 'dinekit' ),
			'rate' => 0,
		);
	}
	$charges = max( 0, (float) get_post_meta( $order_id, 'dinekit_order_total', true ) - $food ) + (float) get_post_meta( $order_id, 'dinekit_order_service', true );
	if ( $charges > 0 ) {
		$put( $charge_rate, $charges, 'charges' );
	}

	// The rest of the discount (manual discounts, loyalty) is shared out in
	// proportion to everything charged for. It was given on the whole bill, so a
	// refunded line takes its share with it rather than leaving it on the rest.
	$discount = max( 0, (float) get_post_meta( $order_id, 'dinekit_order_discount', true ) - $comp_sum );
	$gross    = 0.0;
	foreach ( $rows as $r ) {
		$gross += $r['gross'];
	}
	$base = $base_food + $charges;
	if ( $discount > 0 && $gross > 0 && $base > 0 ) {
		$target = round( min( $discount, $base ) * min( 1, $gross / $base ), 2 );
		$left   = min( $target, $gross );
		$keys   = array_keys( $rows );
		foreach ( $keys as $i => $k ) {
			$share                   = ( count( $keys ) - 1 === $i ) ? $left : round( $target * $rows[ $k ]['gross'] / $gross, 2 );
			$share                   = max( 0, min( $share, $rows[ $k ]['gross'], $left ) );
			$rows[ $k ]['gross']    -= $share;
			$rows[ $k ]['discount'] += $share;
			$left                   -= $share;
		}
	}

	$exclusive = order_exclusive( $order_id );
	$out       = array();
	$totals    = array(
		'gross' => 0.0,
		'net'   => 0.0,
		'tax'   => 0.0,
	);
	foreach ( $rows as $r ) {
		$g = round( $r['gross'], 2 );
		if ( $exclusive ) {
			// The amounts are before tax: tax goes on top, per rate.
			$tax   = round( $g * $r['rate'] / 100, 2 );
			$split = array(
				'net' => $g,
				'tax' => $tax,
			);
			$g     = round( $g + $tax, 2 );
		} else {
			$split = split_gross( $g, $r['rate'] );
		}
		$out[]            = array(
			'id'       => $r['id'],
			'name'     => $r['name'],
			'rate'     => $r['rate'],
			'gross'    => number_format( $g, 2, '.', '' ),
			'net'      => number_format( $split['net'], 2, '.', '' ),
			'tax'      => number_format( $split['tax'], 2, '.', '' ),
			'food'     => number_format( $r['food'], 2, '.', '' ),
			'charges'  => number_format( $r['charges'], 2, '.', '' ),
			'discount' => number_format( $r['discount'], 2, '.', '' ),
		);
		$totals['gross'] += $g;
		$totals['net']   += $split['net'];
		$totals['tax']   += $split['tax'];
	}
	usort(
		$out,
		function ( $a, $b ) {
			return $a['rate'] <=> $b['rate'];
		}
	);
	return array(
		'rows'      => $out,
		'exclusive' => $exclusive,
		'gross'     => number_format( $totals['gross'], 2, '.', '' ),
		'net'       => number_format( $totals['net'], 2, '.', '' ),
		'tax'       => number_format( $totals['tax'], 2, '.', '' ),
	);
}

/**
 * Business details for receipts (only the filled-in ones), or [].
 *
 * @return array<string,string>
 */
function business() {
	$s   = settings();
	$out = array();
	foreach ( array( 'legal_name', 'company_no', 'tax_no', 'reg_address', 'phone', 'email' ) as $k ) {
		if ( '' !== trim( (string) $s[ $k ] ) ) {
			$out[ $k ] = (string) $s[ $k ];
		}
	}
	if ( empty( $out ) ) {
		return $out; // Receipts stay exactly as they were.
	}
	// With details filled in, a receipt also carries the trading name and the
	// restaurant's address from Settings.
	require_once DINEKIT_DIR . 'includes/settings.php';
	$set     = \DineKit\Settings\get();
	$address = array_filter(
		array(
			(string) $set['addr_street'],
			trim( (string) $set['addr_postcode'] . ' ' . (string) $set['addr_city'] ),
		)
	);
	$out     = array(
		'name'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		'address' => implode( ', ', $address ),
	) + $out;
	return array_filter( $out, 'strlen' );
}

/**
 * Who may change tax settings: whoever may change settings.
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
	// Just the rate names, for the dish editor (anyone who can edit dishes).
	register_rest_route(
		'dinekit/v1',
		'/tax/rates',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function () {
				return rest_ensure_response( array_values( rates() ) );
			},
			'permission_callback' => static function () {
				return current_user_can( 'edit_posts' );
			},
		)
	);
	register_rest_route(
		'dinekit/v1',
		'/tax',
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
}

/**
 * The settings plus every menu and section with the rate set on it.
 *
 * @return array<string,mixed>
 */
function payload() {
	$menus = array();
	$terms = get_terms(
		array(
			'taxonomy'   => 'dinekit_menu',
			'hide_empty' => false,
		)
	);
	foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
		$menus[] = array(
			'id'   => (int) $t->term_id,
			'name' => $t->name,
			'rate' => term_rate( $t->term_id ),
		);
	}
	$sections = array();
	$terms    = get_terms(
		array(
			'taxonomy'   => 'dinekit_section',
			'hide_empty' => false,
		)
	);
	foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
		$sections[] = array(
			'id'   => (int) $t->term_id,
			'name' => $t->name,
			'menu' => (int) get_term_meta( $t->term_id, 'dinekit_section_menu', true ),
			'rate' => term_rate( $t->term_id ),
		);
	}
	return array(
		'settings' => settings(),
		'menus'    => $menus,
		'sections' => $sections,
	);
}

/**
 * GET /tax.
 *
 * @return \WP_REST_Response
 */
function rest_get() {
	return rest_ensure_response( payload() );
}

/**
 * POST /tax. Body: any settings keys, plus optional `menus` / `sections`
 * maps of term id => rate id ('' clears it).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function rest_save( $request ) {
	$body = (array) $request->get_json_params();
	if ( empty( $body ) ) {
		$body = (array) $request->get_params();
	}
	save( $body );
	foreach ( array(
		'menus'    => 'dinekit_menu',
		'sections' => 'dinekit_section',
	) as $key => $taxonomy ) {
		if ( empty( $body[ $key ] ) || ! is_array( $body[ $key ] ) ) {
			continue;
		}
		foreach ( $body[ $key ] as $term_id => $rid ) {
			$term = get_term( (int) $term_id, $taxonomy );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$rid = clean_id( $rid );
			if ( '' !== $rid && rate( $rid ) ) {
				update_term_meta( $term->term_id, META, $rid );
			} else {
				delete_term_meta( $term->term_id, META );
			}
		}
	}
	return rest_ensure_response( payload() );
}
