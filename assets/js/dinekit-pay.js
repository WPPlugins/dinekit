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
	fetch( cfg.restUrl + 'pay/' + encodeURIComponent( cfg.token ) + '/intent', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify( {} ),
	} )
		.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
		.then( function ( res ) {
			if ( ! res.ok || ! res.d.clientSecret ) {
				errEl.textContent = ( res.d && res.d.message ) || t.startError || 'Could not start the payment.';
				return;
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
				btn.textContent = fmt( t.payAmount || 'Pay %s', money( cfg.balance ) );
				errEl.textContent = result.error.message || t.payFailed || 'Payment failed.';
			} else {
				showDone();
			}
		} );
	} );
} )();
