import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Box, Stack, Typography, Button, IconButton, Chip, CircularProgress, Modal, TextField, ToggleButton, ToggleButtonGroup } from '../ui';
import ArrowBackIcon from '@mui/icons-material/ArrowBack';
import AddIcon from '@mui/icons-material/Add';
import RemoveIcon from '@mui/icons-material/Remove';
import CloseIcon from '@mui/icons-material/Close';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import LocalFireDepartmentIcon from '@mui/icons-material/LocalFireDepartment';
import TableRestaurantIcon from '@mui/icons-material/TableRestaurant';
import TakeoutDiningIcon from '@mui/icons-material/TakeoutDining';
import ReceiptLongIcon from '@mui/icons-material/ReceiptLong';
import QrCode2Icon from '@mui/icons-material/QrCode2';
import PointOfSaleIcon from '@mui/icons-material/PointOfSale';
import GridViewIcon from '@mui/icons-material/GridView';
import ViewListIcon from '@mui/icons-material/ViewList';
import HistoryIcon from '@mui/icons-material/History';
import CloudOffIcon from '@mui/icons-material/CloudOff';
import { tokens } from '../theme';
import { ADJUST_REASONS, reasonText, adjustmentLabel } from '../lib/adjustments';
import { api, isQueued } from '../api/client';
import FloorCanvas from './FloorCanvas';
import ConfirmDialog from './ui/ConfirmDialog';
import { useSyncRevision, useOnline } from '../lib/useSync';
import { offlineQueue } from '../lib/offlineQueue';
import { indexMenu, mirrorLine, localOrder, fold, isUnsynced } from '../lib/posOffline';
import { printDoc, esc } from '../lib/print';
import { printReceipt as printReceiptDoc, printPaymentReceipt as printPaymentReceiptDoc } from '../lib/printReceipt';
import { useToast } from './Toast';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import { __, _n, sprintf } from '../lib/i18n';
import { tenderLabel, tenderWord, readerStatusLabel } from '../lib/orderLabels';
import { cashStep, setCashStep, roundCash } from '../lib/cashRounding';
import { priceNumber } from '../lib/numbers';
import { fmtTime } from '../lib/clock';

// A dine-in tab stays open (and payable) in Take Order for ANY status except the
// terminal ones — so a status change made on the Orders board or another tablet
// (e.g. the kitchen marking it 'ready') never strands the tab or blocks payment.
// Take Order and Orders are two live windows onto the same order.
const TAB_CLOSED = [ 'completed', 'cancelled' ];
const isOpenTab = ( o ) => o && 'dine_in' === o.channel && ! TAB_CLOSED.includes( o.status ) && ! o.archived;

// A takeaway, collection or delivery order that can still be paid at the till.
export const canTakePayment = ( o ) => !! o && 'dine_in' !== o.channel && ! o.archived && 'cancelled' !== o.status && [ 'unpaid', 'on_collection' ].includes( o.payment );

// The same, narrowed to what the till should show right now: orders from this
// service (the last 24 hours, or scheduled for today), and not online orders the
// venue hasn't accepted yet. Anything older stays payable from the Orders screen.
export const counterOrderDue = ( o ) => {
	if ( ! canTakePayment( o ) || ! ( o.items || [] ).length ) {
		return false;
	}
	if ( 'open' !== o.status && Number( o.balance ) <= 0 ) {
		return false; // Nothing to collect (a free item, or a full discount).
	}
	if ( 'new' === o.status && 'online' === o.source ) {
		return false;
	}
	const d = new Date();
	const p2 = ( n ) => ( n < 10 ? '0' : '' ) + n;
	const today = d.getFullYear() + '-' + p2( d.getMonth() + 1 ) + '-' + p2( d.getDate() );
	if ( o.whenDate ) {
		return o.whenDate === today;
	}
	return Date.now() - new Date( o.placed || 0 ).getTime() < 24 * 60 * 60 * 1000;
};
// Staff-rung orders still being built reopen on the pad; the rest go straight to payment.
const reopensOnPad = ( o ) => 'staff' === o.source && ! [ 'completed', 'delivered' ].includes( o.status ) && ( 'open' === o.status || ( o.items || [] ).some( ( li ) => li.fired ) );

const minsSince = ( iso ) => {
	if ( ! iso ) {
		return null;
	}
	const t = new Date( String( iso ).replace( ' ', 'T' ) ).getTime();
	return Number.isNaN( t ) ? null : Math.max( 0, Math.floor( ( Date.now() - t ) / 60000 ) );
};

// Minutes → compact "45m" / "1h 05m".
const durMins = ( m ) => {
	if ( m == null ) {
		return '';
	}
	if ( m < 60 ) {
		return sprintf( __( '%dm' ), m );
	}
	const h = Math.floor( m / 60 );
	const mm = m % 60;
	return mm ? sprintf( __( '%1$dh %2$sm' ), h, String( mm ).padStart( 2, '0' ) ) : sprintf( __( '%dh' ), h );
};

// "26 Jul, 18:04" for the table's order history.
const fmtDateTime = ( iso ) => {
	if ( ! iso ) {
		return '';
	}
	const d = new Date( String( iso ).replace( ' ', 'T' ) );
	return Number.isNaN( d.getTime() ) ? '' : d.toLocaleString( [], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' } );
};

// Occupied-table colour escalates with how long the tab's been open vs the turn
// time: green (fresh) → amber (≥60%) → red (over — needs turning).
const tableTone = ( mins, turnMin ) => {
	const turn = Math.max( 30, Number( turnMin ) || 120 );
	if ( mins >= turn ) {
		return { fg: tokens.red, bg: tokens.redSoft, br: tokens.red };
	}
	if ( mins >= turn * 0.6 ) {
		return { fg: tokens.amber, bg: tokens.amberSoft, br: tokens.amber };
	}
	return { fg: tokens.green, bg: tokens.greenSoft, br: tokens.green };
};

// Local HH:MM for the tab's timing strip.
const hhmm = ( iso ) => {
	if ( ! iso ) {
		return '';
	}
	const d = new Date( String( iso ).replace( ' ', 'T' ) );
	return Number.isNaN( d.getTime() ) ? '' : d.toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit' } );
};

// Pull the tab's timeline out of its lines: when it opened, when each round was
// fired, when it was served, and how long from first fire to served.
const tabTiming = ( order ) => {
	if ( ! order ) {
		return null;
	}
	const items = order.items || [];
	const seen = new Set();
	const rounds = [];
	items.forEach( ( li ) => {
		if ( ! li.fired ) {
			return;
		}
		const k = String( li.firedId || li.firedAt || '' );
		if ( ! seen.has( k ) ) {
			seen.add( k );
			rounds.push( li.firedAt );
		}
	} );
	rounds.sort();
	const dones = items.filter( ( li ) => li.doneAt ).map( ( li ) => li.doneAt ).sort();
	const servedAt = dones.length ? dones[ dones.length - 1 ] : '';
	let serveMins = null;
	if ( rounds.length && servedAt ) {
		const a = new Date( String( rounds[ 0 ] ).replace( ' ', 'T' ) ).getTime();
		const b = new Date( String( servedAt ).replace( ' ', 'T' ) ).getTime();
		if ( ! Number.isNaN( a ) && ! Number.isNaN( b ) && b >= a ) {
			serveMins = Math.round( ( b - a ) / 60000 );
		}
	}
	return { opened: order.placed, rounds, servedAt, serveMins };
};

// Live service floor — the ACTUAL Floor-Plan layout (via the shared FloorCanvas)
// re-used as the table picker, so staff see at a glance who's seated, how long
// they've been sat (vs the turn time) and which tables are free to seat next.
// Switch areas with the same zone chips as the Floor Plan editor.
// Where a tab is in its lifecycle — drives the small stage word on each
// occupied floor tile (Seated → Ordered → Cooking → Served).
function tabStage( tab ) {
	const items = tab.items || [];
	if ( ! items.length ) {
		return __( 'Seated' );
	}
	if ( items.some( ( li ) => li.fired && ( li.kstage === 'new' || li.kstage === 'preparing' ) ) ) {
		return __( 'Cooking' );
	}
	if ( items.some( ( li ) => ! li.fired ) ) {
		return __( 'Ordered' );
	}
	return __( 'Served' );
}

// Minutes since the floor last touched this table: a check, the latest round
// fired, or when the tab opened — whichever is most recent.
function minsSinceTouched( tab ) {
	let last = tab.placed || '';
	( tab.items || [] ).forEach( ( li ) => {
		if ( li.firedAt && li.firedAt > last ) {
			last = li.firedAt;
		}
	} );
	if ( tab.checkedAt && tab.checkedAt > last ) {
		last = tab.checkedAt;
	}
	return last ? ( minsSince( last ) || 0 ) : 0;
}

// Minutes from now until an HH:MM later today (negative = already past).
const minsUntil = ( hm ) => {
	const d = new Date();
	const p = String( hm || '' ).split( ':' ).map( Number );
	return ( ( p[ 0 ] || 0 ) * 60 + ( p[ 1 ] || 0 ) ) - ( d.getHours() * 60 + d.getMinutes() );
};

// The table's notes, front and centre on the order pad: what the guest told
// us when booking (allergies, occasion) plus the standing service note from
// their guest profile ("tops the wine up all the time"). Open by default —
// the ✕ folds it to a slim pill for the rest of this table's session.
function PadNotes( { booking, intel } ) {
	const [ open, setOpen ] = useState( true );
	const notes = [
		booking && booking.notes ? { label: __( 'Booking note' ), text: booking.notes } : null,
		intel && intel.notes ? { label: __( 'Guest note' ), text: intel.notes } : null,
	].filter( Boolean );
	if ( ! notes.length ) {
		return null;
	}
	if ( ! open ) {
		return (
			<Chip
				label={ sprintf( __( '📝 Notes · %d' ), notes.length ) }
				onClick={ () => setOpen( true ) }
				size="small"
				sx={ { mt: 0.75, height: 22, fontSize: 11.5, fontWeight: 700, cursor: 'pointer', bgcolor: tokens.amberSoft, color: tokens.amber, border: `1px solid ${ tokens.amber }` } }
			/>
		);
	}
	return (
		<Box sx={ { mt: 0.75, px: 1.5, py: 1, borderRadius: '10px', bgcolor: tokens.amberSoft, border: `1px solid ${ tokens.amber }`, maxWidth: 680 } }>
			<Stack direction="row" alignItems="flex-start" spacing={ 1 }>
				<Box sx={ { flex: 1, minWidth: 0 } }>
					{ notes.map( ( n ) => (
						<Typography key={ n.label } sx={ { fontSize: 12.5, color: tokens.ink2, lineHeight: 1.5 } }>
							<Box component="span" sx={ { fontWeight: 700, color: tokens.amber } }>{ n.label }: </Box>
							{ n.text }
						</Typography>
					) ) }
				</Box>
				<Box
					component="button"
					type="button"
					onClick={ () => setOpen( false ) }
					title={ __( 'Fold the notes away for this table' ) }
					sx={ { border: 'none', background: 'none', cursor: 'pointer', color: tokens.amber, fontSize: 14, fontWeight: 700, p: 0, lineHeight: 1 } }
				>
					✕
				</Box>
			</Stack>
		</Box>
	);
}

// Tapped a "needs clearing" table: the industry-standard sheet (Toast/Square
// do the same) — the just-settled tab's summary with a route to amend it,
// and an explicit "table's clean" button that frees it for the next party.
function ClearSheet( { table, money, onClean, onHistory, onClose } ) {
	const [ last, setLast ] = useState( null ); // null = loading, false = none
	useEffect( () => {
		let live = true;
		api.tableHistory( table.id )
			.then( ( r ) => { if ( live ) { setLast( ( Array.isArray( r ) ? r : [] )[ 0 ] || false ); } } )
			.catch( () => { if ( live ) { setLast( false ); } } );
		return () => { live = false; };
	}, [ table.id ] );
	const count = last ? ( last.items || [] ).reduce( ( n, l ) => n + ( Number( l.qty ) || 1 ), 0 ) : 0;
	const paidVia = last ? [ ...new Set( ( last.tenders || [] ).map( ( t ) => t.type ) ) ].map( tenderWord ).join( ', ' ) : '';
	const settledAt = last && ( last.tenders || [] ).length ? ( last.tenders[ last.tenders.length - 1 ].t || last.placed ) : ( last ? last.placed : '' );
	return (
		<Modal open onClose={ onClose } sx={ { maxWidth: 440 } }>
			<Box sx={ { p: 2.5 } }>
				<Typography variant="h6" sx={ { fontSize: 17 } }>{ sprintf( __( '%s needs clearing' ), table.name ) }</Typography>
				<Typography sx={ { fontSize: 12.5, color: tokens.muted, mb: 1.5 } }>
					{ __( 'The bill is settled — wipe the table down, then free it for the next party.' ) }
				</Typography>
				{ last === null && <Stack alignItems="center" sx={ { py: 1.5 } }><CircularProgress size={ 18 } /></Stack> }
				{ !! last && (
					<Box sx={ { mb: 2, px: 1.5, py: 1.25, borderRadius: '10px', bgcolor: tokens.soft } }>
						<Typography sx={ { fontSize: 13.5, fontWeight: 700, color: tokens.ink } }>
							{ sprintf( __( 'Last tab · #%1$s · %2$s' ), last.number, money( Number( last.grandTotal ) ) ) }
						</Typography>
						<Typography sx={ { fontSize: 12, color: tokens.muted } }>
							{ 1 === count ? sprintf( __( '%d item' ), count ) : sprintf( __( '%d items' ), count ) }{ paidVia ? sprintf( __( ' · paid by %s' ), paidVia ) : '' }{ settledAt ? ` · ${ fmtDateTime( settledAt ) }` : '' }
						</Typography>
					</Box>
				) }
				<Stack spacing={ 1 }>
					<Button variant="contained" fullWidth onClick={ onClean }>{ __( 'Table’s clean — ready for the next party' ) }</Button>
					<Button variant="outlined" fullWidth onClick={ onHistory }>{ __( 'View / amend the last tab' ) }</Button>
				</Stack>
			</Box>
		</Modal>
	);
}

function FloorPicker( { floor, zones, zone, setZone, tabFor, tabsFor, seatedBooking, nextBooking, openTable, onDirty, turnMin, checkMins, money } ) {
	const zoneTables = ( floor.tables || [] ).filter( ( t ) => ( t.areaId || 0 ) === ( zone || 0 ) );
	const seated = zoneTables.filter( ( t ) => tabFor( t.id ) ).length;
	const dirty = zoneTables.filter( ( t ) => t.cleaning && ! tabFor( t.id ) ).length;

	// Per-table visual state for FloorCanvas.
	const renderTile = ( t ) => {
		const tab = tabFor( t.id );
		const off = 'maintenance' === t.status;
		const needsBussing = ! tab && ! off && t.cleaning;
		if ( off ) {
			return { bg: tokens.soft, border: tokens.border2, fg: tokens.muted2, sub: __( 'Maint.' ), dashed: true, disabled: true, dim: true, title: sprintf( __( '%s · out of service' ), t.name ) };
		}
		if ( tab ) {
			const mins = minsSince( tab.placed ) || 0;
			const tone = tableTone( mins, turnMin );
			const stage = tabStage( tab );
			const overdue = checkMins > 0 && minsSinceTouched( tab ) >= checkMins;
			if ( overdue ) {
				return { bg: tokens.redSoft, border: tokens.red, fg: tokens.red, sub: sprintf( __( 'CHECK · %dm' ), mins ), raised: true, pulse: true, title: sprintf( __( '%1$s · nobody has checked this table in %2$d min — tap to open, then "Checked ✓"' ), t.name, minsSinceTouched( tab ) ) };
			}
			const bills = ( tabsFor && tabsFor( t.id ).length ) || 1;
			return { bg: tone.bg, border: tone.br, fg: tone.fg, sub: bills > 1 ? sprintf( __( '%1$d bills · %2$dm' ), bills, mins ) : sprintf( __( '%1$s · %2$dm' ), stage, mins ), raised: true, title: bills > 1 ? sprintf( __( '%1$s has %2$d open bills' ), t.name, bills ) : sprintf( __( '%1$s · %2$s · open %3$s' ), t.name, stage.toLowerCase(), money( tab.total ) ) };
		}
		if ( needsBussing ) {
			return { bg: tokens.skySoft, border: tokens.sky, fg: tokens.sky, sub: __( 'Clear ✓' ), dashed: true, title: sprintf( __( '%s · needs clearing — tap to free it or check the last tab' ), t.name ) };
		}
		// The diary speaks here too: a party seated from Bookings lights the
		// table even before an order is started, and a reservation due within
		// one turn warns the floor off seating a walk-in on it.
		const sb = seatedBooking( t.id );
		if ( sb ) {
			return { bg: tokens.greenSoft, border: tokens.green, fg: tokens.green, sub: __( 'Seated · no order' ), raised: true, title: sprintf( __( '%1$s · %2$s (party of %3$s) seated from the diary — tap to take their order' ), t.name, sb.name || __( 'Guest' ), sb.party ) };
		}
		const nb = nextBooking( t.id );
		if ( nb ) {
			const mins = minsUntil( nb.time );
			if ( mins <= turnMin ) {
				const late = mins < 0;
				return { bg: tokens.amberSoft, border: tokens.amber, fg: tokens.amber, dashed: true, sub: late ? sprintf( __( 'Due · %s' ), fmtTime( nb.time ) ) : sprintf( __( '%1$s · %2$sp' ), fmtTime( nb.time ), nb.party ), title: late
					? sprintf( __( '%1$s · reserved — %2$s, party of %3$s at %4$s (running %5$dm late)' ), t.name, nb.name || __( 'Guest' ), nb.party, fmtTime( nb.time ), -mins )
					: sprintf( __( '%1$s · reserved — %2$s, party of %3$s at %4$s (in %5$dm). Not enough time for a full sitting.' ), t.name, nb.name || __( 'Guest' ), nb.party, fmtTime( nb.time ), mins ) };
			}
			return { bg: tokens.surface, border: tokens.border2, fg: tokens.ink, sub: sprintf( __( '%1$s · til %2$s' ), t.seats, fmtTime( nb.time ) ), title: sprintf( __( '%1$s · %2$s seats · free until %3$s (%4$s · party of %5$s)' ), t.name, t.seats, fmtTime( nb.time ), nb.name || __( 'Guest' ), nb.party ) };
		}
		return { bg: tokens.surface, border: tokens.border2, fg: tokens.ink, sub: `${ t.seats }`, title: sprintf( __( '%1$s · %2$s seats · free' ), t.name, t.seats ) };
	};
	const onTile = ( t ) => {
		if ( 'maintenance' === t.status ) {
			return;
		}
		if ( ! tabFor( t.id ) && t.cleaning ) {
			// Not an instant clear: a dirty table opens a small sheet — the
			// last tab is still one tap away (mis-keyed payments get noticed
			// right after settling) and an accidental tap can't free a table
			// that hasn't been wiped down.
			onDirty( t );
		} else {
			openTable( t );
		}
	};

	return (
		<Box>
			{ zones.length > 1 && (
				<Stack direction="row" alignItems="center" gap={ 1 } flexWrap="wrap" sx={ { mb: 1.5 } }>
					{ zones.map( ( z ) => {
						const active = z.id === ( zone || 0 );
						return (
							<Chip
								key={ z.id }
								label={ z.name }
								onClick={ () => setZone( z.id ) }
								variant={ active ? 'filled' : 'outlined' }
								sx={ {
									fontWeight: 600, borderRadius: 999, px: 0.5,
									...( active
										? { background: `linear-gradient(180deg, #5a52ea 0%, ${ tokens.accent } 100%)`, color: '#fff', boxShadow: '0 1px 2.5px rgba(79,70,229,.35)' }
										: { bgcolor: tokens.surface, color: tokens.ink2, borderColor: tokens.border2 } ),
								} }
							/>
						);
					} ) }
				</Stack>
			) }
			<Stack direction="row" spacing={ 2 } alignItems="center" sx={ { mb: 1, flexWrap: 'wrap' } }>
				<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ sprintf( __( '%1$d of %2$d seated' ), seated, zoneTables.length ) }{ dirty ? sprintf( __( ' · %d to clear' ), dirty ) : '' }</Typography>
				<Stack direction="row" spacing={ 1.5 } alignItems="center" sx={ { flexWrap: 'wrap' } }>
					{ [ [ __( 'Free' ), tokens.muted2 ], [ __( 'Seated' ), tokens.green ], [ __( 'Turning soon' ), tokens.amber ], [ __( 'Reserved soon' ), tokens.amber, true ], [ __( 'Over turn' ), tokens.red ], [ __( 'Needs bussing' ), tokens.sky ], ...( checkMins > 0 ? [ [ __( 'Needs a check' ), tokens.red ] ] : [] ) ].map( ( [ lab, c, ring ] ) => (
						<Stack key={ lab } direction="row" spacing={ 0.5 } alignItems="center">
							<Box sx={ ring
								? { width: 10, height: 10, borderRadius: '50%', border: `2px dashed ${ c }`, background: 'transparent' }
								: { width: 10, height: 10, borderRadius: '50%', background: c } } />
							<Typography sx={ { fontSize: 11, color: tokens.muted } }>{ lab }</Typography>
						</Stack>
					) ) }
				</Stack>
			</Stack>
			{ zoneTables.length === 0 ? (
				<Card sx={ { p: 3 } }><Typography sx={ { color: tokens.muted } }>{ __( 'No tables in this area.' ) }</Typography></Card>
			) : (
				<FloorCanvas tables={ zoneTables } render={ renderTile } onTile={ onTile } />
			) }
		</Box>
	);
}

