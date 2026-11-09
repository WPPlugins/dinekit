/**
 * Page builder canvases (Elementor, Divi...) insert DineKit elements after the
 * page has loaded and redraw them whenever a setting changes. This watches for
 * that and starts the menu filter, order page, booking form, event and
 * feedback scripts on the new elements. Loaded only inside a builder.
 * Vanilla JS, no dependencies.
 */
( function () {
	'use strict';

	var SELECTOR = '.dinekit-menu, .dinekit-order, .dinekit-booking, .dinekit-event, .dinekit-feedback';
	var NAMES = [ 'filter', 'order', 'booking', 'event', 'feedback' ];
	var timer = null;

	function scan() {
		timer = null;
		var dk = window.DineKit || {};
		NAMES.forEach( function ( name ) {
			if ( typeof dk[ name ] === 'function' ) {
				try {
					dk[ name ]();
				} catch ( e ) {
					// One surface failing must never stop the others.
				}
			}
		} );
	}

	function queue() {
		if ( ! timer ) {
			timer = setTimeout( scan, 60 );
		}
	}

	function relevant( node ) {
		if ( ! node || node.nodeType !== 1 ) {
			return false;
		}
		return ( node.matches && node.matches( SELECTOR ) ) || ( node.querySelector && !! node.querySelector( SELECTOR ) );
	}

	window.DineKit = window.DineKit || {};
	window.DineKit.scan = scan;

	if ( typeof MutationObserver !== 'undefined' ) {
		new MutationObserver( function ( mutations ) {
			for ( var i = 0; i < mutations.length; i++ ) {
				var added = mutations[ i ].addedNodes;
				for ( var j = 0; j < added.length; j++ ) {
					if ( relevant( added[ j ] ) ) {
						queue();
						return;
					}
				}
			}
		} ).observe( document.documentElement, { childList: true, subtree: true } );
	}

	queue();
} )();
