// One definition of "reads as a number" for free-text money/number fields.
// The server quietly zeroes anything else on save, so the field must say so
// BEFORE the value is lost — never let letters fail silently.
export const isMoneyish = ( v ) =>
	'' === String( v == null ? '' : v ).trim() ||
	/^[0-9]+([.,][0-9]{0,2})?$/.test( String( v ).trim() );

export const isIntish = ( v ) =>
	'' === String( v == null ? '' : v ).trim() ||
	/^[0-9]+$/.test( String( v ).trim() );

// The one rule for turning a typed price into money, the same as the server's
// Meta\price_number() (includes/meta.php) and the order page's priceNum():
// symbols are ignored ("£12" = 12); with both a dot and a comma the last one
// is the decimal mark; a single comma followed by one or two digits is a
// decimal mark ("12,5" = 12.5), any other comma groups thousands; more than
// one dot groups thousands. Whole cents; no number = 0.
export function priceNumber( raw ) {
	if ( 'number' === typeof raw ) {
		return isFinite( raw ) ? Math.round( raw * 100 ) / 100 : 0;
	}
	let s = String( raw == null ? '' : raw ).replace( /[^0-9.,-]/g, '' );
	const neg = '-' === s.charAt( 0 );
	s = s.replace( /-/g, '' );
	const dot = s.lastIndexOf( '.' );
	const com = s.lastIndexOf( ',' );
	if ( dot > -1 && com > -1 ) {
		s = dot > com ? s.replace( /,/g, '' ) : s.replace( /\./g, '' ).replace( /,/g, '.' );
	} else if ( com > -1 ) {
		s = /^[0-9]*,[0-9]{1,2}$/.test( s ) ? s.replace( ',', '.' ) : s.replace( /,/g, '' );
	} else if ( s.split( '.' ).length > 2 ) {
		s = s.replace( /\./g, '' );
	}
	const n = Math.round( ( parseFloat( s ) || 0 ) * 100 ) / 100;
	return neg ? -n : n;
}