export default function POSView() {
	const [ loading, setLoading ] = useState( true );
	const [ floor, setFloor ] = useState( { tables: [], areas: [], combos: [] } );
	const [ sections, setSections ] = useState( [] );
	const [ orders, setOrders ] = useState( [] ); // open dine-in tabs
	const [ counterOrders, setCounterOrders ] = useState( [] ); // takeaway/collection orders still to pay
	const [ payOrder, setPayOrder ] = useState( null ); // counter order open on the payment sheet alone
	const [ tabChooser, setTabChooser ] = useState( null ); // { table, tabs } when a table holds 2+ bills
	const [ mergeAsk, setMergeAsk ] = useState( null ); // { table, tab } moving onto an occupied table
	const [ moveMsg, setMoveMsg ] = useState( '' );
	const [ cur, setCur ] = useState( { symbol: '£', position: 'before' } );
	const [ active, setActive ] = useState( null ); // { tableId, tableName, order|null, takeaway? }
	const [ padGuest, setPadGuest ] = useState( null ); // { booking, intel } — who's seated at the open table
	const [ course, setCourse ] = useState( '' );
	const [ mod, setMod ] = useState( null ); // item being configured
	const [ bill, setBill ] = useState( false ); // bill/pay sheet open
	const [ cashUp, setCashUp ] = useState( false ); // cash-up sheet open
	const [ tableQr, setTableQr ] = useState( false ); // table-QR generator
	const [ moveOpen, setMoveOpen ] = useState( false ); // transfer-table picker
	const [ histOpen, setHistOpen ] = useState( false ); // this table's previous-orders panel
	const [ busy, setBusy ] = useState( false );
	const [ justFired, setJustFired ] = useState( false ); // brief "sent to kitchen ✓" flash
	const [ servicePct, setServicePct ] = useState( 12.5 ); // venue default service charge %, editable at settle
	const [ posView, setPosView ] = useState( 'floor' ); // table picker: 'floor' (live plan) | 'list'
	const [ zone, setZone ] = useState( 0 ); // selected area for the floor view
	const [ turnMin, setTurnMin ] = useState( 120 ); // cover duration → occupied-table colour thresholds
	const [ checkMins, setCheckMins ] = useState( 0 ); // flash tables untouched for N mins (0 = off)
	const [ , setPosTick ] = useState( 0 ); // 30s heartbeat so table timers tick
	const [ offlineNote, setOfflineNote ] = useState( '' ); // transient "held on this device" explainer
	const online = useOnline();
	// Prices for the offline mirror come from the menu the pad already loaded —
	// never invented, so a bill built during an outage matches the real one.
	const menuIndex = useMemo( () => indexMenu( sections ), [ sections ] );
	// Mirror of `orders` so the temp-id resolve below can read the current list
	// without making that effect depend on the list it sets.
	const ordersRef = useRef( [] );
	const caps = ( typeof window !== 'undefined' && window.DINEKIT && window.DINEKIT.caps ) || {};
	// Keep the live floor's on-table timers moving.
	useEffect( () => {
		const t = window.setInterval( () => setPosTick( ( n ) => n + 1 ), 30000 );
		return () => window.clearInterval( t );
	}, [] );

	useEffect( () => {
		Promise.all( [
			api.getFloor().catch( () => ( { tables: [], areas: [], combos: [] } ) ),
			api.getPosMenu().catch( () => ( { sections: [] } ) ),
			api.getOrders().catch( () => [] ),
			api.getState().catch( () => ( {} ) ),
		] ).then( ( [ f, m, o, s ] ) => {
			setFloor( f || { tables: [], areas: [] } );
			setSections( ( m && m.sections ) || [] );
			setOrders( ( o || [] ).filter( isOpenTab ) );
			setCounterOrders( ( o || [] ).filter( counterOrderDue ) );
			if ( s.currency ) {
				setCur( { symbol: s.currency || '£', position: s.currencyPosition || 'before' } );
			}
			if ( s.servicePct != null ) {
				setServicePct( Number( s.servicePct ) || 0 );
			}
			if ( s.cashRounding != null ) {
				setCashStep( s.cashRounding );
			}
			// Default the floor's zone to the first area with tables.
			const firstZone = ( ( f && f.areas ) || [] ).find( ( a ) => ( ( f.tables || [] ).some( ( t ) => ( t.areaId || 0 ) === a.id ) ) );
			if ( firstZone ) {
				setZone( firstZone.id );
			}
		} ).finally( () => setLoading( false ) );
		api.getBookingSettings().then( ( bs ) => {
			if ( bs && bs.turn_time ) { setTurnMin( bs.turn_time ); }
			if ( bs && bs.check_mins != null ) { setCheckMins( Number( bs.check_mins ) || 0 ); }
		} ).catch( () => {} );
	}, [] );

	// Live-sync: when orders change on another tablet or the Orders board, refresh
	// the tab list AND the open pad so Take Order and Orders stay one dynamic view
	// of the same orders. (Baseline established on mount; this only fires on change.)
	const ordersRev = useSyncRevision( 'orders' );
	useEffect( () => {
		if ( loading ) {
			return;
		}
		api.getOrders().then( async ( all ) => {
			const list = ( all || [] ).filter( isOpenTab );
			// Tabs opened while offline are still under their temp id. Once the
			// queue has replayed, the id map tells us which real order each became
			// — until then we keep showing the local one so the table isn't blank.
			const resolved = {};
			const locals = ordersRef.current.filter( ( o ) => offlineQueue.isTempId( o.id ) );
			for ( const o of locals ) {
				// eslint-disable-next-line no-await-in-loop
				const real = await offlineQueue.resolveId( o.id );
				if ( real ) {
					resolved[ o.id ] = real;
				}
			}
			setOrders( [ ...list, ...locals.filter( ( o ) => ! resolved[ o.id ] ) ] );
			setCounterOrders( ( all || [] ).filter( counterOrderDue ) );
			setActive( ( a ) => {
				if ( ! a || ! a.order ) {
					return a;
				}
				const id = resolved[ a.order.id ] || a.order.id;
				const fresh = ( all || [] ).find( ( o ) => o.id === id );
				return fresh ? { ...a, order: fresh } : a;
			} );
		} ).catch( () => {} );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ ordersRev ] );

	useEffect( () => {
		ordersRef.current = orders;
	}, [ orders ] );

	// Today's diary, for the floor: seated parties light their table even with
	// no order yet, and upcoming reservations warn the floor before a walk-in
	// is seated on a table that's about to be needed. Live via the bookings
	// sync channel (the auto walk-in the till creates bumps it too).
	const [ dayBookings, setDayBookings ] = useState( [] );
	const bookingsRev = useSyncRevision( 'bookings' );
	const loadDayBookings = () => {
		const d = new Date();
		const p2 = ( n ) => ( n < 10 ? '0' : '' ) + n;
		const iso = d.getFullYear() + '-' + p2( d.getMonth() + 1 ) + '-' + p2( d.getDate() );
		api.listBookings( { from: iso, to: iso } )
			.then( ( rows ) => setDayBookings( ( rows || [] ).filter( ( b ) => ! [ 'cancelled', 'no_show', 'completed' ].includes( b.status ) ) ) )
			.catch( () => {} );
	};
	useEffect( loadDayBookings, [ bookingsRev ] );
	// Floor state (cleaning flags, maintenance, layout) must follow the server:
	// settling on ANY device flags the table, and this screen has to show it
	// without a reload. The floor sync channel bumps on any table change.
	const floorRev = useSyncRevision( 'floor' );
	useEffect( () => {
		if ( loading ) {
			return;
		}
		api.getFloor().then( ( f ) => setFloor( f || { tables: [], areas: [], combos: [] } ) ).catch( () => {} );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ floorRev ] );
	const comboTables = useMemo( () => {
		const m = {};
		( floor.combos || [] ).forEach( ( c ) => { m[ c.id ] = c.tables || []; } );
		return m;
	}, [ floor.combos ] );
	const bookingsOn = ( tid ) => dayBookings.filter( ( b ) => b.tableId === tid || ( b.comboId && ( comboTables[ b.comboId ] || [] ).includes( tid ) ) );
	// A seated party with NO tab that's been "seated" longer than a whole turn
	// plus an hour is a forgotten record, not a party — don't light the table
	// (the diary still lists it for a human to complete). Latest sitting wins.
	const seatedBooking = ( tid ) => bookingsOn( tid )
		.filter( ( b ) => {
			if ( 'seated' !== b.status ) {
				return false;
			}
			const ref = b.seatedAt || `${ new Date().toISOString().slice( 0, 10 ) }T${ b.time || '00:00' }:00`;
			const mins = minsSince( ref );
			return null === mins || mins < turnMin + 60;
		} )
		.sort( ( a, b ) => ( b.time || '' ).localeCompare( a.time || '' ) )[ 0 ];
	const nextBooking = ( tid ) => {
		// Include bookings up to 30 min past their slot: a late party still
		// holds its table (the tile reads "Due · HH:MM") until it's released.
		const d = new Date( Date.now() - 30 * 60000 );
		const hm = ( '0' + d.getHours() ).slice( -2 ) + ':' + ( '0' + d.getMinutes() ).slice( -2 );
		return bookingsOn( tid )
			.filter( ( b ) => 'seated' !== b.status && ( b.time || '' ) >= hm )
			.sort( ( a, b ) => ( a.time || '' ).localeCompare( b.time || '' ) )[ 0 ] || null;
	};

	// The explainer is only true while we're down; drop it the moment we're back.
	useEffect( () => {
		if ( online ) {
			setOfflineNote( '' );
		}
	}, [ online ] );

	const money = ( n ) => {
		const v = priceNumber( n ).toFixed( 2 );
		return 'after' === cur.position ? `${ v }${ cur.symbol }` : `${ cur.symbol }${ v }`;
	};
	const tabFor = ( tableId ) => orders.find( ( o ) => o.tableId === tableId );
	const tabsFor = ( tableId ) => orders.filter( ( o ) => o.tableId === tableId );

	// Who's at this table? The diary knows: today's live booking on the open
	// pad's table gives the till the guest's name, VIP flag and allergens —
	// the same record the booking panel edits, so the two screens agree.
	useEffect( () => {
		setPadGuest( null );
		if ( ! active || ! active.tableId || active.takeaway ) {
			return;
		}
		let stale = false;
		const d = new Date();
		const p2 = ( n ) => ( n < 10 ? '0' : '' ) + n;
		const iso = d.getFullYear() + '-' + p2( d.getMonth() + 1 ) + '-' + p2( d.getDate() );
		api.listBookings( { from: iso, to: iso } ).then( ( rows ) => {
			if ( stale ) {
				return;
			}
			const live = ( rows || [] ).filter( ( b ) => ( b.tableId === active.tableId || ( b.comboId && ( comboTables[ b.comboId ] || [] ).includes( active.tableId ) ) ) && ! [ 'cancelled', 'no_show', 'completed' ].includes( b.status ) );
			// Prefer the seated party — and when the day holds more than one
			// (a lunch sitting nobody completed + tonight's), the LATEST seated
			// booking is who's actually at the table now.
			const seatedLive = live.filter( ( b ) => 'seated' === b.status ).sort( ( a, b ) => ( b.time || '' ).localeCompare( a.time || '' ) );
			const booking = seatedLive[ 0 ] || live[ 0 ];
			if ( ! booking ) {
				return;
			}
			setPadGuest( { booking, intel: null } );
			api.getGuestIntel( { email: booking.email || '', phone: booking.phone || '', name: booking.name || '' } )
				.then( ( intel ) => { if ( ! stale ) { setPadGuest( { booking, intel } ); } } )
				.catch( () => {} );
		} ).catch( () => {} );
		return () => { stale = true; };
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ active && active.tableId, active && active.takeaway ] );

	const toggleVipAtTill = async () => {
		if ( ! padGuest || ! padGuest.intel ) {
			return;
		}
		const next = { ...padGuest.intel, vip: ! padGuest.intel.vip };
		setPadGuest( { ...padGuest, intel: next } );
		try {
			await api.saveGuestProfile( {
				email: padGuest.booking.email || '',
				name: padGuest.booking.name || '',
				vip: next.vip,
				tags: next.tags || [],
				notes: next.notes || '',
				allergens: next.allergens || '',
			} );
		} catch ( e ) {
			setPadGuest( padGuest );
		}
	};

	const openTable = ( t ) => {
		// Normally one bill per table. Old data or an offline race can leave two:
		// every bill must stay reachable, so only then does staff get a choice.
		const tabs = tabsFor( t.id );
		if ( tabs.length > 1 ) {
			setTabChooser( { table: t, tabs } );
			return;
		}
		setActive( { tableId: t.id, tableName: t.name, order: tabs[ 0 ] || null } );
		setCourse( '' );
	};
	const openTabFromChooser = ( tab ) => {
		setActive( { tableId: tabChooser.table.id, tableName: tabChooser.table.name, order: tab } );
		setCourse( '' );
		setTabChooser( null );
	};
	const openCounterOrder = ( o ) => {
		if ( reopensOnPad( o ) ) {
			setActive( { tableId: 0, tableName: `Takeaway #${ o.number }`, order: o, takeaway: true } );
			setCourse( '' );
		} else {
			setPayOrder( o );
		}
	};
	// Clear a table's "needs bussing" flag once it's cleaned down and ready to seat.
	const markReady = ( t ) => {
		setFloor( ( f ) => ( { ...f, tables: ( f.tables || [] ).map( ( x ) => ( x.id === t.id ? { ...x, cleaning: '' } : x ) ) } ) );
		api.updateTable( t.id, { cleaning: 0 } ).catch( () => {} );
	};
	// Tapping a "needs clearing" table opens the sheet (summary of the last
	// tab + explicit "clean" button) rather than silently freeing it.
	const [ clearSheet, setClearSheet ] = useState( null ); // the tapped dirty table
	const [ clearHist, setClearHist ] = useState( null ); // { id, name } — history opened from that sheet
	// After an amend reopens a tab, it must land straight back on the floor
	// AND in the open pad — not wait for the next heartbeat.
	const refreshTabs = async () => {
		try {
			const all = await api.getOrders();
			const list = ( all || [] ).filter( isOpenTab );
			setOrders( list );
			setCounterOrders( ( all || [] ).filter( counterOrderDue ) );
			setActive( ( a ) => ( a && ! a.takeaway && ! a.order ? { ...a, order: list.find( ( o ) => o.tableId === a.tableId ) || null } : a ) );
			// A reopened tab makes its "dirty table" sheet moot.
			setClearSheet( ( c ) => ( c && list.some( ( o ) => o.tableId === c.id ) ? null : c ) );
		} catch ( e ) {}
	};
	const openTakeaway = () => { setActive( { tableId: 0, tableName: __( 'Takeaway' ), order: null, takeaway: true } ); setCourse( '' ); };
	const back = () => setActive( null );

	// Accidental table open: scrap the tab (nothing fired/paid), release the
	// booking it seated, free the table — as if it never happened.
	const [ cancelTabOpen, setCancelTabOpen ] = useState( false );
	const cancelTab = async () => {
		if ( ! active || ! active.order ) {
			return;
		}
		setBusy( true );
		try {
			const fresh = await api.updateOrder( active.order.id, { action: 'cancel_tab' } );
			setOrders( ( os ) => os.filter( ( o ) => o.id !== fresh.id ) );
			setCounterOrders( ( os ) => os.filter( ( o ) => o.id !== fresh.id ) );
			loadDayBookings(); // the released booking must stop lighting the tile now
			setActive( null );
		} catch ( e ) {
			setOfflineNote( e.message || __( 'Could not cancel the tab.' ) );
		} finally {
			setBusy( false );
			setCancelTabOpen( false );
		}
	};

	const syncCounterOrder = ( order ) => setCounterOrders( ( os ) => {
		const without = os.filter( ( o ) => o.id !== order.id );
		return counterOrderDue( order ) ? [ ...without, order ] : without;
	} );

	// Reflect an updated/created order into both the active pad and the tab list.
	const syncOrder = ( order ) => {
		setActive( ( a ) => ( a ? { ...a, order } : a ) );
		setOrders( ( os ) => {
			const without = os.filter( ( o ) => o.id !== order.id );
			return isOpenTab( order ) ? [ ...without, order ] : without;
		} );
		syncCounterOrder( order );
		// Settling THIS tab flags its table for clearing server-side — mirror
		// that locally so the tile flips to "Clear ✓" the moment the bill is
		// paid, not on the next heartbeat. (Settled only — a CANCELLED tab
		// served nobody, so there's nothing to clear.)
		if ( order && 'dine_in' === order.channel && 'completed' === order.status && order.tableId ) {
			setFloor( ( f ) => ( { ...f, tables: ( f.tables || [] ).map( ( x ) => ( x.id === order.tableId ? { ...x, cleaning: x.cleaning || new Date().toISOString() } : x ) ) } ) );
		}
	};

	const addLine = async ( line ) => {
		if ( ! active ) {
			return;
		}
		// uid = stable line identity: voids target it instead of an index, so a
		// second tablet's edits (or an offline replay) can never shift the target.
		const payload = { ...line, course, uid: offlineQueue.newRef() };
		// If we're down and can't price this item from the menu already on the
		// device, refuse it up front. Queueing a line the pad can't show would
		// mean it silently materialised on the bill after reconnect.
		const mirrored = ! online ? mirrorLine( menuIndex, payload ) : null;
		if ( ! online && ! mirrored ) {
			setOfflineNote( __( 'That item can’t be added while offline — its price isn’t on this device.' ) );
			return;
		}
		setBusy( true );
		const ref = offlineQueue.newRef();
		try {
			if ( active.order ) {
				syncOrder( await api.addOrderLines( active.order.id, [ payload ], ref ) );
			} else {
				// A tab opened offline needs an id NOW so the next tap has something
				// to append to. It's negative, so it can never be mistaken for a real
				// order; the queue maps it to the real id once the create replays.
				const tempId = offlineQueue.newTempId();
				syncOrder( await api.createOrder( {
					channel: active.takeaway ? 'takeaway' : 'dine_in',
					held: !! active.takeaway, // Stays off the kitchen screen until staff send it.
					tableId: active.tableId,
					items: [ payload ],
					clientRef: ref,
					tempId,
				} ) );
			}
		} catch ( e ) {
			if ( ! isQueued( e ) ) {
				throw e;
			}
			// Held on this device — show it priced from the menu we already have.
			// The server re-prices it for real when the queue drains.
			//
			// Recomputed here rather than reusing the pre-check: the heartbeat
			// lags the actual drop, so `online` can still be true on the write
			// that first discovers we're down.
			const priced = mirrored || mirrorLine( menuIndex, payload );
			if ( ! priced ) {
				setOfflineNote( __( 'That item can’t be added while offline — its price isn’t on this device.' ) );
			} else if ( active.order ) {
				syncOrder( fold.addLines( active.order, [ priced ] ) );
			} else {
				syncOrder( localOrder( {
					tempId: e.entry.createsTemp,
					channel: active.takeaway ? 'takeaway' : 'dine_in',
					tableId: active.tableId,
					tableName: active.tableName,
					items: [ priced ],
				} ) );
			}
		} finally {
			setBusy( false );
		}
	};

	const chooseItem = ( item ) => {
		if ( item.available === false ) {
			return;
		}
		const hasVariants = ( item.prices || [] ).length > 1;
		// A group with nothing in it (JJ #58) is not a choice to make.
		const hasMods = ( item.modifiers || [] ).some( ( g ) => ( g.options || [] ).length );
		if ( hasVariants || hasMods ) {
			setMod( item );
		} else {
			addLine( { itemId: item.id, qty: 1, priceIndex: 0 } );
		}
	};

	// 86 / restock a menu item (optimistic; reverts on failure).
	const eightySix = async ( item ) => {
		const out = item.available !== false;
		const flip = ( av ) => setSections( ( secs ) => secs.map( ( s ) => ( { ...s, items: s.items.map( ( it ) => ( it.id === item.id ? { ...it, available: av } : it ) ) } ) ) );
		flip( ! out );
		try { await api.setItemStock( item.id, out ); } catch ( e ) { flip( out ); }
	};

	// Transfer the open tab to another table.
	const transfer = async ( t ) => {
		if ( ! active || ! active.order ) {
			setMoveOpen( false );
			return;
		}
		setBusy( true );
		setMoveMsg( '' );
		try {
			const updated = await api.updateOrder( active.order.id, { action: 'transfer', tableId: t.id, ref: offlineQueue.newRef() } );
			setActive( ( a ) => ( { ...a, tableId: t.id, tableName: t.name, order: updated } ) );
			setOrders( ( os ) => os.map( ( o ) => ( o.id === updated.id ? updated : o ) ) );
			loadDayBookings(); // The old table frees and the new one lights up now.
			setMoveOpen( false );
		} catch ( e ) {
			if ( ! isQueued( e ) ) {
				setMoveMsg( e.message || __( 'Could not move the bill.' ) );
				refreshTabs(); // Another tablet may have just taken that table.
				return;
			}
			const moved = { ...active.order, tableId: t.id, table: t.name, unsynced: true };
			setActive( ( a ) => ( { ...a, tableId: t.id, tableName: t.name, order: moved } ) );
			setOrders( ( os ) => os.map( ( o ) => ( o.id === moved.id ? moved : o ) ) );
			setMoveOpen( false );
		} finally { setBusy( false ); }
	};
	// Choosing a table with its own open bill asks first. Bills only ever merge
	// on an explicit yes, and never once money has been taken on the moving bill.
	const chooseMoveTarget = ( t ) => {
		setMoveMsg( '' );
		const other = tabsFor( t.id ).find( ( o ) => ! active.order || o.id !== active.order.id );
		if ( ! other ) {
			transfer( t );
			return;
		}
		if ( ! online ) {
			setMoveMsg( sprintf( __( '%s already has an open bill. Bills can only be combined when you are back online.' ), t.name ) );
		} else if ( ( active.order.tenders || [] ).length || Number( active.order.discount ) > 0 || active.order.pi || ! [ '', 'unpaid', 'on_collection' ].includes( active.order.payment || '' ) ) {
			setMoveMsg( sprintf( __( '%s already has an open bill, and this bill has a payment or discount on it. Settle this bill first, or choose a free table.' ), t.name ) );
		} else {
			setMergeAsk( { table: t, tab: other } );
		}
	};
	const mergeIntoTab = async () => {
		const { table, tab } = mergeAsk;
		setMergeAsk( null );
		setBusy( true );
		setMoveMsg( '' );
		try {
			const movedId = active.order.id;
			const updated = await api.updateOrder( movedId, { action: 'transfer', tableId: table.id, mergeInto: tab.id, ref: offlineQueue.newRef() } );
			setActive( ( a ) => ( { ...a, tableId: table.id, tableName: table.name, order: updated } ) );
			setOrders( ( os ) => os.filter( ( o ) => o.id !== movedId ).map( ( o ) => ( o.id === updated.id ? updated : o ) ) );
			loadDayBookings();
			setMoveOpen( false );
		} catch ( e ) {
			setMoveMsg( e.message || __( 'Could not add this bill.' ) );
			refreshTabs();
		} finally { setBusy( false ); }
	};

	// Fire confirm popup: what's about to hit the kitchen/bar + an optional
	// ticket note that prints and shows on the kitchen screen for this round.
	const [ fireOpen, setFireOpen ] = useState( false );
	const [ fireNote, setFireNote ] = useState( '' );
	const fire = async ( note = '' ) => {
		if ( ! active || ! active.order ) {
			return;
		}
		setBusy( true );
		setFireOpen( false );
		try {
			syncOrder( await api.updateOrder( active.order.id, { action: 'fire', fireNote: note, ref: offlineQueue.newRef() } ) );
			setJustFired( true );
			window.setTimeout( () => setJustFired( false ), 2500 );
		} catch ( e ) {
			if ( ! isQueued( e ) ) {
				throw e;
			}
			// The round is stamped locally so the pad's timing strip keeps working;
			// the kitchen screen only sees it once we're back on the network.
			syncOrder( fold.fire( active.order, note ) );
			setJustFired( true );
			window.setTimeout( () => setJustFired( false ), 2500 );
			setOfflineNote( __( 'Fired on this device — the kitchen screen will get it when the connection is back. Tell the pass.' ) );
		} finally {
			setBusy( false );
		}
	};
	const voidLine = async ( idx ) => {
		if ( ! active || ! active.order ) {
			return;
		}
		setBusy( true );
		try {
			const lineUid = ( ( active.order.items || [] )[ idx ] || {} ).uid || '';
			syncOrder( await api.updateOrder( active.order.id, { action: 'void_line', line: idx, lineUid, ref: offlineQueue.newRef() } ) );
		} catch ( e ) {
			if ( ! isQueued( e ) ) {
				// Refused by the server (the bill has a payment on it, or no
				// permission): say why rather than doing nothing.
				setOfflineNote( ( e && e.message ) || __( 'That item could not be removed.' ) );
				return;
			}
			syncOrder( fold.voidLine( active.order, idx ) );
		} finally {
			setBusy( false );
		}
	};

	if ( loading ) {
		return (
			<Page>
				<PageHeader title={ __( 'Take Order' ) } subtitle={ __( 'Take a table\'s order and fire it to the kitchen.' ) } />
				<Stack alignItems="center" sx={ { py: 8 } }><CircularProgress /></Stack>
			</Page>
		);
	}

	// ---- Table picker (always the base view; the order pad pops over it) ----
	const zones = ( floor.areas || [] ).map( ( a ) => ( { id: a.id, name: a.name } ) );
	if ( ( floor.tables || [] ).some( ( t ) => ! ( t.areaId || 0 ) ) ) {
		zones.push( { id: 0, name: __( 'Tables' ) } );
	}
	const lines = ( active && active.order && active.order.items ) || [];
	const total = active && active.order ? active.order.total : 0;
	const unfired = lines.filter( ( l ) => ! l.fired ).length;
	// Money on the bill protects it (see can_change_bill() on the server).
	const partPaid = !! ( active && active.order && Number( active.order.paid ) > 0 );
	const billLocked = !! ( active && active.order && [ 'paid', 'part_refunded', 'refunded' ].includes( active.order.payment ) );

	return (
		<>
			<Page>
				<PageHeader
					title={ __( 'Take Order' ) }
					subtitle={ __( 'Pick a table to start or continue a tab, or take a counter order.' ) }
					actions={
						<>
							<Button variant="outlined" startIcon={ <QrCode2Icon /> } onClick={ () => setTableQr( true ) }>{ __( 'Table QRs' ) }</Button>
							<Button variant="outlined" startIcon={ <PointOfSaleIcon /> } onClick={ () => setCashUp( true ) }>{ __( 'Cash-up' ) }</Button>
							<Button variant="contained" startIcon={ <TakeoutDiningIcon /> } onClick={ openTakeaway }>{ __( 'Quick takeaway' ) }</Button>
						</>
					}
				/>
				{ cashUp && <CashSheet money={ money } onClose={ () => setCashUp( false ) } /> }
				{ tableQr && <TableQrSheet onClose={ () => setTableQr( false ) } /> }
				{ /* Only there while takeaway or collection orders are waiting to be paid. */ }
				{ counterOrders.length > 0 && (
					<Box sx={ { mb: 2 } }>
						<Typography sx={ { fontSize: 11, fontWeight: 650, letterSpacing: '0.08em', textTransform: 'uppercase', color: tokens.muted, mb: 1, px: 0.5 } }>{ __( 'Counter orders to pay' ) }</Typography>
						<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(190px, 1fr))', gap: 1 } }>
							{ counterOrders.map( ( o ) => (
								<Card key={ o.id } hover onClick={ () => openCounterOrder( o ) } sx={ { p: 1.25, cursor: 'pointer' } }>
									<Stack direction="row" justifyContent="space-between" spacing={ 1 }>
										<Typography sx={ { fontWeight: 700, fontSize: 13.5, color: tokens.ink } }>#{ o.number } · { o.name || __( 'Walk-in' ) }</Typography>
										<Typography sx={ { fontWeight: 700, fontSize: 13.5, color: tokens.accentDark, fontVariantNumeric: 'tabular-nums' } }>{ money( o.balance ) }</Typography>
									</Stack>
									<Typography sx={ { fontSize: 12, color: tokens.muted } }>
										{ 'open' === o.status ? __( 'Not sent to kitchen yet' ) : __( 'Take payment' ) }
									</Typography>
								</Card>
							) ) }
						</Box>
					</Box>
				) }
				{ tabChooser && (
					<Modal open onClose={ () => setTabChooser( null ) }>
						<Box sx={ { p: 3, width: 'min(420px, 94vw)' } }>
							<Typography variant="h6" sx={ { mb: 0.5 } }>{ sprintf( __( '%1$s has %2$d open bills' ), tabChooser.table.name, tabChooser.tabs.length ) }</Typography>
							<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 2 } }>{ __( 'Choose the bill to open.' ) }</Typography>
							<Stack spacing={ 1 }>
								{ tabChooser.tabs.map( ( o ) => (
									<Button key={ o.id } variant="outlined" onClick={ () => openTabFromChooser( o ) } sx={ { justifyContent: 'space-between' } }>
										<span>{ 1 === ( o.items || [] ).length ? sprintf( __( 'Order #%1$s · %2$d item' ), o.number, 1 ) : sprintf( __( 'Order #%1$s · %2$d items' ), o.number, ( o.items || [] ).length ) }</span>
										<span>{ money( o.balance ) }</span>
									</Button>
								) ) }
							</Stack>
						</Box>
					</Modal>
				) }
				{ payOrder && (
					<BillSheet
						order={ payOrder }
						money={ money }
						tableName={ sprintf( __( 'Order #%s' ), payOrder.number ) }
						onUpdate={ ( o ) => { setPayOrder( o ); syncCounterOrder( o ); } }
						onClose={ () => setPayOrder( null ) }
						onSettled={ () => setPayOrder( null ) }
						servicePct={ servicePct }
						onServicePct={ ( pct ) => { setServicePct( pct ); api.saveOrderSettings( { service_pct: pct } ).catch( () => {} ); } }
					/>
				) }
				{ ( floor.tables || [] ).length > 0 && (
					<ToggleButtonGroup size="small" exclusive value={ posView } onChange={ ( e, v ) => v && setPosView( v ) } sx={ { mb: 2 } }>
						<ToggleButton value="floor"><GridViewIcon sx={ { fontSize: 16, mr: 0.5 } } />{ __( 'Floor' ) }</ToggleButton>
						<ToggleButton value="list"><ViewListIcon sx={ { fontSize: 16, mr: 0.5 } } />{ __( 'List' ) }</ToggleButton>
					</ToggleButtonGroup>
				) }
				{ ( floor.tables || [] ).length === 0 ? (
					<Card sx={ { p: 3 } }>
						<Typography sx={ { color: tokens.muted } }>{ __( 'No tables yet — add tables in Floor Plan first, or take a counter order with “Quick takeaway”.' ) }</Typography>
					</Card>
				) : posView === 'floor' ? (
					<FloorPicker
						floor={ floor }
						zones={ zones }
						zone={ zone }
						setZone={ setZone }
						tabFor={ tabFor }
						tabsFor={ tabsFor }
						seatedBooking={ seatedBooking }
						nextBooking={ nextBooking }
						openTable={ openTable }
						onDirty={ setClearSheet }
						turnMin={ turnMin }
						checkMins={ checkMins }
						money={ money }
					/>
				) : zones.map( ( z ) => {
					const zt = ( floor.tables || [] ).filter( ( t ) => ( t.areaId || 0 ) === z.id );
					if ( ! zt.length ) {
						return null;
					}
					return (
						<Box key={ z.id } sx={ { mb: 3 } }>
							<Typography sx={ { fontSize: 11, fontWeight: 650, letterSpacing: '0.08em', textTransform: 'uppercase', color: tokens.muted, mb: 1, px: 0.5 } }>{ z.name }</Typography>
							<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(150px, 1fr))', gap: 1.5 } }>
								{ zt.map( ( t ) => {
									const tab = tabFor( t.id );
									const off = 'maintenance' === t.status;
									const sb = ! tab && ! off ? seatedBooking( t.id ) : null;
									const nb = ! tab && ! off && ! sb ? nextBooking( t.id ) : null;
									const soon = nb && minsUntil( nb.time ) <= turnMin;
									return (
										<Card
											key={ t.id }
											hover={ ! off }
											onClick={ off ? undefined : () => openTable( t ) }
											sx={ { p: 1.75, opacity: off ? 0.5 : 1, borderColor: tab ? tokens.accent : ( sb ? tokens.green : ( soon ? tokens.amber : tokens.border ) ), borderWidth: tab || sb || soon ? 2 : 1, borderStyle: soon ? 'dashed' : 'solid', cursor: off ? 'not-allowed' : 'pointer' } }
										>
											<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { mb: 0.5 } }>
												<TableRestaurantIcon sx={ { fontSize: 18, color: tab ? tokens.accent : ( sb ? tokens.green : tokens.muted2 ) } } />
												<Typography sx={ { fontWeight: 700, fontSize: 15, color: tokens.ink } }>{ t.name }</Typography>
											</Stack>
											{ tab ? (
												<Typography sx={ { fontSize: 12.5, color: tokens.accentDark, fontWeight: 600 } }>
													{ tabsFor( t.id ).length > 1 ? sprintf( __( '%d open bills' ), tabsFor( t.id ).length ) : ( 1 === ( tab.items || [] ).length ? sprintf( __( 'Open · %1$s · %2$d item' ), money( tab.total ), ( tab.items || [] ).length ) : sprintf( __( 'Open · %1$s · %2$d items' ), money( tab.total ), ( tab.items || [] ).length ) ) }
												</Typography>
											) : sb ? (
												<Typography sx={ { fontSize: 12.5, color: tokens.green, fontWeight: 600 } }>
													{ sprintf( __( 'Seated · %1$s · %2$sp — no order yet' ), sb.name || __( 'Guest' ), sb.party ) }
												</Typography>
											) : nb ? (
												<Typography sx={ { fontSize: 12.5, color: soon ? tokens.amber : tokens.muted, fontWeight: soon ? 600 : 400 } }>
													{ soon ? sprintf( __( 'Reserved %1$s · %2$sp' ), fmtTime( nb.time ), nb.party ) : sprintf( __( '%1$s seats · free until %2$s' ), t.seats, fmtTime( nb.time ) ) }
												</Typography>
											) : (
												<Typography sx={ { fontSize: 12.5, color: off ? tokens.amber : tokens.muted } }>{ off ? __( 'Maintenance' ) : sprintf( __( '%s seats · free' ), t.seats ) }</Typography>
											) }
										</Card>
									);
								} ) }
							</Box>
						</Box>
					);
				} ) }
			</Page>
			{ /* Tapped "needs clearing" table: last-tab summary + explicit clean/free. */ }
			{ clearSheet && ! clearHist && (
				<ClearSheet
					table={ clearSheet }
					money={ money }
					onClean={ () => { markReady( clearSheet ); setClearSheet( null ); } }
					onHistory={ () => setClearHist( { id: clearSheet.id, name: clearSheet.name } ) }
					onClose={ () => setClearSheet( null ) }
				/>
			) }
			{ clearHist && (
				<TableHistorySheet
					tableId={ clearHist.id }
					tableName={ clearHist.name }
					money={ money }
					onClose={ () => setClearHist( null ) }
					onChanged={ refreshTabs }
				/>
			) }
			{ /* ---- Order pad — centered popup over the floor (like the app's other dialogs) ---- */ }
			{ active && (
			<Modal open onClose={ back } sx={ { maxWidth: 1120, width: '96vw' } }>
			<Box className="dk-pos-order" sx={ { p: { xs: 2, md: 3 }, maxHeight: '90vh', overflowY: 'auto' } }>
			<Stack direction="row" alignItems="center" spacing={ 1.5 } sx={ { mb: 2 } }>
				<IconButton onClick={ back } sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2 } }><ArrowBackIcon /></IconButton>
				<Box sx={ { flex: 1, minWidth: 0 } }>
					<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { flexWrap: 'wrap' } }>
							<Typography variant="h5">{ active.tableName }</Typography>
							{ active.order && active.order.placed && (
								<Chip size="small" label={ `⏱ ${ durMins( minsSince( active.order.placed ) ) }` } sx={ { fontWeight: 700, fontVariantNumeric: 'tabular-nums', bgcolor: tokens.accentSoft, color: tokens.accentDark } } />
							) }
							{ isUnsynced( active.order ) && (
								<Chip size="small" icon={ <CloudOffIcon sx={ { fontSize: 14 } } /> } label={ __( 'Not synced yet' ) } sx={ { fontWeight: 700, bgcolor: tokens.amberSoft, color: tokens.amber } } />
							) }
						</Stack>
					<Typography sx={ { fontSize: 13, color: tokens.muted } }>
						{ active.order ? ( active.takeaway ? sprintf( __( 'Counter order · %s' ), money( total ) ) : sprintf( __( 'Open tab · %s' ), money( total ) ) ) : ( active.takeaway ? __( 'New counter order' ) : __( 'New tab — add the first item' ) ) }
						{ active.order && ! active.takeaway && (
							<Box
								component="button"
								type="button"
								title={ __( 'Record that someone checked on this table — clears the floor\'s \'needs a check\' flash' ) }
								onClick={ async () => { syncOrder( await api.updateOrder( active.order.id, { action: 'check' } ) ); } }
								sx={ { ml: 1, px: 1, py: 0.2, borderRadius: 999, fontSize: 11.5, fontWeight: 700, cursor: 'pointer', border: `1px solid ${ tokens.border2 }`, bgcolor: tokens.surface, color: tokens.ink2, fontFamily: 'inherit', '&:hover': { borderColor: tokens.green, color: tokens.green } } }
							>
								{ __( 'Checked ✓' ) }
							</Box>
						) }
					</Typography>
					{ /* Who's at the table — pulled from today's diary so the till and
					     the booking panel tell the same story. ⭐ is tappable. */ }
					{ padGuest && padGuest.booking && (
						<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mt: 0.5 } }>
							<Chip
								label={ sprintf( __( '👤 %1$s · %2$sp · booked %3$s' ), padGuest.booking.name || __( 'Guest' ), padGuest.booking.party, fmtTime( padGuest.booking.time ) ) }
								size="small"
								sx={ { height: 22, fontSize: 11.5, fontWeight: 700, bgcolor: tokens.accentSoft, color: tokens.accentDark } }
							/>
							{ padGuest.intel && (
								<Chip
									label={ padGuest.intel.vip ? __( '⭐ VIP' ) : __( '☆ Mark VIP' ) }
									onClick={ toggleVipAtTill }
									size="small"
									sx={ { height: 22, fontSize: 11.5, fontWeight: 700, cursor: 'pointer', bgcolor: padGuest.intel.vip ? tokens.amberSoft : tokens.surface, color: padGuest.intel.vip ? tokens.amber : tokens.muted, border: `1px solid ${ padGuest.intel.vip ? tokens.amber : tokens.border2 }` } }
								/>
							) }
							{ padGuest.intel && padGuest.intel.allergens && (
								<Chip label={ `⚠ ${ padGuest.intel.allergens }` } size="small" sx={ { height: 22, fontSize: 11.5, fontWeight: 700, bgcolor: tokens.redSoft, color: tokens.red } } />
							) }
							{ padGuest.intel && padGuest.intel.visits > 1 && (
								<Chip label={ sprintf( __( '%d visits' ), padGuest.intel.visits ) } size="small" sx={ { height: 20, fontSize: 11, bgcolor: tokens.soft, color: tokens.ink2, fontWeight: 600 } } />
							) }
						</Stack>
					) }
					{ padGuest && <PadNotes key={ active.tableId } booking={ padGuest.booking } intel={ padGuest.intel } /> }
					{ active.order && ( () => {
						const tm = tabTiming( active.order );
						if ( ! tm || ( ! tm.opened && ! tm.rounds.length ) ) {
							return null;
						}
						return (
							<Typography sx={ { fontSize: 11.5, color: tokens.muted2, mt: 0.25, fontVariantNumeric: 'tabular-nums' } }>
								{ [
									tm.opened ? sprintf( __( 'Opened %1$s · %2$s ago' ), hhmm( tm.opened ), durMins( minsSince( tm.opened ) ) ) : '',
									tm.rounds.length ? ( 1 === tm.rounds.length ? sprintf( __( '%1$d round (last %2$s)' ), tm.rounds.length, hhmm( tm.rounds[ tm.rounds.length - 1 ] ) ) : sprintf( __( '%1$d rounds (last %2$s)' ), tm.rounds.length, hhmm( tm.rounds[ tm.rounds.length - 1 ] ) ) ) : '',
									tm.servedAt ? sprintf( __( 'Served · took %s min' ), tm.serveMins ) : ( tm.rounds.length ? sprintf( __( 'Cooking %s' ), durMins( minsSince( tm.rounds[ tm.rounds.length - 1 ] ) ) ) : '' ),
									'',
								].filter( Boolean ).join( '  ·  ' ) }
							</Typography>
						);
					} )() }
				</Box>
				{ active.tableId ? (
						<IconButton onClick={ () => setHistOpen( true ) } title={ __( 'Previous orders for this table' ) } sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2 } }><HistoryIcon /></IconButton>
					) : null }
					{ active.order && ! active.takeaway && (
					<Button variant="outlined" startIcon={ <TableRestaurantIcon /> } onClick={ () => setMoveOpen( true ) }>{ __( 'Move' ) }</Button>
				) }
					{ /* Escape hatch for an accidental open: nothing fired, nothing
					     paid → the tab can be scrapped and the table freed. */ }
					{ active.order && ( active.takeaway ? 'open' === active.order.status : isOpenTab( active.order ) ) && ! ( active.order.tenders || [] ).length && ( active.order.items || [] ).every( ( li ) => ! li.fired ) && (
						<Button variant="outlined" color="error" onClick={ () => setCancelTabOpen( true ) }>{ active.takeaway ? __( 'Cancel order' ) : __( 'Cancel tab' ) }</Button>
					) }
			</Stack>

			{ histOpen && active.tableId ? (
					<TableHistorySheet
						tableId={ active.tableId }
						tableName={ active.tableName }
						money={ money }
						onClose={ () => setHistOpen( false ) }
						onChanged={ refreshTabs }
					/>
				) : null }
				{ offlineNote ? (
					<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { mb: 2, px: 1.5, py: 1, borderRadius: 2, bgcolor: tokens.amberSoft, border: `1px solid ${ tokens.amber }`, color: tokens.amber } }>
						<CloudOffIcon sx={ { fontSize: 18 } } />
						<Typography sx={ { fontSize: 12.5, fontWeight: 600 } }>{ offlineNote }</Typography>
					</Stack>
				) : null }
				<Stack direction={ { xs: 'column', md: 'row' } } spacing={ 2 } alignItems={ { xs: 'stretch', md: 'flex-start' } }>
				{ /* Menu grid */ }
				<Box sx={ { flex: 1, minWidth: 0, width: '100%' } }>
					{ sections.length > 1 && (
						<ToggleButtonGroup size="small" exclusive value={ course } onChange={ ( e, v ) => setCourse( v == null ? '' : v ) } sx={ { mb: 2, flexWrap: 'wrap' } }>
							<ToggleButton value="">{ __( 'All' ) }</ToggleButton>
							{ sections.map( ( s ) => <ToggleButton key={ s.id } value={ s.name }>{ s.name }</ToggleButton> ) }
						</ToggleButtonGroup>
					) }
					{ sections.length === 0 && <Typography sx={ { color: tokens.muted } }>{ __( 'No menu items yet — add some in Menu Builder.' ) }</Typography> }
					{ ( course ? sections.filter( ( s ) => s.name === course ) : sections ).map( ( sec ) => (
						<Box key={ sec.id } sx={ { mb: 2.5 } }>
							<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ sec.name }</Typography>
							<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(160px, 1fr))', gap: 1 } }>
								{ ( sec.items || [] ).map( ( item ) => {
									const off = item.available === false;
									return (
										<Card key={ item.id } hover={ ! off } onClick={ off ? undefined : () => chooseItem( item ) } sx={ { p: 1.25, cursor: off ? 'default' : 'pointer', position: 'relative', opacity: off ? 0.55 : 1 } }>
											<Typography sx={ { fontWeight: 600, fontSize: 13.5, color: tokens.ink, lineHeight: 1.25, pr: 5 } }>{ item.title }</Typography>
											<Typography sx={ { fontSize: 12.5, color: off ? tokens.red : tokens.accentDark, fontWeight: 700, mt: 0.5, fontVariantNumeric: 'tabular-nums' } }>
												{ off ? __( '86’d — out of stock' ) : ( ( item.prices || [] ).length > 1 ? sprintf( __( 'from %s' ), money( item.prices[ 0 ].amount ) ) : money( ( item.prices[ 0 ] || {} ).amount ) ) }
												{ ! off && ( item.modifiers || [] ).some( ( g ) => ( g.options || [] ).length ) ? __( ' · options' ) : '' }
											</Typography>
											{ /* This sits inside a card whose whole surface adds the dish, so a
											     fat-fingered miss used to ORDER food instead of 86'ing it. It was a
											     ~20×16px target; give it a real one and a visible edge. */ }
											<Box
												component="button"
												aria-label={ off ? sprintf( __( 'Restock %s' ), item.title ) : sprintf( __( '86 %s — mark out of stock' ), item.title ) }
												onClick={ ( e ) => { e.stopPropagation(); eightySix( item ); } }
												sx={ {
													position: 'absolute',
													top: 2,
													right: 2,
													minWidth: 38,
													minHeight: 30,
													display: 'inline-flex',
													alignItems: 'center',
													justifyContent: 'center',
													border: `1px solid ${ off ? tokens.green : tokens.border }`,
													borderRadius: '8px',
													background: off ? tokens.greenSoft : tokens.surface,
													cursor: 'pointer',
													fontSize: 11,
													fontWeight: 700,
													lineHeight: 1,
													color: off ? tokens.green : tokens.muted,
													padding: '4px 6px',
													touchAction: 'manipulation',
												} }
											>
												{ off ? __( 'Restock' ) : __( '86' ) }
											</Box>
										</Card>
									);
								} ) }
							</Box>
						</Box>
					) ) }
				</Box>

				{ /* Tab panel. `order` is load-bearing, not cosmetic: below md this
				     column drops under the ENTIRE menu grid, and because it carries
				     Total / Fire / Bill that meant staff had to scroll past every
				     section of the menu to send an order. On a tablet (wp-admin leaves
				     ~668px, so md never fires) that was every single order. */ }
				<Box sx={ { width: { xs: '100%', md: 360 }, flexShrink: 0, order: { xs: -1, md: 0 }, position: { md: 'sticky' }, top: { md: 16 } } }>
					<Card sx={ { p: 0, overflow: 'hidden' } }>
						<Box sx={ { p: 1.75, borderBottom: `1px solid ${ tokens.border }` } }>
							<Typography sx={ { fontWeight: 700, fontSize: 15 } }>{ __( 'The tab' ) }</Typography>
						</Box>
						<Box sx={ { maxHeight: { xs: 240, md: 420 }, overflowY: 'auto' } }>
							{ lines.length === 0 ? (
								<Typography sx={ { p: 2, fontSize: 13, color: tokens.muted } }>{ __( 'Tap items to add them to this tab.' ) }</Typography>
							) : lines.map( ( l, i ) => (
								<Stack key={ i } direction="row" alignItems="flex-start" spacing={ 1 } sx={ { px: 1.75, py: 1, borderBottom: `1px solid ${ tokens.soft }` } }>
									<Typography sx={ { fontWeight: 700, fontSize: 13, width: 22, color: tokens.muted, fontVariantNumeric: 'tabular-nums' } }>{ l.qty }×</Typography>
									<Box sx={ { flex: 1, minWidth: 0 } }>
										<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>
											{ l.title }{ l.priceLabel ? ` · ${ l.priceLabel }` : '' }
										</Typography>
										{ ( l.chosen || [] ).length > 0 && <Typography sx={ { fontSize: 11.5, color: tokens.muted } }>+ { l.chosen.map( ( c ) => c.label ).join( ', ' ) }</Typography> }
										{ ( l.removed || [] ).length > 0 && <Typography sx={ { fontSize: 11.5, color: tokens.red } }>− { l.removed.join( ', ' ) }</Typography> }
										<Stack direction="row" spacing={ 0.75 } sx={ { mt: 0.25 } }>
											{ l.course ? <Chip label={ l.course } size="small" sx={ { height: 17, fontSize: 10.5, bgcolor: tokens.soft, color: tokens.muted } } /> : null }
											<Chip label={ l.fired ? __( 'Fired' ) : __( 'New' ) } size="small" sx={ { height: 17, fontSize: 10.5, bgcolor: l.fired ? tokens.greenSoft : tokens.amberSoft, color: l.fired ? tokens.green : tokens.amber, fontWeight: 700 } } />
											{ l.comped ? <Chip label={ __( 'Complimentary' ) } size="small" sx={ { height: 17, fontSize: 10.5, bgcolor: tokens.violetSoft, color: tokens.violet, fontWeight: 700 } } /> : null }
											{ l.unsynced ? (
												<Chip label={ __( 'On this device' ) } size="small" sx={ { height: 17, fontSize: 10.5, bgcolor: 'transparent', color: tokens.amber, fontWeight: 700, border: `1px solid ${ tokens.amber }` } } />
											) : null }
										</Stack>
									</Box>
									<Typography sx={ { fontSize: 13, fontWeight: 700, fontVariantNumeric: 'tabular-nums', textDecoration: l.comped ? 'line-through' : 'none', color: l.comped ? tokens.muted : undefined } }>{ money( l.lineTotal ) }</Typography>
									{ /* Mirrors the server: once money is on the bill only a manager can
									     take things off it, and a paid bill changes only through Refund. */ }
									{ ! l.refunded && ! billLocked && ( caps.refunds || ( ! l.fired && ! partPaid ) ) && (
										<IconButton size="small" disabled={ busy } onClick={ () => voidLine( i ) } sx={ { color: l.fired ? tokens.red : tokens.muted2, p: 1, touchAction: 'manipulation' } }><DeleteOutlineIcon fontSize="small" /></IconButton>
									) }
								</Stack>
							) ) }
							{ /* Sent dishes that were cancelled stay on view, greyed out, so staff
							     can see what was ordered. They are not part of the total. */ }
							{ ( ( active.order && active.order.removedLines ) || [] ).filter( ( r ) => r.fired ).map( ( r, i ) => (
								<Stack key={ 'x' + i } data-dk="pos-cancelled-line" direction="row" alignItems="flex-start" spacing={ 1 } sx={ { px: 1.75, py: 1, borderBottom: `1px solid ${ tokens.soft }`, opacity: 0.7 } }>
									<Typography sx={ { fontWeight: 700, fontSize: 13, width: 22, color: tokens.muted2, fontVariantNumeric: 'tabular-nums' } }>{ r.qty }×</Typography>
									<Box sx={ { flex: 1, minWidth: 0 } }>
										<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.muted, textDecoration: 'line-through' } }>{ r.title }</Typography>
										<Stack direction="row" spacing={ 0.75 } sx={ { mt: 0.25 } }>
											<Chip label={ __( 'Cancelled' ) } size="small" sx={ { height: 17, fontSize: 10.5, bgcolor: tokens.soft, color: tokens.muted, fontWeight: 700 } } />
										</Stack>
									</Box>
									<Typography sx={ { fontSize: 13, fontWeight: 700, fontVariantNumeric: 'tabular-nums', textDecoration: 'line-through', color: tokens.muted2 } }>{ money( r.lineTotal ) }</Typography>
								</Stack>
							) ) }
						</Box>
						<Box sx={ { p: 1.75, borderTop: `1px solid ${ tokens.border }` } }>
							<Stack direction="row" justifyContent="space-between" sx={ { mb: 1.5 } }>
								<Typography sx={ { fontWeight: 700, fontSize: 15 } }>{ __( 'Total' ) }</Typography>
								<Typography sx={ { fontWeight: 700, fontSize: 15, fontVariantNumeric: 'tabular-nums' } }>{ money( total ) }</Typography>
							</Stack>
							<Button
								variant="contained"
								fullWidth
								startIcon={ <LocalFireDepartmentIcon /> }
								disabled={ busy || unfired === 0 }
								onClick={ () => { setFireNote( '' ); setFireOpen( true ); } }
								sx={ justFired ? { bgcolor: tokens.green, '&:hover': { bgcolor: tokens.green } } : undefined }
							>
								{ justFired ? __( 'Sent to kitchen ✓' ) : ( unfired > 0 ? sprintf( __( 'Fire %d to kitchen' ), unfired ) : __( 'Nothing to fire' ) ) }
							</Button>
							<Button
								variant="outlined"
								fullWidth
								startIcon={ <ReceiptLongIcon /> }
								disabled={ ! active.order || lines.length === 0 }
								onClick={ () => setBill( true ) }
								sx={ { mt: 1 } }
							>
								{ __( 'Bill & pay' ) }
							</Button>
						</Box>
					</Card>
				</Box>
			</Stack>

			{ mod && (
				<ModifierSheet
					item={ mod }
					money={ money }
					onClose={ () => setMod( null ) }
					onAdd={ ( line ) => { setMod( null ); addLine( line ); } }
				/>
			) }

			{ /* Fire confirm: exactly what's about to hit the kitchen/bar, plus an
			     optional ticket note that prints and shows on the kitchen screen. */ }
			{ fireOpen && active && active.order && ( () => {
				const toFire = ( active.order.items || [] ).filter( ( li ) => ! li.fired );
				const isBar = ( li ) => 'bar' === li.station;
				const mixed = toFire.some( isBar ) && toFire.some( ( li ) => ! isBar( li ) );
				const roundTotal = toFire.reduce( ( s, li ) => s + ( parseFloat( li.lineTotal ) || 0 ), 0 );
				return (
					<Modal open onClose={ () => setFireOpen( false ) }>
						<Box sx={ { p: 2.5, width: 'min(460px, 94vw)' } }>
							<Typography variant="h6" sx={ { fontSize: 17 } }>{ mixed ? __( 'Send to the kitchen & bar' ) : ( toFire.every( isBar ) ? __( 'Send to the bar' ) : __( 'Send to the kitchen' ) ) }</Typography>
							<Typography sx={ { fontSize: 12.5, color: tokens.muted, mb: 1.5 } }>
								{ 1 === toFire.length ? sprintf( __( '%1$s · %2$d item this round · %3$s' ), active.tableName, toFire.length, money( roundTotal ) ) : sprintf( __( '%1$s · %2$d items this round · %3$s' ), active.tableName, toFire.length, money( roundTotal ) ) }
							</Typography>
							<Stack spacing={ 0.5 } sx={ { mb: 2, maxHeight: '38vh', overflowY: 'auto' } }>
								{ toFire.map( ( li, i ) => (
									<Stack key={ i } direction="row" alignItems="center" spacing={ 1 } sx={ { px: 1, py: 0.5, borderRadius: '8px', bgcolor: tokens.soft } }>
										<Typography sx={ { fontSize: 13, fontWeight: 700, color: tokens.ink, fontVariantNumeric: 'tabular-nums' } }>{ li.qty || 1 }×</Typography>
										<Box sx={ { flex: 1, minWidth: 0 } }>
											<Typography sx={ { fontSize: 13, fontWeight: 600, color: tokens.ink } } noWrap>{ li.title }{ li.priceLabel ? ` (${ li.priceLabel })` : '' }</Typography>
											{ !! ( ( li.chosen && li.chosen.length ) || ( li.removed && li.removed.length ) ) && (
												<Typography sx={ { fontSize: 11.5, color: tokens.muted } } noWrap>
													{ [ ...( li.chosen || [] ).map( ( c ) => c.label ), ...( li.removed || [] ).map( ( r ) => sprintf( __( 'no %s' ), r.label || r ) ) ].join( ', ' ) }
												</Typography>
											) }
										</Box>
										{ mixed && (
											<Chip label={ isBar( li ) ? __( 'Bar' ) : __( 'Kitchen' ) } size="small" sx={ { height: 18, fontSize: 10.5, fontWeight: 700, bgcolor: isBar( li ) ? tokens.violetSoft : tokens.amberSoft, color: isBar( li ) ? tokens.violet : tokens.amber } } />
										) }
									</Stack>
								) ) }
							</Stack>
							<TextField
								label={ __( 'Note for this ticket (optional)' ) }
								placeholder={ __( 'e.g. Allergy at seat 2 — nothing with nuts' ) }
								value={ fireNote }
								onChange={ ( e ) => setFireNote( e.target.value ) }
								fullWidth
							/>
							<Typography sx={ { fontSize: 11.5, color: tokens.muted, mt: 0.5 } }>
								{ __( 'Prints on the ticket and shows on the kitchen screen with this round.' ) }
							</Typography>
							<Stack direction="row" justifyContent="flex-end" spacing={ 1 } sx={ { mt: 2 } }>
								<Button onClick={ () => setFireOpen( false ) } sx={ { color: tokens.muted } }>{ __( 'Cancel' ) }</Button>
								<Button variant="contained" startIcon={ <LocalFireDepartmentIcon /> } disabled={ busy } onClick={ () => fire( fireNote.trim() ) }>
									{ 1 === toFire.length ? sprintf( __( 'Fire %d item' ), toFire.length ) : sprintf( __( 'Fire %d items' ), toFire.length ) }
								</Button>
							</Stack>
						</Box>
					</Modal>
				);
			} )() }

			<ConfirmDialog
				open={ cancelTabOpen }
				title={ active.takeaway ? __( 'Cancel this order?' ) : __( 'Cancel this tab?' ) }
				message={ active.takeaway ? __( 'Nothing has been sent to the kitchen or paid, so this order is simply scrapped.' ) : sprintf( __( 'Nothing has been fired or paid — the tab is scrapped, %s frees up, and any booking it seated is released.' ), active.tableName ) }
				confirmLabel={ active.takeaway ? __( 'Cancel order' ) : __( 'Cancel tab' ) }
				onConfirm={ cancelTab }
				onCancel={ () => setCancelTabOpen( false ) }
			/>

			{ moveOpen && (
				<Modal open onClose={ () => setMoveOpen( false ) }>
					<Box sx={ { p: 3, maxHeight: '80vh', overflowY: 'auto' } }>
						<Typography variant="h6" sx={ { mb: 2 } }>{ sprintf( __( 'Move %s to…' ), active.tableName ) }</Typography>
						{ moveMsg && (
							<Typography sx={ { fontSize: 13, fontWeight: 600, color: tokens.amber, bgcolor: tokens.amberSoft, borderRadius: 2, px: 1.5, py: 1, mb: 2 } }>{ moveMsg }</Typography>
						) }
						<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(120px, 1fr))', gap: 1 } }>
							{ ( floor.tables || [] ).filter( ( t ) => t.id !== active.tableId && 'maintenance' !== t.status ).map( ( t ) => (
								<Button key={ t.id } variant="outlined" disabled={ busy } onClick={ () => chooseMoveTarget( t ) }>{ tabFor( t.id ) ? sprintf( __( '%s · open bill' ), t.name ) : t.name }</Button>
							) ) }
						</Box>
					</Box>
				</Modal>
			) }

			<ConfirmDialog
				open={ !! mergeAsk }
				title={ mergeAsk ? sprintf( __( '%1$s already has an open bill (%2$s)' ), mergeAsk.table.name, money( mergeAsk.tab.total ) ) : '' }
				message={ mergeAsk ? sprintf( __( 'Add this bill (%1$s) to it? Everything goes on one bill for %2$s, and the kitchen is not affected. To pay separately afterwards, use split by item in Bill & pay.' ), money( active.order ? active.order.total : 0 ), mergeAsk.table.name ) : '' }
				confirmLabel={ __( 'Add to that bill' ) }
				onConfirm={ mergeIntoTab }
				onCancel={ () => setMergeAsk( null ) }
			/>

			{ bill && active.order && (
				<BillSheet
					order={ active.order }
					money={ money }
					tableName={ active.tableName }
					onUpdate={ syncOrder }
					onClose={ () => setBill( false ) }
					onSettled={ () => { setBill( false ); back(); } }
					servicePct={ servicePct }
					onServicePct={ ( pct ) => { setServicePct( pct ); api.saveOrderSettings( { service_pct: pct } ).catch( () => {} ); } }
				/>
			) }
			</Box>
			</Modal>
			) }
		</>
	);
}

