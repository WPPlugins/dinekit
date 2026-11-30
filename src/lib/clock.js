/**
 * Times on staff screens follow the WordPress Time Format setting, the same
 * rule the booking form and emails use (includes/hours.php format_time()):
 * a US site sees "7:30 PM", a UK one keeps "19:30". Storage stays HH:MM.
 */
const cfg = () => ( typeof window !== 'undefined' && window.DINEKIT ) || {};

export const uses12h = () => !! cfg().time12;

/**
 * Format a stored HH:MM (or HH:MM:SS) time for display.
 *
 * @param {string} hm      Stored time.
 * @param {Object} [opts]  { short: true } drops ":00" on whole hours (axis labels).
 * @return {string} Display time, or the input unchanged when it is not a time.
 */
export function fmtTime( hm, opts = {} ) {
	const m = /^(\d{1,2}):(\d{2})/.exec( String( hm || '' ) );
	if ( ! m ) {
		return hm || '';
	}
	const h = parseInt( m[ 1 ], 10 ) % 24;
	const min = m[ 2 ];
	if ( ! uses12h() ) {
		return String( h ).padStart( 2, '0' ) + ':' + min;
	}
	const am = cfg().amLabel || 'AM';
	const pm = cfg().pmLabel || 'PM';
	const h12 = 0 === h % 12 ? 12 : h % 12;
	if ( opts.short && '00' === min ) {
		return h12 + ' ' + ( h < 12 ? am : pm );
	}
	return h12 + ':' + min + ' ' + ( h < 12 ? am : pm );
}
