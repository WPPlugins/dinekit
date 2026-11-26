import { __, sprintf } from './i18n';

// Receipt pieces from the order's stored business details and tax summary.
// Both return '' when the restaurant hasn't set them up, so receipts stay as
// they were for everyone else.

// Business header: trading name, legal name, address, numbers, contact.
export function receiptHeader( o, esc ) {
	const b = o && o.business ? o.business : {};
	if ( ! b || Object.keys( b ).length === 0 ) {
		return '';
	}
	const lines = [];
	if ( b.name ) {
		lines.push( `<div class="biz-name">${ esc( b.name ) }</div>` );
	}
	if ( b.legal_name && b.legal_name !== b.name ) {
		lines.push( `<div>${ esc( b.legal_name ) }</div>` );
	}
	if ( b.address ) {
		lines.push( `<div>${ esc( b.address ) }</div>` );
	}
	if ( b.reg_address ) {
		lines.push( `<div>${ esc( sprintf( __( 'Registered office: %s' ), b.reg_address ) ) }</div>` );
	}
	if ( b.company_no ) {
		lines.push( `<div>${ esc( sprintf( __( 'Company no. %s' ), b.company_no ) ) }</div>` );
	}
	if ( b.tax_no ) {
		lines.push( `<div>${ esc( sprintf( __( 'VAT / tax no. %s' ), b.tax_no ) ) }</div>` );
	}
	const contact = [ b.phone, b.email ].filter( Boolean ).join( ' · ' );
	if ( contact ) {
		lines.push( `<div>${ esc( contact ) }</div>` );
	}
	return `<div class="biz" style="text-align:center;margin-bottom:6px">${ lines.join( '' ) }</div>`;
}

// Tax summary table: one row per rate with net, tax and gross.
export function receiptTax( o, esc, money ) {
	const t = o && o.tax;
	if ( ! t || ! Array.isArray( t.rows ) || t.rows.length === 0 ) {
		return '';
	}
	const head = `<tr><td>${ esc( __( 'Rate' ) ) }</td><td class="r">${ esc( __( 'Net' ) ) }</td><td class="r">${ esc( __( 'Tax' ) ) }</td><td class="r">${ esc( __( 'Gross' ) ) }</td></tr>`;
	const rows = t.rows.map( ( r ) =>
		`<tr><td>${ esc( r.name ) } ${ esc( String( Number( r.rate ) ) ) }%</td><td class="r">${ money( r.net ) }</td><td class="r">${ money( r.tax ) }</td><td class="r">${ money( r.gross ) }</td></tr>`
	).join( '' );
	const total = `<tr style="font-weight:700"><td>${ esc( __( 'Total tax' ) ) }</td><td class="r">${ money( t.net ) }</td><td class="r">${ money( t.tax ) }</td><td class="r">${ money( t.gross ) }</td></tr>`;
	return `<hr><table class="dinekit-receipt-tax" style="font-size:11px">${ head }${ rows }${ total }</table><div style="font-size:11px">${ esc( t.exclusive ? __( 'Tax added to prices.' ) : __( 'Prices include tax.' ) ) }</div>`;
}
