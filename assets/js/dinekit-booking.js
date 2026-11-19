/**
 * DineKit public booking widget. Vanilla JS, no dependencies. Builds time slots,
 * checks availability live, and submits a booking to the public REST endpoints.
 * All user-facing strings come translated from PHP via the config object.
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

	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}
	function localDate( d ) {
		return d.getFullYear() + '-' + pad( d.getMonth() + 1 ) + '-' + pad( d.getDate() );
	}
	function money( cfg, pence ) {
		return ( cfg.currency || '£' ) + ( pence / 100 ).toFixed( 2 );
	}
	// Fill a translated sentence's %s / %d / %1$s placeholders with values.
	function fmt( s ) {
		var args = arguments;
		var next = 0;
		return String( s ).replace( /%(?:(\d+)\$)?[sd]/g, function ( m, pos ) {
			var v = args[ pos ? parseInt( pos, 10 ) : ++next ];
			return v == null ? '' : String( v );
		} );
	}

	// Replace the whole widget with a simple confirmation screen. Announced to
	// screen readers (role=status) and focused so keyboard users land on it.
	function renderSuccess( root, title, message ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'dinekit-booking__success';
		wrap.setAttribute( 'role', 'status' );
		wrap.tabIndex = -1;
		var h = document.createElement( 'p' );
		h.className = 'dinekit-booking__success-title';
		h.textContent = title;
		var p = document.createElement( 'p' );
		p.textContent = message || '';
		wrap.appendChild( h );
		wrap.appendChild( p );
		root.innerHTML = '';
		root.appendChild( wrap );
		wrap.focus();
	}

	// Native Stripe deposit step (Payment Element, on-site). Started only when the
	// booking needs a deposit and Stripe.js is present. Fulfilment is webhook-driven
	// server-side; this just collects the card and confirms.
	function startDeposit( root, cfg, t, bookingId ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'dinekit-booking__pay';
		var h = document.createElement( 'p' );
		h.className = 'dinekit-booking__success-title';
		h.textContent = t.payTitle || t.payButton || 'Pay deposit';
		var skel = document.createElement( 'div' );
		skel.className = 'dinekit-booking__pay-skel';
		skel.setAttribute( 'aria-hidden', 'true' );
		for ( var s = 0; s < 3; s++ ) {
			var line = document.createElement( 'div' );
			line.className = 'dinekit-booking__skel-line';
			skel.appendChild( line );
		}
		var removeSkel = function () { if ( skel.parentNode ) { skel.parentNode.removeChild( skel ); } };
		var host = document.createElement( 'div' );
		host.className = 'dinekit-booking__pay-element';
		var err = document.createElement( 'p' );
		err.className = 'dinekit-booking__pay-error';
		err.setAttribute( 'role', 'alert' );
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'dinekit-booking__submit';
		btn.textContent = t.payButton || 'Pay deposit';
		btn.disabled = true;
		wrap.setAttribute( 'role', 'status' );
		wrap.tabIndex = -1;
		wrap.appendChild( h );
		wrap.appendChild( skel );
		wrap.appendChild( host );
		wrap.appendChild( err );
		wrap.appendChild( btn );
		root.innerHTML = '';
		root.appendChild( wrap );
		wrap.focus();

		var stripe = window.Stripe( cfg.publishableKey );
		fetch( cfg.restUrl + 'payments/intent', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( { booking: bookingId } ),
		} )
			.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
			.then( function ( res ) {
				if ( ! res.ok || ! res.d || ! res.d.clientSecret ) {
					removeSkel();
					err.textContent = ( res.d && res.d.message ) ? res.d.message : ( t.payError || '' );
					return;
				}
				if ( res.d.amount ) {
					btn.textContent = fmt( t.payAmount || 'Pay deposit · %s', money( cfg, typeof res.d.displayAmount === 'number' ? res.d.displayAmount * 100 : res.d.amount ) );
				}
				var elements = stripe.elements( { clientSecret: res.d.clientSecret } );
				var paymentEl = elements.create( 'payment' );
				// Never leave the guest on a spinner: ready, load error, or give up.
				var loaded = false;
				var failLoad = function ( msg ) {
					if ( loaded ) {
						return;
					}
					loaded = true;
					removeSkel();
					host.style.display = 'none';
					btn.style.display = 'none';
					err.textContent = msg || t.payLoadError || '';
				};
				var loadTimer = window.setTimeout( function () { failLoad(); }, 20000 );
				paymentEl.on( 'ready', function () {
					loaded = true;
					window.clearTimeout( loadTimer );
					removeSkel();
				} );
				paymentEl.on( 'loaderror', function ( ev ) {
					window.clearTimeout( loadTimer );
					failLoad( ev && ev.error && ev.error.message ? ( ( t.payLoadError || '' ) + ' ' + ev.error.message ).trim() : '' );
				} );
				paymentEl.mount( host );
				btn.disabled = false;
				btn.addEventListener( 'click', function () {
					btn.disabled = true;
					err.textContent = '';
					btn.textContent = t.paying || '…';
					stripe.confirmPayment( {
						elements: elements,
						confirmParams: { return_url: window.location.href },
						redirect: 'if_required',
					} ).then( function ( result ) {
						if ( result.error ) {
							btn.disabled = false;
							btn.textContent = t.payButton || 'Pay deposit';
							err.textContent = result.error.message || t.payError || '';
						} else {
							renderSuccess( root, t.depositPaid || t.tableBooked, '' );
						}
					} );
				} );
			} )
			.catch( function () { removeSkel(); err.textContent = t.networkError || ''; } );
	}

	function setup( root ) {
		var cfg;
		try {
			cfg = JSON.parse( root.getAttribute( 'data-dinekit-booking' ) );
		} catch ( e ) {
			return;
		}
		var t = cfg.i18n || {};
		var form = root.querySelector( '.dinekit-booking__form' );
		if ( ! form ) {
			return;
		}
		var dateEl = form.querySelector( '[name=date]' );
		var timeEl = form.querySelector( '[name=time]' );
		var partyEl = form.querySelector( '[name=party]' );
		var areaEl = form.querySelector( '[name=area]' );
		var availEl = root.querySelector( '.dinekit-booking__availability' );
		var resultEl = root.querySelector( '.dinekit-booking__result' );
		var submitEl = form.querySelector( '.dinekit-booking__submit' );
		var origSubmit = submitEl.textContent;

		var today = localDate( new Date() );
		dateEl.min = today;
		var maxD = new Date();
		maxD.setDate( maxD.getDate() + ( cfg.maxDaysAhead || 90 ) );
		dateEl.max = localDate( maxD );
		if ( ! dateEl.value ) {
			dateEl.value = today;
		}

		// Slots come from the server (service periods = Opening Hours), so lunch/
		// dinner services, closed days and min-notice are all honoured centrally.
		function loadSlots() {
			if ( ! dateEl.value ) {
				return;
			}
			var url = withLang( cfg.restUrl + 'book/slots?date=' + encodeURIComponent( dateEl.value ), cfg );
			fetch( url, { headers: { 'X-WP-Nonce': cfg.nonce } } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( d ) {
					var slots = ( d && d.slots ) || [];
					var keep = timeEl.value;
					if ( ! slots.length ) {
						timeEl.innerHTML = '';
						submitEl.disabled = true;
						say( availEl, '✗ ' + ( d && d.cutoff && t.cutoffDay ? t.cutoffDay : ( t.closedDay || 'Sorry, we’re closed that day.' ) ), 'is-no' );
						return;
					}
					submitEl.disabled = false;
					// Value = H:i (what the API speaks); label = the site's own Time
					// format ("7:30 PM" on a US site), built server-side per slot.
					var labels = ( d && d.slotLabels ) || [];
					timeEl.innerHTML = '';
					for ( var i = 0; i < slots.length; i++ ) {
						var o = document.createElement( 'option' );
						o.value = slots[ i ];
						o.textContent = labels[ i ] || slots[ i ];
						timeEl.appendChild( o );
					}
					if ( keep && slots.indexOf( keep ) !== -1 ) {
						timeEl.value = keep;
					}
					check();
				} )
				.catch( function () {} );
		}

		function say( elm, msg, cls ) {
			elm.textContent = msg;
			elm.className = elm.className.replace( /\bis-(ok|no|wait)\b/g, '' ).trim();
			if ( cls ) {
				elm.classList.add( cls );
			}
		}

		// "Fully booked at 7pm — next free: 7:30, 8:15" clickable chips, so a diner
		// isn't turned away when a table opens up shortly after their choice.
		function renderSuggestions( list, labels ) {
			if ( ! list || ! list.length ) {
				return;
			}
			labels = labels || [];
			var wrap = document.createElement( 'span' );
			wrap.className = 'dinekit-booking__suggests';
			wrap.appendChild( document.createTextNode( ' ' + ( t.nextFree || 'Next free:' ) + ' ' ) );
			list.forEach( function ( s, i ) {
				var shown = labels[ i ] || s;
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'dinekit-booking__suggest';
				b.textContent = shown;
				b.setAttribute( 'aria-label', fmt( t.chooseTime || 'Choose %s', shown ) );
				b.addEventListener( 'click', function () { timeEl.value = s; check(); } );
				wrap.appendChild( b );
			} );
			availEl.appendChild( wrap );
		}

		var timer;
		function check() {
			say( availEl, '', '' );
			if ( ! dateEl.value || ! timeEl.value || ! partyEl.value ) {
				return;
			}
			clearTimeout( timer );
			timer = setTimeout( function () {
				var url = cfg.restUrl + 'book/check?date=' + encodeURIComponent( dateEl.value ) +
					'&time=' + encodeURIComponent( timeEl.value ) +
					'&party=' + encodeURIComponent( partyEl.value ) +
					( areaEl && areaEl.value !== '0' ? '&area=' + encodeURIComponent( areaEl.value ) : '' );
				url = withLang( url, cfg );
				fetch( url, { headers: { 'X-WP-Nonce': cfg.nonce } } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( d ) {
						if ( d.available ) {
							var msg = cfg.autoConfirm
								? ( d.deposit ? ( t.availDeposit || 'Available · deposit applies' ) : t.available )
								: ( d.deposit ? ( t.reqDeposit || 'Available — request it below · deposit applies' ) : t.availableReq );
							say( availEl, '✓ ' + msg, 'is-ok' );
							submitEl.textContent = origSubmit;
						} else if ( d.areaFull ) {
							// Full in the area they asked for, but there is a table elsewhere.
							say( availEl, '✗ ' + ( t.areaFull || t.notAvailable ), 'is-no' );
							submitEl.textContent = origSubmit;
						} else if ( d.waitlist ) {
							say( availEl, '★ ' + t.waitlistOffer, 'is-wait' );
							submitEl.textContent = t.joinWaitlist;
							renderSuggestions( d.suggestions, d.suggestionLabels );
						} else {
							say( availEl, '✗ ' + t.notAvailable, 'is-no' );
							submitEl.textContent = origSubmit;
							renderSuggestions( d.suggestions, d.suggestionLabels );
						}
					} )
					.catch( function () {} );
			}, 300 );
		}

		dateEl.addEventListener( 'change', loadSlots );
		timeEl.addEventListener( 'change', check );
		partyEl.addEventListener( 'change', check );
		if ( areaEl ) {
			areaEl.addEventListener( 'change', check );
		}
		// Changing a booking (from the link in their email): what we already know
		// is filled in, so only the new date and time need choosing.
		if ( cfg.rebook ) {
			[ 'name', 'email', 'phone' ].forEach( function ( key ) {
				var field = form.querySelector( '[name=' + key + ']' );
				if ( field && ! field.value && cfg.rebook[ key ] ) {
					field.value = cfg.rebook[ key ];
				}
			} );
			if ( cfg.rebook.party && partyEl.querySelector( 'option[value="' + cfg.rebook.party + '"]' ) ) {
				partyEl.value = String( cfg.rebook.party );
			}
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			say( resultEl, '', '' );
			var name = form.querySelector( '[name=name]' ).value.trim();
			var email = form.querySelector( '[name=email]' ).value.trim();
			if ( ! name || ! email || email.indexOf( '@' ) < 1 ) {
				say( resultEl, t.needNameEmail, 'is-no' );
				return;
			}
			submitEl.disabled = true;
			submitEl.classList.add( 'is-loading' );
			var payload = {
				date: dateEl.value,
				time: timeEl.value,
				party: partyEl.value,
				name: name,
				email: email,
				phone: form.querySelector( '[name=phone]' ).value,
				notes: form.querySelector( '[name=notes]' ).value,
				hp: form.querySelector( '[name=hp]' ).value,
			};
			// Extras: the restaurant's own questions, the area, a booking being changed.
			var answers = {};
			var unanswered = '';
			Array.prototype.forEach.call( form.querySelectorAll( '[data-question]' ), function ( box ) {
				var field = box.querySelector( 'input, select' );
				var value = field ? String( field.value ).trim() : '';
				if ( value ) {
					answers[ box.getAttribute( 'data-question' ) ] = value;
				} else if ( box.getAttribute( 'data-required' ) && ! unanswered ) {
					unanswered = box.getAttribute( 'data-label' ) || '';
				}
			} );
			if ( unanswered ) {
				// Nothing was sent: the button must work again once they have answered.
				submitEl.disabled = false;
				submitEl.classList.remove( 'is-loading' );
				say( resultEl, ( t.pleaseAnswer || 'Please answer: %s' ).replace( '%s', unanswered ), 'is-no' );
				return;
			}
			payload.answers = answers;
			if ( areaEl ) {
				payload.area = areaEl.value;
			}
			if ( cfg.rebook && cfg.rebook.token ) {
				payload.replaces = cfg.rebook.token;
			}
			fetch( withLang( cfg.restUrl + 'book', cfg ), {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: JSON.stringify( payload ),
			} )
				.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
				.then( function ( res ) {
					submitEl.disabled = false;
					submitEl.classList.remove( 'is-loading' );
					if ( res.ok && res.d && res.d.ok ) {
						// Deposit due + Stripe live → collect it on-site; else confirm.
						if ( res.d.bookingId && cfg.payNow && cfg.publishableKey && window.Stripe ) {
							startDeposit( root, cfg, t, res.d.bookingId );
							return;
						}
						var title = res.d.waitlist ? t.waitlisted : ( res.d.status === 'confirmed' ? t.tableBooked : t.requestSent );
						renderSuccess( root, title, res.d.message || '' );
						// What a large party is asked to do about pre-ordering.
						if ( res.d.preorder ) {
							var pre = document.createElement( 'p' );
							pre.className = 'dinekit-booking__preorder';
							pre.textContent = res.d.preorder;
							( root.querySelector( '.dinekit-booking__success' ) || root ).appendChild( pre );
						}
					} else {
						say( resultEl, ( res.d && res.d.message ) ? res.d.message : t.genericError, 'is-no' );
					}
				} )
				.catch( function () {
					submitEl.disabled = false;
					submitEl.classList.remove( 'is-loading' );
					say( resultEl, t.networkError, 'is-no' );
				} );
		} );

		loadSlots();
	}

	function init() {
		var nodes = document.querySelectorAll( '.dinekit-booking' );
		Array.prototype.forEach.call( nodes, function ( n ) {
			// Page builders insert the form after load and call init again.
			if ( n.querySelector( '.dinekit-booking__form' ) && ! n.hasAttribute( 'data-dk-ready' ) ) {
				n.setAttribute( 'data-dk-ready', '1' );
				setup( n );
			}
		} );
	}

	window.DineKit = window.DineKit || {};
	window.DineKit.booking = init;

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
