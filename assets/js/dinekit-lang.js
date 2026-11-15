/**
 * DineKit menu page: remember the guest's language.
 *
 * The language links on the menu are plain links (?dinekit_lang=xx) and work
 * without this script. It adds two comforts: the choice is remembered on this
 * device (and shared with the order page), and, when the restaurant asked for
 * it, a first-time guest starts in their phone's language.
 */
( function () {
	'use strict';

	var KEY = 'dinekit_lang';

	function stored() {
		try { return window.localStorage.getItem( KEY ); } catch ( e ) { return null; }
	}
	function store( code ) {
		// '-' = the guest chose the restaurant's own language on purpose.
		try { window.localStorage.setItem( KEY, code || '-' ); } catch ( e ) {}
	}

	function init() {
		var nav = document.querySelector( '[data-dinekit-lang]' );
		if ( ! nav || nav.hasAttribute( 'data-dk-ready' ) ) {
			return;
		}
		nav.setAttribute( 'data-dk-ready', '1' );
		var current = nav.getAttribute( 'data-dinekit-lang' ) || '';
		var links = Array.prototype.slice.call( nav.querySelectorAll( 'a[data-lang]' ) );

		links.forEach( function ( a ) {
			a.addEventListener( 'click', function () {
				store( a.getAttribute( 'data-lang' ) );
			} );
		} );

		// A link that names a language (a printed QR code, say) is obeyed and remembered.
		if ( /[?&]dinekit_lang=/.test( window.location.search ) ) {
			store( current );
			return;
		}

		var want = stored();
		if ( null === want && 'auto' === nav.getAttribute( 'data-first' ) ) {
			var list = navigator.languages || [ navigator.language || '' ];
			for ( var i = 0; i < list.length && ! want; i++ ) {
				var phone = String( list[ i ] || '' ).toLowerCase();
				for ( var j = 0; j < links.length; j++ ) {
					var code = links[ j ].getAttribute( 'data-lang' );
					if ( code && ( code === phone || code.split( '-' )[ 0 ] === phone.split( '-' )[ 0 ] ) ) {
						want = code;
						break;
					}
				}
			}
		}
		if ( ! want || '-' === want || want === current ) {
			return;
		}
		for ( var k = 0; k < links.length; k++ ) {
			if ( links[ k ].getAttribute( 'data-lang' ) === want ) {
				window.location.replace( links[ k ].href );
				return;
			}
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