// A table's previous (settled) orders — opened from the order pad's history icon.
function TableHistorySheet( { tableId, tableName, money, onClose, onChanged } ) {
	const [ orders, setOrders ] = useState( null );
	const [ openId, setOpenId ] = useState( 0 );
	const [ confirmAmend, setConfirmAmend ] = useState( null ); // { o, ti, t } remove tender | { o, reopen } reopen tab
	const [ retypeFor, setRetypeFor ] = useState( '' ); // "orderId:tenderIndex" showing the swap-method chips
	const [ retypeWhy, setRetypeWhy ] = useState( '' ); // optional reason for a method change
	const [ amendErr, setAmendErr ] = useState( '' );
	// Amending money is a manager action (same permission as refunds/voids).
	const canAmend = ! window.DINEKIT || ! window.DINEKIT.caps || !! window.DINEKIT.caps.refunds;
	const refresh = () => api.tableHistory( tableId ).then( ( r ) => setOrders( Array.isArray( r ) ? r : [] ) ).catch( () => {} );
	useEffect( () => {
		let live = true;
		api.tableHistory( tableId )
			.then( ( r ) => { if ( live ) { setOrders( Array.isArray( r ) ? r : [] ); } } )
			.catch( () => { if ( live ) { setOrders( [] ); } } );
		return () => { live = false; };
	}, [ tableId ] );
	const doAmend = async ( c ) => {
		setAmendErr( '' );
		try {
			if ( c.reopen ) {
				await api.updateOrder( c.o.id, { action: 'reopen' } );
			} else {
				await api.updateOrder( c.o.id, { action: 'remove_tender', tenderIndex: c.ti, tenderType: c.t.type, amount: c.t.amount } );
			}
			await refresh();
			onChanged && onChanged();
		} catch ( e ) {
			setAmendErr( e.message || __( 'Could not amend that order.' ) );
		}
	};
	// "Pressed voucher, meant cash": swap the payment's method in place —
	// the amount and the settle don't move, only the books (logged).
	const retype = async ( o, ti, t, newType ) => {
		setAmendErr( '' );
		setRetypeFor( '' );
		try {
			await api.updateOrder( o.id, { action: 'retype_tender', tenderIndex: ti, tenderType: t.type, amount: t.amount, newType, reason: retypeWhy } );
			setRetypeWhy( '' );
			await refresh();
		} catch ( e ) {
			setAmendErr( e.message || __( 'Could not change the payment method.' ) );
		}
	};
	return (
		<Modal open onClose={ onClose } sx={ { maxWidth: 620 } }>
			<Box sx={ { p: 3, maxHeight: '82vh', overflowY: 'auto' } }>
				<Stack direction="row" justifyContent="space-between" alignItems="flex-start" sx={ { mb: 2 } }>
					<Box>
						<Typography variant="h6">{ __( 'Today’s settled tabs' ) }</Typography>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ sprintf( __( '%s · most recent first — older days live on the Orders screen' ), tableName ) }</Typography>
					</Box>
					<IconButton size="small" onClick={ onClose }><CloseIcon fontSize="small" /></IconButton>
				</Stack>
				{ orders === null ? (
					<Stack alignItems="center" sx={ { py: 5 } }><CircularProgress /></Stack>
				) : orders.length === 0 ? (
					<Typography sx={ { color: tokens.muted, py: 2 } }>{ __( 'No settled tabs on this table today. Older days are on the Orders screen.' ) }</Typography>
				) : (
					<Stack spacing={ 1.25 }>
						{ orders.map( ( o ) => {
							const items = o.items || [];
							const count = items.reduce( ( n, l ) => n + ( Number( l.qty ) || 1 ), 0 );
							const tenders = ( o.tenders || [] ).map( ( t ) => t.type ).filter( Boolean ).map( tenderWord );
							const open = openId === o.id;
							return (
								<Card key={ o.id } sx={ { p: 0, overflow: 'hidden' } }>
									<Box onClick={ () => setOpenId( open ? 0 : o.id ) } sx={ { p: 1.5, cursor: 'pointer', display: 'flex', alignItems: 'center', gap: 1.5 } }>
										<Box sx={ { flex: 1, minWidth: 0 } }>
											<Typography sx={ { fontWeight: 700, fontSize: 14 } }>{ fmtDateTime( o.placed ) }</Typography>
											<Typography sx={ { fontSize: 12, color: tokens.muted } }>
												{ 1 === count ? sprintf( __( '#%1$s · %2$d item' ), o.number, count ) : sprintf( __( '#%1$s · %2$d items' ), o.number, count ) }{ tenders.length ? ` · ${ tenders.join( ', ' ) }` : '' }
											</Typography>
										</Box>
										<Typography sx={ { fontWeight: 700, fontVariantNumeric: 'tabular-nums' } }>{ money( Number( o.grandTotal ) ) }</Typography>
									</Box>
									{ open && (
										<Box sx={ { px: 1.5, pb: 1.5, borderTop: `1px solid ${ tokens.border }` } }>
											{ items.map( ( l, i ) => (
												<Stack key={ i } direction="row" justifyContent="space-between" spacing={ 1 } sx={ { mt: 1 } }>
													<Typography sx={ { fontSize: 13, color: tokens.ink2 } }>
														{ Number( l.qty ) || 1 }× { l.title }{ l.priceLabel ? ` · ${ l.priceLabel }` : '' }
													</Typography>
													<Typography sx={ { fontSize: 13, color: tokens.muted, fontVariantNumeric: 'tabular-nums', flexShrink: 0 } }>{ money( Number( l.lineTotal ) || 0 ) }</Typography>
												</Stack>
											) ) }
											{ ( Number( o.service ) > 0 || Number( o.tip ) > 0 ) && (
												<Typography sx={ { fontSize: 12, color: tokens.muted, mt: 1 } }>
													{ [ Number( o.service ) > 0 ? sprintf( __( 'Service %s' ), money( Number( o.service ) ) ) : '', Number( o.tip ) > 0 ? sprintf( __( 'Tip %s' ), money( Number( o.tip ) ) ) : '' ].filter( Boolean ).join( ' · ' ) }
												</Typography>
											) }
											{ /* The money trail + the manager's fix-up tools: a
											     mis-keyed payment comes off (the tab reopens if
											     no longer covered), or the whole tab reopens. */ }
											{ ( o.tenders || [] ).length > 0 && (
												<Box sx={ { mt: 1.25, pt: 1, borderTop: `1px dashed ${ tokens.border }` } }>
													<Typography sx={ { fontSize: 11, fontWeight: 700, letterSpacing: '0.05em', textTransform: 'uppercase', color: tokens.muted } }>{ __( 'Payments' ) }</Typography>
													{ o.tenders.map( ( t, ti ) => (
														<Box key={ ti } sx={ { mt: 0.5 } }>
															<Stack direction="row" alignItems="center" spacing={ 1 }>
																<Typography sx={ { fontSize: 13, color: tokens.ink2 } }>
																	{ tenderLabel( t.type ) } · { money( Number( t.amount ) ) }{ t.t ? ` · ${ fmtDateTime( t.t ) }` : '' }
																</Typography>
																<Box sx={ { flex: 1 } } />
																{ canAmend && (
																	<Button size="small" onClick={ () => setRetypeFor( retypeFor === `${ o.id }:${ ti }` ? '' : `${ o.id }:${ ti }` ) }>{ __( 'Change' ) }</Button>
																) }
																{ canAmend && (
																	<Button size="small" color="error" onClick={ () => setConfirmAmend( { o, ti, t } ) }>{ __( 'Remove' ) }</Button>
																) }
															</Stack>
															{ retypeFor === `${ o.id }:${ ti }` && (
																<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mt: 0.5 } }>
																	<Typography sx={ { fontSize: 12, color: tokens.muted } }>{ __( 'Was actually…' ) }</Typography>
																	{ [ 'cash', 'card', 'voucher', 'comp', 'account' ].filter( ( ty ) => ty !== t.type && ( 'voucher' !== ty || false !== ( window.DINEKIT || {} ).vouchers ) ).map( ( ty ) => (
																		<Chip key={ ty } label={ tenderLabel( ty ) } size="small" onClick={ () => retype( o, ti, t, ty ) } sx={ { cursor: 'pointer', fontWeight: 600, bgcolor: tokens.soft, color: tokens.ink2, '&:hover': { bgcolor: tokens.accentSoft, color: tokens.accentDark } } } />
																	) ) }
																	<Box component="input" data-dk="retype-reason" placeholder={ __( 'Reason (optional)' ) } value={ retypeWhy } onChange={ ( e ) => setRetypeWhy( e.target.value ) } sx={ { width: 170, px: 1, py: 0.25, border: `1px solid ${ tokens.border2 }`, borderRadius: '7px', fontFamily: 'inherit', fontSize: 12.5, boxShadow: 'none', outline: 'none' } } />
																</Stack>
															) }
														</Box>
													) ) }
												</Box>
											) }
											{ canAmend && (
												<Stack direction="row" justifyContent="flex-end" sx={ { mt: 1.25 } }>
													<Button size="small" variant="outlined" onClick={ () => setConfirmAmend( { o, reopen: true } ) }>{ __( 'Reopen this tab' ) }</Button>
												</Stack>
											) }
										</Box>
									) }
								</Card>
							);
						} ) }
					</Stack>
				) }
				{ !! amendErr && (
					<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.red, mt: 1.5 } }>{ amendErr }</Typography>
				) }
			</Box>
			<ConfirmDialog
				open={ !! confirmAmend }
				title={ confirmAmend && confirmAmend.reopen ? __( 'Reopen this tab?' ) : __( 'Remove this payment?' ) }
				message={ confirmAmend
					? ( confirmAmend.reopen
						? sprintf( __( 'Order #%1$s goes back onto %2$s as an open tab — settle it again when it\'s right.' ), confirmAmend.o.number, tableName )
						: sprintf( __( 'The %1$s payment of %2$s comes off order #%3$s. If the bill is no longer covered, the tab reopens on %4$s so it can be settled correctly.' ), tenderWord( confirmAmend.t.type ), money( Number( confirmAmend.t.amount ) ), confirmAmend.o.number, tableName ) )
					: '' }
				confirmLabel={ confirmAmend && confirmAmend.reopen ? __( 'Reopen tab' ) : __( 'Remove payment' ) }
				onConfirm={ () => { const c = confirmAmend; setConfirmAmend( null ); doAmend( c ); } }
				onCancel={ () => setConfirmAmend( null ) }
			/>
		</Modal>
	);
}

