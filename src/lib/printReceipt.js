import { printDoc, esc } from './print';
import { receiptHeader, receiptTax } from './receiptTax';
import { tenderLabel } from './orderLabels';
import { api } from '../api/client';
import { __, sprintf, withWords } from './i18n';
import { adjustmentLabel, reasonText } from './adjustments';

// Prints already made in this browser tab, on top of the order's saved receipt
// log, so a second press prints COPY straight away (the log is saved in the
// background and the screen may not have reloaded the order yet).
const printedHere = {};

// The receipt is for the guest, so it has its own language (Languages screen),
// whatever language the person at the till reads. The order says which one; an
// order made offline uses the restaurant's.
function receiptWords( o ) {
	const cfg = ( typeof window !== 'undefined' && window.DINEKIT && window.DINEKIT.receipt ) || null;
	if ( ! cfg || ! cfg.words ) {
		return null;
	}
	const code = o.receiptLang !== undefined ? o.receiptLang : cfg.lang;
	return cfg.words[ code || '_main' ] || cfg.words._main || null;
}

// The customer receipt, from the till's Bill & pay or the Orders screen. Logs
// each print on the order (receipt log); a reprint is marked COPY. `money`
// formats an amount in the restaurant's currency.
// Returns a promise of "was it printed".
export function printReceipt( o, changeGiven, money ) {
	return withWords( receiptWords( o ), () => receipt( o, changeGiven, money ) );
}

// A slip for one payment when guests pay separately: what that guest paid
// for, their tip, and how they paid. The bill's own receipt is unchanged.
export function printPaymentReceipt( o, index, money ) {
	return withWords( receiptWords( o ), () => paymentReceipt( o, index, money ) );
}

function paymentReceipt( o, index, money ) {
	const t = ( o.tenders || [] )[ index ];
	if ( ! t ) {
		return Promise.resolve( false );
	}
	const dish = ( s ) => ( o.receiptWords && s && o.receiptWords[ s ] ) || s;
	const uids = Array.isArray( t.lines ) ? t.lines : [];
	const items = ( o.items || [] ).filter( ( l ) => l.uid && uids.includes( String( l.uid ) ) );
	const rows = items.length
		? items.map( ( l ) => `<tr><td>${ l.qty }× ${ esc( dish( l.title ) ) }</td><td class="r">${ money( l.lineTotal ) }</td></tr>` ).join( '' )
		: `<tr><td>${ esc( __( 'Share of the bill' ) ) }</td><td class="r">${ money( Number( t.amount ) - Number( t.tip || 0 ) ) }</td></tr>`; // wording-ignore
	const tip = Number( t.tip ) ? `<tr><td>${ esc( __( 'Tip' ) ) }</td><td class="r">${ money( t.tip ) }</td></tr>` : ''; // wording-ignore
	return printDoc(
		sprintf( __( 'Receipt #%s' ), o.number ),
		'<style>body{font-family:monospace;font-size:12px;max-width:300px;margin:0 auto}h2{text-align:center;margin:4px 0}table{width:100%;border-collapse:collapse}td{padding:1px 0}.r{text-align:right}hr{border:none;border-top:1px dashed #000;margin:6px 0}.tot{font-weight:700;font-size:14px}</style>' +
		receiptHeader( o, esc ) +
		`<h2>${ esc( __( 'Payment receipt' ) ) }</h2>${ o.receiptNo ? `<div style="text-align:center;font-weight:700">${ esc( sprintf( __( 'Receipt no. %s' ), o.receiptNo ) ) }</div>` : '' }<div style="text-align:center">${ esc( sprintf( __( 'Order #%s' ), o.number ) ) }${ o.table ? ' · ' + esc( o.table ) : '' }</div><hr>` + // wording-ignore
		`<table>${ rows }${ tip }<tr class="tot"><td>${ esc( __( 'Paid' ) ) } · ${ esc( tenderLabel( t.type ) ) }</td><td class="r">${ money( t.amount ) }</td></tr></table>` +
		`<hr><div style="text-align:center">${ esc( __( 'Thank you!' ) ) }</div>`,
		{ type: 'receipt', orderId: o.id, number: o.number, isCopy: false }
	);
}

