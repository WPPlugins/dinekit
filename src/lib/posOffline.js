// Offline mirror of the order maths, for the POS pad only.
//
// The server is and stays the authority on money: every queued write is replayed
// through the same REST routes, and `Ordering\recompute()` prices it again from
// the database. This module exists purely so the pad can keep SHOWING a correct
// running total while the line is down — it must mirror recompute() faithfully
// (see includes/ordering/ordering.php), but nothing here is ever trusted.
//
// Anything folded in locally is marked `unsynced` so the UI can flag it and the
// replay can clear it.

import { __ } from './i18n';
import { syncAdjustments } from './adjustments';
import { roundCash } from './cashRounding';
import { priceNumber } from './numbers';

const round2 = ( n ) => Math.round( ( Number( n ) || 0 ) * 100 ) / 100;
const fixed2 = ( n ) => round2( n ).toFixed( 2 );

// id → menu item, built from the /pos/menu payload the pad already holds.
export function indexMenu( sections ) {
	const map = new Map();
	( sections || [] ).forEach( ( sec ) => {
		( sec.items || [] ).forEach( ( item ) => map.set( Number( item.id ), item ) );
	} );
	return map;
}

// Price one pad line the way recompute() would. Returns null for an item we
// can't price offline (unknown or 86'd) — the caller refuses the line rather
// than guessing, because a wrong price on a bill is worse than a blocked tap.
export function mirrorLine( menuIndex, line ) {
	const item = menuIndex.get( Number( line.itemId ) );
	if ( ! item || item.available === false ) {
		return null;
	}
	const qty = Math.max( 1, Math.min( 20, Number( line.qty ) || 1 ) );
	const prices = item.prices || [];
	const row = prices[ Number( line.priceIndex ) || 0 ] || prices[ 0 ] || {};
	let unit = priceNumber( row.amount );

	const mods = item.modifiers || [];
	const chosen = [];
	const removed = [];
	// Tax parts per unit by rate id, like Tax\line_split(). Only present when
	// the venue adds tax on top of prices (the menu then carries `tax` ids).
	const taxParts = {};
	const taxed = undefined !== item.tax;
	const putTax = ( rid, amount ) => {
		const key = rid || 'none';
		taxParts[ key ] = ( taxParts[ key ] || 0 ) + amount;
	};
	if ( taxed ) {
		putTax( item.tax, unit );
	}

	Object.keys( line.choices || {} ).forEach( ( gi ) => {
		const group = mods[ Number( gi ) ];
		if ( ! group || 'choose' !== group.type ) {
			return;
		}
		( line.choices[ gi ] || [] ).forEach( ( oi ) => {
			const opt = ( group.options || [] )[ Number( oi ) ];
			if ( opt ) {
				const optPrice = priceNumber( opt.price );
				unit += optPrice;
				if ( taxed && optPrice ) {
					putTax( opt.tax || group.tax || item.tax, optPrice );
				}
				chosen.push( { group: group.name, label: opt.label, price: optPrice } );
			}
		} );
	} );
	Object.keys( line.removed || {} ).forEach( ( gi ) => {
		const group = mods[ Number( gi ) ];
		if ( ! group || 'remove' !== group.type ) {
			return;
		}
		( line.removed[ gi ] || [] ).forEach( ( oi ) => {
			const opt = ( group.options || [] )[ Number( oi ) ];
			if ( opt ) {
				removed.push( opt.label );
			}
		} );
	} );

	return {
		itemId: Number( item.id ),
		title: item.title,
		qty,
		priceLabel: row.label || '',
		unit: round2( unit ),
		lineTotal: round2( unit * qty ),
		chosen,
		removed,
		station: 'bar' === item.station ? 'bar' : 'kitchen',
		seat: Number( line.seat ) || 0,
		course: line.course || '',
		fired: !! line.fired,
		uid: line.uid || '',
		unsynced: true,
		...( taxed ? { tax: Object.keys( taxParts ).map( ( id ) => ( { id, unit: taxParts[ id ] } ) ) } : {} ),
	};
}

