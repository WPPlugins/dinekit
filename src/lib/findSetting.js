import { useEffect } from 'react';

// "Find a setting" (top bar): open the screen a setting lives on, open the
// panel it sits in, then scroll to it and make it flash. Screens that keep a
// setting inside a closed panel (Orders settings, Booking settings, a Design
// Studio element) listen with useFindOpen() and open themselves.
//
// Three people looked for a setting that already existed and gave up, so
// the answer to "where is it?" should be one search away.

let pending = null;

export function requestFind( entry ) {
	pending = { ...entry, at: Date.now() };
	window.dispatchEvent( new CustomEvent( 'dinekit:find', { detail: pending } ) );
	flash( entry );
}

function take( open ) {
	if ( pending && pending.open === open && Date.now() - pending.at < 6000 ) {
		const p = pending;
		pending = { ...pending, open: null };
		return p;
	}
	return null;
}

// Run cb() when a find asks for this panel, whether the screen was already
// open or has just mounted because of it.
export function useFindOpen( open, cb ) {
	useEffect( () => {
		const p = take( open );
		if ( p ) {
			cb( p );
		}
		const on = ( e ) => {
			if ( e.detail && e.detail.open === open ) {
				take( open );
				cb( e.detail );
			}
		};
		window.addEventListener( 'dinekit:find', on );
		return () => window.removeEventListener( 'dinekit:find', on );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
}

function ensureStyle() {
	if ( document.getElementById( 'dinekit-find-style' ) ) {
		return;
	}
	const s = document.createElement( 'style' );
	s.id = 'dinekit-find-style';
	s.textContent = '@keyframes dkFindFlash{0%,100%{box-shadow:0 0 0 0 rgba(79,70,229,0)}30%,70%{box-shadow:0 0 0 4px rgba(79,70,229,.45)}}' +
		'.dk-find-flash{animation:dkFindFlash 1.2s ease-in-out 2;border-radius:10px;background-color:rgba(79,70,229,.06)}';
	document.head.appendChild( s );
}

function locate( entry ) {
	if ( entry.target ) {
		const el = document.querySelector( entry.target );
		if ( el ) {
			return el.closest( '[data-setting]' ) || el;
		}
	}
	if ( entry.title ) {
		const rows = document.querySelectorAll( '[data-setting]' );
		for ( let i = 0; i < rows.length; i++ ) {
			if ( rows[ i ].getAttribute( 'data-setting' ) === entry.title ) {
				return rows[ i ];
			}
		}
	}
	return null;
}

function flash( entry ) {
	ensureStyle();
	const started = Date.now();
	const tick = () => {
		const el = locate( entry );
		if ( el ) {
			el.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			el.classList.add( 'dk-find-flash' );
			window.setTimeout( () => el.classList.remove( 'dk-find-flash' ), 2600 );
			return;
		}
		if ( Date.now() - started < 5000 ) {
			window.setTimeout( tick, 150 );
		}
	};
	window.setTimeout( tick, 120 );
}

// Match every typed word against the setting's name, words and place.
export function searchSettings( list, query ) {
	const words = String( query || '' ).toLowerCase().split( /\s+/ ).filter( Boolean );
	if ( ! words.length ) {
		return [];
	}
	return list
		.map( ( s ) => {
			const name = s.title.toLowerCase();
			const hay = ( name + ' ' + ( s.words || '' ) + ' ' + s.where ).toLowerCase();
			if ( ! words.every( ( w ) => hay.includes( w ) ) ) {
				return null;
			}
			// Name matches first.
			const score = words.reduce( ( n, w ) => n + ( name.includes( w ) ? 2 : 1 ), 0 );
			return { s, score };
		} )
		.filter( Boolean )
		.sort( ( a, b ) => b.score - a.score )
		.slice( 0, 12 )
		.map( ( r ) => r.s );
}