function receipt( o, changeGiven, money ) {
	const dish = ( s ) => ( o.receiptWords && s && o.receiptWords[ s ] ) || s;
	const saved = ( o.receiptLog || [] ).filter( ( e ) => e.how === 'print' ).length;
	const isCopy = saved + ( printedHere[ o.id ] || 0 ) > 0;
	const receiptLine = [
		o.receiptNo ? sprintf( __( 'Receipt no. %s' ), o.receiptNo ) : '',
		isCopy ? __( 'COPY' ) : '',
	].filter( Boolean ).map( ( s ) => esc( s ) ).join( ' · ' );
	const rows = ( o.items || [] ).map( ( l ) =>
		`<tr><td>${ l.qty }× ${ esc( dish( l.title ) ) }${ l.priceLabel ? ' (' + esc( dish( l.priceLabel ) ) + ')' : '' }</td><td class="r">${ money( l.lineTotal ) }</td></tr>`
	).join( '' );
	const extra = [];
	if ( Number( o.service ) ) extra.push( `<tr><td>${ esc( __( 'Service' ) ) }</td><td class="r">${ money( o.service ) }</td></tr>` );
	if ( Number( o.tip ) ) extra.push( `<tr><td>${ esc( __( 'Tip' ) ) }</td><td class="r">${ money( o.tip ) }</td></tr>` );
	// Each discount and complimentary item on its own line, with its reason.
	const adj = Array.isArray( o.adjustments ) ? o.adjustments : [];
	if ( adj.length ) {
		adj.forEach( ( a ) => {
			const why = reasonText( a );
			extra.push( `<tr><td>${ esc( adjustmentLabel( a.title ? { ...a, title: dish( a.title ) } : a ) ) }${ why ? '<br><small>' + esc( why ) + '</small>' : '' }</td><td class="r">−${ money( a.amount ) }</td></tr>` );
		} );
	} else if ( Number( o.discount ) ) {
		extra.push( `<tr><td>${ esc( __( 'Discount' ) ) }</td><td class="r">−${ money( o.discount ) }</td></tr>` );
	}
	if ( Number( o.taxAdded ) ) extra.push( `<tr><td>${ esc( __( 'Tax' ) ) }</td><td class="r">${ money( o.taxAdded ) }</td></tr>` );
	if ( Number( o.cashRounding ) ) extra.push( `<tr class="dinekit-receipt-rounding"><td>${ esc( __( 'Cash rounding' ) ) }</td><td class="r">${ Number( o.cashRounding ) < 0 ? '−' : '+' }${ money( Math.abs( Number( o.cashRounding ) ) ) }</td></tr>` ); // wording-ignore
	const tenders = ( o.tenders || [] ).map( ( t ) => `<tr><td>${ esc( tenderLabel( t.type ) ) }</td><td class="r">${ money( t.amount ) }</td></tr>` ).join( '' );
	return printDoc(
		sprintf( __( 'Receipt #%s' ), o.number ),
		'<style>body{font-family:monospace;font-size:12px;max-width:300px;margin:0 auto}h2{text-align:center;margin:4px 0}table{width:100%;border-collapse:collapse}td{padding:1px 0}.r{text-align:right}hr{border:none;border-top:1px dashed #000;margin:6px 0}.tot{font-weight:700;font-size:14px}</style>' +
		receiptHeader( o, esc ) +
		`<h2>${ esc( __( 'Receipt' ) ) }</h2>${ receiptLine ? `<div class="dinekit-receipt-no" style="text-align:center;font-weight:700">${ receiptLine }</div>` : '' }<div style="text-align:center">${ esc( sprintf( __( 'Order #%s' ), o.number ) ) }${ o.table ? ' · ' + esc( o.table ) : '' }</div><hr>` + // wording-ignore
		`<table>${ rows }</table><hr><table>${ extra.join( '' ) }<tr class="tot"><td>${ esc( __( 'Total' ) ) }</td><td class="r">${ money( o.grandTotal ) }</td></tr></table>` +
		receiptTax( o, esc, money ) +
		( tenders ? `<hr><table>${ tenders }${ changeGiven ? `<tr><td>${ esc( __( 'Change due' ) ) }</td><td class="r">${ money( changeGiven ) }</td></tr>` : '' }</table>` : '' ) + // wording-ignore
		`<hr><div style="text-align:center">${ esc( __( 'Thank you!' ) ) }</div>`,
		{ type: 'receipt', orderId: o.id, number: o.number, isCopy }
	).then( ( printed ) => {
		// Only a receipt that was really printed counts (a failed one is not a COPY).
		if ( printed ) {
			printedHere[ o.id ] = ( printedHere[ o.id ] || 0 ) + 1;
			if ( o.id > 0 ) {
				api.logReceipt( o.id, 'print' ).catch( () => {} ); // The log never blocks printing.
			}
		}
		return printed;
	} );
}