// Tax added on top of prices, mirroring Tax\summary() for an order made that
// way (0 otherwise): lines grouped by rate, service charge at the order's
// charge rate, any discount shared out in proportion, tax rounded per rate.
export function taxOnTop( order ) {
	if ( 'exclusive' !== order.taxMode ) {
		return 0;
	}
	const rates = order.taxRates || {};
	const pct = ( part ) => ( undefined !== part.rate ? Number( part.rate ) : Number( rates[ part.id ] ) ) || 0;
	const rows = {};
	const put = ( id, rate, amount ) => {
		if ( ! rows[ id ] ) {
			rows[ id ] = { rate, gross: 0 };
		}
		rows[ id ].gross += amount;
	};
	let found = false;
	let compSum = 0;
	let baseFood = 0; // Food charged for, refunded lines included.
	( order.items || [] ).forEach( ( li ) => {
		const lineTotal = Number( li.lineTotal ) || 0;
		// Complimentary items come off their own rates (Tax\summary()).
		const isComp = !! li.comped && ! li.refunded;
		if ( isComp ) {
			compSum += lineTotal;
		} else {
			baseFood += lineTotal;
		}
		const parts = [];
		if ( ! Array.isArray( li.tax ) || ! li.tax.length ) {
			if ( lineTotal > 0 ) {
				parts.push( [ 'none', 0, lineTotal ] );
			}
		} else {
			found = true;
			const qty = Math.max( 1, Number( li.qty ) || 1 );
			const sum = li.tax.reduce( ( s, p ) => s + ( Number( p.unit ) || 0 ), 0 );
			const scale = sum > 0 ? lineTotal / ( sum * qty ) : 0;
			li.tax.forEach( ( p ) => parts.push( [ p.id || 'none', pct( p ), ( Number( p.unit ) || 0 ) * qty * scale ] ) );
		}
		if ( li.refunded || isComp ) {
			return; // A comp adds and takes off the same amount on its rates.
		}
		parts.forEach( ( pa ) => put( pa[ 0 ], pa[ 1 ], pa[ 2 ] ) );
	} );
	if ( ! found ) {
		return 0;
	}
	const service = Number( order.service ) || 0;
	if ( service > 0 ) {
		const c = order.taxCharge || { id: 'none', rate: 0 };
		put( c.id || 'none', Number( c.rate ) || 0, service );
	}
	// The rest of the discount, shared over everything charged for (refunded
	// lines take their share with them).
	const discount = Math.max( 0, ( Number( order.discount ) || 0 ) - compSum );
	const keys = Object.keys( rows );
	const gross = keys.reduce( ( s, k ) => s + rows[ k ].gross, 0 );
	const base = baseFood + service;
	if ( discount > 0 && gross > 0 && base > 0 ) {
		const target = round2( Math.min( discount, base ) * Math.min( 1, gross / base ) );
		let left = Math.min( target, gross );
		keys.forEach( ( k, i ) => {
			let share = keys.length - 1 === i ? left : round2( ( target * rows[ k ].gross ) / gross );
			share = Math.max( 0, Math.min( share, rows[ k ].gross, left ) );
			rows[ k ].gross -= share;
			left -= share;
		} );
	}
	return round2( keys.reduce( ( s, k ) => s + Math.round( round2( rows[ k ].gross ) * rows[ k ].rate + 1e-7 ) / 100, 0 ) );
}

// Recompute the derived money fields after a local change, exactly as
// order_response() does on the server.
export function recalc( input ) {
	// Comps and percentage discounts follow the lines, as on the server.
	const order = syncAdjustments( input );
	const food = ( order.items || [] ).reduce( ( sum, li ) => sum + ( Number( li.lineTotal ) || 0 ), 0 );
	const service = Number( order.service ) || 0;
	const tip = Number( order.tip ) || 0;
	const discount = Number( order.discount ) || 0;
	const taxAdded = taxOnTop( order );
	// Cash rounding rides on the cash payments that were rounded.
	const rounding = round2( ( order.tenders || [] ).reduce( ( sum, t ) => sum + ( Number( t.rounding ) || 0 ), 0 ) );
	const grand = round2( food + service + tip - discount + taxAdded + rounding );
	const paid = ( order.tenders || [] ).reduce( ( sum, t ) => sum + ( Number( t.amount ) || 0 ), 0 );
	return {
		...order,
		total: fixed2( food ),
		service: fixed2( service ),
		tip: fixed2( tip ),
		discount: fixed2( discount ),
		taxAdded: fixed2( taxAdded ),
		cashRounding: fixed2( rounding ),
		grandTotal: fixed2( grand ),
		paid: fixed2( paid ),
		balance: fixed2( grand - paid ),
	};
}

