/**
 * DineKit pay-by-QR page. Standalone (no theme). Reads window.DINEKIT_PAY, opens
 * a PaymentIntent for the bill balance and mounts the Stripe Payment Element.
 * Fulfilment is webhook-driven server-side (records a card tender on the tab).
 */
( function () {
	'use strict';
	var cfg = window.DINEKIT_PAY;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n || {};
	var sym = cfg.currency || '£';
	function money( n ) {
		var v = Number( n || 0 ).toFixed( 2 );
		return 'after' === cfg.currencyPos ? v + sym : sym + v;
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
	var sub = document.getElementById( 'dk-pay-sub' );
	var amtEl = document.getElementById( 'dk-pay-amount' );
	var elEl = document.getElementById( 'dk-pay-element' );
	var errEl = document.getElementById( 'dk-pay-error' );
	var btn = document.getElementById( 'dk-pay-btn' );
	var done = document.getElementById( 'dk-pay-done' );

	function showDone( msg ) {
		if ( msg ) {
			done.querySelector( 'p' ).textContent = msg;
		}
		elEl.style.display = 'none';
		btn.style.display = 'none';
		errEl.textContent = '';
		sub.textContent = '';
		amtEl.style.display = 'none';
		done.hidden = false;
	}

	if ( ! cfg.valid ) {
		amtEl.textContent = t.invalid || 'This payment link is not valid.';
		btn.style.display = 'none';
		return;
	}
	sub.textContent = cfg.table
		? fmt( t.orderAtTable || 'Order #%1$s · %2$s', cfg.number, cfg.table )
		: fmt( t.orderNumber || 'Order #%s', cfg.number );
	if ( ! cfg.ready ) {
		amtEl.textContent = t.notReady || 'Card payment isn’t available here.';
		btn.style.display = 'none';
		return;
	}
	if ( Number( cfg.balance ) <= 0 ) {
		showDone( t.alreadyPaid || 'This bill is already paid.' );
		return;
	}

	amtEl.textContent = money( cfg.balance );
	btn.textContent = fmt( t.payAmount || 'Pay %s', money( cfg.balance ) );

	var stripe;
	var elements;
	var payTotal = Number( cfg.balance );
	var tipBox = document.getElementById( 'dk-pay-tip' );

	// The restaurant asks for tips: the guest picks one (or none) first, then
	// the card form opens for the bill plus the tip.
	if ( cfg.tips && tipBox ) {
		var tip = 0;
		var round2 = function ( n ) { return Math.round( n * 100 ) / 100; };
		tipBox.hidden = false;
		tipBox.appendChild( mk( 'div', 'dinekit-pay-tip-title', t.tipTitle || 'Add a tip?' ) );
		var row = mk( 'div', 'dinekit-pay-tip-row' );
		var other = document.createElement( 'input' );
		other.type = 'number';
		other.min = '0';
		other.step = '0.01';
		other.inputMode = 'decimal';
		other.className = 'dinekit-pay-tip-other';
		other.setAttribute( 'aria-label', t.tipAmount || 'Tip amount' );
		other.hidden = true;
		var chips = [];
		var paint = function () {
			payTotal = round2( Number( cfg.balance ) + tip );
			amtEl.textContent = money( payTotal );
			btn.textContent = fmt( t.tipContinue || 'Continue to payment · %s', money( payTotal ) );
		};
		paint();
		[ [ 0, t.tipNone || 'No tip' ], [ 5, '5%' ], [ 10, '10%' ], [ 12.5, '12.5%' ], [ -1, t.tipOther || 'Other' ] ].forEach( function ( o ) {
			var b = mk( 'button', 'dinekit-pay-tip-chip' + ( 0 === o[ 0 ] ? ' is-on' : '' ), o[ 1 ] );
			b.type = 'button';
			b.setAttribute( 'data-tip', String( o[ 0 ] ) );
			b.addEventListener( 'click', function () {
				chips.forEach( function ( c ) { c.classList.remove( 'is-on' ); } );
				b.classList.add( 'is-on' );
				other.hidden = -1 !== o[ 0 ];
				tip = o[ 0 ] > 0 ? round2( Number( cfg.balance ) * o[ 0 ] / 100 ) : ( -1 === o[ 0 ] ? Math.max( 0, round2( Number( other.value ) || 0 ) ) : 0 );
				if ( -1 === o[ 0 ] ) {
					other.focus();
				}
				paint();
			} );
			chips.push( b );
			row.appendChild( b );
		} );
		other.addEventListener( 'input', function () {
			tip = Math.max( 0, round2( Number( other.value ) || 0 ) );
			paint();
		} );
		tipBox.appendChild( row );
		tipBox.appendChild( other );
		// One click on Pay: open the card form for this amount, then confirm.
		btn.disabled = false;
		var started = false;
		btn.addEventListener( 'click', function () {
			if ( started ) {
				return;
			}
			started = true;
			chips.forEach( function ( c ) { c.disabled = true; } );
			other.disabled = true;
			if ( tip > 0 ) {
				tipBox.appendChild( mk( 'div', 'dinekit-pay-tip-note', fmt( t.tipIncluded || 'Includes a tip of %s', money( tip ) ) ) );
			}
			btn.disabled = true;
			startPayment( tip );
		}, true );
	} else {
		startPayment( 0 );
	}

	function mk( tag, cls, text ) {
		var n = document.createElement( tag );
		n.className = cls;
		if ( text ) {
			n.textContent = text;
		}
		return n;
	}

	function startPayment( tipAmt ) {
	fetch( cfg.restUrl + 'pay/' + encodeURIComponent( cfg.token ) + '/intent', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify( tipAmt > 0 ? { tip: tipAmt } : {} ),
	} )
		.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
		.then( function ( res ) {
			if ( ! res.ok || ! res.d.clientSecret ) {
				errEl.textContent = ( res.d && res.d.message ) || t.startError || 'Could not start the payment.';
				return;
			}
			if ( res.d.displayAmount ) {
				payTotal = Number( res.d.displayAmount );
				amtEl.textContent = money( payTotal );
				btn.textContent = fmt( t.payAmount || 'Pay %s', money( payTotal ) );
			}
			stripe = window.Stripe( res.d.publishableKey );
			elements = stripe.elements( { clientSecret: res.d.clientSecret } );
			var paymentEl = elements.create( 'payment' );
			// Never leave the guest on a spinner: ready, load error, or give up.
			var loaded = false;
			var failLoad = function ( msg ) {
				if ( loaded ) {
					return;
				}
				loaded = true;
				btn.style.display = 'none';
				errEl.textContent = msg || t.loadError || 'The card form could not load. Your card has not been charged — please ask a member of staff.';
			};
			var loadTimer = window.setTimeout( function () { failLoad(); }, 20000 );
			paymentEl.on( 'ready', function () {
				loaded = true;
				window.clearTimeout( loadTimer );
			} );
			paymentEl.on( 'loaderror', function ( ev ) {
				window.clearTimeout( loadTimer );
				failLoad( ev && ev.error && ev.error.message ? fmt( t.loadErrorWhy || 'The card form could not load: %s', ev.error.message ) : '' );
			} );
			paymentEl.mount( '#dk-pay-element' );
			btn.disabled = false;
		} )
		.catch( function () { errEl.textContent = t.networkError || 'Network error — please try again.'; } );
	}

	btn.addEventListener( 'click', function () {
		if ( ! stripe ) {
			return;
		}
		btn.disabled = true;
		btn.textContent = t.paying || 'Processing…';
		errEl.textContent = '';
		stripe.confirmPayment( {
			elements: elements,
			confirmParams: { return_url: window.location.href },
			redirect: 'if_required',
		} ).then( function ( result ) {
			if ( result.error ) {
				btn.disabled = false;
				btn.textContent = fmt( t.payAmount || 'Pay %s', money( payTotal ) );
				errEl.textContent = result.error.message || t.payFailed || 'Payment failed.';
			} else {
				showDone();
			}
		} );
	} );
} )();
