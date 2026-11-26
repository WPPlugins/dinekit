import { __, sprintf } from './i18n';

// Reasons for a discount, a complimentary item or a refund (same keys as the
// server's Ordering\adjustment_reasons()). Read when shown, so a receipt in its own
// language gets its own words.
export const ADJUST_REASONS = [
	{ key: 'complaint', get label() { return __( 'Customer complaint' ); } },
	{ key: 'quality', get label() { return __( 'Food quality' ); } },
	{ key: 'wrong_item', get label() { return __( 'Wrong item' ); } },
	{ key: 'staff_mistake', get label() { return __( 'Staff mistake' ); } },
	{ key: 'cancelled', get label() { return __( 'Order cancelled' ); } },
	{ key: 'promotion', get label() { return __( 'Promotion' ); } },
	{ key: 'other', get label() { return __( 'Other' ); } },
];

// "Customer complaint: soup was cold" (or '' when no reason was given).
export function reasonText( a ) {
	const r = ADJUST_REASONS.find( ( x ) => x.key === ( ( a && ( a.reasonCode || a.reason_code ) ) || '' ) );
	const note = String( ( a && a.note ) || '' ).trim();
	if ( r && note ) {
		return r.label + ': ' + note;
	}
	return r ? r.label : note;
}

// How an adjustment reads on the bill and the receipt.
export function adjustmentLabel( a ) {
	if ( 'comp' === a.kind ) {
		return sprintf( __( 'Complimentary: %1$s× %2$s' ), a.qty || 1, a.title || '' );
	}
	if ( 'loyalty' === a.kind ) {
		return a.points ? sprintf( __( 'Loyalty points (%s pts)' ), a.points ) : __( 'Loyalty points' );
	}
	return Number( a.pct ) > 0 ? sprintf( __( 'Discount %s%%' ), Number( a.pct ) ) : __( 'Discount' );
}

// Mirrors Ordering\save_adjustments(): complimentary items follow their line
// (and go with it), a percentage discount follows the food still charged, and
// the discount is their sum, never more than the food. Used offline so a
// removed line can't leave its comp behind.
export function syncAdjustments( order ) {
	const list = Array.isArray( order.adjustments ) ? order.adjustments : null;
	if ( ! list ) {
		return order;
	}
	const r2 = ( n ) => Math.round( ( Number( n ) || 0 ) * 100 ) / 100;
	const items = order.items || [];
	const byUid = {};
	items.forEach( ( li ) => { if ( li.uid ) { byUid[ li.uid ] = li; } } );
	const out = [];
	const comped = {};
	list.forEach( ( a ) => {
		if ( 'comp' !== a.kind ) {
			return;
		}
		const li = byUid[ a.line ];
		if ( ! li || li.refunded || comped[ a.line ] ) {
			return;
		}
		comped[ a.line ] = true;
		out.push( { ...a, amount: r2( li.lineTotal ).toFixed( 2 ), title: li.title, qty: li.qty } );
	} );
	const nextItems = items.map( ( li ) => {
		const is = !! ( li.uid && comped[ li.uid ] );
		if ( is === !! li.comped ) {
			return li;
		}
		const copy = { ...li };
		if ( is ) {
			copy.comped = true;
		} else {
			delete copy.comped;
		}
		return copy;
	} );
	const food = nextItems.reduce( ( s, li ) => s + ( li.comped || li.refunded ? 0 : Number( li.lineTotal ) || 0 ), 0 );
	let left = food;
	list.forEach( ( a ) => {
		if ( ! [ 'discount', 'loyalty' ].includes( a.kind ) ) {
			return;
		}
		let amt = Number( a.pct ) > 0 ? r2( food * Math.min( 100, Number( a.pct ) ) / 100 ) : r2( a.amount );
		amt = Math.min( Math.max( 0, amt ), Math.max( 0, left ) );
		left -= amt;
		if ( amt > 0 ) {
			out.push( { ...a, amount: amt.toFixed( 2 ) } );
		}
	} );
	const sum = out.reduce( ( s, a ) => s + Number( a.amount ), 0 );
	return { ...order, items: nextItems, adjustments: out, discount: r2( sum ).toFixed( 2 ) };
}