// A tab that exists only on this tablet so far. Shaped like order_response() so
// every pad component renders it without knowing the difference.
export function localOrder( { tempId, channel, tableId, tableName, items } ) {
	return recalc( {
		id: tempId,
		number: 0,
		items: items || [],
		status: 'open', // Tabs and till counter orders both wait until sent.
		name: __( 'Walk-in' ),
		email: '',
		phone: '',
		notes: '',
		when: 'asap',
		payment: 'unpaid',
		source: 'staff',
		fulfilment: 'collection',
		address: '',
		fee: '0.00',
		channel,
		tableId: tableId || 0,
		table: tableName || '',
		covers: 0,
		tenders: [],
		service: '0.00',
		tip: '0.00',
		discount: '0.00',
		payUrl: '',
		memberId: 0,
		memberName: '',
		memberPoints: 0,
		redeem: 0,
		pi: '',
		archived: false,
		refundDue: false,
		printed: '',
		history: [],
		emailLog: [],
		placed: new Date().toISOString(),
		unsynced: true,
	} );
}

export const fold = {
	addLines: ( order, lines ) => recalc( { ...order, items: [ ...( order.items || [] ), ...lines ], unsynced: true } ),

	// Fire stamps the round the same way the server does, so the pad's timing
	// strip and per-round grouping keep working offline. `note` mirrors the
	// server's fireNote — the ticket note for this round.
	fire: ( order, note = '' ) => {
		const firedAt = new Date().toISOString();
		return recalc( {
			...order,
			// A tab already paid in full closes once its last dishes are sent (server 'fire').
			status: 'dine_in' === order.channel && 'paid' === order.payment ? 'completed' : 'sent',
			items: ( order.items || [] ).map( ( li ) =>
				( li.fired ? li : { ...li, fired: true, firedAt, kstage: 'new', ...( note ? { fnote: note } : {} ) } )
			),
			unsynced: true,
		} );
	},

	voidLine: ( order, idx ) => {
		const gone = ( order.items || [] )[ idx ];
		return recalc( {
			...order,
			items: ( order.items || [] ).filter( ( li, i ) => i !== idx ),
			// Mirrors void_line: a sent dish that is cancelled stays on view.
			removedLines: gone && gone.fired
				? [ ...( order.removedLines || [] ), { uid: gone.uid || '', title: gone.title, qty: gone.qty, lineTotal: gone.lineTotal, fired: true } ]
				: order.removedLines,
			unsynced: true,
		} );
	},

	setCharges: ( order, patch ) => recalc( { ...order, ...patch, unsynced: true } ),

	// Cash only — card tenders never reach this path.
	// Mirrors the server: the cash taken is the amount due rounded to the
	// venue's step, and the difference is kept on the payment.
	tender: ( order, type, amount, ref, step = 0 ) => {
		const due = round2( amount );
		const taken = 'cash' === type ? round2( roundCash( due, step ) ) : due;
		const rounding = round2( taken - due );
		const next = recalc( {
			...order,
			tenders: [ ...( order.tenders || [] ), { type, amount: taken, ref, at: new Date().toISOString(), ...( rounding ? { rounding } : {} ) } ],
			unsynced: true,
		} );
		if ( Number( next.balance ) <= 0 ) {
			next.payment = 'paid';
			// Mirrors add_tender(): a counter order's unsent food goes to the kitchen.
			if ( 'takeaway' === next.channel && [ 'open', 'sent' ].includes( next.status ) ) {
				const firedAt = new Date().toISOString();
				next.items = next.items.map( ( li ) => ( li.fired ? li : { ...li, fired: true, firedAt, kstage: 'new' } ) );
			}
			// Mirrors add_tender(): a dine-in tab with dishes still unsent stays open.
			const unsent = 'dine_in' === next.channel && next.items.some( ( li ) => ! li.fired && ! li.refunded );
			if ( ! unsent && ( 'dine_in' === next.channel || next.items.some( ( li ) => li.fired ) ) ) {
				next.status = 'completed';
			}
		}
		return next;
	},
};

// Does this order (or any of its lines) still have writes waiting to sync?
export function isUnsynced( order ) {
	if ( ! order ) {
		return false;
	}
	return !! order.unsynced || ( order.items || [] ).some( ( li ) => li.unsynced );
}
