// Wording: every piece of admin text goes through __() so a restaurant can
// replace it with its own words (Setup → Wording). DineKit itself ships in
// English only; the map below is the site's own overrides, printed by PHP into
// window.DINEKIT.wording before this bundle loads.
//
// Rules (enforced by scripts/wording-lint.js and collected by
// scripts/wording-catalog.js at build time):
//   - pass a plain string literal: __( 'Save changes' ) — never a variable or
//     a template literal, or the text can't be found and listed;
//   - put values in with sprintf: sprintf( __( '%d covers' ), n ) — keeps the
//     whole sentence in one piece so it can be reworded or translated.

import { cloneElement, isValidElement } from 'react';

const map = ( typeof window !== 'undefined' && window.DINEKIT && window.DINEKIT.wording ) || {};

// Words in force for one piece of work (a receipt in its own language), else null.
let special = null;

// Run something synchronous with another set of words; `words` null = as usual.
export function withWords( words, work ) {
	const before = special;
	special = words || before;
	try {
		return work();
	} finally {
		special = before;
	}
}

export function __( text ) {
	const v = ( special || map )[ text ];
	return 'string' === typeof v && '' !== v ? v : text;
}

// Singular/plural: each form is its own phrase on the Wording screen.
export function _n( single, plural, n ) {
	return 1 === Number( n ) ? __( single ) : __( plural );
}

// Minimal sprintf: %s, %d, and numbered %1$s / %2$d.
export function sprintf( format, ...args ) {
	let i = 0;
	return String( format ).replace( /%(?:(\d+)\$)?([sdf%])/g, ( m, num, type ) => {
		if ( '%' === type ) {
			return '%';
		}
		const v = num ? args[ Number( num ) - 1 ] : args[ i++ ];
		if ( 'd' === type ) {
			return String( parseInt( v, 10 ) || 0 );
		}
		return undefined === v || null === v ? '' : String( v );
	} );
}

// Whole sentence with elements inside (bold, links, code): keep ONE phrase and
// drop the elements in at numbered placeholders, so it can be reworded as a
// sentence instead of as meaningless fragments.
//   tx( __( 'Open %1$s and copy the %2$s.' ), <strong>Settings</strong>, <code>whsec_</code> )
// Returns an array of strings and elements, ready to render as JSX children.
export function tx( format, ...elements ) {
	const out = [];
	let i = 0;
	String( format ).split( /(%(?:\d+\$)?s)/ ).forEach( ( part, k ) => {
		const m = part.match( /^%(?:(\d+)\$)?s$/ );
		if ( ! m ) {
			if ( part ) {
				out.push( part );
			}
			return;
		}
		const el = m[ 1 ] ? elements[ Number( m[ 1 ] ) - 1 ] : elements[ i++ ];
		out.push( isValidElement( el ) ? cloneElement( el, { key: el.key || 'tx' + k } ) : el );
	} );
	return out;
}