// Configure variant/price + modifier choices for an item before adding to the tab.
// Shared by Take Order and Orders → New Order, so staff see the same choices
// (and the same required-choice rules) as the online and QR order pages.
export function ModifierSheet( { item, money, onAdd, onClose } ) {
	const groups = item.modifiers || [];
	const variants = item.prices || [];
	const [ priceIndex, setPriceIndex ] = useState( 0 );
	const [ qty, setQty ] = useState( 1 );
	// groupIdx -> [optIdx]. Required groups start on their first option, the
	// same default the public order page uses.
	const [ choices, setChoices ] = useState( () => {
		const init = {};
		groups.forEach( ( g, gi ) => {
			if ( 'choose' === g.type && Number( g.min ) >= 1 && ( g.options || [] ).length ) {
				init[ gi ] = [ 0 ];
			}
		} );
		return init;
	} );
	const [ removed, setRemoved ] = useState( {} ); // groupIdx -> [optIdx]

	const toggle = ( map, setMap, gi, oi, single, g ) => {
		setMap( ( m ) => {
			const cur = m[ gi ] || [];
			const min = 'choose' === g.type ? Number( g.min ) || 0 : 0;
			const max = 'choose' === g.type ? Number( g.max ) || 0 : 0;
			let next;
			if ( cur.includes( oi ) ) {
				// A required pick can be swapped, never emptied below its minimum.
				next = cur.length <= min ? cur : cur.filter( ( x ) => x !== oi );
			} else if ( single ) {
				next = [ oi ];
			} else if ( max && cur.length >= max ) {
				next = cur;
			} else {
				next = [ ...cur, oi ];
			}
			return { ...m, [ gi ]: next };
		} );
	};
	// Groups still short of their minimum (e.g. "choose 2 sides" with one picked).
	// A group with nothing to choose from can't be required: it is skipped, the
	// same as the server, which caps the minimum at the number of choices.
	const missing = groups.filter( ( g, gi ) => 'choose' === g.type && ( choices[ gi ] || [] ).length < Math.min( Number( g.min ) || 0, ( g.options || [] ).length ) );

	const preview = useMemo( () => {
		let unit = priceNumber( ( variants[ priceIndex ] || variants[ 0 ] || {} ).amount );
		groups.forEach( ( g, gi ) => {
			if ( 'choose' === g.type ) {
				( choices[ gi ] || [] ).forEach( ( oi ) => { unit += priceNumber( ( g.options[ oi ] || {} ).price ); } );
			}
		} );
		return unit * qty;
	}, [ priceIndex, qty, choices, groups, variants ] );

	const add = () => onAdd( { itemId: item.id, qty, priceIndex, choices, removed } );

	return (
		<Modal open onClose={ onClose }>
			<Box sx={ { p: 3, maxHeight: '80vh', overflowY: 'auto' } }>
				<Stack direction="row" alignItems="flex-start" justifyContent="space-between" sx={ { mb: 2 } }>
					<Typography variant="h6">{ item.title }</Typography>
					<IconButton size="small" onClick={ onClose }><CloseIcon fontSize="small" /></IconButton>
				</Stack>

				{ variants.length > 1 && (
					<Box sx={ { mb: 2 } }>
						<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ __( 'Dish size' ) }</Typography>
						<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap>
							{ variants.map( ( p, i ) => (
								<Chip
									key={ i }
									label={ `${ p.label || __( 'Standard' ) } · ${ money( p.amount ) }` }
									onClick={ () => setPriceIndex( i ) }
									sx={ { fontWeight: 700, bgcolor: priceIndex === i ? tokens.accentSoft : tokens.soft, color: priceIndex === i ? tokens.accentDark : tokens.ink2, cursor: 'pointer' } }
								/>
							) ) }
						</Stack>
					</Box>
				) }

				{ groups.map( ( g, gi ) => {
					const single = 'choose' === g.type && Number( g.max ) === 1;
					const isRemove = 'remove' === g.type;
					const map = isRemove ? removed : choices;
					const setMap = isRemove ? setRemoved : setChoices;
					if ( ! ( g.options || [] ).length ) {
						return null;
					}
					return (
						<Box key={ gi } sx={ { mb: 2 } }>
							<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>
								{ g.name }
								{ 'choose' === g.type && Number( g.min ) >= 1 && (
									<Box component="span" sx={ { ml: 0.75, color: tokens.accentDark, textTransform: 'none', letterSpacing: 0 } }>
										{ Number( g.min ) > 1 ? sprintf( __( 'choose %d' ), Number( g.min ) ) : __( 'required' ) }
									</Box>
								) }
							</Typography>
							<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap>
								{ ( g.options || [] ).map( ( opt, oi ) => {
									const on = ( map[ gi ] || [] ).includes( oi );
									return (
										<Chip
											key={ oi }
											label={ isRemove ? sprintf( __( 'No %s' ), opt.label ) : `${ opt.label }${ priceNumber( opt.price ) ? ` +${ money( opt.price ) }` : '' }` }
											onClick={ () => toggle( map, setMap, gi, oi, single, g ) }
											sx={ { fontWeight: 600, bgcolor: on ? ( isRemove ? tokens.redSoft : tokens.accentSoft ) : tokens.soft, color: on ? ( isRemove ? tokens.red : tokens.accentDark ) : tokens.ink2, cursor: 'pointer' } }
										/>
									);
								} ) }
							</Stack>
						</Box>
					);
				} ) }

				<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mt: 3 } }>
					<Stack direction="row" alignItems="center" spacing={ 1 }>
						<IconButton size="small" onClick={ () => setQty( ( q ) => Math.max( 1, q - 1 ) ) } sx={ { border: `1px solid ${ tokens.border }` } }><RemoveIcon fontSize="small" /></IconButton>
						<Typography sx={ { fontWeight: 700, width: 24, textAlign: 'center', fontVariantNumeric: 'tabular-nums' } }>{ qty }</Typography>
						<IconButton size="small" onClick={ () => setQty( ( q ) => Math.min( 20, q + 1 ) ) } sx={ { border: `1px solid ${ tokens.border }` } }><AddIcon fontSize="small" /></IconButton>
					</Stack>
					<Button variant="contained" onClick={ add } disabled={ missing.length > 0 } title={ missing.length ? sprintf( __( 'Choose: %s' ), missing.map( ( g ) => g.name ).join( ', ' ) ) : undefined }>{ sprintf( __( 'Add · %s' ), money( preview ) ) }</Button>
				</Stack>
			</Box>
		</Modal>
	);
}

