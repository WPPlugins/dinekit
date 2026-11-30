/**
 * DineKit online ordering — vanilla JS. Builds the menu, a dish configurator
 * (sizes + choose/remove modifiers), a live cart, and checkout. Posts to the
 * public /checkout endpoint; the server recomputes the authoritative total.
 */
( function () {
	'use strict';

	function el( tag, cls, txt ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( txt != null ) {
			e.textContent = txt;
		}
		return e;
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
	// The one rule for turning a typed price into money: the same as the
	// server's Meta\price_number() (includes/meta.php), so the page shows what
	// will be charged. Symbols are ignored; with both a dot and a comma the last
	// one is the decimal mark; a single comma followed by one or two digits is a
	// decimal mark ("12,5" = 12.5), any other comma groups thousands; more than
	// one dot groups thousands. Whole cents; no number = 0.
	function priceNum( p ) {
		if ( typeof p === 'number' ) {
			return isFinite( p ) ? Math.round( p * 100 ) / 100 : 0;
		}
		var s = String( p == null ? '' : p ).replace( /[^0-9.,\-]/g, '' );
		var neg = s.charAt( 0 ) === '-';
		s = s.replace( /-/g, '' );
		var dot = s.lastIndexOf( '.' );
		var com = s.lastIndexOf( ',' );
		if ( dot > -1 && com > -1 ) {
			s = dot > com ? s.replace( /,/g, '' ) : s.replace( /\./g, '' ).replace( /,/g, '.' );
		} else if ( com > -1 ) {
			s = /^[0-9]*,[0-9]{1,2}$/.test( s ) ? s.replace( ',', '.' ) : s.replace( /,/g, '' );
		} else if ( s.split( '.' ).length > 2 ) {
			s = s.replace( /\./g, '' );
		}
		var n = Math.round( ( parseFloat( s ) || 0 ) * 100 ) / 100;
		return neg ? -n : n;
	}

	function setup( root ) {
		var cfg;
		try {
			cfg = JSON.parse( root.getAttribute( 'data-dinekit-order' ) );
		} catch ( e ) {
			return;
		}
		var t = cfg.i18n || {};
		var app = root.querySelector( '.dinekit-order__app' );
		if ( ! app ) {
			return;
		}
		var state = { lines: [], view: 'menu', done: null };
		// An order waiting for its card payment is remembered in this browser,
		// so a refresh (or the bank's 3-D Secure page) brings the guest back to
		// the payment instead of losing it. Only the order id and its key.
		var resumeKey = 'dinekit_pay_' + ( cfg.menuId || 0 ) + '_' + window.location.pathname;
		function saveResume( d ) {
			try { window.localStorage.setItem( resumeKey, JSON.stringify( { id: d.id, key: d.key, at: Date.now() } ) ); } catch ( e ) {}
		}
		function readResume() {
			try {
				var r = JSON.parse( window.localStorage.getItem( resumeKey ) || 'null' );
				return r && r.id && r.key && Date.now() - ( r.at || 0 ) < 6 * 3600 * 1000 ? r : null;
			} catch ( e ) {
				return null;
			}
		}
		function clearResume() {
			try { window.localStorage.removeItem( resumeKey ); } catch ( e ) {}
		}

		// Visually-hidden polite live region so screen readers hear cart changes.
		var live = el( 'div', 'dinekit-order__sr' );
		live.setAttribute( 'aria-live', 'polite' );
		live.setAttribute( 'aria-atomic', 'true' );
		root.appendChild( live );
		function announce( msg ) {
			live.textContent = '';
			// Re-set on the next frame so identical consecutive messages re-announce.
			window.setTimeout( function () { live.textContent = msg; }, 30 );
		}

		// Languages: the menu and every phrase can be swapped for another
		// language without a reload. Only words change; the basket holds dish
		// ids and option positions, so it survives the switch untouched.
		var langs = cfg.languages || [];
		var curLang = cfg.lang || '';
		var packs = {};
		// The heading the page was drawn with belongs to the starting language, so
		// switching back to it restores it (a heading typed into the shortcode is
		// the restaurant's own and never changes).
		var heading0 = root.querySelector( '.dinekit-order__heading' );
		packs[ curLang ] = { menu: cfg.menu, i18n: cfg.i18n, heading: ( heading0 && ! heading0.hasAttribute( 'data-dk-own' ) ) ? heading0.textContent : null };
		var LANG_KEY = 'dinekit_lang';
		var langSelect = null;
		function langStored() {
			try { return window.localStorage.getItem( LANG_KEY ); } catch ( e ) { return null; }
		}
		function langStore( code ) {
			// '-' = the guest chose the restaurant's own language on purpose.
			try { window.localStorage.setItem( LANG_KEY, code || '-' ); } catch ( e ) {}
		}
		function langKnown( code ) {
			return langs.some( function ( l ) { return l.code === code; } );
		}
		// The first of the phone's languages the restaurant offers ("de-AT" → "de").
		function langOfPhone() {
			var list = navigator.languages || [ navigator.language || '' ];
			for ( var i = 0; i < list.length; i++ ) {
				var want = String( list[ i ] || '' ).toLowerCase();
				for ( var j = 0; j < langs.length; j++ ) {
					if ( langs[ j ].code === want || langs[ j ].code.split( '-' )[ 0 ] === want.split( '-' )[ 0 ] ) {
						return langs[ j ].code;
					}
				}
			}
			return '';
		}
		// Appended to read-only requests so the server answers in this language.
		function langQuery( sep ) {
			return curLang ? sep + 'dinekit_lang=' + encodeURIComponent( curLang ) : '';
		}
		function buildLangPicker() {
			if ( ! langs.length ) {
				return;
			}
			var wrap = el( 'label', 'dinekit-order__lang' );
			wrap.appendChild( el( 'span', 'dinekit-order__sr', cfg.langChoose || 'Language' ) );
			var globe = el( 'span', 'dinekit-order__lang-icon' );
			globe.setAttribute( 'aria-hidden', 'true' );
			globe.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 3.8 5.6 3.8 9S14.5 18.4 12 21c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z"/></svg>';
			wrap.appendChild( globe );
			langSelect = document.createElement( 'select' );
			langSelect.className = 'dinekit-order__lang-select';
			var first = document.createElement( 'option' );
			first.value = '';
			first.textContent = cfg.langSource || '';
			langSelect.appendChild( first );
			langs.forEach( function ( l ) {
				var o = document.createElement( 'option' );
				o.value = l.code;
				o.textContent = l.name;
				o.setAttribute( 'lang', l.code );
				langSelect.appendChild( o );
			} );
			langSelect.value = curLang;
			langSelect.addEventListener( 'change', function () {
				var code = langSelect.value;
				langStore( code );
				switchLang( code );
			} );
			wrap.appendChild( langSelect );
			root.insertBefore( wrap, root.firstChild );
		}
		function applyLang( code ) {
			var p = packs[ code ];
			// Whatever the guest already typed at checkout is put back afterwards.
			var typed = {};
			Array.prototype.forEach.call( app.querySelectorAll( '.dinekit-order__form [name]' ), function ( f ) {
				if ( f.type === 'radio' || f.type === 'checkbox' ) {
					if ( f.checked ) { typed[ f.name ] = f.value; }
				} else {
					typed[ f.name ] = f.value;
				}
			} );
			cfg.menu = p.menu;
			cfg.i18n = p.i18n;
			t = p.i18n || {};
			curLang = code;
			cfg.lang = code;
			var dir = 'ltr';
			langs.forEach( function ( l ) { if ( l.code === code ) { dir = l.dir || 'ltr'; } } );
			if ( code ) {
				root.setAttribute( 'lang', code );
			} else {
				root.removeAttribute( 'lang' );
			}
			if ( dir === 'rtl' ) {
				root.setAttribute( 'dir', 'rtl' );
			} else {
				root.removeAttribute( 'dir' );
			}
			var heading = root.querySelector( '.dinekit-order__heading' );
			if ( heading && ! heading.hasAttribute( 'data-dk-own' ) && p.heading ) {
				heading.textContent = p.heading;
			}
			if ( langSelect ) {
				langSelect.value = code;
			}
			render();
			Array.prototype.forEach.call( app.querySelectorAll( '.dinekit-order__form [name]' ), function ( f ) {
				if ( ! Object.prototype.hasOwnProperty.call( typed, f.name ) || f.name === 'when' || f.name === 'whenDate' ) {
					return;
				}
				if ( f.type === 'radio' || f.type === 'checkbox' ) {
					f.checked = f.value === typed[ f.name ];
				} else {
					f.value = typed[ f.name ];
				}
			} );
		}
		function switchLang( code, fallback ) {
			if ( code === curLang ) {
				if ( fallback ) { fallback(); }
				return;
			}
			if ( packs[ code ] ) {
				applyLang( code );
				return;
			}
			root.classList.add( 'is-switching' );
			if ( langSelect ) { langSelect.disabled = true; }
			fetch( cfg.restUrl + 'order-text?menu=' + encodeURIComponent( cfg.menuId || 0 ) + ( code ? '&dinekit_lang=' + encodeURIComponent( code ) : '' ), { credentials: 'same-origin' } )
				.then( function ( r ) { return r.ok ? r.json() : null; } )
				.then( function ( d ) {
					if ( ! d || ! d.i18n || ! Array.isArray( d.menu ) || ( d.lang || '' ) !== code ) {
						throw new Error( 'lang' );
					}
					packs[ code ] = { menu: d.menu, i18n: d.i18n, heading: d.heading || null };
					root.classList.remove( 'is-switching' );
					if ( langSelect ) { langSelect.disabled = state.view === 'pay'; }
					applyLang( code );
				} )
				.catch( function () {
					// Could not load it: stay in the language already on screen.
					root.classList.remove( 'is-switching' );
					if ( langSelect ) { langSelect.disabled = state.view === 'pay'; langSelect.value = curLang; }
					if ( fallback ) { fallback(); }
				} );
		}

		function money( n ) {
			var v = ( Math.round( n * 100 ) / 100 ).toFixed( 2 );
			return cfg.currencyPos === 'after' ? v + cfg.currency : cfg.currency + v;
		}
		function findItem( id ) {
			for ( var i = 0; i < cfg.menu.length; i++ ) {
				var items = cfg.menu[ i ].items;
				for ( var j = 0; j < items.length; j++ ) {
					if ( items[ j ].id === id ) {
						return items[ j ];
					}
				}
			}
			return null;
		}
		function lineUnit( line ) {
			var item = findItem( line.itemId );
			if ( ! item ) {
				return 0;
			}
			var base = priceNum( ( item.prices[ line.priceIndex ] || item.prices[ 0 ] || {} ).amount );
			Object.keys( line.choices || {} ).forEach( function ( gi ) {
				( line.choices[ gi ] || [] ).forEach( function ( oi ) {
					var g = item.modifiers[ gi ];
					if ( g && g.type === 'choose' && g.options[ oi ] ) {
						base += priceNum( g.options[ oi ].price );
					}
				} );
			} );
			return base;
		}
		function lineTotal( line ) {
			return lineUnit( line ) * line.qty;
		}
		function subtotal() {
			return state.lines.reduce( function ( s, l ) { return s + lineTotal( l ); }, 0 );
		}
		// Tax added on top of the prices, for restaurants that price before tax
		// (cfg.tax is null otherwise). Same method as the server: amounts are
		// grouped by rate and each group's tax is rounded once. Display only;
		// the server works out what is charged.
		function taxAdded( fee ) {
			var tx = cfg.tax;
			if ( ! tx || ! tx.rates ) {
				return 0;
			}
			var bucket = {};
			function put( rid, amount ) {
				var key = rid && tx.rates[ rid ] !== undefined ? rid : 'none';
				bucket[ key ] = ( bucket[ key ] || 0 ) + amount;
			}
			state.lines.forEach( function ( line ) {
				var item = findItem( line.itemId );
				if ( ! item ) {
					return;
				}
				var dish = item.tax || '';
				put( dish, priceNum( ( item.prices[ line.priceIndex ] || item.prices[ 0 ] || {} ).amount ) * line.qty );
				Object.keys( line.choices || {} ).forEach( function ( gi ) {
					( line.choices[ gi ] || [] ).forEach( function ( oi ) {
						var g = item.modifiers[ gi ];
						if ( g && g.type === 'choose' && g.options[ oi ] ) {
							var p = priceNum( g.options[ oi ].price );
							if ( p ) {
								put( g.options[ oi ].tax || g.tax || dish, p * line.qty );
							}
						}
					} );
				} );
			} );
			if ( fee > 0 ) {
				put( tx.charge, fee );
			}
			var sum = 0;
			Object.keys( bucket ).forEach( function ( k ) {
				var pct = k === 'none' ? 0 : Number( tx.rates[ k ] ) || 0;
				var gross = Math.round( bucket[ k ] * 100 + 1e-7 ) / 100;
				sum += Math.round( gross * pct + 1e-7 ) / 100;
			} );
			return Math.round( sum * 100 ) / 100;
		}
		// A basket amount, marked "+ tax" when tax is still to be added.
		function moneyBeforeTax( v ) {
			return money( v ) + ( cfg.tax ? ' ' + ( t.plusTax || '+ tax' ) : '' );
		}
		function optsLabel( line ) {
			var item = findItem( line.itemId );
			if ( ! item ) {
				return '';
			}
			var parts = [];
			// Read from the menu as it is worded now, so a size already in the
			// basket follows the guest's language like everything else.
			var sizeLabel = ( item.prices[ line.priceIndex ] || {} ).label || line.priceLabel;
			if ( item.prices.length > 1 && sizeLabel ) {
				parts.push( sizeLabel );
			}
			Object.keys( line.choices || {} ).forEach( function ( gi ) {
				( line.choices[ gi ] || [] ).forEach( function ( oi ) {
					var g = item.modifiers[ gi ];
					if ( g && g.options[ oi ] ) {
						parts.push( g.options[ oi ].label );
					}
				} );
			} );
			Object.keys( line.removed || {} ).forEach( function ( gi ) {
				( line.removed[ gi ] || [] ).forEach( function ( oi ) {
					var g = item.modifiers[ gi ];
					if ( g && g.options[ oi ] ) {
						parts.push( fmt( t.withoutLower || 'no %s', g.options[ oi ].label ) );
					}
				} );
			} );
			return parts.join( ', ' );
		}

		/* ---- render ---- */
		// Motion state: animate on view change + pulse the cart when it grows.
		// All animations are CSS and gated by prefers-reduced-motion.
		var lastView = null;
		var lastCount = 0;
		var justAdded = false;
		function render() {
			app.innerHTML = '';
			var viewChanged = lastView !== state.view;
			lastView = state.view;
			var count = state.lines.reduce( function ( s, l ) { return s + l.qty; }, 0 );
			var prevCount = lastCount;
			justAdded = count > prevCount;
			lastCount = count;
			// Announce cart changes to assistive tech (not on plain view switches).
			if ( count !== prevCount ) {
				announce( count > 0
					? fmt( count === 1 ? ( t.cartOne || '%1$d item · Total %2$s' ) : ( t.cartMany || '%1$d items · Total %2$s' ), count, money( subtotal() ) )
					: ( t.empty || 'Your basket is empty.' ) );
			}
			// The "Order online" heading is redundant once we're on the receipt.
			var heading = root.querySelector( '.dinekit-order__heading' );
			if ( heading ) { heading.style.display = state.view === 'done' ? 'none' : ''; }
			if ( langSelect ) { langSelect.disabled = state.view === 'pay'; }
			if ( state.view === 'done' ) {
				renderDone();
			} else if ( state.view === 'pay' ) {
				renderPay();
			} else if ( state.view === 'checkout' ) {
				renderCheckout();
			} else {
				renderMenu();
			}
			// Subtle enter animation when the view changes (menu→checkout→pay→done).
			if ( viewChanged && app.firstChild && app.firstChild.classList ) {
				app.firstChild.classList.add( 'dinekit-order__enter' );
			}
			renderBar();
		}

		// Sticky bottom "view order" bar — mobile only (hidden ≥768px via CSS).
		// One-tap to checkout; mirrors the cart's min-order guard.
		function renderBar() {
			if ( state.view !== 'menu' || ! state.lines.length ) {
				return;
			}
			var count = state.lines.reduce( function ( s, l ) { return s + l.qty; }, 0 );
			var bar = el( 'button', 'dinekit-order__bar' );
			bar.type = 'button';
			bar.appendChild( el( 'span', 'dinekit-order__bar-count', String( count ) ) );
			var label = el( 'span', 'dinekit-order__bar-label', t.viewOrder || 'View order' );
			bar.appendChild( label );
			bar.appendChild( el( 'span', 'dinekit-order__bar-total', moneyBeforeTax( subtotal() ) ) );
			var min = cfg.minOrder || 0;
			if ( min > 0 && subtotal() < min ) {
				bar.disabled = true;
				bar.classList.add( 'is-min' );
				label.textContent = fmt( t.minOrderAmt || 'Minimum order %s', money( min ) );
			}
			if ( justAdded && ! bar.disabled ) {
				bar.classList.add( 'is-bump' );
			}
			bar.addEventListener( 'click', function () { state.view = 'checkout'; render(); } );
			app.appendChild( bar );
		}

		function renderMenu() {
			var grid = el( 'div', 'dinekit-order__grid' );
			var menuCol = el( 'div', 'dinekit-order__menu' );
			if ( cfg.tableMode ) {
				menuCol.appendChild( el( 'div', 'dinekit-order__table-banner', fmt( t.orderingAt || 'Ordering at %s', cfg.tableName ) ) );
			}
			cfg.menu.forEach( function ( sec ) {
				if ( ! sec.items.length ) {
					return;
				}
				// A flat menu (no sections) has one nameless group — no header.
				if ( sec.name ) {
					var secHead = el( 'h3', 'dinekit-order__section' + ( sec.color ? ' dinekit-order__section--tinted' : '' ), sec.name );
					if ( sec.color && /^#[0-9a-f]{3,8}$/i.test( sec.color ) ) {
						secHead.style.setProperty( '--dko-section', sec.color );
					}
					menuCol.appendChild( secHead );
				}
				// The dishes of one section sit in their own box, so a picture
				// grid starts afresh under every heading.
				var secBox = el( 'div', 'dinekit-order__items' );
				menuCol.appendChild( secBox );
				sec.items.forEach( function ( item ) {
					var hasImg = !! ( item.image && item.image.thumb );
					var off = item.available === false;
					var card = el( 'div', 'dinekit-order__item' + ( hasImg ? ' dinekit-order__item--has-img' : '' ) + ( off ? ' dinekit-order__item--off' : '' ) );
					if ( hasImg ) {
						var im = document.createElement( 'img' );
						im.className = 'dinekit-order__item-img';
						im.src = item.image.thumb;
						im.alt = item.title;
						im.loading = 'lazy';
						card.appendChild( im );
					}
					var info = el( 'div', 'dinekit-order__item-info' );
					var nameEl = el( 'div', 'dinekit-order__item-name', item.title );
					if ( item.badge ) {
						nameEl.appendChild( document.createTextNode( ' ' ) );
						var badgeEl = el( 'span', 'dinekit-order__badge dinekit-order__badge--h' + ( Number( item.badgeHue ) || 0 ), item.badge );
						if ( item.badgeStyle ) {
							badgeEl.style.cssText = String( item.badgeStyle );
						}
						nameEl.appendChild( badgeEl );
					}
					info.appendChild( nameEl );
					if ( item.desc ) {
						info.appendChild( el( 'div', 'dinekit-order__item-desc', item.desc ) );
					}
					var tags = allergenInfo( item );
					if ( tags ) {
						info.appendChild( tags );
					}
					if ( off ) {
						// Kept visible (popular dishes stay on the menu) but not orderable.
						info.appendChild( el( 'div', 'dinekit-order__item-off', t.unavailable || 'Currently unavailable' ) );
					} else {
						var price = item.prices.length > 1
							? fmt( t.fromPrice || 'from %s', money( priceNum( item.prices[ 0 ].amount ) ) )
							: money( priceNum( item.prices[ 0 ].amount ) );
						info.appendChild( el( 'div', 'dinekit-order__item-price', price ) );
					}
					card.appendChild( info );
					if ( ! off ) {
						var add = el( 'button', 'dinekit-order__add', t.add || 'Add' );
						add.type = 'button';
						add.setAttribute( 'aria-label', fmt( t.addDish || 'Add %s', item.title ) );
						add.addEventListener( 'click', function () { onAdd( item ); } );
						card.appendChild( add );
					}
					secBox.appendChild( card );
				} );
			} );
			grid.appendChild( menuCol );
			grid.appendChild( renderCart() );
			app.appendChild( grid );
		}

		function stepper( onMinus, onPlus, value ) {
			var q = el( 'div', 'dinekit-order__qty' );
			var minus = el( 'button', null, '−' );
			minus.type = 'button';
			minus.setAttribute( 'aria-label', t.decrease || 'Decrease quantity' );
			minus.addEventListener( 'click', onMinus );
			var plus = el( 'button', null, '+' );
			plus.type = 'button';
			plus.setAttribute( 'aria-label', t.increase || 'Increase quantity' );
			plus.addEventListener( 'click', onPlus );
			q.appendChild( minus );
			q.appendChild( el( 'span', null, String( value ) ) );
			q.appendChild( plus );
			return q;
		}

		function renderCart() {
			var cart = el( 'div', 'dinekit-order__cart' );
			cart.appendChild( el( 'h3', 'dinekit-order__cart-title', t.yourOrder || 'Your order' ) );
			if ( ! state.lines.length ) {
				cart.appendChild( el( 'p', 'dinekit-order__cart-empty', t.empty || 'Your basket is empty.' ) );
				return cart;
			}
			state.lines.forEach( function ( line, idx ) {
				var row = el( 'div', 'dinekit-order__cart-line' );
				var left = el( 'div', 'dinekit-order__cart-left' );
				left.appendChild( el( 'div', 'dinekit-order__cart-name', ( findItem( line.itemId ) || {} ).title ) );
				var ol = optsLabel( line );
				if ( ol ) {
					left.appendChild( el( 'div', 'dinekit-order__cart-opts', ol ) );
				}
				left.appendChild( stepper(
					function () { line.qty--; if ( line.qty < 1 ) { state.lines.splice( idx, 1 ); } render(); },
					function () { if ( line.qty < 20 ) { line.qty++; } render(); },
					line.qty
				) );
				row.appendChild( left );
				row.appendChild( el( 'div', 'dinekit-order__cart-price', money( lineTotal( line ) ) ) );
				cart.appendChild( row );
			} );
			var sub = el( 'div', 'dinekit-order__subtotal' );
			sub.appendChild( el( 'span', null, t.total || 'Total' ) );
			sub.appendChild( el( 'strong', null, moneyBeforeTax( subtotal() ) ) );
			if ( justAdded ) {
				sub.classList.add( 'is-bump' );
			}
			cart.appendChild( sub );
			var min = cfg.minOrder || 0;
			var co = el( 'button', 'dinekit-order__checkout', t.checkout || 'Checkout' );
			co.type = 'button';
			if ( min > 0 && subtotal() < min ) {
				co.disabled = true;
				co.textContent = fmt( t.minOrderAmt || 'Minimum order %s', money( min ) );
			}
			co.addEventListener( 'click', function () { state.view = 'checkout'; render(); } );
			cart.appendChild( co );
			return cart;
		}

		function onAdd( item ) {
			if ( item.prices.length <= 1 && ( ! item.modifiers || ! item.modifiers.length ) ) {
				state.lines.push( { itemId: item.id, priceIndex: 0, priceLabel: '', choices: {}, removed: {}, qty: 1 } );
				render();
				return;
			}
			openConfig( item );
		}

		function openConfig( item ) {
			var sel = { priceIndex: 0, choices: {}, removed: {}, qty: 1 };
			( item.modifiers || [] ).forEach( function ( g, gi ) {
				if ( g.type === 'choose' && g.min >= 1 && ( g.options || [] ).length ) {
					sel.choices[ gi ] = [ 0 ];
				}
			} );

			// Remember what was focused so we can restore it when the dialog closes.
			var trigger = document.activeElement;

			var overlay = el( 'div', 'dinekit-order__overlay' );
			var modal = el( 'div', 'dinekit-order__modal' );
			modal.setAttribute( 'role', 'dialog' );
			modal.setAttribute( 'aria-modal', 'true' );
			modal.setAttribute( 'aria-label', item.title );
			modal.tabIndex = -1;
			var close = function () {
				if ( overlay.parentNode ) {
					overlay.parentNode.removeChild( overlay );
				}
				if ( trigger && trigger.focus ) {
					trigger.focus();
				}
			};

			var x = el( 'button', 'dinekit-order__modal-close', '×' );
			x.type = 'button';
			x.setAttribute( 'aria-label', t.close || 'Close' );
			x.addEventListener( 'click', close );
			modal.appendChild( x );
			if ( item.image && item.image.thumb ) {
				var mim = document.createElement( 'img' );
				mim.className = 'dinekit-order__modal-img';
				mim.src = item.image.thumb;
				mim.alt = item.title;
				mim.loading = 'lazy';
				modal.appendChild( mim );
			}
			modal.appendChild( el( 'h3', null, item.title ) );
			if ( item.desc ) {
				modal.appendChild( el( 'p', 'dinekit-order__modal-desc', item.desc ) );
			}
			var mtags = allergenInfo( item );
			if ( mtags ) {
				modal.appendChild( mtags );
			}

			if ( item.prices.length > 1 ) {
				var pg = el( 'div', 'dinekit-order__group' );
				pg.setAttribute( 'role', 'group' );
				pg.setAttribute( 'aria-label', t.size || 'Size' );
				pg.appendChild( el( 'div', 'dinekit-order__group-label', t.size || 'Size' ) );
				item.prices.forEach( function ( p, pi ) {
					var lab = el( 'label', 'dinekit-order__opt' );
					var inp = document.createElement( 'input' );
					inp.type = 'radio';
					inp.name = 'dinekit-price';
					if ( pi === 0 ) {
						inp.checked = true;
					}
					inp.addEventListener( 'change', function () { sel.priceIndex = pi; upd(); } );
					lab.appendChild( inp );
					lab.appendChild( el( 'span', null, ( p.label || t.price || 'Price' ) + ' — ' + money( priceNum( p.amount ) ) ) );
					pg.appendChild( lab );
				} );
				modal.appendChild( pg );
			}

			( item.modifiers || [] ).forEach( function ( g, gi ) {
				// Nothing to choose from: show no empty heading (the server skips it too).
				if ( ! ( g.options || [] ).length ) {
					return;
				}
				var grp = el( 'div', 'dinekit-order__group' );
				var lbl = g.type === 'choose' && g.min < 1 ? fmt( t.optionalGroup || '%s (optional)', g.name ) : g.name;
				grp.setAttribute( 'role', 'group' );
				grp.setAttribute( 'aria-label', lbl );
				grp.appendChild( el( 'div', 'dinekit-order__group-label', lbl ) );
				( g.options || [] ).forEach( function ( o, oi ) {
					var lab = el( 'label', 'dinekit-order__opt' );
					var inp = document.createElement( 'input' );
					if ( g.type === 'remove' ) {
						inp.type = 'checkbox';
						inp.addEventListener( 'change', function () {
							sel.removed[ gi ] = sel.removed[ gi ] || [];
							if ( inp.checked ) {
								sel.removed[ gi ].push( oi );
							} else {
								sel.removed[ gi ] = sel.removed[ gi ].filter( function ( v ) { return v !== oi; } );
							}
						} );
						lab.appendChild( inp );
						lab.appendChild( el( 'span', null, fmt( t.without || 'No %s', o.label ) ) );
					} else {
						var single = ( g.max === 1 );
						inp.type = single ? 'radio' : 'checkbox';
						inp.name = 'dinekit-g' + gi;
						if ( single && ( sel.choices[ gi ] || [] )[ 0 ] === oi ) {
							inp.checked = true;
						}
						inp.addEventListener( 'change', function () {
							if ( single ) {
								sel.choices[ gi ] = [ oi ];
							} else {
								sel.choices[ gi ] = sel.choices[ gi ] || [];
								if ( inp.checked ) {
									if ( g.max && sel.choices[ gi ].length >= g.max ) {
										inp.checked = false;
										return;
									}
									sel.choices[ gi ].push( oi );
								} else {
									sel.choices[ gi ] = sel.choices[ gi ].filter( function ( v ) { return v !== oi; } );
								}
							}
							upd();
						} );
						var label = o.label + ( priceNum( o.price ) > 0 ? ' (+' + money( priceNum( o.price ) ) + ')' : '' );
						lab.appendChild( inp );
						lab.appendChild( el( 'span', null, label ) );
					}
					grp.appendChild( lab );
				} );
				modal.appendChild( grp );
			} );

			var foot = el( 'div', 'dinekit-order__modal-foot' );
			foot.appendChild( stepper(
				function () { if ( sel.qty > 1 ) { sel.qty--; upd(); } },
				function () { if ( sel.qty < 20 ) { sel.qty++; upd(); } },
				1
			) );
			var addBtn = el( 'button', 'dinekit-order__modal-add' );
			addBtn.type = 'button';
			addBtn.addEventListener( 'click', function () {
				state.lines.push( {
					itemId: item.id,
					priceIndex: sel.priceIndex,
					priceLabel: ( item.prices[ sel.priceIndex ] || {} ).label || '',
					choices: sel.choices,
					removed: sel.removed,
					qty: sel.qty,
				} );
				close();
				render();
			} );
			foot.appendChild( addBtn );
			modal.appendChild( foot );

			overlay.appendChild( modal );
			overlay.addEventListener( 'click', function ( e ) { if ( e.target === overlay ) { close(); } } );
			// Keyboard: ESC closes, Tab is trapped inside the dialog.
			overlay.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Escape' ) {
					e.preventDefault();
					close();
					return;
				}
				if ( e.key !== 'Tab' ) {
					return;
				}
				var f = modal.querySelectorAll( 'button, input, select, textarea, [href], [tabindex]:not([tabindex="-1"])' );
				if ( ! f.length ) {
					return;
				}
				var first = f[ 0 ];
				var last = f[ f.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && document.activeElement === last ) {
					e.preventDefault();
					first.focus();
				}
			} );
			document.body.appendChild( overlay );
			// Move focus into the dialog (the close button is a safe first stop).
			x.focus();

			function unit() {
				var base = priceNum( item.prices[ sel.priceIndex ].amount );
				Object.keys( sel.choices ).forEach( function ( gi ) {
					( sel.choices[ gi ] || [] ).forEach( function ( oi ) {
						var g = item.modifiers[ gi ];
						if ( g && g.type === 'choose' && g.options[ oi ] ) {
							base += priceNum( g.options[ oi ].price );
						}
					} );
				} );
				return base;
			}
			function upd() {
				foot.querySelector( '.dinekit-order__qty span' ).textContent = String( sel.qty );
				addBtn.textContent = fmt( t.addToOrderAmt || 'Add to order · %s', money( unit() * sel.qty ) );
			}
			upd();
		}

		// Show an H:i slot the way the site's Time format says (PHP date tokens
		// g G h H i a A; anything else is literal). The value sent stays H:i.
		function timeLabel( hm ) {
			var f = cfg.timeFormat || '';
			if ( ! f || ! /^\d{2}:\d{2}$/.test( hm ) ) {
				return hm;
			}
			var h = parseInt( hm.slice( 0, 2 ), 10 );
			var m = hm.slice( 3, 5 );
			var h12 = h % 12 || 12;
			var out = '';
			for ( var i = 0; i < f.length; i++ ) {
				var c = f.charAt( i );
				if ( c === '\\' ) { i++; out += f.charAt( i ); continue; }
				if ( c === 'g' ) { out += h12; }
				else if ( c === 'G' ) { out += h; }
				else if ( c === 'h' ) { out += ( h12 < 10 ? '0' : '' ) + h12; }
				else if ( c === 'H' ) { out += hm.slice( 0, 2 ); }
				else if ( c === 'i' ) { out += m; }
				else if ( c === 'a' ) { out += h < 12 ? ( t.am || 'am' ) : ( t.pm || 'pm' ); }
				else if ( c === 'A' ) { out += h < 12 ? ( t.amUpper || 'AM' ) : ( t.pmUpper || 'PM' ); }
				else { out += c; }
			}
			return out;
		}

		// Allergens, "may contain" and dietary tags for a dish, worded as on the
		// menu, so a diner can check before paying. Nothing shown = none declared.
		function allergenInfo( item ) {
			var all = item.allergens || [];
			var tr = item.traces || [];
			var diet = item.dietary || [];
			if ( ! all.length && ! tr.length && ! diet.length ) {
				return null;
			}
			var box = el( 'div', 'dinekit-order__allergens' );
			if ( diet.length ) {
				var dl = el( 'div', 'dinekit-order__diet' );
				diet.forEach( function ( d ) {
					dl.appendChild( el( 'span', 'dinekit-order__diet-tag', d ) );
				} );
				box.appendChild( dl );
			}
			if ( all.length ) {
				box.appendChild( el( 'div', 'dinekit-order__contains', fmt( t.contains || 'Contains: %s', all.join( ', ' ) ) ) );
			}
			if ( tr.length ) {
				box.appendChild( el( 'div', 'dinekit-order__traces', fmt( t.mayContain || 'May contain: %s', tr.join( ', ' ) ) ) );
			}
			return box;
		}

		function buildSlots() {
			var now = new Date();
			var start = now.getHours() * 60 + now.getMinutes() + ( cfg.prepMins || 0 );
			start = Math.ceil( start / 15 ) * 15;
			var slots = [];
			for ( var m = start; m <= 23 * 60; m += 15 ) {
				var h = Math.floor( m / 60 );
				var mm = m % 60;
				slots.push( ( h < 10 ? '0' : '' ) + h + ':' + ( mm < 10 ? '0' : '' ) + mm );
			}
			return slots.slice( 0, 40 );
		}

		// 15-min slots inside a future day's open periods (from checkout-slots).
		function buildSlotsForPeriods( periods ) {
			var slots = [];
			( periods || [] ).forEach( function ( p ) {
				if ( ! p || ! p.open || ! p.close ) {
					return;
				}
				var from = parseInt( p.open.slice( 0, 2 ), 10 ) * 60 + parseInt( p.open.slice( 3, 5 ), 10 );
				var to = parseInt( p.close.slice( 0, 2 ), 10 ) * 60 + parseInt( p.close.slice( 3, 5 ), 10 );
				from = Math.ceil( from / 15 ) * 15;
				for ( var m = from; m < to; m += 15 ) {
					var h = Math.floor( m / 60 );
					var mm = m % 60;
					slots.push( ( h < 10 ? '0' : '' ) + h + ':' + ( mm < 10 ? '0' : '' ) + mm );
				}
			} );
			return slots.slice( 0, 60 );
		}

		// The days a diner may schedule for: today plus preorderDays ahead.
		function preorderDays() {
			var out = [];
			var base = cfg.todayIso ? new Date( cfg.todayIso + 'T12:00:00' ) : new Date();
			for ( var i = 0; i <= ( cfg.preorderDays || 0 ); i++ ) {
				var d = new Date( base );
				d.setDate( base.getDate() + i );
				var iso = d.toISOString().slice( 0, 10 );
				var label = i === 0 ? ( t.today || 'Today' )
					: i === 1 ? ( t.tomorrow || 'Tomorrow' )
						: d.toLocaleDateString( undefined, { weekday: 'short', day: 'numeric', month: 'short' } );
				out.push( { iso: i === 0 ? '' : iso, label: label } );
			}
			return out;
		}

		// Grey out fulfilment times the kitchen is already full for, so a diner
		// doesn't pick one and only find out when their order is refused at the
		// very end. Purely a courtesy: place_order re-checks server-side and is
		// still the authority, so a stale answer here can't oversell a slot.
		function markFullSlots( sel, date ) {
			var times = [];
			for ( var i = 0; i < sel.options.length; i++ ) {
				times.push( sel.options[ i ].value );
			}
			if ( ! times.length || ! cfg.restUrl ) {
				return;
			}
			fetch( cfg.restUrl + 'checkout-slots?times=' + encodeURIComponent( times.join( ',' ) ) + ( date ? '&date=' + encodeURIComponent( date ) : '' ) + langQuery( '&' ), { credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.ok ? r.json() : null;
				} )
				.then( function ( d ) {
					if ( ! d || ! d.full || ! d.full.length ) {
						return;
					}
					var full = {};
					d.full.forEach( function ( v ) {
						full[ v ] = 1;
					} );
					var selectedWentFull = false;
					for ( var i = 0; i < sel.options.length; i++ ) {
						var o = sel.options[ i ];
						if ( full[ o.value ] ) {
							o.disabled = true;
							o.textContent = fmt( t.slotFullAt || '%s — fully booked', o.textContent );
							if ( o.selected ) {
								selectedWentFull = true;
							}
						}
					}
					// If what was pre-selected is one of them, move to the first
					// time that's still open rather than leaving a dead choice.
					if ( selectedWentFull ) {
						for ( var j = 0; j < sel.options.length; j++ ) {
							if ( ! sel.options[ j ].disabled ) {
								sel.selectedIndex = j;
								break;
							}
						}
					}
				} )
				.catch( function () {
					// Availability is a nicety — never let it block checkout.
				} );
		}

		function renderCheckout() {
			var box = el( 'div', 'dinekit-order__checkout-box' );
			var back = el( 'button', 'dinekit-order__back', '‹ ' + ( t.back || 'Back to menu' ) );
			back.type = 'button';
			back.addEventListener( 'click', function () { state.view = 'menu'; render(); } );
			box.appendChild( back );

			// Fulfilment: collection (default) or delivery (when the venue offers it).
			state.fulfilment = state.fulfilment || 'collection';
			var deliver = !! ( cfg.delivery && state.fulfilment === 'delivery' );
			// With zones by postcode the fee is not known until the postcode is.
			var feeVal = deliver ? ( cfg.deliveryZones ? 0 : ( cfg.deliveryFee || 0 ) ) : 0;
			var zoneMin = 0;
			var taxVal = taxAdded( feeVal );
			// A tip, when the restaurant asks for one and the guest pays by card
			// now: a % of the food, or their own amount. None is chosen for them.
			function tipNow() {
				if ( ! cfg.tips || ( cfg.payLater && ! deliver && state.payLater ) ) {
					return 0;
				}
				var pct = Number( state.tipPct ) || 0;
				if ( -1 === pct ) {
					return Math.max( 0, Math.round( ( Number( state.tipOther ) || 0 ) * 100 ) / 100 );
				}
				return pct > 0 ? Math.round( subtotal() * pct ) / 100 : 0;
			}
			// Loyalty points the guest is spending (after the emailed code checks out).
			function ptsOff() {
				var p = state.points;
				if ( ! cfg.spendPoints || ! p || ! p.pass ) {
					return 0;
				}
				var use = Math.max( 0, Math.min( Number( p.use ) || 0, Number( p.have ) || 0 ) );
				return Math.min( Math.round( use * Number( p.value ) * 100 ) / 100, subtotal() );
			}
			var orderTotal = subtotal() + feeVal + taxVal + tipNow() - ptsOff();
			if ( cfg.delivery ) {
				var seg = el( 'div', 'dinekit-order__fulfil' );
				seg.setAttribute( 'role', 'group' );
				seg.setAttribute( 'aria-label', t.fulfilment || 'Collection or delivery' );
				[ [ 'collection', t.collection || 'Collection' ], [ 'delivery', t.delivery || 'Delivery' ] ].forEach( function ( opt ) {
					var active = state.fulfilment === opt[ 0 ];
					var bt = el( 'button', 'dinekit-order__fulfil-btn' + ( active ? ' is-active' : '' ), opt[ 1 ] );
					bt.type = 'button';
					bt.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
					bt.addEventListener( 'click', function () { state.fulfilment = opt[ 0 ]; render(); } );
					seg.appendChild( bt );
				} );
				box.appendChild( seg );
			}

			// Order lines — editable here too. On phones the menu view's cart panel
			// is effectively out of reach (the sticky bar jumps straight here), so
			// checkout must let the guest change a quantity or remove a line.
			// Edits update totals in place: a re-render would wipe anything the
			// guest has already typed into the form below.
			state.lines.forEach( function ( line ) {
				var r = el( 'div', 'dinekit-order__sum-line dinekit-order__sum-line--item' );
				var left = el( 'div', 'dinekit-order__cart-left' );
				left.appendChild( el( 'div', 'dinekit-order__cart-name', ( findItem( line.itemId ) || {} ).title ) );
				var ol = optsLabel( line );
				if ( ol ) {
					left.appendChild( el( 'div', 'dinekit-order__cart-opts', ol ) );
				}
				var price = el( 'span', 'dinekit-order__cart-price', money( lineTotal( line ) ) );
				var qtyBox = stepper(
					function () { line.qty--; if ( line.qty < 1 ) { removeLine(); } else { syncLine(); } },
					function () { if ( line.qty < 20 ) { line.qty++; } syncLine(); },
					line.qty
				);
				function syncLine() {
					qtyBox.querySelector( 'span' ).textContent = String( line.qty );
					price.textContent = money( lineTotal( line ) );
					refreshTotals();
				}
				function removeLine() {
					var i = state.lines.indexOf( line );
					if ( i > -1 ) {
						state.lines.splice( i, 1 );
					}
					if ( ! state.lines.length ) {
						state.view = 'menu';
						render();
						return;
					}
					r.parentNode.removeChild( r );
					refreshTotals();
				}
				var rm = el( 'button', 'dinekit-order__sum-remove', t.remove || 'Remove' );
				rm.type = 'button';
				rm.addEventListener( 'click', removeLine );
				var controls = el( 'div', 'dinekit-order__sum-controls' );
				controls.appendChild( qtyBox );
				controls.appendChild( rm );
				left.appendChild( controls );
				r.appendChild( left );
				r.appendChild( price );
				box.appendChild( r );
			} );
			var subAmt = null;
			var taxAmt = null;
			if ( deliver || cfg.tax ) {
				var subL = el( 'div', 'dinekit-order__sum-line' );
				subL.appendChild( el( 'span', null, t.subtotal || 'Subtotal' ) );
				subAmt = el( 'span', null, money( subtotal() ) );
				subL.appendChild( subAmt );
				box.appendChild( subL );
			}
			if ( deliver ) {
				var feeL = el( 'div', 'dinekit-order__sum-line' );
				feeL.appendChild( el( 'span', null, t.deliveryFee || 'Delivery' ) );
				var feeAmt = el( 'span', null, cfg.deliveryZones ? '—' : money( feeVal ) );
				feeL.appendChild( feeAmt );
				box.appendChild( feeL );
			}
			if ( cfg.tax ) {
				var taxL = el( 'div', 'dinekit-order__sum-line dinekit-order__tax-line' );
				taxL.appendChild( el( 'span', null, t.tax || 'Tax' ) );
				taxAmt = el( 'span', null, money( taxVal ) );
				taxL.appendChild( taxAmt );
				box.appendChild( taxL );
			}
			var ptsL = null;
			var ptsAmt = null;
			if ( cfg.spendPoints ) {
				ptsL = el( 'div', 'dinekit-order__sum-line dinekit-order__pts-line' );
				ptsL.appendChild( el( 'span', null, t.ptsLine || 'Loyalty points' ) );
				ptsAmt = el( 'span', null, '−' + money( ptsOff() ) );
				ptsL.appendChild( ptsAmt );
				ptsL.hidden = ptsOff() <= 0;
				box.appendChild( ptsL );
			}
			var tipL = null;
			var tipAmt = null;
			if ( cfg.tips ) {
				tipL = el( 'div', 'dinekit-order__sum-line dinekit-order__tip-line' );
				tipL.appendChild( el( 'span', null, t.tipLine || 'Tip' ) );
				tipAmt = el( 'span', null, money( tipNow() ) );
				tipL.appendChild( tipAmt );
				tipL.hidden = tipNow() <= 0;
				box.appendChild( tipL );
			}
			var sub = el( 'div', 'dinekit-order__subtotal' );
			sub.appendChild( el( 'span', null, t.total || 'Total' ) );
			var totalAmt = el( 'strong', null, money( orderTotal ) );
			sub.appendChild( totalAmt );
			box.appendChild( sub );

			// After a line edit: recompute the money row + the submit button, and
			// re-apply the venue's minimum-order guard (the same one the cart's
			// checkout button enforces on the way in).
			function refreshTotals() {
				var st = subtotal();
				taxVal = taxAdded( feeVal );
				orderTotal = st + feeVal + taxVal + tipNow() - ptsOff();
				if ( ptsL ) {
					ptsAmt.textContent = '−' + money( ptsOff() );
					ptsL.hidden = ptsOff() <= 0;
				}
				if ( tipL ) {
					tipAmt.textContent = money( tipNow() );
					tipL.hidden = tipNow() <= 0;
				}
				if ( subAmt ) {
					subAmt.textContent = money( st );
				}
				if ( taxAmt ) {
					taxAmt.textContent = money( taxVal );
				}
				totalAmt.textContent = money( orderTotal );
				var min = cfg.minOrder || 0;
				// A delivery zone can have its own, higher, minimum.
				if ( deliver && zoneMin > min ) {
					min = zoneMin;
				}
				if ( min > 0 && st < min ) {
					submit.disabled = true;
					submit.textContent = fmt( t.minOrderAmt || 'Minimum order %s', money( min ) );
				} else {
					submit.disabled = false;
					submit.textContent = fmt( placeLabel, money( orderTotal ) );
				}
			}

			var form = el( 'form', 'dinekit-order__form' );
			function field( name, label, type ) {
				var l = el( 'label', 'dinekit-order__field' );
				l.appendChild( el( 'span', null, label ) );
				var i = document.createElement( type === 'textarea' ? 'textarea' : 'input' );
				if ( type !== 'textarea' ) {
					i.type = type || 'text';
				}
				i.name = name;
				l.appendChild( i );
				return l;
			}
			// Add-to-tab (table QR without pay-at-table): the round goes straight to
			// the kitchen with no contact details and no scheduling, so the fields
			// that flow would ignore are not shown at all. Showing a guest a field
			// that is silently discarded is worse than not offering it.
			var tableTab = cfg.tableMode && ! cfg.tablePay;

			if ( ! tableTab ) {
				form.appendChild( field( 'name', t.name || 'Name' ) );
				var row = el( 'div', 'dinekit-order__form-row' );
				row.appendChild( field( 'email', t.email || 'Email', 'email' ) );
				row.appendChild( field( 'phone', t.phone || 'Phone', 'tel' ) );
				form.appendChild( row );
			}

			if ( deliver ) {
				// The venue's own estimate and area note, as promised in Orders settings.
				var hint = [];
				if ( cfg.deliveryMins > 0 ) {
					hint.push( ( t.deliveryEta || 'Delivered in about {mins} min' ).replace( '{mins}', cfg.deliveryMins ) );
				}
				if ( cfg.deliveryArea ) {
					hint.push( cfg.deliveryArea );
				}
				if ( hint.length ) {
					form.appendChild( el( 'p', 'dinekit-order__delivery-hint', hint.join( ' · ' ) ) );
				}
				// Zones by postcode: ask for the postcode first and show what it costs.
				if ( cfg.deliveryZones ) {
					var pcField = field( 'postcode', t.postcode || 'Postcode', 'text' );
					var pcInput = pcField.querySelector( 'input' );
					pcInput.setAttribute( 'autocomplete', 'postal-code' );
					pcInput.value = state.postcode || '';
					var pcNote = el( 'p', 'dinekit-order__zone-note', t.postcodeHelp || '' );
					pcNote.setAttribute( 'aria-live', 'polite' );
					var pcTimer = null;
					var lookUp = function () {
						var code = pcInput.value.trim();
						state.postcode = code;
						if ( ! code ) {
							return;
						}
						fetch( cfg.restUrl + 'delivery-zone?postcode=' + encodeURIComponent( code ) + ( curLang ? '&dinekit_lang=' + encodeURIComponent( curLang ) : '' ) )
							.then( function ( r ) { return r.json(); } )
							.then( function ( d ) {
								if ( pcInput.value.trim() !== code ) {
									return; // They have typed on since.
								}
								if ( d && d.ok ) {
									feeVal = Number( d.fee ) || 0;
									zoneMin = Number( d.min ) || 0;
									feeAmt.textContent = money( feeVal );
									pcNote.className = 'dinekit-order__zone-note is-ok';
									pcNote.textContent = d.name + ( zoneMin > 0 ? ' · ' + fmt( t.zoneMin || 'Minimum order for delivery to you: %s', money( zoneMin ) ) : '' );
								} else {
									feeVal = 0;
									zoneMin = 0;
									feeAmt.textContent = '—';
									pcNote.className = 'dinekit-order__zone-note is-no';
									pcNote.textContent = ( d && d.message ) || '';
								}
								refreshTotals();
							} )
							.catch( function () {} );
					};
					pcInput.addEventListener( 'input', function () {
						clearTimeout( pcTimer );
						pcTimer = setTimeout( lookUp, 500 );
					} );
					pcInput.addEventListener( 'blur', lookUp );
					form.appendChild( pcField );
					form.appendChild( pcNote );
					if ( pcInput.value ) {
						lookUp();
					}
				}
				form.appendChild( field( 'address', t.address || 'Delivery address', 'textarea' ) );
			}

			// Pre-orders: a Day picker ahead of the time select (only when enabled).
			var daySel = null;
			if ( ( cfg.preorderDays || 0 ) > 0 && ! cfg.tableMode ) {
				var dayL = el( 'label', 'dinekit-order__field' );
				dayL.appendChild( el( 'span', null, t.day || 'Day' ) );
				daySel = document.createElement( 'select' );
				daySel.name = 'whenDate';
				preorderDays().forEach( function ( d ) {
					var o = document.createElement( 'option' );
					o.value = d.iso;
					o.textContent = d.label;
					daySel.appendChild( o );
				} );
				dayL.appendChild( daySel );
				form.appendChild( dayL );
			}

			if ( ! tableTab ) {
				// Dine-in rounds fire the moment they are sent, so a "Collection"
				// time would be a promise the table flow cannot keep.
				var whenL = el( 'label', 'dinekit-order__field' );
				// Delivery orders get a delivery time, not a "Collection" one.
				whenL.appendChild( el( 'span', null, deliver ? ( t.deliveryTime || 'Delivery time' ) : ( t.collection || 'Collection' ) ) );
				var whenSel = document.createElement( 'select' );
				whenSel.name = 'when';
				// Bumped on every refill so a slow answer for a day the diner has
				// already switched away from can't overwrite the current list.
				var fillSeq = 0;
				// Set while today can't be ordered for (closed, and the restaurant
				// doesn't take orders for later today). A future day clears it.
				var closedToday = '';
				var whenNote = el( 'p', 'dinekit-order__when-note' );
				var setClosed = function ( msg ) {
					closedToday = msg || '';
					whenNote.textContent = msg || '';
					whenNote.style.display = msg ? '' : 'none';
				};
				setClosed( '' );
				// Today: ASAP straight away, then the times the server says it will
				// accept (now + prep, inside today's opening hours). Only if that
				// call fails do we fall back to counting forward locally; the server
				// still refuses an invalid time at checkout either way.
				function fillTimesToday() {
					var seq = ++fillSeq;
					setClosed( '' );
					whenSel.innerHTML = '';
					var o0 = document.createElement( 'option' );
					o0.value = 'asap';
					o0.textContent = t.asap || 'As soon as possible';
					whenSel.appendChild( o0 );
					var addTimes = function ( slots ) {
						if ( seq !== fillSeq ) {
							return;
						}
						slots.forEach( function ( hm ) {
							var o = document.createElement( 'option' );
							o.value = hm;
							o.textContent = timeLabel( hm );
							whenSel.appendChild( o );
						} );
						markFullSlots( whenSel );
					};
					if ( ! cfg.restUrl ) {
						addTimes( buildSlots() );
						return;
					}
					fetch( cfg.restUrl + 'checkout-slots' + ( cfg.tableMode && cfg.tableToken ? '?table=' + encodeURIComponent( cfg.tableToken ) + langQuery( '&' ) : langQuery( '?' ) ), { credentials: 'same-origin' } )
						.then( function ( r ) { return r.ok ? r.json() : null; } )
						.then( function ( d ) {
							if ( seq !== fillSeq ) {
								return;
							}
							if ( d && false === d.accepting ) {
								// Closed: no "As soon as possible". Either later
								// times today (the restaurant's choice) or nothing.
								whenSel.innerHTML = '';
								if ( d.laterToday && d.slots && d.slots.length ) {
									whenNote.textContent = d.message || '';
									whenNote.style.display = d.message ? '' : 'none';
									addTimes( d.slots );
									return;
								}
								var oc = document.createElement( 'option' );
								oc.value = '';
								oc.textContent = t.closedNow || 'Closed now';
								oc.disabled = true;
								oc.selected = true;
								whenSel.appendChild( oc );
								setClosed( d.message || t.closedNow || 'Closed now' );
								return;
							}
							addTimes( d && d.slots ? d.slots : buildSlots() );
						} )
						.catch( function () {
							addTimes( buildSlots() );
						} );
				}
				// A future day: ask the server for that day's open periods (and slot
				// capacity) and offer only real trading times — no ASAP.
				function fillTimesForDay( iso ) {
					var seq = ++fillSeq;
					setClosed( '' );
					whenSel.innerHTML = '';
					fetch( cfg.restUrl + 'checkout-slots?date=' + encodeURIComponent( iso ) + langQuery( '&' ), { credentials: 'same-origin' } )
						.then( function ( r ) { return r.ok ? r.json() : null; } )
						.then( function ( d ) {
							if ( seq !== fillSeq ) {
								return;
							}
							var slots = buildSlotsForPeriods( d && d.periods );
							if ( ! slots.length ) {
								var oc = document.createElement( 'option' );
								oc.value = '';
								oc.textContent = t.closedDay || 'We’re closed that day';
								oc.disabled = true;
								oc.selected = true;
								whenSel.appendChild( oc );
								return;
							}
							slots.forEach( function ( hm ) {
								var o = document.createElement( 'option' );
								o.value = hm;
								o.textContent = timeLabel( hm );
								whenSel.appendChild( o );
							} );
							markFullSlots( whenSel, iso );
						} );
				}
				fillTimesToday();
				if ( daySel ) {
					daySel.addEventListener( 'change', function () {
						if ( daySel.value ) {
							fillTimesForDay( daySel.value );
						} else {
							fillTimesToday();
						}
					} );
				}
				whenL.appendChild( whenSel );
				whenL.appendChild( whenNote );
				form.appendChild( whenL );
			}

			form.appendChild( field( 'notes', t.notes || 'Notes', 'textarea' ) );

			var hp = el( 'div', 'dinekit-order__hp' );
			var hpi = document.createElement( 'input' );
			hpi.type = 'text';
			hpi.name = 'hp';
			hpi.tabIndex = -1;
			hp.appendChild( hpi );
			form.appendChild( hp );

			// Card payments on, and the restaurant lets collection guests choose:
			// pay by card now, or pay when they collect.
			if ( cfg.payLater && ! tableTab && ! deliver ) {
				var payBox = el( 'div', 'dinekit-order__paychoice' );
				payBox.appendChild( el( 'div', 'dinekit-order__paychoice-title', t.payChoice || 'How would you like to pay?' ) );
				var paySeg = el( 'div', 'dinekit-order__fulfil' );
				paySeg.setAttribute( 'role', 'group' );
				paySeg.setAttribute( 'aria-label', t.payChoice || 'How would you like to pay?' );
				var payBtns = [];
				[ [ false, t.payCard || 'Pay now by card' ], [ true, t.payCollect || 'Pay when I collect' ] ].forEach( function ( opt ) {
					var bt = el( 'button', 'dinekit-order__fulfil-btn', opt[ 1 ] );
					bt.type = 'button';
					bt.setAttribute( 'data-pay-later', opt[ 0 ] ? '1' : '0' );
					payBtns.push( [ bt, opt[ 0 ] ] );
					// No re-render: that would wipe what the guest has typed.
					bt.addEventListener( 'click', function () { state.payLater = opt[ 0 ]; paintPay(); paintTip(); refreshTotals(); } );
					paySeg.appendChild( bt );
				} );
				var paintPay = function () {
					payBtns.forEach( function ( pb ) {
						var on = !! state.payLater === pb[ 1 ];
						pb[ 0 ].className = 'dinekit-order__fulfil-btn' + ( on ? ' is-active' : '' );
						pb[ 0 ].setAttribute( 'aria-pressed', on ? 'true' : 'false' );
					} );
				};
				paintPay();
				payBox.appendChild( paySeg );
				form.appendChild( payBox );
			}
			// Tip choice (card payments only; hidden while "pay when I collect" is chosen).
			var tipBox = null;
			function paintTip() {
				if ( tipBox ) {
					tipBox.hidden = !! ( cfg.payLater && ! deliver && state.payLater );
				}
			}
			if ( cfg.tips ) {
				tipBox = el( 'div', 'dinekit-order__tip' );
				tipBox.appendChild( el( 'div', 'dinekit-order__paychoice-title', t.tipTitle || 'Add a tip?' ) );
				var tipSeg = el( 'div', 'dinekit-order__fulfil dinekit-order__tip-choices' );
				tipSeg.setAttribute( 'role', 'group' );
				tipSeg.setAttribute( 'aria-label', t.tipTitle || 'Add a tip?' );
				var tipOther = document.createElement( 'input' );
				tipOther.type = 'number';
				tipOther.min = '0';
				tipOther.step = '0.01';
				tipOther.inputMode = 'decimal';
				tipOther.className = 'dinekit-order__tip-other';
				tipOther.setAttribute( 'aria-label', t.tipAmount || 'Tip amount' );
				tipOther.value = state.tipOther ? String( state.tipOther ) : '';
				tipOther.hidden = -1 !== ( Number( state.tipPct ) || 0 );
				var tipBtns = [];
				var paintTipBtns = function () {
					tipBtns.forEach( function ( tb ) {
						var on = ( Number( state.tipPct ) || 0 ) === tb[ 1 ];
						tb[ 0 ].className = 'dinekit-order__fulfil-btn' + ( on ? ' is-active' : '' );
						tb[ 0 ].setAttribute( 'aria-pressed', on ? 'true' : 'false' );
					} );
				};
				[ [ 0, t.tipNone || 'No tip' ], [ 5, '5%' ], [ 10, '10%' ], [ 12.5, '12.5%' ], [ -1, t.tipOther || 'Other' ] ].forEach( function ( opt ) {
					var tb = el( 'button', 'dinekit-order__fulfil-btn', opt[ 1 ] );
					tb.type = 'button';
					tb.setAttribute( 'data-tip', String( opt[ 0 ] ) );
					tb.addEventListener( 'click', function () {
						state.tipPct = opt[ 0 ];
						tipOther.hidden = -1 !== opt[ 0 ];
						if ( -1 === opt[ 0 ] ) {
							tipOther.focus();
						}
						paintTipBtns();
						refreshTotals();
					} );
					tipBtns.push( [ tb, opt[ 0 ] ] );
					tipSeg.appendChild( tb );
				} );
				tipOther.addEventListener( 'input', function () {
					state.tipOther = tipOther.value;
					refreshTotals();
				} );
				paintTipBtns();
				tipBox.appendChild( tipSeg );
				tipBox.appendChild( tipOther );
				form.appendChild( tipBox );
				paintTip();
			}
			// Spend points: the guest asks for a code (emailed to the address on
			// the membership), types it in, then chooses how many points to use.
			if ( cfg.spendPoints ) {
				var ptsBox = el( 'div', 'dinekit-order__pts' );
				var ptsOpen = el( 'button', 'dinekit-order__pts-open', t.ptsOpen || 'Use my loyalty points' );
				ptsOpen.type = 'button';
				var ptsBody = el( 'div', 'dinekit-order__pts-body' );
				ptsBody.hidden = true;
				var ptsMsg = el( 'p', 'dinekit-order__pts-msg', t.ptsHelp || '' );
				ptsMsg.setAttribute( 'role', 'status' );
				var ptsSend = el( 'button', 'dinekit-order__pts-btn', t.ptsSend || 'Email me a code' );
				ptsSend.type = 'button';
				var ptsCode = document.createElement( 'input' );
				ptsCode.type = 'text';
				ptsCode.inputMode = 'numeric';
				ptsCode.autocomplete = 'one-time-code';
				ptsCode.maxLength = 6;
				ptsCode.className = 'dinekit-order__pts-code';
				ptsCode.placeholder = t.ptsCode || 'Code from the email';
				ptsCode.setAttribute( 'aria-label', t.ptsCode || 'Code from the email' );
				ptsCode.hidden = true;
				var ptsCheck = el( 'button', 'dinekit-order__pts-btn', t.ptsCheck || 'Use points' );
				ptsCheck.type = 'button';
				ptsCheck.hidden = true;
				var ptsUse = document.createElement( 'input' );
				ptsUse.type = 'number';
				ptsUse.min = '0';
				ptsUse.step = '1';
				ptsUse.className = 'dinekit-order__pts-use';
				ptsUse.setAttribute( 'aria-label', t.ptsUse || 'Points to use' );
				var ptsUseL = el( 'label', 'dinekit-order__pts-use-label' );
				ptsUseL.appendChild( el( 'span', null, t.ptsUse || 'Points to use' ) );
				ptsUseL.appendChild( ptsUse );
				ptsUseL.hidden = true;
				var showVerified = function () {
					var p = state.points;
					ptsSend.hidden = true;
					ptsCode.hidden = true;
					ptsCheck.hidden = true;
					if ( ! p.have ) {
						ptsMsg.textContent = t.ptsNone || 'You have no points to use yet.';
						return;
					}
					ptsMsg.textContent = fmt( t.ptsHave || 'You have %1$s points, worth %2$s.', String( p.have ), money( p.have * p.value ) );
					ptsUse.max = String( p.have );
					ptsUse.value = String( p.use );
					ptsUseL.hidden = false;
				};
				ptsOpen.addEventListener( 'click', function () {
					ptsOpen.hidden = true;
					ptsBody.hidden = false;
				} );
				ptsSend.addEventListener( 'click', function () {
					var em = form.email ? form.email.value.trim() : '';
					if ( ! em ) {
						ptsMsg.textContent = t.ptsNeedEmail || 'Please enter your email first.';
						return;
					}
					ptsSend.disabled = true;
					fetch( cfg.restUrl + 'loyalty/code', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify( { email: em } ),
					} )
						.then( function ( r ) { return r.json(); } )
						.then( function ( d ) {
							ptsSend.disabled = false;
							ptsMsg.textContent = ( d && d.message ) || t.genericError;
							if ( d && d.ok ) {
								ptsCode.hidden = false;
								ptsCheck.hidden = false;
								ptsCode.focus();
							}
						} )
						.catch( function () { ptsSend.disabled = false; ptsMsg.textContent = t.networkError; } );
				} );
				ptsCheck.addEventListener( 'click', function () {
					var em = form.email ? form.email.value.trim() : '';
					ptsCheck.disabled = true;
					fetch( cfg.restUrl + 'loyalty/check', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify( { email: em, code: ptsCode.value } ),
					} )
						.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
						.then( function ( res ) {
							ptsCheck.disabled = false;
							if ( ! res.ok || ! res.d || ! res.d.pass ) {
								ptsMsg.textContent = ( res.d && res.d.message ) || t.genericError;
								return;
							}
							var value = Number( res.d.pointValue ) || 0;
							var have = Number( res.d.points ) || 0;
							// Start with as many as the food can take (points never pay a fee or tip).
							var cap = value > 0 ? Math.floor( subtotal() / value + 1e-6 ) : 0;
							state.points = { pass: res.d.pass, have: have, value: value, use: Math.min( have, cap ) };
							showVerified();
							refreshTotals();
						} )
						.catch( function () { ptsCheck.disabled = false; ptsMsg.textContent = t.networkError; } );
				} );
				ptsUse.addEventListener( 'input', function () {
					if ( state.points ) {
						state.points.use = Math.max( 0, Math.min( state.points.have, Math.floor( Number( ptsUse.value ) || 0 ) ) );
						refreshTotals();
					}
				} );
				ptsBody.appendChild( ptsMsg );
				ptsBody.appendChild( ptsSend );
				ptsBody.appendChild( ptsCode );
				ptsBody.appendChild( ptsCheck );
				ptsBody.appendChild( ptsUseL );
				ptsBox.appendChild( ptsOpen );
				ptsBox.appendChild( ptsBody );
				form.appendChild( ptsBox );
				if ( state.points && state.points.pass ) {
					ptsOpen.hidden = true;
					ptsBody.hidden = false;
					showVerified();
				}
			}
			// Loyalty points, when the restaurant offers them online.
			var loyaltyBox = null;
			if ( cfg.loyalty && ! tableTab ) {
				var loyL = el( 'label', 'dinekit-order__loyalty' );
				loyaltyBox = document.createElement( 'input' );
				loyaltyBox.type = 'checkbox';
				loyaltyBox.name = 'loyalty';
				loyaltyBox.checked = !! state.loyalty;
				loyaltyBox.addEventListener( 'change', function () { state.loyalty = loyaltyBox.checked; } );
				loyL.appendChild( loyaltyBox );
				var loyT = el( 'span', 'dinekit-order__loyalty-text' );
				loyT.appendChild( el( 'span', 'dinekit-order__loyalty-title', t.loyaltyJoin || 'Collect loyalty points with this order' ) );
				loyT.appendChild( el( 'span', 'dinekit-order__loyalty-help', t.loyaltyHelp || '' ) );
				loyL.appendChild( loyT );
				form.appendChild( loyL );
			}

			var placeLabel = tableTab ? ( t.kitchenAmt || 'Send to kitchen · %s' ) : ( t.placeOrderAmt || 'Place order · %s' );
			var submit = el( 'button', 'dinekit-order__place', fmt( placeLabel, money( orderTotal ) ) );
			submit.type = 'submit';
			form.appendChild( submit );
			var result = el( 'p', 'dinekit-order__result' );
			result.setAttribute( 'role', 'alert' );
			form.appendChild( result );

			function orderItems() {
				return state.lines.map( function ( l ) {
					return { itemId: l.itemId, qty: l.qty, priceIndex: l.priceIndex, choices: l.choices, removed: l.removed };
				} );
			}

			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				result.textContent = '';
				result.className = 'dinekit-order__result';

				// Table QR, add-to-tab: fire straight to the kitchen, no contact/pay.
				if ( tableTab ) {
					submit.disabled = true;
					fetch( cfg.restUrl + 'table-order/' + encodeURIComponent( cfg.tableToken ), {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
						// The note travels with the round: allergies and "no coriander"
						// are the whole point of the field at a table.
						body: JSON.stringify( { items: orderItems(), notes: form.notes ? form.notes.value : '', lang: curLang, menuId: cfg.menuId || 0, menuSig: cfg.menuSig || '' } ),
					} )
						.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
						.then( function ( res ) {
							submit.disabled = false;
							if ( res.ok && res.d && res.d.ok ) {
								state.done = { tableSent: true, table: res.d.table };
								state.lines = [];
								state.view = 'done';
								render();
							} else {
								result.textContent = ( res.d && res.d.message ) || t.genericError;
								result.classList.add( 'is-no' );
							}
						} )
						.catch( function () { submit.disabled = false; result.textContent = t.networkError; result.classList.add( 'is-no' ); } );
					return;
				}

				if ( closedToday && ! ( form.whenDate && form.whenDate.value ) ) {
					result.textContent = closedToday;
					result.classList.add( 'is-no' );
					return;
				}
				var name = form.name.value.trim();
				var email = form.email.value.trim();
				var phone = form.phone.value.trim();
				if ( ! name || ( ! email && ! phone ) ) {
					result.textContent = t.needContact;
					result.classList.add( 'is-no' );
					return;
				}
				var address = ( deliver && form.address ) ? form.address.value.trim() : '';
				var postcode = ( deliver && form.postcode ) ? form.postcode.value.trim() : '';
				if ( deliver && cfg.deliveryZones && ! postcode ) {
					result.textContent = t.needPostcode || 'Please enter your postcode.';
					result.classList.add( 'is-no' );
					return;
				}
				if ( deliver && ! address ) {
					result.textContent = t.needAddress || 'Please enter your delivery address.';
					result.classList.add( 'is-no' );
					return;
				}
				submit.disabled = true;
				fetch( cfg.restUrl + 'checkout', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
					body: JSON.stringify( {
						name: name,
						email: email,
						phone: phone,
						when: form.when.value,
						whenDate: ( form.whenDate && form.whenDate.value ) || '',
						notes: form.notes.value,
						fulfilment: state.fulfilment,
						address: address,
						postcode: postcode,
						payLater: !! ( cfg.payLater && ! deliver && state.payLater ),
						tip: tipNow(),
						loyaltyPass: ( cfg.spendPoints && state.points && state.points.pass ) || '',
						spendPoints: ( cfg.spendPoints && state.points && state.points.pass ) ? ( Number( state.points.use ) || 0 ) : 0,
						loyalty: !! ( loyaltyBox && loyaltyBox.checked ),
						hp: form.hp.value,
						tableToken: cfg.tableMode ? cfg.tableToken : '',
						items: orderItems(),
						lang: curLang,
						menuId: cfg.menuId || 0,
						menuSig: cfg.menuSig || '',
					} ),
				} )
					.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
					.then( function ( res ) {
						submit.disabled = false;
						if ( res.ok && res.d && res.d.ok ) {
							state.done = res.d;
							if ( res.d.pay && res.d.id && res.d.key ) {
								saveResume( res.d );
							}
							// Stripe connected + payable → collect card on-site; else done.
							state.view = ( res.d.pay && res.d.id && cfg.publishableKey && window.Stripe ) ? 'pay' : 'done';
							render();
						} else {
							result.textContent = ( res.d && res.d.message ) || t.genericError;
							result.classList.add( 'is-no' );
						}
					} )
					.catch( function () {
						submit.disabled = false;
						result.textContent = t.networkError;
						result.classList.add( 'is-no' );
					} );
			} );
			box.appendChild( form );
			app.appendChild( box );
		}

		// Native Stripe payment step for an order. Fulfilment is webhook-driven
		// server-side; this collects the card and confirms, then shows the receipt.
		// What the customer is about to pay for — read-only lines from the basket
		// plus the server's grand total (which may include a delivery fee).
		function renderPaySummary() {
			var sum = el( 'div', 'dinekit-order__pay-summary' );
			state.lines.forEach( function ( line ) {
				var row = el( 'div', 'dinekit-order__cart-line' );
				var left = el( 'div', 'dinekit-order__cart-left' );
				left.appendChild( el( 'div', 'dinekit-order__cart-name', line.qty + ' × ' + ( ( findItem( line.itemId ) || {} ).title || '' ) ) );
				var ol = optsLabel( line );
				if ( ol ) {
					left.appendChild( el( 'div', 'dinekit-order__cart-opts', ol ) );
				}
				row.appendChild( left );
				row.appendChild( el( 'div', 'dinekit-order__cart-price', money( lineTotal( line ) ) ) );
				sum.appendChild( row );
			} );
			var grand = parseFloat( state.done && state.done.total );
			var doneTax = parseFloat( state.done && state.done.tax ) || 0;
			var doneTip = parseFloat( state.done && state.done.tip ) || 0;
			// (A checkout picked up after a refresh has no basket: just the total.)
			if ( state.lines.length && ! isNaN( grand ) && Math.abs( grand - doneTax - doneTip - subtotal() ) >= 0.005 ) {
				var extra = el( 'div', 'dinekit-order__cart-line' );
				extra.appendChild( el( 'div', 'dinekit-order__cart-name', state.fulfilment === 'delivery' ? ( t.deliveryFee || 'Delivery' ) : ( t.charges || 'Charges' ) ) );
				extra.appendChild( el( 'div', 'dinekit-order__cart-price', money( grand - doneTax - doneTip - subtotal() ) ) );
				sum.appendChild( extra );
			}
			if ( doneTip > 0 ) {
				var tipRow = el( 'div', 'dinekit-order__cart-line' );
				tipRow.appendChild( el( 'div', 'dinekit-order__cart-name', t.tipLine || 'Tip' ) );
				tipRow.appendChild( el( 'div', 'dinekit-order__cart-price', money( doneTip ) ) );
				sum.appendChild( tipRow );
			}
			if ( doneTax > 0 ) {
				var taxRow = el( 'div', 'dinekit-order__cart-line' );
				taxRow.appendChild( el( 'div', 'dinekit-order__cart-name', t.tax || 'Tax' ) );
				taxRow.appendChild( el( 'div', 'dinekit-order__cart-price', money( doneTax ) ) );
				sum.appendChild( taxRow );
			}
			var tot = el( 'div', 'dinekit-order__subtotal' );
			tot.appendChild( el( 'span', null, t.total || 'Total' ) );
			tot.appendChild( el( 'strong', null, money( isNaN( grand ) ? subtotal() : grand ) ) );
			sum.appendChild( tot );
			return sum;
		}

		function renderPay() {
			var box = el( 'div', 'dinekit-order__pay' );
			box.appendChild( el( 'div', 'dinekit-order__done-title', t.payTitle || 'Pay for your order' ) );
			box.appendChild( renderPaySummary() );
			// Shimmer placeholder while the PaymentIntent is fetched + Stripe.js mounts.
			var skel = el( 'div', 'dinekit-order__pay-skel' );
			skel.setAttribute( 'aria-hidden', 'true' );
			skel.appendChild( el( 'div', 'dinekit-order__skel-line' ) );
			skel.appendChild( el( 'div', 'dinekit-order__skel-line' ) );
			skel.appendChild( el( 'div', 'dinekit-order__skel-line dinekit-order__skel-line--short' ) );
			box.appendChild( skel );
			var removeSkel = function () { if ( skel.parentNode ) { skel.parentNode.removeChild( skel ); } };
			var host = el( 'div', 'dinekit-order__pay-element' );
			box.appendChild( host );
			var err = el( 'p', 'dinekit-order__result' );
			err.setAttribute( 'role', 'alert' );
			box.appendChild( err );
			var btn = el( 'button', 'dinekit-order__place', t.payNow || 'Pay now' );
			btn.type = 'button';
			btn.disabled = true;
			box.appendChild( btn );
			app.appendChild( box );

			// The card did not go through: a collection guest may pay when they
			// collect instead (when the restaurant offers it). Same order, no
			// second one; the card payment is closed first.
			var laterShown = false;
			function offerPayLater() {
				if ( laterShown || ! cfg.payLaterSwitch || state.fulfilment === 'delivery' || ! state.done || ! state.done.key ) {
					return;
				}
				laterShown = true;
				var later = el( 'button', 'dinekit-order__pay-later', t.laterSwitch || 'Pay when I collect instead' );
				later.type = 'button';
				later.addEventListener( 'click', function () {
					later.disabled = true;
					fetch( cfg.restUrl + 'checkout-order/' + encodeURIComponent( state.done.id ) + '/pay-later', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
						body: JSON.stringify( { key: state.done.key } ),
					} )
						.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
						.then( function ( r2 ) {
							if ( r2.ok && r2.d && r2.d.ok ) {
								clearResume();
								state.done.held = !! r2.d.held;
								state.done.track = r2.d.track || state.done.track;
								state.payLaterChosen = true;
								state.view = 'done';
								render();
							} else {
								later.disabled = false;
								err.textContent = ( r2.d && r2.d.message ) || t.genericError || '';
								err.classList.add( 'is-no' );
							}
						} )
						.catch( function () {
							later.disabled = false;
							err.textContent = t.networkError || '';
							err.classList.add( 'is-no' );
						} );
				} );
				box.appendChild( later );
			}

			var stripe = window.Stripe( cfg.publishableKey );
			fetch( cfg.restUrl + 'payments/intent', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: JSON.stringify( { order: state.done.id, key: state.done.key || '' } ),
			} )
				.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
				.then( function ( res ) {
					if ( ! res.ok || ! res.d || ! res.d.clientSecret ) {
						removeSkel();
						err.textContent = ( res.d && res.d.message ) || t.payError || '';
						err.classList.add( 'is-no' );
						offerPayLater();
						return;
					}
					if ( res.d.amount ) {
						btn.textContent = fmt( t.payNowAmount || 'Pay now · %s', money( typeof res.d.displayAmount === 'number' ? res.d.displayAmount : res.d.amount / 100 ) );
					}
					var elements = stripe.elements( { clientSecret: res.d.clientSecret } );
					var paymentEl = elements.create( 'payment' );
					// Never leave the customer on a spinner: the card form either
					// reports ready, reports a load error, or we give up and say so.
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
						err.classList.add( 'is-no' );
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
						err.className = 'dinekit-order__result';
						btn.textContent = t.paying || '…';
						stripe.confirmPayment( {
							elements: elements,
							confirmParams: { return_url: window.location.href },
							redirect: 'if_required',
						} ).then( function ( result ) {
							if ( result.error ) {
								btn.disabled = false;
								btn.textContent = t.payNow || 'Pay now';
								err.textContent = result.error.message || t.payError || '';
								err.classList.add( 'is-no' );
								offerPayLater();
							} else {
								clearResume();
								state.paid = true;
								state.held = !! res.d.hold;
								state.view = 'done';
								render();
							}
						} );
					} );
				} )
				.catch( function () {
					removeSkel();
					err.textContent = t.networkError || '';
					err.classList.add( 'is-no' );
				} );
		}

		// Animated success tick (SVG stroke draw) for the receipt screen.
		function successTick() {
			var ns = 'http://www.w3.org/2000/svg';
			var svg = document.createElementNS( ns, 'svg' );
			svg.setAttribute( 'class', 'dinekit-order__tick' );
			svg.setAttribute( 'viewBox', '0 0 52 52' );
			svg.setAttribute( 'aria-hidden', 'true' );
			var circle = document.createElementNS( ns, 'circle' );
			circle.setAttribute( 'class', 'dinekit-order__tick-circle' );
			circle.setAttribute( 'cx', '26' );
			circle.setAttribute( 'cy', '26' );
			circle.setAttribute( 'r', '24' );
			var path = document.createElementNS( ns, 'path' );
			path.setAttribute( 'class', 'dinekit-order__tick-check' );
			path.setAttribute( 'd', 'M14 27l8 8 16-16' );
			svg.appendChild( circle );
			svg.appendChild( path );
			return svg;
		}

		function renderDone() {
			var box = el( 'div', 'dinekit-order__done' );
			box.appendChild( successTick() );
			// Table QR (add-to-tab): the round went to the kitchen; offer another.
			if ( state.done && state.done.tableSent ) {
				box.appendChild( el( 'div', 'dinekit-order__done-title', t.sentToKitchen || 'Sent to the kitchen!' ) );
				box.appendChild( el( 'p', null, ( t.tableThanks || 'Your order is on its way. Order more whenever you like — pay at the table when you’re done.' ) ) );
				var again = el( 'button', 'dinekit-order__checkout', t.orderMore || 'Order more' );
				again.type = 'button';
				again.addEventListener( 'click', function () { state.view = 'menu'; render(); } );
				box.appendChild( again );
				app.appendChild( box );
				return;
			}
			// A held order (restaurant accepts by hand) has been received, not
			// confirmed — say so, rather than promising food that may be rejected.
			var heldUnpaid = ! state.paid && state.done && state.done.held;
			var title = state.held ? ( t.held || t.placed ) : state.paid ? ( t.paid || t.placed || 'Payment received' ) : heldUnpaid ? ( t.received || 'Order received!' ) : ( t.placed || 'Order placed!' );
			box.appendChild( el( 'div', 'dinekit-order__done-title', title ) );
			box.appendChild( el( 'div', 'dinekit-order__done-num', fmt( t.orderNumberIs || 'Your order number is #%s', state.done && state.done.number ) ) );
			box.appendChild( el( 'p', null, ( state.held || heldUnpaid ) ? ( t.receivedMsg || '' ) : ( t.collectMsg || '' ) ) );
			if ( state.payLaterChosen ) {
				box.appendChild( el( 'p', 'dinekit-order__done-paylater', t.laterDone || 'You will pay when you collect. We have emailed you a link in case you would rather pay online before then.' ) );
			}
			// Loyalty points this order will earn (when the guest ticked the box).
			if ( state.done && state.done.points > 0 ) {
				box.appendChild( el( 'p', 'dinekit-order__done-points', fmt( t.pointsNote || 'Loyalty points you will collect once this order is paid: %s', state.done.points ) ) );
			}
			// The page where the guest can watch the order move along.
			if ( state.done && state.done.track && /^https?:\/\//.test( state.done.track ) ) {
				var follow = el( 'a', 'dinekit-order__follow', t.followOrder || 'Follow your order' );
				follow.href = state.done.track;
				box.appendChild( follow );
			}
			app.appendChild( box );
		}

		buildLangPicker();
		var wantLang = '';
		if ( langs.length ) {
			if ( /[?&]dinekit_lang=/.test( window.location.search ) ) {
				langStore( curLang );
				wantLang = curLang;
			} else {
				var stored = langStored();
				if ( stored === null && cfg.langFirst === 'auto' ) {
					stored = langOfPhone();
				}
				wantLang = stored && stored !== '-' && langKnown( stored ) ? stored : '';
			}
		}
		if ( wantLang !== curLang ) {
			switchLang( wantLang, render );
		} else {
			render();
		}
		resumePayment();

		// Back after a refresh or the bank's check: pick the payment up again,
		// or show that it went through.
		function resumePayment() {
			var r = readResume();
			if ( ! r || ! cfg.restUrl || cfg.tableMode ) {
				return;
			}
			fetch( cfg.restUrl + 'checkout-order/' + encodeURIComponent( r.id ) + '?key=' + encodeURIComponent( r.key ), { credentials: 'same-origin' } )
				.then( function ( x ) { return x.ok ? x.json() : null; } )
				.then( function ( d ) {
					if ( ! d ) {
						clearResume();
						return;
					}
					var back = /[?&]redirect_status=succeeded/.test( window.location.search );
					state.done = { ok: true, id: d.id, key: r.key, number: d.number, total: d.total, tax: d.tax, track: d.track, held: d.held, pay: d.pay };
					if ( d.pay && ! back ) {
						state.view = 'pay';
					} else if ( d.pay || 'paid' === d.payment || 'authorized' === d.payment ) {
						clearResume();
						state.paid = true;
						state.view = 'done';
					} else {
						clearResume();
						return;
					}
					render();
				} )
				.catch( function () {} );
		}
	}

	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( '.dinekit-order' ), function ( n ) {
			// Page builders (Elementor, Divi...) insert the form after load and
			// call init again, so each form is only set up once.
			if ( n.querySelector( '.dinekit-order__app' ) && ! n.hasAttribute( 'data-dk-ready' ) ) {
				n.setAttribute( 'data-dk-ready', '1' );
				setup( n );
			}
		} );
	}

	window.DineKit = window.DineKit || {};
	window.DineKit.order = init;

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
