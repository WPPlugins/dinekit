import { tokens } from '../theme';
import { __ } from './i18n';

// Booking statuses — mirror of includes/bookings/register.php statuses().
// order = the natural lifecycle order (used for the status dropdown).
// This is THE status palette: the diary list, the timeline blocks and the
// Take Order floor all read from here so every screen tells the same story
// (amber = needs action, indigo = confirmed, green = in the building).
export const STATUSES = [
	{ key: 'pending', label: __( 'Pending' ), fg: tokens.amber, bg: tokens.amberSoft },
	{ key: 'provisional', label: __( 'Penciled in' ), fg: tokens.violet, bg: tokens.violetSoft },
	{ key: 'confirmed', label: __( 'Confirmed' ), fg: tokens.accent, bg: tokens.accentSoft },
	{ key: 'seated', label: __( 'Seated' ), fg: tokens.green, bg: tokens.greenSoft },
	{ key: 'completed', label: __( 'Completed' ), fg: tokens.muted, bg: tokens.soft },
	{ key: 'cancelled', label: __( 'Cancelled' ), fg: tokens.red, bg: tokens.redSoft },
	{ key: 'no_show', label: __( 'No-show' ), fg: tokens.red, bg: tokens.redSoft },
];

export const statusMeta = ( key ) =>
	STATUSES.find( ( s ) => s.key === key ) || STATUSES[ 0 ];

// Solid block/tile colour for a status (timeline blocks, floor tints).
export const statusColor = ( key ) =>
	'waitlist' === key ? tokens.violet : statusMeta( key ).fg;

// Local YYYY-MM-DD for a Date (avoids the UTC shift toISOString() causes).
export function isoDate( d = new Date() ) {
	const p = ( n ) => String( n ).padStart( 2, '0' );
	return `${ d.getFullYear() }-${ p( d.getMonth() + 1 ) }-${ p( d.getDate() ) }`;
}

export function addDays( iso, n ) {
	const [ y, m, d ] = iso.split( '-' ).map( Number );
	const dt = new Date( y, m - 1, d + n );
	return isoDate( dt );
}

// "Fri 5 Jul" — friendly date label from a YYYY-MM-DD string.
export function prettyDate( iso ) {
	if ( ! iso ) {
		return '';
	}
	const [ y, m, d ] = iso.split( '-' ).map( Number );
	const dt = new Date( y, m - 1, d );
	return dt.toLocaleDateString( undefined, {
		weekday: 'short',
		day: 'numeric',
		month: 'short',
	} );
}