const round2 = ( n ) => Math.round( n * 100 ) / 100;

// Settle a tab: service charge + tip, then take payment (cash w/ change, or
// card/voucher/comp settling the balance). Auto-closes when fully paid.
export function BillSheet( { order, money, tableName, onUpdate, onClose, onSettled, servicePct = 12.5, onServicePct } ) {
	const [ cash, setCash ] = useState( '' );
	// The tip the guest paying now adds to their own payment (paying separately:
	// each guest tips their own share; it is charged with that payment).
	const [ payTip, setPayTip ] = useState( '' );
	const [ shares, setShares ] = useState( 1 );
	const [ sharesPaid, setSharesPaid ] = useState( 0 );
	const [ qr, setQr ] = useState( '' ); // pay-by-QR svg
	const [ payToken, setPayToken ] = useState( '' );
	const [ mode, setMode ] = useState( 'even' ); // split mode: even | item
	const [ paidLocal, setPaidLocal ] = useState( [] ); // older lines without a uid, paid by item on this screen
	const [ sel, setSel ] = useState( [] ); // selected line keys (by-item)
	const [ splitMsg, setSplitMsg ] = useState( '' );
	const [ tableBills, setTableBills ] = useState( [] ); // other open bills on this table
	const [ emailTo, setEmailTo ] = useState( '' );
	const [ emailed, setEmailed ] = useState( false );
	const [ term, setTerm ] = useState( null ); // { paired, ready }
	const [ readerMsg, setReaderMsg ] = useState( '' );
	const [ memberQ, setMemberQ ] = useState( '' );
	const [ memberResults, setMemberResults ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	// What is being charged for. Open straight away for counter and collection
	// orders (opened from a list, with no order pad behind them); folded for a
	// table, whose pad the cashier has just been looking at.
	const [ showItems, setShowItems ] = useState( 'dine_in' !== order.channel );
	const online = useOnline();
	const caps = ( typeof window !== 'undefined' && window.DINEKIT && window.DINEKIT.caps ) || {};

	// Settled = the money is in. A collection order the kitchen has finished is
	// "completed" but may still be owed, and paying it must not need its status to change.
	const isSettled = ( o ) => ( 'dine_in' === o.channel ? 'completed' === o.status : 'paid' === o.payment );
	const readerPoll = useRef( null );
	useEffect( () => () => window.clearInterval( readerPoll.current ), [] );
	useEffect( () => { if ( isSettled( order ) ) { onSettled(); } }, [ order.status, order.payment ] );
	useEffect( () => { api.getTerminal().then( setTerm ).catch( () => setTerm( { paired: false } ) ); }, [] );
	// Cash rounding step (0 = off): the remembered one first, then the venue's current one.
	const [ cashRound, setCashRound ] = useState( cashStep() );
	// Tenders the venue offers. Vouchers show until the venue says otherwise;
	// Pay by QR waits until we know card payments are set up.
	const [ vouchersOn, setVouchersOn ] = useState( false !== ( window.DINEKIT || {} ).vouchers );
	const [ payReady, setPayReady ] = useState( null );
	const [ voucherAsk, setVoucherAsk ] = useState( 0 );
	useEffect( () => {
		api.getState().then( ( s ) => {
			if ( s && s.vouchers != null ) {
				setVouchersOn( !! s.vouchers );
			}
			if ( s && s.payReady != null ) {
				setPayReady( !! s.payReady );
			}
			if ( s && s.cashRounding != null ) {
				setCashStep( s.cashRounding );
				setCashRound( cashStep() );
			}
		} ).catch( () => {} );
	}, [] );

	const food = Number( order.total );
	const svcApplied = Number( order.service ) > 0;
	const grand = Number( order.grandTotal );
	const balance = Number( order.balance );
	const cashN = Number( cash || 0 );
	const lines = order.items || [];
	// Lines are identified by uid, so a paid dish stays paid when the sheet is
	// reopened or another dish is removed. The server keeps which dishes each
	// payment covered.
	const keyOf = ( l, i ) => ( l && l.uid ? String( l.uid ) : 'i' + i );
	const paidKeys = [ ...( order.paidLines || [] ), ...paidLocal ];
	const selSubtotal = round2( lines.reduce( ( s, l, i ) => s + ( sel.includes( keyOf( l, i ) ) ? Number( l.lineTotal || 0 ) : 0 ), 0 ) );
	const selUids = lines.filter( ( l, i ) => l.uid && sel.includes( keyOf( l, i ) ) ).map( ( l ) => String( l.uid ) );
	// The amount the current tender settles: selected items (by-item), an even
	// share (even split), else the whole remaining balance.
	const baseCharge = 'item' === mode
		? round2( Math.min( sel.length ? selSubtotal : balance, balance ) )
		: round2( Math.min( shares > 1 ? balance / Math.max( 1, shares - sharesPaid ) : balance, balance ) );
	// What this payment charges: the share or the dishes, plus this guest's own tip.
	const tipN = Math.max( 0, round2( Number( payTip ) || 0 ) );
	const charge = round2( baseCharge + ( baseCharge > 0 ? tipN : 0 ) );
	// Cash is rounded to the venue's step; card and the rest pay the exact amount.
	const cashCharge = round2( roundCash( charge, cashRound ) );
	const cashRounded = cashCharge !== charge;
	const change = cashN > cashCharge ? round2( cashN - cashCharge ) : 0;
	// Dishes on a dine-in tab not yet sent to the kitchen. Part payments are
	// fine, but the payment that settles the bill waits until they're sent
	// (the server enforces the same rule).
	const unsent = 'dine_in' === order.channel ? lines.filter( ( l ) => ! l.fired && ! l.refunded ).reduce( ( n, l ) => n + Math.max( 1, Number( l.qty ) || 1 ), 0 ) : 0;
	const settles = ( amt ) => round2( amt ) >= round2( balance );
	const finalHeld = unsent > 0 && settles( baseCharge );
	const sendUnsent = async () => {
		setBusy( true );
		try {
			try {
				onUpdate( await api.updateOrder( order.id, { action: 'fire', ref: offlineQueue.newRef() } ) );
			} catch ( e ) {
				if ( ! isQueued( e ) ) {
					throw e;
				}
				onUpdate( fold.fire( order ) );
			}
			setReaderMsg( '' );
		} catch ( e ) {
			setReaderMsg( e.message );
		} finally { setBusy( false ); }
	};

	const setCharges = async ( patch ) => {
		setBusy( true );
		try { onUpdate( await api.updateOrder( order.id, { action: 'set_charges', ...patch } ) ); } finally { setBusy( false ); }
	};
	// Split dishes onto their own bill on this table (or another open bill
	// there). Only before any payment or charge, like merging.
	const canSplit = 'dine_in' === order.channel && online && ! ( order.tenders || [] ).length && ! Number( order.tip ) && ! Number( order.service ) && ! ( order.adjustments || [] ).length;
	useEffect( () => {
		if ( 'dine_in' !== order.channel || ! order.tableId ) {
			return;
		}
		api.getOrders().then( ( os ) => setTableBills( ( os || [] ).filter( ( o ) => o.id !== order.id && o.tableId === order.tableId && 'dine_in' === o.channel && [ 'open', 'sent', 'preparing', 'served', 'bill' ].includes( o.status ) ) ) ).catch( () => {} );
	}, [ order.id ] );
	const splitTo = async ( into ) => {
		setBusy( true );
		setSplitMsg( '' );
		try {
			const res = await api.updateOrder( order.id, { action: 'split', lineUids: selUids, into } );
			setSel( [] );
			onUpdate( res );
			const other = res.splitInto || {};
			setSplitMsg( sprintf( __( 'Moved to bill #%s. Pay it from the table when that guest is ready.' ), other.number || '' ) );
			if ( other.id && ! tableBills.some( ( b ) => b.id === other.id ) ) {
				setTableBills( ( b ) => [ ...b, other ] );
			}
		} catch ( e ) {
			setSplitMsg( ( e && e.message ) || __( 'That could not be split.' ) );
		} finally { setBusy( false ); }
	};
	// Discounts and complimentary items: manager actions, online only.
	const canAdjust = !! caps.refunds && online && ! [ 'paid', 'part_refunded', 'refunded' ].includes( order.payment );
	const [ adjust, setAdjust ] = useState( null ); // { kind: 'discount' } | { kind: 'comp', line }
	const [ adjMode, setAdjMode ] = useState( 'pct' );
	const [ adjValue, setAdjValue ] = useState( '' );
	const [ adjReason, setAdjReason ] = useState( '' );
	const [ adjNote, setAdjNote ] = useState( '' );
	const [ adjMsg, setAdjMsg ] = useState( '' );
	const openAdjust = ( a ) => {
		setAdjust( a );
		setAdjMode( 'pct' );
		setAdjValue( '' );
		setAdjReason( '' );
		setAdjNote( '' );
		setAdjMsg( '' );
	};
	const runAdjust = async ( body ) => {
		setBusy( true );
		setAdjMsg( '' );
		try {
			onUpdate( await api.updateOrder( order.id, body ) );
			setAdjust( null );
		} catch ( e ) {
			setAdjMsg( ( e && e.message ) || __( 'That could not be saved.' ) );
		} finally { setBusy( false ); }
	};
	const saveAdjust = () => {
		if ( ! adjust ) {
			return;
		}
		const why = { reasonCode: adjReason, reasonNote: adjNote };
		if ( 'comp' === adjust.kind ) {
			runAdjust( { action: 'comp_line', lineUid: adjust.line.uid || '', ...why } );
			return;
		}
		const v = Math.max( 0, Number( adjValue ) || 0 );
		runAdjust( { action: 'discount', ...( 'pct' === adjMode ? { pct: Math.min( 100, v ) } : { amount: round2( v ) } ), ...why } );
	};
	const removeAdjustment = ( a ) => runAdjust( { action: 'remove_adjustment', adjId: a.id } );
	const adjustments = Array.isArray( order.adjustments ) ? order.adjustments : [];
	const manualDiscount = adjustments.find( ( a ) => 'discount' === a.kind );

	const toggleService = () => setCharges( { service: svcApplied ? 0 : round2( food * ( Number( servicePct ) || 0 ) / 100 ) } );
	// Change the service % on the fly; save it back as the venue default, and
	// re-apply to this bill if service is already on.
	const changeServicePct = ( pct ) => {
		const p = Math.max( 0, Math.min( 100, Number( pct ) || 0 ) );
		if ( onServicePct ) { onServicePct( p ); }
		if ( svcApplied ) { setCharges( { service: round2( food * p / 100 ) } ); }
	};

	const tender = async ( type, amount ) => {
		if ( amount <= 0 ) {
			return;
		}
		// Cash is the one tender that still works with the line down — it's what a
		// restaurant falls back on, and the server dedups the queued ref so a
		// replay can never take the money twice. Everything else needs a live
		// authorisation, so it must fail loudly rather than be deferred.
		if ( ! online && 'cash' !== type ) {
			setReaderMsg( __( 'Offline — only cash can be taken until the connection is back.' ) );
			return;
		}
		// This guest's tip rides on their payment when the payment covers it.
		const tipWith = tipN > 0 && amount > tipN && amount >= charge - 0.005 ? tipN : 0;
		if ( unsent > 0 && settles( amount - tipWith ) ) {
			setReaderMsg( __( 'Send the remaining dishes to the kitchen (or remove them) before taking the final payment.' ) );
			return;
		}
		setBusy( true );
		const ref = offlineQueue.newRef();
		const forLines = 'item' === mode ? selUids : [];
		const forKeys = 'item' === mode ? sel.filter( ( k ) => k.startsWith( 'i' ) && ! selUids.includes( k ) ) : [];
		try {
			let updated;
			try {
				updated = await api.updateOrder( order.id, { action: 'tender', tenderType: type, amount, ref, takenAt: new Date().toISOString(), tip: tipWith, lines: forLines } );
			} catch ( e ) {
				if ( ! isQueued( e ) ) {
					throw e;
				}
				updated = fold.tender( order, type, amount, ref, cashRound );
				setReaderMsg( __( 'Cash recorded on this device — it will post to the books when you reconnect.' ) );
			}
			onUpdate( updated );
			setPayTip( '' );
			if ( isSettled( updated ) ) {
				// Settled in full → close the tab cleanly. We deliberately do NOT
				// auto-open a print window: popping a new browser tab to print on
				// every card/voucher/comp settle is jarring and reads as a crash.
				// Cash change is shown inline as it's counted, and staff can print
				// on demand with the "Print receipt" button.
				onSettled();
			} else {
				setCash( '' );
				if ( 'item' === mode ) {
					setPaidLocal( ( p ) => [ ...p, ...forKeys ] );
					setSel( [] );
				} else if ( shares > 1 ) {
					setSharesPaid( ( p ) => p + 1 );
				}
			}
		} catch ( e ) {
			// A non-cash tender that hits a dead line lands here (it is never
			// queued). The heartbeat may not have flipped the banner yet, so say
			// plainly what happened instead of failing silently.
			setReaderMsg( type === 'cash' ? sprintf( __( 'Payment didn’t go through — %s' ), e.message ) : sprintf( __( 'Card payment didn’t go through — %s' ), e.message ) );
		} finally { setBusy( false ); }
	};
	// Empty cash box = exact amount; a smaller amount = a partial payment. The
	// till sends the amount due and the server rounds it to the cash step, so
	// cash that covers the rounded amount counts as paying the whole charge.
	const cashPart = cashN > 0 && cashN < Math.min( charge, cashCharge );
	const takeCash = () => tender( 'cash', cashPart ? round2( cashN ) : charge );

	// Card reader (Stripe Terminal): charge the reader, then poll the tab until
	// the webhook records the card tender.
	const payReader = async () => {
		setBusy( true );
		setReaderMsg( __( 'Follow the prompt on the reader…' ) );
		try {
			await api.terminalCharge( order.id, charge, tipN > 0 && baseCharge > 0 ? tipN : 0, 'item' === mode ? selUids : [] );
			setPayTip( '' );
			let tries = 0;
			const iv = window.setInterval( async () => {
				tries++;
				try {
					const os = await api.getOrders();
					const o = ( os || [] ).find( ( x ) => x.id === order.id );
					if ( o ) {
						onUpdate( o );
						if ( isSettled( o ) || Number( o.balance ) <= 0 ) {
							clearInterval( iv );
							setReaderMsg( '' );
							if ( isSettled( o ) ) {
								onSettled();
							}
						}
					}
				} catch ( e ) { /* keep polling */ }
				if ( tries > 25 ) {
					clearInterval( iv );
					setReaderMsg( '' );
				}
			}, 3000 );
			readerPoll.current = iv;
		} catch ( e ) {
			setReaderMsg( ( e && e.message ) || __( 'Could not start the reader.' ) );
		} finally { setBusy( false ); }
	};

	const findMembers = async () => {
		if ( ! memberQ ) {
			return;
		}
		setMemberResults( [] );
		try { setMemberResults( await api.searchMembers( memberQ ) ); } catch ( e ) { setMemberResults( [] ); }
	};
	const attachMember = async ( m ) => {
		setBusy( true );
		try { onUpdate( await api.updateOrder( order.id, { action: 'member', memberId: m.id } ) ); setMemberResults( null ); setMemberQ( '' ); } finally { setBusy( false ); }
	};
	const newMember = async () => {
		setBusy( true );
		try { const m = await api.createMember( { name: memberQ, phone: /\d/.test( memberQ ) ? memberQ : '' } ); await attachMember( m ); } finally { setBusy( false ); }
	};
	// What one point takes off the bill (the venue's own rate; 0.05 before 1.2.37).
	const pointValue = Number( order.pointValue ) > 0 ? Number( order.pointValue ) : 0.05;
	const maxRedeem = Math.min( Number( order.memberPoints || 0 ), Math.floor( Math.round( ( balance / pointValue ) * 10000 ) / 10000 ) );
	const redeem = async () => {
		const pts = maxRedeem;
		if ( pts <= 0 ) {
			return;
		}
		setBusy( true );
		try { onUpdate( await api.updateOrder( order.id, { action: 'redeem', points: pts } ) ); } finally { setBusy( false ); }
	};

	const emailReceipt = async () => {
		if ( ! emailTo ) {
			return;
		}
		setBusy( true );
		try {
			await api.updateOrder( order.id, { action: 'email_receipt', email: emailTo } );
			setEmailed( true );
			setTimeout( () => setEmailed( false ), 2500 );
		} finally { setBusy( false ); }
	};

	// Pay-by-QR: mint a pay link, show its QR, and poll until the customer pays.
	const showQr = async () => {
		setBusy( true );
		try {
			if ( tipN > 0 ) {
				onUpdate( await api.updateOrder( order.id, { action: 'set_charges', tip: round2( ( Number( order.tip ) || 0 ) + tipN ) } ) );
				setPayTip( '' );
			}
			const updated = await api.updateOrder( order.id, { action: 'pay_link' } );
			onUpdate( updated );
			const url = updated.payUrl || '';
			setPayToken( url ? ( new URL( url ).searchParams.get( 'dinekit_pay' ) || '' ) : '' );
			const r = await api.getQr( url );
			setQr( r.svg || '' );
		} catch ( e ) {
			setReaderMsg( e.message || __( 'Could not create the payment QR.' ) );
		} finally { setBusy( false ); }
	};
	useEffect( () => {
		if ( ! payToken ) {
			return;
		}
		const iv = setInterval( () => {
			api.payStatus( payToken ).then( ( s ) => {
				if ( s && Number( s.balance ) <= 0 ) {
					clearInterval( iv );
					onSettled();
				}
			} ).catch( () => {} );
		}, 3000 );
		return () => clearInterval( iv );
	}, [ payToken ] );

	const toast = useToast();
	const printReceipt = ( o, changeGiven ) => printReceiptDoc( o, changeGiven, money ).then( ( printed ) => printed || toast.error( __( 'The receipt was not printed. Check the printer (or allow pop-ups) and try again.' ) ) );

	return (
		<Modal open onClose={ onClose }>
			<Box sx={ { p: 3, maxHeight: '85vh', overflowY: 'auto' } }>
				<Stack direction="row" alignItems="flex-start" justifyContent="space-between" sx={ { mb: 2 } }>
					<Box>
						<Typography variant="h6">{ sprintf( __( 'Bill — %s' ), tableName ) }</Typography>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ sprintf( __( 'Order #%s' ), order.number ) }</Typography>
					</Box>
					<IconButton size="small" onClick={ onClose }><CloseIcon fontSize="small" /></IconButton>
				</Stack>

				{ /* Totals */ }
				<Box sx={ { border: `1px solid ${ tokens.border }`, borderRadius: '10px', p: 1.5, mb: 2 } }>
					{ lines.length > 0 && (
						<Box className="dinekit-bill-items" sx={ { mb: 1, pb: 1, borderBottom: `1px solid ${ tokens.soft }` } }>
							<Box
								component="button"
								type="button"
								onClick={ () => setShowItems( ( v ) => ! v ) }
								aria-expanded={ showItems }
								sx={ { border: 'none', bgcolor: 'transparent', p: 0, cursor: 'pointer', fontFamily: 'inherit', fontSize: 12.5, fontWeight: 700, color: tokens.accentDark } }
							>
								{ showItems
									? __( 'Hide items' )
									: sprintf( _n( 'Show %d item', 'Show %d items', lines.reduce( ( s, l ) => s + ( Number( l.qty ) || 0 ), 0 ) ), lines.reduce( ( s, l ) => s + ( Number( l.qty ) || 0 ), 0 ) ) }
							</Box>
							{ showItems && (
								<Box sx={ { mt: 0.75 } }>
									{ lines.map( ( l, i ) => (
										<Box key={ i } className="dinekit-bill-line" sx={ { py: 0.4 } }>
											<Stack direction="row" spacing={ 1 } alignItems="baseline">
												<Typography sx={ { flex: 1, minWidth: 0, fontSize: 13, color: tokens.ink } }>
													<Box component="span" sx={ { fontWeight: 700 } }>{ l.qty }×</Box> { l.title }
													{ l.priceLabel ? <Box component="span" sx={ { color: tokens.muted } }> ({ l.priceLabel })</Box> : null }
												</Typography>
												<Typography sx={ { fontSize: 13, fontWeight: 650, fontVariantNumeric: 'tabular-nums', textDecoration: l.comped ? 'line-through' : 'none', color: l.comped ? tokens.muted : undefined } }>{ money( l.lineTotal ) }</Typography>
												{ canAdjust && ! l.comped && ! l.refunded && l.uid && (
													<Box component="button" type="button" data-dk="bill-comp" disabled={ busy } onClick={ () => openAdjust( { kind: 'comp', line: l } ) }
														sx={ { border: `1px solid ${ tokens.border2 }`, bgcolor: 'transparent', borderRadius: '7px', px: 0.75, py: 0.2, cursor: 'pointer', fontFamily: 'inherit', fontSize: 11.5, fontWeight: 650, color: tokens.violet } }>
														{ __( 'Comp' ) }
													</Box>
												) }
											</Stack>
											{ ( ( l.chosen || [] ).length > 0 || ( l.removed || [] ).length > 0 ) && (
												<Typography sx={ { fontSize: 12, color: tokens.muted, pl: 2.25, lineHeight: 1.45 } }>
													{ [
														...( l.chosen || [] ).map( ( c ) => c.label + ( Number( c.price ) ? ` +${ money( c.price ) }` : '' ) ),
														...( l.removed || [] ).map( ( r ) => sprintf( __( 'No %s' ), r ) ),
													].join( ' · ' ) }
												</Typography>
											) }
										</Box>
									) ) }
								</Box>
							) }
						</Box>
					) }
					<Row label={ __( 'Items' ) } value={ money( food ) } />
					{ adjustments.length > 0 ? adjustments.map( ( a ) => (
						<Box key={ a.id } data-dk="bill-adjustment">
							<Stack direction="row" alignItems="center" spacing={ 0.5 }>
								<Box sx={ { flex: 1, minWidth: 0 } }>
									<Row label={ adjustmentLabel( a ) } value={ '−' + money( a.amount ) } />
								</Box>
								{ canAdjust && 'legacy' !== a.id && (
									<IconButton size="small" aria-label={ __( 'Take this off' ) } disabled={ busy } onClick={ () => removeAdjustment( a ) } sx={ { p: 0.25 } }><CloseIcon sx={ { fontSize: 15 } } /></IconButton>
								) }
							</Stack>
							{ reasonText( a ) && <Typography sx={ { fontSize: 11.5, color: tokens.muted, mt: -0.25, mb: 0.25 } }>{ reasonText( a ) }</Typography> }
						</Box>
					) ) : ( Number( order.discount ) > 0 && <Row label={ __( 'Discount' ) } value={ '−' + money( order.discount ) } /> ) }
					{ Number( order.service ) > 0 && <Row label={ sprintf( __( 'Service (%s%%)' ), servicePct ) } value={ money( order.service ) } /> }
					{ Number( order.taxAdded ) > 0 && <Row label={ __( 'Tax' ) } value={ money( order.taxAdded ) } /> }
					{ Number( order.tip ) > 0 && <Row label={ __( 'Tip' ) } value={ money( order.tip ) } /> }
					{ Number( order.cashRounding ) !== 0 && ! isNaN( Number( order.cashRounding ) ) && (
						<Box data-dk="bill-rounding-row">
							<Row label={ __( 'Cash rounding' ) } value={ ( Number( order.cashRounding ) < 0 ? '−' : '+' ) + money( Math.abs( Number( order.cashRounding ) ) ) } />
						</Box>
					) }
					<Box sx={ { borderTop: `1px solid ${ tokens.soft }`, mt: 0.75, pt: 0.75 } }>
						<Row label={ __( 'Total' ) } value={ money( grand ) } bold />
						{ 'exclusive' !== order.taxMode && order.tax && Number( order.tax.tax ) > 0 && (
							<Box className="dinekit-bill-tax">
								<Row label={ __( 'Includes tax' ) } value={ money( order.tax.tax ) } />
							</Box>
						) }
						{ Number( order.paid ) > 0 && <Row label={ __( 'Paid' ) } value={ money( order.paid ) } /> }
						<Row label={ __( 'Balance' ) } value={ money( balance ) } bold accent />
					</Box>
				</Box>

				{ /* Charges */ }
				<Stack direction="row" spacing={ 1 } sx={ { mb: 2 } } flexWrap="wrap" useFlexGap>
					<Chip
						label={ svcApplied ? sprintf( __( 'Service %s%% ✓' ), servicePct ) : sprintf( __( 'Add service %s%%' ), servicePct ) }
						onClick={ busy ? undefined : toggleService }
						sx={ { fontWeight: 600, cursor: 'pointer', bgcolor: svcApplied ? tokens.accentSoft : tokens.soft, color: svcApplied ? tokens.accentDark : tokens.ink2 } }
					/>
					<Stack direction="row" alignItems="center" spacing={ 0.25 } sx={ { border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', px: 0.75 } }>
						<Box
							component="input"
							type="number"
							inputMode="decimal"
							step="any"
							aria-label={ __( 'Service charge percent' ) }
							defaultValue={ servicePct }
							key={ servicePct }
							onBlur={ ( e ) => changeServicePct( e.target.value ) }
							onKeyDown={ ( e ) => { if ( 'Enter' === e.key ) { changeServicePct( e.target.value ); } } }
							sx={ { width: 64, py: 0.5, px: 0, border: 'none', fontFamily: 'inherit', fontSize: 13.5, textAlign: 'right', outline: 'none', bgcolor: 'transparent' } }
						/>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ __( '% svc' ) }</Typography>
					</Stack>
					{ [ 5, 10, 12.5 ].map( ( pct ) => (
						<Chip key={ pct } data-dk={ 'bill-tip-' + pct } label={ sprintf( __( 'Tip %s%%' ), pct ) } onClick={ busy ? undefined : () => {
							// A % of what this guest is paying for: their share, their
							// dishes, or the whole bill. It is added to their payment.
							const base = shares > 1 || ( 'item' === mode && sel.length ) ? baseCharge : food;
							setPayTip( String( round2( base * pct / 100 ) ) );
						} } sx={ { cursor: 'pointer', bgcolor: tokens.soft, color: tokens.ink2 } } />
					) ) }
					<Box
						component="input"
						type="number"
						inputMode="decimal"
						data-dk="bill-tip-input"
						placeholder={ __( 'Tip on this payment' ) }
						value={ payTip }
						onChange={ ( e ) => setPayTip( e.target.value ) }
						sx={ { width: 185, px: 1, py: 0.5, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 13.5, boxShadow: 'none', outline: 'none' } }
					/>
					{ tipN > 0 && (
						<Chip label={ __( 'No tip' ) } onClick={ () => setPayTip( '' ) } sx={ { cursor: 'pointer', bgcolor: tokens.soft, color: tokens.muted } } />
					) }
					{ Number( order.tip ) > 0 && ! ( order.tenders || [] ).some( ( t ) => Number( t.tip ) > 0 ) && (
						<Chip label={ __( 'Clear tip' ) } onClick={ busy ? undefined : () => setCharges( { tip: 0 } ) } sx={ { cursor: 'pointer', bgcolor: tokens.soft, color: tokens.muted } } />
					) }
					{ canAdjust && (
						<Chip data-dk="bill-discount" label={ manualDiscount ? __( 'Change discount' ) : __( 'Discount…' ) } onClick={ busy ? undefined : () => openAdjust( { kind: 'discount' } ) } sx={ { cursor: 'pointer', fontWeight: 600, bgcolor: tokens.violetSoft, color: tokens.violet } } />
					) }
				</Stack>

				{ /* Discount or complimentary item: amount and an optional reason */ }
				{ adjust && (
					<Box data-dk="bill-adjust-panel" sx={ { mb: 2, p: 1.5, borderRadius: '10px', border: `1px solid ${ tokens.violet }`, bgcolor: tokens.violetSoft } }>
						<Typography sx={ { fontSize: 13.5, fontWeight: 700, mb: 1 } }>
							{ 'comp' === adjust.kind ? sprintf( __( 'Make %1$s× %2$s complimentary (−%3$s)' ), adjust.line.qty, adjust.line.title, money( adjust.line.lineTotal ) ) : __( 'Discount on this bill' ) }
						</Typography>
						{ 'discount' === adjust.kind && (
							<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { mb: 1 } } flexWrap="wrap" useFlexGap>
								<ToggleButtonGroup size="small" exclusive value={ adjMode } onChange={ ( e, v ) => v && setAdjMode( v ) }>
									<ToggleButton value="pct" sx={ { px: 1.5 } }>%</ToggleButton>
									<ToggleButton value="amount" sx={ { px: 1.5 } }>{ __( 'Amount' ) }</ToggleButton>
								</ToggleButtonGroup>
								<Box component="input" type="number" inputMode="decimal" step="any" min="0" data-dk="bill-adjust-value" aria-label={ 'pct' === adjMode ? __( 'Discount percent' ) : __( 'Discount amount' ) }
									value={ adjValue } onChange={ ( e ) => setAdjValue( e.target.value ) } placeholder={ 'pct' === adjMode ? '10' : '5.00' }
									sx={ { width: 100, px: 1, py: 0.6, border: `1px solid ${ tokens.border2 }`, borderRadius: '8px', fontFamily: 'inherit', fontSize: 14, bgcolor: '#fff' } } />
								{ 'pct' === adjMode && Number( adjValue ) > 0 && (
									<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ sprintf( __( 'about −%s of the food' ), money( round2( food * Math.min( 100, Number( adjValue ) ) / 100 ) ) ) }</Typography>
								) }
							</Stack>
						) }
						<Stack direction="row" spacing={ 1 } sx={ { mb: 1 } } flexWrap="wrap" useFlexGap>
							<Box component="select" data-dk="bill-adjust-reason" aria-label={ __( 'Reason (optional)' ) } value={ adjReason } onChange={ ( e ) => setAdjReason( e.target.value ) }
								sx={ { px: 1, py: 0.6, border: `1px solid ${ tokens.border2 }`, borderRadius: '8px', fontFamily: 'inherit', fontSize: 13.5, bgcolor: '#fff' } }>
								<option value="">{ __( 'Reason (optional)' ) }</option>
								{ ADJUST_REASONS.map( ( r ) => <option key={ r.key } value={ r.key }>{ r.label }</option> ) }
							</Box>
							<Box component="input" type="text" maxLength={ 200 } data-dk="bill-adjust-note" placeholder={ __( 'Note (optional)' ) } value={ adjNote } onChange={ ( e ) => setAdjNote( e.target.value ) }
								sx={ { flex: 1, minWidth: 140, px: 1, py: 0.6, border: `1px solid ${ tokens.border2 }`, borderRadius: '8px', fontFamily: 'inherit', fontSize: 13.5, bgcolor: '#fff' } } />
						</Stack>
						{ adjMsg && <Typography sx={ { fontSize: 12.5, color: tokens.red, mb: 1 } }>{ adjMsg }</Typography> }
						<Stack direction="row" spacing={ 1 }>
							<Button variant="contained" data-dk="bill-adjust-save" disabled={ busy || ( 'discount' === adjust.kind && ! ( Number( adjValue ) > 0 ) ) } onClick={ saveAdjust }>
								{ 'comp' === adjust.kind ? __( 'Make complimentary' ) : __( 'Give discount' ) }
							</Button>
							{ 'discount' === adjust.kind && manualDiscount && (
								<Button variant="outlined" disabled={ busy } onClick={ () => removeAdjustment( manualDiscount ) }>{ __( 'Remove discount' ) }</Button>
							) }
							<Button variant="text" disabled={ busy } onClick={ () => setAdjust( null ) }>{ __( 'Cancel' ) }</Button>
						</Stack>
					</Box>
				) }

				{ /* Loyalty member */ }
				<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ __( 'Loyalty' ) }</Typography>
				{ order.memberId ? (
					<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { mb: 2 } } flexWrap="wrap" useFlexGap>
						<Chip label={ sprintf( __( '%1$s · %2$s pts' ), order.memberName, order.memberPoints ) } sx={ { fontWeight: 600, bgcolor: tokens.accentSoft, color: tokens.accentDark } } />
						{ maxRedeem > 0 && balance > 0 && Number( order.redeem ) === 0 && (
							<Button variant="outlined" disabled={ busy } onClick={ redeem }>
								{ sprintf( __( 'Redeem %1$s pts (−%2$s)' ), maxRedeem, money( maxRedeem * pointValue ) ) }
							</Button>
						) }
						{ Number( order.redeem ) > 0 && <Typography sx={ { fontSize: 12.5, color: tokens.green } }>{ sprintf( __( '%s pts redeemed' ), order.redeem ) }</Typography> }
					</Stack>
				) : (
					<Box sx={ { mb: 2 } }>
						<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap>
							<Box component="input" type="text" placeholder={ __( 'Member name or phone…' ) } value={ memberQ } onChange={ ( e ) => setMemberQ( e.target.value ) }
								sx={ { flex: 1, minWidth: 160, px: 1.25, py: 0.75, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 13.5, boxShadow: 'none', outline: 'none' } } />
							<Button variant="outlined" disabled={ busy || ! memberQ } onClick={ findMembers }>{ __( 'Find' ) }</Button>
						</Stack>
						{ memberResults && (
							<Stack spacing={ 0.5 } sx={ { mt: 1 } }>
								{ memberResults.map( ( m ) => (
									<Button key={ m.id } variant="text" onClick={ () => attachMember( m ) } sx={ { justifyContent: 'flex-start' } }>{ m.name } { m.phone ? `· ${ m.phone }` : '' } { sprintf( __( '· %s pts' ), m.points ) }</Button>
								) ) }
								<Button variant="text" disabled={ busy || ! memberQ } onClick={ newMember } sx={ { justifyContent: 'flex-start', color: tokens.accentDark } }>{ sprintf( __( '+ New member “%s”' ), memberQ ) }</Button>
							</Stack>
						) }
					</Box>
				) }

				{ /* Payment */ }
				<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ __( 'Take payment' ) }</Typography>
				{ unsent > 0 && (
					<Stack direction="row" alignItems="center" spacing={ 1.5 } flexWrap="wrap" useFlexGap data-dk="bill-unsent" sx={ { mb: 1.5, p: 1.25, borderRadius: '10px', bgcolor: tokens.amberSoft, border: `1px solid ${ tokens.amber }` } }>
						<Typography sx={ { flex: 1, minWidth: 200, fontSize: 13.5, color: tokens.ink } }>
							{ sprintf( _n( '%d dish hasn’t been sent to the kitchen. Send it (or remove it from the tab) before the final payment. Part payments are fine.', '%d dishes haven’t been sent to the kitchen. Send them (or remove them from the tab) before the final payment. Part payments are fine.', unsent ), unsent ) }
						</Typography>
						<Button variant="contained" startIcon={ <LocalFireDepartmentIcon /> } disabled={ busy } onClick={ sendUnsent } data-dk="bill-send-unsent">
							{ sprintf( __( 'Send %d to kitchen' ), unsent ) }
						</Button>
					</Stack>
				) }
				<Stack direction="row" spacing={ 1 } sx={ { mb: 1.5 } }>
					<Chip label={ __( 'Even split' ) } onClick={ () => { setMode( 'even' ); setSel( [] ); } } sx={ { cursor: 'pointer', fontWeight: 600, bgcolor: 'even' === mode ? tokens.accentSoft : tokens.soft, color: 'even' === mode ? tokens.accentDark : tokens.ink2 } } />
					<Chip label={ __( 'By item' ) } onClick={ () => setMode( 'item' ) } sx={ { cursor: 'pointer', fontWeight: 600, bgcolor: 'item' === mode ? tokens.accentSoft : tokens.soft, color: 'item' === mode ? tokens.accentDark : tokens.ink2 } } />
				</Stack>
				{ 'even' === mode ? (
					<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { mb: 1.5 } } flexWrap="wrap" useFlexGap>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ __( 'Split evenly' ) }</Typography>
						<IconButton size="small" disabled={ shares <= 1 } onClick={ () => setShares( ( s ) => Math.max( 1, s - 1 ) ) } sx={ { border: `1px solid ${ tokens.border }` } }><RemoveIcon fontSize="small" /></IconButton>
						<Typography sx={ { fontWeight: 700, width: 20, textAlign: 'center' } }>{ shares }</Typography>
						<IconButton size="small" onClick={ () => setShares( ( s ) => Math.min( 12, s + 1 ) ) } sx={ { border: `1px solid ${ tokens.border }` } }><AddIcon fontSize="small" /></IconButton>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ shares > 1 ? sprintf( __( '%1$d/%2$d paid · %3$s/share' ), sharesPaid, shares, money( charge ) ) : __( 'whole bill' ) }</Typography>
					</Stack>
				) : (
					<Box sx={ { mb: 1.5, border: `1px solid ${ tokens.border }`, borderRadius: '10px', overflow: 'hidden' } }>
						{ lines.map( ( l, i ) => {
							const k = keyOf( l, i );
							const done = paidKeys.includes( k ) || !! l.refunded;
							const on = sel.includes( k );
							return (
								<Stack
									key={ k }
									data-dk="bill-item"
									direction="row"
									justifyContent="space-between"
									alignItems="center"
									onClick={ done ? undefined : () => setSel( ( s ) => s.includes( k ) ? s.filter( ( x ) => x !== k ) : [ ...s, k ] ) }
									sx={ { px: 1.25, py: 0.75, borderBottom: `1px solid ${ tokens.soft }`, cursor: done ? 'default' : 'pointer', bgcolor: on ? tokens.accentSoft : 'transparent', opacity: done ? 0.5 : 1 } }
								>
									<Typography sx={ { fontSize: 13, color: tokens.ink, textDecoration: done ? 'line-through' : 'none' } }>{ l.qty }× { l.title }</Typography>
									<Typography sx={ { fontSize: 13, fontWeight: 600, fontVariantNumeric: 'tabular-nums' } }>{ done ? __( 'paid' ) : money( l.lineTotal ) }</Typography>
								</Stack>
							);
						} ) }
						<Box sx={ { px: 1.25, py: 0.75, bgcolor: tokens.soft } }>
							<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ sel.length ? sprintf( __( 'Selected: %s' ), money( selSubtotal ) ) : __( 'Tap items to pay for them — or leave none to pay the remainder.' ) }</Typography>
						</Box>
						{ canSplit && selUids.length > 0 && (
							<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { px: 1.25, py: 0.75, borderTop: `1px solid ${ tokens.soft }` } }>
								<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ __( 'Guest wants their own bill?' ) }</Typography>
								<Button size="small" variant="outlined" disabled={ busy } onClick={ () => splitTo( 0 ) } data-dk="bill-split-new">{ __( 'Move to a new bill' ) }</Button>
								{ tableBills.map( ( b ) => (
									<Button key={ b.id } size="small" variant="text" disabled={ busy } onClick={ () => splitTo( b.id ) }>{ sprintf( __( 'Move to bill #%s' ), b.number ) }</Button>
								) ) }
							</Stack>
						) }
						{ splitMsg && <Typography sx={ { px: 1.25, pb: 0.75, fontSize: 12.5, color: tokens.accentDark, fontWeight: 600 } } data-dk="bill-split-msg">{ splitMsg }</Typography> }
					</Box>
				) }
				<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { mb: 1.5 } } flexWrap="wrap" useFlexGap>
					<Box component="input" type="number" inputMode="decimal" data-dk="bill-cash-input" placeholder={ charge < balance ? sprintf( __( 'Cash for %s' ), money( cashCharge ) ) : __( 'Cash received' ) } value={ cash } onChange={ ( e ) => setCash( e.target.value ) }
						sx={ { width: 160, px: 1.25, py: 1, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 14, boxShadow: 'none', outline: 'none' } } />
					<Button variant="contained" disabled={ busy || balance <= 0 || ( unsent > 0 && settles( cashPart ? cashN : charge ) ) } onClick={ takeCash } data-dk="bill-take-cash">{ __( 'Take cash' ) }</Button>
					{ change > 0 && <Typography sx={ { fontWeight: 700, color: tokens.green } }>{ sprintf( __( 'Change %s' ), money( change ) ) }</Typography> }
				</Stack>
				{ cashRounded && balance > 0 && (
					<Typography data-dk="bill-cash-rounded" sx={ { fontSize: 12.5, color: tokens.muted, mt: -1, mb: 1.5 } }>
						{ sprintf( __( 'In cash: %1$s (%2$s rounded). Card pays the exact amount.' ), money( cashCharge ), money( charge ) ) }
					</Typography>
				) }
				{ /* Every non-cash tender needs a live authorisation, so they're all
				     off while we're down — deliberately disabled rather than queued. */ }
				<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap>
					<Button variant="outlined" disabled={ busy || balance <= 0 || ! online || finalHeld } onClick={ () => tender( 'card', charge ) }>{ sprintf( __( 'Card · %s' ), money( charge ) ) }</Button>
					{ vouchersOn && (
						<Button variant="outlined" disabled={ busy || balance <= 0 || ! online || finalHeld } onClick={ () => setVoucherAsk( charge ) } data-dk="bill-voucher">{ __( 'Voucher' ) }</Button>
					) }
					<Button variant="outlined" disabled={ busy || balance <= 0 || ! caps.refunds || ! online || unsent > 0 } onClick={ () => tender( 'comp', balance ) }>{ __( 'Comp' ) }</Button>
					<Button variant="outlined" startIcon={ <QrCode2Icon /> } disabled={ busy || balance <= 0 || ! online || finalHeld || ! payReady } onClick={ showQr } data-dk="bill-pay-qr">{ __( 'Pay by QR' ) }</Button>
					{ term && term.paired && term.ready && (
						<Button variant="outlined" startIcon={ <PointOfSaleIcon /> } disabled={ busy || balance <= 0 || ! online || finalHeld } onClick={ payReader }>{ sprintf( __( 'Card reader · %s' ), money( charge ) ) }</Button>
					) }
					<Box sx={ { flex: 1 } } />
					<Button variant="text" onClick={ () => printReceipt( order, 0 ) }>{ __( 'Print receipt' ) }</Button>
					{ ( order.tenders || [] ).length > 1 && (
						<Button variant="text" onClick={ () => printPaymentReceiptDoc( order, ( order.tenders || [] ).length - 1, money ) } data-dk="bill-payment-receipt">{ __( 'Receipt for the last payment' ) }</Button>
					) }
				</Stack>
				{ false === payReady && balance > 0 && (
					<Typography data-dk="bill-qr-note" sx={ { mt: 1, fontSize: 12.5, color: tokens.muted } }>{ __( 'Pay by QR needs card payments. Connect Stripe in Integrations to use it.' ) }</Typography>
				) }
				{ readerMsg && <Typography sx={ { mt: 1, fontSize: 13, color: tokens.accentDark, fontWeight: 600 } }>{ readerMsg }</Typography> }
				<ConfirmDialog
					open={ voucherAsk > 0 }
					title={ __( 'Record a voucher payment?' ) }
					message={ sprintf( __( '%s will be recorded as paid by voucher.' ), money( voucherAsk ) ) }
					confirmLabel={ __( 'Record voucher' ) }
					onConfirm={ () => { const a = voucherAsk; setVoucherAsk( 0 ); tender( 'voucher', a ); } }
					onCancel={ () => setVoucherAsk( 0 ) }
				/>
				<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { mt: 1 } } flexWrap="wrap" useFlexGap>
					<Box component="input" type="email" placeholder={ __( 'Email receipt to…' ) } value={ emailTo } onChange={ ( e ) => setEmailTo( e.target.value ) }
						sx={ { width: 200, px: 1.25, py: 0.75, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 13.5, boxShadow: 'none', outline: 'none' } } />
					<Button variant="text" disabled={ busy || ! emailTo } onClick={ emailReceipt }>{ emailed ? __( 'Sent ✓' ) : __( 'Email' ) }</Button>
				</Stack>

				{ qr && balance > 0 && (
					<Box sx={ { mt: 2, p: 2, border: `1px solid ${ tokens.border }`, borderRadius: '12px', textAlign: 'center' } }>
						<Typography sx={ { fontSize: 13, fontWeight: 600, color: tokens.ink, mb: 1 } }>
							{ sprintf( __( 'Ask the customer to scan to pay %s' ), money( balance ) ) }
						</Typography>
						<Box sx={ { width: 180, mx: 'auto', '& svg': { width: '100%', height: 'auto', display: 'block' } } } dangerouslySetInnerHTML={ { __html: qr } } />
						<Stack direction="row" alignItems="center" justifyContent="center" spacing={ 1 } sx={ { mt: 1 } }>
							<CircularProgress size={ 14 } />
							<Typography sx={ { fontSize: 12, color: tokens.muted } }>{ __( 'Waiting for payment…' ) }</Typography>
						</Stack>
					</Box>
				) }
			</Box>
		</Modal>
	);
}

