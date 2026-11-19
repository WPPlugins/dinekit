/**
 * DineKit event pre-order form. Vanilla JS. Collects one dish per course plus
 * allergen/dietary flags and posts them to the public event endpoint.
 */
( function () {
	'use strict';

	// The page's guest language travels with every request: reads come back
	// in it, and what the form answers (errors, thanks) is put into it.
	function withLang( url, cfg ) {
		if ( ! cfg || ! cfg.lang ) {
			return url;
		}
		var code = encodeURIComponent( cfg.lang );
		return url + ( url.indexOf( '?' ) > -1 ? '&' : '?' ) + 'dinekit_lang=' + code + '&lang=' + code;
	}

	function setup( root ) {
		var cfg;
		try {
			cfg = JSON.parse( root.getAttribute( 'data-dinekit-event' ) );
		} catch ( e ) {
			return;
		}
		var t = cfg.i18n || {};
		// Step 1 of an event with table bookings: reserve the table, then come
		// back to this page with the booking in the address to choose the food.
		var tableForm = root.querySelector( '.dinekit-event__table-form' );
		if ( tableForm ) {
			var tResult = tableForm.querySelector( '.dinekit-booking__result' );
			var tSubmit = tableForm.querySelector( '.dinekit-booking__submit' );
			tableForm.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				tResult.textContent = '';
				tResult.className = 'dinekit-booking__result';
				var who = tableForm.querySelector( '[name=name]' ).value.trim();
				var mail = tableForm.querySelector( '[name=email]' ).value.trim();
				if ( ! who || mail.indexOf( '@' ) < 1 ) {
					tResult.textContent = t.needTable || '';
					tResult.classList.add( 'is-no' );
					return;
				}
				tSubmit.disabled = true;
				tSubmit.classList.add( 'is-loading' );
				fetch( withLang( cfg.restUrl + 'event/' + encodeURIComponent( cfg.token ) + '/table', cfg ), {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
					body: JSON.stringify( {
						time: tableForm.querySelector( '[name=time]' ).value,
						party: tableForm.querySelector( '[name=party]' ).value,
						name: who,
						email: mail,
						phone: tableForm.querySelector( '[name=phone]' ).value,
						hp: tableForm.querySelector( '[name=hp]' ).value,
					} ),
				} )
					.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
					.then( function ( res ) {
						if ( res.ok && res.d && res.d.ok && res.d.booking ) {
							var url = new URL( window.location.href );
							url.searchParams.set( 'b', res.d.booking );
							window.location.href = url.toString();
							return;
						}
						tSubmit.disabled = false;
						tSubmit.classList.remove( 'is-loading' );
						tResult.textContent = ( res.d && res.d.message ) ? res.d.message : t.genericError;
						tResult.classList.add( 'is-no' );
					} )
					.catch( function () {
						tSubmit.disabled = false;
						tSubmit.classList.remove( 'is-loading' );
						tResult.textContent = t.networkError;
						tResult.classList.add( 'is-no' );
					} );
			} );
			return;
		}
		var form = root.querySelector( '.dinekit-event__form' );
		if ( ! form ) {
			return;
		}
		var resultEl = form.querySelector( '.dinekit-booking__result' );
		var submitEl = form.querySelector( '.dinekit-booking__submit' );

		function checkedValues( selector ) {
			return Array.prototype.slice
				.call( form.querySelectorAll( selector + ':checked' ) )
				.map( function ( el ) { return parseInt( el.value, 10 ); } );
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			resultEl.textContent = '';
			resultEl.className = 'dinekit-booking__result';

			var name = form.querySelector( '[name=name]' ).value.trim();
			if ( ! name ) {
				resultEl.textContent = t.needName;
				resultEl.classList.add( 'is-no' );
				return;
			}

			var selections = {};
			var missing = false;
			var courses = form.querySelectorAll( '.dinekit-event__course' );
			Array.prototype.forEach.call( courses, function ( fs ) {
				var section = fs.getAttribute( 'data-section' );
				var picked = fs.querySelector( 'input[type=radio]:checked' );
				var dish = picked ? parseInt( picked.value, 10 ) : 0;
				if ( section && dish ) {
					selections[ section ] = dish;
				} else if ( ! fs.hasAttribute( 'data-optional' ) ) {
					missing = true;
				}
			} );

			// A dish must be chosen for every course the restaurant has not
			// marked optional (no dish is pre-selected).
			if ( missing ) {
				resultEl.textContent = t.needChoice || 'Please choose a dish for each course.';
				resultEl.classList.add( 'is-no' );
				return;
			}

			submitEl.disabled = true;
			submitEl.classList.add( 'is-loading' );

			var payload = {
				name: name,
				email: form.querySelector( '[name=email]' ).value,
				group: cfg.group || '',
				selections: selections,
				allergens: checkedValues( 'input[name="allergens[]"]' ),
				dietary: checkedValues( 'input[name="dietary[]"]' ),
				notes: form.querySelector( '[name=notes]' ).value,
				hp: form.querySelector( '[name=hp]' ).value,
			};
			if ( cfg.booking ) {
				payload.booking = cfg.booking; // The table these choices belong to.
			}

			fetch( withLang( cfg.restUrl + 'event/' + encodeURIComponent( cfg.token ) + '/guest', cfg ), {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: JSON.stringify( payload ),
			} )
				.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
				.then( function ( res ) {
					submitEl.disabled = false;
					submitEl.classList.remove( 'is-loading' );
					if ( res.ok && res.d && res.d.ok ) {
						var wrap = document.createElement( 'div' );
						wrap.className = 'dinekit-booking__success';
						wrap.setAttribute( 'role', 'status' );
						wrap.tabIndex = -1;
						var h = document.createElement( 'p' );
						h.className = 'dinekit-booking__success-title';
						h.textContent = t.submitted;
						var p = document.createElement( 'p' );
						p.textContent = res.d.message || '';
						wrap.appendChild( h );
						wrap.appendChild( p );
						// A table's other guests choose next, on the same device if they like.
						if ( cfg.booking ) {
							var more = document.createElement( 'p' );
							more.className = 'dinekit-event__left';
							if ( res.d.left > 0 ) {
								more.textContent = ( t.guestsLeft || '' ).replace( '%d', res.d.left );
								var again = document.createElement( 'button' );
								again.type = 'button';
								again.className = 'dinekit-booking__submit dinekit-event__next';
								again.textContent = t.nextGuest || '';
								again.addEventListener( 'click', function () { window.location.reload(); } );
								wrap.appendChild( more );
								wrap.appendChild( again );
							} else {
								more.textContent = t.allChosen || '';
								wrap.appendChild( more );
							}
						}
						root.innerHTML = '';
						root.appendChild( wrap );
						wrap.focus();
					} else {
						resultEl.textContent = ( res.d && res.d.message ) ? res.d.message : t.genericError;
						resultEl.classList.add( 'is-no' );
					}
				} )
				.catch( function () {
					submitEl.disabled = false;
					submitEl.classList.remove( 'is-loading' );
					resultEl.textContent = t.networkError;
					resultEl.classList.add( 'is-no' );
				} );
		} );
	}

	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( '.dinekit-event' ), function ( n ) {
			// Page builders insert the page after load and call init again.
			if ( ! n.hasAttribute( 'data-dk-ready' ) ) {
				n.setAttribute( 'data-dk-ready', '1' );
				setup( n );
			}
		} );
	}

	window.DineKit = window.DineKit || {};
	window.DineKit.event = init;

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