// Cash drawer: open a float, record pay in/out + no-sale, and run an X/Z report.
function CashSheet( { money, onClose } ) {
	const [ rep, setRep ] = useState( null ); // null=loading, {open:false} or X report
	const [ floatIn, setFloatIn ] = useState( '' );
	const [ amt, setAmt ] = useState( '' );
	const [ reason, setReason ] = useState( '' );
	const [ counted, setCounted ] = useState( '' );
	const [ z, setZ ] = useState( null ); // final Z report after close
	const [ term, setTerm ] = useState( null ); // card reader status
	const [ readers, setReaders ] = useState( null ); // reader list when pairing
	const [ busy, setBusy ] = useState( false );

	const load = () => api.getCash().then( setRep ).catch( () => setRep( { open: false } ) );
	useEffect( () => { load(); api.getTerminal().then( setTerm ).catch( () => setTerm( { paired: false } ) ); }, [] );

	const loadReaders = () => { setReaders( [] ); api.terminalReaders().then( setReaders ).catch( () => setReaders( [] ) ); };
	const pair = async ( r ) => { setBusy( true ); try { setTerm( await api.pairReader( r ? r.id : '', r ? r.label : '' ) ); setReaders( null ); } finally { setBusy( false ); } };

	const open = async () => { setBusy( true ); try { setRep( await api.openCash( Number( floatIn || 0 ) ) ); } finally { setBusy( false ); } };
	const move = async ( type ) => {
		setBusy( true );
		try { setRep( await api.cashMovement( { type, amount: Number( amt || 0 ), reason } ) ); setAmt( '' ); setReason( '' ); } finally { setBusy( false ); }
	};
	const close = async () => { setBusy( true ); try { setZ( await api.closeCash( Number( counted || 0 ) ) ); } finally { setBusy( false ); } };

	return (
		<Modal open onClose={ onClose }>
			<Box sx={ { p: 3, maxHeight: '85vh', overflowY: 'auto' } }>
				<Stack direction="row" alignItems="flex-start" justifyContent="space-between" sx={ { mb: 2 } }>
					<Typography variant="h6">{ __( 'Cash drawer' ) }</Typography>
					<IconButton size="small" onClick={ onClose }><CloseIcon fontSize="small" /></IconButton>
				</Stack>

				{ z ? (
					<Box>
						<Typography sx={ { fontWeight: 700, mb: 1 } }>{ __( 'Drawer closed (Z)' ) }</Typography>
						<Box sx={ { border: `1px solid ${ tokens.border }`, borderRadius: '10px', p: 1.5 } }>
							<Row label={ __( 'Expected in drawer' ) } value={ money( z.expected ) } />
							<Row label={ __( 'Counted' ) } value={ money( z.counted ) } />
							<Row label={ __( 'Variance' ) } value={ money( z.variance ) } bold accent />
						</Box>
						<Button variant="contained" fullWidth sx={ { mt: 2 } } onClick={ onClose }>{ __( 'Done' ) }</Button>
					</Box>
				) : null === rep ? (
					<Stack alignItems="center" sx={ { py: 4 } }><CircularProgress /></Stack>
				) : ! rep.open ? (
					<Box>
						<Typography sx={ { fontSize: 13.5, color: tokens.muted, mb: 1.5 } }>{ __( 'No drawer session is open. Enter the opening float to start.' ) }</Typography>
						<Stack direction="row" spacing={ 1 }>
							<Box component="input" type="number" inputMode="decimal" placeholder={ __( 'Opening float' ) } value={ floatIn } onChange={ ( e ) => setFloatIn( e.target.value ) }
								sx={ { flex: 1, px: 1.25, py: 1, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 14, boxShadow: 'none', outline: 'none' } } />
							<Button variant="contained" disabled={ busy } onClick={ open }>{ __( 'Open drawer' ) }</Button>
						</Stack>
					</Box>
				) : (
					<Box>
						{ /* X report */ }
						<Box sx={ { border: `1px solid ${ tokens.border }`, borderRadius: '10px', p: 1.5, mb: 2 } }>
							<Row label={ __( 'Opening float' ) } value={ money( rep.float ) } />
							<Row label={ __( 'Cash sales' ) } value={ money( rep.cashSales ) } />
							<Row label={ __( 'Paid in' ) } value={ money( rep.payIns ) } />
							<Row label={ __( 'Paid out' ) } value={ `−${ money( rep.payOuts ) }` } />
							<Box sx={ { borderTop: `1px solid ${ tokens.soft }`, mt: 0.75, pt: 0.75 } }>
								<Row label={ __( 'Expected in drawer' ) } value={ money( rep.expected ) } bold accent />
							</Box>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mt: 0.5 } }>{ 1 === rep.noSales ? sprintf( __( 'Since %1$s · %2$d no-sale' ), new Date( rep.since ).toLocaleString(), rep.noSales ) : sprintf( __( 'Since %1$s · %2$d no-sales' ), new Date( rep.since ).toLocaleString(), rep.noSales ) }</Typography>
						</Box>

						{ /* Movements */ }
						<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ __( 'Movement' ) }</Typography>
						<Stack direction="row" spacing={ 1 } sx={ { mb: 1 } } flexWrap="wrap" useFlexGap>
							<Box component="input" type="number" inputMode="decimal" placeholder={ __( 'Amount' ) } value={ amt } onChange={ ( e ) => setAmt( e.target.value ) }
								sx={ { width: 110, px: 1.25, py: 0.75, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 13.5, boxShadow: 'none', outline: 'none' } } />
							<Box component="input" type="text" placeholder={ __( 'Reason' ) } value={ reason } onChange={ ( e ) => setReason( e.target.value ) }
								sx={ { flex: 1, minWidth: 120, px: 1.25, py: 0.75, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 13.5, boxShadow: 'none', outline: 'none' } } />
						</Stack>
						<Stack direction="row" spacing={ 1 } sx={ { mb: 2 } } flexWrap="wrap" useFlexGap>
							<Button variant="outlined" disabled={ busy || Number( amt ) <= 0 } onClick={ () => move( 'in' ) }>{ __( 'Pay in' ) }</Button>
							<Button variant="outlined" disabled={ busy || Number( amt ) <= 0 } onClick={ () => move( 'out' ) }>{ __( 'Pay out' ) }</Button>
							<Button variant="outlined" disabled={ busy } onClick={ () => move( 'nosale' ) }>{ __( 'No-sale' ) }</Button>
						</Stack>

						{ /* Close (Z) */ }
						<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ __( 'End of day (Z)' ) }</Typography>
						<Stack direction="row" spacing={ 1 }>
							<Box component="input" type="number" inputMode="decimal" placeholder={ __( 'Counted cash' ) } value={ counted } onChange={ ( e ) => setCounted( e.target.value ) }
								sx={ { flex: 1, px: 1.25, py: 1, border: `1px solid ${ tokens.border2 }`, borderRadius: '9px', fontFamily: 'inherit', fontSize: 14, boxShadow: 'none', outline: 'none' } } />
							<Button variant="contained" disabled={ busy } onClick={ close }>{ __( 'Close drawer' ) }</Button>
						</Stack>
					</Box>
				) }

				{ /* Card reader (Stripe Terminal) pairing */ }
				{ ! z && (
					<Box sx={ { mt: 2.5, pt: 2, borderTop: `1px solid ${ tokens.border }` } }>
						<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 1 } }>{ __( 'Card reader' ) }</Typography>
						{ term && ! term.ready ? (
							<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ __( 'Connect Stripe (Integrations) to use a card reader.' ) }</Typography>
						) : term && term.paired ? (
							<Stack direction="row" alignItems="center" spacing={ 1 }>
								<Typography sx={ { fontSize: 13.5 } }>{ __( 'Paired:' ) } <strong>{ term.readerName || term.readerId }</strong></Typography>
								<Box sx={ { flex: 1 } } />
								<Button variant="text" disabled={ busy } onClick={ () => pair( null ) }>{ __( 'Unpair' ) }</Button>
							</Stack>
						) : null === readers ? (
							<Button variant="outlined" disabled={ busy } onClick={ loadReaders }>{ __( 'Pair a reader' ) }</Button>
						) : readers.length === 0 ? (
							<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ __( 'No readers found on your Stripe account. Register a WisePOS E / Reader S700 in Stripe first.' ) }</Typography>
						) : (
							<Stack spacing={ 1 }>
								{ readers.map( ( r ) => (
									<Button key={ r.id } variant="outlined" disabled={ busy } onClick={ () => pair( r ) }>{ r.label } { r.status ? `· ${ readerStatusLabel( r.status ) }` : '' }</Button>
								) ) }
							</Stack>
						) }
					</Box>
				) }
			</Box>
		</Modal>
	);
}

// Per-table QR codes to print + stand on the tables (guests scan to order).
function TableQrSheet( { onClose } ) {
	const [ links, setLinks ] = useState( null );
	const [ qrs, setQrs ] = useState( {} ); // tableId -> svg

	useEffect( () => {
		api.getTableQr().then( ( rows ) => {
			setLinks( rows || [] );
			( rows || [] ).forEach( ( r ) => {
				if ( r.url ) {
					api.getQr( r.url ).then( ( res ) => setQrs( ( q ) => ( { ...q, [ r.id ]: res.svg } ) ) ).catch( () => {} );
				}
			} );
		} ).catch( () => setLinks( [] ) );
	}, [] );

	const printAll = () => {
		const cards = ( links || [] ).filter( ( l ) => l.url && qrs[ l.id ] ).map( ( l ) =>
			`<div class="c"><div class="t">${ esc( l.name ) }</div>${ qrs[ l.id ] }<div class="s">${ esc( __( 'Scan to order' ) ) }</div></div>`
		).join( '' );
		printDoc(
			__( 'Table ordering QR codes' ),
			'<style>body{font-family:sans-serif;margin:0}.c{page-break-inside:avoid;display:inline-block;width:46%;text-align:center;margin:2%;padding:16px;border:1px solid #ddd;border-radius:12px;box-sizing:border-box}.t{font-size:20px;font-weight:700;margin-bottom:8px}.c svg{width:70%;height:auto}.s{margin-top:8px;font-weight:600;color:#555}</style>' + cards,
			{ type: 'qr' }
		);
	};

	return (
		<Modal open onClose={ onClose }>
			<Box sx={ { p: 3, maxHeight: '85vh', overflowY: 'auto' } }>
				<Stack direction="row" alignItems="flex-start" justifyContent="space-between" sx={ { mb: 1 } }>
					<Box>
						<Typography variant="h6">{ __( 'Table ordering QR codes' ) }</Typography>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ __( 'Print one per table — guests scan to order straight to the kitchen.' ) }</Typography>
					</Box>
					<IconButton size="small" onClick={ onClose }><CloseIcon fontSize="small" /></IconButton>
				</Stack>
				{ null === links ? (
					<Stack alignItems="center" sx={ { py: 4 } }><CircularProgress /></Stack>
				) : links.length === 0 ? (
					<Typography sx={ { color: tokens.muted } }>{ __( 'Add tables in Floor Plan first.' ) }</Typography>
				) : ! links.some( ( l ) => l.url ) ? (
					<Typography sx={ { color: tokens.muted } }>{ __( 'Create your online ordering page first (Orders → “Create ordering page”), then the table QR links appear here.' ) }</Typography>
				) : (
					<>
						<Button variant="contained" onClick={ printAll } sx={ { mb: 2 } }>{ __( 'Print all' ) }</Button>
						<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(130px, 1fr))', gap: 1.5 } }>
							{ links.filter( ( l ) => l.url ).map( ( l ) => (
								<Box key={ l.id } sx={ { textAlign: 'center', border: `1px solid ${ tokens.border }`, borderRadius: '10px', p: 1.5 } }>
									<Typography sx={ { fontWeight: 700, mb: 0.5 } }>{ l.name }</Typography>
									<Box sx={ { '& svg': { width: '100%', height: 'auto', display: 'block' } } } dangerouslySetInnerHTML={ { __html: qrs[ l.id ] || '' } } />
								</Box>
							) ) }
						</Box>
					</>
				) }
			</Box>
		</Modal>
	);
}

function Row( { label, value, bold, accent } ) {
	return (
		<Stack direction="row" justifyContent="space-between" sx={ { py: 0.25 } }>
			<Typography sx={ { fontSize: bold ? 14 : 13, fontWeight: bold ? 700 : 500, color: tokens.ink2 } }>{ label }</Typography>
			<Typography sx={ { fontSize: bold ? 14 : 13, fontWeight: bold ? 700 : 600, fontVariantNumeric: 'tabular-nums', color: accent ? tokens.accentDark : tokens.ink } }>{ value }</Typography>
		</Stack>
	);
}
